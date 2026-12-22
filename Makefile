.DEFAULT_GOAL := help

# In PRODUCTION the installer writes COMPOSE_FILE into .env, which pins the file list to the
# production stack — so plain `docker compose` there is already correct, and every target below
# works unchanged on a production box.
#
# In DEVELOPMENT, put COMPOSE_FILE=docker-compose.yml:docker-compose.dev.yml in your .env (source
# bind-mount, `artisan serve`, MySQL published to the host) — see CONTRIBUTING.md.
COMPOSE := docker compose

# Explicit production stack, for driving a prod-shaped stack from a dev machine (no .env pin).
PROD := docker compose -f docker-compose.yml -f docker-compose.prod.yml

# The test suite is pinned to in-memory SQLite. A run once inherited the container's live MySQL env
# and `migrate:fresh` dropped the production tables; tests/TestCase.php now hard-fails on anything
# that could be the live database, and these variables keep it from getting that far.
TEST_ENV := -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: -e DB_HOST= -e DB_URL= \
            -e QUEUE_CONNECTION=sync -e CACHE_STORE=array

.PHONY: help up down build rebuild logs ps shell migrate fresh seed horizon tinker artisan \
        prod-up prod-down prod-logs test test-filter lint lint-fix check optimize optimize-clear \
        admin shop webhook webhooks queue-status backup restore-list deploy update health doctor

help: ## Show this help
	@echo "Development:"
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN{FS=":.*?## "}{printf "  \033[36m%-16s\033[0m %s\n", $$1, $$2}'

# ── stack ─────────────────────────────────────────────────────────────
up: ## Start the full stack (build if needed)
	$(COMPOSE) up -d --build

down: ## Stop the stack
	$(COMPOSE) down

build: ## Build images
	$(COMPOSE) build

rebuild: ## Rebuild images without cache
	$(COMPOSE) build --no-cache

logs: ## Follow app logs
	$(COMPOSE) logs -f app

ps: ## Show service status
	$(COMPOSE) ps

shell: ## Open a shell in the app container
	$(COMPOSE) exec app sh

prod-up: ## Start a PRODUCTION-shaped stack from a dev machine (Octane, no source mount)
	$(PROD) up -d --build --wait

prod-down: ## Stop that stack
	$(PROD) down

prod-logs: ## Follow its app logs
	$(PROD) logs -f app

# ── database ──────────────────────────────────────────────────────────
migrate: ## Run migrations
	$(COMPOSE) exec app php artisan migrate

fresh: ## Drop + re-run all migrations (DEV ONLY — destroys data)
	$(COMPOSE) exec app php artisan migrate:fresh

seed: ## Seed the database
	$(COMPOSE) exec app php artisan db:seed

backup: ## Dump the database to storage/app/backups
	$(COMPOSE) exec app php artisan bot:backup

restore-list: ## List available database dumps
	$(COMPOSE) exec app sh -c 'ls -lht storage/app/backups/*.sql.gz 2>/dev/null | head -20 || echo "no dumps yet"'

# ── tests + lint ──────────────────────────────────────────────────────
test: ## Run the whole test suite
	$(COMPOSE) exec -T $(TEST_ENV) app php artisan test

test-filter: ## Run one test or class, e.g. make test-filter f=PaymentCallbackTest
	$(COMPOSE) exec -T $(TEST_ENV) app php artisan test --filter $(f)

lint: ## Check formatting (no changes)
	$(COMPOSE) exec -T app ./vendor/bin/pint --test

lint-fix: ## Fix formatting
	$(COMPOSE) exec -T app ./vendor/bin/pint

check: lint test ## What CI runs: formatting, then the suite

# ── performance ───────────────────────────────────────────────────────
optimize: ## Cache config, routes, events, views, Filament components (what prod boots with)
	$(COMPOSE) exec -T app php artisan optimize
	$(COMPOSE) exec -T app php artisan icons:cache
	$(COMPOSE) exec -T app php artisan filament:cache-components
	@echo "✔ cached — under Octane, run 'make artisan c=octane:reload' to pick them up"

optimize-clear: ## Drop every cached bootstrap file (use when a cache went stale)
	$(COMPOSE) exec -T app php artisan optimize:clear
	$(COMPOSE) exec -T app php artisan filament:optimize-clear

# ── operations ────────────────────────────────────────────────────────
admin: ## Create or reset the /admin login, e.g. make admin e=you@example.com
	$(COMPOSE) exec app php artisan bot:create-admin --email=$(e)

shop: ## Create THE shop of this install (first install only; it refuses a second one)
	$(COMPOSE) exec app php artisan bot:create-shop

webhook: ## Point one bot (by slug) at this server, e.g. make webhook t=demo
	$(COMPOSE) exec app php artisan bot:set-webhook $(t)

webhooks: ## Re-arm EVERY bot's webhook (after the public URL changes)
	@$(COMPOSE) exec -T app php artisan tinker --execute='\
	foreach (App\Models\Tenant::whereNotNull("bot_token")->get() as $$t) { \
	    $$r = app(App\Services\Provisioning\TenantProvisioner::class)->armTenantBot($$t); \
	    printf("  %s %s%s", $$r["ok"] ? "OK  " : "FAIL", $$t->slug, PHP_EOL); \
	}'

coverage: ## Per-file test coverage for the bot layer, e.g. make coverage dir=app/Bot
	$(COMPOSE) exec -T app sh -c 'DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_HOST= DB_URL= \
	  QUEUE_CONNECTION=sync CACHE_STORE=array \
	  php -d extension=pcov -d pcov.enabled=1 -d pcov.directory=$(or $(dir),app/Bot) -d memory_limit=2G \
	  vendor/bin/phpunit --coverage-text --coverage-clover=/tmp/clover.xml'

health: ## Is the app answering?
	@$(COMPOSE) exec -T app php artisan about --only=environment
	@$(COMPOSE) exec -T app php -r 'exit(@fsockopen("127.0.0.1", 80) ? 0 : 1);' \
	  && echo "✔ app is listening" || echo "✗ app is NOT listening"

queue-status: ## Horizon supervisors + queue depth
	$(COMPOSE) exec app php artisan horizon:status
	@$(COMPOSE) exec -T app php artisan tinker --execute='\
	foreach (["high","default","bulk"] as $$q) { \
	    printf("  %-8s %d waiting%s", $$q, Illuminate\Support\Facades\Redis::llen("queues:$$q"), PHP_EOL); \
	}'

doctor: ## Everything you want to know when the bot "does not respond"
	@echo "── public URL ─────────────────────────────────────────"
	@$(COMPOSE) exec -T app php artisan tinker --execute='\
	printf("  app.url      %s%s", config("app.url"), PHP_EOL); \
	printf("  webhook base %s%s", config("services.telegram.webhook_base_url") ?: "NOT SET", PHP_EOL); \
	printf("  callback     %s%s", App\Support\PublicUrl::paymentCallback("gateway", 1), PHP_EOL);'
	@echo "── bots ───────────────────────────────────────────────"
	@$(COMPOSE) exec -T app php artisan tinker --execute='\
	$$base = rtrim((string) config("services.telegram.webhook_base_url"), "/"); \
	foreach (App\Models\Tenant::whereNotNull("bot_token")->get() as $$t) { \
	    try { \
	        $$i = App\Bot\BotFactory::make($$t->bot_token)->getWebhookInfo(); \
	        printf("  %s %-28s pending=%-4d %s%s", \
	            ($$base !== "" && str_starts_with((string) $$i->url, $$base)) ? "OK  " : "WARN", \
	            $$t->slug, (int) $$i->pending_update_count, $$i->last_error_message ?: "", PHP_EOL); \
	    } catch (Throwable $$e) { printf("  FAIL %-28s %s%s", $$t->slug, $$e->getMessage(), PHP_EOL); } \
	}'
	@echo "── queues ─────────────────────────────────────────────"
	@$(MAKE) --no-print-directory queue-status

# ── deploy ────────────────────────────────────────────────────────────
update: ## Update this checkout to the latest release (production)
	bash scripts/update.sh

deploy: update ## Alias for update

tinker: ## Open Tinker
	$(COMPOSE) exec app php artisan tinker

horizon: ## Show Horizon status
	$(COMPOSE) exec app php artisan horizon:status

artisan: ## Run an artisan command, e.g. make artisan c="route:list"
	$(COMPOSE) exec app php artisan $(c)
