<?php

namespace App\Services\Vault;

use App\Models\SprintFile;
use App\Models\User;
use App\Models\VaultAuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Writes the Sprint Vault audit trail (docs/AUDIT.md C-3).
 *
 * FAILURE POLICY - the audit write must never break the operation it records.
 *
 * Every method swallows Throwable and hands it to report(). This is the same
 * decision, for the same reason, as App\Services\Dashboard\DashboardCache::flush():
 * bookkeeping that runs as a side effect of a user action must not be able to
 * turn a successful upload into a 500. A missing audit row is a gap in a
 * report; a failed upload is a broken product.
 *
 * The trade-off is explicit and worth naming: this makes the log
 * BEST-EFFORT, not tamper-evident. It is an operational trail for answering
 * "who touched this file", not evidence for a compliance regime. Anything
 * stronger would need the write inside the same transaction as the operation,
 * which is precisely the coupling rejected above.
 *
 * Note that a DELETE is logged from SprintFileObserver::deleting rather than
 * from the controller: model deletion is the point every in-app deletion path
 * converges on. The one path that bypasses model events entirely - MySQL
 * cascading sprint_files away when a sprint row is deleted - is measured and
 * handled separately in SprintVaultObserver.
 */
class VaultAuditLogger
{
    public function upload(SprintFile $file, ?Request $request = null): void
    {
        $this->record(VaultAuditLog::ACTION_UPLOAD, $file, $request);
    }

    /**
     * Downloads are recorded only when vault.audit.log_downloads is on; see
     * that config entry for the volume-versus-traceability reasoning.
     */
    public function download(SprintFile $file, ?Request $request = null): void
    {
        if (! config('vault.audit.log_downloads', true)) {
            return;
        }

        $this->record(VaultAuditLog::ACTION_DOWNLOAD, $file, $request);
    }

    public function delete(SprintFile $file, ?Request $request = null): void
    {
        $this->record(VaultAuditLog::ACTION_DELETE, $file, $request);
    }

    /**
     * Deletion caused by the database cascading a sprint away. There is no
     * SprintFile model event to hang this on, so the caller passes the rows it
     * read before the cascade ran.
     *
     * @param  iterable<int, SprintFile>  $files
     */
    public function deleteMany(iterable $files, ?Request $request = null): void
    {
        foreach ($files as $file) {
            $this->delete($file, $request);
        }
    }

    private function record(string $action, SprintFile $file, ?Request $request): void
    {
        try {
            $request ??= request();
            $actor = Auth::user();

            VaultAuditLog::create([
                'action' => $action,
                'user_id' => $actor?->getAuthIdentifier(),
                'user_name' => $actor instanceof User ? $actor->name : null,
                'sprint_id' => $file->sprint_id,
                'sprint_file_id' => $file->getKey(),
                // Snapshotted: the foreign keys above are nullOnDelete, so on a
                // delete row they are blanked the moment the file row is gone.
                'file_name' => $file->file_name,
                'file_path' => $file->file_path,
                'file_size' => $file->file_size === null ? null : (int) $file->file_size,
                'ip_address' => $request->ip(),
                'user_agent' => $this->truncateUserAgent($request->userAgent()),
            ]);
        } catch (Throwable $e) {
            // See the class docblock: bookkeeping never breaks the operation.
            report($e);
        }
    }

    /**
     * User-Agent is attacker controlled and unbounded; the column is not.
     */
    private function truncateUserAgent(?string $userAgent): ?string
    {
        if ($userAgent === null || $userAgent === '') {
            return null;
        }

        return mb_substr($userAgent, 0, (int) config('vault.audit.user_agent_max_length', 512));
    }
}
