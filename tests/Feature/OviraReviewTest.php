<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Ovira\OviraAdapter;
use App\Panels\Ovira\OviraErrors;
use App\Panels\Ovira\OviraRequestFailed;
use App\Panels\PanelAdapterFactory;
use App\Support\ProvisionErrorText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Review findings on the Ovira adapter, each reproduced against a live Ovira 2.4.0 first:
 *
 *  · a PUT (renewal, cap change, device change) sent «yearly», «every_n_days» and the Jalali cycles back as `none`;
 *  · a token that stopped working was asked about once per account — the lockout's own trigger;
 *  · a token without clients.create passed the add-panel probe and failed at the first sale.
 */
class OviraReviewTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;

    private function adapter(string $token = 'ovk_live_token_1'): OviraAdapter
    {
        $tenant = Tenant::create(['slug' => 'r'.Str::random(6), 'name' => 'R', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);
        $panel = Panel::create(['tenant_id' => $tenant->id, 'type' => 'ovira', 'name' => 'OV', 'base_url' => 'https://ov.test/jjtest', 'token' => $token, 'status' => 'active', 'audience' => 'all']);

        return app(PanelAdapterFactory::class)->make($panel);
    }

    /** @return array<string,mixed> a client as 2.4.0 sends it (trimmed to what the adapter reads) */
    private function client(array $o = []): array
    {
        return $o + [
            'id' => 7, 'name' => 'ali', 'note' => 'n', 'contact' => '', 'enabled' => true, 'trafficLimit' => 5 * self::GB,
            'usedUp' => 0, 'usedDown' => 0, 'expireAt' => 1900000000, 'expireAfterDays' => 0, 'firstUsedAt' => 0, 'maxDevices' => 2,
            'resetStrategy' => 'none', 'resetEveryDays' => 0, 'staticIp' => '', 'instances' => [], 'groups' => [3], 'pending' => false,
            'status' => 'active', 'subUrl' => 'https://ov.test/sub/abc',
        ];
    }

    /** @var list<array{string,string,array<string,mixed>}> */
    private array $sent = [];

    /** @var array<string,mixed> */
    private array $served = [];

    private bool $faked = false;

    /** One client on the panel: reads answer it, every PUT is recorded. (Http::fake stacks, so it is registered once.) */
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

    private function lastPut(): array
    {
        $puts = array_values(array_filter($this->sent, fn ($c) => $c[0] === 'PUT'));
        $this->assertNotEmpty($puts, 'a PUT was expected');

        return end($puts)[2];
    }

    // ── a PUT must not switch the customer's refill off ─────────────────

    public function test_a_renewal_put_keeps_every_cycle_the_client_already_runs(): void
    {
        foreach (['daily', 'weekly', 'monthly', 'yearly', 'jalali_monthly', 'jalali_yearly'] as $cycle) {
            $this->serveClient($this->client(['resetStrategy' => $cycle]));
            $a = $this->adapter();

            $a->extend('7', now()->addDays(30)->toDateTimeImmutable());
            $this->assertSame($cycle, $this->lastPut()['resetStrategy'], "extend kept {$cycle}");

            $a->setDataLimit('7', 10.0);
            $this->assertSame($cycle, $this->lastPut()['resetStrategy'], "setDataLimit kept {$cycle}");

            $a->setIpLimit('7', 3);
            $this->assertSame($cycle, $this->lastPut()['resetStrategy'], "setIpLimit kept {$cycle}");
        }
    }

    public function test_an_every_n_days_cycle_goes_back_with_its_n(): void
    {
        // Live: «every_n_days» without `resetEveryDays` is refused («1-365 days»), and `none` silently ended it.
        $this->serveClient($this->client(['resetStrategy' => 'every_n_days', 'resetEveryDays' => 5]));

        $this->adapter()->extend('7', now()->addDays(30)->toDateTimeImmutable());

        $put = $this->lastPut();
        $this->assertSame('every_n_days', $put['resetStrategy']);
        $this->assertSame(5, $put['resetEveryDays']);
    }

    public function test_changing_the_cycle_to_one_of_the_bots_own_drops_a_stale_n(): void
    {
        $this->serveClient($this->client(['resetStrategy' => 'every_n_days', 'resetEveryDays' => 5]));

        $this->adapter()->setResetStrategy('7', 'week');

        $put = $this->lastPut();
        $this->assertSame('weekly', $put['resetStrategy']);
        $this->assertSame(0, $put['resetEveryDays']);
    }

    public function test_a_client_with_no_cycle_stays_without_one(): void
    {
        $this->serveClient($this->client(['resetStrategy' => '']));

        $this->adapter()->setIpLimit('7', 2);

        $this->assertSame('none', $this->lastPut()['resetStrategy']);
    }

    // ── our own requests must never be what locks the panel ─────────────

    public function test_a_dead_token_is_asked_about_once_then_answered_from_memory(): void
    {
        Cache::flush();
        $real = 0;
        Http::fake(function (Request $r) use (&$real) {
            $real++;

            return Http::response(['error' => 'this API token is not valid', 'code' => 'token_invalid'], 401);
        });
        $a = $this->adapter();

        $keys = [];
        foreach (range(1, 12) as $_) {
            try {
                $a->getAccount('1');
            } catch (OviraRequestFailed $e) {
                $keys[] = OviraErrors::keyIn($e->getMessage());
                $this->assertTrue($e->isHostWide(), 'a refused token holds for every account');
            }
        }

        $this->assertSame(1, $real, 'one request reached the panel; the other eleven were answered from memory');
        $this->assertSame(array_fill(0, 12, 'token_invalid'), $keys, 'and each still says why, in the panel\'s own code');
        // health, a create and a delete are the same door
        $this->assertFalse($a->health()->reachable);
        $this->assertSame(1, $real);
    }

    public function test_a_lockout_is_waited_out_for_the_time_the_panel_named_without_a_single_request(): void
    {
        Cache::flush();
        $real = 0;
        Http::fake(function () use (&$real) {
            $real++;

            return Http::response(['error' => 'too many failed attempts; try again later', 'retryAfter' => 600], 429);
        });
        $a = $this->adapter();

        $retryAfters = [];
        foreach (range(1, 6) as $_) {
            try {
                $a->getAccount('1');
            } catch (OviraRequestFailed $e) {
                $this->assertSame(429, $e->status);
                $this->assertTrue($e->isHostWide());
                $retryAfters[] = $e->params['retryAfter'];
            }
        }

        $this->assertSame(1, $real);
        $this->assertGreaterThan(0, min($retryAfters));
        $this->assertLessThanOrEqual(600, max($retryAfters));
    }

    public function test_a_permission_refusal_does_not_close_the_door(): void
    {
        Cache::flush();
        $real = 0;
        Http::fake(function () use (&$real) {
            $real++;

            return Http::response(['error' => 'this API token cannot do this'], 403);
        });
        $a = $this->adapter();

        foreach (range(1, 3) as $_) {
            try {
                $a->deleteAccount('1');
            } catch (OviraRequestFailed $e) {
                $this->assertFalse($e->isHostWide(), 'a missing permission is about one request');
            }
        }

        $this->assertSame(3, $real, 'every call reached the panel — the next one may be allowed');
    }

    public function test_a_new_token_is_a_new_door(): void
    {
        Cache::flush();
        $real = 0;
        Http::fake(function (Request $r) use (&$real) {
            $real++;

            return $r->hasHeader('Authorization', 'Bearer ovk_dead')
                ? Http::response(['error' => 'invalid', 'code' => 'token_invalid'], 401)
                : Http::response($this->client());
        });
        $dead = $this->adapter('ovk_dead');
        try {
            $dead->getAccount('7');
        } catch (OviraRequestFailed) {
        }

        $this->assertSame('7', $this->adapter('ovk_fresh')->getAccount('7')->externalId, 'the seller pasted a new token: no waiting');
    }

    public function test_a_bulk_read_with_a_revoked_token_stops_at_the_first_refusal(): void
    {
        Cache::flush();
        $real = 0;
        Http::fake(function () use (&$real) {
            $real++;

            return Http::response(['error' => 'this API token is not valid', 'code' => 'token_invalid'], 401);
        });
        $a = $this->adapter();
        $ids = array_map('strval', range(1, 500));

        $out = $a->getAccounts($ids);

        $this->assertSame([], $out);
        $this->assertLessThanOrEqual(1, $real, 'not one request per account (500 failed requests are what locks the address)');
        $this->assertEqualsCanonicalizing($ids, $a->unreadable(), 'unreadable, not «missing from the panel»');
    }

    // ── the token's permissions are known at the door ───────────────────

    private function me(array $perms): array
    {
        $all = ['clients.view', 'clients.create', 'clients.edit', 'clients.reset', 'clients.delete', 'groups.view', 'inbounds.view', 'nodes.view'];

        return ['admin' => ['id' => 1], 'perms' => array_merge(array_fill_keys($all, 'none'), $perms), 'token' => ['full' => false]];
    }

    public function test_a_token_that_cannot_create_clients_is_refused_at_the_door_naming_what_is_missing(): void
    {
        Http::fake(['*' => Http::response($this->me(['clients.view' => 'all', 'clients.edit' => 'all', 'clients.reset' => 'all']))]);

        $health = $this->adapter()->health();

        $this->assertFalse($health->reachable);
        $this->assertSame('token_perms', OviraErrors::keyIn($health->error));
        $text = (string) ProvisionErrorText::explain($health->error);
        $this->assertStringContainsString('clients.create', $text);
        $this->assertTrue(OviraErrors::isPermanent('token_perms'));
    }

    public function test_the_four_permissions_the_guide_lists_make_a_healthy_token_and_the_rest_are_gaps(): void
    {
        Http::fake(['*/auth/me' => Http::response($this->me(['clients.view' => 'own', 'clients.create' => 'own', 'clients.edit' => 'own'])), '*/meta' => Http::response(['version' => '2.4.0'])]);
        $a = $this->adapter();

        $this->assertTrue($a->health()->reachable, 'what a sale needs is there; reset and locations are only gaps');
        $this->assertSame(['clients.reset', 'groups.view', 'inbounds.view'], $a->permissionGaps());
    }

    public function test_a_token_with_every_permission_has_no_gaps_and_an_unreadable_answer_guesses_nothing(): void
    {
        $full = $this->me(array_fill_keys(['clients.view', 'clients.create', 'clients.edit', 'clients.reset', 'groups.view', 'inbounds.view'], 'all'));
        Http::fake(['*' => Http::response($full)]);
        $this->assertSame([], $this->adapter()->permissionGaps());

        Http::fake(['*' => Http::response(['admin' => []])]);
        $this->assertSame([], $this->adapter()->permissionGaps(), 'no `perms` object: nothing is known, nothing is claimed');
    }

    public function test_the_location_sync_records_the_tokens_gaps_and_the_panel_screen_names_them_for_an_api_token(): void
    {
        $perms = $this->me(['clients.view' => 'all', 'clients.create' => 'all', 'clients.edit' => 'all', 'groups.view' => 'all', 'inbounds.view' => 'all']);
        Http::fake([
            '*/auth/me' => Http::response($perms),
            '*/groups' => Http::response(['items' => [['id' => 3, 'name' => 'Iran', 'disabled' => false, 'allServers' => true, 'instances' => []]]]),
            '*/instances/brief' => Http::response([]),
        ]);
        $adapter = $this->adapter();
        $panel = Panel::latest('id')->firstOrFail();

        app(\App\Services\PanelNodeSyncService::class)->sync($panel);

        $panel->refresh();
        $this->assertSame(['clients.reset'], $panel->meta['node_sync']['limits']);
        $line = \App\Services\PanelNodeSyncService::freshnessLine($panel);
        $this->assertStringContainsString('توکن API', $line);
        $this->assertStringContainsString('clients.reset', $line);
        $this->assertStringNotContainsString('WireGuard', $line, 'not the PasarGuard protocol-label advice');
        $this->assertInstanceOf(OviraAdapter::class, $adapter);
    }

    // ── a wrong address is not a deleted client ─────────────────────────

    public function test_a_plain_404_is_a_wrong_address_not_a_vanished_account(): void
    {
        // Live (2.4.0): …/wrongpath/api/clients/1 → 404 «404 page not found» (text); an unknown route → {"error":"no such endpoint"}.
        foreach ([['404 page not found', 404], ['{"error":"no such endpoint"}', 404]] as [$body, $status]) {
            Http::fake(['*' => Http::response($body, $status)]);
            $a = $this->adapter();

            try {
                $a->getAccount('7');
                $this->fail('refused');
            } catch (OviraRequestFailed $e) {
                $this->assertFalse($e->isNotFound(), 'the sweep must not count this as «the panel does not know the account»');
                $this->assertTrue($e->isHostWide());
                $this->assertSame('wrong_path', OviraErrors::keyIn($e->getMessage()));
                $this->assertStringContainsString('مسیر مخفی', (string) ProvisionErrorText::explain($e->getMessage()));
            }

            $out = $a->getAccounts(['7', '8']);
            $this->assertSame([], $out);
            $this->assertEqualsCanonicalizing(['7'], array_slice($a->unreadable(), 0, 1), 'unreadable, so nobody is struck as missing');
            $this->assertNotEmpty($a->unreadable());
        }
    }

    public function test_a_json_client_not_found_is_still_a_real_absence_and_deleting_it_is_success(): void
    {
        Http::fake(['*' => Http::response(['error' => 'client not found'], 404)]);
        $a = $this->adapter();

        try {
            $a->getAccount('7');
            $this->fail('refused');
        } catch (OviraRequestFailed $e) {
            $this->assertTrue($e->isNotFound());
        }
        $this->assertSame([], $a->getAccounts(['7']));
        $this->assertSame([], $a->unreadable());
        $a->deleteAccount('7');   // already gone is the wanted end state
        $this->addToAssertionCount(1);
    }

    public function test_a_delete_to_a_wrong_address_is_a_failure_not_a_deletion(): void
    {
        Http::fake(['*' => Http::response('404 page not found', 404)]);

        $this->expectException(OviraRequestFailed::class);
        $this->adapter()->deleteAccount('7');
    }
}
