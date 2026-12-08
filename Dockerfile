# syntax=docker/dockerfile:1

# ─────────────────────────────────────────────────────────────────────
# Jirjirak — PHP 8.5 + FrankenPHP (Laravel Octane runtime)
# One image is reused for the web app, Horizon workers, and scheduler.
# ─────────────────────────────────────────────────────────────────────

# ── Shared PHP base ──────────────────────────────────────────────────
FROM dunglas/frankenphp:php8.5 AS base

# PHP extensions required by Laravel, MySQL, Redis, QR codes, image handling
RUN install-php-extensions \
        pdo_mysql \
        redis \
        gd \
        bcmath \
        intl \
        zip \
        pcntl \
        opcache \
        exif

# Coverage driver, off unless asked for.
#
# `pcov.enabled=0` means it costs nothing at runtime — the extension is inert until a run passes
# `-d pcov.enabled=1`, which is what `make coverage` does. It is baked into the image rather than
# installed ad hoc because the number it produces is the one that decides whether a refactor is a
# port or a rewrite, and a measurement nobody can repeat is a measurement nobody trusts.
RUN install-php-extensions pcov \
    && printf 'pcov.enabled=0\n' > /usr/local/etc/php/conf.d/98-pcov.ini

# memory_limit + OPcache sizing. See the file for why the defaults are not survivable here.
COPY docker/php.ini /usr/local/etc/php/conf.d/99-app.ini

# Composer runs on PHP 8.5 to match the app's composer platform pin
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
CMD ["php", "artisan", "octane:frankenphp", "--host=0.0.0.0", "--port=80", "--workers=auto", "--max-requests=512"]
