<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SprintFile extends Model
{
    protected $guarded = [];

    /**
     * Dosyalar private diskte (storage/app/private) tutuluyor ve indirme yalnızca
     * dropbox.download endpoint'inden yapılıyor. Bu yüzden dahili depolama yolunun
     * Inertia props'u ile tarayıcıya sızmasına gerek yok.
     */
    protected $hidden = ['file_path'];

    public function sprint()
    {
        return $this->belongsTo(Sprint::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
