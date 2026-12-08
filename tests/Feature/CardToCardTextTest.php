<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Data\InvoiceData;
use App\Payments\Providers\CardToCardProvider;
use App\Support\BotText;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The card-to-card instructions, in the shop's own words.
 *
 * The seller wanted to change «لطفاً «دقیقاً» مبلغ زیر را به کارت زیر واریز کنید…», and it was
 * hard-coded in CardToCardProvider. It is a BotText now — `card_invoice`, `card_invoice_exact` and
 * the rounding warning `card_exact_note` — edited from «📝 متن‌های ربات» like every other sentence
 * the bot says, with the receipt hint under the invoice and the «رسید دریافت شد» acknowledgement
 * beside it.
 *
 * What must not move: the defaults are byte-for-byte what the provider printed before, the copy
 * buttons do not depend on the wording, the mini app shows the same text, and each shop (a
 * reseller's own bot included) reads only its own override.
 */
class CardToCardTextTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const BUYER = 5561;

    private const TOKEN = '123456:CARD_TEXT_TOKEN';

    private const CARD = '6037991234567893';

    private const HOLDER = 'علی رضایی';

    private int $shops = 0;

    /** @return array{0:Tenant,1:BotUser,2:Order} */
    private function world(array $texts = [], array $switches = [], array $attrs = []): array
    {
        $n = ++$this->shops;
        $tenant = Tenant::create(array_merge([
            'slug' => "cardtxt{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => $n === 1 ? self::TOKEN : "1:C{$n}", 'bot_username' => "cardbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'texts' => $texts],
            'switches' => array_merge(['bot' => true, 'sales' => true, 'payment_card' => true], $switches),
            'payment_config' => ['card' => ['number' => self::CARD, 'holder' => self::HOLDER]],
        ], $attrs));
        $user = TenantContext::for($tenant, fn () => BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Sara']));
        $order = TenantContext::for($tenant, fn () => Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT',
        ]));

        return [$tenant, $user, $order];
    }

    private function invoice(Tenant $tenant, Order $order): InvoiceData
    {
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending',
        ]);

        return (new CardToCardProvider)->createInvoice($payment->fresh());
    }

    // ── the defaults are what the shop said before ──────────────────────

    public function test_the_default_plain_invoice_is_exactly_the_old_text(): void
    {
        [$tenant, , $order] = $this->world();

        $invoice = $this->invoice($tenant, $order);

        $this->assertSame(
            "مبلغ 250,000 تومان را به کارت زیر واریز و سپس رسید را ارسال کنید:\n\n💳 ".self::CARD."\n👤 ".self::HOLDER,
            $invoice->instructions,
        );
        $this->assertSame(self::CARD, $invoice->copyValue);
    }

    /**
     * In RIAL first, with the Toman beside it — and the copy is the Rial figure. «کپی مبلغ دقیق» used
     * to copy Toman, the bank app asks for Rial, and customers paid a tenth of the invoice.
     */
    public function test_the_default_exact_amount_invoice_leads_with_rial_and_copies_rial(): void
    {
        [$tenant, , $order] = $this->world([], ['card_exact_amount' => true]);

        $invoice = $this->invoice($tenant, $order);
        $exact = number_format($invoice->amount);
        $rial = number_format($invoice->amount * 10);

        $this->assertSame(
            "لطفاً «دقیقاً» مبلغ زیر را به کارت زیر واریز کنید و سپس رسید را بفرستید:\n\n"
            ."💰 مبلغ دقیق: {$rial} ریال\n"
            ."({$exact} تومان)\n"
            .'💳 '.self::CARD."\n"
            .'👤 '.self::HOLDER."\n\n"
            .'⚠️ مبلغ را رَند نکنید — همین عدد دقیق باعث می‌شود پرداخت شما سریع‌تر شناسایی و تأیید شود.',
            $invoice->instructions,
        );
        $this->assertSame((string) ($invoice->amount * 10), $invoice->copyValue, 'what the bank app asks for');
        $this->assertSame('📋 کپی مبلغ دقیق به ریال: '.$rial, $invoice->copyLabel, 'the button names the unit');
        $this->assertSame(['💳 کپی شماره کارت' => self::CARD], $invoice->copies);
    }

    // ── the seller's own wording ────────────────────────────────────────

    public function test_a_sellers_wording_fills_in_amount_card_and_holder(): void
    {
        [$tenant, , $order] = $this->world(['card_invoice' => 'لطفاً {amount} تومان به {card} به نام {holder} بزنید.']);

        $invoice = $this->invoice($tenant, $order);

        $this->assertSame('لطفاً 250,000 تومان به '.self::CARD.' به نام '.self::HOLDER.' بزنید.', $invoice->instructions);
        $this->assertSame(self::CARD, $invoice->copyValue, 'the copy button does not depend on the wording');
    }

    public function test_price_toman_is_an_alias_of_the_toman_amount(): void
    {
        [$tenant, , $order] = $this->world(['card_invoice' => '{price_toman} تومان / {amount} تومان']);

        $this->assertSame('250,000 تومان / 250,000 تومان', $this->invoice($tenant, $order)->instructions);
    }

    public function test_the_exact_note_appears_only_when_exact_amount_is_on(): void
    {
        $texts = [
            'card_invoice' => "واریز {amount}\n{exact_note}",
            'card_invoice_exact' => "واریز دقیق {amount}\n{exact_note}",
            'card_exact_note' => 'دقیقاً {amount} — رند نکنید',
        ];

        [$plainShop, , $plainOrder] = $this->world($texts);
        $this->assertSame('واریز 250,000', $this->invoice($plainShop, $plainOrder)->instructions, 'no dangling note, no trailing blank line');

        [$exactShop, , $exactOrder] = $this->world($texts, ['card_exact_amount' => true]);
        $invoice = $this->invoice($exactShop, $exactOrder);
        $exact = number_format($invoice->amount);
        $rial = number_format($invoice->amount * 10);
        $this->assertSame("واریز دقیق {$exact}\nدقیقاً {$exact} — رند نکنید\n\n🏦 به ریال (برای اپ بانک): {$rial} ریال", $invoice->instructions, 'the note can carry the amount too; a wording without {amount_rial} still gets the Rial line');

        // A seller who places {amount_rial} themselves gets it there, and no second line.
        [$ownShop, , $ownOrder] = $this->world(['card_invoice_exact' => 'بزنید {amount_rial} ریال'], ['card_exact_amount' => true]);
        $own = $this->invoice($ownShop, $ownOrder);
        $this->assertSame('بزنید '.number_format($own->amount * 10).' ریال', $own->instructions);
    }

    public function test_one_shops_wording_never_reaches_another(): void
    {
        [$mine, , $myOrder] = $this->world(['card_invoice' => 'متن من {card}']);
        [$theirs, , $theirOrder] = $this->world();

        $this->assertSame('متن من '.self::CARD, $this->invoice($mine, $myOrder)->instructions);
        $this->assertStringStartsWith('مبلغ 250,000', $this->invoice($theirs, $theirOrder)->instructions);
    }

    // ── the bot's invoice ───────────────────────────────────────────────

    public function test_the_bot_invoice_shows_the_wording_and_keeps_both_copy_buttons(): void
    {
        [$tenant, , $order] = $this->world([
            'card_invoice_exact' => 'به {card} دقیقاً {amount} بزنید',
            'card_receipt_hint' => '📷 رسید را اینجا بفرستید',
        ], ['card_exact_amount' => true]);

        $body = $this->tap($tenant, "pay:{$order->id}:card", self::BUYER);

        $this->assertStringContainsString('به '.self::CARD.' دقیقاً', $body);
        $this->assertStringContainsString('📷 رسید را اینجا بفرستید', $body);
        $this->assertStringNotContainsString('📸 پس از واریز', $body);
        $this->assertStringContainsString('"copy_text":{"text":"'.self::CARD.'"}', $body, 'card number copy button');
        $payable = (int) Payment::where('order_id', $order->id)->value('expected_amount');
        $this->assertStringContainsString('"copy_text":{"text":"'.($payable * 10).'"}', $body, 'exact amount copy button, in Rial');
    }

    public function test_a_resellers_own_bot_reads_its_own_wording_not_the_parents(): void
    {
        [$parent] = $this->world(['card_invoice' => 'متن فروشنده {card}']);
        [$child, , $order] = $this->world(['card_invoice' => 'متن نماینده {card}'], [], [
            'type' => 'reseller', 'parent_tenant_id' => $parent->id,
        ]);

        $body = $this->tap($child, "pay:{$order->id}:card", self::BUYER);

        $this->assertStringContainsString('متن نماینده '.self::CARD, $body);
        $this->assertStringNotContainsString('متن فروشنده', $body);
    }

    // ── the mini app shows the same text ────────────────────────────────

    public function test_the_mini_app_top_up_uses_the_same_wording_without_telegram_markup(): void
    {
        [$tenant, $user] = $this->world([
            'card_invoice' => '<tg-emoji emoji-id="5368324170671202286">💳</tg-emoji> واریز {amount} به {holder}',
        ]);

        $json = $this->postJson("/app/{$tenant->slug}/api/topup", ['initData' => $this->initData($user), 'amount' => 500000])
            ->assertOk()
            ->assertJson(['card' => true])
            ->json();

        $this->assertSame('💳 واریز 500,000 به '.self::HOLDER, $json['instructions']);
        $this->assertStringNotContainsString('tg-emoji', $json['instructions']);
        $this->assertSame(self::CARD, $json['cardNumber'], 'the copy button no longer has to find the card in the text');
    }

    // ── the receipt acknowledgement ─────────────────────────────────────

    public function test_the_receipt_acknowledgement_is_the_sellers_wording(): void
    {
        Queue::fake();
        [$tenant, $user, $order] = $this->world(['receipt_received' => '🙏 رسید رسید؛ منتظر تأیید باشید.']);
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
        ]);
        $user->update(['meta' => ['awaiting_payment' => $payment->id]]);

        $out = $this->pipeline($tenant, ['message' => [
            'message_id' => 7, 'date' => 1000,
            'chat' => ['id' => self::BUYER, 'type' => 'private'],
            'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'C'],
            'photo' => [['file_id' => 'RCPT', 'file_unique_id' => 'r1', 'width' => 800, 'height' => 600]],
        ]]);

        $this->assertStringContainsString('🙏 رسید رسید؛ منتظر تأیید باشید.', $out);
        $this->assertStringNotContainsString('رسید شما دریافت شد', $out);
        $this->assertStringContainsString('پس از تأیید پرداخت', $out, 'the computed outcome line is still appended');
    }

    // ── the admin edits them like every other text ──────────────────────

    public function test_the_admin_finds_edits_and_resets_the_card_text(): void
    {
        [$tenant] = $this->world();

        $list = $this->tap($tenant, 'admin:texts');
        foreach (['card_invoice', 'card_invoice_exact', 'card_exact_note', 'card_receipt_hint', 'receipt_received'] as $key) {
            $this->assertStringContainsString("txtedit:bot:{$key}", $list, $key);
        }

        $detail = $this->tap($tenant, 'txtedit:bot:card_invoice_exact');
        $this->assertStringContainsString('{exact_note}', $detail, 'the default shows where the placeholders go');

        $this->tap($tenant, 'txtset:bot:card_invoice');
        $this->send($tenant, 'کارت {card} — {amount} تومان');
        $this->assertSame('کارت {card} — {amount} تومان', $tenant->fresh()->branding['texts']['card_invoice']);

        $this->tap($tenant->fresh(), 'txtdef:bot:card_invoice');
        $this->assertFalse(BotText::isOverridden($tenant->fresh(), 'card_invoice'));
    }

    public function test_cancelling_the_edit_keeps_the_old_text(): void
    {
        [$tenant] = $this->world(['card_invoice' => 'قبلی {card}']);

        $this->tap($tenant, 'txtset:bot:card_invoice');
        $this->tap($tenant->fresh(), 'cancel');
        $this->send($tenant->fresh(), 'متن جدید');

        $this->assertSame('قبلی {card}', $tenant->fresh()->branding['texts']['card_invoice']);
    }

    public function test_a_customer_cannot_edit_the_card_text(): void
    {
        [$tenant] = $this->world();

        $this->tap($tenant, 'txtset:bot:card_invoice', self::BUYER);
        $this->send($tenant, 'متن مهاجم {card}', self::BUYER);

        $this->assertFalse(BotText::isOverridden($tenant->fresh(), 'card_invoice'));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->pipeline($tenant, ['callback_query' => [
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
        return $this->pipeline($tenant, ['message' => [
            'message_id' => random_int(2, 9999), 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'text' => $text,
        ]]);
    }

    /** One update through the whole pipeline, middleware included, scoped to its tenant as production is. */
    private function pipeline(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $update = $hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class);
        TenantContext::for($tenant, fn () => $bot->processUpdate($update));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function initData(BotUser $user): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAct',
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
