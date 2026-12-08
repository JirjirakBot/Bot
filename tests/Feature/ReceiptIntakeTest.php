<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Jobs\DeliverReceiptForReviewJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * When a photo IS a payment receipt — and, far more often, when it is not.
 *
 * «i have no request to charge wallet. when we send photo to robot robot send request for wallet
 * charge. this is a critical bug» — sending the bot two screenshots produced «✅ رسید شما دریافت شد
 * و برای بررسی به مدیر ارسال شد», twice, against an order abandoned weeks earlier.
 *
 * Two defects, one symptom. The intake read «the customer's latest pending card payment» with no
 * bound at all, so any photo any customer ever sent was filed as payment proof for an unpaid order
 * that was still sitting there — and pushed into the seller's approval queue as money to check.
 * And an album is several updates, so the handler answered each photo of it separately.
 *
 * Asking «is this the receipt for order #38?» was not the fix either: «im not in wallet charge flow
 * and just sent photo to bot. why tell me this??» The bot has no reason to believe an unrequested
 * photo is about money, so it must not raise the subject — no order number, no amount, no buttons.
 */
class ReceiptIntakeTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 7001;

    // ── a photo nobody asked for ─────────────────────────────────────────────────────────────

    public function test_a_photo_sent_against_a_long_abandoned_order_is_not_filed_as_a_receipt(): void
    {
        Queue::fake();
        [$tenant, , , $payment] = $this->world(placedMinutesAgo: 60 * 24 * 9);

        $out = $this->sendPhoto($tenant);

        $this->assertNull($payment->fresh()->receipt_path, 'a random photo must not become payment proof');
        $this->assertStringNotContainsString('رسید شما دریافت شد', $out);
        Queue::assertNotPushed(DeliverReceiptForReviewJob::class);
    }

    /**
     * The reply must not mention the order, its amount, or the wallet — the bot does not know the
     * photo has anything to do with money, and saying so is the defect in its second form.
     */
    public function test_the_reply_says_nothing_about_the_customers_orders(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->world(placedMinutesAgo: 60 * 24 * 9);

        $out = $this->sendPhoto($tenant);

        $this->assertStringContainsString('منتظر رسید پرداختی از شما نیستیم', $out);
        $this->assertStringNotContainsString('سفارش #', $out, 'no order is named');
        $this->assertStringNotContainsString('250,000', $out);
        $this->assertStringNotContainsString('۲۵۰٬۰۰۰', $out);
        $this->assertStringNotContainsString('کیف پول', $out);
        $this->assertStringNotContainsString('callback_data', $out, 'no buttons to answer a question nobody asked');
        $this->assertSame([], array_intersect(['receipt_offer'], array_keys($user->fresh()->meta ?? [])));
    }

    /** The same answer whether an abandoned order exists or not — the photo is just a photo. */
    public function test_the_answer_is_the_same_with_or_without_an_abandoned_order(): void
    {
        Queue::fake();
        [$withOrder] = $this->world(placedMinutesAgo: 60 * 24 * 9);

        $bare = $this->shop();
        BotUser::create(['tenant_id' => $bare->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        $this->assertStringContainsString('منتظر رسید پرداختی از شما نیستیم', $this->sendPhoto($withOrder));
        $this->assertStringContainsString('منتظر رسید پرداختی از شما نیستیم', $this->sendPhoto($bare));
    }

    // ── a photo the shop DID ask for ─────────────────────────────────────────────────────────

    public function test_a_receipt_for_the_order_the_customer_was_told_to_pay_is_filed_at_once(): void
    {
        Queue::fake();
        [$tenant, $user, , $payment] = $this->world(placedMinutesAgo: 60 * 24 * 9);
        $user->update(['meta' => ['awaiting_payment' => $payment->id]]);

        $out = $this->sendPhoto($tenant);

        $this->assertSame('PHOTO-BIG', $payment->fresh()->receipt_path);
        $this->assertStringContainsString('رسید شما دریافت شد', $out);
        $this->assertNull($user->fresh()->meta['awaiting_payment'], 'the marker is consumed');
        Queue::assertPushed(DeliverReceiptForReviewJob::class);
    }

    public function test_a_receipt_sent_minutes_after_the_invoice_is_filed_without_the_marker(): void
    {
        Queue::fake();
        [$tenant, , , $payment] = $this->world(placedMinutesAgo: 20);

        $out = $this->sendPhoto($tenant);

        $this->assertSame('PHOTO-BIG', $payment->fresh()->receipt_path);
        $this->assertStringContainsString('رسید شما دریافت شد', $out);
        Queue::assertPushed(DeliverReceiptForReviewJob::class);
    }

    public function test_a_customer_with_no_pending_card_order_is_simply_told_so(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        $out = $this->sendPhoto($tenant);

        $this->assertStringContainsString('منتظر رسید پرداختی از شما نیستیم', $out);
        Queue::assertNotPushed(DeliverReceiptForReviewJob::class);
    }

    // ── an album is one receipt, not two ─────────────────────────────────────────────────────

    public function test_two_photos_posted_as_one_album_are_acknowledged_once(): void
    {
        Queue::fake();
        [$tenant, , , $payment] = $this->world(placedMinutesAgo: 20);

        $first = $this->sendPhoto($tenant, group: 'ALBUM-1');
        $second = $this->sendPhoto($tenant, group: 'ALBUM-1');

        $this->assertStringContainsString('رسید شما دریافت شد', $first);
        $this->assertSame('', trim($second), 'the second update of the same album says nothing');
        $this->assertSame('PHOTO-BIG', $payment->fresh()->receipt_path);
        Queue::assertPushed(DeliverReceiptForReviewJob::class, 1);
    }

    public function test_a_second_photo_sent_on_its_own_is_still_answered(): void
    {
        Queue::fake();
        [$tenant] = $this->world(placedMinutesAgo: 20);

        $this->sendPhoto($tenant, group: 'ALBUM-1');
        $out = $this->sendPhoto($tenant);

        $this->assertNotSame('', trim($out));
    }

    // ── the wording follows what was actually bought ─────────────────────────────────────────

    public function test_a_wallet_load_is_not_announced_as_a_service_activation(): void
    {
        Queue::fake();
        [$tenant, , $order] = $this->world(placedMinutesAgo: 20);
        $order->update(['type' => 'topup', 'meta' => ['wallet_topup' => true]]);

        $out = $this->sendPhoto($tenant);

        $this->assertStringContainsString('کیف پول شما شارژ می‌شود', $out);
        $this->assertStringNotContainsString('سرویس شما فعال می‌شود', $out);
    }

    // ── world ────────────────────────────────────────────────────────────────────────────────

    private function shop(): Tenant
    {
        return Tenant::create([
            'slug' => 'receipt-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [9001]],
        ]);
    }

    /** @return array{0: Tenant, 1: BotUser, 2: Order, 3: Payment} */
    private function world(int $placedMinutesAgo): array
    {
        $tenant = $this->shop();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);
        // `created_at` is what decides whether an unprompted photo may be read as this payment's
        // receipt, so it is set explicitly rather than left at "now".
        $payment->forceFill(['created_at' => now()->subMinutes($placedMinutesAgo)])->save();
        $order->forceFill(['created_at' => now()->subMinutes($placedMinutesAgo)])->save();

        return [$tenant, $user, $order, $payment];
    }

    /**
     * One update through the whole pipeline — global middleware included.
     *
     * `processUpdate()` alone skips the middleware Nutgram attaches in `preflight()`, and the photo
     * captures for broadcasts, channel posts and expense attachments all live there: a test that
     * dispatches the other way exercises a path production never takes.
     */
    private function pipeline(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);

        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);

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

    private function sendPhoto(Tenant $tenant, ?string $group = null): string
    {
        return $this->pipeline($tenant, ['message' => array_filter([
            'message_id' => random_int(2, 9999), 'date' => 1000,
            'media_group_id' => $group,
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'photo' => [
                ['file_id' => 'PHOTO-SMALL', 'file_unique_id' => 'u1', 'width' => 90, 'height' => 45],
                ['file_id' => 'PHOTO-BIG', 'file_unique_id' => 'u2', 'width' => 1024, 'height' => 512],
            ],
        ])]);
    }

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->pipeline($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);
    }
}
