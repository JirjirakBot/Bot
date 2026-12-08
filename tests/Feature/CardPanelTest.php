<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Payments\Providers\CardToCardProvider;
use App\Support\BankCards;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A bank card kept for specific panels — «🖥 پنل‌ها».
 *
 * «شماره کارت جدا برا هر پنل رو اضافه کن»: partners who each run a server want each server's sales
 * and renewals in their own account. A panel with cards of its own is paid only into those; a card
 * kept for one panel never receives another panel's money, a digital-store sale, or a wallet charge
 * of a customer whose latest service is elsewhere; and an invoice always carries a card.
 */
class CardPanelTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const BUYER = 5571;

    private const OPEN = '6037991122334455';

    private const A = '6219861012345673';

    private const B = '5022291012345672';

    private const STORE = '6104337812345670';

    private const WHOLESALE = '5892101012345678';

    private int $shops = 0;

    /** @var array<string, Panel> */
    private array $panels = [];

    /** @param  list<array<string,mixed>>|callable  $cards */
    private function shop(array|callable $cards): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "pnl{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:P{$n}", 'bot_username' => "pnlbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => ['bot' => true, 'sales' => true, 'payment_card' => true],
        ]);
        foreach (['a', 'b', 'c'] as $key) {
            $this->panels[$key] = Panel::create([
                'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'Panel '.strtoupper($key),
                'base_url' => "http://{$key}{$n}.test", 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
            ]);
        }
        $list = is_callable($cards) ? $cards($this->panels) : $cards;
        $tenant->update(['payment_config' => ['card' => ['cards' => $list]]]);
        TenantContext::for($tenant, fn () => BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']));

        return $tenant->fresh();
    }

    /** The partners' shop: a card per partner's panel, one for the digital store, one for everything else. */
    private function partners(): Tenant
    {
        return $this->shop(fn (array $p) => [
            $this->card(self::OPEN),
            $this->card(self::A, ['panel_id' => $p['a']->id]),
            $this->card(self::B, ['panel_id' => $p['b']->id]),
            $this->card(self::STORE, ['section' => 'product']),
        ]);
    }

    private function card(string $number, array $extra = []): array
    {
        return array_merge(['number' => $number, 'holder' => 'علی رضایی'], $extra);
    }

    private function buyer(Tenant $tenant): BotUser
    {
        return TenantContext::for($tenant, fn () => BotUser::firstOrCreate(
            ['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER],
            ['first_name' => 'Sara'],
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

    /** A purchase on this panel: the buy flow records the chosen location. */
    private function purchaseOn(Tenant $tenant, string $panel): Order
    {
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $this->panels[$panel]->id, 'name' => 'DE',
            'external_ref' => (string) random_int(1, 99999), 'sale_enabled' => true,
        ]);

        return $this->order($tenant, ['meta' => ['location_id' => $location->id]]);
    }

    private function service(Tenant $tenant, string $panel, string $status = 'active'): Account
    {
        $order = $this->order($tenant, ['status' => 'active']);

        return TenantContext::for($tenant, fn () => Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->buyer($tenant)->id, 'panel_id' => $this->panels[$panel]->id,
            'order_id' => $order->id,
            'external_id' => 'svc'.Str::random(6), 'status' => $status, 'data_limit_gb' => 50.0,
            'used_traffic_bytes' => 0, 'expires_at' => now()->addDays(10),
        ]));
    }

    private function walletCharge(Tenant $tenant, array $meta = []): Order
    {
        return $this->order($tenant, ['type' => 'topup', 'meta' => ['wallet_topup' => true] + $meta]);
    }

    /** @return list<string> */
    private function offered(Tenant $tenant, Order $order): array
    {
        $numbers = array_column(
            BankCards::forBuyer($tenant->fresh(), $order->botUser, BankCards::sectionOf($order), BankCards::panelOf($order->fresh())),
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
        $update = $hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], Update::class);
        TenantContext::for($tenant, fn () => $bot->processUpdate($update));

        $history = array_values(array_filter($bot->getRequestHistory(), fn ($r) => isset($r['request'])));

        return implode("\n", array_map(fn ($r) => json_encode(TelegramRequests::decodeOf($r), JSON_UNESCAPED_UNICODE), $history));
    }

    // ── which card an invoice prints ────────────────────────────────────────────────────────

    public function test_each_panel_is_paid_into_its_partners_card(): void
    {
        $tenant = $this->partners();

        $this->assertSame([self::A], $this->offered($tenant, $this->purchaseOn($tenant, 'a')));
        $this->assertSame([self::B], $this->offered($tenant, $this->purchaseOn($tenant, 'b')));
    }

    public function test_a_shared_card_is_offered_for_each_selected_panel(): void
    {
        $tenant = $this->shop(fn (array $p) => [
            $this->card(self::OPEN),
            $this->card(self::A, ['panel_ids' => [$p['a']->id, $p['b']->id]]),
            $this->card(self::STORE, ['section' => 'product']),
        ]);

        $this->assertSame([self::A], $this->offered($tenant, $this->purchaseOn($tenant, 'a')));
        $this->assertSame([self::A], $this->offered($tenant, $this->purchaseOn($tenant, 'b')));
        $this->assertSame([self::OPEN], $this->offered($tenant, $this->purchaseOn($tenant, 'c')));
        $this->assertSame([self::STORE], $this->offered($tenant, $this->order($tenant, ['meta' => ['manual' => true]])));
        $this->assertSame([self::OPEN], $this->offered($tenant, $this->walletCharge($tenant)));

        $service = $this->service($tenant, 'b');
        $this->assertSame([self::A], $this->offered($tenant, $this->walletCharge($tenant)));
        $renewal = $this->order($tenant, ['type' => 'renew', 'meta' => ['account_id' => $service->id]]);
        $this->assertSame([self::A], $this->offered($tenant, $renewal));
    }

    public function test_a_renewal_follows_the_panel_its_service_is_on(): void
    {
        $tenant = $this->partners();
        $service = $this->service($tenant, 'b');

        $renewal = $this->order($tenant, ['type' => 'renew', 'meta' => ['account_id' => $service->id]]);

        $this->assertSame([self::B], $this->offered($tenant, $renewal));
    }

    public function test_a_panel_with_no_card_of_its_own_never_pays_a_partner(): void
    {
        $tenant = $this->partners();

        $this->assertSame([self::OPEN], $this->offered($tenant, $this->purchaseOn($tenant, 'c')));
    }

    public function test_a_digital_store_sale_never_lands_on_a_partners_card(): void
    {
        $tenant = $this->partners();

        $this->assertSame([self::STORE], $this->offered($tenant, $this->order($tenant, ['meta' => ['manual' => true]])));
    }

    public function test_a_wallet_charge_goes_to_the_panel_of_the_customers_live_service(): void
    {
        $tenant = $this->partners();
        $this->service($tenant, 'b');
        $this->service($tenant, 'a', 'expired'); // newer, but over

        $this->assertSame([self::B], $this->offered($tenant, $this->walletCharge($tenant)));
    }

    public function test_a_wallet_charge_of_a_customer_with_no_service_goes_to_the_open_cards(): void
    {
        $tenant = $this->partners();

        $this->assertSame([self::OPEN], $this->offered($tenant, $this->walletCharge($tenant)));
    }

    public function test_a_hybrid_shortfall_is_paid_into_the_card_of_the_invoice_it_completes(): void
    {
        $tenant = $this->partners();
        $this->service($tenant, 'b');
        $invoice = $this->purchaseOn($tenant, 'a');

        $this->assertSame([self::A], $this->offered($tenant, $this->walletCharge($tenant, ['then_pay_order' => $invoice->id])));
    }

    public function test_when_every_card_is_kept_for_another_panel_the_whole_list_is_offered(): void
    {
        $tenant = $this->shop(fn (array $p) => [
            $this->card(self::A, ['panel_id' => $p['a']->id]),
            $this->card(self::B, ['panel_id' => $p['b']->id]),
        ]);

        $this->assertSame([self::B, self::A], $this->offered($tenant, $this->purchaseOn($tenant, 'c')));
    }

    public function test_a_paused_partner_card_sends_its_panel_back_to_the_open_cards(): void
    {
        $tenant = $this->shop(fn (array $p) => [
            $this->card(self::OPEN),
            $this->card(self::A, ['panel_id' => $p['a']->id, 'active' => false]),
        ]);

        $this->assertSame([self::OPEN], $this->offered($tenant, $this->purchaseOn($tenant, 'a')));
    }

    public function test_a_shop_that_keeps_no_card_for_a_panel_reads_no_panel_at_all(): void
    {
        $tenant = $this->shop([$this->card(self::OPEN), $this->card(self::A)]);
        $this->service($tenant, 'a');

        $this->assertNull(BankCards::panelOf($this->walletCharge($tenant)));
        $this->assertSame([self::OPEN, self::A], $this->offered($tenant, $this->purchaseOn($tenant, 'a')));
    }

    public function test_a_groups_own_card_comes_before_a_partners_panel_card(): void
    {
        // The group is asked first, as with sections: a wholesale group with an account of its own
        // keeps paying into it, whatever server it buys on.
        $tenant = $this->partners();
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'عمده']);
        BankCards::change($tenant, function (array &$cards) use ($group): void {
            $cards[] = ['number' => self::WHOLESALE, 'holder' => 'عمده', 'group_id' => $group->id];
        });
        $this->buyer($tenant)->update(['group_id' => $group->id]);

        $this->assertSame([self::WHOLESALE], $this->offered($tenant, $this->purchaseOn($tenant, 'a')));
    }

    public function test_the_card_screens_say_when_every_card_is_kept_for_a_panel(): void
    {
        $fenced = $this->shop(fn (array $p) => [
            $this->card(self::A, ['panel_ids' => [$p['a']->id, $p['c']->id]]),
            $this->card(self::B, ['panel_id' => $p['b']->id]),
        ]);
        $this->assertStringContainsString('هیچ کارت فعالی روی «همه پنل‌ها» نیست', $this->tap($fenced, 'admin:paycard'));

        $open = $this->partners();
        $this->assertStringNotContainsString('هیچ کارت فعالی روی «همه پنل‌ها» نیست', $this->tap($open, 'admin:paycard'));
    }

    public function test_a_panel_card_kept_for_a_deleted_panel_says_so_and_takes_nothing(): void
    {
        $tenant = $this->partners();
        $this->panels['b']->delete();

        $this->assertStringContainsString('پنل حذف‌شده', $this->tap($tenant, 'cardview:'.$this->ref($tenant, 2)));
        $this->assertSame([self::OPEN], $this->offered($tenant, $this->walletCharge($tenant)));
    }

    public function test_the_invoice_prints_the_panels_card(): void
    {
        $tenant = $this->partners();
        $order = $this->purchaseOn($tenant, 'b');
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending',
        ]);

        $invoice = (new CardToCardProvider)->createInvoice($payment->fresh());

        $this->assertSame(self::B, $payment->fresh()->payload['card_number']);
        $this->assertStringContainsString(self::B, $invoice->instructions);
    }

    // ── the seller's side ───────────────────────────────────────────────────────────────────

    public function test_the_admin_can_extend_a_legacy_selection_and_remove_panels(): void
    {
        $tenant = $this->shop(fn (array $p) => [
            $this->card(self::OPEN),
            $this->card(self::A, ['panel_id' => $p['a']->id]),
        ]);
        $ref = $this->ref($tenant, 1);
        $a = $this->panels['a']->id;
        $b = $this->panels['b']->id;
        $c = $this->panels['c']->id;

        $this->assertStringContainsString("cardpnl:{$ref}", $this->tap($tenant, "cardview:{$ref}"));
        $picker = $this->tap($tenant, "cardpnl:{$ref}");
        $this->assertStringContainsString("cardpnlset:{$ref}:0", $picker);
        $this->assertStringContainsString('✅ Panel A', $picker);
        $this->assertStringContainsString("cardpnlset:{$ref}:{$b}", $picker);

        $picker = $this->tap($tenant, "cardpnlset:{$ref}:{$b}");
        $this->assertSame([$a, $b], $this->cards($tenant)[1]['panel_ids']);
        $this->assertArrayNotHasKey('panel_id', $this->cards($tenant)[1]);
        $this->assertSame($this->card(self::OPEN), $this->cards($tenant)[0]);
        $this->assertStringContainsString('✅ Panel A', $picker);
        $this->assertStringContainsString('✅ Panel B', $picker);
        $this->assertStringContainsString("cardpnlset:{$ref}:-{$b}", $picker);
        $this->assertStringContainsString('Panel A، Panel B', $this->tap($tenant, "cardview:{$ref}"));
        $this->assertStringContainsString('Panel A، Panel B', $this->tap($tenant, 'admin:paycard'));

        $this->tap($tenant, "cardpnlset:{$ref}:{$b}");
        $this->assertSame([$a, $b], $this->cards($tenant)[1]['panel_ids']);
        $logs = AuditLog::where('tenant_id', $tenant->id)->where('action', 'card.panel_set')->get();
        $this->assertCount(1, $logs);
        $this->assertSame([$a, $b], $logs->first()->changes['panel_ids']);

        $this->tap($tenant, "cardpnlset:{$ref}:{$c}");
        $this->assertSame([$a, $b, $c], $this->cards($tenant)[1]['panel_ids']);
        $this->tap($tenant, "cardpnlset:{$ref}:-{$b}");
        $this->tap($tenant, "cardpnlset:{$ref}:-{$b}");
        $this->assertSame([$a, $c], $this->cards($tenant)[1]['panel_ids']);

        $picker = $this->tap($tenant, "cardpnlset:{$ref}:0");
        $this->assertSame($this->card(self::A), $this->cards($tenant)[1]);
        $this->assertStringContainsString('✅ 🖥 همه پنل‌ها', $picker);
    }

    public function test_the_admin_can_remove_a_deleted_panel_without_clearing_the_others(): void
    {
        $tenant = $this->shop(fn (array $p) => [
            $this->card(self::A, ['panel_ids' => [$p['a']->id, $p['b']->id]]),
        ]);
        $ref = $this->ref($tenant, 0);
        $b = $this->panels['b']->id;
        $this->panels['b']->delete();

        $picker = $this->tap($tenant, "cardpnl:{$ref}");
        $this->assertStringContainsString('✅ پنل حذف‌شده', $picker);
        $this->assertStringContainsString("cardpnlset:{$ref}:-{$b}", $picker);
        $this->tap($tenant, "cardpnlset:{$ref}:-{$b}");
        $this->assertSame([$this->panels['a']->id], $this->cards($tenant)[0]['panel_ids']);

        $this->tap($tenant, "cardpnlset:{$ref}:-{$this->panels['a']->id}");
        $this->assertSame($this->card(self::A), $this->cards($tenant)[0]);
    }

    public function test_another_shops_panel_is_refused(): void
    {
        $tenant = $this->shop([$this->card(self::OPEN)]);
        $ref = $this->ref($tenant, 0);
        $foreign = $this->shop([$this->card(self::A)]);
        $theirs = Panel::where('tenant_id', $foreign->id)->value('id');

        $said = $this->tap($tenant, "cardpnlset:{$ref}:{$theirs}");

        $this->assertStringContainsString('پنل یافت نشد', $said);
        $this->assertSame($this->card(self::OPEN), $this->cards($tenant)[0]);
    }

    public function test_a_customer_cannot_change_a_cards_panel(): void
    {
        $tenant = $this->shop([$this->card(self::OPEN)]);
        $this->buyer($tenant);
        $ref = $this->ref($tenant, 0);

        $this->tap($tenant, "cardpnlset:{$ref}:{$this->panels['a']->id}", from: self::BUYER);

        $this->assertSame($this->card(self::OPEN), $this->cards($tenant)[0]);
    }
}
