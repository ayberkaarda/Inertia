<?php

namespace Tests\Feature;

use App\Models\Card;
use App\Models\Sprint;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * "Kullanıcıya ölçülmemiş şeyi ölçülmüş gibi gösterme" turunun bekçisi.
 *
 * Bu dosyadaki her test, bir metriğin ADININ arkasındaki HESABI kilitliyor.
 * Kırılırsa mesaj şudur: ekranda duran bir sayı, artık ölçtüğünü iddia
 * ettiği şeyi ölçmüyor.
 *
 * Kapsanan üç iddia:
 *   1. Workspaces "AI Health" -> aslında tek bir aritmetik ifade
 *      (complexity ortalamasının 7'den sapması). AI yok; adı Complexity
 *      Balance oldu, anahtarı 'match' -> 'balance'.
 *   2. Dashboard "Actual" verim serisi -> uydurma 4.8 çarpanıydı, yani
 *      "estimated"in sabit 0.96 katı. Kaldırıldı; yerine gerçekten
 *      ölçülebilen "completed" (tamamlanmış kartların aynı birimdeki
 *      hacmi) geçti.
 *   3. Render anındaki Math.random() -> aynı görev her render'da başka
 *      etiket gösteriyordu; deterministik hale getirildi.
 *
 * Ayrıca şema dürüstlüğü: var olmayan kolona cast tanımlanmamalı ve
 * sprint'in sahibi/başlangıcı ifade edilebilmeli.
 */
class MetricHonestyTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------------
    // Kurulum yardımcıları (QueryEfficiencyTest / DashboardCacheTest ile
    // aynı desen: Card ve Sprint için factory yok)
    // ------------------------------------------------------------------

    private function makeSprint(string $status = 'active'): int
    {
        return DB::table('sprints')->insertGetId([
            'name' => 'Honesty Sprint',
            'status' => $status,
            'end_date' => now()->addWeek()->toDateString(),
            'required_skill' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeCard(int $sprintId, string $title, int $complexity, bool $completed = false): Card
    {
        return Card::create([
            'sprint_id' => $sprintId,
            'title' => $title,
            'description' => '',
            'position' => 0,
            'complexity_level' => $complexity,
            'estimated_hours' => 8,
            'is_completed' => $completed,
        ]);
    }

    private function sourceOf(string $relativePath): string
    {
        $path = base_path($relativePath);
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /**
     * Bir i18n paketini diziye çözer. Faz 7'den sonra ekranda görünen
     * metinler JSX'te değil bu paketlerde durduğu için, kaynak üzerinden
     * kurulan iddiaların ikinci yarısı buradan doğrulanmak zorunda.
     *
     * @return array<string, mixed>
     */
    private function localeBundle(string $locale, string $namespace): array
    {
        $relativePath = "resources/js/i18n/locales/{$locale}/{$namespace}.json";
        $decoded = json_decode($this->sourceOf($relativePath), true);

        $this->assertIsArray(
            $decoded,
            "{$relativePath} geçerli bir JSON nesnesine çözülmüyor; çeviri paketi okunamıyor."
        );

        return $decoded;
    }

    /**
     * Satır içi // yorumlarını atar. Kaynak üzerinde "bu çağrı kodda
     * kalmamalı" tipi bir iddia kurarken, o çağrının NEDEN kaldırıldığını
     * anlatan yorumun testi düşürmesini engeller.
     */
    private function withoutLineComments(string $source): string
    {
        return (string) preg_replace('#^\s*//.*$#m', '', $source);
    }

    // ==================================================================
    // 1. Workspaces: "AI Health" AI değildi
    // ==================================================================

    public function test_board_metric_is_not_presented_as_ai(): void
    {
        $sprintId = $this->makeSprint('active');

        // Ortalama complexity 7 -> sapma 0 -> endeks 100
        $this->makeCard($sprintId, 'A', 6);
        $this->makeCard($sprintId, 'B', 8);

        $user = User::factory()->create(['role' => 'user']);
        $response = $this->actingAs($user)->get(route('workspaces.index'));

        $response->assertOk();
        $boards = $response->inertiaProps('dbSprints');

        $this->assertNotEmpty($boards);
        $this->assertArrayNotHasKey(
            'match',
            $boards[0],
            "'match' anahtarı bir eşleştirme yapıldığını ima ediyordu; metrik yalnızca complexity ortalamasından türüyor."
        );
        $this->assertArrayHasKey('balance', $boards[0]);
        $this->assertSame(100, $boards[0]['balance']);
        $this->assertSame(7, $boards[0]['complexity']);
    }

    public function test_board_metric_is_a_pure_function_of_complexity(): void
    {
        $sprintId = $this->makeSprint('active');

        // Ortalama complexity 4 -> |4 - 7| * 10 = 30 -> endeks 70
        $this->makeCard($sprintId, 'A', 3);
        $this->makeCard($sprintId, 'B', 5);

        $user = User::factory()->create(['role' => 'user']);
        $boards = $this->actingAs($user)
            ->get(route('workspaces.index'))
            ->inertiaProps('dbSprints');

        $this->assertSame(4, $boards[0]['complexity']);
        $this->assertSame(70, $boards[0]['balance']);
    }

    public function test_workspaces_screen_does_not_label_the_metric_as_ai(): void
    {
        $source = $this->sourceOf('resources/js/Pages/Workspaces/Index.jsx');

        // Faz 7'den sonra etiket JSX'te değil çeviri paketlerinde duruyor.
        // Bu yüzden "AI Health" yasağı HER İKİ yeri birden kapsamak zorunda:
        // aksi halde ad, bu testin bakmadığı bir çeviri dosyasından sessizce
        // geri sızabilirdi.
        $this->assertStringNotContainsString(
            'AI Health',
            $source,
            "Workspaces/Index.jsx: metrik yeniden 'AI Health' diye etiketlenmiş; hesap yalnızca complexity ortalamasının 7'den sapması, ortada AI yok."
        );

        foreach (['en', 'tr'] as $locale) {
            $this->assertStringNotContainsString(
                'AI Health',
                $this->sourceOf("resources/js/i18n/locales/{$locale}/workspaces.json"),
                "{$locale}/workspaces.json: 'AI Health' etiketi geri gelmiş; metrik yalnızca complexity ortalamasından türüyor."
            );
        }

        // Ekran hâlâ gerçek alanı okuyor, görünen adı da paketten alıyor.
        $this->assertStringContainsString('sprint.balance', $source);
        $this->assertStringContainsString(
            'workspaces:sprints.columns.balance',
            $source,
            'Workspaces/Index.jsx: sütun başlığı artık sprints.columns.balance anahtarından gelmiyor; adın nereden geldiği paket üzerinden doğrulanamaz.'
        );

        // Adın kendisi: paket tarafında.
        $this->assertSame(
            'Complexity Balance',
            data_get($this->localeBundle('en', 'workspaces'), 'sprints.columns.balance'),
            "en/workspaces.json: sprints.columns.balance anahtarı 'Complexity Balance' olmalı."
        );

        $trBalance = data_get($this->localeBundle('tr', 'workspaces'), 'sprints.columns.balance');

        $this->assertIsString(
            $trBalance,
            'tr/workspaces.json: sprints.columns.balance anahtarı yok ya da metin değil.'
        );
        $this->assertNotSame(
            '',
            trim($trBalance),
            'tr/workspaces.json: sprints.columns.balance boş; Türkçe ekranda sütunun adı kalmaz.'
        );
    }

    // ==================================================================
    // 2. Dashboard: uydurma "gerçekleşen" verim serisi
    // ==================================================================

    public function test_efficiency_chart_no_longer_reports_a_fabricated_actual_series(): void
    {
        $sprintId = $this->makeSprint('active');

        $this->makeCard($sprintId, 'done', 10, true);
        $this->makeCard($sprintId, 'open', 2, false);

        $user = User::factory()->create(['role' => 'user']);
        $payload = $this->actingAs($user)->getJson('/api/v1/dashboard')->json('data');

        $rows = $payload['efficiency_data'];
        $this->assertNotEmpty($rows);

        foreach ($rows as $row) {
            $this->assertArrayNotHasKey(
                'actual',
                $row,
                'Ölçülen bir efor kaydı yokken "actual" adında bir seri yayınlanamaz.'
            );
            $this->assertArrayHasKey('estimated', $row);
            $this->assertArrayHasKey('completed', $row);
        }

        $estimated = array_sum(array_column($rows, 'estimated'));
        $completed = array_sum(array_column($rows, 'completed'));

        // (10 + 2) * 5 = 60 planlanan hacim; yalnızca tamamlanan kart 10 * 5 = 50.
        $this->assertSame(60, $estimated);
        $this->assertSame(50, $completed);

        // Asıl kilit: 4.8 çarpanı gitti. Eski davranışta tamamlanan seri
        // 10 * 4.8 = 48 olurdu, yani planlananın hep 0.96'sı.
        $this->assertNotSame(48, $completed);
    }

    public function test_actual_hours_column_is_still_unwritten_so_it_cannot_be_charted(): void
    {
        // Şema tarafında kolon var...
        $this->assertTrue(Schema::hasColumn('cards', 'actual_hours'));

        // ...ama uygulama kodunda onu yazan bir yol yok. Bir kart normal
        // yoldan oluşturulduğunda değer NULL kalır; dolayısıyla grafikte
        // "gerçekleşen" diye gösterilecek bir ölçüm mevcut değildir.
        $sprintId = $this->makeSprint('active');
        $card = $this->makeCard($sprintId, 'measure me', 5, true);

        $this->assertNull($card->fresh()->actual_hours);
    }

    // ==================================================================
    // 3. Render anında rastgelelik
    // ==================================================================

    public function test_dashboard_does_not_shuffle_labels_at_render_time(): void
    {
        $source = $this->withoutLineComments($this->sourceOf('resources/js/Pages/Dashboard.jsx'));

        $this->assertStringNotContainsString(
            'Math.random',
            $source,
            'Render sirasinda Math.random() ayni veriyi her cizimde farkli gosterir ve React reconciliation surecini bosa calistirir.'
        );
    }

    public function test_talent_matrix_ids_remain_deterministic(): void
    {
        $source = $this->withoutLineComments($this->sourceOf('app/Http/Controllers/Api/TalentMatrixController.php'));

        $this->assertStringNotContainsString('rand(', $source);
    }

    // ==================================================================
    // 4. Şema dürüstlüğü
    // ==================================================================

    public function test_card_model_declares_no_cast_for_a_missing_column(): void
    {
        $casts = array_keys((new Card)->getCasts());

        foreach ($casts as $attribute) {
            $this->assertTrue(
                Schema::hasColumn('cards', $attribute),
                "Card modeli var olmayan '$attribute' kolonuna cast tanımlıyor; model şemadan daha zengin görünüyor."
            );
        }
    }

    public function test_sprint_model_declares_no_cast_for_a_missing_column(): void
    {
        $casts = array_keys((new Sprint)->getCasts());

        foreach ($casts as $attribute) {
            $this->assertTrue(
                Schema::hasColumn('sprints', $attribute),
                "Sprint modeli var olmayan '$attribute' kolonuna cast tanımlıyor."
            );
        }
    }

    public function test_sprints_can_express_creator_and_start_date(): void
    {
        $this->assertTrue(Schema::hasColumn('sprints', 'user_id'));
        $this->assertTrue(Schema::hasColumn('sprints', 'start_date'));
    }

    public function test_sprint_dates_are_cast_but_serialize_unchanged(): void
    {
        $sprintId = $this->makeSprint('active');
        $sprint = Sprint::findOrFail($sprintId);

        $this->assertInstanceOf(Carbon::class, $sprint->end_date);

        // Gövde şekli korunuyor: React ekranları bu kolonu doğrudan basıyor
        // ve <input type="date"> value'suna veriyor, ISO-8601 damgası orayı bozar.
        $this->assertSame(
            now()->addWeek()->toDateString(),
            $sprint->toArray()['end_date']
        );
    }

    public function test_creating_a_sprint_records_who_opened_it(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post('/sprints', [
            'name' => 'Owned Sprint',
            'end_date' => now()->addWeek()->toDateString(),
            'required_skill' => 'php',
        ])->assertRedirect();

        $sprint = Sprint::where('name', 'Owned Sprint')->firstOrFail();

        $this->assertSame($admin->id, $sprint->user_id);
        $this->assertTrue($sprint->creator->is($admin));
    }

    public function test_legacy_sprints_keep_a_null_creator_because_no_backfill_was_invented(): void
    {
        $sprintId = $this->makeSprint('active'); // user_id yazılmadan eklendi
        $sprint = Sprint::findOrFail($sprintId);

        $this->assertNull($sprint->user_id);
        $this->assertNull($sprint->creator);
    }
}
