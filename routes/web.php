<?php

use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\Api\AiInsightsController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\TalentMatrixController;
use App\Http\Controllers\Api\WorkspaceController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SprintController;
use App\Http\Controllers\UserController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// 🌍 PUBLIC
Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

// 🔒 AUTH REQUIRED
Route::middleware(['auth', 'verified'])->group(function () {

    Route::get('/dashboard', fn () => Inertia::render('Dashboard'))->name('dashboard');
    // ⚠️ KULLANIMDAN KALDIRILDI — gerçek JSON API artık /api/v1/dashboard.
    // Bu iki takma ad yalnızca geriye dönük uyumluluk için duruyor:
    // tarayıcıda açık kalmış sekmeler ve önbellekteki eski JS paketleri
    // hâlâ bu yolları çağırıyor (public/build içindeki derlenmiş paketler
    // dahil). Yanıt gövdesi bilinçli olarak eski, zarfsız hâlinde bırakıldı;
    // yanıtlar "Deprecation" + "Link: rel=successor-version" başlığı taşır.
    Route::get('/dashboard-stats', [DashboardController::class, 'legacyIndex']);
    Route::get('/api/dashboard', [DashboardController::class, 'legacyIndex'])->name('api.dashboard');
    Route::get('/workspaces', [WorkspaceController::class, 'index'])->name('workspaces.index');
    Route::get('/ai-insights', [AiInsightsController::class, 'index'])->name('ai.index');
    Route::get('/talent-matrix', [TalentMatrixController::class, 'index'])->name('talent-matrix.index');
    Route::get('/user-profile/{id}', [UserController::class, 'show'])->name('user.profile');

    // SPRINT & TASKS
    Route::get('/sprints', [SprintController::class, 'index'])->name('sprints.index');
    Route::post('/sprints', [SprintController::class, 'store']);
    Route::put('/sprints/{sprint}', [SprintController::class, 'update']);
    Route::delete('/sprints/{sprint}', [SprintController::class, 'destroy']);
    Route::put('/sprints/{sprint}/status', [SprintController::class, 'updateStatus']);
    Route::post('/sprints/{sprint}/tasks', [SprintController::class, 'storeTask']);
    Route::put('/tasks/{card}', [SprintController::class, 'updateTask']);
    Route::delete('/tasks/{card}', [SprintController::class, 'destroyTask']);
    Route::post('/tasks/{card}/join', [SprintController::class, 'joinTask'])->name('tasks.join');
    Route::patch('/tasks/{card}/toggle-completion', [SprintController::class, 'toggleTaskCompletion']);
    Route::post('/tasks/{card}/assign', [SprintController::class, 'assignUserToTask'])->name('tasks.assign');

    // PROFILE
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::post('/user/avatar', [ProfileController::class, 'updateAvatar'])->name('profile.avatar.update');

    // 🛠️ ADMIN PANEL (TÜM YOLLAR USERMANAGEMENT'A ÇIKAR)
    Route::get('/admin/users', [UserManagementController::class, 'index'])->name('admin.users');
    Route::post('/admin/users', [UserManagementController::class, 'store'])->name('admin.users.store');
    Route::put('/admin/users/{user}/role', [UserManagementController::class, 'updateRole'])->name('admin.users.role');
    Route::delete('/admin/users/{user}', [UserManagementController::class, 'destroy'])->name('admin.users.destroy');

    // Skill Management
    Route::post('/admin/skills', [UserManagementController::class, 'storeSkill'])->name('admin.skills.store');
    Route::delete('/admin/skills/{skill}', [UserManagementController::class, 'destroySkill'])->name('admin.skills.destroy');
    Route::post('/admin/users/{user}/skills', [UserManagementController::class, 'syncSkills'])->name('admin.users.skills');

    // Badge Management (Artık UserManagementController İçindeki Metotlar Kullanılıyor)
    Route::post('/admin/badges', [UserManagementController::class, 'storeBadge'])->name('admin.badges.store');
    Route::delete('/admin/badges/{badge}', [UserManagementController::class, 'destroyBadge'])->name('admin.badges.destroy');
    Route::post('/admin/users/{user}/badges', [UserManagementController::class, 'syncBadges'])->name('admin.users.badges');

    // NOTIFICATIONS & CHAT
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead'])->name('notifications.mark-all-read');
    Route::get('/inbox', [ChatController::class, 'index'])->name('chat.inbox');
    Route::get('/chat/{receiver}', [ChatController::class, 'show'])->name('chat.show');
    Route::post('/chat/{conversation}/message', [ChatController::class, 'store'])->middleware('throttle:30,1')->name('chat.store');
    Route::post('/chat/{conversation}/read', [\App\Http\Controllers\ChatController::class, 'markAsRead']);

    // ⚠️ KULLANIMDAN KALDIRILDI — gerçek JSON API artık
    // POST /api/v1/ai/recommendations. Eski düz gövde ve {"error": "..."}
    // hata şekli, önbellekteki eski paketler için korunuyor.
    Route::post('/api/ai/recommendations', [AiInsightsController::class, 'getRecommendations'])->name('ai.recommendations');

    // DROPBOXXX
    // DROPBOX ROUTES
    Route::get('/dropbox', [\App\Http\Controllers\DropboxController::class, 'index'])->name('dropbox.index');
    Route::post('/dropbox/{sprint}', [\App\Http\Controllers\DropboxController::class, 'store'])->name('dropbox.store');
    // Dosyalar private diskte (storage/app/private) tutulur; indirme SADECE bu korumalı endpoint'ten.
    //
    // throttle:30,1 — yetki kontrolü "kim indirebilir"i çözüyor ama "ne kadar
    // indirebilir"i çözmüyordu: sprintte görevli bir kullanıcı 10MB'lık dosyaları
    // döngüde çekerek hem bant genişliğini hem de her indirmede bir satır yazan
    // denetim tablosunu şişirebilirdi. Sınır chat/message ucundaki desenle aynı
    // (dakikada 30): insan kullanımının çok üstünde — bir vault sayfasındaki tüm
    // dosyaları arka arkaya açmak bile bunun altında kalır — ama kullanıcı başına
    // en kötü durumu ~300 MB/dakika ile sınırlıyor.
    Route::get('/dropbox/file/{file}/download', [\App\Http\Controllers\DropboxController::class, 'download'])
        ->middleware('throttle:30,1')
        ->name('dropbox.download');
    Route::delete('/dropbox/file/{file}', [\App\Http\Controllers\DropboxController::class, 'destroy'])->name('dropbox.destroy');

});

require __DIR__.'/auth.php';
