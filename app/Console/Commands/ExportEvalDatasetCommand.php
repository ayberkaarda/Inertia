<?php

namespace App\Console\Commands;

use App\Models\Badge;
use App\Models\Card;
use App\Models\Skill;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Geçmiş atamalardan bir "ground truth" değerlendirme seti üretir.
 *
 * NE ÜRETİYOR: tamamlanmış her kart için, o kartı gerçekten alan kişi
 * (`card_user`) ve atama anındaki ADAY HAVUZUNUN yetenek profilleri. Öneri
 * motoru bu havuza bakıp gerçek atananı kaçıncı sıraya koyduğu üzerinden
 * ölçülür (`ai-engine/eval/run_eval.py`).
 *
 * ------------------------------------------------------------------------
 * VERİ SIZINTISI (leakage) — bu sınıfın VAR OLMA sebebi
 * ------------------------------------------------------------------------
 * `App\Actions\Tasks\JoinTaskAction`: kullanıcı bir göreve katıldığında o
 * görevin sprint'inin gerektirdiği yetenekler kullanıcıya OTOMATİK veriliyor
 * (`SkillProgressionService::grantStarterSkills`). Yani bir kullanıcının
 * profilindeki yetenek, atamaya sebep değil atamanın SONUCU olabilir.
 * Nedensellik ters. Böyle bir profil üzerinde "motor doğru kişiyi buldu mu"
 * diye ölçmek, cevabı soru kâğıdına yazıp sınav yapmaktır: metrik yapay
 * olarak yüksek çıkar ve hiçbir şey kanıtlamaz.
 *
 * AZALTMA: `user_skill` pivotunda artık `created_at` yazılıyor
 * (`User::skills()` üzerindeki `withTimestamps()`). Atama tarihinden SONRA
 * eklenmiş yetenekler anlık görüntüden çıkarılır.
 *
 * KISIT: bu damga sonradan eklendi ve geriye dönük üretilemez. Damgası NULL
 * olan satırlarda sızıntı AYIRT EDİLEMEZ. Aynı şekilde `card_user` pivotu
 * hiç damgalanmıyor (`Card::users()` ilişkisinde `withTimestamps()` yok),
 * yani ATAMA TARİHİ de bilinmiyor olabilir — o durumda karşılaştıracak bir
 * tarih bile yoktur.
 *
 * KARAR: böyle kayıtlar DIŞLANMAZ, `leakage: "unknown"` olarak İŞARETLENİR
 * ve gerekçesi (`leakage_reasons`) dosyaya yazılır. Sessizce atmak, veri
 * setinin neden boş olduğunu da beraberinde siler; işaretlemek kısıtı
 * çıktının kendisinde görünür kılar. Metrik tarafı (`run_eval.py`) bu
 * kayıtları VARSAYILAN OLARAK SKORLAMAZ; skorlatmak için açık bir bayrak
 * gerekir ve o zaman çıktının her satırı "CONTAMINATED" damgası taşır.
 *
 * ------------------------------------------------------------------------
 * TEKRARLANABİLİRLİK
 * ------------------------------------------------------------------------
 * Aynı veritabanı → byte-eş dosya. Bunun için: çıktıda hiçbir duvar saati
 * değeri (üretim zamanı vb.) YOK, bütün koleksiyonlar id'ye göre sıralanıyor
 * ve anahtar sırası sabit. Dosya bir diff'te okunabilsin diye pretty-print.
 */
class ExportEvalDatasetCommand extends Command
{
    /**
     * `ai-engine/eval/dataset.py` bu sürümü okur ve uyuşmazsa reddeder.
     */
    public const SCHEMA_VERSION = 1;

    public const DEFAULT_OUTPUT = 'ai-engine/eval/data/ground_truth.json';

    /** Atama tarihi bilinmiyor: `card_user` pivotu damgalanmıyor. */
    public const REASON_NO_ASSIGNMENT_DATE = 'assignment_date_missing';

    /** Havuzdaki bir yetenek satırının `created_at`'i NULL: tarihlenemiyor. */
    public const REASON_NO_SKILL_TIMESTAMP = 'skill_created_at_missing';

    /** Havuzdaki bir rozet satırının `created_at`'i NULL: tarihlenemiyor. */
    public const REASON_NO_BADGE_TIMESTAMP = 'badge_created_at_missing';

    protected $signature = 'ai:export-eval-dataset
        {--output= : Yazilacak dosya yolu (varsayilan: '.self::DEFAULT_OUTPUT.')}
        {--stdout : Dosyaya yazmak yerine JSON ciktisini stdout a bas}';

    protected $description = 'Gecmis atamalardan AI oneri motoru icin ground-truth degerlendirme seti uretir';

    public function handle(): int
    {
        $records = $this->records();
        $counts = $this->counts($records);

        $payload = [
            'schema_version' => self::SCHEMA_VERSION,
            'source' => 'real',
            'note' => $this->note($records),
            'counts' => $counts,
            'records' => $records,
        ];

        $json = json_encode(
            $payload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        if ($json === false) {
            $this->components->error('Veri seti JSON e cevrilemedi: '.json_last_error_msg());

            return self::FAILURE;
        }

        $json .= "\n";

        if ($this->option('stdout')) {
            $this->output->write($json);

            return self::SUCCESS;
        }

        $path = $this->resolveOutputPath();
        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0o775, true) && ! is_dir($directory)) {
            $this->components->error("Dizin olusturulamadi: {$directory}");

            return self::FAILURE;
        }

        file_put_contents($path, $json);

        $this->components->info("Veri seti yazildi: {$path}");
        $this->components->twoColumnDetail('kayit', (string) $counts['records']);
        $this->components->twoColumnDetail('sizintisiz (clean)', (string) $counts['clean']);
        $this->components->twoColumnDetail('sizinti bilinmiyor', (string) $counts['leakage_unknown']);
        $this->components->twoColumnDetail('aday havuzu (kullanici)', (string) $counts['candidate_pool']);

        if ($counts['records'] === 0) {
            $this->components->warn(
                'Tamamlanmis + atanmis kart YOK. Bos bir veri seti hicbir metrigi '
                .'desteklemez. Bu bir VERI BULGUSUDUR; sentetik fixture ile '
                .'degistirilip gercek sonuc gibi raporlanmamalidir.'
            );
        } elseif ($counts['clean'] === 0) {
            $this->components->warn(
                'Hicbir kayitta sizinti elenemedi (damgalar NULL). run_eval.py bu '
                .'kayitlari varsayilan olarak skorlamaz.'
            );
        }

        return self::SUCCESS;
    }

    /**
     * Tamamlanmış ve en az bir kişiye atanmış her kart için bir kayıt.
     *
     * Bir kartın birden fazla atananı olabilir (`card_user` çoka-çok). Her
     * (kart, kullanıcı) çifti AYRI bir kayıt olur: metrik "tek doğru cevap"
     * varsayıyor ve iki atananı tek kayıtta birleştirmek o varsayımı bozardı.
     *
     * @return list<array<string, mixed>>
     */
    private function records(): array
    {
        /** @var EloquentCollection<int, Card> $cards */
        $cards = Card::query()
            ->where('is_completed', true)
            ->with(['requiredSkills' => fn ($query) => $query->orderBy('skills.id')])
            ->orderBy('id')
            ->get();

        if ($cards->isEmpty()) {
            return [];
        }

        $assignments = $this->assignments($cards->modelKeys());

        if ($assignments === []) {
            return [];
        }

        $users = $this->users();
        $records = [];

        foreach ($cards as $card) {
            foreach ($assignments[(int) $card->id] ?? [] as $userId => $assignedAt) {
                /** @var User|null $assignee */
                $assignee = $users->get($userId);

                if ($assignee === null) {
                    // Atanan kullanıcı silinmiş: doğru cevabı olmayan bir kayıt
                    // metrikte yalnızca gürültü olurdu.
                    continue;
                }

                $records[] = $this->record($card, (int) $userId, $assignedAt, $users);
            }
        }

        return $records;
    }

    /**
     * `card_user` pivotu → kart => (kullanıcı => atama tarihi).
     *
     * NEDEN HAM SORGU: `Card::users()` ilişkisinde `withTimestamps()` yok,
     * dolayısıyla uygulama bu tabloya `created_at` HİÇ yazmıyor — kolon
     * şemada var ama pratikte hep NULL kalıyor. Eloquent ilişkisi üzerinden
     * okunsa alan hiç görünmezdi; ham sorgu, değer varsa (elle ya da ileride
     * ilişki düzeltilerek doldurulmuşsa) onu alır, yoksa NULL olarak
     * GÖRÜNÜR kılar ve kayıt işaretlenir. İlişkiyi düzeltmek `app/Models/**`
     * sahibinin işi; burada yalnızca teşhis edilip raporlanıyor.
     *
     * @param  array<int, mixed>  $cardIds
     * @return array<int, array<int, CarbonInterface|null>>
     */
    private function assignments(array $cardIds): array
    {
        $rows = DB::table('card_user')
            ->select(['card_id', 'user_id', 'created_at'])
            ->whereIn('card_id', $cardIds)
            ->orderBy('card_id')
            ->orderBy('user_id')
            ->get();

        $assignments = [];

        foreach ($rows as $row) {
            $assignments[(int) $row->card_id][(int) $row->user_id] = $this->moment($row->created_at);
        }

        return $assignments;
    }

    /**
     * Aday havuzu: bütün kullanıcılar, yetenek ve rozetleri önceden yüklü.
     *
     * @return EloquentCollection<int, User>
     */
    private function users(): EloquentCollection
    {
        /** @var EloquentCollection<int, User> $users */
        $users = User::query()
            ->with([
                'skills' => fn ($query) => $query->orderBy('skills.id'),
                'badges' => fn ($query) => $query->orderBy('badges.id'),
            ])
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        return $users;
    }

    /**
     * @param  EloquentCollection<int, User>  $users
     * @return array<string, mixed>
     */
    private function record(
        Card $card,
        int $assignedUserId,
        ?CarbonInterface $assignedAt,
        EloquentCollection $users
    ): array {
        $reasons = [];

        if ($assignedAt === null) {
            $reasons[] = self::REASON_NO_ASSIGNMENT_DATE;
        }

        $candidates = [];
        $caveats = [];

        foreach ($users as $user) {
            /** @var User $user */
            if ($this->joinedAfter($user, $assignedAt)) {
                // Atama anında henüz kaydı olmayan biri aday olamazdı.
                continue;
            }

            if ($assignedAt !== null && $user->created_at === null) {
                // Havuza girip girmemesi gerektiği bilinemiyor. Yön muhafazakâr:
                // kişi havuzda KALIR, yani metrik olsa olsa aşağı çeker.
                // Sızıntı değil, bu yüzden `leakage`'i kirletmiyor.
                $caveats[] = 'user_created_at_missing';
            }

            [$candidate, $candidateReasons] = $this->candidate($user, $assignedAt);
            $candidates[] = $candidate;
            $reasons = array_merge($reasons, $candidateReasons);
        }

        $reasons = array_values(array_unique($reasons));
        sort($reasons);

        $caveats = array_values(array_unique($caveats));
        sort($caveats);

        return [
            'card_id' => (int) $card->id,
            'title' => (string) $card->title,
            // Motor `description` üzerinden skorluyor; boşsa başlık tek sinyal.
            'description' => (string) ($card->description ?: $card->title),
            'complexity_level' => $this->intOrNull($card->complexity_level),
            'required_skills' => $card->requiredSkills
                ->map(fn (Skill $skill): array => [
                    'skill_id' => (int) $skill->id,
                    'name' => (string) $skill->name,
                    'min_required_level' => $this->intOrNull(data_get($skill, 'pivot.min_required_level')),
                ])
                ->values()
                ->all(),
            'assigned_user_id' => $assignedUserId,
            'assignment_date' => $this->iso($assignedAt),
            'leakage' => $reasons === [] ? 'clean' : 'unknown',
            'leakage_reasons' => $reasons,
            'pool_caveats' => $caveats,
            'candidates' => $candidates,
        ];
    }

    /**
     * Bir kullanıcının atama anındaki profili.
     *
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function candidate(User $user, ?CarbonInterface $assignedAt): array
    {
        $reasons = [];
        $skills = [];

        foreach ($user->skills as $skill) {
            /** @var Skill $skill */
            $acquiredAt = $this->moment(data_get($skill, 'pivot.created_at'));

            if ($acquiredAt === null) {
                // Tarihlenemeyen satır: ATILMAZ (aksi halde profil sistematik
                // olarak eksik çıkar ve motor haksız yere kötü görünür),
                // kaydın tamamı işaretlenir.
                $reasons[] = self::REASON_NO_SKILL_TIMESTAMP;
            } elseif ($assignedAt !== null && $acquiredAt->greaterThan($assignedAt)) {
                // SIZINTI: atamadan SONRA edinilmiş. Anlık görüntüden çıkar.
                continue;
            }

            $skills[] = [
                'id' => (int) $skill->id,
                'name' => (string) $skill->name,
                'proficiency_level' => $this->intOrNull(data_get($skill, 'pivot.proficiency_level')),
                'expires_at' => $this->iso(data_get($skill, 'pivot.expires_at')),
                'tasks_completed' => $this->intOrNull(data_get($skill, 'pivot.tasks_completed')) ?? 0,
            ];
        }

        $badges = [];

        foreach ($user->badges as $badge) {
            /** @var Badge $badge */
            $earnedAt = $this->moment(data_get($badge, 'pivot.created_at'));

            if ($earnedAt === null) {
                $reasons[] = self::REASON_NO_BADGE_TIMESTAMP;
            } elseif ($assignedAt !== null && $earnedAt->greaterThan($assignedAt)) {
                continue;
            }

            $badges[] = [
                'name' => (string) $badge->name,
                'expires_at' => $this->iso(data_get($badge, 'pivot.expires_at')),
            ];
        }

        return [[
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'skills' => $skills,
            'badges' => $badges,
        ], $reasons];
    }

    private function joinedAfter(User $user, ?CarbonInterface $assignedAt): bool
    {
        if ($assignedAt === null || $user->created_at === null) {
            return false;
        }

        return $user->created_at->greaterThan($assignedAt);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array<string, int>
     */
    private function counts(array $records): array
    {
        $clean = 0;

        foreach ($records as $record) {
            if (($record['leakage'] ?? null) === 'clean') {
                $clean++;
            }
        }

        return [
            'records' => count($records),
            'clean' => $clean,
            'leakage_unknown' => count($records) - $clean,
            'candidate_pool' => User::query()->count(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function note(array $records): string
    {
        if ($records === []) {
            return 'Bu veritabaninda tamamlanmis ve atanmis kart yok; veri seti bos. '
                .'Bos bir set hicbir metrigi desteklemez.';
        }

        return 'Gercek veritabanindan uretildi. leakage="unknown" isaretli kayitlarda '
            .'yetenek profili atamanin SONUCU olabilir (JoinTaskAction otomatik yetenek '
            .'veriyor) ve damgalar NULL oldugu icin ayirt edilemiyor; run_eval.py bu '
            .'kayitlari varsayilan olarak skorlamaz.';
    }

    private function resolveOutputPath(): string
    {
        $output = $this->option('output');

        if (is_string($output) && $output !== '') {
            return $output;
        }

        return base_path(self::DEFAULT_OUTPUT);
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * Ham bir damgayı karşılaştırılabilir bir ana çevirir.
     *
     * Tarihler ISO STRING olarak DEĞİL, Carbon olarak karşılaştırılıyor.
     * "2026-06-01T09:00:00+03:00" metinsel olarak "2026-06-01T08:00:00+00:00"
     * değerinden büyük görünür ama aslında ondan ÖNCEDİR; bir sözlük
     * karşılaştırması, saat dilimi ofsetleri karıştığı anda sızıntı elemesini
     * sessizce yanlış yöne çevirirdi.
     */
    private function moment(mixed $value): ?CarbonInterface
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof CarbonInterface) {
            return $value;
        }

        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        try {
            return Carbon::parse((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function iso(mixed $value): ?string
    {
        return $this->moment($value)?->toIso8601String();
    }
}
