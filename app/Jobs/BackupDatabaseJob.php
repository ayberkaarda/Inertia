<?php

namespace App\Jobs;

use App\Services\Vault\VaultStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Takes a compressed mysqldump of the application database and, alongside it,
 * an archive of the sprint vault; then prunes its own expired artifacts.
 *
 * ------------------------------------------------------------------------
 * WHY THIS EXISTS
 * ------------------------------------------------------------------------
 * docs/AUDIT.md (2.2) records that `database/database.sqlite.bak` is corrupt
 * and unrecoverable, and instructs that no later work may assume the old data
 * can be brought back. This project has therefore already paid for the lesson
 * once, and until this job existed it had no backup of any kind: the MySQL
 * data lived in a single Docker named volume with no second copy anywhere.
 *
 * The scope, the retention window and the disk are argued in config/backup.php.
 * The restore procedure - which has been executed, not merely written down -
 * is in e2e/README.md. A backup nobody has restored is a belief, not a backup.
 *
 * ------------------------------------------------------------------------
 * NEVER PARTIALLY WRITTEN
 * ------------------------------------------------------------------------
 * Every artifact is written to `<final-name>.part` and renamed only after the
 * producing process exited 0 AND the content was checked. A dump truncated by
 * a crash, an OOM kill or a container restart is the worst failure mode here,
 * because from the outside it looks exactly like a good one: right name, right
 * directory, plausible size. The rename is the commit point, so a file bearing
 * the final name is a file that finished.
 *
 * For the database dump the check is the trailer mysqldump writes as its very
 * last line, "-- Dump completed on ...". It is emitted after the final table,
 * so its presence proves the stream was not cut short - which neither a size
 * check nor the exit code alone can prove.
 *
 * ------------------------------------------------------------------------
 * ENCRYPTED AT REST, AND THIS JOB CANNOT READ WHAT IT WROTE
 * ------------------------------------------------------------------------
 * Both artifacts are encrypted to an `age` PUBLIC key before they are
 * committed. The private key is never on this machine, so a process that has
 * compromised the container - or an operator who has copied the backup
 * directory somewhere careless - gets ciphertext and nothing else. That
 * asymmetry is the whole point: a symmetric passphrase would have to live in
 * the same `.env` that sits next to the backups, and would protect nothing.
 *
 * APP_KEY is deliberately NOT reused. It is on the same disk as the artifacts,
 * and it is already the key `messages.body` is encrypted with - Message::casts()
 * declares `'body' => 'encrypted'`, so that is the shipped state and not an
 * intention. Sharing one key between the two roles would turn a single key
 * loss into two separate disasters at once.
 *
 * Encrypt-then-rename, never rename-then-encrypt. The final name remains the
 * commit point, so it never appears on a file that anybody with disk access
 * can read. The plaintext exists only as a `.part` staging file and is
 * unlinked before the ciphertext takes the final name - on the failure paths
 * too. config/backup.php argues what happens when no key is configured.
 *
 * ------------------------------------------------------------------------
 * THE PRUNER ONLY EVER DELETES ITS OWN OUTPUT
 * ------------------------------------------------------------------------
 * Retention runs unattended, deletes files, and does so inside the private
 * disk that also holds the vault. So it never reasons about "old files in the
 * directory". It matches an anchored pattern assembled from the very prefix,
 * scope, database name and timestamp format the writer uses (see
 * filenamePattern()), and skips anything that does not match - an operator's
 * hand-made dump, a scratch file from a restore rehearsal, a README. The age
 * comes from the timestamp INSIDE the filename rather than from mtime, because
 * mtime is an accident of the last copy or rsync that touched the file, while
 * the embedded stamp is when the snapshot was actually taken.
 */
class BackupDatabaseJob implements ShouldQueue
{
    use Queueable;

    /**
     * One attempt. A failed backup must be loud, not retried into a thundering
     * herd of mysqldumps against a database that is already having a bad day;
     * the schedule brings the next attempt around by itself.
     */
    public int $tries = 1;

    public int $timeout;

    /**
     * Filename timestamp. Sortable, filesystem-safe everywhere, and parseable
     * back out by the pruner. Second resolution is enough: two runs inside one
     * second cannot happen behind withoutOverlapping().
     */
    public const TIMESTAMP_FORMAT = 'Y-m-d_His';

    /**
     * mysqldump's own end-of-stream trailer. See "NEVER PARTIALLY WRITTEN".
     */
    public const COMPLETION_MARKER = '-- Dump completed';

    /**
     * Appended to the artifact name once it has been encrypted, so that
     * `.sql.gz` and `.sql.gz.age` are distinguishable at a glance and a
     * restore cannot mistake one for the other.
     */
    public const ENCRYPTED_SUFFIX = '.age';

    /**
     * First bytes of every age v1 file. Checked on the produced ciphertext for
     * the same reason the dump's trailer is checked on the plaintext: a
     * process that exits 0 has not thereby proved it wrote what we asked for.
     */
    public const ENCRYPTION_MARKER = 'age-encryption.org/v1';

    public function __construct()
    {
        // Deliberately LARGER than backup.timeout (the per-process budget).
        // If the two were equal the queue worker could kill the job first and
        // the operator would get "job timed out" with no indication of which
        // process hung. This way the process budget always fires first and
        // names the culprit in the exception.
        $this->timeout = (int) config('backup.timeout', 900) + 300;
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('jobs:backup-database'))
                ->expireAfter($this->timeout + 60)
                ->dontRelease(),
        ];
    }

    public function handle(): void
    {
        $diskName = (string) config('backup.disk', 'local');
        $directory = trim((string) config('backup.directory', 'backups'), '/');

        $root = $this->localRoot($diskName);

        if ($root === null) {
            // Streaming gzip and tar both need a real path on a real
            // filesystem. Rather than half-supporting S3 by buffering a
            // multi-gigabyte dump in memory first, refuse clearly.
            Log::error('backup.unsupported_disk', [
                'disk' => $diskName,
                'reason' => 'backup requires a local-driver disk',
            ]);

            return;
        }

        $disk = Storage::disk($diskName);

        if (! $disk->exists($directory)) {
            $disk->makeDirectory($directory);
        }

        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $database = (string) $connection->getDatabaseName();

        // Pruning is unconditional and runs even when no dump is taken, so a
        // stack that has stopped producing backups also stops accumulating
        // them. It runs FIRST for a blunt reason: it frees the space the new
        // dump is about to need, on the same disk.
        $pruned = $this->prune($disk, $directory, $database);

        if ($driver !== 'mysql') {
            // The test suite runs on sqlite (phpunit.xml) and so does anyone
            // who has not started the stack. That is not worth failing a
            // scheduled job over - but it must not pass silently either, or an
            // environment misconfigured onto sqlite would report healthy
            // backups while producing none.
            Log::warning('backup.skipped', [
                'reason' => 'connection driver is not mysql',
                'driver' => $driver,
                'pruned' => $pruned,
            ]);

            return;
        }

        // Resolved BEFORE anything is dumped, and it throws when the operator
        // asked for encryption but gave no key. Failing here costs nothing:
        // no process has run, no plaintext exists, and the exception names the
        // variable to set. Failing after a fifteen-minute dump would cost that
        // dump every single night.
        $encryption = $this->encryption();

        if ($encryption !== null) {
            $this->probeEncryptor($encryption);
        }

        $stamp = Carbon::now()->format(self::TIMESTAMP_FORMAT);

        $dump = $this->dumpDatabase($root, $directory, $database, $stamp, $connection->getConfig(), $encryption);
        $vault = $this->archiveVault($root, $directory, $database, $stamp, $encryption);

        Log::info('backup.completed', [
            'database' => $database,
            'disk' => $diskName,
            'directory' => $directory,
            'encrypted' => $encryption !== null,
            'recipient' => $encryption['recipient'] ?? null,
            'dump' => $dump,
            'vault' => $vault,
            'pruned' => $pruned,
            'retention_days' => (int) config('backup.retention_days', 7),
        ]);
    }

    // -----------------------------------------------------------------
    // Encryption
    // -----------------------------------------------------------------

    /**
     * The recipient this run will encrypt to, or null when the operator has
     * explicitly accepted plaintext artifacts.
     *
     * Public because "is this artifact readable by anyone who can read the
     * disk" is the question this whole change exists to answer, and it is
     * therefore tested directly rather than only through handle(), which
     * cannot run without a MySQL server.
     *
     * FAIL CLOSED. With no recipient and `backup.encryption.required` left at
     * its default, this throws instead of quietly producing a plaintext dump.
     * The reasoning is argued in config/backup.php; the short version is that
     * a failure announces itself (tries = 1, the job lands in failed_jobs, the
     * scheduler logs it) and is fixed in one command, whereas a plaintext dump
     * that nobody noticed cannot be un-leaked afterwards.
     *
     * @return array{binary: string, recipient: string}|null
     */
    public function encryption(): ?array
    {
        $recipient = trim((string) config('backup.encryption.recipient', ''));

        if ($recipient !== '') {
            return [
                'binary' => (string) config('backup.encryption.binary', 'age'),
                'recipient' => $recipient,
            ];
        }

        if ((bool) config('backup.encryption.required', true)) {
            throw new RuntimeException(
                'backup: refusing to write an unencrypted artifact because no recipient is configured. '
                .'Set BACKUP_ENCRYPTION_RECIPIENT to an age PUBLIC key (generate one with `age-keygen`, '
                .'see e2e/README.md), or set BACKUP_ENCRYPTION_REQUIRED=false to accept plaintext backups.'
            );
        }

        // Not a silent downgrade: every single run says so, and says it at
        // warning level, because the artifact it is about to write is an
        // unencrypted copy of every password hash in the database - plus the
        // message bodies, which survive only as APP_KEY envelopes and so are
        // exactly as protected as the `.env` sitting on the same disk.
        Log::warning('backup.unencrypted', [
            'reason' => 'no recipient configured and BACKUP_ENCRYPTION_REQUIRED is off',
            'consequence' => 'artifacts are readable by anyone who can read the backup directory',
        ]);

        return null;
    }

    /**
     * Proves the encryptor exists, runs, and accepts this recipient - before
     * mysqldump is invoked. Encrypts a few bytes through the real binary with
     * the real recipient, so a typo in the key is caught in milliseconds
     * rather than after the dump it would have thrown away.
     *
     * @param  array{binary: string, recipient: string}  $encryption
     */
    public function probeEncryptor(array $encryption): void
    {
        $process = new Process(
            [$encryption['binary'], '--recipient', $encryption['recipient']],
            base_path(),
            null,
            'neural-link backup encryption probe',
            60
        );

        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                'backup: encryptor probe failed (%s, recipient %s): %s',
                $encryption['binary'],
                $encryption['recipient'],
                trim($process->getErrorOutput()) !== '' ? trim($process->getErrorOutput()) : '(no stderr)'
            ));
        }

        if (! str_starts_with($process->getOutput(), self::ENCRYPTION_MARKER)) {
            throw new RuntimeException(
                'backup: encryptor probe produced something that is not an age file - refusing to run'
            );
        }
    }

    /**
     * Encrypts $plaintext to $ciphertext for the configured recipient.
     *
     * Public for the same reason encryption() is: this is the step that
     * decides whether the artifact on disk is readable, and it is verified by
     * an actual encrypt/decrypt round trip rather than by inspection.
     *
     * @param  array{binary: string, recipient: string}  $encryption
     */
    public function encrypt(string $plaintext, string $ciphertext, array $encryption): void
    {
        $process = new Process(
            [
                $encryption['binary'],

                // A PUBLIC key. age has no flag that could turn this into a
                // decryption capability, so the job physically cannot read
                // back what it just wrote.
                '--recipient', $encryption['recipient'],

                '--output', $ciphertext,
                $plaintext,
            ],
            base_path(),
            null,
            null,
            (int) config('backup.timeout', 900)
        );

        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                'backup: encryption of %s failed: %s',
                basename($plaintext),
                trim($process->getErrorOutput()) !== '' ? trim($process->getErrorOutput()) : '(no stderr)'
            ));
        }

        // Exit 0 is not proof. Read the header back off the produced file, so
        // an empty or truncated output cannot be committed under a final name
        // that promises a restorable artifact.
        $header = (string) @file_get_contents($ciphertext, false, null, 0, strlen(self::ENCRYPTION_MARKER));

        if ($header !== self::ENCRYPTION_MARKER) {
            throw new RuntimeException(
                'backup: encrypted output of '.basename($plaintext).' has no age header - treating it as failed'
            );
        }
    }

    /**
     * Encrypt-then-rename. Turns the verified plaintext `.part` into the
     * committed artifact and returns its path relative to the disk root.
     *
     * The rename stays the commit point, and the plaintext is unlinked BEFORE
     * it happens, so at no moment does a file bearing a final name sit next to
     * a readable copy of itself.
     *
     * @param  array{binary: string, recipient: string}|null  $encryption
     * @return array{relative: string, final: string}
     */
    private function commit(string $root, string $base, string $plainPartial, ?array $encryption): array
    {
        $relative = $base;
        $partial = $plainPartial;

        if ($encryption !== null) {
            $relative = $base.self::ENCRYPTED_SUFFIX;
            $partial = $root.'/'.$relative.'.part';

            try {
                $this->encrypt($plainPartial, $partial, $encryption);
            } catch (Throwable $e) {
                @unlink($partial);
                @unlink($plainPartial);

                throw $e;
            }

            if (! @unlink($plainPartial)) {
                // The ciphertext goes too. Committing it while an unreadable-
                // to-us plaintext twin survives under a `.part` name would
                // leave exactly the artifact this change exists to prevent.
                @unlink($partial);

                throw new RuntimeException("backup: cannot remove the plaintext staging file for {$base}");
            }
        }

        $final = $root.'/'.$relative;

        if (! @rename($partial, $final)) {
            @unlink($partial);

            throw new RuntimeException("backup: cannot commit {$relative}");
        }

        return ['relative' => $relative, 'final' => $final];
    }

    // -----------------------------------------------------------------
    // Database dump
    // -----------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $config
     * @param  array{binary: string, recipient: string}|null  $encryption
     * @return array<string, mixed>
     */
    private function dumpDatabase(
        string $root,
        string $directory,
        string $database,
        string $stamp,
        array $config,
        ?array $encryption
    ): array {
        $base = $directory.'/'.self::filename('db', $database, $stamp).'.sql.gz';
        $partial = $root.'/'.$base.'.part';

        $binary = (string) config('backup.mysqldump_path', 'mysqldump');
        $timeout = (int) config('backup.timeout', 900);

        $process = new Process(
            [
                $binary,
                '--host='.($config['host'] ?? '127.0.0.1'),
                '--port='.($config['port'] ?? 3306),
                '--user='.($config['username'] ?? 'root'),

                // An InnoDB-consistent snapshot that does not lock the
                // application out: one transaction with a consistent read
                // view, rather than --lock-tables, which would block every
                // writer for the whole dump.
                '--single-transaction',

                // Stream rows instead of buffering a whole table client side.
                // The point of the gzip stream below is constant memory, and
                // --quick is the half of that bargain mysqldump has to keep.
                '--quick',

                // Without this, mysqldump queries INFORMATION_SCHEMA.FILES,
                // which needs the server-wide PROCESS privilege. A backup that
                // demands a superuser-shaped grant is a backup that will be
                // run as one; this keeps the required grant small.
                '--no-tablespaces',

                // A schema is not just tables. Omitting these restores a
                // database missing behaviour nobody notices until it is
                // needed.
                '--routines',
                '--triggers',
                '--events',

                '--default-character-set='.($config['charset'] ?? 'utf8mb4'),
                $database,
            ],
            base_path(),

            // The password goes in the ENVIRONMENT, not on the command line.
            // Argv is world readable through /proc on Linux, so --password=...
            // leaks the database credentials to every other process in the
            // container for the whole duration of the dump. MYSQL_PWD is
            // honoured by both mysqldump and mariadb-dump.
            ['MYSQL_PWD' => (string) ($config['password'] ?? '')],
            null,
            $timeout
        );

        $handle = gzopen($partial, 'wb6');

        if ($handle === false) {
            throw new RuntimeException("backup: cannot open {$partial} for writing");
        }

        $tail = '';
        $stderr = '';

        try {
            $process->run(function (string $type, string $buffer) use ($handle, &$tail, &$stderr, $process): void {
                if ($type === Process::ERR) {
                    $stderr .= $buffer;

                    return;
                }

                gzwrite($handle, $buffer);

                // Keep only a trailing window: enough to see the completion
                // marker, small enough that a 10 GB dump costs 512 bytes here.
                $tail = substr($tail.$buffer, -512);

                // Symfony buffers everything it hands to this callback. Left
                // alone, dumping a large database would hold the entire dump
                // in PHP memory on top of writing it out.
                $process->clearOutput();
            });
        } catch (Throwable $e) {
            gzclose($handle);
            @unlink($partial);

            throw $e;
        }

        gzclose($handle);

        if (! $process->isSuccessful()) {
            @unlink($partial);

            throw new RuntimeException(sprintf(
                'backup: %s exited %s: %s',
                $binary,
                var_export($process->getExitCode(), true),
                trim($stderr) !== '' ? trim($stderr) : '(no stderr)'
            ));
        }

        if (! str_contains($tail, self::COMPLETION_MARKER)) {
            @unlink($partial);

            throw new RuntimeException(
                'backup: dump exited 0 but has no completion trailer - treating it as truncated'
            );
        }

        // Integrity first, encryption second, rename last.
        $committed = $this->commit($root, $base, $partial, $encryption);

        return [
            'file' => $committed['relative'],
            'encrypted' => $encryption !== null,
            'bytes' => (int) (@filesize($committed['final']) ?: 0),

            // mysqldump writes harmless notices to stderr on a SUCCESSFUL run
            // (the deprecated-alias notice, the TLS notice). They are recorded
            // rather than treated as failure, so a NEW warning is visible in
            // the log without every run looking like an error.
            'stderr' => $this->truncate(trim($stderr)),
        ];
    }

    // -----------------------------------------------------------------
    // Vault archive
    // -----------------------------------------------------------------

    /**
     * @param  array{binary: string, recipient: string}|null  $encryption
     * @return array<string, mixed>
     */
    private function archiveVault(
        string $root,
        string $directory,
        string $database,
        string $stamp,
        ?array $encryption
    ): array {
        if (! (bool) config('backup.vault.enabled', true)) {
            return ['skipped' => 'disabled'];
        }

        $vaultRoot = $this->localRoot(VaultStorage::DISK);

        if ($vaultRoot === null || ! is_dir($vaultRoot.'/'.VaultStorage::DIRECTORY)) {
            return ['skipped' => 'absent'];
        }

        $bytes = $this->vaultBytes();
        $max = (int) config('backup.vault.max_bytes', 0);

        if ($max > 0 && $bytes > $max) {
            // Loud, and NOT a failure: the database dump above already
            // succeeded and must not be thrown away because the vault outgrew
            // its ceiling. config/backup.php argues why a ceiling exists.
            Log::warning('backup.vault_too_large', [
                'bytes' => $bytes,
                'bytes_human' => VaultStorage::formatBytes($bytes),
                'max_bytes' => $max,
            ]);

            return ['skipped' => 'too_large', 'bytes' => $bytes];
        }

        $base = $directory.'/'.self::filename('vault', $database, $stamp).'.tar.gz';
        $partial = $root.'/'.$base.'.part';

        // -C the private root and archive the "dropbox" member, so the paths
        // INSIDE the archive are exactly the `sprint_files.file_path` values
        // stored in the database. A restore is then a plain extraction into
        // storage/app/private with nothing to rewrite.
        $process = new Process(
            ['tar', '-czf', $partial, '-C', $vaultRoot, VaultStorage::DIRECTORY],
            base_path(),
            null,
            null,
            (int) config('backup.timeout', 900)
        );

        $process->run();

        if (! $process->isSuccessful()) {
            @unlink($partial);

            throw new RuntimeException(
                'backup: vault archive failed: '.(trim($process->getErrorOutput()) ?: '(no stderr)')
            );
        }

        // The vault archive carries the same uploads the dump's rows point at,
        // so it gets the same treatment: encrypt, then commit.
        $committed = $this->commit($root, $base, $partial, $encryption);

        return [
            'file' => $committed['relative'],
            'encrypted' => $encryption !== null,
            'bytes' => (int) (@filesize($committed['final']) ?: 0),
            'source_bytes' => $bytes,
        ];
    }

    private function vaultBytes(): int
    {
        $disk = VaultStorage::disk();
        $total = 0;

        foreach ($disk->allFiles(VaultStorage::DIRECTORY) as $path) {
            $total += (int) $disk->size($path);
        }

        return $total;
    }

    // -----------------------------------------------------------------
    // Retention
    // -----------------------------------------------------------------

    /**
     * Deletes expired artifacts THIS JOB PRODUCED, and nothing else.
     *
     * Public because retention is the destructive half of the feature and is
     * therefore tested directly, rather than only through handle(), which
     * cannot run without a MySQL server.
     *
     * @param  \Illuminate\Contracts\Filesystem\Filesystem  $disk
     * @return array<string, mixed>
     */
    public function prune($disk, string $directory, string $database): array
    {
        $days = (int) config('backup.retention_days', 7);

        if ($days <= 0) {
            return ['enabled' => false];
        }

        $pattern = self::filenamePattern($database);
        $cutoff = Carbon::now()->subDays($days);

        // A `.part` file is a crashed run's debris. It is never a backup, so
        // it is not kept for the retention window - but it is still only ever
        // removed when it matches this job's own pattern, and only once it is
        // far too old to belong to a run still in flight.
        $partialCutoff = Carbon::now()->subDay();

        $deleted = [];
        $kept = 0;
        $foreign = 0;

        foreach ($disk->files($directory) as $path) {
            $name = basename($path);
            $isPartial = str_ends_with($name, '.part');
            $candidate = $isPartial ? substr($name, 0, -5) : $name;

            if (preg_match($pattern, $candidate, $matches) !== 1) {
                $foreign++;

                continue;
            }

            $taken = Carbon::createFromFormat(self::TIMESTAMP_FORMAT, $matches['stamp']);

            if (! $taken instanceof Carbon) {
                $foreign++;

                continue;
            }

            if ($taken->greaterThan($isPartial ? $partialCutoff : $cutoff)) {
                $kept++;

                continue;
            }

            $disk->delete($path);
            $deleted[] = $name;
        }

        return [
            'enabled' => true,
            'retention_days' => $days,
            'deleted' => count($deleted),
            'deleted_files' => $deleted,
            'kept' => $kept,
            'ignored_foreign' => $foreign,
        ];
    }

    // -----------------------------------------------------------------
    // Naming
    // -----------------------------------------------------------------

    /**
     * `neural-link-db-inertia-2026-08-26_150931`
     *
     * The database name is part of the name on purpose. The dump and the vault
     * archive of one run share a timestamp, so a snapshot SET is obvious at a
     * glance, and a restore cannot silently pair a dump from one environment
     * with a vault archive from another.
     */
    public static function filename(string $scope, string $database, string $stamp): string
    {
        return implode('-', [
            (string) config('backup.prefix', 'neural-link'),
            $scope,
            self::sanitize($database),
            $stamp,
        ]);
    }

    /**
     * The exact set of names this job can produce - and therefore the exact
     * set the pruner is allowed to delete. Anchored at both ends.
     *
     * The `.age` suffix is OPTIONAL rather than required, for two reasons.
     * Artifacts written before encryption existed are still this job's own
     * output and must still expire on schedule; and an operator who has
     * deliberately turned encryption off (config/backup.php) must not silently
     * accumulate backups forever. Both remain anchored, so widening the
     * pattern by one optional literal suffix does not widen what the pruner
     * may touch: every other file in the directory is still ignored.
     */
    public static function filenamePattern(string $database): string
    {
        return '/^'
            .preg_quote((string) config('backup.prefix', 'neural-link'), '/')
            .'\-(?P<scope>db|vault)\-'
            .preg_quote(self::sanitize($database), '/')
            .'\-(?P<stamp>\d{4}\-\d{2}\-\d{2}_\d{6})'
            .'\.(?:sql|tar)\.gz'
            .'(?:'.preg_quote(self::ENCRYPTED_SUFFIX, '/').')?$/';
    }

    /**
     * Database names come from configuration rather than from user input, but
     * they still end up inside a filesystem path. Anything outside this set is
     * replaced rather than escaped, so no separator or traversal sequence can
     * survive into a name the pruner then has to reason about.
     */
    private static function sanitize(string $value): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_]+/', '_', $value) ?? '';

        return $clean !== '' ? $clean : 'database';
    }

    /**
     * Absolute filesystem root of a local-driver disk, or null when the disk
     * is not local (S3 and friends have no path to stream into).
     */
    private function localRoot(string $disk): ?string
    {
        if ((string) config("filesystems.disks.{$disk}.driver") !== 'local') {
            return null;
        }

        $root = config("filesystems.disks.{$disk}.root");

        return is_string($root) && $root !== '' ? rtrim($root, '/\\') : null;
    }

    private function truncate(string $value, int $length = 500): string
    {
        return strlen($value) > $length ? substr($value, 0, $length).'...' : $value;
    }
}
