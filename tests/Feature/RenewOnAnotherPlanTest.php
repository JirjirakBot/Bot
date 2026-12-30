<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\InvoiceScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\PanelServiceSync;
use App\Services\Provisioning\ProvisioningService;
use App\Services\RefundService;
use App\Services\WalletService;
use App\Support\InboundMode;
use App\Support\RenewMode;
use App\Support\Switches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🔁 تمدید با پلن دیگر» — renewing a service on another plan of the same category.
 *
 * The request: «۱۰ گیگ خریده، الان می‌خواد ۲۰ گیگ تمدید کنه». A renewal extends the account that is
 * already there, so the only plans offered are the ones that can become THIS service: same category,
 * same server, same kind, and the same way of renewing — a capped plan for a capped service, a dated
 * one for a dated one. Off by default; the shop turns it on.
 */
class RenewOnAnotherPlanTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 7422;

    private const TOKEN = '123456:OTHER_PLAN';

    private Tenant $tenant;

    private Account $account;

    private Location $location;

    private Category $category;

    /** @var array<string, Plan> */
    private array $plans = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'otherplan', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'otherplanbot',
            'branding' => ['admin_ids' => [999]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $this->category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $otherCategory = Category::create(['tenant_id' => $this->tenant->id, 'name' => '3m', 'is_visible' => true]);

        $this->plans['10'] = $this->plan('10GB', 10, 30, 50000);
        $this->plans['20'] = $this->plan('20GB', 20, 30, 80000);
        $this->plans['unlimited'] = $this->plan('Unlimited', 0, 30, 150000);
        $this->plans['forever'] = $this->plan('10GB-forever', 10, 0, 60000);
        $this->plans['hidden'] = $this->plan('20GB-off', 20, 30, 70000, ['is_active' => false]);
        $this->plans['3m'] = $this->plan('20GB-3m', 20, 90, 200000, ['category_id' => $otherCategory->id]);

        // The same category on another server: a renewal cannot move the account there.
        $p2 = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P2',
            'base_url' => 'http://p2.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $nl = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $p2->id, 'name' => 'NL', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $this->plans['elsewhere'] = $this->plan('30GB-NL', 30, 30, 90000, [], $nl);

        $user = BotUser::create([
            'tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali', 'wallet_balance' => 0,
        ]);
        $sold = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $this->plans['10']->id,
            'type' => 'new', 'status' => 'active', 'amount' => 50000,
            'meta' => ['location_id' => $this->location->id],
        ]);
        $this->account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'location_id' => $this->location->id, 'order_id' => $sold->id,
            'external_id' => 'svc-1', 'data_limit_gb' => 10.0, 'used_traffic_bytes' => 0,
            'status' => 'active', 'expires_at' => now()->addDays(3),
        ]);
    }

    public function test_the_switch_is_off_by_default_and_listed_as_toggleable(): void
    {
        $this->assertFalse(Switches::enabled($this->tenant, InvoiceScreen::OTHER_PLAN_SWITCH));
        $this->assertContains(InvoiceScreen::OTHER_PLAN_SWITCH, Switches::toggleable());
    }

    public function test_switched_off_the_invoice_has_no_other_plan_button_and_a_crafted_one_is_refused(): void
    {
        $out = $this->tap("svcrenew:{$this->account->id}");
        $this->assertStringNotContainsString('svcrenewalt:', $out);

        Order::where('type', 'renew')->delete();
        $out = $this->tap("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        $this->assertStringContainsString('این پلن برای این سرویس در دسترس نیست', $out);
        $this->assertSame(0, Order::where('type', 'renew')->count(), 'a service with a plan renews on it unless the shop allows otherwise');

        $out = $this->tap("svcrenewalt:{$this->account->id}");
        $this->assertStringContainsString('پلن دیگری برای تمدید این سرویس در دسترس نیست', $out);
    }

    public function test_switched_on_the_invoice_offers_the_choice(): void
    {
        $this->switchOn();

        $out = $this->tap("svcrenew:{$this->account->id}");

        $this->assertStringContainsString("svcrenewalt:{$this->account->id}", $out);
        $this->assertStringContainsString('تمدید با پلن دیگر', $out);
    }

    public function test_only_plans_that_can_become_this_service_are_offered(): void
    {
        $this->switchOn();

        $out = $this->tap("svcrenewalt:{$this->account->id}");

        // Its own plan, marked, and the bigger one of the same category on the same server.
        $this->assertStringContainsString("svcrenewp:{$this->account->id}:{$this->plans['10']->id}", $out);
        $this->assertStringContainsString("svcrenewp:{$this->account->id}:{$this->plans['20']->id}\"", $out);
        $this->assertStringContainsString('✅', $out);
        $this->assertStringContainsString("svcrenew:{$this->account->id}", $out, 'back goes to the invoice');

        foreach (['unlimited', 'forever', 'hidden', '3m', 'elsewhere'] as $excluded) {
            $this->assertStringNotContainsString(
                "svcrenewp:{$this->account->id}:{$this->plans[$excluded]->id}\"",
                $out,
                "«{$excluded}» cannot become this service and must not be offered",
            );
        }
        $this->assertSame(0, Order::where('type', 'renew')->count(), 'nothing is bought by looking');
    }

    #[DataProvider('locationModes')]
    public function test_a_plan_sold_on_other_locations_of_the_server_is_not_offered(string $mode): void
    {
        $this->switchOn();
        InboundMode::save($this->account->panel, $mode);
        $fr = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->account->panel_id, 'name' => 'FR',
            'external_ref' => '2', 'sale_enabled' => true,
        ]);
        $there = $this->plan('25GB-FR', 25, 30, 85000, [], $fr);

        $out = $this->tap("svcrenewalt:{$this->account->id}");

        $this->assertStringContainsString("svcrenewp:{$this->account->id}:{$this->plans['20']->id}\"", $out);
        // Under «همهٔ لوکیشن‌های پنل» the server decides, so the plan's own tick excludes nothing.
        $this->assertSame($mode === InboundMode::ALL, str_contains($out, "svcrenewp:{$this->account->id}:{$there->id}\""));
    }

    public static function locationModes(): array
    {
        return ['one' => [InboundMode::ONE], 'plan' => [InboundMode::PLAN], 'all' => [InboundMode::ALL]];
    }

    public function test_a_crafted_button_for_an_excluded_plan_is_refused_even_switched_on(): void
    {
        $this->switchOn();

        foreach (['unlimited', 'forever', 'hidden', '3m', 'elsewhere'] as $excluded) {
            $out = $this->tap("svcrenewp:{$this->account->id}:{$this->plans[$excluded]->id}");
            $this->assertStringContainsString('این پلن برای این سرویس در دسترس نیست', $out, $excluded);
        }
        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    public function test_picking_the_other_plan_invoices_it_and_the_service_then_renews_on_it(): void
    {
        $this->switchOn();

        $this->tap("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");

        $order = Order::where('type', 'renew')->where('status', 'pending')->firstOrFail();
        $this->assertSame($this->plans['20']->id, $order->plan_id);
        $this->assertSame(80000, (int) $order->amount);
        $this->assertSame($this->account->id, (int) $order->meta['account_id']);
        $this->assertSame($this->location->id, (int) $order->meta['location_id']);

        // Paid and applied: the new cap is written, and the next plain «تمدید» is on the 20 GB plan.
        $order->update(['status' => 'paid']);
        app(ProvisioningService::class)->renew($order->fresh());
        $order->update(['status' => 'active']);

        $this->assertEqualsWithDelta(20.0, (float) $this->account->fresh()->data_limit_gb, 0.001);
        $this->assertSame($this->plans['20']->id, $this->account->fresh()->currentPlan()?->id);

        $this->tap("svcrenew:{$this->account->id}");
        $next = Order::where('type', 'renew')->where('status', 'pending')->latest('id')->firstOrFail();
        $this->assertSame($this->plans['20']->id, $next->plan_id);
    }

    public function test_picking_the_current_plan_from_the_list_keeps_the_sold_location(): void
    {
        $this->switchOn();

        $this->tap("svcrenewp:{$this->account->id}:{$this->plans['10']->id}");

        $order = Order::where('type', 'renew')->firstOrFail();
        $this->assertSame($this->plans['10']->id, $order->plan_id);
        $this->assertSame($this->location->id, (int) $order->meta['location_id']);
    }

    public function test_an_unlimited_service_is_not_offered_a_capped_plan(): void
    {
        $this->switchOn();
        // The renewal of an uncapped service writes no cap, so 20 GB would be sold and the service
        // stay unlimited. With nothing else in its shape, it has no «پلن دیگر» at all.
        $this->account->order->update(['plan_id' => $this->plans['unlimited']->id]);
        $this->account->update(['data_limit_gb' => 0]);

        $this->assertStringNotContainsString('svcrenewalt:', $this->tap("svcrenew:{$this->account->id}"));
        $this->assertStringContainsString('این پلن برای این سرویس در دسترس نیست', $this->tap("svcrenewp:{$this->account->id}:{$this->plans['20']->id}"));
    }

    public function test_the_mini_app_lists_the_choices_and_renews_on_the_one_asked_for(): void
    {
        $this->switchOn();

        $first = $this->miniRenew()->assertOk();
        $alts = collect($first->json('alternatives'));
        $this->assertEqualsCanonicalizing([$this->plans['10']->id, $this->plans['20']->id], $alts->pluck('id')->all());
        $this->assertTrue($alts->firstWhere('id', $this->plans['10']->id)['current']);
        $this->assertTrue($alts->firstWhere('id', $this->plans['10']->id)['selected']);
        $this->assertSame(80000, $alts->firstWhere('id', $this->plans['20']->id)['price']);

        $this->miniRenew($this->plans['20']->id)->assertOk()
            ->assertJsonPath('alternatives.1.selected', true);
        $this->assertSame(1, Order::where('type', 'renew')->where('plan_id', $this->plans['20']->id)->count());
    }

    public function test_the_mini_app_refuses_a_plan_that_is_not_a_choice(): void
    {
        $this->miniRenew($this->plans['20']->id)->assertStatus(422)->assertJsonPath('code', 'refused');

        $this->switchOn();
        $this->miniRenew($this->plans['unlimited']->id)->assertStatus(422)->assertJsonPath('code', 'refused');
        $this->miniRenew($this->plans['elsewhere']->id)->assertStatus(422);

        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    public function test_the_mini_app_says_nothing_about_choices_when_switched_off(): void
    {
        $this->miniRenew()->assertOk()->assertJsonPath('alternatives', []);
    }

    public function test_a_plan_for_more_users_is_not_offered_because_a_renewal_keeps_the_user_limit(): void
    {
        $this->switchOn();
        // A renewal never rewrites the account's user limit, so a three-user plan would be charged
        // at its price and the service stay one-user.
        $this->plans['10']->update(['ip_limit' => 1]);
        $threeUsers = $this->plan('20GB-3users', 20, 30, 120000, ['ip_limit' => 3]);
        $oneUser = $this->plan('20GB-1user', 20, 30, 80000, ['ip_limit' => 1]);

        $out = $this->tap("svcrenewalt:{$this->account->id}");

        $this->assertStringNotContainsString("svcrenewp:{$this->account->id}:{$threeUsers->id}\"", $out);
        $this->assertStringContainsString("svcrenewp:{$this->account->id}:{$oneUser->id}\"", $out);
        $this->assertStringContainsString('این پلن برای این سرویس در دسترس نیست', $this->tap("svcrenewp:{$this->account->id}:{$threeUsers->id}"));
        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    public function test_in_time_only_mode_a_plan_with_other_volume_is_not_offered(): void
    {
        $this->switchOn();
        // «فقط زمان» writes no cap, so the 20 GB plan would be charged and the service keep 10 GB.
        RenewMode::save($this->account->panel, RenewMode::TIME);
        $longer = $this->plan('10GB-60d', 10, 60, 90000);

        $out = $this->tap("svcrenewalt:{$this->account->id}");

        $this->assertStringNotContainsString("svcrenewp:{$this->account->id}:{$this->plans['20']->id}\"", $out);
        $this->assertStringContainsString("svcrenewp:{$this->account->id}:{$longer->id}\"", $out, 'the same volume for longer still is a real choice');
    }

    public function test_in_volume_only_mode_a_plan_with_another_length_is_not_offered(): void
    {
        $this->switchOn();
        // «فقط حجم» moves no date, so the sixty-day plan would be charged and the service keep its expiry.
        RenewMode::save($this->account->panel, RenewMode::VOLUME);
        $longer = $this->plan('10GB-60d', 10, 60, 90000);

        $out = $this->tap("svcrenewalt:{$this->account->id}");

        $this->assertStringNotContainsString("svcrenewp:{$this->account->id}:{$longer->id}\"", $out);
        $this->assertStringContainsString("svcrenewp:{$this->account->id}:{$this->plans['20']->id}\"", $out, 'more volume for the same length still is a real choice');
    }

    public function test_a_bot_renewal_invoice_on_another_plan_made_unlimited_before_paying_is_refused_at_pay_time(): void
    {
        // The other plan is offered only while it can become this service; the seller then made it
        // «نامحدود». Paid as drawn, the wallet was charged 80000 and the 10 GB cap stayed: the
        // renewal could not write what the invoice sold.
        $this->switchOn();
        $this->tap("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        $order = Order::where('type', 'renew')->where('status', 'pending')->firstOrFail();
        $this->plans['20']->update(['data_limit_gb' => 0]);
        $payer = $this->account->botUser;
        app(WalletService::class)->credit($payer, 100000, 'topup', 'seed');

        $this->assertStringContainsString('دیگر برای تمدید این سرویس در دسترس نیست', $this->tap("pay:{$order->id}:wallet"));
        $this->assertSame(100000, (int) $payer->fresh()->wallet_balance, 'nothing is taken');
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertEqualsWithDelta(10.0, (float) $this->account->fresh()->data_limit_gb, 0.001);
    }

    public function test_a_mini_app_renewal_invoice_on_a_plan_moved_to_another_category_is_refused_at_pay_time(): void
    {
        $this->switchOn();
        $this->miniRenew($this->plans['20']->id)->assertOk();
        $order = Order::where('type', 'renew')->where('status', 'pending')->firstOrFail();
        $this->plans['20']->update(['category_id' => $this->plans['3m']->category_id]);
        $payer = $this->account->botUser;
        app(WalletService::class)->credit($payer, 100000, 'topup', 'seed');

        $this->postJson("/app/{$this->tenant->slug}/api/checkoutPay", ['initData' => $this->initData(), 'order' => $order->id, 'expect' => 80000])
            ->assertStatus(422)
            ->assertJsonPath('error', fn (string $error): bool => str_contains($error, 'دیگر برای تمدید این سرویس در دسترس نیست'));
        $this->assertSame(100000, (int) $payer->fresh()->wallet_balance, 'nothing is taken');
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_an_invoice_on_another_plan_is_refused_at_pay_time_once_the_shop_switches_the_option_off(): void
    {
        $this->switchOn();
        $this->tap("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        $order = Order::where('type', 'renew')->where('status', 'pending')->firstOrFail();
        $this->tenant->forceFill(['switches' => [InvoiceScreen::OTHER_PLAN_SWITCH => false]])->save();
        $payer = $this->account->botUser;
        app(WalletService::class)->credit($payer, 100000, 'topup', 'seed');

        $this->assertStringContainsString('دیگر برای تمدید این سرویس در دسترس نیست', $this->tap("pay:{$order->id}:wallet"));
        $this->assertSame(100000, (int) $payer->fresh()->wallet_balance, 'nothing is taken');
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_a_renewal_on_another_plan_settled_after_the_plan_was_made_unlimited_fails_instead_of_completing(): void
    {
        // A card receipt, gateway or crypto payment settles after any pay-time check. Applied, the
        // order read «active» with the old cap kept; failing it puts the refund in front of the seller.
        $this->switchOn();
        $this->tap("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        $order = Order::where('type', 'renew')->where('status', 'pending')->firstOrFail();
        $this->plans['20']->update(['data_limit_gb' => 0]);

        app(OrderService::class)->markPaid($order->fresh());

        $this->assertSame('failed', $order->fresh()->status);
        $this->assertStringContainsString('دیگر برای تمدید این سرویس در دسترس نیست', (string) ($order->fresh()->meta['error'] ?? ''));
        $this->assertEqualsWithDelta(10.0, (float) $this->account->fresh()->data_limit_gb, 0.001);
    }

    public function test_an_invoice_on_the_old_plan_settled_after_a_renewal_on_another_plan_fails_instead_of_shrinking_the_service(): void
    {
        // Two open invoices: the service's own 10 GB plan, then «🔁 تمدید با پلن دیگر» on 20 GB. The 20 GB
        // one is paid and applied; the old one, settled after (a card receipt approved), wrote 10 GB back
        // while the service still read «20GB» — both paid, the smaller cap kept.
        $this->switchOn();
        $this->tap("svcrenew:{$this->account->id}");
        $this->tap("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        $old = Order::where('type', 'renew')->where('plan_id', $this->plans['10']->id)->firstOrFail();
        $other = Order::where('type', 'renew')->where('plan_id', $this->plans['20']->id)->firstOrFail();
        app(OrderService::class)->markPaid($other->fresh());
        $this->assertSame('active', $other->fresh()->status);

        app(OrderService::class)->markPaid($old->fresh());

        $this->assertSame('failed', $old->fresh()->status);
        $this->assertStringContainsString('بعد از صادر شدن این فاکتور عوض شده', (string) ($old->fresh()->meta['error'] ?? ''));
        $this->assertEqualsWithDelta(20.0, (float) $this->account->fresh()->data_limit_gb, 0.001);
        $this->assertSame($this->plans['20']->id, $this->account->fresh()->currentPlan()?->id);
    }

    public function test_an_invoice_on_the_old_plan_is_refused_at_pay_time_after_a_renewal_on_another_plan(): void
    {
        $this->switchOn();
        $this->tap("svcrenew:{$this->account->id}");
        $this->tap("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        $old = Order::where('type', 'renew')->where('plan_id', $this->plans['10']->id)->firstOrFail();
        app(OrderService::class)->markPaid(Order::where('type', 'renew')->where('plan_id', $this->plans['20']->id)->firstOrFail());
        $payer = $this->account->botUser;
        app(WalletService::class)->credit($payer, 100000, 'topup', 'seed');

        $this->assertStringContainsString('بعد از صادر شدن این فاکتور عوض شده', $this->tap("pay:{$old->id}:wallet"));
        $this->assertSame(100000, (int) $payer->fresh()->wallet_balance, 'nothing is taken');
        $this->assertSame('pending', $old->fresh()->status);
        $this->assertEqualsWithDelta(20.0, (float) $this->account->fresh()->data_limit_gb, 0.001);
    }

    public function test_a_mini_app_invoice_on_the_old_plan_is_refused_at_pay_time_after_a_renewal_on_another_plan(): void
    {
        $this->switchOn();
        $this->miniRenew($this->plans['10']->id)->assertOk();
        $old = Order::where('type', 'renew')->where('plan_id', $this->plans['10']->id)->firstOrFail();
        $this->tap("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        app(OrderService::class)->markPaid(Order::where('type', 'renew')->where('plan_id', $this->plans['20']->id)->firstOrFail());
        $payer = $this->account->botUser;
        app(WalletService::class)->credit($payer, 100000, 'topup', 'seed');

        $this->postJson("/app/{$this->tenant->slug}/api/checkoutPay", ['initData' => $this->initData(), 'order' => $old->id, 'expect' => (int) $old->amount])
            ->assertStatus(422)
            ->assertJsonPath('error', fn (string $error): bool => str_contains($error, 'بعد از صادر شدن این فاکتور عوض شده'));
        $this->assertSame(100000, (int) $payer->fresh()->wallet_balance, 'nothing is taken');
        $this->assertSame('pending', $old->fresh()->status);
    }

    public function test_an_own_plan_invoice_with_no_plan_change_in_between_still_renews_when_settled(): void
    {
        $this->switchOn();
        $this->tap("svcrenew:{$this->account->id}");
        $own = Order::where('type', 'renew')->where('plan_id', $this->plans['10']->id)->firstOrFail();

        app(OrderService::class)->markPaid($own->fresh());

        $this->assertSame('active', $own->fresh()->status);
        $this->assertSame($this->plans['10']->id, $this->account->fresh()->currentPlan()?->id);
    }

    public function test_the_mini_app_does_not_reuse_an_open_invoice_made_before_the_service_changed_plan(): void
    {
        // Reused, it would be refused at pay with no way out: a fresh invoice for the same plan is made.
        $this->switchOn();
        $this->miniRenew($this->plans['10']->id)->assertOk();
        $old = Order::where('type', 'renew')->where('plan_id', $this->plans['10']->id)->firstOrFail();
        $this->tap("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        app(OrderService::class)->markPaid(Order::where('type', 'renew')->where('plan_id', $this->plans['20']->id)->firstOrFail());

        $this->miniRenew($this->plans['10']->id)->assertOk();

        $fresh = Order::where('type', 'renew')->where('plan_id', $this->plans['10']->id)->latest('id')->firstOrFail();
        $this->assertNotSame($old->id, $fresh->id);
        $this->assertNull(app(InvoiceScreen::class)->planMovedRefusal($this->account->fresh(), $fresh));
    }

    public function test_an_invoice_is_not_refused_when_the_seller_deletes_the_plan_the_service_is_on(): void
    {
        // Deleted, the plan left the latest renewal without a plan and the service read its sale plan
        // again: a valid invoice was refused as «پلن عوض شده» though nothing had been applied since.
        $this->switchOn();
        $thirty = $this->plan('30GB', 30, 30, 90000);
        $this->tap("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        app(OrderService::class)->markPaid(Order::where('type', 'renew')->where('plan_id', $this->plans['20']->id)->firstOrFail());
        $this->tap("svcrenewp:{$this->account->id}:{$thirty->id}");
        $next = Order::where('type', 'renew')->where('plan_id', $thirty->id)->firstOrFail();
        $this->plans['20']->delete();

        app(OrderService::class)->markPaid($next->fresh());

        $this->assertSame('active', $next->fresh()->status, (string) ($next->fresh()->meta['error'] ?? ''));
        $this->assertEqualsWithDelta(30.0, (float) $this->account->fresh()->data_limit_gb, 0.001);
    }

    public function test_an_older_invoice_is_still_refused_after_the_plan_renewed_onto_is_deleted(): void
    {
        $this->switchOn();
        $this->tap("svcrenew:{$this->account->id}");
        $old = Order::where('type', 'renew')->where('plan_id', $this->plans['10']->id)->firstOrFail();
        $this->tap("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        app(OrderService::class)->markPaid(Order::where('type', 'renew')->where('plan_id', $this->plans['20']->id)->firstOrFail());
        $this->plans['20']->delete();

        app(OrderService::class)->markPaid($old->fresh());

        $this->assertSame('failed', $old->fresh()->status);
        $this->assertEqualsWithDelta(20.0, (float) $this->account->fresh()->data_limit_gb, 0.001);
    }

    public function test_an_invoice_is_not_refused_when_the_plan_it_started_from_is_deleted_after_a_renewal_that_kept_it(): void
    {
        $this->switchOn();
        $this->tap("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        $other = Order::where('type', 'renew')->where('plan_id', $this->plans['20']->id)->firstOrFail();
        $this->tap("svcrenew:{$this->account->id}");
        app(OrderService::class)->markPaid(Order::where('type', 'renew')->where('plan_id', $this->plans['10']->id)->firstOrFail());
        $this->plans['10']->delete();

        $this->assertNull(app(InvoiceScreen::class)->planMovedRefusal($this->account->fresh(), $other->fresh()));
    }

    public function test_an_invoice_is_still_refused_when_a_renewal_moved_the_service_onto_another_plan_that_is_deleted_since(): void
    {
        $this->switchOn();
        $this->tap("svcrenew:{$this->account->id}");
        $old = Order::where('type', 'renew')->where('plan_id', $this->plans['10']->id)->firstOrFail();
        $this->tap("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        app(OrderService::class)->markPaid(Order::where('type', 'renew')->where('plan_id', $this->plans['20']->id)->firstOrFail());
        $this->plans['20']->delete();

        $this->assertNotNull(app(InvoiceScreen::class)->planMovedRefusal($this->account->fresh(), $old->fresh()));
    }

    public function test_an_invoice_on_another_plan_paid_after_a_newer_own_plan_invoice_fails_instead_of_leaving_the_service_on_two_plans(): void
    {
        $this->switchOn();
        $this->tap("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        $other = Order::where('type', 'renew')->where('plan_id', $this->plans['20']->id)->firstOrFail();
        $this->tap("svcrenew:{$this->account->id}");
        $own = Order::where('type', 'renew')->where('plan_id', $this->plans['10']->id)->firstOrFail();
        $this->assertGreaterThan($other->id, $own->id);

        app(OrderService::class)->markPaid($own->fresh());
        app(OrderService::class)->markPaid($other->fresh());

        $this->assertSame('active', $own->fresh()->status);
        $this->assertSame('failed', $other->fresh()->status);
        $this->assertEqualsWithDelta(10.0, (float) $this->account->fresh()->data_limit_gb, 0.001);
        $this->assertSame($this->plans['10']->id, $this->account->fresh()->currentPlan()?->id);
    }

    public function test_two_own_plan_invoices_paid_in_reverse_order_both_renew(): void
    {
        $this->tap("svcrenew:{$this->account->id}");
        $first = Order::where('type', 'renew')->where('plan_id', $this->plans['10']->id)->firstOrFail();
        $second = $first->replicate();
        $second->tracking_number = null;
        $second->save();

        app(OrderService::class)->markPaid($second->fresh());
        app(OrderService::class)->markPaid($first->fresh());

        $this->assertSame('active', $second->fresh()->status);
        $this->assertSame('active', $first->fresh()->status);
    }

    public function test_an_own_plan_invoice_renews_when_later_renewals_moved_the_service_away_and_back_onto_its_plan(): void
    {
        $this->switchOn();
        $own = $this->newRenewal("svcrenew:{$this->account->id}");
        app(OrderService::class)->markPaid($this->newRenewal("svcrenewp:{$this->account->id}:{$this->plans['20']->id}")->fresh());
        app(OrderService::class)->markPaid($this->newRenewal("svcrenewp:{$this->account->id}:{$this->plans['10']->id}")->fresh());

        app(OrderService::class)->markPaid($own->fresh());

        $this->assertSame('active', $own->fresh()->status, (string) ($own->fresh()->meta['error'] ?? ''));
        $this->assertSame($this->plans['10']->id, $this->account->fresh()->currentPlan()?->id);
    }

    public function test_two_invoices_on_the_same_other_plan_both_renew_when_paid(): void
    {
        $this->switchOn();
        $first = $this->newRenewal("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        $second = $this->newRenewal("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");

        app(OrderService::class)->markPaid($second->fresh());
        app(OrderService::class)->markPaid($first->fresh());

        $this->assertSame('active', $first->fresh()->status, (string) ($first->fresh()->meta['error'] ?? ''));
        $this->assertSame('active', $second->fresh()->status);
        $this->assertSame($this->plans['20']->id, $this->account->fresh()->currentPlan()?->id);
    }

    // ── The plan a service is on is stored on it when applied, not inferred from its orders ──

    public function test_a_renewal_on_another_plan_records_that_plan_on_the_service(): void
    {
        // Never renewed, the service records nothing and is on the plan it was sold on.
        $this->assertNull($this->account->fresh()->plan_id);
        $this->assertSame($this->plans['10']->id, $this->account->fresh()->currentPlan()?->id);

        $this->switchOn();
        app(OrderService::class)->markPaid($this->newRenewal("svcrenewp:{$this->account->id}:{$this->plans['20']->id}")->fresh());

        $this->assertSame($this->plans['20']->id, (int) $this->account->fresh()->plan_id);
    }

    public function test_a_service_whose_renewed_plan_is_deleted_has_no_plan_instead_of_falling_back_to_its_sale_plan(): void
    {
        // Inferred from orders, deleting the plan blanked the renewal's plan_id and the service read
        // its SALE plan again — renewing a 20 GB service at the 10 GB price and cap.
        $this->switchOn();
        app(OrderService::class)->markPaid($this->newRenewal("svcrenewp:{$this->account->id}:{$this->plans['20']->id}")->fresh());
        $deletedId = $this->plans['20']->id;
        $this->plans['20']->delete();

        $account = $this->account->fresh();
        $this->assertSame($deletedId, (int) $account->plan_id);
        $this->assertNull($account->currentPlan());
        $this->assertNull(PanelServiceSync::currentPlans([$account])[$account->id]);

        // The renew button asks for a plan rather than invoicing the sale plan.
        $before = Order::where('type', 'renew')->count();
        $this->tap("svcrenew:{$this->account->id}");
        $this->assertSame($before, Order::where('type', 'renew')->count());
    }

    public function test_the_service_is_on_the_plan_applied_last_even_when_an_older_invoice_is_paid_last(): void
    {
        // The cap is written by the renewal applied LAST. Read by the newest order id, the plan said
        // 10 GB while the panel held the 20 GB cap the older invoice had just written.
        $this->switchOn();
        $older = $this->newRenewal("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        $newer = $this->newRenewal("svcrenew:{$this->account->id}");
        foreach ([$older, $newer] as $order) {
            $order->update(['meta' => array_diff_key($order->meta, [InvoiceScreen::FROM_PLAN_MARK => 1, InvoiceScreen::FROM_ORDER_MARK => 1])]);
        }

        app(OrderService::class)->markPaid($newer->fresh());
        app(OrderService::class)->markPaid($older->fresh());

        $this->assertSame('active', $older->fresh()->status, (string) ($older->fresh()->meta['error'] ?? ''));
        $this->assertEqualsWithDelta(20.0, (float) $this->account->fresh()->data_limit_gb, 0.001);
        $this->assertSame($this->plans['20']->id, $this->account->fresh()->currentPlan()?->id);
        $this->assertSame($this->plans['20']->id, PanelServiceSync::currentPlans([$this->account->fresh()])[$this->account->id]);
    }

    public function test_a_refunded_renewal_on_another_plan_gives_the_service_back_its_previous_plan(): void
    {
        $this->switchOn();
        $renewal = $this->newRenewal("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        app(OrderService::class)->markPaid($renewal->fresh());
        $this->assertSame($this->plans['20']->id, $this->account->fresh()->currentPlan()?->id);

        app(RefundService::class)->refund($renewal->fresh(), false);

        $this->assertSame('refunded', $renewal->fresh()->status);
        $this->assertSame($this->plans['10']->id, $this->account->fresh()->currentPlan()?->id);
        $this->assertSame($this->plans['10']->id, (int) $this->account->fresh()->plan_id);
    }

    public function test_a_refund_does_not_undo_a_renewal_applied_while_it_ran(): void
    {
        // The refund reads the service's plan, then writes the fallback. A renewal on another plan
        // that lands in between has moved the service on — the refund must not put it back.
        $this->switchOn();
        $renewal = $this->newRenewal("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        app(OrderService::class)->markPaid($renewal->fresh());
        $this->assertSame($this->plans['20']->id, (int) $this->account->fresh()->plan_id);

        $accountId = $this->account->id;
        $concurrentPlanId = $this->plans['unlimited']->id;
        $refundedWritten = false;
        $injected = false;
        DB::listen(function ($query) use (&$refundedWritten, &$injected, $accountId, $concurrentPlanId): void {
            if (! $refundedWritten && str_starts_with($query->sql, 'update "orders"') && in_array('refunded', $query->bindings, true)) {
                $refundedWritten = true;

                return;
            }
            if ($refundedWritten && ! $injected && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from "accounts"')) {
                $injected = true;   // the other renewal commits right after the refund's read
                DB::table('accounts')->where('id', $accountId)->update(['plan_id' => $concurrentPlanId]);
            }
        });

        app(RefundService::class)->refund($renewal->fresh(), false);

        $this->assertTrue($injected, 'the interleaving was exercised');
        $this->assertSame('refunded', $renewal->fresh()->status);
        $this->assertSame($concurrentPlanId, (int) $this->account->fresh()->plan_id);
    }

    public function test_a_renewal_set_active_by_a_plain_model_write_records_its_plan_too(): void
    {
        // The two compare-and-set writes record the plan themselves; any other path that saves the
        // order active (an admin fix-up, a future flow) is caught by the Order model's own hook.
        $this->switchOn();
        $renewal = $this->newRenewal("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        $this->assertNull($this->account->fresh()->plan_id);

        $renewal->fresh()->update(['status' => 'active']);

        $this->assertSame($this->plans['20']->id, (int) $this->account->fresh()->plan_id);
    }

    public function test_running_an_older_applied_renewal_again_does_not_move_the_service_back_to_its_plan(): void
    {
        // A re-dispatch of an order already active changes nothing (transition() moves no row), so it
        // must not re-record the plan of an invoice a later one has since replaced.
        $this->switchOn();
        $older = $this->newRenewal("svcrenewp:{$this->account->id}:{$this->plans['20']->id}");
        app(OrderService::class)->markPaid($older->fresh());
        $newer = $this->newRenewal("svcrenewp:{$this->account->id}:{$this->plans['10']->id}");
        app(OrderService::class)->markPaid($newer->fresh());
        $this->assertSame('active', $newer->fresh()->status, (string) ($newer->fresh()->meta['error'] ?? ''));
        $this->assertSame($this->plans['10']->id, (int) $this->account->fresh()->plan_id);

        (new ProvisionAccountJob($older->id))->handle(app(ProvisioningService::class));

        $this->assertSame($this->plans['10']->id, (int) $this->account->fresh()->plan_id);
        $this->assertSame($this->plans['10']->id, $this->account->fresh()->currentPlan()?->id);
    }

    public function test_a_service_with_no_recorded_plan_still_reads_it_from_its_orders(): void
    {
        // Services built before the column existed carry no plan_id: they keep today's answer.
        $this->switchOn();
        app(OrderService::class)->markPaid($this->newRenewal("svcrenewp:{$this->account->id}:{$this->plans['20']->id}")->fresh());
        Account::withoutGlobalScopes()->whereKey($this->account->id)->toBase()->update(['plan_id' => null]);

        $account = $this->account->fresh();
        $this->assertSame($this->plans['20']->id, $account->currentPlan()?->id);
        $this->assertSame($this->plans['20']->id, PanelServiceSync::currentPlans([$account])[$account->id]);
    }

    private function newRenewal(string $button): Order
    {
        $before = Order::where('type', 'renew')->pluck('id')->all();
        $this->tap($button);

        return Order::where('type', 'renew')->whereNotIn('id', $before)->firstOrFail();
    }

    // ── a switched-off server ─────────────────────────────────────────────

    public function test_a_service_on_a_switched_off_server_is_not_invoiced_a_renewal(): void
    {
        $this->account->panel->update(['status' => 'disabled']);

        $this->assertStringContainsString('تمدید روی این سرور در دسترس نیست', $this->tap("svcrenew:{$this->account->id}"));
        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    public function test_a_bot_renewal_invoice_drawn_before_its_server_was_switched_off_is_refused_at_pay_time(): void
    {
        $this->tap("svcrenew:{$this->account->id}");
        $order = Order::where('type', 'renew')->where('status', 'pending')->firstOrFail();
        $expires = $this->account->expires_at->toDateTimeString();
        $this->account->panel->update(['status' => 'disabled']);
        $payer = $this->account->botUser;
        app(WalletService::class)->credit($payer, 100000, 'topup', 'seed');

        $this->assertStringContainsString('تمدید روی این سرور در دسترس نیست', $this->tap("pay:{$order->id}:wallet"));
        $this->assertSame(100000, (int) $payer->fresh()->wallet_balance, 'nothing is taken');
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame($expires, $this->account->fresh()->expires_at->toDateTimeString());
    }

    public function test_a_mini_app_renewal_invoice_drawn_before_its_server_was_switched_off_is_refused_at_pay_time(): void
    {
        $this->miniRenew()->assertOk();
        $order = Order::where('type', 'renew')->where('status', 'pending')->firstOrFail();
        $this->account->panel->update(['status' => 'disabled']);
        $payer = $this->account->botUser;
        app(WalletService::class)->credit($payer, 100000, 'topup', 'seed');

        $this->postJson("/app/{$this->tenant->slug}/api/checkoutPay", ['initData' => $this->initData(), 'order' => $order->id, 'expect' => (int) $order->amount])
            ->assertStatus(422)
            ->assertJsonPath('error', fn (string $error): bool => str_contains($error, 'تمدید روی این سرور در دسترس نیست'));
        $this->assertSame(100000, (int) $payer->fresh()->wallet_balance, 'nothing is taken');
        $this->assertSame('pending', $order->fresh()->status);
    }

    private function switchOn(): void
    {
        $this->tenant->forceFill(['switches' => [InvoiceScreen::OTHER_PLAN_SWITCH => true]])->save();
    }

    /** @param  array<string, mixed>  $extra */
    private function plan(string $name, float $gb, int $days, int $price, array $extra = [], ?Location $location = null): Plan
    {
        $plan = Plan::create($extra + [
            'tenant_id' => $this->tenant->id, 'category_id' => $this->category->id, 'name' => $name,
            'duration_days' => $days, 'data_limit_gb' => $gb, 'protocols' => ['vless'],
            'price_retail' => $price, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([($location ?? $this->location)->id => ['price_delta' => 0]]);

        return $plan;
    }

    private function miniRenew(?int $plan = null)
    {
        return $this->postJson("/app/{$this->tenant->slug}/api/renewOpen", ['initData' => $this->initData(), 'id' => $this->account->id]
            + ($plan ? ['plan' => $plan] : []));
    }

    private function initData(): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => self::CUSTOMER, 'first_name' => 'Ali'], JSON_UNESCAPED_UNICODE),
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

    /** One tap of one inline button, and everything the bot sent back. */
    private function tap(string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        BotFactory::normalizeOutgoing($bot, $this->tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                    'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
                ],
            ],
        ]));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= TelegramRequests::raw($call['request'])."\n";
            }
        }

        return $out;
    }
}
