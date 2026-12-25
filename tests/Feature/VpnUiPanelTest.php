<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\PanelAdapterFactory;
use App\Panels\VpnUi\VpnUiAdapter;
use App\Panels\VpnUi\VpnUiProtocols;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * vpn-ui — the ways it is NOT the x-ui it descends from.
 *
 * The module is still `github.com/mhsanaei/3x-ui/v2` and the routes still live under
 * `/panel/api/inbounds`, so the temptation is to read it as «3x-ui with more protocols» and
 * reuse the family's conventions. Each test below is one place where doing that silently
 * breaks a paid service:
 *
 *  • an ACCOUNTS layer: one account, one quota, one expiry, N memberships across inbounds of
 *    DIFFERENT protocols — so a single sale can be vless + wireguard + l2tp at once;
 *  • omitting `inboundIds` on an update is REQUIRED, because sending a partial set
 *    unprovisions every membership not named;
 *  • five identity fields over nineteen protocols, reported per membership by the panel
 *    itself — so the adapter must use the panel's `clientId`, not a derived guess;
 *  • an unauthenticated `/panel/api` request answers 404, so a 404 is «no answer» here and
 *    must never be recorded as «this customer's service has vanished».
 */
class VpnUiPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The session cookie is cached per panel; a leftover from another test would skip the
        // login this suite asserts on.
        Cache::flush();
    }

    private function panel(array $attributes = []): Panel
    {
        $tenant = Tenant::create([
            'slug' => 'x'.Str::random(6), 'name' => 'X', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'vpn-ui', 'name' => 'P',
            'base_url' => 'http://vpnui.test:2083', 'username' => 'admin', 'password' => 'admin',
            'status' => 'active', 'audience' => 'all',
        ], $attributes));
    }

    private function adapter(?Panel $panel = null): VpnUiAdapter
    {
        /** @var VpnUiAdapter */
        return app(PanelAdapterFactory::class)->make($panel ?? $this->panel());
    }

    /**
     * Parse a posted form body, preserving REPEATED keys as a list.
     *
     * `self::form($request)` cannot be used for these assertions: it runs `parse_str`, which
     * collapses `inboundIds=3&inboundIds=7` to the last value. That collapse is precisely the
     * bug this suite exists to catch, so the raw body is parsed here instead.
     *
     * @return array<string, string|list<string>>
     */
    private static function form(Request $request): array
    {
        $out = [];

        foreach (explode('&', (string) $request->body()) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $k = rawurldecode($k);
            $v = rawurldecode($v);

            if (! array_key_exists($k, $out)) {
                $out[$k] = $v;
            } elseif (is_array($out[$k])) {
                $out[$k][] = $v;
            } else {
                $out[$k] = [$out[$k], $v];
            }
        }

        return $out;
    }

    /** The login handshake plus the settings call every read makes. */
    private function baseFakes(array $extra = [], array $settings = ['subEnable' => false]): void
    {
        Http::fake(array_merge([
            // The update path reads the stored client entry before writing, because the panel
            // REPLACES it rather than merging.
            '*/panel/api/inbounds/get/*' => Http::response(['success' => true, 'obj' => [
                'id' => 7,
                'protocol' => 'vless',
                'settings' => json_encode(['clients' => [[
                    'id' => 'UUID-OLD', 'email' => 'cust-1', 'subId' => 'SUBID123',
                    'password' => 'PASSWORD-OLD', 'totalGB' => 10 * 1073741824,
                    'expiryTime' => 1893456000000, 'limitIp' => 2, 'enable' => true,
                    'devices' => [['index' => 0]],
                ]]]),
            ]]),
            '*/login' => Http::response(
                ['success' => true, 'msg' => 'ok'],
                200,
                ['Set-Cookie' => 'vpn-ui=SESSIONVALUE; Path=/; HttpOnly'],
            ),
            '*/panel/setting/all' => Http::response(['success' => true, 'obj' => $settings]),
        ], $extra));
    }

    /**
     * One account row in the shape /panel/api/clients/list actually returns it, with a
     * membership per protocol so the multi-protocol case is the DEFAULT the tests reason about.
     */
    private function row(array $overrides = [], ?array $memberships = null): array
    {
        return array_merge([
            'id' => 1,
            'email' => 'cust-1',
            'enable' => true,
            'subId' => 'SUBID123',
            'comment' => '115027650 | hakimham | buy',
            'totalGB' => 10 * 1073741824,
            'expiryTime' => 1893456000000,
            'limitIp' => 2,
            'up' => 400,
            'down' => 600,
            'memberships' => $memberships ?? [
                ['inboundId' => 7, 'protocol' => 'vless', 'remark' => 'de-1', 'port' => 443,
                    'enable' => true, 'slot' => null, 'clientId' => 'UUID-OLD'],
                ['inboundId' => 9, 'protocol' => 'l2tp', 'remark' => 'l2tp-main', 'port' => 1701,
                    'enable' => true, 'slot' => 0, 'clientId' => 'PASSWORD-OLD'],
            ],
        ], $overrides);
    }

    private function clientsList(array $rows): array
    {
        return ['success' => true, 'obj' => ['rows' => $rows, 'total' => count($rows), 'page' => 1, 'size' => 500]];
    }

    private function inbound(int $id, string $protocol, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'remark' => $protocol.'-'.$id,
            'protocol' => $protocol,
            'enable' => true,
            'port' => 1000 + $id,
            'settings' => json_encode(['clients' => []]),
            'streamSettings' => json_encode([]),
            'clientStats' => [],
        ], $overrides);
    }

    // ── authentication ───────────────────────────────────────────────────

    public function test_it_logs_in_for_a_session_cookie_and_replays_it(): void
    {
        $this->baseFakes(['*/panel/api/inbounds/list' => Http::response(['success' => true, 'obj' => []])]);

        $this->adapter()->listLocations();

        // The cookie the panel set, replayed on the API call — and the AJAX header, without
        // which a logged-out /panel/* call returns a 200 of HTML instead of an error.
        Http::assertSent(fn ($r) => str_contains($r->url(), '/panel/api/inbounds/list')
            && $r->hasHeader('Cookie', 'vpn-ui=SESSIONVALUE')
            && $r->hasHeader('X-Requested-With', 'XMLHttpRequest'));
    }

    public function test_two_factor_authentication_is_reported_as_itself(): void
    {
        // The panel answers a missing 2FA code with success:false and obj.twoFactorRequired.
        // Reporting that as «wrong password» sends a seller to re-type credentials that are
        // correct, forever.
        Http::fake(['*/login' => Http::response(
            ['success' => false, 'msg' => 'somethingWentWrong', 'obj' => ['twoFactorRequired' => true]],
        )]);

        $this->expectExceptionMessageMatches('/two-factor/i');

        $this->adapter()->getAccount('cust-1');
    }

    public function test_an_expired_session_is_retried_once_after_re_authenticating(): void
    {
        // /panel/api answers an unauthenticated request with a bare 404 to hide its endpoints,
        // so a 404 has to be treated as a possible expired session. `sessionMaxAge` is a panel
        // setting a restart can invalidate long before our own cache TTL is up; without the
        // retry the first call after that fails and, because the dead cookie stays cached, so
        // does every call until the TTL expires.
        $calls = 0;
        Http::fake([
            '*/login' => Http::response(['success' => true], 200, ['Set-Cookie' => 'vpn-ui=NEW; Path=/']),
            '*/panel/api/inbounds/list' => function () use (&$calls) {
                $calls++;

                return $calls === 1
                    ? Http::response('', 404)
                    : Http::response(['success' => true, 'obj' => []]);
            },
        ]);

        $this->assertSame([], $this->adapter()->listLocations());
        $this->assertSame(2, $calls, 'the 404 should have been retried exactly once');
    }

    // ── locations: every protocol is sellable ────────────────────────────

    public function test_every_protocol_becomes_a_sellable_location(): void
    {
        // The point of the panel: an l2tp or wireguard inbound is offered to a seller exactly
        // like a vless one, and nothing above the adapter needs to know the difference.
        $inbounds = [];
        foreach (['vless', 'l2tp', 'wg-c', 'openvpn', 'mtproto', 'ssh', 'gre', 'awg'] as $i => $p) {
            $inbounds[] = $this->inbound($i + 1, $p);
        }

        $this->baseFakes(['*/panel/api/inbounds/list' => Http::response(['success' => true, 'obj' => $inbounds])]);

        $locations = $this->adapter()->listLocations();

        $this->assertCount(8, $locations);
        $this->assertSame(
            ['vless', 'l2tp', 'wg-c', 'openvpn', 'mtproto', 'ssh', 'gre', 'awg'],
            array_map(fn ($l) => $l->protocol, $locations),
        );
    }

    public function test_it_never_picks_a_vless_flow_itself(): void
    {
        // The x-ui adapters compute the Vision flow client-side and must get it exactly right.
        // vpn-ui resolves it server-side from the inbound's own default, and treats a posted
        // flow that DIFFERS from that default as a per-membership override which then outlives
        // the seller's setting. So the correct flow here is no flow at all.
        $this->baseFakes(['*/panel/api/inbounds/list' => Http::response(['success' => true, 'obj' => [
            $this->inbound(1, 'vless', ['streamSettings' => json_encode(['security' => 'reality', 'network' => 'tcp'])]),
        ]])]);

        $this->assertNull($this->adapter()->listLocations()[0]->flow);
    }

    // ── provisioning: one account, many protocols ────────────────────────

    public function test_a_fan_out_creates_one_account_with_a_membership_per_inbound(): void
    {
        $this->baseFakes([
            '*/panel/api/inbounds/list' => Http::response(['success' => true, 'obj' => [
                $this->inbound(7, 'vless'),
                $this->inbound(9, 'l2tp'),
                $this->inbound(11, 'wg-c'),
            ]]),
            '*/panel/api/inbounds/addClient' => Http::response(['success' => true, 'msg' => 'ok']),
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
        ]);

        $this->adapter()->createAccount(new AccountSpec(
            label: 'cust-1',
            protocols: [],
            dataLimitGb: 10,
            expiresAt: CarbonImmutable::parse('2030-01-01'),
            locationRef: '7',
            meta: ['all_inbounds' => true, 'inbound_refs' => ['7', '9', '11']],
        ));

        Http::assertSent(function ($r) {
            if (! str_contains($r->url(), '/addClient')) {
                return false;
            }
            // One request, three memberships — repeated form keys, which is the shape the
            // panel's own frontend posts (Qs arrayFormat: 'repeat').
            $ids = self::form($r)['inboundIds'] ?? [];

            return self::form($r)['id'] === '7' && $ids === ['7', '9', '11'];
        });
    }

    public function test_the_created_entry_carries_every_credential_not_just_the_targets(): void
    {
        // The write is addressed at ONE inbound and the panel projects the account onto all of
        // its memberships, picking whichever field each protocol keys on. Fields the addressed
        // protocol does not own are «carried» and lifted onto the account. Posting only what
        // the target needs leaves the other memberships without a credential — an account
        // listed on an inbound that can authenticate nobody.
        $this->baseFakes([
            '*/panel/api/inbounds/list' => Http::response(['success' => true, 'obj' => [
                $this->inbound(7, 'vless'), $this->inbound(9, 'l2tp'),
            ]]),
            '*/panel/api/inbounds/addClient' => Http::response(['success' => true]),
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
        ]);

        $this->adapter()->createAccount(new AccountSpec(
            label: 'cust-1', protocols: [], dataLimitGb: 10,
            expiresAt: CarbonImmutable::parse('2030-01-01'), locationRef: '7',
            meta: ['all_inbounds' => true, 'inbound_refs' => ['7', '9']],
        ));

        Http::assertSent(function ($r) {
            if (! str_contains($r->url(), '/addClient')) {
                return false;
            }
            $entry = json_decode(self::form($r)['settings'], true)['clients'][0];

            return $entry['email'] === 'cust-1'
                && $entry['enable'] === true
                && $entry['id'] === $entry['uuid']            // vless target → id holds the uuid
                && ! empty($entry['password'])                // for the l2tp membership
                && ! empty($entry['vpnUsername'])             // its PPP login name
                && ! empty($entry['auth'])                    // for a hysteria membership
                && ! array_key_exists('flow', $entry)         // resolved server-side
                && ! array_key_exists('secret', $entry)       // mtproto: minted by the panel
                && ! array_key_exists('naiveUsername', $entry); // empty falls back to the email
        });
    }

    /**
     * `id` is overloaded, and posting the wrong thing in it is a rejected write or a later
     * request to /updateClient/undefined.
     *
     * A data provider rather than a loop so each protocol gets a FRESH http fake: recorded
     * requests accumulate across a re-registered fake, and the previous protocol's entry is
     * legitimately shaped differently — which is how the loop version of this passed for six
     * protocols and reported the seventh's id as the sixth's.
     */
    #[DataProvider('idShapes')]
    public function test_the_id_field_is_shaped_for_the_addressed_protocol(string $protocol, string $holds): void
    {
        $this->baseFakes([
            '*/panel/api/inbounds/list' => Http::response(['success' => true, 'obj' => [$this->inbound(7, $protocol)]]),
            '*/panel/api/inbounds/addClient' => Http::response(['success' => true]),
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
        ]);

        $this->adapter()->createAccount(new AccountSpec(
            label: 'cust-1', protocols: [], dataLimitGb: 1,
            expiresAt: CarbonImmutable::parse('2030-01-01'), locationRef: '7',
        ));

        $entry = null;
        foreach (Http::recorded() as [$request]) {
            if (str_contains($request->url(), '/addClient')) {
                $entry = json_decode(self::form($request)['settings'], true)['clients'][0];
            }
        }

        $this->assertNotNull($entry, "[{$protocol}] posted no client");
        $this->assertSame(match ($holds) {
            'email' => 'cust-1',
            'login' => $entry['vpnUsername'],
            'uuid' => $entry['uuid'],
        }, $entry['id'] ?? null, "[{$protocol}] id should hold the {$holds}");
    }

    /** @return array<string, array{0:string, 1:string}> */
    public static function idShapes(): array
    {
        return [
            // id must EQUAL the email; the panel mints the real keys server-side.
            'wg-c' => ['wg-c', 'email'],
            'awg' => ['awg', 'email'],
            'gre' => ['gre', 'email'],
            'mtproto' => ['mtproto', 'email'],
            // id is a real login name, written into whitespace-delimited credential files and,
            // on openvpn, into a client-config-dir FILENAME.
            'l2tp' => ['l2tp', 'login'],
            'openvpn' => ['openvpn', 'login'],
            'ssh' => ['ssh', 'login'],
            // id is the uuid credential itself.
            'vless' => ['vless', 'uuid'],
            'vmess' => ['vmess', 'uuid'],
            'tuic' => ['tuic', 'uuid'],
        ];
    }

    public function test_a_second_inbound_of_a_shared_daemon_protocol_is_dropped_not_refused(): void
    {
        // ValidateMembershipSet rejects a set naming two l2tp inbounds and rejects the WHOLE
        // request, so «all locations» on a panel with two of them would create NOTHING. The
        // first is kept, which is also what RADIUS would have resolved to: those protocols
        // report a bare NAS-Identifier, so the account was only ever going to be served by the
        // lowest inbound id.
        $this->baseFakes([
            '*/panel/api/inbounds/list' => Http::response(['success' => true, 'obj' => [
                $this->inbound(7, 'vless'),
                $this->inbound(9, 'l2tp'),
                $this->inbound(10, 'l2tp'),
                $this->inbound(11, 'openvpn'),
                $this->inbound(12, 'openvpn'),
            ]]),
            '*/panel/api/inbounds/addClient' => Http::response(['success' => true]),
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
        ]);

        $this->adapter()->createAccount(new AccountSpec(
            label: 'cust-1', protocols: [], dataLimitGb: 10,
            expiresAt: CarbonImmutable::parse('2030-01-01'), locationRef: '7',
            meta: ['all_inbounds' => true, 'inbound_refs' => ['7', '9', '10', '11', '12']],
        ));

        Http::assertSent(function ($r) {
            if (! str_contains($r->url(), '/addClient')) {
                return false;
            }

            // One l2tp (9, not 10) — and BOTH openvpn inbounds, which send
            // `<proto>-<inboundId>` and resolve exactly, so they are not restricted.
            return (self::form($r)['inboundIds'] ?? []) === ['7', '9', '11', '12'];
        });
    }

    public function test_a_shadowsocks_2022_membership_forces_an_exact_width_key(): void
    {
        // A 2022-blake3 cipher takes a base64 key of an exact byte width and xray refuses to
        // START on anything else — a wrong-width key does not weaken one account, it takes the
        // whole inbound down. One account spanning a 2022 shadowsocks inbound and a trojan
        // inbound needs one password that satisfies both, and the strict shape does.
        $this->baseFakes([
            '*/panel/api/inbounds/list' => Http::response(['success' => true, 'obj' => [
                $this->inbound(7, 'shadowsocks', [
                    'settings' => json_encode(['method' => '2022-blake3-aes-128-gcm', 'clients' => []]),
                ]),
                $this->inbound(9, 'trojan'),
            ]]),
            '*/panel/api/inbounds/addClient' => Http::response(['success' => true]),
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
        ]);

        $this->adapter()->createAccount(new AccountSpec(
            label: 'cust-1', protocols: [], dataLimitGb: 10,
            expiresAt: CarbonImmutable::parse('2030-01-01'), locationRef: '7',
            meta: ['all_inbounds' => true, 'inbound_refs' => ['7', '9']],
        ));

        Http::assertSent(function ($r) {
            if (! str_contains($r->url(), '/addClient')) {
                return false;
            }
            $entry = json_decode(self::form($r)['settings'], true)['clients'][0];
            $raw = base64_decode($entry['password'], true);

            return $raw !== false && strlen($raw) === 16;
        });
    }

    public function test_a_held_account_is_a_negative_expiry_and_reads_back_as_not_started(): void
    {
        // «شروع پس از اولین استفاده». There is no status field: the duration is stored as a
        // negative millisecond value and the panel converts it on first connection. Read the
        // sign wrong and a held account looks like it expired in 1970.
        $this->baseFakes([
            '*/panel/api/inbounds/list' => Http::response(['success' => true, 'obj' => [$this->inbound(7, 'vless')]]),
            '*/panel/api/inbounds/addClient' => Http::response(['success' => true]),
            '*/panel/api/clients/list*' => Http::response($this->clientsList([
                $this->row(['expiryTime' => -30 * 86400 * 1000]),
            ])),
        ]);

        $result = $this->adapter()->createAccount(new AccountSpec(
            label: 'cust-1', protocols: [], dataLimitGb: 10, expiresAt: null,
            locationRef: '7', holdDays: 30,
        ));

        Http::assertSent(function ($r) {
            if (! str_contains($r->url(), '/addClient')) {
                return false;
            }

            return json_decode(self::form($r)['settings'], true)['clients'][0]['expiryTime'] === -30 * 86400 * 1000;
        });

        $this->assertTrue($result->notStarted);
        $this->assertSame(30, $result->holdDays);
        $this->assertNull($result->expiresAt, 'a held account has no expiry date until it starts');
    }

    // ── reads ────────────────────────────────────────────────────────────

    public function test_a_read_reports_every_inbound_the_account_is_served_on(): void
    {
        // On a panel where one account legitimately spans vless + l2tp, this is not a nicety:
        // without it the shop cannot answer «سرویس روی چه لوکیشن‌هایی ساخته شد؟» about its own
        // sale, and `accounts.location_id` records only whichever node the loop settled on.
        $this->baseFakes(['*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()]))]);

        $result = $this->adapter()->getAccount('cust-1');

        $this->assertSame(['7', '9'], $result->locationRefs);
        $this->assertSame(1000, $result->usedTrafficBytes);   // up + down
        $this->assertSame(10.0, $result->dataLimitGb);        // totalGB is BYTES despite the name
        $this->assertSame('active', $result->status);
    }

    public function test_a_search_hit_that_is_not_an_exact_email_is_not_the_account(): void
    {
        // `search` is a case-insensitive SUBSTRING match over email, comment, subId and the
        // remark of any inbound the account is on. It narrows the page; it does not identify
        // the row. Returning the first hit would hand «cust-1» the service of «cust-10».
        $this->baseFakes(['*/panel/api/clients/list*' => Http::response($this->clientsList([
            $this->row(['email' => 'cust-10', 'up' => 999]),
            $this->row(['email' => 'cust-1', 'up' => 400]),
        ]))]);

        $this->assertSame(1000, $this->adapter()->getAccount('cust-1')->usedTrafficBytes);
    }

    public function test_an_account_the_panel_does_not_have_is_a_definitive_not_found(): void
    {
        // The panel never answers a missing account with a 404 — it answers HTTP 200 with the
        // row simply absent. That absence is the one thing that may be recorded as a vanished
        // service, so it is translated into the status isNotFound() recognises.
        $this->baseFakes(['*/panel/api/clients/list*' => Http::response($this->clientsList([]))]);

        try {
            $this->adapter()->getAccount('ghost');
            $this->fail('a missing account should throw');
        } catch (PanelRequestFailed $e) {
            $this->assertTrue($e->isNotFound());
        }
    }

    public function test_a_404_is_not_a_vanished_service(): void
    {
        // The inverse, and the expensive half. `checkAPIAuth` aborts EVERY unauthenticated
        // /panel/api request with a bare 404 to hide which endpoints exist, so a 404 means an
        // expired session or a wrong base path at least as often as a missing route. Recording
        // it as «not found» would tell a shop that every customer on the panel had vanished.
        Http::fake([
            '*/login' => Http::response(['success' => true], 200, ['Set-Cookie' => 'vpn-ui=S; Path=/']),
            '*' => Http::response('', 404),
        ]);

        $adapter = $this->adapter();

        try {
            $adapter->getAccount('cust-1');
            $this->fail('a 404 should throw');
        } catch (PanelRequestFailed $e) {
            $this->assertFalse($e->isNotFound(), 'a 404 from this panel is «no answer», not «absent»');
        }

        // …and the sweep must say so: the id is unreadable, not missing.
        $this->assertSame([], $adapter->getAccounts(['cust-1']));
        $this->assertSame(['cust-1'], $adapter->unreadable());
    }

    public function test_a_bulk_read_pages_the_account_endpoint_and_keys_by_email(): void
    {
        $this->baseFakes(['*/panel/api/clients/list*' => Http::response($this->clientsList([
            $this->row(['email' => 'cust-1', 'up' => 100, 'down' => 0]),
            $this->row(['email' => 'cust-2', 'up' => 200, 'down' => 0]),
            $this->row(['email' => 'someone-else', 'up' => 300, 'down' => 0]),
        ]))]);

        $results = $this->adapter()->getAccounts(['cust-1', 'cust-2']);

        $this->assertSame(['cust-1', 'cust-2'], array_keys($results));
        $this->assertSame(100, $results['cust-1']->usedTrafficBytes);
        // Configs are left empty on a bulk pass: they come from a separate subscription fetch
        // and SyncPanelAccountsJob keeps the stored ones when a result carries none.
        $this->assertSame([], $results['cust-1']->configs);
    }

    // ── the membership trap ──────────────────────────────────────────────

    public function test_an_update_never_names_an_inbound_set(): void
    {
        // THE sharpest edge on this panel. `postedMembershipIds` reads an ABSENT `inboundIds`
        // as «not explicit», and applyClientMemberships only computes a removable set when the
        // request WAS explicit. So omitting the key leaves every membership alone, while
        // sending a partial set — say, just the inbound the write is addressed at —
        // unprovisions the account from all the others.
        //
        // The failure is invisible when it happens and total for the customer: a renewal on a
        // vless + l2tp service would silently reduce it to vless, the account would keep
        // working so nothing alerts, and only the l2tp side would quietly stop.
        $this->baseFakes([
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
            '*/panel/api/inbounds/updateClient/*' => Http::response(['success' => true]),
        ]);

        $adapter = $this->adapter();
        $adapter->extend('cust-1', CarbonImmutable::parse('2031-01-01'));
        $adapter->addTraffic('cust-1', 5);
        $adapter->setEnabled('cust-1', false);
        $adapter->setIpLimit('cust-1', 4);
        $adapter->setDataLimit('cust-1', 50);
        $adapter->revokeSubscription('cust-1');

        $writes = 0;
        foreach (Http::recorded() as [$request]) {
            if (! str_contains($request->url(), '/updateClient/')) {
                continue;
            }
            $writes++;
            $this->assertArrayNotHasKey(
                'inboundIds',
                self::form($request),
                'sending inboundIds on an update unprovisions every membership it does not name',
            );
        }

        $this->assertSame(6, $writes, 'every mutation should have gone through updateClient');
    }

    public function test_an_update_is_addressed_by_the_panels_own_client_id(): void
    {
        // With five identity fields over nineteen protocols, deriving the client id means
        // re-implementing the panel's `clientIdentityKey` switch and staying in step with it
        // forever. The panel already computed it, per membership. Getting it wrong is «empty
        // client ID» on every edit and a delete that silently removes nobody — which is the
        // exact bug the panel's own history records from having five copies of that switch.
        $this->baseFakes([
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row(memberships: [
                ['inboundId' => 9, 'protocol' => 'l2tp', 'remark' => 'l2tp-main', 'port' => 1701,
                    'enable' => true, 'slot' => 0, 'clientId' => 'THE-PPP-PASSWORD'],
            ])])),
            '*/panel/api/inbounds/updateClient/*' => Http::response(['success' => true]),
        ]);

        $this->adapter()->setEnabled('cust-1', false);

        Http::assertSent(fn ($r) => str_contains($r->url(), '/updateClient/THE-PPP-PASSWORD')
            && self::form($r)['id'] === '9'
            && json_decode(self::form($r)['settings'], true)['clients'][0]['enable'] === false);
    }

    public function test_a_device_cap_is_written_to_both_fields_that_enforce_one(): void
    {
        // Writing only `limitIp` — which is all an x-ui has — sells an unenforced number on
        // eleven of the nineteen protocols. `limitIp` is counted out of the Xray access log, so
        // it reaches the Xray-native protocols and nothing else; the address-pool protocols
        // clamp on `userLimitOverride` instead (radius.go, openvpn.go, ssh.go, mtproto.go).
        // A «تک‌کاربره» l2tp or WireGuard plan would simply not be single-device.
        $this->baseFakes([
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
            '*/panel/api/inbounds/updateClient/*' => Http::response(['success' => true]),
        ]);

        $this->adapter()->setIpLimit('cust-1', 3);

        Http::assertSent(function ($r) {
            if (! str_contains($r->url(), '/updateClient/')) {
                return false;
            }
            $entry = json_decode(self::form($r)['settings'], true)['clients'][0];

            return $entry['limitIp'] === 3 && $entry['userLimitOverride'] === 3;
        });
    }

    public function test_a_device_cap_is_clamped_to_what_the_panel_accepts(): void
    {
        // userLimitOverride is 0 (no limit) or 1-64; the panel rejects anything above
        // maxUserLimit, and a rejected write is a failed paid top-up.
        $this->baseFakes([
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
            '*/panel/api/inbounds/updateClient/*' => Http::response(['success' => true]),
        ]);

        $this->adapter()->setIpLimit('cust-1', 500);

        Http::assertSent(function ($r) {
            if (! str_contains($r->url(), '/updateClient/')) {
                return false;
            }
            $entry = json_decode(self::form($r)['settings'], true)['clients'][0];

            return $entry['userLimitOverride'] === 64 && $entry['limitIp'] === 500;
        });
    }

    public function test_a_create_without_a_cap_inherits_the_inbounds_own_device_limit(): void
    {
        // null means «inherit the inbound», and an inbound's `userLimit` is the SELLER's
        // setting. Writing an explicit 0 over it would quietly turn a one-device inbound into
        // an unlimited one for every account the bot creates on it.
        $this->baseFakes([
            '*/panel/api/inbounds/list' => Http::response(['success' => true, 'obj' => [$this->inbound(7, 'l2tp')]]),
            '*/panel/api/inbounds/addClient' => Http::response(['success' => true]),
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
        ]);

        $this->adapter()->createAccount(new AccountSpec(
            label: 'cust-1', protocols: [], dataLimitGb: 1,
            expiresAt: CarbonImmutable::parse('2030-01-01'), locationRef: '7', ipLimit: null,
        ));

        Http::assertSent(function ($r) {
            if (! str_contains($r->url(), '/addClient')) {
                return false;
            }
            $entry = json_decode(self::form($r)['settings'], true)['clients'][0];

            return $entry['limitIp'] === 0 && ! array_key_exists('userLimitOverride', $entry);
        });
    }

    public function test_an_unlimited_account_stays_unlimited_on_a_top_up(): void
    {
        $this->baseFakes([
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row(['totalGB' => 0])])),
            '*/panel/api/inbounds/updateClient/*' => Http::response(['success' => true]),
        ]);

        $this->adapter()->addTraffic('cust-1', 10);

        // No write at all: converting an unlimited service into a 10 GB one is the opposite of
        // what the customer bought.
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/updateClient/'));
    }

    public function test_revoking_rotates_every_credential_field_not_just_one(): void
    {
        // An account here can hold a uuid, a password and an auth secret at once, one per
        // credential FIELD, each serving whichever memberships key on it. Rotating only the
        // one the addressed inbound uses leaves the customer's other protocols connectable
        // with the leaked credential.
        $this->baseFakes([
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
            '*/panel/api/inbounds/updateClient/*' => Http::response(['success' => true]),
        ]);

        $this->adapter()->revokeSubscription('cust-1');

        Http::assertSent(function ($r) {
            if (! str_contains($r->url(), '/updateClient/')) {
                return false;
            }
            $entry = json_decode(self::form($r)['settings'], true)['clients'][0];

            return ! empty($entry['subId']) && $entry['subId'] !== 'SUBID123'
                && ! empty($entry['uuid']) && $entry['uuid'] !== 'UUID-OLD'
                && ! empty($entry['auth'])
                && ! empty($entry['password'])
                // The email is this account's external id everywhere in our database, and on
                // shadowsocks it is the panel's identity for the account.
                && $entry['email'] === 'cust-1';
        });
    }

    public function test_a_delete_clears_every_membership_not_just_the_first(): void
    {
        // delClientByEmail sidesteps the identity question but is scoped to ONE inbound
        // (DelInboundClientByEmail(inboundId, email)). Measured against the live panel: an
        // account on 1, 2 and 3, deleted from 1, comes back from clients/list still serving 2
        // and 3 — credentials working, customer still connecting on two protocols out of three,
        // and the bot's own row already dropped, so nothing would ever try again. Clearing the
        // LAST membership is what removes the account row.
        $this->baseFakes([
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
            '*/delClientByEmail/*' => Http::response(['success' => true]),
        ]);

        $this->adapter()->deleteAccount('cust-1');

        Http::assertSent(fn ($r) => str_contains($r->url(), '/panel/api/inbounds/7/delClientByEmail/cust-1'));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/panel/api/inbounds/9/delClientByEmail/cust-1'));
    }

    public function test_a_delete_that_only_partly_succeeds_is_not_reported_as_done(): void
    {
        // A membership left behind is a live service. Reporting success would strand it
        // permanently: every caller of deleteAccount drops the local row regardless.
        $this->baseFakes([
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
            '*/panel/api/inbounds/7/delClientByEmail/*' => Http::response(['success' => true]),
            '*/panel/api/inbounds/9/delClientByEmail/*' => Http::response(['success' => false, 'msg' => 'permission denied']),
        ]);

        $this->expectExceptionMessageMatches('/still served where the removal failed/');

        $this->adapter()->deleteAccount('cust-1');
    }

    public function test_a_delete_tolerates_a_membership_that_is_already_gone(): void
    {
        // The retry shape, which is the normal one: these callers are best-effort and run more
        // than once, so «not found» on one inbound means that membership is already cleared.
        $this->baseFakes([
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
            '*/panel/api/inbounds/7/delClientByEmail/*' => Http::response(['success' => false, 'msg' => 'client with email cust-1 not found']),
            '*/panel/api/inbounds/9/delClientByEmail/*' => Http::response(['success' => true]),
        ]);

        $this->adapter()->deleteAccount('cust-1');

        $this->assertTrue(true, 'an already-removed membership is not a failure');
    }

    public function test_an_account_no_inbound_serves_says_so_rather_than_posting_a_denial(): void
    {
        // A real state here: unticking the last inbound is an EDIT, not a delete, and the
        // account keeps its credentials and its usage row. But the only routes that can write
        // one are saveAccount/delAccount, which are super-admin only — so a bot credential
        // that is a plain admin or a reseller gets an ownership denial with no explanation.
        $this->baseFakes([
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row(memberships: [])])),
        ]);

        $this->expectExceptionMessageMatches('/not served on any inbound/');

        $this->adapter()->setEnabled('cust-1', false);
    }

    // ── delivery: all nineteen protocols reach the customer ──────────────

    public function test_configs_come_from_the_panels_own_subscription_output(): void
    {
        // This is what makes «ارسال کانفیگ» work for the credential VPNs rather than only for
        // the Xray-native eight. The panel's sub service renders a URI per protocol: real
        // links for the native ones, an importable wireguard:// for wg-c/awg, tg://proxy for
        // mtproto, and for openvpn/l2tp/pptp/openconnect/sstp/ikev2 a CONNECTION CARD —
        // `trojan://<secret>@host:port#<name> <PROTO> user=… pass=…` — which is URI-shaped so
        // a client accepts the account and shows its quota, with the credentials in the
        // fragment where a human can read them.
        $sub = implode("\n", [
            'vless://uuid@de1.example.com:443?security=reality#de-1',
            'wireguard://key@wg.example.com:51820#wg-1',
            'tg://proxy?server=1.2.3.4&port=443&secret=dd0123',
            'trojan://pw@l2.example.com:1701#l2tp-main%20L2TP%20user=cust-1%20pass=pw',
        ]);

        $this->baseFakes(
            [
                '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
                'http://vpnui.test:2096/sub/SUBID123' => Http::response($sub),
            ],
            ['subEnable' => true, 'subPort' => 2096, 'subPath' => '/sub/', 'subDomain' => '', 'subURI' => ''],
        );

        $result = $this->adapter()->getAccount('cust-1');

        $this->assertSame('http://vpnui.test:2096/sub/SUBID123', $result->subscriptionUrl);
        $this->assertCount(4, $result->configs);
        // The credential VPNs arrive URI-shaped, which is what ConfigDelivery's picker names
        // its buttons from — so they are delivered labelled rather than as anonymous QR codes.
        $this->assertStringContainsString('user=cust-1', $result->configs[3]);
    }

    public function test_a_base64_subscription_body_is_decoded(): void
    {
        // subEncrypt is on by default, which base64-encodes the whole document.
        $this->baseFakes(
            [
                '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
                'http://vpnui.test:2096/sub/SUBID123' => Http::response(
                    base64_encode("vless://uuid@h:443#de-1\ntg://proxy?server=1.2.3.4&port=443&secret=dd"),
                ),
            ],
            ['subEnable' => true, 'subPort' => 2096, 'subPath' => '/sub/'],
        );

        $this->assertCount(2, $this->adapter()->getAccount('cust-1')->configs);
    }

    public function test_a_gre_only_account_still_delivers_the_subscription_link(): void
    {
        // GRE is the one protocol the sub emits NO line for, deliberately: its peer is a
        // router, there is no app to paste a URI into, and the inbound has no real port for
        // one to name. The account is delivered by the panel's own per-peer config download,
        // and the subscription link still carries it and its usage — so the customer must not
        // be left with nothing.
        $this->baseFakes(
            [
                '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row(memberships: [
                    ['inboundId' => 13, 'protocol' => 'gre', 'remark' => 'site-a', 'port' => 47,
                        'enable' => true, 'slot' => 0, 'clientId' => 'cust-1'],
                ])])),
                'http://vpnui.test:2096/sub/SUBID123' => Http::response(''),
            ],
            ['subEnable' => true, 'subPort' => 2096, 'subPath' => '/sub/'],
        );

        $result = $this->adapter()->getAccount('cust-1');

        $this->assertSame([], $result->configs);
        $this->assertSame('http://vpnui.test:2096/sub/SUBID123', $result->subscriptionUrl);
        $this->assertSame(['13'], $result->locationRefs);
    }

    // ── downloadable profiles ────────────────────────────────────────────

    public function test_the_misleading_trojan_connection_cards_are_not_delivered_as_configs(): void
    {
        // For the protocols with no importable URI the panel's subscription emits a
        // `trojan://…#<remark>-OpenVPN user=… pass=…` line. The scheme is deliberate on the
        // panel's side — it makes a subscription IMPORTER accept the account and show its quota.
        //
        // Delivered to a customer as their OpenVPN config it is actively harmful: pasted into a
        // client it becomes a trojan outbound aimed at a port where no trojan server listens, so
        // the failure reads as a broken service. A REAL trojan config on the same account must
        // survive, which is why the match is on the card's fragment and not on the scheme.
        $sub = implode("\n", [
            'vless://uuid@h:443#de-1',
            'trojan://realpw@h:8443#trojan-dev-cust-1',
            'trojan://pw@h:1194#openvpn-dev-cust-1-OpenVPN%20user=cust-1%20pass=pw',
            'trojan://pw@h:1701#l2tp-main-L2TP/IPsec%20user=cust-1%20pass=pw',
            'trojan://s@h:8443#mt-MTProto%20secret=abc',
            'wireguard://k@h:51820#wg-1',
        ]);

        $this->baseFakes(
            [
                '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
                'http://vpnui.test:2096/sub/SUBID123' => Http::response($sub),
            ],
            ['subEnable' => true, 'subPort' => 2096, 'subPath' => '/sub/'],
        );

        $configs = $this->adapter()->getAccount('cust-1')->configs;

        $this->assertCount(3, $configs, 'the three connection cards should be gone');
        $this->assertStringContainsString('#trojan-dev-cust-1', $configs[1],
            'a genuine trojan config must not be mistaken for a card');
        foreach ($configs as $c) {
            $this->assertStringNotContainsString('user=cust-1', $c);
            $this->assertStringNotContainsString('secret=abc', $c);
        }
    }

    public function test_the_file_only_protocols_come_back_as_downloadable_profiles(): void
    {
        // OpenVPN, WireGuard, AmneziaWG, GRE and SSH have no share URI: an .ovpn carries an
        // embedded CA and tls-crypt key, a WireGuard profile is an [Interface]/[Peer] block, GRE
        // is a recipe for a router. Delivering a QR of something else is not a lesser answer, it
        // is an artifact nothing can open.
        $this->baseFakes([
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row(memberships: [
                ['inboundId' => 17, 'protocol' => 'openvpn', 'remark' => 'ovpn-1', 'port' => 1194,
                    'enable' => true, 'slot' => 0, 'clientId' => 'PW1'],
                ['inboundId' => 12, 'protocol' => 'wg-c', 'remark' => 'wg-1', 'port' => 51820,
                    'enable' => true, 'slot' => 0, 'clientId' => 'cust-1'],
                ['inboundId' => 10, 'protocol' => 'l2tp', 'remark' => 'l2tp-1', 'port' => 1701,
                    'enable' => true, 'slot' => 0, 'clientId' => 'PW2'],
            ])])),
            '*/panel/api/inbounds/17/ovpn/udp*' => Http::response("client\ndev tun\nproto udp\n"),
            '*/panel/api/inbounds/17/ovpn/tcp*' => Http::response(''),
            '*/panel/api/inbounds/12/wgc-configs*' => Http::response(['success' => true, 'obj' => [
                ['deviceIndex' => 0, 'config' => "[Interface]\nPrivateKey = aaa\n"],
                ['deviceIndex' => 1, 'config' => "[Interface]\nPrivateKey = bbb\n"],
            ]]),
        ]);

        $files = $this->adapter()->configFiles('cust-1');
        $byProtocol = [];
        foreach ($files as $f) {
            $byProtocol[$f->protocol][] = $f;
        }

        $this->assertArrayHasKey('openvpn', $byProtocol);
        $this->assertSame('cust-1-openvpn-udp.ovpn', $byProtocol['openvpn'][0]->filename);
        $this->assertStringContainsString('dev tun', $byProtocol['openvpn'][0]->contents);
        $this->assertCount(1, $byProtocol['openvpn'], 'the empty tcp answer is not a profile');

        $this->assertCount(2, $byProtocol['wg-c']);
        $this->assertSame('cust-1-wireguard-device1.conf', $byProtocol['wg-c'][0]->filename);

        // The dial-in VPNs have no file either — they get ONE readable card carrying the values a
        // customer types into their operating system's own VPN dialog.
        $this->assertArrayHasKey('credentials', $byProtocol);
        $card = $byProtocol['credentials'][0];
        $this->assertSame('cust-1-vpn-credentials.txt', $card->filename);
        $this->assertStringContainsString('L2TP/IPsec', $card->contents);
        $this->assertStringContainsString('PW2', $card->contents, 'the password must be readable');
        $this->assertStringContainsString('Username   : cust-1', $card->contents);
    }

    public function test_openvpn_gets_its_credentials_and_not_only_the_profile(): void
    {
        // The `.ovpn` this panel generates is a SHARED profile: `auth-user-pass` with
        // `setenv CLIENT_CERT 0`, carrying the CA, server cert and tls-crypt key but NO identity.
        // The route proves it — `/:id/ovpn/:proto` takes no email and cannot be per-customer.
        //
        // So the file on its own connects nobody: it prompts for a login. Delivering only the
        // file, which the first version of this did, hands the customer a profile and withholds
        // the one thing that makes it work.
        $this->baseFakes([
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row(memberships: [
                ['inboundId' => 17, 'protocol' => 'openvpn', 'remark' => 'ovpn-1', 'port' => 1194,
                    'enable' => true, 'slot' => 0, 'clientId' => 'THE-OVPN-PASSWORD'],
            ])])),
            '*/panel/api/inbounds/17/ovpn/udp*' => Http::response("client\ndev tun\nauth-user-pass\n"),
            '*/panel/api/inbounds/17/ovpn/tcp*' => Http::response(''),
        ]);

        $files = $this->adapter()->configFiles('cust-1');
        $protocols = array_map(fn ($f) => $f->protocol, $files);

        $this->assertContains('openvpn', $protocols, 'the .ovpn profile must be delivered');
        $this->assertContains('credentials', $protocols,
            'and so must the username/password it prompts for');

        $card = array_values(array_filter($files, fn ($f) => $f->protocol === 'credentials'))[0];
        $this->assertStringContainsString('OpenVPN', $card->contents);
        $this->assertStringContainsString('THE-OVPN-PASSWORD', $card->contents);
    }

    public function test_a_panel_that_cannot_be_read_yields_no_files_rather_than_throwing(): void
    {
        // configFiles() runs at DELIVERY time, after the customer has paid. A panel that has gone
        // away must cost them the files, not the whole delivery.
        Http::fake(['*' => Http::response('', 500)]);

        $this->assertSame([], $this->adapter()->configFiles('cust-1'));
    }

    public function test_a_url_only_panel_offers_no_files_at_all(): void
    {
        // The default every other adapter inherits, asserted here so the capability stays opt-in.
        $tenant = Tenant::create([
            'slug' => 'y'.Str::random(6), 'name' => 'Y', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'M',
            'base_url' => 'http://m.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);

        $this->assertSame([], app(PanelAdapterFactory::class)->make($panel)->configFiles('anyone'));
    }

    // ── the protocol table ───────────────────────────────────────────────

    public function test_the_identity_field_table_matches_the_panels_own_switch(): void
    {
        // Mirrors web/service/inbound.go clientIdentityKey() arm for arm. If upstream moves an
        // arm, this is the test that should fail rather than a customer's edit.
        $expected = [
            'password' => ['l2tp', 'pptp', 'openvpn', 'openconnect', 'sstp', 'ikev2',
                'trojan', 'anytls', 'naive'],
            'email' => ['shadowsocks'],
            'auth' => ['hysteria', 'hysteria2'],
            'id' => ['vmess', 'vless', 'tuic', 'ssh', 'wg-c', 'awg', 'gre', 'mtproto'],
        ];

        foreach ($expected as $field => $protocols) {
            foreach ($protocols as $protocol) {
                $this->assertSame($field, VpnUiProtocols::identityField($protocol), $protocol);
            }
        }

        // Every protocol the panel serves is accounted for, so a new one cannot be sold
        // through a default arm that happens to be wrong for it.
        $this->assertSame(
            array_merge(...array_values($expected)),
            VpnUiProtocols::all(),
            'VpnUiProtocols::all() and the identity table have drifted apart',
        );
    }

    public function test_a_login_name_is_scrubbed_to_what_the_panel_accepts(): void
    {
        // The panel rejects a VPN username containing whitespace, a control character, `>`,
        // `/`, `\`, or the literal `.` / `..`, because the credential files are
        // whitespace-delimited and on openvpn the value becomes a filename under the
        // per-inbound client-config-dir. A seller's odd `name_id` template must not fail every
        // login-protocol sale with a message about a path separator.
        $this->assertSame('ali_123', VpnUiProtocols::loginName('ali_123'));
        $this->assertSame('ali_123', VpnUiProtocols::loginName('ali 123'));
        $this->assertSame('a_b', VpnUiProtocols::loginName('a/b'));
        $this->assertSame('etc_cron_d_x', VpnUiProtocols::loginName('../../etc/cron.d/x'));
        $this->assertMatchesRegularExpression('/^u[A-Za-z0-9]{10}$/', VpnUiProtocols::loginName('...'));
    }

    /** An admin who may not read the settings still gets the address the panel gives to its own pages. */
    public function test_a_limited_admin_still_gets_a_subscription_link(): void
    {
        $this->baseFakes([
            '*/panel/setting/all' => Http::response(['success' => false, 'msg' => 'permission denied'], 403),
            '*/panel/setting/defaultSettings' => Http::response(['success' => true, 'obj' => ['subEnable' => true, 'subURI' => 'https://sub.test/s/']]),
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row()])),
        ]);

        $this->assertSame('https://sub.test/s/SUBID123', $this->adapter()->getAccount('cust-1')->subscriptionUrl);
    }

    public function test_revoking_rotates_the_mtproto_secret_of_an_account_that_has_one(): void
    {
        $this->baseFakes([
            '*/panel/api/clients/list*' => Http::response($this->clientsList([$this->row(['secret' => str_repeat('a', 32)])])),
            '*/panel/api/inbounds/updateClient/*' => Http::response(['success' => true]),
        ]);
        $this->adapter()->revokeSubscription('cust-1');

        Http::assertSent(function ($r) {
            $secret = str_contains($r->url(), '/updateClient/') ? (json_decode(self::form($r)['settings'], true)['clients'][0]['secret'] ?? '') : '';

            return preg_match('/^[0-9a-f]{32}$/', $secret) === 1 && $secret !== str_repeat('a', 32);
        });
    }
}
