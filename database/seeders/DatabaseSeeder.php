<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * Uygulamanin calismasi icin gereken TEMEL veri — baska hicbir sey.
 *
 * ------------------------------------------------------------------------
 * NEDEN BU SEEDER ARTIK YIKICI DEGIL
 * ------------------------------------------------------------------------
 * Onceki surumu `Card::truncate()` + `card_user` truncate calistiriyordu ve
 * ardindan 6 adet SAHTE "tamamlanmis + atanmis" kart uretiyordu. Iki ayri
 * hasar:
 *
 *   1. `php artisan db:seed` her ortamda BUTUN kartlari ve butun atamalari
 *      siliyordu. Production'da bir kez calistirilmasi veri kaybi demekti.
 *
 *   2. Faz 3B'de `Card::users()` iliskisine `withTimestamps()` eklendi.
 *      O andan itibaren seeder'in urettigi atamalar DAMGALI oluyor, yani
 *      `ai:export-eval-dataset` bu uydurma satirlari `leakage: "clean"`
 *      olarak, tam yetkili ground truth diye veri setine aliyordu. Sizinti
 *      bayraklari bunu yakalayamaz: veri teknik olarak kusursuz, sadece
 *      gercek degil.
 *
 * Bu yuzden demo/ornek veri ayrildi: bkz. `DemoSeeder`. Bu seeder yalnizca
 * idempotent temel veri kurar (`firstOrCreate`), hicbir satiri silmez ve
 * her ortamda guvenle calisir.
 *
 * @see \Database\Seeders\DemoSeeder — ornek veri, ACIKCA cagrilmadikca calismaz
 * @see \Tests\Feature\SeederSafetyTest
 */
class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public const ADMIN_EMAIL = 'inertia@test.com';

    public function run(): void
    {
        $this->call(SkillSeeder::class);
        $this->call(BadgeSeeder::class);

        // `updateOrCreate` DEGIL: o, seeder'in her kosumunda mevcut admin'in
        // adini/rolunu/PAROLASINI tohum degerlerine geri dondururdu. Yonetici
        // hesabi bir kez kurulur, sonra uygulamaya aittir.
        User::firstOrCreate(
            ['email' => self::ADMIN_EMAIL],
            ['name' => 'Ayberk Arda', 'role' => 'admin', 'password' => bcrypt('159951')]
        );
    }
}
