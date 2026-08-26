<?php

namespace App\Observers;

use App\Models\SprintFile;
use App\Services\Vault\VaultAuditLogger;
use App\Services\Vault\VaultStorage;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keeps the private disk in step with the sprint_files table, and records the
 * deletion while the row still exists (docs/AUDIT.md C-3, C-4).
 *
 * WHY AN OBSERVER RATHER THAN CONTROLLER CODE
 *
 * DropboxController::destroy() used to unlink the file itself. That works for
 * exactly one caller. Deleting the model is the point every in-app deletion
 * path converges on, so hanging both the audit write and the unlink there
 * makes it structurally impossible for a future caller to delete a row and
 * silently leave its bytes behind. Registered with #[ObservedBy] on the model,
 * so there is no provider wiring to forget either.
 *
 * WHY `deleting` FOR THE AUDIT AND `deleted` FOR THE UNLINK
 *
 * The audit row snapshots name/path/size, which are only readable while the
 * model is loaded - hence `deleting`. The unlink waits for `deleted`, i.e.
 * until the database has actually accepted the delete. The reverse order would
 * mean that a failing DELETE leaves a row pointing at bytes that no longer
 * exist: unrecoverable data loss. This way the worst case is an orphan on
 * disk, which is recoverable and is precisely what SweepOrphanVaultFilesJob
 * reports.
 *
 * TRANSACTIONS
 *
 * If the delete happens inside a transaction, the unlink is deferred until
 * commit; a rollback would otherwise restore the row while the bytes were
 * already gone. Today's caller (DropboxController::destroy) runs no
 * transaction, so this is future-proofing, not a live requirement.
 */
class SprintFileObserver
{
    public function __construct(private readonly VaultAuditLogger $audit) {}

    public function deleting(SprintFile $file): void
    {
        $this->audit->delete($file);
    }

    public function deleted(SprintFile $file): void
    {
        $path = (string) $file->file_path;

        if ($path === '') {
            return;
        }

        $unlink = function () use ($path): void {
            try {
                $disk = VaultStorage::disk();

                if ($disk->exists($path)) {
                    $disk->delete($path);
                }
            } catch (Throwable $e) {
                // An unreachable disk must not turn "file deleted" into a 500.
                // The leftover bytes are an orphan, and the sweeper reports it.
                report($e);
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($unlink);

            return;
        }

        $unlink();
    }
}
