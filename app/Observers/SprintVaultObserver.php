<?php

namespace App\Observers;

use App\Models\Sprint;
use App\Models\SprintFile;
use App\Services\Vault\VaultAuditLogger;
use App\Services\Vault\VaultStorage;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reclaims a sprint's vault files when the sprint itself is deleted
 * (docs/AUDIT.md C-4), and records what was destroyed.
 *
 * THE MEASUREMENT THAT FORCED THIS CLASS TO EXIST
 *
 * sprint_files.sprint_id is declared cascadeOnDelete, so `$sprint->delete()`
 * (SprintController::destroy) removes the child rows inside the database. This
 * was measured, not assumed: deleting a sprint that owned one file removed the
 * sprint_files row (1 -> 0) while SprintFile's `deleting` and `deleted`
 * listeners fired ZERO times. Eloquent never sees a row the engine deleted on
 * its own, so SprintFileObserver - the class that normally unlinks the bytes
 * and writes the audit entry - is blind to this path entirely. It is the same
 * lesson belongsToMany attach/sync taught in Phase 2 (see the "KATMAN 3" note
 * in AppServiceProvider): a database-level write produces no model event.
 *
 * The fix has to hook the parent, which does emit events:
 *
 *  deleting - the child rows still exist, so this is the last moment they can
 *             be read. One indexed query reads them and the audit trail is
 *             written before the cascade erases the evidence.
 *  deleted  - the sprint is gone; the whole "dropbox/{id}" folder is removed.
 *
 * WHY DELETE THE FOLDER RATHER THAN THE FILES ONE BY ONE
 *
 * Every vault path is built as VaultStorage::sprintDirectory($sprint->id),
 * whose only variable segment is an integer primary key, so that folder
 * contains this sprint's files and nothing else. Removing the folder is one
 * filesystem call instead of N, and it also reclaims anything that had already
 * been orphaned inside it. It cannot reach another sprint's data.
 */
class SprintVaultObserver
{
    public function __construct(private readonly VaultAuditLogger $audit) {}

    public function deleting(Sprint $sprint): void
    {
        try {
            // Read directly instead of through $sprint->files: the relation is
            // not eager loaded here and Model::preventLazyLoading() is on
            // outside production.
            $files = SprintFile::query()
                ->where('sprint_id', $sprint->getKey())
                ->get();

            $this->audit->deleteMany($files);
        } catch (Throwable $e) {
            // Never block a sprint deletion because its audit trail failed.
            report($e);
        }
    }

    public function deleted(Sprint $sprint): void
    {
        $directory = VaultStorage::sprintDirectory((int) $sprint->getKey());

        $purge = function () use ($directory): void {
            try {
                $disk = VaultStorage::disk();

                if ($disk->exists($directory)) {
                    $disk->deleteDirectory($directory);
                }
            } catch (Throwable $e) {
                report($e);
            }
        };

        // A rollback after the folder was already removed would restore the
        // sprint and its file rows while the bytes were gone for good.
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($purge);

            return;
        }

        $purge();
    }
}
