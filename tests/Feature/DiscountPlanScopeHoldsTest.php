<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Services\OrderService;
use App\Services\PanelTeardown;
use App\Support\OrderPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A code fenced to one product stays fenced — through a plan delete, a stale picker, and a charge.
 *
 * Four ways the fence came down: deleting the plan nulled `plan_id` (= «همه محصولات»); a stale
 * picker button for a deleted plan saved null too and said «ذخیره شد»; «ذخیره شد» was also said about
 * a code that did not exist; and the scope was asked only when the code was typed, so re-scoping it
 * afterwards changed nothing about an invoice already holding it.
 */
class DiscountPlanScopeHoldsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 5151;

    private const BUYER = 5252;

    /** @return array{tenant:Tenant,planA:Plan,planB:Plan,loc:Location,buyer:BotUser} */
    private function world(): array
    {
        $tenant = Tenant::create([
            'slug' => 'dpsh'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:DPSH', 'bot_username' => 'dpshbot',
            'branding' => ['admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $loc = Location::create(['tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'L', 'external_ref' => '1', 'sale_enabled' => true]);
        $mk = function (string $name) use ($tenant, $category, $loc): Plan {
            $plan = Plan::create([
                'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
                'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
                'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
            ]);
            $plan->locations()->syncWithoutDetaching([$loc->id => ['price_delta' => 0]]);

            return $plan;
        };
        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'B', 'wallet_balance' => 500000]);

        return ['tenant' => $tenant, 'planA' => $mk('Alpha'), 'planB' => $mk('Bravo'), 'loc' => $loc, 'buyer' => $buyer];
    }

    private function code(Tenant $tenant, array $attrs = []): DiscountCode
    {
        return DiscountCode::create(array_merge([
            'tenant_id' => $tenant->id, 'code' => 'OFF'.random_int(100, 99999), 'type' => 'percent',
            'value' => 20, 'is_active' => true,
        ], $attrs));
    }

    private function order(array $w, Plan $plan): Order
    {
        return Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $w['loc']->id],
        ]);
    }

    // ── (a) deleting the plan ────────────────────────────────────────────────────────────────

    public function test_deleting_the_plan_does_not_widen_its_code_to_every_product(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['plan_id' => $w['planA']->id]);

        $this->tap($w['tenant'], self::ADMIN, 'plandel:'.$w['planA']->id);

        $code->refresh();
        $this->assertNull(Plan::find($w['planA']->id), 'the plan is gone');
        $this->assertSame($w['planA']->id, (int) $code->plan_id, 'the scope still names the deleted plan');
        $this->assertFalse($code->is_active, 'and the code is switched off');

        // Even switched back on by hand, it covers nothing — not the other plan.
        $code->update(['is_active' => true]);
        [$order, $said] = $this->applyCode($w, $this->order($w, $w['planB']), $code->code);
        $this->assertSame(100000, (int) $order->amount);
        $this->assertNull($order->discount_code);
        $this->assertStringContainsString('محصول انتخاب‌شده', $said);
    }

    public function test_the_delete_confirmation_says_how_many_codes_it_retires(): void
    {
        $w = $this->world();
        $this->code($w['tenant'], ['plan_id' => $w['planA']->id]);
        $this->code($w['tenant'], ['plan_id' => $w['planA']->id]);
        $this->code($w['tenant'], ['plan_id' => $w['planB']->id]);   // another plan's — not counted

        $body = $this->tap($w['tenant'], self::ADMIN, 'plandelask:'.$w['planA']->id);

        $this->assertStringContainsString('۲ کد تخفیف', $body);
    }

    public function test_a_query_builder_delete_still_leaves_the_code_matching_nothing(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['plan_id' => $w['planA']->id]);

        // No model events — the path a raw delete or a bulk action takes.
        Plan::whereKey($w['planA']->id)->delete();

        $this->assertSame($w['planA']->id, (int) $code->fresh()->plan_id);
        $this->assertTrue($code->fresh()->planIsGone());
        $this->assertFalse($code->fresh()->allowsPlan($w['planB']->id));
    }

    public function test_a_panel_teardown_that_takes_the_plans_retires_their_codes(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['plan_id' => $w['planA']->id]);
        $panel = $w['loc']->panel;
        // A plan counts as dead for the teardown once its only location is on the panel going away.
        PanelTeardown::run($panel, withPlans: true);

        $this->assertNull(Plan::find($w['planA']->id), 'precondition: the teardown took the plan');
        $this->assertFalse($code->fresh()->is_active);
        $this->assertSame($w['planA']->id, (int) $code->fresh()->plan_id);
    }

    // ── (b)/(c) the picker ───────────────────────────────────────────────────────────────────

    public function test_a_stale_picker_button_for_a_deleted_plan_is_refused_not_widened(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['plan_id' => $w['planB']->id]);
        $ghost = $w['planA']->id;
        Plan::whereKey($ghost)->delete();

        $body = $this->tap($w['tenant'], self::ADMIN, "dsetplan:{$code->id}:{$ghost}");

        $this->assertSame($w['planB']->id, (int) $code->fresh()->plan_id, 'the code keeps its scope');
        $this->assertStringNotContainsString('ذخیره شد', $body);
        $this->assertStringContainsString('دیگر وجود ندارد', $body);
    }

    public function test_a_plan_of_another_shop_is_refused_too(): void
    {
        $w = $this->world();
        $other = $this->world();
        $code = $this->code($w['tenant']);

        $this->tap($w['tenant'], self::ADMIN, "dsetplan:{$code->id}:{$other['planA']->id}");

        $this->assertNull($code->fresh()->plan_id);
    }

    public function test_saving_a_plan_onto_a_missing_code_does_not_say_saved(): void
    {
        $w = $this->world();

        $body = $this->tap($w['tenant'], self::ADMIN, "dsetplan:999999:{$w['planA']->id}");

        $this->assertStringNotContainsString('ذخیره شد', $body);
        $this->assertStringContainsString('پیدا نشد', $body);
    }

    public function test_a_real_plan_still_saves(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant']);

        $body = $this->tap($w['tenant'], self::ADMIN, "dsetplan:{$code->id}:{$w['planA']->id}");

        $this->assertSame($w['planA']->id, (int) $code->fresh()->plan_id);
        $this->assertStringContainsString('ذخیره شد', $body);
    }

    // ── (d) re-asked where it is charged ────────────────────────────────────────────────────

    public function test_a_code_re_scoped_after_it_was_applied_is_taken_off_at_payment(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['plan_id' => $w['planA']->id]);
        [$order] = $this->applyCode($w, $this->order($w, $w['planA']), $code->code);
        $this->assertSame(80000, (int) $order->amount, 'precondition: applied');
        $this->assertSame(1, (int) $code->fresh()->used_count);

        // The seller points the code at the other plan; the invoice is still open.
        $code->update(['plan_id' => $w['planB']->id]);

        $body = $this->tap($w['tenant'], self::BUYER, "pay:{$order->id}:wallet");

        $order->refresh();
        $this->assertSame('pending', $order->status, 'nothing was charged on the stale total');
        $this->assertSame(100000, (int) $order->amount);
        $this->assertNull($order->discount_code);
        $this->assertSame(0, (int) $code->fresh()->used_count, 'the reserved slot went back');
        $this->assertSame(0, DB::table('discount_code_redemptions')->where('order_id', $order->id)->count());
        $this->assertStringContainsString('برداشته شد', $body);
    }

    public function test_a_code_still_in_scope_is_paid_as_applied(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['plan_id' => $w['planA']->id]);
        [$order] = $this->applyCode($w, $this->order($w, $w['planA']), $code->code);

        $this->assertFalse(OrderPricing::dropOutOfScopeDiscount($order));
        $this->assertSame(80000, (int) $order->fresh()->amount);
    }

    /** Switched off after it was applied is a promise honoured — only the SCOPE is re-asked. */
    public function test_a_code_switched_off_after_it_was_applied_is_not_stripped(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['plan_id' => $w['planA']->id]);
        [$order] = $this->applyCode($w, $this->order($w, $w['planA']), $code->code);
        $code->update(['is_active' => false]);

        $this->assertFalse(OrderPricing::dropOutOfScopeDiscount($order->fresh()));
    }

    public function test_reprice_does_not_re_apply_a_code_that_no_longer_covers_the_order(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['plan_id' => $w['planA']->id]);
        [$order] = $this->applyCode($w, $this->order($w, $w['planA']), $code->code);
        $code->update(['plan_id' => $w['planB']->id]);

        [$amount] = OrderPricing::reprice($order->fresh(), 200000, $order->meta ?? []);

        $this->assertSame(200000, $amount);
    }

    public function test_the_code_card_names_a_deleted_plan_rather_than_a_dash(): void
    {
        $w = $this->world();
        $code = $this->code($w['tenant'], ['plan_id' => $w['planA']->id]);
        Plan::whereKey($w['planA']->id)->delete();

        $this->assertStringContainsString('محصول حذف‌شده', $this->tap($w['tenant'], self::ADMIN, 'disc:'.$code->id));
    }

    /**
     * «🧩 پرداخت ترکیبی» settles the order later, from OrderService, when the shortfall is confirmed —
     * a charge that never passes through BuyScreen::pay. Re-scoping the code between the hybrid tap
     * and the card approval must not let the discount ride along to that wallet debit.
     */
    public function test_a_hybrid_settlement_does_not_charge_a_code_re_scoped_in_between(): void
    {
        Queue::fake();
        $w = $this->world();
        $this->setWallet($w['buyer'], 50000);
        $code = $this->code($w['tenant'], ['plan_id' => $w['planA']->id]);
        [$order] = $this->applyCode($w, $this->order($w, $w['planA']), $code->code);
        $this->assertSame(80000, (int) $order->amount, 'precondition: applied');

        $this->tap($w['tenant'], self::BUYER, "hybrid:{$order->id}");
        $topup = Order::where('tenant_id', $w['tenant']->id)->where('meta->hybrid', true)->firstOrFail();
        $this->assertSame(30000, (int) $topup->amount);

        $code->update(['plan_id' => $w['planB']->id]);

        $topup->payments()->create([
            'tenant_id' => $w['tenant']->id, 'rail' => 'card', 'amount' => 30000, 'currency' => 'IRT',
            'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        app(OrderService::class)->markPaid($topup->fresh());

        $order->refresh();
        $this->assertSame('pending', $order->status, 'not settled at a discount the code no longer gives');
        $this->assertNull($order->discount_code);
        $this->assertSame(100000, (int) $order->amount);
        $this->assertSame(0, (int) $code->fresh()->used_count, 'the reserved slot went back');
        $this->assertSame(80000, (int) $w['buyer']->fresh()->wallet_balance, 'the credit stands, nothing debited');
    }

    /** Same, with a wallet that could cover the full price: the customer agreed to 80 000, not 100 000. */
    public function test_a_hybrid_settlement_does_not_silently_charge_the_undiscounted_price(): void
    {
        Queue::fake();
        $w = $this->world();
        $this->setWallet($w['buyer'], 50000);
        $code = $this->code($w['tenant'], ['plan_id' => $w['planA']->id]);
        [$order] = $this->applyCode($w, $this->order($w, $w['planA']), $code->code);
        $this->tap($w['tenant'], self::BUYER, "hybrid:{$order->id}");
        $topup = Order::where('tenant_id', $w['tenant']->id)->where('meta->hybrid', true)->firstOrFail();

        $code->update(['plan_id' => $w['planB']->id]);
        $this->setWallet($w['buyer'], 200000);   // a cashback / another top-up landed meanwhile

        $topup->payments()->create([
            'tenant_id' => $w['tenant']->id, 'rail' => 'card', 'amount' => 30000, 'currency' => 'IRT',
            'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        app(OrderService::class)->markPaid($topup->fresh());

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(230000, (int) $w['buyer']->fresh()->wallet_balance);
    }

    /** The group fence, re-asked on the wallet confirm screen (wconfirm) — not only on the rail tap. */
    public function test_a_customer_moved_out_of_the_codes_group_loses_it_on_the_wallet_confirm(): void
    {
        $w = $this->world();
        $vip = UserGroup::create(['tenant_id' => $w['tenant']->id, 'name' => 'VIP']);
        $other = UserGroup::create(['tenant_id' => $w['tenant']->id, 'name' => 'Normal']);
        DB::table('bot_users')->where('id', $w['buyer']->id)->update(['group_id' => $vip->id]);
        $code = $this->code($w['tenant'], ['group_id' => $vip->id]);
        [$order] = $this->applyCode($w, $this->order($w, $w['planA']), $code->code);
        $this->assertSame(80000, (int) $order->amount, 'precondition: applied');

        DB::table('bot_users')->where('id', $w['buyer']->id)->update(['group_id' => $other->id]);

        $body = $this->tap($w['tenant'], self::BUYER, "wconfirm:{$order->id}");

        $this->assertSame(100000, (int) $order->fresh()->amount);
        $this->assertNull($order->fresh()->discount_code);
        $this->assertStringContainsString('برداشته شد', $body);
        $this->assertStringNotContainsString('pay:'.$order->id.':wallet', $body, 'no «تأیید و پرداخت» at the stale price');
    }

    // ── plumbing ─────────────────────────────────────────────────────────────────────────────

    private function setWallet(BotUser $user, int $balance): void
    {
        DB::table('bot_users')->where('id', $user->id)->update(['wallet_balance' => $balance]);
    }

    /** @return array{0:Order,1:string} */
    private function applyCode(array $w, Order $order, string $code): array
    {
        $buyer = $w['buyer'];
        $buyer->update(['meta' => array_merge($buyer->meta ?? [], ['awaiting' => "discount:{$order->id}"])]);

        $said = $this->dispatch($w['tenant'], ['message' => [
            'message_id' => 5, 'date' => 1000, 'text' => $code,
            'chat' => ['id' => self::BUYER, 'type' => 'private'],
            'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'B'],
        ]]);

        return [$order->fresh(), $said];
    }

    private function tap(Tenant $tenant, int $from, string $data): string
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

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }
}
