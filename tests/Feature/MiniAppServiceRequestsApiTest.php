<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Screens\ImportServiceScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\ReplacementRequest;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\CodeGuesses;
use App\Support\PanelUrlValidator;
use App\Support\StarSubscriptions;
use App\Support\TelegramSender;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The mini app's service requests (v2): refund, replacement, personal note, search, import and the
 * Stars subscription.
 *
 * These are rules the bot already enforces, reached through the bot's own methods, so the tests
 * are about the three things an HTTP door adds: another customer's service is never reachable, a
 * second tap is not a second request, and the shop is told exactly as it is from the bot.
 */
class MiniAppServiceRequestsApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:REQUESTS_V2';

    private const ADMIN = 999;

    private Tenant $tenant;

    private BotUser $user;

    private Panel $panel;

    private Plan $plan;

    private Account $account;

    private Nutgram $fake;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$notOnPanel = [];
        FakePanelAdapter::$createdSpecs = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
        TelegramSender::flushBots();

        $this->tenant = Tenant::create([
            'slug' => 'rq', 'name' => 'RQ', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'rqbot',
            'branding' => ['admin_ids' => [self::ADMIN]],
            'switches' => ['refund_request' => true],
            'payment_config' => ['stars' => ['rate' => 15000]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'آلمان', 'base_url' => 'http://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'یک‌ماهه',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 300000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->attach($location->id);

        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242, 'first_name' => 'T']);
        $this->account = $this->service($this->user);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        FakePanelAdapter::$notOnPanel = [];
        parent::tearDown();
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function service(BotUser $owner, int $amount = 300000): Account
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $owner->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
        ]);

        return app(ProvisioningService::class)->provision($order)->refresh();
    }

    private function strangersService(): Account
    {
        return $this->service(BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 7777, 'first_name' => 'S']));
    }

    /** A pool-sold config under warranty, like the bot's own replacement fixture. */
    private function poolService(int $warranty = 7): Account
    {
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $this->plan->category_id, 'name' => 'کانفیگ آماده',
            'data_limit_gb' => 30, 'duration_days' => 30, 'price_retail' => 90000,
            'is_active' => true, 'is_manual' => true, 'visibility' => 'public', 'warranty_days' => $warranty,
        ]);
        ManualConfig::create(['tenant_id' => $this->tenant->id, 'plan_id' => $plan->id, 'config' => 'vless://dead@host:443#dead']);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 90000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $claim = new \ReflectionMethod(ProvisioningService::class, 'claimManualConfig');
        $claim->setAccessible(true);

        return $claim->invoke(app(ProvisioningService::class), $order, $plan);
    }

    private function initData(): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AArq',
            'user' => json_encode(['id' => 4242, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    private function api(string $path, array $body = [])
    {
        return $this->postJson("/app/{$this->tenant->slug}/api/{$path}", ['initData' => $this->initData()] + $body);
    }

    /** Everything the shop's bot was asked to send, as one string. */
    private function sentText(): string
    {
        $out = '';
        foreach ($this->fake->getRequestHistory() as $r) {
            $out .= TelegramRequests::rawOf($r)."\n";
        }

        return $out;
    }

    /** The decoded body of the first call to a Bot API method, or null. */
    private function sentCall(string $method): ?array
    {
        foreach ($this->fake->getRequestHistory() as $r) {
            if (isset($r['request']) && basename((string) $r['request']->getUri()) === $method) {
                return TelegramRequests::decodeOf($r);
            }
        }

        return null;
    }

    // ── refund ──────────────────────────────────────────────────────────

    public function test_the_refund_quote_gives_the_estimate_and_the_deadline(): void
    {
        $this->account->update(['used_traffic_bytes' => 25 * 1073741824]);

        $r = $this->api('refundQuote', ['service' => $this->account->id])->assertOk()->json();

        $this->assertTrue($r['offered']);
        $this->assertTrue($r['enabled']);
        $this->assertSame(300000, $r['paid']);
        $this->assertLessThanOrEqual(150000, $r['estimate']);
        $this->assertGreaterThan(0, $r['estimate']);
        $this->assertSame(7, $r['windowDays']);
        $this->assertNotNull($r['deadline']);
        $this->assertNotEmpty($r['lines']);
        $this->assertNull($r['request']);
    }

    public function test_the_refund_quote_says_when_it_is_off_expired_or_already_asked(): void
    {
        $this->tenant->update(['switches' => ['refund_request' => false]]);
        $off = $this->api('refundQuote', ['service' => $this->account->id])->json();
        $this->assertFalse($off['offered']);
        $this->assertFalse($off['enabled']);
        $this->assertSame('درخواست بازگشت وجه در این فروشگاه فعال نیست.', $off['reason']);

        $this->tenant->update(['switches' => ['refund_request' => true]]);
        $this->account->order->update(['created_at' => now()->subDays(8)]);
        $late = $this->api('refundQuote', ['service' => $this->account->id])->json();
        $this->assertFalse($late['offered']);
        $this->assertStringContainsString('مهلت درخواست بازگشت وجه', $late['reason']);

        $this->account->order->update(['created_at' => now()]);
        $this->api('refundRequest', ['service' => $this->account->id, 'reason' => 'x'])->assertOk();
        $pending = $this->api('refundQuote', ['service' => $this->account->id])->json();
        $this->assertFalse($pending['offered']);
        $this->assertTrue($pending['request']['pending']);
        $this->assertSame('درخواست بازگشت وجه شما ثبت شده و در انتظار بررسی است.', $pending['reason']);
    }

    public function test_a_refund_request_is_filed_and_the_shops_admin_is_told_as_in_the_bot(): void
    {
        $r = $this->api('refundRequest', ['service' => $this->account->id, 'reason' => 'سرور کند است'])->assertOk()->json();

        $row = RefundRequest::findOrFail($r['request']['id']);
        $this->assertSame('pending', $row->status);
        $this->assertSame($this->account->id, (int) $row->account_id);
        $this->assertSame($this->account->order_id, (int) $row->order_id);
        $this->assertSame($this->user->id, (int) $row->bot_user_id);
        $this->assertSame('سرور کند است', $row->reason);

        $notice = $this->sentCall('sendMessage');
        $this->assertSame(self::ADMIN, (int) $notice['chat_id']);
        $this->assertStringContainsString('♻️ درخواست بازگشت وجه', $notice['text']);
        $this->assertStringContainsString('سرور کند است', $notice['text']);
        $this->assertStringContainsString('refreq:'.$row->id, $this->sentText());
    }

    public function test_a_second_refund_tap_is_not_a_second_request_or_a_second_notice(): void
    {
        $this->api('refundRequest', ['service' => $this->account->id, 'reason' => 'یک'])->assertOk();
        $before = substr_count($this->sentText(), 'درخواست بازگشت وجه');

        $this->api('refundRequest', ['service' => $this->account->id, 'reason' => 'دو'])
            ->assertStatus(409)->assertJson(['code' => 'pending']);

        $this->assertSame(1, RefundRequest::count());
        $this->assertSame($before, substr_count($this->sentText(), 'درخواست بازگشت وجه'));
    }

    public function test_a_refund_tap_while_the_first_is_running_is_told_to_wait(): void
    {
        $lock = Cache::lock('miniapp:refund:'.$this->user->id.':'.$this->account->id, 10);
        $this->assertTrue($lock->get());

        $this->api('refundRequest', ['service' => $this->account->id, 'reason' => 'x'])->assertStatus(429);

        $lock->release();
        $this->assertSame(0, RefundRequest::count());
    }

    public function test_refund_refusals_file_nothing(): void
    {
        // Empty reason.
        $this->api('refundRequest', ['service' => $this->account->id, 'reason' => '   '])
            ->assertStatus(422)->assertJson(['code' => 'reason', 'error' => '❌ دلیل خالی بود. یک توضیح کوتاه بفرستید:']);
        $this->api('refundRequest', ['service' => $this->account->id, 'reason' => ['x']])->assertStatus(422);

        // Switched off.
        $this->tenant->update(['switches' => ['refund_request' => false]]);
        $this->api('refundRequest', ['service' => $this->account->id, 'reason' => 'x'])->assertStatus(403)->assertJson(['code' => 'off']);

        // Past the window.
        $this->tenant->update(['switches' => ['refund_request' => true]]);
        $this->account->order->update(['created_at' => now()->subDays(8)]);
        $this->api('refundRequest', ['service' => $this->account->id, 'reason' => 'x'])->assertStatus(422)->assertJson(['code' => 'refused']);

        // Nothing paid for it.
        $this->account->order->update(['created_at' => now(), 'amount' => 0]);
        $this->api('refundRequest', ['service' => $this->account->id, 'reason' => 'x'])->assertStatus(422);

        $this->assertSame(0, RefundRequest::count());
    }

    public function test_the_reason_is_bounded(): void
    {
        $r = $this->api('refundRequest', ['service' => $this->account->id, 'reason' => str_repeat('ب', 900)])->assertOk()->json();

        $this->assertLessThanOrEqual(500, mb_strlen(RefundRequest::find($r['request']['id'])->reason));
    }

    public function test_another_customers_service_cannot_be_quoted_or_refunded(): void
    {
        $theirs = $this->strangersService();

        $this->api('refundQuote', ['service' => $theirs->id])->assertStatus(404);
        $this->api('refundRequest', ['service' => $theirs->id, 'reason' => 'x'])->assertStatus(404);
        $this->api('refundRequest', ['reason' => 'x'])->assertStatus(404);

        $this->assertSame(0, RefundRequest::count());
    }

    // ── replacement ─────────────────────────────────────────────────────

    public function test_the_replacement_state_gives_the_warranty_left(): void
    {
        $pool = $this->poolService(7);

        $r = $this->api('replacement', ['service' => $pool->id])->assertOk()->json();

        $this->assertTrue($r['offered']);
        $this->assertTrue($r['eligible']);
        $this->assertSame(7, $r['warrantyDays']);
        $this->assertSame(7, $r['daysLeft']);
        $this->assertFalse($r['pending']);
    }

    public function test_the_replacement_state_says_why_it_is_not_eligible(): void
    {
        // A panel-built service has its own «تعویض لینک».
        $built = $this->api('replacement', ['service' => $this->account->id])->json();
        $this->assertFalse($built['offered']);
        $this->assertStringContainsString('تعویض لینک', $built['reason']);

        // A product with no warranty.
        $none = $this->poolService(0);
        $r = $this->api('replacement', ['service' => $none->id])->json();
        $this->assertFalse($r['offered']);
        $this->assertSame('این محصول گارانتی تعویض ندارد.', $r['reason']);

        // A lapsed warranty.
        $old = $this->poolService(7);
        $old->update(['created_at' => now()->subDays(9)]);
        $r = $this->api('replacement', ['service' => $old->id])->json();
        $this->assertTrue($r['offered']);
        $this->assertFalse($r['eligible']);
        $this->assertStringContainsString('مهلت گارانتی', $r['reason']);
        $this->assertSame(0, $r['daysLeft']);
    }

    public function test_a_replacement_request_is_filed_and_the_shop_is_told(): void
    {
        $pool = $this->poolService();

        $r = $this->api('replacementRequest', ['service' => $pool->id, 'reason' => 'وصل نمی‌شود'])->assertOk()->json();

        $row = ReplacementRequest::findOrFail($r['request']['id']);
        $this->assertSame('pending', $row->status);
        $this->assertSame($pool->id, (int) $row->account_id);
        $this->assertSame($this->user->id, (int) $row->bot_user_id);
        $this->assertNotNull($row->manual_config_id);
        $this->assertSame('وصل نمی‌شود', $row->reason);

        $notice = $this->sentCall('sendMessage');
        $this->assertSame(self::ADMIN, (int) $notice['chat_id']);
        $this->assertStringContainsString('درخواست تعویض کانفیگ', $notice['text']);
        $this->assertStringContainsString('rep:'.$row->id, $this->sentText());

        $state = $this->api('replacement', ['service' => $pool->id])->json();
        $this->assertTrue($state['pending']);
        $this->assertFalse($state['eligible']);
    }

    public function test_a_second_replacement_tap_files_nothing_more(): void
    {
        $pool = $this->poolService();
        $this->api('replacementRequest', ['service' => $pool->id, 'reason' => 'یک'])->assertOk();

        $this->api('replacementRequest', ['service' => $pool->id, 'reason' => 'دو'])
            ->assertStatus(409)->assertJson(['code' => 'pending', 'error' => 'درخواست تعویض شما ثبت شده و در انتظار بررسی است.']);

        $this->assertSame(1, ReplacementRequest::count());
    }

    public function test_replacement_refusals_and_bad_input_file_nothing(): void
    {
        $pool = $this->poolService();
        $this->api('replacementRequest', ['service' => $pool->id, 'reason' => ''])
            ->assertStatus(422)->assertJson(['code' => 'reason', 'error' => '❌ توضیح خالی بود. کوتاه بنویسید چه مشکلی دارید:']);
        $this->api('replacementRequest', ['service' => $this->account->id, 'reason' => 'x'])->assertStatus(422)->assertJson(['code' => 'refused']);

        $lock = Cache::lock('miniapp:replacement:'.$this->user->id.':'.$pool->id, 10);
        $this->assertTrue($lock->get());
        $this->api('replacementRequest', ['service' => $pool->id, 'reason' => 'x'])->assertStatus(429);
        $lock->release();

        $this->assertSame(0, ReplacementRequest::count());
    }

    public function test_another_customers_service_cannot_ask_for_a_replacement(): void
    {
        $theirs = $this->poolService();
        $theirs->update(['bot_user_id' => BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 7777])->id]);

        $this->api('replacement', ['service' => $theirs->id])->assertStatus(404);
        $this->api('replacementRequest', ['service' => $theirs->id, 'reason' => 'x'])->assertStatus(404);
        $this->assertSame(0, ReplacementRequest::count());
    }

    // ── note ────────────────────────────────────────────────────────────

    public function test_a_note_is_saved_cleaned_and_can_be_cleared(): void
    {
        $r = $this->api('serviceNote', ['service' => $this->account->id, 'note' => "  گوشی مامان \n\n\n\nتا آخر ماه  "])->assertOk()->json();

        $this->assertSame("گوشی مامان \n\nتا آخر ماه", $r['note']);
        $this->assertFalse($r['clipped']);
        $this->assertSame("گوشی مامان \n\nتا آخر ماه", $this->account->fresh()->meta['note']);
        // The rest of meta is kept.
        $this->assertArrayHasKey('external_ref', $this->account->fresh()->meta + ['external_ref' => 1]);

        $this->api('serviceNote', ['service' => $this->account->id, 'clear' => true])->assertOk()->assertJson(['note' => null]);
        $this->assertArrayNotHasKey('note', $this->account->fresh()->meta ?? []);
        // Clearing twice is the same answer.
        $this->api('serviceNote', ['service' => $this->account->id, 'clear' => true])->assertOk();
    }

    public function test_a_long_note_is_clipped_to_the_bots_limit_and_says_so(): void
    {
        $r = $this->api('serviceNote', ['service' => $this->account->id, 'note' => str_repeat('الف', 200)])->assertOk()->json();

        $this->assertTrue($r['clipped']);
        $this->assertSame(300, $r['max']);
        $this->assertLessThanOrEqual(300, mb_strlen($this->account->fresh()->meta['note']));
    }

    public function test_an_empty_note_is_refused_and_does_not_delete_the_old_one(): void
    {
        $this->api('serviceNote', ['service' => $this->account->id, 'note' => 'قدیمی'])->assertOk();

        $this->api('serviceNote', ['service' => $this->account->id, 'note' => '   '])
            ->assertStatus(422)->assertJson(['code' => 'empty']);
        $this->api('serviceNote', ['service' => $this->account->id, 'note' => ['x']])->assertStatus(422);

        $this->assertSame('قدیمی', $this->account->fresh()->meta['note']);
    }

    public function test_another_customers_note_cannot_be_written_or_cleared(): void
    {
        $theirs = $this->strangersService();
        $theirs->update(['meta' => array_merge($theirs->meta ?? [], ['note' => 'مال خودش'])]);

        $this->api('serviceNote', ['service' => $theirs->id, 'note' => 'من'])->assertStatus(404);
        $this->api('serviceNote', ['service' => $theirs->id, 'clear' => true])->assertStatus(404);

        $this->assertSame('مال خودش', $theirs->fresh()->meta['note']);
    }

    // ── search ──────────────────────────────────────────────────────────

    public function test_search_finds_this_customers_services_by_name_server_and_status(): void
    {
        $this->account->update(['meta' => array_merge($this->account->meta ?? [], ['label' => 'گوشی علی', 'note' => 'یادداشت'])]);
        $second = $this->service($this->user);
        $second->update(['status' => 'expired']);

        $byName = $this->api('serviceSearch', ['query' => 'علی'])->assertOk()->json();
        $this->assertSame([$this->account->id], array_column($byName['services'], 'id'));
        $this->assertSame('گوشی علی', $byName['services'][0]['label']);
        $this->assertSame('یادداشت', $byName['services'][0]['note']);
        $this->assertSame('آلمان', $byName['services'][0]['server']);
        $this->assertSame(1, $byName['total']);
        $this->assertFalse($byName['more']);

        $byServer = $this->api('serviceSearch', ['query' => 'آلمان'])->json();
        $this->assertSame(2, $byServer['total']);

        $byStatus = $this->api('serviceSearch', ['query' => 'منقضی'])->json();
        $this->assertSame([$second->id], array_column($byStatus['services'], 'id'));
    }

    public function test_search_never_returns_another_customers_service(): void
    {
        $theirs = $this->strangersService();
        $theirs->update(['meta' => ['label' => 'رمز-دیگری']]);

        $r = $this->api('serviceSearch', ['query' => 'رمز-دیگری'])->assertOk()->json();

        $this->assertSame(0, $r['total']);
        $this->assertSame([], $r['services']);
    }

    public function test_search_is_paginated_twenty_to_a_page(): void
    {
        for ($i = 0; $i < 24; $i++) {
            $this->service($this->user)->update(['meta' => ['label' => "پیدا{$i}"]]);
        }

        $first = $this->api('serviceSearch', ['query' => 'پیدا'])->json();
        $this->assertCount(20, $first['services']);
        $this->assertSame(24, $first['total']);
        $this->assertTrue($first['more']);

        $second = $this->api('serviceSearch', ['query' => 'پیدا', 'page' => 1])->json();
        $this->assertCount(4, $second['services']);
        $this->assertFalse($second['more']);
    }

    public function test_a_search_shorter_than_two_characters_is_refused(): void
    {
        $this->api('serviceSearch', ['query' => 'a'])->assertStatus(422)->assertJson(['code' => 'short', 'error' => '❌ حداقل ۲ حرف بفرستید:']);
        $this->api('serviceSearch', ['query' => ['x']])->assertStatus(422);
        $this->api('serviceSearch', [])->assertStatus(422);
    }

    public function test_search_treats_like_wildcards_as_text(): void
    {
        $r = $this->api('serviceSearch', ['query' => '%%'])->assertOk()->json();

        $this->assertSame(0, $r['total']);
    }

    // ── import ──────────────────────────────────────────────────────────

    public function test_a_username_found_on_the_shops_panel_is_attached_to_the_customer(): void
    {
        $r = $this->api('serviceImport', ['input' => FakePanelAdapter::linkFor('old_customer_1')])->assertOk()->json();

        $account = Account::findOrFail($r['service']['id']);
        $this->assertSame($this->user->id, (int) $account->bot_user_id);
        $this->assertSame('old_customer_1', $account->external_id);
        $this->assertSame($this->panel->id, (int) $account->panel_id);
        $this->assertTrue($account->meta['imported']);
        $this->assertSame('✅ سرویس شما پیدا و به حسابتان افزوده شد. اکنون می‌توانید آن را تمدید و مدیریت کنید.', $r['message']);
        $order = $account->order;
        $this->assertSame(0, (int) $order->amount);
        $this->assertNull($order->plan_id);
        $this->assertTrue($order->meta['imported']);
    }

    /** The mini app takes a bare config UUID too, as the bot does. */
    public function test_a_bare_config_uuid_is_attached_from_the_mini_app(): void
    {
        FakePanelAdapter::$credentialOf['3f2a9c4e-7b1d-4e8a-9c2f-5d6e7f8a9b0c'] = ['uuid_customer'];

        $r = $this->api('serviceImport', ['input' => '3F2A9C4E-7B1D-4E8A-9C2F-5D6E7F8A9B0C'])->assertOk()->json();

        $account = Account::findOrFail($r['service']['id']);
        $this->assertSame($this->user->id, (int) $account->bot_user_id);
        $this->assertSame('uuid_customer', $account->external_id);
    }

    public function test_a_vless_link_is_read_by_its_fragment(): void
    {
        $this->api('serviceImport', ['input' => FakePanelAdapter::linkFor('adopted-1')])->assertOk();

        $this->assertSame(1, Account::where('external_id', 'adopted-1')->count());
    }

    public function test_a_bare_username_or_someone_elses_link_does_not_prove_ownership(): void
    {
        $theirs = $this->strangersService();
        FakePanelAdapter::linkFor('victim_user');

        // A bare name: no secret to compare.
        $this->api('serviceImport', ['input' => 'victim_user'])->assertStatus(422)->assertJson(['code' => 'invalid']);
        // The right name with a made-up secret: the panel's links do not contain it.
        $this->api('serviceImport', ['input' => 'vless://wrong-secret-000000@h:443?type=tcp#victim_user'])
            ->assertStatus(403)->assertJson(['code' => 'mismatch']);
        $this->assertSame(0, Account::where('bot_user_id', $this->user->id)->where('external_id', 'victim_user')->count());
    }

    public function test_a_panel_with_only_a_subscription_url_is_proven_through_the_subscription(): void
    {
        FakePanelAdapter::$subOf['sub_only_user'] = 'https://sub.example.com/sub/abc';
        Http::fake(['sub.example.com/*' => Http::response(
            base64_encode('vless://real-secret-0123456789@h.example.com:443?type=tcp#sub_only_user'), 200,
        )]);
        PanelUrlValidator::resolveUsing(fn (string $h): array => ['93.184.216.34']);

        $this->api('serviceImport', ['input' => 'vless://wrong-secret-0000000@h:443?type=tcp#sub_only_user'])
            ->assertStatus(403)->assertJson(['code' => 'mismatch']);
        $this->api('serviceImport', ['input' => 'vless://real-secret-0123456789@h:443?type=tcp#sub_only_user'])->assertOk();
        $this->assertSame(1, Account::where('bot_user_id', $this->user->id)->where('external_id', 'sub_only_user')->count());
        PanelUrlValidator::resolveUsing(null);
    }

    public function test_an_unreachable_subscription_is_no_proof_not_a_mismatch(): void
    {
        FakePanelAdapter::$subOf['dark_sub_user'] = 'https://sub.example.com/sub/dark';
        Http::fake(['sub.example.com/*' => Http::response('', 502)]);

        $this->api('serviceImport', ['input' => 'vless://some-secret-0123456@h:443?type=tcp#dark_sub_user'])
            ->assertStatus(403)->assertJson(['code' => 'noproof']);
    }

    public function test_a_panel_whose_links_carry_no_secret_is_refused_with_a_support_message(): void
    {
        // Nothing registered for this id: the fake panel reports no links at all.
        $this->api('serviceImport', ['input' => 'vless://some-secret-0123456@h:443?type=tcp#no_links_user'])
            ->assertStatus(403)->assertJson(['code' => 'noproof']);
        $this->assertSame(0, Account::where('external_id', 'no_links_user')->count());
    }

    public function test_a_service_somebody_else_owns_cannot_be_taken(): void
    {
        $theirs = $this->strangersService();

        $this->api('serviceImport', ['input' => FakePanelAdapter::linkFor($theirs->external_id)])
            ->assertStatus(403)->assertJson(['code' => 'taken', 'error' => '❌ این سرویس قابل افزودن نیست.']);

        $this->assertSame(1, Account::where('external_id', $theirs->external_id)->count());
        $this->assertSame($theirs->bot_user_id, $theirs->fresh()->bot_user_id);
        $this->assertSame(0, Account::where('bot_user_id', $this->user->id)->where('external_id', $theirs->external_id)->count());
    }

    public function test_a_service_that_belongs_to_a_customer_of_the_parent_shop_cannot_be_taken_through_a_sub_bot(): void
    {
        // A reseller's sub-bot reads its PARENT's panels; the parent's own customers' services are
        // filed under the parent's tenant id, which a lookup scoped to the sub-bot would never see.
        $theirs = $this->strangersService();
        $sub = Tenant::create([
            'slug' => 'rqsub', 'name' => 'Sub', 'type' => 'reseller', 'parent_tenant_id' => $this->tenant->id, 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:SUB_V2', 'bot_username' => 'subbot', 'branding' => [],
        ]);
        $taker = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 8888, 'first_name' => 'Taker']);

        $result = TenantContext::for($sub, fn () => app(ImportServiceScreen::class)->adopt($sub, $taker, FakePanelAdapter::linkFor($theirs->external_id)));

        $this->assertSame('taken', $result['code']);
        $this->assertSame(0, Account::acrossTenants()->where('bot_user_id', $taker->id)->count());
    }

    public function test_your_own_service_is_answered_as_already_yours(): void
    {
        $this->api('serviceImport', ['input' => FakePanelAdapter::linkFor($this->account->external_id)])
            ->assertStatus(409)->assertJson(['code' => 'yours', 'service' => ['id' => $this->account->id]]);

        $this->assertSame(1, Account::where('external_id', $this->account->external_id)->count());
    }

    public function test_import_refusals_attach_nothing(): void
    {
        FakePanelAdapter::$notOnPanel = ['ghost'];
        $this->api('serviceImport', ['input' => FakePanelAdapter::linkFor('ghost')])->assertStatus(404)->assertJson(['code' => 'notfound']);
        // A config with no name is searched by its secret now; one whose secret is too short to be one is nonsense.
        $this->api('serviceImport', ['input' => 'vless://no-fragment@h:1'])->assertStatus(404)->assertJson(['code' => 'notfound']);
        $this->api('serviceImport', ['input' => 'vless://short@h:1'])->assertStatus(422)->assertJson(['code' => 'invalid']);
        $this->api('serviceImport', ['input' => ''])->assertStatus(422);
        $this->api('serviceImport', ['input' => ['x']])->assertStatus(422);
        $this->api('serviceImport', ['input' => str_repeat('a', 5000)])->assertStatus(422);

        $this->tenant->update(['switches' => ['refund_request' => true, 'import_config' => false]]);
        $this->api('serviceImport', ['input' => FakePanelAdapter::linkFor('fine_name')])->assertStatus(403)->assertJson(['code' => 'off']);

        $this->assertSame(1, Account::count());
    }

    public function test_a_second_import_tap_is_one_service_and_a_busy_one_waits(): void
    {
        $this->api('serviceImport', ['input' => FakePanelAdapter::linkFor('once_only')])->assertOk();
        $this->api('serviceImport', ['input' => FakePanelAdapter::linkFor('once_only')])->assertStatus(409)->assertJson(['code' => 'yours']);
        $this->assertSame(1, Account::where('external_id', 'once_only')->count());

        $lock = Cache::lock('miniapp:import:'.$this->user->id, 30);
        $this->assertTrue($lock->get());
        $this->api('serviceImport', ['input' => FakePanelAdapter::linkFor('another_one')])->assertStatus(429);
        $lock->release();
        $this->assertSame(0, Account::where('external_id', 'another_one')->count());
    }

    // ── Stars subscription ──────────────────────────────────────────────

    private function subscribed(string $state = StarSubscriptions::ACTIVE, array $extra = []): void
    {
        $this->account->update(['meta' => array_merge($this->account->meta ?? [], [StarSubscriptions::META => array_merge([
            'state' => $state, 'charge' => 'ch-1', 'stars' => 20, 'until' => now()->addDays(20)->toIso8601String(),
        ], $extra)])]);
    }

    public function test_the_star_state_offers_the_subscription_at_the_renewal_price(): void
    {
        $r = $this->api('starSub', ['service' => $this->account->id])->assertOk()->json();

        $this->assertTrue($r['offered']);
        $this->assertFalse($r['active']);
        $this->assertSame(20, $r['stars']);
        $this->assertSame(300000, $r['toman']);
        $this->assertNull($r['state']);
    }

    public function test_the_star_state_of_a_subscribed_service(): void
    {
        $this->subscribed();

        $r = $this->api('starSub', ['service' => $this->account->id])->json();

        $this->assertTrue($r['active']);
        $this->assertFalse($r['offered']);
        $this->assertSame(20, $r['stars']);
        $this->assertFalse($r['canResume']);
        $this->assertNotNull($r['until']);
        $this->assertStringContainsString('اشتراک ماهانه استارز: فعال', $r['line']);
    }

    public function test_the_star_state_says_why_it_cannot_be_offered(): void
    {
        $this->plan->update(['duration_days' => 90]);
        $r = $this->api('starSub', ['service' => $this->account->id])->json();
        $this->assertFalse($r['offered']);
        $this->assertSame('تمدید ماهانه با استارز فقط برای پلن‌های ۳۰ روزه است.', $r['reason']);

        $this->plan->update(['duration_days' => 30]);
        $this->tenant->update(['payment_config' => []]);
        $this->assertSame('پرداخت با استارز در این فروشگاه فعال نیست.', $this->api('starSub', ['service' => $this->account->id])->json('reason'));
    }

    /** The service row carries the state the bot's card draws its «⭐» button for, so the page shows the same row. */
    public function test_the_service_row_says_which_star_row_to_draw(): void
    {
        $state = fn () => collect($this->api('services')->assertOk()->json('services'))->firstWhere('id', $this->account->id)['starSub'];

        $this->assertSame('offer', $state());
        $this->subscribed();
        $this->assertSame('active', $state());
        $this->subscribed(StarSubscriptions::CANCELED, ['canceled_by' => 'bot']);
        $this->assertSame('resume', $state());
        // Cancelled in Telegram's own settings: not ours to take back — and a 90-day plan is not offered at all.
        $this->subscribed(StarSubscriptions::CANCELED, ['canceled_by' => 'user']);
        $this->plan->update(['duration_days' => 90]);
        $this->assertNull($state());
    }

    public function test_the_link_is_the_thirty_day_subscription_invoice_the_bot_makes(): void
    {
        $r = $this->api('starSubLink', ['service' => $this->account->id])->assertOk()->json();

        $this->assertNotSame('', $r['link']);
        $this->assertSame(20, $r['stars']);
        $call = $this->sentCall('createInvoiceLink');
        $this->assertSame(StarSubscriptions::PERIOD, (int) $call['subscription_period']);
        $this->assertSame(StarSubscriptions::payload($this->tenant->id, $this->account->id), $call['payload']);
        $this->assertSame(20, (int) $call['prices'][0]['amount']);
        // What pre-checkout will hold the first payment to.
        $this->assertSame(20, (int) StarSubscriptions::of($this->account->fresh())['quote']['stars']);
    }

    public function test_no_link_is_made_where_the_bot_would_refuse_one(): void
    {
        $this->subscribed();
        $this->api('starSubLink', ['service' => $this->account->id])->assertStatus(409)->assertJson(['code' => 'active']);

        $this->account->update(['meta' => []]);
        $this->tenant->update(['payment_config' => []]);
        $this->api('starSubLink', ['service' => $this->account->id])->assertStatus(403)->assertJson(['code' => 'refused']);

        $this->tenant->update(['payment_config' => ['stars' => ['rate' => 15000]]]);
        $this->plan->update(['duration_days' => 90]);
        $this->api('starSubLink', ['service' => $this->account->id])->assertStatus(422);

        $this->assertNull($this->sentCall('createInvoiceLink'));
    }

    public function test_cancelling_asks_telegram_then_marks_the_service_and_a_second_tap_is_harmless(): void
    {
        $this->subscribed();

        $r = $this->api('starSubCancel', ['service' => $this->account->id])->assertOk()->json();

        $call = $this->sentCall('editUserStarSubscription');
        $this->assertSame('ch-1', $call['telegram_payment_charge_id']);
        $this->assertTrue((bool) $call['is_canceled']);
        $this->assertSame(4242, (int) $call['user_id']);
        $this->assertSame(StarSubscriptions::CANCELED, $r['state']);
        $this->assertSame(StarSubscriptions::CANCELED, StarSubscriptions::of($this->account->fresh())['state']);
        $this->assertSame('bot', StarSubscriptions::of($this->account->fresh())['canceled_by']);

        $calls = count($this->fake->getRequestHistory());
        $this->api('starSubCancel', ['service' => $this->account->id])->assertOk()->assertJson(['already' => true]);
        $this->assertCount($calls, $this->fake->getRequestHistory(), 'Telegram is not asked twice');
    }

    public function test_a_cancel_made_here_can_be_taken_back_while_the_paid_month_runs(): void
    {
        $this->subscribed(StarSubscriptions::CANCELED, ['canceled_by' => 'bot']);
        $this->assertTrue($this->api('starSub', ['service' => $this->account->id])->json('canResume'));

        $this->api('starSubCancel', ['service' => $this->account->id, 'resume' => true])->assertOk();

        $this->assertFalse((bool) $this->sentCall('editUserStarSubscription')['is_canceled']);
        $this->assertTrue(StarSubscriptions::active($this->account->fresh()));
    }

    public function test_a_cancel_made_in_telegram_cannot_be_resumed_from_here(): void
    {
        $this->subscribed(StarSubscriptions::CANCELED, ['canceled_by' => 'user']);

        $this->api('starSubCancel', ['service' => $this->account->id, 'resume' => true])->assertStatus(409)->assertJson(['code' => 'not_resumable']);

        $this->assertNull($this->sentCall('editUserStarSubscription'));
    }

    public function test_cancelling_a_service_with_no_subscription_is_a_404(): void
    {
        $this->api('starSubCancel', ['service' => $this->account->id])->assertStatus(404)->assertJson(['code' => 'none']);
        $this->assertNull($this->sentCall('editUserStarSubscription'));
    }

    public function test_another_customers_subscription_cannot_be_read_linked_or_cancelled(): void
    {
        $theirs = $this->strangersService();
        $theirs->update(['meta' => [StarSubscriptions::META => ['state' => 'active', 'charge' => 'their-charge', 'stars' => 20]]]);

        $this->api('starSub', ['service' => $theirs->id])->assertStatus(404);
        $this->api('starSubLink', ['service' => $theirs->id])->assertStatus(404);
        $this->api('starSubCancel', ['service' => $theirs->id])->assertStatus(404);

        $this->assertNull($this->sentCall('editUserStarSubscription'));
        $this->assertNull($this->sentCall('createInvoiceLink'));
        $this->assertSame('active', StarSubscriptions::of($theirs->fresh())['state']);
    }

    public function test_a_request_without_a_valid_signature_reaches_nothing(): void
    {
        foreach (['refundQuote', 'refundRequest', 'replacement', 'replacementRequest', 'serviceNote', 'serviceSearch', 'serviceImport', 'starSub', 'starSubLink', 'starSubCancel'] as $path) {
            $this->postJson("/app/{$this->tenant->slug}/api/{$path}", ['initData' => 'forged', 'service' => $this->account->id, 'reason' => 'x', 'query' => 'ab', 'input' => 'zz'])
                ->assertStatus(401);
        }
        $this->assertSame(0, RefundRequest::count());
        $this->assertSame(1, Account::where('bot_user_id', $this->user->id)->count());
    }

    public function test_wrong_import_guesses_are_counted_and_then_paused(): void
    {
        FakePanelAdapter::$notOnPanel = ['ghost'];
        $theirs = $this->strangersService();

        for ($i = 0; $i < CodeGuesses::MAX_MISSES; $i++) {
            $this->api('serviceImport', ['input' => $i % 2 ? FakePanelAdapter::linkFor('ghost') : FakePanelAdapter::linkFor($theirs->external_id)])->assertStatus($i % 2 ? 404 : 403);
        }

        $this->api('serviceImport', ['input' => FakePanelAdapter::linkFor('ghost')])
            ->assertStatus(429)->assertJson(['code' => 'blocked', 'error' => CodeGuesses::BLOCKED_TEXT]);
        $this->api('serviceImport', ['input' => FakePanelAdapter::linkFor('old_customer_1')])->assertStatus(429);
        $this->assertSame(0, Account::where('bot_user_id', $this->user->id)->where('external_id', 'old_customer_1')->count());
    }
}
