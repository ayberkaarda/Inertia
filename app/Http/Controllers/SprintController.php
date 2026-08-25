<?php

namespace App\Http\Controllers;

use App\Events\SprintUpdated;
use App\Models\Badge;
use App\Models\Card;
use App\Models\Skill;
use App\Models\Sprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class SprintController extends Controller
{
    /**
     * Geçerli sprint status değerleri.
     * Kaynak: 2026_04_19_123530_create_sprints_table migration'ındaki
     * enum('status', ['planned', 'active', 'completed', 'expired']).
     * Migration'daki enum değişirse burası da güncellenmeli.
     */
    public const SPRINT_STATUSES = ['planned', 'active', 'completed', 'expired'];

    public function index()
    {
        // 🌟 OTOMATİK EXPIRED KONTROLÜ:
        // Sayfa yüklendiğinde deadline'ı geçmiş planned veya active sprintleri expired yapar.
        // TODO(Faz 2): move to ExpireSprintsJob
        // Bu yazma işlemi bir GET isteğinde çalışıyor (aynı kod DashboardController'da da kopya).
        // Faz 2'de zamanlanmış bir Job'a taşınacak.
        Sprint::whereIn('status', ['planned', 'active'])
            ->whereDate('end_date', '<', now()->toDateString())
            ->update(['status' => 'expired']);

        // tasks.users ekleyerek göreve katılanların fotoğraflarını da çekiyoruz
        $sprints = Sprint::with(['tasks.users'])->latest()->get();

        return Inertia::render('Sprints/Index', [
            'initialSprints' => $sprints,
            'availableBadges' => Badge::pluck('name'),
            'availableSkills' => Skill::pluck('name'),
        ]);
    }

    public function store(Request $request)
    {
        Gate::authorize('create-sprint');

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'end_date' => 'required|date',
            'required_skill' => 'nullable|string|max:255',
        ]);

        Sprint::create([
            'name' => $validated['name'],
            'end_date' => $validated['end_date'],
            'required_skill' => $validated['required_skill'] ?? '',
            'status' => 'planned',
        ]);

        SprintUpdated::dispatch();

        return redirect()->route('sprints.index');
    }

    public function update(Request $request, Sprint $sprint)
    {
        Gate::authorize('create-sprint');

        // 🔒 Mass assignment koruması: $request->all() yerine SADECE doğrulanmış
        // alanlar yazılır. Aksi halde istemci 'status' gibi alanları dışarıdan
        // ezebiliyordu (status yalnızca updateStatus üzerinden değişmeli).
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'end_date' => 'required|date',
            'required_skill' => 'nullable|string|max:255',
        ]);

        $sprint->update($validated);

        SprintUpdated::dispatch();

        return redirect()->back();
    }

    public function destroy(Sprint $sprint)
    {
        Gate::authorize('create-sprint');
        $sprint->delete();

        SprintUpdated::dispatch();

        return redirect()->back();
    }

    public function updateStatus(Request $request, Sprint $sprint)
    {
        // 🔒 KRİTİK: Buraya kadar hiçbir yetki kontrolü yoktu. Herhangi bir giriş
        // yapmış kullanıcı istediği sprinti 'completed' yapıp içindeki TÜM taskları
        // otomatik bitirebiliyor, böylece level-up/XP motorunu tetikleyebiliyordu.
        Gate::authorize('create-sprint'); // = sadece admin

        $validated = $request->validate([
            'status' => ['required', Rule::in(self::SPRINT_STATUSES)],
        ]);

        $newStatus = $validated['status'];

        // Eğer sprint tamamlandıysa içindeki tüm taskları otomatik bitir
        if ($newStatus === 'completed') {
            $sprint->tasks()->update(['is_completed' => true]);
        }

        $sprint->update(['status' => $newStatus]);

        SprintUpdated::dispatch();

        return redirect()->back();
    }

    public function storeTask(Request $request, Sprint $sprint)
    {
        // 🔒 'create-task' gate'i AppServiceProvider'da tanımlıydı ama hiç çağrılmıyordu.
        Gate::authorize('create-task');

        $request->validate([
            'title' => 'required|string|max:255',
            'complexity_level' => 'required|integer|min:1|max:10',
        ]);

        $card = new Card;
        $card->title = $request->title;
        $card->complexity_level = $request->complexity_level;
        $card->list_id = 1;
        $card->user_id = Auth::id(); // creator: edit-task / delete-task gate'leri buna bakıyor
        $card->sprint_id = $sprint->id;
        $card->position = 0;
        $card->description = '';
        $card->save();

        // SPRINT'İN YETENEKLERİNİ GÖREVE MİRAS BIRAKIYORUZ
        if (! empty($sprint->required_skill)) {
            $itemNames = array_map('trim', explode(',', $sprint->required_skill));

            $skillIds = Skill::whereIn('name', $itemNames)->pluck('id')->toArray();
            if (! empty($skillIds)) {
                $skillsWithPivot = [];
                foreach ($skillIds as $id) {
                    $skillsWithPivot[$id] = ['min_required_level' => 1];
                }
                $card->requiredSkills()->syncWithoutDetaching($skillsWithPivot);
            }

            $badgeIds = Badge::whereIn('name', $itemNames)->pluck('id')->toArray();
            if (! empty($badgeIds)) {
                $card->badges()->syncWithoutDetaching($badgeIds);
            }
        }

        SprintUpdated::dispatch();

        return redirect()->route('sprints.index');
    }

    public function updateTask(Request $request, Card $card)
    {
        Gate::authorize('edit-task', $card);
        $request->validate([
            'title' => 'required|string|max:255',
            'complexity_level' => 'required|integer|min:1|max:10',
        ]);

        $card->update([
            'title' => $request->title,
            'complexity_level' => $request->complexity_level,
        ]);

        SprintUpdated::dispatch();

        return redirect()->back();
    }

    public function destroyTask(Card $card)
    {
        Gate::authorize('delete-task', $card);
        $card->delete();

        SprintUpdated::dispatch();

        return redirect()->back();
    }

    public function assignUserToTask(Request $request, Card $card)
    {
        Gate::authorize('assign-tasks');

        $request->validate([
            'user_id' => 'required|exists:users,id',
        ]);

        $card->users()->syncWithoutDetaching([$request->user_id]);

        \App\Events\SprintUpdated::dispatch();

        return redirect()->back();
    }

    public function joinTask(Card $card)
    {
        $user = Auth::user();

        // 1. Kullanıcıyı göreve ekle
        $card->users()->syncWithoutDetaching([$user->id]);

        // 2. Sprint'in yeteneklerini kontrol et
        $sprint = $card->sprint;

        if ($sprint && ! empty($sprint->required_skill)) {
            $skillNames = array_map('trim', explode(',', $sprint->required_skill));
            $skillIds = Skill::whereIn('name', $skillNames)->pluck('id')->toArray();

            if (! empty($skillIds)) {
                // Kullanıcının sistemde zaten var olan yeteneklerini çekiyoruz
                $existingSkills = $user->skills()->pluck('skills.id')->toArray();
                $pivotData = [];

                foreach ($skillIds as $id) {
                    if (! in_array($id, $existingSkills)) {
                        $pivotData[$id] = [
                            'proficiency_level' => 1,
                            'tasks_completed' => 0,
                            'expires_at' => now()->addDays(30),
                        ];
                    }
                }

                if (! empty($pivotData)) {
                    $user->skills()->attach($pivotData);
                }
            }
        }

        SprintUpdated::dispatch();

        return redirect()->back();
    }

    // 🌟 GÜNCELLENDİ: MAX LEVEL 10 SINIRI VE SÜRE YENİLEME MANTIĞI 🌟
    public function toggleTaskCompletion(Card $card)
    {
        // 🔒 'complete-task' gate'i tanımlıydı ama hiç çağrılmıyordu.
        Gate::authorize('complete-task', $card);

        if ($card->is_completed) {
            return redirect()->back();
        }

        $card->update([
            'is_completed' => true,
        ]);

        $card->load(['users', 'badges', 'sprint']);

        // 1. ROZET (BADGE) İŞLEMLERİ
        foreach ($card->users as $user) {
            foreach ($card->badges as $badge) {
                $user->badges()->syncWithoutDetaching([
                    $badge->id => [
                        'last_earned_at' => now(),
                        'expires_at' => now()->addDays(60),
                    ],
                ]);
            }
        }

        // 2. 🎮 LEVEL UP & REFRESH MOTORU
        if ($card->sprint && ! empty($card->sprint->required_skill)) {
            $skillNames = array_map('trim', explode(',', $card->sprint->required_skill));
            $requiredSkillIds = Skill::whereIn('name', $skillNames)->pluck('id')->toArray();

            foreach ($card->users as $user) {
                foreach ($requiredSkillIds as $skillId) {

                    $pivot = DB::table('user_skill')
                        ->where('user_id', $user->id)
                        ->where('skill_id', $skillId)
                        ->first();

                    if ($pivot) {
                        $newTasks = $pivot->tasks_completed + 1;
                        $newLevel = $pivot->proficiency_level;
                        $newExpires = $pivot->expires_at;

                        // 🔥 EĞER 3 GÖREV TAMAMLANDIYSA (XP DOLDUYSA)
                        if ($newTasks >= 3) {
                            $newTasks = 0; // Sayacı sıfırla (Paslanma koruması için tekrar kasmaya başlar)
                            $newExpires = now()->addDays(15); // Her halükarda süreyi tazele

                            // 🌟 LEVEL CAP KONTROLÜ: Sadece 10'dan küçükse Level atlat
                            if ($newLevel < 10) {
                                $newLevel += 1;
                            }
                        }

                        // Güncel bilgileri veritabanına yaz
                        DB::table('user_skill')
                            ->where('user_id', $user->id)
                            ->where('skill_id', $skillId)
                            ->update([
                                'tasks_completed' => $newTasks,
                                'proficiency_level' => $newLevel,
                                'expires_at' => $newExpires,
                            ]);
                    }
                }
            }
        }

        \App\Events\SprintUpdated::dispatch();

        return redirect()->back();
    }
}
