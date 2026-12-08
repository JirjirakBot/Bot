<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\CancelRouter;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Providers\CardToCardProvider;
use App\Support\BankCards;
use App\Support\PaymentKeyboard;
use App\Support\PaymentRails;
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
 * Pausing a bank card instead of deleting it, and the card list redesigned so the number is legible.
 *
 * «به جای حذف شماره کارت هروقت خواستیم بتونیم غیرفعالش کنیم. همچنین دیزاین این صفحه باید بهتر بشه
 * الان شماره کارت مشخص نیست». A card the bank blocked for a day used to have only one remedy — 🗑 —
 * which threw away its holder and group. A paused card stays, is not offered to the next customer,
 * and every invoice already issued against it is still reviewed and approved as before.
 *
 * And the list: number, audience and 🗑 shared one row, so the number was cut to «50…». The cards are
 * now written out in the message, one wide button per card opens its own screen.
 */
class CardPauseTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const BUYER = 5561;

    private const A = '6037991122334455';

    private const B = '6219861012345673';

    private const C = '5022291012345672';

    private int $shops = 0;

    /** @param  list<array<string,mixed>>  $cards */
    private function shop(array $cards = [], array $switches = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "pause{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:P{$n}", 'bot_username' => "pausebot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => array_merge(['bot' => true, 'sales' => true, 'payment_card' => true], $switches),
            'payment_config' => ['card' => ['cards' => $cards]],
        ]);
        TenantContext::for($tenant, fn () => BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']));

        return $tenant;
    }

    private function card(string $number, string $holder = 'علی رضایی', array $extra = []): array
    {
        return array_merge(['number' => $number, 'holder' => $holder], $extra);
    }

    /** @return list<array<string,mixed>> */
    private function cards(Tenant $tenant): array
    {
        return array_values($tenant->fresh()->payment_config['card']['cards'] ?? []);
    }

    /** The reference the card at this position carries right now — what its buttons were drawn with. */
    private function ref(Tenant $tenant, int $index): string
    {
        return BankCards::ref($index, BankCards::of($tenant->fresh())[$index]);
    }

    private function buyer(Tenant $tenant): BotUser
    {
        return TenantContext::for($tenant, fn () => BotUser::firstOrCreate(
            ['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER],
            ['first_name' => 'Sara'],
        ));
    }

    private function order(Tenant $tenant): Order
    {
        $buyer = $this->buyer($tenant);

        return TenantContext::for($tenant, fn () => Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT',
        ]));
    }

    private function invoice(Tenant $tenant): Payment
    {
        $order = $this->order($tenant);
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending',
        ]);
        (new CardToCardProvider)->createInvoice($payment->fresh());

        return $payment->fresh();
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->bodies($this->pipeline($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]));
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->bodies($this->pipeline($tenant, ['message' => [
            'message_id' => random_int(2, 9999), 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]));
    }

    /** One update through the whole pipeline, middleware included, scoped to its tenant as production is. */
    private function pipeline(Tenant $tenant, array $payload): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $update = $hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class);
        TenantContext::for($tenant, fn () => $bot->processUpdate($update));

        return array_values(array_filter($bot->getRequestHistory(), fn ($r) => isset($r['request'])));
    }

    private function bodies(array $history): string
    {
        return implode("\n", array_map(fn ($r) => json_encode(TelegramRequests::decodeOf($r), JSON_UNESCAPED_UNICODE), $history));
    }

    /** The screen an admin tap drew: its text and its keyboard rows. */
    private function screen(Tenant $tenant, string $data): array
    {
        foreach ($this->pipeline($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]) as $r) {
            $fields = TelegramRequests::decodeOf($r);
            if (isset($fields['text'])) {
                $markup = $fields['reply_markup'] ?? [];

                return [(string) $fields['text'], is_array($markup) ? ($markup['inline_keyboard'] ?? []) : (json_decode((string) $markup, true)['inline_keyboard'] ?? [])];
            }
        }
        $this->fail("no screen was drawn for {$data}");
    }

    // ── the new list ────────────────────────────────────────────────────

    public function test_the_list_writes_every_full_number_in_groups_with_holder_audience_and_state(): void
    {
        $tenant = $this->shop([$this->card(self::A, 'علی رضایی'), $this->card(self::B, 'مریم', ['active' => false])]);

        [$text, $rows] = $this->screen($tenant, 'admin:paycard');

        $this->assertStringContainsString('6037 9911 2233 4455', $text, 'the whole number, in the groups printed on the card');
        $this->assertStringContainsString('6219 8610 1234 5673', $text);
        $this->assertStringContainsString('علی رضایی', $text);
        $this->assertStringContainsString('🌐 همه', $text);
        $this->assertMatchesRegularExpression('/۱\) 🟢/u', $text);
        $this->assertMatchesRegularExpression('/۲\) ⚪️/u', $text);
        $this->assertStringContainsString('غیرفعال', $text);

        // One wide button per card, nothing beside it.
        $cardRows = array_values(array_filter($rows, fn ($row) => str_starts_with((string) ($row[0]['callback_data'] ?? ''), 'cardview:')));
        $this->assertCount(2, $cardRows);
        foreach ($cardRows as $row) {
            $this->assertCount(1, $row, 'a card row is a single button');
        }
        $this->assertSame('cardview:'.$this->ref($tenant, 0), $cardRows[0][0]['callback_data']);
        $this->assertStringContainsString('6037 … 4455', $cardRows[0][0]['text']);
        $this->assertStringContainsString('🟢', $cardRows[0][0]['text']);
        $this->assertStringContainsString('⚪️', $cardRows[1][0]['text']);

        $flat = json_encode($rows, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('"callback_data":"cardadd"', $flat, 'the add button is still there');
        $this->assertStringNotContainsString('carddelask:', $flat, 'delete moved onto the card screen');
    }

    public function test_an_empty_list_still_offers_add(): void
    {
        [$text, $rows] = $this->screen($this->shop(), 'admin:paycard');

        $this->assertStringContainsString('کارتی ثبت نشده است', $text);
        $this->assertStringContainsString('"callback_data":"cardadd"', json_encode($rows));
    }

    public function test_the_card_screen_holds_every_action(): void
    {
        $tenant = $this->shop([$this->card(self::A), $this->card(self::B, 'مریم')]);
        $ref = $this->ref($tenant, 1);

        [$text, $rows] = $this->screen($tenant, "cardview:{$ref}");

        $this->assertStringContainsString('6219 8610 1234 5673', $text);
        $this->assertStringContainsString('<code>'.self::B.'</code>', $text, 'a copyable raw number');
        $this->assertStringContainsString('مریم', $text);
        $flat = json_encode($rows, JSON_UNESCAPED_UNICODE);
        foreach (["cardoff:{$ref}", "cardgrp:{$ref}", "cardhold:{$ref}", "carddelask:{$ref}", 'admin:paycard'] as $cb) {
            $this->assertStringContainsString('"callback_data":"'.$cb.'"', $flat, $cb);
        }
        $this->assertStringContainsString('⏸ غیرفعال کردن', $flat);
    }

    // ── pausing and resuming ────────────────────────────────────────────

    public function test_a_card_can_be_paused_and_resumed_keeping_its_holder_and_group(): void
    {
        $tenant = $this->shop([$this->card(self::A), $this->card(self::B, 'مریم', ['group_id' => 77])]);

        $this->tap($tenant, 'cardoff:'.$this->ref($tenant, 1));
        $paused = $this->cards($tenant)[1];
        $this->assertFalse($paused['active']);
        $this->assertSame('مریم', $paused['holder']);
        $this->assertSame(77, $paused['group_id']);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action' => 'card.disabled']);

        [, $rows] = $this->screen($tenant->fresh(), 'cardview:'.$this->ref($tenant, 1));
        $this->assertStringContainsString('"callback_data":"cardon:'.$this->ref($tenant, 1).'"', json_encode($rows));

        $this->tap($tenant->fresh(), 'cardon:'.$this->ref($tenant, 1));
        $this->assertTrue(BankCards::isActive($this->cards($tenant)[1]));
        $this->assertArrayNotHasKey('active', $this->cards($tenant)[1], 'active is the absent-key default');
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action' => 'card.enabled']);
    }

    public function test_a_stale_double_tap_does_not_flip_the_card_back(): void
    {
        $tenant = $this->shop([$this->card(self::A), $this->card(self::B)]);

        $this->tap($tenant, 'cardoff:'.$this->ref($tenant, 0));
        $this->tap($tenant->fresh(), 'cardoff:'.$this->ref($tenant, 0));

        $this->assertFalse(BankCards::isActive($this->cards($tenant)[0]), 'the direction is in the button');
    }

    // ── the last active card ────────────────────────────────────────────

    public function test_pausing_the_last_active_card_warns_first_and_only_then_pauses(): void
    {
        $tenant = $this->shop([$this->card(self::A), $this->card(self::B, 'مریم', ['active' => false])]);
        $ref = $this->ref($tenant, 0);

        $ask = $this->tap($tenant, "cardoff:{$ref}");

        $this->assertStringContainsString('آخرین کارت فعال', $ask);
        $this->assertStringContainsString("cardoffok:{$ref}", $ask);
        $this->assertTrue(BankCards::isActive($this->cards($tenant)[0]), 'the warning alone changes nothing');

        $this->tap($tenant->fresh(), "cardoffok:{$ref}");
        $this->assertFalse(BankCards::isActive($this->cards($tenant)[0]));

        [$text] = $this->screen($tenant->fresh(), 'admin:paycard');
        $this->assertStringContainsString('هیچ کارت فعالی ندارید', $text, 'and the list keeps saying so');
    }

    public function test_pausing_one_of_several_active_cards_needs_no_warning(): void
    {
        $tenant = $this->shop([$this->card(self::A), $this->card(self::B)]);

        $out = $this->tap($tenant, 'cardoff:'.$this->ref($tenant, 0));

        $this->assertStringNotContainsString('آخرین کارت فعال', $out);
        $this->assertFalse(BankCards::isActive($this->cards($tenant)[0]));
    }

    public function test_with_card_to_card_switched_off_the_last_card_pauses_without_a_warning(): void
    {
        $tenant = $this->shop([$this->card(self::A)], ['payment_card' => false]);

        $out = $this->tap($tenant, 'cardoff:'.$this->ref($tenant, 0));

        $this->assertStringNotContainsString('آخرین کارت فعال', $out);
        $this->assertFalse(BankCards::isActive($this->cards($tenant)[0]));
    }

    public function test_paused_cards_mark_the_rail_as_on_but_unconfigured(): void
    {
        $tenant = $this->shop([$this->card(self::A, 'x', ['active' => false])]);

        $this->assertFalse(PaymentRails::configured($tenant, 'card'));
        $this->assertContains('card', PaymentRails::onButUnconfigured($tenant));
    }

    // ── what customers are shown ────────────────────────────────────────

    public function test_a_paused_card_is_never_picked_for_an_invoice(): void
    {
        $tenant = $this->shop([$this->card(self::A, 'x', ['active' => false]), $this->card(self::B, 'مریم'), $this->card(self::C, 'y', ['active' => false])]);

        for ($i = 0; $i < 25; $i++) {
            $this->assertSame(self::B, BankCards::pickFor($tenant, null)['number']);
        }
        $this->assertSame(self::B, $this->invoice($tenant)->payload['card_number'], 'the invoice prints the active card');
    }

    public function test_a_group_whose_own_card_is_paused_pays_into_the_general_card(): void
    {
        $tenant = $this->shop([$this->card(self::A, 'general'), $this->card(self::B, 'group', ['group_id' => 5, 'active' => false])]);
        $buyer = $this->buyer($tenant);
        $buyer->forceFill(['group_id' => 5]);

        $this->assertSame([self::A], array_column(BankCards::forBuyer($tenant, $buyer), 'number'));
    }

    public function test_with_every_card_paused_checkout_does_not_offer_card_to_card(): void
    {
        $tenant = $this->shop([$this->card(self::A, 'x', ['active' => false])]);
        $order = $this->order($tenant);

        $keyboard = json_encode(TenantContext::for($tenant, fn () => PaymentKeyboard::forOrder($tenant, $order->id, 'menu:buy')), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString("pay:{$order->id}:card", $keyboard);

        // …and a card button already sitting in the chat is refused rather than printing a card.
        $out = $this->tap($tenant, "pay:{$order->id}:card", self::BUYER);
        $this->assertStringNotContainsString(self::A, $out);
        $this->assertSame(0, Payment::where('order_id', $order->id)->count(), 'no invoice was opened');
    }

    /**
     * Every card paused and nothing else to pay with: the invoice used to arrive with a discount
     * button and no word about why. It now says so, and points at support.
     */
    public function test_an_invoice_with_no_way_to_pay_says_so_instead_of_showing_nothing(): void
    {
        $tenant = $this->shop([$this->card(self::A, 'x', ['active' => false])], ['payment_wallet' => false, 'payment_stars' => false]);
        $order = $this->order($tenant);

        $keyboard = json_encode(TenantContext::for($tenant, fn () => PaymentKeyboard::forOrder($tenant, $order->id, 'menu:buy')), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('روش پرداختی فعال نیست', $keyboard);
        $this->assertStringContainsString('menu:support', $keyboard);

        // …and not while a rail exists: one active card is a way to pay.
        $live = $this->shop([$this->card(self::A, 'x')], ['payment_wallet' => false, 'payment_stars' => false]);
        $liveOrder = $this->order($live);
        $keyboard = json_encode(TenantContext::for($live, fn () => PaymentKeyboard::forOrder($live, $liveOrder->id, 'menu:buy')), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('روش پرداختی فعال نیست', $keyboard);
    }

    public function test_with_an_active_card_checkout_offers_it_and_prints_only_that_card(): void
    {
        $tenant = $this->shop([$this->card(self::A, 'x', ['active' => false]), $this->card(self::B, 'مریم')]);
        $order = $this->order($tenant);

        $keyboard = json_encode(TenantContext::for($tenant, fn () => PaymentKeyboard::forOrder($tenant, $order->id, 'menu:buy')), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString("pay:{$order->id}:card", $keyboard);

        $out = $this->tap($tenant, "pay:{$order->id}:card", self::BUYER);
        $this->assertStringContainsString(self::B, $out);
        $this->assertStringNotContainsString(self::A, $out);
    }

    public function test_the_provider_refuses_rather_than_printing_a_placeholder_card(): void
    {
        $tenant = $this->shop([$this->card(self::A, 'x', ['active' => false])]);

        $this->expectException(\RuntimeException::class);
        $this->invoice($tenant);
    }

    // ── in-flight payments on a card that is then paused ────────────────

    public function test_a_receipt_issued_before_the_pause_is_still_accepted_and_approved(): void
    {
        Queue::fake();
        $tenant = $this->shop([$this->card(self::A)]);
        $payment = $this->invoice($tenant);
        $this->assertSame(self::A, $payment->payload['card_number']);

        // The seller pauses the card while the customer is still transferring.
        $this->tap($tenant, 'cardoffok:'.$this->ref($tenant, 0));
        $tenant = $tenant->fresh();
        $this->assertSame([], BankCards::active($tenant));

        $buyer = $this->buyer($tenant);
        $this->assertTrue(PaymentKeyboard::acceptsReceiptFor($tenant, $buyer, $payment), 'the receipt can still be filed');

        $buyer->update(['meta' => ['awaiting_payment' => $payment->id]]);
        $this->pipeline($tenant, ['message' => [
            'message_id' => 7, 'date' => 1000,
            'chat' => ['id' => self::BUYER, 'type' => 'private'],
            'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'C'],
            'photo' => [['file_id' => 'RCPT', 'file_unique_id' => 'r1', 'width' => 800, 'height' => 600]],
        ]]);
        $this->assertNotSame('', trim((string) $payment->fresh()->receipt_path), 'the receipt was recorded');

        $body = $this->tap($tenant, "approve:{$payment->id}");
        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertStringContainsString(substr(self::A, 0, 4), $body, 'the admin still sees which card it went to');
    }

    // ── delete, now behind the card screen ──────────────────────────────

    public function test_delete_asks_first_offers_pausing_instead_and_then_deletes(): void
    {
        $tenant = $this->shop([$this->card(self::A), $this->card(self::B, 'مریم')]);
        $ref = $this->ref($tenant, 1);

        $ask = $this->tap($tenant, "carddelask:{$ref}");
        $this->assertStringContainsString('6219 8610 1234 5673', $ask);
        $this->assertStringContainsString("carddel:{$ref}", $ask);
        $this->assertStringContainsString("cardoff:{$ref}", $ask, 'pausing is offered as the gentler choice');
        $this->assertCount(2, $this->cards($tenant), 'the ask alone changes nothing');

        $this->tap($tenant->fresh(), "carddel:{$ref}");
        $this->assertSame([self::A], array_column($this->cards($tenant), 'number'));
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action' => 'card.deleted']);
    }

    public function test_a_stale_button_never_acts_on_the_card_that_slid_into_its_place(): void
    {
        $tenant = $this->shop([$this->card(self::A), $this->card(self::B), $this->card(self::C)]);
        $staleForB = $this->ref($tenant, 1);

        // Another admin deletes the first card; B is now index 0 and C index 1.
        $this->tap($tenant, 'carddel:'.$this->ref($tenant, 0));

        $this->tap($tenant->fresh(), "carddel:{$staleForB}");
        $this->tap($tenant->fresh(), "cardoff:{$staleForB}");

        $this->assertSame([self::B, self::C], array_column($this->cards($tenant), 'number'), 'C was not deleted in B\'s place');
        $this->assertTrue(BankCards::isActive($this->cards($tenant)[1]), 'nor paused');
    }

    // ── editing the holder ──────────────────────────────────────────────

    public function test_the_holder_can_be_renamed_and_cancel_returns_to_the_card(): void
    {
        $tenant = $this->shop([$this->card(self::A, 'قدیمی')]);
        $ref = $this->ref($tenant, 0);

        $this->tap($tenant, "cardhold:{$ref}");
        $this->assertSame("cardholdedit:{$ref}", BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first()->meta['awaiting']);
        $this->type($tenant, '   ');
        $this->assertSame('قدیمی', $this->cards($tenant)[0]['holder'], 'an empty name is refused');

        $this->type($tenant, 'علی رضایی');
        $this->assertSame('علی رضایی', $this->cards($tenant)[0]['holder']);

        $this->assertSame("cardview:{$ref}", app(CancelRouter::class)->destination("cardholdedit:{$ref}", true));
        $this->assertTrue(app(CancelRouter::class)->handles("cardview:{$ref}"));
    }

    // ── who may do any of this ──────────────────────────────────────────

    public function test_a_customer_cannot_pause_resume_rename_or_delete(): void
    {
        $tenant = $this->shop([$this->card(self::A), $this->card(self::B, 'y', ['active' => false])]);
        $this->buyer($tenant);

        $this->tap($tenant, 'cardoff:'.$this->ref($tenant, 0), self::BUYER);
        $this->tap($tenant, 'cardoffok:'.$this->ref($tenant, 0), self::BUYER);
        $this->tap($tenant, 'cardon:'.$this->ref($tenant, 1), self::BUYER);
        $this->tap($tenant, 'carddel:'.$this->ref($tenant, 0), self::BUYER);
        $view = $this->tap($tenant, 'cardview:'.$this->ref($tenant, 0), self::BUYER);

        $cards = $this->cards($tenant);
        $this->assertCount(2, $cards);
        $this->assertTrue(BankCards::isActive($cards[0]));
        $this->assertFalse(BankCards::isActive($cards[1]));
        $this->assertStringNotContainsString(self::A, $view, 'the card screen is not shown to a customer');
    }

    public function test_another_shops_admin_and_forged_references_change_nothing(): void
    {
        $mine = $this->shop([$this->card(self::A)]);
        $theirs = $this->shop([$this->card(self::B)]);

        // Their admin replays a reference to MY card on their own bot: it resolves against their
        // list, where index 0 is a different card, so it is refused.
        $this->tap($theirs, 'cardoff:'.$this->ref($mine, 0));
        $this->tap($theirs, 'carddel:'.$this->ref($mine, 0));
        foreach (['cardoff:9-1234', 'cardoff:abc', 'cardoff:-1', 'carddel:0-0000', 'cardon:5', 'cardview:'] as $forged) {
            $this->tap($theirs, $forged);
        }

        $this->assertSame([self::A], array_column($this->cards($mine), 'number'));
        $this->assertTrue(BankCards::isActive($this->cards($mine)[0]));
        $this->assertSame([self::B], array_column($this->cards($theirs), 'number'));
        $this->assertTrue(BankCards::isActive($this->cards($theirs)[0]));
    }

    // ── the helpers ─────────────────────────────────────────────────────

    public function test_resolve_reads_bare_indexes_only_where_asked_and_rejects_mismatched_references(): void
    {
        $tenant = $this->shop([$this->card(self::A), $this->card(self::B)]);
        $ref = BankCards::ref(1, BankCards::of($tenant)[1]);

        $this->assertMatchesRegularExpression('/^1-5673\d{4}$/', $ref, 'index, last four, check');
        $this->assertSame(1, BankCards::resolve($tenant, $ref)[0]);
        $this->assertSame(1, BankCards::resolve($tenant, '1', bareIndex: true)[0], 'older buttons with a bare index still open the card');
        $this->assertNull(BankCards::resolve($tenant, '1'), '…but never act on it');
        $this->assertNull(BankCards::resolve($tenant, '1-5673'), 'last four alone is not a reference');
        $this->assertNull(BankCards::resolve($tenant, '1-44550000'));
        $this->assertNull(BankCards::resolve($tenant, '2', bareIndex: true));
        $this->assertNull(BankCards::resolve($tenant, 'x-1'));
        $this->assertSame("\u{2066}6037 9911 2233 4455\u{2069}", BankCards::format(self::A));
    }

    // ── the audit: shapes the stored JSON can really take ───────────────

    /** Same last four digits as A — two cards of one bank routinely share them. */
    private const A_TWIN_TAIL = '6219861000014455';

    public function test_a_stored_off_flag_in_any_spelling_pauses_the_card(): void
    {
        foreach ([false, 'false', 'FALSE', '0', 0, 'off', 'no', ''] as $off) {
            $this->assertFalse(BankCards::isActive(['number' => self::A, 'active' => $off]), var_export($off, true).' is paused');
        }
        foreach (['absent' => null, true, 'true', '1', 1, 'yes', 'garbage'] as $label => $on) {
            $card = $label === 'absent' ? ['number' => self::A] : ['number' => self::A, 'active' => $on];
            $this->assertTrue(BankCards::isActive($card), var_export($on, true).' is active');
        }
        $this->assertTrue(BankCards::isActive(['number' => self::A, 'active' => null]), 'a JSON null reads as the absent key');

        // …and it is what the customer is shown: a stringified «false» never reaches an invoice.
        $tenant = $this->shop([$this->card(self::A, 'x', ['active' => 'false']), $this->card(self::B, 'y', ['active' => '0'])]);
        $this->assertSame([], BankCards::active($tenant));
        $this->assertFalse(PaymentKeyboard::railReady($tenant, 'card'));
        $this->assertNull(BankCards::pickFor($tenant, null));
    }

    public function test_junk_in_the_stored_list_is_skipped_everywhere_instead_of_crashing(): void
    {
        $tenant = $this->shop([
            'not-a-card', null, 42, ['holder' => 'no number'], ['number' => '   '], ['number' => ['nested']],
            $this->card(self::B, 'مریم'),
        ]);

        $this->assertSame([self::B], array_column(BankCards::of($tenant), 'number'));
        $this->assertSame(self::B, BankCards::pickFor($tenant, null)['number']);
        $this->assertSame(self::B, $this->invoice($tenant)->payload['card_number']);

        [$text, $rows] = $this->screen($tenant->fresh(), 'admin:paycard');
        $this->assertStringContainsString('6219 8610 1234 5673', $text);
        $this->assertCount(1, array_filter($rows, fn ($row) => str_starts_with((string) ($row[0]['callback_data'] ?? ''), 'cardview:')));

        // A list that is not a list at all, or a `card` key that is not an object.
        $scalar = $this->shop();
        $scalar->update(['payment_config' => ['card' => ['cards' => 'oops']]]);
        $this->assertSame([], BankCards::of($scalar->fresh()));
        $scalar->update(['payment_config' => ['card' => 'oops']]);
        $this->assertSame([], BankCards::of($scalar->fresh()));
        $this->assertFalse(PaymentKeyboard::railReady($scalar->fresh(), 'card'));
    }

    public function test_the_legacy_single_card_is_read_as_one_active_card_at_checkout(): void
    {
        $tenant = $this->shop();
        $tenant->update(['payment_config' => ['card' => ['number' => self::A, 'holder' => 'قدیمی']]]);
        $tenant = $tenant->fresh();

        $this->assertTrue(PaymentKeyboard::railReady($tenant, 'card'));
        $this->assertTrue(PaymentRails::configured($tenant, 'card'));
        $payment = $this->invoice($tenant);
        $this->assertSame(self::A, $payment->payload['card_number']);
        $this->assertSame('قدیمی', $payment->payload['card_holder']);
    }

    public function test_persian_digits_in_a_stored_number_still_format_and_resolve(): void
    {
        $persian = '۶۰۳۷-۹۹۱۱-۲۲۳۳-۴۴۵۵';
        $tenant = $this->shop([$this->card($persian)]);

        $this->assertSame("\u{2066}6037 9911 2233 4455\u{2069}", BankCards::format($persian));
        $this->assertSame('4455', BankCards::tail(['number' => $persian]));
        $ref = BankCards::ref(0, BankCards::of($tenant)[0]);
        $this->assertSame(0, BankCards::resolve($tenant, $ref)[0]);
    }

    // ── references that must refuse rather than act on the wrong card ───

    public function test_a_stale_button_refuses_even_when_the_card_that_slid_in_shares_its_last_four_digits(): void
    {
        $tenant = $this->shop([$this->card(self::B), $this->card(self::A, 'علی'), $this->card(self::A_TWIN_TAIL, 'رضا')]);
        $staleForA = $this->ref($tenant, 1);

        // Another admin deletes B; A is index 0 now and its twin — ending in the same 4455 — index 1.
        $this->tap($tenant, 'carddel:'.$this->ref($tenant, 0));
        $this->assertSame([self::A, self::A_TWIN_TAIL], array_column($this->cards($tenant), 'number'));

        $this->tap($tenant->fresh(), "cardoff:{$staleForA}");
        $this->tap($tenant->fresh(), "carddel:{$staleForA}");

        $this->assertSame([self::A, self::A_TWIN_TAIL], array_column($this->cards($tenant), 'number'), 'the twin was not deleted in A\'s place');
        $this->assertTrue(BankCards::isActive($this->cards($tenant)[1]), 'nor paused');
    }

    public function test_a_bare_index_opens_a_card_but_never_changes_one(): void
    {
        $tenant = $this->shop([$this->card(self::A), $this->card(self::B)]);

        [$text] = $this->screen($tenant, 'cardview:1');
        $this->assertStringContainsString('6219 8610 1234 5673', $text, 'an old list button still opens its card');

        foreach (['carddel:0', 'cardoff:0', 'cardoffok:0', 'cardgrpset:0:0', 'carddel:1'] as $old) {
            $this->tap($tenant->fresh(), $old);
        }
        $this->assertSame([self::A, self::B], array_column($this->cards($tenant), 'number'));
        $this->assertTrue(BankCards::isActive($this->cards($tenant)[0]));
    }

    public function test_a_double_tap_on_delete_removes_one_card_not_two(): void
    {
        $tenant = $this->shop([$this->card(self::A), $this->card(self::B), $this->card(self::C)]);
        $ref = $this->ref($tenant, 0);

        $this->tap($tenant, "carddel:{$ref}");
        $this->tap($tenant->fresh(), "carddel:{$ref}");

        $this->assertSame([self::B, self::C], array_column($this->cards($tenant), 'number'));
    }

    public function test_a_holder_rename_for_a_card_deleted_or_renamed_meanwhile_writes_nothing(): void
    {
        $tenant = $this->shop([$this->card(self::A, 'اول'), $this->card(self::B, 'دوم')]);
        $refB = $this->ref($tenant, 1);
        $this->tap($tenant, "cardhold:{$refB}");

        // Another admin deletes B while this one is typing.
        $this->tap($tenant->fresh(), 'carddel:'.$refB);
        $out = $this->type($tenant->fresh(), 'نام تازه');

        $this->assertStringContainsString('تغییر کرده یا حذف شده', $out);
        $this->assertSame(['اول'], array_column($this->cards($tenant), 'holder'), 'card A was not renamed in B\'s place');
        $this->assertNull(BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null, 'the step is put down');

        // Renamed by someone else meanwhile: the reference no longer matches, so the second rename is
        // refused instead of overwriting the first.
        $refA = $this->ref($tenant, 0);
        $this->tap($tenant->fresh(), "cardhold:{$refA}");
        $cards = $this->cards($tenant);
        $cards[0]['holder'] = 'همکار';
        BankCards::save($tenant->fresh(), $cards);
        $this->type($tenant->fresh(), 'من');
        $this->assertSame('همکار', $this->cards($tenant)[0]['holder']);
    }

    public function test_cancelling_a_holder_rename_redraws_the_card(): void
    {
        $tenant = $this->shop([$this->card(self::A, 'قدیمی')]);
        $ref = $this->ref($tenant, 0);
        $this->tap($tenant, "cardhold:{$ref}");

        $out = $this->tap($tenant->fresh(), 'cancel');

        $this->assertStringContainsString('6037 9911 2233 4455', $out, 'back on the card it started from');
        $this->assertStringContainsString("cardoff:{$ref}", $out);
        $this->assertSame('قدیمی', $this->cards($tenant)[0]['holder']);
    }

    // ── who may ─────────────────────────────────────────────────────────

    public function test_an_admin_without_the_finance_scope_cannot_touch_cards_nor_finish_an_armed_rename(): void
    {
        $tenant = $this->shop([$this->card(self::A, 'قدیمی'), $this->card(self::B)]);
        $ref = $this->ref($tenant, 0);

        // Arm the rename as a full admin, then narrow the admin to «catalog» before they answer.
        $this->tap($tenant, "cardhold:{$ref}");
        $branding = $tenant->fresh()->branding;
        $branding['admin_scopes'] = [(string) self::ADMIN => ['catalog']];
        $tenant->update(['branding' => $branding]);

        $this->type($tenant->fresh(), 'دزد');
        $this->tap($tenant->fresh(), "cardoff:{$ref}");
        $this->tap($tenant->fresh(), "carddel:{$ref}");

        $cards = $this->cards($tenant);
        $this->assertCount(2, $cards);
        $this->assertSame('قدیمی', $cards[0]['holder']);
        $this->assertTrue(BankCards::isActive($cards[0]));
    }

    // ── what the admin screen draws ─────────────────────────────────────

    public function test_holder_names_are_escaped_in_the_html_screens(): void
    {
        $evil = '<b>Ali</b> & <i>co';
        $tenant = $this->shop([$this->card(self::A, $evil), $this->card(self::B)]);
        $ref = $this->ref($tenant, 0);

        foreach (['admin:paycard', "cardview:{$ref}", "carddelask:{$ref}", "cardgrp:{$ref}"] as $data) {
            [$text] = $this->screen($tenant->fresh(), $data);
            $this->assertStringContainsString('&lt;b&gt;Ali&lt;/b&gt; &amp; &lt;i&gt;co', $text, $data);
            $this->assertStringNotContainsString('<b>Ali</b>', $text, $data);
        }

        // The last-active warning names the holder too.
        $only = $this->shop([$this->card(self::A, $evil)]);
        [$text] = $this->screen($only, 'cardoff:'.$this->ref($only, 0));
        $this->assertStringContainsString('&lt;b&gt;Ali', $text);
    }

    public function test_a_long_list_still_fits_one_telegram_message(): void
    {
        $long = str_repeat('نام‌خیلی‌بلند ', 6);
        $cards = [];
        for ($i = 0; count($cards) < BankCards::MAX; $i++) {
            $number = $this->luhn('60379911'.str_pad((string) $i, 7, '0', STR_PAD_LEFT));
            $cards[] = $this->card($number, $long, $i % 3 === 0 ? ['active' => false] : []);
        }
        $tenant = $this->shop($cards);

        [$text, $rows] = $this->screen($tenant, 'admin:paycard');

        $plain = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertLessThanOrEqual(4096, intdiv(strlen(mb_convert_encoding($plain, 'UTF-16LE', 'UTF-8')), 2));
        $this->assertStringContainsString(BankCards::format($cards[49]['number']), $text, 'the last card is still written out');
        $this->assertCount(BankCards::MAX, array_filter($rows, fn ($row) => str_starts_with((string) ($row[0]['callback_data'] ?? ''), 'cardview:')));
    }

    public function test_adding_stops_at_the_cap_and_refuses_a_number_already_listed(): void
    {
        $tenant = $this->shop([$this->card(self::A, 'x', ['active' => false])]);

        $this->tap($tenant, 'cardadd');
        $out = $this->type($tenant->fresh(), self::A);
        $this->assertStringContainsString('قبلاً ثبت شده', $out, 'even when the existing one is paused');
        $this->assertCount(1, $this->cards($tenant));

        $this->type($tenant->fresh(), self::B);
        $this->type($tenant->fresh(), 'مریم');
        $this->assertSame([self::A, self::B], array_column($this->cards($tenant), 'number'));
        $this->assertSame([self::B], array_column(BankCards::active($tenant->fresh()), 'number'), 'a new card is active');

        $full = [];
        for ($i = 0; count($full) < BankCards::MAX; $i++) {
            $full[] = $this->card($this->luhn('60379911'.str_pad((string) $i, 7, '0', STR_PAD_LEFT)));
        }
        $capped = $this->shop($full);
        $out = $this->tap($capped, 'cardadd');
        $this->assertStringContainsString('حداکثر', $out);
        $this->assertNotSame('cardnumber', BotUser::where('tenant_id', $capped->id)->where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null);
    }

    public function test_adding_a_card_to_a_shop_still_on_the_legacy_field_keeps_the_legacy_card(): void
    {
        $tenant = $this->shop();
        $tenant->update(['payment_config' => ['card' => ['number' => self::A, 'holder' => 'قدیمی']]]);
        // The admin is mid-wizard (number already given) when the legacy shape is first read.
        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first();
        $admin->update(['meta' => ['awaiting' => 'cardholder', 'card_wizard' => ['number' => self::B]]]);

        $this->type($tenant->fresh(), 'مریم');

        $this->assertSame([self::A, self::B], array_column($this->cards($tenant), 'number'));
        $this->assertArrayNotHasKey('number', $tenant->fresh()->payment_config['card']);
    }

    // ── a shop with nothing to pay into ─────────────────────────────────

    public function test_an_invoice_that_cannot_find_a_card_is_closed_so_no_photo_is_filed_against_it(): void
    {
        $tenant = $this->shop([$this->card(self::A, 'x', ['active' => false])]);
        $order = $this->order($tenant);
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending',
        ]);

        try {
            (new CardToCardProvider)->createInvoice($payment->fresh());
            $this->fail('no card, no invoice');
        } catch (\RuntimeException) {
        }

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertArrayNotHasKey('card_number', $payment->fresh()->payload ?? []);

        // The customer's next photo is not taken as this payment's receipt.
        Queue::fake();
        $buyer = $this->buyer($tenant);
        $buyer->update(['meta' => ['awaiting_payment' => $payment->id]]);
        $this->pipeline($tenant, ['message' => [
            'message_id' => 7, 'date' => 1000,
            'chat' => ['id' => self::BUYER, 'type' => 'private'],
            'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'C'],
            'photo' => [['file_id' => 'RCPT', 'file_unique_id' => 'r1', 'width' => 800, 'height' => 600]],
        ]]);
        $this->assertSame('', trim((string) $payment->fresh()->receipt_path));
    }

    public function test_a_shop_with_no_card_at_all_offers_no_card_rail_and_a_stale_button_is_refused_politely(): void
    {
        $tenant = $this->shop();
        $order = $this->order($tenant);

        $this->assertFalse(PaymentKeyboard::railReady($tenant, 'card'));
        $this->assertFalse(PaymentKeyboard::anyRailAvailable($tenant, $this->buyer($tenant)));
        $keyboard = json_encode(TenantContext::for($tenant, fn () => PaymentKeyboard::forOrder($tenant, $order->id, 'menu:buy')), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString(':card"', $keyboard);

        $out = $this->tap($tenant, "pay:{$order->id}:card", self::BUYER);
        $this->assertStringContainsString('پیکربندی نشده', $out);
        $this->assertStringNotContainsString('0000', $out);
        $this->assertSame(0, Payment::where('order_id', $order->id)->count());
    }

    public function test_the_mini_app_top_up_does_not_hand_out_a_paused_card(): void
    {
        $tenant = $this->shop([$this->card(self::A, 'x', ['active' => false])]);
        $buyer = $this->buyer($tenant);

        $json = $this->postJson("/app/{$tenant->slug}/api/topup", ['initData' => $this->initData($tenant, $buyer), 'amount' => 500000])
            ->assertOk()->json();

        $this->assertTrue($json['redirect'] ?? false);
        $this->assertStringNotContainsString(self::A, json_encode($json));
        $this->assertSame(0, Payment::where('tenant_id', $tenant->id)->count());

        // Resumed, the same request shows it.
        BankCards::save($tenant->fresh(), [$this->card(self::A, 'x')]);
        $json = $this->postJson("/app/{$tenant->slug}/api/topup", ['initData' => $this->initData($tenant->fresh(), $buyer), 'amount' => 500000])
            ->assertOk()->json();
        $this->assertSame(self::A, $json['cardNumber']);
    }

    // ── helpers for the audit tests ─────────────────────────────────────

    /** Append the Luhn check digit to fifteen digits. */
    private function luhn(string $fifteen): string
    {
        for ($d = 0; $d <= 9; $d++) {
            $n = $fifteen.$d;
            $sum = 0;
            foreach (array_reverse(str_split($n)) as $i => $digit) {
                $digit = (int) $digit * ($i % 2 === 1 ? 2 : 1);
                $sum += $digit > 9 ? $digit - 9 : $digit;
            }
            if ($sum % 10 === 0) {
                return $n;
            }
        }
        $this->fail('unreachable');
    }

    private function initData(Tenant $tenant, BotUser $user): string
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
        $secret = hash_hmac('sha256', $tenant->bot_token, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }
}
