<?php

namespace App\Http\Controllers;

use App\Models\Sprint;
use App\Models\SprintFile;
use App\Policies\SprintFilePolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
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
        $accessibleSprints = SprintFilePolicy::accessibleSprints($user)
            ->with(['files.uploader'])
            ->latest()
            ->get();

        return Inertia::render('Dropbox/Index', [
            'sprints' => $accessibleSprints,
        ]);
    }

    public function store(Request $request, Sprint $sprint)
    {
        // 🌟 KALKAN: "sprint aktif mi" + "yükleyen o sprintte görevli mi" kuralının
        // ikisi de SprintFilePolicy::create() içinde; 403 mesajları korunuyor.
        Gate::authorize('create', [SprintFile::class, $sprint]);

        // 1. Kurşun geçirmez doğrulama (Maks 10MB)
        $request->validate([
            'file' => 'required|file|mimes:jpg,jpeg,png,webp,pdf,doc,docx,zip,txt|max:10240',
        ]);

        // 2. Dosyayı sunucuya kaydet
        $file = $request->file('file');
        $path = $file->store('dropbox/'.$sprint->id, 'local');

        // 3. Veritabanına işle
        $sprint->files()->create([
            'user_id' => Auth::id(),
            'file_name' => $file->getClientOriginalName(),
            'file_path' => $path,
            'file_type' => $file->extension(),
            'file_size' => $file->getSize(),
        ]);

        return back()->with('message', 'File uploaded successfully! 🚀');
    }

    /**
     * 🌟 KORUMALI İNDİRME: Dosyalar artık private diskte (storage/app/private) durduğu
     * için public bir URL'leri yok. İndirme yalnızca bu endpoint üzerinden,
     * index() ile birebir aynı erişim kuralı uygulanarak yapılır.
     */
    public function download(SprintFile $file)
    {
        // 🌟 GÜVENLİK DUVARI: index() ile AYNI kural, aynı kaynaktan (SprintFilePolicy::view).
        Gate::authorize('view', $file);

        if (! Storage::disk('local')->exists($file->file_path)) {
            abort(404);
        }

        return Storage::disk('local')->download(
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

        if (Storage::disk('local')->exists($file->file_path)) {
            Storage::disk('local')->delete($file->file_path);
        }

        $file->delete();

        return back()->with('message', 'File deleted successfully.');
    }
}
