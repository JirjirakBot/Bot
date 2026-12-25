<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Payments\Providers\CardToCardProvider;
use App\Support\BankCards;
use App\Support\PaymentKeyboard;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A bank card kept for one side of the shop — «🏪 بخش».
 *
 * «میخوام بشه شماره کارت‌های متفاوتی برای محصولات دیجیتال، VPN و خرید ارز دیجیتال ست کرد». A shop
 * that sells all three wants each one's deposits in an account of its own, and until now a card could
 * only be fenced by WHO pays (a customer group), never by what is paid for.
 *
 * A section with cards of its own is shown only those; a section with none is shown the «همه بخش‌ها»
 * cards; and a card kept for some sections never takes a sale of another one — with no card left, the
 * sale is not offered card-to-card at all. A plain wallet charge belongs to no section, and is the one
 * payment that always finds a card.
 */
class CardSectionTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const BUYER = 5571;

    private const OPEN = '6037991122334455';

    private const VPN = '6219861012345673';

    private const STORE = '5022291012345672';

    private int $shops = 0;

    /** @param  list<array<string,mixed>>  $cards */
    private function shop(array $cards): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "sect{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:S{$n}", 'bot_username' => "sectbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => ['bot' => true, 'sales' => true, 'payment_card' => true],
            'payment_config' => ['card' => ['cards' => $cards]],
        ]);
        TenantContext::for($tenant, fn () => BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']));

        return $tenant;
    }

    /** The shop the request describes: one card for everything, and one for each section. */
    private function fourCards(): Tenant
    {
        return $this->shop([
            $this->card(self::OPEN),
            $this->card(self::VPN, ['section' => 'vpn']),
            $this->card(self::STORE, ['section' => 'product']),
        ]);
    }

    private function card(string $number, array $extra = []): array
    {
        return array_merge(['number' => $number, 'holder' => 'علی رضایی'], $extra);
    }

    private function buyer(Tenant $tenant, array $attrs = []): BotUser
    {
        return TenantContext::for($tenant, fn () => BotUser::firstOrCreate(
            ['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER],
            ['first_name' => 'Sara'] + $attrs,
        ));
    }

    private function order(Tenant $tenant, array $attrs = []): Order
    {
        $buyer = $this->buyer($tenant);

        return TenantContext::for($tenant, fn () => Order::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT',
        ], $attrs)));
    }

    /** A VPN sale: an order for a plan that is built on a panel. */
    private function vpnOrder(Tenant $tenant): Order
    {
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '50GB',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 250000, 'visibility' => 'public', 'is_active' => true,
        ]);

        return $this->order($tenant, ['plan_id' => $plan->id]);
    }

    /** A digital-store sale: a ready product. */
    private function storeOrder(Tenant $tenant): Order
    {
        return $this->order($tenant, ['meta' => ['manual' => true]]);
    }

    /** A wallet charge made for its own sake. */
    private function walletCharge(Tenant $tenant): Order
    {
        return $this->order($tenant, ['type' => 'topup', 'meta' => ['wallet_topup' => true]]);
    }

    /** @return list<string> the numbers this order's invoice may print */
    private function offered(Tenant $tenant, Order $order): array
    {
        $numbers = array_column(
            BankCards::forOrder($tenant->fresh(), $order->fresh()),
            'number',
        );
        sort($numbers);

        return $numbers;
    }

    /** @return list<array<string,mixed>> */
    private function cards(Tenant $tenant): array
    {
        return array_values($tenant->fresh()->payment_config['card']['cards'] ?? []);
    }

    private function ref(Tenant $tenant, int $index): string
    {
        return BankCards::ref($index, BankCards::of($tenant->fresh())[$index]);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $update = $hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
        TenantContext::for($tenant, fn () => $bot->processUpdate($update));

        $history = array_values(array_filter($bot->getRequestHistory(), fn ($r) => isset($r['request'])));

        return implode("\n", array_map(fn ($r) => json_encode(TelegramRequests::decodeOf($r), JSON_UNESCAPED_UNICODE), $history));
    }

    // ── which card an invoice prints ────────────────────────────────────────────────────────

    public function test_each_section_is_paid_into_its_own_card(): void
    {
        $tenant = $this->fourCards();

        $this->assertSame([self::VPN], $this->offered($tenant, $this->vpnOrder($tenant)));
        $this->assertSame([self::STORE], $this->offered($tenant, $this->storeOrder($tenant)));
    }

    /** A plain wallet charge is for nothing in particular, so it never lands on a section's account. */
    public function test_a_plain_wallet_charge_goes_to_the_cards_kept_for_no_section(): void
    {
        $tenant = $this->fourCards();

        $this->assertSame([self::OPEN], $this->offered($tenant, $this->walletCharge($tenant)));
    }

    public function test_a_section_with_no_card_of_its_own_uses_the_open_cards(): void
    {
        $tenant = $this->shop([$this->card(self::OPEN)]);

        $this->assertSame([self::OPEN], $this->offered($tenant, $this->vpnOrder($tenant)));
        $this->assertSame([self::OPEN], $this->offered($tenant, $this->storeOrder($tenant)));
    }

    /** A fence is a fence: the account set aside for the store never receives a VPN sale. */
    public function test_a_card_kept_for_another_section_is_never_offered_for_a_sale(): void
    {
        $tenant = $this->shop([$this->card(self::STORE, ['section' => 'product'])]);

        $sale = $this->vpnOrder($tenant);
        $this->assertSame([], $this->offered($tenant, $sale));
        $this->assertFalse(PaymentKeyboard::cardReady($tenant, $sale));
        $this->assertStringNotContainsString("pay:{$sale->id}:card", json_encode(PaymentKeyboard::forOrder($tenant, $sale->id, 'menu:buy')));
        $this->assertSame([self::STORE], $this->offered($tenant, $this->walletCharge($tenant)), 'a wallet charge still finds one');
    }

    /** The invoice drawn before the seller fenced the cards still has the button. */
    public function test_a_stale_card_button_says_the_rail_is_not_available(): void
    {
        $tenant = $this->shop([$this->card(self::STORE, ['section' => 'product'])]);
        $sale = $this->vpnOrder($tenant);

        $said = $this->tap($tenant, "pay:{$sale->id}:card", from: self::BUYER);

        $this->assertStringContainsString('کارت‌به‌کارت برای این خرید فعال نیست', $said);
        $this->assertStringNotContainsString(self::STORE, $said);
        $this->assertSame(0, Payment::where('order_id', $sale->id)->count());
    }

    /**
     * The first card for VPN, the second for another section on one server: a VPN sale on that server
     * never goes to the second.
     */
    public function test_a_store_card_on_a_panel_never_takes_a_vpn_payment_of_that_panel(): void
    {
        $tenant = $this->shop([$this->card(self::VPN, ['section' => 'vpn'])]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'DE', 'base_url' => 'https://de.test',
            'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        BankCards::change($tenant, function (array &$cards) use ($panel): void {
            $cards[] = $this->card(self::STORE, ['sections' => ['product'], 'panel_ids' => [$panel->id]]);
        });
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '7', 'sale_enabled' => true,
        ]);
        $sale = $this->vpnOrder($tenant);
        $sale->update(['meta' => ['location_id' => $location->id]]);
        $this->assertSame($panel->id, BankCards::panelOf($sale->fresh()), 'the sale is on the store card\'s panel');
        $hybrid = $this->order($tenant, ['type' => 'topup', 'meta' => ['wallet_topup' => true, 'then_pay_order' => $sale->id]]);

        $this->assertSame([self::VPN], $this->offered($tenant, $sale));
        $this->assertSame([self::VPN], $this->offered($tenant, $hybrid));
        $this->assertSame([self::VPN], $this->offered($tenant, $this->walletCharge($tenant)));
        $this->assertSame([self::STORE], $this->offered($tenant, $this->storeOrder($tenant)), 'nothing in the store is on a panel');
    }

    /** A group whose only card is kept for the store pays for VPN like everybody else. */
    public function test_a_groups_card_of_another_section_leaves_the_sale_to_the_general_cards(): void
    {
        $tenant = $this->shop([$this->card(self::OPEN)]);
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'عمده']);
        BankCards::change($tenant, function (array &$cards) use ($group): void {
            $cards[] = ['number' => self::STORE, 'holder' => 'عمده', 'group_id' => $group->id, 'sections' => ['product']];
        });
        $this->buyer($tenant)->update(['group_id' => $group->id]);

        $this->assertSame([self::OPEN], $this->offered($tenant, $this->vpnOrder($tenant)));
        $this->assertSame([self::STORE], $this->offered($tenant, $this->storeOrder($tenant)));
    }

    /** Both sides ticked is «همه بخش‌ها»; the same tap delivered twice changes nothing. */
    public function test_the_admin_ticks_and_unticks_sections_on_one_picker(): void
    {
        $tenant = $this->shop([$this->card(self::VPN, ['section' => 'vpn']), $this->card(self::OPEN)]);
        $ref = $this->ref($tenant, 1);

        $picker = $this->tap($tenant, "cardsecset:{$ref}:product");
        $this->tap($tenant, "cardsecset:{$ref}:product");
        $this->assertSame(['product'], $this->cards($tenant)[1]['sections']);
        $this->assertStringContainsString("cardsecset:{$ref}:-product", $picker, 'the picker stays open, a ticked section offers to untick');

        $this->tap($tenant, "cardsecset:{$ref}:vpn");
        $this->assertArrayNotHasKey('sections', $this->cards($tenant)[1]);
        $this->tap($tenant, "cardsecset:{$ref}:vpn");
        $this->tap($tenant, "cardsecset:{$ref}:-vpn");
        $this->assertArrayNotHasKey('sections', $this->cards($tenant)[1]);
    }

    /** The seller is told which side of the shop lost card-to-card — and only a side that is on sale. */
    public function test_the_card_screens_name_a_section_on_sale_that_has_no_card(): void
    {
        $tenant = $this->shop([$this->card(self::STORE, ['section' => 'product'])]);
        $this->assertSame([], BankCards::sectionsWithoutCard($tenant), 'nothing is on sale yet');
        $this->vpnOrder($tenant);

        $this->assertSame(['vpn'], BankCards::sectionsWithoutCard($tenant));
        $this->assertStringContainsString('برای «سرویس‌های VPN» کارتی ندارید', $this->tap($tenant, 'admin:paycard'));
    }

    public function test_a_paused_section_card_sends_its_section_back_to_the_open_cards(): void
    {
        $tenant = $this->shop([$this->card(self::OPEN), $this->card(self::VPN, ['section' => 'vpn', 'active' => false])]);

        $this->assertSame([self::OPEN], $this->offered($tenant, $this->vpnOrder($tenant)));
    }

    public function test_a_shop_that_uses_no_sections_offers_every_card_as_before(): void
    {
        $tenant = $this->shop([$this->card(self::OPEN), $this->card(self::VPN)]);

        $this->assertSame([self::OPEN, self::VPN], $this->offered($tenant, $this->vpnOrder($tenant)));
        $this->assertSame([self::OPEN, self::VPN], $this->offered($tenant, $this->walletCharge($tenant)));
    }

    /** A wholesale group with an account of its own keeps paying into it, whatever it buys. */
    public function test_a_groups_own_card_comes_before_a_public_section_card(): void
    {
        $tenant = $this->shop([$this->card(self::OPEN), $this->card(self::VPN, ['section' => 'vpn'])]);
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'عمده']);
        BankCards::change($tenant, function (array &$cards) use ($group): void {
            $cards[] = ['number' => self::STORE, 'holder' => 'عمده', 'group_id' => $group->id];
        });
        $this->buyer($tenant)->update(['group_id' => $group->id]);

        $this->assertSame([self::STORE], $this->offered($tenant, $this->vpnOrder($tenant)));
    }

    /** The shortfall of a «🧩 پرداخت ترکیبی» is paid for the invoice it completes. */
    public function test_a_hybrid_shortfall_is_paid_into_the_card_of_the_invoice_it_completes(): void
    {
        $tenant = $this->fourCards();
        $sale = $this->vpnOrder($tenant);
        // The shape BuyScreen::hybridTopUp writes: the top-up names the invoice it settles.
        $topup = $this->order($tenant, ['type' => 'topup', 'meta' => ['wallet_topup' => true, 'hybrid' => true, 'then_pay_order' => $sale->id]]);

        $this->assertSame('vpn', BankCards::sectionOf($topup));
        $this->assertSame([self::VPN], $this->offered($tenant, $topup));
    }

    /** `then_pay_order` is read within the buyer's own orders: somebody else's id resolves to nothing. */
    public function test_a_hybrid_top_up_naming_another_customers_order_belongs_to_no_section(): void
    {
        $tenant = $this->fourCards();
        $stranger = TenantContext::for($tenant, fn () => BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5599, 'first_name' => 'Other']));
        $theirs = $this->vpnOrder($tenant);
        $theirs->update(['bot_user_id' => $stranger->id]);
        $topup = $this->order($tenant, ['type' => 'topup', 'meta' => ['wallet_topup' => true, 'hybrid' => true, 'then_pay_order' => $theirs->id]]);

        $this->assertNull(BankCards::sectionOf($topup));
        $this->assertSame([self::OPEN], $this->offered($tenant, $topup));
    }

    /** A renewal or an add-on of a VPN service is a VPN payment too — it has an account, not a plan. */
    public function test_a_service_add_on_is_paid_into_the_vpn_card(): void
    {
        $tenant = $this->fourCards();
        $addOn = $this->order($tenant, ['type' => 'topup', 'meta' => ['account_id' => 4242, 'add_days' => 30]]);

        $this->assertSame([self::VPN], $this->offered($tenant, $addOn));
    }

    /** A section this release does not know reads as «none» — not as a fence nothing can match. */
    public function test_an_unknown_section_on_a_stored_card_reads_as_every_section(): void
    {
        $tenant = $this->shop([$this->card(self::OPEN, ['section' => 'gold'])]);

        $this->assertSame([], BankCards::sections(BankCards::of($tenant)[0]));
        $this->assertSame([self::OPEN], $this->offered($tenant, $this->vpnOrder($tenant)));
    }

    /** End to end: the number on the customer's invoice, and the one the receipt is reviewed against. */
    public function test_the_invoice_prints_the_sections_card(): void
    {
        $tenant = $this->fourCards();

        foreach ([[$this->vpnOrder($tenant), self::VPN], [$this->storeOrder($tenant), self::STORE], [$this->walletCharge($tenant), self::OPEN]] as [$order, $expected]) {
            $payment = Payment::create([
                'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
                'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending',
            ]);

            $invoice = (new CardToCardProvider)->createInvoice($payment->fresh());

            $this->assertSame($expected, $payment->fresh()->payload['card_number']);
            $this->assertStringContainsString($expected, $invoice->instructions);
        }
    }

    // ── the seller's side ───────────────────────────────────────────────────────────────────

    public function test_the_admin_keeps_a_card_for_a_section_and_frees_it_again(): void
    {
        $tenant = $this->shop([$this->card(self::OPEN), $this->card(self::VPN)]);
        $ref = $this->ref($tenant, 1);

        $this->assertStringContainsString("cardsec:{$ref}", $this->tap($tenant, "cardview:{$ref}"));

        $picker = $this->tap($tenant, "cardsec:{$ref}");
        foreach (['all', 'vpn', 'product'] as $key) {
            $this->assertStringContainsString("cardsecset:{$ref}:{$key}", $picker);
        }

        $card = $this->tap($tenant, "cardsecset:{$ref}:product");
        $this->assertSame(['product'], $this->cards($tenant)[1]['sections']);
        $this->assertArrayNotHasKey('sections', $this->cards($tenant)[0], 'only the card that was named');
        $this->assertStringContainsString('سرویس‌های آماده', $card, 'and the card it returns to says so');
        $this->assertStringContainsString('سرویس‌های آماده', $this->tap($tenant, 'admin:paycard'), 'as does the list');
        $this->assertTrue(AuditLog::where('tenant_id', $tenant->id)->where('action', 'card.section_set')->exists());

        // The reference fingerprints the number and the holder, so it survives a change of section.
        $this->tap($tenant, "cardsecset:{$ref}:all");
        $this->assertArrayNotHasKey('sections', $this->cards($tenant)[1]);
    }

    public function test_a_section_that_does_not_exist_is_refused(): void
    {
        $tenant = $this->shop([$this->card(self::OPEN)]);
        $ref = $this->ref($tenant, 0);

        $said = $this->tap($tenant, "cardsecset:{$ref}:gold");

        $this->assertStringContainsString('بخش یافت نشد', $said);
        $this->assertSame([], BankCards::sections($this->cards($tenant)[0]));
    }

    /** A button drawn before the list changed names no card, rather than whichever slid into its slot. */
    public function test_a_stale_card_reference_changes_nothing(): void
    {
        $tenant = $this->shop([$this->card(self::OPEN), $this->card(self::VPN)]);
        $stale = $this->ref($tenant, 0);
        BankCards::change($tenant, function (array &$cards): void {
            array_shift($cards);
        });

        $this->tap($tenant->fresh(), "cardsecset:{$stale}:vpn");

        $this->assertSame([], BankCards::sections($this->cards($tenant)[0]));
    }

    /** Buttons drawn before references existed carry a bare index; an action never trusts one. */
    public function test_a_bare_index_is_not_enough_to_change_a_section(): void
    {
        $tenant = $this->shop([$this->card(self::OPEN)]);

        $this->tap($tenant, 'cardsecset:0:vpn');

        $this->assertSame([], BankCards::sections($this->cards($tenant)[0]));
    }

    /** Fencing the last open card still sells — and quietly sends wallet charges to a section's account. */
    public function test_the_card_screens_say_when_no_open_card_is_left(): void
    {
        $tenant = $this->shop([$this->card(self::OPEN), $this->card(self::VPN, ['section' => 'vpn'])]);
        $this->assertStringNotContainsString('هیچ کارتی روی «همه بخش‌ها» نیست', $this->tap($tenant, 'admin:paycard'));

        $this->tap($tenant, 'cardsecset:'.$this->ref($tenant, 0).':product');

        $list = $this->tap($tenant, 'admin:paycard');
        $this->assertStringContainsString('هیچ کارتی روی «همه بخش‌ها» نیست', $list);
        $this->assertStringContainsString('هیچ کارتی روی «همه بخش‌ها» نیست', $this->tap($tenant, 'cardview:'.$this->ref($tenant, 0)));

        // A paused open card is not an open card a customer can pay into.
        $paused = $this->shop([$this->card(self::OPEN, ['active' => false]), $this->card(self::VPN, ['section' => 'vpn'])]);
        $this->assertTrue(BankCards::sectionsLeaveNoOpenCard($paused));
        // …and a shop that uses no sections is never warned.
        $this->assertFalse(BankCards::sectionsLeaveNoOpenCard($this->shop([$this->card(self::OPEN)])));
        $this->assertFalse(BankCards::sectionsLeaveNoOpenCard($this->shop([])));
    }

    public function test_a_customer_cannot_change_a_cards_section(): void
    {
        $tenant = $this->shop([$this->card(self::OPEN)]);
        $this->buyer($tenant);
        $ref = $this->ref($tenant, 0);

        $this->tap($tenant, "cardsecset:{$ref}:vpn", from: self::BUYER);

        $this->assertSame([], BankCards::sections($this->cards($tenant)[0]));
    }
}
