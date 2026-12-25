<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\MassWalletCreditJob;
use App\Jobs\MassWalletZeroJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use App\Support\BulkWalletRun;
use App\Support\TelegramSender;
use App\Support\TenantContext;
use App\Support\TransferLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🗑 صفر کردن همگانی کیف پول» — every wallet in a segment back to 0, from «💰 شارژ همگانی».
 *
 * The bulk twin of the user card's zero (WalletZeroTest). What is pinned: only wallets holding
 * something are touched, each as one `adjustment` row carrying the batch id; the «gift only» scope
 * leaves alone every wallet that has ever held the customer's own money — asked again per chunk, so a
 * top-up that lands mid-run is spared; a resumed batch never takes what arrived after a customer's
 * zero; a hybrid payment's balance is left and counted; banned users and other shops are untouched;
 * and the two confirmations, the audit line, the double-tap guard and the guards all hold.
 */
class MassWalletZeroTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private int $people = 0;

    private function shop(array $attrs = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create(array_merge([
            'slug' => "mz{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:MZ{$n}", 'bot_username' => "mzbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ], $attrs));
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    /** A customer whose balance the shop gave (an `adjustment`), plus `$own` paid in as a top-up. */
    private function customer(Tenant $tenant, int $gift = 0, int $own = 0): BotUser
    {
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 6000 + (++$this->people), 'first_name' => 'C']);
        if ($gift > 0) {
            app(WalletService::class)->credit($user, $gift, 'adjustment', 'Mass credit #old');
        }
        if ($own > 0) {
            app(WalletService::class)->credit($user, $own, 'topup', 'Top-up');
        }

        return $user->fresh();
    }

    private function zeroRun(Tenant $tenant, string $scope, bool $notify = false, string $batch = 'b1', string $seg = 'all', ?int $admin = null): void
    {
        (new MassWalletZeroJob($tenant->id, $seg, $scope, $notify, $admin, $batch))->handle(app(WalletService::class));
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN, int $messageId = 1): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        TenantContext::for($tenant, fn () => $bot->processUpdate($hydrator->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => $messageId, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ])));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function watchSends(): FakeNutgram
    {
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        TelegramSender::flushBots();

        return $fake;
    }

    /** @return list<string> */
    private function sentTo(FakeNutgram $fake, int $chatId): array
    {
        $out = [];
        foreach ($fake->getRequestHistory() as $r) {
            if (! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $data = FakeNutgram::getActualData($r['request']);
            if ((string) ($data['chat_id'] ?? '') === (string) $chatId) {
                $out[] = (string) $data['text'];
            }
        }

        return $out;
    }

    private function balance(BotUser $u): int
    {
        return (int) $u->fresh()->wallet_balance;
    }

    // ── the run ─────────────────────────────────────────────────────────

    public function test_gift_only_spares_every_wallet_that_ever_held_the_customers_own_money(): void
    {
        $tenant = $this->shop();
        $gift = $this->customer($tenant, gift: 80000);
        $mixed = $this->customer($tenant, gift: 80000, own: 50000);

        $this->zeroRun($tenant, 'gift');

        $this->assertSame(0, $this->balance($gift));
        $this->assertSame(130000, $this->balance($mixed), 'some of that is money they paid');
    }

    public function test_all_zeroes_everyone_holding_a_balance_as_one_adjustment_row_each(): void
    {
        $tenant = $this->shop();
        $gift = $this->customer($tenant, gift: 80000);
        $mixed = $this->customer($tenant, gift: 80000, own: 50000);
        $empty = $this->customer($tenant);

        $this->zeroRun($tenant, 'all', batch: 'b-all');

        $this->assertSame(0, $this->balance($gift));
        $this->assertSame(0, $this->balance($mixed));
        $row = WalletTransaction::where('bot_user_id', $mixed->id)->latest('id')->firstOrFail();
        $this->assertSame('adjustment', $row->type);
        $this->assertSame(-130000, (int) $row->amount);
        $this->assertSame(MassWalletZeroJob::DESCRIPTION, $row->description, 'what the customer reads: no batch id');
        $this->assertSame('b-all', $row->meta['mass_zero']);
        $this->assertSame(0, WalletTransaction::where('bot_user_id', $empty->id)->count(), 'an empty wallet gets no row');
    }

    public function test_banned_users_and_other_shops_are_untouched(): void
    {
        $tenant = $this->shop();
        $other = $this->shop();
        $banned = $this->customer($tenant, gift: 80000);
        $banned->forceFill(['is_banned' => true])->save();
        $elsewhere = $this->customer($other, gift: 80000);

        $this->zeroRun($tenant, 'all');

        $this->assertSame(80000, $this->balance($banned));
        $this->assertSame(80000, $this->balance($elsewhere));
    }

    /**
     * A resumed batch skips the customers it already did. A plain second zero would also take a
     * top-up that landed after their zero — money that was never part of what the admin confirmed.
     */
    public function test_a_resumed_batch_never_takes_what_arrived_after_a_customers_zero(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, gift: 80000);

        $this->zeroRun($tenant, 'all', batch: 'b-res');
        app(WalletService::class)->credit($customer, 30000, 'topup', 'arrived after');
        $this->zeroRun($tenant, 'all', batch: 'b-res');

        $this->assertSame(30000, $this->balance($customer));
        $this->assertSame(1, WalletTransaction::where('meta->mass_zero', 'b-res')->count());
    }

    /** Each chunk re-asks the scope for its own page: a top-up between fan-out and chunk is spared. */
    public function test_a_chunk_re_asks_the_scope_for_its_page(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, gift: 80000);
        app(WalletService::class)->credit($customer, 20000, 'topup', 'landed after the fan-out');

        (new MassWalletZeroJob($tenant->id, 'all', 'gift', false, null, 'b-chunk', [$customer->id]))->handle(app(WalletService::class));

        $this->assertSame(100000, $this->balance($customer));
    }

    public function test_a_hybrid_payment_keeps_its_balance_and_the_admin_is_told(): void
    {
        $tenant = $this->shop();
        $plain = $this->customer($tenant, gift: 80000);
        $paying = $this->customer($tenant, gift: 40000);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'د', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'پلن',
            'data_limit_gb' => 30, 'duration_days' => 30, 'price_retail' => 100000,
            'is_active' => true, 'is_manual' => false, 'visibility' => 'public', 'sort_order' => 0,
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $paying->id, 'plan_id' => $plan->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $topup = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $paying->id, 'type' => 'topup', 'status' => 'pending',
            'amount' => 60000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true, 'hybrid' => true, 'then_pay_order' => $order->id],
        ]);
        $order->update(['meta' => ['hybrid_topup_order' => $topup->id]]);
        Payment::create(['tenant_id' => $tenant->id, 'order_id' => $topup->id, 'rail' => 'card', 'amount' => 60000,
            'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'r.jpg']);
        $sends = $this->watchSends();

        $this->zeroRun($tenant, 'all', admin: self::ADMIN);

        $this->assertSame(0, $this->balance($plain));
        $this->assertSame(40000, $this->balance($paying), 'promised to the order the customer is paying for');
        $report = implode("\n", $this->sentTo($sends, self::ADMIN));
        $this->assertStringContainsString('80,000', $report, 'the total actually taken');
        $this->assertStringContainsString('پرداخت ترکیبی', $report);
        $this->assertStringContainsString((string) $paying->telegram_id, $report, 'named, so the admin can find them');
    }

    public function test_customers_are_told_only_when_the_admin_chose_it(): void
    {
        $tenant = $this->shop();
        $silent = $this->customer($tenant, gift: 80000);
        $sends = $this->watchSends();
        $this->zeroRun($tenant, 'all', notify: false, batch: 'b-silent');
        $this->assertSame([], $this->sentTo($sends, (int) $silent->telegram_id));

        $told = $this->customer($tenant, gift: 70000);
        $blocked = $this->customer($tenant, gift: 60000);
        $blocked->forceFill(['blocked_bot_at' => now()])->save();
        $this->zeroRun($tenant, 'all', notify: true, batch: 'b-told');

        $toTold = $this->sentTo($sends, (int) $told->telegram_id);
        $this->assertCount(1, $toTold);
        $this->assertStringContainsString('صفر شد', $toTold[0]);
        $this->assertStringContainsString('70,000', $toTold[0]);
        $this->assertSame([], $this->sentTo($sends, (int) $blocked->telegram_id), 'a blocked chat is not spent on');
        $this->assertSame(0, $this->balance($blocked), 'but their wallet is zeroed all the same');
    }

    public function test_a_suspended_shops_queued_run_does_nothing(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, gift: 80000);
        $tenant->update(['status' => 'suspended']);

        $this->zeroRun($tenant, 'all');

        $this->assertSame(80000, $this->balance($customer));
    }

    public function test_it_runs_on_the_bulk_queue(): void
    {
        $this->assertSame('bulk', (new MassWalletZeroJob(1, 'all', 'gift', false))->queue);
    }

    // ── the screens ─────────────────────────────────────────────────────

    public function test_it_is_reached_from_the_mass_credit_screen(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('mzeroask', $this->tap($tenant, 'admin:masscredit'));
        $this->assertStringContainsString('mzeroseg:all', $this->tap($tenant, 'mzeroask'));
    }

    public function test_step_one_counts_the_wallets_and_the_ones_holding_own_money(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, gift: 10000);
        $this->customer($tenant, gift: 20000);
        $this->customer($tenant, gift: 30000, own: 50000);
        $this->customer($tenant);

        $body = $this->tap($tenant, 'mzeroseg:all');

        $this->assertStringContainsString('3 نفر · جمع 110,000 تومان', $body);
        $this->assertStringContainsString('1 نفر از این‌ها (جمع موجودی 80,000 تومان)', $body);
        $this->assertStringContainsString('mzeroscope:all:gift', $body);
        $this->assertStringContainsString('(2 نفر)', $body, 'the gift-only headcount on its button');
        $this->assertStringContainsString('mzeroscope:all:all', $body);
    }

    public function test_step_two_states_exactly_this_runs_figures_and_asks_about_the_notice(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, gift: 10000);
        $this->customer($tenant, gift: 30000, own: 50000);

        $body = $this->tap($tenant, 'mzeroscope:all:gift');

        $this->assertStringContainsString('1 نفر', $body);
        $this->assertStringContainsString('10,000 تومان', $body);
        $this->assertStringContainsString('mzerogo:all:gift:0', $body);
        $this->assertStringContainsString('mzerogo:all:gift:1', $body);
    }

    public function test_confirming_zeroes_audits_once_and_a_double_tap_starts_nothing(): void
    {
        $tenant = $this->shop();
        $gift = $this->customer($tenant, gift: 10000);
        $mixed = $this->customer($tenant, gift: 30000, own: 50000);

        $this->tap($tenant, 'mzerogo:all:gift:0', messageId: 77);
        app(WalletService::class)->credit($gift, 5000, 'adjustment', 'given again');
        $second = $this->tap($tenant, 'mzerogo:all:gift:0', messageId: 77);

        $this->assertSame(5000, $this->balance($gift), 'the second tap ran nothing');
        $this->assertSame(80000, $this->balance($mixed));
        $this->assertStringContainsString('قبلاً با همین تأیید', $second);
        $audit = AuditLog::where('tenant_id', $tenant->id)->where('action', 'wallet.mass_zero')->sole();
        $this->assertSame(self::ADMIN, (int) $audit->actor_id);
        $this->assertSame('gift', $audit->changes['scope']);
        $this->assertSame(1, (int) $audit->changes['users']);
        $this->assertSame(10000, (int) $audit->changes['total']);
        $this->assertSame(1, WalletTransaction::where('meta->mass_zero', $audit->changes['batch'])->count(),
            'the audit line names the batch its ledger rows carry');
    }

    public function test_resellers_are_not_a_segment_here(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, gift: 80000);

        $this->tap($tenant, 'mzerogo:reseller:all:0');
        $this->tap($tenant, 'mzerogo:all:everything:0');

        $this->assertSame(80000, $this->balance($customer));
        $this->assertSame(0, AuditLog::where('action', 'wallet.mass_zero')->count());
    }

    /** The «💰 مالی» scope, the same one the mass credit asks for: a support-only admin may not. */
    public function test_an_admin_without_the_finance_scope_cannot_run_it(): void
    {
        $tenant = $this->shop();
        $tenant->update(['branding' => array_merge($tenant->branding, ['admin_scopes' => [(string) self::ADMIN => ['users']]])]);
        $customer = $this->customer($tenant, gift: 80000);

        $this->tap($tenant, 'mzerogo:all:all:0');

        $this->assertSame(80000, $this->balance($customer));
    }

    public function test_a_reseller_cannot_run_it_in_their_own_bot(): void
    {
        $parent = $this->shop();
        $sub = $this->shop(['type' => 'reseller', 'parent_tenant_id' => $parent->id]);
        $customer = $this->customer($sub, gift: 80000);

        $this->tap($sub, 'mzerogo:all:all:0');

        $this->assertSame(80000, $this->balance($customer));
    }

    public function test_a_stranger_cannot_run_it(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, gift: 80000);

        $this->tap($tenant, 'mzerogo:all:all:0', (int) $customer->telegram_id);

        $this->assertSame(80000, $this->balance($customer));
    }

    // ── balances from before this bot's records ─────────────────────────

    /**
     * A shop that moved here from another bot keeps the balances it moved: ShopImport writes a new
     * customer's straight onto the row with no ledger entry, and an existing customer's as an
     * `adjustment` tagged `wallet_move`. Nobody knows what that money was, so «gift only» spares it —
     * also when the shop has credited the same customer since. «all» still takes it.
     */
    public function test_gift_only_spares_balances_moved_in_from_another_bot(): void
    {
        $tenant = $this->shop();
        $gift = $this->customer($tenant, gift: 80000);
        $imported = $this->customer($tenant);
        $imported->forceFill(['wallet_balance' => 90000])->save();
        $importedThenGiven = $this->customer($tenant);
        $importedThenGiven->forceFill(['wallet_balance' => 50000])->save();
        app(WalletService::class)->credit($importedThenGiven, 30000, 'adjustment', 'Mass credit #later');
        $moved = $this->customer($tenant);
        DB::table('wallet_transactions')->insert([
            'bot_user_id' => $moved->id, 'tenant_id' => $tenant->id, 'amount' => 70000, 'type' => 'adjustment',
            'balance_after' => 70000, 'description' => 'انتقال موجودی کیف پول از ربات قبلی',
            'meta' => json_encode(['mirzabot' => ['wallet_move' => true]]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $moved->forceFill(['wallet_balance' => 70000])->save();

        $this->zeroRun($tenant, 'gift', batch: 'b-gift');

        $this->assertSame(0, $this->balance($gift));
        $this->assertSame(90000, $this->balance($imported));
        $this->assertSame(80000, $this->balance($importedThenGiven));
        $this->assertSame(70000, $this->balance($moved));

        $this->zeroRun($tenant, 'all', batch: 'b-all');

        $this->assertSame(0, $this->balance($imported));
        $this->assertSame(0, $this->balance($importedThenGiven));
        $this->assertSame(0, $this->balance($moved));
    }

    public function test_step_one_counts_a_moved_balance_among_the_spared(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, gift: 10000);
        $imported = $this->customer($tenant);
        $imported->forceFill(['wallet_balance' => 90000])->save();

        $body = $this->tap($tenant, 'mzeroseg:all');

        $this->assertStringContainsString('1 نفر از این‌ها (جمع موجودی 90,000 تومان)', $body);
        $this->assertStringContainsString('ربات قبلی', $body);
    }

    // ── the screens' other branches ─────────────────────────────────────

    public function test_step_one_with_nobody_holding_a_balance_offers_nothing(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant);

        $body = $this->tap($tenant, 'mzeroseg:all');

        $this->assertStringContainsString('کسی موجودی کیف پول ندارد', $body);
        $this->assertStringNotContainsString('mzeroscope:', $body);
        $this->assertStringContainsString('mzeroask', $body, 'only the way back');
    }

    public function test_step_one_offers_no_gift_run_when_every_wallet_may_hold_own_money(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, own: 50000);

        $body = $this->tap($tenant, 'mzeroseg:all');

        $this->assertStringNotContainsString('mzeroscope:all:gift', $body);
        $this->assertStringContainsString('mzeroscope:all:all', $body);
    }

    public function test_step_one_without_own_money_says_nothing_about_it(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, gift: 10000);

        $body = $this->tap($tenant, 'mzeroseg:all');

        $this->assertStringNotContainsString('💳', $body);
        $this->assertStringNotContainsString('mzeroscope:all:gift', $body, 'the two runs would be the same run');
        $this->assertStringContainsString('mzeroscope:all:all', $body);
    }

    /** Emptied between the two steps: no button to run on nobody, back to step one with the new figures. */
    public function test_step_two_with_nobody_left_goes_back_to_step_one(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant);

        $body = $this->tap($tenant, 'mzeroscope:all:all');

        $this->assertStringContainsString('کسی موجودی کیف پول ندارد', $body);
        $this->assertStringNotContainsString('mzerogo:', $body);
    }

    public function test_unknown_segments_and_scopes_are_ignored_on_every_step(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, gift: 10000);

        foreach (['mzeroseg:reseller', 'mzeroseg:group:1', 'mzeroscope:reseller:all', 'mzeroscope:all:everything'] as $data) {
            $body = $this->tap($tenant, $data);
            $this->assertStringNotContainsString('mzerogo:', $body, $data);
            $this->assertStringNotContainsString('mzeroscope:', $body, $data);
        }
    }

    // ── the run's other branches ────────────────────────────────────────

    public function test_a_segment_narrows_the_run(): void
    {
        $tenant = $this->shop();
        $live = $this->customer($tenant, gift: 10000);
        $idle = $this->customer($tenant, gift: 20000);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $live->id, 'type' => 'new', 'status' => 'active',
            'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $live->id, 'order_id' => $order->id,
            'external_id' => 'e1', 'sub_token' => 't1', 'status' => 'active', 'used_traffic_bytes' => 0,
        ]);

        $this->zeroRun($tenant, 'all', seg: 'active');

        $this->assertSame(0, $this->balance($live));
        $this->assertSame(20000, $this->balance($idle));
    }

    public function test_a_run_with_nobody_to_zero_still_reports_once(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant);
        $sends = $this->watchSends();

        $this->zeroRun($tenant, 'all', admin: self::ADMIN);

        $report = $this->sentTo($sends, self::ADMIN);
        $this->assertCount(1, $report);
        $this->assertStringContainsString('کیف پول‌های صفرشده: 0', $report[0]);
    }

    /**
     * The root only queues: it zeroes nobody itself. A chunk that dies still reports in, so the admin
     * gets the summary instead of silence; a root that dies tells the admin the run is incomplete.
     */
    public function test_a_dead_chunk_still_reports_and_a_dead_root_tells_the_admin(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $customer = $this->customer($tenant, gift: 10000);
        $sends = $this->watchSends();

        $root = new MassWalletZeroJob($tenant->id, 'all', 'all', false, self::ADMIN, 'b-dead');
        $root->handle(app(WalletService::class));

        $this->assertSame(10000, $this->balance($customer), 'the root queued and zeroed nobody');
        $chunk = Queue::pushed(MassWalletZeroJob::class)->first();
        $this->assertSame([$customer->id], $chunk->userIds);
        $this->assertSame('bulk', $chunk->queue);
        $this->assertSame([], $this->sentTo($sends, self::ADMIN), 'no summary while a chunk is outstanding');

        $chunk->failed(new RuntimeException('killed'));
        $root->failed(new RuntimeException('killed'));

        $sent = $this->sentTo($sends, self::ADMIN);
        $this->assertCount(2, $sent);
        $this->assertStringContainsString('کیف پول‌های صفرشده: 0', $sent[0]);
        $this->assertStringContainsString('ناتمام ماند', $sent[1]);
    }

    // ── what counts as a gift ───────────────────────────────────────────

    /**
     * «gift only» is a whitelist of the shop's own hand-outs. Every other credit — and one nobody can
     * read — leaves the wallet alone: the mistake it must never make is taking paid money as a gift.
     */
    public function test_gift_only_takes_the_shops_hand_outs_and_nothing_else(): void
    {
        $tenant = $this->shop();
        TransferLimits::save($tenant, ['enabled' => true]);
        $wallet = app(WalletService::class);
        $credit = function (string $type, ?string $desc) use ($tenant, $wallet): BotUser {
            $u = $this->customer($tenant);
            $wallet->credit($u, 10000, $type, $desc);

            return $u->fresh();
        };

        $gifts = [
            'mass credit' => $credit('adjustment', 'Mass credit #abc'),
            'join gift' => $credit('adjustment', 'Join gift'),
            'lottery' => $credit('adjustment', 'Lottery win'),
            'raffle' => $credit('adjustment', 'Raffle prize: Yalda'),
            'referral' => $credit('commission', 'Referral join 123'),
            'milestone' => $credit('commission', 'Referral milestone 5'),
            'cashback' => $credit('cashback', 'کش‌بک خرید · rule'),
            'signup gift' => $credit('topup', 'Signup gift'),
        ];
        $giver = $this->customer($tenant, own: 50000);
        $received = $this->customer($tenant);
        $wallet->transfer($giver, $received, 10000);
        $kept = [
            'top-up' => $credit('topup', 'شارژ کیف پول · T1'),
            'gift code' => $credit('topup', 'Gift SUMMER'),
            'refund' => $credit('refund', 'Refund T2'),
            'order returned' => $credit('adjustment', 'عودت سفارش T3'),
            'late payment' => $credit('late_payment', 'پرداخت روی سفارش تسویه‌شده'),
            'admin by hand' => $credit('adjustment', 'Admin adjustment'),
            'reseller removed' => $credit('adjustment', 'اعتبار نمایندگی پس از حذف نماینده'),
            'affiliate payout' => $credit('commission', 'تسویه پورسانت همکاری در فروش'),
            'no description' => $credit('adjustment', null),
            'transfer in' => $received->fresh(),
        ];

        $this->zeroRun($tenant, 'gift');

        foreach ($gifts as $kind => $u) {
            $this->assertSame(0, $this->balance($u), "{$kind} is the shop's own hand-out");
        }
        foreach ($kept as $kind => $u) {
            $this->assertSame(10000, $this->balance($u), "{$kind} may be the customer's money");
        }
    }

    /** A reseller's wallet is their float for their customers' orders: never in a bulk zero. */
    public function test_a_resellers_wallet_is_left_alone(): void
    {
        $tenant = $this->shop();
        $reseller = $this->customer($tenant, gift: 80000);
        Reseller::create(['bot_user_id' => $reseller->id, 'parent_tenant_id' => $tenant->id, 'tier' => 'normal', 'credit' => 0, 'status' => 'active']);

        $this->zeroRun($tenant, 'all');

        $this->assertSame(80000, $this->balance($reseller));
    }

    public function test_the_lapsed_and_no_active_service_segments(): void
    {
        $tenant = $this->shop();
        $lapsed = $this->customer($tenant, gift: 10000);
        // A sale a month ago: «lapsed» leaves out anyone who bought this week.
        $old = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $lapsed->id, 'type' => 'new', 'status' => 'active',
            'amount' => 50000, 'currency' => 'IRT', 'meta' => []]);
        Order::whereKey($old->id)->update(['created_at' => now()->subDays(30)]);
        $never = $this->customer($tenant, gift: 20000);
        $live = $this->customer($tenant, gift: 30000);
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $live->id, 'type' => 'new', 'status' => 'active',
            'amount' => 50000, 'currency' => 'IRT', 'meta' => []]);
        Account::create(['tenant_id' => $tenant->id, 'bot_user_id' => $live->id, 'order_id' => $order->id,
            'external_id' => 'e1', 'sub_token' => 't1', 'status' => 'active', 'used_traffic_bytes' => 0]);

        $this->zeroRun($tenant, 'all', batch: 'b-lapsed', seg: 'lapsed');
        $this->assertSame([0, 20000, 30000], [$this->balance($lapsed), $this->balance($never), $this->balance($live)]);

        $this->zeroRun($tenant, 'all', batch: 'b-noactive', seg: 'noactive');
        $this->assertSame([0, 0, 30000], [$this->balance($lapsed), $this->balance($never), $this->balance($live)]);
    }

    // ── the summary tells the truth ─────────────────────────────────────

    /** More than one chunk: one summary, with every chunk's figures in it. */
    public function test_several_chunks_add_up_to_one_summary(): void
    {
        $tenant = $this->shop();
        for ($i = 0; $i < 205; $i++) {
            $this->customer($tenant, gift: 1000);
        }
        $sends = $this->watchSends();

        $this->zeroRun($tenant, 'all', admin: self::ADMIN);

        $report = $this->sentTo($sends, self::ADMIN);
        $this->assertCount(1, $report);
        $this->assertStringContainsString('کیف پول‌های صفرشده: 205', $report[0]);
        $this->assertStringContainsString('205,000 تومان', $report[0]);
        $this->assertSame(0, (int) BotUser::where('tenant_id', $tenant->id)->sum('wallet_balance'));
    }

    /** A wallet that could not be zeroed is counted and named as such, not left out of the figures. */
    public function test_a_fault_on_one_wallet_is_counted_in_the_summary(): void
    {
        $tenant = $this->shop();
        $fine = $this->customer($tenant, gift: 10000);
        $stuck = $this->customer($tenant, gift: 20000);
        $this->app->instance(WalletService::class, new class($stuck->id) extends WalletService
        {
            public function __construct(private int $stuckId) {}

            public function zero(BotUser $user, string $description, ?int $expected = null, ?array $meta = null): ?WalletTransaction
            {
                if ($user->id === $this->stuckId) {
                    throw new RuntimeException('Deadlock found when trying to get lock');
                }

                return parent::zero($user, $description, $expected, $meta);
            }
        });
        $sends = $this->watchSends();

        $this->zeroRun($tenant, 'all', admin: self::ADMIN);

        $this->assertSame(0, $this->balance($fine));
        $this->assertSame(20000, $this->balance($stuck));
        $report = implode("\n", $this->sentTo($sends, self::ADMIN));
        $this->assertStringContainsString('کیف پول‌های صفرشده: 1', $report);
        $this->assertStringContainsString('خطای فنی): 1 کاربر', $report);
    }

    /** «Told» is what reached them: a bot switched off sends nothing, and the summary says nobody heard. */
    public function test_the_summary_counts_the_notices_that_actually_went(): void
    {
        $tenant = $this->shop();
        $tenant->update(['switches' => ['bot' => false]]);
        $customer = $this->customer($tenant, gift: 10000);
        $sends = $this->watchSends();

        $this->zeroRun($tenant, 'all', notify: true, admin: self::ADMIN);

        $this->assertSame(0, $this->balance($customer));
        $this->assertSame([], $this->sentTo($sends, (int) $customer->telegram_id));
        $this->assertStringContainsString('به 0 نفر از 1 نفر رسید', implode("\n", $this->sentTo($sends, self::ADMIN)));
    }

    // ── one bulk wallet run per shop at a time ──────────────────────────

    /**
     * A zero tapped to undo a mass credit whose chunks are still queued would page those wallets at 0,
     * leave them out, and report «done» — then the credit lands. So it waits for the credit's report.
     */
    public function test_a_zero_waits_for_a_running_mass_credit_and_the_other_way_round(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customer($tenant, gift: 10000);

        $this->tap($tenant, 'mcgo:all:5000:1', messageId: 10);
        $refused = $this->tap($tenant, 'mzerogo:all:all:0', messageId: 11);

        $this->assertStringContainsString('افزایش گروهی کیف پول» هنوز در حال اجراست', $refused);
        Queue::assertNotPushed(MassWalletZeroJob::class);
        $this->assertSame(0, AuditLog::where('action', 'wallet.mass_zero')->count());

        BulkWalletRun::finish($tenant->id, Queue::pushed(MassWalletCreditJob::class)->first()->batchId);
        $this->tap($tenant, 'mzerogo:all:all:0', messageId: 11);
        Queue::assertPushed(MassWalletZeroJob::class, 1);

        $creditRefused = $this->tap($tenant, 'mcgo:all:5000:1', messageId: 12);
        $this->assertStringContainsString('صفر کردن همگانی کیف پول» هنوز در حال اجراست', $creditRefused);
        Queue::assertPushed(MassWalletCreditJob::class, 1);
    }

    public function test_the_shop_is_released_when_the_run_reports_or_its_root_dies(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, gift: 10000);

        BulkWalletRun::start($tenant->id, BulkWalletRun::ZERO, 'b-ok');
        $this->zeroRun($tenant, 'all', batch: 'b-ok');
        $this->assertNull(BulkWalletRun::running($tenant->id), 'released when it reports');

        BulkWalletRun::start($tenant->id, BulkWalletRun::ZERO, 'b-dead');
        (new MassWalletZeroJob($tenant->id, 'all', 'all', false, null, 'b-dead'))->failed(new RuntimeException('x'));
        $this->assertNull(BulkWalletRun::running($tenant->id), 'released when the root dies');

        BulkWalletRun::start($tenant->id, BulkWalletRun::ZERO, 'b-newer');
        BulkWalletRun::finish($tenant->id, 'b-older');
        $this->assertSame('b-newer', BulkWalletRun::running($tenant->id)['batch'], 'a stale run cannot release a newer one');
    }

    /** Suspended mid-run: nothing more is zeroed, and the chunk still reports in so the shop is released. */
    public function test_a_shop_suspended_mid_run_stops_zeroing_and_is_released(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $customer = $this->customer($tenant, gift: 10000);
        BulkWalletRun::start($tenant->id, BulkWalletRun::ZERO, 'b-susp');
        $this->zeroRun($tenant, 'all', batch: 'b-susp');
        $chunk = Queue::pushed(MassWalletZeroJob::class)->first();

        $tenant->update(['status' => 'suspended']);
        $chunk->handle(app(WalletService::class));

        $this->assertSame(10000, $this->balance($customer));
        $this->assertNull(BulkWalletRun::running($tenant->id));
        $this->assertNull(Cache::get('mzero:b-susp:dispatched'), 'the run closed: its counters are gone');
    }

    /** A confirmation tapped after the wallets emptied: nothing audited, nothing queued, the shop not held. */
    public function test_confirming_a_run_with_nobody_left_starts_nothing(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customer($tenant);

        $body = $this->tap($tenant, 'mzerogo:all:all:0');

        $this->assertStringContainsString('کسی موجودی کیف پول ندارد', $body);
        Queue::assertNotPushed(MassWalletZeroJob::class);
        $this->assertSame(0, AuditLog::where('action', 'wallet.mass_zero')->count());
        $this->assertNull(BulkWalletRun::running($tenant->id));
    }

    // ── the plain mass credit / debit ───────────────────────────────────────────────────────

    /** A bulk deduction leaves alone the balance a hybrid payment is counting on, and says how many it skipped. */
    public function test_a_mass_debit_leaves_a_promised_balance(): void
    {
        $tenant = $this->shop();
        $plain = $this->customer($tenant, own: 80000);
        $paying = $this->customer($tenant, own: 40000);
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $paying->id, 'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT', 'meta' => []]);
        $topup = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $paying->id, 'type' => 'topup', 'status' => 'pending',
            'amount' => 60000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true, 'hybrid' => true, 'then_pay_order' => $order->id]]);
        $order->update(['meta' => ['hybrid_topup_order' => $topup->id]]);
        Payment::create(['tenant_id' => $tenant->id, 'order_id' => $topup->id, 'rail' => 'card', 'amount' => 60000, 'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'r.jpg']);

        (new MassWalletCreditJob($tenant->id, 'all', -10000, self::ADMIN, 'd1'))->handle(app(WalletService::class));

        $this->assertSame(70000, $this->balance($plain));
        $this->assertSame(40000, $this->balance($paying));
    }

    /** One wallet that failed: the summary says so, and running it again reaches only that one. */
    public function test_a_failed_wallet_is_reported_and_the_rerun_reaches_only_it(): void
    {
        $tenant = $this->shop();
        $fine = $this->customer($tenant);
        $stuck = $this->customer($tenant);
        $sends = $this->watchSends();
        $faulty = new class($stuck->id) extends WalletService
        {
            public function __construct(private int $stuckId) {}

            public function credit(BotUser $user, int $amount, string $type, ?string $description = null, mixed ...$rest): WalletTransaction
            {
                if ($user->id === $this->stuckId) {
                    throw new RuntimeException('deadlock');
                }

                return parent::credit($user, $amount, $type, $description, ...$rest);
            }
        };
        $this->app->instance(WalletService::class, $faulty);

        (new MassWalletCreditJob($tenant->id, 'all', 5000, self::ADMIN, 'c1'))->handle($faulty);

        $report = implode("\n", $this->sentTo($sends, self::ADMIN));
        $this->assertStringContainsString('ناقص', $report);
        $this->assertNotNull(MassWalletCreditJob::unfinished($tenant->id, 'c1'), 'the batch can be continued');
        $this->assertNull(MassWalletCreditJob::unfinished($tenant->id + 1, 'c1'), 'by this shop only');

        $this->app->forgetInstance(WalletService::class);
        $this->tap($tenant, 'mccont:c1', messageId: 77);

        $this->assertSame(5000, $this->balance($fine), 'never twice');
        $this->assertSame(5000, $this->balance($stuck));

        // The old report still carries its button, and days later so does the chat: neither pays anybody again.
        $this->assertStringContainsString('قبلاً ادامه داده شده', $this->tap($tenant, 'mccont:c1', messageId: 77));
        $this->travel(2)->days();
        $this->tap($tenant, 'mccont:c1', messageId: 77);
        $this->assertSame([5000, 5000], [$this->balance($fine), $this->balance($stuck)]);

        // A second gift of the same amount is a run of its own, for everybody.
        $this->tap($tenant, 'mcgo:all:5000:1', messageId: 90);
        $this->assertSame([10000, 10000], [$this->balance($fine), $this->balance($stuck)]);
    }
}
