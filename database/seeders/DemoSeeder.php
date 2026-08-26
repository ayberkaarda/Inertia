<?php

namespace Database\Seeders;

use App\Console\Commands\ExportEvalDatasetCommand;
use App\Models\Board;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Sprint;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Demo/vitrin verisi: grafiklerin bos gorunmemesi icin uydurulmus gecmis.
 *
 * `DatabaseSeeder` bunu CAGIRMAZ. Calistirmak icin acikca istemek gerekir:
 *
 *     php artisan db:seed --class=Database\Seeders\DemoSeeder
 *
 * ------------------------------------------------------------------------
 * BURADAKI KARTLAR "GERCEK" DEGIL — VE BUNU KENDILERI SOYLEMEK ZORUNDA
 * ------------------------------------------------------------------------
 * Uretilen kartlar tamamlanmis + atanmis + (Faz 3B'den beri) DAMGALI. Yani
 * `ai:export-eval-dataset` acisindan kusursuz birer ground truth kaydi gibi
 * gorunurler; sizinti bayraklari uydurma veriyi ayirt edemez cunku sorun
 * verinin tarihlenebilirligi degil, hic yasanmamis olmasi.
 *
 * Bu yuzden her demo kart, adi `ExportEvalDatasetCommand::DEMO_SPRINT_NAME`
 * olan tek bir sprint'e baglanir. Isaret SEMADA DEGIL, VERIDE tasinir:
 * `cards.sprint_id` zaten var (2026_04_19_123605), dolayisiyla yeni bir
 * kolon — yani yeni bir migration — gerekmiyor. Ihracatci o sprint'e bagli
 * kartlari veri setinden cikarir ve kac kaydi cikardigini RAPORLAR.
 *
 * @see \App\Console\Commands\ExportEvalDatasetCommand::DEMO_SPRINT_NAME
 * @see \Tests\Feature\SeederSafetyTest
 */
class DemoSeeder extends Seeder
{
    use WithoutModelEvents;

    public const WORKSPACE_SLUG = 'kultur-uni-projeleri';

    public const CARD_COUNT = 6;

    public function run(): void
    {
        // Demo verisi ürün verisinin arasına karışırsa bir daha ayrılamaz;
        // ustelik asagida silme yapiliyor. Production'da sessizce atlamak
        // yerine PATLIYORUZ: atlamak, veriyi kurdugunu saniyor birakirdi.
        if (app()->isProduction()) {
            throw new RuntimeException(
                'DemoSeeder production ortaminda calistirilamaz: uydurma kayitlar '
                .'urun verisiyle karisir ve AI degerlendirme setini zehirler.'
            );
        }

        $user = User::firstOrCreate(
            ['email' => DatabaseSeeder::ADMIN_EMAIL],
            ['name' => 'Ayberk Arda', 'role' => 'admin', 'password' => bcrypt('159951')]
        );

        $workspace = Workspace::firstOrCreate(
            ['slug' => self::WORKSPACE_SLUG],
            ['name' => 'Kültür Üni Projeleri', 'owner_id' => $user->id]
        );

        $board = Board::firstOrCreate(
            ['workspace_id' => $workspace->id],
            ['title' => 'Yazılım Projesi Panosu']
        );

        $list = BoardList::firstOrCreate(
            ['board_id' => $board->id],
            ['title' => 'Yapılacaklar']
        );

        $sprint = Sprint::firstOrCreate(
            ['name' => ExportEvalDatasetCommand::DEMO_SPRINT_NAME],
            ['status' => 'completed']
        );

        $this->purgePreviousDemoCards((int) $sprint->id);

        for ($i = 1; $i <= self::CARD_COUNT; $i++) {
            // Deterministik: `rand()` yerine indeksten turetiliyor, boylece
            // seeder'i iki kez calistirmak ayni veriyi uretir ve veri setinin
            // byte-esligi (bkz. EvalDatasetExportTest) gurultuye bogulmaz.
            $moment = Carbon::now()->subMonths(self::CARD_COUNT + 1 - $i)->startOfDay();

            $card = Card::create([
                'list_id' => $list->id,
                'sprint_id' => $sprint->id,
                'title' => 'Archived Task System Log #'.$i,
                'description' => 'Historical demo data for efficiency metrics.',
                'complexity_level' => 5 + ($i % 6),
                'estimated_hours' => 15 + $i,
                'actual_hours' => 12 + ($i * 2),
                'is_completed' => true,
            ]);

            // `created_at` fillable degil: `Card::create([... 'created_at' => ...])`
            // sessizce yok sayilir ve butun kartlar "bugun" olurdu. Grafigin
            // 6 aya yayilmasi icin damga ayri bir yazmayla konuyor.
            Card::query()->whereKey($card->id)->update([
                'created_at' => $moment,
                'updated_at' => $moment,
            ]);

            $card->users()->attach($user->id, [
                'created_at' => $moment,
                'updated_at' => $moment,
            ]);
        }
    }

    /**
     * Yalnizca demo sprint'ine bagli kartlari siler.
     *
     * `Card::truncate()` DEGIL: eski seeder butun kartlari ve butun atamalari
     * siliyordu. Silme kapsami demo sprint'iyle sinirli oldugu icin bu seeder
     * gelistirici makinesindeki gercek veriyi de bozmaz; yine de yalnizca
     * yukaridaki production kontrolunden GECTIKTEN sonra calisir.
     */
    private function purgePreviousDemoCards(int $sprintId): void
    {
        /** @var list<int> $cardIds */
        $cardIds = Card::query()->where('sprint_id', $sprintId)->pluck('id')->all();

        if ($cardIds === []) {
            return;
        }

        // Pivot once: `card_user` uzerindeki FK cascade'ine guvenmek yerine
        // acikca siliniyor (sqlite'ta FK zorlamasi acik olmayabilir).
        DB::table('card_user')->whereIn('card_id', $cardIds)->delete();
        Card::query()->whereIn('id', $cardIds)->delete();
    }
}
