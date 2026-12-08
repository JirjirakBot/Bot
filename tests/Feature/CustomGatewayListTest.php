<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\PaymentManager;
use App\Support\CustomGateways;
use App\Support\PaymentKeyboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use Tests\TestCase;

/**
 * A shop with SEVERAL custom gateways — the checkout that offers them and the provider that
 * verifies through the right one.
 *
 * The admin side (adding, ordering, colouring, deleting) is covered in StatsAndGatewayAdminTest.
 * What is here is the half that touches money, and the property that matters most is the one in
 * `test_a_payment_is_verified_through_the_gateway_it_was_taken_on`: the rail is shared, so nothing
 * about a payment says which of the seller's processors it went to except the id written on it at
 * the moment the invoice was issued. Get that wrong and a shop with two gateways verifies payments
 * against the wrong secret — silently, and only for the customers who used the second one.
 */
class CustomGatewayListTest extends TestCase
{
    use RefreshDatabase;

    // ── the checkout keyboard ───────────────────────────────────────────

    public function test_every_configured_gateway_gets_its_own_button(): void
    {
        [$tenant, , $order] = $this->world();
        CustomGateways::add($tenant, ['name' => 'ریالی', 'emoji' => '💳', 'pay_url' => 'https://a.test/go']);
        CustomGateways::add($tenant, ['name' => 'ارزی', 'emoji' => '🌍', 'pay_url' => 'https://b.test/go']);

        $labels = $this->railLabels($tenant, $order);

        $this->assertContains('💳 ریالی', $labels);
        $this->assertContains('🌍 ارزی', $labels);
    }

    public function test_the_buttons_follow_the_order_the_seller_arranged(): void
    {
        [$tenant, , $order] = $this->world();
        CustomGateways::add($tenant, ['name' => 'First', 'pay_url' => 'https://a.test/go']);
        $second = CustomGateways::add($tenant, ['name' => 'Second', 'pay_url' => 'https://b.test/go']);

        $before = $this->customLabels($tenant, $order);
        CustomGateways::move($tenant, $second, 'up');
        $after = $this->customLabels($tenant, $order);

        $this->assertSame(['🏧 First', '🏧 Second'], $before);
        $this->assertSame(['🏧 Second', '🏧 First'], $after);
    }

    public function test_a_switched_off_or_half_finished_gateway_is_not_offered(): void
    {
        [$tenant, , $order] = $this->world();
        $off = CustomGateways::add($tenant, ['name' => 'Off', 'pay_url' => 'https://a.test/go']);
        CustomGateways::put($tenant, $off, 'enabled', false);
        // No pay URL at all: a half-finished gateway, not a disabled one. Offering it would draw a
        // button that opens nothing.
        CustomGateways::add($tenant, ['name' => 'Blank', 'pay_url' => '']);
        CustomGateways::add($tenant, ['name' => 'Live', 'pay_url' => 'https://c.test/go']);

        $this->assertSame(['🏧 Live'], $this->customLabels($tenant, $order));
    }

    /** The master switch still turns all of them off at once. */
    public function test_the_rail_switch_hides_every_gateway(): void
    {
        [$tenant, , $order] = $this->world();
        CustomGateways::add($tenant, ['name' => 'Live', 'pay_url' => 'https://a.test/go']);
        $tenant->update(['switches' => ['payment_customgw' => false]]);

        $this->assertSame([], $this->customLabels($tenant->fresh(), $order));
    }

    /** A per-user hide list is set against the RAIL, so it hides the shop's whole set. */
    public function test_hiding_the_rail_for_one_buyer_hides_all_of_their_gateways(): void
    {
        [$tenant, $user, $order] = $this->world();
        CustomGateways::add($tenant, ['name' => 'Live', 'pay_url' => 'https://a.test/go']);
        $user->update(['meta' => ['hidden_rails' => ['customgw']]]);

        $this->assertSame([], $this->customLabels($tenant, $order->fresh()));
    }

    public function test_a_colour_reaches_the_button(): void
    {
        [$tenant, , $order] = $this->world();
        $id = CustomGateways::add($tenant, ['name' => 'Live', 'pay_url' => 'https://a.test/go']);
        CustomGateways::put($tenant, $id, 'color', 'success');

        $button = $this->customButtons($tenant, $order)[0];

        $this->assertSame('success', $button->style);
    }

    // ── which gateway a payment belongs to ──────────────────────────────

    /**
     * The rail is shared, so the payment has to remember the gateway itself.
     *
     * Two processors, two secrets. A payment taken on the second must be verified against the
     * second's endpoint even after the seller reorders the list or adds a third — otherwise a
     * customer who paid is told they did not.
     */
    public function test_a_payment_is_verified_through_the_gateway_it_was_taken_on(): void
    {
        [$tenant, , $order] = $this->world();
        CustomGateways::add($tenant, ['name' => 'First', 'pay_url' => 'https://first.test/go', 'verify_url' => 'https://first.test/verify']);
        $second = CustomGateways::add($tenant, ['name' => 'Second', 'pay_url' => 'https://second.test/go', 'verify_url' => 'https://second.test/verify']);

        $payment = $this->payment($tenant, $order, ['gw' => $second]);
        Http::fake([
            'first.test/*' => Http::response(['status' => 'unpaid']),
            'second.test/*' => Http::response(['status' => 'paid']),
        ]);

        $result = app(PaymentManager::class)->forRail('customgw')->verify($payment);

        $this->assertSame('confirmed', $result->status);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'second.test/verify'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'first.test/verify'));
    }

    /**
     * A payment taken before a shop could have more than one gateway carries no id at all.
     *
     * It resolves to the first gateway — the one that existed when it was issued — rather than
     * failing to verify, which would strand every in-flight payment across the upgrade.
     */
    public function test_a_payment_from_before_the_list_still_verifies(): void
    {
        [$tenant, , $order] = $this->world();
        $tenant->update(['payment_config' => ['customgw' => [
            'pay_url' => 'https://legacy.test/go', 'verify_url' => 'https://legacy.test/verify', 'secret' => 's3cr3t',
        ]]]);

        $payment = $this->payment($tenant->fresh(), $order, []);
        Http::fake(['legacy.test/*' => Http::response(['status' => 'paid'])]);

        $this->assertSame('confirmed', app(PaymentManager::class)->forRail('customgw')->verify($payment)->status);
    }

    /**
     * A gateway deleted while a payment was in flight leaves it PENDING, never failed.
     *
     * We hold no secret to authenticate anything with, so we know nothing — and 'failed' would close
     * a real payment on the strength of an admin having tidied up their settings. Pending is where
     * an admin can still approve it by hand.
     */
    public function test_a_deleted_gateway_leaves_its_payment_pending(): void
    {
        [$tenant, , $order] = $this->world();
        $id = CustomGateways::add($tenant, ['name' => 'Gone', 'pay_url' => 'https://gone.test/go', 'verify_url' => 'https://gone.test/verify']);
        $payment = $this->payment($tenant, $order, ['gw' => $id]);

        CustomGateways::forget($tenant, $id);
        Http::fake(['*' => Http::response(['status' => 'paid'])]);

        $result = app(PaymentManager::class)->forRail('customgw')->verify($payment->fresh());

        $this->assertSame('pending', $result->status);
        Http::assertNothingSent();
    }

    /**
     * …but only while there is one gateway to resolve to.
     *
     * Once the shop has a second, nothing on a `gw`-less payment says which processor took it.
     * Picking the first would ask the wrong one «was this paid?» — a verify_url would answer no, and
     * the buyer would be told a payment they really made did not complete. Pending is the honest
     * answer, and leaves it where an admin can approve it by hand.
     */
    public function test_a_payment_from_before_the_list_stops_guessing_once_there_are_two(): void
    {
        [$tenant, , $order] = $this->world();
        $tenant->update(['payment_config' => ['customgw' => [
            'pay_url' => 'https://legacy.test/go', 'verify_url' => 'https://legacy.test/verify', 'secret' => 's3cr3t',
        ]]]);
        $payment = $this->payment($tenant->fresh(), $order, []);

        // The shop adds a second processor while that payment is still at the bank.
        CustomGateways::add($tenant->fresh(), ['name' => 'Second', 'pay_url' => 'https://second.test/go']);
        Http::fake(['*' => Http::response(['status' => 'paid'])]);

        $result = app(PaymentManager::class)->forRail('customgw')->verify($payment->fresh());

        $this->assertSame('pending', $result->status);
        Http::assertNothingSent('neither processor is asked about a payment we cannot attribute');
    }

    // ── the extra fields sent to the seller's API ───────────────────────

    public function test_extra_fields_are_sent_with_the_verify_request(): void
    {
        [$tenant, , $order] = $this->world();
        $id = CustomGateways::add($tenant, [
            'name' => 'GW', 'pay_url' => 'https://pay.test/go', 'verify_url' => 'https://pay.test/verify',
            'extra' => ['terminal_id' => '998877', 'currency' => 'IRR'],
        ]);
        $payment = $this->payment($tenant, $order, ['gw' => $id]);
        Http::fake(['pay.test/*' => Http::response(['status' => 'paid'])]);

        app(PaymentManager::class)->forRail('customgw')->verify($payment);

        Http::assertSent(fn ($r) => $r['terminal_id'] === '998877' && $r['currency'] === 'IRR');
    }

    /**
     * An extra field cannot shadow the payment's own facts.
     *
     * The seller names the fields, so nothing stops them naming one `amount`. The four the bot
     * owns are merged LAST for that reason: a shop able to tell its own endpoint a different figure
     * from the one being verified could confirm a 500,000 order with a 5,000 payment.
     */
    public function test_an_extra_field_cannot_overwrite_the_amount_or_the_secret(): void
    {
        [$tenant, , $order] = $this->world();
        // Written straight to storage: the admin screen refuses these names, and this asserts the
        // provider is safe even if one gets in another way (an import, the Filament grid, an
        // earlier release).
        $id = CustomGateways::add($tenant, [
            'name' => 'GW', 'pay_url' => 'https://pay.test/go', 'verify_url' => 'https://pay.test/verify',
            'secret' => 'real-secret', 'extra' => ['amount' => '1', 'secret' => 'forged'],
        ]);
        $payment = $this->payment($tenant, $order, ['gw' => $id]);
        Http::fake(['pay.test/*' => Http::response(['status' => 'paid'])]);

        app(PaymentManager::class)->forRail('customgw')->verify($payment);

        Http::assertSent(fn ($r) => $r['amount'] === 50000 && $r['secret'] === 'real-secret');
    }

    public function test_custom_headers_are_sent_with_the_verify_request(): void
    {
        [$tenant, , $order] = $this->world();
        $id = CustomGateways::add($tenant, [
            'name' => 'GW', 'pay_url' => 'https://pay.test/go', 'verify_url' => 'https://pay.test/verify',
            'headers' => ['Authorization' => 'Bearer abc123'],
        ]);
        $payment = $this->payment($tenant, $order, ['gw' => $id]);
        Http::fake(['pay.test/*' => Http::response(['status' => 'paid'])]);

        app(PaymentManager::class)->forRail('customgw')->verify($payment);

        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer abc123'));
    }

    /**
     * THE SECRET NEVER TRAVELS IN A URL.
     *
     * A gateway could be set to verify over GET, which put every field in the query string — the
     * shared `secret` included, into the seller's own access log, into every proxy between here and
     * them, and into the Referer of anything their verify page loads. A secret in a URL is a secret
     * with copies. GET is gone; a row still carrying it is read back as POST, so an existing gateway
     * is migrated by being used rather than by a migration.
     */
    public function test_a_gateway_saved_as_get_is_still_verified_over_post(): void
    {
        [$tenant, , $order] = $this->world();
        $id = CustomGateways::add($tenant, [
            'name' => 'GW', 'pay_url' => 'https://pay.test/go', 'verify_url' => 'https://pay.test/verify',
            'method' => 'GET', 'extra' => ['terminal_id' => '4242'],
        ]);
        $payment = $this->payment($tenant, $order, ['gw' => $id]);
        Http::fake(['pay.test/*' => Http::response(['status' => 'paid'])]);

        app(PaymentManager::class)->forRail('customgw')->verify($payment);

        Http::assertSent(fn ($r) => $r->method() === 'POST'
            && ! str_contains($r->url(), 'secret')
            && ! str_contains($r->url(), 'terminal_id')
            && ($r->data()['terminal_id'] ?? null) === '4242');
    }

    // ── the pay URL ─────────────────────────────────────────────────────

    public function test_extra_fields_double_as_pay_url_placeholders(): void
    {
        [$tenant, , $order] = $this->world();
        $id = CustomGateways::add($tenant, [
            'name' => 'GW', 'extra' => ['terminal_id' => '998877'],
            'pay_url' => 'https://pay.test/go?t={terminal_id}&a={amount}',
        ]);
        $payment = $this->payment($tenant, $order, ['gw' => $id]);

        $invoice = app(PaymentManager::class)->forRail('customgw')->createInvoice($payment);

        $this->assertSame('https://pay.test/go?t=998877&a=50000', $invoice->payUrl);
    }

    /**
     * A value with a space or an ampersand in it must not break the URL.
     *
     * The pay URL goes onto a Telegram inline button, and Telegram rejects the whole message for a
     * malformed one — so an unencoded extra field would break the buy screen for every customer of
     * the shop, not just the order that carried the odd value.
     */
    public function test_an_extra_field_is_url_encoded_into_the_pay_url(): void
    {
        [$tenant, , $order] = $this->world();
        $id = CustomGateways::add($tenant, [
            'name' => 'GW', 'extra' => ['note' => 'a b&c'],
            'pay_url' => 'https://pay.test/go?n={note}',
        ]);
        $payment = $this->payment($tenant, $order, ['gw' => $id]);

        $invoice = app(PaymentManager::class)->forRail('customgw')->createInvoice($payment);

        $this->assertSame('https://pay.test/go?n=a+b%26c', $invoice->payUrl);
    }

    /** The secret is never put on the redirect — that is the whole basis of the token fallback. */
    public function test_the_secret_never_reaches_the_pay_url(): void
    {
        [$tenant, , $order] = $this->world();
        $id = CustomGateways::add($tenant, [
            'name' => 'GW', 'secret' => 'sk_live_never_show_me',
            'pay_url' => 'https://pay.test/go?s={secret}&a={amount}',
        ]);
        $payment = $this->payment($tenant, $order, ['gw' => $id]);

        $invoice = app(PaymentManager::class)->forRail('customgw')->createInvoice($payment);

        $this->assertStringNotContainsString('sk_live_never_show_me', (string) $invoice->payUrl);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return array{0:Tenant,1:BotUser,2:Order} */
    private function world(): array
    {
        $tenant = Tenant::create([
            'slug' => 'acme', 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT',
            'status' => 'active', 'bot_token' => 'tok', 'bot_username' => 'acmebot',
            'payment_config' => [],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 50000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return [$tenant, $user, $order];
    }

    private function payment(Tenant $tenant, Order $order, array $payload): Payment
    {
        return $order->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'customgw', 'amount' => 50000,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => $payload,
        ]);
    }

    /** Every rail button's text, flattened out of the invoice keyboard. */
    private function railLabels(Tenant $tenant, Order $order): array
    {
        $labels = [];
        foreach ($this->keyboards($tenant, $order) as $keyboard) {
            foreach ($keyboard->inline_keyboard as $row) {
                foreach ($row as $button) {
                    $labels[] = $button->text;
                }
            }
        }

        return $labels;
    }

    /**
     * The invoice keyboard, then the online-gateway group behind it: with more than one gateway ready the
     * custom ones sit one tap down, in the shop's order, under «🏦 درگاه آنلاین».
     *
     * @return list<\SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup>
     */
    private function keyboards(Tenant $tenant, Order $order): array
    {
        $main = PaymentKeyboard::forOrder($tenant, (int) $order->id, 'menu:main');
        $grouped = str_contains(json_encode($main), "paygrp:{$order->id}:iran");

        return $grouped ? [$main, PaymentKeyboard::forOrder($tenant, (int) $order->id, 'menu:main', 'iran')] : [$main];
    }

    /** @return list<InlineKeyboardButton> */
    private function customButtons(Tenant $tenant, Order $order): array
    {
        $buttons = [];
        foreach ($this->keyboards($tenant, $order) as $keyboard) {
            foreach ($keyboard->inline_keyboard as $row) {
                foreach ($row as $button) {
                    if (str_starts_with((string) $button->callback_data, 'paycg:')) {
                        $buttons[] = $button;
                    }
                }
            }
        }

        return $buttons;
    }

    /** @return list<string> */
    private function customLabels(Tenant $tenant, Order $order): array
    {
        return array_map(fn ($b) => $b->text, $this->customButtons($tenant, $order));
    }
}
