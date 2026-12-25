<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Payments\Providers\NowPaymentsProvider;
use App\Services\ExchangeRate;
use App\Support\Bonbast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The free-market dollar price, and everything that prices against it.
 *
 * Two rails settle in foreign currency and both read a rate a seller typed by hand. Nobody retypes
 * a number twice an hour, so in practice the rate was whatever it had been on setup day and every
 * crypto sale afterwards was priced against a market that had moved — which at these spreads is not
 * a rounding error but a discount nobody agreed to.
 *
 * The scrape itself was verified against the live site while this was written. What these tests
 * hold down is everything around it: that a bad afternoon at bonbast.com cannot reprice an install,
 * that a seller's own figure still wins, and that the one answer which looks like success and is
 * not — `{"reset":1}` — is not mistaken for rates.
 */
class ExchangeRateTest extends TestCase
{
    use RefreshDatabase;

    private bool $bonbastDown = false;

    /**
     * ONE dynamic fake for the whole test, routed by URL and driven by state.
     *
     * Http::fake() MERGES stubs rather than replacing them, so a second call cannot take the first
     * one's place — a test that "re-fakes" the client to simulate an outage finds the original stub
     * still answering and quietly asserts nothing. Every arm this suite needs therefore lives in
     * this one closure.
     */
    private function fakeBonbast(?string $token = 'abc123,xYzWq,2026-08-26-20-59-03', array $rates = ['usd1' => '200400', 'usd2' => '200300']): void
    {
        Http::fake(function ($request) use ($token, $rates) {
            if (! str_contains($request->url(), 'bonbast.com')) {
                return Http::response(['id' => '1', 'invoice_url' => 'https://x/pay']);
            }

            if ($this->bonbastDown) {
                return Http::response('', 503);
            }

            if (str_contains($request->url(), '/json')) {
                return Http::response($rates);
            }

            $body = $token === null
                ? '<html><body>no token here</body></html>'
                : '<script>$.post(\'/json\', {param: "'.$token.'"}, function(json) {});</script>';

            return Http::response($body);
        });
    }

    private function shop(array $paymentConfig = []): Tenant
    {
        return Tenant::create([
            'slug' => 'acme-'.uniqid(), 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => 'tok', 'bot_username' => 'acmebot',
            'payment_config' => $paymentConfig,
        ]);
    }

    private function rates(): ExchangeRate
    {
        return app(ExchangeRate::class);
    }

    // ── Reading the site ────────────────────────────────────────────────

    public function test_the_buy_column_is_what_a_shop_converts_at(): void
    {
        // usd1 is Sell and usd2 is Buy. A shop here RECEIVES dollars and thinks in Toman, so the
        // honest question is what those dollars fetch — not what it would cost to buy them.
        $this->fakeBonbast();

        $this->assertSame(200300, Bonbast::usd());
    }

    public function test_a_spent_token_is_not_mistaken_for_rates(): void
    {
        // `{"reset":1}` comes back as a 200 with no rates in it, so a caller checking only the
        // status code reads it as success and then finds nothing. This is exactly how the first
        // hand-run of this scrape failed.
        $this->fakeBonbast(rates: ['reset' => '1']);

        $this->assertNull(Bonbast::usd());
        $this->assertSame([], Bonbast::rates());
    }

    public function test_a_page_without_a_token_yields_nothing_rather_than_a_guess(): void
    {
        $this->fakeBonbast(token: null);

        $this->assertNull(Bonbast::usd());
    }

    public function test_the_whole_token_is_sent_not_just_its_leading_hash(): void
    {
        // The token is «hash,salt,timestamp». Posting only the leading hex — the obvious thing to
        // do, and what was tried first — gets a polite refusal and no rates.
        $this->fakeBonbast();

        Bonbast::usd();

        Http::assertSent(fn ($r) => ! str_contains($r->url(), '/json')
            || ($r->data()['param'] ?? '') === 'abc123,xYzWq,2026-08-26-20-59-03');
    }

    public function test_a_persian_or_separated_figure_is_still_a_number(): void
    {
        $this->fakeBonbast(rates: ['usd2' => '۲۰۰,۳۰۰']);

        $this->assertSame(200300, Bonbast::usd());
    }

    public function test_a_dead_site_is_a_null_and_never_an_exception(): void
    {
        $this->fakeBonbast();
        $this->bonbastDown = true;

        $this->assertNull(Bonbast::usd());
    }

    // ── Keeping it ──────────────────────────────────────────────────────

    public function test_a_refresh_stores_the_rate_and_when_it_was_read(): void
    {
        $this->fakeBonbast();

        $this->assertSame(200300, $this->rates()->refresh());
        $this->assertSame(200300, $this->rates()->market());
        $this->assertFalse($this->rates()->isStale());
    }

    public function test_a_failed_refresh_leaves_the_last_good_rate_alone(): void
    {
        // The one that matters. A rate of zero — or a fall back to the .env constant — would
        // reprice every crypto invoice in the install the moment bonbast.com had a bad afternoon.
        $this->fakeBonbast();
        $this->rates()->refresh();

        $this->bonbastDown = true;

        $this->assertNull($this->rates()->refresh());
        $this->assertSame(200300, $this->rates()->market());
    }

    public function test_the_rate_survives_a_cache_flush(): void
    {
        // Held only in the cache, the rate is gone the first time anybody flushes — and «gone» here
        // means every crypto invoice falls back to a constant that was last true years ago.
        $this->fakeBonbast();
        $this->rates()->refresh();

        Cache::flush();

        $this->assertSame(200300, $this->rates()->market());
    }

    public function test_a_rate_nobody_has_refreshed_in_hours_is_called_stale(): void
    {
        $this->fakeBonbast();
        $this->rates()->refresh();

        $this->travel(3)->hours();

        $this->assertTrue($this->rates()->isStale());
        $this->assertSame(200300, $this->rates()->market(), 'stale is not the same as gone');
    }

    // ── Precedence ──────────────────────────────────────────────────────

    public function test_a_shops_own_rate_beats_the_market(): void
    {
        // Most sellers price at a margin over market. That must not be silently overwritten twice
        // an hour by a fetch they never asked for.
        $this->fakeBonbast();
        $this->rates()->refresh();
        $tenant = $this->shop(['nowpay' => ['usd_irt_rate' => '250000']]);

        $this->assertSame(250000, $this->rates()->usdFor($tenant));
    }

    public function test_the_market_fills_the_gap_a_seller_left(): void
    {
        $this->fakeBonbast();
        $this->rates()->refresh();

        $this->assertSame(200300, $this->rates()->usdFor($this->shop()));
    }

    public function test_with_no_market_rate_nothing_is_priced(): void
    {
        // A constant from the config used to answer here, and it was a third of the real dollar by the time anyone looked.
        PlatformSetting::forget('usd_irt_rate');

        $this->assertSame(0, $this->rates()->usdFor($this->shop()));
        $this->assertFalse($this->rates()->sells($this->shop(), 'nowpay'));
    }

    public function test_a_typed_rate_far_from_the_market_is_questioned(): void
    {
        $this->fakeBonbast();
        $this->rates()->refresh();

        $this->assertNull($this->rates()->rateProblem(210000));
        $this->assertStringContainsString('ریال', (string) $this->rates()->rateProblem(2003000));
        $this->assertStringContainsString('رقم', (string) $this->rates()->rateProblem(20030));
    }

    public function test_tether_follows_the_dollar_unless_the_shop_says_otherwise(): void
    {
        $this->fakeBonbast();
        $this->rates()->refresh();

        $this->assertSame(200300, $this->rates()->usdtFor($this->shop()));
        $this->assertSame(190000, $this->rates()->usdtFor(
            $this->shop(['crypto' => ['usdt_irt_rate' => '190000']])
        ));
    }

    // ── What it is all for ──────────────────────────────────────────────

    public function test_an_invoice_is_priced_at_the_live_rate(): void
    {
        $this->fakeBonbast();
        $this->rates()->refresh();

        $tenant = $this->shop(['nowpay' => ['api_key' => 'ABCDEF-1234567890']]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 2003000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'nowpay', 'amount' => 2003000,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);

        app(NowPaymentsProvider::class)->createInvoice($payment->fresh());

        // 2,003,000 Toman at 200,300/USD is ten dollars. At the old .env constant of 60,000 it
        // would have been $33.38 — the shop charging three times what it meant to.
        Http::assertSent(fn ($r) => (float) ($r->data()['price_amount'] ?? 0) === 10.0);
    }
}
