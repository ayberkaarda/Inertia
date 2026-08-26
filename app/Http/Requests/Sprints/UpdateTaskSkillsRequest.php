<?php

namespace App\Http\Requests\Sprints;

use App\Services\Gamification\SkillProgressionService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Kart başına yetenek / asgari seviye küratörlüğünün girdisi (Faz 9, madde 4).
 *
 * ÜST SINIR NEREDEN GELİYOR: `SkillProgressionService::MAX_PROFICIENCY_LEVEL`.
 * Sayı buraya KOPYALANMADI, çünkü kullanıcı seviyesinin tavanı orada tanımlı
 * ve gereken seviye o tavanın üstüne çıkarsa istenen şey tanım gereği
 * ulaşılamaz olurdu: `Card::calculateMatchScore()` içindeki
 * `min(1, $userLevel / $minRequired)` oranı hiçbir kullanıcı için 1'e
 * ulaşamaz, motorun `proficiency_fit` bileşeni de aynı şekilde tavanlanır.
 *
 * ALT SINIR 1: `card_skill.min_required_level` NOT NULL bir integer ve 0
 * "seviye şartı yok" demek olurdu — o durumun ifadesi yeteneği listeden
 * çıkarmaktır, 0 yazmak değil.
 *
 * BOŞ DİZİ MEŞRUDUR (`present|array`, `required` DEĞİL): "bu görevin özel bir
 * yetenek şartı yok" gerçek bir küratörlük kararıdır ve tüm yetenekleri
 * kaldırmanın tek yolu odur.
 */
class UpdateTaskSkillsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'skills' => 'present|array|max:50',
            'skills.*.skill_id' => 'required|integer|distinct|exists:skills,id',
            'skills.*.min_required_level' => 'required|integer|min:1|max:'.SkillProgressionService::MAX_PROFICIENCY_LEVEL,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'skills.*.skill_id.distinct' => 'Bir yetenek aynı görevde iki kez listelenemez.',
        ];
    }

    /**
     * skill_id => min_required_level.
     *
     * `distinct` kuralı sayesinde anahtar çakışması olamaz; yine de dizi
     * anahtarlaması, aynı yeteneğin iki kez gelmesi hâlinde sessizce ikinci
     * satırı geçerli kılan bir davranış üretmiyor — doğrulama önce reddediyor.
     *
     * @return array<int, int>
     */
    public function skillLevels(): array
    {
        $levels = [];

        /** @var array<int, array{skill_id: int|string, min_required_level: int|string}> $rows */
        $rows = (array) $this->validated('skills', []);

        foreach ($rows as $row) {
            $levels[(int) $row['skill_id']] = (int) $row['min_required_level'];
        }

        return $levels;
    }
}
