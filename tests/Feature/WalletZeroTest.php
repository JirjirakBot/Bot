<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\UserAdminScreen;
use App\Exceptions\WalletBalanceMovedException;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Services\OrderService;
use App\Services\WalletService;
use App\Support\MoneyInFlight;
use App\Support\TelegramSender;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🗑 صفر کردن کیف پول» — an admin takes a customer's whole balance back, from the user card.
 *
 * Until this existed it was done on the database by hand (10-29: five referral-farm wallets on one
 * shop, an `adjustment` row each, no notice). Pinned here: it goes through the ledger as ONE
 * `adjustment` row and never as a write to the column; it takes exactly the balance the admin
 * confirmed, once; the customer hears about it only when the admin chose that; it is audited with the
 * admin's id; and it refuses while a hybrid payment is counting on that balance, because zeroing then
 * makes the customer pay twice for one order.
 */
class WalletZeroTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private int $people = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function shop(array $attrs = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create(array_merge([
            'slug' => "zero{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:Z{$n}", 'bot_username' => "zerobot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ], $attrs));
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function customer(Tenant $tenant, int $balance = 0): BotUser
    {
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5000 + (++$this->people), 'first_name' => 'Cust']);
        if ($balance !== 0) {
            // Through the ledger, as every real balance got there.
            app(WalletService::class)->credit($user, $balance, 'adjustment', 'test');
        }

        return $user->fresh();
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        TenantContext::for($tenant, fn () => $bot->processUpdate($hydrator->hydrate([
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
        ], Update::class)));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    /** The bot every WalletService notice goes through for the rest of the test. */
    private function watchCustomerNotices(): FakeNutgram
    {
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        TelegramSender::flushBots();

        return $fake;
    }

    /** @return list<string> */
    private function sentTo(FakeNutgram $fake, BotUser $customer): array
    {
        $out = [];
        foreach ($fake->getRequestHistory() as $r) {
            if (! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $data = FakeNutgram::getActualData($r['request']);
            if ((string) ($data['chat_id'] ?? '') === (string) $customer->telegram_id) {
                $out[] = (string) $data['text'];
            }
        }

        return $out;
    }

    private function zeroRows(BotUser $customer): int
    {
        return WalletTransaction::where('bot_user_id', $customer->id)->where('description', UserAdminScreen::ZERO_REASON)->count();
    }

    // ── the zero itself ─────────────────────────────────────────────────

    public function test_the_card_offers_the_zero_only_when_there_is_something_to_take(): void
    {
        $tenant = $this->shop();
        $rich = $this->customer($tenant, 120000);
        $empty = $this->customer($tenant);

        $this->assertStringContainsString("auszeroask:{$rich->id}", $this->tap($tenant, "auser:{$rich->id}"));
        $this->assertStringContainsString("auszeroask:{$rich->id}", $this->tap($tenant, "auswlog:{$rich->id}"), 'and beside the ledger');
        $this->assertStringNotContainsString("auszeroask:{$empty->id}", $this->tap($tenant, "auser:{$empty->id}"));
    }

    public function test_the_confirmation_shows_the_balance_what_is_written_and_the_notice_choice(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 120000);

        $body = $this->tap($tenant, "auszeroask:{$customer->id}");

        $this->assertStringContainsString('120,000 تومان', $body);
        $this->assertStringContainsString(UserAdminScreen::ZERO_REASON, $body, 'the ledger line it will write');
        $this->assertStringContainsString("auszerodo:{$customer->id}:120000:0", $body, 'silent');
        $this->assertStringContainsString("auszerodo:{$customer->id}:120000:1", $body, 'with a notice');
        $this->assertStringContainsString("auser:{$customer->id}", $body, 'and a way out');
        $this->assertSame(120000, (int) $customer->fresh()->wallet_balance, 'asking changes nothing');
    }

    public function test_the_zero_is_one_adjustment_row_for_the_whole_balance(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 120000);

        $body = $this->tap($tenant, "auszerodo:{$customer->id}:120000:0");

        $this->assertSame(0, (int) $customer->fresh()->wallet_balance);
        $row = WalletTransaction::where('bot_user_id', $customer->id)->latest('id')->firstOrFail();
        $this->assertSame('adjustment', $row->type);
        $this->assertSame(-120000, (int) $row->amount);
        $this->assertSame(0, (int) $row->balance_after);
        $this->assertSame(UserAdminScreen::ZERO_REASON, $row->description);
        $this->assertSame($tenant->id, (int) $row->tenant_id);
        $this->assertSame(0, (int) WalletTransaction::where('bot_user_id', $customer->id)->sum('amount'), 'the ledger adds up to the column');
        $this->assertStringContainsString('کیف پول صفر شد', $body);
    }

    public function test_it_is_audited_with_the_admin_who_did_it(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 120000);

        $this->tap($tenant, "auszerodo:{$customer->id}:120000:0");

        $audit = AuditLog::where('tenant_id', $tenant->id)->where('action', 'wallet.zeroed')->firstOrFail();
        $this->assertSame(self::ADMIN, (int) $audit->actor_id);
        $this->assertSame($customer->id, (int) $audit->subject_id);
        $this->assertSame(-120000, (int) $audit->changes['amount']);
        $this->assertSame(120000, (int) $audit->changes['balance_before']);
        $this->assertSame(0, (int) $audit->changes['balance_after']);
        $this->assertFalse((bool) $audit->changes['notify']);
    }

    public function test_the_silent_zero_tells_the_customer_nothing(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 120000);
        $notices = $this->watchCustomerNotices();

        $body = $this->tap($tenant, "auszerodo:{$customer->id}:120000:0");

        $this->assertSame([], $this->sentTo($notices, $customer));
        $this->assertStringContainsString('🔕', $body, 'and the admin reads that it was silent');
    }

    public function test_the_announced_zero_tells_the_customer_and_the_admin_hears_it_arrived(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 120000);
        $notices = $this->watchCustomerNotices();

        $body = $this->tap($tenant, "auszerodo:{$customer->id}:120000:1");

        $toCustomer = $this->sentTo($notices, $customer);
        $this->assertCount(1, $toCustomer);
        $this->assertStringContainsString('➖ از کیف پول شما کسر شد', $toCustomer[0]);
        $this->assertStringContainsString('120,000', $toCustomer[0]);
        $this->assertStringContainsString(UserAdminScreen::ZERO_REASON, $toCustomer[0]);
        $this->assertStringContainsString('📨 به مشتری پیام داده شد', $body);
        $this->assertTrue((bool) AuditLog::where('action', 'wallet.zeroed')->firstOrFail()->changes['notify']);
    }

    /** A double tap, or two admins on the same card: the second finds nothing and writes nothing. */
    public function test_a_second_tap_writes_nothing(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 120000);

        $this->tap($tenant, "auszerodo:{$customer->id}:120000:0");
        $second = $this->tap($tenant, "auszerodo:{$customer->id}:120000:0");

        $this->assertSame(1, $this->zeroRows($customer));
        $this->assertSame(1, AuditLog::where('action', 'wallet.zeroed')->count());
        $this->assertStringContainsString('همین الان صفر است', $second);
    }

    /**
     * The balance moved between the confirmation and the tap — a top-up approved, a purchase. The
     * admin confirmed 120,000; taking 150,000 is not what they agreed to.
     */
    public function test_a_balance_that_moved_since_the_confirmation_is_not_taken(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 120000);
        $this->tap($tenant, "auszeroask:{$customer->id}");
        app(WalletService::class)->credit($customer, 30000, 'topup', 'arrived meanwhile');

        $body = $this->tap($tenant, "auszerodo:{$customer->id}:120000:0");

        $this->assertSame(150000, (int) $customer->fresh()->wallet_balance);
        $this->assertSame(0, $this->zeroRows($customer));
        $this->assertSame(0, AuditLog::where('action', 'wallet.zeroed')->count());
        $this->assertStringContainsString('150,000', $body, 'the admin is shown the new figure');
        $this->assertStringContainsString("auszerodo:{$customer->id}:150000:0", $body, 'and asked again for it');
    }

    // ── nothing to take ─────────────────────────────────────────────────

    public function test_an_empty_wallet_says_so_and_writes_nothing(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);

        $body = $this->tap($tenant, "auszeroask:{$customer->id}");

        $this->assertStringContainsString('همین الان صفر است', $body);
        $this->assertStringNotContainsString('auszerodo:', $body);
        $this->assertSame(0, WalletTransaction::where('bot_user_id', $customer->id)->count());
    }

    /** Zeroing a negative balance would CREDIT it — forgiving a debt — which is not this button's job. */
    public function test_a_negative_balance_is_not_forgiven(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);
        $customer->forceFill(['wallet_balance' => -5000])->save();

        $body = $this->tap($tenant, "auszeroask:{$customer->id}");

        $this->assertStringContainsString('منفی', $body);
        $this->assertStringNotContainsString('auszerodo:', $body);
        $this->assertNull(app(WalletService::class)->zero($customer, 'x'));
        $this->assertNull(app(WalletService::class)->zero($customer, 'x', -5000));
        $this->assertSame(-5000, (int) $customer->fresh()->wallet_balance);
        $this->assertSame(0, WalletTransaction::where('bot_user_id', $customer->id)->count());
    }

    public function test_the_service_refuses_a_different_sum_from_the_one_expected(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 80000);

        try {
            app(WalletService::class)->zero($customer, 'x', 70000);
            $this->fail('a different balance must not be taken');
        } catch (WalletBalanceMovedException $e) {
            $this->assertSame(80000, $e->balance);
        }

        $this->assertSame(80000, (int) $customer->fresh()->wallet_balance);
    }

    // ── who may ─────────────────────────────────────────────────────────

    public function test_a_stranger_cannot_zero_a_wallet(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 120000);
        $stranger = $this->customer($tenant);

        $this->tap($tenant, "auszerodo:{$customer->id}:120000:0", (int) $stranger->telegram_id);

        $this->assertSame(120000, (int) $customer->fresh()->wallet_balance);
    }

    public function test_another_shops_customer_cannot_be_zeroed(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $customer = $this->customer($theirs, 120000);

        $this->tap($mine, "auszerodo:{$customer->id}:120000:0");

        $this->assertSame(120000, (int) $customer->fresh()->wallet_balance);
        $this->assertSame(0, $this->zeroRows($customer));
    }

    /** The «👥 کاربران» scope, the same one «💰 تنظیم اعتبار» asks for: a support-only admin may not. */
    public function test_an_admin_without_the_users_scope_cannot_zero(): void
    {
        $tenant = $this->shop();
        $tenant->update(['branding' => array_merge($tenant->branding, ['admin_scopes' => [(string) self::ADMIN => ['tickets']]])]);
        $customer = $this->customer($tenant, 120000);

        $this->tap($tenant, "auszeroask:{$customer->id}");
        $this->tap($tenant, "auszerodo:{$customer->id}:120000:0");

        $this->assertSame(120000, (int) $customer->fresh()->wallet_balance);
    }

    /**
     * Inside a reseller's own bot the reseller is an admin but not the owner. Their customers' wallets
     * are not theirs to empty — the same rule that keeps «💰 تنظیم اعتبار» out of a sub-bot.
     */
    public function test_a_reseller_cannot_zero_wallets_in_their_own_bot(): void
    {
        $parent = $this->shop();
        $sub = $this->shop(['type' => 'reseller', 'parent_tenant_id' => $parent->id]);
        $customer = $this->customer($sub, 120000);

        $this->tap($sub, "auszerodo:{$customer->id}:120000:0");

        $this->assertSame(120000, (int) $customer->fresh()->wallet_balance);
    }

    // ── what else leans on the wallet ───────────────────────────────────

    public function test_the_confirmation_names_what_still_leans_on_the_wallet(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 120000);
        $topup = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'topup', 'status' => 'pending',
            'amount' => 50000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true],
        ]);
        Payment::create(['tenant_id' => $tenant->id, 'order_id' => $topup->id, 'rail' => 'card', 'amount' => 50000,
            'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'r.jpg']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new', 'status' => 'active',
            'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'external_id' => 'e1', 'sub_token' => 't1', 'status' => 'active', 'used_traffic_bytes' => 0,
            'meta' => ['auto_renew' => true],
        ]);

        $body = $this->tap($tenant, "auszeroask:{$customer->id}");

        $this->assertStringContainsString('50,000', $body, 'the top-up waiting for review');
        $this->assertStringContainsString('تمدید خودکار', $body);
        $this->assertStringContainsString("auszerodo:{$customer->id}:120000:0", $body, 'neither stops the zero');
    }

    // ── a hybrid payment counting on the balance ────────────────────────

    /** A customer with 40,000 paying a 100,000 order: 40,000 from the wallet, a 60,000 top-up for the rest. */
    private function hybrid(Tenant $tenant, BotUser $customer): array
    {
        $category = Category::firstOrCreate(['tenant_id' => $tenant->id, 'name' => 'د'], ['is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'پلن',
            'data_limit_gb' => 30, 'duration_days' => 30, 'price_retail' => 100000,
            'is_active' => true, 'is_manual' => false, 'visibility' => 'public', 'sort_order' => 0,
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $this->tap($tenant, "hybrid:{$order->id}", (int) $customer->telegram_id);
        $topup = Order::where('tenant_id', $tenant->id)->where('meta->hybrid', true)->firstOrFail();
        $this->assertSame(60000, (int) $topup->amount);

        return [$order, $topup];
    }

    /**
     * The receipt for the card half is waiting. Zeroing now would leave the approved 60,000 short of
     * the 100,000 order, and the customer — who paid exactly what they were asked — would be told to
     * pay again. So the zero waits, and once the receipt is approved the order settles as promised.
     */
    public function test_a_hybrid_waiting_on_its_receipt_holds_the_balance(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 40000);
        [$order, $topup] = $this->hybrid($tenant, $customer);
        Payment::create(['tenant_id' => $tenant->id, 'order_id' => $topup->id, 'rail' => 'card', 'amount' => 60000,
            'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'r.jpg']);

        $screen = $this->tap($tenant, "auszeroask:{$customer->id}");
        $stale = $this->tap($tenant, "auszerodo:{$customer->id}:40000:0");

        $this->assertStringContainsString('پرداخت ترکیبی', $screen);
        $this->assertStringContainsString('40,000 تومان آن از همین کیف پول', $screen, 'the part of the balance the order counts on');
        $this->assertStringContainsString('رسیدش در انتظار بررسی است', $screen);
        $this->assertStringNotContainsString('auszerodo:', $screen, 'no button to do it anyway');
        $this->assertStringContainsString('پرداخت ترکیبی', $stale, 'a button drawn before the hybrid is refused too');
        $this->assertSame(40000, (int) $customer->fresh()->wallet_balance);
        $this->assertSame(0, $this->zeroRows($customer));

        $topup->payments()->create(['tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => 60000, 'currency' => 'IRT',
            'status' => 'confirmed', 'confirmed_at' => now()]);
        app(OrderService::class)->markPaid($topup->fresh());

        $this->assertSame('paid', $order->fresh()->status, 'the order the customer paid for went through');
        $this->assertSame(0, (int) $customer->fresh()->wallet_balance);
    }

    /** At a gateway or about to send the receipt: a rail opened within the hour counts too. */
    public function test_a_hybrid_being_paid_right_now_holds_the_balance(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 40000);
        [, $topup] = $this->hybrid($tenant, $customer);
        Payment::create(['tenant_id' => $tenant->id, 'order_id' => $topup->id, 'rail' => 'gateway', 'amount' => 60000,
            'currency' => 'IRT', 'status' => 'pending']);

        $screen = $this->tap($tenant, "auszeroask:{$customer->id}");
        $this->tap($tenant, "auszerodo:{$customer->id}:40000:0");

        $this->assertStringContainsString('همین حالا در حال پرداخت است', $screen);
        $this->assertSame(40000, (int) $customer->fresh()->wallet_balance);
    }

    /** A hybrid tapped and walked away from promises nothing: it must not lock the wallet for weeks. */
    public function test_an_abandoned_hybrid_does_not_hold_the_balance(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 40000);
        [, $topup] = $this->hybrid($tenant, $customer);
        $old = Payment::create(['tenant_id' => $tenant->id, 'order_id' => $topup->id, 'rail' => 'card', 'amount' => 60000,
            'currency' => 'IRT', 'status' => 'pending']);
        Payment::whereKey($old->id)->update(['created_at' => now()->subHours(3)]);

        $this->tap($tenant, "auszerodo:{$customer->id}:40000:0");

        $this->assertSame(0, (int) $customer->fresh()->wallet_balance);
        $this->assertSame(1, $this->zeroRows($customer));
    }

    public function test_a_hybrid_promise_is_only_ever_this_customers(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 40000);
        $other = $this->customer($tenant, 40000);
        [$order, $topup] = $this->hybrid($tenant, $customer);
        Payment::create(['tenant_id' => $tenant->id, 'order_id' => $topup->id, 'rail' => 'card', 'amount' => 60000,
            'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'r.jpg']);

        $this->assertSame($order->id, MoneyInFlight::walletPromise($customer)?->id);
        $this->assertNull(MoneyInFlight::walletPromise($other));

        $order->update(['status' => 'canceled']);
        $this->assertNull(MoneyInFlight::walletPromise($customer), 'an order no longer pending is promised nothing');
    }

    // ── the paths nothing else reaches ──────────────────────────────────

    public function test_a_customer_who_no_longer_exists_says_so_on_both_taps(): void
    {
        $tenant = $this->shop();

        $ask = $this->tap($tenant, 'auszeroask:999999');
        $do = $this->tap($tenant, 'auszerodo:999999:5000:0');

        $this->assertStringContainsString('این کاربر پیدا نشد', $ask);
        $this->assertStringContainsString('این کاربر پیدا نشد', $do);
        $this->assertSame(0, WalletTransaction::count());
    }

    /** A fault is reported, said in the admin's words, and writes nothing — no audit line for a zero that did not happen. */
    public function test_a_fault_writes_nothing_and_is_reported(): void
    {
        Exceptions::fake();
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 120000);
        $this->app->instance(WalletService::class, new class extends WalletService
        {
            public function zero(BotUser $user, string $description, ?int $expected = null, ?array $meta = null): ?WalletTransaction
            {
                throw new RuntimeException('lock wait timeout');
            }
        });

        $body = $this->tap($tenant, "auszerodo:{$customer->id}:120000:0");

        $this->assertStringContainsString('صفر کردن کیف پول انجام نشد', $body);
        $this->assertSame(120000, (int) $customer->fresh()->wallet_balance);
        $this->assertSame(0, AuditLog::where('action', 'wallet.zeroed')->count());
        Exceptions::assertReported(RuntimeException::class);
    }

    /** The admin chose to tell the customer and the message could not go: they read why, not «📨». */
    public function test_a_notice_that_cannot_arrive_is_named_to_the_admin(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 120000);
        $customer->forceFill(['is_banned' => true])->save();
        $this->watchCustomerNotices();

        $body = $this->tap($tenant, "auszerodo:{$customer->id}:120000:1");

        $this->assertSame(0, (int) $customer->fresh()->wallet_balance, 'a banned customer\'s wallet is still zeroed');
        $this->assertStringContainsString('⚠️ به مشتری پیامی نرسید', $body);
        $this->assertStringContainsString('مسدود', $body);
        $this->assertStringNotContainsString('📨', $body);
    }

    /** Both screens are HTML: a name is the customer's own text and must not become markup. */
    public function test_a_name_with_markup_is_shown_as_text(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 120000);
        $customer->forceFill(['first_name' => '<b>Ali</b> & co'])->save();

        $confirm = $this->tap($tenant, "auszeroask:{$customer->id}");
        $done = $this->tap($tenant, "auszerodo:{$customer->id}:120000:0");

        foreach ([$confirm, $done] as $body) {
            $this->assertStringContainsString('&lt;b&gt;Ali&lt;/b&gt; &amp; co', $body);
            $this->assertStringNotContainsString('<b>Ali</b>', $body);
        }
    }

    /**
     * A metered service is paid from the wallet as it is used: the admin is told it stops. A service
     * that is no longer live is not counted for auto-renew — it will never renew anyway.
     */
    public function test_the_confirmation_counts_live_metered_and_auto_renew_services_only(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 120000);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'د', 'is_visible' => true]);
        $metered = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'مصرفی', 'billing' => 'metered',
            'price_per_gb' => 3000, 'data_limit_gb' => null, 'duration_days' => 30, 'price_retail' => 0,
            'is_active' => true, 'is_manual' => false, 'visibility' => 'public', 'sort_order' => 0,
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'plan_id' => $metered->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => [],
        ]);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'external_id' => 'm1', 'sub_token' => 'tm1', 'status' => 'active', 'used_traffic_bytes' => 0,
        ]);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'external_id' => 'x1', 'sub_token' => 'tx1', 'status' => 'expired', 'used_traffic_bytes' => 0,
            'meta' => ['auto_renew' => true],
        ]);

        $body = $this->tap($tenant, "auszeroask:{$customer->id}");

        $this->assertStringContainsString('سرویس مصرفی', $body);
        $this->assertStringNotContainsString('تمدید خودکار', $body, 'an expired service will not renew either way');
    }

    // ── walletPromise: every way a hybrid can stand ─────────────────────

    /** A hybrid top-up and its order, built directly — for the states the bot's own flow passes through. */
    private function promised(Tenant $tenant, BotUser $customer, string $topupStatus = 'pending', string $orderStatus = 'pending'): array
    {
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => $orderStatus, 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $topup = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'topup', 'status' => $topupStatus,
            'amount' => 60000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true, 'hybrid' => true, 'then_pay_order' => $order->id],
        ]);
        $order->update(['meta' => ['hybrid_topup_order' => $topup->id]]);

        return [$order, $topup];
    }

    /**
     * The approval credits the wallet and marks the top-up done; the order is settled only after the
     * Telegram notices. A zero in those seconds would take the top-up with the rest — so the promise
     * holds for a quarter of an hour after the approval, and lapses if the settlement never comes.
     */
    public function test_an_approved_top_up_keeps_the_promise_until_its_order_settles(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 100000);
        [$order] = $this->promised($tenant, $customer, topupStatus: 'active');

        $this->tap($tenant, "auszerodo:{$customer->id}:100000:0");
        $this->assertSame(100000, (int) $customer->fresh()->wallet_balance, 'the settlement is about to take it');
        $this->assertSame($order->id, MoneyInFlight::walletPromise($customer)?->id);

        $this->travel(MoneyInFlight::HYBRID_SETTLING_MINUTES + 1)->minutes();
        $this->assertNull(MoneyInFlight::walletPromise($customer), 'a settlement that never came does not hold the wallet for ever');

        $this->travelBack();
        $order->update(['status' => 'paid']);
        $this->assertNull(MoneyInFlight::walletPromise($customer), 'settled: nothing left to promise');
    }

    public function test_a_txid_waiting_for_review_holds_the_balance(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 40000);
        [$order, $topup] = $this->promised($tenant, $customer);
        $p = Payment::create(['tenant_id' => $tenant->id, 'order_id' => $topup->id, 'rail' => 'cryptowallet', 'amount' => 60000,
            'currency' => 'IRT', 'status' => 'pending', 'txid' => str_repeat('b', 64)]);
        Payment::whereKey($p->id)->update(['created_at' => now()->subDays(2)]);

        $this->assertSame($order->id, MoneyInFlight::walletPromise($customer)?->id, 'a TXID is money sent, whatever its age');
    }

    /** Past the open window a receipt no longer pins the wallet, as for every other in-flight rule. */
    public function test_a_hybrid_older_than_the_open_window_promises_nothing(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 40000);
        [, $topup] = $this->promised($tenant, $customer);
        Payment::create(['tenant_id' => $tenant->id, 'order_id' => $topup->id, 'rail' => 'card', 'amount' => 60000,
            'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'r.jpg']);
        Order::whereKey($topup->id)->update(['created_at' => now()->subDays(MoneyInFlight::OPEN_WINDOW_DAYS + 1)]);

        $this->assertNull(MoneyInFlight::walletPromise($customer));
    }

    /** Two hybrids: the newer one's order already went another way, the older one's is still waiting. */
    public function test_an_older_hybrid_still_waiting_is_found_behind_a_newer_settled_one(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 40000);
        [$waiting, $olderTopup] = $this->promised($tenant, $customer);
        [, $newerTopup] = $this->promised($tenant, $customer, orderStatus: 'canceled');
        foreach ([$olderTopup, $newerTopup] as $t) {
            Payment::create(['tenant_id' => $tenant->id, 'order_id' => $t->id, 'rail' => 'card', 'amount' => 60000,
                'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'r.jpg']);
        }

        $this->assertSame($waiting->id, MoneyInFlight::walletPromise($customer)?->id);
    }

    /** «🔄 بررسی دوباره» once the receipt is settled: the refusal gives way to the ordinary confirmation. */
    public function test_check_again_offers_the_zero_once_the_receipt_is_resolved(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 40000);
        [, $topup] = $this->promised($tenant, $customer);
        $receipt = Payment::create(['tenant_id' => $tenant->id, 'order_id' => $topup->id, 'rail' => 'card', 'amount' => 60000,
            'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'r.jpg']);

        $blocked = $this->tap($tenant, "auszeroask:{$customer->id}");
        $receipt->update(['status' => 'failed']);
        $topup->update(['status' => 'failed']);
        $again = $this->tap($tenant, "auszeroask:{$customer->id}");

        $this->assertStringContainsString("auszeroask:{$customer->id}", $blocked, 'the check-again button');
        $this->assertStringNotContainsString('auszerodo:', $blocked);
        $this->assertStringContainsString("auszerodo:{$customer->id}:40000:0", $again);
    }
}
