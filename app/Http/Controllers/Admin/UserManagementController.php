<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Badge;
use App\Models\Skill;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class UserManagementController extends Controller
{
    /**
     * The hard-coded owner account. Already special-cased by destroy() and
     * updateRole(); named here so the three places agree on one spelling.
     */
    public const OWNER_EMAIL = 'inertia@test.com';

    /**
     * Session key carrying a freshly generated temporary password from the
     * POST that produced it to the GET that renders it. See resetPassword().
     */
    public const PASSWORD_RESET_FLASH = 'admin.password_reset';

    /**
     * Alphabet for generated temporary passwords.
     *
     * 0/O and 1/l/I are absent on purpose. An admin has to get this value to a
     * locked-out human somehow - read down a phone line, typed into a chat
     * window, copied off a screen - and a character pair that cannot be told
     * apart in most fonts turns "reset the password" into "reset it again".
     * 57 symbols still leave far more entropy than anything here needs.
     */
    private const PASSWORD_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

    /**
     * Length of a generated temporary password.
     *
     * 20 characters over the alphabet above is ~116 bits. That is absurd for a
     * credential meant to live minutes - and deliberately so: the cost of the
     * extra characters is paid once, by one admin, while the cost of getting
     * it wrong is an account handed to whoever guesses first.
     */
    private const PASSWORD_LENGTH = 20;

    public function index()
    {
        Gate::authorize('manage-users');

        $users = User::with(['badges', 'skills'])->get();
        $allBadges = Badge::all();
        $allSkills = Skill::all();

        return Inertia::render('Admin/UserManagement', [
            'users' => $users,
            'allBadges' => $allBadges,
            'allSkills' => $allSkills,

            // Present for exactly one render, on the redirect that follows a
            // reset, and never stored anywhere else. See resetPassword().
            'passwordReset' => session(self::PASSWORD_RESET_FLASH),
        ]);
    }

    public function store(Request $request)
    {
        Gate::authorize('manage-users');

        // 1. Kurşun Geçirmez Doğrulama (Validation)
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            // Rule::unique ile tablo ve kolonu doğrudan belirtiyoruz (En güvenli yol)
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => 'required|string|min:8',
            'role' => 'required|string|in:user,admin,observer',
        ], [
            // Laravel'in standart İngilizce hatası yerine bizim mesajımız dönsün
            'email.unique' => 'Kral, bu e-posta adresi sistemde zaten var, başka dene!',
        ]);

        // 2. MySQL Duvarına Karşı Kalkan (Try-Catch)
        try {
            User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'role' => $validated['role'],
            ]);

            return back()->with('message', 'User created successfully! 🚀');

        } catch (QueryException $e) {
            // Eğer MySQL 1062 (Duplicate Entry - Çift Kayıt) hatası fırlatırsa 500 yemesin diye burada yakalıyoruz
            if ($e->errorInfo[1] == 1062) {
                return back()
                    ->withErrors(['email' => 'Veritabanında bu e-posta ile çakışan bir kayıt var! Lütfen farklı bir e-posta deneyin.'])
                    ->withInput();
            }

            // Başka bir SQL hatasıysa sistemi durdur
            throw $e;
        }
    }

    public function storeBadge(Request $request)
    {
        Gate::authorize('manage-users');

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'category' => 'required|in:frontend,backend,devops,general',
            'icon' => 'required|image|mimes:png,jpg,jpeg,svg|max:2048',
        ]);

        $path = $request->file('icon')->store('badges', 'public');

        Badge::create([
            'name' => $validated['name'],
            'category' => $validated['category'],
            'icon' => $path,
        ]);

        return back()->with('message', 'Badge created successfully! 🏆');
    }

    public function storeSkill(Request $request)
    {
        Gate::authorize('manage-users');

        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:skills,name',

            // `skills.category` is enum('hard','soft'), NOT NULL and without a
            // default (create_skills_table), so it has to arrive with the
            // request - an insert that omits it is rejected by the database.
            // It is required rather than defaulted on purpose: category is the
            // skill's TYPE and is an axis of its own, independent of `domain`
            // (see App\Models\Skill), so guessing one here would manufacture
            // data instead of recording it.
            'category' => 'required|in:hard,soft',
        ]);

        Skill::create([
            'name' => $validated['name'],
            'category' => $validated['category'],
        ]);

        return back()->with('message', 'Skill created successfully! 🎯');
    }

    public function destroySkill(Skill $skill)
    {
        Gate::authorize('manage-users');
        $skill->delete();

        return back()->with('message', 'Skill deleted successfully.');
    }

    public function destroy(User $user)
    {
        Gate::authorize('manage-users');

        if ($user->email === self::OWNER_EMAIL) {
            return redirect()->back()->with('error', 'System Override: owner role cannot be deleted!');
        }

        if ($user->id === Auth::id()) {
            return redirect()->back()->with('error', 'You cannot delete yourself!');
        }

        $user->delete();

        return redirect()->back()->with('message', 'User deleted successfully.');
    }

    /**
     * Issues a new temporary password for a user and shows it to the admin ONCE.
     *
     * ------------------------------------------------------------------------
     * WHY THIS ENDPOINT HAD TO EXIST
     * ------------------------------------------------------------------------
     * MAIL_MAILER=log. The forgot-password flow does not merely go somewhere
     * unusual - it goes to storage/logs/laravel.log, which no user can read.
     * From the outside it looks like it worked, which is worse than an error.
     * Combined with the fact that accounts are opened by hand from this very
     * page, a user who forgets their password had exactly no way back in and
     * no way to be let back in. This closes that hole with the mechanism the
     * project already uses for everything else about accounts: an admin acting
     * from the admin panel.
     *
     * ------------------------------------------------------------------------
     * OBSERVER MUST NOT REACH THIS - AND IS STOPPED TWICE
     * ------------------------------------------------------------------------
     * The `manage-users` gate is intentionally open to observers so they can
     * SEE this page (AppServiceProvider, gate 3). Read-only-ness is enforced
     * elsewhere: ObserverMiddleware rejects every non-GET request in the `web`
     * group. Handing out a password is about as far from read-only as this
     * application gets, so it must not be the only guard.
     *
     * Hence the explicit check below. It is not a second permission and it is
     * not a new ability - it is the same role rule, restated at the only place
     * where being wrong costs an account. The middleware is global config: one
     * refactor that moves this route out of the `web` group, or reorders the
     * stack, silently turns read-only observers into password issuers. A check
     * in the method cannot be lost that way.
     * Both layers are tested: see Tests\Feature\AdminPasswordResetTest.
     *
     * ------------------------------------------------------------------------
     * THE OWNER ACCOUNT IS **NOT** PROTECTED FROM THIS. THAT IS THE DECISION.
     * ------------------------------------------------------------------------
     * destroy() and updateRole() both refuse to touch inertia@test.com. It
     * would be easy to copy that line here. It would also be wrong, for three
     * reasons:
     *
     *   1. Those two guards prevent LOSS - an owner that cannot be deleted and
     *      cannot be demoted. A reset is the opposite operation: it is the
     *      recovery path. Protecting the owner from recovery does not preserve
     *      the account, it strands it. And because the owner also cannot be
     *      deleted and recreated, a locked-out owner would be permanently
     *      unreachable - the single irrecoverable state in the whole system,
     *      created by a guard meant to prevent exactly that.
     *
     *   2. It buys no security. A reset grants no privilege the actor lacks:
     *      only an admin can reach this code, and an admin can already create
     *      another admin, reset any other admin, and change any role. The
     *      owner account is not more powerful than an admin - it is merely
     *      undeletable and undemotable, and neither of those is affected here.
     *
     *   3. The owner is the account the protection exists for. It is the
     *      guaranteed admin, seeded by DatabaseSeeder; if it is locked out,
     *      there may be no other admin to open a door with.
     *
     * A compromised admin session is a real threat, but it is not a threat
     * this guard would mitigate - see (2). It is mitigated by the audit line
     * below, which names actor and target for every reset.
     *
     * ------------------------------------------------------------------------
     * SESSIONS ARE INVALIDATED, AND WHY IT IS DONE THIS WAY
     * ------------------------------------------------------------------------
     * `Auth::logoutOtherDevices()` is the wrong tool: it operates on the
     * CURRENTLY authenticated user and needs that user's plaintext password.
     * Here the actor is an admin and the subject is somebody else, whose
     * password is exactly what nobody knows. It cannot apply.
     *
     * What is done instead is two things, one per kind of credential:
     *
     *   - The remember-me token is rotated. That is the long-lived one: a
     *     recaller cookie survives browser restarts for five years by default,
     *     so leaving it alone would mean a "reset" account that any old device
     *     still walks straight into. Rotating it invalidates every recaller
     *     cookie ever issued to this user, immediately and on every device.
     *
     *   - Live sessions die on their next request, because routes/web.php runs
     *     the `auth.session` middleware, which compares the session's recorded
     *     password hash against the user's current one. Changing the hash here
     *     is what makes that comparison fail. The middleware had to be added
     *     for this to be true - without it, changing a password in Laravel
     *     leaves every existing session logged in, which would have made this
     *     endpoint a password change rather than a lock-out. See the comment
     *     on the route group.
     *
     * That ordering matters for the compromised-account case, which is the
     * other half of why an admin resets a password: a reset that leaves the
     * intruder's session alive has accomplished nothing at all.
     */
    public function resetPassword(User $user)
    {
        Gate::authorize('manage-users');

        $actor = Auth::user();

        if ($actor === null || $actor->role === 'observer') {
            return redirect()->back()->with('error', 'You are in observer mode. You cant do that! 🛡️');
        }

        // Mirrors the self-delete guard in destroy(). An admin who wants to
        // change their OWN password has a working, current-password-protected
        // form at /profile; routing that through here would invalidate the
        // session they are sitting in and hand them a temporary password they
        // never needed.
        if ($user->id === $actor->id) {
            return redirect()->back()->with('error', 'Use your profile page to change your own password.');
        }

        $temporary = self::generateTemporaryPassword();

        $user->forceFill([
            'password' => Hash::make($temporary),

            // Not fillable, and not optional - see "SESSIONS ARE INVALIDATED".
            'remember_token' => Str::random(60),
        ])->save();

        // Handing out a credential is the single most abusable action on this
        // page, so it is the one action that leaves a trail. Actor and target
        // are both named; the password itself is NEVER logged - a log file is
        // exactly the durable, widely-readable place this value must not go.
        Log::warning('admin.password_reset', [
            'actor_id' => $actor->id,
            'actor_email' => $actor->email,
            'target_id' => $user->id,
            'target_email' => $user->email,
            'target_is_owner' => $user->email === self::OWNER_EMAIL,
        ]);

        // Flashed, not persisted: the value lives in the admin's own session
        // for exactly one request - the redirect back to index(), which reads
        // it, renders it and lets it expire. The plaintext exists in the
        // response body and in the session store for that one hop and is
        // written nowhere else, which is what "shown once" has to mean if it
        // is going to mean anything.
        return redirect()->back()->with(self::PASSWORD_RESET_FLASH, [
            'user_id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'password' => $temporary,
        ]);
    }

    /**
     * A cryptographically random temporary password.
     *
     * random_int() and not str_shuffle()/rand()/array_rand(): those draw from
     * the Mersenne Twister, whose internal state is recoverable from a handful
     * of outputs. A password generator seeded by a predictable PRNG is a
     * password generator in name only, and this one's entire job is to produce
     * a value an attacker cannot anticipate.
     *
     * The modulo-bias trap is avoided by construction: random_int() takes the
     * bound directly and draws uniformly within it, rather than folding a
     * wider random value into range.
     */
    private static function generateTemporaryPassword(): string
    {
        $alphabet = self::PASSWORD_ALPHABET;
        $max = strlen($alphabet) - 1;
        $password = '';

        for ($i = 0; $i < self::PASSWORD_LENGTH; $i++) {
            $password .= $alphabet[random_int(0, $max)];
        }

        return $password;
    }

    public function destroyBadge(Badge $badge)
    {
        Gate::authorize('manage-users');

        if ($badge->icon && Storage::disk('public')->exists($badge->icon)) {
            Storage::disk('public')->delete($badge->icon);
        }

        $badge->delete();

        return back()->with('message', 'Badge deleted successfully.');
    }

    public function updateRole(Request $request, User $user)
    {
        Gate::authorize('manage-users');
        $request->validate(['role' => 'required|in:admin,user,observer']);

        if ($user->email === self::OWNER_EMAIL && $request->role !== 'admin') {
            return redirect()->back()->with('error', 'System Override: owner role cannot be changed!');
        }

        $user->update(['role' => $request->role]);

        return redirect()->back()->with('message', 'User role updated successfully.');
    }

    public function syncBadges(Request $request, User $user)
    {
        Gate::authorize('manage-users');

        $request->validate([
            'badge_ids' => 'array',
            'badge_ids.*' => 'exists:badges,id',
        ]);

        $syncData = [];
        if ($request->has('badge_ids')) {
            foreach ($request->badge_ids as $id) {
                $syncData[$id] = [
                    'last_earned_at' => now(),
                    'expires_at' => now()->addDays(60),
                ];
            }
        }

        $user->badges()->sync($syncData);

        return redirect()->back()->with('message', 'User badges updated successfully.');
    }

    public function syncSkills(Request $request, User $user)
    {
        Gate::authorize('manage-users');

        $request->validate([
            'skills' => 'array',
            'skills.*.id' => 'required|exists:skills,id',
            'skills.*.level' => 'required|integer|min:1|max:10',
        ]);

        $syncData = [];
        if ($request->has('skills')) {
            foreach ($request->skills as $skillData) {
                $syncData[$skillData['id']] = [
                    'proficiency_level' => $skillData['level'],
                    'tasks_completed' => 0,
                    'expires_at' => now()->addDays(30),
                ];
            }
        }

        $user->skills()->sync($syncData);

        return redirect()->back()->with('message', 'User skills updated successfully.');
    }
}
