<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One immutable record of a Sprint Vault operation.
 *
 * Rows outlive the things they describe on purpose: the foreign keys are
 * nullOnDelete and the file's name, path and size are snapshotted into the row
 * itself, so deleting the file (or the sprint, or the account) leaves the
 * account of what happened intact. See the migration for the full rationale.
 *
 * @property int $id
 * @property string $action
 * @property int|null $user_id
 * @property string|null $user_name
 * @property int|null $sprint_id
 * @property int|null $sprint_file_id
 * @property string $file_name
 * @property string|null $file_path
 * @property int|null $file_size
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read \App\Models\User|null $actor
 * @property-read \App\Models\Sprint|null $sprint
 */
class VaultAuditLog extends Model
{
    /**
     * Audit rows are append-only. An updated_at column would suggest they can
     * legitimately be rewritten, so Eloquent is told the column does not exist.
     */
    public const UPDATED_AT = null;

    public const ACTION_UPLOAD = 'upload';

    public const ACTION_DOWNLOAD = 'download';

    public const ACTION_DELETE = 'delete';

    /**
     * @var list<string>
     */
    public const ACTIONS = [
        self::ACTION_UPLOAD,
        self::ACTION_DOWNLOAD,
        self::ACTION_DELETE,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'action',
        'user_id',
        'user_name',
        'sprint_id',
        'sprint_file_id',
        'file_name',
        'file_path',
        'file_size',
        'ip_address',
        'user_agent',
    ];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function sprint(): BelongsTo
    {
        return $this->belongsTo(Sprint::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
