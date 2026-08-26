# E2E tests (Playwright)

Smoke/regression tests for the Faz 1.5 major upgrades (Laravel 12->13, Inertia
2->3, React 18->19, Tailwind 3->4, Vite 7->8). They exercise the Inertia
request/response cycle, form submission, session handling and client-side
navigation against the real running stack - not just "does the page load".

## Prerequisites

- The Docker stack must already be up and reachable from the host:
  - App: `http://localhost:8000`
  - Vite dev server: `http://localhost:5174` (**not** the Vite default 5173 -
    that port is taken by another local project; see the comment on the `vite`
    service in `docker-compose.yml`. `public/hot` records the port the dev
    server actually listens on, and the browser reads that value verbatim.)
- Run `docker compose up -d` first if it isn't running yet.
- Playwright runs on the **host** (not inside a container) because it needs a
  real browser. `playwright.config.js` intentionally has no `webServer`
  entry - it points at the stack that's already up instead of trying to
  start its own.

## One-time setup: test user

The database is migrated but otherwise empty (no users). The tests log in as
a dedicated user that must exist before running the suite.

> **This warning used to say "do not run `php artisan db:seed`". It is no
> longer true, and the correction matters in both directions.**
>
> `DatabaseSeeder` did truncate `cards` and `card_user`. It no longer does: the
> seeder was split, and what is left is idempotent `firstOrCreate` base data
> that deletes nothing and is safe to run in any environment.
>
> The destructive half moved to **`DemoSeeder`**, which `DatabaseSeeder` never
> calls and which only runs when asked for by name:
>
> ```sh
> php artisan db:seed --class=Database\\Seeders\\DemoSeeder   # <- THIS is the dangerous one
> ```
>
> `DemoSeeder` fabricates completed, assigned, timestamped cards, which the
> evaluation-dataset exporter would otherwise treat as genuine ground truth.
> Do not run it against data you care about. The contract is enforced by
> `tests/Feature/SeederSafetyTest.php`.

You can therefore create the test user with `db:seed`, but the Tinker command
below is still the recommended route: it is idempotent (safe to re-run) and it
sets `email_verified_at` explicitly, since `email_verified_at` is not
mass-assignable on the `User` model:

```sh
docker compose exec -T app php artisan tinker --execute="
\$u = \App\Models\User::firstOrCreate(
    ['email' => 'e2e@example.test'],
    ['name' => 'E2E Test User', 'password' => bcrypt('e2e-password-123'), 'role' => 'developer']
);
if (is_null(\$u->email_verified_at)) {
    \$u->forceFill(['email_verified_at' => now()])->save();
}
echo 'id='.\$u->id.' verified='.(\$u->email_verified_at ?: 'NULL').PHP_EOL;
"
```

Credentials live in `e2e/support/test-user.js` (`e2e@example.test` /
`e2e-password-123`) - keep the command above and that file in sync if you
ever change them. The `/dashboard` route requires both the `auth` and
`verified` middleware, which is why `email_verified_at` must be set.

## Running

```sh
npm run e2e        # headless run
npm run e2e:ui     # interactive UI mode
```

---

# Database & vault backups

Not an E2E topic, but it lives here for the same reason the section above
does: this is the file that holds the operational procedures somebody has to
follow against the running stack.

`docs/AUDIT.md` (2.2) records that `database/database.sqlite.bak` is corrupt
and unrecoverable, and that no later work may assume the old data can be
brought back. This project has already lost data once. Until
`App\Jobs\BackupDatabaseJob` existed there was no backup of any kind - the
MySQL data lived in one Docker named volume with no second copy anywhere.

## What runs, and when

`routes/console.php` schedules `BackupDatabaseJob` **daily at 02:30**
(`withoutOverlapping()`, `onOneServer()`). Each run produces a snapshot
**set** - two files that share one timestamp:

```
storage/app/private/backups/
    neural-link-db-inertia-2026-08-26_152311.sql.gz.age      # gzipped mysqldump, encrypted
    neural-link-vault-inertia-2026-08-26_152311.tar.gz.age   # sprint vault, encrypted
```

- **Location.** `storage/app/private` - the private disk. Already git-ignored
  by `storage/app/private/.gitignore`, and served by no route. A dump is a
  copy of every password hash and every message body in the database; it must
  never land under `storage/app/public`.
- **Encrypted at rest**, to an `age` **public** key. The container can write a
  backup and cannot read one back - the private key is not on this machine.
  See "Backup encryption" below, and read it before the restore section,
  because restoring is now two steps rather than one.
- **Retention.** 7 days. The sweep deletes only files matching an anchored
  pattern built from the writer's own prefix, scope, schema name and timestamp
  format, so anything else in that directory is left alone.
- **The vault is included on purpose.** `sprint_files` rows carry a path and
  nothing else; the bytes live only on disk. A database-only restore
  resurrects rows pointing at files that are gone, and those uploads have no
  second copy anywhere. The database is dumped **first** and the vault
  archived **second** - a file uploaded between the two steps then ends up in
  the archive but not in the dump, which is an orphan file (harmless, and
  already reported by `SweepOrphanVaultFilesJob`) rather than a database row
  with no bytes behind it (a broken download in a freshly restored system).

Everything above is configured in `config/backup.php`, which argues each
number, and mirrored in `.env.example`.

### What this does NOT protect against

The artifacts sit on the same host as the data they copy. That covers the
failures this project actually suffers - a bad migration, a destructive
seeder, a mistaken `DELETE`, a table dropped during schema work. It does **not**
cover loss of the host or the disk. Copying the artifacts off the machine is
an operator step and there is no automation for it here.

## Backup encryption

Both artifacts are encrypted with [`age`](https://age-encryption.org) before
they are committed to their final names. The stack holds only the **public**
key: it can write a backup and it cannot read one back.

That asymmetry is the entire point. A passphrase or a symmetric key would have
to be readable by the job, which means it would live in the `.env` sitting in
the same directory tree as the backups it "protects" - anyone who can read the
artifact can read the key next to it. `APP_KEY` is deliberately not reused
either: it is on this disk, and it is reserved for message-body encryption, so
sharing it would turn one key loss into two disasters.

`age` was chosen over GPG on four counts, argued in `config/backup.php`: one
Alpine package versus gnupg's 26 (which drag in gnutls, p11-kit and an LDAP
client); one command with no keyring, no `GNUPGHOME`, no agent socket and no
trust model to argue with; a public key that is **one line** and therefore fits
in an environment variable verbatim; and a private key that is also one line,
so keeping it offline means keeping one string safe rather than an exported
keyring you must re-import before you can restore anything.

### One-time setup

```sh
docker compose exec -T app age-keygen
```

It prints two lines:

```
# created: ...
# public key: age1EXAMPLEEXAMPLEEXAMPLEEXAMPLEEXAMPLEEXAMPLEEXAMPLEEXAMPLE0000
AGE-SECRET-KEY-1QQPQ...
```

- The **public key** (`age1...`) goes in `.env` as
  `BACKUP_ENCRYPTION_RECIPIENT`. `docker-compose.yml` interpolates it into
  every PHP service. It is safe to commit, log, or hand out: it grants the
  ability to write a backup nobody on this host can read.
- The **private key** (`AGE-SECRET-KEY-1...`) goes **off this machine**, now.

### Where the private key must live - and where it must not

**Not next to the backup.** Not in `.env`, not in the repository, not in the
image, not in `storage/`, not on the host that runs the stack, not in the same
object-storage bucket the artifacts get copied to, and not in the same
directory as a copy you took to a laptop for a restore rehearsal. Every one of
those puts the key inside the same blast radius as the ciphertext, which is
the exact arrangement this whole scheme exists to avoid.

Somewhere reasonable: a password manager entry (it is one line of text), a
sealed envelope in a safe, or an offline USB key held by whoever is allowed to
perform a restore. Two copies in two places, because the failure mode below is
absolute.

> ### LOSING THE PRIVATE KEY MAKES EVERY BACKUP PERMANENTLY UNUSABLE
>
> Not "hard to recover". Not "recoverable with effort". Gone. There is no
> escrow, no reset, no vendor to call and no brute force that finishes this
> century. Every `.age` artifact ever produced under that key becomes
> undecryptable noise, and the project is back to where `docs/AUDIT.md` (2.2)
> found it: a corrupt file nobody can open.
>
> Rotating to a new key does **not** rescue artifacts written under the old
> one. Keep the retired private key for as long as any artifact encrypted with
> it still exists - which, with a seven-day window, is seven days after the
> rotation.

### If no public key is configured, the job FAILS

Deliberately. It fails **before** `mysqldump` runs, so no plaintext artifact is
ever produced, and the exception names the variable to set:

```
RuntimeException  backup: refusing to write an unencrypted artifact because no
recipient is configured. Set BACKUP_ENCRYPTION_RECIPIENT to an age PUBLIC key
(generate one with `age-keygen`, see e2e/README.md), or set
BACKUP_ENCRYPTION_REQUIRED=false to accept plaintext backups.
```

The alternative - writing a plaintext dump and logging a warning - was
rejected as a default because the job runs unattended at 02:30 and would
*succeed*: the warning sits one line above a `backup.completed` that says
everything is fine, and gets read on the day of the breach. A failure
announces itself on day one (`$tries = 1`, so it lands in `failed_jobs`) and
is fixed in one command. `config/backup.php` weighs all three options; the
behaviour is pinned by `tests/Feature/BackupEncryptionTest.php`.

To accept plaintext artifacts deliberately, set
`BACKUP_ENCRYPTION_REQUIRED=false`. The job then writes them and logs
`backup.unencrypted` at warning level on **every** run.

### Artifacts written before encryption existed

Files still named `.sql.gz` / `.tar.gz` with no `.age` are unencrypted. The
retention sweep still recognises and expires them (they are its own output),
so they age out on the normal seven-day schedule - but until they do, they are
plaintext copies of the database sitting on disk. Delete them by hand if that
is not acceptable:

```sh
docker compose exec -T app sh -c '
rm -f storage/app/private/backups/neural-link-*-inertia-*.sql.gz \
      storage/app/private/backups/neural-link-*-inertia-*.tar.gz
'
```

## Running one by hand

Same shape as the vault sweeper's manual invocation:

```sh
docker compose exec -T app php artisan tinker \
    --execute="dispatch_sync(new App\Jobs\BackupDatabaseJob);"
```

It prints a `backup.completed` log line naming both files, their sizes, what
retention deleted, and - added with encryption - `"encrypted": true` plus the
recipient it encrypted to. If `"encrypted"` is ever `false`, the artifacts on
disk are readable by anyone who can read that directory.

### If it fails to connect

```
mysqldump: Got error: 1045: "Plugin caching_sha2_password could not be loaded"
```

The image ships MariaDB's client, and MySQL 8.4 authenticates every account
with `caching_sha2_password`, which that client reads from a loadable plugin
in a separate Alpine package. That package (`mariadb-connector-c`) is
installed at **image build time** in the Dockerfile's `base` stage, so the
image is self-contained. On a container built before that was true, either
rebuild (`docker compose build app`) or patch it in place:

```sh
docker compose exec -T app apk add --no-cache mariadb-connector-c
```

## Restoring

> **Never restore into `inertia` to test a backup.** Restore into a scratch
> schema and compare. The commands below do exactly that; the last one drops
> the scratch schema again.

**Restoring is now two steps: decrypt, then restore.** You need the private
key, and you need it in front of you before you start - a restore is a bad
moment to discover where it is not.

### 0. Decrypt

The commands below read the private key from **standard input**, so it is
never written to the container's disk and never lands in shell history. Paste
the `AGE-SECRET-KEY-1...` line when the terminal waits, then press Ctrl-D.

```sh
# Database dump: .sql.gz.age -> .sql.gz
docker compose exec -T app sh -c '
IDENT=$(cat)
DUMP=$(ls -1t storage/app/private/backups/neural-link-db-inertia-*.sql.gz.age | head -1)
printf "%s" "$IDENT" | age -d -i - "$DUMP" > /tmp/restore-db.sql.gz
echo "decrypted $(basename "$DUMP") -> /tmp/restore-db.sql.gz"
'
```

```sh
# Vault archive: .tar.gz.age -> .tar.gz
docker compose exec -T app sh -c '
IDENT=$(cat)
ARC=$(ls -1t storage/app/private/backups/neural-link-vault-inertia-*.tar.gz.age | head -1)
printf "%s" "$IDENT" | age -d -i - "$ARC" > /tmp/restore-vault.tar.gz
echo "decrypted $(basename "$ARC") -> /tmp/restore-vault.tar.gz"
'
```

If the key is wrong or missing, `age` says so and writes nothing:

```
age: error: no identity matched any of the recipients
age: error: the file is not passphrase-encrypted, identities are required
```

There is no second way in. See the boxed warning under "Backup encryption".

**`/tmp/restore-db.sql.gz` is plaintext.** It is every password hash and every
message body, unprotected, on a container filesystem. Delete both scratch
files as soon as the restore is done - step 3 does it.

### 1. Database

```sh
docker compose exec -T app sh -c '
export MYSQL_PWD=root
MY="mariadb --host=mysql --port=3306 --user=root --skip-ssl-verify-server-cert"

$MY -e "CREATE DATABASE inertia_restore_probe CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
gunzip -c /tmp/restore-db.sql.gz | $MY inertia_restore_probe
'
```

For a **real** recovery, the target is `inertia` instead of the probe schema,
and the schema has to be empty first - a restore layers `DROP TABLE IF EXISTS`
+ `CREATE TABLE` over whatever is there, so leftover tables that the dump does
not mention would survive and lie. Stop the writers before doing it:

```sh
docker compose stop queue scheduler reverb    # NOT `down` - that removes containers
# ... restore into `inertia` ...
docker compose start queue scheduler reverb
```

### 2. Vault

The paths inside the archive are exactly the `sprint_files.file_path` values
stored in the database (`dropbox/{sprintId}/{file}`), so a restore is a plain
extraction into the private disk root with nothing to rewrite:

```sh
# Rehearsal: extract to scratch and look at it.
docker compose exec -T app sh -c '
mkdir -p /tmp/vault-restore
tar -xzf /tmp/restore-vault.tar.gz -C /tmp/vault-restore
find /tmp/vault-restore -type f
'

# Real recovery: extract in place.
docker compose exec -T app sh -c '
tar -xzf /tmp/restore-vault.tar.gz -C storage/app/private
'
```

Pair the vault archive with the dump **of the same timestamp**. That is why the
schema name and the timestamp are in both filenames.

### 3. Verify structure, row counts and checksums

Table count, per-table row counts, and a checksum over the rows that matter.
The probe schema is **not** dropped here any more - step 4 still needs it:

```sh
docker compose exec -T app sh -c '
export MYSQL_PWD=root
MY="mariadb --host=mysql --port=3306 --user=root --skip-ssl-verify-server-cert -N -B"

echo "tables:   $($MY -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=\"inertia\";") vs $($MY -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=\"inertia_restore_probe\";")"

for T in $($MY -e "SELECT table_name FROM information_schema.tables WHERE table_schema=\"inertia\" AND table_type=\"BASE TABLE\" ORDER BY table_name;"); do
  A=$($MY -e "SELECT COUNT(*) FROM inertia.\`$T\`;")
  B=$($MY -e "SELECT COUNT(*) FROM inertia_restore_probe.\`$T\`;" 2>/dev/null || echo MISSING)
  [ "$A" = "$B" ] || echo "MISMATCH $T: $A vs $B"
done

$MY -e "SELECT MD5(GROUP_CONCAT(CONCAT_WS(0x1f,id,name,email,password,role) ORDER BY id SEPARATOR 0x1e)) FROM inertia.users;"
$MY -e "SELECT MD5(GROUP_CONCAT(CONCAT_WS(0x1f,id,name,email,password,role) ORDER BY id SEPARATOR 0x1e)) FROM inertia_restore_probe.users;"
'
```

Be precise about what an MD5 over `messages.body` proves now that the column
is encrypted: it proves the **ciphertext** survived the round trip
byte-for-byte. It says nothing at all about whether that ciphertext can still
be turned back into a message. Row counts and checksums pass identically on a
restore whose every message body is permanently unreadable. That is what step
4 is for, and it is the check this procedure did not have.

### 4. Verify the restored messages actually DECRYPT

A restore that produces a perfect copy of unreadable bytes is not a restore.
This step needs `APP_KEY` - see the `APP_KEY` section below for where it is
supposed to be kept and what its loss costs.

First, classify every restored row. This is the same read-only scan the
one-time migration command performs, pointed at the probe schema; it writes
nothing:

```sh
docker compose exec -T -e DB_DATABASE=inertia_restore_probe app \
    php artisan messages:encrypt-bodies --dry-run
```

How to read the table it prints:

| Line | What it means here |
| --- | --- |
| `zaten şifreli (MAC doğrulandı)` = all rows | **Pass.** Every restored body verified its MAC under the current `APP_KEY` (or an `APP_PREVIOUS_KEYS` entry). The messages are readable. |
| `düz metin` > 0 | The dump predates message encryption, or the one-time migration was never run against the source. Not a restore failure - but those rows are plaintext in every artifact ever taken. |
| `ÇÖZÜLEMEYEN ZARF` > 0 | **The alarm.** The bytes restored fine and this stack cannot read them: wrong `APP_KEY`, or an `APP_PREVIOUS_KEYS` entry that was dropped before the rows encrypted under it were re-encrypted. |

Then decrypt one row for real, through the model and its cast - the full path
the application uses. It prints no message content (a rehearsal should not
spray chat history into a terminal); the MAC is what proves correctness, and
a failure throws loudly:

```sh
docker compose exec -T -e DB_DATABASE=inertia_restore_probe app \
    php artisan tinker --execute="
\$m = App\Models\Message::orderByDesc('id')->first();
echo \$m
    ? 'decrypted message #'.\$m->id.' - '.mb_strlen(\$m->body).' characters'.PHP_EOL
    : 'no messages in the restored schema'.PHP_EOL;
"
```

Expected: `decrypted message #<id> - <n> characters`. A
`DecryptException: The MAC is invalid` here means the restore succeeded and
the message history did not.

### 5. Drop the probe schema and shred the decrypted scratch files

Leaving the decrypted copies behind undoes the encryption for as long as the
container lives:

```sh
docker compose exec -T app sh -c '
export MYSQL_PWD=root
mariadb --host=mysql --port=3306 --user=root --skip-ssl-verify-server-cert \
    -e "DROP DATABASE inertia_restore_probe;"

rm -f /tmp/restore-db.sql.gz /tmp/restore-vault.tar.gz
rm -rf /tmp/vault-restore
'
```

`SHOW CREATE TABLE` output is **not** a good comparison and will show diffs
that are not diffs: the restored tables spell out `CHARACTER SET utf8mb4` on
each column where the source omits it as redundant, and `AUTO_INCREMENT=n`
differs by construction. Compare `information_schema.columns`,
`information_schema.statistics` and `information_schema.key_column_usage`
instead - those are what "the same schema" actually means.

## This procedure has been executed

Not written from the documentation of `mysqldump` or of `age`. The whole chain
- take a backup, encrypt it, decrypt it with the offline key, restore it into
an isolated schema, compare - was run on 2026-08-26 against this stack, and
every claim below is a measurement.

**Encryption, and the decrypt half of the restore:**

| Check | Result |
| --- | --- |
| Job run with a recipient configured | exit 0, `backup.completed` with `"encrypted": true`, both artifacts named `.sql.gz.age` / `.tar.gz.age` |
| First 21 bytes of each artifact | `age-encryption.org/v1` (the legacy plaintext dumps start `1f 8b`, raw gzip) |
| `gunzip -t` on the encrypted dump | exit 1, `gunzip: invalid magic` - the same command exits 0 on a legacy plaintext dump |
| `tar -tzf` on the encrypted vault archive | exit 2, `gzip: invalid magic` |
| Grep for `CREATE TABLE`, `INSERT INTO`, `users`, `Dump completed`, `mysqldump` in the ciphertext | all absent; all present in the legacy plaintext dump |
| Grep for the vault payload and its `dropbox/{sprintId}/` path in the encrypted archive | absent - the archive hides its member names too |
| `age -d` **without** an identity | refused: `the file is not passphrase-encrypted, identities are required` |
| `age -d -i` with a **different** private key | refused (`BackupEncryptionTest`) |
| `age -d -i` with the real private key, piped in on stdin | decrypts to a `1f 8b` gzip stream whose last line is `-- Dump completed on 2026-08-26 17:03:18` |
| Vault archive, decrypted and extracted | member restored byte-identical at `dropbox/{sprintId}/{file}` |
| `.part` debris after the run | none - no plaintext staging file survives |
| **No recipient configured** | job threw before `mysqldump` ran; backups directory unchanged, i.e. **no plaintext artifact was produced at all** |
| Retention, live run | recognised and kept the six legacy plaintext artifacts as its own (`ignored_foreign: 0`), so pre-encryption backups still expire on schedule |

**Restore into an isolated schema, from the decrypted dump:**

| Check | Result |
| --- | --- |
| Table count, `inertia` vs `inertia_restore_probe_age` | 24 vs 24 |
| Per-table row counts, all 24 base tables | identical, 0 mismatches (`migrations` 42, `messages` 6, `users` 2, `cards` 1, ...) |
| `information_schema.columns` (type, nullability, default, charset, collation) | 167 rows each; `UNION` of both = 167, i.e. zero rows differ |
| `information_schema.statistics` (indexes) | 77 each; `UNION` = 77 |
| `information_schema.key_column_usage` (keys) | 60 each; `UNION` = 60 |
| MD5 over `users` rows | `8affe1f96f1371da079985c9ab577049` both sides |
| MD5 over `messages` bodies | `779e98c2d159bf892929caee68b39dd3` both sides |
| `inertia` schema | never written to; probe schema dropped afterwards |
| Verification keypair | destroyed, along with every artifact encrypted to it |

An earlier run on the same date, before encryption existed, verified the same
restore path on an older schema (28 tables / 192 columns / 88 indexes) and
verified retention against deliberately planted foreign files - an operator's
`operator-manual-dump.sql`, a `copy-of-` prefixed file and a dump named for
another schema, none of which were touched.

The retention and naming rules are additionally pinned by
`tests/Feature/BackupTest.php`, and the encryption contract - fail-closed with
no key, the `.age` retention pattern, and a real encrypt/decrypt round trip -
by `tests/Feature/BackupEncryptionTest.php`. The dump itself is not exercised
there - the test suite runs on SQLite (`phpunit.xml`) - which is exactly why
the tables above exist.

> **Steps 4 and 5 above were added after that rehearsal and are not covered by
> its numbers.** The 2026-08-26 run predates message-body encryption: the
> `messages` bodies it checksummed were plaintext, so "MD5 matches" was a
> complete verification then and is only half of one now. What *has* been
> measured for the new step is the machinery it uses - the read-only
> classification scan and the key-rotation behaviour it warns about, both
> tabulated in the `APP_KEY` section below, and the decrypt round trip itself
> in `tests/Feature/MessageEncryptionTest.php`. The next full restore
> rehearsal should run steps 4 and 5 and record the result here.

---

# `APP_KEY` - the key to every message body

`messages.body` is encrypted at rest: `Message::casts()` declares
`'body' => 'encrypted'`, so Eloquent writes a MAC'd `Crypt::encryptString()`
envelope into the column and reads it back transparently. The key is
`APP_KEY`.

That one line in `.env` is now the difference between a chat history and a
column of noise, which is why this section exists. **Encryption without a key
runbook is a net increase in risk, not a decrease.** Before it, losing `.env`
cost everyone a session and a re-login. After it, losing `.env` costs every
message ever sent - and until this section was written, `APP_KEY` did not
appear anywhere in the restore procedure at all.

## What this protects, and what it does not

**Protects: whoever gets the DATA without the KEY.** A `mysqldump` that ended
up in the wrong place, a backup artifact copied to the wrong bucket, someone
running `SELECT body FROM messages`, a disk pulled out of a dead machine.
Those all now yield base64 envelopes.

**Does not protect: whoever gets the HOST.** `APP_KEY` lives in `.env`, in the
same directory tree as the database credentials. Anyone who can read one can
read the other. This is a data-at-rest control and nothing more.

**Does not make this end-to-end encrypted.** The server encrypts, the server
decrypts, and the server holds every message in the clear in between. Two
consequences, both open risks, neither addressed by at-rest encryption:

- **The broadcast payload is plaintext.** `MessageSent` carries the *decrypted*
  body to Reverb and out to every subscribed client. At rest the column is
  ciphertext; in flight over the WebSocket it is the message itself, protected
  only by the transport. A compromised Reverb process, a TLS-terminating proxy,
  or an over-broad channel authorisation reads messages. Fixing that is a
  different piece of work (real end-to-end encryption, keys held by clients)
  and this change does not start it.
- **The badge still reads "TLS Secured", and it stays that way.** It is not
  becoming "Encrypted". The server can read your messages; a badge implying
  otherwise would be a lie - the same lie this project already shipped once and
  already removed.

> ## LOSING `APP_KEY` MAKES EVERY MESSAGE PERMANENTLY UNREADABLE
>
> Not "hard to recover". Not "recoverable with effort". Gone. The bodies are
> AES-256-CBC under an HMAC-SHA256; there is no escrow, no reset, no vendor to
> call, and no brute force that finishes this century.
>
> `php artisan key:generate` does not rescue anything. It produces a stack that
> boots, accepts logins, and renders a chat history of `DecryptException`. The
> rows are still there. They are noise.
>
> The blast radius is wider than the messages - `APP_KEY` also covers session
> cookies, signed URLs and every other `Crypt::` payload - but those regenerate
> on the next request. The messages do not. They are the part with no second
> copy anywhere except a backup that is encrypted **under a different key**.

## Where the key is backed up - and where it must not be

**Not next to the backups.** The reasoning is exactly the argument made for the
`age` private key above: a key stored inside the blast radius of the ciphertext
it opens is not a control, it is a formality. Not in the backups directory, not
in the artifact bucket, not in the same archive you carried to a laptop for a
restore rehearsal, and not in a repository.

Somewhere reasonable: a password-manager entry, a sealed envelope in a safe, an
offline USB key. Two copies in two places.

There is one asymmetry with the `age` key, and getting it backwards is a
mistake in both directions:

- The `age` private key **must not be on the host.** The stack only ever needs
  the public half.
- `APP_KEY` **must be on the host.** The application cannot decrypt a single
  message without it. The offline copy is therefore a *second* copy, not the
  only copy - you are protecting against the host being lost, not against the
  host being read.

### THERE ARE NOW TWO KEYS, AND A RESTORE NEEDS BOTH

| Key | Where it lives | What it opens | Losing it costs |
| --- | --- | --- | --- |
| `age` private key (`AGE-SECRET-KEY-1...`) | offline only, never on this host | the `.sql.gz.age` / `.tar.gz.age` artifacts | you cannot open the backup at all |
| `APP_KEY` (`base64:...` in `.env`) | on the host, **plus** an offline copy elsewhere | `messages.body` inside the dump | you restore everything and can read no message |

Neither key substitutes for the other and neither is optional. The `age` key
gets you a `.sql` file; `APP_KEY` turns the message rows in it back into
messages. **Store them in two different places.** Filing both in one
password-manager entry, one envelope or one USB stick collapses two
independent failures into one, which is the whole arrangement working
backwards. Different entries at minimum; different custodians if you have
them.

`config/backup.php` already refuses to reuse `APP_KEY` for backup encryption
for the mirror-image reason: `APP_KEY` is on this disk, so encrypting the
backups with it would put the key next to the ciphertext. Keep that separation
when you file the copies.

## Rotation - and what `APP_PREVIOUS_KEYS` does not do

Laravel reads `APP_PREVIOUS_KEYS` (comma-separated, `.env.example` documents
the variable) and, when the current `APP_KEY` fails to verify a payload's MAC,
retries with each retired key in turn.

**Rotation does not migrate ciphertext.** Nothing on disk is rewritten. Rows
encrypted under the old key stay encrypted under the old key forever; the only
reason they still open is that the old key is still listed. Drop it from the
list and those rows are gone in the sense above - not corrupted, simply
unreadable.

Measured on this stack, in a throwaway schema, on a row written under key K1:

| Configuration | Result |
| --- | --- |
| `APP_KEY=K1` | decrypts |
| `APP_KEY=K2`, `APP_PREVIOUS_KEYS=K1` | still decrypts; the stored bytes are untouched, K1 is doing the work |
| `APP_KEY=K2`, `APP_PREVIOUS_KEYS=` empty | `DecryptException: The MAC is invalid` |

So the retirement rule is the **opposite** of the `age` key's. A retired `age`
key can be destroyed seven days after rotation, because that is when the last
artifact encrypted under it expires. A retired `APP_KEY` has no expiry: it must
be kept for as long as any *row* encrypted under it exists, which - unless you
deliberately re-encrypt - is forever.

Rotating:

1. Copy the current `APP_KEY` value and append it to `APP_PREVIOUS_KEYS`
   (comma-separated, oldest last). Do this **first**; step 2 overwrites it.
2. `docker compose exec -T app php artisan key:generate` - writes a new
   `APP_KEY` into `.env`.
3. Restart the PHP processes so every service picks up the new `.env`:
   `docker compose restart app queue scheduler reverb`.
4. Verify nothing became unreadable:
   `docker compose exec -T app php artisan messages:encrypt-bodies --dry-run` -
   the `ÇÖZÜLEMEYEN ZARF` row must be `0`.
5. File the new key offline, and keep the old one filed too (see the rule
   above).

Sessions and signed URLs issued under the old key stop verifying, so everyone
is logged out. That is expected and harmless; the message history is the part
that would not have been.

## The one-time migration for rows written before encryption existed

The cast only encrypts rows written **after** it was added. Anything older is
still plaintext in the column, and reading it back through the model now throws
`DecryptException: The payload is invalid`. One command closes that gap:

```sh
# Read-only: classify every row, write nothing. Safe any time.
docker compose exec -T app php artisan messages:encrypt-bodies --dry-run

# The real thing. Asks for confirmation; --force skips it for scripts.
docker compose exec app php artisan messages:encrypt-bodies
```

- **It is irreversible.** The plaintext is overwritten in place and kept
  nowhere. The prompt asks whether a current backup exists, not whether you are
  sure, and defaults to *no*.
- **It is idempotent.** A row is treated as already encrypted only when
  `Crypt::decryptString()` verifies its MAC - "I can read this", not "this looks
  like an envelope". Running it twice does not add a second layer.
- **It stops rather than guess.** A row that looks like a Laravel envelope but
  will not decrypt is reported and left alone, and the command exits non-zero
  without writing anything - that row is not plaintext, it is ciphertext under a
  key this stack does not have, and encrypting it again would bury it for good.
  Fix `APP_KEY` / `APP_PREVIOUS_KEYS` and re-run.

Related schema note: `messages.body` was widened from `TEXT` to `MEDIUMTEXT`
(`2026_08_26_150000_widen_messages_body_to_mediumtext`) because a 5000-character
body of 4-byte characters encrypts to roughly 36 KB, which is over half of
`TEXT`'s 65,535-byte ceiling. A ciphertext truncated by an overflowing column is
unrecoverable for the same reason a lost key is: the MAC no longer verifies and
the missing bytes are not coming back.

The behaviour above is pinned by `tests/Feature/MessageEncryptionTest.php` -
ciphertext in the column, plaintext through the model and through the real HTTP
endpoints, idempotency, the refuse-to-guess path, and the confirmation gate.
