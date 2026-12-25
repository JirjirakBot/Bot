<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\InvoiceScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\Provisioning\ProvisioningService;
use App\Services\RefundService;
use App\Services\SaleReversal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * What a referrer actually receives — four ways, and the floor under all of them.
 *
 * The reward is claimed ONCE per referred customer, ever, and the claim is set before the payout is
 * attempted. That ordering is what makes the fallback the important test in this file: a mode that
 * cannot be delivered — no live service to extend, a gift plan the seller deleted — must pay cash,
 * because there is no second chance to pay anything at all.
 */
class ReferralRewardModeTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{tenant:Tenant,plan:Plan,location:Location,panel:Panel,referrer:BotUser,buyer:BotUser} */
    private function world(array $branding = []): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p',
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

        $referrer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7001, 'first_name' => 'R']);
        $buyer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 7002, 'first_name' => 'B',
            'referrer_id' => $referrer->id,
        ]);

        return compact('tenant', 'plan', 'location', 'panel', 'referrer', 'buyer');
    }

    /** The referrer's own live service, which the days and volume modes need. */
    private function liveService(array $w): Account
    {
        $order = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['referrer']->id, 'plan_id' => $w['plan']->id,
            'type' => 'new', 'status' => 'active', 'amount' => 200000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['referrer']->id, 'panel_id' => $w['panel']->id,
            'order_id' => $order->id, 'external_id' => 'r_7001', 'status' => 'active',
            'data_limit_gb' => 100, 'expires_at' => now()->addDays(20),
        ]);
    }

    /** The referred customer's first real purchase, paid — which is what triggers the reward. */
    private function firstPurchase(array $w, int $amount = 200000): Order
    {
        $order = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'plan_id' => $w['plan']->id,
            'type' => 'new', 'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT',
            'tracking_number' => 'TRK-'.uniqid(), 'meta' => ['location_id' => $w['location']->id, 'base_amount' => 200000],
        ]);
        Payment::create([
            'tenant_id' => $w['tenant']->id, 'order_id' => $order->id, 'rail' => 'card',
            'status' => 'confirmed', 'amount' => $amount, 'currency' => 'IRT',
        ]);
        app(OrderService::class)->markPaid($order);

        return $order->fresh();
    }

    /** The reward order the referrer was given, if any. */
    private function rewardOrder(array $w, string $flag): ?Order
    {
        return Order::where('bot_user_id', $w['referrer']->id)
            ->whereNotNull('meta')
            ->get()
            ->first(fn (Order $o): bool => (bool) ($o->meta[$flag] ?? false));
    }

    /**
     * A 100% code makes a zero-Toman order, and it is not a purchase: throwaway accounts on a reusable
     * code each paid the referrer the full-price percentage. The reward waits for a real purchase.
     */
    public function test_a_zero_toman_order_does_not_pay_the_referrer_and_does_not_use_up_the_reward(): void
    {
        $w = $this->world(['referral_reward' => 20000]);

        $this->firstPurchase($w, amount: 0);
        $this->assertSame(0, (int) $w['referrer']->fresh()->wallet_balance);

        $this->firstPurchase($w);
        $this->assertSame(20000, (int) $w['referrer']->fresh()->wallet_balance);
    }

    /** The percentage is of what the friend paid: a 99% code is worth 1% of the reward, not all of it. */
    public function test_the_percentage_reward_is_of_what_the_friend_paid_after_the_discount(): void
    {
        $w = $this->world(['referral_percent' => 10]);

        $this->firstPurchase($w, amount: 2000);

        $this->assertSame(200, (int) $w['referrer']->fresh()->wallet_balance);
    }

    public function test_an_opted_in_shop_rewards_each_paid_purchase_once_and_reverses_its_refund(): void
    {
        $w = $this->world(['referral_percent' => 10, 'referral_recurring_percent' => true]);
        $this->firstPurchase($w);
        $second = $this->firstPurchase($w, amount: 100000);
        app(OrderService::class)->markPaid($second);
        $this->assertSame(30000, (int) $w['referrer']->fresh()->wallet_balance);

        app(SaleReversal::class)->reverse($second);
        app(SaleReversal::class)->reverse($second);
        $this->assertSame(20000, (int) $w['referrer']->fresh()->wallet_balance);

        $w['tenant']->update(['branding' => ['referral_percent' => 10]]);
        $this->firstPurchase($w);
        $this->assertSame(20000, (int) $w['referrer']->fresh()->wallet_balance);
    }

    /** Buy, refund, and the referrer kept the reward: with a fresh account each time that was money for nothing. */
    public function test_the_one_time_reward_goes_back_with_a_refund_and_can_be_earned_again(): void
    {
        $w = $this->world(['referral_reward' => 20000]);
        $first = $this->firstPurchase($w);
        $this->assertSame(20000, (int) $w['referrer']->fresh()->wallet_balance);

        app(SaleReversal::class)->reverse($first);
        app(SaleReversal::class)->reverse($first);
        $this->assertSame(0, (int) $w['referrer']->fresh()->wallet_balance);

        $this->firstPurchase($w);
        $this->firstPurchase($w);
        $this->assertSame(20000, (int) $w['referrer']->fresh()->wallet_balance, 'earned by the purchase that stayed, once');
    }

    /** Spent already: what is left is taken, and the friend does not earn a second reward. */
    public function test_a_spent_one_time_reward_is_not_paid_twice(): void
    {
        $w = $this->world(['referral_reward' => 20000]);
        $first = $this->firstPurchase($w);
        $w['referrer']->fresh()->forceFill(['wallet_balance' => 5000])->save();

        app(SaleReversal::class)->reverse($first);
        $this->assertSame(0, (int) $w['referrer']->fresh()->wallet_balance);

        $this->firstPurchase($w);
        $this->assertSame(0, (int) $w['referrer']->fresh()->wallet_balance);
    }

    public function test_a_paid_renewal_rewards_the_referrer_and_a_partial_refund_reclaims_its_share(): void
    {
        $w = $this->world(['referral_percent' => 10, 'referral_recurring_percent' => true]);
        $first = $this->firstPurchase($w);
        $account = Account::where('order_id', $first->id)->firstOrFail();
        $renewal = app(InvoiceScreen::class)->mintRenewal($w['tenant'], $w['buyer'], $account, $w['plan'], $w['location']);
        Payment::create([
            'tenant_id' => $w['tenant']->id, 'order_id' => $renewal->id, 'rail' => 'card',
            'status' => 'confirmed', 'amount' => $renewal->amount, 'currency' => 'IRT',
        ]);
        app(OrderService::class)->markPaid($renewal);
        app(OrderService::class)->markPaid($renewal->fresh());
        $this->assertSame(40000, (int) $w['referrer']->fresh()->wallet_balance);

        $this->assertNotNull(app(RefundService::class)->refund($renewal->fresh(), deleteService: false, amount: 40000));
        app(SaleReversal::class)->reverse($renewal->fresh(), share: 0.2);
        $this->assertSame(36000, (int) $w['referrer']->fresh()->wallet_balance);
        $this->assertSame(4000, $renewal->fresh()->meta['recurring_referral']['reversed']);
    }

    // ── volume ──────────────────────────────────────────────────────────

    public function test_a_referrer_can_be_paid_in_extra_volume_on_their_live_service(): void
    {
        $w = $this->world(['referral_reward_mode' => 'volume', 'referral_reward_gb' => 15]);
        $account = $this->liveService($w);

        $this->firstPurchase($w);

        $reward = $this->rewardOrder($w, 'referral_volume');
        $this->assertNotNull($reward, 'no volume reward order was created');
        $this->assertSame(15, (int) $reward->meta['add_gb']);
        $this->assertSame($account->id, (int) $reward->meta['account_id']);
        $this->assertSame(0, (int) $reward->amount, 'the reward costs the referrer nothing');
        $this->assertSame(0, (int) $w['referrer']->fresh()->wallet_balance, 'and no cash was paid as well');
    }

    public function test_volume_falls_back_to_cash_when_the_referrer_has_no_live_service(): void
    {
        // The claim flag is set BEFORE the payout is attempted, so a mode that cannot be delivered has
        // to pay something — there is no second chance at this reward, ever.
        $w = $this->world(['referral_reward_mode' => 'volume', 'referral_reward_gb' => 15, 'referral_reward' => 20000]);

        $this->firstPurchase($w);

        $this->assertNull($this->rewardOrder($w, 'referral_volume'));
        $this->assertSame(20000, (int) $w['referrer']->fresh()->wallet_balance);
    }

    public function test_volume_with_no_amount_set_pays_cash_rather_than_zero_gigabytes(): void
    {
        $w = $this->world(['referral_reward_mode' => 'volume', 'referral_reward' => 20000]);
        $this->liveService($w);

        $this->firstPurchase($w);

        $this->assertNull($this->rewardOrder($w, 'referral_volume'));
        $this->assertSame(20000, (int) $w['referrer']->fresh()->wallet_balance);
    }

    // ── a whole free service ────────────────────────────────────────────

    public function test_a_referrer_can_be_paid_with_a_free_service(): void
    {
        $w = $this->world(['referral_reward_mode' => 'config']);
        $w['tenant']->update(['branding' => array_merge($w['tenant']->branding, [
            'referral_reward_plan_id' => $w['plan']->id,
        ])]);

        $this->firstPurchase($w);

        $reward = $this->rewardOrder($w, 'referral_config');
        $this->assertNotNull($reward, 'no free-service order was created');
        $this->assertSame($w['plan']->id, (int) $reward->plan_id);
        $this->assertSame('new', $reward->type);
        $this->assertSame(0, (int) $reward->amount);
        $this->assertFalse((bool) ($reward->meta['trial'] ?? false), 'a trial is purged by the cleanup cron; this is earned');
        $this->assertSame(0, (int) $w['referrer']->fresh()->wallet_balance);
    }

    public function test_the_free_service_is_actually_provisioned_to_the_referrer(): void
    {
        $w = $this->world(['referral_reward_mode' => 'config']);
        $w['tenant']->update(['branding' => array_merge($w['tenant']->branding, [
            'referral_reward_plan_id' => $w['plan']->id,
        ])]);

        $this->firstPurchase($w);
        $reward = $this->rewardOrder($w, 'referral_config');
        (new ProvisionAccountJob($reward->id))->handle(app(ProvisioningService::class));

        $this->assertNotNull(
            Account::where('order_id', $reward->id)->where('bot_user_id', $w['referrer']->id)->first(),
            'the referrer has no service to show for their reward',
        );
    }

    public function test_a_gift_plan_the_seller_deleted_pays_cash_instead_of_failing(): void
    {
        // Without the check, the order would be created and the PROVISIONING job would fail — after
        // the one-time claim was already spent. The referrer would end up with nothing, permanently.
        $w = $this->world(['referral_reward_mode' => 'config', 'referral_reward' => 20000]);
        $w['tenant']->update(['branding' => array_merge($w['tenant']->branding, [
            'referral_reward_plan_id' => 99999,
        ])]);

        $this->firstPurchase($w);

        $this->assertNull($this->rewardOrder($w, 'referral_config'));
        $this->assertSame(20000, (int) $w['referrer']->fresh()->wallet_balance);
    }

    public function test_a_gift_plan_that_was_switched_off_pays_cash(): void
    {
        $w = $this->world(['referral_reward_mode' => 'config', 'referral_reward' => 20000]);
        $w['plan']->update(['is_active' => false]);
        $w['tenant']->update(['branding' => array_merge($w['tenant']->branding, [
            'referral_reward_plan_id' => $w['plan']->id,
        ])]);

        $this->firstPurchase($w);

        $this->assertNull($this->rewardOrder($w, 'referral_config'));
        $this->assertSame(20000, (int) $w['referrer']->fresh()->wallet_balance);
    }

    /**
     * Reported from a live shop: the reward plan «هدیه» was attached to exactly one server, and that
     * server's panel is reseller-only. The plan is active, so every check passed, the one-time claim
     * was spent, and the job then died with «no location to provision on». The referrer got nothing
     * and — the claim being one-time — could never be paid again.
     *
     * «Still sellable» has to mean sellable to THIS referrer. An ordinary customer cannot be served
     * from a reseller-only panel, so this reward is undeliverable and the cash floor is what the
     * shop actually promised. The shop keeps selling normally on its own panel throughout, which is
     * how this stayed invisible: only the gift was broken.
     */
    public function test_a_gift_plan_whose_only_server_is_reseller_only_pays_cash(): void
    {
        $w = $this->world(['referral_reward_mode' => 'config', 'referral_reward' => 20000]);
        $gift = $this->giftPlanOn($w, fn (Panel $p) => $p->update(['audience' => 'reseller']));
        $w['tenant']->update(['branding' => array_merge($w['tenant']->branding, [
            'referral_reward_plan_id' => $gift->id,
        ])]);

        $this->firstPurchase($w);

        $this->assertNull(
            $this->rewardOrder($w, 'referral_config'),
            'an order that can never be provisioned must not be created',
        );
        $this->assertSame(20000, (int) $w['referrer']->fresh()->wallet_balance, 'the referrer is paid the cash floor');
    }

    /** The same, when the seller switched sales off on the reward plan's only node. */
    public function test_a_gift_plan_whose_only_node_has_sales_off_pays_cash(): void
    {
        $w = $this->world(['referral_reward_mode' => 'config', 'referral_reward' => 20000]);
        $gift = $this->giftPlanOn($w, null, fn (Location $l) => $l->update(['sale_enabled' => false]));
        $w['tenant']->update(['branding' => array_merge($w['tenant']->branding, [
            'referral_reward_plan_id' => $gift->id,
        ])]);

        $this->firstPurchase($w);

        $this->assertNull($this->rewardOrder($w, 'referral_config'));
        $this->assertSame(20000, (int) $w['referrer']->fresh()->wallet_balance);
    }

    /**
     * The shop keeps the gift panel OUT of its catalogue on purpose, and still gives gifts on it.
     *
     * Reported live: the seller moved the reward plan's panel from «only resellers» to «everyone»,
     * retried, and got the identical error — because the audience gate was never the whole story.
     * «نمایش در فروشگاه» was off too, and a reward order names no node, so every candidate was
     * judged by the strict SALE rule that exists to stop a SALE sliding onto a hidden server.
     *
     * Giving away your own stock on a panel you do not sell from is a legitimate setup — the
     * relaxation for it already existed and only ever reached the node an order had NAMED.
     */
    public function test_a_gift_can_be_handed_out_on_a_panel_kept_out_of_the_shop(): void
    {
        $w = $this->world(['referral_reward_mode' => 'config', 'referral_reward' => 20000]);
        $gift = $this->giftPlanOn($w, fn (Panel $p) => $p->update(['meta' => ['shop_hidden' => true]]));
        $w['tenant']->update(['branding' => array_merge($w['tenant']->branding, [
            'referral_reward_plan_id' => $gift->id,
        ])]);

        $this->firstPurchase($w);

        $reward = $this->rewardOrder($w, 'referral_config');
        $this->assertNotNull($reward, 'the shop may give away stock on a panel it does not sell from');
        $this->assertSame(0, (int) $w['referrer']->fresh()->wallet_balance, 'so no cash fallback was needed');

        // The node has to be ON the order: that is what earns the relaxation in the provisioner.
        $node = Location::where('name', 'GiftNode')->firstOrFail();
        $this->assertSame($node->id, (int) ($reward->meta['location_id'] ?? 0));

        // …and it actually provisions, which is the half the seller was missing.
        (new ProvisionAccountJob($reward->id))->handle(app(ProvisioningService::class));
        $this->assertNotNull(
            Account::where('order_id', $reward->id)->first(),
            'the referrer still has no service to show for their reward',
        );
    }

    /** A reward plan on its OWN panel/node, so breaking it cannot break the shop's ordinary sales. */
    private function giftPlanOn(array $w, ?callable $tweakPanel = null, ?callable $tweakNode = null): Plan
    {
        $panel = Panel::create([
            'tenant_id' => $w['tenant']->id, 'type' => 'marzban', 'name' => 'GiftPanel',
            'base_url' => 'http://gift.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $tweakPanel && $tweakPanel($panel);

        $node = Location::create([
            'tenant_id' => $w['tenant']->id, 'panel_id' => $panel->id, 'name' => 'GiftNode',
            'external_ref' => '9', 'sale_enabled' => true,
        ]);
        $tweakNode && $tweakNode($node);

        $plan = Plan::create([
            'tenant_id' => $w['tenant']->id, 'category_id' => $w['plan']->category_id, 'name' => 'هدیه',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$node->id => ['price_delta' => 0]]);

        return $plan;
    }

    // ── the modes that already existed still behave ─────────────────────

    public function test_cash_is_still_the_default(): void
    {
        $w = $this->world(['referral_reward' => 25000]);

        $this->firstPurchase($w);

        $this->assertSame(25000, (int) $w['referrer']->fresh()->wallet_balance);
    }

    public function test_free_days_still_extends_the_live_service(): void
    {
        $w = $this->world(['referral_reward_mode' => 'days', 'referral_reward_days' => 7]);
        $account = $this->liveService($w);

        $this->firstPurchase($w);

        $reward = $this->rewardOrder($w, 'referral_days');
        $this->assertNotNull($reward);
        $this->assertSame(7, (int) $reward->meta['add_days']);
        $this->assertSame($account->id, (int) $reward->meta['account_id']);
    }

    public function test_the_reward_is_still_paid_exactly_once_per_referred_customer(): void
    {
        // Whatever the mode, the claim is the thing that stops a refund-and-rebuy farming it.
        $w = $this->world(['referral_reward_mode' => 'volume', 'referral_reward_gb' => 5]);
        $this->liveService($w);

        $this->firstPurchase($w);
        $first = Order::where('bot_user_id', $w['referrer']->id)->get()
            ->filter(fn (Order $o): bool => (bool) ($o->meta['referral_volume'] ?? false))->count();

        // A second paid order from the same referred customer.
        $second = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'plan_id' => $w['plan']->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT',
            'tracking_number' => 'TRK-2', 'meta' => ['location_id' => $w['location']->id],
        ]);
        Payment::create([
            'tenant_id' => $w['tenant']->id, 'order_id' => $second->id, 'rail' => 'card',
            'status' => 'confirmed', 'amount' => 200000, 'currency' => 'IRT',
        ]);
        app(OrderService::class)->markPaid($second);

        $after = Order::where('bot_user_id', $w['referrer']->id)->get()
            ->filter(fn (Order $o): bool => (bool) ($o->meta['referral_volume'] ?? false))->count();

        $this->assertSame(1, $first);
        $this->assertSame(1, $after, 'a second purchase must not pay the referrer again');
    }

    public function test_the_minimum_purchase_gate_still_applies_to_every_mode(): void
    {
        $w = $this->world([
            'referral_reward_mode' => 'volume',
            'referral_reward_gb' => 5,
            'referral_min_purchase' => 500000,
        ]);
        $this->liveService($w);

        $this->firstPurchase($w);   // 200,000 — below the threshold

        $this->assertNull($this->rewardOrder($w, 'referral_volume'));
        $this->assertSame(0, (int) $w['referrer']->fresh()->wallet_balance);
    }

    // ── the admin picker ────────────────────────────────────────────────

    public function test_the_admin_picks_a_mode_and_a_gift_plan(): void
    {
        $w = $this->world();
        BotUser::create(['tenant_id' => $w['tenant']->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        $this->tap($w['tenant'], 'refmodeset:volume');
        $this->assertSame('volume', $w['tenant']->fresh()->branding['referral_reward_mode']);

        $this->tap($w['tenant']->fresh(), 'refmodeset:config');
        $this->tap($w['tenant']->fresh(), 'refplanset:'.$w['plan']->id);
        $this->assertSame($w['plan']->id, (int) $w['tenant']->fresh()->branding['referral_reward_plan_id']);
    }

    public function test_an_invented_mode_or_a_foreign_plan_is_refused(): void
    {
        $w = $this->world(['referral_reward_mode' => 'wallet']);
        BotUser::create(['tenant_id' => $w['tenant']->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        $other = Tenant::create([
            'slug' => 'other', 'name' => 'O', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '2:T', 'bot_username' => 'obot', 'branding' => [],
        ]);
        $otherCat = Category::create(['tenant_id' => $other->id, 'name' => 'c', 'is_visible' => true]);
        $foreign = Plan::create([
            'tenant_id' => $other->id, 'category_id' => $otherCat->id, 'name' => 'theirs', 'duration_days' => 30,
            'data_limit_gb' => 10, 'protocols' => ['vless'], 'price_retail' => 1000,
            'visibility' => 'public', 'is_active' => true,
        ]);

        $this->tap($w['tenant'], 'refmodeset:bananas');
        $this->assertSame('wallet', $w['tenant']->fresh()->branding['referral_reward_mode']);

        $this->tap($w['tenant']->fresh(), 'refplanset:'.$foreign->id);
        $this->assertArrayNotHasKey('referral_reward_plan_id', $w['tenant']->fresh()->branding);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ]));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }
}
