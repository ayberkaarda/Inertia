<?php

namespace App\Policies;

use App\Models\Sprint;
use App\Models\SprintFile;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;

/**
 * Vault (Dropbox) yetkilendirmesinin TEK kaynağı.
 *
 * Önceden "kullanıcı bu sprint'te görevli mi?" sorgusu DropboxController'ın
 * index() ve download() metotlarında birebir tekrarlanıyor, store() ise
 * `$sprint->tasks()->whereHas('users', ...)` ile aynı kuralı üçüncü bir
 * yazımla ifade ediyordu. Üçü de artık accessibleSprints() üzerinden geçiyor.
 */
class SprintFilePolicy
{
    /**
     * Kullanıcının erişebildiği sprint'lerin sorgusu — vault erişiminin tek tanımı.
     *
     * Listeleme (index) satır satır Policy çağıramayacağı için kural bir
     * Eloquent sorgusu olarak burada duruyor; view()/create() de aynı sorguyu
     * tek bir sprint'e daraltarak kullanıyor. Böylece "yalnızca sprint'in
     * görevlerinde yer alan kullanıcı erişir" kuralı tek yerde tanımlı.
     *
     * @return Builder<Sprint>
     */
    public static function accessibleSprints(User $user): Builder
    {
        return Sprint::whereHas('tasks.users', function ($query) use ($user) {
            $query->where('users.id', $user->id);
        });
    }

    /**
     * Sprint'in vault'una erişim (listeleme yetkisi).
     */
    public function viewVault(User $user, Sprint $sprint): bool
    {
        return static::accessibleSprints($user)->whereKey($sprint->getKey())->exists();
    }

    /**
     * Dosya indirme: index() ile BİREBİR aynı kural.
     */
    public function view(User $user, SprintFile $file): Response
    {
        return static::accessibleSprints($user)->whereKey($file->sprint_id)->exists()
            ? Response::allow()
            : Response::deny('Just the assigned users can download files from this sprint.');
    }

    /**
     * Dosya yükleme: sprint aktif olmalı VE kullanıcı o sprint'te görevli olmalı.
     */
    public function create(User $user, Sprint $sprint): Response
    {
        if ($sprint->status !== 'active') {
            return Response::deny('This sprint has expired. You cannot upload new files to the vault.');
        }

        return $this->viewVault($user, $sprint)
            ? Response::allow()
            : Response::deny('Just the assigned users can upload files to this sprint.');
    }

    /**
     * Dosya silme: sprint aktif olmalı VE yalnızca yükleyen silebilir.
     */
    public function delete(User $user, SprintFile $file): Response
    {
        if ($file->sprint->status !== 'active') {
            return Response::deny('This sprint has expired. You cannot delete files from the vault.');
        }

        return $file->user_id === $user->id
            ? Response::allow()
            : Response::deny('Just the uploader can delete this file.');
    }
}
