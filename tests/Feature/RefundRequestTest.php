<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\RefundRequestScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\RefundService;
use App\Support\ProRata;
use App\Support\RefundRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A customer asking for their money back, and the operator deciding.
 *
 * «دکمه درخواست بازگشت وجه سرویس از سمت کاربر وجود داره؟ که ادمین تأیید کنه» — «البته اگه فعال کرده
 * باشیم اینم میتونه خوب باشه». Both halves are requirements: the button, and the shop choosing
 * whether it exists.
 *
 * A refund could only ever be STARTED by the shop. A customer who wanted one opened a ticket and
 * described a service in prose, so the commonest money question had no path through the bot and
 * arrived as free text at whatever hour it was written.
 */
class RefundRequestTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 9191;

    private const BUYER = 9292;

    private const GB = 1073741824;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        // The provisioning refund tells the customer through the tenant's own bot.
        BotFactory::fakeUsing(fn () => Nutgram::fake());
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** @return array{tenant:Tenant,account:Account,order:Order,buyer:BotUser} */
    private function world(array $branding = [], array $accountAttrs = [], array $orderAttrs = []): array
    {
        $i = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "rr{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:RR{$i}", 'bot_username' => "rrbot{$i}",
            'branding' => array_merge(['admin_ids' => [self::ADMIN]], $branding),
            'switches' => ['refund_request' => true],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => "http://p{$i}.test", 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'ماهانه ۱۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => 10000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $buyer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Ali', 'wallet_balance' => 0,
        ]);
        $order = Order::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 10000, 'currency' => 'IRT', 'meta' => [],
        ], $orderAttrs));
        $account = Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => "svc{$i}", 'data_limit_gb' => 10.0,
            'used_traffic_bytes' => 5 * self::GB, 'status' => 'active', 'expires_at' => null,
        ], $accountAttrs));

        return compact('tenant', 'account', 'order', 'buyer');
    }

    private function tap(Tenant $tenant, string $data, int $from = self::BUYER): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], $from);
    }

    private function type(Tenant $tenant, string $text, int $from = self::BUYER): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]], $from);
    }

    private function dispatch(Tenant $tenant, array $payload, int $from): string
    {
        BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => $from], ['first_name' => 'A']);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            Update::class,
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= TelegramRequests::raw($call['request'])."\n";
            }
        }

        return $out;
    }

    /** The whole customer flow: button → estimate → reason → a request in the queue. */
    private function request(array $w, string $reason = 'سرویس کار نمی‌کند'): RefundRequest
    {
        $this->tap($w['tenant'], "svcref:{$w['account']->id}");
        $this->tap($w['tenant'], "svcrefgo:{$w['account']->id}");
        $this->type($w['tenant'], $reason);

        return RefundRequest::where('order_id', $w['order']->id)->firstOrFail();
    }

    // ── the switch ──────────────────────────────────────────────────────────────────────────

    /**
     * Off by default, and the button simply is not there.
     *
     * A visible refund button changes what the shop is PROMISING. Some sellers want it; others sell
     * services where a refund is not on offer, and the button alone would create the expectation.
     */
    public function test_the_button_is_absent_until_the_shop_turns_it_on(): void
    {
        $w = $this->world();
        $w['tenant']->update(['switches' => []]);

        $body = $this->tap($w['tenant'], "svcmore:{$w['account']->id}");
        $this->assertStringNotContainsString("svcref:{$w['account']->id}", $body);

        $w['tenant']->update(['switches' => ['refund_request' => true]]);
        $this->assertStringContainsString("svcref:{$w['account']->id}", $this->tap($w['tenant'], "svcmore:{$w['account']->id}"));
    }

    /**
     * The switch on the admin's own screen — «دکمه فعال‌سازی … نمایش داده میشه ها، فعال نمیشه».
     *
     * Nineteen tests covered this feature and every one of them wrote `switches` into the tenant row
     * directly, so the only control a seller actually has was the single path never exercised. The key
     * was missing from `Switches::toggleable()`, which ignores anything not on it — so the button
     * redrew in the same state and the feature could not be turned on from anywhere in the bot.
     */
    public function test_the_admin_turns_the_feature_on_from_its_own_screen(): void
    {
        $w = $this->world();
        $w['tenant']->update(['switches' => []]);

        $body = $this->tap($w['tenant']->fresh(), 'admin:toggle:refund_request', self::ADMIN);

        $this->assertTrue(RefundRequests::enabled($w['tenant']->fresh()), 'the tap turned it ON');
        // And redraws the screen the switch lives on. Landing on the general settings page instead
        // reads as «that button did something else», which is its own bug report.
        $this->assertStringContainsString('درخواست‌های بازگشت وجه', $body);

        $this->tap($w['tenant']->fresh(), 'admin:toggle:refund_request', self::ADMIN);

        $this->assertFalse(RefundRequests::enabled($w['tenant']->fresh()), 'and back OFF');
    }

    /**
     * «درخواست بازگشت وجه توسط مشتری وقتی فعال میکنم داخل منو مشتری نمیاد» — the seller's own path.
     *
     * Enabled by TAPPING the switch (not by writing the row), then looked at from the customer's side
     * exactly where the button lives: «📦 سرویس‌های من» → the service. Every other test in this file
     * arms the switch by hand, so none of them could tell whether the seller's own two steps work.
     */
    public function test_enabling_it_by_tapping_the_switch_puts_the_button_in_front_of_the_customer(): void
    {
        $w = $this->world();
        $w['tenant']->update(['switches' => []]);

        $this->tap($w['tenant']->fresh(), 'admin:toggle:refund_request', self::ADMIN);

        $body = $this->tap($w['tenant']->fresh(), "svcmore:{$w['account']->id}");
        $this->assertStringContainsString("svcref:{$w['account']->id}", $body, 'the customer sees it on their service');
        $this->assertStringContainsString('درخواست بازگشت وجه', $body);
    }

    /**
     * The switch's own screen says WHERE the customer's button is, and when it will not be there.
     *
     * A refund is of one purchase, so the button is on one service — not a menu entry. Every reason
     * it can be absent (free service, expired window, a request already made) is correct silence in
     * front of a customer and a mystery in front of the seller who owns the setting.
     */
    public function test_the_switch_screen_explains_where_the_customers_button_appears(): void
    {
        $w = $this->world();

        $body = $this->tap($w['tenant'], 'admin:refreq', self::ADMIN);

        $this->assertStringContainsString('سرویس‌های من', $body, 'it says where the button is');
        $this->assertStringContainsString('نه در منوی اصلی', $body, 'and where it is not');
        $this->assertStringContainsString('رایگان یا تست', $body, 'and why a free service shows none');
        $this->assertStringContainsString('۷ روز', $body, 'and what the window currently is');

        // Switched off, the screen is about switching it on and says none of this.
        $w['tenant']->update(['switches' => []]);
        $off = $this->tap($w['tenant']->fresh(), 'admin:refreq', self::ADMIN);
        $this->assertStringNotContainsString('نه در منوی اصلی', $off);
    }

    public function test_a_customer_cannot_request_while_the_feature_is_off(): void
    {
        $w = $this->world();
        $w['tenant']->update(['switches' => []]);

        $this->tap($w['tenant'], "svcrefgo:{$w['account']->id}");
        $this->type($w['tenant'], 'میخواهم پولم برگردد');

        $this->assertSame(0, RefundRequest::count(), 'a stale button must not create a request');
    }

    // ── the customer's side ─────────────────────────────────────────────────────────────────

    public function test_the_estimate_shown_is_the_unused_share(): void
    {
        $w = $this->world();

        $body = $this->tap($w['tenant'], "svcref:{$w['account']->id}");

        // Half the traffic of a 10,000 service, and no expiry to shorten it.
        $this->assertStringContainsString('5,000', $body);
        $this->assertStringContainsString('تخمینی', $body, 'it is an estimate, not a promise');
        $this->assertStringContainsString("svcrefgo:{$w['account']->id}", $body);
    }

    public function test_the_request_records_the_customers_own_words(): void
    {
        $w = $this->world();

        $request = $this->request($w, 'سرعتش خیلی کم است');

        $this->assertSame('pending', $request->status);
        $this->assertSame('سرعتش خیلی کم است', $request->reason);
        $this->assertSame((int) $w['account']->id, (int) $request->account_id);
        $this->assertSame((int) $w['buyer']->id, (int) $request->bot_user_id);
    }

    public function test_an_empty_reason_is_asked_for_again_rather_than_stored(): void
    {
        $w = $this->world();

        $this->tap($w['tenant'], "svcrefgo:{$w['account']->id}");
        $body = $this->type($w['tenant'], '   ');

        $this->assertSame(0, RefundRequest::count());
        $this->assertStringContainsString('خالی', $body);
    }

    /** The unique index on order_id is the guarantee; a second tap must not queue the same money twice. */
    public function test_a_second_request_for_the_same_service_is_not_created(): void
    {
        $w = $this->world();
        $this->request($w);

        $this->tap($w['tenant'], "svcrefgo:{$w['account']->id}");
        $this->type($w['tenant'], 'دوباره');

        $this->assertSame(1, RefundRequest::count());
        $this->assertStringContainsString('در انتظار بررسی', $this->tap($w['tenant'], "svcref:{$w['account']->id}"));
    }

    /** «مهلت درخواست» — a shop that turns the switch on gets a window whether it sets one or not. */
    public function test_a_purchase_older_than_the_window_can_no_longer_be_refunded(): void
    {
        $w = $this->world();
        $w['order']->forceFill(['created_at' => now()->subDays(RefundRequests::DEFAULT_WINDOW + 1)])->save();

        $body = $this->tap($w['tenant'], "svcref:{$w['account']->id}");

        $this->assertStringContainsString('مهلت', $body);
        $this->assertStringNotContainsString("svcrefgo:{$w['account']->id}", $body);
    }

    public function test_a_shop_can_switch_the_window_off_entirely(): void
    {
        $w = $this->world(['refund_request_days' => 0]);
        $w['order']->forceFill(['created_at' => now()->subYear()])->save();

        $this->assertTrue(RefundRequests::allowed($w['tenant'], $w['account']));
    }

    public function test_a_reseller_credit_sale_still_offers_the_button_when_the_window_is_unlimited(): void
    {
        $w = $this->world(['refund_request_days' => 0], [], ['meta' => ['reseller_charged' => true, 'reseller_cost' => 6000]]);
        $w['order']->forceFill(['created_at' => now()->subYear()])->save();

        $this->assertStringContainsString("svcref:{$w['account']->id}", $this->tap($w['tenant'], "svcmore:{$w['account']->id}"));
    }

    // ── a service that started free and was renewed for money ──────────────────────────────

    /** A paid renewal of this world's service, the shape InvoiceScreen::renew() writes once it is paid. */
    private function renewal(array $w, int $amount, string $status = 'active'): Order
    {
        return Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'plan_id' => $w['order']->plan_id,
            'type' => 'renew', 'status' => $status, 'amount' => $amount, 'currency' => 'IRT',
            'meta' => ['account_id' => $w['account']->id],
        ]);
    }

    /** A free test, renewed for money. */
    private function renewedTrial(): array
    {
        return $this->world(['refund_request_days' => 0], [], ['amount' => 0, 'meta' => ['trial' => true]]);
    }

    /**
     * «مورد رایگانِ تمدیدشده در بازگشت وجه رو هم درست کن.»
     *
     * The other half of «بعضی از مشتری‌ها»: a customer who took the free test, liked it and renewed it.
     * They paid, but the rules read only the service's own order — the free test — and found nothing
     * to give back.
     */
    public function test_a_free_service_renewed_for_money_offers_the_button(): void
    {
        $w = $this->renewedTrial();
        $this->renewal($w, 8000);

        $this->assertStringContainsString("svcref:{$w['account']->id}", $this->tap($w['tenant'], "svcmore:{$w['account']->id}"));

        $body = $this->tap($w['tenant'], "svcref:{$w['account']->id}");
        $this->assertStringContainsString('آخرین تمدید', $body, 'the price named is the renewal it comes out of');
        $this->assertStringContainsString('4,000', $body, 'half the traffic of an 8,000 renewal');
        $this->assertStringContainsString("svcrefgo:{$w['account']->id}", $body);
    }

    /** An admin's free renewal is not a payment, so the service still has nothing to give back. */
    public function test_a_free_service_renewed_for_nothing_still_offers_no_button(): void
    {
        $w = $this->renewedTrial();
        $this->renewal($w, 0, 'paid');

        $this->assertStringNotContainsString("svcref:{$w['account']->id}", $this->tap($w['tenant'], "svcmore:{$w['account']->id}"));
    }

    /**
     * Approving refunds the RENEWAL and ends the service, like any approved request.
     *
     * The money path behind it: RefundService found a service only by the order that built it, so
     * refunding the renewal paid the customer and left the service running.
     */
    public function test_approving_refunds_the_renewal_once_and_removes_the_service(): void
    {
        $w = $this->renewedTrial();
        $renewal = $this->renewal($w, 8000);

        $this->tap($w['tenant'], "svcref:{$w['account']->id}");
        $this->tap($w['tenant'], "svcrefgo:{$w['account']->id}");
        $this->type($w['tenant'], 'کیفیت خوب نیست');
        $request = RefundRequest::where('order_id', $renewal->id)->firstOrFail();
        $this->assertSame($w['account']->id, (int) $request->account_id);

        $detail = $this->tap($w['tenant'], "refreq:{$request->id}", from: self::ADMIN);
        $this->assertStringContainsString('(تمدید)', $detail);

        $this->tap($w['tenant'], "refreqfull:{$request->id}", from: self::ADMIN);
        $this->tap($w['tenant'], "refreqfull:{$request->id}", from: self::ADMIN);

        $this->assertSame(8000, (int) $w['buyer']->fresh()->wallet_balance, 'paid once, a second tap included');
        $this->assertNull(Account::find($w['account']->id), 'the service went with the money');
        $this->assertSame('refunded', $renewal->fresh()->status);
        $this->assertSame('active', $w['order']->fresh()->status, 'the free test it began as is not touched');
        $this->assertSame('approved', $request->fresh()->status);
    }

    /**
     * Once the latest paid renewal is refunded, nothing more comes out of the service.
     *
     * Not the renewal before it either: its period was used, and stepping back to it would hand one
     * service a second refund. A refund that only switches the service off (RefundScreen's default)
     * leaves the account in place, so this is the case a customer could reach.
     */
    public function test_a_refunded_renewal_ends_the_refunds_and_the_one_before_it_is_not_offered(): void
    {
        $w = $this->renewedTrial();
        $older = $this->renewal($w, 7000);
        $latest = $this->renewal($w, 8000);

        $this->assertNotNull(app(RefundService::class)->refund($latest, false));

        $this->assertSame('disabled', $w['account']->fresh()->status, 'switched off, as a refunded sale is');
        $this->assertNull(app(RefundService::class)->refund($latest->fresh(), false), 'and never refunded twice');
        $this->assertNull(RefundRequests::refundableOrder($w['account']->fresh()));
        $this->assertStringNotContainsString("svcref:{$w['account']->id}", $this->tap($w['tenant'], "svcmore:{$w['account']->id}"));
        $this->assertSame(8000, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertSame('active', $older->fresh()->status);
    }

    /** Until a renewal has reached the panel, a bought service is what its sale paid for. */
    public function test_a_bought_service_refunds_from_its_sale_until_a_renewal_applies(): void
    {
        $w = $this->world(['refund_request_days' => 0]);
        $renewal = $this->renewal($w, 8000, 'paid');

        $this->assertTrue(RefundRequests::refundableOrder($w['account'])->is($w['order']), 'the renewal is still in the queue');

        $renewal->update(['status' => 'active']);
        $this->assertTrue(RefundRequests::refundableOrder($w['account']->fresh())->is($renewal), 'now the renewal keeps it on');
    }

    /**
     * Bought, used up, renewed: the first period is over. Refunding the renewal ends the service, and the sale behind it
     * is not a second refund waiting — its month was used.
     */
    public function test_a_renewed_service_is_refunded_once_and_from_its_renewal(): void
    {
        $w = $this->world(['refund_request_days' => 0]);
        $renewal = $this->renewal($w, 8000);

        $this->assertNotNull(app(RefundService::class)->refund($renewal, false));

        $this->assertSame('disabled', $w['account']->fresh()->status);
        $this->assertNull(RefundRequests::refundableOrder($w['account']->fresh()), 'the used month is not paid back on top');
        $this->assertSame(8000, (int) $w['buyer']->fresh()->wallet_balance);
    }

    /** The first sale refunded by its code: only its money goes back, the renewed service stays on. */
    public function test_refunding_the_first_sale_leaves_the_renewed_service_running(): void
    {
        $w = $this->world();
        $renewal = $this->renewal($w, 8000);

        $this->tap($w['tenant'], 'admin:refund', self::ADMIN);
        $page = $this->type($w['tenant'], (string) $w['order']->tracking_number, self::ADMIN);
        $this->assertStringContainsString((string) $renewal->tracking_number, $page, 'the operator is pointed at the order that matters');
        $this->assertStringNotContainsString('refunddelask:', $page);

        $this->tap($w['tenant'], "refundask:{$w['order']->id}", self::ADMIN);
        $this->assertSame(0, (int) $w['buyer']->fresh()->wallet_balance, 'asking moves nothing');
        $this->tap($w['tenant'], "refund:{$w['order']->id}", self::ADMIN);

        $this->assertSame(10000, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertSame('active', $w['account']->fresh()->status);
    }

    /** 10 GB bought and used up, 90 GB added since: nothing of the FIRST purchase is left. */
    public function test_added_volume_and_days_are_not_the_purchases_unused_share(): void
    {
        $w = $this->world([], ['data_limit_gb' => 100.0, 'used_traffic_bytes' => 10 * self::GB]);
        Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'type' => 'topup', 'status' => 'active',
            'amount' => 50000, 'currency' => 'IRT', 'meta' => ['account_id' => $w['account']->id, 'add_gb' => 90],
        ]);

        $split = ProRata::unused($w['account']->fresh(), $w['order']);

        $this->assertSame(0, $split['refund']);
        $this->assertStringContainsString('جدا از این حساب', implode("\n", $split['lines']));
    }

    /** Used up between the drawing and the tap: deleting the service for zero toman is not what the button said. */
    public function test_a_share_that_fell_to_zero_moves_nothing(): void
    {
        $w = $this->world();
        $request = $this->request($w);
        $w['account']->update(['used_traffic_bytes' => 10 * self::GB]);

        $this->tap($w['tenant'], "refreqok:{$request->id}", self::ADMIN);
        $this->tap($w['tenant'], "asvcrefok:{$w['account']->id}", self::ADMIN);

        $this->assertSame('pending', $request->fresh()->status);
        $this->assertSame('active', $w['order']->fresh()->status);
        $this->assertNotNull(Account::find($w['account']->id));
    }

    /** The operator's «♻️ حذف سرویس + بازگشت مبلغ» answers the same question the same way. */
    public function test_the_operators_refund_button_follows_the_same_rule(): void
    {
        $w = $this->renewedTrial();
        $renewal = $this->renewal($w, 8000);

        $this->assertStringContainsString("asvcref:{$w['account']->id}", $this->tap($w['tenant'], "asvc:{$w['account']->id}", self::ADMIN));
        $this->assertStringContainsString('(تمدید)', $this->tap($w['tenant'], "asvcref:{$w['account']->id}", self::ADMIN));

        $this->tap($w['tenant'], "asvcreffull:{$w['account']->id}", self::ADMIN);

        $this->assertSame(8000, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertNull(Account::find($w['account']->id));
        $this->assertSame('refunded', $renewal->fresh()->status);
    }

    /** A trial, a gift or an already-refunded order has nothing to give back. */
    public function test_a_free_service_offers_no_refund_request(): void
    {
        $w = $this->world([], [], ['amount' => 0, 'meta' => ['trial' => true]]);

        $this->assertStringNotContainsString("svcref:{$w['account']->id}", $this->tap($w['tenant'], "svcmore:{$w['account']->id}"));
    }

    /**
     * Deleting the service would detach it from the request, and the unused share could then no
     * longer be measured — «request a refund, then delete» would force the operator to choose
     * between the full price and nothing.
     */
    public function test_a_service_with_an_open_request_cannot_be_deleted_by_its_owner(): void
    {
        $w = $this->world();
        $this->request($w);

        $this->tap($w['tenant'], "svcdelask:{$w['account']->id}");
        $this->tap($w['tenant'], "svcdelok:{$w['account']->id}");

        $this->assertNotNull(Account::find($w['account']->id));
    }

    // ── the operator's side ─────────────────────────────────────────────────────────────────

    public function test_the_queue_lists_pending_requests_and_the_detail_shows_the_reason(): void
    {
        $w = $this->world();
        $request = $this->request($w, 'اشتباهی خریدم');

        $queue = $this->tap($w['tenant'], 'admin:refreq', from: self::ADMIN);
        $this->assertStringContainsString("refreq:{$request->id}", $queue);

        $detail = $this->tap($w['tenant'], "refreq:{$request->id}", from: self::ADMIN);
        $this->assertStringContainsString('اشتباهی خریدم', $detail);
        $this->assertStringContainsString("refreqok:{$request->id}", $detail);
        $this->assertStringContainsString("refreqfull:{$request->id}", $detail);
        $this->assertStringContainsString("refreqnoask:{$request->id}", $detail);
    }

    public function test_approving_the_unused_share_pays_it_deletes_the_service_and_closes_the_request(): void
    {
        $w = $this->world();
        $request = $this->request($w);

        $this->tap($w['tenant'], "refreqok:{$request->id}", from: self::ADMIN);

        $this->assertSame(5000, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertNull(Account::find($w['account']->id));
        $this->assertSame('refunded', $w['order']->fresh()->status);

        $request->refresh();
        $this->assertSame('approved', $request->status);
        $this->assertSame(5000, (int) $request->amount);
        $this->assertTrue($request->partial);
        $this->assertSame(self::ADMIN, (int) $request->decided_by);
        $this->assertNotNull($request->decided_at);
    }

    public function test_approving_the_whole_price_is_one_tap_too(): void
    {
        $w = $this->world();
        $request = $this->request($w);

        $this->tap($w['tenant'], "refreqfull:{$request->id}", from: self::ADMIN);

        $this->assertSame(10000, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertFalse($request->fresh()->partial);
    }

    public function test_a_second_approval_does_not_pay_twice(): void
    {
        $w = $this->world();
        $request = $this->request($w);

        $this->tap($w['tenant'], "refreqok:{$request->id}", from: self::ADMIN);
        $this->tap($w['tenant'], "refreqfull:{$request->id}", from: self::ADMIN);

        $this->assertSame(5000, (int) $w['buyer']->fresh()->wallet_balance);
    }

    /** «رد شد» is never the whole answer, so the note is asked for and sent on. */
    public function test_rejecting_asks_for_a_reason_and_leaves_the_service_alone(): void
    {
        $w = $this->world();
        $request = $this->request($w);

        $this->tap($w['tenant'], "refreqnoask:{$request->id}", from: self::ADMIN);

        $this->tap($w['tenant'], "refreqnoother:{$request->id}", from: self::ADMIN);
        $this->type($w['tenant'], 'بیش از نیمی از حجم مصرف شده', from: self::ADMIN);

        $request->refresh();
        $this->assertSame('rejected', $request->status);
        $this->assertSame('بیش از نیمی از حجم مصرف شده', $request->note);
        $this->assertNotNull(Account::find($w['account']->id), 'a refusal changes nothing about the service');
        $this->assertSame(0, (int) $w['buyer']->fresh()->wallet_balance);
    }

    /** And the customer sees the note on their own service screen rather than a bare «رد شد». */
    public function test_the_refusal_reason_reaches_the_customer(): void
    {
        $w = $this->world();
        $request = $this->request($w);
        $this->tap($w['tenant'], "refreqnoask:{$request->id}", from: self::ADMIN);
        $this->tap($w['tenant'], "refreqnoother:{$request->id}", from: self::ADMIN);
        $this->type($w['tenant'], 'خارج از شرایط بازگشت', from: self::ADMIN);

        $this->assertStringContainsString('خارج از شرایط بازگشت', $this->tap($w['tenant'], "svcref:{$w['account']->id}"));
    }

    public function test_a_customer_cannot_decide_their_own_request(): void
    {
        $w = $this->world();
        $request = $this->request($w);

        $this->tap($w['tenant'], "refreqfull:{$request->id}");

        $this->assertSame('pending', $request->fresh()->status);
        $this->assertSame(0, (int) $w['buyer']->fresh()->wallet_balance);
    }

    public function test_another_shops_request_cannot_be_opened_or_decided(): void
    {
        $mine = $this->world();
        $theirs = $this->world();
        $request = $this->request($theirs);

        $this->tap($mine['tenant'], "refreqfull:{$request->id}", from: self::ADMIN);

        $this->assertSame('pending', $request->fresh()->status);
    }

    /**
     * A partial approval whose service has since vanished must refuse, not quietly pay in full.
     *
     * The button says «بازگشت ۵٫۰۰۰». Falling through to a full refund because the share can no
     * longer be measured is the one outcome worse than refusing.
     */
    public function test_a_partial_approval_is_refused_once_the_service_is_gone(): void
    {
        $w = $this->world();
        $request = $this->request($w);
        $w['account']->delete();

        $this->tap($w['tenant'], "refreqok:{$request->id}", from: self::ADMIN);

        $this->assertSame(0, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertSame('pending', $request->fresh()->status);

        // The whole price is still offerable, because that needs no measurement.
        $this->tap($w['tenant'], "refreqfull:{$request->id}", from: self::ADMIN);
        $this->assertSame(10000, (int) $w['buyer']->fresh()->wallet_balance);
    }

    // ── a request that went stale while it waited ──────────────────────────────────────────

    /**
     * A request filed on the renewal that paid at the time, approved after a NEWER paid renewal.
     *
     * The request stored its order and approval refunded that order as stored: the older renewal's
     * money went back — a period the customer had already used — and the service was deleted, taking
     * the newer, unrefunded renewal with it. What a refund comes out of is decided by
     * RefundRequests::refundableOrder() at the moment of the refund, as everywhere else.
     */
    public function test_a_request_on_an_older_renewal_is_closed_not_paid_once_a_newer_one_was_bought(): void
    {
        $w = $this->renewedTrial();
        $older = $this->renewal($w, 8000);
        $this->tap($w['tenant'], "svcrefgo:{$w['account']->id}");
        $this->type($w['tenant'], 'کیفیت خوب نیست');
        $request = RefundRequest::where('order_id', $older->id)->firstOrFail();
        $this->renewal($w, 9000);

        $detail = $this->tap($w['tenant'], "refreq:{$request->id}", from: self::ADMIN);
        $this->assertStringNotContainsString("refreqfull:{$request->id}", $detail, 'nothing to approve on a stale request');
        $this->assertStringContainsString('تمدید', $detail, 'and the operator is told why');

        $body = $this->tap($w['tenant'], "refreqfull:{$request->id}", from: self::ADMIN);

        $this->assertSame(0, (int) $w['buyer']->fresh()->wallet_balance, 'the used period is not refunded');
        $this->assertSame('active', $older->fresh()->status);
        $this->assertNotNull(Account::find($w['account']->id), 'nor the newer renewal deleted with the service');
        $this->assertSame('rejected', $request->fresh()->status, 'closed, not left pending for ever');
        $this->assertNotSame('', trim((string) $request->fresh()->note));
        $this->assertStringContainsString('تمدید', $body);
    }

    /**
     * The order was refunded another way — «♻️ بازپرداخت» by tracking code — while its request waited.
     *
     * The request stayed `pending` for ever: its screen then showed no buttons (the order is no longer
     * refundable) and the customer's own «🗑 حذف سرویس» stayed blocked by «an open request» that nobody
     * could ever close.
     */
    public function test_refunding_the_order_another_way_closes_its_request(): void
    {
        $w = $this->world();
        $request = $this->request($w);

        $this->tap($w['tenant'], "refund:{$w['order']->id}", from: self::ADMIN);

        $this->assertSame('approved', $request->fresh()->status);
        $this->assertSame(10000, (int) $request->fresh()->amount);
        $this->assertSame(10000, (int) $w['buyer']->fresh()->wallet_balance, 'paid once');

        // The customer can now remove the (disabled) service themselves.
        $this->tap($w['tenant'], "svcdelask:{$w['account']->id}");
        $this->tap($w['tenant'], "svcdelok:{$w['account']->id}");
        $this->assertNull(Account::find($w['account']->id));
    }

    /** And when the service it was about is settled by refunding a DIFFERENT order of it. */
    public function test_settling_the_service_through_another_renewal_closes_the_request(): void
    {
        $w = $this->renewedTrial();
        $older = $this->renewal($w, 8000);
        $this->tap($w['tenant'], "svcrefgo:{$w['account']->id}");
        $this->type($w['tenant'], 'کیفیت خوب نیست');
        $request = RefundRequest::where('order_id', $older->id)->firstOrFail();
        $newer = $this->renewal($w, 9000);

        $this->tap($w['tenant'], "asvcreffull:{$w['account']->id}", self::ADMIN);

        $this->assertSame('refunded', $newer->fresh()->status);
        $this->assertNull(Account::find($w['account']->id));
        $this->assertNotSame('pending', $request->fresh()->status);
        $this->assertSame(9000, (int) $w['buyer']->fresh()->wallet_balance);
    }

    /** The failure refund answers it too: a request filed on a renewal that then failed to build. */
    public function test_the_failed_provisioning_refund_closes_a_request_on_that_renewal(): void
    {
        $w = $this->renewedTrial();
        $renewal = $this->renewal($w, 9000, 'paid');
        $this->tap($w['tenant'], "svcrefgo:{$w['account']->id}");
        $this->type($w['tenant'], 'تمدید انجام نشد');
        $request = RefundRequest::where('order_id', $renewal->id)->firstOrFail();

        $renewal->update(['status' => 'failed']);
        Payment::create([
            'order_id' => $renewal->id, 'tenant_id' => $w['tenant']->id, 'rail' => 'card',
            'amount' => 9000, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        $this->assertSame(ProvisionAccountJob::REFUNDED, ProvisionAccountJob::refundOrder($renewal->fresh()));

        $this->assertSame('approved', $request->fresh()->status);
        $this->assertSame(9000, (int) $w['buyer']->fresh()->wallet_balance, 'paid once');
    }

    // ── which renewal paid ─────────────────────────────────────────────────────────────────

    /**
     * A renewal that FAILED is not the one the customer is using. It hid the paid renewal before it,
     * and the button disappeared from a service the customer had paid for and was running on.
     */
    public function test_a_failed_later_renewal_does_not_hide_the_paid_one(): void
    {
        $w = $this->renewedTrial();
        $paid = $this->renewal($w, 8000);
        $this->renewal($w, 9000, 'failed');

        $this->assertTrue(RefundRequests::refundableOrder($w['account']->fresh())?->is($paid));
        $this->assertStringContainsString("svcref:{$w['account']->id}", $this->tap($w['tenant'], "svcmore:{$w['account']->id}"));
    }

    /**
     * Nor one refunded because it never built — «↩️ بازپرداخت به کاربر» on a failed renewal. Its
     * money is back and its period never existed; the renewal before it is still the one in use.
     */
    public function test_a_later_renewal_refunded_without_ever_applying_does_not_hide_the_paid_one(): void
    {
        $w = $this->renewedTrial();
        $paid = $this->renewal($w, 8000);
        $failed = $this->renewal($w, 9000, 'failed');
        Payment::create([
            'order_id' => $failed->id, 'tenant_id' => $w['tenant']->id, 'rail' => 'card',
            'amount' => 9000, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);
        $this->assertSame(ProvisionAccountJob::REFUNDED, ProvisionAccountJob::refundOrder($failed));

        $this->assertTrue(RefundRequests::refundableOrder($w['account']->fresh())?->is($paid));
    }

    // ── money in flight ────────────────────────────────────────────────────────────────────

    /**
     * A renewal paid for this service and not yet applied. Approving the refund deleted the service
     * under it, and the renewal then failed «account not found» — the same production case the plain
     * delete refuses (renewal #55789). The approval says so instead.
     */
    public function test_approval_is_refused_while_money_is_in_flight_for_the_service(): void
    {
        $w = $this->world();
        $request = $this->request($w);
        $this->renewal($w, 8000, 'paid');

        $detail = $this->tap($w['tenant'], "refreq:{$request->id}", from: self::ADMIN);
        $this->assertStringContainsString('در جریان', $detail);

        $this->tap($w['tenant'], "refreqfull:{$request->id}", from: self::ADMIN);

        $this->assertSame(0, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertNotNull(Account::find($w['account']->id));
        $this->assertSame('pending', $request->fresh()->status, 'still there to decide once the renewal settles');
    }

    // ── approve and reject at the same moment ──────────────────────────────────────────────

    /**
     * A rejection that lands while an approval is in its refund. The approval read «pending» before
     * it moved the money and wrote «approved» after: the customer was told «رد شد، سرویس شما بدون
     * تغییر» and then lost the service and got the money. The request is claimed under a lock now.
     */
    public function test_an_approval_does_not_pay_a_request_rejected_while_it_ran(): void
    {
        $w = $this->world();
        $request = $this->request($w);
        $baseline = DB::transactionLevel();
        $fired = false;
        Event::listen('eloquent.retrieved: '.Order::class, function (Order $order) use ($w, $request, $baseline, &$fired): void {
            if (! $fired && $order->is($w['order']) && DB::transactionLevel() > $baseline) {
                $fired = true;
                DB::table('refund_requests')->where('id', $request->id)->update(['status' => 'rejected']);
            }
        });

        $this->tap($w['tenant'], "refreqfull:{$request->id}", from: self::ADMIN);

        $this->assertTrue($fired, 'the race was staged inside the refund');
        $this->assertSame(0, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertSame('active', $w['order']->fresh()->status);
        $this->assertSame('rejected', $request->fresh()->status);
    }

    /** The other way round: an approval that commits between the rejection's read and its write. */
    public function test_a_rejection_does_not_overwrite_a_request_approved_while_it_ran(): void
    {
        $w = $this->world();
        $request = $this->request($w);
        $this->tap($w['tenant'], "refreqnoother:{$request->id}", from: self::ADMIN);

        $fired = false;
        Event::listen('eloquent.retrieved: '.RefundRequest::class, function (RefundRequest $row) use ($request, &$fired): void {
            if (! $fired && (int) $row->id === (int) $request->id) {
                $fired = true;
                DB::table('refund_requests')->where('id', $request->id)->update(['status' => 'approved', 'amount' => 10000]);
            }
        });

        $body = $this->type($w['tenant'], 'خارج از شرایط', from: self::ADMIN);

        $this->assertTrue($fired);
        $this->assertSame('approved', $request->fresh()->status, 'the decision that moved money stands');
        $this->assertStringNotContainsString('درخواست رد شد', $body);
    }

    public function test_rejecting_offers_canned_reasons_and_a_free_text_option(): void
    {
        $w = $this->world();
        $request = $this->request($w);

        $menu = $this->tap($w['tenant'], "refreqnoask:{$request->id}", from: self::ADMIN);

        $this->assertStringContainsString("refreqrj:{$request->id}:used", $menu);
        $this->assertStringContainsString("refreqnoother:{$request->id}", $menu, 'the free-text path stays');
        $this->assertSame('pending', $request->fresh()->status, 'opening the menu decides nothing');
    }

    public function test_a_canned_reason_rejects_and_tells_the_customer_its_sentence(): void
    {
        $w = $this->world();
        $request = $this->request($w);

        $this->tap($w['tenant'], "refreqrj:{$request->id}:late", from: self::ADMIN);

        $request->refresh();
        $this->assertSame('rejected', $request->status);
        $this->assertSame(RefundRequestScreen::REASONS['late']['customer'], $request->note);
        $this->assertStringContainsString(RefundRequestScreen::REASONS['late']['customer'], $this->tap($w['tenant'], "svcref:{$w['account']->id}"));
    }

    public function test_an_unknown_reason_code_or_a_non_admin_tap_decides_nothing(): void
    {
        $w = $this->world();
        $request = $this->request($w);

        $this->tap($w['tenant'], "refreqrj:{$request->id}:bogus", from: self::ADMIN);
        $this->tap($w['tenant'], "refreqrj:{$request->id}:late", from: self::BUYER);

        $this->assertSame('pending', $request->fresh()->status);
    }
}
