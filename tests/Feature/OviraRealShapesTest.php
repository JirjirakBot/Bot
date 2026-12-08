<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\NodeInfo;
use App\Panels\Ovira\OviraAdapter;
use App\Panels\Ovira\OviraErrors;
use App\Panels\Ovira\OviraRequestFailed;
use App\Panels\PanelAdapterFactory;
use App\Support\ProvisionErrorText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The adapter against responses RECORDED from a real Ovira 2.4.0 panel (free plan, owner token, no VPN cores),
 * secrets redacted — see tests/fixtures/ovira. Nothing here is guessed from the documentation: a field the docs
 * never mention, a wording the docs never promised, would fail in this file first.
 */
class OviraRealShapesTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;

    /** @return array{status:int, body:mixed} */
    private function fx(string $name): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../fixtures/ovira/'.$name.'.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function adapter(): OviraAdapter
    {
        $tenant = Tenant::create(['slug' => 'r'.Str::random(6), 'name' => 'R', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);
        $panel = Panel::create(['tenant_id' => $tenant->id, 'type' => 'ovira', 'name' => 'OV', 'base_url' => 'https://ov.test/jjtest', 'token' => 'ovk_x', 'status' => 'active', 'audience' => 'all']);

        return app(PanelAdapterFactory::class)->make($panel);
    }

    /** @param  array<string, array{status:int, body:mixed}>  $routes "METHOD /path" => recorded answer */
    private function serve(array $routes): void
    {
        Http::fake(function (Request $r) use ($routes) {
            $path = (string) preg_replace('#^/jjtest/api#', '', (string) parse_url($r->url(), PHP_URL_PATH));
            $hit = $routes[$r->method().' '.$path] ?? null;

            return $hit === null ? Http::response(['error' => 'no such endpoint'], 404) : Http::response($hit['body'], $hit['status']);
        });
    }

    public function test_a_recorded_started_client_reads_as_the_panel_says(): void
    {
        $this->serve(['GET /clients/1' => $this->fx('client_detail_fixed')]);

        $r = $this->adapter()->getAccount('1');

        $this->assertSame('1', $r->externalId);
        $this->assertSame(5.0, $r->dataLimitGb);
        $this->assertSame(0, $r->usedTrafficBytes);
        $this->assertSame('active', $r->status);
        $this->assertFalse($r->notStarted);
        $this->assertSame(2, $r->ipLimit);
        $this->assertSame(['g:2'], $r->locationRefs);
        $this->assertSame('https://ov.test/sub/REDACTED-subToken', $r->subscriptionUrl);
        $this->assertSame(1799354238, $r->expiresAt->getTimestamp());
        $this->assertArrayNotHasKey('password', $r->raw);
    }

    public function test_a_recorded_pending_client_waits_for_its_first_connection(): void
    {
        $this->serve(['GET /clients/2' => $this->fx('client_detail_pending')]);

        $r = $this->adapter()->getAccount('2');

        $this->assertTrue($r->notStarted);
        $this->assertSame(30, $r->holdDays);
        $this->assertNull($r->expiresAt);
        $this->assertNull($r->dataLimitGb, 'unlimited');
        $this->assertSame(['g:3'], $r->locationRefs);
    }

    public function test_a_recorded_list_page_feeds_the_bulk_read(): void
    {
        $page = $this->fx('list_page');
        $ids = array_column($page['body']['items'], 'id');
        // 12 ids ask for the list; the panel has only the recorded page
        $this->serve(['GET /clients' => $page]);

        $out = $this->adapter()->getAccounts(array_merge($ids, range(9001, 9010)));

        $this->assertEqualsCanonicalizing(array_map('strval', $ids), array_map('strval', array_keys($out)));
        $this->assertSame([], $this->adapter()->unreadable());
    }

    public function test_recorded_groups_and_inbounds_become_locations(): void
    {
        $this->serve(['GET /groups' => $this->fx('groups'), 'GET /instances/brief' => $this->fx('instances_brief')]);

        $locations = collect($this->adapter()->listLocations())->keyBy('ref');

        // Everything: all inbounds; Iran: disabled (and an inbound not on a node yet): not sold; Pool: one inbound
        $this->assertTrue($locations['g:3']->enabled);
        $this->assertFalse($locations['g:1']->enabled);
        $this->assertTrue($locations['g:2']->enabled);
        $this->assertFalse($locations['i:1']->enabled, 'nodeId -1: not assigned to a node yet');
        $this->assertSame('udp1194 (openvpn)', $locations['i:1']->name);
    }

    public function test_the_recorded_nodes_answer_gives_a_state(): void
    {
        $this->serve(['GET /nodes' => $this->fx('nodes')]);

        $nodes = $this->adapter()->listNodes();

        $this->assertCount(1, $nodes);
        $this->assertSame('0', $nodes[0]->remoteId);
        $this->assertSame(NodeInfo::DISABLED, $nodes[0]->state, 'the free plan ships a local node that is switched off');
    }

    public function test_an_owner_token_is_healthy_with_the_version_from_meta(): void
    {
        $this->serve(['GET /auth/me' => $this->fx('me_owner'), 'GET /meta' => $this->fx('meta')]);

        $health = $this->adapter()->health();

        $this->assertTrue($health->reachable);
        $this->assertSame('2.4.0', $health->version);
    }

    public function test_a_recorded_action_answer_is_a_full_client_and_the_adapter_still_reads_it_back(): void
    {
        $this->serve([
            'POST /clients/1/extend' => $this->fx('action_extend'),
            'GET /clients/1' => $this->fx('client_detail_fixed'),
        ]);

        $r = $this->adapter()->addTraffic('1', 2);

        $this->assertSame(5.0, $r->dataLimitGb, 'the read-back is the truth, not the action answer');
    }

    /**
     * Every recorded refusal: the key the adapter files it under, and whether a Persian sentence exists for it.
     *
     * @return array<string, array{0:string, 1:string, 2:int, 3:bool}> recorded name => [route, key, status, has sentence]
     */
    public static function refusals(): array
    {
        return [
            'name clash (exact)' => ['clash_exact', 'field_name', 400, true],
            'name clash (other case)' => ['clash_case', 'field_name', 400, true],
            'invalid name' => ['invalid_name_1a', 'field_name', 400, true],
            'negative traffic' => ['neg_traffic', 'field_trafficLimit', 400, true],
            'note too long' => ['note_501', 'field_note', 400, false],
            'expiry too far' => ['days_9999', 'field_expireAt', 400, true],
            'bad reset cycle' => ['reset_bad', 'field_resetStrategy', 400, true],
            'unknown group' => ['bad_group', 'field_groups', 400, true],
            'unknown inbound' => ['bad_instance', 'field_instances', 400, true],
            'device cap range' => ['md_toomany', 'field_maxDevices', 400, true],
            'client already gone' => ['delete_again', 'http_404', 404, true],
            'wrong token' => ['bad_token', 'token_invalid', 401, true],
            'no token at all' => ['no_token', 'http_401', 401, true],
            'extend days out of range' => ['extend_days_neg', 'field_days', 400, true],
            'licence limit (free plan)' => ['license_limit', 'license_limit', 402, true],
            'address not allowed' => ['token_ip', 'token_ip', 403, true],
            'locked out' => ['too_many_failed_attempts', 'http_429', 429, true],
            'token lacks a permission' => ['scoped_forbidden', 'http_403', 403, true],
        ];
    }

    #[DataProvider('refusals')]
    public function test_every_recorded_refusal_is_filed_under_its_key_and_explained(string $name, string $key, int $status, bool $explained): void
    {
        $recorded = $this->fx('errors')['body'][$name];
        $this->serve(['GET /clients/1' => $recorded]);

        try {
            $this->adapter()->getAccount('1');
            $this->fail('the panel refused');
        } catch (OviraRequestFailed $e) {
            $this->assertSame($status, $e->status);
            $this->assertSame($key, OviraErrors::keyIn($e->getMessage()), $e->getMessage());
            $this->assertSame($explained, ProvisionErrorText::explain($e->getMessage()) !== null, $e->getMessage());
        }
    }

    public function test_the_recorded_clash_is_resolved_by_the_next_free_name(): void
    {
        $clash = $this->fx('errors')['body']['clash_exact'];
        $created = $this->fx('client_created_fixed')['body'];
        $detail = $this->fx('client_detail_fixed');
        $posts = 0;
        Http::fake(function (Request $r) use ($clash, $created, $detail, &$posts) {
            $path = (string) preg_replace('#^/jjtest/api#', '', (string) parse_url($r->url(), PHP_URL_PATH));
            if ($r->method() === 'GET' && $path === '/clients') {
                return Http::response(['items' => [['id' => 7, 'name' => 'ali_live'] + $created], 'total' => 1, 'page' => 1, 'size' => 100]);
            }
            if ($r->method() === 'POST' && $path === '/clients') {
                $posts++;

                return $posts === 1 ? Http::response($clash['body'], $clash['status']) : Http::response($created, 201);
            }

            return Http::response($detail['body']);
        });

        $r = $this->adapter()->createAccount(new AccountSpec(label: 'ali_live', protocols: ['vless'], dataLimitGb: 5.0, expiresAt: now()->addDays(30)->toDateTimeImmutable(), locationRef: 'g:2'));

        $this->assertSame(2, $posts, 'the stranger\'s «ali_live» is stepped over: the second POST is under the next name');
        $this->assertSame('1', $r->externalId);
        Http::assertSent(fn (Request $q) => $q->method() === 'POST' && ($q->data()['name'] ?? '') === 'ali_live_2');
    }
}
