<?php

namespace Tests\Feature;

use App\Models\Card;
use App\Models\Sprint;
use App\Models\SprintFile;
use App\Models\User;
use App\Models\VaultAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Vault denetim izi (docs/AUDIT.md C-3).
 *
 * Kapatılan açık: yükleme/silme için hiçbir kayıt yoktu. Tek iz sprint_files
 * satırının kendisiydi ve silme onu da yok ediyordu — yani en çok soruşturmayı
 * hak eden olay, kendi delilini de siliyordu.
 *
 * Buradaki asıl iddia tek cümle: DENETİM KAYDI, ANLATTIĞI ŞEYDEN UZUN YAŞAR.
 */
class VaultAuditTest extends TestCase
{
    use RefreshDatabase;

    /**
     * cards.list_id foreign key'i 'lists' tablosuna bağlı olduğu için
     * workspace -> board -> list zincirini elle kuruyoruz (VaultSecurityTest
     * ile aynı desen).
     */
    private function seedBoardList(): int
    {
        $owner = User::factory()->create(['role' => 'admin']);

        $workspaceId = DB::table('workspaces')->insertGetId([
            'name' => 'Audit Workspace',
            'slug' => 'audit-workspace-'.uniqid(),
            'owner_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $boardId = DB::table('boards')->insertGetId([
            'workspace_id' => $workspaceId,
            'title' => 'Audit Board',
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
            'name' => 'Audit Sprint',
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

    private function makeStoredFile(Sprint $sprint, User $uploader, string $originalName = 'plan.pdf'): SprintFile
    {
        $path = 'dropbox/'.$sprint->id.'/'.uniqid().'.pdf';
        Storage::disk('local')->put($path, 'VAULT CONTENT');

        return SprintFile::create([
            'sprint_id' => $sprint->id,
            'user_id' => $uploader->id,
            'file_name' => $originalName,
            'file_path' => $path,
            'file_type' => 'pdf',
            'file_size' => 13,
        ]);
    }

    // ---------------------------------------------------------------
    // YAZILIYOR MU?
    // ---------------------------------------------------------------

    public function test_upload_is_recorded_with_actor_sprint_and_request_context(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user', 'name' => 'Vault Member']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $this->actingAs($member)->post("/dropbox/{$sprint->id}", [
            'file' => UploadedFile::fake()->create('mission.pdf', 40, 'application/pdf'),
        ])->assertRedirect();

        $record = SprintFile::where('sprint_id', $sprint->id)->firstOrFail();
        $log = VaultAuditLog::where('action', VaultAuditLog::ACTION_UPLOAD)->firstOrFail();

        $this->assertSame($member->id, $log->user_id);
        $this->assertSame('Vault Member', $log->user_name);
        $this->assertSame($sprint->id, $log->sprint_id);
        $this->assertSame($record->id, $log->sprint_file_id);
        $this->assertSame('mission.pdf', $log->file_name);
        $this->assertSame($record->file_path, $log->file_path);
        $this->assertSame(40 * 1024, $log->file_size);
        $this->assertNotNull($log->ip_address);
        $this->assertNotNull($log->created_at);
    }

    /**
     * İndirme loglanıyor. Karar gerekçesi config/vault.php'de: yükleme ve silme
     * "kim koydu" sorusunu yanıtlıyor ama veriyi kimin OKUDUĞUNU yanıtlamıyor,
     * oysa bu kasanın asıl tehdit modeli sızdırma.
     */
    public function test_download_is_recorded_when_logging_reads_is_enabled(): void
    {
        Storage::fake('local');
        config(['vault.audit.log_downloads' => true]);

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);
        $file = $this->makeStoredFile($sprint, $member);

        $this->actingAs($member)->get("/dropbox/file/{$file->id}/download")->assertOk();

        $this->assertDatabaseHas('vault_audit_logs', [
            'action' => VaultAuditLog::ACTION_DOWNLOAD,
            'sprint_file_id' => $file->id,
            'user_id' => $member->id,
        ]);
    }

    public function test_download_logging_can_be_switched_off(): void
    {
        Storage::fake('local');
        config(['vault.audit.log_downloads' => false]);

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);
        $file = $this->makeStoredFile($sprint, $member);

        $this->actingAs($member)->get("/dropbox/file/{$file->id}/download")->assertOk();

        $this->assertDatabaseCount('vault_audit_logs', 0);
    }

    /**
     * Reddedilen bir indirme "kim neyi ALDI" sorusunun cevabı değildir;
     * log yalnızca gerçekten teslim edilen dosyayı kaydetmeli.
     */
    public function test_a_forbidden_download_is_not_recorded_as_a_read(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $outsider = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);
        $file = $this->makeStoredFile($sprint, $member);

        $this->actingAs($outsider)->get("/dropbox/file/{$file->id}/download")->assertForbidden();

        $this->assertDatabaseCount('vault_audit_logs', 0);
    }

    // ---------------------------------------------------------------
    // ASIL İDDİA: KAYIT, ANLATTIĞI ŞEYDEN UZUN YAŞAR
    // ---------------------------------------------------------------

    public function test_delete_record_outlives_the_file_it_describes(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user', 'name' => 'Deleter']);
        $this->assignUserToSprint($sprint, $member, $listId);
        $file = $this->makeStoredFile($sprint, $member, 'secret-plan.pdf');
        $fileId = $file->id;

        $this->actingAs($member)->delete("/dropbox/file/{$fileId}")->assertRedirect();

        $this->assertDatabaseMissing('sprint_files', ['id' => $fileId]);

        $log = VaultAuditLog::where('action', VaultAuditLog::ACTION_DELETE)->firstOrFail();

        // sprint_file_id nullOnDelete: işaretçi düşüyor AMA satır ve içindeki
        // anlık görüntü duruyor. Cascade seçilseydi bu satır da yok olurdu.
        $this->assertNull($log->sprint_file_id);
        $this->assertSame('secret-plan.pdf', $log->file_name);
        $this->assertSame($member->id, $log->user_id);
        $this->assertSame('Deleter', $log->user_name);
        $this->assertSame($sprint->id, $log->sprint_id);
    }

    /**
     * Sprint silinince sprint_files satırları VERİTABANI cascade'i ile gidiyor ve
     * hiçbir model olayı üretmiyor (ölçüm: VaultCleanupTest). Denetim izi bu yolu
     * da görmeli, yoksa "bir sprint silindi, içindeki dosyalara ne oldu" sorusu
     * cevapsız kalır.
     */
    public function test_sprint_deletion_records_every_cascaded_file(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $sprintId = $sprint->id;
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);
        $this->makeStoredFile($sprint, $member, 'one.pdf');
        $this->makeStoredFile($sprint, $member, 'two.pdf');

        $this->actingAs($member);
        $sprint->delete();

        $logs = VaultAuditLog::where('action', VaultAuditLog::ACTION_DELETE)->get();

        $this->assertCount(2, $logs);
        $this->assertEqualsCanonicalizing(['one.pdf', 'two.pdf'], $logs->pluck('file_name')->all());
        // sprint_id de nullOnDelete; kaydı hâlâ okunabilir kılan şey denormalize
        // edilmiş dosya adı.
        $this->assertTrue($logs->every(fn ($log) => $log->sprint_id === null));
        $this->assertDatabaseMissing('sprints', ['id' => $sprintId]);
    }

    public function test_record_outlives_the_actor_account(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user', 'name' => 'Gone Soon']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $this->actingAs($member)->post("/dropbox/{$sprint->id}", [
            'file' => UploadedFile::fake()->create('mission.pdf', 40, 'application/pdf'),
        ])->assertRedirect();

        $member->delete();

        $log = VaultAuditLog::where('action', VaultAuditLog::ACTION_UPLOAD)->firstOrFail();

        $this->assertNull($log->user_id);
        $this->assertSame('Gone Soon', $log->user_name);
        $this->assertSame('mission.pdf', $log->file_name);
    }

    // ---------------------------------------------------------------
    // LOG YAZIMI ASIL İŞLEMİ BOZMAMALI
    // ---------------------------------------------------------------

    /**
     * Denetim yazımı bir yan etki; patlarsa kullanıcının yüklemesi başarısız
     * OLMAMALI. (DashboardCache::flush ile aynı karar: report() edip yut.)
     */
    public function test_a_broken_audit_write_does_not_fail_the_upload(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);

        // Denetim tablosunu ortadan kaldırarak yazımı garantili patlatıyoruz.
        Schema::drop('vault_audit_logs');

        $this->actingAs($member)->post("/dropbox/{$sprint->id}", [
            'file' => UploadedFile::fake()->create('mission.pdf', 40, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $record = SprintFile::where('sprint_id', $sprint->id)->firstOrFail();
        Storage::disk('local')->assertExists($record->file_path);
    }

    public function test_a_broken_audit_write_does_not_fail_the_delete(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);
        $file = $this->makeStoredFile($sprint, $member);

        Schema::drop('vault_audit_logs');

        $this->actingAs($member)->delete("/dropbox/file/{$file->id}")->assertRedirect();

        $this->assertDatabaseMissing('sprint_files', ['id' => $file->id]);
        Storage::disk('local')->assertMissing($file->file_path);
    }
}
