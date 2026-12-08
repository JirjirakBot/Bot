<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Http\Middleware\TrustProxies;
use App\Models\Tenant;
use App\Support\TelegramWebAppAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Guards for the security boundaries that are easy to widen by accident and impossible to notice
 * once widened: whose forwarded headers we believe, which public endpoints have a request budget,
 * and how long a mini-app credential stays usable.
 */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    // ── trusted proxies ─────────────────────────────────────────────────

    /**
     * `request()->ip()` is the key for every IP rate limit in the app, including Filament's
     * five-attempts-per-minute login throttle on /admin and /reseller. Trusting `*` hands that
     * value to the caller, so rotating X-Forwarded-For yields a fresh bucket per request and the
     * admin login brute-force protection stops protecting anything.
     */
    public function test_forwarded_headers_are_not_trusted_from_arbitrary_callers(): void
    {
        $this->assertNotSame(
            '*',
            trim((string) config('app.trusted_proxies')),
            'trusting every proxy makes request()->ip() attacker-controlled — and with it every rate limit',
        );
    }

    /** The default must still cover a proxy on the Docker network, or HTTPS detection breaks. */
    public function test_the_default_trusted_proxy_list_covers_private_upstreams(): void
    {
        $proxies = (string) config('app.trusted_proxies');

        $this->assertStringContainsString('127.0.0.1', $proxies);
        $this->assertStringContainsString('172.16.0.0/12', $proxies, 'the Docker bridge range');
    }

    /** Run one request through the real middleware and report what the app would see as its IP. */
    private function resolvedIpFor(string $remoteAddr, string $forwardedFor): string
    {
        $request = Request::create('/', 'GET', server: ['REMOTE_ADDR' => $remoteAddr]);
        $request->headers->set('X-Forwarded-For', $forwardedFor);

        $seen = '';
        (new TrustProxies)->handle($request, function (Request $r) use (&$seen) {
            $seen = (string) $r->ip();

            return response('');
        });

        return $seen;
    }

    /**
     * The bite of the whole thing: a caller that is NOT a configured upstream must not be able to
     * choose its own IP. This is what makes the login throttle a limit rather than a formality.
     */
    public function test_an_untrusted_caller_cannot_choose_its_own_ip(): void
    {
        config(['app.trusted_proxies' => '127.0.0.1,10.0.0.0/8']);

        $this->assertSame(
            '203.0.113.9',
            $this->resolvedIpFor('203.0.113.9', '1.2.3.4'),
            'the spoofed X-Forwarded-For must be ignored for an untrusted caller',
        );
    }

    /** …while a real upstream is still believed, so HTTPS detection and callback URLs keep working. */
    public function test_a_configured_upstream_is_still_believed(): void
    {
        config(['app.trusted_proxies' => '127.0.0.1,10.0.0.0/8']);

        $this->assertSame('1.2.3.4', $this->resolvedIpFor('10.1.2.3', '1.2.3.4'));
    }

    /** An empty list means "no proxy in front": believe nothing, from anyone. */
    public function test_an_empty_trusted_list_believes_no_forwarded_header(): void
    {
        config(['app.trusted_proxies' => '']);

        $this->assertSame('10.1.2.3', $this->resolvedIpFor('10.1.2.3', '1.2.3.4'));
    }

    // ── rate limits on public endpoints ─────────────────────────────────

    /**
     * Every publicly reachable route needs a request budget. The signature on a mini-app request
     * authenticates it but does not bound it: a valid initData is replayable for its whole
     * freshness window, and these endpoints move money, create orders and upload files.
     */
    public function test_every_public_post_endpoint_has_a_rate_limit(): void
    {
        $unbounded = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            // The bot webhook is excluded by design — see the dedicated test below.
            if (! str_starts_with($uri, 'app/')
                && ! str_starts_with($uri, 'payments/callback')) {
                continue;
            }
            $hasThrottle = collect($route->gatherMiddleware())
                ->contains(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:'));

            if (! $hasThrottle) {
                $unbounded[] = implode('|', $route->methods()).' '.$uri;
            }
        }

        $this->assertSame([], $unbounded, 'these public routes accept unlimited requests');
    }

    /**
     * The bot webhook is deliberately NOT IP-throttled: every tenant's updates arrive from the same
     * handful of Telegram IPs, so one bucket would let a busy shop starve everyone else's bot. It
     * is protected instead by a 40-character secret in the path plus the secret-token header.
     */
    public function test_the_bot_webhook_is_protected_by_a_secret_rather_than_a_shared_ip_bucket(): void
    {
        $route = collect(Route::getRoutes())->first(fn ($r) => str_starts_with($r->uri(), 'bot/webhook'));

        $this->assertNotNull($route);
        $this->assertStringContainsString('{secret}', $route->uri());
    }

    // ── limits must isolate actors, not addresses ───────────────────────

    /** Resolve the limits a named limiter would apply to a given request. */
    private function limitsFor(string $limiter, Request $request): array
    {
        $resolved = RateLimiter::limiter($limiter)($request);

        return is_array($resolved) ? $resolved : [$resolved];
    }

    private const MINIAPP_TOKEN = '123456:HARDENING_TOKEN';

    /** The shop a request is aimed at, created once per slug so its bot token can sign initData. */
    private function shopFor(string $slug): Tenant
    {
        return Tenant::where('slug', $slug)->first() ?? Tenant::create([
            'slug' => $slug, 'name' => $slug, 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::MINIAPP_TOKEN, 'bot_username' => $slug.'bot', 'branding' => [],
        ]);
    }

    /** initData for one telegram id; signed with the shop's token unless `$forged`. */
    private function initDataFor(string $slug, int $telegramId, bool $forged = false): string
    {
        $params = ['auth_date' => (string) time(), 'user' => json_encode(['id' => $telegramId])];
        ksort($params);
        $check = implode("\n", array_map(fn ($k) => "{$k}={$params[$k]}", array_keys($params)));
        $secret = hash_hmac('sha256', $forged ? 'wrong:token' : (string) $this->shopFor($slug)->bot_token, 'WebAppData', true);

        return http_build_query($params + ['hash' => hash_hmac('sha256', $check, $secret)]);
    }

    private function miniappRequest(string $slug, ?int $telegramId, string $ip, bool $forged = false): Request
    {
        $initData = $telegramId === null ? '' : $this->initDataFor($slug, $telegramId, $forged);

        $request = Request::create("/app/{$slug}/api/me", 'POST', ['initData' => $initData], server: ['REMOTE_ADDR' => $ip]);
        $request->setRouteResolver(fn () => new class($slug)
        {
            public function __construct(private string $slug) {}

            public function parameter(string $key)
            {
                return $key === 'slug' ? $this->slug : null;
            }
        });

        return $request;
    }

    /**
     * The property that matters on this install: two customers sharing one carrier-grade NAT
     * address must not consume each other's budget. Keyed on the IP they would, and a busy shop
     * would lock its own customers — and other tenants' customers — out of the mini-app.
     */
    public function test_two_users_behind_one_nat_do_not_share_a_miniapp_budget(): void
    {
        $a = $this->limitsFor('miniapp-write', $this->miniappRequest('shop', 111, '198.51.100.7'));
        $b = $this->limitsFor('miniapp-write', $this->miniappRequest('shop', 222, '198.51.100.7'));

        $this->assertNotSame($a[0]->key, $b[0]->key, 'same IP, different people — different buckets');
    }

    /**
     * A forged request «as» the victim must not spend the victim's bucket: the key is built from a
     * VERIFIED id only, so an unsigned (or wrongly signed) claim falls back to the caller's own IP.
     */
    public function test_forged_initdata_for_a_victim_id_does_not_consume_the_victims_bucket(): void
    {
        $real = $this->limitsFor('miniapp-write', $this->miniappRequest('shop', 111, '203.0.113.9'));
        $forged = $this->limitsFor('miniapp-write', $this->miniappRequest('shop', 111, '198.51.100.66', forged: true));
        $unsigned = $this->limitsFor('miniapp-write', $this->miniappRequest('shop', null, '198.51.100.66'));

        $this->assertStringContainsString(':111', $real[0]->key);
        $this->assertNotSame($real[0]->key, $forged[0]->key);
        $this->assertStringContainsString('198.51.100.66', $forged[0]->key);
        $this->assertSame($unsigned[0]->key, $forged[0]->key, 'a forged id is treated as anonymous');
    }

    /** The ticket-file limiter trusts `?u=` only when the link's signature holds. */
    public function test_an_unsigned_file_link_does_not_consume_the_named_customers_bucket(): void
    {
        $this->shopFor('shop');
        $make = function (string $url, string $ip) {
            $request = Request::create($url, 'GET', server: ['REMOTE_ADDR' => $ip]);
            $request->setRouteResolver(fn () => new class
            {
                public function parameter(string $key)
                {
                    return $key === 'slug' ? 'shop' : null;
                }
            });

            return $request;
        };

        $forged = $this->limitsFor('miniapp-file', $make('/app/shop/api/ticket-file?u=111&signature=bad', '198.51.100.66'));

        $this->assertStringNotContainsString(':111', $forged[0]->key);
        $this->assertStringContainsString('198.51.100.66', $forged[0]->key);
    }

    /** And the same person in two different tenants' apps is likewise counted separately. */
    public function test_the_same_user_in_two_tenants_does_not_share_a_budget(): void
    {
        $a = $this->limitsFor('miniapp-write', $this->miniappRequest('shop-a', 111, '198.51.100.7'));
        $b = $this->limitsFor('miniapp-write', $this->miniappRequest('shop-b', 111, '198.51.100.7'));

        $this->assertNotSame($a[0]->key, $b[0]->key);
    }

    /** A host rotating fake identities still meets a ceiling — sized for a NAT, not for one person. */
    public function test_a_per_ip_ceiling_still_backs_the_miniapp_limits(): void
    {
        $limits = $this->limitsFor('miniapp-write', $this->miniappRequest('shop', 111, '198.51.100.7'));

        $this->assertCount(2, $limits, 'identity limit + IP ceiling');
        $this->assertStringContainsString('198.51.100.7', $limits[1]->key);
        $this->assertGreaterThan(
            $limits[0]->maxAttempts,
            $limits[1]->maxAttempts,
            'the shared-NAT ceiling must be looser than one person\'s budget, or it defeats the point',
        );
    }

    /**
     * Payment providers all call from a handful of fixed addresses, so an IP bucket would be shared
     * by every tenant on the install. Keyed per payment instead.
     */
    public function test_payment_callbacks_are_budgeted_per_payment_and_caller(): void
    {
        $make = function (int $paymentId) {
            $request = Request::create("/payments/callback/crypto/{$paymentId}", 'POST', server: ['REMOTE_ADDR' => '203.0.113.5']);
            $request->setRouteResolver(fn () => new class($paymentId)
            {
                public function __construct(private int $id) {}

                public function parameter(string $key)
                {
                    return $key === 'payment' ? $this->id : null;
                }
            });

            return $request;
        };

        $a = $this->limitsFor('payment-callback', $make(1001));
        $b = $this->limitsFor('payment-callback', $make(1002));

        $this->assertNotSame($a[0]->key, $b[0]->key, 'one tenant\'s callbacks must not throttle another\'s');
        // The per-payment bucket is also per caller, so a stranger spamming a payment id spends only their own
        // budget; a separate, much larger per-IP ceiling bounds one host sweeping many ids.
        $this->assertStringContainsString('1001', $a[0]->key);
        $this->assertStringContainsString('203.0.113.5', $a[0]->key);
        $this->assertCount(2, $a);
        $this->assertSame($a[1]->key, $b[1]->key, 'the per-IP ceiling is shared across payments');
    }

    // ── config that must survive config:cache ───────────────────────────

    /**
     * No `env()` outside config files.
     *
     * The production entrypoint runs `php artisan config:cache`, after which env() returns null
     * everywhere except config files. Every such call therefore behaves correctly in development
     * and silently degrades in production — which is how off-server backup delivery came to be
     * skipped entirely while logging that the token was "not configured", and how a crypto FX
     * fallback of 90 000 became 0, then 1 via max($rate, 1), invoicing a 500 000-Toman order as
     * 500 000 USDT.
     */
    public function test_no_application_code_reads_env_directly(): void
    {
        $offenders = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        foreach ($files as $file) {
            if ($file->isDir() || $file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) as $n => $line) {
                // Ignore prose: several docblocks discuss this very trap.
                $code = preg_replace('#(//.*|\*.*)$#', '', $line);
                if (preg_match('/(?<![a-zA-Z_])env\s*\(/', (string) $code)) {
                    $offenders[] = basename($file->getPathname()).':'.($n + 1);
                }
            }
        }

        $this->assertSame([], $offenders, 'these read env() and will see null under config:cache: '.implode(', ', $offenders));
    }

    /** The crypto FX fallbacks must resolve to a real rate, not to zero. */
    public function test_the_crypto_exchange_rate_fallbacks_are_usable(): void
    {
        $this->assertGreaterThan(1000, (float) config('services.cryptomus.usdt_irt_rate'));
        $this->assertGreaterThan(1000, (float) config('services.nowpayments.usd_irt_rate'));
    }

    // ── mini-app credential lifetime ────────────────────────────────────

    /**
     * initData is the credential for the entire mini-app API and cannot be revoked, so its
     * freshness window is the only thing bounding a leaked one. A full day was far longer than any
     * real session needs — Telegram re-issues initData every time the app is opened.
     */
    public function test_miniapp_initdata_expires_well_inside_a_day(): void
    {
        $this->assertLessThanOrEqual(6 * 3600, TelegramWebAppAuth::maxAge());
        $this->assertGreaterThanOrEqual(60, TelegramWebAppAuth::maxAge());
    }

    public function test_initdata_older_than_the_window_is_rejected(): void
    {
        $token = '123456:ABC-TEST-TOKEN';
        $sign = function (array $params) use ($token) {
            ksort($params);
            $dcs = implode("\n", array_map(fn ($k) => "{$k}={$params[$k]}", array_keys($params)));
            $secret = hash_hmac('sha256', $token, 'WebAppData', true);

            return http_build_query(array_merge($params, ['hash' => hash_hmac('sha256', $dcs, $secret)]));
        };
        $user = json_encode(['id' => 555, 'first_name' => 'Ali']);

        // Just inside the window authenticates; just outside does not — same signature either way,
        // so this is the freshness check doing the work, not the HMAC.
        $fresh = $sign(['auth_date' => (string) (time() - 60), 'user' => $user]);
        $expired = $sign(['auth_date' => (string) (time() - TelegramWebAppAuth::maxAge() - 60), 'user' => $user]);

        $this->assertNotNull(TelegramWebAppAuth::validate($fresh, $token));
        $this->assertNull(TelegramWebAppAuth::validate($expired, $token));
    }

    // ── per-user flood window ───────────────────────────────────────────

    /**
     * The flood counter's window must be FIXED, not sliding.
     *
     * It used to be written with `Cache::get()` + `Cache::put($key, $hits, 10)`, which re-set the
     * expiry on every hit. Any user sustaining more than two updates per ten seconds kept pushing
     * that expiry forward, so the count never reset: a customer thumbing down a long plan list
     * crossed the limit after a few seconds and then stayed throttled for as long as they kept
     * tapping. The window has to close ten seconds after the FIRST update, whatever arrives in
     * between — which is what makes the throttle a burst cap rather than a session-long ban.
     */
    public function test_flood_window_closes_a_fixed_time_after_the_first_update(): void
    {
        $tenant = Tenant::create(['slug' => 'flood', 'name' => 'Flood', 'type' => 'seller', 'currency' => 'IRT']);
        $hits = new ReflectionMethod(BotHandlers::class, 'floodHits');

        $count = fn () => $hits->invoke(null, $tenant, 4242);

        // One update a second — steady traffic, never a ten-second gap. The count accumulates
        // across the window, which is what makes it a burst cap at all.
        for ($i = 1; $i <= 10; $i++) {
            $this->assertSame($i, $count(), "hit {$i} of the window should count as {$i}");
            $this->travel(1)->second();
        }

        // Ten seconds have now passed since the FIRST update, so its window is over and the count
        // starts again — even though the traffic never paused. The old sliding implementation
        // reported 11 here, and from then on the user could never get back under the limit.
        $this->assertSame(1, $count(), 'the window did not close ten seconds after the first update');
    }

    /**
     * A counter left with no expiry must not silence a customer for good.
     *
     * Redis INCRBY on a counter that expired between `add()` and `increment()` re-created it with no
     * TTL; the count then only grew, and past the limit every update of that customer — `/start`
     * included — was dropped in silence.
     * Modelled here as the counter such a race leaves behind: a large value that never expires.
     */
    public function test_a_counter_left_without_an_expiry_does_not_throttle_for_ever(): void
    {
        $tenant = Tenant::create(['slug' => 'flood-stuck', 'name' => 'S', 'type' => 'seller', 'currency' => 'IRT']);
        $hits = new ReflectionMethod(BotHandlers::class, 'floodHits');
        Cache::forever("flood:{$tenant->id}:4242", 500);

        $this->assertSame(1, $hits->invoke(null, $tenant, 4242), 'a stuck customer is free on their next update');
        $this->assertSame(2, $hits->invoke(null, $tenant, 4242));

        // The counter vanishing mid-window (the race itself): counted as a first hit, and with an expiry.
        Cache::forget("flood:{$tenant->id}:4242");
        $this->assertSame(1, $hits->invoke(null, $tenant, 4242));
        $this->travel(11)->seconds();
        $this->assertSame(1, $hits->invoke(null, $tenant, 4242), 'the window still closes');
    }

    /** Separate users and separate tenants must not share a bucket. */
    public function test_flood_window_is_scoped_per_user_and_per_tenant(): void
    {
        $one = Tenant::create(['slug' => 'flood-a', 'name' => 'A', 'type' => 'seller', 'currency' => 'IRT']);
        $two = Tenant::create(['slug' => 'flood-b', 'name' => 'B', 'type' => 'seller', 'currency' => 'IRT']);
        $hits = new ReflectionMethod(BotHandlers::class, 'floodHits');

        $this->assertSame(1, $hits->invoke(null, $one, 111));
        $this->assertSame(2, $hits->invoke(null, $one, 111));

        $this->assertSame(1, $hits->invoke(null, $one, 222), 'a second user shares the first one\'s budget');
        $this->assertSame(1, $hits->invoke(null, $two, 111), 'a second tenant shares the first one\'s budget');
    }
}
