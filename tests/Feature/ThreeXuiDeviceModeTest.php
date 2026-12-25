<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use App\Support\DeviceMode;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * «محدودیت دستگاه» on 3x-ui: the plan's number sent as `limitIp`, `limitHwid` or both.
 *
 * Upstream facts the fixtures follow (MHSanaei/3x-ui): `limitHwid` is a per-client field since 3.7.0
 * (absent from internal/web/service/client.go at v3.6.0, present at v3.7.0) and rides INSIDE the
 * `client` object of clients/add and in the update body; 0 = unlimited.
 */
class ThreeXuiDeviceModeTest extends TestCase
{
    use RefreshDatabase;

    private function panel(?string $mode): Panel
    {
        $tenant = Tenant::create(['slug' => 'dm'.Str::random(6), 'name' => 'X', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);

        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://panel.test',
            'token' => 'tok', 'status' => 'active', 'audience' => 'all',
            'meta' => $mode === null ? null : ['device_mode' => $mode],
        ]);
    }

    /** @var array<string,mixed> */
    private array $stored = [];

    private function fake(string $version, array $client = []): void
    {
        $this->stored = $client + ['id' => 7, 'uuid' => 'u-1', 'email' => 'ali', 'subId' => 's', 'limitIp' => 0, 'totalGB' => 0, 'expiryTime' => 0, 'enable' => true];
        Http::fake(function ($request) use ($version) {
            $url = (string) $request->url();
            if (str_contains($url, '/server/status')) {
                return Http::response(['success' => true, 'obj' => ['panelVersion' => $version]]);
            }
            if (str_contains($url, '/clients/get/')) {
                return Http::response(['success' => true, 'obj' => ['client' => $this->stored, 'inboundIds' => [1], 'usedTraffic' => 0]]);
            }
            if (str_contains($url, '/clients/list')) {
                return Http::response(['success' => true, 'obj' => [$this->stored]]);
            }
            if (str_contains($url, '/inbounds/list')) {
                return Http::response(['success' => true, 'obj' => [['id' => 1, 'remark' => 'a', 'protocol' => 'vless', 'port' => 443, 'enable' => true, 'settings' => '{"clients":[]}', 'streamSettings' => '{"network":"tcp","security":"none"}']]]);
            }

            return Http::response(['success' => true, 'obj' => []]);
        });
    }

    /** @return array<string,mixed> the body of the last write of this URL fragment */
    private function body(string $fragment): array
    {
        $sent = [];
        foreach (Http::recorded() as [$request]) {
            if ($request->method() === 'POST' && str_contains((string) $request->url(), $fragment)) {
                $sent = $request->data();
            }
        }

        return $sent;
    }

    public function test_default_is_ip_and_sends_no_hwid(): void
    {
        $this->fake('3.11.0');
        (new ThreeXuiAdapter($this->panel(null)))->setIpLimit('ali', 2);

        $update = $this->body('/clients/update/');
        $this->assertSame(2, $update['limitIp']);
        $this->assertArrayNotHasKey('limitHwid', $update, 'a shop that never chose HWID sends exactly what it always did');
    }

    public function test_hwid_mode_sends_limit_hwid_and_zero_ip(): void
    {
        $this->fake('3.11.0');
        (new ThreeXuiAdapter($this->panel(DeviceMode::HWID)))->setIpLimit('ali', 2);

        $update = $this->body('/clients/update/');
        $this->assertSame(2, $update['limitHwid']);
        $this->assertSame(0, $update['limitIp']);
    }

    public function test_both_mode_sends_both(): void
    {
        $this->fake('3.7.0');
        (new ThreeXuiAdapter($this->panel(DeviceMode::BOTH)))->setIpLimit('ali', 3);

        $update = $this->body('/clients/update/');
        $this->assertSame([3, 3], [$update['limitIp'], $update['limitHwid']]);
    }

    public function test_an_older_panel_falls_back_to_ip_instead_of_sending_a_field_it_ignores(): void
    {
        $this->fake('3.6.0');
        (new ThreeXuiAdapter($this->panel(DeviceMode::HWID)))->setIpLimit('ali', 2);
        $update = $this->body('/clients/update/');
        $this->assertSame(2, $update['limitIp'], 'the cap must still bite, as IP');
        $this->assertArrayNotHasKey('limitHwid', $update);

        // a panel that will not say its version is treated the same way
        $this->fake('3.11.0');
        Http::fake(fn ($r) => str_contains((string) $r->url(), '/server/status')
            ? Http::response('', 404)
            : Http::response(['success' => true, 'obj' => ['client' => $this->stored, 'inboundIds' => [1]]]));
        (new ThreeXuiAdapter($this->panel(DeviceMode::BOTH)))->setIpLimit('ali', 2);
        $this->assertArrayNotHasKey('limitHwid', $this->body('/clients/update/'));
    }

    public function test_in_ip_mode_an_hwid_the_admin_set_in_the_panel_is_carried_not_erased(): void
    {
        $this->fake('3.11.0', ['limitHwid' => 4]);
        (new ThreeXuiAdapter($this->panel(null)))->setIpLimit('ali', 2);

        $this->assertSame(4, $this->body('/clients/update/')['limitHwid']);
    }

    public function test_create_account_carries_the_cap_in_the_client_object(): void
    {
        $this->fake('3.11.0');
        $spec = new AccountSpec(label: 'ali', protocols: ['vless'], dataLimitGb: 5,
            expiresAt: CarbonImmutable::parse('2030-01-01'), locationRef: '1', ipLimit: 2);
        try {
            (new ThreeXuiAdapter($this->panel(DeviceMode::HWID)))->createAccount($spec);
        } catch (\Throwable) {
            // the read-back is not what this is about
        }

        $client = $this->body('/clients/add')['client'] ?? [];
        $this->assertSame(2, $client['limitHwid'] ?? null);
        $this->assertSame(0, $client['limitIp'] ?? null);
    }

    public function test_the_cap_reads_back_from_hwid_and_falls_back_to_the_ip_cap_for_older_clients(): void
    {
        $this->fake('3.11.0', ['limitHwid' => 3, 'limitIp' => 0]);
        $this->assertSame(3, (new ThreeXuiAdapter($this->panel(DeviceMode::HWID)))->getAccount('ali')->ipLimit);

        // a client sold before the switch still has its cap in limitIp — the bot's copy must not become 0
        $this->fake('3.11.0', ['limitHwid' => 0, 'limitIp' => 2]);
        $this->assertSame(2, (new ThreeXuiAdapter($this->panel(DeviceMode::HWID)))->getAccount('ali')->ipLimit);

        $this->fake('3.11.0', ['limitHwid' => 3, 'limitIp' => 2]);
        $this->assertSame(2, (new ThreeXuiAdapter($this->panel(null)))->getAccount('ali')->ipLimit, 'ip mode reads limitIp as it always did');
    }

    public function test_mode_helpers_and_only_3xui_can_hold_the_setting(): void
    {
        $p = $this->panel(DeviceMode::HWID);
        $this->assertSame(DeviceMode::HWID, DeviceMode::of($p));
        $this->assertFalse(DeviceMode::save($p, 'bogus'));
        $this->assertSame(DeviceMode::IP, DeviceMode::effective(DeviceMode::BOTH, '3.6.9'));
        $this->assertSame(DeviceMode::BOTH, DeviceMode::effective(DeviceMode::BOTH, '3.7.0'));

        $other = Panel::create(['tenant_id' => $p->tenant_id, 'type' => 'marzban', 'name' => 'M', 'base_url' => 'http://m.test', 'token' => 't', 'status' => 'active', 'audience' => 'all', 'meta' => ['device_mode' => 'hwid']]);
        $this->assertSame(DeviceMode::IP, DeviceMode::of($other), 'a stray key on another panel type is ignored');
        $this->assertFalse(DeviceMode::save($other, DeviceMode::HWID));
    }

    /** `inbounds/list` carries no `limitHwid`: its `limitIp: 0` was written over the real cap by every sync. */
    public function test_a_bulk_read_that_does_not_state_the_hwid_cap_says_nothing_about_it(): void
    {
        $stat = ['email' => 'ali', 'up' => 0, 'down' => 0, 'total' => 0, 'expiryTime' => 0, 'enable' => true];
        $client = ['email' => 'ali', 'id' => 'u-1', 'subId' => 's', 'limitIp' => 0, 'enable' => true];
        Http::fake(fn ($r) => Http::response(['success' => true, 'obj' => str_contains((string) $r->url(), '/inbounds/list')
            ? [['id' => 1, 'protocol' => 'vless', 'settings' => json_encode(['clients' => [$client]]), 'clientStats' => [$stat]]]
            : []]));

        $read = fn (?string $mode) => (new ThreeXuiAdapter($this->panel($mode)))->getAccounts(['ali'])['ali']->ipLimit;

        $this->assertNull($read(DeviceMode::HWID));
        $this->assertSame(0, $read(null), 'under the IP cap a 0 is «no cap»');
    }

    /** trojan and shadowsocks know the client by its password, hysteria by its auth. */
    public function test_revoking_rotates_the_password_and_auth_too(): void
    {
        $key = base64_encode(random_bytes(16));
        $this->fake('3.13.0', ['password' => $key, 'auth' => 'old-auth']);
        (new ThreeXuiAdapter($this->panel(null)))->revokeSubscription('ali');

        $sent = $this->body('/clients/update/');
        $this->assertNotSame($key, $sent['password']);
        $this->assertSame(16, strlen((string) base64_decode($sent['password'], true)), 'a 2022 cipher takes a key of one width only');
        $this->assertNotSame('old-auth', $sent['auth']);

        $this->fake('3.13.0');
        (new ThreeXuiAdapter($this->panel(null)))->revokeSubscription('ali');
        $this->assertSame('', $this->body('/clients/update/')['password'], 'a client without one is not given one');
    }

    public function test_the_subscription_address_follows_the_sub_servers_own_certificate(): void
    {
        $s = ['subPort' => 2096, 'subCertFile' => '', 'subKeyFile' => ''];

        $this->assertSame('http', ThreeXuiAdapter::subScheme($s, 'https://panel.test'));
        $this->assertSame('https', ThreeXuiAdapter::subScheme(['subCertFile' => '/c.pem', 'subKeyFile' => '/k.pem'] + $s, 'http://panel.test'));
        $this->assertSame('https', ThreeXuiAdapter::subScheme(['subPort' => 443] + $s, 'https://panel.test'), 'a proxy in front');
        $this->assertSame('https', ThreeXuiAdapter::subScheme(['subPort' => 2096], 'https://panel.test'), 'a build that does not say');
    }
}
