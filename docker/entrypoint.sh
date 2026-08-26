#!/bin/sh
# =============================================================================
#  Neural Link — container entrypoint
#
#  DELIBERATELY NON-DESTRUCTIVE. This script never runs a migration, never
#  seeds, never force-links and never deletes anything. Schema changes are a
#  human decision:  docker compose exec app php artisan migrate
# =============================================================================
set -e

APP_DIR="${APP_DIR:-/var/www/html}"
cd "$APP_DIR"

log() { printf '[entrypoint] %s\n' "$*" >&2; }

# -----------------------------------------------------------------------------
# 1. Writable runtime directories
#    The bind mount comes from the Windows host, so the image-build chown is
#    shadowed and has to be re-applied against the mounted tree.
# -----------------------------------------------------------------------------
mkdir -p \
    storage/app/public \
    storage/app/private \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/testing \
    storage/framework/views \
    storage/logs \
    bootstrap/cache 2>/dev/null || true

# Best-effort: on Docker Desktop bind mounts ownership is synthesised by the
# gRPC-FUSE layer and chown is a no-op that may also report failure. Never fatal.
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true
chmod -R ug+rwX storage bootstrap/cache 2>/dev/null || true

# -----------------------------------------------------------------------------
# 2. Dependencies
#    Only ONE service (the one with COMPOSER_INSTALL_ON_BOOT=1, i.e. `app`) is
#    allowed to write vendor/ — four containers running composer against the
#    same bind mount concurrently corrupts the autoloader. Everyone else waits.
# -----------------------------------------------------------------------------
if [ ! -f vendor/autoload.php ]; then
    if [ "${COMPOSER_INSTALL_ON_BOOT:-0}" = "1" ]; then
        log "vendor/ is missing — running composer install (first boot, this takes a while)"
        composer install --no-interaction --no-progress --prefer-dist
    else
        log "waiting for vendor/autoload.php to be provisioned by the app container..."
        waited=0
        while [ ! -f vendor/autoload.php ] && [ "$waited" -lt 600 ]; do
            sleep 2
            waited=$((waited + 2))
        done
        if [ ! -f vendor/autoload.php ]; then
            log "FATAL: vendor/autoload.php never appeared after ${waited}s"
            exit 1
        fi
        log "vendor/ is ready after ${waited}s"
    fi
fi

# -----------------------------------------------------------------------------
# 3. public/storage
#    THE ORIGINAL REASON IS GONE. public/storage used to be a real, committed
#    directory holding a duplicate copy of the badge icons, so
#    `artisan storage:link --force` would have deleted tracked files. Commit
#    e82ac1f ended that: the real uploads now live in storage/app/public (and
#    are tracked there), /public/storage is in .gitignore, and public/storage
#    is the ordinary symlink Laravel expects.
#
#    The guard stays, for a plainer reason. Four containers (app, queue,
#    scheduler, reverb) run this same entrypoint over the SAME bind-mounted
#    repo root, so they all boot against one shared public/ directory. If the
#    link is there it is already correct; forcing would delete and recreate it
#    on every boot for no gain, and would open a window in which a sibling
#    container sees the path missing. So: create the link only when nothing is
#    at that path at all, and never force.
# -----------------------------------------------------------------------------
if [ ! -e public/storage ]; then
    log "public/storage missing — creating storage symlink"
    php artisan storage:link 2>/dev/null || log "storage:link failed (non-fatal)"
else
    log "public/storage already exists — leaving it untouched"
fi

# -----------------------------------------------------------------------------
# 4. MySQL client auth plugin (needed by BackupDatabaseJob)
#
#    mariadb-connector-c (the caching_sha2_password plugin MySQL 8.4 requires
#    from mysqldump/mariadb-dump) is now installed at IMAGE BUILD TIME, in the
#    Dockerfile's `base` stage, next to the other apk packages. That makes the
#    image self-contained: no container boot needs network access for backups
#    to work, and there is nothing left for this entrypoint to install.
#    See the Dockerfile's `base` stage for the full history/reasoning.
# -----------------------------------------------------------------------------

# -----------------------------------------------------------------------------
# 5. Hand over to the real command (php-fpm, queue:work, schedule:work, ...)
# -----------------------------------------------------------------------------
log "starting: $*"
exec "$@"
