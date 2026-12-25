<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Data\AccountSpec;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * S-UI against the rules of its own 1.7.0 source (service/client.go).
 *
 * The fake keeps what the bot got wrong: `expiry` in seconds, a client LIST that leaves out `config`,
 * `links` and the first-use fields, and an edit that saves every omitted field as zero.
 */
class SuiPanelTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array<string,mixed>> */
    private array $rows = [];

    private int $logins = 0;

    /** Sessions the panel has ended: that many authenticated requests answer 401. */
    private int $expired = 0;

    private const HIDDEN = ['config', 'links', 'delayStart', 'autoReset', 'resetDays', 'nextReset', 'totalUp', 'totalDown'];

    private const DEFAULTS = [
        'enable' => false, 'name' => '', 'config' => null, 'inbounds' => [], 'links' => [], 'volume' => 0, 'expiry' => 0,
        'up' => 0, 'down' => 0, 'desc' => '', 'group' => '', 'remark' => '', 'delayStart' => false, 'autoReset' => false,
        'resetDays' => 0, 'nextReset' => 0, 'onlineAt' => 0,
    ];

    private function adapter(): PanelAdapter
    {
        Http::fake(function (Request $r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            if ($path === '/app/api/login') {
                $this->logins++;

                return Http::response(['success' => true], 200, ['Set-Cookie' => "s-ui=s{$this->logins}; Path=/"]);
            }
            if ($this->expired > 0) {
                $this->expired--;

                return Http::response(['success' => false, 'msg' => 'Invalid login'], 401);
            }
            if ($path === '/app/api/save') {
                $data = json_decode($r['data'], true);
                $id = $r['action'] === 'new' ? count($this->rows) + 1 : (int) ($data['id'] ?? $data);
                $this->rows[$id] = ['id' => $id] + $data + self::DEFAULTS;
            }

            return Http::response(['success' => true, 'obj' => match ($path) {
                '/app/api/clients' => ['clients' => $this->clients($r)],
                '/app/api/load' => ['subURI' => 'http://s.test:2096/sub/'],
                default => ['inbounds' => [['id' => 3, 'tag' => 'in', 'type' => 'vless']]],
            }]);
        });

        $tenant = Tenant::create(['slug' => 's'.Str::random(5), 'name' => 'S', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);

        return app(PanelAdapterFactory::class)->make(Panel::create([
            'tenant_id' => $tenant->id, 'type' => 's-ui', 'name' => 'S', 'base_url' => 'http://s.test:2095',
            'username' => 'a', 'password' => 'b', 'status' => 'active', 'audience' => 'all',
        ]));
    }

    private function clients(Request $r): array
    {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
        if (isset($query['id'])) {
            return array_values(array_intersect_key($this->rows, array_flip(explode(',', $query['id']))));
        }

        return array_values(array_map(fn (array $row) => array_diff_key($row, array_flip(self::HIDDEN)), $this->rows));
    }

    private function spec(?int $hold = null): AccountSpec
    {
        return new AccountSpec(label: 'ali_1', protocols: ['vless'], dataLimitGb: 10,
            expiresAt: $hold ? null : now()->addDays(30)->toImmutable(), locationRef: '3', holdDays: $hold);
    }

    public function test_the_end_date_is_written_in_seconds(): void
    {
        $r = $this->adapter()->createAccount($this->spec());

        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $this->rows[1]['expiry'], 5);
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $r->expiresAt->getTimestamp(), 5);
    }

    /** A row this bot wrote before the fix still reads right, and the next write puts it right. */
    public function test_an_old_row_in_milliseconds_is_read_and_repaired(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $end = now()->addDays(9)->timestamp;
        $this->rows[1]['expiry'] = $end * 1000;

        $r = $adapter->setDataLimit('ali_1', 20);

        $this->assertSame($end, $r->expiresAt->getTimestamp());
        $this->assertSame($end, $this->rows[1]['expiry']);
    }

    public function test_a_first_use_service_carries_its_days_and_is_seen_waiting(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec(hold: 30));
        $this->assertSame([true, 30, 0], [$this->rows[1]['delayStart'], $this->rows[1]['resetDays'], $this->rows[1]['expiry']]);

        $read = $adapter->getAccounts(['ali_1'])['ali_1'];
        $this->assertSame([true, 30, null], [$read->notStarted, $read->holdDays, $read->expiresAt]);

        $adapter->extend('ali_1', now()->addDays(37));
        $this->assertSame([true, 37, 0], [$this->rows[1]['delayStart'], $this->rows[1]['resetDays'], $this->rows[1]['expiry']]);
    }

    /** An edit used to rebuild the client from the list: other protocols, links and the cycle were lost. */
    public function test_a_renewal_changes_the_date_and_nothing_else(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $this->rows[1] = array_replace($this->rows[1], [
            'remark' => 'vip', 'autoReset' => true, 'resetDays' => 30, 'nextReset' => 123,
            'links' => [['type' => 'external', 'uri' => 'vless://x']],
            'config' => ['vless' => ['name' => 'ali_1', 'uuid' => 'keep'], 'shadowsocks' => ['password' => 'keep'], 'odd' => (object) []],
        ]);
        $before = $this->rows[1];

        $adapter->extend('ali_1', now()->addDays(60));

        $after = $this->rows[1];
        $this->assertEqualsWithDelta(now()->addDays(60)->timestamp, $after['expiry'], 5);
        unset($before['expiry'], $after['expiry']);
        ksort($before);
        ksort($after);
        $this->assertEquals(json_decode(json_encode($before), true), $after);
        $sent = collect(Http::recorded())->last(fn ($p) => str_ends_with($p[0]->url(), '/save'))[0]['data'];
        $this->assertStringContainsString('"odd":{}', $sent, 'an empty object must not go back as a list');
    }

    public function test_every_protocol_gets_the_field_it_reads(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $c = $this->rows[1]['config'];

        $this->assertTrue(Str::isUuid($c['vless']['uuid']));
        $this->assertNotEmpty($c['anytls']['password']);
        $this->assertNotEmpty($c['tuic']['uuid'].$c['tuic']['password']);
        $this->assertSame('ali_1', $c['mixed']['username']);
        $this->assertSame([32, 16], [strlen(base64_decode($c['shadowsocks']['password'])), strlen(base64_decode($c['shadowsocks16']['password']))]);

        $adapter->revokeSubscription('ali_1');
        foreach (['vless' => 'uuid', 'trojan' => 'password', 'shadowsocks' => 'password', 'hysteria' => 'auth_str'] as $protocol => $field) {
            $this->assertNotSame($c[$protocol][$field], $this->rows[1]['config'][$protocol][$field], $protocol);
        }
    }

    public function test_an_ended_session_logs_in_again_once(): void
    {
        $adapter = $this->adapter();
        $adapter->listLocations();
        $this->expired = 1;

        $this->assertCount(1, $adapter->listLocations());
        $this->assertSame(2, $this->logins);
        $this->assertSame(['s-ui=s2'], collect(Http::recorded())->last()[0]->header('Cookie'));
    }
}
