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
#    In THIS repository public/storage is a real directory holding real user
#    uploads (avatars/, badgets/) that are committed to the working tree, not a
#    symlink. `artisan storage:link --force` would delete it. So: only ever
#    create the link when the path does not exist at all, and never force.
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
