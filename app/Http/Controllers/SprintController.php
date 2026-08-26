<?php

namespace App\Http\Controllers;

use App\Actions\Sprints\ChangeSprintStatusAction;
use App\Actions\Sprints\CreateSprintAction;
use App\Actions\Tasks\ChangeTaskStatusAction;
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
use Illuminate\Validation\Rule;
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

        $createSprint(
            $request->sprintName(),
            $request->endDate(),
            $request->requiredSkill(),
            $request->user()?->id,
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

    /**
     * Görev durumu geçişi: todo / in_progress / done.
     *
     * Rota adı tarihsel olarak `toggle-completion` ve öyle KALIYOR — adı
     * değiştirmek rota tanımına dokunmayı gerektirir. Uç artık bir toggle
     * değil, hedef durumu alan bir geçiş ucudur.
     *
     * Geriye dönük uyumluluk: gövde boş gelirse hedef `done` kabul edilir, yani
     * eski çağrı (`PATCH /tasks/{card}/toggle-completion` gövdesiz) birebir eski
     * davranışı verir.
     *
     * Yetki DEĞİŞMEDİ: üç geçişin üçü de aynı 'complete-task' gate'inden geçer.
     * Ayrı bir "görevi başlat" yetkisi icat etmek mevcut yetki modelini tek
     * taraflı genişletmek olurdu; UI'daki canComplete kuralı da bu gate'in
     * birebir aynası.
     */
    public function toggleTaskCompletion(Request $request, Card $card, ChangeTaskStatusAction $changeStatus)
    {
        // 🔒 'complete-task' gate'i tanımlıydı ama hiç çağrılmıyordu.
        Gate::authorize('complete-task', $card);

        $validated = $request->validate([
            'status' => ['sometimes', 'string', Rule::in(Card::STATUSES)],
        ]);

        $changeStatus($card, $validated['status'] ?? Card::STATUS_DONE);

        return redirect()->back();
    }
}
