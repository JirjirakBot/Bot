<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\DeliverReceiptForReviewJob;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\TelegramSender;
use App\Support\WelcomePhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Walkthrough — a photo sent to the bot, and which of the many «this picture is mine» claims gets it.
 *
 * Photos are claimed in two layers: the global middleware (broadcast, channel post, welcome picture,
 * referral banner, expense receipt, the forwards of «➕ نماینده» and «➕ کانال خصوصی») and then the
 * onPhoto chain (ticket reply → delivery → order form → card receipt). Each claim was added by the
 * workstream that needed it and tested alone. These walk them against each other, with the person
 * who is both the shop's owner and — testing their own shop — one of its buyers.
 */
class WalkthroughMediaCapturesTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 8901;

    private const CUSTOMER = 8902;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        TelegramSender::flushBots();

        $this->tenant = Tenant::create([
            'slug' => 'captures', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:CAPT', 'bot_username' => 'capturesbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::OWNER]],
            'switches' => ['bot' => true, 'sales' => true, 'payment_card' => true],
            'payment_config' => ['card' => ['number' => '6037991234567893', 'holder' => 'علی رضایی']],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Sara']);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function user(int $tid): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', $tid)->first();
    }

    private function ticket(): Ticket
    {
        $ticket = Ticket::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user(self::CUSTOMER)->id,
            'subject' => 'وصل نمی‌شود', 'status' => 'open', 'last_message_at' => now(),
        ]);
        $ticket->post('user', 'وصل نمی‌شود');

        return $ticket;
    }

    private function pendingOrderFor(int $tid): Order
    {
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => '۵۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 100000, 'is_active' => true, 'visibility' => 'public',
        ]);

        return Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user($tid)->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
    }

    private function sendPhoto(int $from, string $caption = ''): array
    {
        return $this->dispatchUpdate($this->tenant, ['message' => array_filter([
            'message_id' => random_int(2, 999999), 'date' => time(),
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'U'],
            'caption' => $caption !== '' ? $caption : null,
            'photo' => [
                ['file_id' => 'PicSmall', 'file_unique_id' => 'ps', 'width' => 90, 'height' => 90, 'file_size' => 900],
                ['file_id' => 'PicBig', 'file_unique_id' => 'pb', 'width' => 900, 'height' => 900, 'file_size' => 90000],
            ],
        ])]);
    }

    /** @return list<array<string,mixed>> what the customer of the ticket was sent */
    private function sentToCustomer(): array
    {
        return array_values(array_filter($this->allCalls, fn ($c) => (string) ($c['params']['chat_id'] ?? '') === (string) self::CUSTOMER));
    }

    // ── ticket reply × card receipt ─────────────────────────────────────────────────────────

    /**
     * The owner opens «✍️ پاسخ» on a ticket and, without answering, goes and buys something from
     * their own shop by card. The receipt photo they then send was claimed by the armed reply step —
     * delivered to the ticket's customer as a support answer, with the owner's card details on it —
     * and the payment was left with no receipt at all.
     */
    public function test_an_owner_buying_by_card_with_a_ticket_reply_still_armed_files_the_receipt_not_a_reply(): void
    {
        $ticket = $this->ticket();
        $order = $this->pendingOrderFor(self::OWNER);

        $this->tap($this->tenant, "treply:{$ticket->id}", self::OWNER);
        $this->assertSame("treply:{$ticket->id}", $this->user(self::OWNER)->meta['awaiting'] ?? null);

        $this->tap($this->tenant, "pay:{$order->id}:card", self::OWNER);
        $payment = Payment::where('order_id', $order->id)->where('rail', 'card')->firstOrFail();
        $this->allCalls = [];

        $this->sendPhoto(self::OWNER);

        $this->assertSame('PicBig', $payment->fresh()->receipt_path, 'the receipt was not filed');
        Queue::assertPushed(DeliverReceiptForReviewJob::class);
        $this->assertSame(1, $ticket->messages()->count(), 'the receipt became a ticket reply');
        $this->assertSame([], $this->sentToCustomer(), 'the owner\'s receipt reached a customer');
    }

    /** A reply armed yesterday is not the meaning of a picture sent today. */
    public function test_a_long_abandoned_reply_step_does_not_send_the_next_photo_to_the_customer(): void
    {
        $ticket = $this->ticket();
        $this->tap($this->tenant, "treply:{$ticket->id}", self::OWNER);
        $owner = $this->user(self::OWNER);
        $owner->update(['meta' => array_merge($owner->meta ?? [], ['awaiting_at' => now()->subHours(20)->toIso8601String()])]);
        $this->allCalls = [];

        $this->sendPhoto(self::OWNER, 'اسکرین‌شات');

        $this->assertSame(1, $ticket->messages()->count());
        $this->assertSame([], $this->sentToCustomer());
        $this->assertStringContainsString('منقضی', $this->everything());
        $this->assertNull($this->user(self::OWNER)->meta['awaiting'] ?? null);
    }

    public function test_a_fresh_reply_step_still_answers_with_the_photo(): void
    {
        $ticket = $this->ticket();
        $this->tap($this->tenant, "treply:{$ticket->id}", self::OWNER);
        $this->allCalls = [];

        $this->sendPhoto(self::OWNER, 'این تنظیم را بزنید');

        $this->assertSame('admin', $ticket->messages()->get()->last()->sender);
        $this->assertCount(1, array_filter($this->sentToCustomer(), fn ($c) => $c['method'] === 'sendPhoto'));
    }

    // ── admin-only steps are admin-only ─────────────────────────────────────────────────────

    /**
     * A customer's meta can hold an admin step name — an admin demoted mid-wizard keeps whatever was
     * armed. Their photo must not set the shop's welcome picture or answer a ticket as staff; it goes
     * where any customer's photo goes.
     */
    public function test_a_customer_holding_an_admin_step_in_meta_changes_nothing_of_the_shops(): void
    {
        $ticket = $this->ticket();
        $customer = $this->user(self::CUSTOMER);

        foreach (['welcomeimg', "treply:{$ticket->id}", 'addprivch', 'rshaddid'] as $step) {
            $customer->update(['meta' => array_merge($customer->meta ?? [], ['awaiting' => $step])]);
            $this->sendPhoto(self::CUSTOMER);

            $this->assertNull(WelcomePhoto::of($this->tenant->fresh()), "{$step}: a customer set the welcome picture");
            $this->assertSame(0, $ticket->messages()->where('sender', 'admin')->count(), "{$step}: a customer answered as staff");
        }
    }

    public function test_the_welcome_picture_step_wins_over_a_card_receipt_the_owner_was_asked_for(): void
    {
        $order = $this->pendingOrderFor(self::OWNER);
        $this->tap($this->tenant, "pay:{$order->id}:card", self::OWNER);
        $payment = Payment::where('order_id', $order->id)->firstOrFail();

        // Armed AFTER the invoice: this photo is the one the admin just asked for.
        $this->tap($this->tenant, 'welcomeimgset', self::OWNER);
        $this->sendPhoto(self::OWNER);

        $this->assertSame('PicBig', WelcomePhoto::of($this->tenant->fresh()));
        $this->assertNull($payment->fresh()->receipt_path);
    }
}
