<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Panels\PanelAdapterFactory;
use App\Support\BankCards;
use App\Support\PaymentKeyboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Four shop policies a seller sets and a customer feels.
 *
 * Grouped because they share nothing but that: an invite-only door, the order of the payment
 * buttons, which bank card a group pays into, and refunding everyone when a product is withdrawn.
 * Each is small; each is also a place where getting it wrong costs money or locks out a paying
 * customer, which is why none of them is left to «it obviously works».
 */
class ShopPolicyBatchTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const BUYER = 5551;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{tenant:Tenant,panel:Panel,location:Location,plan:Plan,user:BotUser} */
    private function world(array $switches = []): array
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => $switches,
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => "http://p{$n}.test", 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        $user = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Sara',
        ]);

        return compact('tenant', 'panel', 'location', 'plan', 'user');
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);
    }

    private function send(Tenant $tenant, string $text, int $from = self::BUYER, array $sender = []): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            // The bot syncs the name and handle from every update, so a test that asserts on them has
            // to send them — setting them on the row first and then dispatching would overwrite it.
            'from' => array_merge(['id' => $from, 'is_bot' => false, 'first_name' => 'C'], $sender),
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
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

    // ── invite-only entry ────────────────────────────────────────────────

    public function test_a_stranger_is_turned_away_when_the_shop_is_invite_only(): void
    {
        ['tenant' => $tenant] = $this->world(['invite_only' => true]);

        $body = $this->send($tenant, '/start', from: 7777);

        $this->assertStringContainsString('ورود با دعوت', $body);
        $this->assertStringNotContainsString('menu:buy', $body, 'no storefront for someone without a link');
    }

    public function test_arriving_on_a_referral_link_opens_the_shop_in_the_same_start(): void
    {
        // The gate is checked AFTER the payload is consumed, so an invited person is not told to go
        // and find an invite they are holding.
        ['tenant' => $tenant, 'user' => $host] = $this->world(['invite_only' => true]);

        $body = $this->send($tenant, '/start '.$host->telegram_id, from: 7777);

        $this->assertStringNotContainsString('ورود با دعوت', $body);
        $this->assertStringContainsString('menu:buy', $body);
    }

    public function test_an_existing_customer_is_never_locked_out_by_the_new_rule(): void
    {
        // The switch arrives after they bought. Reading «no referrer» as «not invited» would close
        // the shop on every customer the seller already has.
        ['tenant' => $tenant, 'user' => $user, 'plan' => $plan] = $this->world(['invite_only' => true]);
        Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 200000, 'currency' => 'IRT', 'meta' => [],
        ]);

        $body = $this->send($tenant, '/start');

        $this->assertStringNotContainsString('ورود با دعوت', $body);
    }

    public function test_the_admin_can_always_get_in(): void
    {
        ['tenant' => $tenant] = $this->world(['invite_only' => true]);

        $this->assertStringNotContainsString('ورود با دعوت', $this->send($tenant, '/start', from: self::ADMIN));
    }

    public function test_an_old_buy_button_does_not_bypass_the_closed_door(): void
    {
        // Callback data lives in a message on somebody's phone forever, so the gate is on the ACTION
        // and not only on the menu that drew it.
        ['tenant' => $tenant] = $this->world(['invite_only' => true]);

        $body = $this->tap($tenant, 'menu:buy', from: 7777);

        $this->assertStringContainsString('ورود با دعوت', $body);
    }

    // ── the order of the payment buttons ─────────────────────────────────

    public function test_the_shops_own_rail_order_decides_the_rows(): void
    {
        ['tenant' => $tenant, 'user' => $user, 'plan' => $plan] = $this->world();
        $tenant->update(['branding' => array_merge($tenant->branding, ['rail_order' => ['card', 'wallet']])]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT', 'meta' => [],
        ]);

        $json = json_encode(PaymentKeyboard::forOrder($tenant->fresh(), $order->id, 'menu:buy'));

        $this->assertLessThan(
            strpos($json, 'wconfirm'),
            strpos($json, 'pay:'.$order->id.':card'),
            'the card row must come before the wallet row when the shop says so',
        );
    }

    public function test_a_rail_the_shop_never_ordered_is_still_offered(): void
    {
        // An order saved before a rail existed must not lose that rail; railOrder appends the rest.
        ['tenant' => $tenant] = $this->world();
        $tenant->update(['branding' => array_merge($tenant->branding, ['rail_order' => ['card']])]);

        $order = PaymentKeyboard::railOrder($tenant->fresh());

        $this->assertSame('card', $order[0]);
        foreach (PaymentKeyboard::RAILS as $rail) {
            $this->assertContains($rail, $order, "{$rail} disappeared from the order");
        }
    }

    public function test_a_crafted_rail_name_cannot_get_into_the_order(): void
    {
        ['tenant' => $tenant] = $this->world();
        $tenant->update(['branding' => array_merge($tenant->branding, ['rail_order' => ['card', 'not-a-rail']])]);

        $this->assertNotContains('not-a-rail', PaymentKeyboard::railOrder($tenant->fresh()));
    }

    public function test_the_admin_can_move_a_rail_and_reset_the_order(): void
    {
        ['tenant' => $tenant] = $this->world();
        $tenant->update(['payment_config' => ['card' => ['cards' => [['number' => '6037991122334455', 'holder' => 'x']]], 'plisio' => ['api_key' => 'k', 'usd_irt_rate' => '60000']]]);

        $screen = $this->tap($tenant->fresh(), 'rlmove:card:up');
        $order = PaymentKeyboard::railOrder($tenant->fresh());
        $this->assertSame('wallet', $order[2], 'card and wallet swapped');
        $this->assertSame('card', $order[1]);
        $this->assertStringNotContainsString('rlmove:hooshpay', $screen, 'a rail no customer can be offered is not in the list');
        $this->assertStringContainsString('خاموش یا تنظیم‌نشده', $screen);

        // One tap moves past the rails that are not shown, or it would look like nothing happened.
        $this->tap($tenant->fresh(), 'rlmove:plisio:up');
        $order = PaymentKeyboard::railOrder($tenant->fresh());
        $this->assertLessThan(array_search('wallet', $order, true), array_search('plisio', $order, true));
        $this->assertCount(count(PaymentKeyboard::RAILS), $order);

        $this->tap($tenant->fresh(), 'rlreset');
        $this->assertSame(PaymentKeyboard::RAILS, PaymentKeyboard::railOrder($tenant->fresh()));
    }

    // ── a bank card per user group ───────────────────────────────────────

    public function test_a_group_with_its_own_card_sees_only_that_card(): void
    {
        // Mixing the group's card with the general ones would send some of that group's deposits to
        // the wrong account at random, which is worse than either choice.
        ['tenant' => $tenant, 'user' => $user] = $this->world();
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 0]);
        $user->update(['group_id' => $group->id]);

        BankCards::save($tenant, [
            ['number' => '6037-1111', 'holder' => 'General'],
            ['number' => '5022-2222', 'holder' => 'VIP', 'group_id' => $group->id],
        ]);

        $cards = BankCards::forBuyer($tenant->fresh(), $user->fresh());

        $this->assertCount(1, $cards);
        $this->assertSame('5022-2222', $cards[0]['number']);
    }

    public function test_a_buyer_outside_the_group_never_sees_its_card(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->world();
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 0]);

        BankCards::save($tenant, [
            ['number' => '6037-1111', 'holder' => 'General'],
            ['number' => '5022-2222', 'holder' => 'VIP', 'group_id' => $group->id],
        ]);

        $numbers = array_column(BankCards::forBuyer($tenant->fresh(), $user), 'number');

        $this->assertSame(['6037-1111'], $numbers);
    }

    public function test_a_group_with_no_card_of_its_own_still_has_somewhere_to_pay(): void
    {
        // A group without its own account is not a group that cannot pay.
        ['tenant' => $tenant, 'user' => $user] = $this->world();
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'Plain', 'discount_percent' => 0]);
        $user->update(['group_id' => $group->id]);

        BankCards::save($tenant, [['number' => '6037-1111', 'holder' => 'General']]);

        $this->assertSame('6037-1111', BankCards::forBuyer($tenant->fresh(), $user->fresh())[0]['number']);
    }

    public function test_every_card_being_assigned_to_a_group_still_leaves_a_card_to_show(): void
    {
        // Otherwise an invoice would print no card number at all — the shop asking for money and
        // giving nowhere to send it.
        ['tenant' => $tenant, 'user' => $user] = $this->world();
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 0]);

        BankCards::save($tenant, [['number' => '5022-2222', 'holder' => 'VIP', 'group_id' => $group->id]]);

        $this->assertNotEmpty(BankCards::forBuyer($tenant->fresh(), $user));
    }

    public function test_the_admin_assigns_and_clears_a_cards_group(): void
    {
        ['tenant' => $tenant] = $this->world();
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 0]);
        BankCards::save($tenant, [['number' => '6037-1111', 'holder' => 'A']]);

        $ref = BankCards::ref(0, BankCards::of($tenant->fresh())[0]);
        $this->tap($tenant->fresh(), "cardgrpset:{$ref}:{$group->id}");
        $this->assertSame($group->id, BankCards::of($tenant->fresh())[0]['group_id']);

        $this->tap($tenant->fresh(), "cardgrpset:{$ref}:0");
        $this->assertArrayNotHasKey('group_id', BankCards::of($tenant->fresh())[0]);
    }

    public function test_a_group_from_another_shop_cannot_be_pinned_to_a_card(): void
    {
        ['tenant' => $tenant] = $this->world();
        ['tenant' => $other] = $this->world();
        $foreign = UserGroup::create(['tenant_id' => $other->id, 'name' => 'Theirs', 'discount_percent' => 0]);
        BankCards::save($tenant, [['number' => '6037-1111', 'holder' => 'A']]);

        // A live reference, so the only thing refusing this is the foreign group.
        $ref = BankCards::ref(0, BankCards::of($tenant->fresh())[0]);
        $this->tap($tenant->fresh(), "cardgrpset:{$ref}:{$foreign->id}");

        $this->assertArrayNotHasKey('group_id', BankCards::of($tenant->fresh())[0]);
    }

    // ── withdrawing a product, with the money back ───────────────────────

    public function test_deleting_a_product_with_refunds_pays_every_buyer_and_removes_the_service(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'plan' => $plan, 'user' => $user] = $this->world();

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 200000, 'currency' => 'IRT',
            'tracking_number' => 'TRK-1', 'meta' => [],
        ]);
        Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'status' => 'confirmed', 'amount' => 200000, 'currency' => 'IRT',
        ]);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'sara_5551', 'status' => 'active',
            'data_limit_gb' => 100, 'expires_at' => now()->addDays(20),
        ]);

        $this->tap($tenant, "plandelrefund:{$plan->id}");

        $this->assertSame(200000, (int) $user->fresh()->wallet_balance, 'the money went back to the wallet');
        $this->assertSame('refunded', $order->fresh()->status);
        $this->assertNull(Account::where('order_id', $order->id)->first(), 'and the service is gone');
        $this->assertNull($tenant->plans()->find($plan->id), 'the plan is deleted last');
    }

    public function test_a_free_order_is_not_refunded_to_zero_and_stripped_of_its_service(): void
    {
        // A trial or a family child costs nothing, so «refunding» it would delete a customer's
        // service and hand them zero — the shop confiscating a gift.
        ['tenant' => $tenant, 'panel' => $panel, 'plan' => $plan, 'user' => $user] = $this->world();
        $trial = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT',
            'tracking_number' => 'TRK-FREE', 'meta' => ['trial' => true],
        ]);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $trial->id, 'external_id' => 'trial_5551', 'status' => 'active',
            'data_limit_gb' => 1, 'expires_at' => now()->addDays(1),
        ]);

        // No refundable order, so the flow refuses rather than quietly deleting the trial.
        $body = $this->tap($tenant, "plandelrefundask:{$plan->id}");

        $this->assertStringContainsString('قابل بازپرداختی', $body);
        $this->assertSame('paid', $trial->fresh()->status);
        $this->assertNotNull(Account::where('order_id', $trial->id)->first());
    }

    public function test_a_second_run_does_not_pay_the_same_customer_twice(): void
    {
        // The plan is deleted last, so a failed run is repeatable — which is only safe because the
        // refund claim makes an already-refunded order a no-op.
        ['tenant' => $tenant, 'plan' => $plan, 'user' => $user] = $this->world();
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 50000, 'currency' => 'IRT',
            'tracking_number' => 'TRK-2', 'meta' => [],
        ]);

        $this->tap($tenant, "plandelrefund:{$plan->id}");
        $this->assertSame(50000, (int) $user->fresh()->wallet_balance);

        // Same order, asked again through the single-order path.
        $this->tap($tenant, "refunddel:{$order->id}");
        $this->assertSame(50000, (int) $user->fresh()->wallet_balance, 'no second payout');
    }

    // ── the welcome greets the customer ──────────────────────────────────

    public function test_the_welcome_can_greet_the_customer_by_name(): void
    {
        ['tenant' => $tenant] = $this->world();
        $tenant->update(['branding' => array_merge($tenant->branding, [
            'texts' => ['welcome' => 'سلام {user} عزیز، به {name} خوش آمدید'],
        ])]);

        $body = $this->send($tenant->fresh(), '/start', sender: ['first_name' => 'Sara']);

        $this->assertStringContainsString('سلام Sara عزیز', $body);
        $this->assertStringContainsString('به Shop خوش آمدید', $body, 'the brand token still works');
    }

    public function test_the_handle_token_renders_an_at_mention_and_never_a_bare_at(): void
    {
        // «سلام @» is worse than a greeting that quietly uses what it has, and a Telegram account
        // without a handle is common.
        ['tenant' => $tenant] = $this->world();
        $tenant->update(['branding' => array_merge($tenant->branding, [
            'texts' => ['welcome' => 'سلام {username}'],
        ])]);

        $withHandle = $this->send($tenant->fresh(), '/start', sender: ['first_name' => 'S', 'username' => 'sara_vpn']);
        $this->assertStringContainsString('@sara_vpn', $withHandle);

        // Same shop, a different customer who has no handle at all.
        $without = $this->send($tenant->fresh(), '/start', from: 6002, sender: ['first_name' => 'Reza']);
        $this->assertStringContainsString('سلام Reza', $without);
        $this->assertStringNotContainsString('سلام @', $without);
    }

    public function test_an_unconfigured_crypto_rail_is_not_ready(): void
    {
        ['tenant' => $tenant] = $this->world();

        $this->assertFalse(PaymentKeyboard::railReady($tenant, 'nowpay'));
        $this->assertFalse(PaymentKeyboard::railReady($tenant, 'crypto'));
        // Card-to-card needs a card a customer can be shown — none added prints no invoice.
        $this->assertFalse(PaymentKeyboard::railReady($tenant, 'card'));
        $tenant->update(['payment_config' => ['card' => ['cards' => [['number' => '6037991122334455', 'holder' => 'x']]]]]);
        $this->assertTrue(PaymentKeyboard::railReady($tenant->fresh(), 'card'));

        PlatformSetting::put('usd_irt_rate', '60000');
        PlatformSetting::put('usd_irt_rate_at', now()->toIso8601String());
        $tenant->update(['payment_config' => ['nowpay' => ['api_key' => 'np_live']]]);
        $this->assertTrue(PaymentKeyboard::railReady($tenant->fresh(), 'nowpay'));
    }
}
