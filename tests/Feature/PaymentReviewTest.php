<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\ProvisionAccountJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\PaymentReviewService;
use App\Support\ReceiptNotice;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

class PaymentReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_preset_reasons_cover_fraud_and_correctable_receipt_failures(): void
    {
        $this->assertSame(
            ['fake', 'duplicate', 'not_found', 'amount', 'destination', 'unreadable', 'failed', 'mismatch', 'old'],
            array_keys(PaymentReviewService::REASONS),
        );
        $this->assertTrue(PaymentReviewService::reason('fake')['fraud']);
        $this->assertTrue(PaymentReviewService::reason('duplicate')['fraud']);
        $this->assertFalse(PaymentReviewService::reason('unreadable')['fraud']);
        $this->assertNotSame('', PaymentReviewService::reason('amount')['customer']);
    }

    public function test_rejection_records_reason_cancels_pending_order_and_keeps_user_active(): void
    {
        [$tenant, $user, $order, $payment] = $this->world();

        $result = app(PaymentReviewService::class)->reject($payment, 'amount', 9001, false);

        $this->assertTrue($result['processed']);
        $this->assertFalse($result['blocked']);
        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame('amount', $payment->fresh()->payload['rejection_reason_code']);
        $this->assertSame('canceled', $order->fresh()->status);
        $this->assertSame('amount', $order->fresh()->meta['payment_rejection']['reason_code']);
        $this->assertFalse($user->fresh()->is_banned);
        $this->assertSame(1, $user->fresh()->meta['receipt_rejections']);
        $this->assertSame(0, (int) ($user->fresh()->meta['receipt_fraud_strikes'] ?? 0));
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenant->id, 'action' => 'payment.rejected', 'subject_id' => $payment->id,
        ]);
    }

    public function test_fake_receipt_can_block_user_in_same_idempotent_action(): void
    {
        [$tenant, $user, $order, $payment] = $this->world();
        $service = app(PaymentReviewService::class);

        $first = $service->reject($payment, 'fake', 9001, true);
        $second = $service->reject($payment->fresh(), 'fake', 9001, true);

        $this->assertTrue($first['processed']);
        $this->assertTrue($first['blocked']);
        $this->assertFalse($second['processed']);
        $this->assertTrue($user->fresh()->is_banned);
        $this->assertSame(1, $user->fresh()->meta['receipt_rejections']);
        $this->assertSame(1, $user->fresh()->meta['receipt_fraud_strikes']);
        $this->assertSame($payment->id, $user->fresh()->meta['fraud_payment_id']);
        $this->assertSame(1, AuditLog::where('tenant_id', $tenant->id)->where('action', 'user.blocked_for_receipt_fraud')->count());
        $this->assertSame('canceled', $order->fresh()->status);
    }

    public function test_tenant_admin_account_is_never_blocked_by_receipt_action(): void
    {
        [$tenant, $user, $order, $payment] = $this->world(userTelegramId: 9001);
        $tenant->update(['branding' => ['admin_ids' => [9001]]]);

        $result = app(PaymentReviewService::class)->reject($payment, 'fake', 9002, true);

        $this->assertTrue($result['processed']);
        $this->assertFalse($result['blocked']);
        $this->assertFalse($user->fresh()->is_banned);
        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame('canceled', $order->fresh()->status);
    }

    public function test_rejecting_an_extra_attempt_does_not_cancel_an_active_order(): void
    {
        [, , $order, $payment] = $this->world();
        $order->update(['status' => 'active']);

        app(PaymentReviewService::class)->reject($payment, 'old', 9001);

        $this->assertSame('active', $order->fresh()->status);
        $this->assertSame('failed', $payment->fresh()->status);
    }

    public function test_unknown_rejection_reason_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PaymentReviewService::reason('unknown');
    }

    public function test_rejecting_a_receipt_hands_back_the_reserved_discount_slot(): void
    {
        [$tenant, $user, $order, $payment] = $this->world();

        // Discounts are reserved at apply-time: a row + used_count on a one-use code.
        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'ONCE', 'type' => 'percent', 'value' => 20,
            'is_active' => true, 'used_count' => 1, 'max_uses' => 1, 'per_user_limit' => 1,
        ]);
        DB::table('discount_code_redemptions')->insert([
            'discount_code_id' => $code->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $order->update(['discount_code' => 'ONCE', 'meta' => ['discount_id' => $code->id]]);

        app(PaymentReviewService::class)->reject($payment, 'unreadable', 9001);

        // The order can never be paid now, so the slot must return to the pool — otherwise one
        // rejected receipt burns the code for this buyer and against its global cap forever.
        $this->assertSame('canceled', $order->fresh()->status);
        $this->assertSame(0, (int) $code->fresh()->used_count);
        $this->assertSame(0, DB::table('discount_code_redemptions')->where('order_id', $order->id)->count());
    }

    public function test_rejecting_a_receipt_keeps_a_paid_orders_discount_consumed(): void
    {
        [$tenant, $user, $order, $payment] = $this->world();
        $order->update(['status' => 'active']);

        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'KEEP', 'type' => 'percent', 'value' => 20,
            'is_active' => true, 'used_count' => 1, 'max_uses' => 1,
        ]);
        DB::table('discount_code_redemptions')->insert([
            'discount_code_id' => $code->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Rejecting a second (duplicate) payment must not un-redeem an order that already shipped.
        app(PaymentReviewService::class)->reject($payment, 'duplicate', 9001);

        $this->assertSame(1, (int) $code->fresh()->used_count);
        $this->assertSame(1, DB::table('discount_code_redemptions')->where('order_id', $order->id)->count());
    }

    /** @return array{Tenant, BotUser, Order, Payment} */
    private function world(int $userTelegramId = 1001): array
    {
        $tenant = Tenant::create([
            'slug' => 'review-'.uniqid(), 'name' => 'Review', 'type' => 'seller',
            'currency' => 'IRT', 'status' => 'active', 'branding' => ['admin_ids' => [9001]],
        ]);
        $user = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => $userTelegramId, 'wallet_balance' => 0,
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);

        return [$tenant, $user, $order, $payment];
    }

    // ── «❌ رد با علت», which threw before it could answer ────────────────

    /**
     * The reason list has to actually open.
     *
     * `reasonMenu()` passed `$context->bot` to a method typed for a BotContext, so every tap on «رد
     * با علت» was a TypeError raised before the callback could be answered — the button spun until
     * Telegram gave up and no reason list ever appeared: «فیش میخوام رد بزنم ولی با علت بزنم ولی کار
     * نمیکنه». Production logged several of them.
     *
     * Driven through the real handler rather than by calling the screen, because the defect was in
     * the wiring between them: a direct call with the right argument would have passed all along.
     */
    public function test_the_reject_with_reason_button_opens_the_reason_list(): void
    {
        [$tenant, , , $payment] = $this->world();

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => 771,
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => "reject:{$payment->id}",
                'from' => ['id' => 9001, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 5, 'date' => 1000,
                    'chat' => ['id' => 9001, 'type' => 'private'],
                    'from' => ['id' => 9001, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= TelegramRequests::raw($call['request'])."\n";
            }
        }

        $this->assertStringContainsString('علت رد را انتخاب کنید', $out, 'the reason list never drew');
        // Every preset reason must be offered, and the fraud ones with their block shortcut.
        foreach (array_keys(PaymentReviewService::REASONS) as $code) {
            $this->assertStringContainsString("prej:{$payment->id}:{$code}", $out, "reason {$code} was missing");
        }
        $this->assertStringContainsString("review:{$payment->id}", $out, 'the way back must be offered');
    }

    // ── approval, now shared by the admin tap and the deposit matcher ───

    /**
     * The approval core was lifted out of BotHandlers::decide() so automatic approval takes exactly
     * the same path a human tap does. Until now nothing tested it at all — the logic was only
     * reachable by driving a fake bot through a callback.
     */
    public function test_approving_confirms_the_payment_and_fulfils_the_order(): void
    {
        // Faked so provisioning does not run inline — the contract under test is that approval
        // confirms the payment and hands the order to the provisioner, not what the panel does next.
        Queue::fake();
        [, , $order, $payment] = $this->world();

        $result = app(PaymentReviewService::class)->approve($payment, 9001);

        $this->assertTrue($result['processed']);
        $this->assertFalse($result['topup']);
        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertNotNull($payment->fresh()->confirmed_at);
        $this->assertSame('paid', $order->fresh()->status, 'markPaid ran');
        Queue::assertPushed(ProvisionAccountJob::class, fn ($job) => $job->orderId === $order->id);
    }

    /** Who or what approved a payment is the first question asked when one turns out to be wrong. */
    public function test_the_approval_records_its_source(): void
    {
        Queue::fake();
        [, , , $payment] = $this->world();

        app(PaymentReviewService::class)->approve($payment, null, 'auto');

        $payload = $payment->fresh()->payload;
        $this->assertSame('auto', $payload['approved_via']);
        $this->assertNotNull($payload['approved_at']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.approved', 'subject_id' => $payment->id]);
    }

    /**
     * A late card approval after cancel/refund must not confirm the payment. The money is at
     * the gateway; confirming with no fulfilment (and no auto-refund) is a silent loss.
     */
    public function test_approving_does_not_confirm_when_the_order_is_no_longer_pending(): void
    {
        Queue::fake();
        [, , $order, $payment] = $this->world();
        $order->update(['status' => 'canceled']);

        $result = app(PaymentReviewService::class)->approve($payment, 9001);

        $this->assertFalse($result['processed']);
        $this->assertSame('pending', $payment->fresh()->status, 'the card stays unconfirmed');
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /**
     * A double-tapped button, a re-delivered callback and the matcher racing an admin all have to
     * converge on ONE confirmation — otherwise a wallet top-up is credited twice.
     */
    public function test_a_second_approval_is_refused_rather_than_repeated(): void
    {
        [, , $order, $payment] = $this->world();
        $order->update(['meta' => ['wallet_topup' => true]]);

        $first = app(PaymentReviewService::class)->approve($payment->fresh(), 9001);
        $second = app(PaymentReviewService::class)->approve($payment->fresh(), 9001);

        $this->assertTrue($first['processed']);
        $this->assertFalse($second['processed'], 'the loser must decline, not confirm again');
        $this->assertSame(1, AuditLog::where('action', 'payment.approved')->where('subject_id', $payment->id)->count());
    }

    /** A top-up is reported as one, so the caller can tell the customer the right thing. */
    public function test_a_wallet_topup_approval_is_flagged_to_the_caller(): void
    {
        [, , $order, $payment] = $this->world();
        $order->update(['meta' => ['wallet_topup' => true]]);

        $result = app(PaymentReviewService::class)->approve($payment->fresh(), 9001);

        $this->assertTrue($result['topup']);
    }

    /** An already-rejected payment cannot be approved afterwards. */
    public function test_a_rejected_payment_cannot_then_be_approved(): void
    {
        [, , , $payment] = $this->world();
        app(PaymentReviewService::class)->reject($payment, 'amount', 9001);

        $result = app(PaymentReviewService::class)->approve($payment->fresh(), 9001);

        $this->assertFalse($result['processed']);
        $this->assertSame('failed', $payment->fresh()->status);
    }

    /** One admin tap, and every request body the bot produced in answer. */
    private function tap(Tenant $tenant, string $data, int $from): string
    {
        Queue::fake();   // approval fulfils the order; provisioning is not what this asserts
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Admin', 'username' => 'boss'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Admin'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── and the caption they read AFTER ─────────────────────────────────

    /**
     * Approving a receipt must not erase it.
     *
     * The decision used to REPLACE the caption with one line — «✅ تأیید شد توسط …» — so the moment a
     * seller approved a payment, everything they might later need went with it: who paid, how much,
     * for which order, from which card, when. «رسید تایید می‌کنم، تمام اطلاعاتش پاک می‌شه؛ بعداً
     * نمی‌تونم پیگیری کنم» — and the photo alone carries none of it.
     */
    public function test_an_approved_receipt_keeps_every_detail_and_gains_the_verdict(): void
    {
        [$tenant, $user, $order, $payment] = $this->world(31239045);
        $user->update(['first_name' => 'zohreh', 'username' => 'zoh', 'phone' => '09121234567']);
        $payment->update(['receipt_path' => 'PHOTO', 'payload' => ['card_number' => '5859471111222232', 'card_holder' => 'علی رضایی']]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 9001, 'first_name' => 'Admin']);

        $body = $this->tap($tenant, "approve:{$payment->id}", 9001);

        // The verdict is there…
        $this->assertStringContainsString('نتیجهٔ بررسی', $body);
        $this->assertStringContainsString('تأیید شد توسط', $body);
        // …and so is the entire record it was made about.
        $this->assertStringContainsString('31239045', $body, 'who paid');
        $this->assertStringContainsString('250,000', $body, 'how much');
        $this->assertStringContainsString((string) $order->fresh()->tracking_number, $body, 'which order');
        $this->assertStringContainsString('5859', $body, 'which card');
        $this->assertStringContainsString('09121234567', $body);
        $this->assertStringContainsString('"parse_mode":"HTML"', $body, 'the receipt caption is HTML');
    }

    public function test_a_rejected_receipt_keeps_it_too_along_with_the_reason(): void
    {
        [$tenant, , $order, $payment] = $this->world(4242);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 9001, 'first_name' => 'Admin']);

        $body = $this->tap($tenant, "prej:{$payment->id}:amount", 9001);

        $this->assertStringContainsString('نتیجهٔ بررسی', $body);
        $this->assertStringContainsString('رد شد توسط', $body);
        $this->assertStringContainsString('4242', $body, 'the record survives the rejection');
        $this->assertStringContainsString((string) $order->fresh()->tracking_number, $body);
    }

    // ── the caption an admin reads before approving money ───────────────

    /**
     * Everything needed to answer "should I approve this?" has to be in the message, grouped.
     *
     * The card HOLDER is the notable one: CardToCardProvider has always stored it on the payment
     * and the caption never printed it — yet it is half of "did they pay the right account?", which
     * is the question this message exists to answer.
     */
    public function test_review_caption_carries_user_service_and_deposit_details(): void
    {
        [, $user, $order, $payment] = $this->world(31239045);
        $user->forceFill(['wallet_balance' => 7000])->save();   // guarded: only moves via WalletService
        $user->update(['first_name' => 'zohreh', 'username' => 'zoh', 'phone' => '09121234567']);
        $payment->update(['payload' => ['card_number' => '5859471111222232', 'card_holder' => 'علی رضایی']]);

        $caption = ReceiptNotice::caption($payment->fresh());

        // Rail is named up front, so an admin knows what kind of proof to expect. Asserted through
        // the canonical label map rather than a copy of the string, which would silently drift.
        $this->assertStringContainsString(Payment::railLabel('card'), $caption);

        // Three labelled sections, so the message is scanned rather than parsed.
        $this->assertSame(3, substr_count($caption, '<blockquote>'), 'user / service / deposit');
        $this->assertStringContainsString('مشخصات کاربر', $caption);
        $this->assertStringContainsString('اطلاعات واریزی', $caption);

        // The three fields that were missing.
        $this->assertStringContainsString('نگهدارنده کارت: علی رضایی', $caption);
        $this->assertStringContainsString('09121234567', $caption);
        $this->assertStringContainsString('7,000 تومان', $caption);

        // …and nothing that was already there was lost.
        $this->assertStringContainsString((string) $order->fresh()->tracking_number, $caption);
        $this->assertStringContainsString('31239045', $caption);
        $this->assertStringContainsString('250,000', $caption);
    }

    // ── an old quote reaching a reviewer days later ─────────────────────

    /**
     * «من دو روز پیش قیمت این طرح رو ۱۳۰ تومن کردم … این کاربر همون قیمت قدیم که ۱۲۰ بوده کد
     * تخفیف ۱۰ درصد وارد کرده و روی ۱۲۰ هزار تومن تخفیف گرفته»
     *
     * A card-to-card order fixes its price when the customer taps buy and then waits — for the
     * transfer, for the receipt, and for a human to open it. Three days is ordinary. Raise the plan
     * in that window and the reviewer approves an old quote with nothing on screen saying it is
     * old: the plan, the discount and the amount all look correct, because they WERE.
     */
    public function test_the_reviewer_is_told_when_the_plan_price_moved_since_the_order(): void
    {
        [$tenant, $user, $order, $payment] = $this->world(55501);

        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '۱۵۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 150, 'price_retail' => 130000,
            'visibility' => 'public', 'is_active' => true,
        ]);

        // Priced at 120,000 when the order was made; the catalogue now says 130,000.
        $order->update([
            'plan_id' => $plan->id,
            'amount' => 108000,
            'created_at' => now()->subDays(3),
            'meta' => ['base_amount' => 120000],
        ]);
        $payment->update(['amount' => 108000]);

        $caption = ReceiptNotice::caption($payment->fresh());

        $this->assertStringContainsString('قیمت این پلن از زمان ثبت سفارش تغییر کرده', $caption);
        $this->assertStringContainsString('120,000', $caption);
        $this->assertStringContainsString('130,000', $caption);
        $this->assertStringContainsString('۳ روز پیش', $caption, 'the age is the actual cause');
    }

    public function test_an_order_at_todays_price_says_nothing_about_drift(): void
    {
        // The warning has to be rare enough to mean something. Every receipt carrying it would be
        // read as decoration within a day.
        [$tenant, , $order, $payment] = $this->world(55502);

        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '۱۵۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 150, 'price_retail' => 120000,
            'visibility' => 'public', 'is_active' => true,
        ]);
        $order->update(['plan_id' => $plan->id, 'amount' => 120000, 'meta' => ['base_amount' => 120000]]);

        $this->assertStringNotContainsString(
            'قیمت این پلن از زمان ثبت سفارش تغییر کرده',
            ReceiptNotice::caption($payment->fresh()),
        );
    }

    /** A wallet top-up has no service to describe, so it must not render an empty service block. */
    public function test_a_wallet_topup_caption_describes_the_payment_not_a_service(): void
    {
        [, , $order, $payment] = $this->world(1002);
        $order->update(['meta' => ['wallet_topup' => true]]);

        $caption = ReceiptNotice::caption($payment->fresh());

        $this->assertStringContainsString('شارژ کیف پول', $caption);
        $this->assertStringNotContainsString('مشخصات سرویس', $caption);
        $this->assertStringNotContainsString('<blockquote></blockquote>', $caption);
    }

    /** No card on the payload (a gateway/crypto rail) → no deposit block at all. */
    public function test_a_caption_without_a_card_omits_the_deposit_block(): void
    {
        [, , , $payment] = $this->world(1003);
        $payment->update(['rail' => 'gateway', 'payload' => []]);

        $caption = ReceiptNotice::caption($payment->fresh());

        $this->assertStringContainsString(Payment::railLabel('gateway'), $caption);
        $this->assertStringNotContainsString('اطلاعات واریزی', $caption);
        $this->assertSame(2, substr_count($caption, '<blockquote>'));
    }

    /**
     * The payment, reloaded, with its buyer carrying $attributes IN MEMORY only.
     *
     * The caption must survive names longer than any column holds — that is the point of clamping
     * at the field — but such a name cannot be SAVED on MySQL (first_name is 255, phone 32), which
     * strictly refuses it where sqlite silently stored it. So the hostile values are put on the
     * loaded relation instead of written to the row; the caption reads exactly the same object.
     */
    private function withBuyer(Payment $payment, BotUser $user, array $attributes): Payment
    {
        $payment = $payment->fresh();
        $payment->order->setRelation('botUser', $user->fresh()->forceFill($attributes));

        return $payment;
    }

    /**
     * The caption is usually a photo CAPTION, and two callers append their own text to it. An
     * over-long caption is a send Telegram REFUSES — so a paying customer's receipt would reach
     * nobody. Every long field here comes from someone else (a Telegram display name, a holder name
     * an admin typed), so the length has to be bounded at the field, not hoped for.
     */
    public function test_an_overlong_caption_stays_within_telegrams_limit(): void
    {
        [, $user, $order, $payment] = $this->world(1004);
        $order->update(['meta' => ['custom' => true, 'family_qty' => 7]]);
        $payment->update(['payload' => [
            'card_number' => '5859471111222232',
            'card_holder' => str_repeat('ف', 400),
        ]]);

        $caption = ReceiptNotice::caption($this->withBuyer($payment, $user, [
            'first_name' => str_repeat('ن', 400), 'phone' => str_repeat('9', 60),
        ]), 'مینی‌اپ');
        $visible = mb_strlen(html_entity_decode(strip_tags($caption), ENT_QUOTES, 'UTF-8'));

        // Room left over for what callers bolt on (the reject-reason prompt is ~120 chars).
        $this->assertLessThan(900, $visible, "caption was {$visible} visible characters");
        // Clamped, not dropped: the fields are still there, just bounded.
        $this->assertStringContainsString('5859471111222232', $caption);
        $this->assertStringContainsString('…', $caption, 'the long fields were clipped');
        $this->assertStringContainsString('اطلاعات واریزی', $caption, 'clipping kept the layout intact');
    }

    /** A customer's own display name must never be able to break the admin's review message. */
    public function test_a_hostile_display_name_cannot_break_the_review_caption(): void
    {
        [, $user, , $payment] = $this->world(1005);

        $caption = ReceiptNotice::caption($this->withBuyer($payment, $user, [
            'first_name' => str_repeat('x', 5000), 'username' => str_repeat('u', 300),
        ]));
        $visible = mb_strlen(html_entity_decode(strip_tags($caption), ENT_QUOTES, 'UTF-8'));

        $this->assertLessThan(900, $visible, "caption was {$visible} visible characters");
        $this->assertSame(2, substr_count($caption, '<blockquote>'), 'still the normal layout');
    }

    /**
     * THE BUYER MUST BE TOLD, whoever approved it.
     *
     * The "پرداخت شما تأیید شد" message used to live in the admin callback handler, so it existed only
     * when a human tapped approve. An automatically approved customer received their connection config
     * out of nowhere, with nothing anywhere confirming their payment had been accepted — which reads as
     * a glitch and leaves them unable to tell whether their money was seen.
     *
     * The handler's own comment claimed there was "no second implementation of confirm this payment to
     * drift out of step". This was the piece that had drifted, which is why the notification now lives
     * beside the approval rather than beside the button.
     */
    public function test_approval_tells_the_customer_whatever_approved_it(): void
    {
        Queue::fake();
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        // TelegramSender caches one bot per tenant for the process lifetime, so a fake installed after
        // something already resolved the real one would be ignored.
        TelegramSender::flushBots();

        try {
            [$tenant, $user, , $payment] = $this->world();
            // world() has no bot token by default, and a tenant with no bot cannot notify anyone.
            $tenant->update(['bot_token' => '123456:TEST']);

            app(PaymentReviewService::class)->approve($payment, null, 'auto');

            $texts = [];
            foreach ($fake->getRequestHistory() as $r) {
                if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                    continue;
                }
                $body = TelegramRequests::decode($r['request']);
                if (is_array($body) && (string) ($body['chat_id'] ?? '') === (string) $user->telegram_id) {
                    $texts[] = (string) ($body['text'] ?? '');
                }
            }

            $this->assertNotEmpty($texts, 'an auto-approved buyer was told nothing at all');
            $this->assertStringContainsString('تأیید شد', $texts[0]);
        } finally {
            BotFactory::fakeUsing(null);
            TelegramSender::flushBots();
        }
    }

    /** A wallet top-up gets the balance message instead of the provisioning one. */
    public function test_a_topup_approval_tells_the_customer_their_wallet_was_charged(): void
    {
        Queue::fake();
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        // TelegramSender caches one bot per tenant for the process lifetime, so a fake installed after
        // something already resolved the real one would be ignored.
        TelegramSender::flushBots();

        try {
            [$tenant, $user, $order, $payment] = $this->world();
            $tenant->update(['bot_token' => '123456:TEST']);
            $order->update(['meta' => array_merge($order->meta ?? [], ['wallet_topup' => true])]);

            app(PaymentReviewService::class)->approve($payment->fresh(), 9001);

            $texts = [];
            foreach ($fake->getRequestHistory() as $r) {
                if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                    continue;
                }
                $body = TelegramRequests::decode($r['request']);
                if (is_array($body) && (string) ($body['chat_id'] ?? '') === (string) $user->telegram_id) {
                    $texts[] = (string) ($body['text'] ?? '');
                }
            }

            $this->assertNotEmpty($texts);
            $this->assertStringContainsString('کیف پول', implode("\n", $texts));
        } finally {
            BotFactory::fakeUsing(null);
            TelegramSender::flushBots();
        }
    }
}
