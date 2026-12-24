<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\ServiceTopUpScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Buying more of a service you already have — extra volume, extra days, extra devices.
 *
 * CommerceTest covers what each top-up DOES once an order exists: the traffic reaches the panel, the
 * expiry moves, the ip limit rises. This is the three screens in front of that, and they share one
 * shape worth pinning: each offers preset amounts, a custom-amount step, and each has a reason it
 * must sometimes refuse — an unlimited service has no cap to raise, and a service with no panel
 * behind it cannot be topped up at all.
 *
 * The refusals matter more than the successes here. Taking money for volume a panel will ignore is
 * the failure mode, and it is invisible: the customer pays, the order completes, and nothing changes
 * on their service.
 */
class ServiceTopUpTest extends TestCase
{
    use RefreshDatabase;

    private int $shops = 0;

    private int $people = 0;

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;

        return Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'price_per_gb' => 5000, 'price_per_day' => 1000], $branding),
        ]);
    }

    /** A live, panel-backed service belonging to a customer. */
    private function service(Tenant $tenant, array $attrs = [], string $panelType = 'marzban'): Account
    {
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => $panelType, 'name' => 'P',
            'base_url' => 'http://p'.$this->shops.'-'.random_int(1, 99999).'.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $customer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 5000 + (++$this->people), 'first_name' => 'C',
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'external_id' => 'e'.$order->id, 'sub_token' => 't'.$order->id,
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 50,
            'expires_at' => now()->addMonth(), 'ip_limit' => 2,
        ], $attrs));
    }

    private function tap(Account $account, string $data): string
    {
        return $this->dispatch($account, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $account->botUser->telegram_id, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $account->botUser->telegram_id, 'type' => 'private'],
                'from' => ['id' => $account->botUser->telegram_id, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);
    }

    private function type(Account $account, string $text): string
    {
        return $this->dispatch($account, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $account->botUser->telegram_id, 'type' => 'private'],
            'from' => ['id' => $account->botUser->telegram_id, 'is_bot' => false, 'first_name' => 'C'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Account $account, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $account->tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            Update::class,
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function topUpOrders(Tenant $tenant): int
    {
        return Order::where('tenant_id', $tenant->id)->where('status', 'pending')->count();
    }

    // ── extra volume ────────────────────────────────────────────────────

    public function test_the_volume_screen_offers_presets_and_the_shops_rate(): void
    {
        $tenant = $this->shop(['price_per_gb' => 5000]);
        $account = $this->service($tenant);

        $body = $this->tap($account, "svctraffic:{$account->id}");

        $this->assertStringContainsString('5,000', $body, 'the per-GB price the customer will pay');
        $this->assertStringContainsString("svcaddgb:{$account->id}:10", $body, 'and a preset to tap');
    }

    public function test_choosing_a_preset_opens_an_invoice_for_that_much(): void
    {
        $tenant = $this->shop(['price_per_gb' => 5000]);
        $account = $this->service($tenant);

        $this->tap($account, "svcaddgb:{$account->id}:10");

        $order = Order::where('status', 'pending')->first();
        $this->assertNotNull($order);
        $this->assertSame(50000, (int) $order->amount, '10 GB at 5,000');
    }

    public function test_a_custom_amount_can_be_typed(): void
    {
        $tenant = $this->shop(['price_per_gb' => 5000]);
        $account = $this->service($tenant);

        $this->tap($account, "svcaddgbc:{$account->id}");
        $this->type($account, '7');

        $this->assertSame(35000, (int) Order::where('status', 'pending')->first()?->amount);
    }

    public function test_an_unlimited_service_is_told_there_is_nothing_to_raise(): void
    {
        // The panel correctly ignores a top-up on an uncapped account, so taking the money would be
        // charging for nothing — and the customer would have no way to tell.
        $tenant = $this->shop();
        $account = $this->service($tenant, ['data_limit_gb' => null]);

        $body = $this->tap($account, "svctraffic:{$account->id}");

        $this->assertStringContainsString('نامحدود', $body);
        $this->assertSame(0, $this->topUpOrders($tenant));
    }

    public function test_a_service_with_no_panel_behind_it_cannot_be_topped_up(): void
    {
        // A pool-sold config has no panel to push a new cap to. The order would complete and change
        // nothing at all.
        $tenant = $this->shop();
        $account = $this->service($tenant, ['panel_id' => null, 'meta' => ['manual' => true]]);

        $this->tap($account, "svcaddgb:{$account->id}:10");

        $this->assertSame(0, $this->topUpOrders($tenant));
    }

    public function test_an_absurd_or_meaningless_volume_is_refused(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $this->tap($account, "svcaddgbc:{$account->id}");
        $this->type($account, 'صد گیگ');
        $this->assertSame(0, $this->topUpOrders($tenant), 'a word is not a number');

        $this->type($account, '999999');
        $this->assertSame(0, $this->topUpOrders($tenant), 'and the range is 1 to 10,000');
    }

    // ── extra days ──────────────────────────────────────────────────────

    public function test_extra_days_are_priced_by_the_shops_day_rate(): void
    {
        $tenant = $this->shop(['price_per_day' => 1000]);
        $account = $this->service($tenant);

        $this->tap($account, "svcaddtimeset:{$account->id}:30");

        $this->assertSame(30000, (int) Order::where('status', 'pending')->first()?->amount);
    }

    public function test_a_service_with_no_panel_cannot_buy_time_either(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, ['panel_id' => null]);

        $this->tap($account, "svcaddtimeset:{$account->id}:30");

        $this->assertSame(0, $this->topUpOrders($tenant));
    }

    public function test_a_meaningless_number_of_days_is_refused(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $this->tap($account, "svcaddtimec:{$account->id}");
        $this->type($account, 'یک ماه');

        $this->assertSame(0, $this->topUpOrders($tenant));
    }

    // ── the per-server add-on switches ──────────────────────────────────

    public function test_a_server_can_stop_selling_extra_volume(): void
    {
        // «فروش حجم اضافه» off on the panel: the add-on is withdrawn for every service on that
        // box without touching the services themselves, and renewal stays on offer.
        $tenant = $this->shop();
        $account = $this->service($tenant);
        $account->panel->update(['meta' => ['sell_extra_gb' => false]]);

        $menu = $this->tap($account, "svctraffic:{$account->id}");
        $this->assertStringContainsString('فعال نیست', $menu, 'the menu says why');

        // And the preset callback underneath it, which a screen opened before the switch was
        // flipped still carries.
        $this->tap($account, "svcaddgb:{$account->id}:10");
        $this->assertSame(0, $this->topUpOrders($tenant), 'no order at any door');
    }

    /** «غیرفعال» on the panel is «this server is not to be touched»: no add-on is sold on it, at any door. */
    public function test_a_disabled_server_sells_no_volume_days_or_users(): void
    {
        $tenant = $this->shop(['price_per_user' => 20000]);
        $account = $this->service($tenant, panelType: '3x-ui');
        $screen = app(ServiceTopUpScreen::class);
        $this->assertNull($screen->volumeRefusal($account));
        $this->assertNull($screen->daysRefusal($account));
        $this->assertNull($screen->usersRefusal($tenant, $account), 'all three are on sale while the server is on');

        $account->panel->update(['status' => 'disabled']);
        $account = $account->fresh();

        $this->assertSame(ServiceTopUpScreen::PANEL_BLOCKED, $screen->volumeRefusal($account));
        $this->assertSame(ServiceTopUpScreen::PANEL_BLOCKED, $screen->daysRefusal($account));
        $this->assertSame(ServiceTopUpScreen::PANEL_BLOCKED, $screen->usersRefusal($tenant, $account));
        foreach (["svcaddgb:{$account->id}:10", "svcaddtimeset:{$account->id}:30", "svcusersset:{$account->id}:1"] as $tap) {
            $this->tap($account, $tap);
        }
        $this->assertSame(0, $this->topUpOrders($tenant));
    }

    /** An invoice drawn while the server was on is not charged after it was switched off. */
    public function test_an_open_add_on_invoice_is_not_charged_on_a_server_switched_off_since(): void
    {
        $tenant = $this->shop(['price_per_gb' => 5000]);
        $account = $this->service($tenant);
        $account->botUser->forceFill(['wallet_balance' => 500000])->save();
        $order = app(ServiceTopUpScreen::class)->mintVolumeOrder($tenant, $account, $account->botUser, 10);
        $this->assertNull(ServiceTopUpScreen::invoiceRefusal($order));
        $account->panel->update(['status' => 'disabled']);

        $out = $this->tap($account->fresh(), "pay:{$order->id}:wallet");

        $this->assertStringContainsString('این خرید الان ممکن نیست', $out);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(500000, (int) $account->botUser->fresh()->wallet_balance);
    }

    public function test_the_custom_volume_amount_is_refused_too(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);
        $account->panel->update(['meta' => ['sell_extra_gb' => false]]);

        $this->tap($account, "svcaddgbc:{$account->id}");
        $this->type($account, '7');

        $this->assertSame(0, $this->topUpOrders($tenant), 'the wizard is not the way around it');
    }

    public function test_a_server_can_stop_selling_extra_days(): void
    {
        // «کاربر من داره به جای هزینه تمدید نامحدود، هزینه زمان اضافه رو میده» — an unlimited
        // service's day costs price_per_day while the volume it extends is worth the plan's price.
        $tenant = $this->shop();
        $account = $this->service($tenant, ['data_limit_gb' => null]);
        $account->panel->update(['meta' => ['sell_extra_days' => false]]);

        $menu = $this->tap($account, "svcaddtime:{$account->id}");
        $this->assertStringContainsString('فعال نیست', $menu);

        $this->tap($account, "svcaddtimeset:{$account->id}:30");
        $this->assertSame(0, $this->topUpOrders($tenant));
    }

    public function test_the_custom_day_amount_is_refused_too(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, ['data_limit_gb' => null]);
        $account->panel->update(['meta' => ['sell_extra_days' => false]]);

        $this->tap($account, "svcaddtimec:{$account->id}");
        $this->type($account, '30');

        $this->assertSame(0, $this->topUpOrders($tenant));
    }

    public function test_each_switch_closes_only_its_own_add_on(): void
    {
        // Two flags, two decisions: a seller who withdraws cheap days still sells volume.
        $tenant = $this->shop();
        $account = $this->service($tenant);
        $account->panel->update(['meta' => ['sell_extra_days' => false]]);

        $this->tap($account, "svcaddgb:{$account->id}:10");

        $this->assertSame(1, $this->topUpOrders($tenant));
    }

    public function test_both_add_ons_are_sold_by_default(): void
    {
        // Nothing changes for a server whose seller never touched the switches.
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $this->tap($account, "svcaddgb:{$account->id}:10");
        $this->tap($account, "svcaddtimeset:{$account->id}:30");

        $this->assertSame(2, $this->topUpOrders($tenant));
    }

    public function test_the_service_screen_stops_offering_what_the_server_closed(): void
    {
        // A live-looking button whose every tap answers «فعال نیست» is worse than no button, so the
        // service screen drops it — and keeps «تمدید», which is the point of closing the add-on.
        $tenant = $this->shop();
        $account = $this->service($tenant, ['data_limit_gb' => null]);
        $account->panel->update(['meta' => ['sell_extra_days' => false]]);

        $body = $this->tap($account, "svc:{$account->id}");

        $this->assertStringNotContainsString("svcaddtime:{$account->id}", $body);
        $this->assertStringContainsString("svcrenew:{$account->id}", $body, 'renewal is still offered');
    }

    public function test_a_capped_service_keeps_the_volume_button_when_only_days_are_closed(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, ['data_limit_gb' => 50]);
        $account->panel->update(['meta' => ['sell_extra_days' => false]]);

        $body = $this->tap($account, "svc:{$account->id}");

        $this->assertStringContainsString("svctraffic:{$account->id}", $body);
        $this->assertStringNotContainsString("svcaddtime:{$account->id}", $body);
    }

    // ── extra devices ───────────────────────────────────────────────────

    public function test_extra_devices_open_an_invoice_on_a_panel_that_enforces_them(): void
    {
        $tenant = $this->shop(['price_per_user' => 20000]);
        $account = $this->service($tenant, panelType: '3x-ui');

        $this->tap($account, "svcusersset:{$account->id}:2");

        $this->assertSame(1, $this->topUpOrders($tenant));
    }

    public function test_a_panel_that_cannot_enforce_a_device_limit_sells_none(): void
    {
        // Only the x-ui family enforces a per-account device cap. Selling «two more devices» on
        // marzban would take the money and change nothing the customer could ever observe.
        $tenant = $this->shop(['price_per_user' => 20000]);
        $account = $this->service($tenant, panelType: 'marzban');

        $this->tap($account, "svcusersset:{$account->id}:2");

        $this->assertSame(0, $this->topUpOrders($tenant));
    }

    public function test_an_unlimited_device_service_is_not_sold_a_limit(): void
    {
        // ip_limit 0/null means unlimited on x-ui, so «adding» devices would turn an unrestricted
        // service INTO a capped one — the customer paying to be restricted. Refused on the direct
        // callback as well as in the menu, since both can be entered without the other.
        $tenant = $this->shop(['price_per_user' => 20000]);
        $account = $this->service($tenant, ['ip_limit' => 0], panelType: '3x-ui');

        $this->tap($account, "svcusersset:{$account->id}:2");

        $this->assertSame(0, $this->topUpOrders($tenant));
    }

    public function test_a_meaningless_device_count_is_refused(): void
    {
        $tenant = $this->shop(['price_per_user' => 20000]);
        $account = $this->service($tenant, panelType: '3x-ui');
        $this->tap($account, "svcusersc:{$account->id}");
        $this->type($account, 'دو تا');

        $this->assertSame(0, $this->topUpOrders($tenant));
    }

    // ── whose service it is ─────────────────────────────────────────────

    public function test_a_customer_cannot_top_up_someone_elses_service(): void
    {
        // Every one of these takes an account id from callback data. Without the ownership clause a
        // customer could raise a stranger's quota — and be invoiced for it, which is its own mess.
        $tenant = $this->shop();
        $mine = $this->service($tenant);
        $theirs = $this->service($tenant);

        $this->dispatch($mine, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => "svcaddgb:{$theirs->id}:10",
            'from' => ['id' => $mine->botUser->telegram_id, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $mine->botUser->telegram_id, 'type' => 'private'],
                'from' => ['id' => $mine->botUser->telegram_id, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);

        $this->assertSame(0, $this->topUpOrders($tenant));
    }

    public function test_a_service_in_another_shop_is_not_reachable(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $victim = $this->service($theirs);
        $account = $this->service($mine);

        $this->tap($account, "svcaddgb:{$victim->id}:10");

        $this->assertSame(0, $this->topUpOrders($theirs));
    }
}
