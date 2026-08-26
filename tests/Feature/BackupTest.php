<?php

namespace Tests\Feature;

use App\Jobs\BackupDatabaseJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Yedekleme isinin sozlesmesi -- ozellikle SILEN yarisinin.
 *
 * ------------------------------------------------------------------------
 * NEDEN
 * ------------------------------------------------------------------------
 * docs/AUDIT.md (2.2): `database.sqlite.bak` bozuk ve kurtarilamaz. Bu proje
 * veri kaybini bir kez yasadi. Simdi ise projeye, ozel diskte -- vault'un
 * yaninda -- otomatik DOSYA SILEN bir is ekleniyor. Saklama mantiginin yanlis
 * olmasi, cozmeye calistigi sorunun ta kendisini uretir.
 *
 * Bu yuzden buradaki testlerin agirligi pruner'da: yalnizca KENDI urettigi,
 * taninabilir isimli dosyalari silmeli; dizindeki baska hicbir seye
 * dokunmamali.
 *
 * Dump'in kendisi burada calistirilmiyor -- test yigini sqlite uzerinde kosuyor
 * (phpunit.xml) ve calisan bir MySQL sunucusu yok. Gercek dump ve GERI YUKLEME
 * provasi elle yurutuldu ve e2e/README.md'de adim adim belgelendi; test
 * edilmemis yedek yedek degildir.
 *
 * @see \App\Jobs\BackupDatabaseJob
 */
class BackupTest extends TestCase
{
    private const DB = 'inertia';

    /**
     * @var \Illuminate\Contracts\Filesystem\Filesystem
     */
    private $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = Storage::fake('local');

        config([
            'backup.directory' => 'backups',
            'backup.prefix' => 'neural-link',
            'backup.retention_days' => 7,
        ]);
    }

    private function artifact(string $scope, string $stamp, string $ext = 'sql.gz'): string
    {
        return BackupDatabaseJob::filename($scope, self::DB, $stamp).'.'.$ext;
    }

    private function writeArtifact(string $file): string
    {
        $path = 'backups/'.$file;
        $this->disk->put($path, 'x');

        return $path;
    }

    private function stamp(int $daysAgo): string
    {
        return Carbon::now()->subDays($daysAgo)->format(BackupDatabaseJob::TIMESTAMP_FORMAT);
    }

    // ---------------------------------------------------------------
    // Saklama penceresi
    // ---------------------------------------------------------------

    public function test_prune_deletes_expired_artifacts_and_keeps_fresh_ones(): void
    {
        $expiredDump = $this->writeArtifact($this->artifact('db', $this->stamp(10)));
        $expiredVault = $this->writeArtifact($this->artifact('vault', $this->stamp(10), 'tar.gz'));
        $freshDump = $this->writeArtifact($this->artifact('db', $this->stamp(2)));
        $freshVault = $this->writeArtifact($this->artifact('vault', $this->stamp(2), 'tar.gz'));

        $result = (new BackupDatabaseJob)->prune($this->disk, 'backups', self::DB);

        $this->assertSame(2, $result['deleted']);
        $this->disk->assertMissing($expiredDump);
        $this->disk->assertMissing($expiredVault);
        $this->disk->assertExists($freshDump);
        $this->disk->assertExists($freshVault);
    }

    /**
     * Sinirin hangi tarafta oldugu belirsiz kalmamali: 7 gunluk pencerede
     * 7 gun 1 saat once alinmis bir yedek gitmeli, 6 gun 23 saat oncekisi
     * kalmali.
     */
    public function test_retention_boundary_is_exact(): void
    {
        $justInside = Carbon::now()->subDays(7)->addHour()->format(BackupDatabaseJob::TIMESTAMP_FORMAT);
        $justOutside = Carbon::now()->subDays(7)->subHour()->format(BackupDatabaseJob::TIMESTAMP_FORMAT);

        $kept = $this->writeArtifact($this->artifact('db', $justInside));
        $gone = $this->writeArtifact($this->artifact('db', $justOutside));

        (new BackupDatabaseJob)->prune($this->disk, 'backups', self::DB);

        $this->disk->assertExists($kept);
        $this->disk->assertMissing($gone);
    }

    public function test_retention_can_be_disabled(): void
    {
        config(['backup.retention_days' => 0]);

        $ancient = $this->writeArtifact($this->artifact('db', $this->stamp(400)));

        $result = (new BackupDatabaseJob)->prune($this->disk, 'backups', self::DB);

        $this->assertFalse($result['enabled']);
        $this->disk->assertExists($ancient);
    }

    // ---------------------------------------------------------------
    // "Yalnizca kendi urettigini sil" -- isin tehlikeli yari
    // ---------------------------------------------------------------

    /**
     * Bu dizin ozel diskte, vault'un yaninda. Pruner'in "eski dosya" diye
     * akil yurutmesi yasak; yalnizca yazicinin uretebilecegi adlari
     * eslestirebilir. Asagidaki her dosya yillar oncesine ait ve HICBIRI
     * silinmemeli.
     */
    public function test_prune_never_touches_files_it_did_not_write(): void
    {
        $foreign = [
            // Operatorun elle aldigi dump.
            'manual-dump-before-migration.sql',
            'dump.sql.gz',
            // Geri yukleme provasindan artakalan.
            'restore-scratch.sql.gz',
            'README.txt',
            // Onek dogru ama sema adi baska bir ortama ait.
            'neural-link-db-otherproject-2020-01-01_000000.sql.gz',
            // Kapsam (scope) sozlukte yok.
            'neural-link-config-inertia-2020-01-01_000000.sql.gz',
            // Zaman damgasi bicimi tutmuyor.
            'neural-link-db-inertia-2020-01-01.sql.gz',
            // Basina ek almis: desen iki ucundan da capalanmis olmali.
            'copy-of-'.$this->artifact('db', $this->stamp(400)),
            // Uzantisi baska.
            'neural-link-db-inertia-2020-01-01_000000.zip',
        ];

        $paths = array_map(fn (string $file) => $this->writeArtifact($file), $foreign);

        $mine = $this->writeArtifact($this->artifact('db', $this->stamp(30)));

        $result = (new BackupDatabaseJob)->prune($this->disk, 'backups', self::DB);

        $this->assertSame(1, $result['deleted'], 'Pruner yabanci bir dosyaya dokundu.');
        $this->assertSame(count($foreign), $result['ignored_foreign']);
        $this->disk->assertMissing($mine);

        foreach ($paths as $path) {
            $this->disk->assertExists($path);
        }
    }

    // ---------------------------------------------------------------
    // Yarim kalmis dosyalar
    // ---------------------------------------------------------------

    /**
     * `.part` bir yedek degil, cokmus bir kosumun enkazi -- saklama penceresini
     * hak etmiyor. Ama HALA yalnizca isin kendi deseniyle eslesiyorsa ve
     * suregelen bir kosuma ait olamayacak kadar eskiyse siliniyor.
     */
    public function test_stale_partials_are_removed_but_fresh_ones_survive(): void
    {
        $stale = $this->writeArtifact($this->artifact('db', $this->stamp(2)).'.part');
        $fresh = $this->writeArtifact($this->artifact('db', $this->stamp(0)).'.part');
        $foreign = $this->writeArtifact('something-else.sql.gz.part');

        (new BackupDatabaseJob)->prune($this->disk, 'backups', self::DB);

        $this->disk->assertMissing($stale);
        $this->disk->assertExists($fresh);
        $this->disk->assertExists($foreign);
    }

    // ---------------------------------------------------------------
    // Adlandirma
    // ---------------------------------------------------------------

    public function test_filename_and_pattern_agree(): void
    {
        $stamp = Carbon::parse('2026-08-26 15:09:31')->format(BackupDatabaseJob::TIMESTAMP_FORMAT);

        $this->assertSame(
            'neural-link-db-inertia-2026-08-26_150931',
            BackupDatabaseJob::filename('db', self::DB, $stamp)
        );

        $pattern = BackupDatabaseJob::filenamePattern(self::DB);

        $this->assertMatchesRegularExpression($pattern, 'neural-link-db-inertia-2026-08-26_150931.sql.gz');
        $this->assertMatchesRegularExpression($pattern, 'neural-link-vault-inertia-2026-08-26_150931.tar.gz');
        $this->assertDoesNotMatchRegularExpression($pattern, 'neural-link-db-inertia-2026-08-26_150931.sql.gz.evil');
    }

    /**
     * Sema adi yapilandirmadan geliyor ama bir dosya yoluna giriyor. Ayirici
     * ya da ".." dizisi tasiyan bir ad, pruner'in akil yurutmek zorunda
     * kaldigi bir adin icine sizmamali.
     */
    public function test_database_names_cannot_smuggle_path_separators_into_a_filename(): void
    {
        $name = BackupDatabaseJob::filename('db', '../../etc/passwd', '2026-08-26_150931');

        $this->assertStringNotContainsString('/', $name);
        $this->assertStringNotContainsString('..', $name);
    }

    // ---------------------------------------------------------------
    // MySQL olmayan ortam
    // ---------------------------------------------------------------

    /**
     * Test yigini (ve stack'i baslatmamis herkes) sqlite uzerinde. Bu, kosumu
     * dusurecek bir hata degil -- ama SESSIZ de gecmemeli: sqlite'a yanlislikla
     * ayarlanmis bir ortam, hicbir yedek uretmezken saglikli gorunurdu.
     */
    public function test_non_mysql_connection_is_skipped_loudly_but_still_prunes(): void
    {
        Log::spy();

        // Ad, KOSAN baglantinin sema adiyla kuruluyor (sqlite'ta ":memory:"),
        // sabit "inertia" ile degil. Aksi halde dosya isin kendi desenine
        // uymaz ve test, pruner'i cagirdigini sanirken hicbir sey olcmez.
        $database = (string) DB::connection()->getDatabaseName();

        $expired = $this->writeArtifact(
            BackupDatabaseJob::filename('db', $database, $this->stamp(10)).'.sql.gz'
        );

        (new BackupDatabaseJob)->handle();

        $this->disk->assertMissing($expired);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []) => $message === 'backup.skipped'
                && ($context['driver'] ?? null) === 'sqlite')
            ->once();
    }

    // ---------------------------------------------------------------
    // Yerlesim ve zamanlama
    // ---------------------------------------------------------------

    /**
     * Bir dump, veritabanindaki HER parola hash'inin ve HER mesaj govdesinin
     * duz metin kopyasidir. Repoya girmesi, yedegin kendisinden daha buyuk bir
     * olay olur. Varsayilan konumun git tarafindan yok sayildigini goze degil
     * teste bagliyoruz.
     */
    public function test_backup_directory_is_git_ignored(): void
    {
        $this->assertSame('local', config('backup.disk'));

        $ignore = base_path('storage/app/private/.gitignore');

        $this->assertFileExists($ignore);

        $rules = preg_split('/\R/', trim((string) file_get_contents($ignore))) ?: [];

        $this->assertContains('*', array_map('trim', $rules), 'storage/app/private her seyi yok saymiyor.');
    }

    public function test_backup_job_is_registered_on_the_schedule(): void
    {
        // schedule:list konsol rotalarinin (routes/console.php) yuklenmesini tetikler.
        $this->artisan('schedule:list')->assertExitCode(0);

        /** @var Schedule $schedule */
        $schedule = $this->app->make(Schedule::class);

        $event = collect($schedule->events())
            ->first(fn ($event) => $event->getSummaryForDisplay() === BackupDatabaseJob::class);

        $this->assertNotNull($event, 'BackupDatabaseJob zamanlanmamis.');
        $this->assertSame('30 2 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
    }
}
