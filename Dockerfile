# syntax=docker/dockerfile:1.7
# =============================================================================
#  Neural Link — PHP 8.4 / FPM image
#
#  Why 8.4 and not the host's 8.2:
#    composer.lock pins Symfony 8.x components which declare "php: >=8.4".
#    composer.json still says "^8.2" but the LOCK is what vendor/ was built
#    from, so the runtime must be 8.4 or vendor/composer/platform_check.php
#    aborts every single `php artisan` call. Do NOT "fix" this by editing
#    composer.json — that invalidates the lock's content-hash.
#
#  Why alpine and not bookworm:
#    Every extension we need (pdo_mysql, gd, zip, intl, opcache, pcntl, bcmath)
#    builds cleanly from the bundled sources on musl; there is no PECL
#    extension in the list and predis is pure PHP, so no phpredis / no ICU
#    linking surprises. Alpine keeps the image ~4x smaller. If a future
#    extension needs glibc, switch BASE_IMAGE to php:8.4-fpm-bookworm and
#    swap the apk block for apt-get.
#
#  Stages:  base -> vendor-dev / vendor-prod -> dev (default) / prod
# =============================================================================

# -----------------------------------------------------------------------------
# base — PHP runtime + extensions, shared by every later stage
# -----------------------------------------------------------------------------
FROM php:8.4-fpm-alpine AS base

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_MEMORY_LIMIT=-1 \
    COMPOSER_NO_INTERACTION=1 \
    COMPOSER_HOME=/tmp/composer

WORKDIR /var/www/html

# Runtime libraries + build toolchain (toolchain is dropped again in the same layer).
#
# NOTE: mbstring is NOT installed here — it is compiled into the official php
# images already. Running `docker-php-ext-install mbstring` on top of that is a
# no-op at best and a duplicate-module warning at worst. The verification step
# below asserts it is actually loaded, so we still fail loudly if that changes.
#
# NOTE: mariadb-connector-c is here (not mysql-client's dependency by default)
# because BackupDatabaseJob's mysqldump/mariadb-dump cannot authenticate against
# the MySQL 8.4 server otherwise — MySQL 8.4 requires caching_sha2_password,
# and the plugin that implements it on the client side ships in this separate
# Alpine package. It belongs in the image, not installed at container boot, so
# the image is self-contained and backups never depend on network access at
# startup. (Previously installed at runtime in docker/entrypoint.sh; moved here.)
#
# NOTE: `age` is here for the same job. Backup artifacts are encrypted to a
# PUBLIC key before they are committed, so the container can write a backup and
# cannot read one back (config/backup.php argues the choice against gnupg —
# one static binary versus 26 packages including gnutls and libldap). The
# package also provides `age-keygen`, which is what an operator runs once to
# produce the offline private key. No private key is ever baked into the image.
RUN set -eux; \
    apk add --no-cache \
        age \
        bash \
        curl \
        git \
        unzip \
        tini \
        mysql-client \
        mariadb-connector-c \
        icu-libs \
        libzip \
        libpng \
        libjpeg-turbo \
        libwebp \
        freetype \
        oniguruma; \
    apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        icu-dev \
        libzip-dev \
        libpng-dev \
        libjpeg-turbo-dev \
        libwebp-dev \
        freetype-dev \
        oniguruma-dev \
        linux-headers; \
    # --with-webp: ProfileController/DropboxController accept webp uploads.
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" \
        bcmath \
        gd \
        intl \
        opcache \
        pcntl \
        pdo_mysql \
        zip; \
    apk del --no-network .build-deps; \
    rm -rf /tmp/* /var/cache/apk/*

# Fail the build now, not at 3am, if an extension silently went missing.
# NOTE: OPcache is a *Zend* extension and registers as "Zend OPcache", not
# "opcache" — extension_loaded('opcache') is always false, so it gets its own
# check against the [Zend Modules] section of `php -m`.
RUN set -eux; \
    for ext in bcmath gd intl mbstring pcntl pdo_mysql zip; do \
        php -r "exit(extension_loaded(\$argv[1]) ? 0 : 1);" "$ext" \
            || { echo "FATAL: PHP extension '$ext' is not loaded"; exit 1; }; \
    done; \
    php -m | grep -qi '^Zend OPcache$' \
        || { echo "FATAL: Zend OPcache is not loaded"; exit 1; }; \
    php -r 'exit(function_exists("imagewebp") && function_exists("imagecreatefromjpeg") ? 0 : 1);' \
        || { echo "FATAL: gd is missing jpeg/webp support"; exit 1; }; \
    php -v

# Backups fail closed without these two, so prove them at build time rather
# than at 02:30. The age check is a real encryption: `age-keygen` makes a
# throwaway pair, a byte is encrypted to its public half, and the output must
# carry the age v1 header. The keypair never leaves this layer's shell.
RUN set -eux; \
    command -v mariadb-dump >/dev/null \
        || { echo "FATAL: mariadb-dump is missing - BackupDatabaseJob cannot dump"; exit 1; }; \
    command -v age >/dev/null && command -v age-keygen >/dev/null \
        || { echo "FATAL: age/age-keygen missing - BackupDatabaseJob cannot encrypt"; exit 1; }; \
    pub="$(age-keygen 2>/dev/null | age-keygen -y)"; \
    printf 'probe' | age -r "$pub" | head -c 21 | grep -q 'age-encryption.org/v1' \
        || { echo "FATAL: age did not produce an age v1 file"; exit 1; }; \
    age --version

# php-fpm strips the process environment from workers by default
# (clear_env defaults to "yes"). That would silently kill the entire
# docker-compose `environment:` override strategy for the web service —
# DB_HOST would fall back to the .env value of 127.0.0.1. Turn it off.
# Loaded after zz-docker.conf thanks to the "zzz-" prefix.
RUN printf '[www]\nclear_env = no\n' > /usr/local/etc/php-fpm.d/zzz-neural-link.conf

COPY docker/php/php.ini     /usr/local/etc/php/conf.d/99-neural-link.ini
COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/99-opcache.ini

# Assert the ini files actually parsed and took effect (a typo in an .ini is
# only a warning on stderr otherwise, and would go unnoticed until runtime).
RUN set -eux; \
    php -r 'exit(ini_get("memory_limit") === "512M" ? 0 : 1);' \
        || { echo "FATAL: 99-neural-link.ini did not take effect"; exit 1; }; \
    php -r 'exit(ini_get("opcache.enable") ? 0 : 1);' \
        || { echo "FATAL: 99-opcache.ini did not take effect"; exit 1; }; \
    php -r 'exit(ini_get("variables_order") === "EGPCS" ? 0 : 1);' \
        || { echo "FATAL: variables_order not applied — env overrides would break"; exit 1; }; \
    php --php-ini-scanned-files 2>/dev/null || php --ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
# Normalise CRLF -> LF: the repo is edited on Windows and a stray \r in the
# shebang line turns into "no such file or directory" at container start.
RUN sed -i 's/\r$//' /usr/local/bin/entrypoint.sh && chmod +x /usr/local/bin/entrypoint.sh

# -----------------------------------------------------------------------------
# vendor-dev — composer install WITH dev dependencies (pint, phpunit, breeze…)
# -----------------------------------------------------------------------------
FROM base AS vendor-dev

COPY composer.json composer.lock ./
# --no-scripts: the artisan-based post-autoload-dump hook cannot run before the
# application source exists. Autoloader is regenerated in the final stage.
RUN --mount=type=cache,target=/tmp/composer/cache \
    composer install \
        --no-scripts \
        --no-autoloader \
        --prefer-dist \
        --no-interaction \
        --no-progress

# -----------------------------------------------------------------------------
# vendor-prod — composer install WITHOUT dev dependencies
# -----------------------------------------------------------------------------
FROM base AS vendor-prod

COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/tmp/composer/cache \
    composer install \
        --no-dev \
        --no-scripts \
        --no-autoloader \
        --prefer-dist \
        --no-interaction \
        --no-progress

# -----------------------------------------------------------------------------
# dev — the target docker-compose builds. Source is bind-mounted over /var/www/html
#       at runtime, so what matters here is the extension set, the toolchain and
#       a usable vendor/ fallback for anyone running the image without a mount.
# -----------------------------------------------------------------------------
FROM base AS dev

ENV APP_ENV=local \
    APP_DEBUG=true

COPY --from=vendor-dev /var/www/html/vendor ./vendor
COPY . .

RUN set -eux; \
    composer dump-autoload --no-scripts --no-interaction; \
    mkdir -p \
        storage/app/public \
        storage/app/private \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/testing \
        storage/framework/views \
        storage/logs \
        bootstrap/cache; \
    chown -R www-data:www-data storage bootstrap/cache; \
    chmod -R ug+rwX storage bootstrap/cache

EXPOSE 9000
ENTRYPOINT ["/sbin/tini", "--", "/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm"]

# -----------------------------------------------------------------------------
# prod — self-contained image, no bind mount, optimised autoloader
# -----------------------------------------------------------------------------
FROM base AS prod

ENV APP_ENV=production \
    APP_DEBUG=false

COPY --from=vendor-prod /var/www/html/vendor ./vendor
COPY . .

RUN set -eux; \
    composer dump-autoload --no-dev --optimize --classmap-authoritative --no-scripts --no-interaction; \
    mkdir -p \
        storage/app/public \
        storage/app/private \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache; \
    chown -R www-data:www-data storage bootstrap/cache; \
    chmod -R ug+rwX storage bootstrap/cache

EXPOSE 9000
ENTRYPOINT ["/sbin/tini", "--", "/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm"]
