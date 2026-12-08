<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\PaymentReviewService;
use App\Support\AutoReceiptApproval;
use App\Support\ReceiptNotice;
use App\Support\Switches;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * «⏱ تأیید خودکار رسید با تأخیر»: a card receipt nobody decided on within the shop's delay is approved by the sweep —
 * once, never over an admin's decision, never for a receipt that changed, and only under the guards.
 */
class AutoReceiptApprovalTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 900;

    private const BUYER = 555;

    private Nutgram $outbox;

    private Tenant $tenant;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->outbox = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->outbox);
        TelegramSender::flushBots();

        $this->tenant = Tenant::create([
            'slug' => 'ar'.random_int(1, 99999), 'name' => 'S', 'type' => 'seller', 'currency' => 'IRT', 'status' => 'active',
            'bot_token' => '1:AR', 'bot_username' => 'arbot', 'branding' => ['admin_ids' => [self::OWNER]],
            'switches' => [AutoReceiptApproval::SWITCH => true],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Buyer', 'wallet_balance' => 0]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function buyer(?Tenant $tenant = null): BotUser
    {
        $tenant ??= $this->tenant;

        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::BUYER)->firstOrFail();
    }

    /** A pending 250,000-Toman wallet top-up on card whose receipt was filed $minutesAgo minutes ago and delivered to reviewers. */
    private function receipt(int $minutesAgo = 20, array $over = [], ?Tenant $tenant = null): Payment
    {
        $tenant ??= $this->tenant;
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $this->buyer($tenant)->id, 'type' => 'topup', 'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true]]);
        $n = ++$this->seq;

        return $order->payments()->create($over + [
            'tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending',
            'receipt_path' => 'FILE'.$n, 'receipt_hash' => hash('sha256', "r{$n}"), 'receipt_delivered_at' => now(),
            'payload' => ['receipt_file_id' => 'FILE'.$n, 'receipt_at' => now()->subMinutes($minutesAgo)->toIso8601String()],
        ]);
    }

    private function sweep(): void
    {
        $this->artisan('bot:auto-approve-receipts')->assertSuccessful();
    }

    private function wallet(): int
    {
        return (int) $this->buyer()->fresh()->wallet_balance;
    }

    private function sentText(): string
    {
        $out = '';
        foreach ($this->outbox->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    // ── the clock ───────────────────────────────────────────────────────

    public function test_it_ships_off_and_an_overdue_receipt_is_left_alone_while_it_is_off(): void
    {
        $this->assertFalse(Switches::defaultFor(AutoReceiptApproval::SWITCH));
        $this->tenant->update(['switches' => []]);
        $p = $this->receipt(600);

        $this->sweep();

        $this->assertSame('pending', $p->fresh()->status);
        $this->assertSame(0, $this->wallet());
    }

    public function test_a_receipt_inside_its_delay_waits_and_one_past_it_is_approved_once_and_recorded_as_auto(): void
    {
        $early = $this->receipt(5);   // default delay is 15
        $due = $this->receipt(16);

        $this->sweep();

        $this->assertSame('pending', $early->fresh()->status);
        $this->assertSame('confirmed', $due->fresh()->status);
        $this->assertSame(AutoReceiptApproval::SOURCE, $due->fresh()->payload['approved_via']);
        $this->assertNotSame('auto', $due->fresh()->payload['approved_via'], 'told apart from the bank-SMS matcher');
        $this->assertSame(15, $due->fresh()->payload['auto_receipt']['delay_minutes']);
        $this->assertNull($due->fresh()->payload['approved_by']);
        $this->assertSame(250000, $this->wallet());

        $this->sweep();
        $this->sweep();
        $this->assertSame(250000, $this->wallet(), 'a sweep that runs again credits nothing more');
    }

    public function test_a_delay_of_an_hour_or_more_still_fires_however_long_after_the_deadline_the_sweep_looks(): void
    {
        AutoReceiptApproval::set($this->tenant, 'delay', 90);
        $this->tenant->refresh();
        $notYet = $this->receipt(80);
        $late = $this->receipt(7 * 60);

        $this->sweep();

        $this->assertSame('pending', $notYet->fresh()->status);
        $this->assertSame('confirmed', $late->fresh()->status, 'no upper window: Mirza once never fired past 60 minutes');
    }

    public function test_the_shop_is_told_when_it_fires_and_the_review_cards_are_settled(): void
    {
        $this->receipt(30);

        $this->sweep();

        $text = $this->sentText();
        $this->assertStringContainsString('رسید به‌صورت خودکار تأیید شد', $text);
        $this->assertStringContainsString('250,000', $text);
        $this->assertSame(1, substr_count($text, 'رسید به‌صورت خودکار تأیید شد'));
    }

    // ── admin first ─────────────────────────────────────────────────────

    public function test_an_admin_approve_before_the_deadline_credits_once_and_the_sweep_adds_nothing(): void
    {
        $p = $this->receipt(20);
        app(PaymentReviewService::class)->approve($p->fresh(), self::OWNER);
        $this->assertSame(250000, $this->wallet());

        $this->sweep();

        $this->assertSame(250000, $this->wallet());
        $this->assertSame(self::OWNER, (int) $p->fresh()->payload['approved_by']);
        $this->assertSame('manual', $p->fresh()->payload['approved_via']);
    }

    public function test_an_admin_reject_wins_and_the_sweep_never_resurrects_the_payment(): void
    {
        $p = $this->receipt(20);
        app(PaymentReviewService::class)->reject($p->fresh(), 'not_found', self::OWNER);

        $this->sweep();

        $this->assertSame('failed', $p->fresh()->status);
        $this->assertSame(0, $this->wallet());
    }

    public function test_the_decision_is_asked_again_on_the_locked_row_so_a_late_rejection_or_replaced_receipt_cannot_be_approved(): void
    {
        $review = app(PaymentReviewService::class);
        $guard = fn (Payment $locked) => AutoReceiptApproval::blocker($locked, $this->tenant) !== null;

        // The sweep read this copy as due …
        $stale = $this->receipt(20);
        $this->assertNull(AutoReceiptApproval::blocker($stale, $this->tenant));
        // … and an admin rejected it before the sweep took the lock.
        Payment::whereKey($stale->id)->update(['status' => 'failed']);
        $r = $review->approve($stale, null, AutoReceiptApproval::SOURCE, [], $guard);
        $this->assertFalse($r['processed']);

        // … or the customer replaced the photo (filing again restarts the clock).
        $replaced = $this->receipt(20);
        $copy = Payment::find($replaced->id);
        $this->assertNull(AutoReceiptApproval::blocker($copy, $this->tenant));
        $fresh = Payment::find($replaced->id);
        $fresh->update(['receipt_path' => 'NEW', 'receipt_hash' => hash('sha256', 'new'), 'payload' => array_merge($fresh->payload, ['receipt_at' => now()->toIso8601String()])]);
        $r = $review->approve($copy, null, AutoReceiptApproval::SOURCE, [], $guard);
        $this->assertFalse($r['processed']);
        $this->assertTrue($r['guarded'] ?? false);
        $this->assertSame('pending', $replaced->fresh()->status);
        $this->assertSame(0, $this->wallet());
    }

    public function test_a_replaced_receipt_restarts_the_clock(): void
    {
        $p = $this->receipt(20);
        $p->update(['receipt_path' => 'NEW', 'receipt_hash' => hash('sha256', 'new'), 'payload' => array_merge($p->payload, ['receipt_at' => now()->toIso8601String()])]);

        $this->sweep();
        $this->assertSame('pending', $p->fresh()->status);

        $this->travel(16)->minutes();
        $this->sweep();
        $this->assertSame('confirmed', $p->fresh()->status);
        $this->assertSame(250000, $this->wallet());
    }

    // ── the guards ──────────────────────────────────────────────────────

    public function test_receipts_that_fail_a_guard_are_never_auto_approved(): void
    {
        $notDelivered = $this->receipt(30, ['receipt_delivered_at' => null]);
        $untimed = $this->receipt(30, ['payload' => ['receipt_file_id' => 'x']]);
        $noPhoto = $this->receipt(30, ['receipt_path' => null]);
        $held = $this->receipt(30);
        $held->update(['payload' => array_merge($held->payload, ['held_for_support' => ['reason' => 'x']])]);

        // The same image already behind a confirmed payment, and behind another open order.
        $original = $this->receipt(100);
        Payment::whereKey($original->id)->update(['status' => 'confirmed']);
        $dupOfConfirmed = $this->receipt(30, ['receipt_hash' => $original->receipt_hash]);
        $first = $this->receipt(40, ['receipt_hash' => hash('sha256', 'shared')]);
        $second = $this->receipt(30, ['receipt_hash' => hash('sha256', 'shared')]);

        // Another rail, even a reviewed one.
        $crypto = $this->receipt(30, ['rail' => 'offlinecrypto', 'txid' => str_repeat('a', 64)]);

        $this->sweep();

        foreach ([$notDelivered, $untimed, $noPhoto, $held, $dupOfConfirmed, $first, $second, $crypto] as $i => $p) {
            $this->assertSame('pending', $p->fresh()->status, "guard case {$i}");
        }
        $this->assertSame(0, $this->wallet());
    }

    public function test_the_amount_ceiling_and_the_prior_payments_rule(): void
    {
        AutoReceiptApproval::set($this->tenant, 'max_amount', 200000);
        $this->tenant->refresh();
        $big = $this->receipt(30);   // 250,000 > ceiling
        $this->sweep();
        $this->assertSame('pending', $big->fresh()->status);

        AutoReceiptApproval::set($this->tenant, 'max_amount', 250000);
        AutoReceiptApproval::set($this->tenant, 'min_prior', 1);
        $this->tenant->refresh();
        $this->sweep();
        $this->assertSame('pending', $big->fresh()->status, 'a first-time customer always waits for a person');

        // One approved payment later the same customer qualifies.
        $earlier = $this->receipt(500);
        app(PaymentReviewService::class)->approve($earlier->fresh(), self::OWNER);
        $this->sweep();
        $this->assertSame('confirmed', $big->fresh()->status);
        $this->assertSame(500000, $this->wallet());
    }

    public function test_a_blocked_customer_or_one_with_a_fraud_strike_is_never_auto_approved(): void
    {
        $p = $this->receipt(30);
        $this->buyer()->update(['meta' => ['receipt_fraud_strikes' => 1]]);
        $this->sweep();
        $this->assertSame('pending', $p->fresh()->status);

        $this->buyer()->forceFill(['meta' => [], 'is_banned' => true])->save();
        $this->sweep();
        $this->assertSame('pending', $p->fresh()->status);
    }

    public function test_a_suspended_shop_and_another_shops_settings_are_respected(): void
    {
        $other = Tenant::create(['slug' => 'ar2'.random_int(1, 99999), 'name' => 'O', 'type' => 'seller', 'currency' => 'IRT', 'status' => 'active', 'bot_token' => '2:AR', 'bot_username' => 'ar2bot', 'branding' => ['admin_ids' => [self::OWNER]]]);
        BotUser::create(['tenant_id' => $other->id, 'telegram_id' => self::BUYER, 'first_name' => 'B', 'wallet_balance' => 0]);
        $offShop = $this->receipt(30, tenant: $other);      // that shop never switched it on
        $this->tenant->update(['status' => 'suspended']);
        $suspended = $this->receipt(30);

        $this->sweep();

        $this->assertSame('pending', $offShop->fresh()->status);
        $this->assertSame('pending', $suspended->fresh()->status, 'row status stays active when the shop is suspended — the sweep scopes the tenant');
    }

    // ── the card and the screen ─────────────────────────────────────────

    public function test_the_review_card_shows_the_countdown_while_it_is_on_the_clock_and_not_once_decided_or_blocked(): void
    {
        $p = $this->receipt(5)->fresh(['order.botUser', 'tenant']);
        $caption = ReceiptNotice::caption($p);
        $this->assertStringContainsString('⏱ تأیید خودکار در', $caption);
        $this->assertStringContainsString('۱۰', $caption, 'ten minutes of the fifteen are left');

        $this->assertStringNotContainsString('⏱', ReceiptNotice::caption($p, decision: '✅ تأیید شد'));

        $p->update(['payload' => array_merge($p->payload ?? [], ['held_for_support' => ['reason' => 'x']])]);
        $this->assertStringContainsString('انجام نمی‌شود', ReceiptNotice::caption($p->fresh(['order.botUser', 'tenant'])));

        $this->tenant->update(['switches' => []]);
        $this->assertStringNotContainsString('⏱', ReceiptNotice::caption($p->fresh(['order.botUser', 'tenant'])));
    }

    public function test_the_admin_sets_each_limit_one_prompt_at_a_time_cancels_and_clears_them(): void
    {
        $this->tap($this->tenant, 'admin:autoreceipt', self::OWNER);
        foreach (['delay', 'max_amount', 'min_prior'] as $f) {
            $this->assertButton("arset:{$f}");
        }
        $this->assertButtonLike('/^admin:toggle:'.AutoReceiptApproval::SWITCH.'$/');

        $this->tap($this->tenant, 'arset:delay', self::OWNER);
        $this->say($this->tenant, 'abc', self::OWNER);
        $this->say($this->tenant, '0', self::OWNER);
        $this->say($this->tenant, '5000', self::OWNER);
        $this->assertSame(15, AutoReceiptApproval::settings($this->tenant->fresh())['delay'], 'nothing stored for a bad answer');
        $this->say($this->tenant, '45', self::OWNER);
        $this->assertSame(45, AutoReceiptApproval::settings($this->tenant->fresh())['delay']);

        $this->tap($this->tenant, 'arset:max_amount', self::OWNER);
        $this->cancelWizard($this->tenant, self::OWNER);
        $this->assertStringContainsString('تأیید خودکار رسید با تأخیر', $this->screenText());
        $this->assertSame(0, AutoReceiptApproval::settings($this->tenant->fresh())['max_amount']);

        $this->tap($this->tenant, 'arset:max_amount', self::OWNER);
        $this->say($this->tenant, '300000', self::OWNER);
        $this->tap($this->tenant, 'arset:min_prior', self::OWNER);
        $this->say($this->tenant, '2', self::OWNER);
        $this->assertSame(['delay' => 45, 'max_amount' => 300000, 'min_prior' => 2], AutoReceiptApproval::settings($this->tenant->fresh()));

        $this->tap($this->tenant, 'admin:autoreceipt', self::OWNER);
        $this->assertButton('arclear:max_amount');
        $this->tap($this->tenant, 'arclear:max_amount', self::OWNER);
        $this->tap($this->tenant, 'arclear:min_prior', self::OWNER);
        $this->assertSame(0, AutoReceiptApproval::settings($this->tenant->fresh())['max_amount']);
        $this->assertSame(0, AutoReceiptApproval::settings($this->tenant->fresh())['min_prior']);
    }

    public function test_the_switch_toggles_from_its_screen_and_only_a_finance_admin_can_reach_any_of_it(): void
    {
        $this->tenant->update(['switches' => []]);
        $this->tap($this->tenant, 'admin:toggle:'.AutoReceiptApproval::SWITCH, self::OWNER);
        $this->assertTrue(AutoReceiptApproval::enabled($this->tenant->fresh()));
        $this->tap($this->tenant, 'admin:toggle:'.AutoReceiptApproval::SWITCH, self::OWNER);
        $this->assertFalse(AutoReceiptApproval::enabled($this->tenant->fresh()));

        $this->tap($this->tenant, 'arset:delay', self::BUYER);
        $this->tap($this->tenant, 'arclear:max_amount', self::BUYER);
        $this->tap($this->tenant, 'admin:toggle:'.AutoReceiptApproval::SWITCH, self::BUYER);
        $this->say($this->tenant, '99', self::BUYER);
        $this->assertSame(15, AutoReceiptApproval::settings($this->tenant->fresh())['delay']);
        $this->assertFalse(AutoReceiptApproval::enabled($this->tenant->fresh()));
    }
}
