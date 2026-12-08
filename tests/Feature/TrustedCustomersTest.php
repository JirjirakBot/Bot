<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\DiscountEntryScreen;
use App\Jobs\DeliverReceiptForReviewJob;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\WalletService;
use App\Support\CustomGateways;
use App\Support\PaymentKeyboard;
use App\Support\TrustedCustomers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «⭐ کاربر قابل اعتماد» — card-to-card and the personal gateways, each kept for trusted customers.
 *
 * The two properties that matter are the ones that cost money if they fail: an untrusted customer
 * neither SEES a restricted rail nor can PAY through it from an invoice already on their screen, and
 * the two rails are independent — restricting the personal gateway must not take the card away.
 */
class TrustedCustomersTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const BUYER = 5551;

    private const TOKEN = '123456:TRUST_TOKEN';

    private int $shops = 0;

    /** @return array{Tenant, BotUser, Order} */
    private function world(array $branding = []): array
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "trust{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => $n === 1 ? self::TOKEN : "1:T{$n}", 'bot_username' => "trustbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
            'switches' => ['bot' => true, 'sales' => true, 'payment_card' => true, 'payment_customgw' => true],
            'payment_config' => ['card' => ['number' => '6037991234567893', 'holder' => 'علی رضایی']],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Sara']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT',
        ]);

        return [$tenant, $user, $order];
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);
    }

    private function send(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function keyboardJson(Tenant $tenant, Order $order): string
    {
        return json_encode(PaymentKeyboard::forOrder($tenant->fresh(), $order->id, 'menu:main'), JSON_UNESCAPED_UNICODE);
    }

    // ── card-to-card ────────────────────────────────────────────────────

    public function test_everyone_sees_the_card_until_the_shop_restricts_it(): void
    {
        [$tenant, , $order] = $this->world();

        $this->assertStringContainsString("pay:{$order->id}:card", $this->keyboardJson($tenant, $order));
    }

    public function test_an_untrusted_customer_neither_sees_nor_can_pay_by_card_when_it_is_trusted_only(): void
    {
        [$tenant, , $order] = $this->world(['trusted_only_rails' => ['card']]);

        $this->assertStringNotContainsString("pay:{$order->id}:card", $this->keyboardJson($tenant, $order));

        // The old invoice button still on their phone is refused, and no payment is opened.
        $body = $this->tap($tenant->fresh(), "pay:{$order->id}:card", self::BUYER);

        $this->assertStringContainsString('در دسترس نیست', $body);
        $this->assertStringNotContainsString('6037991234567893', $body);
        $this->assertSame(0, Payment::where('order_id', $order->id)->count());
    }

    public function test_a_trusted_customer_sees_and_pays_by_card(): void
    {
        [$tenant, $user, $order] = $this->world(['trusted_only_rails' => ['card']]);
        TrustedCustomers::mark($user, true);

        $this->assertStringContainsString("pay:{$order->id}:card", $this->keyboardJson($tenant, $order));

        $body = $this->tap($tenant->fresh(), "pay:{$order->id}:card", self::BUYER);

        $this->assertStringContainsString('6037991234567893', $body);
        $this->assertSame('card', Payment::where('order_id', $order->id)->value('rail'));
    }

    public function test_trust_can_be_earned_automatically_after_n_confirmed_payments(): void
    {
        [$tenant, $user, $order] = $this->world(['trusted_only_rails' => ['card'], 'trust_after_n' => 1]);

        $this->assertFalse(TrustedCustomers::isTrusted($tenant, $user));

        $paid = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
        ]);
        $paid->payments()->create(['tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => 100000, 'currency' => 'IRT', 'status' => 'confirmed']);

        $this->assertTrue(TrustedCustomers::isTrusted($tenant, $user));
        $this->assertFalse($user->fresh()->is_trusted, 'automatic trust is computed, never written to the row');
        $this->assertStringContainsString("pay:{$order->id}:card", $this->keyboardJson($tenant, $order));
    }

    // ── the personal gateway, independently ─────────────────────────────

    public function test_restricting_the_personal_gateway_leaves_the_card_alone(): void
    {
        [$tenant, , $order] = $this->world(['trusted_only_rails' => ['customgw']]);
        $gw = CustomGateways::add($tenant, ['name' => 'Mine', 'pay_url' => 'https://mine.test/go']);

        $json = $this->keyboardJson($tenant, $order);

        $this->assertStringContainsString("pay:{$order->id}:card", $json);
        $this->assertStringNotContainsString("paycg:{$order->id}:{$gw}", $json);

        $body = $this->tap($tenant->fresh(), "paycg:{$order->id}:{$gw}", self::BUYER);

        $this->assertStringContainsString('در دسترس نیست', $body);
        $this->assertSame(0, Payment::where('order_id', $order->id)->count());
    }

    public function test_a_trusted_customer_gets_the_personal_gateway(): void
    {
        [$tenant, $user, $order] = $this->world(['trusted_only_rails' => ['customgw']]);
        $gw = CustomGateways::add($tenant, ['name' => 'Mine', 'pay_url' => 'https://mine.test/go']);
        TrustedCustomers::mark($user, true);

        $this->assertStringContainsString("paycg:{$order->id}:{$gw}", $this->keyboardJson($tenant, $order));
        $this->assertTrue(PaymentKeyboard::allowsRailFor($tenant->fresh(), $user->fresh(), 'customgw'));
    }

    public function test_the_trust_rule_does_not_replace_the_existing_online_gates(): void
    {
        // Trusted, but the shop also asks for 3 paid orders before any online rail: still hidden.
        [$tenant, $user] = $this->world(['trusted_only_rails' => ['customgw'], 'gateway_after_n' => 3]);
        TrustedCustomers::mark($user, true);

        $this->assertFalse(PaymentKeyboard::allowsRailFor($tenant, $user->fresh(), 'customgw'));
    }

    // ── the admin side ──────────────────────────────────────────────────

    public function test_an_admin_marks_and_unmarks_a_customer_from_their_page(): void
    {
        [$tenant, $user] = $this->world();

        $body = $this->tap($tenant, "austrust:{$user->id}");
        $this->assertTrue($user->fresh()->is_trusted);
        $this->assertStringContainsString('⭐', $body);

        $this->tap($tenant, "austrust:{$user->id}");
        $this->assertFalse($user->fresh()->is_trusted);
    }

    public function test_an_admin_cannot_mark_another_shops_customer(): void
    {
        [$tenant] = $this->world();
        [, $stranger] = $this->world();

        $this->tap($tenant, "austrust:{$stranger->id}");

        $this->assertFalse($stranger->fresh()->is_trusted);
    }

    public function test_a_customer_cannot_mark_themselves(): void
    {
        [$tenant, $user] = $this->world();

        $this->tap($tenant, "austrust:{$user->id}", self::BUYER);

        $this->assertFalse($user->fresh()->is_trusted);
    }

    public function test_the_user_page_shows_the_badge(): void
    {
        [$tenant, $user] = $this->world();
        TrustedCustomers::mark($user, true);

        $body = $this->tap($tenant, "auser:{$user->id}");

        $this->assertStringContainsString('کاربر قابل اعتماد', $body);
        $this->assertStringContainsString("austrust:{$user->id}", $body);
    }

    public function test_each_rail_is_switched_separately_from_the_settings_screen(): void
    {
        [$tenant] = $this->world();

        $this->tap($tenant, 'paytrustrail:card');
        $this->assertTrue(TrustedCustomers::restricts($tenant->fresh(), 'card'));
        $this->assertFalse(TrustedCustomers::restricts($tenant->fresh(), 'customgw'));

        $this->tap($tenant->fresh(), 'paytrustrail:customgw');
        $this->tap($tenant->fresh(), 'paytrustrail:card');
        $this->assertFalse(TrustedCustomers::restricts($tenant->fresh(), 'card'));
        $this->assertTrue(TrustedCustomers::restricts($tenant->fresh(), 'customgw'));
    }

    public function test_an_unknown_rail_cannot_be_restricted(): void
    {
        [$tenant] = $this->world();

        $this->tap($tenant, 'paytrustrail:wallet');

        $this->assertSame([], $tenant->fresh()->branding['trusted_only_rails'] ?? []);
    }

    public function test_the_automatic_threshold_is_asked_for_and_saved(): void
    {
        [$tenant] = $this->world();

        $this->tap($tenant, 'paytrustn');
        $this->send($tenant->fresh(), 'abc');
        $this->assertSame(0, TrustedCustomers::autoAfter($tenant->fresh()), 'a non-number is refused');

        $this->send($tenant->fresh(), '۳');
        $this->assertSame(3, TrustedCustomers::autoAfter($tenant->fresh()));
        $this->assertNull(BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first()?->meta['awaiting'] ?? null);
    }

    public function test_the_list_shows_trusted_customers_and_the_bin_removes_one(): void
    {
        [$tenant, $user] = $this->world();
        TrustedCustomers::mark($user, true);

        $body = $this->tap($tenant, 'paytrustlist');
        $this->assertStringContainsString("paytrustrmask:{$user->id}", $body);
        $this->assertStringContainsString('ausearch', $body, 'the list carries an add button');

        $this->tap($tenant, "paytrustrmask:{$user->id}");
        $this->assertTrue($user->fresh()->is_trusted, 'the bin asks first');

        $this->tap($tenant, "paytrustrmok:{$user->id}");
        $this->assertFalse($user->fresh()->is_trusted);
    }

    // ── the mini app is the same rule ───────────────────────────────────

    public function test_the_mini_app_does_not_hand_out_the_card_to_an_untrusted_customer(): void
    {
        [$tenant, $user] = $this->world(['trusted_only_rails' => ['card']]);

        $this->postJson("/app/{$tenant->slug}/api/topup", ['initData' => $this->initData($user), 'amount' => 500000])
            ->assertOk()
            ->assertJson(['redirect' => true]);
        $this->assertSame(0, Payment::where('tenant_id', $tenant->id)->where('rail', 'card')->count());

        TrustedCustomers::mark($user, true);
        $this->postJson("/app/{$tenant->slug}/api/topup", ['initData' => $this->initData($user), 'amount' => 500000])
            ->assertOk()
            ->assertJson(['card' => true]);
    }

    // ── reseller sub-bots ───────────────────────────────────────────────

    public function test_a_reseller_sub_bot_keeps_its_own_rule_and_its_own_trusted_customers(): void
    {
        // The card on a sub-bot's invoice is the reseller's (its own payment_config), so the rule
        // and the trust are the sub-bot's too — the parent's settings neither leak in nor out.
        [$parent, $parentUser] = $this->world(['trusted_only_rails' => ['card']]);
        TrustedCustomers::mark($parentUser, true);
        $sub = Tenant::create([
            'slug' => 'trustsub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'parent_tenant_id' => $parent->id,
            'currency' => 'IRT', 'bot_token' => '1:TSUB', 'bot_username' => 'trustsub',
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::ADMIN]],
            'switches' => ['bot' => true, 'sales' => true, 'payment_card' => true],
            'payment_config' => ['card' => ['number' => '6219861234567890', 'holder' => 'رضا']],
        ]);
        $subUser = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::BUYER, 'first_name' => 'Sara']);
        $order = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $subUser->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT',
        ]);

        $this->assertStringContainsString("pay:{$order->id}:card", $this->keyboardJson($sub, $order), "the parent's restriction is not the sub-bot's");

        TrustedCustomers::toggle($sub, 'card');
        $this->assertStringNotContainsString("pay:{$order->id}:card", $this->keyboardJson($sub, $order), "trusted in the parent's bot is not trusted here");

        TrustedCustomers::mark($subUser, true);
        $this->assertStringContainsString("pay:{$order->id}:card", $this->keyboardJson($sub, $order));
    }

    // ── a card invoice opened BEFORE the shop restricted card-to-card ───

    private function photo(Tenant $tenant, string $unique = 'U1', int $from = self::BUYER): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 3, 'date' => time(),
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Sara'],
            'photo' => [['file_id' => 'F-'.$unique, 'file_unique_id' => $unique, 'width' => 10, 'height' => 10]],
        ]]);
    }

    /** The customer opens a card invoice while the card is open to everybody. */
    private function openCardInvoice(Tenant $tenant, Order $order): Payment
    {
        $this->tap($tenant->fresh(), "pay:{$order->id}:card", self::BUYER);

        return Payment::where('order_id', $order->id)->where('rail', 'card')->sole();
    }

    public function test_a_receipt_for_an_invoice_opened_before_card_became_trusted_only_is_refused(): void
    {
        Bus::fake([DeliverReceiptForReviewJob::class]);
        [$tenant, $user, $order] = $this->world();
        $payment = $this->openCardInvoice($tenant, $order);
        $this->assertSame($payment->id, $user->fresh()->meta['awaiting_payment'] ?? null);

        // The shop now keeps card-to-card for trusted customers; this one is not.
        TrustedCustomers::toggle($tenant->fresh(), 'card');

        $body = $this->photo($tenant->fresh());

        $this->assertStringContainsString('کارت‌به‌کارت', $body);
        $this->assertStringContainsString('menu:support', $body, 'somebody who already paid has a way to a person');
        $this->assertStringContainsString("orderback:{$order->id}", $body, 'and a way to pay another way');
        $this->assertNull($payment->fresh()->receipt_path, 'the receipt is not filed');
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertNull($user->fresh()->meta['awaiting_payment'] ?? null, 'the marker stops hijacking their text');
        Bus::assertNotDispatched(DeliverReceiptForReviewJob::class);
    }

    /**
     * The money side of a refused receipt: nothing was taken, so nothing is stuck. The discount the
     * customer applied stays reserved on the still-pending order (reserved at apply time, released
     * only when the order dies), paying by another rail consumes that one reservation — not a second
     * — the wallet is charged once, and the abandoned card payment can no longer take a receipt.
     */
    public function test_a_refused_receipt_leaves_no_money_stuck_and_the_discount_is_spent_once_by_the_rail_that_pays(): void
    {
        Bus::fake([DeliverReceiptForReviewJob::class, ProvisionAccountJob::class]);
        [$tenant, $user, $order] = $this->world();
        $tenant->update(['switches' => array_merge($tenant->switches ?? [], ['payment_wallet' => true])]);
        $code = DiscountCode::create(['tenant_id' => $tenant->id, 'code' => 'OFF', 'type' => 'percent', 'value' => 20, 'is_active' => true, 'max_uses' => 1]);
        $this->assertTrue(app(DiscountEntryScreen::class)->autoApply($tenant, $user, $order, 'OFF'));
        $this->assertSame(200000, (int) $order->fresh()->amount);
        $reserved = fn () => DB::table('discount_code_redemptions')->where('discount_code_id', $code->id)->count();
        $this->assertSame(1, $reserved());

        $payment = $this->openCardInvoice($tenant, $order);
        $this->assertSame(200000, (int) $payment->amount, 'the card invoice asks the discounted price');
        TrustedCustomers::toggle($tenant->fresh(), 'card');
        $this->photo($tenant->fresh());

        // Refused: no money moved, the order is still payable, the reservation still its own.
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertNull($payment->fresh()->receipt_path);
        $this->assertSame(1, $reserved());
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);

        // Pays from the wallet instead — twice, a double tap.
        app(WalletService::class)->credit($user->fresh(), 250000, 'adjustment', 'opening balance');
        $this->tap($tenant->fresh(), "pay:{$order->id}:wallet", self::BUYER);
        $this->tap($tenant->fresh(), "pay:{$order->id}:wallet", self::BUYER);

        $this->assertContains($order->fresh()->status, Order::PAID_STATES);
        $this->assertSame(50000, (int) $user->fresh()->wallet_balance, 'charged once, at the discounted price');
        $this->assertSame(1, $reserved(), 'the one reservation became the redemption');
        $this->assertSame(1, (int) $code->fresh()->used_count);
        $this->assertSame(1, $order->payments()->where('status', 'confirmed')->count());

        // A late photo cannot be filed against the abandoned card payment of a paid order.
        TrustedCustomers::mark($user->fresh(), true);
        $this->photo($tenant->fresh(), 'U2');
        $this->assertNull($payment->fresh()->receipt_path);
        Bus::assertNotDispatched(DeliverReceiptForReviewJob::class);
    }

    public function test_a_trusted_customer_still_files_the_receipt_after_the_restriction(): void
    {
        Bus::fake([DeliverReceiptForReviewJob::class]);
        [$tenant, $user, $order] = $this->world();
        $payment = $this->openCardInvoice($tenant, $order);
        TrustedCustomers::toggle($tenant->fresh(), 'card');
        TrustedCustomers::mark($user->fresh(), true);

        $this->photo($tenant->fresh());

        $this->assertSame('F-U1', $payment->fresh()->receipt_path);
        Bus::assertDispatched(DeliverReceiptForReviewJob::class);
    }

    public function test_a_receipt_already_under_review_is_not_undone_by_the_restriction(): void
    {
        Bus::fake([DeliverReceiptForReviewJob::class]);
        [$tenant, $user, $order] = $this->world();
        $order->update(['type' => 'topup', 'meta' => ['wallet_topup' => true]]); // approvable without a panel
        $payment = $this->openCardInvoice($tenant, $order);
        $this->photo($tenant->fresh());
        $this->assertSame('F-U1', $payment->fresh()->receipt_path);

        TrustedCustomers::toggle($tenant->fresh(), 'card');

        // Still acceptable as far as the rule goes, and the admin can still approve it.
        $this->assertTrue(PaymentKeyboard::acceptsReceiptFor($tenant->fresh(), $user->fresh(), $payment->fresh()));
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $this->tap($tenant->fresh(), "approve:{$payment->id}");
        $this->assertSame('confirmed', $payment->fresh()->status);
    }

    public function test_a_customer_the_admin_hid_the_card_from_cannot_file_a_receipt_either(): void
    {
        Bus::fake([DeliverReceiptForReviewJob::class]);
        [$tenant, $user, $order] = $this->world();
        $payment = $this->openCardInvoice($tenant, $order);
        $user->refresh()->update(['meta' => array_merge($user->meta ?? [], ['hidden_rails' => ['card']])]);

        $this->photo($tenant->fresh());

        $this->assertNull($payment->fresh()->receipt_path);
    }

    public function test_the_mini_app_refuses_a_receipt_on_a_card_rail_that_became_trusted_only(): void
    {
        Storage::fake();
        Bus::fake([DeliverReceiptForReviewJob::class]);
        [$tenant, $user] = $this->world();

        $pending = $this->postJson("/app/{$tenant->slug}/api/topup", ['initData' => $this->initData($user), 'amount' => 500000])
            ->assertOk()->assertJson(['card' => true])->json('paymentId');

        TrustedCustomers::toggle($tenant->fresh(), 'card');

        $this->post("/app/{$tenant->slug}/api/receipt", [
            'initData' => $this->initData($user), 'payment' => $pending,
            'receipt' => UploadedFile::fake()->image('r.png', 20, 20),
        ], ['Accept' => 'application/json'])->assertStatus(403)->assertJsonStructure(['error']);

        $this->assertNull(Payment::find($pending)->receipt_path);

        // Trusted now: the same upload goes through.
        TrustedCustomers::mark($user->fresh(), true);
        $this->post("/app/{$tenant->slug}/api/receipt", [
            'initData' => $this->initData($user), 'payment' => $pending,
            'receipt' => UploadedFile::fake()->image('r.png', 20, 20),
        ], ['Accept' => 'application/json'])->assertOk()->assertJson(['ok' => true]);
        $this->assertNotNull(Payment::find($pending)->receipt_path);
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
}
