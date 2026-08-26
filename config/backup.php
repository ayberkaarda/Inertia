<?php

/*
|--------------------------------------------------------------------------
| Database & vault backups
|--------------------------------------------------------------------------
|
| This project has already lost data once. docs/AUDIT.md (2.2) records that
| `database/database.sqlite.bak` is corrupt ("database disk image is
| malformed") and unrecoverable, and states plainly that no future work may
| assume the old data can be brought back. Until now the replacement for that
| lost .bak was nothing at all: the MySQL container has a named volume and no
| dump was ever taken.
|
| WHAT THIS PROTECTS AGAINST — AND WHAT IT DOES NOT
|
| The artifacts land on the application container's own disk
| (storage/app/private/backups). That covers the failures this project has
| actually suffered and is about to risk again: a bad migration, a destructive
| seeder, a mistaken DELETE, a table dropped during the schema work that
| docs/ROADMAP.md schedules after this one. It does NOT cover loss of the host
| or of the disk itself — for that the operator has to copy the artifacts off
| the machine, which is an operations step and is documented as one in
| e2e/README.md. Saying so here is the point: a backup whose limits are
| undocumented gets trusted for things it cannot do.
|
*/

return [

    /*
    | Disk and directory the artifacts are written to.
    |
    | The `local` disk is storage/app/private (config/filesystems.php), the same
    | private root the vault uses. That directory is already covered by
    | storage/app/private/.gitignore ("*" + "!.gitignore"), so a dump can never
    | be committed by accident — verified by a test rather than by eye, see
    | Tests\Feature\BackupTest::test_backup_directory_is_git_ignored.
    |
    | Nothing web-facing serves this disk; there is no route that maps to it.
    | A dump is a copy of every row in the database, including the password
    | hashes that docs/E2E-DESIGN.md flags as crown jewels, so it must never
    | end up under storage/app/public. The message bodies in it are no longer
    | readable text: `messages.body` now stores an APP_KEY envelope, because
    | Message::casts() declares `'body' => 'encrypted'`. That is a real second
    | layer, but it is not a substitute for the one below - APP_KEY sits on
    | THIS disk, so it only protects a dump that has travelled away from the
    | `.env` next to it.
    */
    'disk' => env('BACKUP_DISK', 'local'),
    'directory' => env('BACKUP_DIRECTORY', 'backups'),

    /*
    | How long an artifact is kept, in days.
    |
    | Seven days is chosen against the detection window, not against storage
    | cost: the loss modes above (bad migration, wrong seeder, stray DELETE)
    | are noticed within a working week, and a corruption nobody noticed for
    | longer is one whose "good" copy would already have been overwritten by
    | a daily rotation anyway. Set to 0 to disable pruning entirely.
    */
    'retention_days' => (int) env('BACKUP_RETENTION_DAYS', 7),

    /*
    | Filename prefix. THE PRUNER'S SAFETY DEPENDS ON THIS.
    |
    | Retention deletes files, and this directory is on the private disk next
    | to real user data, so the pruner is never allowed to reason about "old
    | files". It matches a strict anchored pattern built from this prefix and
    | from the timestamp format the writer itself uses, and deletes only what
    | it could have produced. Anything else in the directory - an operator's
    | manual dump, a restore scratch file, a README - is left untouched.
    |
    | See App\Jobs\BackupDatabaseJob::filenamePattern().
    */
    'prefix' => env('BACKUP_PREFIX', 'neural-link'),

    /*
    | Seconds a single dump may take before the process is killed.
    |
    | The job's own $timeout is deliberately larger (see the class), so that a
    | hung mysqldump is killed by this budget - with a log line naming it - and
    | not by the queue worker killing the whole job with no explanation.
    */
    'timeout' => (int) env('BACKUP_TIMEOUT', 900),

    /*
    | Absolute path or bare name of the mysqldump binary.
    |
    | Verified present in the app image: `which mysqldump` -> /usr/bin/mysqldump
    | (Alpine, mariadb-client, which also provides /usr/bin/mariadb-dump). The
    | override exists for hosts where it is not on PATH, so a deployment does
    | not have to patch the job to point at it.
    */
    'mysqldump_path' => env('BACKUP_MYSQLDUMP_PATH', 'mysqldump'),

    /*
    |--------------------------------------------------------------------------
    | Encryption at rest — ASYMMETRIC, and the job holds only the public half
    |--------------------------------------------------------------------------
    |
    | Everything above protects the artifact from being LOST. This block
    | protects it from being READ. A dump is a copy of every row in the
    | database — password hashes, vault paths, message envelopes that APP_KEY
    | alone reopens, the whole business — and it sits on disk for seven days,
    | is archived alongside the vault's raw uploads, gets copied to a laptop
    | during a restore rehearsal, and gets shipped off-host by whatever the
    | operator uses for that. Any one of those copies is the breach.
    |
    | WHY ASYMMETRIC, AND WHY NOT APP_KEY
    |
    | The encrypting side holds a PUBLIC key. It can write a backup and it
    | physically cannot read one back. A symmetric secret would have to be
    | readable by this process, which means it lives in the `.env` sitting in
    | the same directory tree as the backups it "protects" — anyone who can
    | read the artifact can read the key beside it, and the protection is
    | theatre. APP_KEY is excluded for the same reason plus one more: it is on
    | this disk, and it is ALREADY carrying a load — it is the key every
    | message body in the database is encrypted with (Message::casts(),
    | `'body' => 'encrypted'`). That is no longer a plan, it is the shipped
    | state, which is exactly why it must not take a second job: one leaked
    | APP_KEY would open every conversation AND every backup in one go.
    |
    | WHY `age` AND NOT GPG
    |
    |   - One package, one static binary (Alpine `age`, ~13 MiB) against
    |     gnupg's 26 packages — which drag in gnutls, p11-kit, libldap and
    |     libsasl. A backup encryptor has no business shipping an LDAP client.
    |   - One command with no ceremony: `age -r <pubkey> -o out in`. GPG needs
    |     a keyring, a GNUPGHOME the container user can write, an agent socket
    |     and `--batch --yes --trust-model always` before it will encrypt to an
    |     untrusted key unattended.
    |   - The key format is documentable. An age public key is ONE line
    |     (`age1…`) that fits in an environment variable verbatim; a GPG public
    |     key is a multi-line armored block that cannot be, so it would need a
    |     file plus a path plus an import step.
    |   - The operator's job is to keep one line of text offline. That is a
    |     password-manager entry or a piece of paper — not an exported keyring
    |     they have to re-import before they can restore anything.
    |
    */
    'encryption' => [

        /*
        | The age PUBLIC key artifacts are encrypted to (`age1…`).
        |
        | Safe to commit and safe to log: it grants the ability to WRITE a
        | backup nobody here can read. The matching private key must never be
        | on this machine — see e2e/README.md, which also says plainly that
        | losing it makes every artifact permanently unrecoverable.
        |
        | Empty by default, because there is no key that would be right for
        | every deployment and a placeholder would be worse than nothing.
        */
        'recipient' => env('BACKUP_ENCRYPTION_RECIPIENT', ''),

        /*
        | WHAT HAPPENS WITH NO RECIPIENT CONFIGURED: THE JOB FAILS.
        |
        | Three options, and only one of them is honest.
        |
        |   Write plaintext silently — rejected outright. The operator reads
        |   this file, sees an encryption block, and believes the backups are
        |   protected. They are not. A protection that reports success while
        |   doing nothing is worse than no protection, because it is the one
        |   nobody re-checks.
        |
        |   Write plaintext with a warning — better, still wrong as a DEFAULT.
        |   The job runs unattended at 02:30 and succeeds; the warning is one
        |   line in a log next to a `backup.completed` that says everything is
        |   fine. It is found on the day of the breach.
        |
        |   Fail — chosen. It is loud by construction: $tries = 1, so the run
        |   lands in failed_jobs and the scheduler reports a failure on day
        |   one, not on day ninety. It costs nothing when it fires, because it
        |   fires BEFORE mysqldump runs, so no plaintext is ever produced. And
        |   it is fixed in one command plus one variable. The objection — "now
        |   you have no backup at all" — assumes the failure goes unnoticed,
        |   and this failure cannot: it is the noisiest outcome of the three.
        |   Weigh the two mistakes: an unencrypted dump that leaked cannot be
        |   un-leaked, while a backup that failed loudly last night is running
        |   again tonight.
        |
        | Set to false to accept plaintext artifacts deliberately. Then the job
        | writes them and logs `backup.unencrypted` at warning level on EVERY
        | run — the downgrade is a recorded decision, not a default, and it
        | keeps saying so. A recipient that IS configured always wins: this
        | flag only governs the case where none is.
        |
        | Pinned by Tests\Feature\BackupEncryptionTest.
        */
        'required' => (bool) env('BACKUP_ENCRYPTION_REQUIRED', true),

        /*
        | Absolute path or bare name of the age binary. Installed in the app
        | image (Dockerfile `base` stage, Alpine `age` package), which also
        | provides `age-keygen`. The override exists for hosts where it is not
        | on PATH, so a deployment does not have to patch the job.
        */
        'binary' => env('BACKUP_AGE_PATH', 'age'),
    ],

    'vault' => [

        /*
        | Whether the sprint vault (storage/app/private/dropbox) is archived
        | alongside the database dump.
        |
        | ON, because a database-only backup is not a backup of this system.
        | `sprint_files` rows carry a `file_path` and nothing else; the bytes
        | live only on disk. Restoring the database alone resurrects rows that
        | point at files which are gone - every download 404s and the loss is
        | silent until somebody clicks. And unlike the database, those uploads
        | exist in exactly one place: there is no second copy anywhere to
        | reconstruct them from.
        |
        | ORDER MATTERS AND IS NOT ARBITRARY. The job dumps the database FIRST
        | and archives the vault SECOND. A file uploaded between the two steps
        | is then present in the archive but absent from the dump - an orphan
        | file, which SweepOrphanVaultFilesJob already reports and which costs
        | disk and nothing else. The reverse order would produce the opposite
        | skew: a row with no bytes behind it, i.e. a broken download in a
        | freshly restored system. Given a choice of inconsistency, take the
        | one that loses nothing.
        */
        'enabled' => (bool) env('BACKUP_VAULT_ENABLED', true),

        /*
        | Refuse to archive a vault larger than this many bytes.
        |
        | The vault's own ceiling is per-sprint (500 MB, config/vault.php), so
        | its total is unbounded by design - forty sprints is 20 GB. Archiving
        | that daily onto the same disk it already occupies is how a backup
        | system becomes the outage. Above the ceiling the job SKIPS the vault,
        | still takes the database dump, and logs a warning naming the measured
        | size, so the operator learns that vault coverage stopped rather than
        | discovering it during a restore. 2 GB by default.
        */
        'max_bytes' => (int) env('BACKUP_VAULT_MAX_BYTES', 2 * 1024 * 1024 * 1024),
    ],

];
