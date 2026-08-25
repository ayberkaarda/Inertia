<?php

namespace Tests\Feature;

use App\Models\Card;
use App\Models\Sprint;
use App\Models\SprintFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Vault (Dropbox) güvenlik testleri.
 *
 * Kapatılan açık: dosyalar 'public' diskine yazılıyor ve frontend /storage/{path}
 * düz linkini veriyordu. Bu yüzden index()'teki "sadece görevli kullanıcı" filtresi
 * yalnızca LİSTELEMEYİ kısıtlıyor, dosyanın kendisi oturumsuz herkese açık kalıyordu.
 * Artık dosyalar 'local' (private) diske yazılıyor ve indirme auth + yetki kontrollü
 * dropbox.download endpoint'inden geçiyor.
 */
class VaultSecurityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * cards.list_id foreign key'i 'lists' tablosuna bağlı olduğu için testlerde
     * workspace -> board -> list zincirini elle kuruyoruz.
     * (Sprint ve Card modellerinde HasFactory yok, bu yüzden DB::table / ::create.)
     */
    private function seedBoardList(): int
    {
        $owner = User::factory()->create(['role' => 'admin']);

        $workspaceId = DB::table('workspaces')->insertGetId([
            'name' => 'Vault Workspace',
            'slug' => 'vault-workspace-'.uniqid(),
            'owner_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $boardId = DB::table('boards')->insertGetId([
            'workspace_id' => $workspaceId,
            'title' => 'Vault Board',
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

    private function makeSprint(array $attributes = []): Sprint
    {
        return Sprint::create(array_merge([
            'name' => 'Vault Sprint',
            'status' => 'active',
            'end_date' => now()->addWeek()->toDateString(),
            'required_skill' => '',
        ], $attributes));
    }

    private function makeCard(Sprint $sprint, int $listId): Card
    {
        return Card::create([
            'list_id' => $listId,
            'sprint_id' => $sprint->id,
            'title' => 'A mission',
            'description' => '',
            'position' => 0,
            'complexity_level' => 3,
        ]);
    }

    /**
     * Sprint'e "görevli" bir kullanıcı bağlar (index()'teki tasks.users kuralı).
     */
    private function assignUserToSprint(Sprint $sprint, User $user, int $listId): void
    {
        $this->makeCard($sprint, $listId)->users()->attach($user->id);
    }

    /**
     * Private diskte gerçek bir dosya + karşılığı olan sprint_files kaydı üretir.
     */
    private function makeStoredFile(Sprint $sprint, User $uploader, string $originalName = 'battle-plan.pdf'): SprintFile
    {
        $path = 'dropbox/'.$sprint->id.'/'.uniqid().'.pdf';
        Storage::disk('local')->put($path, 'TOP SECRET VAULT CONTENT');

        return SprintFile::create([
            'sprint_id' => $sprint->id,
            'user_id' => $uploader->id,
            'file_name' => $originalName,
            'file_path' => $path,
            'file_type' => 'pdf',
            'file_size' => 24,
        ]);
    }

    // ---------------------------------------------------------------
    // İNDİRME YETKİSİ
    // ---------------------------------------------------------------

    public function test_guest_cannot_download_vault_file(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $file = $this->makeStoredFile($sprint, $member);

        // ASIL AÇIK BUYDU: oturumsuz kullanıcı dosyayı asla alamamalı.
        $this->get("/dropbox/file/{$file->id}/download")->assertRedirect('/login');
    }

    public function test_user_without_a_task_in_the_sprint_cannot_download(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $outsider = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $file = $this->makeStoredFile($sprint, $member);

        $this->actingAs($outsider)
            ->get("/dropbox/file/{$file->id}/download")
            ->assertForbidden();
    }

    public function test_assigned_user_can_download(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $file = $this->makeStoredFile($sprint, $member);

        $response = $this->actingAs($member)->get("/dropbox/file/{$file->id}/download");

        $response->assertOk();
        $response->assertDownload('battle-plan.pdf');
        $this->assertSame('TOP SECRET VAULT CONTENT', $response->streamedContent());
    }

    /**
     * file_name kolonu kullanıcının verdiği ham adı tutuyor; Content-Disposition
     * header'ına ham verilirse header manipüle edilebilir.
     */
    public function test_download_filename_is_sanitized(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $file = $this->makeStoredFile($sprint, $member, "../../etc/pw\r\nX-Injected: 1\"evil.pdf");

        $response = $this->actingAs($member)->get("/dropbox/file/{$file->id}/download");

        $response->assertOk();
        $disposition = $response->headers->get('content-disposition');

        $this->assertStringNotContainsString("\r", $disposition);
        $this->assertStringNotContainsString("\n", $disposition);
        $this->assertStringNotContainsString('/', $disposition);
        $this->assertStringNotContainsString('..', $disposition);
    }

    public function test_download_returns_404_when_the_physical_file_is_missing(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $file = SprintFile::create([
            'sprint_id' => $sprint->id,
            'user_id' => $member->id,
            'file_name' => 'ghost.pdf',
            'file_path' => 'dropbox/'.$sprint->id.'/ghost.pdf',
            'file_type' => 'pdf',
            'file_size' => 0,
        ]);

        $this->actingAs($member)
            ->get("/dropbox/file/{$file->id}/download")
            ->assertNotFound();
    }

    // ---------------------------------------------------------------
    // YÜKLEME: private disk + expired kilidi
    // ---------------------------------------------------------------

    public function test_uploaded_file_lands_on_the_private_disk_not_the_public_one(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $this->actingAs($member)->post("/dropbox/{$sprint->id}", [
            'file' => UploadedFile::fake()->create('mission.pdf', 40, 'application/pdf'),
        ])->assertRedirect();

        $record = SprintFile::where('sprint_id', $sprint->id)->firstOrFail();

        $this->assertStringStartsWith('dropbox/'.$sprint->id.'/', $record->file_path);
        Storage::disk('local')->assertExists($record->file_path);
        Storage::disk('public')->assertMissing($record->file_path);

        // Public disk hiç kullanılmamalı.
        $this->assertEmpty(Storage::disk('public')->allFiles());
    }

    public function test_user_without_a_task_in_the_sprint_cannot_upload(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $outsider = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $this->actingAs($outsider)->post("/dropbox/{$sprint->id}", [
            'file' => UploadedFile::fake()->create('mission.pdf', 40, 'application/pdf'),
        ])->assertForbidden();

        $this->assertDatabaseCount('sprint_files', 0);
        $this->assertEmpty(Storage::disk('local')->allFiles());
    }

    /**
     * Regresyon: expired/completed sprint'e yükleme reddedilmeli (mevcut davranış).
     */
    public function test_upload_to_an_expired_sprint_is_rejected(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint(['status' => 'expired']);
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $this->actingAs($member)->post("/dropbox/{$sprint->id}", [
            'file' => UploadedFile::fake()->create('mission.pdf', 40, 'application/pdf'),
        ])->assertForbidden();

        $this->assertDatabaseCount('sprint_files', 0);
        $this->assertEmpty(Storage::disk('local')->allFiles());
    }

    /**
     * Regresyon: expired sprint'te dosya silme de reddedilmeli.
     */
    public function test_delete_from_an_expired_sprint_is_rejected(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint(['status' => 'expired']);
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $file = $this->makeStoredFile($sprint, $member);

        $this->actingAs($member)
            ->delete("/dropbox/file/{$file->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('sprint_files', ['id' => $file->id]);
        Storage::disk('local')->assertExists($file->file_path);
    }

    /**
     * Silme private diskten yapılmalı (public disk artık hiç kullanılmıyor).
     */
    public function test_uploader_can_delete_and_the_file_leaves_the_private_disk(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $file = $this->makeStoredFile($sprint, $member);

        $this->actingAs($member)
            ->delete("/dropbox/file/{$file->id}")
            ->assertRedirect();

        $this->assertDatabaseMissing('sprint_files', ['id' => $file->id]);
        Storage::disk('local')->assertMissing($file->file_path);
    }

    // ---------------------------------------------------------------
    // config/filesystems.php: local disk 'serve' => true
    // ---------------------------------------------------------------

    /**
     * 'local' diskin serve=true ayarı Laravel'e GET /storage/{path} rotasını
     * (storage.local) kaydettiriyor. Bu rota private diskin köküne bakıyor;
     * imzasız istekleri reddettiğini kanıtlıyoruz, yoksa vault yeniden açılırdı.
     */
    public function test_serve_route_of_the_local_disk_rejects_unsigned_requests(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $file = $this->makeStoredFile($sprint, $member);

        // Oturumsuz
        $guest = $this->get('/storage/'.$file->file_path);
        $this->assertContains($guest->getStatusCode(), [403, 404], 'İmzasız /storage isteği reddedilmeli');

        // Oturumlu ve hatta sprint üyesi olsa bile: imza yoksa geçilmez.
        $member_response = $this->actingAs($member)->get('/storage/'.$file->file_path);
        $this->assertContains($member_response->getStatusCode(), [403, 404], 'İmzasız /storage isteği reddedilmeli');
    }
}
