<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use App\Support\AdminPanelScope;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The seller's numbers and people in the mini app: stats, servers, customers (and the wallet), deliveries.
 *
 * The same four callers as the other staff suites — a customer, an admin of another shop, a helper
 * whose scopes were narrowed, and the full admin — with the scope each bot screen asks: `stats`,
 * `panels`, owner + `users`, and `tickets`-or-`catalog`. A refusal is only proven when nothing moved,
 * so the wallet and delivery tests assert the rows afterwards, not the status code alone.
 */
class MiniAppStaffOpsApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:STAFF_O';

    private const OTHER_TOKEN = '654321:STAFF_P';

    private const ADMIN = 999;

    /** Holds `stats` and `panels` only. */
    private const ANALYST = 996;

    /** Holds `tickets` only — which opens the delivery queue, and nothing else here. */
    private const SUPPORT = 998;

    /** Holds `finance` only. */
    private const FINANCE = 997;

    private const CUSTOMER = 4242;

    private Tenant $tenant;

    private Tenant $other;

    private Nutgram $fake;

    /** @var array<int, BotUser> */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
        TelegramSender::flushBots();

        $this->tenant = Tenant::create([
            'slug' => 'so', 'name' => 'SO', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'sobot', 'created_at' => now()->subDays(40),
            'branding' => [
                'admin_ids' => [self::ADMIN, self::ANALYST, self::SUPPORT, self::FINANCE],
                'admin_scopes' => [
                    (string) self::ANALYST => ['stats', 'panels'],
                    (string) self::SUPPORT => ['tickets'],
                    (string) self::FINANCE => ['finance'],
                ],
            ],
            'switches' => ['virtual_services' => true],
        ]);
        $this->other = Tenant::create([
            'slug' => 'sp', 'name' => 'SP', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::OTHER_TOKEN, 'bot_username' => 'spbot', 'branding' => ['admin_ids' => [777]],
        ]);
        foreach ([self::ADMIN, self::ANALYST, self::SUPPORT, self::FINANCE, self::CUSTOMER] as $id) {
            $this->people[$id] = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => $id, 'first_name' => "U{$id}"]);
        }
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function initData(int $telegramId, string $token = self::TOKEN): string
    {
        $params = ['auth_date' => (string) time(), 'query_id' => 'AAso', 'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE)];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', $token, 'WebAppData', true));

        return http_build_query($params);
    }

    private function api(string $path, array $body = [], int $as = self::ADMIN, string $slug = 'so', string $token = self::TOKEN)
    {
        return $this->postJson("/app/{$slug}/api/{$path}", ['initData' => $this->initData($as, $token)] + $body);
    }

    private function wallet(?BotUser $u = null): int
    {
        return (int) ($u ?? $this->people[self::CUSTOMER])->fresh()->wallet_balance;
    }

    /** @return list<string> */
    private function sentTo(int $chatId): array
    {
        $texts = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            if (! isset($r['request'])) {
                continue;
            }
            $uri = (string) $r['request']->getUri();
            if (! str_contains($uri, 'sendMessage') && ! str_contains($uri, 'sendDocument')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            if ((string) ($body['chat_id'] ?? '') === (string) $chatId) {
                $texts[] = (string) ($body['text'] ?? $body['caption'] ?? '');
            }
        }

        return $texts;
    }

    // ── every endpoint refuses outsiders ────────────────────────────────

    /** @return array<string, array{0: string, 1: ?int}> endpoint => the one helper that holds its scope */
    public static function endpoints(): array
    {
        return [
            'stats' => ['staffStats', self::ANALYST], 'panels' => ['staffPanels', self::ANALYST],
            'search' => ['staffCustomerSearch', null], 'file' => ['staffCustomer', null], 'ledger' => ['staffCustomerLedger', null],
            'adjust' => ['staffWalletAdjust', null],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_a_customer_an_outside_admin_and_a_helper_without_the_scope_are_refused(string $endpoint, ?int $holder): void
    {
        $body = ['id' => $this->people[self::CUSTOMER]->id, 'q' => 'U', 'amount' => '1000', 'reason' => 'x', 'key' => 'key-0000001', 'text' => 'x'];

        $this->api($endpoint, $body, as: self::CUSTOMER)->assertForbidden();
        $this->api($endpoint, $body, as: 777, token: self::OTHER_TOKEN)->assertUnauthorized();
        // A helper holding a DIFFERENT scope is refused with the section named.
        $wrong = $holder === self::ANALYST ? self::FINANCE : ($holder === self::SUPPORT ? self::ANALYST : self::SUPPORT);
        $this->api($endpoint, $body, as: $wrong)->assertForbidden()->assertJsonPath('code', 'scope');

        $this->assertSame(0, $this->wallet());
        $this->assertSame(0, WalletTransaction::count());
    }

    // ── A4: stats ───────────────────────────────────────────────────────

    private function sale(int $amount, string $when = 'now', ?Plan $plan = null): Order
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->people[self::CUSTOMER]->id, 'plan_id' => $plan?->id,
            'type' => 'new', 'status' => 'active', 'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
        ]);
        $at = $when === 'yesterday' ? now()->subDay()->setTime(12, 0) : now();
        $order->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

        return $order;
    }

    public function test_stats_report_today_yesterday_and_the_breakdowns(): void
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create(['tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'پلن ویژه', 'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'], 'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true]);
        $this->sale(70000, plan: $plan);
        $this->sale(30000, plan: $plan);
        $this->sale(50000, 'yesterday');

        $json = $this->api('staffStats', as: self::ANALYST)->assertOk()->json();

        $this->assertSame(2, $json['today']['count']);
        $this->assertSame(100000, $json['today']['revenue']);
        $this->assertSame(1, $json['yesterday']['count']);
        $this->assertSame(50000, $json['yesterday']['revenue']);
        $this->assertSame(3, $json['last30']['count']);
        $this->assertSame(150000, $json['all']['revenue']);
        $this->assertGreaterThan(1.0, $json['vsAverage']['today']);
        $this->assertSame(['پلن ویژه'], array_column($json['byPlan'], 'label'));
        $this->assertSame(100000, $json['byPlan'][0]['revenue']);
        $this->assertSame(30, $json['days']);
        $this->assertSame(7, $this->api('staffStats', ['days' => '۷'])->json('days'));
        // The breakdowns follow the period the screen is on.
        $of = fn (string $period): int => (int) array_sum(array_column($this->api('staffStats', ['period' => $period], self::ANALYST)->json('bySource'), 'revenue'));
        $this->assertSame([100000, 50000, 150000], [$of('today'), $of('yesterday'), $of('last7')]);
        $this->assertSame([], $this->api('staffStats', ['period' => 'yesterday'], self::ANALYST)->json('byPlan'));
        $this->assertSame(30, $this->api('staffStats', ['days' => 5])->json('days'));
    }

    public function test_stats_never_count_another_shops_sales(): void
    {
        $theirs = BotUser::create(['tenant_id' => $this->other->id, 'telegram_id' => 5555]);
        Order::create(['tenant_id' => $this->other->id, 'bot_user_id' => $theirs->id, 'type' => 'new', 'status' => 'active', 'amount' => 999999, 'currency' => 'IRT', 'meta' => []]);

        $this->api('staffStats')->assertOk()->assertJsonPath('all.count', 0)->assertJsonPath('all.revenue', 0);
    }

    // ── A7: panels ──────────────────────────────────────────────────────

    public function test_panels_list_trouble_first_without_addresses_or_tokens(): void
    {
        $up = Panel::create(['tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'آلمان', 'base_url' => 'http://secret-host.test', 'token' => 'SUPERSECRET', 'status' => 'active', 'audience' => 'all', 'health' => ['reachable' => true, 'latencyMs' => 42], 'last_health_at' => now()]);
        $down = Panel::create(['tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'هلند', 'base_url' => 'http://other-secret.test', 'token' => 'SUPERSECRET2', 'status' => 'unreachable', 'audience' => 'all']);
        Account::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $this->people[self::CUSTOMER]->id, 'panel_id' => $up->id, 'order_id' => $this->sale(1)->id, 'external_id' => 'a1', 'status' => 'active']);

        $json = $this->api('staffPanels', as: self::ANALYST)->assertOk()->json();

        $this->assertSame(1, $json['down']);
        $this->assertSame([$down->id, $up->id], array_column($json['panels'], 'id'));
        $this->assertTrue($json['panels'][0]['down']);
        $this->assertSame('down', $json['panels'][0]['health']);
        $this->assertSame('up', $json['panels'][1]['health']);
        $this->assertSame(42, $json['panels'][1]['latencyMs']);
        $this->assertSame(1, $json['panels'][1]['activeServices']);
        $raw = json_encode($json);
        foreach (['SUPERSECRET', 'secret-host', 'other-secret', 'base_url', 'token'] as $leak) {
            $this->assertStringNotContainsString($leak, $raw);
        }
    }

    public function test_panels_of_another_shop_are_not_listed(): void
    {
        Panel::create(['tenant_id' => $this->other->id, 'type' => '3x-ui', 'name' => 'Theirs', 'base_url' => 'http://t.test', 'token' => 't', 'status' => 'unreachable', 'audience' => 'all']);

        $this->api('staffPanels')->assertOk()->assertJsonPath('total', 0)->assertJsonPath('down', 0);
    }

    public function test_an_admin_limited_to_some_panels_sees_only_those_servers_and_counts(): void
    {
        $mine = Panel::create(['tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'Mine', 'base_url' => 'http://a.test', 'token' => 'a', 'status' => 'active', 'audience' => 'all']);
        $hidden = Panel::create(['tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'Hidden-Other', 'base_url' => 'http://b.test', 'token' => 'b', 'status' => 'unreachable', 'audience' => 'all']);
        AdminPanelScope::set($this->tenant, self::ANALYST, [$mine->id]);

        $json = $this->api('staffPanels', as: self::ANALYST)->assertOk()->json();
        $this->assertSame([$mine->id], array_column($json['panels'], 'id'));
        $this->assertSame(0, $json['down']);
        $this->assertSame(1, $json['total']);
        $this->assertStringNotContainsString('Hidden-Other', json_encode($json));

        // A full admin still sees every server of the shop.
        $full = $this->api('staffPanels')->assertOk()->json();
        $this->assertSame([$hidden->id, $mine->id], array_column($full['panels'], 'id'));
        $this->assertSame(1, $full['down']);
    }

    // ── A6: customers ───────────────────────────────────────────────────

    public function test_search_finds_a_customer_by_id_username_phone_name_and_tracking_code(): void
    {
        $ali = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 5550001, 'first_name' => 'Alireza', 'username' => 'ali_r', 'phone' => '09121234567']);
        $order = Order::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $ali->id, 'type' => 'new', 'status' => 'active', 'amount' => 1, 'currency' => 'IRT', 'meta' => [], 'tracking_number' => 'AB12CD34']);

        foreach (['5550001', '۵۵۵۰۰۰۱', '@ali_r', 'ali_r', '09121234567', '+989121234567', 'Alireza', 'ab12cd34'] as $q) {
            $json = $this->api('staffCustomerSearch', ['q' => $q])->assertOk()->json();
            $this->assertContains($ali->id, array_column($json['customers'], 'id'), "«{$q}» did not find the customer");
        }
        $this->assertSame('AB12CD34', $this->api('staffCustomerSearch', ['q' => 'ab12cd34'])->json('customers.0.viaOrder'));
        $this->assertSame([], $this->api('staffCustomerSearch', ['q' => 'nobody-by-this-name'])->json('customers'));
        $this->api('staffCustomerSearch', ['q' => '  '])->assertStatus(422);
        $this->assertSame($order->id, Order::first()->id);
    }

    public function test_search_is_paginated_and_never_reaches_another_shop(): void
    {
        for ($i = 0; $i < 21; $i++) {
            BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 7000 + $i, 'first_name' => "zed{$i}"]);
        }
        BotUser::create(['tenant_id' => $this->other->id, 'telegram_id' => 7100, 'first_name' => 'zedOther']);

        $one = $this->api('staffCustomerSearch', ['q' => 'zed'])->json();
        $two = $this->api('staffCustomerSearch', ['q' => 'zed', 'page' => 1])->json();

        $this->assertSame(21, $one['total']);
        $this->assertCount(20, $one['customers']);
        $this->assertTrue($one['more']);
        $this->assertCount(1, $two['customers']);
        $this->assertNotContains('7100', array_merge(array_column($one['customers'], 'telegramId'), array_column($two['customers'], 'telegramId')));
    }

    public function test_the_customer_file_has_the_cards_figures_and_hides_another_shops_customers(): void
    {
        $u = $this->people[self::CUSTOMER];
        app(WalletService::class)->credit($u, 80000, 'topup', 'seed');
        $u->update(['phone' => '09120000000', 'meta' => ['admin_note' => 'مشتری قدیمی', 'receipt_rejections' => 2]]);
        $this->sale(40000);
        Account::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $u->id, 'order_id' => $this->sale(1)->id, 'external_id' => 'svc1', 'status' => 'active']);

        $c = $this->api('staffCustomer', ['id' => $u->id])->assertOk()->json('customer');

        $this->assertSame((string) self::CUSTOMER, $c['telegramId']);
        $this->assertSame(80000, $c['wallet']['total']);
        $this->assertSame('مشتری قدیمی', $c['note']);
        // The 40 000 sale and the 1-Toman order the service row hangs off.
        $this->assertSame(['count' => 2, 'total' => 40001], $c['orders']);
        $this->assertSame(1, $c['services']['active']);
        $this->assertSame(2, $c['receipts']['rejected']);
        $this->assertFalse($c['banned']);

        $theirs = BotUser::create(['tenant_id' => $this->other->id, 'telegram_id' => 5555]);
        $this->api('staffCustomer', ['id' => $theirs->id])->assertNotFound();
        $this->api('staffCustomerLedger', ['id' => $theirs->id])->assertNotFound();
        $this->api('staffCustomer', ['id' => ['x']])->assertNotFound();
    }

    public function test_the_ledger_is_newest_first_and_paginated(): void
    {
        $u = $this->people[self::CUSTOMER];
        $wallet = app(WalletService::class);
        for ($i = 1; $i <= 21; $i++) {
            $wallet->credit($u, 1000 * $i, 'topup', "n{$i}");
        }

        $one = $this->api('staffCustomerLedger', ['id' => $u->id])->assertOk()->json();
        $two = $this->api('staffCustomerLedger', ['id' => $u->id, 'page' => 1])->json();

        $this->assertSame(21, $one['total']);
        $this->assertCount(20, $one['entries']);
        $this->assertSame(21000, $one['entries'][0]['amount']);
        $this->assertSame(231000, $one['entries'][0]['balanceAfter']);
        $this->assertTrue($one['more']);
        $this->assertCount(1, $two['entries']);
        $this->assertSame(231000, $one['balance']);
    }

    public function test_customer_endpoints_refuse_an_admin_without_users_and_a_resellers_own_bot(): void
    {
        $u = $this->people[self::CUSTOMER];

        $this->api('staffCustomer', ['id' => $u->id], as: self::FINANCE)->assertForbidden()->assertJsonPath('code', 'scope');

        // An admin of a reseller's sub-bot holds every scope and still does not open the owner's customer pages.
        $reseller = Tenant::create(['slug' => 'rs', 'name' => 'RS', 'type' => 'reseller', 'parent_tenant_id' => $this->tenant->id, 'status' => 'active', 'currency' => 'IRT', 'bot_token' => '777:RS', 'bot_username' => 'rsbot', 'branding' => ['admin_ids' => [555]]]);
        $own = BotUser::create(['tenant_id' => $reseller->id, 'telegram_id' => 555, 'first_name' => 'R']);
        $this->api('staffCustomer', ['id' => $own->id], as: 555, slug: 'rs', token: '777:RS')->assertForbidden()->assertJsonPath('code', 'owner');
    }

    // ── A6: the wallet ──────────────────────────────────────────────────

    private function adjust(int|string $amount, string $key = 'adjust-key-1', string $reason = 'جبران خسارت', int $as = self::ADMIN, ?BotUser $who = null)
    {
        return $this->api('staffWalletAdjust', ['id' => ($who ?? $this->people[self::CUSTOMER])->id, 'amount' => $amount, 'reason' => $reason, 'key' => $key], as: $as);
    }

    public function test_a_credit_moves_the_wallet_writes_the_ledger_and_audit_and_tells_the_customer(): void
    {
        $json = $this->adjust(50000)->assertOk()->json();

        $this->assertSame(50000, $json['balance']);
        $this->assertSame(50000, $this->wallet());
        $this->assertDatabaseHas('wallet_transactions', ['bot_user_id' => $this->people[self::CUSTOMER]->id, 'type' => 'adjustment', 'amount' => 50000]);
        $log = AuditLog::where('action', 'wallet.adjusted')->firstOrFail();
        $this->assertSame(self::ADMIN, (int) $log->actor_id);
        $this->assertSame('جبران خسارت', $log->changes['reason']);
        $this->assertNotEmpty($this->sentTo(self::CUSTOMER), 'the customer was not told');
    }

    public function test_a_debit_takes_from_the_wallet_and_a_larger_one_is_refused_unchanged(): void
    {
        $this->adjust(50000)->assertOk();

        $this->adjust('-20000', 'adjust-key-2')->assertOk()->assertJsonPath('balance', 30000);
        $this->assertSame(30000, $this->wallet());

        $this->adjust('-90000', 'adjust-key-3')->assertStatus(422)->assertJsonPath('code', 'refused')->assertJsonPath('balance', 30000);
        $this->assertSame(30000, $this->wallet());
        $this->assertSame(2, AuditLog::where('action', 'wallet.adjusted')->count());
    }

    public function test_the_same_key_applies_once_and_answers_the_first_result_again(): void
    {
        $this->adjust(50000, 'once-only-key')->assertOk()->assertJsonMissing(['duplicate' => true]);

        $again = $this->adjust(50000, 'once-only-key')->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('balance', 50000);

        $this->assertSame(50000, $this->wallet());
        $this->assertSame(1, WalletTransaction::where('type', 'adjustment')->count());
        $this->assertSame(1, AuditLog::where('action', 'wallet.adjusted')->count());
        $this->assertSame($again->json('message'), $this->adjust(50000, 'once-only-key')->json('message'));

        // A different key is a different decision.
        $this->adjust(50000, 'another-key-01')->assertOk();
        $this->assertSame(100000, $this->wallet());
    }

    public function test_a_refused_adjustment_releases_its_key_so_the_corrected_request_can_use_it(): void
    {
        $this->adjust('-100', 'retry-key-0001')->assertStatus(422);
        $this->assertSame(0, $this->wallet());

        $this->adjust(500, 'retry-key-0001')->assertOk();
        $this->assertSame(500, $this->wallet());
    }

    public function test_a_wallet_change_with_a_bad_amount_key_or_reason_changes_nothing(): void
    {
        foreach (['abc', '1.5', '0', '', '-0', '12e3', '1000000000000', '١٢٣٤٥٦٧٨٩٠١٢٣٤٥٦٧٨٩٠١٢٣٤'] as $i => $bad) {
            $this->adjust($bad, "bad-amount-{$i}-key")->assertStatus(422)->assertJsonPath('code', 'amount');
        }
        $this->api('staffWalletAdjust', ['id' => $this->people[self::CUSTOMER]->id, 'amount' => '5000', 'reason' => 'x'])->assertStatus(422)->assertJsonPath('code', 'key');
        $this->adjust(5000, 'short', 'x')->assertStatus(422)->assertJsonPath('code', 'key');
        $this->adjust(5000, 'reason-key-001', '   ')->assertStatus(422)->assertJsonPath('code', 'reason');
        $this->api('staffWalletAdjust', ['id' => $this->people[self::CUSTOMER]->id, 'amount' => [5000], 'reason' => 'x', 'key' => 'array-key-0001'])->assertStatus(422);

        $this->assertSame(0, $this->wallet());
        $this->assertSame(0, WalletTransaction::count());
    }

    public function test_persian_digits_and_a_unicode_minus_are_understood(): void
    {
        $this->adjust('۱۵٬۰۰۰'.'', 'persian-key-01')->assertStatus(422); // thousands separators are not digits
        $this->adjust('۱۵۰۰۰', 'persian-key-02')->assertOk();
        $this->adjust('−۵۰۰۰', 'persian-key-03')->assertOk();

        $this->assertSame(10000, $this->wallet());
    }

    public function test_the_wallet_is_untouched_for_outsiders_other_shops_and_a_busy_lock(): void
    {
        $u = $this->people[self::CUSTOMER];

        $this->adjust(5000, 'outsider-key-1', as: self::CUSTOMER)->assertForbidden();
        $this->adjust(5000, 'outsider-key-2', as: self::SUPPORT)->assertForbidden();
        $this->api('staffWalletAdjust', ['id' => $u->id, 'amount' => '5000', 'reason' => 'x', 'key' => 'outsider-key-3'], as: 777, token: self::OTHER_TOKEN)->assertUnauthorized();

        $theirs = BotUser::create(['tenant_id' => $this->other->id, 'telegram_id' => 5555]);
        $this->adjust(5000, 'foreign-key-001', who: $theirs)->assertNotFound();
        $this->assertSame(0, $this->wallet($theirs));

        $held = Cache::lock('miniapp:staffwallet:'.$this->tenant->id.':'.$u->id, 15);
        $this->assertTrue($held->get());
        $this->adjust(5000, 'busy-key-00001')->assertStatus(429);
        $held->release();

        $this->assertSame(0, $this->wallet());
        $this->assertSame(0, AuditLog::where('action', 'wallet.adjusted')->count());
    }

    public function test_a_key_replayed_with_different_parameters_is_refused_not_answered_from_cache(): void
    {
        $this->adjust(50000, 'bound-key-0001')->assertOk();

        $this->adjust(90000, 'bound-key-0001')->assertStatus(409)->assertJsonPath('code', 'key_reused');
        $this->adjust(50000, 'bound-key-0001', 'دلیل دیگر')->assertStatus(409)->assertJsonPath('code', 'key_reused');

        $this->assertSame(50000, $this->wallet());
        // The very same request is still the idempotent retry.
        $this->adjust(50000, 'bound-key-0001')->assertOk()->assertJsonPath('duplicate', true);
    }
}
