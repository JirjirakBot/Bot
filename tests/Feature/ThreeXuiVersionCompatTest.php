<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use App\Services\PanelNodeSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * What has to keep working when a seller upgrades their 3x-ui under us.
 *
 * Panels are the sellers' own servers: they upgrade when they feel like it, they do not tell us,
 * and a single deployment can be running 3.0 and 3.7 side by side. So the adapter cannot have a
 * version to branch on — every request it makes has to be one that both ends of the supported
 * range accept, and every reply it reads has to be one either end can send.
 *
 * Two ways that breaks, both of them silent, and both covered here:
 *
 *  • a route that MOVED — the answer comes back as a 404 the adapter reads as «unknown», so a
 *    whole signal switches itself off without a single error anywhere (see getOnlineIpCount);
 *  • a field that was ADDED — 3x-ui's update REPLACES the client from the body, so a column the
 *    adapter has never heard of is zeroed on the customer's next renew.
 */
class ThreeXuiVersionCompatTest extends TestCase
{
    use RefreshDatabase;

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

    /** A 3.7 client record, as `clients/get` returns it: a ClientRecord, not a settings-blob client. */
    private function record37(): array
    {
        return [
            'id' => 42,                       // the DB row id …
            'uuid' => 'the-real-uuid',        // … the credential lives here on 3.x
            'email' => 'ali_123',
            'subId' => 'sub123',
            'flow' => 'xtls-rprx-vision',
            'password' => '',
            'security' => 'auto',
            'limitIp' => 2,
            'totalGB' => 10 * 1073741824,
            'expiryTime' => 1893456000000,
            'enable' => true,
            'tgId' => 0,
            'reset' => 0,
            'comment' => 'order #77 — ali',
            'group' => 'vip',
            'adTag' => '',
            'limitHwid' => 3,                 // ── new in 3.7 ──
            'resetDay' => 15,
            'resetMax' => 6,
            'trafficReset' => 'monthly',
            'trafficResetDay' => 15,
            'reverse' => null,
            // A string on the record and a LIST in the update body: echoing it back fails the call.
            'allowedIPs' => '',
            'privateKey' => '',
        ];
    }

    private function fakePanel(array $client): void
    {
        Http::fake(function ($request) use ($client) {
            $url = (string) $request->url();

            if (str_contains($url, '/panel/api/clients/get/')) {
                return Http::response(['success' => true, 'obj' => [
                    'client' => $client, 'inboundIds' => [1], 'usedTraffic' => 0,
                ]]);
            }
            if (str_contains($url, '/panel/api/clients/links/')) {
                return Http::response(['success' => true, 'obj' => []]);
            }
            if (str_contains($url, '/panel/api/setting/all')) {
                return Http::response(['success' => true, 'obj' => ['subEnable' => false]]);
            }

            return Http::response(['success' => true, 'obj' => null]);
        });
    }

    private function updateBody(): array
    {
        $sent = [];
        Http::assertSent(function ($request) use (&$sent) {
            if (str_contains((string) $request->url(), '/panel/api/clients/update/')) {
                $sent = $request->data();
            }

            return true;
        });

        return $sent;
    }

    // ── fields the panel owns ────────────────────────────────────────────

    public function test_update_echoes_back_the_settings_an_admin_set_in_the_panel(): void
    {
        $this->fakePanel($this->record37());

        (new ThreeXuiAdapter($this->panel()))->setEnabled('ali_123', false);

        $body = $this->updateBody();

        // The change itself, and the credentials that must survive it.
        $this->assertFalse($body['enable']);
        $this->assertSame('the-real-uuid', $body['id']);
        $this->assertSame('sub123', $body['subId']);

        // 3.7's per-client lifecycle columns: an admin's calendar renewal, auto-renew cap, reset
        // cycle and device cap, none of which this bot sets and all of which the update would
        // otherwise store as «off» because the body did not mention them.
        $this->assertSame(3, $body['limitHwid']);
        $this->assertSame(15, $body['resetDay']);
        $this->assertSame(6, $body['resetMax']);
        $this->assertSame('monthly', $body['trafficReset']);
        $this->assertSame(15, $body['trafficResetDay']);

        // Older ground the same hole covered: the note this adapter writes at creation, the
        // client's group and its security — all previously emptied on the first renew.
        $this->assertSame('order #77 — ali', $body['comment']);
        $this->assertSame('vip', $body['group']);
        $this->assertSame('auto', $body['security']);
    }

    public function test_update_never_echoes_a_field_whose_shape_the_endpoint_rejects(): void
    {
        $this->fakePanel($this->record37());

        (new ThreeXuiAdapter($this->panel()))->setEnabled('ali_123', false);

        // allowedIPs is a string here and a list there; 3x-ui carries the WireGuard credentials
        // forward itself when they are absent, so absent is both safe and correct.
        $this->assertArrayNotHasKey('allowedIPs', $this->updateBody());
        $this->assertArrayNotHasKey('privateKey', $this->updateBody());
    }

    public function test_update_sends_only_what_an_older_panel_actually_reported(): void
    {
        // A 3.0-era record: no limitHwid, no reset cycle, no calendar renewal.
        $old = $this->record37();
        foreach (['limitHwid', 'resetDay', 'resetMax', 'trafficReset', 'trafficResetDay', 'adTag'] as $key) {
            unset($old[$key]);
        }
        $this->fakePanel($old);

        (new ThreeXuiAdapter($this->panel()))->setEnabled('ali_123', false);

        $body = $this->updateBody();

        // Echoing back only what the panel returned is what makes one payload valid in both
        // directions — no invented fields for an old panel, no version check for a new one.
        foreach (['limitHwid', 'resetDay', 'resetMax', 'trafficReset', 'trafficResetDay', 'adTag'] as $key) {
            $this->assertArrayNotHasKey($key, $body);
        }
        $this->assertSame('order #77 — ali', $body['comment']);
    }

    // ── the route that moved ─────────────────────────────────────────────

    public function test_online_ip_count_reads_the_three_x_route(): void
    {
        Http::fake([
            '*/panel/api/clients/ips/*' => Http::response(['success' => true, 'obj' => [
                ['ip' => '1.2.3.4', 'time' => 't', 'node' => ''],
                ['ip' => '5.6.7.8', 'time' => 't', 'node' => 'de-1'],
                // The same device reaching two nodes is one device, not two.
                ['ip' => '1.2.3.4', 'time' => 't', 'node' => 'de-1'],
            ]]),
        ]);

        $this->assertSame(2, (new ThreeXuiAdapter($this->panel()))->getOnlineIpCount('ali_123'));
    }

    public function test_online_ip_count_falls_back_to_the_two_x_route(): void
    {
        Http::fake([
            '*/panel/api/clients/ips/*' => Http::response('404 page not found', 404),
            '*/panel/api/inbounds/clientIps/*' => Http::response(['success' => true, 'obj' => ['1.2.3.4', '5.6.7.8']]),
        ]);

        $this->assertSame(2, (new ThreeXuiAdapter($this->panel()))->getOnlineIpCount('ali_123'));
    }

    public function test_a_cap_an_admin_changed_in_the_panel_is_read_back(): void
    {
        // The bot is not the only writer. A seller who raises a customer's connection limit in the
        // panel's own UI used to leave `accounts.ip_limit` behind, and every reader of it then
        // spoke about a number nobody was enforcing.
        Http::fake(['*/panel/api/inbounds/list*' => Http::response(['success' => true, 'obj' => [[
            'id' => 1,
            'settings' => json_encode(['clients' => [
                ['email' => 'ali_123', 'subId' => 's1', 'limitIp' => 5],
            ]]),
            'clientStats' => [['email' => 'ali_123', 'up' => 1, 'down' => 1, 'total' => 0, 'enable' => true]],
        ]]])]);

        $result = (new ThreeXuiAdapter($this->panel()))->getAccounts(['ali_123'])['ali_123'];

        $this->assertSame(5, $result->ipLimit);
    }

    public function test_a_client_record_with_no_cap_field_says_unknown_rather_than_zero(): void
    {
        // «Zero» is «unlimited» on this panel, so inventing it would erase a cap the seller sold.
        Http::fake(['*/panel/api/inbounds/list*' => Http::response(['success' => true, 'obj' => [[
            'id' => 1,
            'settings' => json_encode(['clients' => [['email' => 'ali_123', 'subId' => 's1']]]),
            'clientStats' => [['email' => 'ali_123', 'up' => 1, 'down' => 1, 'total' => 0, 'enable' => true]],
        ]]])]);

        $this->assertNull((new ThreeXuiAdapter($this->panel()))->getAccounts(['ali_123'])['ali_123']->ipLimit);
    }

    public function test_the_single_account_path_reads_the_cap_back_too(): void
    {
        // Not a dead end: AbstractPanelAdapter calls getAccount() per id, and getAccounts() falls
        // back to it for a non-list payload and for any id the inbound list omitted. Reading the cap
        // on the bulk path only meant an admin's change refreshed or went stale depending on which
        // path the sync happened to take.
        Http::fake([
            '*/panel/api/clients/get/*' => Http::response(['success' => true, 'obj' => [
                'client' => ['email' => 'ali_123', 'subId' => 's1', 'limitIp' => 5, 'enable' => true],
                'usedTraffic' => 0,
            ]]),
            '*/panel/api/clients/links/*' => Http::response(['success' => true, 'obj' => []]),
        ]);

        $this->assertSame(5, (new ThreeXuiAdapter($this->panel()))->getAccount('ali_123')->ipLimit);
    }

    public function test_the_single_account_path_says_unknown_when_the_cap_field_is_absent(): void
    {
        Http::fake([
            '*/panel/api/clients/get/*' => Http::response(['success' => true, 'obj' => [
                'client' => ['email' => 'ali_123', 'subId' => 's1', 'enable' => true],
                'usedTraffic' => 0,
            ]]),
            '*/panel/api/clients/links/*' => Http::response(['success' => true, 'obj' => []]),
        ]);

        $this->assertNull((new ThreeXuiAdapter($this->panel()))->getAccount('ali_123')->ipLimit);
    }

    public function test_the_online_list_reads_the_three_x_route(): void
    {
        Http::fake([
            '*/panel/api/clients/onlines' => Http::response(['success' => true, 'obj' => ['ali_123', 'sara_9']]),
        ]);

        $this->assertSame(['ali_123', 'sara_9'], (new ThreeXuiAdapter($this->panel()))->listOnline());
    }

    public function test_the_online_list_falls_back_to_the_two_x_route(): void
    {
        // The same rewrite that moved the IP route moved this one, and only the IP route had the
        // fallback. A 404 read as «nobody is connected» switches off both features that depend on
        // it — sharing detection never samples a device reading, and the connection alert can never
        // fire — while both go on reporting themselves as on.
        Http::fake([
            '*/panel/api/clients/onlines' => Http::response('404 page not found', 404),
            '*/panel/api/inbounds/onlines' => Http::response(['success' => true, 'obj' => ['ali_123']]),
        ]);

        $this->assertSame(['ali_123'], (new ThreeXuiAdapter($this->panel()))->listOnline());
    }

    public function test_a_panel_that_serves_neither_online_route_reports_nobody_rather_than_throwing(): void
    {
        Http::fake(['*/panel/api/*' => Http::response('404 page not found', 404)]);

        $this->assertSame([], (new ThreeXuiAdapter($this->panel()))->listOnline());
    }

    public function test_a_no_ip_record_sentinel_is_a_real_zero(): void
    {
        Http::fake(['*/panel/api/clients/ips/*' => Http::response(['success' => true, 'obj' => 'No IP Record'])]);

        $this->assertSame(0, (new ThreeXuiAdapter($this->panel()))->getOnlineIpCount('ali_123'));
    }

        // ── the flow opt-out ─────────────────────────────────────────────────

    public function test_an_inbound_that_opted_out_of_vision_reports_no_flow(): void
    {
        Http::fake(['*/panel/api/inbounds/list' => Http::response(['success' => true, 'obj' => [
            ['id' => 1, 'remark' => 'reality', 'protocol' => 'vless', 'enable' => true,
                'streamSettings' => json_encode(['security' => 'reality', 'network' => 'tcp'])],
            ['id' => 2, 'remark' => 'no-vision', 'protocol' => 'vless', 'enable' => true, 'disableFlow' => true,
                'streamSettings' => json_encode(['security' => 'reality', 'network' => 'tcp'])],
        ]])]);

        $locations = (new ThreeXuiAdapter($this->panel()))->listLocations();

        $this->assertSame('xtls-rprx-vision', $locations[0]->flow);
        // 3.7's per-inbound «never auto-assign Vision here»: the panel strips the flow anyway, so
        // claiming one would only mislead the decision taken across the whole target set.
        $this->assertNull($locations[1]->flow);
    }
    // ── 3.10: Vision only where Xray runs it ────────────────────────────

    /**
     * Xray runs Vision on VLESS over raw TCP with TLS/REALITY, or on VLESS encryption over any
     * transport. A ws/grpc/xhttp + TLS inbound used to be handed «xtls-rprx-vision» too — a client
     * config that cannot connect on any panel that does not strip it (3.10 does; older ones did not).
     */
    public function test_vision_is_offered_only_where_xray_can_run_it(): void
    {
        Http::fake(['*/panel/api/inbounds/list' => Http::response(['success' => true, 'obj' => [
            ['id' => 1, 'remark' => 'tcp-reality', 'protocol' => 'vless', 'enable' => true,
                'streamSettings' => json_encode(['security' => 'reality', 'network' => 'tcp'])],
            ['id' => 2, 'remark' => 'raw-tls', 'protocol' => 'vless', 'enable' => true,
                'streamSettings' => json_encode(['security' => 'tls', 'network' => 'raw'])],
            ['id' => 3, 'remark' => 'ws-tls', 'protocol' => 'vless', 'enable' => true,
                'streamSettings' => json_encode(['security' => 'tls', 'network' => 'ws'])],
            ['id' => 4, 'remark' => 'xhttp-reality', 'protocol' => 'vless', 'enable' => true,
                'streamSettings' => json_encode(['security' => 'reality', 'network' => 'xhttp'])],
            ['id' => 5, 'remark' => 'xhttp-encrypted', 'protocol' => 'vless', 'enable' => true,
                'settings' => json_encode(['decryption' => 'mlkem768x25519plus.native.0rtt.abc']),
                'streamSettings' => json_encode(['security' => 'none', 'network' => 'xhttp'])],
        ]])]);

        $flows = array_map(fn ($l) => $l->flow, (new ThreeXuiAdapter($this->panel()))->listLocations());

        $this->assertSame(['xtls-rprx-vision', 'xtls-rprx-vision', null, null, 'xtls-rprx-vision'], $flows);
    }

    /** The stored location record agrees with the adapter: no Vision on ws/grpc, none where the inbound disables it. */
    public function test_the_synced_location_keeps_the_adapters_flow_decision(): void
    {
        $panel = $this->panel();
        Http::fake(['*/panel/api/inbounds/list' => Http::response(['success' => true, 'obj' => [
            ['id' => 1, 'remark' => 'tcp-reality', 'protocol' => 'vless', 'enable' => true,
                'streamSettings' => json_encode(['security' => 'reality', 'network' => 'tcp'])],
            ['id' => 2, 'remark' => 'ws-tls', 'protocol' => 'vless', 'enable' => true,
                'streamSettings' => json_encode(['security' => 'tls', 'network' => 'ws'])],
            ['id' => 3, 'remark' => 'grpc-reality', 'protocol' => 'vless', 'enable' => true,
                'streamSettings' => json_encode(['security' => 'reality', 'network' => 'grpc'])],
        ]])]);

        app(PanelNodeSyncService::class)->sync($panel);

        $flow = fn (string $ref) => Location::where('panel_id', $panel->id)->where('external_ref', $ref)->value('protocol_defaults')['flow'] ?? null;
        $this->assertSame('xtls-rprx-vision', $flow('1'));
        $this->assertNull($flow('2'), 'ws carries no Vision');
        $this->assertNull($flow('3'), 'nor does grpc');
    }

    /** A protocol this bot has not learned to build clients on arrives switched off for sale. */
    public function test_a_new_protocol_inbound_arrives_off_for_sale(): void
    {
        $panel = $this->panel();
        Http::fake(['*/panel/api/inbounds/list' => Http::response(['success' => true, 'obj' => [
            ['id' => 7, 'remark' => 'vless', 'protocol' => 'vless', 'enable' => true,
                'streamSettings' => json_encode(['security' => 'reality', 'network' => 'tcp'])],
            ['id' => 8, 'remark' => 'masque', 'protocol' => 'masque', 'enable' => true,
                'streamSettings' => json_encode(['security' => 'tls', 'network' => 'h3'])],
        ]])]);

        app(PanelNodeSyncService::class)->sync($panel);

        $this->assertTrue((bool) Location::where('panel_id', $panel->id)->where('external_ref', '7')->value('sale_enabled'));
        $this->assertFalse((bool) Location::where('panel_id', $panel->id)->where('external_ref', '8')->value('sale_enabled'));
    }
}
