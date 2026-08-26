<?php

namespace Database\Seeders;

use App\Models\Skill;
use Illuminate\Database\Seeder;

/**
 * `skills` tablosu — KANONİK yetenek isimlerinin tek kaynağı.
 *
 * TAKSONOMİNİN İKİ PARÇASI, İKİ FARKLI YERDE (Faz 3D)
 *   - Kanonik isimler burada, `skills` tablosunda yaşar. Ürün verisidir:
 *     kullanıcılar bunlara bağlanır (`user_skill`), kartlar bunları talep
 *     eder (`card_skill`), yönetim ekranı bunları düzenler.
 *   - Eşanlamlılar ("ReactJS" → "react") `ai-engine/data/skill_aliases.yaml`
 *     içinde yaşar. Kod gibi davranır: sürümlenir, incelemeden geçer,
 *     çalışma zamanında DEĞİŞMEZ. Veritabanına konmadı çünkü bir eşanlamlı
 *     tablosu ürün verisi değil, eşleştiricinin sözlüğüdür — canlıda
 *     düzenlenebilir olması, bir kullanıcının yanlışlıkla "java"yı
 *     "javascript"in eşanlamlısı yapıp skorlamayı sessizce bozması demekti.
 *
 * ALAN (`domain`) SÖZLÜĞÜ
 * Aşağıdaki alan adları skill_aliases.yaml'daki `domains` bloğunun
 * sözcükleriyle AYNI olmak zorunda. İki liste ayrıştığında hiçbir şey
 * patlamaz — sadece raporlar birbirini tutmaz, ki bu daha kötüdür.
 *
 * `domain` ile `category` KARIŞTIRILMAMALI: category yeteneğin TÜRÜ
 * ('hard'/'soft'), domain ise ALANI. Soft yeteneklerin mühendislik alanı
 * yoktur ve `domain` onlarda bilinçli olarak null'dır — "bilinmiyor" değil,
 * "yok" anlamında.
 */
class SkillSeeder extends Seeder
{
    /**
     * [ad, category, domain] — domain null ise yeteneğin alanı yoktur.
     *
     * @var list<array{string, string, string|null}>
     */
    private const SKILLS = [
        ['Project Management', 'hard', 'design'],
        ['Communication', 'soft', null],
        ['Problem Solving', 'soft', null],
        ['Teamwork', 'soft', null],
        ['Critical Thinking', 'soft', null],
        ['Creativity', 'soft', null],
        ['Emotional Intelligence', 'soft', null],
        ['Leadership', 'soft', null],
        ['DevOps', 'hard', 'devops'],
        ['Data Science', 'hard', 'data science'],
        ['Mobile Development', 'hard', 'mobile'],
        ['UI/UX Design', 'hard', 'design'],
        ['Cloud Computing', 'hard', 'devops'],
        ['Cybersecurity', 'hard', 'devops'],
        ['Agile Methodology', 'hard', 'design'],
        ['Team Leadership', 'soft', null],
        ['Data Analysis', 'hard', 'data science'],
        ['Time Management', 'soft', null],
        ['Adaptability', 'soft', null],
        ['Machine Learning', 'hard', 'data science'],
    ];

    /**
     * Run the database seeds.
     *
     * `updateOrCreate` ile idempotent: seeder ikinci kez koştuğunda mevcut
     * satırların `domain` alanı da güncellenir, kopya satır oluşmaz.
     */
    public function run(): void
    {
        foreach (self::SKILLS as [$name, $category, $domain]) {
            Skill::updateOrCreate(
                ['name' => $name],
                ['category' => $category, 'domain' => $domain],
            );
        }
    }
}
