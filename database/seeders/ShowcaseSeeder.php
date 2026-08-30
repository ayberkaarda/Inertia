<?php

namespace Database\Seeders;

use App\Console\Commands\ExportEvalDatasetCommand;
use App\Models\Badge;
use App\Models\Card;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\SprintFile;
use App\Models\User;
use App\Services\Sprints\SprintStatus;
use App\Services\Vault\VaultStorage;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * README ekran görüntüleri için VİTRİN verisi.
 *
 * Bugünkü dev veritabanı vitrini taşıyamıyor: `user_skill` 0 satır (Talent
 * Matrix boş), tek sprint `completed` (sprint panosunun üç kolonlu akışı
 * gösterilemiyor) ve `sprint_files` 0 (Vault boş). Bu seeder yalnızca bu
 * boşluğu dolduruyor.
 *
 * `DatabaseSeeder` bunu ÇAĞIRMAZ. Çalıştırmak için açıkça istemek gerekir:
 *
 *     php artisan db:seed --class="Database\Seeders\ShowcaseSeeder"
 *
 * ------------------------------------------------------------------------
 * MUTLAK DEĞİŞMEZ — `ai:export-eval-dataset` ground truth'unu ZEHİRLEME
 * ------------------------------------------------------------------------
 * İhracatçı ground truth'u TEK bir kapıdan alıyor: `Card::where('is_completed',
 * true)` (ExportEvalDatasetCommand::records(), app/Console/Commands/
 * ExportEvalDatasetCommand.php:210) ve oradan `card_user` atamalarını okuyor.
 * `DemoSeeder`'ın kartları sprint ADI birebir eşitliğiyle (`DEMO_SPRINT_NAME`)
 * dışlanıyor; bu seeder'in sprint'i gerçekçi bir ad taşıdığı için
 * (bkz. self::SPRINT_NAME) o korumadan YARARLANAMAZ — dışlanmaz.
 *
 * Kural bu yüzden tek ve basit: **`is_completed = true` olan HİÇBİR vitrin
 * kartının `card_user` satırı olamaz.**
 *   - todo / in_progress kartlar: atanabilir VE atanmalı (avatarlar
 *     görünsün) — `is_completed = false` oldukları için ihracatçı zaten
 *     onları görmez.
 *   - done kartlar: ASLA atanmaz. `Card::booted()` `status === 'done'` ile
 *     `is_completed === true`'yu iki yönlü senkronluyor (app/Models/Card.php),
 *     yani done bir kart zorunlu olarak completed'dır; atanırsa uydurma bir
 *     ground truth kaydı doğar — Faz 6.5'te tam olarak bu hata kapatılmıştı.
 *
 * TEK KASITLI SAPMA — `WithoutModelEvents` KULLANILMIYOR: `DemoSeeder` bu
 * trait'i kullanıyor (`Model::withoutEvents()` ile run() sarmalanıyor, bkz.
 * Illuminate\Database\Seeder::__invoke). Kartlar burada `status` alanıyla
 * oluşturuluyor ve `is_completed` / `completed_at`'in senkronu bilerek
 * Card::booted()'daki 'saving' kancasına bırakılıyor; WithoutModelEvents o
 * kancayı susturur ve status ile is_completed'i birbirinden koparırdı — üç
 * kolonlu panonun (todo/in_progress/done) doğru görünmesi tam olarak bu
 * kancaya bağlı.
 *
 * `run()`'un SONUNDA bu değişmez programatik olarak doğrulanıyor
 * (assertNoCompletedCardIsAssigned); ihlalde RuntimeException fırlatılıyor.
 *
 * Idempotent: sprint `name`'e göre `updateOrCreate`; yeniden koşumda önce
 * SADECE bu sprint'in kartları/pivotları/vault dosyaları temizlenir
 * (`DemoSeeder::purgePreviousDemoCards` deseni — truncate YOK). Kullanıcı /
 * yetenek / rozet pivotları zaten `sync()` ile idempotent.
 * Deterministik: rand()/faker YOK, veri sabit listelerden ve kullanıcı
 * id sırasından (index) türetiliyor.
 *
 * @see \App\Console\Commands\ExportEvalDatasetCommand
 * @see \Database\Seeders\DemoSeeder
 * @see \Tests\Feature\SeederSafetyTest
 */
class ShowcaseSeeder extends Seeder
{
    public const SPRINT_NAME = 'Sprint 12 — Realtime & Vault Sertlestirme';

    private const BACKEND = 'elif.kaya@example.test';

    private const FRONTEND = 'deniz.yilmaz@example.test';

    private const DATA = 'mert.aydin@example.test';

    private const OBSERVER = 'zeynep.arslan@example.test';

    private const ADMIN_KEY = '__admin__';

    /**
     * [email, name, role] — @example.test: gercek bir adrese benzemesin.
     *
     * @var list<array{string,string,string}>
     */
    private const NEW_USERS = [
        [self::BACKEND, 'Elif Kaya', 'user'],
        [self::FRONTEND, 'Deniz Yılmaz', 'user'],
        [self::DATA, 'Mert Aydın', 'user'],
        [self::OBSERVER, 'Zeynep Arslan', 'observer'],
    ];

    /**
     * Yeni kullanıcıların yetenek profilleri: her biri farklı bir ağırlığa
     * sahip olsun ki Talent Matrix anlamlı görünsün (backend / frontend /
     * data / genel-yönetim).
     *
     * @var array<string, array<string, int>>
     */
    private const SKILL_PROFILES = [
        self::BACKEND => [
            'DevOps' => 8, 'Cloud Computing' => 8, 'Cybersecurity' => 7,
            'Data Analysis' => 5, 'Problem Solving' => 7, 'Critical Thinking' => 6,
        ],
        self::FRONTEND => [
            'UI/UX Design' => 9, 'Mobile Development' => 7, 'Agile Methodology' => 6,
            'Creativity' => 8, 'Communication' => 7, 'Adaptability' => 6,
        ],
        self::DATA => [
            'Data Science' => 9, 'Machine Learning' => 8, 'Data Analysis' => 9,
            'Critical Thinking' => 6, 'Problem Solving' => 6,
        ],
        self::OBSERVER => [
            'Project Management' => 7, 'Team Leadership' => 8, 'Communication' => 8,
            'Time Management' => 7, 'Emotional Intelligence' => 6, 'Leadership' => 7,
            'Adaptability' => 5,
        ],
    ];

    /**
     * Yeni kullanıcı listesinde OLMAYAN her kullanıcıya (mevcut admin dahil)
     * id sırasına göre döngüsel uygulanan profiller — rand() yerine index.
     *
     * @var list<array<string, int>>
     */
    private const ROTATING_SKILL_PROFILES = [
        ['DevOps' => 6, 'Cloud Computing' => 5, 'Problem Solving' => 5, 'Teamwork' => 5],
        ['Data Analysis' => 6, 'Critical Thinking' => 5, 'Time Management' => 5, 'Adaptability' => 4],
        ['Leadership' => 7, 'Team Leadership' => 6, 'Communication' => 6, 'Agile Methodology' => 5, 'Project Management' => 5],
    ];

    /**
     * @var array<string, list<string>>
     */
    private const BADGE_PROFILES = [
        self::BACKEND => ['Laravel', 'PHP', 'C#'],
        self::FRONTEND => ['React', 'CSS', 'HTML5'],
        self::DATA => ['Javascript', 'Java'],
    ];

    /**
     * Sprint panosunun 9-11 kartı: todo/in_progress/done üçüne dağılmış,
     * done'lar azınlıkta. `assignees` boşsa hiç atama yapılmaz; done
     * kartlarda BOŞ OLMAK ZORUNDADIR (bkz. assertNoCompletedCardIsAssigned).
     *
     * @var list<array{title:string,description:string,complexity:int,hours:int,status:string,skills:array<string,int>,assignees:list<string>}>
     */
    private const CARDS = [
        [
            'title' => 'Gerçek zamanlı bildirim kanalını Reverb\'e taşı',
            'description' => 'Laravel Echo + Reverb üzerinden bildirim yayınını canlıya al, eski polling yolunu kaldır.',
            'complexity' => 6, 'hours' => 12, 'status' => Card::STATUS_DONE,
            'skills' => ['Cloud Computing' => 4, 'DevOps' => 4],
            'assignees' => [],
        ],
        [
            'title' => 'Vault indirme uç noktasına oran sınırlama ekle',
            'description' => 'dropbox.download rotasına dakikada 30 istek sınırı ekle ve 429 mesajını doğrula.',
            'complexity' => 5, 'hours' => 8, 'status' => Card::STATUS_DONE,
            'skills' => ['Cybersecurity' => 5],
            'assignees' => [],
        ],
        [
            'title' => 'Kasa dosya boyutu doğrulamasını sıkılaştır',
            'description' => 'Sprint ve kullanıcı bazlı vault kotalarını uçtan uca test et.',
            'complexity' => 4, 'hours' => 6, 'status' => Card::STATUS_IN_PROGRESS,
            'skills' => ['Cybersecurity' => 3, 'Problem Solving' => 3],
            'assignees' => [self::BACKEND],
        ],
        [
            'title' => 'Yetenek matrisi API uç noktasını optimize et',
            'description' => 'TalentMatrixController sorgularındaki N+1 riskini gider.',
            'complexity' => 5, 'hours' => 10, 'status' => Card::STATUS_IN_PROGRESS,
            'skills' => ['Data Analysis' => 4],
            'assignees' => [self::DATA],
        ],
        [
            'title' => 'Sprint panosu sürükle-bırak animasyonlarını iyileştir',
            'description' => 'Kart taşıma geçişlerine yumuşak animasyon ekle.',
            'complexity' => 3, 'hours' => 5, 'status' => Card::STATUS_IN_PROGRESS,
            'skills' => ['UI/UX Design' => 4],
            'assignees' => [self::FRONTEND],
        ],
        [
            'title' => 'AI öneri kartı bileşenini yeniden tasarla',
            'description' => 'Öneri skorunu ve gerekçesini kart üzerinde daha okunur göster.',
            'complexity' => 4, 'hours' => 7, 'status' => Card::STATUS_IN_PROGRESS,
            'skills' => ['UI/UX Design' => 5, 'Creativity' => 4],
            'assignees' => [self::FRONTEND, self::DATA],
        ],
        [
            'title' => 'Kullanıcı yetenek çürümesi job\'ını test et',
            'description' => 'ApplySkillDecayJob için sınır durum testleri yaz.',
            'complexity' => 3, 'hours' => 4, 'status' => Card::STATUS_TODO,
            'skills' => ['Data Science' => 3],
            'assignees' => [self::DATA],
        ],
        [
            'title' => 'Mobil görünüm için sprint panosu duyarlı tasarımı',
            'description' => 'Üç kolonlu panoyu dar ekranlarda yatay kaydırmaya çevir.',
            'complexity' => 4, 'hours' => 6, 'status' => Card::STATUS_TODO,
            'skills' => ['Mobile Development' => 4],
            'assignees' => [self::FRONTEND],
        ],
        [
            'title' => 'Rozet süresi dolma bildirimlerini ekle',
            'description' => 'expires_at yaklaşan rozetler için kullanıcıya bildirim gönder.',
            'complexity' => 2, 'hours' => 3, 'status' => Card::STATUS_TODO,
            'skills' => ['Communication' => 2],
            'assignees' => [self::ADMIN_KEY],
        ],
        [
            'title' => 'Denetim log dışa aktarma özelliği',
            'description' => 'VaultAuditLog kayıtlarını CSV olarak dışa aktar.',
            'complexity' => 5, 'hours' => 8, 'status' => Card::STATUS_TODO,
            'skills' => ['Data Analysis' => 5, 'Cloud Computing' => 3],
            'assignees' => [self::BACKEND],
        ],
    ];

    /**
     * Vitrin sohbetleri: admin ile 3 vitrin kullanicisi arasinda, sprintteki
     * gercek kartlara atifta bulunan 2-3 konusma. `/inbox` ekran goruntusu
     * "No active conversations" / "0 active" gostermesin diye eklendi.
     *
     * `from` => 'admin' | bir NEW_USERS anahtari (ornegin self::BACKEND).
     * Mesajlar dizide YAZILDIGI SIRAYLA damgalanir (bkz. createShowcaseChats).
     *
     * @var list<array{peer:string,messages:list<array{from:string,text:string}>}>
     */
    private const CONVERSATIONS = [
        [
            'peer' => self::BACKEND,
            'messages' => [
                ['from' => 'admin', 'text' => '"Kasa dosya boyutu doğrulamasını sıkılaştır" kartı nasıl gidiyor Elif?'],
                ['from' => self::BACKEND, 'text' => 'Sprint ve kullanıcı kota testlerini bitirdim, oran sınırlama tarafını kontrol ediyorum.'],
                ['from' => 'admin', 'text' => '"Denetim log dışa aktarma özelliği" kartını da sana atadım, sırada o var.'],
                ['from' => self::BACKEND, 'text' => 'Gördüm, VaultAuditLog için CSV taslağını bugün çıkarırım.'],
                ['from' => 'admin', 'text' => 'Upload/download/delete üç action tipini de kapsasın, audit tablosunu tam yansıtalım.'],
                ['from' => self::BACKEND, 'text' => 'Tamam, üç action da CSV satırlarında ayrı ayrı görünecek şekilde hazırlıyorum.'],
            ],
        ],
        [
            'peer' => self::FRONTEND,
            'messages' => [
                ['from' => 'admin', 'text' => '"AI öneri kartı bileşenini yeniden tasarla" için üç varyant hazırladığını gördüm, hangisini öneriyorsun?'],
                ['from' => self::FRONTEND, 'text' => 'İkinci varyant daha okunur, skor barını kartın üstünde gösteriyor.'],
                ['from' => 'admin', 'text' => 'O zaman onunla devam edelim. "Mobil görünüm için sprint panosu duyarlı tasarımı" da sırada değil mi?'],
                ['from' => self::FRONTEND, 'text' => 'Evet, üç kolonlu panoyu dar ekranlarda yatay kaydırmaya çeviriyorum.'],
                ['from' => 'admin', 'text' => 'Vault notlarını da paylaşmıştın, teşekkürler.'],
                ['from' => self::FRONTEND, 'text' => 'Rica ederim, tasarim-notlari.md dosyasına ekledim.'],
                ['from' => 'admin', 'text' => 'Harika, bu hafta demo edebiliriz.'],
            ],
        ],
        [
            'peer' => self::DATA,
            'messages' => [
                ['from' => 'admin', 'text' => '"Yetenek matrisi API uç noktasını optimize et" kartında N+1 sorununu bulabildin mi?'],
                ['from' => self::DATA, 'text' => 'Evet, requiredSkills ilişkisi eager load edilmiyordu, düzelttim.'],
                ['from' => 'admin', 'text' => "\"Kullanıcı yetenek çürümesi job'ını test et\" kartındaki testler nasıl gidiyor?"],
                ['from' => self::DATA, 'text' => 'Sınır durumlarını yazıyorum, expires_at NULL olan satırlar için ayrı senaryo ekledim.'],
                ['from' => 'admin', 'text' => 'Güzel, AI öneri kartı için de veri lazım olacak, Deniz ile konuş.'],
                ['from' => self::DATA, 'text' => 'Tamam, bugün onunla senkron oluruz.'],
            ],
        ],
    ];

    public function run(): void
    {
        // Demo verisi urun verisinin arasina karisirsa bir daha ayrilamaz;
        // ustelik asagida (yalnizca KENDI kapsamiyla sinirli) silme yapiliyor.
        // Production'da sessizce atlamak yerine PATLIYORUZ.
        if (app()->isProduction()) {
            throw new RuntimeException(
                'ShowcaseSeeder production ortaminda calistirilamaz: vitrin verisi '
                .'urun verisiyle karisir ve AI degerlendirme veri setini zehirler.'
            );
        }

        $admin = User::firstOrCreate(
            ['email' => DatabaseSeeder::ADMIN_EMAIL],
            ['name' => 'Ayberk Arda', 'role' => 'admin', 'password' => bcrypt('159951')]
        );

        $named = $this->ensureNamedUsers();
        $this->assignSkillProfiles($named);
        $this->assignBadges($named, $admin);

        $sprint = $this->ensureSprint($admin);
        $this->purgePreviousShowcaseCards((int) $sprint->id);
        $this->purgePreviousShowcaseFiles((int) $sprint->id);

        $this->createCards($sprint, $admin, $named);
        $this->createVaultFiles($sprint, $admin, $named);
        $this->createShowcaseChats($admin, $named);

        $this->assertNoCompletedCardIsAssigned();
    }

    /**
     * @return array<string, User>
     */
    private function ensureNamedUsers(): array
    {
        $users = [];

        foreach (self::NEW_USERS as [$email, $name, $role]) {
            $users[$email] = User::firstOrCreate(
                ['email' => $email],
                ['name' => $name, 'role' => $role, 'password' => bcrypt('showcase-123')]
            );
        }

        return $users;
    }

    /**
     * @param  array<string, User>  $named
     */
    private function assignSkillProfiles(array $named): void
    {
        foreach ($named as $email => $user) {
            $this->syncSkills($user, self::SKILL_PROFILES[$email]);
        }

        // Yeni kullanicilar disindaki HERKESE (mevcut admin dahil) id sirasina
        // gore dondurulen bir profil verilir; boylece Talent Matrix mevcut
        // 3 kullaniciyi da bos birakmaz. rand() yok: sira, id'den turetiliyor.
        $others = User::query()
            ->whereNotIn('email', array_keys($named))
            ->orderBy('id')
            ->get();

        foreach ($others->values() as $index => $user) {
            /** @var User $user */
            $profile = self::ROTATING_SKILL_PROFILES[$index % count(self::ROTATING_SKILL_PROFILES)];
            $this->syncSkills($user, $profile);
        }
    }

    /**
     * @param  array<string, int>  $levels
     */
    private function syncSkills(User $user, array $levels): void
    {
        $sync = [];

        foreach ($levels as $name => $level) {
            $skill = Skill::query()->where('name', $name)->first();

            if ($skill === null) {
                throw new RuntimeException(
                    "ShowcaseSeeder: '{$name}' adinda bir Skill bulunamadi. Once SkillSeeder calistirilmali."
                );
            }

            $sync[$skill->id] = ['proficiency_level' => $level];
        }

        $user->skills()->sync($sync);
    }

    /**
     * @param  array<string, User>  $named
     */
    private function assignBadges(array $named, User $admin): void
    {
        foreach (self::BADGE_PROFILES as $email => $badgeNames) {
            $this->syncBadges($named[$email], $badgeNames);
        }

        $this->syncBadges($admin, ['Laravel', 'React']);
    }

    /**
     * @param  list<string>  $names
     */
    private function syncBadges(User $user, array $names): void
    {
        $sync = [];

        foreach ($names as $i => $name) {
            $badge = Badge::query()->where('name', $name)->first();

            if ($badge === null) {
                throw new RuntimeException(
                    "ShowcaseSeeder: '{$name}' adinda bir Badge bulunamadi. Once BadgeSeeder calistirilmali."
                );
            }

            $sync[$badge->id] = [
                // Deterministik: rozet basina index'ten turetilen sabit ofset.
                'last_earned_at' => Carbon::now()->subMonths(2 + $i),
                'expires_at' => Carbon::now()->addMonths(6),
            ];
        }

        $user->badges()->sync($sync);
    }

    private function ensureSprint(User $admin): Sprint
    {
        return Sprint::updateOrCreate(
            ['name' => self::SPRINT_NAME],
            [
                'user_id' => $admin->id,
                'status' => SprintStatus::ACTIVE,
                'start_date' => Carbon::now()->subDays(14)->toDateString(),
                'end_date' => Carbon::now()->addDays(7)->toDateString(),
                'required_skill' => 'DevOps, UI/UX Design, Data Analysis',
            ]
        );
    }

    /**
     * Yalnizca bu vitrin sprint'ine bagli kartlari (ve onlarin card_user /
     * card_skill pivotlarini) siler. `Card::truncate()` DEGIL — DemoSeeder'in
     * `purgePreviousDemoCards` deseniyle ayni: kapsam tek sprint'le sinirli,
     * gelistirici makinesindeki baska hicbir veriye dokunmaz.
     */
    private function purgePreviousShowcaseCards(int $sprintId): void
    {
        /** @var list<int> $cardIds */
        $cardIds = Card::query()->where('sprint_id', $sprintId)->pluck('id')->all();

        if ($cardIds === []) {
            return;
        }

        DB::table('card_user')->whereIn('card_id', $cardIds)->delete();
        DB::table('card_skill')->whereIn('card_id', $cardIds)->delete();
        Card::query()->whereIn('id', $cardIds)->delete();
    }

    /**
     * Bu sprint'e bagli onceki vitrin dosyalarini siler. Model uzerinden
     * teker teker silinir (mass delete DEGIL): SprintFileObserver yalnizca
     * Eloquent'in `deleting`/`deleted` olaylarini dinliyor ve fiziksel
     * bayt'i tam da bu olaylar uzerinden geri aliyor; toplu bir DB silmesi
     * diskte artik (orphan) dosya birakirdi.
     */
    private function purgePreviousShowcaseFiles(int $sprintId): void
    {
        SprintFile::query()
            ->where('sprint_id', $sprintId)
            ->get()
            ->each(fn (SprintFile $file) => $file->delete());
    }

    /**
     * @param  array<string, User>  $named
     */
    private function createCards(Sprint $sprint, User $admin, array $named): void
    {
        $usersByKey = $named + [self::ADMIN_KEY => $admin];

        foreach (self::CARDS as $index => $def) {
            // `status` ile olusturuluyor; is_completed/completed_at senkronu
            // Card::booted()'daki 'saving' kancasina BILEREK birakiliyor
            // (bkz. sinif docblock'u — WithoutModelEvents KULLANILMIYOR).
            $card = Card::create([
                'sprint_id' => $sprint->id,
                'user_id' => $admin->id,
                'title' => $def['title'],
                'description' => $def['description'],
                'position' => $index,
                'complexity_level' => $def['complexity'],
                'estimated_hours' => $def['hours'],
                'status' => $def['status'],
            ]);

            $skillSync = [];

            foreach ($def['skills'] as $name => $level) {
                $skill = Skill::query()->where('name', $name)->first();

                if ($skill === null) {
                    throw new RuntimeException(
                        "ShowcaseSeeder: '{$name}' adinda bir Skill bulunamadi. Once SkillSeeder calistirilmali."
                    );
                }

                $skillSync[$skill->id] = ['min_required_level' => $level];
            }

            $card->requiredSkills()->sync($skillSync);

            if ($def['assignees'] === []) {
                continue;
            }

            // DEGISMEZ (bkz. sinif docblock'u): done bir karta atama YOK.
            // Bu, veri tanimindaki bir yazim hatasini calistirmadan once
            // yakalayan bir savunma katmani; asil kanit run() sonundaki
            // assertNoCompletedCardIsAssigned().
            if ($card->status === Card::STATUS_DONE) {
                throw new RuntimeException(
                    "ShowcaseSeeder: '{$def['title']}' done durumunda ama atanan listesi bos degil. "
                    .'Done kartlar is_completed=true dogurur; atanirsa ai:export-eval-dataset '
                    .'ground truth setine uydurma kayit sizar.'
                );
            }

            $attach = [];

            foreach ($def['assignees'] as $key) {
                $attach[$usersByKey[$key]->id] = [];
            }

            $card->users()->sync($attach);
        }
    }

    /**
     * @param  array<string, User>  $named
     */
    private function createVaultFiles(Sprint $sprint, User $admin, array $named): void
    {
        $directory = VaultStorage::sprintDirectory((int) $sprint->id);
        $disk = VaultStorage::disk();

        $files = [
            [
                'name' => 'sprint-notlari.md',
                'uploader' => $admin,
                'content' => "# Sprint 12 Notlari\n\nGercek zamanli bildirim kanali Reverb'e tasindi. "
                    ."Vault guvenlik sikilastirmasi ve yetenek matrisi optimizasyonu suruyor.\n",
            ],
            [
                'name' => 'vault-guvenlik-kontrol-listesi.md',
                'uploader' => $named[self::BACKEND],
                'content' => "# Vault Guvenlik Kontrol Listesi\n\n- [x] Indirme oran sinirlama\n"
                    ."- [ ] Dosya boyutu dogrulamasi\n- [ ] Kota testleri\n",
            ],
            [
                'name' => 'tasarim-notlari.md',
                'uploader' => $named[self::FRONTEND],
                'content' => "# Tasarim Notlari\n\nAI oneri karti bileseni icin uc varyant taslagi hazirlandi; "
                    ."en okunur olan secilecek.\n",
            ],
        ];

        foreach ($files as $file) {
            $path = $directory.'/'.$file['name'];
            $disk->put($path, $file['content']);

            SprintFile::create([
                'sprint_id' => $sprint->id,
                'user_id' => $file['uploader']->id,
                'file_name' => $file['name'],
                'file_path' => $path,
                'file_type' => 'md',
                // Gercek bayt sayisi: diske YAZILAN icerikle birebir, elle
                // hesaplanmis bir tahmin degil.
                'file_size' => strlen($file['content']),
            ]);
        }
    }

    /**
     * Iki kullanici arasindaki KANONIK sohbeti dondurur (yoksa olusturur).
     *
     * `conversations` semasi iki kisiye SABIT: `user_one_id` / `user_two_id`
     * + `unique(['user_one_id', 'user_two_id'])`
     * (2026_05_06_195311_create_conversations_table.php:13-18). Yani ciftin
     * SIRASI onemli ve ayni cift iki kez yazilamaz. ChatController::show()
     * bunu HER iki sirayi da OR'layan bir sorguyla cozuyor (iki farkli
     * cagiran farkli sirada Conversation::create cagirabildigi icin); bu
     * seeder ise TEK yazan taraf oldugundan daha basit bir sozlesme kurabilir:
     * kucuk id HER ZAMAN `user_one_id`. Boylece `firstOrCreate` dogrudan
     * calisir ve iki kosum ayni satira yazar — idempotentlik semadaki unique
     * kisitin USTUNE degil, ONUN UZERINDEN kuruluyor.
     */
    private function ensureConversation(User $a, User $b): Conversation
    {
        $ids = [$a->id, $b->id];
        sort($ids);

        return Conversation::firstOrCreate([
            'user_one_id' => $ids[0],
            'user_two_id' => $ids[1],
        ]);
    }

    /**
     * Bir vitrin konusmasinin ONCEKI mesajlarini siler. `DemoSeeder`in kart
     * icin kurdugu "sadece KENDI kapsamini sil, truncate YOK" deseninin
     * mesaj tarafindaki karsiligi: konusma (id'si) KORUNUR — yalnizca mesaj
     * satirlari yeniden kurulur, boylece iki kosum ayni konusmaya yazar ve
     * mesaj coklanmaz. `Message`de silme dinleyen bir Observer yok
     * (`SprintFile` ile kiyasla: diskte bir yan etkisi olmadigi icin toplu
     * silme guvenli).
     */
    private function purgePreviousShowcaseMessages(int $conversationId): void
    {
        Message::query()->where('conversation_id', $conversationId)->delete();
    }

    /**
     * Admin ile 3 vitrin kullanicisi arasinda gercekci sohbetler kurar.
     *
     * ------------------------------------------------------------------
     * NEDEN HAM `DB::table('messages')->insert(...)` DEGIL
     * ------------------------------------------------------------------
     * Bu, ayni sinifin kart tarafindaki dersinin (bkz. createCards() —
     * `status` alaninin Card::booted() senkronuna bilerek birakilmasi,
     * WithoutModelEvents KULLANILMAMASI) mesaj tarafindaki karsiligi, ama
     * MEKANIZMA FARKLI: kartta risk bir model KANCASININ atlanmasiydi,
     * burada risk bir CAST'in atlanmasi. `Message::body` duragan halde
     * `Crypt::encryptString()` ile sifreli (app/Models/Message.php:59-65,
     * bkz. MessageEncryptionTest). O sifreleme YALNIZCA Eloquent'in
     * `encrypted` CAST katmaninda calisir — `DB::table('messages')
     * ->insert(['body' => $duzMetin])` cast'i tamamen ATLAR ve duz metni
     * OLDUGU GIBI veritabanina yazar: sonuc, uygulamanin her okumada
     * `Crypt::decryptString()` cagiracagi ve duz metinde asla bulunmayacak
     * bir MAC bekleyen, COZULEMEZ bir satir (DecryptException). Bu yuzden
     * mesajlar `$conversation->messages()->create([...])` ile, MODEL
     * UZERINDEN yaziliyor — cast tam olarak gercek uygulama akisinin
     * (ChatController::store()) yazdigi gibi calisiyor.
     *
     * `created_at`/`updated_at` ISTISNASI: bu ikisi fillable degil (Eloquent
     * varsayilani `now()` yazar) ve DemoSeeder'daki AYNI desenle, model
     * `create()`'den SONRA ayri bir ham
     * `Message::query()->whereKey(...)->update([...])` ile gecmise
     * damgalaniyor. Bu guvenli: o ikinci yazma yalnizca DUZ (sifresiz)
     * `created_at`/`updated_at` kolonlarina dokunuyor, `body`'ye HIC
     * dokunmuyor — dolayisiyla cift sifreleme veya cast atlama riski yok.
     *
     * Deterministik: rand() yok, her konusmanin/mesajin zaman damgasi
     * dizideki INDEKSTEN turetiliyor (bkz. CONVERSATIONS sirasi).
     *
     * @param  array<string, User>  $named
     */
    private function createShowcaseChats(User $admin, array $named): void
    {
        foreach (self::CONVERSATIONS as $conversationIndex => $def) {
            $peer = $named[$def['peer']];
            $conversation = $this->ensureConversation($admin, $peer);

            $this->purgePreviousShowcaseMessages((int) $conversation->id);

            // Her konusma ayri bir gune, her mesaj o gun icinde ayri bir
            // saate denk gelir — hepsi "index"ten turetiliyor, rand() yok.
            $base = Carbon::now()->subDays(3 - $conversationIndex)->setTime(9, 0, 0);
            $lastIndex = count($def['messages']) - 1;

            foreach ($def['messages'] as $messageIndex => $entry) {
                $senderId = $entry['from'] === 'admin' ? $admin->id : $peer->id;
                $moment = $base->copy()->addHours($messageIndex * 3);

                // Son mesaj HER konusmada okunmamis birakiliyor: inbox'ta
                // gercekci bir "yeni mesaj" gorunumu icin (hepsi okunmus
                // gorunse bos bir vitrinden farksiz kalirdi).
                $isLast = $messageIndex === $lastIndex;

                $message = $conversation->messages()->create([
                    'sender_id' => $senderId,
                    'body' => $entry['text'],
                    'read_at' => $isLast ? null : $moment->copy()->addMinutes(5),
                ]);

                // `body`'ye DOKUNULMUYOR: yalnizca duz timestamp kolonlari.
                Message::query()->whereKey($message->getKey())->update([
                    'created_at' => $moment,
                    'updated_at' => $moment,
                ]);
            }
        }
    }

    /**
     * MUTLAK DEGISMEZ'in son kanidi (bkz. sinif docblock'u): `is_completed`
     * true olan HICBIR kartin (demo sprint'i haric) atanan kullanicisi
     * olamaz. Ihlalde patlar; sessizce gecmez.
     */
    private function assertNoCompletedCardIsAssigned(): void
    {
        /** @var list<int> $demoSprintIds */
        $demoSprintIds = Sprint::query()
            ->where('name', ExportEvalDatasetCommand::DEMO_SPRINT_NAME)
            ->pluck('id')
            ->all();

        $violations = Card::query()
            ->where('is_completed', true)
            ->whereHas('users')
            ->whereNotIn('sprint_id', $demoSprintIds)
            ->count();

        if ($violations !== 0) {
            throw new RuntimeException(
                "ShowcaseSeeder DEGISMEZ ihlali: {$violations} tamamlanmis kartin atanan kullanicisi var. "
                .'Bu, ai:export-eval-dataset ground truth setine uydurma kayit sizdirir.'
            );
        }
    }
}
