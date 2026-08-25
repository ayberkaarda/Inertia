<?php

namespace App\Http\Controllers;

use App\Models\Sprint;
use App\Models\SprintFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class DropboxController extends Controller
{
    public function index()
    {
        $user = Auth::user();

        // 🌟 GÜVENLİK DUVARI: Sadece kullanıcının görev aldığı sprintleri getir
        $accessibleSprints = Sprint::with(['files.uploader'])
            ->whereHas('tasks.users', function ($q) use ($user) {
                $q->where('users.id', $user->id);
            })
            ->latest()
            ->get();

        return Inertia::render('Dropbox/Index', [
            'sprints' => $accessibleSprints,
        ]);
    }

    public function store(Request $request, Sprint $sprint)
    {
        // 🌟 YENİ KALKAN: Sprint süresi dolduysa işlemi tamamen reddet!
        if ($sprint->status !== 'active') {
            abort(403, 'This sprint has expired. You cannot upload new files to the vault.');
        }

        // 1. Kurşun geçirmez doğrulama (Maks 10MB)
        $request->validate([
            'file' => 'required|file|mimes:jpg,jpeg,png,webp,pdf,doc,docx,zip,txt|max:10240',
        ]);

        // 2. Çift Dikiş Güvenlik: Yükleme yapan adam o sprintte mi?
        $hasAccess = $sprint->tasks()->whereHas('users', function ($q) {
            $q->where('users.id', Auth::id());
        })->exists();

        if (! $hasAccess) {
            abort(403, 'Just the assigned users can upload files to this sprint.');
        }

        // 3. Dosyayı sunucuya kaydet
        $file = $request->file('file');
        $path = $file->store('dropbox/'.$sprint->id, 'local');

        // 4. Veritabanına işle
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
        $user = Auth::user();

        // 🌟 GÜVENLİK DUVARI: index() ile AYNI kural — sadece o sprintte görevi olan kullanıcı
        $hasAccess = Sprint::whereKey($file->sprint_id)
            ->whereHas('tasks.users', function ($q) use ($user) {
                $q->where('users.id', $user->id);
            })
            ->exists();

        if (! $hasAccess) {
            abort(403, 'Just the assigned users can download files from this sprint.');
        }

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
        // 🌟 YENİ KALKAN: Sprint süresi dolduysa içeriden dosya sildirme!
        if ($file->sprint->status !== 'active') {
            abort(403, 'This sprint has expired. You cannot delete files from the vault.');
        }

        // Sadece dosyayı yükleyen silebilir
        if ($file->user_id !== Auth::id()) {
            abort(403, 'Just the uploader can delete this file.');
        }

        if (Storage::disk('local')->exists($file->file_path)) {
            Storage::disk('local')->delete($file->file_path);
        }

        $file->delete();

        return back()->with('message', 'File deleted successfully.');
    }
}
