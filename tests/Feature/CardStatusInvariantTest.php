<?php

namespace Tests\Feature;

use App\Actions\Sprints\ChangeSprintStatusAction;
use App\Models\Card;
use App\Models\Sprint;
use App\Services\Sprints\SprintStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * MUTLAK DEĞİŞMEZ: `status === 'done'` <=> `is_completed === true` <=>
 * `completed_at !== null`.
 *
 * Bu değişmez `app/Models/Card.php:86-104` docblock'unda YAZILI ama hiçbir
 * yerde BÜTÜN olarak zorlanmıyordu. Parçaları vardı (CardStatusTransitionTest
 * HTTP ucundan, SeederSafetyTest yalnızca seeder çıktısı üzerinden); eksik
 * olan, bugün var olan HER yazma yolunu tek dosyada model seviyesinde
 * kilitleyen ve sonunda tabloyu tarayan bir bekçiydi.
 *
 * Neden kozmetik değil: aynı docblock, SQL seviyesindeki "bitti mi"
 * okumalarının `is_completed` üzerinde KALMASI gerektiğini söylüyor — ham SQL
 * kancayı atlar. Yani üç kolon arasındaki tutarlılık, o okumaların doğruluk
 * şartıdır. `AiInsightsController`, `TalentMatrixController`,
 * `DashboardStatsService` ve `ExportEvalDatasetCommand` bayrağı doğrudan
 * sorguluyor; değişmez kırıldığı anda dördü birden sessizce yanlış cevap
 * verir. Gerekçenin tamamı ADR-0014'te.
 *
 * Sondaki TARAMA bilerek tek bir sorgudur: yarın eklenecek yeni bir toplu
 * UPDATE, migration veya seeder yolu için ayrıca test yazılmasa bile, o yol
 * bu tabloya bir kart bıraktığı anda tarama onu yakalar.
 */
class CardStatusInvariantTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------------
    // Kurulum yardımcıları (Card ve Sprint için factory yok — MetricHonestyTest
    // ve CardStatusTransitionTest ile aynı desen)
    // ------------------------------------------------------------------

    private function makeSprint(): Sprint
    {
        return Sprint::create([
            'name' => 'Invariant Sprint',
            'status' => SprintStatus::ACTIVE,
            'end_date' => now()->addWeek()->toDateString(),
            'required_skill' => '',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeCard(Sprint $sprint, array $attributes = []): Card
    {
        return Card::create(array_merge([
            'sprint_id' => $sprint->id,
            'title' => 'A mission',
            'description' => '',
            'position' => 0,
            'complexity_level' => 3,
        ], $attributes));
    }

    /**
     * Tek bir kartın üç kolonunu karşılaştırır ve hangi kolonun hangisiyle
     * çeliştiğini ADIYLA söyler. "Değişmez bozuldu" demek yetmez — hata
     * mesajı, hangi yazma yolunun hangi kolonu unuttuğunu göstermeli.
     */
    private function assertInvariantHolds(Card $card, string $context): void
    {
        $row = DB::table('cards')->where('id', $card->id)->first();
        $this->assertNotNull($row, "{$context}: kart veritabanindan okunamadi.");

        $status = (string) $row->status;
        $flag = (bool) $row->is_completed;
        $stamp = $row->completed_at;

        if ($status === Card::STATUS_DONE) {
            $this->assertTrue(
                $flag,
                "{$context}: status='done' ama is_completed=false — iki kolon celisiyor (app/Models/Card.php:89-90)."
            );
            $this->assertNotNull(
                $stamp,
                "{$context}: status='done' ama completed_at=NULL — damga yazilmamis, lead time olculemez (app/Models/Card.php:95-97)."
            );

            return;
        }

        $this->assertFalse(
            $flag,
            "{$context}: status='{$status}' ama is_completed=true — iki kolon celisiyor; bu satir dashboard/eval sorgularinda hala BITMIS sayilir (app/Models/Card.php:89-90)."
        );
        $this->assertNull(
            $stamp,
            "{$context}: status='{$status}' ama completed_at dolu — bitmemis bir kartin damgasi olamaz (app/Models/Card.php:126-128)."
        );
    }

    /**
     * Değişmezi HER İKİ yönde ihlal eden satırları tek sorguda arar ve
     * bulduklarını kolon adlarıyla raporlar.
     */
    private function assertNoRowViolatesTheInvariant(string $context): void
    {
        $this->assertGreaterThan(
            0,
            Card::query()->count(),
            "{$context}: tabloda hic kart yok — tarama hicbir seyi kanitlamiyor."
        );

        $violations = DB::table('cards')
            ->select('id', 'status', 'is_completed', 'completed_at')
            ->where(function ($query) {
                // done olduğunu söyleyip kanıtlarından birini taşımayan satırlar.
                $query->where('status', Card::STATUS_DONE)
                    ->where(function ($inner) {
                        $inner->where('is_completed', false)
                            ->orWhereNull('completed_at');
                    });
            })
            ->orWhere(function ($query) {
                // done olmadığını söyleyip yine de bir "bitti" izi taşıyanlar.
                $query->where('status', '!=', Card::STATUS_DONE)
                    ->where(function ($inner) {
                        $inner->where('is_completed', true)
                            ->orWhereNotNull('completed_at');
                    });
            })
            ->get();

        $report = $violations->map(function ($row): string {
            $status = (string) $row->status;

            if ($status === Card::STATUS_DONE) {
                $disagreement = ((bool) $row->is_completed) ? 'completed_at=NULL' : 'is_completed=false';
            } else {
                $disagreement = ((bool) $row->is_completed) ? 'is_completed=true' : 'completed_at dolu';
            }

            return "#{$row->id}: status='{$status}' ile {$disagreement} celisiyor";
        })->implode(' | ');

        $this->assertSame(
            0,
            $violations->count(),
            "{$context}: status <-> is_completed <-> completed_at degismezini ihlal eden satir(lar) var — {$report} (bkz. app/Models/Card.php:86-104, ADR-0014)."
        );
    }

    // ------------------------------------------------------------------
    // 1. Doğum — ne status ne bayrak verildi
    // ------------------------------------------------------------------

    public function test_a_card_created_without_a_status_or_a_flag_is_born_todo(): void
    {
        $card = $this->makeCard($this->makeSprint());
        $card->refresh();

        $this->assertSame(
            Card::STATUS_TODO,
            $card->status,
            'status verilmeyen kart todo dogmali (app/Models/Card.php:115-120).'
        );
        $this->assertFalse((bool) $card->is_completed, 'yeni kart is_completed=true dogamaz.');
        $this->assertNull($card->completed_at, 'yeni kartin completed_at damgasi olamaz.');

        $this->assertInvariantHolds($card, 'yeni kart');
    }

    // ------------------------------------------------------------------
    // 2. `status` yazan yol — üç durumun üçü de
    // ------------------------------------------------------------------

    public function test_writing_each_status_through_the_model_keeps_all_three_columns_in_agreement(): void
    {
        $sprint = $this->makeSprint();

        foreach (Card::STATUSES as $status) {
            $card = $this->makeCard($sprint);
            $card->update(['status' => $status]);
            $card->refresh();

            $this->assertSame($status, $card->status, "yazilan status geri okunamadi: '{$status}'.");
            $this->assertSame(
                $status === Card::STATUS_DONE,
                (bool) $card->is_completed,
                "status='{$status}' yazildi ama is_completed ona uymadi (app/Models/Card.php:111-112)."
            );

            $this->assertInvariantHolds($card, "status='{$status}' yazildi");
        }
    }

    // ------------------------------------------------------------------
    // 3. Eski yol — yalnızca `is_completed` yazan çağrılar
    // ------------------------------------------------------------------

    public function test_writing_only_the_legacy_flag_drives_status_in_both_directions(): void
    {
        $sprint = $this->makeSprint();

        $completed = $this->makeCard($sprint);
        $completed->update(['is_completed' => true]);
        $completed->refresh();

        $this->assertSame(
            Card::STATUS_DONE,
            $completed->status,
            'is_completed=true yazildi ama status done olmadi — eski cagri yollari sessizce yarim kart birakir (app/Models/Card.php:113-114).'
        );
        $this->assertInvariantHolds($completed, 'yalnizca is_completed=true yazildi');

        // false açıkça `todo` demektir, `in_progress` değil: iki değerli bayrak
        // ara durumu ayırt edemez, eski yolda o bilgi hiç yoktu.
        $reopened = $this->makeCard($sprint, ['is_completed' => true]);
        $reopened->update(['is_completed' => false]);
        $reopened->refresh();

        $this->assertSame(
            Card::STATUS_TODO,
            $reopened->status,
            'is_completed=false yazildi ama status todo olmadi (app/Models/Card.php:113-114).'
        );
        $this->assertInvariantHolds($reopened, 'yalnizca is_completed=false yazildi');
    }

    // ------------------------------------------------------------------
    // 4. Damga yalnızca done'a İLK girişte
    // ------------------------------------------------------------------

    public function test_the_completion_stamp_is_written_once_and_never_refreshed_while_still_done(): void
    {
        // CompleteTaskAction'in odul bekcisi (app/Actions/Tasks/CompleteTaskAction.php:50)
        // tam olarak bu damgaya bakiyor: damga tazelenirse "done'a ILK giris"
        // kosulu anlamini yitirir ve XP/rozet motoru ikinci kez calisabilir.
        $card = $this->makeCard($this->makeSprint());
        $card->update(['status' => Card::STATUS_DONE]);

        $firstStamp = $card->fresh()?->completed_at;
        $this->assertNotNull($firstStamp, 'done kart damgasiz kalamaz.');

        $this->travel(3)->days();

        // done iken yapilan siradan bir kayit (baslik duzenlemesi).
        $card->update(['title' => 'Baslik sonradan duzeltildi']);
        $this->assertTrue(
            $firstStamp->equalTo($card->fresh()?->completed_at),
            'done iken yapilan duzenleme completed_at damgasini tazeledi — ilk giris ani kayboldu.'
        );

        // Ayni hedef statuye ikinci kez yazmak da tazelememeli.
        $card->update(['status' => Card::STATUS_DONE]);
        $this->assertTrue(
            $firstStamp->equalTo($card->fresh()?->completed_at),
            'done -> done tekrar yazimi completed_at damgasini tazeledi (app/Models/Card.php:122-125).'
        );

        $this->assertInvariantHolds($card, 'done iken tekrar kaydedildi');
    }

    // ------------------------------------------------------------------
    // 5. done'dan çıkış — kapı model katmanında DEĞİL
    // ------------------------------------------------------------------

    public function test_the_terminal_rule_lives_above_the_model_and_a_forced_exit_still_leaves_the_row_consistent(): void
    {
        // `done` ALLOWED_TRANSITIONS'ta terminal (app/Models/Card.php:59-63) ama
        // o tabloyu ZORLAYAN tek yer ChangeTaskStatusAction:45. Model katmani
        // kapiyi kendisi kilitlemiyor — dogrudan bir save done'dan cikabilir.
        // Belgeleyici iddia: davranis budur, ve zorlanmis cikista bile uc kolon
        // birden tutarli kalir (bayrak da damga da geri alinir).
        $this->assertSame([], Card::ALLOWED_TRANSITIONS[Card::STATUS_DONE], 'done terminal olmali.');
        $this->assertFalse(Card::canTransitionTo(Card::STATUS_DONE, Card::STATUS_TODO));
        $this->assertFalse(Card::canTransitionTo(Card::STATUS_DONE, Card::STATUS_IN_PROGRESS));

        $card = $this->makeCard($this->makeSprint());
        $card->update(['status' => Card::STATUS_DONE]);
        $this->assertNotNull($card->fresh()?->completed_at);

        $card->update(['status' => Card::STATUS_TODO]);
        $card->refresh();

        $this->assertSame(Card::STATUS_TODO, $card->status);
        $this->assertFalse(
            (bool) $card->is_completed,
            "done'dan cikan kartta is_completed=true kaldi — o satir dashboard/eval sorgularinda hala BITMIS sayilirdi (app/Models/Card.php:111-112)."
        );
        $this->assertNull(
            $card->completed_at,
            "done'dan cikan kartta completed_at dolu kaldi — bitmemis bir kartin damgasi olamaz (app/Models/Card.php:126-128)."
        );

        $this->assertInvariantHolds($card, "model uzerinden done'dan cikildi");
    }

    // ------------------------------------------------------------------
    // 6. Toplu yol — ChangeSprintStatusAction model olayı ÜRETMEZ
    // ------------------------------------------------------------------

    public function test_the_sprint_cascade_leaves_every_card_consistent_and_preserves_the_original_stamp(): void
    {
        $sprint = $this->makeSprint();

        $alreadyDone = $this->makeCard($sprint, ['title' => 'Erken biten']);
        $alreadyDone->update(['status' => Card::STATUS_DONE]);
        $originalStamp = $alreadyDone->fresh()?->completed_at;
        $this->assertNotNull($originalStamp);

        $inProgress = $this->makeCard($sprint, ['title' => 'Devam eden']);
        $inProgress->update(['status' => Card::STATUS_IN_PROGRESS]);

        $todo = $this->makeCard($sprint, ['title' => 'Hic baslanmamis']);

        // Baska bir sprintin karti kaskadin disinda kalmali.
        $foreign = $this->makeCard($this->makeSprint(), ['title' => 'Baska sprint']);

        $this->travel(4)->days();

        (new ChangeSprintStatusAction)($sprint, SprintStatus::COMPLETED);

        foreach ([$alreadyDone, $inProgress, $todo] as $card) {
            $this->assertSame(
                Card::STATUS_DONE,
                $card->fresh()?->status,
                "toplu kaskad sonrasi '{$card->title}' done olmali."
            );
            $this->assertInvariantHolds($card, "sprint kaskadi: '{$card->title}'");
        }

        $this->assertTrue(
            $originalStamp->equalTo($alreadyDone->fresh()?->completed_at),
            'zaten done olan kartin GERCEK tamamlanma ani sprint kapanisiyla ezildi — lead time olcumu bozulur (app/Actions/Sprints/ChangeSprintStatusAction.php:30-32).'
        );

        $this->assertSame(
            Card::STATUS_TODO,
            $foreign->fresh()?->status,
            'kaskad sprint sinirini asti — baska sprintin karti kapandi.'
        );
        $this->assertInvariantHolds($foreign, 'kaskad disindaki sprint karti');
    }

    // ------------------------------------------------------------------
    // 7. TARAMA — tabloda tek bir ihlal bile kalmamalı
    // ------------------------------------------------------------------

    public function test_no_card_row_violates_the_invariant_in_any_direction(): void
    {
        // Bugun var olan yazma yollarinin HEPSI ayni tabloya yaziyor, sonra
        // tablo TEK sorguyla taraniyor. Yarin eklenecek bir yol icin ayrica
        // test yazilmasa bile, o yol buraya bir kart biraktigi anda yakalanir.
        $sprint = $this->makeSprint();

        $this->makeCard($sprint);                                         // ne status ne bayrak
        $this->makeCard($sprint, ['status' => Card::STATUS_IN_PROGRESS]); // create + status
        $this->makeCard($sprint, ['status' => Card::STATUS_DONE]);        // create + done
        $this->makeCard($sprint, ['is_completed' => true]);               // create + eski bayrak

        $viaStatus = $this->makeCard($sprint);
        $viaStatus->update(['status' => Card::STATUS_DONE]);              // update + status

        $viaFlag = $this->makeCard($sprint);
        $viaFlag->update(['is_completed' => true]);                       // update + eski bayrak

        $forcedExit = $this->makeCard($sprint);
        $forcedExit->update(['status' => Card::STATUS_DONE]);
        $forcedExit->update(['status' => Card::STATUS_TODO]);             // zorlanmis geri cikis

        $untouched = $this->makeSprint();
        $this->makeCard($untouched, ['status' => Card::STATUS_IN_PROGRESS]);

        (new ChangeSprintStatusAction)($sprint, SprintStatus::COMPLETED); // toplu UPDATE

        $this->assertNoRowViolatesTheInvariant('tum yazma yollari kosturuldu');
    }
}
