# Contributing to Jirjirak (جیرجیرک)

Thanks for helping. Bug reports, panel adapters, payment gateways, translations and docs are all welcome.

## Run it locally (development)

You need Docker with the compose plugin.

```bash
git clone https://github.com/JirjirakBot/Bot.git && cd Bot
cp .env.example .env
# development stack: source bind-mounted, `artisan serve`, MySQL published on :3307
echo 'COMPOSE_FILE=docker-compose.yml:docker-compose.dev.yml' >> .env
docker compose up -d --build
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate
make admin e=you@example.com          # web panel login
make shop                              # creates the shop + its bot (needs a token from @BotFather)
```

Source edits are picked up instantly by the web app; after editing a Job, Service or panel adapter run
`docker compose restart horizon` (queue workers cache code).

## Tests

```bash
composer test        # parallel, in-memory SQLite — never touches your real database
make test-filter f=PaymentCallbackTest
make lint            # Pint (formatting)
```

The suite is pinned to SQLite `:memory:` on purpose. Never point it at a real database.

## Conventions

- Admin inputs in the bot are **step-by-step wizards** (one prompt per field, always cancelable) and
  **list + ➕ add + 🗑 delete** screens. No `a|b` or `1,2,3` single-message formats.
- Every feature ships complete: create, list, view, edit/toggle, delete.
- Keep UI text in Persian; keep code and comments in English.
- Add a test with every bug fix.

## License of contributions

This project is licensed under the GNU AGPL-3.0 (see `LICENSE`). By submitting a contribution you agree that it is released under AGPL-3.0, and you confirm that you have the right to submit it (it is your own work, or you have permission to contribute it under that license).

## Pull requests

Small, focused PRs with a clear description of the problem and the fix. Run `make check` before pushing.

## Database migrations

The schema starts from the migrations in `database/migrations/` as of v0.0.1. From then on every change is a **new, additive migration**: never edit or delete a migration that has shipped in a release, because installs that already ran it will not run it again. Give each new migration a working `down()` and keep it safe to run on a live MySQL database.
