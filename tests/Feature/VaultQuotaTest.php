<?php

namespace Tests\Feature;

use App\Models\Card;
use App\Models\Sprint;
use App\Models\SprintFile;
use App\Models\User;
use App\Services\Vault\VaultQuota;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Vault kapasite kontrolü (docs/AUDIT.md C-2).
 *
 * Kapatılan açık: projede hiçbir yerde sum(file_size) yoktu; tek sınır dosya
 * başına 10MB'tı, yani bir sprint'e sınırsız sayıda 10MB'lık dosya girebiliyordu.
 *
 * Testler üç şeyi bağlıyor: sınır GERÇEKTEN reddediyor mu, reddin şekli 500
 * değil anlamlı bir doğrulama hatası mı, ve hesap tek bir DB agregasyonuyla mı
 * yapılıyor (her yüklemede koştuğu için).
 */
class VaultQuotaTest extends TestCase
{
    use RefreshDatabase;

    private function seedBoardList(): int
    {
        $owner = User::factory()->create(['role' => 'admin']);

        $workspaceId = DB::table('workspaces')->insertGetId([
            'name' => 'Quota Workspace',
            'slug' => 'quota-workspace-'.uniqid(),
            'owner_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $boardId = DB::table('boards')->insertGetId([
            'workspace_id' => $workspaceId,
            'title' => 'Quota Board',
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
            'name' => 'Quota Sprint',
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

    private function storeRow(Sprint $sprint, User $uploader, int $bytes): SprintFile
    {
        $path = 'dropbox/'.$sprint->id.'/'.uniqid().'.pdf';
        Storage::disk('local')->put($path, str_repeat('x', min($bytes, 1024)));

        return SprintFile::create([
            'sprint_id' => $sprint->id,
            'user_id' => $uploader->id,
            'file_name' => 'existing.pdf',
            'file_path' => $path,
            'file_type' => 'pdf',
            'file_size' => $bytes,
        ]);
    }

    // ---------------------------------------------------------------
    // SINIR GERÇEKTEN REDDEDİYOR MU?
    // ---------------------------------------------------------------

    public function test_upload_is_rejected_when_it_would_exceed_the_sprint_quota(): void
    {
        Storage::fake('local');
        config(['vault.quota.sprint_bytes' => 60 * 1024]);   // 60 KB
        config(['vault.quota.user_bytes' => 10 * 1024 * 1024]);

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $this->storeRow($sprint, $member, 50 * 1024);        // 50 KB dolu

        $response = $this->actingAs($member)->post("/dropbox/{$sprint->id}", [
            'file' => UploadedFile::fake()->create('mission.pdf', 40, 'application/pdf'),
        ]);

        // 500 DEĞİL: doğrulama hatası olarak geri dönüyor.
        $response->assertStatus(302);
        $response->assertSessionHasErrors('file');

        $this->assertDatabaseCount('sprint_files', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_upload_is_rejected_when_it_would_exceed_the_user_share(): void
    {
        Storage::fake('local');
        config(['vault.quota.sprint_bytes' => 10 * 1024 * 1024]);
        config(['vault.quota.user_bytes' => 60 * 1024]);     // 60 KB kişisel pay

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $mate = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);
        $this->assignUserToSprint($sprint, $mate, $listId);

        // Takım arkadaşının 5MB'ı kişisel payı etkilememeli.
        $this->storeRow($sprint, $mate, 5 * 1024 * 1024);
        $this->storeRow($sprint, $member, 50 * 1024);

        $this->actingAs($member)->post("/dropbox/{$sprint->id}", [
            'file' => UploadedFile::fake()->create('mission.pdf', 40, 'application/pdf'),
        ])->assertStatus(302)->assertSessionHasErrors('file');

        $this->assertDatabaseCount('sprint_files', 2);
    }

    public function test_rejection_message_names_the_limit_and_the_usage(): void
    {
        Storage::fake('local');
        config(['vault.quota.sprint_bytes' => 60 * 1024]);

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);
        $this->storeRow($sprint, $member, 50 * 1024);

        $response = $this->actingAs($member)->post("/dropbox/{$sprint->id}", [
            'file' => UploadedFile::fake()->create('mission.pdf', 40, 'application/pdf'),
        ]);

        $errors = session('errors');
        $this->assertNotNull($errors);
        $message = $errors->first('file');

        $this->assertStringContainsString('vault is full', $message);
        $this->assertStringContainsString('60 KB', $message);   // limit
        $this->assertStringContainsString('50 KB', $message);   // kullanılan
        $this->assertStringContainsString('40 KB', $message);   // gelen dosya
        $response->assertStatus(302);
    }

    public function test_upload_is_accepted_while_it_stays_inside_both_limits(): void
    {
        Storage::fake('local');
        config(['vault.quota.sprint_bytes' => 200 * 1024]);
        config(['vault.quota.user_bytes' => 200 * 1024]);

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);
        $this->storeRow($sprint, $member, 50 * 1024);

        $this->actingAs($member)->post("/dropbox/{$sprint->id}", [
            'file' => UploadedFile::fake()->create('mission.pdf', 40, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseCount('sprint_files', 2);
    }

    /**
     * Kotanın kapsamı sprint; başka bir sprint'in dolu olması bunu etkilememeli.
     */
    public function test_quota_is_scoped_to_one_sprint(): void
    {
        Storage::fake('local');
        config(['vault.quota.sprint_bytes' => 60 * 1024]);
        config(['vault.quota.user_bytes' => 60 * 1024]);

        $listId = $this->seedBoardList();
        $full = $this->makeSprint(['name' => 'Full']);
        $empty = $this->makeSprint(['name' => 'Empty']);
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($full, $member, $listId);
        $this->assignUserToSprint($empty, $member, $listId);

        $this->storeRow($full, $member, 55 * 1024);

        $this->actingAs($member)->post("/dropbox/{$empty->id}", [
            'file' => UploadedFile::fake()->create('mission.pdf', 40, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, SprintFile::where('sprint_id', $empty->id)->count());
    }

    // ---------------------------------------------------------------
    // HESAP: DB AGREGASYONU, TEK SORGU
    // ---------------------------------------------------------------

    public function test_usage_is_produced_by_a_single_aggregate_query(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $mate = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $this->storeRow($sprint, $member, 1000);
        $this->storeRow($sprint, $member, 2000);
        $this->storeRow($sprint, $mate, 4000);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $usage = app(VaultQuota::class)->usage((int) $sprint->getKey(), (int) $member->getKey());

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Kota kontrolü HER yüklemede koşuyor: satırları çekip PHP'de toplamak
        // (N+1) ya da iki ayrı SUM atmak kabul edilmiyor.
        $this->assertCount(1, $queries, 'Kota hesabı tek sorgu olmalı.');
        $this->assertStringContainsString('sum(', strtolower((string) $queries[0]['query']));
        $this->assertStringNotContainsString('select *', strtolower((string) $queries[0]['query']));

        $this->assertSame(7000, $usage['sprint_bytes']);
        $this->assertSame(3000, $usage['user_bytes']);
    }

    /**
     * sprint_files'a dokunan sorgular.
     *
     * Sayım bilerek daraltılmış: /dropbox yanıtındaki TOPLAM sorgu sayısı
     * sprint sayısıyla birlikte artıyor, ama artışın kaynağı vault değil —
     * User::$appends içindeki developer_title/talent_score, serialize edilen
     * her yükleyici için badge sorguları atıyor. Bu, vault'tan önce de var olan
     * ve bu fazın kapsamı dışında kalan ayrı bir N+1 (bkz. docs/PROGRESS.md).
     * Burada ölçülen şey kota agregasyonunun kendisi.
     *
     * @param  array<int, array<string, mixed>>  $log
     * @return list<string>
     */
    private function vaultQueries(array $log): array
    {
        return array_values(array_filter(
            array_map(static fn ($entry) => (string) $entry['query'], $log),
            static fn (string $sql) => str_contains($sql, 'sprint_files'),
        ));
    }

    /**
     * Listeleme ekranı da kullanımı DB'den alıyor (withSum). Sprint sayısı
     * arttıkça vault sorgusu sayısı ARTMAMALI — bu, klasik N+1'in reddi.
     */
    public function test_index_reports_usage_without_a_query_per_sprint(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $member = User::factory()->create(['role' => 'user']);

        $first = $this->makeSprint(['name' => 'One']);
        $this->assignUserToSprint($first, $member, $listId);
        $this->storeRow($first, $member, 1234);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($member)->get('/dropbox')->assertOk();
        $withOneSprint = $this->vaultQueries(DB::getQueryLog());
        DB::disableQueryLog();

        foreach (['Two', 'Three', 'Four'] as $name) {
            $extra = $this->makeSprint(['name' => $name]);
            $this->assignUserToSprint($extra, $member, $listId);
            $this->storeRow($extra, $member, 4321);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->actingAs($member)->get('/dropbox')->assertOk();
        $withFourSprints = $this->vaultQueries(DB::getQueryLog());
        DB::disableQueryLog();

        // İki sorgu bekleniyor ve sprint sayısından bağımsız: (1) sprints
        // listesi — kullanım toplamları iki ilişkili alt sorgu olarak İÇİNDE,
        // (2) dosyaların tek seferlik eager load'u. Sprint başına ek bir toplam
        // sorgusu YOK.
        $this->assertCount(2, $withOneSprint, implode("\n", $withOneSprint));
        $this->assertCount(2, $withFourSprints, implode("\n", $withFourSprints));
        $this->assertStringContainsString('sum(', strtolower($withFourSprints[0]));

        $quota = $response->inertiaProps('quota');

        $this->assertSame(VaultQuota::sprintLimit(), $quota['sprint_bytes']);
        $this->assertSame(VaultQuota::userLimit(), $quota['user_bytes']);

        $one = collect($response->inertiaProps('sprints'))->firstWhere('name', 'One');
        $this->assertSame(1234, (int) $one['vault_used_bytes']);
        $this->assertSame(1234, (int) $one['vault_user_bytes']);
    }

    /**
     * file_size artık BIGINT. Kota bir string kolonun SUM'ına dayansaydı,
     * sayısal olmayan tek bir satır sessizce 0 sayılıp bedava kapasite dağıtırdı.
     */
    public function test_file_size_column_is_numeric_so_the_sum_cannot_be_silently_wrong(): void
    {
        Storage::fake('local');

        $listId = $this->seedBoardList();
        $sprint = $this->makeSprint();
        $member = User::factory()->create(['role' => 'user']);
        $this->assignUserToSprint($sprint, $member, $listId);

        $file = $this->storeRow($sprint, $member, 4096);

        $this->assertIsInt($file->refresh()->file_size);
        $this->assertSame(4096, $file->file_size);
    }
}
