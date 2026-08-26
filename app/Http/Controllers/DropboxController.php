<?php

namespace App\Http\Controllers;

use App\Models\Sprint;
use App\Models\SprintFile;
use App\Policies\SprintFilePolicy;
use App\Services\Vault\VaultAuditLogger;
use App\Services\Vault\VaultQuota;
use App\Services\Vault\VaultStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class DropboxController extends Controller
{
    public function index()
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        // 🌟 GÜVENLİK DUVARI: "sadece kullanıcının görev aldığı sprintler" kuralı
        // artık SprintFilePolicy::accessibleSprints() içinde tek yerde tanımlı;
        // download() da aynı sorguyu kullanıyor.
        //
        // Kota kullanımı DB agregasyonuyla geliyor: withSum her sprint için
        // ilişkili bir alt sorgu üretir, yani listeleme kaç sprint dönerse
        // dönsün TEK sorgu kalır (dosya satırlarını PHP'de toplamak N+1
        // olurdu, dosya sistemini taramak ise çok daha pahalı).
        $accessibleSprints = SprintFilePolicy::accessibleSprints($user)
            ->with(['files.uploader'])
            ->withSum('files as vault_used_bytes', 'file_size')
            ->withSum(
                ['files as vault_user_bytes' => fn ($query) => $query->where('user_id', $user->id)],
                'file_size'
            )
            ->latest()
            ->get();

        return Inertia::render('Dropbox/Index', [
            'sprints' => $accessibleSprints,
            'quota' => [
                'sprint_bytes' => VaultQuota::sprintLimit(),
                'user_bytes' => VaultQuota::userLimit(),
                'max_file_bytes' => $this->maxFileSizeKilobytes() * 1024,
            ],
        ]);
    }

    public function store(Request $request, Sprint $sprint, VaultQuota $quota, VaultAuditLogger $audit)
    {
        // 🌟 KALKAN: "sprint aktif mi" + "yükleyen o sprintte görevli mi" kuralının
        // ikisi de SprintFilePolicy::create() içinde; 403 mesajları korunuyor.
        Gate::authorize('create', [SprintFile::class, $sprint]);

        // 1. Kurşun geçirmez doğrulama. mimes: içerik tabanlı MIME sniffing yapar;
        //    dosya başına üst sınır artık config/vault.php'de, kota ile aynı yerde.
        $request->validate([
            'file' => 'required|file|mimes:jpg,jpeg,png,webp,pdf,doc,docx,zip,txt|max:'.$this->maxFileSizeKilobytes(),
        ]);

        $file = $request->file('file');

        // 2. Kapasite. Dosya başına 10MB tek başına bir sınır değildi: sprint
        //    başına sınırsız sayıda 10MB'lık dosya yüklenebiliyordu (AUDIT C-2).
        //    Aşım 500 değil, 422 + anlamlı mesaj döner (ValidationException).
        $quota->assertCanStore($sprint, (int) Auth::id(), (int) $file->getSize());

        // 3. Dosyayı private diske kaydet (yol tamamen sunucu üretimi: sprint
        //    id'si integer, dosya adı Laravel'in hash'i).
        $path = $file->store(VaultStorage::sprintDirectory((int) $sprint->getKey()), VaultStorage::DISK);

        // 4. Veritabanına işle
        /** @var SprintFile $record Sprint::files() jenerik anotasyon taşımıyor. */
        $record = $sprint->files()->create([
            'user_id' => Auth::id(),
            'file_name' => $file->getClientOriginalName(),
            'file_path' => $path,
            'file_type' => $file->extension(),
            'file_size' => $file->getSize(),
        ]);

        // 5. Denetim izi. Patlarsa yükleme başarılı sayılmaya devam eder —
        //    gerekçesi VaultAuditLogger docblock'unda.
        $audit->upload($record, $request);

        return back()->with('message', 'File uploaded successfully! 🚀');
    }

    /**
     * 🌟 KORUMALI İNDİRME: Dosyalar artık private diskte (storage/app/private)
     * durduğu için public bir URL'leri yok. İndirme yalnızca bu endpoint
     * üzerinden, index() ile birebir aynı erişim kuralı uygulanarak yapılır.
     *
     * Rota üzerinde throttle:30,1 var; gerekçesi routes/web.php'de.
     */
    public function download(SprintFile $file, Request $request, VaultAuditLogger $audit)
    {
        // 🌟 GÜVENLİK DUVARI: index() ile AYNI kural, aynı kaynaktan (SprintFilePolicy::view).
        Gate::authorize('view', $file);

        $disk = VaultStorage::disk();

        if (! $disk->exists($file->file_path)) {
            abort(404);
        }

        // Yalnızca gerçekten teslim edilen dosya loglanır: 403 ve 404 yolları
        // buraya ulaşmaz, dolayısıyla log "kim neyi ALDI" sorusunu yanıtlar.
        $audit->download($file, $request);

        return $disk->download(
            $file->file_path,
            $this->sanitizeDownloadName($file->file_name)
        );
    }

    /**
     * file_name kolonu, kullanıcının yüklediği orijinal adı sanitize edilmeden tutuyor.
     * Content-Disposition header'ının manipüle edilmesini (CRLF injection, path ayıracı
     * ile klasör kaçışı) engellemek için indirme anında temizliyoruz.
     */
    private function sanitizeDownloadName(?string $name): string
    {
        $name = (string) $name;
        $name = str_replace([DIRECTORY_SEPARATOR, '\\', '/', '"'], '', $name); // path ayıracı + header quote kaçışı
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name);                // kontrol karakterleri (CR, LF, NUL...)
        $name = trim($name, ' .');                                            // ".." ve gizli dosya kaçışları

        return $name !== '' ? mb_substr($name, 0, 200) : 'download';
    }

    public function destroy(SprintFile $file)
    {
        // 🌟 KALKAN: "sprint aktif mi" + "yalnızca yükleyen silebilir" kuralları
        // SprintFilePolicy::delete() içinde; 403 mesajları korunuyor.
        Gate::authorize('delete', $file);

        // Fiziksel dosyanın silinmesi ve denetim kaydı artık App\Observers\
        // SprintFileObserver'da: model silme, uygulama içindeki BÜTÜN silme
        // yollarının birleştiği nokta. Burada tutulsalardı yalnızca bu tek
        // çağıran için geçerli olurlardı.
        $file->delete();

        return back()->with('message', 'File deleted successfully.');
    }

    private function maxFileSizeKilobytes(): int
    {
        return (int) config('vault.max_file_size_kb', 10240);
    }
}
