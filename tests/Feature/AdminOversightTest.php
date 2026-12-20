<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Services\WalletService;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * What the OPERATOR can see and do — the three things a shop owner asks for once they have
 * customers rather than once they have a catalogue.
 *
 * «Where did this balance come from», «how is the reseller network doing», and «this customer paid
 * me outside the bot, renew them». All three existed as data the system already held and had no
 * surface: the wallet ledger was written on every change and readable only by the customer, the
 * digest described the owner's own bot while saying nothing about the resellers selling under it,
 * and a renewal could only be approximated by pushing the date and the quota by hand — which gets
 * the panel's renew POLICY wrong in a way nobody notices until the account re-limits itself.
 */
class AdminOversightTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        // One shared fake bot, so a command's sends accumulate where the test can read them.
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    // ── the wallet ledger, from the admin's side ────────────────────────

    public function test_the_admin_can_read_a_customers_whole_balance_history(): void
    {
        [$tenant, $customer] = $this->world();
        app(WalletService::class)->credit($customer, 120_000, 'topup', 'شارژ کارت‌به‌کارت');
        app(WalletService::class)->debit($customer, 50_000, 'purchase', 'خرید سرویس');

        $body = $this->tap($tenant, "auswlog:{$customer->id}");

        $this->assertStringContainsString('120,000', $body, 'the credit is listed');
        $this->assertStringContainsString('50,000', $body, 'and so is the debit');
        // The running balance is what settles a dispute — «۱۲۰٬۰۰۰ then ۷۰٬۰۰۰ on this date».
        $this->assertStringContainsString('70,000', $body, 'with the balance after each movement');
        $this->assertStringContainsString('شارژ کارت‌به‌کارت', $body, 'and the reason each carried');
    }

    /**
     * An admin adjustment is the entry that most needs to be visible: it is money appearing or
     * vanishing on somebody's say-so, and it was the one movement with no surface at all.
     */
    public function test_an_admin_adjustment_shows_up_in_the_log(): void
    {
        [$tenant, $customer] = $this->world();

        $this->tap($tenant, "auswal:{$customer->id}");
        $this->type($tenant, '25000');

        $body = $this->tap($tenant, "auswlog:{$customer->id}");
        $this->assertStringContainsString('25,000', $body);
        $this->assertStringContainsString('تعدیل', $body, 'named as an adjustment, not as a purchase');
    }

    public function test_a_customer_is_found_by_the_admins_note_and_by_a_service_name(): void
    {
        [$tenant, $customer] = $this->world();
        $customer->update(['meta' => ['admin_note' => 'همکار علی از بازار']]);
        $other = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 6200, 'first_name' => 'Other']);
        $svc = $this->service($tenant, $other);
        $svc->update(['external_id' => 'office_router_7']);

        $this->tap($tenant, 'ausearch');
        $this->assertStringContainsString("auser:{$customer->id}", $this->type($tenant, 'همکار علی'));
        $this->tap($tenant, 'ausearch');
        $this->assertStringContainsString("auser:{$other->id}", $this->type($tenant, 'office_router'));
    }

    public function test_the_user_card_counts_purchases_that_went_through_and_payments_made(): void
    {
        [$tenant, $customer] = $this->world();
        $paid = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new', 'status' => 'active', 'amount' => 120_000, 'currency' => 'IRT', 'meta' => []]);
        Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new', 'status' => 'pending', 'amount' => 90_000, 'currency' => 'IRT', 'meta' => []]);
        Payment::create(['tenant_id' => $tenant->id, 'order_id' => $paid->id, 'rail' => 'card', 'amount' => 120_000, 'status' => 'confirmed']);

        $card = $this->tap($tenant, "auser:{$customer->id}");

        $this->assertStringContainsString('خریدهای موفق: 1', $card, 'the unpaid order is not a purchase');
        $this->assertStringContainsString('پرداخت‌های موفق: 1', $card);
    }

    /** A purchase paid from the wallet is not money in a second time: the load that filled the wallet was. */
    public function test_the_user_card_counts_wallet_money_once(): void
    {
        [$tenant, $customer] = $this->world();
        $load = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'topup', 'status' => 'active', 'amount' => 100_000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true]]);
        Payment::create(['tenant_id' => $tenant->id, 'order_id' => $load->id, 'rail' => 'card', 'amount' => 100_000, 'status' => 'confirmed']);
        $bought = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new', 'status' => 'active', 'amount' => 60_000, 'currency' => 'IRT', 'meta' => []]);
        Payment::create(['tenant_id' => $tenant->id, 'order_id' => $bought->id, 'rail' => 'wallet', 'amount' => 60_000, 'status' => 'confirmed']);

        $card = $this->tap($tenant, "auser:{$customer->id}");

        $this->assertStringContainsString('خریدهای موفق: 1 · 60,000', $card, 'the purchase is a purchase');
        $this->assertStringContainsString('پرداخت‌های موفق: 1 · 100,000', $card, 'only the load brought money in');
    }

    public function test_the_log_is_reachable_from_the_user_screen(): void
    {
        [$tenant, $customer] = $this->world();

        $this->assertStringContainsString("auswlog:{$customer->id}", $this->tap($tenant, "auser:{$customer->id}"));
    }

    /** Another shop's customer is not addressable, whatever id is typed into the callback. */
    public function test_the_log_refuses_a_customer_from_another_shop(): void
    {
        [$mine] = $this->world();
        [, $theirCustomer] = $this->world('b');
        app(WalletService::class)->credit($theirCustomer, 999_000, 'topup', 'theirs');

        $body = $this->tap($mine, "auswlog:{$theirCustomer->id}");

        $this->assertStringNotContainsString('999,000', $body);
    }

    // ── the reseller network in the nightly digest ──────────────────────

    /**
     * A reseller sells through their OWN sub-tenant, so none of their orders reach the owner's
     * `$revenue` or `$orderCount`. Without this block the network could stop selling for a week
     * and the shop's daily report would not change.
     */
    public function test_the_digest_covers_the_whole_day_that_ended_and_nothing_after(): void
    {
        // It ran at 21:00 over «today so far», so the evening — the busiest hours — was in no report.
        [$tenant, $customer, $admin] = $this->world();
        $this->travelTo(now()->startOfDay()->setTime(22, 30));
        Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new', 'status' => 'active', 'amount' => 230_000, 'currency' => 'IRT', 'meta' => []]);
        $this->travelTo(now()->addDay()->startOfDay()->setTime(0, 2));
        Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new', 'status' => 'active', 'amount' => 999_000, 'currency' => 'IRT', 'meta' => []]);
        $this->travelTo(now()->setTime(0, 5));

        $this->artisan('bot:sales-digest')->assertSuccessful();
        $this->assertStringContainsString('230,000', $this->digestText($admin), 'the 22:30 sale is in');
        $this->assertStringNotContainsString('999,000', $this->digestText($admin), 'the 00:02 sale is the next report\'s');
    }

    public function test_the_digest_reports_what_the_reseller_network_did(): void
    {
        [$tenant, , $admin] = $this->world();
        [$reseller, $subTenant] = $this->reseller($tenant, credit: 400_000);

        // Their shop's own sales today.
        $buyer = BotUser::create(['tenant_id' => $subTenant->id, 'telegram_id' => 7001, 'first_name' => 'B']);
        Order::create([
            'tenant_id' => $subTenant->id, 'bot_user_id' => $buyer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 150_000, 'currency' => 'IRT', 'meta' => [],
        ]);
        // Credit movements today: one top-up, one spend.
        ResellerTransaction::log($reseller, 500_000, 'topup', 'شارژ');
        ResellerTransaction::log($reseller, -100_000, 'purchase', 'خرید');

        // It reports the day that has just ended, so the day these rows were made has to be over.
        $this->travel(1)->days();
        $this->artisan('bot:sales-digest')->assertSuccessful();
        $text = $this->digestText($admin);

        $this->assertStringContainsString('شبکهٔ نمایندگی', $text);
        $this->assertStringContainsString('150,000', $text, "the network's own turnover");
        $this->assertStringContainsString('500,000', $text, 'credit bought today');
        $this->assertStringContainsString('100,000', $text, 'credit spent today');
        $this->assertStringContainsString('400,000', $text, 'credit still outstanding');
    }

    /** A shop with no resellers gets no reseller block — an empty section is noise. */
    public function test_a_shop_without_resellers_gets_no_reseller_block(): void
    {
        [, , $admin] = $this->world();

        // It reports the day that has just ended, so the day these rows were made has to be over.
        $this->travel(1)->days();
        $this->artisan('bot:sales-digest')->assertSuccessful();

        $this->assertStringNotContainsString('شبکهٔ نمایندگی', $this->digestText($admin));
    }

    public function test_the_reseller_block_can_be_switched_off(): void
    {
        [$tenant, , $admin] = $this->world();
        $this->reseller($tenant);
        $tenant->update(['switches' => ['notify_reseller_stats' => false]]);

        // It reports the day that has just ended, so the day these rows were made has to be over.
        $this->travel(1)->days();
        $this->artisan('bot:sales-digest')->assertSuccessful();

        $this->assertStringNotContainsString('شبکهٔ نمایندگی', $this->digestText($admin));
    }

    /** A reseller in debt is worth naming; a network with nobody in debt should not carry a zero. */
    public function test_negative_credit_is_called_out_only_when_it_happens(): void
    {
        [$tenant, , $admin] = $this->world();
        $this->reseller($tenant, credit: 50_000);

        // It reports the day that has just ended, so the day these rows were made has to be over.
        $this->travel(1)->days();
        $this->artisan('bot:sales-digest')->assertSuccessful();
        $this->assertStringNotContainsString('اعتبار منفی', $this->digestText($admin));

        Reseller::query()->update(['credit' => -30_000]);
        // A fresh fake, so the second digest is read on its own rather than through the first one's
        // history — FakeNutgram has no way to clear what it already recorded. TelegramSender caches
        // one bot PER TENANT for the life of the process, so the cache has to go too or the command
        // keeps sending through the old one.
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
        TelegramSender::flushBots();

        // It reports the day that has just ended, so the day these rows were made has to be over.
        $this->travel(1)->days();
        $this->artisan('bot:sales-digest')->assertSuccessful();
        $this->assertStringContainsString('اعتبار منفی', $this->digestText($admin));
    }

    // ── renewing a service from the admin side ──────────────────────────

    /**
     * The real renewal path, not two manual adjustments: a renewal carries the panel's RenewMode
     * (reset the quota, move the clock, or add to both), and hand-adjusting the date and the volume
     * separately gets that policy wrong in a way that surfaces as the panel re-limiting the account.
     */
    public function test_an_admin_renewal_creates_a_free_renewal_order_and_queues_it(): void
    {
        Queue::fake();
        [$tenant, $customer] = $this->world();
        $account = $this->service($tenant, $customer);

        $this->tap($tenant, "asvcrenewgo:{$account->id}");

        $order = Order::where('type', 'renew')->first();
        $this->assertNotNull($order);
        $this->assertSame(0, (int) $order->amount, 'a support renewal takes no money');
        $this->assertSame('paid', $order->status);
        $this->assertSame($account->id, $order->meta['account_id']);
        $this->assertSame(self::ADMIN, $order->meta['admin_renew'], 'who did it is on the order');
        Queue::assertPushed(ProvisionAccountJob::class);
    }

    /**
     * A zero-amount renewal must not reach the shop's revenue. The system already mints paid
     * zero-amount orders for gifts and trials, and `scopeSales` excludes them by construction —
     * this asserts a support renewal lands in the same bucket rather than inflating the figures.
     */
    public function test_a_support_renewal_is_not_counted_as_revenue(): void
    {
        Queue::fake();
        [$tenant, $customer] = $this->world();
        $account = $this->service($tenant, $customer);

        $this->tap($tenant, "asvcrenewgo:{$account->id}");

        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->sales()->where('type', 'renew')->count());
        // A free renewal EXTENDS a service the customer already had, so it belongs to
        // freeExtensions() and not to the delivery count — see Order::scopeFreeFulfilments().
        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->freeFulfilments()->count());
        $this->assertSame(1, Order::where('tenant_id', $tenant->id)->freeExtensions()->where('type', 'renew')->count());
    }

    /**
     * «✅ بله، تمدید کن» tapped twice — a double tap, or a second admin on the same confirm — must not
     * hand the customer two free periods. The first tap's renewal is still in the queue when the
     * second arrives, and that queued order is what the second tap is told about.
     */
    public function test_a_double_tapped_renewal_renews_once(): void
    {
        Queue::fake();
        [$tenant, $customer] = $this->world();
        $account = $this->service($tenant, $customer);

        $this->tap($tenant, "asvcrenewgo:{$account->id}");
        $body = $this->tap($tenant, "asvcrenewgo:{$account->id}");

        $this->assertSame(1, Order::where('type', 'renew')->count(), 'one renewal, not two');
        Queue::assertPushed(ProvisionAccountJob::class, 1);
        $this->assertStringContainsString('در صف', $body, 'and the second tap is told one is already on its way');
    }

    public function test_the_renewal_is_confirmed_before_it_runs(): void
    {
        Queue::fake();
        [$tenant, $customer] = $this->world();
        $account = $this->service($tenant, $customer);

        $body = $this->tap($tenant, "asvcrenew:{$account->id}");

        $this->assertStringContainsString("asvcrenewgo:{$account->id}", $body);
        $this->assertSame(0, Order::where('type', 'renew')->count(), 'the confirmation renews nothing');
        // The mode decides whether the customer's unused days survive, so it is on the screen.
        $this->assertStringContainsString('حالت تمدید', $body);
    }

    /** A pool-sold config has no plan to renew FROM, and the button is not offered. */
    public function test_a_service_with_no_plan_cannot_be_renewed(): void
    {
        Queue::fake();
        [$tenant, $customer] = $this->world();
        $account = $this->service($tenant, $customer);
        $account->order->update(['plan_id' => null]);

        $this->assertStringNotContainsString("asvcrenew:{$account->id}", $this->tap($tenant, "asvc:{$account->id}"));

        $this->tap($tenant, "asvcrenewgo:{$account->id}");
        $this->assertSame(0, Order::where('type', 'renew')->count());
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    /** Another shop's service is not renewable from this shop's admin. */
    public function test_a_service_from_another_shop_cannot_be_renewed(): void
    {
        Queue::fake();
        [$mine] = $this->world();
        [$theirs, $theirCustomer] = $this->world('b');
        $theirAccount = $this->service($theirs, $theirCustomer);

        $this->tap($mine, "asvcrenewgo:{$theirAccount->id}");

        $this->assertSame(0, Order::where('type', 'renew')->count());
        Queue::assertNotPushed(ProvisionAccountJob::class);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return array{0:Tenant,1:BotUser,2:int} shop, a customer on it, the admin's telegram id */
    private function world(string $suffix = 'a'): array
    {
        $adminId = $suffix === 'a' ? self::ADMIN : self::ADMIN + 1;
        $tenant = Tenant::create([
            'slug' => "shop-{$suffix}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$suffix}", 'bot_username' => "shopbot{$suffix}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [$adminId]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $adminId, 'first_name' => 'Admin']);
        $customer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 5000 + ord($suffix), 'first_name' => 'C',
        ]);

        return [$tenant, $customer, $adminId];
    }

    /** @return array{0:Reseller,1:Tenant} the reseller and the sub-tenant they sell through */
    private function reseller(Tenant $parent, int $credit = 0): array
    {
        $person = BotUser::create([
            'tenant_id' => $parent->id, 'telegram_id' => 6000 + $parent->id, 'first_name' => 'R',
        ]);
        $sub = Tenant::create([
            'slug' => 'sub-'.$parent->id, 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'parent_tenant_id' => $parent->id,
        ]);
        $reseller = Reseller::create([
            'bot_user_id' => $person->id, 'parent_tenant_id' => $parent->id, 'tenant_id' => $sub->id,
            'tier' => 'normal', 'credit' => $credit, 'status' => 'active',
        ]);

        return [$reseller, $sub];
    }

    /** A live, plan-backed, panel-backed service — the only shape a renewal applies to. */
    private function service(Tenant $tenant, BotUser $customer): Account
    {
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://p'.$tenant->id.'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $node = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'عمومی', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'ماهانه',
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 100_000, 'is_active' => true,
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100_000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'location_id' => $node->id,
            'external_id' => 'ext'.$order->id, 'sub_token' => 'tok'.$order->id,
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 50,
            'expires_at' => now()->addDays(10),
        ]);
    }

    /** Everything the digest sent to one admin, as one string. */
    private function digestText(int $adminId): string
    {
        $out = '';
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data): string
    {
        $from = (int) ($tenant->branding['admin_ids'][0] ?? self::ADMIN);

        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text): string
    {
        $from = (int) ($tenant->branding['admin_ids'][0] ?? self::ADMIN);

        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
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
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }
}
