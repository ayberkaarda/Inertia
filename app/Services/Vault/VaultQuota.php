<?php

namespace App\Services\Vault;

use App\Models\Sprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Vault capacity accounting (docs/AUDIT.md C-2).
 *
 * Before this class the only limit in the whole feature was a per-file 10 MB
 * validation rule; nothing anywhere summed file_size, so a sprint could hold
 * an unbounded number of 10 MB files.
 *
 * TWO LIMITS, ONE QUERY
 *
 * The check runs on EVERY upload, so its cost is part of the request budget.
 * Both the sprint total and the uploader's share of it are produced by a
 * single aggregate statement over sprint_files - one conditional SUM beside
 * one plain SUM - rather than by two queries or, worse, by loading the rows
 * and summing in PHP:
 *
 *     select coalesce(sum(file_size), 0)                                  as sprint_bytes,
 *            coalesce(sum(case when user_id = ? then file_size else 0 end), 0) as user_bytes
 *       from sprint_files
 *      where sprint_id = ?
 *
 * The WHERE is served by the existing sprint_files_sprint_id_foreign index,
 * so the scan is confined to the one sprint. No extra index is added for it
 * on purpose: a composite (sprint_id, file_size) index would be covering, but
 * its leftmost column is a foreign key column, which is exactly the shape that
 * makes MySQL discard the foreign key's own single-column index and turns a
 * later rollback into errno 1553 (see
 * 2026_08_26_090000_add_performance_indexes). A covering index is not worth
 * re-entering that trap for a range this small.
 *
 * Deliberately NOT transactional. Two uploads racing each other can both read
 * the same "before" total and land a few megabytes over the line. The
 * alternative - locking the sprint's rows for the duration of a file upload -
 * would serialise uploads per sprint to buy exactness in a limit that is a
 * capacity guard rail, not an accounting ledger. Overshoot is bounded by the
 * per-file ceiling times the number of concurrent uploads.
 */
class VaultQuota
{
    public static function sprintLimit(): int
    {
        return (int) config('vault.quota.sprint_bytes');
    }

    public static function userLimit(): int
    {
        return (int) config('vault.quota.user_bytes');
    }

    /**
     * Current usage of one sprint's vault, plus one user's share of it.
     *
     * @return array{sprint_bytes: int, user_bytes: int}
     */
    public function usage(int $sprintId, int $userId): array
    {
        /** @var object{sprint_bytes: mixed, user_bytes: mixed}|null $row */
        $row = DB::table('sprint_files')
            ->where('sprint_id', $sprintId)
            ->selectRaw('coalesce(sum(file_size), 0) as sprint_bytes')
            ->selectRaw('coalesce(sum(case when user_id = ? then file_size else 0 end), 0) as user_bytes', [$userId])
            ->first();

        return [
            'sprint_bytes' => (int) ($row->sprint_bytes ?? 0),
            'user_bytes' => (int) ($row->user_bytes ?? 0),
        ];
    }

    /**
     * Rejects an upload that would push either limit over.
     *
     * Thrown as a ValidationException on the `file` key, so the client gets a
     * 422 with a message it already knows how to render (Dropbox/Index.jsx
     * shows errors.file under the drop zone) instead of a 500 or a bare abort.
     *
     * @throws ValidationException
     */
    public function assertCanStore(Sprint $sprint, int $userId, int $incomingBytes): void
    {
        $usage = $this->usage((int) $sprint->getKey(), $userId);

        $sprintLimit = self::sprintLimit();
        $userLimit = self::userLimit();

        if ($sprintLimit < $usage['sprint_bytes'] + $incomingBytes) {
            throw ValidationException::withMessages([
                'file' => sprintf(
                    'This sprint vault is full. Limit %s, already used %s, this file is %s.',
                    VaultStorage::formatBytes($sprintLimit),
                    VaultStorage::formatBytes($usage['sprint_bytes']),
                    VaultStorage::formatBytes($incomingBytes),
                ),
            ]);
        }

        if ($userLimit < $usage['user_bytes'] + $incomingBytes) {
            throw ValidationException::withMessages([
                'file' => sprintf(
                    'You have reached your share of this sprint vault. Limit %s, already used %s, this file is %s.',
                    VaultStorage::formatBytes($userLimit),
                    VaultStorage::formatBytes($usage['user_bytes']),
                    VaultStorage::formatBytes($incomingBytes),
                ),
            ]);
        }
    }
}
