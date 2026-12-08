<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\ProRata;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Ending a service from the operator's side — with or without giving the money back.
 *
 * «اگر میشه برای مدیریت امکان حذف سرویس یا حذف سرویس با بازگشت مبلغ اضافه کنید. مثلاً طرف اومده یه
 * سرویس خریده ده هزار تومن، ده گیگ، بعد پنج گیگش رو استفاده کرده — وقتی روی دکمهٔ بازگشت بزنیم، از
 * مصرفیش کم کنه و خودکار مبلغش رو به کیف پولش اضافه کنه، سرویس هم حذف کنه.»
 *
 * Neither existed. A service could be given volume, given days and renewed, but not ended: the only
 * refund path started from «💸 بازپرداخت» in the finance section and asked for a tracking code the
 * operator is not holding, because they are looking at the service. And every refund was for the
 * FULL price, so a half-consumed service handed back both the traffic and the money — which is why
 * shops were doing the arithmetic on a calculator and getting it wrong in both directions.
 */
class AdminServiceEndTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 8181;

    private const BUYER = 8282;

    private const GB = 1073741824;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$failDelete = false;
    }

    /** @return array{tenant:Tenant,account:Account,order:Order,buyer:BotUser,plan:Plan} */
    private function world(array $accountAttrs = [], array $orderAttrs = [], array $planAttrs = []): array
    {
        $i = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "ase{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:ASE{$i}", 'bot_username' => "asebot{$i}",
            'branding' => ['admin_ids' => [self::ADMIN]],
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
        $plan = Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'ماهانه ۱۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => 10000, 'visibility' => 'public', 'is_active' => true,
        ], $planAttrs));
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
            'used_traffic_bytes' => 5 * self::GB, 'status' => 'active', 'expires_at' => now()->addDays(30),
        ], $accountAttrs));

        return compact('tenant', 'account', 'order', 'buyer', 'plan');
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => $from], ['first_name' => 'A']);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= TelegramRequests::raw($call['request'])."\n";
            }
        }

        return $out;
    }

    // ── the arithmetic ──────────────────────────────────────────────────────────────────────

    /** The case in the request: ten thousand for ten gigabytes, five used, five thousand back. */
    public function test_half_the_traffic_used_is_half_the_price_back(): void
    {
        $w = $this->world(['expires_at' => null], [], ['duration_days' => 0]);

        $split = ProRata::unused($w['account'], $w['order']);

        $this->assertSame(5000, $split['refund']);
        $this->assertSame(['traffic'], $split['measured']);
    }

    /**
     * Time counts too, and the SMALLER remainder wins.
     *
     * Reading only traffic — the case in front of the person asking — would refund almost the whole
     * price of a monthly service on its last day with untouched gigabytes: a month's revenue handed
     * back for a month already delivered.
     */
    public function test_the_smaller_of_traffic_and_time_decides(): void
    {
        // Untouched traffic, but 29 of 30 days gone.
        $w = $this->world(['used_traffic_bytes' => 0, 'expires_at' => now()->addDay()]);

        $split = ProRata::unused($w['account'], $w['order']);

        $this->assertSame(333, $split['refund'], 'one day of a thirty-day month is what is left');
        $this->assertSame(['traffic', 'time'], $split['measured']);
    }

    public function test_a_fully_consumed_service_is_worth_nothing_back(): void
    {
        $w = $this->world(['used_traffic_bytes' => 10 * self::GB]);

        $this->assertSame(0, ProRata::unused($w['account'], $w['order'])['refund']);
    }

    /**
     * An unmeasurable service is not a free one, and it is not a fully-used one either — it says so,
     * and the screen offers a full refund labelled as a full refund.
     */
    public function test_a_service_with_no_limit_and_no_expiry_cannot_be_measured(): void
    {
        $w = $this->world(['data_limit_gb' => null, 'expires_at' => null], [], ['duration_days' => 0]);

        $split = ProRata::unused($w['account'], $w['order']);

        $this->assertSame([], $split['measured']);
        $this->assertSame(10000, $split['refund']);
    }

    /** Rounding leans towards the shop, by at most a Toman. */
    public function test_the_refund_is_floored(): void
    {
        $w = $this->world(['used_traffic_bytes' => (int) (3.333 * self::GB), 'expires_at' => null], [], ['duration_days' => 0]);

        $split = ProRata::unused($w['account'], $w['order']);

        $this->assertSame(6667, $split['refund']);
    }

    // ── the screen ──────────────────────────────────────────────────────────────────────────

    public function test_the_service_screen_offers_both_ways_to_end_it(): void
    {
        $w = $this->world();

        $body = $this->tap($w['tenant'], "asvc:{$w['account']->id}");

        $this->assertStringContainsString("asvcref:{$w['account']->id}", $body, 'delete + refund');
        $this->assertStringContainsString("asvcdelask:{$w['account']->id}", $body, 'plain delete');
    }

    /** A trial or a gift has no money behind it, so only the plain delete is offered. */
    public function test_a_free_service_offers_only_the_plain_delete(): void
    {
        $w = $this->world([], ['amount' => 0, 'meta' => ['trial' => true]]);

        $body = $this->tap($w['tenant'], "asvc:{$w['account']->id}");

        $this->assertStringNotContainsString("asvcref:{$w['account']->id}", $body);
        $this->assertStringContainsString("asvcdelask:{$w['account']->id}", $body);
    }

    public function test_a_delete_asks_first_and_says_the_money_is_not_coming_back(): void
    {
        $w = $this->world();

        $body = $this->tap($w['tenant'], "asvcdelask:{$w['account']->id}");

        $this->assertStringContainsString("asvcdelok:{$w['account']->id}", $body);
        $this->assertStringContainsString('برگشت‌پذیر نیست', $body);
        $this->assertStringContainsString('بازگشت مبلغ', $body, 'and it points at the option that does refund');
        $this->assertNotNull($w['account']->fresh(), 'asking must not delete');
    }

    public function test_a_plain_delete_removes_the_service_tells_the_customer_and_refunds_nothing(): void
    {
        $w = $this->world();

        $body = $this->tap($w['tenant'], "asvcdelok:{$w['account']->id}");

        $this->assertNull(Account::find($w['account']->id));
        $this->assertSame(0, (int) $w['buyer']->fresh()->wallet_balance, 'a plain delete is not a refund');
        $this->assertSame('active', $w['order']->fresh()->status, 'and it does not touch the order');
        $this->assertStringContainsString('حذف شد', $body);
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $w['tenant']->id, 'action' => 'service.deleted_by_admin',
        ]);
    }

    /**
     * A panel that no longer has the account must not stop the local delete.
     *
     * Four of the adapters throw for an account already gone — the ordinary case after an operator
     * has tidied up by hand. If the throw won, the shop would be told the service was deleted while
     * the customer kept a dead row in «سرویس‌های من».
     */
    public function test_a_panel_that_refuses_the_delete_does_not_keep_the_row_alive(): void
    {
        FakePanelAdapter::$failDelete = true;
        $w = $this->world();

        $this->tap($w['tenant'], "asvcdelok:{$w['account']->id}");

        $this->assertNull(Account::find($w['account']->id));
    }

    /**
     * …but the operator must not be told it is gone from the PANEL when the panel said no.
     *
     * «🗑 سرویس حذف شد» over a panel that refused (unreachable, or a 5xx) left the client running
     * there with no row in the bot to find it by — the customer kept a working config, and the panel
     * kept counting it. The delete still goes through; the operator is told to check the panel, and the
     * audit entry says which of the two happened.
     */
    public function test_a_panel_that_refuses_the_delete_is_reported_not_hidden(): void
    {
        FakePanelAdapter::$failDelete = true;
        $w = $this->world();

        $body = $this->tap($w['tenant'], "asvcdelok:{$w['account']->id}");

        $this->assertNull(Account::find($w['account']->id));
        $this->assertStringContainsString('دستی', $body, 'the operator is told to remove it on the panel by hand');
        $this->assertStringContainsString($w['account']->external_id, $body, 'by the name the panel knows it under');
        $log = AuditLog::where('action', 'service.deleted_by_admin')->firstOrFail();
        $this->assertFalse($log->changes['panel_deleted']);
    }

    public function test_a_clean_delete_is_audited_as_gone_from_the_panel_too(): void
    {
        $w = $this->world();

        $body = $this->tap($w['tenant'], "asvcdelok:{$w['account']->id}");

        $this->assertStringNotContainsString('دستی', $body);
        $this->assertTrue(AuditLog::where('action', 'service.deleted_by_admin')->firstOrFail()->changes['panel_deleted']);
    }

    // ── the refund ──────────────────────────────────────────────────────────────────────────

    public function test_the_refund_screen_shows_its_working_before_anything_happens(): void
    {
        $w = $this->world();

        $body = $this->tap($w['tenant'], "asvcref:{$w['account']->id}");

        $this->assertStringContainsString('سهم مصرف‌نشده', $body);
        $this->assertStringContainsString("asvcrefok:{$w['account']->id}", $body);
        $this->assertStringContainsString("asvcreffull:{$w['account']->id}", $body);
        $this->assertSame(0, (int) $w['buyer']->fresh()->wallet_balance, 'looking is not refunding');
        $this->assertNotNull($w['account']->fresh());
    }

    public function test_the_unused_share_reaches_the_wallet_and_the_service_goes(): void
    {
        $w = $this->world(['expires_at' => null], [], ['duration_days' => 0]);

        $this->tap($w['tenant'], "asvcrefok:{$w['account']->id}");

        $this->assertSame(5000, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertNull(Account::find($w['account']->id));
        $this->assertSame('refunded', $w['order']->fresh()->status);
        $this->assertNotNull($w['order']->fresh()->refunded_at);
    }

    public function test_the_full_amount_is_still_available_in_one_tap(): void
    {
        $w = $this->world();

        $this->tap($w['tenant'], "asvcreffull:{$w['account']->id}");

        $this->assertSame(10000, (int) $w['buyer']->fresh()->wallet_balance);
        $this->assertNull(Account::find($w['account']->id));
    }

    /** The claim inside RefundService is what makes a double-tapped button safe. */
    public function test_a_second_tap_does_not_credit_the_wallet_twice(): void
    {
        $w = $this->world(['expires_at' => null], [], ['duration_days' => 0]);

        $this->tap($w['tenant'], "asvcrefok:{$w['account']->id}");
        $this->tap($w['tenant'], "asvcrefok:{$w['account']->id}");

        $this->assertSame(5000, (int) $w['buyer']->fresh()->wallet_balance);
    }

    /** The audit line records the amount, the price it came from, and that it was partial. */
    public function test_the_refund_is_audited_with_what_it_was_a_share_of(): void
    {
        $w = $this->world(['expires_at' => null], [], ['duration_days' => 0]);

        $this->tap($w['tenant'], "asvcrefok:{$w['account']->id}");

        $log = AuditLog::where('tenant_id', $w['tenant']->id)->where('action', 'order.refunded')->firstOrFail();

        $this->assertSame(5000, (int) $log->changes['amount']);
        $this->assertSame(10000, (int) $log->changes['paid']);
        $this->assertTrue((bool) $log->changes['partial']);
        $this->assertTrue((bool) $log->changes['deleted']);
    }

    public function test_a_customer_cannot_end_or_refund_their_own_service(): void
    {
        $w = $this->world();

        $this->tap($w['tenant'], "asvcdelok:{$w['account']->id}", from: self::BUYER);
        $this->tap($w['tenant'], "asvcreffull:{$w['account']->id}", from: self::BUYER);

        $this->assertNotNull($w['account']->fresh());
        $this->assertSame(0, (int) $w['buyer']->fresh()->wallet_balance);
    }

    public function test_another_shops_service_cannot_be_ended(): void
    {
        $mine = $this->world();
        $theirs = $this->world();

        $this->tap($mine['tenant'], "asvcdelok:{$theirs['account']->id}");

        $this->assertNotNull($theirs['account']->fresh());
    }
}
