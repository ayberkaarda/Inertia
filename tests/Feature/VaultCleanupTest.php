<?php

namespace Tests\Feature;

use App\Jobs\SweepOrphanVaultFilesJob;
use App\Models\Card;
use App\Models\Sprint;
use App\Models\SprintFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Vault fiziksel dosya temizliği ve yetim taraması (docs/AUDIT.md C-4).
 *
 * Kapatılan açık: sprint silinince sprint_files satırları cascade ile gidiyor
 * ama diskteki baytlar kalıyordu.
 *
 * Bu dosyanın en önemli testi test_database_cascade_fires_no_model_events:
 * SprintVaultObserver'ın neden var olduğunu KANITLAYAN ölçüm o. Cascade model
 * olayı üretseydi SprintFileObserver yeterdi ve o sınıf gereksiz olurdu.
 */
class VaultCleanupTest extends TestCase
{
    use RefreshDatabase;

    private function seedBoardList(): int
    {
        $owner = User::factory()->create(['role' => 'admin']);

        $workspaceId = DB::table('workspaces')->insertGetId([
            'name' => 'Cleanup Workspace',
            'slug' => 'cleanup-workspace-'.uniqid(),
            'owner_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $boardId = DB::table('boards')->insertGetId([
            'workspace_id' => $workspaceId,
            'title' => 'Cleanup Board',
            'color' => '#ffffff',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('lists')->insertGetId([
            'board_id' => $boardId,
            'title' => 'Backlog',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeSprint(array $attributes = []): Sprint
    {
        return Sprint::create(array_merge([
            'name' => 'Cleanup Sprint',
            'status' => 'active',
            'end_date' => now()->addWeek()->toDateString(),
            'required_skill' => '',
        ], $attributes));
    }

    private function assignUserToSprint(Sprint $sprint, User $user, int $listId): void
    {
        Card::create([
            'list_id' => $listId,
            'sprint_id' => $sprint->id,
            'title' => 'A mission',
            'description' => '',
            'position' => 0,
            'complexity_level' => 3,
        ])->users()->attach($user->id);
    }

    private function makeStoredFile(Sprint $sprint, User $uploader): SprintFile
    {
        $path = 'dropbox/'.$sprint->id.'/'.uniqid().'.pdf';
        Storage::disk('local')->put($path, 'VAULT CONTENT');

        return SprintFile::create([
            'sprint_id' => $sprint->id,
            'user_id' => $uploader->id,
            'file_name' => 'plan.pdf',
            'file_path' => $path,
            'file_type' => 'pdf',
            'file_size' => 13,
        ]);
    }

    // ---------------------------------------------------------------
    // TEK DOSYA SİLME
    // ---------------------------------------------------------------

    /**
     * Fiziksel silme artık controller'da değil, model olayında. Yani
     * controller'dan geçmeyen bir silme de baytları arkada bırakmıyor.
     */
    public function test_physical_file_goes_away_even_when_deleted_outside_the_controller(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);
        $file = $this->makeStoredFile($sprint, $member);
        $path = $file->file_path;

        $file->delete();

        Storage::disk('local')->assertMissing($path);
    }

    // ---------------------------------------------------------------
    // ÖLÇÜM: CASCADE DELETE MODEL OLAYI ÜRETİYOR MU?
    // ---------------------------------------------------------------

    /**
     * sprint_files.sprint_id cascadeOnDelete. Sprint silindiğinde alt satırlar
     * VERİTABANI tarafından siliniyor; Eloquent bunu görmüyor.
     *
     * Bu test o iddiayı sabitliyor. Bir gün cascade kalkar da Eloquent olayları
     * tetiklenmeye başlarsa burası kırmızıya döner ve SprintVaultObserver'ın
     * gerekçesi yeniden değerlendirilir.
     */
    public function test_database_cascade_fires_no_sprint_file_model_events(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);
        $file = $this->makeStoredFile($sprint, $member);

        $fired = [];
        SprintFile::deleting(function () use (&$fired): void {
            $fired[] = 'deleting';
        });
        SprintFile::deleted(function () use (&$fired): void {
            $fired[] = 'deleted';
        });

        $this->assertDatabaseHas('sprint_files', ['id' => $file->id]);

        $sprint->delete();

        // Satır gitti...
        $this->assertDatabaseMissing('sprint_files', ['id' => $file->id]);
        // ...ama tek bir model olayı bile tetiklenmedi.
        $this->assertSame([], $fired, 'Cascade DELETE Eloquent olayı üretmemeli (ölçüm).');
    }

    // ---------------------------------------------------------------
    // ÇÖZÜM: EBEVEYN (SPRINT) OLAYINDAN TEMİZLİK
    // ---------------------------------------------------------------

    public function test_deleting_a_sprint_reclaims_its_vault_directory(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);
        $first = $this->makeStoredFile($sprint, $member);
        $second = $this->makeStoredFile($sprint, $member);

        $sprint->delete();

        Storage::disk('local')->assertMissing($first->file_path);
        Storage::disk('local')->assertMissing($second->file_path);
        $this->assertEmpty(Storage::disk('local')->allFiles('dropbox'));
    }

    public function test_deleting_a_sprint_leaves_other_sprints_untouched(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $doomed = $this->makeSprint(['name' => 'Doomed']);
        $survivor = $this->makeSprint(['name' => 'Survivor']);
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($doomed, $member, $listId);
        $this->assignUserToSprint($survivor, $member, $listId);

        $doomedFile = $this->makeStoredFile($doomed, $member);
        $survivingFile = $this->makeStoredFile($survivor, $member);

        $doomed->delete();

        Storage::disk('local')->assertMissing($doomedFile->file_path);
        Storage::disk('local')->assertExists($survivingFile->file_path);
        $this->assertDatabaseHas('sprint_files', ['id' => $survivingFile->id]);
    }

    // ---------------------------------------------------------------
    // YETİM TARAYICI
    // ---------------------------------------------------------------

    /**
     * VARSAYILAN KURU ÇALIŞMA. Bu testin kırmızıya dönmesi, zamanlanmış işin
     * sessizce dosya silmeye başladığı anlamına gelir.
     */
    public function test_sweeper_reports_but_does_not_delete_by_default(): void
    {
        Storage::fake('local');

        Storage::disk('local')->put('dropbox/9/orphan.pdf', 'NOBODY OWNS ME');

        // Yükleme yarışını taklit etmeyelim: dosyayı bekleme penceresinin
        // ötesine taşımak için saati ileri alıyoruz.
        $this->travel(2)->hours();

        dispatch_sync(new SweepOrphanVaultFilesJob);

        Storage::disk('local')->assertExists('dropbox/9/orphan.pdf');
    }

    public function test_sweeper_deletes_only_when_explicitly_asked(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);
        $tracked = $this->makeStoredFile($sprint, $member);

        Storage::disk('local')->put('dropbox/9/orphan.pdf', 'NOBODY OWNS ME');

        $this->travel(2)->hours();

        dispatch_sync(new SweepOrphanVaultFilesJob(delete: true));

        Storage::disk('local')->assertMissing('dropbox/9/orphan.pdf');
        // Kayıtlı dosyaya DOKUNULMAMALI — yanlış eşleşme veri kaybı demek.
        Storage::disk('local')->assertExists($tracked->file_path);
        $this->assertDatabaseHas('sprint_files', ['id' => $tracked->id]);
    }

    /**
     * Yükleme diske ÖNCE yazıyor, sprint_files satırını SONRA. O pencerede koşan
     * bir tarayıcı sağlam bir yüklemeyi yetim sanardı.
     */
    public function test_sweeper_spares_files_that_are_younger_than_the_grace_period(): void
    {
        Storage::fake('local');

        Storage::disk('local')->put('dropbox/9/just-uploaded.pdf', 'IN FLIGHT');

        // Saat ilerletilmiyor: dosya bekleme penceresinin içinde.
        dispatch_sync(new SweepOrphanVaultFilesJob(delete: true));

        Storage::disk('local')->assertExists('dropbox/9/just-uploaded.pdf');
    }

    public function test_sweeper_is_a_no_op_when_the_vault_directory_does_not_exist(): void
    {
        Storage::fake('local');

        dispatch_sync(new SweepOrphanVaultFilesJob(delete: true));

        $this->assertEmpty(Storage::disk('local')->allFiles());
    }
}
