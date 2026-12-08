<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Support\ResellerCredit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «💳 شارژ اعتبار» — a reseller paying the shop for more credit, instead of messaging the owner who
 * then typed it in by hand. A wallet load in every respect but where the money lands.
 */
class ResellerCreditTopUpTest extends TestCase
{
    use RefreshDatabase;

    private const RESELLER = 7400;

    private Tenant $shop;

    private BotUser $person;

    private Reseller $reseller;

    private Tenant $sub;

    protected function setUp(): void
    {
        parent::setUp();
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        $this->shop = Tenant::create([
            'slug' => 'rct', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:RCT', 'bot_username' => 'rctshopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [7300]],
            'switches' => ['bot' => true, 'sales' => true, 'payment_card' => true],
            'payment_config' => ['card' => ['number' => '6037991234567893', 'holder' => 'علی']],
        ]);
        $this->person = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::RESELLER, 'first_name' => 'R']);
        $this->sub = Tenant::create([
            'slug' => 'rct-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->shop->id, 'bot_token' => '2:RCTS', 'bot_username' => 'rctsubbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::RESELLER]],
        ]);
        $this->reseller = Reseller::create([
            'bot_user_id' => $this->person->id, 'parent_tenant_id' => $this->shop->id, 'tenant_id' => $this->sub->id,
            'tier' => 'normal', 'credit' => 100_000, 'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function send(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        (new ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::RESELLER): string
    {
        return $this->send($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'R'],
            'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'R']],
        ]]);
    }

    private function confirmByCard(Order $order): void
    {
        Payment::create([
            'tenant_id' => $order->tenant_id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => $order->amount, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
    }

    public function test_the_reseller_panel_offers_a_top_up_and_opens_the_shops_own_checkout(): void
    {
        $this->assertStringContainsString('"callback_data":"rcredit"', $this->tap($this->shop, 'reseller:menu'));

        $out = $this->tap($this->shop, 'rcreditamt:500000');

        $order = Order::where('tenant_id', $this->shop->id)->where('meta->reseller_credit', $this->reseller->id)->sole();
        $this->assertSame([500000, 'topup', 'pending'], [(int) $order->amount, $order->type, $order->status]);
        $this->assertStringContainsString("pay:{$order->id}:card", $out, "the shop's own rails");
    }

    public function test_paying_it_raises_the_credit_line_once_and_leaves_the_wallet_alone(): void
    {
        $order = Order::create([
            'tenant_id' => $this->shop->id, 'bot_user_id' => $this->person->id, 'type' => 'topup', 'status' => 'pending',
            'amount' => 500_000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true, 'reseller_credit' => $this->reseller->id],
        ]);
        $this->confirmByCard($order);

        app(OrderService::class)->markPaid($order);
        app(OrderService::class)->markPaid($order->fresh());   // a replayed confirmation

        $this->assertSame(600_000, (int) $this->reseller->fresh()->credit);
        $this->assertSame(0, (int) $this->person->fresh()->wallet_balance, 'not a wallet load');
        $this->assertSame(1, ResellerTransaction::where('reseller_id', $this->reseller->id)->where('type', 'topup')->count());
        $this->assertSame('active', $order->fresh()->status);
    }

    /** The text of every request the shared fake bot sent to one chat. */
    private function sentTo(Nutgram $fake, int $chat): string
    {
        $out = '';
        foreach ($fake->getRequestHistory() as $r) {
            $body = urldecode(TelegramRequests::raw($r['request'] ?? null));
            if (str_contains($body, '"chat_id":'.$chat) || str_contains($body, 'chat_id='.$chat)) {
                $out .= $body."\n";
            }
        }

        return $out;
    }

    public function test_an_order_naming_someone_elses_credit_line_credits_nobodys_reseller_credit_but_the_payers_wallet(): void
    {
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        $stranger = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => 7500, 'first_name' => 'S']);
        $order = Order::create([
            'tenant_id' => $this->shop->id, 'bot_user_id' => $stranger->id, 'type' => 'topup', 'status' => 'pending',
            'amount' => 500_000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true, 'reseller_credit' => $this->reseller->id],
        ]);
        $this->confirmByCard($order);

        app(OrderService::class)->markPaid($order);

        $this->assertSame(100_000, (int) $this->reseller->fresh()->credit, "someone else's credit line is untouched");
        $this->assertSame(0, ResellerTransaction::where('reseller_id', $this->reseller->id)->count());
        $this->assertSame(500_000, (int) $stranger->fresh()->wallet_balance, "the money is the payer's: their own wallet");
        $this->assertSame(0, (int) $this->person->fresh()->wallet_balance);
        $this->assertSame('active', $order->fresh()->status, 'a confirmed payment is never left on a pending order');
        $this->assertSame('wallet', $order->fresh()->meta['reseller_credit_fallback']);
        $this->assertStringContainsString('پیدا نشد', $this->sentTo($fake, 7300), 'the admins are told');
    }

    public function test_a_soft_deleted_credit_line_falls_back_to_the_wallet_and_tells_the_admins(): void
    {
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        $order = Order::create([
            'tenant_id' => $this->shop->id, 'bot_user_id' => $this->person->id, 'type' => 'topup', 'status' => 'pending',
            'amount' => 500_000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true, 'reseller_credit' => $this->reseller->id],
        ]);
        $this->confirmByCard($order);
        $this->reseller->delete();

        app(OrderService::class)->markPaid($order);
        app(OrderService::class)->markPaid($order->fresh());   // a replay credits nothing twice

        $this->assertSame(500_000, (int) $this->person->fresh()->wallet_balance);
        $this->assertSame(100_000, (int) Reseller::withTrashed()->find($this->reseller->id)->credit);
        $this->assertSame('active', $order->fresh()->status);
        $this->assertSame('wallet', $order->fresh()->meta['reseller_credit_fallback']);
        $this->assertStringContainsString('پیدا نشد', $this->sentTo($fake, 7300));
    }

    public function test_a_normal_credit_top_up_sets_no_fallback_flag(): void
    {
        $order = Order::create([
            'tenant_id' => $this->shop->id, 'bot_user_id' => $this->person->id, 'type' => 'topup', 'status' => 'pending',
            'amount' => 500_000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true, 'reseller_credit' => $this->reseller->id],
        ]);
        $this->confirmByCard($order);

        app(OrderService::class)->markPaid($order);

        $this->assertArrayNotHasKey('reseller_credit_fallback', $order->fresh()->meta);
    }

    public function test_a_forged_amount_button_is_refused(): void
    {
        $out = $this->tap($this->shop, 'rcreditamt:123');

        $this->assertStringContainsString('این مبلغ معتبر نیست', $out);
        $this->assertSame(0, Order::where('tenant_id', $this->shop->id)->count());
    }

    public function test_a_custom_amount_is_validated_and_cancel_returns_to_the_credit_menu(): void
    {
        $this->tap($this->shop, 'rcreditask');
        foreach (['۴۹٬۰۰۰', '1.5', 'abc'] as $bad) {
            $out = $this->say($this->shop, $bad);
            $this->assertStringContainsString('یک عدد بین', $out, $bad);
            $this->assertStringContainsString('۵۰,۰۰۰', $out, 'one digit style: Persian');
        }
        $this->assertSame(0, Order::where('tenant_id', $this->shop->id)->count());

        $out = $this->say($this->shop, '۵۰۰٬۰۰۰');
        $order = Order::where('tenant_id', $this->shop->id)->where('meta->reseller_credit', $this->reseller->id)->sole();
        $this->assertSame(500_000, (int) $order->amount);
        $this->assertStringContainsString("pay:{$order->id}:card", $out);

        $this->tap($this->shop, 'rcreditask');
        $this->assertStringContainsString('"callback_data":"rcreditamt:200000"', $this->tap($this->shop, 'cancel'), 'cancel returns to rcredit');
    }

    public function test_the_credit_menu_is_for_an_active_reseller_in_the_shops_own_bot_only(): void
    {
        $this->assertStringContainsString('نمایندگی فعالی برای شما پیدا نشد', $this->tap($this->sub, 'rcredit'));
        $this->assertStringContainsString('نمایندگی فعالی برای شما پیدا نشد', $this->tap($this->shop, 'rcredit', 8123));
        $this->assertStringNotContainsString('"callback_data":"rcreditamt:200000"', $this->tap($this->sub, 'rcredit'));
    }

    public function test_the_same_amount_twice_reuses_the_pending_order(): void
    {
        $this->tap($this->shop, 'rcreditamt:500000');
        $this->tap($this->shop, 'rcreditamt:500000');

        $this->assertSame(1, Order::where('tenant_id', $this->shop->id)->where('meta->reseller_credit', $this->reseller->id)->count());
    }

    /**
     * …but never one whose receipt is with a reviewer. Reused, the second transfer's receipt landed
     * on the order the first was about to settle, and once the first was approved the second found
     * nothing left to pay — the reseller's money, gone from the books.
     */
    public function test_a_credit_top_up_with_a_receipt_under_review_is_not_reused(): void
    {
        $this->tap($this->shop, 'rcreditamt:500000');
        $first = Order::where('tenant_id', $this->shop->id)->where('meta->reseller_credit', $this->reseller->id)->sole();
        Payment::create([
            'tenant_id' => $this->shop->id, 'order_id' => $first->id, 'rail' => 'card',
            'amount' => 500000, 'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'file-a',
        ]);

        $this->tap($this->shop, 'rcreditamt:500000');

        $this->assertSame(2, Order::where('tenant_id', $this->shop->id)->where('meta->reseller_credit', $this->reseller->id)->count());
    }

    public function test_a_credit_top_up_is_never_offered_the_instant_rails_and_a_forged_tap_is_refused(): void
    {
        $this->person->forceFill(['wallet_balance' => 900_000])->save();
        $out = $this->tap($this->shop, 'rcreditamt:500000');
        $order = Order::where('tenant_id', $this->shop->id)->where('meta->reseller_credit', $this->reseller->id)->sole();

        $this->assertStringContainsString("pay:{$order->id}:card", $out);
        $this->assertStringNotContainsString(':wallet', $out);
        $this->assertStringNotContainsString(':rcredit', $out);

        foreach (['wallet', 'rcredit'] as $rail) {
            $this->assertStringContainsString('نمی‌توان از کیف پول', $this->tap($this->shop, "pay:{$order->id}:{$rail}"), $rail);
        }
        $this->assertSame(900_000, (int) $this->person->fresh()->wallet_balance);
        $this->assertSame(100_000, (int) $this->reseller->fresh()->credit);
        $this->assertSame(0, Payment::where('order_id', $order->id)->count(), 'no payment row, no debit');
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_a_plain_wallet_top_up_refuses_the_wallet_rail_too(): void
    {
        $this->person->forceFill(['wallet_balance' => 900_000])->save();
        $order = Order::create([
            'tenant_id' => $this->shop->id, 'bot_user_id' => $this->person->id, 'type' => 'topup', 'status' => 'pending',
            'amount' => 100_000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true],
        ]);

        $this->assertStringContainsString('نمی‌توان از کیف پول', $this->tap($this->shop, "pay:{$order->id}:wallet"));
        $this->assertSame(900_000, (int) $this->person->fresh()->wallet_balance);
    }

    private function say(Tenant $tenant, string $text): string
    {
        return $this->send($tenant, ['message' => [
            'message_id' => random_int(2, 99999), 'date' => time(), 'text' => $text,
            'chat' => ['id' => self::RESELLER, 'type' => 'private'], 'from' => ['id' => self::RESELLER, 'is_bot' => false, 'first_name' => 'R'],
        ]]);
    }

    public function test_the_sub_bot_links_to_the_shops_bot_to_top_up(): void
    {
        $this->assertSame('https://t.me/rctshopbot?start=menu_reseller', ResellerCredit::topUpUrl($this->sub));
        $this->assertNull(ResellerCredit::topUpUrl($this->shop), 'the shop itself has nothing to link to');
        $this->assertStringContainsString('https://t.me/rctshopbot?start=menu_reseller', $this->tap($this->sub, 'rgrp:sales'));
    }
}
