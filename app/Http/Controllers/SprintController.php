<?php

namespace App\Http\Controllers;

use App\Actions\Sprints\ChangeSprintStatusAction;
use App\Actions\Sprints\CreateSprintAction;
use App\Actions\Tasks\CompleteTaskAction;
use App\Actions\Tasks\CreateSprintTaskAction;
use App\Actions\Tasks\JoinTaskAction;
use App\Events\SprintUpdated;
use App\Http\Requests\Sprints\AssignUserToTaskRequest;
use App\Http\Requests\Sprints\StoreSprintRequest;
use App\Http\Requests\Sprints\StoreSprintTaskRequest;
use App\Http\Requests\Sprints\UpdateSprintRequest;
use App\Http\Requests\Sprints\UpdateSprintStatusRequest;
use App\Http\Requests\Sprints\UpdateSprintTaskRequest;
use App\Models\Badge;
use App\Models\Card;
use App\Models\Skill;
use App\Models\Sprint;
use App\Models\User;
use App\Services\Sprints\SprintStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Sprint ve sprint görevleri (Card) uçları.
 *
 * Controller'ın tek işi kaldı: YETKİ -> DOĞRULAMA -> ACTION -> YANIT.
 *
 * Kurallar:
 *  - Yetkilendirme burada, tek yerde. FormRequest'lerin authorize()'ı true;
 *    gerekçesi StoreSprintRequest docblock'unda.
 *  - Doğrulama App\Http\Requests\Sprints altındaki FormRequest'lerde.
 *  - İş mantığı App\Actions altında. Action ölçütü: dallanma, birden çok
 *    yazma ya da aggregate dışına taşan yan etki. Tek satırlık saf CRUD
 *    (update/destroy/assign) burada kalıyor — onlar için Action dolaylılıktan
 *    başka bir şey getirmezdi.
 *  - SprintUpdated broadcast'ini "yazan taraf" atar: Action'lı uçlarda
 *    Action'ın içinde, buradaki saf CRUD uçlarında ise satır içinde.
 */
class SprintController extends Controller
{
    /**
     * @deprecated Bunun yerine App\Services\Sprints\SprintStatus kullanın.
     * Geriye dönük uyumluluk için bırakıldı.
     *
     * @var array<int, string>
     */
    public const SPRINT_STATUSES = SprintStatus::ALL;

    public function index()
    {
        // tasks.users ekleyerek göreve katılanların fotoğraflarını da çekiyoruz
        $sprints = Sprint::with(['tasks.users'])->latest()->get();

        return Inertia::render('Sprints/Index', [
            'initialSprints' => $sprints,
            'availableBadges' => Badge::pluck('name'),
            'availableSkills' => Skill::pluck('name'),
        ]);
    }

    public function store(StoreSprintRequest $request, CreateSprintAction $createSprint)
    {
        Gate::authorize('create-sprint');

        $validated = $request->validated();

        $createSprint(
            (string) $validated['name'],
            (string) $validated['end_date'],
            isset($validated['required_skill']) ? (string) $validated['required_skill'] : null,
        );

        return redirect()->route('sprints.index');
    }

    public function update(UpdateSprintRequest $request, Sprint $sprint)
    {
        Gate::authorize('create-sprint');

        // 🔒 Mass assignment koruması: $request->all() yerine SADECE doğrulanmış
        // alanlar yazılır. Aksi halde istemci 'status' gibi alanları dışarıdan
        // ezebiliyordu (status yalnızca updateStatus üzerinden değişmeli).
        $sprint->update($request->validated());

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

    public function updateStatus(
        UpdateSprintStatusRequest $request,
        Sprint $sprint,
        ChangeSprintStatusAction $changeStatus,
    ) {
        // 🔒 KRİTİK: Buraya kadar hiçbir yetki kontrolü yoktu. Herhangi bir giriş
        // yapmış kullanıcı istediği sprinti 'completed' yapıp içindeki TÜM taskları
        // otomatik bitirebiliyordu.
        Gate::authorize('create-sprint'); // = sadece admin

        $changeStatus($sprint, $request->status());

        return redirect()->back();
    }

    public function storeTask(StoreSprintTaskRequest $request, Sprint $sprint, CreateSprintTaskAction $createTask)
    {
        // 🔒 'create-task' gate'i AppServiceProvider'da tanımlıydı ama hiç çağrılmıyordu.
        Gate::authorize('create-task');

        /** @var User|null $creator */
        $creator = $request->user();

        $createTask($sprint, $request->title(), $request->complexityLevel(), $creator);

        return redirect()->route('sprints.index');
    }

    public function updateTask(UpdateSprintTaskRequest $request, Card $card)
    {
        Gate::authorize('edit-task', $card);

        $card->update($request->validated());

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

    public function assignUserToTask(AssignUserToTaskRequest $request, Card $card)
    {
        Gate::authorize('assign-tasks');

        $card->users()->syncWithoutDetaching([$request->userId()]);

        SprintUpdated::dispatch();

        return redirect()->back();
    }

    public function joinTask(Request $request, Card $card, JoinTaskAction $joinTask)
    {
        /** @var User $user */
        $user = $request->user();

        $joinTask($card, $user);

        return redirect()->back();
    }

    public function toggleTaskCompletion(Card $card, CompleteTaskAction $completeTask)
    {
        // 🔒 'complete-task' gate'i tanımlıydı ama hiç çağrılmıyordu.
        Gate::authorize('complete-task', $card);

        $completeTask($card);

        return redirect()->back();
    }
}
