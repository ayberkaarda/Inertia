<?php

namespace Tests\Feature;

use App\Jobs\BackupDatabaseJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Yedek artefaktlarinin SIFRELENMESI -- ve sifrelenemedigi zaman ne oldugu.
 *
 * ------------------------------------------------------------------------
 * NEDEN
 * ------------------------------------------------------------------------
 * Bir dump, veritabanindaki her satirin duz metin kopyasidir: mesaj govdeleri,
 * parola hash'leri, vault yollari, tum is verisi. Diskte yedi gun durur, bir
 * geri yukleme provasinda bir dizustune kopyalanir, sonra operator onu makine
 * disina tasir. Bu kopyalardan herhangi biri sizintinin ta kendisidir.
 *
 * Koruma ASIMETRIKTIR: is yalnizca PUBLIC anahtari tasir, yazabilir ama
 * cozemez. Simetrik bir sir, yedegin yanindaki `.env`'de durmak zorunda
 * kalirdi -- artefakti okuyabilen yanindaki anahtari da okur ve koruma sadece
 * bir gosteriye donusurdu. APP_KEY de ayni diskte oldugu ve mesaj govdesi
 * sifrelemesine ayrildigi icin bilerek disarida birakildi.
 *
 * ------------------------------------------------------------------------
 * BURADAKI AGIRLIK NEREDE
 * ------------------------------------------------------------------------
 * 1. ANAHTAR YOKKEN DAVRANIS. Sessizce duz metin yazmak yasak; varsayilan
 *    KAPALI DUSMEK (fail closed). Bu bir karar ve config/backup.php'de
 *    gerekcelendirildi -- burada teste baglaniyor, cunku yorumla yazilmis bir
 *    guvenlik kararini bir sonraki refactor sessizce geri alabilir.
 * 2. SAKLAMA DESENI yeni uzantiyla calismaya devam etmeli, ve "yalnizca kendi
 *    urettigini sil" guvencesi BOZULMAMALI. Desen bir literal ile genisledi;
 *    bu testler genislemenin bir gedik acmadigini gosteriyor.
 * 3. GERCEK GIDIS-DONUS. `age` varsa, isin kurdugu komut satiriyla sifrelenip
 *    ozel anahtarla cozulen bir dosya bayt bayt karsilastiriliyor.
 *
 * Tam uctan uca prova (dump -> sifreleme -> cozme -> izole semaya geri
 * yukleme) elle yurutuldu ve e2e/README.md'de belgelendi; test yigini sqlite
 * uzerinde kosuyor (phpunit.xml) ve calisan bir MySQL sunucusu yok.
 *
 * @see \App\Jobs\BackupDatabaseJob
 * @see \Tests\Feature\BackupTest
 */
class BackupEncryptionTest extends TestCase
{
    private const DB = 'inertia';

    private const RECIPIENT = 'age1swfn92jxgzzdewp87spa5xpyk2g8mjs2egcw6ajl03tsalp83fuqx8n3y3';

    /**
     * @var \Illuminate\Contracts\Filesystem\Filesystem
     */
    private $disk;

    /**
     * @var list<string>
     */
    private array $scratch = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = Storage::fake('local');

        config([
            'backup.directory' => 'backups',
            'backup.prefix' => 'neural-link',
            'backup.retention_days' => 7,
            'backup.encryption.recipient' => self::RECIPIENT,
            'backup.encryption.required' => true,
            'backup.encryption.binary' => 'age',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->scratch as $path) {
            @unlink($path);
        }

        $this->scratch = [];

        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // Anahtar yapilandirilmamisken: KAPALI DUS
    // ---------------------------------------------------------------

    /**
     * Karar: alici anahtar yoksa is DUSER, duz metin yazmaz.
     *
     * Ucuncu bir secenek olan "duz metin yaz ama uyar" varsayilan olarak
     * reddedildi: is 02:30'da gozetimsiz kosar ve BASARILI olur; uyari,
     * yanindaki `backup.completed` satirinin golgesinde kalir ve sizintinin
     * yasandigi gun bulunur. Dusmek ise birinci gun kendini duyurur.
     */
    public function test_a_missing_recipient_fails_instead_of_writing_plaintext(): void
    {
        config(['backup.encryption.recipient' => '']);

        $this->expectException(RuntimeException::class);

        (new BackupDatabaseJob)->encryption();
    }

    /**
     * Dusmek ancak DUZELTILEBILIR ise savunulabilir. Hata mesaji, operatorun
     * hangi degiskeni ayarlayacagini, anahtari nasil uretecegini ve bilincli
     * olarak duz metni kabul etmek isterse hangi bayragi kapatacagini
     * soylemek zorunda.
     */
    public function test_the_failure_tells_the_operator_exactly_how_to_fix_it(): void
    {
        config(['backup.encryption.recipient' => '']);

        try {
            (new BackupDatabaseJob)->encryption();

            $this->fail('Alici anahtar yokken is dusmeliydi.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('BACKUP_ENCRYPTION_RECIPIENT', $e->getMessage());
            $this->assertStringContainsString('age-keygen', $e->getMessage());
            $this->assertStringContainsString('BACKUP_ENCRYPTION_REQUIRED', $e->getMessage());
        }
    }

    /**
     * Kacis kapisi var -- ama SESSIZ degil. Kapatildiginda is duz metin yazar
     * ve bunu HER kosumda uyari seviyesinde soyler.
     */
    public function test_opting_out_is_allowed_but_says_so_on_every_single_run(): void
    {
        Log::spy();

        config([
            'backup.encryption.recipient' => '',
            'backup.encryption.required' => false,
        ]);

        $this->assertNull((new BackupDatabaseJob)->encryption());

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []) => $message === 'backup.unencrypted')
            ->once();
    }

    /**
     * `required` yalnizca ALICININ OLMADIGI durumu yonetir. Ayarlanmis bir
     * anahtar her zaman kazanir, aksi halde bayragi kapatmak sessizce
     * sifrelemeyi de kapatirdi.
     */
    public function test_a_configured_recipient_wins_over_the_opt_out_flag(): void
    {
        config(['backup.encryption.required' => false]);

        $plan = (new BackupDatabaseJob)->encryption();

        $this->assertNotNull($plan);
        $this->assertSame(self::RECIPIENT, $plan['recipient']);
        $this->assertSame('age', $plan['binary']);
    }

    /**
     * Kopyala-yapistir bir anahtarin basina/sonuna bosluk almasi bir daktilo
     * hatasidir; is bunu "anahtar yok" diye degil, anahtarin kendisi olarak
     * gormeli.
     */
    public function test_a_recipient_is_trimmed_before_use(): void
    {
        config(['backup.encryption.recipient' => "  \n".self::RECIPIENT."\t "]);

        $plan = (new BackupDatabaseJob)->encryption();

        $this->assertNotNull($plan);
        $this->assertSame(self::RECIPIENT, $plan['recipient']);
    }

    /**
     * Sifreleme on kontrolu, mysql OLMAYAN baglantinin erken cikisindan SONRA
     * gelmeli. Aksi halde sqlite uzerinde kosan tum test yigini -- ve stack'i
     * baslatmamis herkes -- sifreleyecek hicbir sey yokken is dusurmus olurdu.
     */
    public function test_a_non_mysql_connection_still_skips_quietly_with_no_key_configured(): void
    {
        config(['backup.encryption.recipient' => '']);

        $database = (string) DB::connection()->getDatabaseName();

        $expired = $this->write(
            BackupDatabaseJob::filename('db', $database, $this->stamp(10)).'.sql.gz.age'
        );

        (new BackupDatabaseJob)->handle();

        $this->disk->assertMissing($expired);
    }

    // ---------------------------------------------------------------
    // Saklama: yeni uzanti, ayni guvence
    // ---------------------------------------------------------------

    public function test_pattern_accepts_encrypted_names(): void
    {
        $pattern = BackupDatabaseJob::filenamePattern(self::DB);

        $this->assertMatchesRegularExpression($pattern, 'neural-link-db-inertia-2026-08-26_150931.sql.gz.age');
        $this->assertMatchesRegularExpression($pattern, 'neural-link-vault-inertia-2026-08-26_150931.tar.gz.age');
    }

    public function test_prune_deletes_expired_encrypted_artifacts_and_keeps_fresh_ones(): void
    {
        $expiredDump = $this->write($this->artifact('db', $this->stamp(10), 'sql.gz.age'));
        $expiredVault = $this->write($this->artifact('vault', $this->stamp(10), 'tar.gz.age'));
        $freshDump = $this->write($this->artifact('db', $this->stamp(2), 'sql.gz.age'));
        $freshVault = $this->write($this->artifact('vault', $this->stamp(2), 'tar.gz.age'));

        $result = (new BackupDatabaseJob)->prune($this->disk, 'backups', self::DB);

        $this->assertSame(2, $result['deleted']);
        $this->disk->assertMissing($expiredDump);
        $this->disk->assertMissing($expiredVault);
        $this->disk->assertExists($freshDump);
        $this->disk->assertExists($freshVault);
    }

    /**
     * Sifreleme eklenmeden ONCE yazilmis artefaktlar hala bu isin kendi
     * ciktisidir ve hala zamaninda silinmelidir. Deseni `.age` ZORUNLU hale
     * getirmek, o dosyalari sonsuza dek diskte -- duz metin olarak -- birakir,
     * yani en kotu artefakti en uzun sure saklardi.
     */
    public function test_legacy_plaintext_artifacts_are_still_pruned(): void
    {
        $legacy = $this->write($this->artifact('db', $this->stamp(10)));
        $encrypted = $this->write($this->artifact('db', $this->stamp(10), 'sql.gz.age'));

        $result = (new BackupDatabaseJob)->prune($this->disk, 'backups', self::DB);

        $this->assertSame(2, $result['deleted']);
        $this->disk->assertMissing($legacy);
        $this->disk->assertMissing($encrypted);
    }

    /**
     * Sifreleme akisi diskte iki tur gecici dosya birakabilir: duz metin
     * hazirlik dosyasi (`.sql.gz.part`) ve henuz adini almamis sifreli dosya
     * (`.sql.gz.age.part`). Cokmus bir kosumun her iki enkazi da temizlenmeli
     * -- ozellikle duz metin olani.
     */
    public function test_stale_partials_of_both_kinds_are_removed(): void
    {
        $stalePlain = $this->write($this->artifact('db', $this->stamp(2)).'.part');
        $staleCipher = $this->write($this->artifact('db', $this->stamp(2), 'sql.gz.age').'.part');
        $freshCipher = $this->write($this->artifact('db', $this->stamp(0), 'sql.gz.age').'.part');

        (new BackupDatabaseJob)->prune($this->disk, 'backups', self::DB);

        $this->disk->assertMissing($stalePlain);
        $this->disk->assertMissing($staleCipher);
        $this->disk->assertExists($freshCipher);
    }

    /**
     * Desen bir literal kadar genisledi. Genislemenin capalari cozmedigini
     * gostermek, genislemenin kendisinden daha onemli: bu dizin ozel diskte,
     * vault'un yaninda.
     */
    public function test_widening_the_pattern_did_not_widen_what_the_pruner_may_delete(): void
    {
        $foreign = [
            // ".age" bir son ek degil, ara ek: capa hala sonda.
            'neural-link-db-inertia-2020-01-01_000000.sql.gz.age.evil',
            // Baska bir ortamin sifreli yedegi.
            'neural-link-db-otherproject-2020-01-01_000000.sql.gz.age',
            // Basina ek almis.
            'copy-of-neural-link-db-inertia-2020-01-01_000000.sql.gz.age',
            // Sozlukte olmayan kapsam.
            'neural-link-config-inertia-2020-01-01_000000.sql.gz.age',
            // Iki kez sifrelenmis gibi gorunen bir sey: desen tek son ek tanir.
            'neural-link-db-inertia-2020-01-01_000000.sql.gz.age.age',
            // Operatorun elle cozdugu dosya.
            'decrypted-for-restore.sql',
            // Operatorun ozel anahtari: SILINMESI FELAKET OLURDU.
            'age-identity.txt',
        ];

        $paths = array_map(fn (string $file) => $this->write($file), $foreign);

        $mine = $this->write($this->artifact('db', $this->stamp(30), 'sql.gz.age'));

        $result = (new BackupDatabaseJob)->prune($this->disk, 'backups', self::DB);

        $this->assertSame(1, $result['deleted'], 'Pruner yabanci bir dosyaya dokundu.');
        $this->assertSame(count($foreign), $result['ignored_foreign']);
        $this->disk->assertMissing($mine);

        foreach ($paths as $path) {
            $this->disk->assertExists($path);
        }
    }

    // ---------------------------------------------------------------
    // Gercek sifreleme
    // ---------------------------------------------------------------

    /**
     * Isin kurdugu komut satiriyla sifrele, ozel anahtarla coz, bayt bayt
     * karsilastir. Ciktinin "sifreli gorunmesi" yetmez -- geri donmesi gerek,
     * cunku cozulemeyen bir yedek yedek degildir.
     */
    public function test_encrypt_produces_an_age_file_that_the_private_key_can_open(): void
    {
        $this->requireAge();

        [$identity, $recipient] = $this->keypair();

        $plain = $this->scratchFile('plain', str_repeat("secret-message-body\n", 512));
        $cipher = $this->scratchPath('cipher');

        (new BackupDatabaseJob)->encrypt($plain, $cipher, ['binary' => 'age', 'recipient' => $recipient]);

        $bytes = (string) file_get_contents($cipher);

        $this->assertStringStartsWith(BackupDatabaseJob::ENCRYPTION_MARKER, $bytes);
        $this->assertStringNotContainsString('secret-message-body', $bytes);

        $decrypt = new Process(['age', '--decrypt', '--identity', $identity, $cipher]);
        $decrypt->run();

        $this->assertTrue($decrypt->isSuccessful(), 'Cozme basarisiz: '.$decrypt->getErrorOutput());
        $this->assertSame((string) file_get_contents($plain), $decrypt->getOutput());
    }

    /**
     * Yanlis anahtar yanlis anahtardir. Bu, "sifreli gorunuyor" ile "yalnizca
     * o ozel anahtarla acilir" arasindaki farki olcen kontrol.
     */
    public function test_a_different_private_key_cannot_open_the_artifact(): void
    {
        $this->requireAge();

        [, $recipient] = $this->keypair();
        [$otherIdentity] = $this->keypair();

        $plain = $this->scratchFile('plain', 'crown jewels');
        $cipher = $this->scratchPath('cipher');

        (new BackupDatabaseJob)->encrypt($plain, $cipher, ['binary' => 'age', 'recipient' => $recipient]);

        $decrypt = new Process(['age', '--decrypt', '--identity', $otherIdentity, $cipher]);
        $decrypt->run();

        $this->assertFalse($decrypt->isSuccessful(), 'Baska bir ozel anahtar artefakti acabildi.');
    }

    /**
     * On kontrol, mysqldump'tan ONCE kosar. Bozuk bir anahtari milisaniyeler
     * icinde yakalamasinin bedeli bir sureclik; yakalamamasinin bedeli her
     * gece bir dump'in cope gitmesi.
     */
    public function test_the_probe_rejects_a_malformed_recipient_before_any_dump_runs(): void
    {
        $this->requireAge();

        $this->expectException(RuntimeException::class);

        (new BackupDatabaseJob)->probeEncryptor([
            'binary' => 'age',
            'recipient' => 'age1-this-is-not-a-key',
        ]);
    }

    public function test_the_probe_accepts_a_real_recipient(): void
    {
        $this->requireAge();

        [, $recipient] = $this->keypair();

        (new BackupDatabaseJob)->probeEncryptor(['binary' => 'age', 'recipient' => $recipient]);

        $this->addToAssertionCount(1);
    }

    /**
     * Var olmayan bir ikili, sessiz bir "sifreleme atlandi" degil, bir hata
     * olmali.
     */
    public function test_a_missing_encryptor_binary_is_an_error(): void
    {
        $this->expectException(RuntimeException::class);

        (new BackupDatabaseJob)->probeEncryptor([
            'binary' => 'age-that-does-not-exist',
            'recipient' => self::RECIPIENT,
        ]);
    }

    // ---------------------------------------------------------------
    // Yardimcilar
    // ---------------------------------------------------------------

    private function requireAge(): void
    {
        $process = new Process([(string) config('backup.encryption.binary', 'age'), '--version']);
        $process->run();

        if (! $process->isSuccessful()) {
            $this->markTestSkipped('`age` bu makinede yok (imajda var: Dockerfile `base` asamasi).');
        }
    }

    /**
     * @return array{0: string, 1: string} [ozel anahtar dosyasi, public anahtar]
     */
    private function keypair(): array
    {
        $identity = $this->scratchPath('identity');

        $keygen = new Process(['age-keygen', '-o', $identity]);
        $keygen->run();

        if (! $keygen->isSuccessful()) {
            $this->markTestSkipped('`age-keygen` calistirilamadi: '.$keygen->getErrorOutput());
        }

        $recipient = new Process(['age-keygen', '-y', $identity]);
        $recipient->run();

        return [$identity, trim($recipient->getOutput())];
    }

    private function scratchPath(string $label): string
    {
        $path = sys_get_temp_dir().'/neural-link-backup-'.$label.'-'.bin2hex(random_bytes(6));

        $this->scratch[] = $path;

        return $path;
    }

    private function scratchFile(string $label, string $contents): string
    {
        $path = $this->scratchPath($label);

        file_put_contents($path, $contents);

        return $path;
    }

    private function artifact(string $scope, string $stamp, string $ext = 'sql.gz'): string
    {
        return BackupDatabaseJob::filename($scope, self::DB, $stamp).'.'.$ext;
    }

    private function write(string $file): string
    {
        $path = 'backups/'.$file;

        $this->disk->put($path, 'x');

        return $path;
    }

    private function stamp(int $daysAgo): string
    {
        return Carbon::now()->subDays($daysAgo)->format(BackupDatabaseJob::TIMESTAMP_FORMAT);
    }
}
