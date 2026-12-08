<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Console\Commands\PurgeCommand;
use App\Console\Commands\SendAbandonedCheckoutRemindersCommand;
use App\Models\AbandonedCheckout;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Support\AbandonedCheckoutSettings;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🛒 خرید ناتمام» — the reminder to a customer who opened an invoice and did not pay: the settings,
 * the sweep, the recovery stamp, the owner's wizard and the customer's stop button.
 */
class AbandonedCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private function tenant(string $slug, array $switches = [], ?string $token = null): Tenant
    {
        return Tenant::create([
            'slug' => $slug, 'name' => ucfirst($slug), 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => $token, 'switches' => $switches, 'branding' => [],
        ]);
    }

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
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

    /** @return array{Tenant, Order, BotUser} a shop with one abandoned, reminder-eligible order */
    private function abandonedCart(array $stages, int $maxReminders = 3): array
    {
        $tenant = $this->tenant('cart-'.uniqid(), ['bot' => true, 'sales' => true], '123:TEST');
        AbandonedCheckoutSettings::save($tenant, [
            'enabled' => true, 'delay_minutes' => 15, 'max_reminders' => $maxReminders,
            'stages' => $stages, 'code_ttl_days' => 2,
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => random_int(10000, 99999)]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT',
            'created_at' => now()->subHours(3), 'updated_at' => now()->subHours(3),
        ]);

        return [$tenant->fresh(), $order, $user];
    }

    private function runSweep(): string
    {
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);
        TelegramSender::flushBots();
        try {
            $this->artisan('bot:abandoned-checkouts')->assertSuccessful();
        } finally {
            BotFactory::fakeUsing(null);
        }

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            $out .= TelegramRequests::raw($r['request'] ?? null);
        }

        return $out;
    }

    // ── settings ────────────────────────────────────────────────────────

    public function test_settings_are_normalized_per_tenant(): void
    {
        $first = $this->tenant('abandoned-first');
        $second = $this->tenant('abandoned-second');

        AbandonedCheckoutSettings::save($first, [
            'enabled' => true, 'delay_minutes' => 5, 'max_reminders' => 99, 'message' => 'برگرد و خرید را کامل کن',
        ]);

        $this->assertSame([
            'enabled' => true, 'delay_minutes' => 15, 'max_reminders' => 3, 'message' => 'برگرد و خرید را کامل کن',
            'stages' => [], 'code_ttl_days' => 2,
        ], AbandonedCheckoutSettings::forTenant($first->fresh()));
        $this->assertFalse(AbandonedCheckoutSettings::forTenant($second->fresh())['enabled']);
    }

    public function test_stages_are_clamped_deduped_and_ordered(): void
    {
        $t = $this->tenant('abandoned-stages');

        AbandonedCheckoutSettings::save($t, ['stages' => [
            ['reminder' => 3, 'percent' => 250],
            ['reminder' => 9, 'percent' => 15],
            ['reminder' => 2, 'percent' => 10],
            ['reminder' => 0, 'percent' => 5],
        ]]);

        $this->assertSame([
            ['reminder' => 1, 'percent' => 5],
            ['reminder' => 2, 'percent' => 10],
            ['reminder' => 3, 'percent' => 15],
        ], AbandonedCheckoutSettings::forTenant($t->fresh())['stages']);
    }

    public function test_each_reminder_carries_the_stage_written_for_it(): void
    {
        $settings = ['stages' => AbandonedCheckoutSettings::DEFAULT_STAGES];

        $this->assertNull(AbandonedCheckoutSettings::percentForReminder($settings, 1), 'first nudge is plain');
        $this->assertSame(10, AbandonedCheckoutSettings::percentForReminder($settings, 2));
        $this->assertSame(15, AbandonedCheckoutSettings::percentForReminder($settings, 3));
        $this->assertSame(15, AbandonedCheckoutSettings::percentForReminder($settings, 9));
    }

    public function test_a_lower_later_stage_is_not_overruled_by_a_higher_earlier_one(): void
    {
        $settings = ['stages' => AbandonedCheckoutSettings::normalizeStages([
            ['reminder' => 1, 'percent' => 20],
            ['reminder' => 2, 'percent' => 10],
        ])];

        $this->assertSame(20, AbandonedCheckoutSettings::percentForReminder($settings, 1));
        $this->assertSame(10, AbandonedCheckoutSettings::percentForReminder($settings, 2));
        $this->assertSame(10, AbandonedCheckoutSettings::percentForReminder($settings, 3));
    }

    public function test_a_reseller_shop_follows_its_sellers_policy(): void
    {
        $parent = $this->tenant('policy-parent');
        $sub = Tenant::create([
            'slug' => 'policy-sub', 'name' => 'Sub', 'type' => 'reseller', 'currency' => 'IRT',
            'status' => 'active', 'parent_tenant_id' => $parent->id, 'switches' => [], 'branding' => [],
        ]);
        AbandonedCheckoutSettings::save($parent, ['enabled' => true]);

        $this->assertTrue(AbandonedCheckoutSettings::policyFor($sub->fresh())['enabled']);
    }

    // ── the sweep ───────────────────────────────────────────────────────

    public function test_the_first_reminder_carries_no_discount(): void
    {
        [$tenant, $order] = $this->abandonedCart(AbandonedCheckoutSettings::DEFAULT_STAGES);

        $body = $this->runSweep();

        $this->assertStringContainsString('یادآوری خرید', $body);
        $this->assertStringContainsString("orderback:{$order->id}", $body, 'the invoice button');
        $this->assertStringContainsString("abstop:{$order->id}", $body, 'the customer can stop it');
        $this->assertStringNotContainsString('کد تخفیف', $body);
        $this->assertSame(0, DiscountCode::where('tenant_id', $tenant->id)->count());
    }

    public function test_the_second_reminder_mints_a_single_use_discount(): void
    {
        [$tenant, $order, $user] = $this->abandonedCart(AbandonedCheckoutSettings::DEFAULT_STAGES);
        AbandonedCheckout::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'bot_user_id' => $user->id,
            'reminders_sent' => 1, 'last_reminded_at' => now()->subHours(2),
        ]);

        $body = $this->runSweep();

        $code = DiscountCode::where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($code);
        $this->assertStringStartsWith('CART-', $code->code);
        $this->assertSame(10, (int) $code->value);
        $this->assertSame(1, (int) $code->max_uses);
        $this->assertStringContainsString($code->code, $body);
    }

    public function test_no_stages_means_no_code_is_ever_minted(): void
    {
        [$tenant, $order, $user] = $this->abandonedCart([]);
        AbandonedCheckout::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'bot_user_id' => $user->id,
            'reminders_sent' => 2, 'last_reminded_at' => now()->subHours(2),
        ]);

        $body = $this->runSweep();

        $this->assertStringContainsString('یادآوری خرید', $body);
        $this->assertSame(0, DiscountCode::where('tenant_id', $tenant->id)->count());
    }

    public function test_a_shop_that_never_enabled_it_sends_nothing(): void
    {
        [$tenant] = $this->abandonedCart([]);
        AbandonedCheckoutSettings::save($tenant, ['enabled' => false]);

        $this->assertSame('', $this->runSweep());
        $this->assertSame(0, AbandonedCheckout::count());
    }

    public function test_the_reminder_budget_is_not_exceeded(): void
    {
        [$tenant, $order, $user] = $this->abandonedCart([], 1);
        AbandonedCheckout::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'bot_user_id' => $user->id,
            'reminders_sent' => 1, 'last_reminded_at' => now()->subDay(),
        ]);

        $this->assertSame('', $this->runSweep());
    }

    public function test_a_dismissed_cart_is_never_chased(): void
    {
        [$tenant, $order, $user] = $this->abandonedCart([]);
        AbandonedCheckout::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'bot_user_id' => $user->id,
            'reminders_sent' => 0, 'dismissed_at' => now(),
        ]);

        $this->assertSame('', $this->runSweep());
    }

    public function test_an_unpaid_renewal_is_chased_like_a_first_purchase(): void
    {
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        TelegramSender::flushBots();

        try {
            $tenant = $this->tenant('ab-renew', token: '1:TEST');
            AbandonedCheckoutSettings::save($tenant, ['enabled' => true, 'delay_minutes' => 15]);
            $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242]);
            $renew = Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'renew',
                'status' => 'pending', 'amount' => 150000, 'currency' => 'IRT',
            ]);
            Order::whereKey($renew->id)->update(['created_at' => now()->subHours(2)]);

            $this->artisan('bot:abandoned-checkouts')->assertSuccessful();

            $this->assertSame(1, (int) AbandonedCheckout::where('order_id', $renew->id)->value('reminders_sent'));
        } finally {
            BotFactory::fakeUsing(null);
            TelegramSender::flushBots();
        }
    }

    public function test_a_free_order_and_a_topup_are_not_chased(): void
    {
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        TelegramSender::flushBots();

        try {
            $tenant = $this->tenant('ab-trial', token: '1:TEST');
            AbandonedCheckoutSettings::save($tenant, ['enabled' => true, 'delay_minutes' => 15]);
            $a = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4243]);
            $b = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4245]);
            $trial = Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $a->id, 'type' => 'new',
                'status' => 'pending', 'amount' => 0, 'currency' => 'IRT', 'meta' => ['trial' => true],
            ]);
            $topup = Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $b->id, 'type' => 'topup',
                'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT',
            ]);
            Order::whereIn('id', [$trial->id, $topup->id])->update(['created_at' => now()->subHours(2)]);

            $this->artisan('bot:abandoned-checkouts')->assertSuccessful();

            $this->assertSame(0, AbandonedCheckout::count());
        } finally {
            BotFactory::fakeUsing(null);
            TelegramSender::flushBots();
        }
    }

    public function test_the_lookback_window_matches_the_purge_window(): void
    {
        $lookback = (new ReflectionMethod(SendAbandonedCheckoutRemindersCommand::class, 'lookbackDays'))
            ->invoke(new SendAbandonedCheckoutRemindersCommand);
        $purgeDefault = (int) (new PurgeCommand)->getDefinition()->getOption('order-days')->getDefault();

        $this->assertSame($purgeDefault, $lookback);
    }

    public function test_a_suspended_shop_is_skipped(): void
    {
        [$tenant] = $this->abandonedCart([]);
        $tenant->update(['status' => 'suspended']);

        $this->assertSame('', $this->runSweep());
        $this->assertSame(0, AbandonedCheckout::count());
    }

    // ── recovery ────────────────────────────────────────────────────────

    public function test_a_paid_order_marks_the_abandoned_checkout_as_recovered(): void
    {
        Bus::fake();
        $tenant = $this->tenant('recovered');
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 2002]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 120000, 'currency' => 'IRT',
        ]);
        $checkout = AbandonedCheckout::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'bot_user_id' => $user->id,
            'reminders_sent' => 1, 'last_reminded_at' => now(),
        ]);

        app(OrderService::class)->markPaid($order);

        $this->assertNotNull($checkout->fresh()->recovered_at);
        $this->assertSame('paid', $order->fresh()->status);
    }

    // ── the owner's screen ──────────────────────────────────────────────

    public function test_the_feature_is_off_until_the_seller_turns_it_on(): void
    {
        $tenant = $this->shop();
        $this->assertFalse(AbandonedCheckoutSettings::forTenant($tenant)['enabled']);

        $this->tap($tenant, 'abandoned:toggle');
        $this->assertTrue(AbandonedCheckoutSettings::forTenant($tenant->fresh())['enabled']);
    }

    public function test_the_screen_lists_carts_and_offers_the_add_button(): void
    {
        $tenant = $this->shop();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'first_name' => 'Sara']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 90000, 'currency' => 'IRT',
        ]);
        $cart = AbandonedCheckout::create(['tenant_id' => $tenant->id, 'order_id' => $order->id, 'bot_user_id' => $user->id, 'reminders_sent' => 1]);

        $body = $this->tap($tenant, 'admin:abandoned');

        $this->assertStringContainsString('abstageadd', $body);
        $this->assertStringContainsString("abandon:{$cart->id}", $body);
        $this->assertStringContainsString('Sara', $body);
    }

    public function test_the_reminder_ladder_wizard_stores_a_reminder_and_a_percentage(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'abstageadd');
        $this->type($tenant, '2');
        $this->type($tenant, '15');

        $this->assertSame([['reminder' => 2, 'percent' => 15]], AbandonedCheckoutSettings::forTenant($tenant->fresh())['stages']);
    }

    public function test_a_rung_percentage_over_a_hundred_is_refused(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'abstageadd');
        $this->type($tenant, '2');
        $this->type($tenant, '150');

        $this->assertSame([], AbandonedCheckoutSettings::forTenant($tenant->fresh())['stages']);
    }

    public function test_the_delay_is_held_inside_a_sane_range(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'abandonset:delay');
        $this->type($tenant, '2');
        $this->assertNotSame(2, AbandonedCheckoutSettings::forTenant($tenant->fresh())['delay_minutes']);

        $this->type($tenant, '90');
        $this->assertSame(90, AbandonedCheckoutSettings::forTenant($tenant->fresh())['delay_minutes']);
    }

    public function test_a_rung_can_be_removed_with_a_confirmation(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'abstageadd');
        $this->type($tenant, '2');
        $this->type($tenant, '15');

        $this->tap($tenant, 'abstagedelask:0');
        $this->assertCount(1, AbandonedCheckoutSettings::forTenant($tenant->fresh())['stages']);

        $this->tap($tenant, 'abstagedel:0');
        $this->assertSame([], AbandonedCheckoutSettings::forTenant($tenant->fresh())['stages']);
    }

    public function test_a_cart_can_be_stopped_and_its_record_deleted(): void
    {
        $tenant = $this->shop();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 556]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 90000, 'currency' => 'IRT',
        ]);
        $cart = AbandonedCheckout::create(['tenant_id' => $tenant->id, 'order_id' => $order->id, 'bot_user_id' => $user->id]);

        $this->tap($tenant, "abandondismiss:{$cart->id}");
        $this->assertNotNull($cart->fresh()->dismissed_at);

        $this->tap($tenant, "abdelask:{$cart->id}");
        $this->assertNotNull(AbandonedCheckout::find($cart->id));
        $this->tap($tenant, "abdel:{$cart->id}");
        $this->assertNull(AbandonedCheckout::find($cart->id));
    }

    public function test_a_customer_can_stop_the_reminders_for_their_own_order_only(): void
    {
        $tenant = $this->shop();
        $mine = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 601]);
        $other = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 602]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $mine->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 90000, 'currency' => 'IRT',
        ]);

        $this->tap($tenant, "abstop:{$order->id}", 602);
        $this->assertSame(0, AbandonedCheckout::where('order_id', $order->id)->count(), 'somebody else\'s order');

        $this->tap($tenant, "abstop:{$order->id}", 601);
        $this->assertNotNull(AbandonedCheckout::where('order_id', $order->id)->value('dismissed_at'));
    }
}
