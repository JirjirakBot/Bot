<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\MoneyInFlight;
use App\Support\ProvisionErrorText;
use App\Support\ReceiptNotice;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A service must not be deleted while money for it is on its way — and every delete says who did it.
 *
 * Production, 2026-09-29: renewal #55789 (45,000 تومان, card) was placed at 15:46 with its receipt.
 * Its service was gone by 16:13 when an admin approved the receipt; provisioning failed «Renew:
 * account not found» on every attempt and the money went back six hours later. No audit entry said
 * who had deleted the service. Seven delete paths, none of which asked.
 */
class ServiceDeleteMoneyInFlightTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7171;

    private const BUYER = 7272;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$failDelete = false;
    }

    protected function tearDown(): void
    {
        TenantContext::flush();
        parent::tearDown();
    }

    /** @return array{tenant:Tenant,account:Account,order:Order,buyer:BotUser,plan:Plan} */
    private function world(array $accountAttrs = [], array $tenantAttrs = []): array
    {
        $i = ++$this->n;
        $tenant = Tenant::create(array_merge([
            'slug' => "mif{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "12345:MIF{$i}", 'bot_username' => "mifbot{$i}",
            'branding' => ['admin_ids' => [self::ADMIN]],
        ], $tenantAttrs));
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
            'price_retail' => 45000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $buyer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Ali', 'wallet_balance' => 0,
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 45000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $account = Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => "svc{$i}", 'data_limit_gb' => 10.0,
            'status' => 'active', 'expires_at' => now()->addDays(3),
        ], $accountAttrs));

        return compact('tenant', 'account', 'order', 'buyer', 'plan');
    }

    /** The production shape: a card renewal for this service whose receipt is waiting on a human. */
    private function renewalAwaitingReview(array $w, array $meta = []): Order
    {
        $renew = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'plan_id' => $w['plan']->id,
            'type' => 'renew', 'status' => 'pending', 'amount' => 45000, 'currency' => 'IRT',
            'meta' => array_merge(['account_id' => $w['account']->id], $meta),
        ]);
        Payment::create([
            'tenant_id' => $w['tenant']->id, 'order_id' => $renew->id, 'rail' => 'card',
            'amount' => 45000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => [],
            'receipt_path' => 'AgACAgQAAxkBAAIB',
        ]);

        return $renew;
    }

    private function tap(Tenant $tenant, string $data, int $from): string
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

    private function miniAppDelete(array $w)
    {
        return $this->postJson("/app/{$w['tenant']->slug}/api/service", [
            'initData' => $this->initData($w['tenant'], $w['buyer']),
            'id' => $w['account']->id,
            'op' => 'delete',
        ]);
    }

    private function deletion(Account $account): ?AuditLog
    {
        return AuditLog::acrossTenants()
            ->where('subject_type', Account::class)
            ->where('subject_id', $account->id)
            ->where('action', 'like', 'service.deleted%')
            ->latest('id')
            ->first();
    }

    // ── the rule ────────────────────────────────────────────────────────────────────────────

    public function test_the_rule_counts_a_receipt_a_paid_order_and_an_unrefunded_failure_but_not_an_invoice(): void
    {
        $w = $this->world();
        $this->assertNull(MoneyInFlight::orderFor($w['account']));

        // An invoice nobody paid is not money.
        $invoice = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['buyer']->id, 'type' => 'renew',
            'status' => 'pending', 'amount' => 45000, 'currency' => 'IRT', 'meta' => ['account_id' => $w['account']->id],
        ]);
        $this->assertNull(MoneyInFlight::orderFor($w['account']));

        $invoice->update(['status' => 'provisioning']);
        $this->assertSame($invoice->id, MoneyInFlight::orderFor($w['account'])?->id);

        $invoice->update(['status' => 'failed']);
        $this->assertSame($invoice->id, MoneyInFlight::orderFor($w['account'])?->id);

        $invoice->update(['meta' => ['account_id' => $w['account']->id, 'refunded' => true]]);
        $this->assertNull(MoneyInFlight::orderFor($w['account']));

        $receipt = $this->renewalAwaitingReview($w);
        $this->assertSame($receipt->id, MoneyInFlight::orderFor($w['account'])?->id);
        $this->assertSame([$w['account']->id], MoneyInFlight::accountIds([$w['tenant']->id]));
    }

    // ── the customer, in the bot ────────────────────────────────────────────────────────────

    public function test_the_customer_cannot_delete_a_service_whose_renewal_receipt_is_waiting(): void
    {
        $w = $this->world();
        $this->renewalAwaitingReview($w);

        $ask = $this->tap($w['tenant'], "svcdelask:{$w['account']->id}", self::BUYER);
        $this->assertStringContainsString('menu:support', $ask, 'the refusal shows the way to support');
        $this->assertStringNotContainsString("svcdelok:{$w['account']->id}", $ask);

        // …and the confirm tapped anyway (an old message on their phone) is refused as well.
        $this->tap($w['tenant'], "svcdelok:{$w['account']->id}", self::BUYER);

        $this->assertNotNull(Account::acrossTenants()->find($w['account']->id));
    }

    public function test_a_customers_delete_is_audited_with_who_did_it(): void
    {
        $w = $this->world();

        $this->tap($w['tenant'], "svcdelok:{$w['account']->id}", self::BUYER);

        $this->assertNull(Account::acrossTenants()->find($w['account']->id));
        $log = $this->deletion($w['account']);
        $this->assertNotNull($log, 'the delete left an audit entry');
        $this->assertSame(self::BUYER, (int) $log->actor_id);
        $this->assertSame('customer', $log->changes['by']);
        $this->assertSame($w['account']->external_id, $log->changes['external_id']);
    }

    // ── the customer, in the mini app ───────────────────────────────────────────────────────

    public function test_the_mini_app_refuses_the_delete_while_a_receipt_is_waiting(): void
    {
        $w = $this->world();
        $this->renewalAwaitingReview($w);

        $this->miniAppDelete($w)->assertStatus(409)->assertJsonPath('inFlight', true);

        $this->assertNotNull(Account::acrossTenants()->find($w['account']->id));
    }

    public function test_the_mini_app_delete_is_audited(): void
    {
        $w = $this->world();

        $this->miniAppDelete($w)->assertOk()->assertJson(['deleted' => true]);

        $log = $this->deletion($w['account']);
        $this->assertNotNull($log);
        $this->assertSame('customer:miniapp', $log->changes['by']);
        $this->assertSame(self::BUYER, (int) $log->actor_id);
    }

    // ── the admin ───────────────────────────────────────────────────────────────────────────

    public function test_the_admins_confirm_names_the_pending_order_and_the_plain_confirm_is_refused(): void
    {
        $w = $this->world();
        $renew = $this->renewalAwaitingReview($w);

        $ask = $this->tap($w['tenant'], "asvcdelask:{$w['account']->id}", self::ADMIN);
        $this->assertStringContainsString($renew->tracking_number, $ask, 'the pending order is named');
        $this->assertStringContainsString("asvcdelforce:{$w['account']->id}", $ask, 'an explicit second confirmation');
        $this->assertStringNotContainsString("asvcdelok:{$w['account']->id}", $ask);

        // The ordinary confirm — say from a screen drawn before the receipt arrived — does not delete.
        $this->tap($w['tenant'], "asvcdelok:{$w['account']->id}", self::ADMIN);
        $this->assertNotNull(Account::acrossTenants()->find($w['account']->id));
    }

    public function test_the_admins_explicit_confirmation_deletes_and_records_the_order_it_overrode(): void
    {
        $w = $this->world();
        $renew = $this->renewalAwaitingReview($w);

        $this->tap($w['tenant'], "asvcdelforce:{$w['account']->id}", self::ADMIN);

        $this->assertNull(Account::acrossTenants()->find($w['account']->id));
        $log = $this->deletion($w['account']);
        $this->assertNotNull($log);
        $this->assertSame(self::ADMIN, (int) $log->actor_id);
        $this->assertSame($renew->id, $log->changes['in_flight_order_id']);
    }

    // ── the sweeps ──────────────────────────────────────────────────────────────────────────

    public function test_the_purge_skips_an_expired_service_whose_renewal_is_waiting_and_audits_the_rest(): void
    {
        $held = $this->world(['status' => 'expired', 'expires_at' => now()->subDays(20)]);
        $this->renewalAwaitingReview($held);
        $gone = $this->world(['status' => 'expired', 'expires_at' => now()->subDays(20)]);

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNotNull(Account::acrossTenants()->find($held['account']->id), 'money in flight: kept');
        $this->assertNull(Account::acrossTenants()->find($gone['account']->id));
        $this->assertSame('system:purge', $this->deletion($gone['account'])?->changes['by']);
    }

    public function test_the_trial_cleanup_skips_a_trial_whose_paid_extension_is_waiting(): void
    {
        $held = $this->world(['status' => 'expired', 'expires_at' => now()->subDay(), 'meta' => ['trial' => true]]);
        $this->renewalAwaitingReview($held, ['add_days' => 30, 'trial_ext' => true]);
        $gone = $this->world(['status' => 'expired', 'expires_at' => now()->subDay(), 'meta' => ['trial' => true]]);

        $this->artisan('bot:cleanup-trials')->assertSuccessful();

        $this->assertNotNull(Account::acrossTenants()->find($held['account']->id));
        $this->assertNull(Account::acrossTenants()->find($gone['account']->id));
        $this->assertSame('system:cleanup-trials', $this->deletion($gone['account'])?->changes['by']);
    }

    // ── the receipt a reviewer approves ─────────────────────────────────────────────────────

    public function test_a_renewal_receipt_for_a_deleted_service_says_so_on_the_caption(): void
    {
        $w = $this->world();
        $renew = $this->renewalAwaitingReview($w);
        $payment = Payment::where('order_id', $renew->id)->firstOrFail();

        $this->assertStringNotContainsString('حذف شده', ReceiptNotice::caption($payment->fresh()));

        $w['account']->delete();

        $caption = ReceiptNotice::caption($payment->fresh());
        $this->assertStringContainsString('⚠️ سرویس این تمدید حذف شده', strip_tags($caption));
        $this->assertStringContainsString('⚠️ سرویس این تمدید حذف شده', strip_tags(ReceiptNotice::compactCaption($payment->fresh())));
    }

    /** «📦 سرویس در حال آماده‌سازی است» about a renewal of a deleted service is a lie; the verdict says what to do. */
    public function test_approving_such_a_receipt_says_on_the_verdict_that_nothing_will_be_built(): void
    {
        Queue::fake();
        $w = $this->world();
        $renew = $this->renewalAwaitingReview($w);
        $payment = Payment::where('order_id', $renew->id)->firstOrFail();
        $w['account']->delete();

        $raw = $this->tap($w['tenant'], "approve:{$payment->id}", self::ADMIN);

        // Request bodies are JSON with \u-escaped Persian; decode each to read what was sent.
        $sent = '';
        foreach (array_filter(explode("\n", $raw)) as $line) {
            $sent .= json_encode(json_decode($line, true), JSON_UNESCAPED_UNICODE)."\n";
        }

        $this->assertSame('confirmed', $payment->fresh()->status, 'the money is real and is still confirmed');
        $this->assertStringContainsString('حذف شده و سفارش انجام نمی‌شود', $sent);
        $this->assertStringNotContainsString('سرویس در حال آماده‌سازی است', $sent);
    }

    /** #55789 retried «account not found» for hours; the first attempt now goes straight to failed(). */
    public function test_a_renewal_of_a_deleted_service_fails_at_once_instead_of_retrying(): void
    {
        $w = $this->world();
        $renew = $this->renewalAwaitingReview($w);
        $renew->update(['status' => 'paid']);
        $w['account']->delete();

        // No exception: a throw is what hands the job back to the queue for another attempt.
        (new ProvisionAccountJob($renew->id))->handle(app(ProvisioningService::class));

        $this->assertSame('failed', $renew->fresh()->status);
        $this->assertTrue(
            AuditLog::where('action', 'provision.failed')->where('subject_id', $renew->id)->exists(),
            'failed() ran — the refund prompt goes out on the first attempt',
        );
    }

    public function test_account_not_found_is_a_failure_retrying_cannot_fix(): void
    {
        $this->assertTrue(ProvisionErrorText::isPermanent('Renew: account not found for order #55789.'));
        $this->assertTrue(ProvisionErrorText::isPermanent('Top-up: account not found for order #1.'));
    }
}
