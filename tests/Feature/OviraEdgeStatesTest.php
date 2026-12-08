<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\Ovira\OviraAdapter;
use App\Panels\Ovira\OviraRequestFailed;
use App\Panels\PanelAdapterFactory;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * States the first reviews did not reach, each checked against a live Ovira 2.4.0 where the panel's own answer mattered:
 *
 *  · `extend` adds bytes with no bounds check — a cap of 2^63-1 plus anything came back as -2 — and a plan with a
 *    gigantic GB figure overflowed the float → int cast;
 *  · the refusal memory (door) must not be shared between shops that merely share an address;
 *  · timestamps come back in the app's zone, and a zoned date goes out as the same instant.
 */
class OviraEdgeStatesTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;

    private const MAX = 1152921504606846976;

    private function panel(string $token = 'ovk_live_token_1', string $url = 'https://ov.test/jjtest'): Panel
    {
        $tenant = Tenant::create(['slug' => 'e'.Str::random(6), 'name' => 'E', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);

        return Panel::create(['tenant_id' => $tenant->id, 'type' => 'ovira', 'name' => 'OV', 'base_url' => $url, 'token' => $token, 'status' => 'active', 'audience' => 'all']);
    }

    private function adapterFor(Panel $panel): OviraAdapter
    {
        return app(PanelAdapterFactory::class)->make($panel);
    }

    /** @return array<string,mixed> */
    private function client(array $o = []): array
    {
        return $o + [
            'id' => 7, 'name' => 'ali', 'note' => 'n', 'contact' => '', 'enabled' => true, 'trafficLimit' => 5 * self::GB,
            'usedUp' => 0, 'usedDown' => 0, 'expireAt' => 1900000000, 'expireAfterDays' => 0, 'firstUsedAt' => 0, 'maxDevices' => 0,
            'resetStrategy' => 'none', 'resetEveryDays' => 0, 'staticIp' => '', 'instances' => [], 'groups' => [3], 'pending' => false,
            'status' => 'active', 'subUrl' => 'https://ov.test/sub/abc',
        ];
    }

    /** @var list<array{string,string,array<string,mixed>}> */
    private array $sent = [];

    /** @var array<string,mixed> */
    private array $served = [];

    private bool $faked = false;

    private function serveClient(array $client): void
    {
        $this->sent = [];
        $this->served = $client;
        if ($this->faked) {
            return;
        }
        $this->faked = true;
        Http::fake(function (Request $r) {
            $client = $this->served;
            $path = (string) preg_replace('#^/jjtest/api#', '', (string) parse_url($r->url(), PHP_URL_PATH));
            $this->sent[] = [$r->method(), $path, $r->method() === 'GET' ? [] : $r->data()];
            if ($r->method() === 'PUT') {
                return Http::response($client);
            }

            return Http::response(['client' => $client] + $client);
        });
    }

    private function bodyOf(string $method, string $route): array
    {
        foreach (array_reverse($this->sent) as [$m, $p, $b]) {
            if ($m === $method && $p === $route) {
                return $b;
            }
        }
        $this->fail("no {$method} {$route} was sent");
    }

    private function spec(array $o = []): AccountSpec
    {
        return new AccountSpec(...array_merge([
            'label' => 'ali_123', 'protocols' => ['vless'], 'dataLimitGb' => 50.0,
            'expiresAt' => CarbonImmutable::now()->addDays(30), 'locationRef' => 'g:3',
        ], $o));
    }

    // ── volume units ────────────────────────────────────────────────────

    public function test_a_gigantic_plan_volume_is_clamped_not_overflowed(): void
    {
        $this->serveClient($this->client());

        $this->adapterFor($this->panel())->createAccount($this->spec(['dataLimitGb' => 1.0e12]));

        $this->assertSame(self::MAX, $this->bodyOf('POST', '/clients')['trafficLimit'], 'a float beyond an int was never cast');
    }

    public function test_set_data_limit_clamps_and_zero_or_null_stay_unlimited(): void
    {
        $this->serveClient($this->client());
        $a = $this->adapterFor($this->panel());

        $a->setDataLimit('7', 1.0e30);
        $this->assertSame(self::MAX, $this->bodyOf('PUT', '/clients/7')['trafficLimit']);

        $a->setDataLimit('7', null);
        $this->assertSame(0, $this->bodyOf('PUT', '/clients/7')['trafficLimit']);

        $a->setDataLimit('7', 0.0);
        $this->assertSame(0, $this->bodyOf('PUT', '/clients/7')['trafficLimit']);

        $a->setDataLimit('7', 0.5);
        $this->assertSame(self::GB / 2, $this->bodyOf('PUT', '/clients/7')['trafficLimit']);
    }

    public function test_extra_volume_never_pushes_the_cap_past_the_room_the_panel_can_add_without_wrapping(): void
    {
        // Live 2.4.0: `extend` adds unchecked — (2^63-1) + bytes came back as a NEGATIVE cap (-2), a customer left with nothing.
        $this->serveClient($this->client(['trafficLimit' => self::MAX - self::GB]));
        $this->adapterFor($this->panel())->addTraffic('7', 5);
        $this->assertSame(self::GB, $this->bodyOf('POST', '/clients/7/extend')['bytes'], 'only the room that is left');

        $this->serveClient($this->client(['trafficLimit' => self::MAX]));
        $this->adapterFor($this->panel())->addTraffic('7', 5);
        $this->assertSame([], array_filter($this->sent, fn ($c) => $c[0] === 'POST'), 'a full cap is left alone');

        $this->serveClient($this->client(['trafficLimit' => 5 * self::GB]));
        $this->adapterFor($this->panel())->addTraffic('7', PHP_INT_MAX);
        $this->assertSame(self::MAX - 5 * self::GB, $this->bodyOf('POST', '/clients/7/extend')['bytes']);
    }

    public function test_extra_volume_on_an_unlimited_client_adds_nothing_and_a_normal_amount_is_exact(): void
    {
        $this->serveClient($this->client(['trafficLimit' => 0]));
        $this->adapterFor($this->panel())->addTraffic('7', 10);
        $this->assertSame([], array_filter($this->sent, fn ($c) => $c[0] === 'POST'));

        $this->serveClient($this->client(['trafficLimit' => 5 * self::GB]));
        $this->adapterFor($this->panel())->addTraffic('7', 10);
        $this->assertSame(10 * self::GB, $this->bodyOf('POST', '/clients/7/extend')['bytes']);
    }

    public function test_extra_volume_on_an_expired_client_is_still_added_and_the_status_stays_the_panels(): void
    {
        $this->serveClient($this->client(['status' => 'expired', 'expireAt' => 1700000000]));

        $r = $this->adapterFor($this->panel())->addTraffic('7', 3);

        $this->assertSame(3 * self::GB, $this->bodyOf('POST', '/clients/7/extend')['bytes']);
        $this->assertSame('expired', $r->status, 'volume does not revive a lapsed client; the renewal path does');
    }

    // ── time ────────────────────────────────────────────────────────────

    public function test_an_end_date_comes_back_in_the_apps_zone_and_a_zoned_date_goes_out_as_the_same_instant(): void
    {
        config(['app.timezone' => 'Asia/Tehran']);
        $this->serveClient($this->client(['expireAt' => 1900000000]));
        $a = $this->adapterFor($this->panel());

        $r = $a->getAccount('7');

        $this->assertSame(1900000000, $r->expiresAt->getTimestamp());
        $this->assertSame('Asia/Tehran', $r->expiresAt->getTimezone()->getName(), 'not UTC wall-clock');
        $this->assertSame('21:16', $r->expiresAt->format('H:i'), '17:46 UTC is 21:16 in Tehran');

        $when = CarbonImmutable::parse('2031-01-01 12:00:00', 'Asia/Tehran');
        $a->createAccount($this->spec(['expiresAt' => $when]));
        $this->assertSame($when->getTimestamp(), $this->bodyOf('POST', '/clients')['expireAt']);

        $a->extend('7', $when);
        $this->assertSame($when->getTimestamp(), $this->bodyOf('PUT', '/clients/7')['expireAt']);
    }

    public function test_a_not_yet_started_client_is_never_shortened_by_a_renewal_that_computes_a_nearer_date(): void
    {
        $this->serveClient($this->client(['pending' => true, 'expireAt' => 0, 'expireAfterDays' => 45]));

        $this->adapterFor($this->panel())->extend('7', now()->addDays(10)->toDateTimeImmutable());

        $put = $this->bodyOf('PUT', '/clients/7');
        $this->assertSame(45, $put['expireAfterDays']);
        $this->assertSame(0, $put['expireAt'], 'the clock still starts at the first connection');
    }

    // ── the refusal memory is per panel and per token ───────────────────

    public function test_two_shops_on_one_address_with_different_tokens_do_not_share_a_door(): void
    {
        Http::fake(function (Request $r) {
            if (($r->header('Authorization')[0] ?? '') === 'Bearer ovk_dead') {
                return Http::response(['error' => 'this API token is not valid', 'code' => 'token_invalid'], 401);
            }

            return Http::response(['admin' => ['id' => 1], 'perms' => []]);
        });
        $dead = $this->adapterFor($this->panel('ovk_dead'));
        $good = $this->adapterFor($this->panel('ovk_good'));

        $this->assertFalse($dead->health()->reachable);
        $this->assertFalse($dead->health()->reachable, 'answered from memory');
        Http::assertSentCount(1);

        $this->assertTrue($good->health()->reachable, 'the other shop is not locked out by the first one\'s dead token');
    }

    public function test_the_same_token_on_two_panels_keeps_two_doors(): void
    {
        $key = fn (Panel $p) => (new \ReflectionMethod(OviraAdapter::class, 'doorKey'))->invoke($this->adapterFor($p));
        $a = $this->panel('ovk_same');
        $b = $this->panel('ovk_same');

        $this->assertNotSame($key($a), $key($b));
        $this->assertStringNotContainsString('ovk_same', $key($a), 'the token itself never sits in a cache key');

        $withToken = $key($a->fresh());
        $a->update(['token' => 'ovk_changed']);
        $this->assertNotSame($withToken, $key($a->fresh()), 'a new token is a new key');

        $before = $key($a->fresh());
        $a->update(['base_url' => 'https://ov.test/other-secret']);
        $this->assertNotSame($before, $key($a->fresh()), 'a changed address is a new key');
    }

    public function test_a_refusal_is_remembered_in_the_cache_and_forgotten_when_the_address_changes(): void
    {
        Http::fake(fn () => Http::response(['error' => 'this API token is not valid', 'code' => 'token_invalid'], 401));
        $panel = $this->panel('ovk_dead');

        $this->adapterFor($panel)->health();
        $this->adapterFor($panel)->health();
        Http::assertSentCount(1);

        $panel->update(['base_url' => 'https://ov.test/fixed-path']);
        $this->adapterFor($panel->fresh())->health();
        Http::assertSentCount(2);
    }

    // ── a wrong address is not «the account vanished» ───────────────────

    public function test_a_wrong_secret_path_reads_as_unreadable_never_as_every_account_gone(): void
    {
        Http::fake(fn () => Http::response('404 page not found', 404, ['Content-Type' => 'text/plain']));
        $a = $this->adapterFor($this->panel(url: 'https://ov.test/changed-path'));

        try {
            $a->getAccount('7');
            $this->fail('expected a refusal');
        } catch (OviraRequestFailed $e) {
            $this->assertSame('wrong_path', $e->errorCode);
            $this->assertFalse($e->isNotFound(), 'the sweep must not count it as a vanished service');
            $this->assertTrue($e->isHostWide());
        }

        $got = $a->getAccounts(array_map('strval', range(1, 12)));
        $this->assertSame([], $got);
        $this->assertSame(array_map('strval', range(1, 12)), $a->unreadable(), 'all twelve are unreadable, none missing');

        $health = $a->health();
        $this->assertFalse($health->reachable);
        $this->assertStringContainsString('wrong_path', (string) $health->error);
    }
}
