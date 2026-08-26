<?php

namespace Tests\Feature;

use App\Jobs\ApplySkillDecayJob;
use App\Jobs\ExpireSprintsJob;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Faz 2 zaman motorları: ExpireSprintsJob + ApplySkillDecayJob.
 *
 * Bu mantık daha önce SprintController::index / Api\DashboardController::index
 * içinde istek güdümlü çalışıyordu. Testler hem taşınan davranışın korunduğunu
 * hem de idempotenlik / çifte decay korumasını doğruluyor.
 */
class TimeEngineTest extends TestCase
{
    use RefreshDatabase;

    private function makeSprint(array $attributes = []): Sprint
    {
        return Sprint::create(array_merge([
            'name' => 'Sprint One',
            'status' => 'active',
            'end_date' => now()->subDay()->toDateString(),
            'required_skill' => '',
        ], $attributes));
    }

    private function makeSkill(string $name = 'PHP'): Skill
    {
        return Skill::create(['name' => $name, 'category' => 'hard']);
    }

    /**
     * user_skill pivotuna doğrudan satır yazar (pivot için factory yok).
     */
    private function attachSkill(User $user, Skill $skill, int $level, ?string $expiresAt): int
    {
        return DB::table('user_skill')->insertGetId([
            'user_id' => $user->id,
            'skill_id' => $skill->id,
            'proficiency_level' => $level,
            'tasks_completed' => 2,
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function pivot(int $id): ?object
    {
        return DB::table('user_skill')->where('id', $id)->first();
    }

    // ---------------------------------------------------------------
    // ExpireSprintsJob
    // ---------------------------------------------------------------

    public function test_expire_job_expires_overdue_active_sprint(): void
    {
        $sprint = $this->makeSprint(['status' => 'active', 'end_date' => now()->subDay()->toDateString()]);

        (new ExpireSprintsJob)->handle();

        $this->assertSame('expired', $sprint->fresh()->status);
    }

    public function test_expire_job_expires_overdue_planned_sprint(): void
    {
        $sprint = $this->makeSprint(['status' => 'planned', 'end_date' => now()->subDays(5)->toDateString()]);

        (new ExpireSprintsJob)->handle();

        $this->assertSame('expired', $sprint->fresh()->status);
    }

    public function test_expire_job_leaves_sprints_that_are_not_overdue_alone(): void
    {
        $future = $this->makeSprint(['status' => 'active', 'end_date' => now()->addWeek()->toDateString()]);
        // Bugün biten sprint HENÜZ geçmiş sayılmaz (whereDate end_date < bugün).
        $today = $this->makeSprint(['status' => 'planned', 'end_date' => now()->toDateString()]);

        (new ExpireSprintsJob)->handle();

        $this->assertSame('active', $future->fresh()->status);
        $this->assertSame('planned', $today->fresh()->status);
    }

    public function test_expire_job_does_not_touch_completed_sprints(): void
    {
        $completed = $this->makeSprint(['status' => 'completed', 'end_date' => now()->subMonth()->toDateString()]);

        (new ExpireSprintsJob)->handle();

        $this->assertSame('completed', $completed->fresh()->status);
    }

    public function test_expire_job_ignores_sprints_without_an_end_date(): void
    {
        $noDeadline = $this->makeSprint(['status' => 'active', 'end_date' => null]);

        (new ExpireSprintsJob)->handle();

        $this->assertSame('active', $noDeadline->fresh()->status);
    }

    public function test_expire_job_is_idempotent(): void
    {
        $sprint = $this->makeSprint(['status' => 'active', 'end_date' => now()->subDay()->toDateString()]);

        (new ExpireSprintsJob)->handle();

        $afterFirstRun = $sprint->fresh();
        $this->assertSame('expired', $afterFirstRun->status);

        // Zamanı ileri alıyoruz: ikinci koşum bir şey yazsaydı updated_at değişirdi.
        $this->travel(5)->minutes();
        (new ExpireSprintsJob)->handle();

        $afterSecondRun = $sprint->fresh();
        $this->assertSame('expired', $afterSecondRun->status);
        $this->assertEquals(
            $afterFirstRun->updated_at->toDateTimeString(),
            $afterSecondRun->updated_at->toDateTimeString(),
            'İkinci koşum expired sprinte tekrar yazmamalı (idempotent).'
        );
    }

    // ---------------------------------------------------------------
    // ApplySkillDecayJob
    // ---------------------------------------------------------------

    public function test_decay_job_drops_expired_skill_by_one_level(): void
    {
        $user = User::factory()->create();
        $skill = $this->makeSkill();
        $id = $this->attachSkill($user, $skill, 5, now()->subDay()->toDateTimeString());

        (new ApplySkillDecayJob)->handle();

        $row = $this->pivot($id);
        $this->assertNotNull($row);
        $this->assertSame(4, (int) $row->proficiency_level);
        $this->assertSame(0, (int) $row->tasks_completed);
        // Level 1'in üstünde kaldıysa yeni pencere 15 gün.
        $this->assertEqualsWithDelta(
            now()->addDays(15)->getTimestamp(),
            strtotime((string) $row->expires_at),
            60
        );
    }

    public function test_decay_job_gives_a_thirty_day_window_when_dropping_to_level_one(): void
    {
        $user = User::factory()->create();
        $skill = $this->makeSkill('SQL');
        $id = $this->attachSkill($user, $skill, 2, now()->subDay()->toDateTimeString());

        (new ApplySkillDecayJob)->handle();

        $row = $this->pivot($id);
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->proficiency_level);
        $this->assertEqualsWithDelta(
            now()->addDays(30)->getTimestamp(),
            strtotime((string) $row->expires_at),
            60
        );
    }

    public function test_decay_job_removes_the_skill_when_it_is_already_at_level_one(): void
    {
        $user = User::factory()->create();
        $skill = $this->makeSkill('Rust');
        $id = $this->attachSkill($user, $skill, 1, now()->subDay()->toDateTimeString());

        (new ApplySkillDecayJob)->handle();

        $this->assertNull($this->pivot($id));
    }

    public function test_decay_job_leaves_fresh_and_permanent_skills_alone(): void
    {
        $user = User::factory()->create();
        $fresh = $this->attachSkill($user, $this->makeSkill('Go'), 7, now()->addDays(10)->toDateTimeString());
        $permanent = $this->attachSkill($user, $this->makeSkill('Docker'), 3, null);

        (new ApplySkillDecayJob)->handle();

        $this->assertSame(7, (int) $this->pivot($fresh)->proficiency_level);
        $this->assertSame(2, (int) $this->pivot($fresh)->tasks_completed);
        $this->assertSame(3, (int) $this->pivot($permanent)->proficiency_level);
    }

    public function test_decay_job_does_not_apply_twice_when_run_twice(): void
    {
        $user = User::factory()->create();
        $skill = $this->makeSkill('Kubernetes');
        $id = $this->attachSkill($user, $skill, 5, now()->subDay()->toDateTimeString());

        (new ApplySkillDecayJob)->handle();
        (new ApplySkillDecayJob)->handle();

        $row = $this->pivot($id);
        $this->assertNotNull($row);
        $this->assertSame(4, (int) $row->proficiency_level, 'İkinci koşum ikinci bir decay uygulamamalı.');
    }

    /**
     * GERÇEK YARIŞ SENARYOSU (lost update).
     *
     * Job satırı OKUDUKTAN SONRA ama YAZMADAN ÖNCE başka bir yazar araya giriyor:
     * kullanıcı görevini bitiriyor ve SprintController::toggleTaskCompletion
     * level'ı yükseltip expires_at'i tazeliyor. Eski read-modify-write mantığında
     * job'ın bayat yazması bunu ezerdi (7 -> 5: hem level-up kaybolur hem ceza
     * uygulanır). Koşullu UPDATE ile job'ın yazması 0 satır etkilemeli.
     */
    public function test_decay_write_cannot_clobber_a_concurrent_level_up(): void
    {
        $user = User::factory()->create();
        $skill = $this->makeSkill('Terraform');
        $id = $this->attachSkill($user, $skill, 6, now()->subDay()->toDateTimeString());

        $interleaved = false;

        DB::beforeExecuting(function ($query) use (&$interleaved, $id) {
            $sql = strtolower((string) $query);
            if ($interleaved || ! str_starts_with($sql, 'update') || ! str_contains($sql, 'user_skill')) {
                return;
            }

            $interleaved = true;

            // Eşzamanlı level-up motoru (toggleTaskCompletion ile aynı yazma).
            DB::table('user_skill')->where('id', $id)->update([
                'proficiency_level' => 7,
                'tasks_completed' => 0,
                'expires_at' => now()->addDays(15),
            ]);
        });

        (new ApplySkillDecayJob)->handle();

        $this->assertTrue($interleaved, 'Araya giren yazar tetiklenmedi; test anlamsız olurdu.');
        $this->assertSame(
            7,
            (int) $this->pivot($id)->proficiency_level,
            'Bayat decay yazmasi eszamanli level-up kaydini ezmemeli.'
        );
    }

    /**
     * Aynı satırı iki koşum peş peşe gördüğünde ikinci koşum hiçbir şey yazmamalı
     * (etkilenen satır = 0), yalnızca "tesadüfen aynı sonuca yakınsamış" olmamalı.
     */
    public function test_second_decay_run_writes_nothing_at_all(): void
    {
        $user = User::factory()->create();
        $skill = $this->makeSkill('Ansible');
        $id = $this->attachSkill($user, $skill, 5, now()->subDay()->toDateTimeString());

        (new ApplySkillDecayJob)->handle();
        $afterFirst = $this->pivot($id);

        $writes = 0;
        DB::beforeExecuting(function ($query) use (&$writes) {
            $sql = strtolower((string) $query);
            if (str_contains($sql, 'user_skill')
                && (str_starts_with($sql, 'update') || str_starts_with($sql, 'delete'))) {
                $writes++;
            }
        });

        (new ApplySkillDecayJob)->handle();

        $this->assertSame(0, $writes, 'İkinci koşum hiçbir yazma sorgusu üretmemeli.');
        $this->assertEquals($afterFirst, $this->pivot($id));
    }

    public function test_decay_job_handles_many_rows(): void
    {
        $user = User::factory()->create();
        $ids = [];
        for ($i = 0; $i < 12; $i++) {
            $ids[] = $this->attachSkill($user, $this->makeSkill('Skill '.$i), 4, now()->subDay()->toDateTimeString());
        }

        (new ApplySkillDecayJob)->handle();

        foreach ($ids as $id) {
            $this->assertSame(3, (int) $this->pivot($id)->proficiency_level);
        }
    }

    // ---------------------------------------------------------------
    // Zamanlayıcı kaydı
    // ---------------------------------------------------------------

    public function test_both_time_engine_jobs_are_registered_on_the_schedule(): void
    {
        // schedule:list konsol rotalarının (routes/console.php) yüklenmesini tetikler.
        $this->artisan('schedule:list')->assertExitCode(0);

        /** @var Schedule $schedule */
        $schedule = $this->app->make(Schedule::class);

        $events = collect($schedule->events())
            ->keyBy(fn ($event) => $event->getSummaryForDisplay());

        $this->assertTrue($events->has(ExpireSprintsJob::class), 'ExpireSprintsJob zamanlanmamis.');
        $this->assertTrue($events->has(ApplySkillDecayJob::class), 'ApplySkillDecayJob zamanlanmamis.');

        $expire = $events->get(ExpireSprintsJob::class);
        $decay = $events->get(ApplySkillDecayJob::class);

        $this->assertSame('*/15 * * * *', $expire->expression);
        $this->assertSame('0 * * * *', $decay->expression);

        foreach ([$expire, $decay] as $event) {
            $this->assertTrue($event->withoutOverlapping);
            $this->assertTrue($event->onOneServer);
        }
    }
}
