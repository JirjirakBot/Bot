<?php

namespace Tests\Feature;

use App\Models\PlatformSetting;
use App\Services\ExchangeRate;
use App\Support\Bonbast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BonbastThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_rate_limit_on_the_homepage_is_shared_and_keeps_the_last_good_price(): void
    {
        PlatformSetting::put('usd_irt_rate', '100000');
        Http::fake(['*' => Http::response('', 429, ['Retry-After' => '600'])]);
        $this->assertNull(app(ExchangeRate::class)->refresh());
        $this->assertNull(app(ExchangeRate::class)->refresh());
        // Counted on its own: a refresh asks the tether books first (TetherMarket), and the
        // cooldown under test is Bonbast's.
        $this->assertSame(1, $this->bonbastRequests());
        $this->assertSame(100000, app(ExchangeRate::class)->market());
        $this->travel(601)->seconds();
        $this->assertNull(Bonbast::usd());
        $this->assertSame(2, $this->bonbastRequests());
    }

    private function bonbastRequests(): int
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), 'bonbast.com'))->count();
    }

    public function test_json_throttle_respects_an_http_date_without_requesting_a_fresh_token(): void
    {
        Http::fake(fn ($r) => str_ends_with($r->url(), '/json')
            ? Http::response('', 429, ['Retry-After' => now()->addMinutes(12)->toRfc7231String()])
            : Http::response('<script>param: "fixture-token"</script>'));
        $this->assertNull(Bonbast::usd());
        $this->travel(5)->minutes();
        $this->assertNull(Bonbast::usd());
        Http::assertSentCount(2);
        $this->travel(8)->minutes();
        $this->assertNull(Bonbast::usd());
        Http::assertSentCount(4);
    }

    public function test_missing_retry_after_uses_a_fifteen_minute_cooldown(): void
    {
        Http::fake(['*' => Http::response('', 429)]);
        Bonbast::usd();
        $this->travel(14)->minutes();
        Bonbast::usd();
        Http::assertSentCount(1);
    }
}
