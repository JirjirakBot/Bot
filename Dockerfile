# syntax=docker/dockerfile:1

# ─────────────────────────────────────────────────────────────────────
# Jirjirak — PHP 8.6 + FrankenPHP (Laravel Octane runtime)
# One image is reused for the web app, Horizon workers, and scheduler.
# ─────────────────────────────────────────────────────────────────────

# ── Shared PHP base ──────────────────────────────────────────────────
FROM dunglas/frankenphp:php8.6 AS base

# PHP extensions required by Laravel, MySQL, QR codes, image handling. mbstring is named because the
# PHP 8.6 images no longer ship it, and Laravel does not boot without it.
RUN install-php-extensions \
        mbstring \
        pdo_mysql \
        gd \
        bcmath \
        intl \
        zip \
        pcntl \
        opcache \
        exif

# PIE, the PHP Foundation's successor to PECL, which the PHP 8.6 images no longer ship either.
COPY --from=ghcr.io/php/pie:1.6.4-bin /pie /usr/local/bin/pie

# redis: a release candidate on purpose. 6.3.0, the last stable one, does not compile on PHP 8.6, and
# it corrupts the heap when FrankenPHP workers create Redis objects at the same time (phpredis #2976).
# Move to 6.4.0 as soon as it is out.
RUN pie install --no-cache phpredis/phpredis:6.4.0RC3 \
    && php --ri redis > /dev/null

# Coverage driver, built but not loaded: only `make coverage` asks for it (`-d extension=pcov`).
#
# It is baked into the image rather than installed ad hoc because the number it produces is the one
# that decides whether a refactor is a port or a rewrite, and a measurement nobody can repeat is a
# measurement nobody trusts. A pinned commit, because 1.0.12 does not compile on PHP 8.6.
# Never a reason to fail the build: a shop's server that cannot fetch it must still be able to update.
RUN (pie install --no-cache --skip-enable-extension \
        pecl/pcov:dev-develop#3795c08561d69ca7f55f693492de59a65a6a182d \
    && php -d extension=pcov --ri pcov > /dev/null) \
    || echo 'pcov was not built: `make coverage` is unavailable in this image'

# memory_limit + OPcache sizing. See the file for why the defaults are not survivable here.
COPY docker/php.ini /usr/local/etc/php/conf.d/99-app.ini
COPY docker/php-web.ini docker/php-cli.ini /usr/local/etc/php/
# Compiled code for the command line. PHP refuses to start if this folder is missing.
RUN mkdir -p /var/cache/php-opcache

# Composer runs on PHP 8.6 to match the app's composer platform pin
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# ── Composer dependencies ────────────────────────────────────────────
# Its own stage so the frontend build can borrow the vendor tree (see below) without
# either stage waiting on the other's source copy.
FROM base AS vendor
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist

# ── Frontend assets ──────────────────────────────────────────────────
# public/build is .gitignored, so a fresh `git clone` — which is exactly what scripts/install.sh
# does on a new server — has no compiled assets. This image skipped npm entirely and only ever
# worked because a developer's build context happened to contain a locally built public/build; from
# a clean checkout the Filament panel died on every request with "Vite manifest not found at
# public/build/manifest.json". Built here, so the image is self-contained.
FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund
COPY vite.config.js ./
COPY resources ./resources

# Both of these are needed by the CSS build, and each fails differently without them:
#   vendor/ — resources/css/filament/*/theme.css `@import`s
#             vendor/filament/filament/resources/css/theme.css, and app.css imports Laravel's
#             pagination views. A hard "Can't resolve" build error.
#   app/    — the themes `@source` app/Filament/**/* so Tailwind can see which utility classes the
#             panels actually use. Without it the build SUCCEEDS and silently emits a stylesheet
#             missing most of the panel's classes, which is far worse than failing.
COPY --from=vendor /app/vendor ./vendor
COPY app ./app
RUN npm run build

# ── Application ──────────────────────────────────────────────────────
FROM base AS app

COPY --from=vendor /app/vendor ./vendor
COPY . .
COPY --from=assets /app/public/build ./public/build

RUN composer dump-autoload --optimize --no-dev \
 && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache public/build

# Entrypoint: waits for DB, runs migrations (primary only), caches, then CMD
COPY docker/entrypoint.sh /usr/local/bin/entrypoint
RUN chmod +x /usr/local/bin/entrypoint

ENV OCTANE_SERVER=frankenphp
EXPOSE 80 443

ENTRYPOINT ["entrypoint"]
# 8 workers, not `auto` (which follows the number of cores): a webhook mostly waits for Telegram, a panel
# or MySQL, so workers are sized for waiting. Same number as docker-compose.tls.yml.
CMD ["php", "artisan", "octane:frankenphp", "--host=0.0.0.0", "--port=80", "--workers=8", "--max-requests=512"]
