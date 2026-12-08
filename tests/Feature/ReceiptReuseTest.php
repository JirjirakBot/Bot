<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\DeliverReceiptForReviewJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\PaymentReviewService;
use App\Support\CardInvoiceMessage;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * One transfer screenshot, one receipt: a customer's own confirmed receipt re-sent on a new order is
 * answered «already paid», one already waiting for review is not filed twice, another customer's is
 * refused as reuse — and an approved invoice on the customer's screen is redrawn as paid.
 * See Support\ReceiptReuse and Support\CardInvoiceMessage.
 */
class ReceiptReuseTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 7001;

    private const OTHER = 7002;

    private const TOKEN = '123456:LATE_TOKEN';

    public function test_the_customers_own_confirmed_receipt_on_a_second_order_is_not_put_in_front_of_the_seller(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->shop();
        $this->confirmed($tenant, $user, minutesAgo: 1)->update(['receipt_hash' => $this->hash($tenant), 'receipt_path' => 'PHOTO-BIG']);

        // They bought again anyway, and send the same receipt for it.
        $again = $this->pendingInvoice($tenant, $user);
        $user->update(['meta' => ['awaiting_payment' => $again->id]]);
        $out = $this->sendPhoto($tenant);

        $this->assertStringContainsString('قبلاً تأیید شده', $out);
        $this->assertNull($again->fresh()->receipt_path);
        $this->assertArrayNotHasKey('duplicate_receipt_alerted_at', $again->fresh()->payload ?? [], 'their own receipt is not a fraud alert');
        Queue::assertNotPushed(DeliverReceiptForReviewJob::class);
    }

    public function test_a_receipt_already_waiting_for_review_is_not_filed_on_a_second_order(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->shop();
        $first = $this->pendingInvoice($tenant, $user);
        $first->update(['receipt_path' => 'PHOTO-BIG', 'receipt_hash' => $this->hash($tenant)]);

        $second = $this->pendingInvoice($tenant, $user);
        $user->update(['meta' => ['awaiting_payment' => $second->id]]);
        $out = $this->sendPhoto($tenant);

        $this->assertStringContainsString('منتظر بررسی است', $out);
        $this->assertNull($second->fresh()->receipt_path, 'one transfer, one receipt in the queue');
        Queue::assertNotPushed(DeliverReceiptForReviewJob::class);
    }

    public function test_a_receipt_left_on_a_cancelled_order_may_move_to_the_new_one(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->shop();
        $first = $this->pendingInvoice($tenant, $user);
        $first->update(['receipt_path' => 'PHOTO-BIG', 'receipt_hash' => $this->hash($tenant)]);
        $first->order->update(['status' => 'canceled']);

        $second = $this->pendingInvoice($tenant, $user);
        $user->update(['meta' => ['awaiting_payment' => $second->id]]);
        $out = $this->sendPhoto($tenant);

        $this->assertStringContainsString('رسید شما دریافت شد', $out);
        $this->assertSame('PHOTO-BIG', $second->fresh()->receipt_path);
    }

    public function test_another_customers_confirmed_receipt_is_still_refused_as_reuse(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->shop();
        $other = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OTHER, 'first_name' => 'O']);
        $this->confirmed($tenant, $other, minutesAgo: 1)->update(['receipt_hash' => $this->hash($tenant)]);

        $mine = $this->pendingInvoice($tenant, $user);
        $user->update(['meta' => ['awaiting_payment' => $mine->id]]);
        $out = $this->sendPhoto($tenant);

        $this->assertStringContainsString('این رسید قبلاً استفاده شده است', $out);
        $this->assertNull($mine->fresh()->receipt_path);
    }

    // ── the invoice on the customer's screen ─────────────────────────────────────────────────

    public function test_the_invoice_becomes_paid_when_it_is_approved(): void
    {
        Queue::fake();
        $fake = $this->fakeBot();

        try {
            [$tenant, $user] = $this->shop();
            $order = $this->pendingInvoice($tenant, $user)->order;
            $order->payments()->delete();
            $this->tap($tenant, "pay:{$order->id}:card", messageId: 41);
            $payment = Payment::where('order_id', $order->id)->where('rail', 'card')->sole();
            $this->assertSame(['p' => $payment->id, 'm' => 41], $user->fresh()->meta['invoice_screen'] ?? null);

            app(PaymentReviewService::class)->approve($payment, 9001);

            $edit = $this->sentTo($fake, 'editMessageText');
            $this->assertCount(1, $edit);
            $this->assertSame('41', (string) $edit[0]['message_id']);
            $this->assertStringContainsString('این فاکتور پرداخت و تأیید شد', (string) $edit[0]['text']);
            $this->assertStringContainsString('نیازی به فرستادن رسید نیست', (string) $edit[0]['text']);
            $this->assertStringNotContainsString('6037', (string) $edit[0]['text'], 'the card number leaves the screen');
            $this->assertNull($user->fresh()->meta['invoice_screen'], 'redrawn once');
        } finally {
            $this->unfakeBot();
        }
    }

    public function test_an_invoice_the_customer_navigated_away_from_is_left_alone(): void
    {
        Queue::fake();
        $fake = $this->fakeBot();

        try {
            [$tenant, $user] = $this->shop();
            $order = $this->pendingInvoice($tenant, $user)->order;
            $order->payments()->delete();
            $this->tap($tenant, "pay:{$order->id}:card", messageId: 41);
            $payment = Payment::where('order_id', $order->id)->where('rail', 'card')->sole();

            // «❌ انصراف» on the invoice: message 41 now shows something else.
            $this->tap($tenant, 'cancel', messageId: 41);
            app(PaymentReviewService::class)->approve($payment->fresh(), 9001);

            $this->assertSame([], $this->sentTo($fake, 'editMessageText'));
        } finally {
            $this->unfakeBot();
        }
    }

    public function test_only_the_latest_invoice_is_redrawn(): void
    {
        Queue::fake();
        $fake = $this->fakeBot();

        try {
            [$tenant, $user] = $this->shop();
            $old = $this->pendingInvoice($tenant, $user);
            $new = $this->pendingInvoice($tenant, $user);
            CardInvoiceMessage::remember($user, $old, 10);
            CardInvoiceMessage::remember($user, $new, 11);

            app(PaymentReviewService::class)->approve($old, 9001);
            $this->assertSame([], $this->sentTo($fake, 'editMessageText'), 'message 11 is the new invoice, not this one');

            app(PaymentReviewService::class)->approve($new, 9001);
            $this->assertSame('11', (string) ($this->sentTo($fake, 'editMessageText')[0]['message_id'] ?? ''));
        } finally {
            $this->unfakeBot();
        }
    }

    // ── the mini app's receipt sheet ─────────────────────────────────────────────────────────

    public function test_the_mini_app_still_says_not_found_for_a_payment_that_is_not_theirs(): void
    {
        Storage::fake();
        [$tenant, $user] = $this->shop();
        $other = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OTHER, 'first_name' => 'O']);
        $theirs = $this->confirmed($tenant, $other, minutesAgo: 1);

        $this->upload($tenant, $user, $theirs->id, $this->image())->assertNotFound();
        $this->assertNull($theirs->fresh()->receipt_hash);
    }

    // ── the approval message itself ──────────────────────────────────────────────────────────

    // ── world ────────────────────────────────────────────────────────────────────────────────

    /** @return array{0: Tenant, 1: BotUser} */
    private function shop(): array
    {
        $tenant = Tenant::create([
            'slug' => 'late-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [9001]],
            'switches' => ['bot' => true, 'sales' => true, 'payment_card' => true],
            'payment_config' => ['card' => ['number' => '6037991234567893', 'holder' => 'علی رضایی']],
        ]);

        return [$tenant, BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C'])];
    }

    private function pendingInvoice(Tenant $tenant, BotUser $user): Payment
    {
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 160000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 160000, 'expected_amount' => 160090, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);
    }

    /** A card payment an admin confirmed, its order already fulfilled. */
    private function confirmed(Tenant $tenant, BotUser $user, int $minutesAgo): Payment
    {
        $payment = $this->pendingInvoice($tenant, $user);
        $payment->order->update(['status' => 'active', 'tracking_number' => 'TRK-1']);
        $payment->forceFill([
            'status' => 'confirmed', 'confirmed_at' => now()->subMinutes($minutesAgo),
            'payload' => ['approved_via' => 'manual'],
            'created_at' => now()->subMinutes($minutesAgo + 3),
        ])->save();
        $payment->order->forceFill(['created_at' => now()->subMinutes($minutesAgo + 3)])->save();

        return $payment;
    }

    private function hash(Tenant $tenant): string
    {
        return hash('sha256', $tenant->id.':u2');
    }

    private function image(): string
    {
        // Held in a variable: the fake's temp file is deleted the moment the object is collected.
        $file = UploadedFile::fake()->image('r.png', 20, 20);

        return (string) file_get_contents($file->getRealPath());
    }

    private function upload(Tenant $tenant, BotUser $user, int $paymentId, string $bytes)
    {
        return $this->post("/app/{$tenant->slug}/api/receipt", [
            'initData' => $this->initData($user), 'payment' => $paymentId,
            'receipt' => UploadedFile::fake()->createWithContent('r.png', $bytes),
        ], ['Accept' => 'application/json']);
    }

    private function initData(BotUser $user): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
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

    private function tap(Tenant $tenant, string $data, int $messageId): string
    {
        return $this->pipeline($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => $messageId, 'date' => time(),
                'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                'from' => ['id' => 1, 'is_bot' => true, 'first_name' => 'Bot'],
                'text' => 'invoice',
            ],
        ]]);
    }

    /** Every request of this method the fake bot sent to the customer, decoded. */
    private function sentTo(Nutgram $fake, string $method): array
    {
        $out = [];
        foreach ($fake->getRequestHistory() as $r) {
            if (isset($r['request']) && str_ends_with((string) $r['request']->getUri(), $method)) {
                $body = TelegramRequests::decode($r['request']);
                if (is_array($body) && (string) ($body['chat_id'] ?? '') === (string) self::CUSTOMER) {
                    $out[] = $body;
                }
            }
        }

        return $out;
    }

    /** TelegramSender's bot, faked — it caches one bot per tenant, hence the flush. */
    private function fakeBot(): Nutgram
    {
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        TelegramSender::flushBots();

        return $fake;
    }

    private function unfakeBot(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
    }

    /** One update through the whole pipeline, preflight middleware included (see ReceiptIntakeTest). */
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
}
