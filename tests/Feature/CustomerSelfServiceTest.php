<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\DiscountEntryScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\WalletService;
use App\Support\MainMenuLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Customer-facing self-service screens: wallet history, purchase history, removing a discount
 * code, and "last connected" on the service card.
 *
 * Each closes a gap where the data already existed and only the customer couldn't see or act on
 * it — the wallet ledger was mini-app only, order tracking numbers were admin-only, an applied
 * coupon could be replaced but never removed, and `last_connect_at` was written on every sync and
 * read by nothing but a cron's `whereNull`.
 */
class CustomerSelfServiceTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{tenant:Tenant,user:BotUser} */
    private function world(): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'first_name' => 'A']);

        return compact('tenant', 'user');
    }

    private function tap(Tenant $tenant, string $data, int $telegramId): Nutgram
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $telegramId, 'type' => 'private'],
                    'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        return $bot;
    }

    private function body(Nutgram $bot): string
    {
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            $out .= urldecode(TelegramRequests::raw($r['request'] ?? null));
        }

        return $out;
    }

    public function test_the_wallet_history_screen_lists_the_customers_own_ledger(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world();
        $wallet = app(WalletService::class);
        $wallet->credit($user, 250000, 'topup', 'شارژ اول');
        $wallet->debit($user->fresh(), 40000, 'purchase', 'خرید سرویس');

        // Another customer's rows must never leak into this screen.
        $other = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 777]);
        $wallet->credit($other, 999111, 'topup', 'someone else');

        $body = $this->body($this->tap($tenant, 'wallet:history', 555));

        $this->assertStringContainsString('تاریخچه تراکنش‌های کیف پول', $body);
        $this->assertStringContainsString('250,000', $body);
        $this->assertStringContainsString('40,000', $body);
        $this->assertStringContainsString('شارژ کیف پول', $body);
        $this->assertStringNotContainsString('999,111', $body, 'another customer’s ledger must not appear');
    }

    public function test_the_purchase_history_shows_tracking_numbers_and_hides_bookkeeping_orders(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world();

        $real = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 150000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $trial = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => ['trial' => true],
        ]);
        // Zero-cost internal fulfilment — real to the system, noise to the customer.
        $child = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => ['family_parent' => $real->id],
        ]);

        $body = $this->body($this->tap($tenant, 'menu:orders', 555));

        $this->assertStringContainsString('سوابق خرید', $body);
        $this->assertStringContainsString($real->tracking_number, $body);
        $this->assertStringContainsString('150,000', $body);
        $this->assertStringContainsString($trial->tracking_number, $body, 'a trial is something they asked for');
        $this->assertStringNotContainsString($child->tracking_number, $body, 'family child is bookkeeping, not a purchase');
    }

    public function test_purchase_history_is_reachable_from_the_account_screen(): void
    {
        ['tenant' => $tenant] = $this->world();

        $this->assertArrayNotHasKey('orders', MainMenuLayout::BUTTONS, 'no longer a main-menu button');
        $this->assertStringNotContainsString('menu:orders', $this->body($this->tap($tenant, 'menu:main', 555)));
        $this->assertStringContainsString('menu:orders', $this->body($this->tap($tenant, 'menu:account', 555)));
    }

    public function test_removing_a_discount_restores_the_price_and_hands_the_slot_back(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world();
        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'OFF20', 'type' => 'percent', 'value' => 20,
            'is_active' => true, 'max_uses' => 1,
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);

        // Apply through the real handler so the reservation is taken exactly as in production.
        $this->onScreen(DiscountEntryScreen::class, 'apply', Nutgram::fake(), $tenant, $user, $order->id, 'OFF20');

        $order->refresh();
        $this->assertSame(80000, (int) $order->amount);
        $this->assertSame('OFF20', $order->discount_code);
        $this->assertSame(1, (int) $code->fresh()->used_count, 'slot reserved at apply-time');

        $this->tap($tenant, "discrm:{$order->id}", 555);

        $order->refresh();
        $this->assertSame(100000, (int) $order->amount, 'price back to the pre-discount base');
        $this->assertNull($order->discount_code);
        $this->assertSame(0, (int) $code->fresh()->used_count, 'the one-use slot was handed back');
        $this->assertSame(0, DB::table('discount_code_redemptions')->where('order_id', $order->id)->count());

        // …and the code is genuinely usable again, which is the whole point.
        $this->onScreen(DiscountEntryScreen::class, 'apply', Nutgram::fake(), $tenant, $user, $order->id, 'OFF20');
        $this->assertSame(80000, (int) $order->fresh()->amount);
    }

    public function test_the_service_card_reports_when_the_customer_last_connected(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P1', 'duration_days' => 30,
            'data_limit_gb' => 50, 'protocols' => ['vless'], 'price_retail' => 1000,
            'visibility' => 'public', 'is_active' => true,
        ]);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'svc1', 'status' => 'active',
            'data_limit_gb' => 50, 'expires_at' => now()->addDays(20),
        ]);

        // Never stamped → say so honestly rather than implying they never connected.
        $this->assertStringContainsString('ثبت نشده', $this->body($this->tap($tenant, "svc:{$account->id}", 555)));

        $account->update(['last_connect_at' => now()->subMinutes(3)]);
        $this->assertStringContainsString('هم‌اکنون آنلاین', $this->body($this->tap($tenant, "svc:{$account->id}", 555)));

        $account->update(['last_connect_at' => now()->subHours(5)]);
        $this->assertStringContainsString('ساعت پیش', $this->body($this->tap($tenant, "svc:{$account->id}", 555)));
    }
}
