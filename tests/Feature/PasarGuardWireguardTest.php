<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\ConfigFile;
use App\Panels\PanelAdapterFactory;
use App\Panels\PasarGuard\PasarGuardAdapter;
use App\Services\PanelNodeSyncService;
use App\Support\ConfigDelivery;
use App\Support\ProvisionErrorText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;
use ZipArchive;

/**
 * WireGuard on PasarGuard — «میدونم که هسته وایرگارد پشتیبانی میکنه».
 *
 * PasarGuard runs WireGuard as a core of its own (`type: wg`) and gives it out three ways: a
 * `wireguard://` link in `/links` (which the bot already collected), sing-box/clash outbounds, and a
 * ZIP of `.conf` files. The official WireGuard app reads only the last, and the bot never fetched it,
 * so a customer who installed that app had nothing it could open.
 *
 * The shapes here are the panel's own, read from PasarGuard 5.4.1's source: the admin route
 * `/api/user/{id}/subscription/wireguard` answers `application/zip`, one `{host remark}.conf` per
 * host, and a user whose group reaches no `wg` core has `wireguard.private_key` = null.
 */
class PasarGuardWireguardTest extends TestCase
{
    use RefreshDatabase;

    private const CONF = "[Interface]\nPrivateKey = aaa\nAddress = 10.66.66.2/32\n\n[Peer]\nPublicKey = bbb\nAllowedIPs = 0.0.0.0/0, ::/0\nEndpoint = de.example.com:51820\n";

    private function panel(): Panel
    {
        $tenant = Tenant::create([
            'slug' => 'pgwg'.Str::random(5), 'name' => 'PG', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'P',
            'base_url' => 'http://pg.test', 'username' => 'admin', 'password' => 'pw',
            'status' => 'active', 'audience' => 'all',
        ]);
    }

    /** @param  array<string, string>  $entries  archive name => contents */
    private static function zip(array $entries): string
    {
        // What the panel answers for a user with no profile: the 22-byte end-of-archive record alone.
        // ZipArchive writes no file at all for an archive with no entries, so it is spelled out.
        if ($entries === []) {
            return "PK\x05\x06".str_repeat("\0", 18);
        }

        $path = tempnam(sys_get_temp_dir(), 'wgt');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    private function fakeUser(?string $privateKey, string $zip = ''): void
    {
        Http::fake([
            'pg.test/api/admin/token' => Http::response(['access_token' => 'jwt']),
            'pg.test/api/user/by-username/*' => Http::response([
                'id' => 7, 'username' => 'ali_1', 'status' => 'active',
                'proxy_settings' => ['wireguard' => ['private_key' => $privateKey, 'public_key' => $privateKey ? 'pub' : null, 'peer_ips' => []]],
            ]),
            'pg.test/api/user/7/subscription/wireguard' => Http::response($zip, 200, ['Content-Type' => 'application/zip']),
        ]);
    }

    // ── the files ──────────────────────────────────────────────────────

    public function test_a_wireguard_user_gets_one_conf_per_host(): void
    {
        $this->fakeUser('priv', self::zip([
            'Germany_1.conf' => self::CONF,
            'آلمان_🇩🇪.conf' => self::CONF,
            'readme.txt' => 'not a profile',
        ]));

        $files = app(PanelAdapterFactory::class)->make($this->panel())->configFiles('ali_1');

        $this->assertCount(2, $files, 'the two .conf entries, and not the stray file');
        foreach ($files as $file) {
            $this->assertInstanceOf(ConfigFile::class, $file);
            $this->assertSame('wireguard', $file->protocol);
            $this->assertStringContainsString('[Interface]', $file->contents);
            // What the official app accepts as a tunnel name — a Persian remark is refused on import.
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_=+.-]{1,15}\.conf$/', $file->filename);
        }
        $this->assertSame('Germany-1.conf', $files[0]->filename);
        $this->assertSame('wg-2.conf', $files[1]->filename);
        $this->assertStringContainsString('آلمان', $files[1]->label, 'the remark goes on the caption instead');
    }

    public function test_it_asks_the_admin_route_not_the_public_subscription(): void
    {
        // The public `/sub/{token}/wireguard` is gated by the panel's per-format switch and by HWID
        // registration; the bot's own delivery must not depend on either.
        $this->fakeUser('priv', self::zip(['x.conf' => self::CONF]));

        app(PanelAdapterFactory::class)->make($this->panel())->configFiles('ali_1');

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/user/7/subscription/wireguard'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/sub/'));
    }

    public function test_a_user_without_a_wireguard_key_costs_one_read_and_gets_nothing(): void
    {
        // Every account on a panel with no wg core: the panel minted no key.
        $this->fakeUser(null);

        $files = app(PanelAdapterFactory::class)->make($this->panel())->configFiles('ali_1');

        $this->assertSame([], $files);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/subscription/wireguard'));
    }

    public function test_an_empty_or_broken_archive_is_no_files_not_an_error(): void
    {
        $this->assertSame([], PasarGuardAdapter::wireguardConfs(self::zip([])));
        $this->assertSame([], PasarGuardAdapter::wireguardConfs('not a zip'));
        $this->assertSame([], PasarGuardAdapter::wireguardConfs(''));
    }

    public function test_two_hosts_with_the_same_remark_do_not_overwrite_each_other(): void
    {
        $files = PasarGuardAdapter::wireguardConfs(self::zip([
            'DE.conf' => self::CONF,
            'de/DE.conf' => self::CONF,
        ]));

        $this->assertSame(['DE.conf', 'DE-2.conf'], array_map(fn (ConfigFile $f) => $f->filename, $files));
    }

    // ── the locations ───────────────────────────────────────────────────

    public function test_a_group_of_only_wireguard_inbounds_is_labelled_wireguard(): void
    {
        Http::fake([
            'pg.test/api/admin/token' => Http::response(['access_token' => 'jwt']),
            'pg.test/api/cores' => Http::response(['cores' => [
                ['id' => 1, 'type' => 'xray', 'config' => []],
                ['id' => 2, 'type' => 'wg', 'config' => ['interface_name' => 'wg0']],
            ]]),
            'pg.test/api/groups' => Http::response([
                ['id' => 1, 'name' => 'WG', 'inbound_tags' => ['wg0']],
                ['id' => 2, 'name' => 'Mixed', 'inbound_tags' => ['wg0', 'VLESS TCP']],
                ['id' => 3, 'name' => 'Xray', 'inbound_tags' => ['VLESS TCP']],
            ]),
        ]);

        $locations = app(PanelAdapterFactory::class)->make($this->panel())->listLocations();
        $byName = [];
        foreach ($locations as $l) {
            $byName[$l->name] = $l->protocol;
        }

        $this->assertSame('wireguard', $byName['WG']);
        $this->assertNull($byName['Mixed'], 'a mixed group also sells xray — calling it WireGuard would hide that');
        $this->assertNull($byName['Xray']);
    }

    public function test_the_wireguard_cores_are_read_once_not_on_every_purchase(): void
    {
        // listLocations() runs on every sale in «همهٔ لوکیشن‌ها» mode; a label is not worth a request
        // per sale.
        Http::fake([
            'pg.test/api/admin/token' => Http::response(['access_token' => 'jwt']),
            'pg.test/api/cores' => Http::response(['cores' => [['id' => 2, 'type' => 'wg', 'config' => ['interface_name' => 'wg0']]]]),
            'pg.test/api/groups' => Http::response([['id' => 1, 'name' => 'WG', 'inbound_tags' => ['wg0']]]),
        ]);
        $adapter = app(PanelAdapterFactory::class)->make($this->panel());

        $adapter->listLocations();
        $second = $adapter->listLocations();

        $this->assertSame('wireguard', $second[0]->protocol);
        $this->assertCount(1, Http::recorded(fn ($r) => str_ends_with($r->url(), '/api/cores')));
    }

    public function test_an_admin_who_may_not_read_cores_still_gets_the_locations(): void
    {
        Http::fake([
            'pg.test/api/admin/token' => Http::response(['access_token' => 'jwt']),
            'pg.test/api/cores' => Http::response(['detail' => 'Permission denied: cores.read'], 403),
            'pg.test/api/groups' => Http::response([['id' => 1, 'name' => 'WG', 'inbound_tags' => ['wg0']]]),
        ]);

        $panel = $this->panel();
        $adapter = app(PanelAdapterFactory::class)->make($panel);
        $locations = $adapter->listLocations();

        $this->assertCount(1, $locations);
        $this->assertNull($locations[0]->protocol);
        $this->assertSame(['cores.read'], $adapter->permissionGaps(), 'the gap is named, not swallowed');

        // …and still named when the (empty) list is answered from the cache.
        $later = app(PanelAdapterFactory::class)->make($panel);
        $later->listLocations();
        $this->assertSame(['cores.read'], $later->permissionGaps());
        $this->assertCount(1, Http::recorded(fn ($r) => str_ends_with($r->url(), '/api/cores')));
    }

    // ── a restricted operator, end to end ──────────────────────────────

    /** The panel as a PasarGuard operator role without cores.read / groups.read sees it. */
    private function fakeRestrictedPanel(bool &$granted): void
    {
        Http::fake(function ($request) use (&$granted) {
            $url = $request->url();

            return match (true) {
                str_ends_with($url, '/api/admin/token') => Http::response(['access_token' => 'jwt']),
                str_ends_with($url, '/api/cores') => $granted
                    ? Http::response(['cores' => [['id' => 2, 'type' => 'wg', 'config' => ['interface_name' => 'wg-de']]]])
                    : Http::response(['detail' => 'Permission denied: cores.read'], 403),
                str_ends_with($url, '/api/groups') => $granted
                    ? Http::response([['id' => 10, 'name' => 'pm-wg', 'inbound_tags' => ['wg-de']]])
                    : Http::response(['detail' => 'Permission denied: groups.read'], 403),
                str_ends_with($url, '/api/groups/simple') => Http::response(['groups' => [['id' => 10, 'name' => 'pm-wg']], 'total' => 1]),
                default => Http::response(['detail' => 'Not Found'], 404),
            };
        });
    }

    public function test_a_restricted_operator_is_told_which_permissions_the_bot_lacks(): void
    {
        $granted = false;
        $this->fakeRestrictedPanel($granted);
        $panel = $this->panel();

        app(PanelNodeSyncService::class)->sync($panel);

        $panel->refresh();
        $this->assertEqualsCanonicalizing(['cores.read', 'groups.read'], $panel->meta['node_sync']['limits']);
        $loc = Location::where('panel_id', $panel->id)->sole();
        $this->assertSame('pm-wg', $loc->name, 'the simple list still yields the location');
        $this->assertNull($loc->protocol, 'but nobody can say what it serves');
        $line = PanelNodeSyncService::freshnessLine($panel);
        $this->assertStringContainsString('cores.read', $line);
        $this->assertStringContainsString('WireGuard', $line);
        $this->assertStringContainsString('📡 پروتکل', $line, 'the remedy is named');
    }

    public function test_a_hand_set_wireguard_label_survives_every_sync_that_cannot_see_protocols(): void
    {
        $granted = false;
        $this->fakeRestrictedPanel($granted);
        $panel = $this->panel();
        app(PanelNodeSyncService::class)->sync($panel);
        $loc = Location::where('panel_id', $panel->id)->sole();
        $loc->update(['protocol' => 'wireguard']);   // «📡 پروتکل» → WireGuard

        Cache::flush();
        app(PanelNodeSyncService::class)->sync($panel->fresh());

        $this->assertSame('wireguard', $loc->fresh()->protocol);
    }

    public function test_a_permission_granted_later_clears_the_warning_and_labels_the_group_itself(): void
    {
        $granted = false;
        $this->fakeRestrictedPanel($granted);
        $panel = $this->panel();
        app(PanelNodeSyncService::class)->sync($panel);
        $this->assertNotEmpty($panel->fresh()->meta['node_sync']['limits']);

        $granted = true;
        Cache::flush();   // the ten-minute memory of the refused cores
        app(PanelNodeSyncService::class)->sync($panel->fresh());

        $panel->refresh();
        $this->assertSame([], $panel->meta['node_sync']['limits']);
        $this->assertStringNotContainsString('⚠️ ادمین پنل', PanelNodeSyncService::freshnessLine($panel));
        $this->assertSame('wireguard', Location::where('panel_id', $panel->id)->sole()->protocol, 'now the panel says it itself');
    }

    // ── delivery ────────────────────────────────────────────────────────

    public function test_a_sublink_only_shop_still_sends_the_wireguard_file(): void
    {
        // «فقط لینک اشتراک» — the official app cannot open the link it sends.
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$configFiles = [
            new ConfigFile('Germany.conf', self::CONF, 'WireGuard — Germany', 'wireguard'),
            new ConfigFile('client.ovpn', 'client', 'OpenVPN', 'openvpn'),
        ];

        try {
            $documents = $this->documentsSent($this->account('sublink'), fn (Nutgram $bot, Account $a) => ConfigDelivery::send($bot, 8200, $a));
        } finally {
            FakePanelAdapter::$configFiles = [];
        }

        $this->assertSame(['Germany.conf'], $documents, 'WireGuard rides in every mode; the rest still follow the mode');
    }

    public function test_a_sublink_only_delivery_of_a_non_wireguard_service_never_asks_the_panel(): void
    {
        // «فقط لینک اشتراک» used to cost a delivery NO panel request. It must not start waiting on
        // the panel — up to two timeouts on the «دریافت لینک» tap — for a service that has no profile.
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$configFilesCalls = 0;
        $account = $this->account('sublink');
        $account->update(['configs' => ['vless://x@de.example.com:443']]);

        $this->documentsSent($account->fresh(), fn (Nutgram $bot, Account $a) => ConfigDelivery::send($bot, 8200, $a));

        $this->assertSame(0, FakePanelAdapter::$configFilesCalls);
    }

    public function test_a_service_on_a_wireguard_location_is_known_as_one_without_its_link(): void
    {
        // The link list can be empty — a panel with no host for the other inbounds — while the
        // location says what the service is.
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$configFiles = [new ConfigFile('Germany.conf', self::CONF, 'WireGuard — Germany', 'wireguard')];
        $account = $this->account('sublink');
        $location = Location::create([
            'tenant_id' => $account->tenant_id, 'panel_id' => $account->panel_id, 'name' => 'WG',
            'external_ref' => '1', 'sale_enabled' => true, 'protocol' => 'wireguard',
        ]);
        $account->update(['configs' => [], 'location_id' => $location->id]);

        try {
            $documents = $this->documentsSent($account->fresh(), fn (Nutgram $bot, Account $a) => ConfigDelivery::send($bot, 8200, $a));
        } finally {
            FakePanelAdapter::$configFiles = [];
        }

        $this->assertSame(['Germany.conf'], $documents);
    }

    public function test_after_a_link_change_the_new_wireguard_file_is_sent(): void
    {
        // A rotation mints a new keypair, so the imported .conf is dead the moment it succeeds.
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$configFiles = [new ConfigFile('Germany.conf', self::CONF, 'WireGuard — Germany', 'wireguard')];

        try {
            $documents = $this->documentsSent($this->account('both'), fn (Nutgram $bot, Account $a) => ConfigDelivery::wireguardFiles($bot, 8200, $a));
        } finally {
            FakePanelAdapter::$configFiles = [];
        }

        $this->assertSame(['Germany.conf'], $documents);
    }

    public function test_a_full_address_pool_is_told_to_the_seller_as_capacity(): void
    {
        $raw = 'PasarGuard createAccount failed (HTTP 400): WireGuard subnet 10.66.66.0/24 has no free addresses';

        $this->assertStringContainsString('ظرفیت WireGuard', (string) ProvisionErrorText::explain($raw));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function account(string $mode): Account
    {
        $tenant = Tenant::create([
            'slug' => 'wgd'.Str::random(5), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:WGD', 'bot_username' => 'wgdbot',
            'branding' => ['name' => 'Shop', 'delivery_mode' => $mode],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 8200, 'first_name' => 'C']);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'P',
            'base_url' => 'http://pgd.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'ali_8200',
            'subscription_url' => 'https://pgd.test/sub/abc', 'configs' => ['wireguard://aaa@de.example.com:51820'],
            'data_limit_gb' => 10, 'expires_at' => now()->addDays(7), 'status' => 'active',
        ]);
    }

    /**
     * The file names of every document the delivery sent.
     *
     * @param  callable(Nutgram, Account):mixed  $deliver
     * @return list<string>
     */
    private function documentsSent(Account $account, callable $deliver): array
    {
        $bot = Nutgram::fake();
        $deliver($bot, $account);

        $names = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendDocument')) {
                continue;
            }
            if (preg_match('/filename="([^"]+)"/', TelegramRequests::raw($r['request']), $m)) {
                $names[] = $m[1];
            }
        }

        return $names;
    }
}
