<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\MassWalletCreditJob;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «💸 افزایش و کاهش گروهی کیف پول» — the same amount added to, or taken from, every wallet in a group.
 *
 * The increase is the old «شارژ همگانی». The decrease is the new half, and what is pinned is its
 * promise: nobody goes below zero (a smaller wallet loses only what it has, an empty one is skipped),
 * resellers and banned customers are never touched, the confirmation states the exact headcount, how
 * many lose all of it or part of it, and the total; one run per shop at a time; each customer exactly
 * once on a retry; the audit line carries the figures; the customer notice is the admin's choice;
 * and the wizard can be cancelled at every step.
 */
class MassWalletAdjustTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private int $people = 0;

    private function shop(array $attrs = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create(array_merge([
            'slug' => "mw{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:MW{$n}", 'bot_username' => "mwbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ], $attrs));
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function customer(Tenant $tenant, int $balance = 0, bool $blocked = false): BotUser
    {
        $user = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 7000 + (++$this->people), 'first_name' => 'C',
            'blocked_bot_at' => $blocked ? now() : null,
        ]);
        if ($balance > 0) {
            app(WalletService::class)->credit($user, $balance, 'topup', 'Top-up');
        }

        return $user->fresh();
    }

    private function balance(BotUser $u): int
    {
        return (int) $u->fresh()->wallet_balance;
    }

    private function runJob(Tenant $tenant, int $amount, string $seg = 'all', bool $notify = true, string $batch = 'b1', ?int $admin = null): void
    {
        (new MassWalletCreditJob($tenant->id, $seg, $amount, $admin, $batch, null, $notify))->handle(app(WalletService::class));
    }

    private function update(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        TenantContext::for($tenant, fn () => $bot->processUpdate($hydrator->hydrate(
            ['update_id' => random_int(1000, 99999)] + $payload,
            Update::class,
        )));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN, int $messageId = 1): string
    {
        return $this->update($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => $messageId, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->update($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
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

    private function awaiting(): ?string
    {
        return BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null;
    }

    // ── the decrease itself ─────────────────────────────────────────────

    public function test_a_decrease_takes_the_amount_but_never_below_zero(): void
    {
        $tenant = $this->shop();
        $rich = $this->customer($tenant, 10000);
        $small = $this->customer($tenant, 3000);
        $empty = $this->customer($tenant, 0);

        $this->runJob($tenant, -5000);

        $this->assertSame(5000, $this->balance($rich));
        $this->assertSame(0, $this->balance($small), 'a smaller wallet loses only what it has');
        $this->assertSame(0, $this->balance($empty));
        $this->assertSame(0, WalletTransaction::where('bot_user_id', $empty->id)->count(), 'an empty wallet is skipped: no ledger row');
    }

    public function test_every_decrease_is_one_adjustment_row_carrying_the_batch_in_meta(): void
    {
        $tenant = $this->shop();
        $small = $this->customer($tenant, 3000);

        $this->runJob($tenant, -5000, batch: 'b-meta');

        $row = WalletTransaction::where('bot_user_id', $small->id)->latest('id')->firstOrFail();
        $this->assertSame('adjustment', $row->type);
        $this->assertSame(-3000, (int) $row->amount, 'what was really taken, not what was asked');
        $this->assertSame(0, (int) $row->balance_after);
        $this->assertSame(MassWalletCreditJob::DEBIT_DESCRIPTION, $row->description, 'what the customer reads: no batch id');
        $this->assertSame('b-meta', $row->meta['mass_wallet']);
    }

    public function test_resellers_banned_customers_and_other_shops_are_never_touched(): void
    {
        $tenant = $this->shop();
        $other = $this->shop();
        $reseller = $this->customer($tenant, 80000);
        Reseller::create(['bot_user_id' => $reseller->id, 'parent_tenant_id' => $tenant->id, 'tier' => 'normal', 'credit' => 0, 'status' => 'active']);
        $banned = $this->customer($tenant, 80000);
        $banned->forceFill(['is_banned' => true])->save();
        $elsewhere = $this->customer($other, 80000);
        $plain = $this->customer($tenant, 80000);

        $this->runJob($tenant, -5000);

        $this->assertSame(80000, $this->balance($reseller), 'a reseller\'s wallet is their working float');
        $this->assertSame(80000, $this->balance($banned));
        $this->assertSame(80000, $this->balance($elsewhere));
        $this->assertSame(75000, $this->balance($plain));
    }

    public function test_a_resumed_batch_takes_from_each_customer_exactly_once(): void
    {
        $tenant = $this->shop();
        $a = $this->customer($tenant, 10000);
        $b = $this->customer($tenant, 10000);

        $this->runJob($tenant, -4000, batch: 'b-once');
        // The same run again — a retried chunk, or a queue re-reservation.
        $this->runJob($tenant, -4000, batch: 'b-once');

        $this->assertSame(6000, $this->balance($a));
        $this->assertSame(6000, $this->balance($b));

        // A deliberate second run is a new batch, and does take again.
        $this->runJob($tenant, -4000, batch: 'b-twice');
        $this->assertSame(2000, $this->balance($a));
    }

    public function test_a_hybrid_payments_balance_is_left_and_counted_as_skipped(): void
    {
        $tenant = $this->shop();
        $plain = $this->customer($tenant, 8000);
        $paying = $this->customer($tenant, 4000);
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

        $this->runJob($tenant, -3000, admin: self::ADMIN);

        $this->assertSame(5000, $this->balance($plain));
        $this->assertSame(4000, $this->balance($paying), 'promised to the order the customer is paying for');
        $report = implode("\n", $this->sentTo($sends, self::ADMIN));
        $this->assertStringContainsString('جمع کسرشده: 3,000 تومان', $report);
        $this->assertStringContainsString('وسط پرداخت ترکیبی', $report);
    }

    public function test_the_summary_reports_the_headcount_partials_and_total_once(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 10000);
        $this->customer($tenant, 2000);
        $this->customer($tenant, 0);
        $sends = $this->watchSends();

        $this->runJob($tenant, -5000, admin: self::ADMIN);

        $reports = array_values(array_filter(
            $this->sentTo($sends, self::ADMIN),
            fn (string $t) => str_contains($t, 'کاهش گروهی'),
        ));
        $this->assertCount(1, $reports, 'exactly one summary to the owner');
        $this->assertStringContainsString('کیف پول‌های کم‌شده: 2', $reports[0]);
        $this->assertStringContainsString('جمع کسرشده: 7,000 تومان', $reports[0]);
        $this->assertStringContainsString('کمتر از مبلغ کامل کسر شد (موجودی کمتر بود): 1', $reports[0]);
    }

    public function test_customers_are_told_only_when_the_admin_chose_it_and_never_when_they_blocked_the_bot(): void
    {
        $tenant = $this->shop();
        $told = $this->customer($tenant, 10000);
        $gone = $this->customer($tenant, 10000, blocked: true);
        $sends = $this->watchSends();

        $this->runJob($tenant, -4000, notify: true);

        $this->assertSame(6000, $this->balance($gone), 'blocking the bot does not exempt the wallet');
        $notice = implode("\n", $this->sentTo($sends, (int) $told->telegram_id));
        $this->assertStringContainsString('مبلغ کسرشده: 4,000 تومان', $notice);
        $this->assertStringContainsString('موجودی جدید: 6,000 تومان', $notice);
        $this->assertSame([], $this->sentTo($sends, (int) $gone->telegram_id));

        $quiet = $this->shop();
        $c = $this->customer($quiet, 10000);
        $sends = $this->watchSends();
        $this->runJob($quiet, -4000, notify: false, batch: 'b-quiet');
        $this->assertSame(6000, $this->balance($c));
        $this->assertSame([], $this->sentTo($sends, (int) $c->telegram_id));
    }

    public function test_a_suspended_shops_queued_decrease_does_nothing_and_releases_the_shop(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 10000);
        BulkWalletRun::start($tenant->id, BulkWalletRun::DEBIT, 'b-susp');
        $this->runJob($tenant, -4000, batch: 'b-susp');
        $chunk = Queue::pushed(MassWalletCreditJob::class)->first();

        $tenant->update(['status' => 'suspended']);
        $chunk->handle(app(WalletService::class));

        $this->assertSame(10000, $this->balance($customer));
        $this->assertNull(BulkWalletRun::running($tenant->id));
    }

    public function test_an_increase_still_credits_everyone_with_a_marker_and_a_notice_on_request(): void
    {
        $tenant = $this->shop();
        $a = $this->customer($tenant, 1000);
        $b = $this->customer($tenant, 0);
        $banned = $this->customer($tenant, 0);
        $banned->forceFill(['is_banned' => true])->save();
        $sends = $this->watchSends();

        $this->runJob($tenant, 5000, admin: self::ADMIN);
        $this->runJob($tenant, 5000, admin: self::ADMIN);   // the same batch again: nobody twice

        $this->assertSame(6000, $this->balance($a));
        $this->assertSame(5000, $this->balance($b));
        $this->assertSame(0, $this->balance($banned));
        $this->assertSame('Mass credit #b1', WalletTransaction::where('bot_user_id', $b->id)->value('description'));
        $this->assertStringContainsString('مبلغ افزوده‌شده: 5,000 تومان', implode("\n", $this->sentTo($sends, (int) $b->telegram_id)));
        $this->assertStringContainsString('افزایش گروهی کیف پول انجام شد', implode("\n", $this->sentTo($sends, self::ADMIN)));
    }

    // ── the wizard ──────────────────────────────────────────────────────

    public function test_the_entry_offers_increase_decrease_and_the_zero(): void
    {
        $body = $this->tap($this->shop(), 'admin:masscredit');

        $this->assertStringContainsString('mcdir:inc', $body);
        $this->assertStringContainsString('mcdir:dec', $body);
        $this->assertStringContainsString('mzeroask', $body);
    }

    public function test_a_decrease_never_offers_the_resellers_group_but_an_increase_does(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('mcredit:reseller', $this->tap($tenant, 'mcdir:inc'));
        $this->assertStringNotContainsString('mcredit:reseller', $this->tap($tenant, 'mcdir:dec'));
    }

    public function test_the_amount_step_is_armed_and_cancelable(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'mcdir:dec');

        $body = $this->tap($tenant, 'mcredit:active');

        $this->assertSame('masscredit:active', $this->awaiting());
        $this->assertStringContainsString('کاهش گروهی کیف پول', $body);
        $this->assertStringContainsString('"callback_data":"cancel"', $body, 'every prompt has its cancel');
    }

    public function test_the_decrease_confirmation_states_the_exact_headcount_partials_and_total(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 10000);
        $this->customer($tenant, 20000);
        $this->customer($tenant, 3000);
        $this->customer($tenant, 0);
        $reseller = $this->customer($tenant, 90000);
        Reseller::create(['bot_user_id' => $reseller->id, 'parent_tenant_id' => $tenant->id, 'tier' => 'normal', 'credit' => 0, 'status' => 'active']);
        $banned = $this->customer($tenant, 90000);
        $banned->forceFill(['is_banned' => true])->save();
        $this->tap($tenant, 'mcdir:dec');
        $this->tap($tenant, 'mcredit:all');

        $body = $this->type($tenant, '۵۰۰۰');

        // Four customers and the admin's own row; the reseller and the banned customer are not members of a decrease.
        $this->assertStringContainsString('اعضای گروه: 5 نفر', $body);
        $this->assertStringContainsString('کاهش کامل: 2 نفر', $body);
        $this->assertStringContainsString('کاهش ناقص (موجودی کمتر از مبلغ): 1 نفر', $body);
        $this->assertStringContainsString('ردشده (کیف پول خالی): 2 نفر', $body);
        $this->assertStringContainsString('جمع کل کسرشده: 13,000 تومان', $body);
        $this->assertStringContainsString('mcgo:all:-5000:1', $body);
        $this->assertStringContainsString('mcgo:all:-5000:0', $body, 'the notice is a choice');
        $this->assertStringContainsString('admin:masscredit', $body, 'and it can be abandoned');
    }

    public function test_the_increase_confirmation_states_the_headcount_and_total(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant);
        $this->customer($tenant);
        $this->tap($tenant, 'mcdir:inc');
        $this->tap($tenant, 'mcredit:all');

        $body = $this->type($tenant, '5000');

        $this->assertStringContainsString('(3 نفر)', $body, 'two customers and the admin row');
        $this->assertStringContainsString('جمع کل: 15,000 تومان', $body);
        $this->assertStringContainsString('mcgo:all:5000:1', $body);
    }

    public function test_a_minus_sign_or_a_non_amount_is_asked_again_and_the_step_stays_armed(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 10000);
        $this->tap($tenant, 'mcdir:dec');
        $this->tap($tenant, 'mcredit:all');

        $this->assertStringContainsString('علامت منفی', $this->type($tenant, '-5000'));
        $this->assertSame('masscredit:all', $this->awaiting());

        $this->assertStringContainsString('مبلغ نامعتبر', $this->type($tenant, 'پنج هزار'));
        $this->assertSame('masscredit:all', $this->awaiting());

        $this->assertStringContainsString('مبلغ نامعتبر', $this->type($tenant, '0'));
        $this->assertStringContainsString('مبلغ نامعتبر', $this->type($tenant, str_repeat('9', 20)), 'a pasted card number is not an amount');
    }

    public function test_a_decrease_with_nobody_holding_a_balance_offers_no_confirmation(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 0);
        $this->tap($tenant, 'mcdir:dec');
        $this->tap($tenant, 'mcredit:all');

        $body = $this->type($tenant, '5000');

        $this->assertStringContainsString('کسی موجودی کیف پول ندارد', $body);
        $this->assertStringNotContainsString('mcgo:', $body);
    }

    public function test_the_entry_screen_drops_a_half_finished_wizard(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'mcdir:dec');
        $this->tap($tenant, 'mcredit:all');
        $this->assertSame('masscredit:all', $this->awaiting());

        $this->tap($tenant, 'admin:masscredit');

        $this->assertNull($this->awaiting());
        $this->assertArrayNotHasKey('masswallet_wizard', BotUser::where('telegram_id', self::ADMIN)->first()->meta ?? []);
    }

    public function test_confirming_a_decrease_audits_the_figures_queues_one_run_and_a_double_tap_starts_nothing(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customer($tenant, 10000);
        $this->customer($tenant, 2000);
        $this->customer($tenant, 0);

        $first = $this->tap($tenant, 'mcgo:all:-5000:1', messageId: 9);
        $second = $this->tap($tenant, 'mcgo:all:-5000:1', messageId: 9);

        Queue::assertPushed(MassWalletCreditJob::class, 1);
        $job = Queue::pushed(MassWalletCreditJob::class)->first();
        $this->assertSame(-5000, $job->amount);
        $this->assertTrue($job->notify);
        $this->assertStringContainsString('کاهش گروهی کیف پول آغاز شد', $first);
        $this->assertStringContainsString('قبلاً با همین تأیید آغاز شده', $second);

        $audit = AuditLog::where('action', 'wallet.mass_debit')->get();
        $this->assertCount(1, $audit);
        $this->assertSame(5000, $audit[0]->changes['amount']);
        $this->assertSame(2, $audit[0]->changes['users']);
        $this->assertSame(1, $audit[0]->changes['partial']);
        $this->assertSame(2, $audit[0]->changes['skipped'], 'the empty customer and the admin row');
        $this->assertSame(7000, $audit[0]->changes['total']);
        $this->assertTrue($audit[0]->changes['notify']);
    }

    public function test_the_no_message_choice_reaches_the_job(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customer($tenant, 10000);

        $this->tap($tenant, 'mcgo:all:-5000:0');

        $this->assertFalse(Queue::pushed(MassWalletCreditJob::class)->first()->notify);
        $this->assertFalse(AuditLog::where('action', 'wallet.mass_debit')->first()->changes['notify']);
    }

    public function test_only_one_bulk_wallet_run_per_shop_at_a_time(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customer($tenant, 10000);

        $this->tap($tenant, 'mcgo:all:-5000:1', messageId: 10);
        $refused = $this->tap($tenant, 'mcgo:all:3000:1', messageId: 11);

        $this->assertStringContainsString('کاهش گروهی کیف پول» هنوز در حال اجراست', $refused);
        Queue::assertPushed(MassWalletCreditJob::class, 1);
        $this->assertSame(0, AuditLog::where('action', 'wallet.mass_credit')->count());

        BulkWalletRun::finish($tenant->id, Queue::pushed(MassWalletCreditJob::class)->first()->batchId);
        $this->tap($tenant, 'mcgo:all:3000:1', messageId: 11);
        Queue::assertPushed(MassWalletCreditJob::class, 2);
    }

    public function test_confirming_a_decrease_with_nobody_left_starts_nothing(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customer($tenant, 0);

        $body = $this->tap($tenant, 'mcgo:all:-5000:1');

        $this->assertStringContainsString('کسی موجودی کیف پول ندارد', $body);
        Queue::assertNotPushed(MassWalletCreditJob::class);
        $this->assertSame(0, AuditLog::where('action', 'wallet.mass_debit')->count());
        $this->assertNull(BulkWalletRun::running($tenant->id));
    }

    public function test_a_stale_decrease_for_the_resellers_group_is_ignored(): void
    {
        Queue::fake();
        $tenant = $this->shop();

        $this->tap($tenant, 'mcgo:reseller:-5000:1');

        Queue::assertNotPushed(MassWalletCreditJob::class);
    }

    public function test_an_admin_without_the_finance_scope_a_reseller_bot_and_a_stranger_cannot_run_it(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $tenant->update(['branding' => array_merge($tenant->branding, ['admin_scopes' => [(string) self::ADMIN => ['users']]])]);
        $customer = $this->customer($tenant, 10000);

        $this->tap($tenant, 'mcgo:all:-5000:1');
        $this->tap($tenant, 'mcdir:dec');
        $this->tap($tenant, 'mcgo:all:-5000:1', (int) $customer->telegram_id);

        $parent = $this->shop();
        $sub = $this->shop(['type' => 'reseller', 'parent_tenant_id' => $parent->id]);
        $own = $this->customer($sub, 10000);
        $this->tap($sub, 'mcgo:all:-5000:1');

        Queue::assertNotPushed(MassWalletCreditJob::class);
        $this->assertSame(10000, $this->balance($customer));
        $this->assertSame(10000, $this->balance($own));
    }

    public function test_the_figures_helper_matches_what_the_run_does(): void
    {
        $tenant = $this->shop();
        $a = $this->customer($tenant, 10000);
        $b = $this->customer($tenant, 1500);
        $this->customer($tenant, 0);
        Cache::flush();

        $f = MassWalletCreditJob::decreaseFigures($tenant, 'all', 4000);
        $before = $this->balance($a) + $this->balance($b);
        $this->runJob($tenant, -4000);

        $this->assertSame(['members' => 4, 'full' => 1, 'partial' => 1, 'skipped' => 2, 'total' => 5500], $f);
        $this->assertSame($f['total'], $before - ($this->balance($a) + $this->balance($b)));
    }
}
