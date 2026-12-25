<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\PanelAdapterFactory;
use App\Panels\PasarGuard\PasarGuardAdapter;
use App\Services\PanelNodeSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Two things a shop on PasarGuard reported as «the bot is broken», both checked on its production panels:
 *
 *  - «تک‌کاربره» plans sold with nothing enforced: the bot never sent PasarGuard's `hwid_limit`.
 *  - «I changed the subscription address and new sales still get the old one»: the admin the bot
 *    logs in with had its own `sub_domain`, which PasarGuard puts before the panel-wide prefix —
 *    and no screen said so.
 */
class PasarGuardDeviceLimitTest extends TestCase
{
    use RefreshDatabase;

    private function panel(): Panel
    {
        $tenant = Tenant::create(['slug' => 'pgd'.Str::random(5), 'name' => 'PG', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);

        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'P',
            'base_url' => 'http://pg.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    /** @return array<string,mixed>|null the body of the user POST */
    private function createdWith(?int $ipLimit): ?array
    {
        Http::fake([
            'pg.test/api/user' => Http::response(['username' => 'cust-1', 'status' => 'active', 'hwid_limit' => $ipLimit]),
            '*' => Http::response(['username' => 'cust-1', 'status' => 'active', 'hwid_limit' => $ipLimit, 'proxy_settings' => []]),
        ]);
        $adapter = app(PanelAdapterFactory::class)->make($this->panel());
        try {
            $adapter->createAccount(new AccountSpec(label: 'cust-1', protocols: ['vless'], dataLimitGb: 150,
                expiresAt: CarbonImmutable::parse('2030-01-01'), locationRef: '1', ipLimit: $ipLimit));
        } catch (\Throwable) {
            // the read-back is not what this is about
        }
        foreach (Http::recorded() as [$request]) {
            if ($request->method() === 'POST' && str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/api/user')) {
                return $request->data();
            }
        }

        return null;
    }

    public function test_a_single_user_plan_is_sent_as_a_device_limit(): void
    {
        $this->assertSame(1, $this->createdWith(1)['hwid_limit'] ?? null);
    }

    public function test_a_plan_with_no_cap_sends_none(): void
    {
        $this->assertArrayNotHasKey('hwid_limit', (array) $this->createdWith(null));
        Http::fake();   // reset recorded
        $this->assertArrayNotHasKey('hwid_limit', (array) $this->createdWith(0));
    }

    public function test_the_limit_reads_back_and_zero_clears_it(): void
    {
        Http::fake(['*' => Http::response(['username' => 'cust-1', 'status' => 'active', 'hwid_limit' => 2, 'proxy_settings' => []])]);
        $adapter = app(PanelAdapterFactory::class)->make($this->panel());

        $this->assertSame(2, $adapter->setIpLimit('cust-1', 2)->ipLimit);
        $adapter->setIpLimit('cust-1', 0);
        $cleared = collect(Http::recorded())->last(fn ($pair) => $pair[0]->method() === 'PUT');
        $this->assertArrayHasKey('hwid_limit', $cleared[0]->data());
        $this->assertNull($cleared[0]->data()['hwid_limit'], 'no cap is null on PasarGuard, not 0');
    }

    public function test_the_panel_card_says_which_domain_new_links_get_and_why(): void
    {
        $panel = $this->panel();
        Http::fake([
            'pg.test/api/admin' => Http::response(['username' => 'Milad', 'sub_domain' => 'https://old-domain.ir']),
            'pg.test/api/settings' => Http::response(['subscription' => ['url_prefix' => 'https://new-domain.ir']]),
            '*' => Http::response(['groups' => [['id' => 1, 'name' => 'g1', 'inbound_tags' => ['vless-in']]], 'total' => 1, 'cores' => []]),
        ]);

        /** @var PasarGuardAdapter $adapter */
        $adapter = app(PanelAdapterFactory::class)->make($panel);
        $origin = $adapter->subscriptionOrigin();
        $this->assertSame(['https://old-domain.ir', true], [$origin['domain'], $origin['overridden']]);

        app(PanelNodeSyncService::class)->sync($panel);
        $line = PanelNodeSyncService::freshnessLine($panel->fresh());

        $this->assertStringContainsString('https://old-domain.ir', $line);
        $this->assertStringContainsString('«Milad»', $line);
        $this->assertStringContainsString('https://new-domain.ir', $line, 'the panel-wide address it overrides is named');
    }

    /** A renewal onto a plan of fewer devices failed after it was paid: the panel wants them removed first. */
    public function test_a_cap_below_the_registered_devices_forgets_them_and_is_written(): void
    {
        foreach ([true, false] as $mayReset) {
            $devices = 3;
            $calls = [];
            Http::swap(new Factory);
            Http::fake(function ($r) use (&$devices, &$calls, $mayReset) {
                $path = (string) parse_url($r->url(), PHP_URL_PATH);
                if (str_ends_with($path, '/hwids/reset')) {
                    $calls[] = $path;
                    $devices = $mayReset ? 0 : $devices;

                    return Http::response([], $mayReset ? 200 : 403);
                }
                if ($r->method() === 'PUT' && $devices > (int) $r->data()['hwid_limit']) {
                    return Http::response(['detail' => "Cannot lower HWID limit below current device count ({$devices}). Remove devices first."], 400);
                }

                return Http::response(['id' => 7, 'username' => 'cust-1', 'status' => 'active', 'hwid_limit' => 1]);
            });
            $adapter = app(PanelAdapterFactory::class)->make($this->panel());

            try {
                $this->assertSame(1, $adapter->setIpLimit('cust-1', 1)->ipLimit);
                $this->assertTrue($mayReset);
            } catch (PanelRequestFailed $e) {
                $this->assertFalse($mayReset);
                $this->assertStringContainsString('Cannot lower HWID limit', $e->getMessage(), 'the panel\'s own reason, not the 403');
            }
            $this->assertSame(['/api/user/7/hwids/reset'], $calls);
        }
    }
}
