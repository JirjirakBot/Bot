#!/bin/sh
set -e

: "${DB_PORT:=3306}"

# ── OPcache staleness policy, from the environment ────────────────────
# Not in docker/php.ini because the right value is opposite per environment. In production the code
# inside the image never changes, so re-stat'ing every file on every request is pure waste. In
# development the source is bind-mounted and the same setting would serve the last edit forever.
if [ "${APP_ENV:-production}" = "production" ]; then
  echo 'opcache.validate_timestamps=0' >/usr/local/etc/php/conf.d/99-opcache-env.ini
else
  echo 'opcache.validate_timestamps=1' >/usr/local/etc/php/conf.d/99-opcache-env.ini
fi

# ── Wait for the database to accept connections ───────────────────────
#
# Giving up and carrying on is deliberate for the SECONDARY containers: horizon and the scheduler can
# start, fail their first job and be retried. The primary cannot — it is about to migrate, and a
# migration against an unreachable database is the one failure that must stop the boot rather than be
# retried into a half-applied schema. So the primary treats the timeout as fatal.
if [ -n "$DB_HOST" ]; then
  echo "⏳ Waiting for database at ${DB_HOST}:${DB_PORT} ..."
  tries=0
  db_up=0
  until php -r "exit(@fsockopen('${DB_HOST}', ${DB_PORT}) ? 0 : 1);" 2>/dev/null; do
    tries=$((tries + 1))
    if [ "$tries" -ge 60 ]; then
      break
    fi
    sleep 2
  done
  php -r "exit(@fsockopen('${DB_HOST}', ${DB_PORT}) ? 0 : 1);" 2>/dev/null && db_up=1

  if [ "$db_up" != "1" ]; then
    if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
      echo "❌ Database unreachable after 120s and this container owns the migrations — refusing to start."
      exit 1
    fi
    echo "❌ Database still unreachable after 120s — continuing anyway"
  fi
fi

# ── Ensure writable runtime dirs (named volume can shadow image dirs) ──
mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true

# ── Generate an app key if none was provided ──────────────────────────
if [ -z "${APP_KEY}" ]; then
  echo "🔑 Generating application key ..."
  php artisan key:generate --force || true
fi

# ── Run migrations only on the primary container (RUN_MIGRATIONS=true) ─
#
# A FAILED migration must stop the boot. It used to end in `|| true`, which sounds cautious and is the
# opposite: the container came up healthy on a half-applied schema, so scripts/update.sh — which
# decides whether to roll back from the health check — saw a successful deploy and kept going. The
# first evidence was then a customer hitting a column that does not exist.
#
# Exiting non-zero here is what makes the rollback in update.sh actually reachable, and on a first
# install it stops the stack before anything is served against a schema that was never applied.
if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
  echo "🚀 Running migrations ..."
  if ! php artisan migrate --force; then
    echo "❌ Migrations failed — refusing to start on a half-applied schema."
    exit 1
  fi
fi

# ── Optimize caches in production ─────────────────────────────────────
#
# Under Octane this is not a nicety. Workers boot once and serve thousands of
# requests, so an uncached config or route table is re-resolved on every worker
# start and — worse — `env()` returns null once config IS cached, meaning a
# half-cached app behaves differently from both a fresh and a fully cached one.
# Caching everything, every boot, keeps the three containers consistent.
#
# Split deliberately by WHERE each cache is written:
#
#   bootstrap/cache/  lives in the image layer, private to each container, so
#                     config/route/event caching is safe to run everywhere.
#   storage/          is a SHARED named volume across app + horizon + scheduler.
#                     Three containers compiling Blade views or the Filament
#                     component manifest into it at once can interleave writes
#                     and leave a truncated file behind, so those run only on the
#                     primary — the same container that owns the migrations.
if [ "${APP_ENV:-production}" = "production" ]; then
  # Stale caches from a previous image are worse than none: `optimize:clear`
  # first means a rebuilt container never boots on the last release's routes.
  # --except=cache: the APPLICATION cache is Redis, shared and long-lived — it holds
  # the Telegram send budget and 429 back-off markers (TelegramSender), which
  # update.sh deliberately never flushes. Three containers booting per deploy each
  # wiped it, so the first broadcast after a deploy ran with no back-off at all.
  php artisan optimize:clear --except=cache >/dev/null 2>&1 || true

  echo "⚡ Caching config, routes and events ..."
  php artisan config:cache || true
  php artisan route:cache || true
  php artisan event:cache || true

  if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    echo "⚡ Compiling views and Filament components ..."
    php artisan view:cache || true
    # Filament's component + Blade-icon manifests. Without these every admin
    # page discovers its components at request time, which is the difference
    # between a snappy panel and a visibly slow one.
    php artisan icons:cache || true
    php artisan filament:cache-components || true
    # Public disk symlink for uploaded receipts; a no-op once it exists.
    php artisan storage:link >/dev/null 2>&1 || true
  fi
fi

exec "$@"
