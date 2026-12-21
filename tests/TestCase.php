<?php

namespace Tests;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Kernel\BackTrail;
use App\Bot\Kernel\BotContext;
use App\Models\Tenant;
use App\Support\OutboundUrl;
use App\Support\TelegramSender;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Support\Facades\ParallelTesting;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\ContextFreeSyncQueue;
use Tests\Support\FakePanelAdapter;
use Tests\Support\GarbagePacer;
use Tests\Support\TenantBoundBot;

abstract class TestCase extends BaseTestCase
{
    /**
     * Every file the bot's handler layer is spread across.
     *
     * A dozen tests police invariants by reading this source — that every button has a handler, that
     * a cancel destination can be rendered, that no cross-tenant read skips acrossTenants(). Most of
     * them read `BotHandlers.php` alone, which was fine while it held everything.
     *
     * It no longer does, and that is the quiet failure mode of a source-scanning test: as handlers
     * move out into traits, a scan of the old file keeps PASSING while covering less and less. The
     * guard does not break, it just stops guarding. Every such test now asks for the whole set here,
     * so splitting the god object cannot silently narrow what is checked.
     *
     * @return list<string>
     */
    protected function botSourceFiles(): array
    {
        return array_merge(
            [app_path('Bot/BotHandlers.php')],
            glob(app_path('Bot/Concerns/*.php')) ?: [],
            // Screens and the kernel are the same layer, one migration step further along. They are
            // scanned too, or every guard here would quietly cover less of the bot each time a domain
            // moved out — an extraction that dropped five assertions is what caught this.
            glob(app_path('Bot/Kernel/*.php')) ?: [],
            glob(app_path('Bot/Screens/*.php')) ?: [],
        );
    }

    /**
     * One method's source, found wherever in the bot layer it currently lives.
     *
     * Source-scanning guards keep breaking on the migration, and always the same way: they locate a
     * method with `strpos($source, "function foo(")` over a concatenation of BotHandlers and its
     * traits, so the day `foo` becomes a delegating shim the guard reads the shim — three characters
     * of `app(Screen::class)->bar(...)` — and passes while checking nothing. That is worse than
     * failing: it reports on code it never saw. Two of them did exactly this in one afternoon.
     *
     * So: pass a bare name to search every file, or `ClassName::method` when a name is too generic to
     * be unique (`create`, `delete`, `index` are now several methods each). Returns the body to the
     * method's closing brace, handling both the static-trait and instance-screen forms, and null when
     * nothing matches — which callers should treat as a failure rather than a pass.
     */
    protected function botMethodBody(string $nameOrClassMethod): ?string
    {
        [$class, $method] = str_contains($nameOrClassMethod, '::')
            ? explode('::', $nameOrClassMethod, 2)
            : [null, $nameOrClassMethod];

        foreach ($this->botSourceFiles() as $file) {
            if ($class !== null && ! str_ends_with($file, "/{$class}.php")) {
                continue;
            }

            $source = file_get_contents($file);
            $at = strpos($source, "function {$method}(");
            if ($at === false) {
                continue;
            }

            // To the method's own closing brace, not a byte window: a fixed window stops covering the
            // tail of a function the moment anything is added to its head.
            $body = substr($source, $at);
            $end = preg_match('/\n    (?:public|protected|private)(?: static)? function /', $body, $m, PREG_OFFSET_CAPTURE)
                ? $m[0][1]
                : null;

            return $end === null ? $body : substr($body, 0, $end);
        }

        return null;
    }

    /** The handler layer's source, concatenated — for scans that just need the text. */
    protected function botSource(): string
    {
        return implode("\n", array_map('file_get_contents', $this->botSourceFiles()));
    }

    /**
     * assertSame for a value read back out of a JSON column, blind to OBJECT key order only.
     *
     * MySQL's JSON type does not keep the keys of an object in the order they were written — it
     * stores them sorted (by length, then bytes) — so `meta`, `branding` or a payload read back from
     * MySQL can hold exactly the same data as sqlite in a different key order, and a plain
     * assertSame on the associative array fails on MySQL alone. Nothing in the app reads meaning
     * into that order. Associative arrays are compared after a recursive ksort; LISTS keep their
     * order, because the order of a list (buttons, prizes, FAQ entries) is behaviour. Values are
     * still compared strictly, types included.
     */
    protected function assertSameIgnoringKeyOrder(mixed $expected, mixed $actual, string $message = ''): void
    {
        $this->assertSame(self::sortObjectKeys($expected), self::sortObjectKeys($actual), $message);
    }

    private static function sortObjectKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::sortObjectKeys(...), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /** Automatic garbage collection back on for the next test, whatever this one walked. */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            GarbagePacer::reset();
        }
    }

    /**
     * SAFETY BACKSTOP — tests must be physically incapable of touching live data.
     *
     * A `php artisan test` run once inherited the container's live MySQL env, and
     * RefreshDatabase's `migrate:fresh` dropped the production tables. To make that
     * impossible, every test is pinned to a throwaway in-memory SQLite database
     * here (after the app boots, before any trait migrates), and we hard-fail if the
     * resolved test database is anything that could be the live one.
     */
    protected function refreshApplication(): void
    {
        // Static test doubles start every test clean — see FakePanelAdapter::resetState().
        FakePanelAdapter::resetState();
        BackTrail::reset();

        // Pinned BEFORE the app boots, and in $_SERVER/$_ENV rather than through putenv(), because
        // neither of the two mechanisms that look like they already do this actually does:
        //
        //   • phpunit.xml's <env> entries reach putenv() only, and Laravel's Env repository reads
        //     $_SERVER and $_ENV FIRST — so the container's own CACHE_STORE=redis,
        //     SESSION_DRIVER=redis and QUEUE_CONNECTION=redis win, force="true" or not.
        //   • the config() override below lands after the app has booted, which is too late for
        //     anything resolved during boot.
        //
        // The RateLimiter is exactly that: CacheServiceProvider builds it once, around the default
        // cache store, when AppServiceProvider::boot() registers the limiters — so the whole suite
        // was counting throttle hits into the SHARED redis. The payment-callback limit (20/min,
        // keyed on a payment id that restarts at 1 for every in-memory database) ran out partway
        // through a file and two dozen IPN tests failed with 429 depending on run order, while a
        // single --filter run of any one of them passed. Tests must not touch live infrastructure
        // for the same reason they are pinned to sqlite: a run once dropped the production tables.
        // The one sanctioned way off sqlite, and it is narrow on purpose.
        //
        // The suite runs on sqlite and MySQL is where it will actually be deployed, so the two can
        // disagree and have: a Jalali year Verta produced was stored happily by sqlite and rejected
        // outright by MySQL, and only the live database found it. Being able to run the whole suite
        // against a REAL MySQL — once, before a release — is how that class of difference is caught
        // on purpose instead of by a customer.
        //
        // `SUITE_MYSQL_DATABASE=<name>` opts in, and the name must look like a throwaway: `test…` or
        // `suite_…`. Anything else, and every check below, still refuses. The backstop under all of
        // it is unchanged — no run, however configured, may touch the live database.
        $mysqlTarget = (string) ($_SERVER['SUITE_MYSQL_DATABASE'] ?? getenv('SUITE_MYSQL_DATABASE') ?: '');
        $onMysql = $mysqlTarget !== '' && preg_match('/^(test|suite_)/i', $mysqlTarget) === 1;

        // The rest of phpunit.xml's <env> list is pinned the same way, so a bare `vendor/bin/paratest`
        // inside the container (where $_SERVER carries the live values) runs exactly the suite that
        // `composer test` runs: no real mail, no broadcast, none of the switches that make a test
        // wait or resolve a host. DB_URL too: a URL in the environment overrides the sqlite
        // connection's driver, and the backstop below would then refuse every test.
        foreach ([
            'APP_ENV' => 'testing',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
            'BROADCAST_CONNECTION' => 'null',
            'PULSE_ENABLED' => 'false',
            'TELESCOPE_ENABLED' => 'false',
            'NIGHTWATCH_ENABLED' => 'false',
            'PANELS_RESOLVE_HOSTS' => 'false',
            'LOTTERY_ANIMATION' => 'false',
            'DB_CONNECTION' => $onMysql ? 'mysql' : 'sqlite',
            'DB_DATABASE' => $onMysql ? $mysqlTarget : ':memory:',
        ] + ($onMysql ? [] : ['DB_URL' => '']) as $key => $value) {
            $_SERVER[$key] = $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        }

        parent::refreshApplication();

        // The Filament panels load their theme through Vite, and public/build exists only after
        // `npm run build`, which a fresh worktree or a CI job without node never ran: every panel
        // page then failed with ViteManifestNotFoundException, a build artifact and not a defect.
        // With a build present the real manifest is still used.
        if (! is_file(public_path('build/manifest.json'))) {
            $this->withoutVite();
        }

        // TelegramSender caches one bot per tenant for the life of the process; without this a
        // test would inherit the previous test's fake bot (and its request history).
        TelegramSender::flushBots();

        // BotHandlers memoises one BotContext per update id for the life of the process. A test whose
        // first update happens to draw the same random update_id as the previous test's last one got
        // that test's context back — its BotUser from a database that no longer exists — and failed
        // with «No query results for model [BotUser]» once in a few full runs.
        foreach (['contexts' => [], 'contextUpdateId' => null] as $static => $empty) {
            (new \ReflectionProperty(BotHandlers::class, $static))->setValue(null, $empty);
        }

        // Every update a test hands the bot runs inside the tenant's context, exactly as the webhook
        // runs it — or the BelongsToTenant scope filters nothing here and a sub-bot reading its
        // parent's scoped rows without acrossTenants() passes while production gets nothing. And the
        // jobs those updates queue run OUTSIDE it, as they do on Horizon. See TenantBoundBot and
        // ContextFreeSyncQueue. flush() is the backstop for a test that died inside a context.
        TenantContext::flush();
        // The same seam paces garbage collection: every update a test sends builds a whole bot that
        // is garbage once the update is done — see GarbagePacer.
        GarbagePacer::reset();
        BotHandlers::afterRegisterUsing(static function (Nutgram $bot, Tenant $tenant): void {
            GarbagePacer::tick();
            TenantBoundBot::bind($bot, $tenant);
        });
        $this->app['queue']->addConnector('sync', fn () => new class implements ConnectorInterface
        {
            public function connect(array $config)
            {
                return new ContextFreeSyncQueue($config['after_commit'] ?? null);
            }
        });

        // No test resolves a hostname. `dns_get_record` has no timeout, and the afternoon the
        // resolver stopped answering, the whole suite hung inside a supplier URL check with 0% CPU
        // and no output — three earlier green runs had simply been lucky. Every name a test uses is
        // answered as a public address; literal private addresses are still refused, because that
        // check runs before any lookup would.
        OutboundUrl::resolveUsing(fn (string $host): array => ['93.184.216.34']);

        // Same backstop, for the network. Any code path that sends to Telegram gets a fake bot by
        // default, so a test can never reach api.telegram.org — a suite that quietly makes real
        // API calls is both slow and dependent on a token and an internet connection. Suites that
        // need to ASSERT on what was sent still override this with their own shared fake in
        // setUp(), which runs after this method.
        BotFactory::fakeUsing(fn () => Nutgram::fake());

        config([
            'database.default' => $onMysql ? 'mysql' : 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'queue.default' => 'sync',
            'cache.default' => 'array',
            'session.driver' => 'array',
            // One `local` disk per parallel process. Every process's database is fresh, so every one
            // has a shop #1 — and exports, backups and receipts land under the same tenant directory
            // in all of them, where one test's tearDown (File::deleteDirectory) removed another
            // process's file mid-upload: the scheduled-export tests failed only in a full run.
            'filesystems.disks.local.root' => storage_path('framework/testing/local-'.(ParallelTesting::token() ?: 'serial')),
        ]);
        if ($onMysql) {
            config(['database.connections.mysql.database' => $mysqlTarget]);
        }

        // Drop any connection resolved during bootstrap so the override takes effect.
        $this->app['db']->purge();

        $default = (string) config('database.default');
        $database = (string) config("database.connections.$default.database");

        $isSafe = ($default === 'sqlite' && ($database === ':memory:' || str_contains($database, 'test')))
            // …or the opted-in MySQL target, re-checked HERE against the resolved config rather than
            // trusted from the variable above: what matters is the database the connection actually
            // points at after boot, not the one somebody asked for.
            || ($default === 'mysql' && preg_match('/^(test|suite_)/i', $database) === 1);

        // Never, under any circumstance, run the suite against the live database. RefreshDatabase
        // drops every table it finds, so this is the line between a test run and an outage.
        $isLive = $database === 'v2ray_bot';

        if (! $isSafe || $isLive) {
            throw new RuntimeException(
                "Refusing to run tests against [$default:$database]. ".
                'Tests run on an isolated in-memory SQLite database, or on a MySQL database named '.
                '`test…`/`suite_…` via SUITE_MYSQL_DATABASE.'
            );
        }
    }

    /**
     * Call a screen method the way a real update would, reaching past visibility when needed.
     *
     * The delegating shims on BotHandlers are gone, so a test that used to reflect on
     * `BotHandlers::doUserWallet` now addresses UserAdminScreen directly. Reflection stays because
     * some of these are private on their screen and are still worth testing in isolation — a pure
     * predicate or a string builder with no way to observe it except through the whole screen.
     *
     * @param  class-string  $screen
     */
    /**
     * Call a screen method whose first parameter is NOT a BotContext.
     *
     * A few are pure computation that happens to live on a screen — the lottery draw, the remedy
     * list — and threading a context through them would be inventing a conversation to satisfy a
     * signature.
     *
     * @param  class-string  $screen
     */
    protected function onScreenRaw(string $screen, string $method, mixed ...$args): mixed
    {
        $reflected = new \ReflectionMethod($screen, $method);
        $reflected->setAccessible(true);

        return $reflected->invoke(app($screen), ...$args);
    }

    protected function onScreen(string $screen, string $method, Nutgram $bot, Tenant $tenant, mixed ...$args): mixed
    {
        $reflected = new \ReflectionMethod($screen, $method);
        $reflected->setAccessible(true);

        // Inside the tenant's context, as every screen runs in production — see TenantBoundBot.
        return TenantContext::for($tenant, fn () => $reflected->invoke(app($screen), new BotContext($bot, $tenant), ...$args));
    }
}
