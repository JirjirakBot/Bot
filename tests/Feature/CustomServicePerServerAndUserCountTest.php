<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\AdminServiceScreen;
use App\Bot\Screens\DiscountEntryScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\InvoiceView;
use App\Support\ReceiptNotice;
use App\Support\UserCount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «سرویس دلخواه» made seller-shaped, and the user count chosen at purchase.
 *
 *  · the name is the shop's own — one BotText, read by every screen that names the product;
 *  · the custom build is switched on and priced PER SERVER, and the wizard offers only those servers;
 *  · a plan's location page can start the wizard with the location already chosen;
 *  · «👥 تعداد کاربر» is a step of the custom build and an optional chooser on a plan's invoice, only
 *    on panels that enforce the cap, priced per extra user, applied at provisioning and kept by a
 *    renewal;
 *  · an admin can set one service's count from its card, audited.
 */
class CustomServicePerServerAndUserCountTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 700;

    private const OTHER = 701;

    private Tenant $tenant;

    private Panel $xui;

    private Panel $xui2;

    private Panel $marzban;

    private Location $lx;

    private Location $ly;

    private Location $lm;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$ipLimits = [];
        FakePanelAdapter::$failPanelIds = [];

        $this->tenant = Tenant::create([
            'slug' => 'cs', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:CS', 'bot_username' => 'csbot', 'webhook_secret' => 'cs',
            'branding' => [
                'name' => 'Shop', 'admin_ids' => [self::ADMIN],
                'price_per_gb' => 1000, 'price_per_day' => 100, 'price_per_user' => 10000,
            ],
            'switches' => ['custom_service' => true, 'service_name' => false],
        ]);
        foreach ([self::ADMIN => 'Admin', self::CUSTOMER => 'C', self::OTHER => 'O'] as $tid => $name) {
            BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => $tid, 'first_name' => $name]);
        }

        $this->xui = $this->panel('XUI', '3x-ui');
        $this->xui2 = $this->panel('XUI2', '3x-ui');
        $this->marzban = $this->panel('MZ', 'marzban');
        $this->lx = $this->location($this->xui, 'DE');
        $this->ly = $this->location($this->xui2, 'NL');
        $this->lm = $this->location($this->marzban, 'FI');

        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => 'Monthly',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'], 'ip_limit' => 1,
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->sync([$this->lx->id => ['price_delta' => 0]]);
    }

    private function panel(string $name, string $type): Panel
    {
        return Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => $type, 'name' => $name,
            'base_url' => 'http://'.strtolower($name).'.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    private function location(Panel $panel, string $name): Location
    {
        return Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => $name, 'external_ref' => (string) $panel->id,
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
    }

    private function brand(array $changes): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->fresh()->branding, $changes)]);
        $this->tenant->refresh();
    }

    private function user(int $tid = self::CUSTOMER): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', $tid)->firstOrFail();
    }

    private function arm(array $meta, int $tid = self::CUSTOMER): void
    {
        $user = $this->user($tid);
        $user->update(['meta' => array_merge($user->meta ?? [], $meta)]);
    }

    /** A custom wizard with every answer but the location given. */
    private function answered(array $extra = []): void
    {
        $this->arm(['awaiting' => null, 'custom_wizard' => array_merge(['gb' => 10, 'days' => 30, 'name' => 'ali'], $extra)]);
    }

    private function tap(string $data, int $from = self::CUSTOMER): string
    {
        return $this->dispatch(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(string $text, int $from = self::CUSTOMER): string
    {
        return $this->dispatch(['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function soldOrder(Location $location): Order
    {
        return Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user()->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => ['location_id' => $location->id],
        ]);
    }

    private function orders()
    {
        return Order::where('tenant_id', $this->tenant->id)->orderBy('id');
    }

    // ── 1. the name ─────────────────────────────────────────────────────────────────────────

    public function test_the_renamed_custom_service_is_called_that_everywhere(): void
    {
        $this->brand(['texts' => ['custom_service_name' => 'پکیج ویژه']]);

        $menu = $this->tap('menu:buy');
        $this->assertStringContainsString('🛠 پکیج ویژه', $menu, 'the buy-menu button');
        $this->assertStringContainsString('custom:start', $menu);
        $this->assertStringNotContainsString('سرویس دلخواه', $menu);

        $this->assertStringContainsString('🛠 پکیج ویژه', $this->tap('custom:start'), 'the wizard is headed with it');

        // The order, its invoice, the service it becomes, the admin alert and the receipt caption.
        $this->answered();
        $this->tap("customloc:{$this->lx->id}");
        $order = $this->orders()->firstOrFail();
        $this->assertStringContainsString('پکیج ویژه', InvoiceView::text($order));
        $this->assertStringContainsString('۳۰ روز', InvoiceView::text($order), 'a redrawn custom invoice states the build, not «پلن: —»');

        $order->update(['status' => 'paid']);
        $account = app(ProvisioningService::class)->provision($order->fresh());
        $this->assertSame('پکیج ویژه', AdminServiceScreen::planLabel($account->fresh()));
        $this->assertStringContainsString('پکیج ویژه', ProvisionAccountJob::adminSaleMessage($order->fresh(), $account->fresh()));

        $payment = Payment::create([
            'tenant_id' => $this->tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => (int) $order->amount, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);
        $this->assertStringContainsString('پکیج ویژه', ReceiptNotice::caption($payment->fresh()));

        // The button has its own text, defaulting to «🛠 {name}».
        $this->brand(['texts' => ['custom_service_name' => 'پکیج ویژه', 'custom_service_button' => '✨ بساز: {name}']]);
        $this->assertStringContainsString('✨ بساز: پکیج ویژه', $this->tap('menu:buy'));
    }

    public function test_both_texts_are_editable_from_the_texts_screen(): void
    {
        $list = $this->tap('admin:texts', self::ADMIN);
        $this->assertStringContainsString('txtedit:bot:custom_service_name', $list);
        $this->assertStringContainsString('txtedit:bot:custom_service_button', $list);
        $this->assertStringContainsString('txtedit:bot:custom_service_name', $this->tap('admin:tiers', self::ADMIN), 'and from the custom-service settings');
    }

    // ── 2. per server ───────────────────────────────────────────────────────────────────────

    public function test_a_server_switched_off_is_not_offered_and_a_stale_tap_is_refused(): void
    {
        $this->xui2->update(['meta' => ['custom_off' => true]]);
        $this->arm(['awaiting' => 'customname', 'custom_wizard' => ['gb' => 10, 'days' => 30]]);

        $picker = $this->type('ali');
        $this->assertStringContainsString("customloc:{$this->lx->id}", $picker);
        $this->assertStringNotContainsString("customloc:{$this->ly->id}", $picker);

        $this->tap("customloc:{$this->ly->id}");
        $this->assertSame(0, $this->orders()->count(), 'a server switched off refuses a tap from an older message');

        $this->tap("customloc:{$this->lx->id}");
        $this->assertSame($this->lx->id, (int) $this->orders()->firstOrFail()->meta['location_id']);
    }

    public function test_the_switch_is_on_the_panel_card_and_on_the_custom_servers_list(): void
    {
        $card = $this->tap("panelsale:{$this->xui->id}", self::ADMIN);
        $this->assertStringContainsString("panelcustom:{$this->xui->id}", $card);
        $this->assertStringContainsString("peset:cgb:{$this->xui->id}", $card);

        $this->tap("panelcustom:{$this->xui->id}", self::ADMIN);
        $this->assertFalse($this->xui->fresh()->sellsCustom());

        $list = $this->tap('cspanels', self::ADMIN);
        $this->assertStringContainsString("cspanel:{$this->xui->id}", $list);
        $this->assertStringContainsString("cspanel:{$this->marzban->id}", $list);
        $this->tap("cspanel:{$this->xui->id}", self::ADMIN);
        $this->assertTrue($this->xui->fresh()->sellsCustom());

        // A customer can do neither.
        $this->tap("cspanel:{$this->xui->id}");
        $this->tap("panelcustom:{$this->xui->id}");
        $this->assertTrue($this->xui->fresh()->sellsCustom());
        $this->assertSame(2, AuditLog::where('tenant_id', $this->tenant->id)->where('action', 'panel.custom_toggled')->count());
    }

    public function test_a_servers_own_custom_price_outranks_the_shop_price_and_clears_with_a_dash(): void
    {
        $this->tap("peset:cgb:{$this->xui->id}", self::ADMIN);
        $this->type('2000', self::ADMIN);
        $this->assertSame(2000, $this->xui->fresh()->customPerGb());

        $this->answered();
        $this->tap("customloc:{$this->lx->id}");
        $this->assertSame(10 * 2000 + 30 * 100, (int) $this->orders()->firstOrFail()->amount);

        $this->tap("peset:cgb:{$this->xui->id}", self::ADMIN);
        $this->type('-', self::ADMIN);
        $this->assertNull($this->xui->fresh()->customPerGb());

        $this->answered();
        $this->tap("customloc:{$this->lx->id}");
        $this->assertSame(10 * 1000 + 30 * 100, (int) $this->orders()->get()->last()->amount);
    }

    // ── 3. the server's plan list ────────────────────────────────────────────────────────────────

    public function test_the_servers_plan_list_starts_the_wizard_with_the_location_chosen(): void
    {
        $page = $this->tap("buypc:{$this->xui->id}:{$this->plan->category_id}");
        $this->assertStringContainsString("custom:loc:{$this->lx->id}", $page);

        $this->tap("custom:loc:{$this->lx->id}");
        $user = $this->user();
        $this->assertSame('customgb', $user->meta['awaiting']);
        $this->assertSame($this->lx->id, $user->meta['custom_wizard']['location']);

        $this->type('10');
        $this->assertSame($this->lx->id, $this->user()->meta['custom_wizard']['location'], 'the volume step keeps the chosen location');
        $this->type('30');
        $out = $this->type('ali');

        $this->assertStringNotContainsString('customloc:', $out, 'no location step');
        $order = $this->orders()->firstOrFail();
        $this->assertSame($this->lx->id, (int) $order->meta['location_id']);
        $this->assertSame(10 * 1000 + 30 * 100, (int) $order->amount);
    }

    public function test_no_entry_where_the_server_is_off_and_a_stale_entry_is_refused(): void
    {
        $this->xui->update(['meta' => ['custom_off' => true]]);

        $this->assertStringNotContainsString('custom:loc:', $this->tap("buypc:{$this->xui->id}:{$this->plan->category_id}"));

        $out = $this->tap("custom:loc:{$this->lx->id}");
        $this->assertStringContainsString('در دسترس نیست', $out);
        $this->assertArrayNotHasKey('custom_wizard', $this->user()->meta ?? []);

        // …and with the shop-wide switch off, none at all.
        $this->xui->update(['meta' => []]);
        $this->tenant->update(['switches' => ['custom_service' => false, 'service_name' => false]]);
        $this->assertStringNotContainsString('custom:loc:', $this->tap("buypc:{$this->xui->id}:{$this->plan->category_id}"));
    }

    public function test_a_forged_location_is_refused(): void
    {
        $other = Tenant::create([
            'slug' => 'b', 'name' => 'B', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:B', 'bot_username' => 'bbot', 'webhook_secret' => 'b',
        ]);
        $foreignPanel = Panel::create(['tenant_id' => $other->id, 'type' => '3x-ui', 'name' => 'F', 'base_url' => 'http://f.test', 'status' => 'active', 'audience' => 'all']);
        $foreign = Location::create(['tenant_id' => $other->id, 'panel_id' => $foreignPanel->id, 'name' => 'F', 'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true]);

        $this->tap("custom:loc:{$foreign->id}");
        $this->assertArrayNotHasKey('custom_wizard', $this->user()->meta ?? []);

        $this->answered(['location' => $foreign->id]);
        $this->tap('customrand');
        $this->assertSame(0, $this->orders()->count());
    }

    // ── 4. the user count in the custom build ───────────────────────────────────────────────

    public function test_the_user_count_step_is_asked_only_on_ip_limit_panels_and_priced_per_extra_user(): void
    {
        $this->brand([UserCount::KEY => ['custom' => true], 'custom_limits' => ['max_users' => 5, 'base_users' => 1]]);

        // Marzban does not enforce a count: no step, the order is built straight away.
        $this->answered();
        $this->tap("customloc:{$this->lm->id}");
        $mz = $this->orders()->firstOrFail();
        $this->assertArrayNotHasKey('ip_limit', $mz->meta);

        // 3x-ui does: the grid, and no order yet.
        $this->answered();
        $grid = $this->tap("customloc:{$this->lx->id}");
        $this->assertStringContainsString('customusr:1', $grid);
        $this->assertStringContainsString('customusr:5', $grid);
        $this->assertStringNotContainsString('customusr:6', $grid);
        $this->assertSame(1, $this->orders()->count());

        $this->tap('customusr:6');
        $this->assertSame(1, $this->orders()->count(), 'above the shop\'s maximum is refused');

        $this->tap('customusr:3');
        $order = $this->orders()->get()->last();
        $this->assertSame(10 * 1000 + 30 * 100 + 2 * 10000, (int) $order->amount);
        $this->assertSame(3, $order->meta['ip_limit']);
        $this->assertSame(2, $order->meta['users_extra']);
        $this->assertStringContainsString('👥', InvoiceView::text($order));

        // …and the panel is told: the spec carries the count, the account records it.
        $order->update(['status' => 'paid']);
        $account = app(ProvisioningService::class)->provision($order->fresh());
        $this->assertSame(3, end(FakePanelAdapter::$createdSpecs)->ipLimit);
        $this->assertSame(3, (int) $account->fresh()->ip_limit);
    }

    public function test_without_the_switch_a_custom_build_has_no_count_as_before(): void
    {
        $this->answered();
        $out = $this->tap("customloc:{$this->lx->id}");
        $this->assertStringNotContainsString('customusr:', $out);

        $order = $this->orders()->firstOrFail();
        $order->update(['status' => 'paid']);
        app(ProvisioningService::class)->provision($order->fresh());
        $this->assertNull(end(FakePanelAdapter::$createdSpecs)->ipLimit);

        // A stale `customusr:` tap with the step off cannot build anything.
        $this->answered(['location' => $this->lx->id]);
        $this->tap('customusr:3');
        $this->assertSame(1, $this->orders()->count());
    }

    // ── 5. the user count on a plan's invoice ───────────────────────────────────────────────

    public function test_the_plan_invoice_chooser_prices_discounts_provisions_and_renewal_keeps_the_count(): void
    {
        $this->brand([UserCount::KEY => ['plans' => [$this->plan->id]], 'custom_limits' => ['max_users' => 4]]);

        $invoice = $this->tap("buypp:{$this->lx->panel_id}:{$this->plan->id}");
        $order = $this->orders()->firstOrFail();
        $this->assertStringContainsString("ousers:{$order->id}", $invoice);

        $pick = $this->tap("ousers:{$order->id}");
        $this->assertStringContainsString("ouset:{$order->id}:4", $pick);
        $this->assertStringNotContainsString("ouset:{$order->id}:5", $pick);

        $out = $this->tap("ouset:{$order->id}:3");
        $order->refresh();
        $this->assertSame(120000, (int) $order->amount);
        $this->assertSame(3, $order->meta['ip_limit']);
        $this->assertStringNotContainsString("family:{$order->id}", $out, 'family is closed while a count is chosen');
        $this->assertStringNotContainsString("giftbuy:{$order->id}", $out, 'and so is the gift');

        $this->tap("familyset:{$order->id}:3");
        $this->assertArrayNotHasKey('family_qty', $order->fresh()->meta);

        // A discount code is re-applied to the new total each time the count changes.
        DiscountCode::create(['tenant_id' => $this->tenant->id, 'code' => 'OFF', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
        $this->assertTrue(app(DiscountEntryScreen::class)->autoApply($this->tenant, $this->user(), $order->fresh(), 'OFF'));
        $this->assertSame(108000, (int) $order->fresh()->amount);
        $this->tap("ouset:{$order->id}:2");
        $this->assertSame(99000, (int) $order->fresh()->amount);
        $this->tap("ouset:{$order->id}:1");
        $this->assertSame(90000, (int) $order->fresh()->amount);
        $this->assertArrayNotHasKey('ip_limit', $order->fresh()->meta, 'the plan\'s own count needs no override');

        $this->tap("ouset:{$order->id}:5");
        $this->assertSame(90000, (int) $order->fresh()->amount, 'above the maximum is refused');
        $this->tap("ouset:{$order->id}:3", self::OTHER);
        $this->assertSame(90000, (int) $order->fresh()->amount, 'another customer cannot touch this invoice');

        $this->tap("ouset:{$order->id}:3");
        $this->assertSame(108000, (int) $order->fresh()->amount);

        // Provisioned with the chosen count…
        $order->fresh()->update(['status' => 'paid']);
        $account = app(ProvisioningService::class)->provision($order->fresh());
        $this->assertSame(3, end(FakePanelAdapter::$createdSpecs)->ipLimit);
        $this->assertSame(3, (int) $account->fresh()->ip_limit);

        // …and a renewal keeps it, without re-writing the panel's count.
        $renew = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user()->id, 'plan_id' => $this->plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'location_id' => $this->lx->id],
        ]);
        app(ProvisioningService::class)->renew($renew);
        $this->assertSame(3, (int) $account->fresh()->ip_limit);
        $this->assertArrayNotHasKey((string) $account->external_id, FakePanelAdapter::$ipLimits);
    }

    public function test_the_chooser_is_offered_only_where_opened_and_on_an_enforcing_panel(): void
    {
        // Closed: neither the plan nor the shop opened it.
        $this->tap("buypp:{$this->lx->panel_id}:{$this->plan->id}");
        $order = $this->orders()->firstOrFail();
        $this->assertNull(UserCount::planChoice($this->tenant, $order));
        $this->tap("ouset:{$order->id}:3");
        $this->assertSame(100000, (int) $order->fresh()->amount, 'a forged tap is refused');

        // Shop-wide on, but the plan's server ignores the cap.
        $this->brand([UserCount::KEY => ['buy' => true]]);
        $this->plan->locations()->sync([$this->lm->id => ['price_delta' => 0]]);
        $this->tap("buypp:{$this->lm->panel_id}:{$this->plan->id}");
        $this->assertNull(UserCount::planChoice($this->tenant, $this->orders()->get()->last()));

        // An unlimited plan (no count to start from) has nothing to choose.
        $this->plan->update(['ip_limit' => null]);
        $this->plan->locations()->sync([$this->lx->id => ['price_delta' => 0]]);
        $this->tap("buypp:{$this->lx->panel_id}:{$this->plan->id}");
        $this->assertNull(UserCount::planChoice($this->tenant, $this->orders()->get()->last()));
    }

    public function test_the_seller_opens_the_chooser_per_plan_or_shop_wide(): void
    {
        $this->assertStringContainsString('ucntcustom', $this->tap('admin:usercount', self::ADMIN));

        $this->tap('ucntcustom', self::ADMIN);
        $this->assertTrue(UserCount::settings($this->tenant->fresh())['custom']);

        $list = $this->tap('ucntplans:0', self::ADMIN);
        $this->assertStringContainsString("ucntplan:{$this->plan->id}:0", $list);
        $this->tap("ucntplan:{$this->plan->id}:0", self::ADMIN);
        $this->assertSame([$this->plan->id], UserCount::settings($this->tenant->fresh())['plans']);

        // From the plan's own card too.
        $this->assertStringContainsString("planusers:{$this->plan->id}", $this->tap("planadv:{$this->plan->id}", self::ADMIN));
        $this->tap("planusers:{$this->plan->id}", self::ADMIN);
        $this->assertSame([], UserCount::settings($this->tenant->fresh())['plans']);

        $this->tap('ucntbuy', self::ADMIN);
        $this->assertTrue(UserCount::openOnPlan($this->tenant->fresh(), $this->plan->id));

        // The range lives with the other custom-build limits, step by step.
        $this->tap('cslimset:max_users', self::ADMIN);
        $this->type('6', self::ADMIN);
        $this->assertSame(6, UserCount::range($this->tenant->fresh())['max']);
        $this->tap('cslimset:max_users', self::ADMIN);
        $this->type('25', self::ADMIN);
        $this->assertSame(6, UserCount::range($this->tenant->fresh())['max'], 'outside the bounds is refused');

        // A customer reaches none of it.
        $this->tap('ucntbuy');
        $this->tap("ucntplan:{$this->plan->id}:0");
        $this->assertTrue(UserCount::settings($this->tenant->fresh())['buy']);
        $this->assertSame([], UserCount::settings($this->tenant->fresh())['plans']);
    }

    // ── 6. an admin, on one service ─────────────────────────────────────────────────────────

    public function test_an_admin_sets_one_services_user_count_through_the_panel_with_an_audit_line(): void
    {
        $account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user()->id, 'panel_id' => $this->xui->id,
            'order_id' => $this->soldOrder($this->lx)->id, 'location_id' => $this->lx->id, 'external_id' => 'svcA', 'status' => 'active', 'ip_limit' => 1,
            'expires_at' => now()->addDays(10),
        ]);

        $this->assertStringContainsString("asvcusers:{$account->id}", $this->tap("asvc:{$account->id}", self::ADMIN));

        // A customer cannot arm it.
        $this->tap("asvcusers:{$account->id}");
        $this->assertNull($this->user()->meta['awaiting'] ?? null);

        $this->tap("asvcusers:{$account->id}", self::ADMIN);
        $this->assertSame("asvcusers:{$account->id}", $this->user(self::ADMIN)->meta['awaiting']);

        $this->type('0', self::ADMIN);
        $this->assertSame("asvcusers:{$account->id}", $this->user(self::ADMIN)->meta['awaiting'], 'zero is re-asked');

        $this->type('۴', self::ADMIN);
        $this->assertSame(4, FakePanelAdapter::$ipLimits['svcA']);
        $this->assertSame(4, (int) $account->fresh()->ip_limit);
        $log = AuditLog::where('tenant_id', $this->tenant->id)->where('action', 'service.ip_limit_set')->firstOrFail();
        $this->assertSame(['before' => 1, 'after' => 4], $log->changes);
    }

    public function test_no_count_button_on_a_panel_that_ignores_it(): void
    {
        $account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user()->id, 'panel_id' => $this->marzban->id,
            'order_id' => $this->soldOrder($this->lm)->id, 'location_id' => $this->lm->id, 'external_id' => 'svcM', 'status' => 'active',
        ]);

        $this->assertStringNotContainsString('asvcusers:', $this->tap("asvc:{$account->id}", self::ADMIN));
        $this->tap("asvcusers:{$account->id}", self::ADMIN);
        $this->assertNull($this->user(self::ADMIN)->meta['awaiting'] ?? null);
    }
}
