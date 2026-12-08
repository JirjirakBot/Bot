<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\SendCustomerNoticeJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The customer's answer to a wallet top-up they paid for: «✅ کیف پول شما شارژ شد».
 *
 * A send Telegram did not take now is queued instead of dropped, on every rail — the card rail used
 * to make one direct send. That the switch for automatic notices does not silence it is pinned in
 * GiftFamilyGraceTest.
 */
class WalletTopupNoticeTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $bot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);
    }

    public function test_a_send_telegram_refuses_now_is_queued_not_dropped(): void
    {
        Queue::fake([SendCustomerNoticeJob::class]);
        $shop = $this->shop();
        $buyer = $this->buyer($shop);
        // The next request — the notice — answers with a transient error.
        $this->bot->willReceive([], ok: false);

        $this->topUp($buyer, 50000);

        $this->assertSame(50000, (int) $buyer->fresh()->wallet_balance);
        Queue::assertPushed(SendCustomerNoticeJob::class, fn (SendCustomerNoticeJob $job) => $job->botUserId === $buyer->id
            && str_contains($job->text, 'کیف پول شما شارژ شد'));
    }

    public function test_a_shop_whose_bot_is_off_sends_nothing(): void
    {
        Queue::fake([SendCustomerNoticeJob::class]);
        $shop = $this->shop(['bot' => false]);
        $buyer = $this->buyer($shop);

        $this->topUp($buyer, 50000);

        $this->assertNull($this->noticeTo($buyer));
        Queue::assertNotPushed(SendCustomerNoticeJob::class);
    }

    private function shop(array $switches = []): Tenant
    {
        return Tenant::create([
            'slug' => 'shop-'.uniqid(), 'name' => 'Store', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
            'switches' => $switches,
        ]);
    }

    private function buyer(Tenant $shop): BotUser
    {
        return BotUser::create(['tenant_id' => $shop->id, 'telegram_id' => 501, 'first_name' => 'A']);
    }

    private function topUp(BotUser $buyer, int $amount): Order
    {
        $order = Order::create([
            'tenant_id' => $buyer->tenant_id, 'bot_user_id' => $buyer->id, 'type' => 'topup',
            'status' => 'pending', 'amount' => $amount, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true],
        ]);
        Payment::create(['tenant_id' => $buyer->tenant_id, 'order_id' => $order->id, 'rail' => 'card', 'status' => 'confirmed', 'amount' => $amount, 'currency' => 'IRT']);
        app(OrderService::class)->markPaid($order);

        return $order;
    }

    private function noticeTo(BotUser $user): ?array
    {
        foreach (array_map(TelegramRequests::decodeOf(...), $this->bot->getRequestHistory()) as $data) {
            if ((int) ($data['chat_id'] ?? 0) === (int) $user->telegram_id && str_contains($data['text'] ?? '', 'کیف پول شما شارژ شد')) {
                return $data;
            }
        }

        return null;
    }
}
