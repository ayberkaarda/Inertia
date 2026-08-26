<?php

namespace App\Jobs;

use App\Services\Vault\VaultStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Finds vault files that exist on the private disk but have no sprint_files
 * row (docs/AUDIT.md C-4).
 *
 * REPORT-ONLY BY DEFAULT. THIS IS THE WHOLE DESIGN.
 *
 * The job is a reconciler between two systems that can disagree, and a wrong
 * match here does not mean a stale report, it means somebody's file is gone
 * for good. Every plausible source of a wrong match is a reason to look
 * first and delete later:
 *
 *   - a database restored from a slightly older snapshot than the disk,
 *   - a sprint_files row written with a path this class did not predict,
 *   - a bug in this very query.
 *
 * So $delete defaults to false, deletion requires the flag to be passed
 * explicitly at construction, and the scheduled run in routes/console.php is
 * the dry run. Turning the sweeper into a deleter is a human decision taken
 * after reading a report, not a default.
 *
 * THE RACE THAT WOULD MAKE DRY RUN LIE
 *
 * An upload writes the bytes BEFORE the sprint_files row is committed, so a
 * sweep landing in that window would see a file with no row and call a
 * perfectly good upload an orphan. Anything younger than
 * vault.orphan_sweep.min_age_minutes (1 hour) is therefore skipped and counted
 * separately, so the report says what it ignored rather than quietly
 * shrinking.
 *
 * COST
 *
 * Paths are resolved against the database in chunks - one `whereIn(file_path)`
 * per chunk, not one query per file. The disk listing itself is materialised in
 * memory; at the 10 MB per-file ceiling a vault large enough for that to matter
 * would be measured in terabytes, so the trade is accepted rather than
 * engineered around.
 */
class SweepOrphanVaultFilesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    /**
     * @param  bool  $delete  Opt-in destructive mode. Leave false to report only.
     */
    public function __construct(public bool $delete = false) {}

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('jobs:sweep-orphan-vault-files'))
                ->expireAfter(1200)
                ->dontRelease(),
        ];
    }

    public function handle(): void
    {
        $disk = VaultStorage::disk();

        if (! $disk->exists(VaultStorage::DIRECTORY)) {
            return;
        }

        $chunkSize = max(1, (int) config('vault.orphan_sweep.chunk_size', 500));
        $minAgeMinutes = max(0, (int) config('vault.orphan_sweep.min_age_minutes', 60));
        $cutoff = now()->subMinutes($minAgeMinutes)->getTimestamp();

        $orphans = [];
        $orphanBytes = 0;
        $deleted = 0;
        $skippedTooNew = 0;
        $scanned = 0;

        foreach (array_chunk($disk->allFiles(VaultStorage::DIRECTORY), $chunkSize) as $chunk) {
            $scanned += count($chunk);

            $known = array_flip(
                DB::table('sprint_files')
                    ->whereIn('file_path', $chunk)
                    ->pluck('file_path')
                    ->all()
            );

            foreach ($chunk as $path) {
                if (isset($known[$path])) {
                    continue;
                }

                if ($this->lastModified($disk, $path) > $cutoff) {
                    $skippedTooNew++;

                    continue;
                }

                $orphans[] = $path;
                $orphanBytes += $this->size($disk, $path);

                if ($this->delete && $disk->delete($path)) {
                    $deleted++;
                }
            }
        }

        $sample = (int) config('vault.orphan_sweep.report_sample', 20);

        Log::info('vault.orphan_sweep', [
            'mode' => $this->delete ? 'delete' : 'dry-run',
            'scanned' => $scanned,
            'orphans' => count($orphans),
            'orphan_bytes' => $orphanBytes,
            'orphan_bytes_human' => VaultStorage::formatBytes($orphanBytes),
            'deleted' => $deleted,
            'skipped_too_new' => $skippedTooNew,
            'min_age_minutes' => $minAgeMinutes,
            'sample' => array_slice($orphans, 0, $sample),
            'sample_truncated' => count($orphans) > $sample,
        ]);
    }

    /**
     * A file removed by something else between the listing and the stat call
     * must not abort the whole sweep.
     */
    private function lastModified(mixed $disk, string $path): int
    {
        try {
            return (int) $disk->lastModified($path);
        } catch (Throwable $e) {
            report($e);

            // Unknown age is treated as "too new": never destructive on a guess.
            return PHP_INT_MAX;
        }
    }

    private function size(mixed $disk, string $path): int
    {
        try {
            return (int) $disk->size($path);
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }
}
