<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\PanelTransferRule;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\TopUpTier;
use App\Models\WalletTransaction;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * The mini app's add-on and server-move endpoints (v2).
 *
 * What these pin down is the thing the endpoints exist to be: the bot's own rules in front of the
 * bot's own orders. An add-on or a priced move ends in a pending invoice and not a debit; a refusal
 * is the sentence the bot's alert carries; another customer's service is a 404; and the order the
 * app mints is the one fulfilment can read after the customer pays it (`account_id` plus `add_gb`
 * and friends) — proved by paying one through `checkoutPay` and watching the service change.
 */
class MiniAppServiceExtrasApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:EXTRAS_V2';

    private Tenant $tenant;

    private BotUser $user;

    private Panel $panel;

    private Panel $other;

    private Location $here;

    private Location $there;

    private Plan $plan;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'ex', 'name' => 'EX', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'exbot',
            'branding' => ['admin_ids' => [999], 'price_per_gb' => 5000, 'price_per_day' => 1000, 'price_per_user' => 20000],
        ]);
        $this->panel = $this->panel('آلمان');
        $this->other = $this->panel('هلند');
        $this->here = $this->node($this->panel, 'DE');
        $this->there = $this->node($this->other, 'NL');

        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '50GB',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->sync([$this->here->id => ['price_delta' => 0], $this->there->id => ['price_delta' => 0]]);

        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242, 'first_name' => 'T']);
        app(WalletService::class)->credit($this->user, 500000, 'topup', 'seed');
        $this->account = $this->service($this->user);
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function panel(string $name, array $meta = []): Panel
    {
        return Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://'.uniqid().'.test', 'token' => 't', 'status' => 'active', 'audience' => 'all', 'meta' => $meta,
        ]);
    }

    private function node(Panel $panel, string $name): Location
    {
        static $ref = 0;

        return Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => $name,
            'external_ref' => (string) (++$ref), 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
    }

    /** A real provisioned service on the first panel, owned by $owner. */
    private function service(BotUser $owner): Account
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $owner->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $this->here->id],
        ]);
        $account = app(ProvisioningService::class)->provision($order);
        $account->update(['ip_limit' => 2]);

        return $account->refresh();
    }

    private function strangersService(): Account
    {
        $stranger = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 7777, 'first_name' => 'S']);

        return $this->service($stranger);
    }

    private function initData(): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAex',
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

    private function wallet(): int
    {
        return (int) $this->user->fresh()->wallet_balance;
    }

    private function addon(string $kind, mixed $amount, ?Account $account = null)
    {
        return $this->api('addonOrder', ['service' => ($account ?? $this->account)->id, 'kind' => $kind, 'amount' => $amount]);
    }

    private function shopSets(array $branding): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, $branding)]);
    }

    // ── add-ons: the state ──────────────────────────────────────────────

    public function test_addons_lists_what_is_offered_with_prices_presets_and_ranges(): void
    {
        $r = $this->api('addons', ['service' => $this->account->id])->assertOk()->json();

        $this->assertTrue($r['volume']['offered']);
        $this->assertSame(5000, $r['volume']['unitPrice']);
        $this->assertSame([10, 30, 50, 100], $r['volume']['presets']);
        $this->assertSame([1, 10000], [$r['volume']['min'], $r['volume']['max']]);
        $this->assertSame(1000, $r['days']['unitPrice']);
        $this->assertSame([1, 3650], [$r['days']['min'], $r['days']['max']]);
        $this->assertTrue($r['users']['offered']);
        $this->assertSame(20000, $r['users']['unitPrice']);
        $this->assertSame([1, 2, 5, 10], $r['users']['presets']);
        $this->assertSame(2, $r['users']['current']);
        $this->assertFalse($r['users']['hwid']);
        $this->assertSame('اتصال هم‌زمان فعلی: 2 کاربر', $r['users']['currentLine']);
    }

    public function test_the_shops_own_presets_and_a_servers_own_price_are_what_the_app_is_told(): void
    {
        $this->shopSets(['topup_gb_presets' => [5, 20]]);
        $this->panel->update(['price_per_gb' => 3000]);

        $r = $this->api('addons', ['service' => $this->account->id])->json();

        $this->assertSame([5, 20], $r['volume']['presets']);
        $this->assertSame(3000, $r['volume']['unitPrice']);
    }

    public function test_brackets_price_the_invoice_and_are_sent_to_the_page(): void
    {
        TopUpTier::create(['tenant_id' => $this->tenant->id, 'kind' => 'gb', 'min_qty' => 50, 'unit_price' => 4000]);
        TopUpTier::create(['tenant_id' => $this->tenant->id, 'kind' => 'days', 'min_qty' => 30, 'unit_price' => 800]);

        $r = $this->api('addons', ['service' => $this->account->id])->json();
        $this->assertSame(5000, $r['volume']['unitPrice'], 'below the first bracket: the flat price');
        $this->assertSame([['min' => 50, 'unitPrice' => 4000]], $r['volume']['tiers']);
        $this->assertSame([['min' => 30, 'unitPrice' => 800]], $r['days']['tiers']);

        $small = Order::findOrFail($this->addon('gb', 10)->json('order.id'));
        $big = Order::findOrFail($this->addon('gb', 50)->json('order.id'));
        $this->assertSame(50000, (int) $small->amount);
        $this->assertSame(200000, (int) $big->amount, '50 GB at the bracket price 4 000, for the whole purchase');
        $this->assertSame(24000, (int) Order::findOrFail($this->addon('days', 30)->json('order.id'))->amount);
    }

    public function test_a_server_with_its_own_price_ignores_the_brackets(): void
    {
        TopUpTier::create(['tenant_id' => $this->tenant->id, 'kind' => 'gb', 'min_qty' => 10, 'unit_price' => 1000]);
        $this->panel->update(['price_per_gb' => 3000]);

        $this->assertSame([], $this->api('addons', ['service' => $this->account->id])->json('volume.tiers'));
        $this->assertSame(60000, (int) Order::findOrFail($this->addon('gb', 20)->json('order.id'))->amount);
    }

    public function test_a_panel_that_counts_devices_says_so(): void
    {
        $this->panel->update(['meta' => ['device_mode' => 'hwid']]);

        $users = $this->api('addons', ['service' => $this->account->id])->json('users');

        $this->assertTrue($users['hwid']);
        $this->assertSame('دستگاه', $users['noun']);
        $this->assertSame('تعداد دستگاه فعلی: 2 دستگاه', $users['currentLine']);
    }

    public function test_each_refusal_comes_back_as_the_bots_sentence_and_a_code(): void
    {
        // Fair use: sold unlimited, nothing to raise.
        $this->account->update(['meta' => ['fair_use' => true]]);
        $v = $this->api('addons', ['service' => $this->account->id])->json('volume');
        $this->assertFalse($v['offered']);
        $this->assertSame('fair_use', $v['code']);
        $this->assertStringContainsString('مصرف منصفانه', $v['reason']);

        // Volume-less.
        $this->account->update(['meta' => [], 'data_limit_gb' => null]);
        $v = $this->api('addons', ['service' => $this->account->id])->json('volume');
        $this->assertFalse($v['offered']);
        $this->assertSame('unlimited', $v['code']);
        $this->assertSame('حجم این سرویس نامحدود است و نیازی به افزایش حجم ندارد.', $v['reason']);

        // Expired: volume is refused, days still sold.
        $this->account->update(['data_limit_gb' => 50, 'expires_at' => now()->subDay()]);
        $r = $this->api('addons', ['service' => $this->account->id])->json();
        $this->assertSame('lapsed', $r['volume']['code']);
        $this->assertStringContainsString('زمان این سرویس به پایان رسیده', $r['volume']['reason']);
        $this->assertTrue($r['days']['offered']);

        // Never-ending: days are refused.
        $this->account->update(['expires_at' => null]);
        $d = $this->api('addons', ['service' => $this->account->id])->json('days');
        $this->assertSame('no_expiry', $d['code']);
        $this->assertSame('زمان این سرویس نامحدود است و نیازی به خرید زمان اضافه ندارد.', $d['reason']);

        // Pool-sold: no panel behind it.
        $this->account->update(['panel_id' => null]);
        $v = $this->api('addons', ['service' => $this->account->id])->json('volume');
        $this->assertSame('no_panel', $v['code']);
        $this->assertStringContainsString('انبار محصولات آماده', $v['reason']);
    }

    public function test_a_server_that_does_not_sell_the_add_on_says_so(): void
    {
        $this->panel->update(['meta' => ['sell_extra_gb' => false, 'sell_extra_days' => false]]);
        $this->shopSets(['price_per_user' => 0]);

        $r = $this->api('addons', ['service' => $this->account->id])->json();

        $this->assertSame('off', $r['volume']['code']);
        $this->assertSame('off', $r['days']['code']);
        $this->assertFalse($r['users']['offered']);
        $this->assertSame('خرید کاربر اضافه برای این سرویس فعال نیست.', $r['users']['reason']);
    }

    // ── add-ons: the order ──────────────────────────────────────────────

    public function test_a_volume_add_on_is_an_invoice_with_the_bots_meta_and_charges_nothing(): void
    {
        $r = $this->addon('gb', 20)->assertOk()->json();

        $order = Order::findOrFail($r['order']['id']);
        $this->assertSame('topup', $order->type);
        $this->assertSame('pending', $order->status);
        $this->assertSame(100000, (int) $order->amount);
        $this->assertNull($order->plan_id);
        // The keys fulfilment, MoneyInFlight and the discount fence read — the bot's, not new ones.
        $this->assertSame($this->account->id, $order->meta['account_id']);
        $this->assertSame(20, $order->meta['add_gb']);
        $this->assertSame('miniapp', $order->meta['checkout']);
        $this->assertSame('add_gb', $order->meta['checkout_kind']);
        $this->assertSame('۲۰ گیگ حجم اضافه', $r['order']['title']);
        $this->assertSame('open', $r['order']['stage']);
        $this->assertFalse($r['reused']);

        $this->assertSame(500000, $this->wallet());
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, WalletTransaction::where('type', 'purchase')->count());
    }

    public function test_days_and_users_add_ons_carry_their_own_keys(): void
    {
        $days = $this->addon('days', 30)->assertOk()->json('order');
        $users = $this->addon('users', 3)->assertOk()->json('order');

        $this->assertSame(30000, $days['amount']);
        $this->assertSame(30, Order::find($days['id'])->meta['add_days']);
        $this->assertSame('add_days', $days['kind']);
        $this->assertSame(60000, $users['amount']);
        $this->assertSame(3, Order::find($users['id'])->meta['add_users']);
        $this->assertSame('۳ کاربر اضافه', $users['title']);
        $this->assertSame(500000, $this->wallet());
    }

    public function test_paying_the_add_on_invoice_through_checkout_changes_the_service(): void
    {
        $id = $this->addon('gb', 10)->json('order.id');

        $this->api('checkoutPay', ['order' => $id, 'expect' => 50000])->assertOk();

        $this->assertSame(450000, $this->wallet());
        $this->assertSame(1, Payment::where('order_id', $id)->where('status', 'confirmed')->count());
        $this->assertEquals(60, (float) $this->account->fresh()->data_limit_gb, 'fulfilment found the service through the meta keys the bot stamps');
    }

    public function test_the_same_add_on_asked_twice_is_one_invoice(): void
    {
        $first = $this->addon('gb', 20)->json('order.id');
        $again = $this->addon('gb', 20)->assertOk()->json();

        $this->assertSame($first, $again['order']['id']);
        $this->assertTrue($again['reused']);
        $this->assertSame(1, Order::where('type', 'topup')->count());

        // A different amount is a different invoice.
        $this->assertNotSame($first, $this->addon('gb', 30)->json('order.id'));
        $this->assertSame(2, Order::where('type', 'topup')->count());
    }

    public function test_an_invoice_drawn_before_the_price_moved_is_not_handed_back_at_the_old_price(): void
    {
        $first = $this->addon('gb', 20)->json('order');
        $this->panel->update(['price_per_gb' => 6000]);

        $second = $this->addon('gb', 20)->json('order');

        $this->assertNotSame($first['id'], $second['id']);
        $this->assertSame(120000, $second['amount']);
    }

    public function test_a_double_tap_while_the_first_is_running_is_told_to_wait(): void
    {
        $lock = Cache::lock('miniapp:addon:'.$this->user->id, 10);
        $this->assertTrue($lock->get());

        $this->addon('gb', 20)->assertStatus(429)->assertJson(['error' => 'درخواست قبلی شما در حال انجام است.']);

        $lock->release();
        $this->assertSame(0, Order::where('type', 'topup')->count());
    }

    public function test_an_amount_outside_the_range_is_refused_with_the_bots_sentence(): void
    {
        $this->addon('gb', 0)->assertStatus(422)->assertJson(['error' => '❌ مقدار نامعتبر است. یک عدد بین ۱ تا ۱۰۰۰۰ ارسال کنید.', 'code' => 'amount']);
        $this->addon('gb', 10001)->assertStatus(422);
        $this->addon('gb', 'abc')->assertStatus(422);
        $this->addon('gb', '۱.۵')->assertStatus(422);
        $this->addon('days', 3651)->assertStatus(422)->assertJson(['error' => '❌ مقدار نامعتبر است. یک عدد بین ۱ تا ۳۶۵۰ ارسال کنید.']);
        $this->addon('users', 101)->assertStatus(422)->assertJson(['error' => '❌ مقدار نامعتبر است. یک عدد بین ۱ تا ۱۰۰ ارسال کنید.']);
        $this->api('addonOrder', ['service' => $this->account->id, 'kind' => 'gb', 'amount' => ['x']])->assertStatus(422);
        $this->api('addonOrder', ['service' => $this->account->id, 'kind' => 'tb', 'amount' => 1])->assertStatus(422)->assertJson(['code' => 'kind']);

        $this->assertSame(0, Order::where('type', 'topup')->count());
    }

    public function test_persian_digits_are_read(): void
    {
        $order = $this->addon('gb', '۲۰')->assertOk()->json('order');

        $this->assertSame(100000, $order['amount']);
    }

    public function test_an_add_on_the_bot_would_refuse_is_refused_before_any_order_exists(): void
    {
        $this->account->update(['expires_at' => now()->subDay()]);
        $this->addon('gb', 10)->assertStatus(422)->assertJson(['code' => 'refused'])
            ->assertJsonPath('error', fn ($e) => str_contains($e, 'زمان این سرویس به پایان رسیده'));

        $this->account->update(['data_limit_gb' => null]);
        $this->addon('gb', 10)->assertStatus(422);

        $this->account->update(['expires_at' => null]);
        $this->addon('days', 10)->assertStatus(422);

        $this->account->update(['ip_limit' => 0]);
        $this->addon('users', 1)->assertStatus(422);

        $this->assertSame(0, Order::where('type', 'topup')->count());
    }

    public function test_a_server_that_closed_the_add_on_answers_403(): void
    {
        $this->panel->update(['meta' => ['sell_extra_gb' => false]]);

        $this->addon('gb', 10)->assertStatus(403)->assertJson(['code' => 'off']);

        $this->assertSame(0, Order::where('type', 'topup')->count());
    }

    public function test_another_customers_service_is_not_found_for_every_add_on_endpoint(): void
    {
        $theirs = $this->strangersService();

        $this->api('addons', ['service' => $theirs->id])->assertStatus(404);
        $this->addon('gb', 10, $theirs)->assertStatus(404);
        $this->addon('days', 10, $theirs)->assertStatus(404);
        $this->addon('users', 1, $theirs)->assertStatus(404);
        $this->api('addonOrder', ['kind' => 'gb', 'amount' => 1])->assertStatus(404);

        $this->assertSame(0, Order::where('type', 'topup')->count());
    }

    // ── change location ─────────────────────────────────────────────────

    public function test_move_targets_lists_the_other_server_with_the_cap_and_the_fee(): void
    {
        $this->shopSets(['location_change_price' => 25000, 'max_location_changes' => 2]);

        $r = $this->api('moveTargets', ['service' => $this->account->id])->assertOk()->json();

        $this->assertTrue($r['offered']);
        $this->assertSame(25000, $r['fee']);
        $this->assertSame(2, $r['cap']);
        $this->assertSame(0, $r['used']);
        $this->assertCount(1, $r['targets']);
        $this->assertSame($this->there->id, $r['targets'][0]['location']);
        $this->assertSame('هلند', $r['targets'][0]['name']);
        $this->assertSame(0, $r['targets'][0]['extra']);
        $this->assertFalse($r['targets'][0]['ruled']);
    }

    public function test_move_targets_says_why_there_is_nothing_to_offer(): void
    {
        $this->shopSets(['max_location_changes' => 1]);
        $this->account->update(['meta' => ['migrations' => 1]]);
        $cap = $this->api('moveTargets', ['service' => $this->account->id])->json();
        $this->assertFalse($cap['offered']);
        $this->assertSame('به سقف مجاز تغییر لوکیشن (1 بار) رسیده‌اید.', $cap['reason']);
        $this->assertSame(1, $cap['used']);

        $this->account->update(['meta' => []]);
        $this->tenant->update(['switches' => ['location_change' => false]]);
        $off = $this->api('moveTargets', ['service' => $this->account->id])->json();
        $this->assertFalse($off['offered']);
        $this->assertSame('تغییر لوکیشن در این فروشگاه فعال نیست.', $off['reason']);
    }

    public function test_a_route_with_its_own_ratio_shows_what_is_kept_after_it(): void
    {
        PanelTransferRule::create([
            'tenant_id' => $this->tenant->id, 'from_panel_id' => $this->panel->id, 'to_panel_id' => $this->other->id,
            'allowed' => true, 'volume_ratio' => 0.5, 'time_ratio' => null,
        ]);

        $target = $this->api('moveTargets', ['service' => $this->account->id])->json('targets.0');
        $this->assertTrue($target['ruled']);
        $this->assertEqualsWithDelta(25.0, $target['keptGb'], 0.01);

        $p = $this->api('movePreview', ['service' => $this->account->id, 'location' => $this->there->id])->assertOk()->json();
        $this->assertEqualsWithDelta(50.0, $p['before']['gb'], 0.01);
        $this->assertEqualsWithDelta(25.0, $p['after']['gb'], 0.01);
        $this->assertNotEmpty($p['lines']);
        $this->assertTrue($p['ruled']);
        $this->assertSame(32, strlen($p['token']));
    }

    public function test_a_free_move_is_provisioned_on_the_confirm_like_the_bots_tap(): void
    {
        $token = $this->api('movePreview', ['service' => $this->account->id, 'location' => $this->there->id])->assertOk()->json('token');

        $r = $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => $token])
            ->assertOk()->json();

        $this->assertTrue($r['moved']);
        $order = Order::where('type', 'migrate')->firstOrFail();
        $this->assertSame(0, (int) $order->amount);
        $this->assertSame($this->account->id, $order->meta['account_id']);
        $this->assertSame($this->there->id, $order->meta['location_id']);
        $this->assertTrue($order->meta['migrate']);
        $this->assertNotSame('pending', $order->fresh()->status, 'markPaid ran: the move is being provisioned');
        $this->assertSame(0, Payment::count(), 'a free move has no payment row, as in the bot');
        $this->assertSame(500000, $this->wallet());
    }

    public function test_a_move_with_money_in_flight_is_refused_in_words_about_the_move(): void
    {
        Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->account->bot_user_id, 'plan_id' => $this->account->order->plan_id,
            'type' => 'migrate', 'status' => 'provisioning', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['account_id' => $this->account->id, 'location_id' => $this->there->id, 'migrate' => true],
        ]);
        $token = $this->api('movePreview', ['service' => $this->account->id, 'location' => $this->there->id])->assertOk()->json('token');

        $r = $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => $token])
            ->assertStatus(422)->json();

        $this->assertSame('in_flight', $r['code']);
        $this->assertStringContainsString('لوکیشن سرویس عوض نمی‌شود', $r['error']);
        $this->assertStringNotContainsString('حذف', $r['error'], 'it is a move being refused, not a delete');
        $this->assertSame(1, Order::where('type', 'migrate')->count());
    }

    /** The service unlimited, and the other server sold only as a cheaper 10 GB plan. */
    private function unlimitedHereCappedThere(): Plan
    {
        $this->plan->update(['data_limit_gb' => null, 'price_retail' => 144000]);
        $this->plan->locations()->detach($this->there->id);
        $this->account->update(['data_limit_gb' => null, 'used_traffic_bytes' => 0]);

        $capped = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $this->plan->category_id, 'name' => 'NL 10GB',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => 60000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $capped->locations()->sync([$this->there->id => ['price_delta' => 0]]);

        return $capped;
    }

    public function test_an_unlimited_service_moves_onto_a_capped_server_with_that_plans_volume(): void
    {
        $capped = $this->unlimitedHereCappedThere();

        $p = $this->api('movePreview', ['service' => $this->account->id, 'location' => $this->there->id])->assertOk()->json();
        $this->assertEqualsWithDelta(10.0, $p['capGb'], 0.001);
        $this->assertNull($p['before']['gb'], 'unlimited before');
        $this->assertEqualsWithDelta(10.0, $p['after']['gb'], 0.001);
        $this->assertStringContainsString('نامحدود ← ۱۰ گیگ', implode("\n", $p['lines']));

        $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => $p['token']])->assertOk();

        $moved = $this->account->fresh();
        $this->assertSame($this->there->id, (int) $moved->location_id);
        $this->assertSame(10.0, (float) $moved->data_limit_gb);
        $this->assertSame($capped->id, $moved->currentPlan()?->id);
    }

    public function test_a_confirm_drawn_before_the_capped_plans_volume_changed_is_refused(): void
    {
        $capped = $this->unlimitedHereCappedThere();
        $token = $this->api('movePreview', ['service' => $this->account->id, 'location' => $this->there->id])->json('token');
        $capped->update(['data_limit_gb' => 5]);

        $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => $token])
            ->assertStatus(409);
        $this->assertNull(ProvisioningService::remainingGb($this->account->fresh()));
    }

    public function test_the_mini_apps_renewal_after_the_move_is_the_capped_plan_at_its_price(): void
    {
        $capped = $this->unlimitedHereCappedThere();
        $token = $this->api('movePreview', ['service' => $this->account->id, 'location' => $this->there->id])->json('token');
        $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => $token])->assertOk();

        $this->api('renewOpen', ['id' => $this->account->id])->assertOk();

        $renewal = Order::where('type', 'renew')->latest('id')->firstOrFail();
        $this->assertSame($capped->id, (int) $renewal->plan_id);
        $this->assertSame(60000, (int) $renewal->amount);
    }

    public function test_a_priced_move_answers_the_invoice_and_charges_nothing(): void
    {
        $this->shopSets(['location_change_price' => 25000]);
        $p = $this->api('movePreview', ['service' => $this->account->id, 'location' => $this->there->id])->json();
        $this->assertSame(25000, $p['total']);
        $this->assertFalse($p['free']);

        $r = $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => $p['token']])
            ->assertOk()->json();

        $this->assertFalse($r['moved']);
        $this->assertSame(25000, $r['order']['amount']);
        $this->assertSame('open', $r['order']['stage']);
        $this->assertSame('move', $r['order']['kind']);
        $order = Order::findOrFail($r['order']['id']);
        $this->assertSame('migrate', $order->type);
        $this->assertSame('pending', $order->status);
        $this->assertSame($this->account->id, $order->meta['account_id']);
        $this->assertSame($this->there->id, $order->meta['location_id']);
        $this->assertSame($this->plan->id, $order->plan_id);
        $this->assertSame(500000, $this->wallet());
        $this->assertSame(0, Payment::count());

        // The same confirm again is the same invoice.
        $again = $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => $p['token']])->json();
        $this->assertSame($r['order']['id'], $again['order']['id']);
        $this->assertSame(1, Order::where('type', 'migrate')->count());
    }

    public function test_a_confirm_whose_terms_have_moved_is_answered_409_with_the_new_preview(): void
    {
        $this->shopSets(['location_change_price' => 25000]);
        $p = $this->api('movePreview', ['service' => $this->account->id, 'location' => $this->there->id])->json();

        $this->shopSets(['location_change_price' => 40000]);
        $r = $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => $p['token']])
            ->assertStatus(409)->json();

        $this->assertSame('terms_changed', $r['code']);
        $this->assertSame('⚠️ شرایط انتقال به «هلند» تغییر کرده است.', $r['error']);
        $this->assertSame(40000, $r['preview']['total']);
        $this->assertNotSame($p['token'], $r['preview']['token']);
        $this->assertSame(0, Order::where('type', 'migrate')->count());

        // Shown the new figures, the customer confirms them.
        $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => $r['preview']['token']])->assertOk();
        $this->assertSame(40000, (int) Order::where('type', 'migrate')->value('amount'));
    }

    public function test_a_route_ratio_edited_between_preview_and_confirm_stops_the_move(): void
    {
        $rule = PanelTransferRule::create([
            'tenant_id' => $this->tenant->id, 'from_panel_id' => $this->panel->id, 'to_panel_id' => $this->other->id,
            'allowed' => true, 'volume_ratio' => 0.9, 'time_ratio' => null,
        ]);
        $token = $this->api('movePreview', ['service' => $this->account->id, 'location' => $this->there->id])->json('token');

        $rule->update(['volume_ratio' => 0.3]);

        $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => $token])
            ->assertStatus(409)->assertJson(['code' => 'terms_changed']);
        $this->assertSame(0, Order::where('type', 'migrate')->count());
    }

    public function test_a_missing_or_forged_token_moves_nothing(): void
    {
        $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id])->assertStatus(409);
        $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => str_repeat('a', 32)])->assertStatus(409);
        $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => ['x']])->assertStatus(409);

        $this->assertSame(0, Order::where('type', 'migrate')->count());
    }

    public function test_a_destination_the_customer_was_never_offered_is_refused(): void
    {
        $hidden = $this->panel('مخفی', ['shop_hidden' => false]);
        $hidden->update(['audience' => 'reseller']);
        $node = $this->node($hidden, 'HID');
        $this->plan->locations()->attach($node->id, ['price_delta' => 0]);

        foreach ([$node->id, $this->here->id, 999999, 0] as $loc) {
            $this->api('movePreview', ['service' => $this->account->id, 'location' => $loc])
                ->assertStatus(422)->assertJson(['error' => 'لوکیشن نامعتبر.', 'code' => 'gone']);
            $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $loc, 'token' => 'x'])->assertStatus(422);
        }
        $this->assertSame(0, Order::where('type', 'migrate')->count());
    }

    public function test_the_cap_the_switch_and_the_shops_hold_each_stop_the_move(): void
    {
        $this->shopSets(['max_location_changes' => 1]);
        $token = $this->api('movePreview', ['service' => $this->account->id, 'location' => $this->there->id])->json('token');
        $this->account->update(['meta' => ['migrations' => 1]]);
        $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => $token])
            ->assertStatus(422)->assertJson(['code' => 'cap', 'error' => 'به سقف مجاز تغییر لوکیشن (1 بار) رسیده‌اید.']);

        $this->account->update(['meta' => []]);
        $this->tenant->update(['switches' => ['location_change' => false]]);
        $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => $token])
            ->assertStatus(403)->assertJson(['code' => 'off']);
        $this->api('movePreview', ['service' => $this->account->id, 'location' => $this->there->id])->assertStatus(403);

        $this->assertSame(0, Order::where('type', 'migrate')->count());
    }

    public function test_a_service_with_money_in_flight_is_not_moved_a_second_time(): void
    {
        $token = $this->api('movePreview', ['service' => $this->account->id, 'location' => $this->there->id])->json('token');
        Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $this->plan->id,
            'type' => 'migrate', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['account_id' => $this->account->id, 'location_id' => $this->there->id, 'migrate' => true],
        ]);

        $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => $token])
            ->assertStatus(422)->assertJson(['code' => 'in_flight']);
        $this->assertSame(1, Order::where('type', 'migrate')->count());
    }

    public function test_a_double_tap_on_the_confirm_is_told_to_wait(): void
    {
        $token = $this->api('movePreview', ['service' => $this->account->id, 'location' => $this->there->id])->json('token');
        // The bot's tap takes the same per-service lock, so a tap there also makes this one wait.
        $lock = Cache::lock('move:'.$this->account->id, 10);
        $this->assertTrue($lock->get());

        $this->api('moveConfirm', ['service' => $this->account->id, 'location' => $this->there->id, 'token' => $token])->assertStatus(429);

        $lock->release();
        $this->assertSame(0, Order::where('type', 'migrate')->count());
    }

    public function test_another_customers_service_cannot_be_moved_or_previewed(): void
    {
        $theirs = $this->strangersService();

        foreach (['moveTargets', 'movePreview', 'moveConfirm'] as $path) {
            $this->api($path, ['service' => $theirs->id, 'location' => $this->there->id, 'token' => 'x'])->assertStatus(404);
        }
        $this->assertSame(0, Order::where('type', 'migrate')->count());
    }

    public function test_a_service_with_no_plan_is_told_why_it_cannot_move(): void
    {
        $this->account->order->update(['plan_id' => null]);

        $r = $this->api('moveTargets', ['service' => $this->account->id])->json();

        $this->assertFalse($r['offered']);
        $this->assertStringContainsString('روی پلن مشخصی فروخته نشده', $r['reason']);
        $this->api('movePreview', ['service' => $this->account->id, 'location' => $this->there->id])->assertStatus(422)->assertJson(['code' => 'no_plan']);
    }

    public function test_a_request_without_a_valid_signature_reaches_nothing(): void
    {
        foreach (['addons', 'addonOrder', 'moveTargets', 'movePreview', 'moveConfirm'] as $path) {
            $this->postJson("/app/{$this->tenant->slug}/api/{$path}", ['initData' => 'forged', 'service' => $this->account->id, 'kind' => 'gb', 'amount' => 1])
                ->assertStatus(401);
        }
        $this->assertSame(0, Order::whereIn('type', ['topup', 'migrate'])->count());
    }
}
