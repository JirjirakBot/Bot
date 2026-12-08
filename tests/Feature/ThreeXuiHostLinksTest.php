<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 3x-ui 3.4–3.7 build `clients/links` from the inbound's legacy externalProxy, which the panel form
 * no longer shows, while the subscription reads the managed hosts. A seller who moved servers and
 * fixed the host had a working sub link and a bot handing out the dead address (a live shop, 11-05).
 * On those versions the stored configs come from `clients/subLinks`, the sub server's own links.
 */
class ThreeXuiHostLinksTest extends TestCase
{
    use RefreshDatabase;

    private const UUID = '5edb82b3-abe4-4af8-a57e-79ff8d82a34f';

    private const OTHER_UUID = '80755885-3ed2-417c-8a05-cdec3b832fc8';

    private function panel(): Panel
    {
        $tenant = Tenant::create([
            'slug' => 'x'.Str::random(6), 'name' => 'X', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    private static function vmess(string $add, string $uuid): string
    {
        return 'vmess://'.base64_encode(json_encode(['add' => $add, 'id' => $uuid, 'port' => 110, 'ps' => 'vvv', 'v' => '2']));
    }

    private static function add(string $link): ?string
    {
        return json_decode(base64_decode(substr($link, 8)), true)['add'] ?? null;
    }

    /** What the faked panel answers; swapped per case. Http::fake stacks, so it is registered once. */
    private array $state = [];

    /** @var list<string> URLs asked since the last fakePanel(). */
    private array $hits = [];

    private bool $faked = false;

    /**
     * @param  array<int, array<string, mixed>>|null  $hosts  null = no hosts route (a panel before 3.4)
     * @param  array<int, string>|null  $subLinks  null = the route fails
     */
    private function fakePanel(string $version, ?array $hosts, ?array $subLinks, array $client = []): void
    {
        $client += ['id' => 2090, 'uuid' => self::UUID, 'email' => 'u1', 'subId' => 'sub-1', 'enable' => true];
        $this->state = ['version' => $version, 'hosts' => $hosts, 'subLinks' => $subLinks, 'client' => $client];
        $this->hits = [];
        if ($this->faked) {
            return;
        }
        $this->faked = true;

        Http::fake(function ($request) {
            $url = (string) $request->url();
            $this->hits[] = $url;
            ['version' => $version, 'hosts' => $hosts, 'subLinks' => $subLinks, 'client' => $client] = $this->state;

            return match (true) {
                str_contains($url, '/panel/api/clients/get/') => Http::response(['success' => true, 'obj' => [
                    'client' => $client, 'inboundIds' => [1], 'usedTraffic' => 0,
                ]]),
                str_contains($url, '/panel/api/clients/links/') => Http::response(['success' => true, 'obj' => [
                    self::vmess('198.51.100.20', $client['uuid'] ?? self::UUID),
                ]]),
                str_contains($url, '/panel/api/clients/subLinks/') => $subLinks === null
                    ? Http::response('404 page not found', 404)
                    : Http::response(['success' => true, 'obj' => $subLinks]),
                str_contains($url, '/panel/api/hosts/list') => $hosts === null
                    ? Http::response('404 page not found', 404)
                    : Http::response(['success' => true, 'obj' => $hosts]),
                str_contains($url, '/panel/api/server/status') => Http::response(['success' => true, 'obj' => [
                    'panelVersion' => $version,
                ]]),
                str_contains($url, '/panel/api/setting/all') => Http::response(['success' => true, 'obj' => ['subEnable' => false]]),
                default => Http::response(['success' => true, 'obj' => null]),
            };
        });
    }

    private static function host(int $inboundId, bool $disabled = false): array
    {
        return ['id' => 1, 'inboundId' => $inboundId, 'address' => '203.0.113.10', 'port' => 110, 'isDisabled' => $disabled];
    }

    private function asked(string $route): bool
    {
        foreach ($this->hits as $url) {
            if (str_contains($url, $route)) {
                return true;
            }
        }

        return false;
    }

    public function test_a_hosted_inbound_on_a_3_4_panel_gets_the_subscription_links(): void
    {
        // The subId is shared with another client: only this client's link is taken.
        $this->fakePanel('3.4.0', [self::host(1)], [
            self::vmess('203.0.113.10', self::UUID),
            self::vmess('203.0.113.10', self::OTHER_UUID),
        ]);

        $configs = (new ThreeXuiAdapter($this->panel()))->getAccount('u1')->configs;

        $this->assertCount(1, $configs);
        $this->assertSame('203.0.113.10', self::add($configs[0]));
        $this->assertStringContainsString(self::UUID, base64_decode(substr($configs[0], 8)));
    }

    public function test_a_panel_past_the_fix_keeps_its_own_links(): void
    {
        $this->fakePanel('3.8.0', [self::host(1)], [self::vmess('203.0.113.10', self::UUID)]);

        $configs = (new ThreeXuiAdapter($this->panel()))->getAccount('u1')->configs;

        $this->assertSame('198.51.100.20', self::add($configs[0]));
        $this->assertFalse($this->asked('/panel/api/clients/subLinks/'));
    }

    public function test_3_8_host_groups_are_read_by_their_inbound_list(): void
    {
        $group = ['groupId' => 'g1', 'inboundIds' => [3, 1], 'isDisabled' => false, 'remark' => 'r'];

        // A 3.11 panel answers groups and is past the fix: its own links stand.
        $this->fakePanel('3.11.0', [$group], [self::vmess('203.0.113.10', self::UUID)]);
        $configs = (new ThreeXuiAdapter($this->panel()))->getAccount('u1')->configs;
        $this->assertSame('198.51.100.20', self::add($configs[0]));
        $this->assertFalse($this->asked('/panel/api/clients/subLinks/'));

        // A panel that will not say its version: the group still counts as a host on inbound 1.
        $this->fakePanel('', [$group], [self::vmess('203.0.113.10', self::UUID)]);
        $configs = (new ThreeXuiAdapter($this->panel()))->getAccount('u1')->configs;
        $this->assertSame('203.0.113.10', self::add($configs[0]));

        // A disabled group does not.
        $this->fakePanel('', [['isDisabled' => true] + $group], [self::vmess('203.0.113.10', self::UUID)]);
        $configs = (new ThreeXuiAdapter($this->panel()))->getAccount('u1')->configs;
        $this->assertSame('198.51.100.20', self::add($configs[0]));
    }

    public function test_no_enabled_host_on_the_clients_inbound_keeps_the_links_without_asking_the_version(): void
    {
        foreach ([null, [], [self::host(1, disabled: true)], [self::host(7)]] as $hosts) {
            $this->fakePanel('3.4.0', $hosts, [self::vmess('203.0.113.10', self::UUID)]);

            $configs = (new ThreeXuiAdapter($this->panel()))->getAccount('u1')->configs;

            $this->assertSame('198.51.100.20', self::add($configs[0]), json_encode($hosts));
            $this->assertFalse($this->asked('/panel/api/clients/subLinks/'), json_encode($hosts));
            $this->assertFalse($this->asked('/panel/api/server/status'), json_encode($hosts));
        }
    }

    public function test_a_failed_or_foreign_sub_answer_keeps_the_links(): void
    {
        foreach ([null, [], [self::vmess('203.0.113.10', self::OTHER_UUID)]] as $subLinks) {
            $this->fakePanel('3.4.0', [self::host(1)], $subLinks);

            $configs = (new ThreeXuiAdapter($this->panel()))->getAccount('u1')->configs;

            $this->assertSame('198.51.100.20', self::add($configs[0]), json_encode($subLinks));
        }
    }

    public function test_a_trojan_or_shadowsocks_link_is_matched_by_its_password(): void
    {
        $trojan = 'trojan://Tr0janPass1@203.0.113.10:443?security=tls#vvv';
        $ss = 'ss://'.base64_encode('2022-blake3-aes-128-gcm:serverKey:Ss0ckPass1').'@203.0.113.10:8388#vvv';
        $this->fakePanel('3.6.0', [self::host(1)], [$trojan, $ss, 'trojan://SomeoneElse9@203.0.113.10:443#x'], [
            'uuid' => '', 'password' => 'Tr0janPass1',
        ]);

        $configs = (new ThreeXuiAdapter($this->panel()))->getAccount('u1')->configs;
        $this->assertSame([$trojan], $configs);

        $this->fakePanel('3.6.0', [self::host(1)], [$trojan, $ss], ['uuid' => '', 'password' => 'Ss0ckPass1']);

        $configs = (new ThreeXuiAdapter($this->panel()))->getAccount('u1')->configs;
        $this->assertSame([$ss], $configs);
    }
}
