<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\ProvisionAccountJob;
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
use App\Panels\WgPanel\RequestSigner;
use App\Panels\WgPanel\WgPanelAdapter;
use App\Panels\WgPanel\WgPanelErrors;
use App\Panels\WgPanel\WgPanelRequestFailed;
use App\Services\Provisioning\ProvisioningService;
use App\Support\ConfigDelivery;
use App\Support\ProvisionErrorText;
use App\Support\ServiceKeyboard;
use App\Support\TelegramSender;
use App\Support\WgSubscriptionPage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The «v3» WGPanel: rate limiting, keyset paging, the subscription page, «start on first use» and the
 * scheduled reset — each against a panel that has it AND one that does not (the production panel until
 * it is upgraded). A tiny simulator checks every signature the way the panel does.
 */
class WgPanelV3Test extends TestCase
{
    use RefreshDatabase;

    private const KEY_ID = 'wgk_v3';

    private const SECRET = 'sec-v3';

    /** @var list<array{method:string,path:string,query:string,body:string,ts:string,sig:string}> */
    private array $calls = [];

    /** Statuses answered before the simulator, in order: [status, body, headers]. */
    private array $script = [];

    /** @var array<string, array<string,mixed>> */
    private array $accounts = [];

    private bool $v3 = true;

    private bool $cursor = true;

    /** ok | forbidden | unsupported — how the panel answers the webhook routes. */
    private string $webhooks = 'ok';

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        Cache::flush();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-30 12:00:00', 'UTC'));
        Http::fake(fn (Request $r) => $this->handle($r));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ── rate limiting ───────────────────────────────────────────────────

    public function test_a_429_is_waited_out_and_retried_with_a_fresh_timestamp_and_signature(): void
    {
        $adapter = $this->adapter();
        $this->script = [[429, ['error' => ['code' => 'rate_limited', 'message' => 'slow']], ['Retry-After' => '3']]];

        // A relative write: only safe to repeat because a 429 means nothing ran.
        $id = $this->makeAcct();
        $adapter->renew($id, 1, 2);

        $posts = array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'POST'));
        $this->assertCount(2, $posts, 'the renew was sent again after the 429');
        $this->assertNotSame($posts[0]['ts'], $posts[1]['ts'], 'a fresh timestamp');
        $this->assertNotSame($posts[0]['sig'], $posts[1]['sig'], 'and so a fresh signature');
        $this->assertSame(RequestSigner::signature(self::SECRET, 'POST', $posts[1]['path'], $posts[1]['ts'], $posts[1]['body']), $posts[1]['sig']);
        Sleep::assertSlept(fn ($d) => (int) round($d->totalMilliseconds) === 3000);
    }

    public function test_retry_after_is_capped_and_the_attempts_are_few(): void
    {
        $adapter = $this->adapter();
        $this->script = array_fill(0, 10, [429, ['error' => ['code' => 'rate_limited', 'message' => 'slow']], ['Retry-After' => '120']]);

        try {
            $adapter->getAccount($this->makeAcct());
            $this->fail('a limit that never lifts must end in an error');
        } catch (WgPanelRequestFailed $e) {
            $this->assertSame('rate_limited', $e->errorCode);
            $this->assertStringContainsString('محدود', (string) $e->persian());
        }

        $this->assertCount(4, $this->calls, 'one try and three waits');
        Sleep::assertSlept(fn ($d) => (int) round($d->totalMilliseconds) === 10_000, 3);
    }

    public function test_a_429_without_retry_after_waits_a_second(): void
    {
        $this->script = [[429, ['error' => ['code' => 'rate_limited', 'message' => 'x']], []]];
        $this->adapter()->getAccount($this->makeAcct());

        Sleep::assertSlept(fn ($d) => (int) round($d->totalMilliseconds) === 1000, 1);
    }

    // ── cursor paging ───────────────────────────────────────────────────

    public function test_the_list_is_read_by_cursor_when_the_panel_has_one(): void
    {
        $ids = $this->makeAccts(450);
        $got = $this->adapter()->getAccounts($ids);

        $this->assertCount(450, $got);
        $queries = array_column(array_filter($this->calls, fn ($c) => $c['method'] === 'GET'), 'query');
        $this->assertSame('limit=200&cursor=', $queries[0]);
        $this->assertStringStartsWith('limit=200&cursor=c', $queries[1]);
        $this->assertCount(3, $queries);
    }

    public function test_a_panel_without_cursor_is_paged_by_offset_from_the_page_already_read(): void
    {
        $this->cursor = false;
        $ids = $this->makeAccts(450);

        $this->assertCount(450, $this->adapter()->getAccounts($ids));
        $queries = array_column(array_filter($this->calls, fn ($c) => $c['method'] === 'GET'), 'query');
        $this->assertSame(['limit=200&cursor=', 'limit=200&offset=200', 'limit=200&offset=400'], $queries);
    }

    public function test_an_invalid_cursor_restarts_from_the_beginning(): void
    {
        $ids = $this->makeAccts(250);
        // Page one, then the panel refuses the cursor it just handed out.
        $this->script = [];
        $this->failNextCursor = true;

        $this->assertCount(250, $this->adapter()->getAccounts($ids));
        $cursors = array_column(array_filter($this->calls, fn ($c) => $c['method'] === 'GET'), 'query');
        $this->assertSame('limit=200&cursor=', $cursors[0]);
        $this->assertSame('limit=200&cursor=', $cursors[2], 'paging began again with an empty cursor');
    }

    private bool $failNextCursor = false;

    // ── on hold ─────────────────────────────────────────────────────────

    public function test_a_held_sale_asks_the_panel_to_hold_and_sends_no_expiry(): void
    {
        $r = $this->adapter()->createAccount($this->spec(['holdDays' => 30, 'expiresAt' => null]));

        $body = json_decode(collect($this->calls)->firstWhere('method', 'POST')['body'], true);
        $this->assertTrue($body['on_hold']);
        $this->assertSame(30, $body['hold_duration_days']);
        $this->assertArrayNotHasKey('expiry_at', $body, 'the panel refuses a date beside on_hold');
        $this->assertTrue($r->notStarted);
        $this->assertSame(30, $r->holdDays);
        $this->assertNull($r->expiresAt);
        $this->assertSame('active', $r->status);
    }

    public function test_a_panel_that_ignores_on_hold_gets_a_plain_expiry_and_is_remembered(): void
    {
        $this->v3 = false;
        $adapter = $this->adapter();
        $this->assertFalse($adapter->knownWithoutHold(), 'asked once before it is known');
        $this->assertTrue($adapter->supportsDelayedStart(), 'an order is never refused over it');

        $r = $adapter->createAccount($this->spec(['holdDays' => 30, 'expiresAt' => null]));

        $this->assertFalse($r->notStarted);
        $this->assertSame(CarbonImmutable::now()->addDays(30)->getTimestamp(), $r->expiresAt?->getTimestamp(), 'the clock runs from now, as it did');
        $this->assertTrue($adapter->knownWithoutHold(), 'and the plan editor stops offering it');
        $this->assertTrue($adapter->supportsDelayedStart(), 'while an order for such a plan still goes through, on the plain expiry');

        $this->calls = [];
        $adapter->createAccount($this->spec(['holdDays' => 10, 'expiresAt' => null, 'reference' => 'tg:1:2']));
        $this->assertArrayNotHasKey('on_hold', json_decode($this->calls[0]['body'], true), 'a known-old panel is sent the date straight away');
        $this->assertArrayHasKey('expiry_at', json_decode($this->calls[0]['body'], true));
    }

    public function test_an_account_left_without_an_end_is_removed_when_the_fallback_write_fails(): void
    {
        $this->v3 = false;
        $this->failPatch = true;

        try {
            $this->adapter()->createAccount($this->spec(['holdDays' => 30, 'expiresAt' => null]));
            $this->fail('the create must fail loudly');
        } catch (WgPanelRequestFailed) {
        }

        $this->assertSame('deleted', array_values($this->accounts)[0]['status'], 'never an unlimited account left behind');
    }

    private bool $failPatch = false;

    /** The next create lands on the panel and its answer is lost on the way back. */
    private bool $loseNextCreate = false;

    /** Every cursor but the first is refused as `invalid_cursor`. */
    private bool $refuseCursors = false;

    /** The panel hands out the same `next_cursor` again. */
    private bool $stuckCursor = false;

    public function test_extending_a_held_account_lengthens_the_hold_and_does_not_start_it(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec(['holdDays' => 30, 'expiresAt' => null]))->externalId;

        $r = $adapter->extend($id, CarbonImmutable::now()->addDays(45));

        $this->assertTrue($r->notStarted);
        $this->assertSame(45, $r->holdDays);
        $patch = collect($this->calls)->last(fn ($c) => $c['method'] === 'PATCH');
        $this->assertSame(['hold_duration_days' => 45], json_decode($patch['body'], true));
    }

    public function test_seeing_on_hold_in_any_answer_marks_the_panel_as_v3(): void
    {
        $panel = $this->panel();
        $adapter = app(PanelAdapterFactory::class)->make($panel);
        $this->assertSame([], $adapter->supportedResetStrategies(), 'not promised before the panel has shown it can');

        $adapter->getAccount($this->makeAcct());

        $this->assertTrue($panel->fresh()->meta['wg_v3']);
        $this->assertSame(['day', 'week', 'month', 'year'], app(PanelAdapterFactory::class)->make($panel->fresh())->supportedResetStrategies());
    }

    // ── scheduled reset ─────────────────────────────────────────────────

    public function test_a_periodic_plan_sends_reset_strategy_on_a_v3_panel(): void
    {
        $panel = $this->panel(['meta' => ['wg_v3' => true]]);
        $adapter = app(PanelAdapterFactory::class)->make($panel);
        $adapter->createAccount($this->spec(['resetStrategy' => 'month']));

        $this->assertSame('month', json_decode(collect($this->calls)->firstWhere('method', 'POST')['body'], true)['reset_strategy']);

        $id = array_key_first($this->accounts);
        $adapter->setResetStrategy($id, null);
        $this->assertSame(['reset_strategy' => 'none'], json_decode(collect($this->calls)->last(fn ($c) => $c['method'] === 'PATCH')['body'], true));
    }

    public function test_an_old_panel_is_not_sent_a_reset_it_would_ignore(): void
    {
        $this->adapter()->createAccount($this->spec(['resetStrategy' => 'month']));

        $this->assertArrayNotHasKey('reset_strategy', json_decode(collect($this->calls)->firstWhere('method', 'POST')['body'], true));
    }

    // ── subscription page ───────────────────────────────────────────────

    public function test_the_subscription_link_is_the_absolute_url_else_the_panel_plus_the_path(): void
    {
        $adapter = $this->adapter();
        $id = $this->makeAcct(['subscription_url' => 'https://sub.example.com/api/v1/sub/tok1']);
        $this->assertSame('https://sub.example.com/api/v1/sub/tok1', $adapter->getAccount($id)->subscriptionUrl);

        $id2 = $this->makeAcct(['subscription_url' => null]);
        $this->assertSame('https://wg.test/api/v1/sub/tok-'.$id2, $adapter->getAccount($id2)->subscriptionUrl);
    }

    public function test_the_page_button_is_offered_only_for_a_v3_wgpanel_service_with_a_link(): void
    {
        $panel = $this->panel(['meta' => ['wg_v3' => true]]);
        $account = $this->account($panel, 'https://sub.example.com/api/v1/sub/tok1');

        $this->assertSame('https://sub.example.com/api/v1/sub/tok1', WgSubscriptionPage::url($account));
        $keyboard = json_encode(ServiceKeyboard::forAccount($account), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('"url":"https:\/\/sub.example.com\/api\/v1\/sub\/tok1"', $keyboard);
        $this->assertStringContainsString('📱 صفحه‌ی اشتراک', $keyboard);

        $old = $this->account($this->panel(), 'https://sub.example.com/api/v1/sub/tok1');
        $this->assertNull(WgSubscriptionPage::url($old), 'an older panel has no page behind that link');
        $this->assertStringNotContainsString('url', json_encode(ServiceKeyboard::forAccount($old)));

        $this->assertNull(WgSubscriptionPage::url($this->account($panel, null)), 'no path from the panel, no button');
        $this->assertNull(WgSubscriptionPage::url($this->account($panel, 'http://127.0.0.1:8080/api/v1/sub/t')), 'Telegram refuses a local button');
    }

    public function test_the_conf_and_its_qr_still_arrive_and_the_page_rides_on_the_qr_when_no_link_is_sent(): void
    {
        $panel = $this->panel(['meta' => ['wg_v3' => true]]);
        $panel->tenant->update(['bot_token' => '1:WGP', 'branding' => ['name' => 'Shop', 'delivery_mode' => 'configs']]);
        $account = $this->account($panel, 'https://wg.test/api/v1/sub/tok1', $this->makeAcct());

        $bot = Nutgram::fake();
        $this->assertTrue(ConfigDelivery::send($bot, 8400, $account->fresh()));

        $files = [];
        $buttons = [];
        foreach ($bot->getRequestHistory() as $req) {
            $raw = TelegramRequests::raw($req['request']);
            foreach (['ali_1.conf', 'seed.conf', 'wireguard-qr.png'] as $name) {
                if (str_contains($raw, 'filename="'.$name.'"')) {
                    $files[] = $name;
                }
            }
            if (str_contains($raw, 'filename="wireguard-qr.png"')) {
                foreach (TelegramRequests::decode($req['request'])['reply_markup']['inline_keyboard'] ?? [] as $row) {
                    foreach ($row as $b) {
                        $buttons[] = $b['url'] ?? null;
                    }
                }
            }
        }
        $this->assertContains('wireguard-qr.png', $files);
        $this->assertTrue(count(array_intersect($files, ['ali_1.conf', 'seed.conf'])) === 1, 'the .conf itself is still sent');
        $this->assertSame(['https://wg.test/api/v1/sub/tok1'], $buttons, 'one page button, on the QR');
    }

    // ── what the panel can do (wgpanel:smoke) ───────────────────────────

    public function test_the_feature_probe_reads_a_v3_panel(): void
    {
        $id = $this->makeAcct(['subscription_url' => 'https://sub.example.com/api/v1/sub/t']);

        $f = $this->adapter()->probeFeatures($id);

        $this->assertSame(['rate_limit_headers' => true, 'rate_limit' => 40, 'cursor' => true, 'subscription_path' => true, 'subscription_url' => true,
            'on_hold' => true, 'reset_strategy' => true, 'webhooks' => 'ok'], $f);
    }

    public function test_the_feature_probe_reads_the_panel_as_deployed_today_and_names_the_webhook_refusals(): void
    {
        $this->v3 = false;
        $this->cursor = false;
        $this->webhooks = 'unsupported';
        $id = $this->makeAcct();

        $f = $this->adapter()->probeFeatures($id);

        $this->assertFalse($f['cursor']);
        $this->assertFalse($f['on_hold']);
        $this->assertFalse($f['rate_limit_headers']);
        $this->assertTrue($f['subscription_path'], 'the path was already there');
        $this->assertSame('unsupported', $f['webhooks']);

        $this->webhooks = 'forbidden';
        $this->assertSame('forbidden', $this->adapter()->probeFeatures($id)['webhooks']);
    }

    // ── errors ──────────────────────────────────────────────────────────

    public function test_new_codes_and_v3_validation_messages_have_persian_sentences(): void
    {
        $this->assertNotNull(WgPanelErrors::persian('rate_limited'));
        $this->assertNotNull(WgPanelErrors::persian('invalid_cursor'));
        $this->assertStringContainsString('۳۶۵۰', (string) WgPanelErrors::persian('invalid_request', 'hold_duration_days must be between 1 and 3650'));
        $this->assertNull(WgPanelErrors::persian('invalid_request', 'label is required'));
    }

    public function test_validation_messages_for_on_hold_and_reset_and_a_stored_failure_read_the_same(): void
    {
        $this->assertStringContainsString('از لحظهٔ خرید', (string) WgPanelErrors::persian('invalid_request', 'expiry_at cannot be combined with on_hold: the expiry starts at the first connection'));
        $this->assertStringContainsString('ریست', (string) WgPanelErrors::persian('invalid_request', 'reset_strategy must be one of none, day, week, month, year'));
        $this->assertStringContainsString('۳۶۵۰', (string) ProvisionErrorText::explain('WGPanel createAccount failed (HTTP 400) [invalid_request]: hold_duration_days must be between 1 and 3650'));
    }

    // ── a lost answer ───────────────────────────────────────────────────

    public function test_a_lost_create_on_a_panel_that_ignores_on_hold_is_adopted_with_an_end_date(): void
    {
        $this->v3 = false;
        $this->loseNextCreate = true;
        $adapter = $this->adapter();

        $r = $adapter->createAccount($this->spec(['holdDays' => 30, 'expiresAt' => null]));

        $this->assertCount(1, $this->accounts, 'the earlier attempt was adopted, not made twice');
        $this->assertSame(CarbonImmutable::now()->addDays(30)->getTimestamp(), $r->expiresAt?->getTimestamp(), 'never an account with no end');
        $this->assertNotNull(array_values($this->accounts)[0]['expiry_at'], 'on the panel too');
        $this->assertTrue($adapter->knownWithoutHold());
    }

    public function test_a_lost_create_on_a_v3_panel_adopts_the_held_account_as_it_is(): void
    {
        $this->loseNextCreate = true;

        $r = $this->adapter()->createAccount($this->spec(['holdDays' => 30, 'expiresAt' => null]));

        $this->assertCount(1, $this->accounts);
        $this->assertTrue($r->notStarted);
        $this->assertSame(30, $r->holdDays);
        $this->assertSame([], array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'PATCH')), 'nothing to repair');
    }

    // ── extending a held account ────────────────────────────────────────

    public function test_extending_a_held_account_never_shortens_its_hold_and_writes_nothing_when_unchanged(): void
    {
        $adapter = $this->adapter();
        $id = $adapter->createAccount($this->spec(['holdDays' => 30, 'expiresAt' => null]))->externalId;
        $this->calls = [];

        $r = $adapter->extend($id, CarbonImmutable::now()->addDays(10));
        $adapter->extend($id, CarbonImmutable::now()->addDays(30));

        $this->assertTrue($r->notStarted);
        $this->assertSame(30, $r->holdDays, 'what the customer already holds is kept');
        $this->assertSame([], array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'PATCH')), 'and nothing is written');
        $this->assertNull($this->accounts[$id]['expiry_at'], 'its clock was not started');
    }

    public function test_extra_days_on_a_service_still_waiting_for_its_first_connection_keep_it_waiting(): void
    {
        [$account, $id] = $this->heldService();
        $order = Order::create(['tenant_id' => $account->tenant_id, 'bot_user_id' => $account->bot_user_id, 'type' => 'topup', 'status' => 'paid',
            'amount' => 0, 'currency' => 'IRT', 'meta' => ['account_id' => $account->id, 'add_days' => 5, 'bulk_gift' => true]]);

        $after = app(ProvisioningService::class)->addTime($order)->fresh();

        $this->assertSame(35, $this->accounts[$id]['hold_duration_days']);
        $this->assertTrue($this->accounts[$id]['on_hold'], 'the panel still waits for the first connection');
        $this->assertTrue($after->starts_on_first_use, 'and the bot says so, not a date that is not running');
        $this->assertNull($after->expires_at);
        $this->assertSame(35, (int) $after->hold_days);
    }

    public function test_the_customer_is_told_the_days_now_waiting_not_a_date_the_service_does_not_have(): void
    {
        [$account] = $this->heldService();
        $account->tenant->update(['bot_token' => '1:WGP']);
        $order = Order::create(['tenant_id' => $account->tenant_id, 'bot_user_id' => $account->bot_user_id, 'type' => 'topup', 'status' => 'paid',
            'amount' => 0, 'currency' => 'IRT', 'meta' => ['account_id' => $account->id, 'add_days' => 5, 'bulk_gift' => true]]);
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);
        TelegramSender::flushBots();

        try {
            (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));
        } finally {
            BotFactory::fakeUsing(null);
            TelegramSender::flushBots();
        }

        $texts = [];
        foreach ($bot->getRequestHistory() as $req) {
            if (isset($req['request']) && str_contains((string) $req['request']->getUri(), 'sendMessage')) {
                $texts[] = (string) (TelegramRequests::decode($req['request'])['text'] ?? '');
            }
        }
        $gift = array_values(array_filter($texts, fn ($t) => str_contains($t, 'زمان هدیه')));
        $this->assertCount(1, $gift);
        $this->assertStringContainsString('با اولین اتصال، ۳۵ روز آغاز می‌شود', $gift[0]);
        $this->assertStringNotContainsString('تاریخ انقضای جدید', $gift[0]);
    }

    public function test_renewing_a_service_still_waiting_for_its_first_connection_keeps_it_waiting(): void
    {
        [$account, $id] = $this->heldService();
        $order = Order::create(['tenant_id' => $account->tenant_id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => $account->order->plan_id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT', 'meta' => ['account_id' => $account->id]]);

        $after = app(ProvisioningService::class)->renew($order)->fresh();

        $this->assertTrue($this->accounts[$id]['on_hold']);
        $this->assertNull($this->accounts[$id]['expiry_at']);
        $this->assertTrue($after->starts_on_first_use);
        $this->assertNull($after->expires_at, 'no date the panel does not have');
        $this->assertSame('active', $after->status);
    }

    // ── paging edge cases ───────────────────────────────────────────────

    public function test_a_cursor_that_does_not_move_ends_the_walk_instead_of_looping(): void
    {
        $this->stuckCursor = true;
        $ids = $this->makeAccts(450);

        $this->assertCount(450, $this->adapter()->getAccounts($ids), 'what the walk missed is read one by one');
        $lists = array_filter($this->calls, fn ($c) => $c['method'] === 'GET' && $c['path'] === '/api/v1/accounts');
        $this->assertCount(2, $lists, 'the repeated cursor is not followed');
    }

    public function test_a_panel_that_keeps_refusing_its_cursor_is_read_by_offset(): void
    {
        $this->refuseCursors = true;
        $ids = $this->makeAccts(250);

        $this->assertCount(250, $this->adapter()->getAccounts($ids));
        $queries = array_column(array_filter($this->calls, fn ($c) => $c['method'] === 'GET'), 'query');
        $this->assertCount(3, array_filter($queries, fn ($q) => $q === 'limit=200&cursor='), 'begun again twice, then given up');
        $this->assertContains('limit=200&offset=200', $queries);
    }

    public function test_back_to_back_requests_are_spaced_but_a_lone_one_is_not_delayed(): void
    {
        $adapter = $this->adapter();
        $id = $this->makeAcct();

        $adapter->getAccount($id);
        Sleep::assertNeverSlept();

        // The next request of a loop, the instant after the last one.
        (new \ReflectionProperty(WgPanelAdapter::class, 'lastRequestAt'))->setValue($adapter, microtime(true));
        $adapter->getAccount($id);
        Sleep::assertSlept(fn ($d) => $d->totalMilliseconds > 0 && $d->totalMilliseconds <= 60, 1);
    }

    public function test_learning_the_version_does_not_erase_a_webhook_stored_after_the_adapter_was_built(): void
    {
        $panel = $this->panel();
        $adapter = app(PanelAdapterFactory::class)->make($panel);   // a sync's copy of the row…
        $hook = ['id' => (string) Str::uuid(), 'secret' => Crypt::encryptString('whsec_x'), 'url' => 'https://bot.example.com/x', 'at' => now()->toIso8601String()];
        Panel::find($panel->id)->forceFill(['meta' => ['wg_webhook_status' => 'ok', 'wg_webhook' => $hook]])->save();   // …and a registration since

        $adapter->getAccount($this->makeAcct());   // the first answer with `on_hold` in it

        $meta = $panel->fresh()->meta;
        $this->assertTrue($meta['wg_v3']);
        $this->assertSame($hook['id'], $meta['wg_webhook']['id'] ?? null, 'the webhook registered meanwhile is kept');
        $this->assertSame('ok', $meta['wg_webhook_status'] ?? null);
    }

    // ── the plan editor ─────────────────────────────────────────────────

    public function test_the_plan_editor_refuses_first_use_on_a_panel_that_has_shown_it_ignores_it(): void
    {
        $this->v3 = false;
        $panel = $this->panel();
        $panel->tenant->update(['bot_token' => '1:WGP', 'branding' => ['name' => 'Shop', 'admin_ids' => [900]]]);
        $plan = $this->plan($panel);
        app(PanelAdapterFactory::class)->make($panel)->createAccount($this->spec(['holdDays' => 30, 'expiresAt' => null]));

        $answer = $this->answerOf($this->tapAs($panel->tenant, "planhold:{$plan->id}"));

        $this->assertFalse((bool) $plan->fresh()->start_on_first_use);
        $this->assertStringContainsString('«WG» نمی‌تواند', $answer);
    }

    public function test_the_plan_editor_offers_first_use_on_a_v3_panel(): void
    {
        $panel = $this->panel(['meta' => ['wg_v3' => true]]);
        $panel->tenant->update(['bot_token' => '1:WGP', 'branding' => ['name' => 'Shop', 'admin_ids' => [900]]]);
        $plan = $this->plan($panel);

        $this->tapAs($panel->tenant, "planhold:{$plan->id}");

        $this->assertTrue((bool) $plan->fresh()->start_on_first_use);
    }

    // ── delivery ────────────────────────────────────────────────────────

    public function test_with_the_link_and_the_files_both_sent_the_page_rides_on_the_link_only(): void
    {
        $panel = $this->panel(['meta' => ['wg_v3' => true]]);
        $panel->tenant->update(['bot_token' => '1:WGP', 'branding' => ['name' => 'Shop', 'delivery_mode' => 'both']]);
        $page = 'https://wg.test/api/v1/sub/tok1';
        $account = $this->account($panel, $page, $this->makeAcct());

        $bot = Nutgram::fake();
        $this->assertTrue(ConfigDelivery::send($bot, 8400, $account->fresh()));

        $onQr = $onOther = 0;
        $qrSent = false;
        foreach ($bot->getRequestHistory() as $req) {
            $isQr = str_contains(TelegramRequests::raw($req['request']), 'filename="wireguard-qr.png"');
            $qrSent = $qrSent || $isQr;
            foreach (TelegramRequests::decode($req['request'])['reply_markup']['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $b) {
                    if (($b['url'] ?? null) === $page && ($b['text'] ?? null) === WgSubscriptionPage::LABEL) {
                        $isQr ? $onQr++ : $onOther++;
                    }
                }
            }
        }
        $this->assertTrue($qrSent, 'the .conf QR still goes out');
        $this->assertSame(0, $onQr, 'not on the QR…');
        $this->assertSame(1, $onOther, '…but once, with the link');
    }

    // ── simulator ───────────────────────────────────────────────────────

    private function handle(Request $r): mixed
    {
        $url = parse_url($r->url());
        $path = (string) ($url['path'] ?? '');
        $body = (string) $r->body();
        $ts = $r->header('X-Timestamp')[0] ?? '';
        $this->calls[] = ['method' => $r->method(), 'path' => $path, 'query' => (string) ($url['query'] ?? ''), 'body' => $body,
            'ts' => $ts, 'sig' => $r->header('X-Signature')[0] ?? ''];

        if ($this->script !== []) {
            [$status, $json, $headers] = array_shift($this->script);
            // Time moves while the bot waits, which is what makes a retried timestamp differ.
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(5));

            return Http::response($json, $status, $headers);
        }

        $expected = RequestSigner::signature(self::SECRET, $r->method(), $path, $ts, $body);
        if (($r->header('X-API-Key')[0] ?? '') !== self::KEY_ID || ! hash_equals($expected, $r->header('X-Signature')[0] ?? '')) {
            return $this->error(401, 'unauthorized');
        }

        $data = $body !== '' ? (json_decode($body, true) ?: []) : [];
        parse_str((string) ($url['query'] ?? ''), $q);

        if ($path === '/api/v1/webhooks' && $r->method() === 'GET') {
            return match ($this->webhooks) {
                'forbidden' => $this->error(403, 'forbidden', 'missing permission webhooks'),
                'unsupported' => Http::response('404 page not found', 404, ['Content-Type' => 'text/plain']),
                default => Http::response(['items' => []]),
            };
        }

        if ($path === '/api/v1/accounts' && $r->method() === 'GET') {
            $live = array_values(array_filter($this->accounts, fn ($a) => $a['status'] !== 'deleted'));
            if (array_key_exists('cursor', $q) && $this->cursor) {
                if ($this->failNextCursor && ($q['cursor'] ?? '') !== '') {
                    $this->failNextCursor = false;

                    return $this->error(400, 'invalid_cursor');
                }
                if ($this->refuseCursors && ($q['cursor'] ?? '') !== '') {
                    return $this->error(400, 'invalid_cursor');
                }
                $from = ($q['cursor'] ?? '') === '' ? 0 : (int) substr($q['cursor'], 1);
                $limit = (int) $q['limit'];
                $page = array_slice($live, $from, $limit);
                $next = $from + $limit < count($live) ? 'c'.($this->stuckCursor ? $limit : $from + $limit) : null;

                return Http::response(['accounts' => array_map(fn ($a) => $this->accountView($a), $page), 'next_cursor' => $next], 200, $this->v3 ? ['X-RateLimit-Limit' => '40', 'X-RateLimit-Remaining' => '39'] : []);
            }
            $offset = isset($q['offset']) ? (int) $q['offset'] : 0;

            return Http::response(['accounts' => array_map(fn ($a) => $this->accountView($a), array_slice($live, $offset, (int) ($q['limit'] ?? 50)))]);
        }

        if ($path === '/api/v1/accounts' && $r->method() === 'POST') {
            $onHold = $this->v3 && ($data['on_hold'] ?? false) === true;
            if ($onHold && isset($data['expiry_at'])) {
                return $this->error(400, 'invalid_request', 'expiry_at cannot be combined with on_hold: the expiry starts at the first connection');
            }
            // A ref is the panel's for ever, deleted accounts included.
            if (isset($data['external_ref']) && in_array($data['external_ref'], array_column($this->accounts, 'external_ref'), true)) {
                return $this->error(409, 'external_ref_taken');
            }
            $id = (string) Str::uuid();
            $this->accounts[$id] = [
                'id' => $id, 'label' => $data['label'], 'external_ref' => $data['external_ref'] ?? null, 'data_quota_bytes' => null,
                'data_used_bytes' => 0, 'expiry_at' => $data['expiry_at'] ?? null, 'status' => 'active', 'suspend_reason' => null,
                'on_hold' => $onHold, 'hold_duration_days' => $onHold ? $data['hold_duration_days'] : null,
                'reset_strategy' => $this->v3 ? ($data['reset_strategy'] ?? 'none') : null, 'subscription_url' => null,
            ];
            // The account is made and the answer never reaches the bot.
            if ($this->loseNextCreate) {
                $this->loseNextCreate = false;

                return Http::response('bad gateway', 502);
            }

            return Http::response($this->accountView($this->accounts[$id]), 201);
        }

        if (! preg_match('~^/api/v1/accounts/([0-9a-f-]{36})(/.*)?$~', $path, $m) || ! isset($this->accounts[$m[1]])) {
            return $this->error(404, 'account_not_found');
        }
        $a = &$this->accounts[$m[1]];
        switch ($r->method().' '.($m[2] ?? '')) {
            case 'GET ':
                break;
            case 'PATCH ':
                if ($this->failPatch) {
                    return $this->error(500, 'internal_error');
                }
                foreach ($data as $k => $v) {
                    $a[$k] = $v;
                }
                if (isset($data['hold_duration_days'])) {
                    $a['on_hold'] = true;
                }
                break;
            case 'POST /reset-usage':
                $a['data_used_bytes'] = 0;
                break;
            case 'POST /renew':
                if (isset($data['extend_days'])) {
                    $a['expiry_at'] = CarbonImmutable::now()->addDays($data['extend_days'])->utc()->format('Y-m-d\TH:i:s\Z');
                }
                break;
            case 'DELETE ':
                $a['status'] = 'deleted';
                break;
            case 'GET /config':
                return Http::response("[Interface]\nPrivateKey = x\n[Peer]\nPublicKey = y\nEndpoint = 1.2.3.4:51820\n", 200, ['Content-Type' => 'text/plain']);
            default:
                return Http::response('404 page not found', 404);
        }

        return Http::response($this->accountView($a));
    }

    private function accountView(array $a): array
    {
        $out = [
            'id' => $a['id'], 'external_ref' => $a['external_ref'], 'label' => $a['label'], 'peers' => [],
            'data_quota_bytes' => $a['data_quota_bytes'], 'data_used_bytes' => $a['data_used_bytes'], 'expiry_at' => $a['expiry_at'],
            'device_limit' => null, 'status' => $a['status'], 'suspend_reason' => $a['suspend_reason'],
            'subscription_path' => '/api/v1/sub/tok-'.$a['id'], 'subscription_url' => $a['subscription_url'],
        ];
        if ($this->v3) {
            $out += ['on_hold' => $a['on_hold'], 'hold_duration_days' => $a['hold_duration_days'], 'hold_deadline_at' => null,
                'activated_at' => null, 'reset_strategy' => $a['reset_strategy'], 'next_reset_at' => null, 'last_reset_at' => null];
        }

        return $out;
    }

    private function error(int $status, string $code, string $message = 'x'): mixed
    {
        return Http::response(['error' => ['code' => $code, 'message' => $message]], $status);
    }

    private function makeAcct(array $over = []): string
    {
        $id = (string) Str::uuid();
        $this->accounts[$id] = $over + [
            'id' => $id, 'label' => 'seed', 'external_ref' => null, 'data_quota_bytes' => 5_000_000_000, 'data_used_bytes' => 0,
            'expiry_at' => '2026-12-01T00:00:00Z', 'status' => 'active', 'suspend_reason' => null, 'on_hold' => false,
            'hold_duration_days' => null, 'reset_strategy' => 'none', 'subscription_url' => null,
        ];

        return $id;
    }

    /** @return list<string> */
    private function makeAccts(int $n): array
    {
        return array_map(fn () => $this->makeAcct(), range(1, $n));
    }

    private function account(Panel $panel, ?string $sub, ?string $externalId = null): Account
    {
        $user = BotUser::firstOrCreate(['tenant_id' => $panel->tenant_id, 'telegram_id' => 8400], ['first_name' => 'C']);
        $order = Order::create(['tenant_id' => $panel->tenant_id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => []]);

        return Account::create([
            'tenant_id' => $panel->tenant_id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => $externalId ?? (string) Str::uuid(), 'subscription_url' => $sub, 'configs' => [],
            'data_limit_gb' => 1, 'expires_at' => now()->addMonth(), 'status' => 'active',
        ]);
    }

    private function panel(array $over = []): Panel
    {
        $tenant = Tenant::create(['slug' => 'w'.Str::random(6), 'name' => 'W', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);

        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'wgpanel', 'name' => 'WG', 'base_url' => 'https://wg.test',
            'username' => self::KEY_ID, 'password' => self::SECRET, 'status' => 'active', 'audience' => 'all',
        ], $over));
    }

    private function plan(Panel $panel, array $over = []): Plan
    {
        $location = Location::create(['tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => WgPanelAdapter::DEFAULT_LOCATION, 'protocol' => 'wireguard', 'sale_enabled' => true]);
        $category = Category::create(['tenant_id' => $panel->tenant_id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create(array_merge(['tenant_id' => $panel->tenant_id, 'category_id' => $category->id, 'name' => '30d',
            'duration_days' => 30, 'data_limit_gb' => 1, 'protocols' => ['wireguard'], 'price_retail' => 100000,
            'visibility' => 'public', 'is_active' => true], $over));
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);

        return $plan;
    }

    /**
     * A service sold to start on its first connection, on a v3 panel that is holding it for 30 days.
     *
     * @return array{0: Account, 1: string} the bot's row and the panel's account id
     */
    private function heldService(): array
    {
        $panel = $this->panel(['meta' => ['wg_v3' => true]]);
        $plan = $this->plan($panel, ['start_on_first_use' => true]);
        $id = app(PanelAdapterFactory::class)->make($panel)->createAccount($this->spec(['holdDays' => 30, 'expiresAt' => null]))->externalId;
        $account = $this->account($panel, null, $id);
        $account->order->update(['plan_id' => $plan->id]);
        $account->update(['starts_on_first_use' => true, 'hold_days' => 30, 'expires_at' => null]);

        return [$account->fresh(), $id];
    }

    private function tapAs(Tenant $tenant, string $data): Nutgram
    {
        BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => 900], ['first_name' => 'Admin']);
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => 900, 'type' => 'private']],
        ]], Update::class));

        return $bot;
    }

    /** The text of the first callback answer the bot gave. */
    private function answerOf(Nutgram $bot): string
    {
        foreach ($bot->getRequestHistory() as $req) {
            if (isset($req['request']) && str_contains((string) $req['request']->getUri(), 'answerCallbackQuery')) {
                return (string) (TelegramRequests::decode($req['request'])['text'] ?? '');
            }
        }

        return '';
    }

    private function adapter(): WgPanelAdapter
    {
        $adapter = app(PanelAdapterFactory::class)->make($this->panel());
        $this->assertInstanceOf(WgPanelAdapter::class, $adapter);

        return $adapter;
    }

    private function spec(array $over = []): AccountSpec
    {
        $o = $over + ['holdDays' => null, 'expiresAt' => CarbonImmutable::now()->addMonth(), 'resetStrategy' => null, 'reference' => 'tg:42:7'];

        return new AccountSpec(label: 'ali_1', protocols: ['wireguard'], dataLimitGb: 1.0, expiresAt: $o['expiresAt'],
            locationRef: WgPanelAdapter::DEFAULT_LOCATION, holdDays: $o['holdDays'], resetStrategy: $o['resetStrategy'], reference: $o['reference']);
    }
}
