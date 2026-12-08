<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Jobs\RegisterWgPanelWebhookJob;
use App\Jobs\SyncPanelAccountsJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\PanelAdapterFactory;
use App\Panels\PanelType;
use App\Panels\WgPanel\RequestSigner;
use App\Panels\WgPanel\WgPanelAdapter;
use App\Panels\WgPanel\WgPanelRequestFailed;
use App\Services\Provisioning\ProvisioningService;
use App\Support\ConfigDelivery;
use App\Support\PanelFailure;
use App\Support\ProvisionErrorText;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «WGPanel جیرجیرک» — against a small simulator of its openapi.yaml that CHECKS every signature the
 * way the panel does (method, query-less path, timestamp, raw body; ±5 minutes), so a request the
 * real panel would refuse is refused here too.
 */
class WgPanelPanelTest extends TestCase
{
    use RefreshDatabase;

    private const KEY_ID = 'wgk_test';

    private const SECRET = 'sec-123';

    private const GB = 1_000_000_000;

    private const BOT_GB = 1_073_741_824;

    /** @var array<string, array<string,mixed>> */
    private array $accounts = [];

    /** @var list<array{method:string, path:string, query:string, body:string}> */
    private array $calls = [];

    /** Answers to hand out before the simulator: status => body, consumed in order. */
    private array $script = [];

    /** Create the account, THEN answer 502 — the lost answer a retry has to recover from. */
    private bool $loseNextCreate = false;

    private bool $twoNodes = false;

    /**
     * The panel with the bot-facing additions: `?external_ref=` (deleted included), `?offset=`,
     * `POST …/reset-usage`, `clear_data_quota` / `clear_device_limit`, and `last_handshake_at`.
     * Off, it is the panel as deployed today, and every one of them falls back.
     */
    private bool $newPanel = false;

    /** The key is a reseller's that has a traffic credit: the new panel refuses it a reset. */
    private bool $resellerWithCredit = false;

    /** Create the account, THEN drop the connection — a lost answer with no status at all. */
    private bool $dropAfterCreate = false;

    /** Apply a renew, THEN drop the connection. */
    private bool $dropAfterRenew = false;

    /** What GET …/config answers instead of a real config, when set. */
    private ?string $configBody = null;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        Http::fake(fn (Request $r) => $this->handle($r));
    }

    // ── signing ─────────────────────────────────────────────────────────

    public function test_every_request_is_signed_over_the_path_without_its_query_and_the_exact_body(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;
        $adapter->getAccounts([$id]);
        $adapter->setEnabled($id, false);

        $this->assertNotEmpty($this->calls);
        $this->assertContains('limit=200&cursor=', array_column($this->calls, 'query'), 'a query string travelled, unsigned');
        // handle() answers 401 to any bad signature; reaching here means every one verified.
        $post = collect($this->calls)->firstWhere('method', 'POST');
        $this->assertStringStartsWith('{"label":"ali_1"', $post['body']);
    }

    /** The panel checks the path IT receives; a prefix in the address is a proxy's, stripped by then. */
    public function test_a_prefix_in_the_address_is_sent_but_not_signed(): void
    {
        $panel = $this->panel(['base_url' => 'https://wg.test/panel']);
        $this->adapter($panel)->createAccount($this->spec());

        $this->assertSame('/panel/api/v1/accounts', $this->calls[0]['path']);
    }

    // ── create ──────────────────────────────────────────────────────────

    public function test_a_create_sends_decimal_gb_utc_expiry_the_orders_ref_and_no_node(): void
    {
        $expiry = CarbonImmutable::parse('2026-12-01 03:30:00', 'Asia/Tehran');
        $r = $this->adapter()->createAccount($this->spec(['expiresAt' => $expiry, 'dataLimitGb' => 2.5, 'ipLimit' => 2]));

        $sent = json_decode($this->calls[0]['body'], true);
        $this->assertSame(['label' => 'ali_1', 'data_quota_gb' => 2.5, 'expiry_at' => '2026-12-01T00:00:00Z', 'device_limit' => 2, 'external_ref' => 'tg:42:7'], $sent);
        $this->assertArrayNotHasKey('node_id', $sent, 'the panel picks the nodes');

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $r->externalId, 'the panel id is what the bot stores');
        $this->assertSame(2.5, $r->dataLimitGb);
        $this->assertSame($expiry->getTimestamp(), $r->expiresAt->getTimestamp());
        $this->assertSame('https://sub.test/api/v1/sub/tok-'.$r->externalId, $r->subscriptionUrl);
        $this->assertSame('active', $r->status);
        $this->assertSame(2, $r->ipLimit);
    }

    public function test_a_create_whose_answer_was_lost_is_adopted_not_made_twice(): void
    {
        $this->loseNextCreate = true;

        $r = $this->adapter()->createAccount($this->spec());

        $this->assertCount(1, $this->accounts, 'one account for one order');
        $this->assertSame(array_key_first($this->accounts), $r->externalId);
        $creates = array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'POST' && $c['path'] === '/api/v1/accounts'));
        $this->assertCount(2, $creates, 'retried after the 502');
        $this->assertSame($creates[0]['body'], $creates[1]['body'], 'with the same external_ref and bytes');
    }

    public function test_the_same_order_built_again_after_a_delete_gets_a_fresh_ref(): void
    {
        $adapter = $this->adapter();
        $old = $adapter->createAccount($this->spec())->externalId;
        $adapter->deleteAccount($old);

        $new = $adapter->createAccount($this->spec());

        $this->assertNotSame($old, $new->externalId);
        $this->assertSame('tg:42:7#2', $this->accounts[$new->externalId]['external_ref']);
    }

    public function test_a_spec_without_an_order_falls_back_to_its_label(): void
    {
        $this->adapter()->createAccount($this->spec(['reference' => null]));

        $this->assertSame('label:ali_1', json_decode($this->calls[0]['body'], true)['external_ref']);
    }

    public function test_a_full_fleet_is_said_in_persian_and_not_retried(): void
    {
        $this->script[] = [409, ['error' => ['code' => 'no_available_node', 'message' => 'no node had room']]];

        try {
            $this->adapter()->createAccount($this->spec());
            $this->fail('a full fleet cannot take an account');
        } catch (WgPanelRequestFailed $e) {
            $this->assertSame('no_available_node', $e->errorCode);
            $this->assertCount(1, $this->calls, 'a 4xx is an answer, not a reason to retry');
            $this->assertStringContainsString('هیچ نود وایرگاردی جای خالی ندارد', (string) ProvisionErrorText::explain($e->getMessage()));
            $this->assertStringContainsString('هیچ نود وایرگاردی', PanelFailure::explain($e));
        }
    }

    public function test_a_server_error_is_retried_with_a_fresh_signature_then_given_up(): void
    {
        $this->script[] = [503, ['error' => ['code' => 'internal_error', 'message' => 'x']]];
        $this->script[] = [503, ['error' => ['code' => 'internal_error', 'message' => 'x']]];
        $this->script[] = [503, ['error' => ['code' => 'internal_error', 'message' => 'x']]];

        try {
            $this->adapter()->getAccount('0b8f0c7e-1111-4222-8333-444455556666');
            $this->fail('three 503s are a failure');
        } catch (WgPanelRequestFailed $e) {
            $this->assertSame(503, $e->status);
            $this->assertCount(3, $this->calls);
            $this->assertNull(ProvisionErrorText::explain($e->getMessage()), 'internal_error has no sentence; it is logged instead');
        }
    }

    public function test_a_network_error_is_retried(): void
    {
        $id = $this->adapter()->createAccount($this->spec())->externalId;
        $this->script[] = 'drop';

        $this->assertSame($id, $this->adapter()->getAccount($id)->externalId);
    }

    public function test_a_bad_key_reads_as_unhealthy_in_persian(): void
    {
        $panel = $this->panel(['password' => 'wrong']);
        $health = $this->adapter($panel)->health();

        $this->assertFalse($health->reachable);
        $this->assertStringContainsString('unauthorized', (string) $health->error);
        $this->assertStringContainsString('کلید API پنل وایرگارد پذیرفته نشد', (string) ProvisionErrorText::explain($health->error));
        $this->assertTrue(ProvisionErrorText::isPermanent($health->error));
    }

    // ── lifecycle ───────────────────────────────────────────────────────

    public function test_renew_adds_quota_and_days_on_the_panel(): void
    {
        $adapter = $this->adapter();
        $r = $adapter->createAccount($this->spec(['dataLimitGb' => 1.0]));

        $after = $adapter->renew($r->externalId, 1, 30);

        $this->assertSame(2.0, $after->dataLimitGb);
        $this->assertSame(30 * 86400, $after->expiresAt->getTimestamp() - $r->expiresAt->getTimestamp());
    }

    public function test_extending_an_expired_account_brings_it_back_but_a_switched_off_one_stays_off(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;
        $this->accounts[$id] = ['status' => 'suspended', 'suspend_reason' => 'expired', 'expiry_at' => '2020-01-01T00:00:00Z'] + $this->accounts[$id];
        $this->assertSame('expired', $adapter->getAccount($id)->status);

        $this->assertSame('active', $adapter->extend($id, now()->addMonth())->status);

        $adapter->setEnabled($id, false);
        $this->assertSame('disabled', $adapter->extend($id, now()->addMonths(2))->status, 'a renewal does not undo the shop');
    }

    public function test_suspend_enable_and_delete(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;

        $this->assertSame('disabled', $adapter->setEnabled($id, false)->status);
        $this->assertSame('active', $adapter->setEnabled($id, true)->status);

        $adapter->deleteAccount($id);
        $adapter->deleteAccount($id);   // twice: gone is gone

        $this->expectException(WgPanelRequestFailed::class);
        $adapter->getAccount($id);
    }

    public function test_a_reset_starts_a_fresh_period_without_an_endpoint_for_it(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec(['dataLimitGb' => 5.0]))->externalId;
        $this->accounts[$id]['data_used_bytes'] = 3 * self::GB;

        $r = $adapter->resetTraffic($id);
        $this->assertSame(0, $r->usedTrafficBytes);
        $this->assertSame(5.0, $r->dataLimitGb, 'the cap the bot sold');
        $this->assertSame(8 * self::GB, $this->accounts[$id]['data_quota_bytes'], 'the panel cuts off at the right byte');
        $this->assertSame('ali_1', $r->raw['label']);

        $this->accounts[$id]['data_used_bytes'] = 4 * self::GB;
        $r = $adapter->setDataLimit($id, 10.0);
        $this->assertSame(self::BOT_GB, $r->usedTrafficBytes, '1 panel GB used this period, in the bot\'s unit');
        $this->assertSame(10.0, $r->dataLimitGb);
        $this->assertSame(13 * self::GB, $this->accounts[$id]['data_quota_bytes']);
    }

    public function test_extra_traffic_on_an_unlimited_account_does_not_cap_it(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec(['dataLimitGb' => null]))->externalId;

        $this->assertNull($adapter->addTraffic($id, 10)->dataLimitGb);
        $this->assertNull($this->accounts[$id]['data_quota_bytes']);
    }

    public function test_rotating_the_link_changes_only_the_link(): void
    {
        $adapter = $this->adapter();
        $r = $adapter->createAccount($this->spec());

        $rotated = $adapter->revokeSubscription($r->externalId);

        $this->assertSame($r->externalId, $rotated->externalId);
        $this->assertNotSame($r->subscriptionUrl, $rotated->subscriptionUrl);
    }

    // ── config & delivery ───────────────────────────────────────────────

    public function test_the_conf_is_passed_on_untouched_for_the_steered_node(): void
    {
        $this->twoNodes = true;
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;

        $files = $adapter->configFiles($id);

        $this->assertCount(1, $files);
        $this->assertSame('ali_1.conf', $files[0]->filename);
        $this->assertTrue($files[0]->qr);
        $this->assertSame($this->conf($id, 'node-b'), $files[0]->contents, 'Endpoint and DNS are the panel\'s');
        $this->assertSame('WireGuard — DE-2', $files[0]->label);
        $this->assertSame('node_id=node-b', collect($this->calls)->last(fn ($c) => str_ends_with($c['path'], '/config'))['query']);
    }

    public function test_the_customer_gets_the_conf_and_its_qr(): void
    {
        $panel = $this->panel();
        $panel->tenant->update(['bot_token' => '1:WGP', 'branding' => ['name' => 'Shop', 'delivery_mode' => 'configs']]);
        $r = $this->adapter($panel)->createAccount($this->spec());
        $user = BotUser::create(['tenant_id' => $panel->tenant_id, 'telegram_id' => 8400, 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $panel->tenant_id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => [],
        ]);
        $account = Account::create([
            'tenant_id' => $panel->tenant_id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => $r->externalId, 'subscription_url' => null, 'configs' => [],
            'data_limit_gb' => 1, 'expires_at' => $r->expiresAt, 'status' => 'active',
        ]);

        $bot = Nutgram::fake();
        $this->assertTrue(ConfigDelivery::send($bot, 8400, $account->fresh()));

        $sent = '';
        foreach ($bot->getRequestHistory() as $req) {
            if (isset($req['request'])) {
                $sent .= TelegramRequests::raw($req['request']);
            }
        }
        $this->assertStringContainsString('filename="ali_1.conf"', $sent);
        $this->assertStringContainsString('filename="wireguard-qr.png"', $sent);
    }

    // ── bulk read, devices ──────────────────────────────────────────────

    public function test_a_bulk_read_is_one_request_and_a_deleted_account_is_gone(): void
    {
        $adapter = $this->adapter();
        $a = $adapter->createAccount($this->spec())->externalId;
        $b = $adapter->createAccount($this->spec(['reference' => 'tg:42:8', 'label' => 'b']))->externalId;
        $adapter->deleteAccount($b);
        $this->calls = [];

        $out = $adapter->getAccounts([$a, $b, '0b8f0c7e-1111-4222-8333-444455556666']);

        $this->assertSame([$a], array_keys($out));
        $this->assertCount(1, $this->calls);
        $this->assertSame([], $adapter->unreadable());
    }

    public function test_an_unreachable_panel_is_unreadable_not_gone(): void
    {
        $id = $this->adapter()->createAccount($this->spec())->externalId;
        $this->script = ['drop', 'drop', 'drop'];

        $adapter = $this->adapter();
        $this->assertSame([], $adapter->getAccounts([$id]));
        $this->assertSame([$id], $adapter->unreadable());
    }

    public function test_the_buyer_note_rides_in_the_label_and_not_in_the_filename(): void
    {
        $adapter = $this->adapter();
        $spec = $this->spec();
        $spec->note = '42 | ali | buy | TRK-9';
        $id = $adapter->createAccount($spec)->externalId;

        $this->assertSame('ali_1 | 42 | ali | buy | TRK-9', $this->accounts[$id]['label']);
        $this->assertSame('ali_1.conf', $adapter->configFiles($id)[0]->filename);
    }

    public function test_online_is_an_active_account_with_a_live_device(): void
    {
        $adapter = $this->adapter();
        $used = $adapter->createAccount($this->spec())->externalId;
        $this->accounts[$used]['data_used_bytes'] = 10;
        $adapter->createAccount($this->spec(['reference' => 'tg:42:9', 'label' => 'idle']));
        $this->calls = [];

        $this->assertSame([$used], $adapter->listOnline());
        $this->assertCount(2, $this->calls, 'one list, and devices only for the account that moved bytes');
    }

    public function test_active_devices_are_the_online_count(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;

        $this->assertSame(1, $adapter->getOnlineIpCount($id));
    }

    // ── credentials ─────────────────────────────────────────────────────

    public function test_a_panel_with_no_key_is_unhealthy_and_sends_nothing(): void
    {
        $health = $this->adapter($this->panel(['username' => null, 'password' => null]))->health();

        $this->assertFalse($health->reachable);
        $this->assertStringContainsString('no API key stored', (string) $health->error);
        $this->assertSame([], $this->calls, 'an unsigned request never leaves');
    }

    // ── the add-panel wizard ────────────────────────────────────────────

    public function test_the_wizard_asks_for_a_key_id_and_secret_and_probes_them(): void
    {
        Queue::fake();
        $tenant = Tenant::create([
            'slug' => 'wgpshop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:WGP', 'bot_username' => 'wgpbot', 'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'Admin']);

        $this->assertSame('WGPanel جیرجیرک', PanelType::label('wgpanel'));
        $this->assertTrue(PanelType::keyPair('wgpanel'));

        $this->botTap($tenant, 'paneltype:wgpanel');
        $this->botType($tenant, 'WG جیرجیرک');
        $this->botType($tenant, 'https://wg.test/accounts');
        $this->botType($tenant, self::KEY_ID);
        $this->botType($tenant, 'wrong-secret');
        $this->assertNull(Panel::where('tenant_id', $tenant->id)->first(), 'a dead key is refused before it is stored');

        $this->botTap($tenant, 'paneltype:wgpanel');
        $this->botType($tenant, 'WG جیرجیرک');
        $this->botType($tenant, 'https://wg.test/accounts');
        $this->botType($tenant, self::KEY_ID);
        $this->botType($tenant, self::SECRET);

        $panel = Panel::where('tenant_id', $tenant->id)->sole();
        $this->assertSame('wgpanel', $panel->type);
        $this->assertSame('https://wg.test', $panel->base_url);
        $this->assertSame(self::KEY_ID, $panel->username);
        $this->assertSame(self::SECRET, $panel->password);
        // …and the bot's webhook is registered on it, off the request, telling the seller only if it needs them.
        Queue::assertPushed(RegisterWgPanelWebhookJob::class, fn ($j) => $j->panelId === $panel->id && $j->quietWhenOk && $j->requestedBy === 900);
    }

    // ── refusals the seller reads ───────────────────────────────────────

    public function test_a_clock_off_by_more_than_five_minutes_is_named_as_the_clock(): void
    {
        $this->travel(-10)->minutes();

        $health = $this->adapter()->health();

        $this->assertFalse($health->reachable);
        $this->assertStringContainsString('[stale_timestamp]', (string) $health->error);
        $this->assertStringContainsString('ساعت سرور ربات', (string) ProvisionErrorText::explain($health->error));
    }

    public function test_a_401_without_an_envelope_is_still_a_bad_key(): void
    {
        $this->script[] = [401, ['message' => 'nope']];

        $health = $this->adapter()->health();

        $this->assertStringContainsString('[unauthorized]', (string) $health->error);
    }

    public function test_the_adapters_own_refusals_are_translated_too(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;
        $adapter->deleteAccount($id);

        foreach ([fn () => $adapter->getAccount($id), fn () => $adapter->getAccount('not-a-uuid')] as $read) {
            try {
                $read();
                $this->fail('a deleted or foreign id is not an account');
            } catch (WgPanelRequestFailed $e) {
                $this->assertTrue($e->isNotFound());
                $this->assertStringContainsString('پیدا نشد', (string) ProvisionErrorText::explain($e->getMessage()));
                $this->assertTrue(ProvisionErrorText::isPermanent($e->getMessage()));
            }
        }
    }

    /**
     * Taken, and not in the list: the list never shows a deleted account and only the oldest 200, so
     * the next ref is used — one row too many is the cheaper mistake than adopting a stranger's.
     */
    public function test_a_ref_the_list_cannot_show_steps_to_the_next_one(): void
    {
        $this->script[] = [409, ['error' => ['code' => 'external_ref_taken', 'message' => 'taken']]];

        $r = $this->adapter()->createAccount($this->spec());

        $this->assertSame('tg:42:7#2', $this->accounts[$r->externalId]['external_ref']);
        $this->assertCount(1, $this->accounts);
    }

    public function test_when_every_ref_is_taken_the_seller_is_told(): void
    {
        foreach (range(1, 3) as $i) {
            $this->script[] = [409, ['error' => ['code' => 'external_ref_taken', 'message' => 'taken']]];
            $this->script[] = [200, ['accounts' => []]];
        }

        try {
            $this->adapter()->createAccount($this->spec());
            $this->fail('three taken refs cannot make an account');
        } catch (WgPanelRequestFailed $e) {
            $this->assertSame('external_ref_taken', $e->errorCode);
            $this->assertNotNull(ProvisionErrorText::explain($e->getMessage()));
        }
        $this->assertSame([], $this->accounts);
    }

    public function test_a_broken_config_answer_delivers_nothing_rather_than_garbage(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;
        $this->configBody = '<html>502 Bad Gateway</html>';

        $this->assertSame([], $adapter->configFiles($id));
    }

    public function test_with_one_node_no_steering_is_asked(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;
        $this->calls = [];

        $this->assertCount(1, $adapter->configFiles($id));
        $this->assertSame([], array_filter($this->calls, fn ($c) => str_ends_with($c['path'], '/steer')));
        $this->assertSame('', collect($this->calls)->last()['query'], 'the only peer is the default');
    }

    public function test_a_pinned_location_sends_its_node(): void
    {
        $spec = $this->spec();
        $spec->locationRef = '11111111-2222-4333-8444-555555555555';

        $this->adapter()->createAccount($spec);

        $this->assertSame('11111111-2222-4333-8444-555555555555', json_decode($this->calls[0]['body'], true)['node_id']);
    }

    public function test_a_held_spec_starts_its_clock_now_rather_than_never_ending(): void
    {
        $spec = $this->spec(['expiresAt' => null]);
        $spec->holdDays = 7;

        $r = $this->adapter()->createAccount($spec);

        $this->assertEqualsWithDelta(now()->addDays(7)->getTimestamp(), $r->expiresAt->getTimestamp(), 5);
    }

    // ── what the review of the panel's real behaviour turned up ─────────

    public function test_a_refused_list_is_one_request_and_every_id_unreadable(): void
    {
        foreach ([401, 403, 503] as $status) {
            $this->calls = [];
            $this->script = array_fill(0, 3, [$status, ['error' => ['code' => 'unauthorized', 'message' => 'x']]]);
            $ids = ['0b8f0c7e-1111-4222-8333-444455556666', '0b8f0c7e-1111-4222-8333-444455556667'];

            $adapter = $this->adapter();
            $this->assertSame([], $adapter->getAccounts($ids), "HTTP {$status}");
            $this->assertSame($ids, $adapter->unreadable(), "HTTP {$status}: not read, so not gone");
            $this->assertCount($status >= 500 ? 3 : 1, $this->calls, "HTTP {$status}: the list only, never one read per id");
        }
    }

    public function test_past_two_hundred_the_rest_are_read_one_by_one_not_called_gone(): void
    {
        $adapter = $this->adapter();
        for ($i = 0; $i < 201; $i++) {
            $adapter->createAccount($this->spec(['reference' => "tg:1:{$i}", 'label' => "u{$i}"]));
        }
        $newest = array_key_last($this->accounts);
        $this->calls = [];

        $out = $adapter->getAccounts([$newest]);

        $this->assertSame([$newest], array_keys($out), 'the 201st is outside the list and still alive');
        $this->assertCount(3, $this->calls, 'page one, page two answered as page one (no offset on this panel), then that one account');
    }

    public function test_on_a_full_list_new_unseen_accounts_are_still_checked_for_online(): void
    {
        [$order] = $this->paidOrder();
        $adapter = $this->adapter(Panel::find($order->tenant->panels()->value('id')));
        for ($i = 0; $i < 200; $i++) {
            $adapter->createAccount($this->spec(['reference' => "tg:1:{$i}", 'label' => "u{$i}"]));
        }
        // The newest account, a real customer's, outside the oldest 200 the list returns.
        $account = app(ProvisioningService::class)->provision($order);

        $this->assertContains($account->external_id, $adapter->listOnline(), 'a customer using the service is not told they never connected');
    }

    public function test_a_create_whose_connection_dropped_after_it_landed_is_adopted(): void
    {
        $this->dropAfterCreate = true;

        $r = $this->adapter()->createAccount($this->spec());

        $this->assertCount(1, $this->accounts);
        $this->assertSame(array_key_first($this->accounts), $r->externalId);
    }

    public function test_a_relative_renew_is_never_retried_into_a_double_credit(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec(['dataLimitGb' => 1.0]))->externalId;
        $this->dropAfterRenew = true;

        try {
            $adapter->addTraffic($id, 5);
            $this->fail('the dropped answer is reported, not retried');
        } catch (ConnectionException) {
        }

        $this->assertSame(6 * self::GB, $this->accounts[$id]['data_quota_bytes'], 'five added once, not three times');
        $this->assertCount(1, array_filter($this->calls, fn ($c) => str_ends_with($c['path'], '/renew')));
    }

    public function test_a_cap_or_device_limit_lifted_reads_back_as_none(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec(['dataLimitGb' => 5.0, 'ipLimit' => 2]))->externalId;

        // The panel's PATCH cannot clear a field (null = unchanged), so it is lifted out of reach.
        $this->assertNull($adapter->setDataLimit($id, null)->dataLimitGb);
        $this->assertSame(0, $adapter->setIpLimit($id, 0)->ipLimit);
        $this->assertNull($adapter->addTraffic($id, 10)->dataLimitGb, 'still unlimited, not capped at the sentinel + 10');
        $this->assertNull($adapter->resetTraffic($id)->dataLimitGb);
    }

    public function test_an_account_the_panel_admin_suspended_stays_off_without_failing_a_renewal(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;
        $this->accounts[$id] = ['status' => 'suspended', 'suspend_reason' => 'abuse_flag', 'by_admin' => true] + $this->accounts[$id];

        $r = $adapter->setEnabled($id, true);

        $this->assertSame('disabled', $r->status);
    }

    public function test_status_follows_the_suspend_reason(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;

        foreach (['expired' => 'expired', 'quota_exceeded' => 'limited', 'device_limit' => 'disabled', 'abuse_flag' => 'disabled', 'manual' => 'disabled'] as $reason => $status) {
            $this->accounts[$id] = ['status' => 'suspended', 'suspend_reason' => $reason] + $this->accounts[$id];
            $this->assertSame($status, $adapter->getAccount($id)->status, $reason);
        }
    }

    public function test_a_redirecting_address_is_refused_in_persian_not_followed(): void
    {
        $this->script[] = [301, ['moved' => true]];

        $health = $this->adapter()->health();

        $this->assertFalse($health->reachable);
        $this->assertStringContainsString('[redirected]', (string) $health->error);
        $this->assertStringContainsString('ریدایرکت', (string) ProvisionErrorText::explain($health->error));
        $this->assertCount(1, $this->calls, 'not followed');
    }

    public function test_reseller_limits_are_explained_to_the_seller(): void
    {
        foreach (['reseller_data_credit_exceeded', 'reseller_account_limit_reached', 'reseller_unlimited_not_allowed', 'reseller_expiry_too_long', 'reseller_expiry_required'] as $code) {
            $this->script[] = [$code === 'reseller_data_credit_exceeded' || $code === 'reseller_account_limit_reached' ? 409 : 422, ['error' => ['code' => $code, 'message' => 'x']]];

            try {
                $this->adapter()->createAccount($this->spec());
                $this->fail($code);
            } catch (WgPanelRequestFailed $e) {
                $this->assertStringContainsString('حساب نمایندگی', (string) ProvisionErrorText::explain($e->getMessage()), $code);
            }
        }
    }

    public function test_an_account_with_no_peers_yet_delivers_nothing_and_a_dead_steer_falls_back(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec())->externalId;
        $this->configBody = null;
        $this->script = [];

        // 409 no_peers on the config.
        $this->calls = [];
        $this->accounts[$id]['no_peers'] = true;
        $this->assertSame([], $adapter->configFiles($id));
        unset($this->accounts[$id]['no_peers']);

        // Two nodes, steering down: the first peer's config, not nothing.
        $this->twoNodes = true;
        $this->accounts[$id]['steer_down'] = true;
        $files = $adapter->configFiles($id);
        $this->assertCount(1, $files);
        $this->assertStringContainsString('pub-node-a', $files[0]->contents);
    }

    public function test_a_five_gb_plan_reads_full_exactly_when_the_panel_cuts_it_off(): void
    {
        [$order] = $this->paidOrder(gb: 5);
        $account = app(ProvisioningService::class)->provision($order);
        $this->assertSame(5 * self::GB, $this->accounts[$account->external_id]['data_quota_bytes'], 'the panel holds exactly what was sold');

        $this->accounts[$account->external_id]['data_used_bytes'] = 5 * self::GB;
        (new SyncPanelAccountsJob($account->panel_id))->handle(app(PanelAdapterFactory::class));

        $usedGb = $account->fresh()->used_traffic_bytes / self::BOT_GB;
        $this->assertEqualsWithDelta(5.0, $usedGb, 0.0001, 'the bot\'s 100% is the panel\'s cut-off, not «4.66 of 5»');
    }

    public function test_the_secret_never_reaches_a_message_or_a_log(): void
    {
        Log::spy();
        $this->script[] = [500, ['error' => ['code' => 'internal_error', 'message' => 'boom']]];
        $this->script[] = [500, ['error' => ['code' => 'internal_error', 'message' => 'boom']]];
        $this->script[] = [500, ['error' => ['code' => 'internal_error', 'message' => 'boom']]];

        try {
            $this->adapter()->getAccount('0b8f0c7e-1111-4222-8333-444455556666');
        } catch (WgPanelRequestFailed $e) {
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
        }

        Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx) => ! str_contains(json_encode($ctx), self::SECRET))->once();
    }

    // ── a panel with the bot-facing additions ───────────────────────────

    public function test_new_panel_a_lost_answer_past_two_hundred_is_found_by_its_ref(): void
    {
        $this->newPanel = true;
        $adapter = $this->adapter();
        for ($i = 0; $i < 200; $i++) {
            $adapter->createAccount($this->spec(['reference' => "tg:1:{$i}", 'label' => "u{$i}"]));
        }
        $this->loseNextCreate = true;

        $r = $adapter->createAccount($this->spec());

        $this->assertCount(201, $this->accounts, 'adopted, not a second account');
        $this->assertSame('tg:42:7', $this->accounts[$r->externalId]['external_ref']);
    }

    public function test_new_panel_a_deleted_holder_of_the_ref_is_seen_and_stepped_over(): void
    {
        $this->newPanel = true;
        $adapter = $this->adapter();
        $old = $adapter->createAccount($this->spec())->externalId;
        $adapter->deleteAccount($old);

        $new = $adapter->createAccount($this->spec());

        $this->assertSame('tg:42:7#2', $this->accounts[$new->externalId]['external_ref']);
    }

    public function test_new_panel_a_bulk_read_pages_instead_of_reading_one_by_one(): void
    {
        $this->newPanel = true;
        $adapter = $this->adapter();
        for ($i = 0; $i < 201; $i++) {
            $adapter->createAccount($this->spec(['reference' => "tg:1:{$i}", 'label' => "u{$i}"]));
        }
        $newest = array_key_last($this->accounts);
        $gone = array_key_first($this->accounts);
        $adapter->deleteAccount($gone);
        $this->calls = [];

        $out = $adapter->getAccounts([$newest, $gone]);

        $this->assertSame([$newest], array_keys($out));
        $this->assertSame([], $adapter->unreadable(), 'a complete list makes absence an answer');
        $this->assertCount(2, $this->calls, 'two pages, no per-account reads');
    }

    public function test_new_panel_a_reset_zeroes_the_meter_without_raising_the_quota(): void
    {
        $this->newPanel = true;
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec(['dataLimitGb' => 5.0]))->externalId;
        $this->accounts[$id] = ['data_used_bytes' => 5 * self::GB, 'status' => 'suspended', 'suspend_reason' => 'quota_exceeded'] + $this->accounts[$id];

        $r = $adapter->resetTraffic($id);

        $this->assertSame(0, $r->usedTrafficBytes);
        $this->assertSame(5.0, $r->dataLimitGb);
        $this->assertSame(5 * self::GB, $this->accounts[$id]['data_quota_bytes'], 'a reseller\'s credit is not spent on bytes already used');
        $this->assertSame('active', $r->status, 'the panel lifted its own «out of data»');
    }

    public function test_new_panel_a_reseller_with_credit_resets_the_way_that_spends_it(): void
    {
        $this->newPanel = true;
        $this->resellerWithCredit = true;
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec(['dataLimitGb' => 5.0]))->externalId;
        $this->accounts[$id]['data_used_bytes'] = 3 * self::GB;

        $r = $adapter->resetTraffic($id);

        $this->assertSame(0, $r->usedTrafficBytes);
        $this->assertSame(5.0, $r->dataLimitGb);
        $this->assertSame(8 * self::GB, $this->accounts[$id]['data_quota_bytes'], 'the used 3 GB are charged to the credit');
    }

    public function test_new_panel_an_account_reset_the_old_way_is_cleaned_on_the_next_reset(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec(['dataLimitGb' => 5.0]))->externalId;
        $this->accounts[$id]['data_used_bytes'] = 3 * self::GB;
        $adapter->resetTraffic($id);   // old panel: offset in the label, quota 8
        $this->assertSame(8 * self::GB, $this->accounts[$id]['data_quota_bytes']);

        $this->newPanel = true;   // the panel is upgraded
        $r = $adapter->resetTraffic($id);

        $this->assertSame('ali_1', $this->accounts[$id]['label'], 'the offset tag is gone');
        $this->assertSame(5 * self::GB, $this->accounts[$id]['data_quota_bytes'], 'back to the cap sold');
        $this->assertSame(0, $r->usedTrafficBytes);
        $this->assertSame(5.0, $r->dataLimitGb);

        $this->accounts[$id]['data_used_bytes'] = 1 * self::GB;
        $this->assertSame(self::BOT_GB, $adapter->getAccount($id)->usedTrafficBytes, 'later bytes are counted in full');
    }

    public function test_new_panel_switching_on_a_service_out_of_data_is_explained(): void
    {
        $this->newPanel = true;
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec(['dataLimitGb' => 1.0]))->externalId;
        $this->accounts[$id] = ['data_used_bytes' => 1 * self::GB, 'status' => 'suspended', 'suspend_reason' => 'quota_exceeded'] + $this->accounts[$id];
        $this->assertSame('limited', $adapter->getAccount($id)->status);

        try {
            $adapter->setEnabled($id, true);
            $this->fail('the panel will not switch on a service with no data left');
        } catch (WgPanelRequestFailed $e) {
            $this->assertSame('quota_exhausted', $e->errorCode);
            $this->assertStringContainsString('حجم این سرویس تمام شده', (string) ProvisionErrorText::explain($e->getMessage()));
        }

        // More data, and it comes back — through the bot's own write, no separate «switch on».
        $this->assertSame('active', $adapter->addTraffic($id, 1)->status);
    }

    public function test_new_panel_limits_are_cleared_not_lifted_to_a_sentinel(): void
    {
        $this->newPanel = true;
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec(['dataLimitGb' => 5.0, 'ipLimit' => 2]))->externalId;

        $this->assertNull($adapter->setDataLimit($id, null)->dataLimitGb);
        $this->assertNull($this->accounts[$id]['data_quota_bytes']);
        $this->assertSame(0, $adapter->setIpLimit($id, 0)->ipLimit);
        $this->assertNull($this->accounts[$id]['device_limit']);
    }

    public function test_new_panel_online_comes_from_the_list_handshakes(): void
    {
        $this->newPanel = true;
        $adapter = $this->adapter();
        $now = $adapter->createAccount($this->spec())->externalId;
        $stale = $adapter->createAccount($this->spec(['reference' => 'tg:42:8', 'label' => 'b']))->externalId;
        $adapter->createAccount($this->spec(['reference' => 'tg:42:9', 'label' => 'c']));
        $this->accounts[$now]['handshake'] = now()->subMinute()->utc()->format('Y-m-d\TH:i:s\Z');
        $this->accounts[$stale]['handshake'] = now()->subHour()->utc()->format('Y-m-d\TH:i:s\Z');
        $this->calls = [];

        $this->assertSame([$now], $adapter->listOnline());
        $this->assertCount(1, $this->calls, 'one page, no device reads');
    }

    public function test_new_panel_a_renewal_keeps_the_quota_at_what_was_sold(): void
    {
        $this->newPanel = true;
        [$order, , $plan, $user] = $this->paidOrder(gb: 5);
        $account = app(ProvisioningService::class)->provision($order);
        $this->accounts[$account->external_id]['data_used_bytes'] = 3 * self::GB;

        $renew = Order::create([
            'tenant_id' => $order->tenant_id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);
        app(ProvisioningService::class)->renew($renew);

        $remote = $this->accounts[$account->external_id];
        $this->assertSame(5 * self::GB, $remote['data_quota_bytes']);
        $this->assertSame(0, $remote['data_used_bytes']);
        $this->assertStringNotContainsString('jj-reset', $remote['label']);
    }

    // ── the bot's own pipeline ──────────────────────────────────────────

    public function test_a_paid_order_becomes_a_wireguard_account_through_the_bot(): void
    {
        [$order, $tg] = $this->paidOrder(gb: 5);

        $account = app(ProvisioningService::class)->provision($order);

        $this->assertCount(1, $this->accounts);
        $remote = $this->accounts[$account->external_id];
        $this->assertSame("tg:{$tg}:{$order->id}", $remote['external_ref']);
        $this->assertSame(5 * self::GB, $remote['data_quota_bytes']);
        $this->assertStringContainsString((string) $tg, $remote['label'], 'the buyer note rides in the label');
        $this->assertSame('active', $account->status);
        $this->assertEqualsWithDelta(5.0, (float) $account->data_limit_gb, 0.001);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $account->expires_at->getTimestamp(), 120);
    }

    public function test_the_bot_adopts_its_own_create_when_the_answer_was_lost(): void
    {
        [$order] = $this->paidOrder();
        $this->loseNextCreate = true;

        $account = app(ProvisioningService::class)->provision($order);

        $this->assertCount(1, $this->accounts, 'one panel account for one order');
        $this->assertSame(array_key_first($this->accounts), $account->external_id);
    }

    public function test_a_renewal_resets_the_volume_and_moves_the_date(): void
    {
        [$order, , $plan, $user] = $this->paidOrder(gb: 5);
        $account = app(ProvisioningService::class)->provision($order);
        $this->accounts[$account->external_id]['data_used_bytes'] = 3 * self::GB;
        $account->update(['used_traffic_bytes' => 3 * self::GB, 'expires_at' => now()->addDays(2)]);

        $renew = Order::create([
            'tenant_id' => $order->tenant_id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);
        $renewed = app(ProvisioningService::class)->renew($renew);

        $remote = $this->accounts[$account->external_id];
        $this->assertSame(8 * self::GB, $remote['data_quota_bytes'], 'used 3 + a fresh 5');
        $this->assertStringContainsString('[jj-reset='.(3 * self::GB).']', $remote['label']);
        $this->assertEqualsWithDelta(5.0, (float) $renewed->data_limit_gb, 0.001);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), CarbonImmutable::parse($remote['expiry_at'])->getTimestamp(), 120);

        $read = $this->adapter($account->panel)->getAccount($account->external_id);
        $this->assertSame(0, $read->usedTrafficBytes, 'a fresh period');
        $this->assertSame(5.0, $read->dataLimitGb);
    }

    public function test_the_sync_reads_usage_back_into_the_bot(): void
    {
        [$order] = $this->paidOrder(gb: 5);
        $account = app(ProvisioningService::class)->provision($order);
        $this->accounts[$account->external_id]['data_used_bytes'] = 1_500_000_000;

        (new SyncPanelAccountsJob($account->panel_id))->handle(app(PanelAdapterFactory::class));

        $this->assertSame((int) round(1.5 * self::BOT_GB), (int) $account->fresh()->used_traffic_bytes, 'the bot\'s unit: 1.5 GB reads 1.5 GB');
        $this->assertSame('active', $account->fresh()->status);
    }

    /**
     * «فقط لینک اشتراک» still hands a WireGuard customer the .conf and its QR: the official app
     * cannot open a subscription link.
     */
    public function test_a_sublink_shop_still_delivers_the_conf_and_qr(): void
    {
        [$order, $tg] = $this->paidOrder();
        $order->tenant->update(['branding' => array_merge($order->tenant->branding ?? [], ['delivery_mode' => 'sublink'])]);
        $account = app(ProvisioningService::class)->provision($order);

        $bot = Nutgram::fake();
        $this->assertTrue(ConfigDelivery::send($bot, $tg, $account->fresh()));

        $sent = '';
        foreach ($bot->getRequestHistory() as $req) {
            if (isset($req['request'])) {
                $sent .= TelegramRequests::raw($req['request']);
            }
        }
        $this->assertMatchesRegularExpression('/filename="[A-Za-z0-9_=+.-]{1,15}\.conf"/', $sent);
        $this->assertStringContainsString('filename="wireguard-qr.png"', $sent);
    }

    public function test_the_key_id_cannot_be_swapped_on_a_panel_that_already_sells(): void
    {
        [$order] = $this->paidOrder();
        $panel = Panel::find($order->tenant->panels()->value('id'));
        BotUser::create(['tenant_id' => $panel->tenant_id, 'telegram_id' => 900, 'first_name' => 'Admin']);
        app(ProvisioningService::class)->provision($order);

        $this->botTap($panel->tenant, "peset:user:{$panel->id}");
        $bot = $this->botDispatch($panel->tenant, ['message' => [
            'message_id' => 2, 'date' => 1000, 'chat' => ['id' => 900, 'type' => 'private'],
            'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'], 'text' => 'wgk_other',
        ]]);

        $this->assertSame(self::KEY_ID, $panel->fresh()->username, 'a key that cannot see the services already sold');
        $sent = '';
        foreach ($bot->getRequestHistory() as $req) {
            if (isset($req['request'])) {
                $sent .= TelegramRequests::raw($req['request']);
            }
        }
        $this->assertStringContainsString('Key ID', $sent);

        // The Secret of the SAME key (a rotation) is still accepted.
        $this->botTap($panel->tenant, "peset:pass:{$panel->id}");
        $this->botType($panel->tenant, 'rotated-secret');
        $this->assertSame('rotated-secret', $panel->fresh()->password);
    }

    public function test_the_panel_card_calls_the_credentials_a_key(): void
    {
        $panel = $this->panel();
        $panel->tenant->update(['bot_token' => '1:WGCARD', 'bot_username' => 'wgcardbot', 'branding' => ['name' => 'Shop', 'admin_ids' => [900]]]);
        BotUser::create(['tenant_id' => $panel->tenant_id, 'telegram_id' => 900, 'first_name' => 'Admin']);

        $bot = $this->botDispatch($panel->tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => "apanel:{$panel->id}",
            'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => 900, 'type' => 'private']],
        ]]);

        $sent = '';
        foreach ($bot->getRequestHistory() as $req) {
            if (isset($req['request'])) {
                $sent .= TelegramRequests::raw($req['request']);
            }
        }
        $this->assertStringContainsString('Key ID: '.self::KEY_ID, $sent);
        $this->assertStringContainsString('peset:user:'.$panel->id, $sent);
        $this->assertStringNotContainsString(self::SECRET, $sent, 'the secret is never shown');
    }

    /** @return array{0: Order, 1: int, 2: Plan, 3: BotUser} */
    private function paidOrder(float $gb = 1): array
    {
        $panel = $this->panel();
        $tenant = $panel->tenant;
        $tenant->update(['bot_token' => '1:WGPIPE', 'bot_username' => 'wgpipebot', 'branding' => ['name' => 'Shop', 'admin_ids' => [900]]]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'WireGuard',
            'external_ref' => WgPanelAdapter::DEFAULT_LOCATION, 'protocol' => 'wireguard',
            'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'WG',
            'duration_days' => 30, 'data_limit_gb' => $gb, 'protocols' => ['wireguard'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);
        $tg = random_int(100000, 999999);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $tg, 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);

        return [$order, $tg, $plan, $user];
    }

    // ── the simulator ───────────────────────────────────────────────────

    private function handle(Request $r): mixed
    {
        $url = parse_url($r->url());
        $path = (string) ($url['path'] ?? '');
        $body = (string) $r->body();
        $this->calls[] = [
            'method' => $r->method(), 'path' => $path, 'query' => (string) ($url['query'] ?? ''), 'body' => $body,
            'host' => (string) ($url['host'] ?? ''), 'auth' => (string) ($r->header('Authorization')[0] ?? ''),
        ];

        if ($this->script !== []) {
            $next = array_shift($this->script);
            if ($next === 'drop') {
                throw new ConnectionException('cURL error 7: Failed to connect');
            }

            return Http::response($next[1], $next[0]);
        }

        // What the panel itself receives: a proxy in front strips any prefix (its routes are absolute),
        // and the signature is checked over that path (apikeyauth.go: r.URL.Path).
        $route = (string) preg_replace('~^/panel~', '', $path);
        $ts = $r->header('X-Timestamp')[0] ?? '';
        $expected = RequestSigner::signature(self::SECRET, $r->method(), $route, $ts, $body);
        if (($r->header('X-API-Key')[0] ?? '') !== self::KEY_ID || ! hash_equals($expected, $r->header('X-Signature')[0] ?? '')) {
            return $this->error(401, 'unauthorized');
        }
        if (abs((int) $ts - time()) > 300) {
            return $this->error(401, 'stale_timestamp');
        }

        $data = $body !== '' ? json_decode($body, true) : [];
        // Go decodes the body into a struct: an array is a malformed body.
        if ($body !== '' && (! is_array($data) || ($data !== [] && array_is_list($data)) || trim($body) === '[]')) {
            return $this->error(400, 'invalid_request');
        }

        if ($route === '/api/v1/accounts' && $r->method() === 'GET') {
            parse_str((string) ($url['query'] ?? ''), $q);
            if ($this->newPanel && ($q['external_ref'] ?? '') !== '') {
                $hit = array_values(array_filter($this->accounts, fn ($a) => $a['external_ref'] === $q['external_ref']));

                return Http::response(['accounts' => array_map(fn ($a) => $this->accountView($a), $hit)]);
            }
            // As store.ListAccounts: no deleted accounts, oldest first, LIMIT (and OFFSET, if it knows it).
            $live = array_values(array_filter($this->accounts, fn ($a) => $a['status'] !== 'deleted'));
            $offset = $this->newPanel ? (int) ($q['offset'] ?? 0) : 0;

            return Http::response(['accounts' => array_map(fn ($a) => $this->accountView($a), array_slice($live, $offset, (int) ($q['limit'] ?? 50)))]);
        }
        if ($route === '/api/v1/accounts' && $r->method() === 'POST') {
            foreach ($this->accounts as $a) {
                if ($a['external_ref'] === ($data['external_ref'] ?? null)) {
                    return $this->error(409, 'external_ref_taken');
                }
            }
            $id = (string) Str::uuid();
            $this->accounts[$id] = [
                'id' => $id, 'label' => $data['label'], 'external_ref' => $data['external_ref'] ?? null,
                'data_quota_bytes' => isset($data['data_quota_gb']) ? (int) round($data['data_quota_gb'] * self::GB) : null,
                'data_used_bytes' => 0, 'expiry_at' => $data['expiry_at'] ?? null, 'device_limit' => $data['device_limit'] ?? null,
                'status' => 'active', 'suspend_reason' => null, 'sub' => 'tok-'.$id,
            ];
            if ($this->loseNextCreate) {
                $this->loseNextCreate = false;

                return Http::response('bad gateway', 502);
            }
            if ($this->dropAfterCreate) {
                $this->dropAfterCreate = false;
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response($this->accountView($this->accounts[$id]), 201);
        }

        if (! preg_match('~^/api/v1/accounts/([0-9a-f-]{36})(/.*)?$~', $route, $m) || ! isset($this->accounts[$m[1]])) {
            return $this->error(404, 'account_not_found');
        }
        $id = $m[1];
        $a = &$this->accounts[$id];
        $tail = $m[2] ?? '';

        switch ($r->method().' '.$tail) {
            case 'GET ':
                break;
            case 'PATCH ':
                // COALESCE: null means «unchanged», exactly as the panel's UPDATE does. The clear flags
                // exist only on the new panel; the old one ignores unknown fields.
                foreach ($data as $k => $v) {
                    if ($k === 'clear_data_quota' || $k === 'clear_device_limit') {
                        if ($this->newPanel && $v === true) {
                            $a[$k === 'clear_data_quota' ? 'data_quota_bytes' : 'device_limit'] = null;
                        }

                        continue;
                    }
                    if ($v === null) {
                        continue;
                    }
                    match ($k) {
                        'data_quota_gb' => $a['data_quota_bytes'] = (int) round($v * self::GB),
                        default => $a[$k] = $v,
                    };
                }
                break;
            case 'DELETE ':
                $a['status'] = 'deleted';
                break;
            case 'POST /suspend':
                $a['status'] = 'suspended';
                $a['suspend_reason'] = $data['reason'] ?? 'manual';
                break;
            case 'POST /enable':
                // An account the panel's own admin suspended comes back only by an admin.
                if (! empty($a['by_admin'])) {
                    return $this->error(403, 'account_suspended_by_admin');
                }
                // The new panel enforces the cap, and will not switch on an account still over it.
                if ($this->newPanel && $a['suspend_reason'] === 'quota_exceeded' && $a['data_quota_bytes'] !== null && $a['data_used_bytes'] >= $a['data_quota_bytes']) {
                    return $this->error(409, 'quota_exhausted');
                }
                $a['status'] = 'active';
                $a['suspend_reason'] = null;
                break;
            case 'POST /renew':
                if (isset($data['add_quota_gb']) && $a['data_quota_bytes'] !== null) {
                    $a['data_quota_bytes'] += (int) round($data['add_quota_gb'] * self::GB);
                }
                if (isset($data['extend_days'])) {
                    $from = $a['expiry_at'] ? CarbonImmutable::parse($a['expiry_at']) : CarbonImmutable::now('UTC');
                    $a['expiry_at'] = $from->addDays($data['extend_days'])->utc()->format('Y-m-d\TH:i:s\Z');
                }
                if ($this->dropAfterRenew) {
                    $this->dropAfterRenew = false;
                    throw new ConnectionException('cURL error 28: Operation timed out');
                }
                break;
            case 'POST /subscription/rotate':
                $a['sub'] = 'tok-'.Str::random(8);
                break;
            case 'GET /steer':
                if (! empty($a['steer_down'])) {
                    return $this->error(500, 'internal_error');
                }

                return Http::response(['nodes' => [
                    ['node_id' => 'node-a', 'name' => 'DE-1', 'recommended' => false],
                    ['node_id' => 'node-b', 'name' => 'DE-2', 'recommended' => true],
                ]]);
            case 'GET /config':
                if (! empty($a['no_peers'])) {
                    return $this->error(409, 'no_peers');
                }
                parse_str((string) ($url['query'] ?? ''), $q);
                if ($this->twoNodes && ! isset($q['node_id'])) {
                    return $this->error(400, 'node_id_required');
                }

                return Http::response($this->configBody ?? $this->conf($id, $q['node_id'] ?? 'node-a'), 200, ['Content-Type' => 'text/plain']);
            case 'GET /devices':
                return Http::response(['devices' => [], 'active_devices' => 1, 'device_limit' => $a['device_limit'], 'device_limit_exceeded' => false]);
            case 'POST /reset-usage':
                if (! $this->newPanel) {
                    return Http::response('404 page not found', 404, ['Content-Type' => 'text/plain']);
                }
                if ($this->resellerWithCredit) {
                    return $this->error(403, 'reseller_reset_not_allowed');
                }
                $a['data_used_bytes'] = 0;
                if ($a['status'] === 'suspended' && $a['suspend_reason'] === 'quota_exceeded') {
                    $a['status'] = 'active';
                    $a['suspend_reason'] = null;
                }
                break;
            default:
                // Go's mux: a route it does not have is plain text, no error envelope.
                return Http::response('404 page not found', 404, ['Content-Type' => 'text/plain']);
        }

        return Http::response($this->accountView($a));
    }

    private function accountView(array $a): array
    {
        $peers = [['node_id' => 'node-a', 'node_name' => 'DE-1', 'assigned_ip' => '10.66.0.4']];
        if ($this->twoNodes) {
            $peers[] = ['node_id' => 'node-b', 'node_name' => 'DE-2', 'assigned_ip' => '10.67.0.4'];
        }

        return [
            'id' => $a['id'], 'owner' => self::KEY_ID, 'external_ref' => $a['external_ref'], 'label' => $a['label'],
            'public_key' => 'pk', 'peers' => $peers, 'data_quota_bytes' => $a['data_quota_bytes'],
            'data_used_bytes' => $a['data_used_bytes'], 'expiry_at' => $a['expiry_at'], 'device_limit' => $a['device_limit'],
            'subscription_path' => '/api/v1/sub/'.$a['sub'], 'subscription_url' => 'https://sub.test/api/v1/sub/'.$a['sub'],
            'status' => $a['status'], 'suspend_reason' => $a['suspend_reason'],
            'created_at' => '2026-10-29T00:00:00Z', 'updated_at' => '2026-10-29T00:00:00Z',
        ] + ($this->newPanel ? ['last_handshake_at' => $a['handshake'] ?? null] : []);
    }

    private function conf(string $id, string $node): string
    {
        return "[Interface]\nPrivateKey = priv-{$id}\nAddress = 10.66.0.4/32\nDNS = 10.66.0.1\n\n[Peer]\nPublicKey = pub-{$node}\nEndpoint = 91.108.151.102:51820\nAllowedIPs = 0.0.0.0/0\nPersistentKeepalive = 25\n";
    }

    private function error(int $status, string $code): mixed
    {
        return Http::response(['error' => ['code' => $code, 'message' => $code]], $status);
    }

    private function panel(array $over = []): Panel
    {
        $tenant = Tenant::create(['slug' => 'w'.Str::random(6), 'name' => 'W', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);

        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'wgpanel', 'name' => 'WG', 'base_url' => 'https://wg.test',
            'username' => self::KEY_ID, 'password' => self::SECRET, 'status' => 'active', 'audience' => 'all',
        ], $over));
    }

    private function adapter(?Panel $panel = null): WgPanelAdapter
    {
        $adapter = app(PanelAdapterFactory::class)->make($panel ?? $this->panel());
        $this->assertInstanceOf(WgPanelAdapter::class, $adapter);

        return $adapter;
    }

    private function spec(array $over = []): AccountSpec
    {
        $o = $over + [
            'label' => 'ali_1', 'dataLimitGb' => 1.0, 'expiresAt' => CarbonImmutable::now()->addMonth()->startOfSecond(),
            'ipLimit' => null, 'reference' => 'tg:42:7',
        ];

        return new AccountSpec(label: $o['label'], protocols: ['wireguard'], dataLimitGb: $o['dataLimitGb'], expiresAt: $o['expiresAt'],
            locationRef: WgPanelAdapter::DEFAULT_LOCATION, ipLimit: $o['ipLimit'], reference: $o['reference']);
    }

    private function botTap(Tenant $tenant, string $data): void
    {
        $this->botDispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => 900, 'type' => 'private']],
        ]]);
    }

    private function botType(Tenant $tenant, string $text): void
    {
        $this->botDispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000, 'chat' => ['id' => 900, 'type' => 'private'],
            'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'], 'text' => $text,
        ]]);
    }

    private function botDispatch(Tenant $tenant, array $payload): Nutgram
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class));

        return $bot;
    }
}
