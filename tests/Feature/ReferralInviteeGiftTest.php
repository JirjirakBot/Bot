<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Support\ReferralGift;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «هدیه کاربر دعوت‌شده» — the invited half of the referral programme.
 *
 * The referrer's reward has always been paid on the friend's first purchase. The friend themselves
 * got either nothing or a wallet credit at `/start` — money spent on arrivals rather than on sales.
 * A welcome DISCOUNT CODE is spent the other way round, and it is the shop's own discount engine that
 * spends it: minted for one customer, one use, first purchase only, with an expiry.
 *
 * What is pinned here is the part a code cannot be trusted to do by itself — surviving a declined
 * card. A code reserves its slot the moment it lands on an invoice, and `per_user_limit = 1` means
 * the reservation left behind by an invoice that was never paid would refuse the code on the retry,
 * which is the one attempt that most needs it.
 */
class ReferralInviteeGiftTest extends TestCase
{
    use RefreshDatabase;

    private const REFERRER = 7101;

    private const NEWCOMER = 7250;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        Queue::fake();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** @return array{tenant:Tenant,plan:Plan,location:Location,referrer:BotUser} */
    private function world(array $branding = [], string $slug = 'rig'): array
    {
        $tenant = Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:'.strtoupper($slug), 'bot_username' => $slug.'bot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [9000]], $branding),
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
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'Pro',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 500000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        $referrer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::REFERRER, 'first_name' => 'Reza']);

        return compact('tenant', 'plan', 'location', 'referrer');
    }

    /** A shop whose invited customers get a 20٪ code, and whose referrers get 7 free days. */
    private function shopGivingCode(array $over = [], string $slug = 'rig'): array
    {
        return $this->world(array_merge([
            ReferralGift::MODE_KEY => ReferralGift::CODE_PERCENT,
            ReferralGift::PERCENT_KEY => 20,
            'referral_reward_mode' => 'days',
            'referral_reward_days' => 7,
            'referral_reward' => 20000,
        ], $over), $slug);
    }

    private function bot(Tenant $tenant): Nutgram
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);

        return $bot;
    }

    private function feed(Nutgram $bot, array $payload): string
    {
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

    /** `/start <payload>` as the customer's own Telegram would send it. */
    private function start(Tenant $tenant, int $telegramId, string $payload = ''): string
    {
        return $this->feed($this->bot($tenant), ['message' => [
            'message_id' => 1, 'date' => 1000, 'text' => trim('/start '.$payload),
            'chat' => ['id' => $telegramId, 'type' => 'private'],
            'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'C'],
            'entities' => [['offset' => 0, 'length' => 6, 'type' => 'bot_command']],
        ]]);
    }

    /** The invited customer, after they have followed the link. */
    private function invitee(array $w): BotUser
    {
        $this->start($w['tenant'], self::NEWCOMER, (string) self::REFERRER);

        return BotUser::where('tenant_id', $w['tenant']->id)->where('telegram_id', self::NEWCOMER)->firstOrFail();
    }

    /** Walk the buy flow far enough to get an invoice, which is where the code is spent. */
    private function checkout(array $w, BotUser $user): Order
    {
        $this->feed($this->bot($w['tenant']), ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => 'buypp:'.$w['location']->panel_id.':'.$w['plan']->id,
            'from' => ['id' => $user->telegram_id, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => $user->telegram_id, 'type' => 'private'],
                'from' => ['id' => $user->telegram_id, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);

        return Order::where('bot_user_id', $user->id)->latest('id')->firstOrFail();
    }

    private function settle(Order $order): void
    {
        $order = $order->fresh();
        Payment::firstOrCreate(
            ['order_id' => $order->id, 'rail' => 'card'],
            ['tenant_id' => $order->tenant_id, 'status' => 'confirmed', 'amount' => $order->amount, 'currency' => 'IRT'],
        );
        app(OrderService::class)->markPaid($order);
    }

    // ── The code is minted, for this one customer ───────────────────────────────────────────

    public function test_following_the_link_mints_a_unique_single_use_code_and_sends_it(): void
    {
        $w = $this->shopGivingCode();

        $said = $this->start($w['tenant'], self::NEWCOMER, (string) self::REFERRER);

        $code = DiscountCode::where('tenant_id', $w['tenant']->id)->firstOrFail();
        $this->assertStringStartsWith('REF-', $code->code);
        $this->assertSame('percent', $code->type);
        $this->assertSame(20, (int) $code->value);
        $this->assertSame(1, (int) $code->max_uses, 'one use, ever');
        $this->assertSame(1, (int) $code->per_user_limit, 'and by one customer');
        $this->assertTrue((bool) $code->first_purchase_only);
        $this->assertNotNull($code->expires_at);

        $this->assertStringContainsString($code->code, $said, 'the customer is told what their code is');

        $user = BotUser::where('telegram_id', self::NEWCOMER)->firstOrFail();
        $this->assertSame($code->code, ReferralGift::pocket($user), 'and it is in their pocket');
        $this->assertSame(self::NEWCOMER, (int) $code->owner_telegram_id, 'and nobody else may spend it');
        $this->assertSame(0, (int) $user->wallet_balance, 'a code shop credits no wallet');
    }

    public function test_a_fixed_amount_shop_mints_a_toman_code(): void
    {
        $w = $this->shopGivingCode([
            ReferralGift::MODE_KEY => ReferralGift::CODE_FIXED,
            ReferralGift::AMOUNT_KEY => 50000,
        ]);

        $this->start($w['tenant'], self::NEWCOMER, (string) self::REFERRER);

        $code = DiscountCode::where('tenant_id', $w['tenant']->id)->firstOrFail();
        $this->assertSame('fixed', $code->type);
        $this->assertSame(50000, (int) $code->value);
        $this->assertTrue((bool) $code->first_purchase_only, 'a welcome is for the first purchase whatever it is worth');
    }

    public function test_the_expiry_is_the_shops_own_setting(): void
    {
        $w = $this->shopGivingCode([ReferralGift::TTL_KEY => 7]);

        $this->start($w['tenant'], self::NEWCOMER, (string) self::REFERRER);

        $code = DiscountCode::where('tenant_id', $w['tenant']->id)->firstOrFail();
        $this->assertEqualsWithDelta(7, now()->diffInDays($code->expires_at, false), 1);
    }

    public function test_a_shop_that_gives_nothing_mints_nothing(): void
    {
        foreach ([[], [ReferralGift::MODE_KEY => ReferralGift::NONE]] as $i => $branding) {
            $w = $this->world($branding, 'nil'.$i);
            $this->start($w['tenant'], self::NEWCOMER + $i, (string) self::REFERRER);
            $this->assertSame(0, DiscountCode::where('tenant_id', $w['tenant']->id)->count());
        }
    }

    public function test_a_second_visit_does_not_mint_a_second_code(): void
    {
        $w = $this->shopGivingCode();
        $this->start($w['tenant'], self::NEWCOMER, (string) self::REFERRER);
        $this->start($w['tenant'], self::NEWCOMER, (string) self::REFERRER);

        $this->assertSame(1, DiscountCode::where('tenant_id', $w['tenant']->id)->count());
    }

    // ── It is spent without being typed ─────────────────────────────────────────────────────

    public function test_the_code_applies_itself_to_the_first_invoice(): void
    {
        $w = $this->shopGivingCode();
        $user = $this->invitee($w);

        $order = $this->checkout($w, $user);

        $this->assertSame(400000, (int) $order->amount, '500,000 less the 20٪ welcome code');
        $this->assertNotNull($order->discount_code);
        $this->assertSame(500000, (int) $order->meta['base_amount']);
    }

    /**
     * The bot tells the invited customer «هنگام خرید خودکار اعمال می‌شود» without qualifying it, so
     * every checkout that mints an invoice has to keep that promise — not just the plan one.
     */
    public function test_the_code_applies_to_a_ready_product_too(): void
    {
        $w = $this->shopGivingCode();
        $user = $this->invitee($w);

        $product = Plan::create([
            'tenant_id' => $w['tenant']->id, 'category_id' => $w['plan']->category_id, 'name' => 'Ready',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true, 'is_manual' => true,
        ]);
        ManualConfig::create([
            'tenant_id' => $w['tenant']->id, 'plan_id' => $product->id, 'config' => 'vless://x',
        ]);

        $this->feed($this->bot($w['tenant']), ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => 'buyprod:'.$product->id,
            'from' => ['id' => $user->telegram_id, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => $user->telegram_id, 'type' => 'private'],
                'from' => ['id' => $user->telegram_id, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);

        $order = Order::where('bot_user_id', $user->id)->latest('id')->firstOrFail();
        $this->assertSame($product->id, (int) $order->plan_id, 'the ready product was the thing bought');
        $this->assertSame(160000, (int) $order->amount, '200,000 less the 20٪ welcome code');
        $this->assertNotNull($order->discount_code);
    }

    public function test_a_customer_who_arrived_on_no_link_pays_the_catalogue_price(): void
    {
        $w = $this->shopGivingCode();
        $stranger = BotUser::create(['tenant_id' => $w['tenant']->id, 'telegram_id' => 7777, 'first_name' => 'S']);

        $order = $this->checkout($w, $stranger);

        $this->assertSame(500000, (int) $order->amount);
        $this->assertNull($order->discount_code);
    }

    // ── A declined card must not take the welcome away ──────────────────────────────────────

    public function test_a_failed_payment_leaves_the_code_usable_on_the_next_attempt(): void
    {
        $w = $this->shopGivingCode();
        $user = $this->invitee($w);

        $first = $this->checkout($w, $user);
        $this->assertSame(400000, (int) $first->amount);

        // The card is declined. The order stays pending and the slot it reserved stays with it.
        Payment::create([
            'tenant_id' => $w['tenant']->id, 'order_id' => $first->id, 'rail' => 'card',
            'status' => 'failed', 'amount' => 400000, 'currency' => 'IRT',
        ]);

        $this->assertSame(
            ReferralGift::pocket($user->fresh()),
            $first->discount_code,
            'the code is still in their pocket',
        );

        // They go back and buy again: the dead invoice gives the slot back, and the new one gets it.
        $retry = $this->checkout($w, $user->fresh());

        $this->assertSame(400000, (int) $retry->amount, 'the welcome survived the declined card');
        $this->assertNull($first->fresh()->discount_code, 'the abandoned invoice gave it back');
        $this->assertSame(500000, (int) $first->fresh()->amount, 'and its price with it');
        $this->assertSame(1, DB::table('discount_code_redemptions')->count(), 'exactly one slot is held');
    }

    public function test_an_invoice_being_paid_right_now_keeps_the_code(): void
    {
        // An allocated card amount is how a bank deposit finds its invoice; moving the price out
        // from under a live payment would break that matching.
        $w = $this->shopGivingCode();
        $user = $this->invitee($w);
        $paying = $this->checkout($w, $user);
        Payment::create([
            'tenant_id' => $w['tenant']->id, 'order_id' => $paying->id, 'rail' => 'card',
            'status' => 'pending', 'amount' => 400000, 'expected_amount' => 400123, 'currency' => 'IRT',
        ]);

        $this->checkout($w, $user->fresh());

        $this->assertSame(400000, (int) $paying->fresh()->amount);
        $this->assertNotNull($paying->fresh()->discount_code);
    }

    // ── Spent once, and only once ───────────────────────────────────────────────────────────

    public function test_a_paid_purchase_spends_it_and_the_next_order_is_full_price(): void
    {
        $w = $this->shopGivingCode();
        $user = $this->invitee($w);

        $this->settle($this->checkout($w, $user));

        $this->assertNull(ReferralGift::pocket($user->fresh()), 'the pocket is empty once it is spent');

        $second = $this->checkout($w, $user->fresh());
        $this->assertSame(500000, (int) $second->amount);
        $this->assertNull($second->discount_code);
    }

    public function test_a_replayed_callback_neither_double_spends_the_code_nor_double_pays_the_referrer(): void
    {
        $w = $this->shopGivingCode();
        $user = $this->invitee($w);
        $order = $this->checkout($w, $user);

        $this->settle($order);
        $this->settle($order);
        $this->settle($order->fresh());

        $code = DiscountCode::where('tenant_id', $w['tenant']->id)->firstOrFail();
        $this->assertSame(1, (int) $code->used_count, 'one use');
        $this->assertSame(1, DB::table('discount_code_redemptions')->count());
        $this->assertSame(1, $w['referrer']->walletTransactions()->where('type', 'commission')->count());
    }

    public function test_a_customer_who_already_bought_cannot_use_the_welcome_code(): void
    {
        // first_purchase_only, enforced by the discount engine itself.
        $w = $this->shopGivingCode();
        $user = $this->invitee($w);
        Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $user->id, 'plan_id' => $w['plan']->id,
            'type' => 'new', 'status' => 'active', 'amount' => 300000, 'currency' => 'IRT',
        ]);

        $order = $this->checkout($w, $user->fresh());

        $this->assertSame(500000, (int) $order->amount);
        $this->assertNull($order->discount_code);
    }

    public function test_an_unpaid_order_lying_around_is_not_a_prior_purchase(): void
    {
        $w = $this->shopGivingCode();
        $user = $this->invitee($w);
        foreach (['pending', 'failed', 'canceled', 'refunded'] as $status) {
            Order::create([
                'tenant_id' => $w['tenant']->id, 'bot_user_id' => $user->id, 'plan_id' => $w['plan']->id,
                'type' => 'new', 'status' => $status, 'amount' => 300000, 'currency' => 'IRT',
            ]);
        }

        $this->assertSame(400000, (int) $this->checkout($w, $user->fresh())->amount);
    }

    /**
     * The customer bought something that never carried the code — from their wallet, on another
     * plan — so the pocket is still full and they are no longer a first-time buyer. Opening a new
     * invoice must not take the discount off the older one they are still holding.
     */
    public function test_a_prior_sale_does_not_strip_the_code_from_an_invoice_already_holding_it(): void
    {
        $w = $this->shopGivingCode();
        $user = $this->invitee($w);
        $held = $this->checkout($w, $user);
        $this->assertSame(400000, (int) $held->amount);

        // A purchase completed elsewhere, with no referral code on it.
        Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $user->id, 'plan_id' => $w['plan']->id,
            'type' => 'new', 'status' => 'active', 'amount' => 90000, 'currency' => 'IRT',
        ]);

        $next = $this->checkout($w, $user->fresh());

        $this->assertSame(500000, (int) $next->amount, 'the new invoice gets nothing — they are not new');
        $this->assertSame(400000, (int) $held->fresh()->amount, 'and the old one keeps what it had');
        $this->assertNotNull($held->fresh()->discount_code);
        $this->assertNull(ReferralGift::pocket($user->fresh()), 'the pocket is emptied, not re-tried');
    }

    public function test_an_expired_code_is_dropped_rather_than_retried_for_ever(): void
    {
        $w = $this->shopGivingCode();
        $user = $this->invitee($w);
        DiscountCode::where('tenant_id', $w['tenant']->id)->update(['expires_at' => now()->subDay()]);

        $order = $this->checkout($w, $user);

        $this->assertSame(500000, (int) $order->amount);
        $this->assertNull(ReferralGift::pocket($user->fresh()), 'the pocket is emptied');
    }

    // ── Backward compatibility ──────────────────────────────────────────────────────────────

    public function test_a_legacy_signup_gift_still_pays_the_wallet_on_arrival(): void
    {
        $w = $this->world(['referral_signup_gift' => 5000], 'legacy');

        $said = $this->start($w['tenant'], self::NEWCOMER, (string) self::REFERRER);

        $user = BotUser::where('telegram_id', self::NEWCOMER)->firstOrFail();
        $this->assertSame(ReferralGift::SIGNUP_CREDIT, ReferralGift::mode($w['tenant']));
        $this->assertSame(5000, (int) $user->wallet_balance);
        $this->assertStringContainsString('هدیه خوش‌آمدگویی', $said);
        $this->assertSame(0, DiscountCode::where('tenant_id', $w['tenant']->id)->count(), 'no code is minted');
    }

    public function test_a_shop_with_no_signup_gift_is_read_as_none(): void
    {
        foreach ([[], ['referral_signup_gift' => 0], ['referral_signup_gift' => '']] as $i => $branding) {
            $this->assertSame(ReferralGift::NONE, ReferralGift::mode($this->world($branding, 'n'.$i)['tenant']));
        }
    }

    // ── The existing anti-abuse rules are untouched ─────────────────────────────────────────

    public function test_self_referral_and_duplicate_attribution_are_still_refused(): void
    {
        $w = $this->shopGivingCode();
        $third = BotUser::create(['tenant_id' => $w['tenant']->id, 'telegram_id' => 7199, 'first_name' => 'X']);

        $said = $this->start($w['tenant'], self::REFERRER, (string) self::REFERRER);
        $this->assertNull($w['referrer']->fresh()->referrer_id);
        $this->assertStringContainsString('لینک دعوت خودتان', $said);
        $this->assertSame(0, DiscountCode::where('tenant_id', $w['tenant']->id)->count(), 'and no code for themselves');

        $user = $this->invitee($w);
        $this->start($w['tenant'], self::NEWCOMER, (string) $third->telegram_id);
        $this->assertSame($w['referrer']->id, (int) $user->fresh()->referrer_id);
        $this->assertSame(1, DiscountCode::where('tenant_id', $w['tenant']->id)->count(), 'and no second code');
    }

    /**
     * Nobody can be invited by somebody they invited.
     *
     * The referrer arrived on their own, so they carry no referrer — and attribution only asks that.
     * Opening their own invitee's link then made each the other's referrer: a second welcome gift, a
     * rung on the invitee's milestone ladder, and commission on the referrer's purchases for the
     * friend they had just brought in. Longer loops (A → B → C → A) are the same trade with one more
     * account, so the whole upline is walked.
     */
    public function test_a_referrer_cannot_be_attributed_to_their_own_downline(): void
    {
        $w = $this->world(['referral_signup_gift' => 5000]);
        $newcomer = $this->invitee($w);
        $this->assertSame($w['referrer']->id, (int) $newcomer->referrer_id);
        $this->assertSame(5000, (int) $newcomer->wallet_balance);

        $this->start($w['tenant'], self::REFERRER, (string) self::NEWCOMER);

        $referrer = $w['referrer']->fresh();
        $this->assertNull($referrer->referrer_id, 'not invited by the friend they invited');
        $this->assertSame(0, (int) $referrer->wallet_balance, 'and no welcome gift for it');

        // Three deep: the newcomer invites a third person, whose link the referrer then opens.
        $this->start($w['tenant'], 7333, (string) self::NEWCOMER);
        $this->assertSame($newcomer->id, (int) BotUser::where('tenant_id', $w['tenant']->id)->where('telegram_id', 7333)->value('referrer_id'));
        $this->start($w['tenant'], self::REFERRER, '7333');
        $this->assertNull($w['referrer']->fresh()->referrer_id, 'nor by anyone further down the line');
    }

    // ── Two shops, two configurations ───────────────────────────────────────────────────────

    public function test_each_shop_mints_from_its_own_configuration(): void
    {
        $generous = $this->shopGivingCode([], 'gen');
        $stingy = $this->shopGivingCode([ReferralGift::PERCENT_KEY => 5], 'sti');

        $this->start($generous['tenant'], self::NEWCOMER, (string) self::REFERRER);
        $this->start($stingy['tenant'], self::NEWCOMER, (string) self::REFERRER);

        $this->assertSame(20, (int) DiscountCode::where('tenant_id', $generous['tenant']->id)->firstOrFail()->value);
        $this->assertSame(5, (int) DiscountCode::where('tenant_id', $stingy['tenant']->id)->firstOrFail()->value);
    }

    public function test_the_percentage_is_clamped_to_a_sane_range(): void
    {
        foreach ([[-5, 0], [0, 0], [120, 100], [20, 20]] as $i => [$stored, $expected]) {
            $w = $this->world([
                ReferralGift::MODE_KEY => ReferralGift::CODE_PERCENT,
                ReferralGift::PERCENT_KEY => $stored,
            ], 'clamp'.$i);
            $this->assertSame($expected, ReferralGift::percent($w['tenant']), "stored {$stored}");
        }
    }

    // ── The rest of the surface ─────────────────────────────────────────────────────────────

    public function test_a_reseller_sub_bot_mints_on_the_owners_catalogue(): void
    {
        // A reseller sells the owner's plans and the owner's codes work in their bot, so the code is
        // minted on the SOURCE tenant — the same rule OfferCode follows.
        $owner = $this->shopGivingCode([], 'own');
        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $owner['tenant']->id, 'currency' => 'IRT',
            'bot_token' => '1:SUB', 'bot_username' => 'subbot',
            'branding' => ['name' => 'Sub', ReferralGift::MODE_KEY => ReferralGift::CODE_PERCENT,
                ReferralGift::PERCENT_KEY => 20],
        ]);
        $ref = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 8101, 'first_name' => 'R']);

        $this->start($sub, 8102, (string) $ref->telegram_id);

        $this->assertSame(0, DiscountCode::where('tenant_id', $sub->id)->count(), 'not on the sub-bot');
        $this->assertSame(1, DiscountCode::where('tenant_id', $owner['tenant']->id)->count(), 'on the owner');

        $user = BotUser::where('tenant_id', $sub->id)->where('telegram_id', 8102)->firstOrFail();
        $this->assertNotNull(ReferralGift::pocket($user), 'and the customer still holds it');
    }

    public function test_purge_removes_dead_welcome_codes_but_keeps_the_ones_that_were_used(): void
    {
        $w = $this->shopGivingCode();
        $user = $this->invitee($w);
        $unused = DiscountCode::where('tenant_id', $w['tenant']->id)->firstOrFail();

        // A second customer, whose code is spent on an invoice — so it is history, not noise.
        $this->start($w['tenant'], 7301, (string) self::REFERRER);
        $other = BotUser::where('telegram_id', 7301)->firstOrFail();
        $this->checkout($w, $other);
        $used = DiscountCode::where('tenant_id', $w['tenant']->id)->whereKeyNot($unused->id)->firstOrFail();

        // A code the SELLER wrote, expired and never used — not this command's business.
        $sellers = DiscountCode::create([
            'tenant_id' => $w['tenant']->id, 'code' => 'NOWRUZ', 'type' => 'percent',
            'value' => 50, 'is_active' => true, 'expires_at' => now()->subMonth(),
        ]);

        DiscountCode::whereIn('id', [$unused->id, $used->id])->update(['expires_at' => now()->subMonth()]);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNull($unused->fresh(), 'expired and never typed — gone');
        $this->assertNotNull($used->fresh(), 'it explains a discount on a real invoice — kept');
        $this->assertNotNull($sellers->fresh(), 'the seller names their own codes; not ours to delete');
        $this->assertNotNull($user->fresh(), 'the customer is untouched');
    }

}
