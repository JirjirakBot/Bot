<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Screens\RefundRequestScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Panels\PanelAdapterFactory;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The seller's pages in the mini app: today, receipts and refund requests.
 *
 * Authorisation is what these tests are for. Every endpoint is driven by four callers — a customer,
 * an admin of ANOTHER shop, a helper whose scopes were narrowed, and the shop's full admin — and each
 * test that proves a refusal also proves nothing moved: no wallet credited, no status changed, no
 * customer messaged. The approval itself is the bot's PaymentReviewService, so the money assertions
 * are on the rows it leaves behind.
 */
class MiniAppStaffApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:STAFF_A';

    private const OTHER_TOKEN = '654321:STAFF_B';

    /** Full admin, the finance-only helper, the tickets-only helper, an ordinary customer. */
    private const ADMIN = 999;

    private const FINANCE = 997;

    private const SUPPORT = 998;

    private const CUSTOMER = 4242;

    private Tenant $tenant;

    private Tenant $other;

    private Nutgram $fake;

    /** @var array<string, BotUser> */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
        TelegramSender::flushBots();

        $this->tenant = Tenant::create([
            'slug' => 'sa', 'name' => 'SA', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'sabot',
            'branding' => [
                'admin_ids' => [self::ADMIN, self::FINANCE, self::SUPPORT],
                'admin_scopes' => [(string) self::FINANCE => ['finance'], (string) self::SUPPORT => ['tickets']],
            ],
            'switches' => ['refund_request' => true],
        ]);
        $this->other = Tenant::create([
            'slug' => 'sb', 'name' => 'SB', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::OTHER_TOKEN, 'bot_username' => 'sbbot', 'branding' => ['admin_ids' => [777]],
        ]);

        foreach ([self::ADMIN, self::FINANCE, self::SUPPORT, self::CUSTOMER] as $id) {
            $this->people[$id] = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => $id, 'first_name' => "U{$id}"]);
        }
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function initData(int $telegramId, string $token = self::TOKEN): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAsa',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', $token, 'WebAppData', true));

        return http_build_query($params);
    }

    private function api(string $path, array $body = [], int $as = self::ADMIN, string $slug = 'sa', string $token = self::TOKEN)
    {
        return $this->postJson("/app/{$slug}/api/{$path}", ['initData' => $this->initData($as, $token)] + $body);
    }

    /** @return array{0: Order, 1: Payment} a pending card receipt from the customer */
    private function receipt(bool $topup = true, int $amount = 250000, ?Tenant $tenant = null, ?BotUser $buyer = null): array
    {
        $tenant ??= $this->tenant;
        $buyer ??= $this->people[self::CUSTOMER];
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'type' => 'new', 'status' => 'pending',
            'amount' => $amount, 'currency' => 'IRT', 'meta' => $topup ? ['wallet_topup' => true] : [],
            'tracking_number' => 'T'.random_int(100000, 999999),
        ]);
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card', 'amount' => $amount,
            'currency' => 'IRT', 'status' => 'pending', 'payload' => [], 'receipt_path' => 'AgACfileid'.random_int(1, 99999),
        ]);

        return [$order, $payment];
    }

    private function wallet(): int
    {
        return (int) $this->people[self::CUSTOMER]->fresh()->wallet_balance;
    }

    /** @return list<string> texts the bot sent to this Telegram chat */
    private function sentTo(int $chatId): array
    {
        $texts = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            if ((string) ($body['chat_id'] ?? '') === (string) $chatId) {
                $texts[] = (string) ($body['text'] ?? '');
            }
        }

        return $texts;
    }

    // ── A2: today ───────────────────────────────────────────────────────

    public function test_today_counts_only_what_the_callers_scopes_allow(): void
    {
        $this->receipt();
        $this->receipt();
        $customer = $this->people[self::CUSTOMER];
        Ticket::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $customer->id, 'subject' => 'x', 'status' => 'open', 'last_message_at' => now()]);
        Panel::create(['tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test', 'token' => 't', 'status' => 'down', 'audience' => 'all']);

        $full = $this->api('staffToday')->assertOk()->json();
        $this->assertEquals(['tickets' => 1, 'receipts' => 2, 'refunds' => 0, 'panels' => 1], $full['counts']);
        $this->assertTrue($full['offered']['refunds']);

        // The finance helper never sees a tickets or servers line — the keys are absent, not zero.
        $finance = $this->api('staffToday', as: self::FINANCE)->assertOk()->json('counts');
        $this->assertSame(['receipts', 'refunds'], array_keys($finance));
        $this->assertSame(2, $finance['receipts']);

        $support = $this->api('staffToday', as: self::SUPPORT)->assertOk()->json('counts');
        $this->assertSame(['tickets' => 1], $support);
    }

    public function test_today_refuses_a_customer_and_an_admin_of_another_shop(): void
    {
        $this->api('staffToday', as: self::CUSTOMER)->assertForbidden()->assertJsonPath('code', 'forbidden');

        // Admin 777 of shop B, signing with B's token against shop A's slug: the signature does not hold.
        $this->api('staffToday', as: 777, token: self::OTHER_TOKEN)->assertUnauthorized();

        // …and an admin of B who is only a CUSTOMER of A is no admin of A.
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 777, 'first_name' => 'B-admin']);
        $this->api('staffToday', as: 777)->assertForbidden();
    }

    // ── A1: receipts, the list ──────────────────────────────────────────

    public function test_receipts_list_the_queue_oldest_first_with_the_fields_the_bot_card_has(): void
    {
        [$order1, $first] = $this->receipt(topup: false);
        [, $second] = $this->receipt();

        $json = $this->api('staffReceipts')->assertOk()->json();

        $this->assertSame([$first->id, $second->id], array_column($json['receipts'], 'id'));
        $this->assertSame(2, $json['total']);
        $this->assertFalse($json['more']);
        $this->assertTrue($json['canDecide']);
        $row = $json['receipts'][0];
        $this->assertSame(250000, $row['amount']);
        $this->assertSame($order1->tracking_number, $row['tracking']);
        $this->assertSame((string) self::CUSTOMER, $row['customer']['telegramId']);
        // The file opens by this shop's own id for the customer (staffCustomer), no search needed.
        $this->assertSame(BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::CUSTOMER)->value('id'), $row['customer']['id']);
        $this->assertTrue($row['hasImage']);
        $this->assertStringContainsString('/staff/receipt/'.$first->id, $row['image']);
        $this->assertContains('fake', array_column($json['reasons'], 'code'));
        // Never the raw Telegram file id nor the bot token.
        $this->assertStringNotContainsString('AgACfileid', json_encode($json));
        $this->assertStringNotContainsString(self::TOKEN, json_encode($json));
    }

    public function test_receipts_are_paginated_twenty_a_page(): void
    {
        for ($i = 0; $i < 21; $i++) {
            $this->receipt();
        }

        $one = $this->api('staffReceipts', ['page' => 0])->json();
        $two = $this->api('staffReceipts', ['page' => 1])->json();

        $this->assertCount(20, $one['receipts']);
        $this->assertTrue($one['more']);
        $this->assertSame(21, $one['total']);
        $this->assertCount(1, $two['receipts']);
        $this->assertFalse($two['more']);
    }

    public function test_receipts_list_is_refused_to_a_customer_an_outside_shop_and_a_tickets_only_helper(): void
    {
        $this->receipt();

        $this->api('staffReceipts', as: self::CUSTOMER)->assertForbidden();
        $this->api('staffReceipts', as: 777, token: self::OTHER_TOKEN)->assertUnauthorized();
        $this->api('staffReceipts', as: self::SUPPORT)->assertForbidden()->assertJsonPath('code', 'scope');
        $this->api('staffReceipts', as: self::FINANCE)->assertOk()->assertJsonPath('total', 1);
    }

    public function test_another_shops_receipts_are_never_listed(): void
    {
        $theirBuyer = BotUser::create(['tenant_id' => $this->other->id, 'telegram_id' => 5555]);
        $this->receipt(tenant: $this->other, buyer: $theirBuyer);

        $this->api('staffReceipts')->assertOk()->assertJsonPath('total', 0);
        $this->api('staffToday')->assertJsonPath('counts.receipts', 0);
    }

    // ── A1: receipts, the image ─────────────────────────────────────────

    public function test_the_receipt_photo_is_streamed_through_a_signed_link_bound_to_the_admin(): void
    {
        Storage::fake();
        Storage::put('receipts/a.png', 'PNGBYTES');
        [, $payment] = $this->receipt();
        $payment->update(['receipt_path' => 'receipts/a.png']);

        $url = $this->api('staffReceipts')->json('receipts.0.image');

        $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('PNGBYTES', $this->get($url)->getContent());
    }

    public function test_the_receipt_photo_refuses_unsigned_foreign_and_out_of_scope_links(): void
    {
        Storage::fake();
        Storage::put('receipts/a.png', 'PNGBYTES');
        [, $payment] = $this->receipt();
        $payment->update(['receipt_path' => 'receipts/a.png']);
        $expires = now()->addHour();

        // No signature.
        $this->get("/app/sa/staff/receipt/{$payment->id}?u={$this->people[self::ADMIN]->id}")->assertForbidden();

        // Signed for the customer's own id: a signature alone is no credential.
        $forCustomer = URL::temporarySignedRoute('miniapp.staffReceiptImage', $expires, ['slug' => 'sa', 'payment' => $payment->id, 'u' => $this->people[self::CUSTOMER]->id], absolute: false);
        $this->get($forCustomer)->assertForbidden();

        // Signed for a tickets-only admin: the scope is re-asked on the file route too.
        $forSupport = URL::temporarySignedRoute('miniapp.staffReceiptImage', $expires, ['slug' => 'sa', 'payment' => $payment->id, 'u' => $this->people[self::SUPPORT]->id], absolute: false);
        $this->get($forSupport)->assertForbidden();

        // Another shop's receipt, through this shop's admin link: 404, not bytes.
        $theirBuyer = BotUser::create(['tenant_id' => $this->other->id, 'telegram_id' => 5555]);
        [, $theirs] = $this->receipt(tenant: $this->other, buyer: $theirBuyer);
        $theirs->update(['receipt_path' => 'receipts/a.png']);
        $cross = URL::temporarySignedRoute('miniapp.staffReceiptImage', $expires, ['slug' => 'sa', 'payment' => $theirs->id, 'u' => $this->people[self::ADMIN]->id], absolute: false);
        $this->get($cross)->assertNotFound();
    }

    // ── A1: approve ─────────────────────────────────────────────────────

    public function test_approving_a_topup_receipt_credits_the_wallet_once_and_tells_the_customer(): void
    {
        [, $payment] = $this->receipt();

        $this->api('staffReceiptApprove', ['id' => $payment->id])->assertOk()
            ->assertJsonPath('status', 'confirmed')->assertJsonPath('topup', true);

        $this->assertSame(250000, $this->wallet());
        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(self::ADMIN, (int) $payment->fresh()->payload['approved_by']);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $this->tenant->id, 'action' => 'payment.approved', 'subject_id' => $payment->id]);
        $this->assertNotEmpty($this->sentTo(self::CUSTOMER), 'the customer was told nothing');
    }

    public function test_a_second_approval_changes_nothing_and_says_so(): void
    {
        [, $payment] = $this->receipt();
        $this->api('staffReceiptApprove', ['id' => $payment->id])->assertOk();

        $this->api('staffReceiptApprove', ['id' => $payment->id])->assertStatus(409)
            ->assertJsonPath('code', 'decided')->assertJsonPath('status', 'confirmed');

        $this->assertSame(250000, $this->wallet());
        $this->assertSame(1, AuditLog::where('action', 'payment.approved')->count());
    }

    public function test_an_approval_while_another_is_running_is_busy_and_moves_no_money(): void
    {
        [, $payment] = $this->receipt();
        $held = Cache::lock('miniapp:staffreceipt:'.$payment->id, 15);
        $this->assertTrue($held->get());

        $this->api('staffReceiptApprove', ['id' => $payment->id])->assertStatus(429);

        $this->assertSame(0, $this->wallet());
        $this->assertSame('pending', $payment->fresh()->status);
        $held->release();
    }

    public function test_approval_is_refused_to_a_customer_and_nothing_moves(): void
    {
        [, $payment] = $this->receipt();

        $this->api('staffReceiptApprove', ['id' => $payment->id], as: self::CUSTOMER)->assertForbidden();

        $this->assertSame(0, $this->wallet());
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, AuditLog::where('action', 'payment.approved')->count());
    }

    public function test_approval_is_refused_to_an_admin_of_another_shop(): void
    {
        [, $payment] = $this->receipt();

        $this->api('staffReceiptApprove', ['id' => $payment->id], as: 777, token: self::OTHER_TOKEN)->assertUnauthorized();

        // The other shop's own admin reaching for THIS shop's payment id through THEIR slug: not found.
        BotUser::create(['tenant_id' => $this->other->id, 'telegram_id' => 777, 'first_name' => 'B']);
        $this->api('staffReceiptApprove', ['id' => $payment->id], as: 777, slug: 'sb', token: self::OTHER_TOKEN)->assertNotFound();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, $this->wallet());
    }

    public function test_a_helper_outside_finance_cannot_approve_but_the_finance_helper_can(): void
    {
        [, $payment] = $this->receipt();

        $this->api('staffReceiptApprove', ['id' => $payment->id], as: self::SUPPORT)->assertForbidden();
        $this->assertSame('pending', $payment->fresh()->status);

        $this->api('staffReceiptApprove', ['id' => $payment->id], as: self::FINANCE)->assertOk();
        $this->assertSame('confirmed', $payment->fresh()->status);
    }

    public function test_when_nobody_holds_finance_every_admin_may_review_as_in_the_bot(): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, [
            'admin_scopes' => [(string) self::FINANCE => ['tickets'], (string) self::SUPPORT => ['tickets'], (string) self::ADMIN => ['tickets']],
        ])]);
        [, $payment] = $this->receipt();

        // ReceiptReview::reviewers() falls back to every admin; the list still wants `finance`.
        $this->api('staffReceiptApprove', ['id' => $payment->id], as: self::SUPPORT)->assertOk();
        $this->assertSame('confirmed', $payment->fresh()->status);
    }

    public function test_an_order_already_paid_another_way_is_not_confirmed_by_the_receipt(): void
    {
        [$order, $payment] = $this->receipt(topup: false);
        $order->update(['status' => 'paid']);

        $this->api('staffReceiptApprove', ['id' => $payment->id])->assertStatus(409)->assertJsonPath('code', 'order_settled');

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertStringContainsString('قبلاً از راه دیگری پرداخت شده', $this->api('staffReceiptApprove', ['id' => $payment->id])->json('error'));
    }

    public function test_a_receipt_id_from_nowhere_is_not_found(): void
    {
        $this->api('staffReceiptApprove', ['id' => 99999])->assertNotFound();
        $this->api('staffReceiptApprove', ['id' => ['x']])->assertNotFound();
    }

    // ── A1: reject ──────────────────────────────────────────────────────

    public function test_rejecting_with_a_canned_reason_cancels_the_order_and_tells_the_customer(): void
    {
        [$order, $payment] = $this->receipt(topup: false);

        $this->api('staffReceiptReject', ['id' => $payment->id, 'reason' => 'amount'])->assertOk()
            ->assertJsonPath('status', 'rejected')->assertJsonPath('blocked', false);

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame('canceled', $order->fresh()->status);
        $this->assertFalse($this->people[self::CUSTOMER]->fresh()->is_banned);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.rejected', 'subject_id' => $payment->id]);
        $this->assertStringContainsString('رد شد', implode("\n", $this->sentTo(self::CUSTOMER)));
        $this->assertSame(0, $this->wallet());
    }

    public function test_reject_and_block_bans_the_customer_for_a_fraud_reason_only(): void
    {
        [, $payment] = $this->receipt();

        // Not offered beside a correctable reason, so not accepted: nothing changes.
        $this->api('staffReceiptReject', ['id' => $payment->id, 'reason' => 'amount', 'block' => true])->assertStatus(422)->assertJsonPath('code', 'block');
        $this->assertSame('pending', $payment->fresh()->status);

        $this->api('staffReceiptReject', ['id' => $payment->id, 'reason' => 'fake', 'block' => true])->assertOk()->assertJsonPath('blocked', true);
        $this->assertTrue($this->people[self::CUSTOMER]->fresh()->is_banned);
    }

    public function test_an_admins_own_account_is_not_blocked_by_reject_and_block(): void
    {
        [, $payment] = $this->receipt(buyer: $this->people[self::SUPPORT]);

        $this->api('staffReceiptReject', ['id' => $payment->id, 'reason' => 'fake', 'block' => true])->assertOk()
            ->assertJsonPath('blocked', false)->assertJsonPath('adminProtected', true);

        $this->assertFalse($this->people[self::SUPPORT]->fresh()->is_banned);
        $this->assertSame('failed', $payment->fresh()->status);
    }

    public function test_reject_refuses_an_unknown_reason_a_second_tap_and_every_outsider(): void
    {
        [$order, $payment] = $this->receipt(topup: false);

        $this->api('staffReceiptReject', ['id' => $payment->id, 'reason' => 'made-up'])->assertStatus(422)->assertJsonPath('code', 'reason');
        $this->api('staffReceiptReject', ['id' => $payment->id, 'reason' => 'amount'], as: self::CUSTOMER)->assertForbidden();
        $this->api('staffReceiptReject', ['id' => $payment->id, 'reason' => 'amount'], as: self::SUPPORT)->assertForbidden();
        $this->api('staffReceiptReject', ['id' => $payment->id, 'reason' => 'amount'], as: 777, token: self::OTHER_TOKEN)->assertUnauthorized();
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);

        $this->api('staffReceiptReject', ['id' => $payment->id, 'reason' => 'amount'])->assertOk();
        $this->api('staffReceiptReject', ['id' => $payment->id, 'reason' => 'amount'])->assertStatus(409)->assertJsonPath('code', 'decided');
        $this->assertSame(1, AuditLog::where('action', 'payment.rejected')->count());
    }

    // ── A5: refund requests ─────────────────────────────────────────────

    /** @return array{0: RefundRequest, 1: Account, 2: Order} a 10 000 Toman service, half used, with an open request */
    private function refundRequest(?Tenant $tenant = null, ?BotUser $buyer = null): array
    {
        $tenant ??= $this->tenant;
        $buyer ??= $this->people[self::CUSTOMER];
        $panel = Panel::create(['tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1', 'base_url' => 'http://p'.$tenant->id.'.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'type' => 'new', 'status' => 'active',
            'amount' => 10000, 'currency' => 'IRT', 'meta' => [], 'tracking_number' => 'R'.random_int(100000, 999999),
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'svc'.random_int(1, 99999), 'data_limit_gb' => 10.0, 'used_traffic_bytes' => 5 * 1073741824,
            'status' => 'active', 'expires_at' => null,
        ]);
        $request = RefundRequest::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'order_id' => $order->id, 'account_id' => $account->id,
            'reason' => 'سرویس کار نمی‌کند', 'status' => 'pending',
        ]);

        return [$request, $account, $order];
    }

    public function test_refunds_list_the_open_requests_with_the_suggested_share(): void
    {
        [$request] = $this->refundRequest();

        $json = $this->api('staffRefunds')->assertOk()->json();

        $this->assertTrue($json['offered']);
        $this->assertSame(1, $json['total']);
        $row = $json['requests'][0];
        $this->assertSame($request->id, $row['id']);
        $this->assertSame(10000, $row['paid']);
        $this->assertSame(5000, $row['suggested']);
        $this->assertTrue($row['canFull']);
        $this->assertSame('سرویس کار نمی‌کند', $row['reason']);
    }

    public function test_refunds_say_when_the_shop_has_the_feature_off(): void
    {
        $this->tenant->update(['switches' => ['refund_request' => false]]);

        $this->api('staffRefunds')->assertOk()->assertJsonPath('offered', false);
    }

    public function test_refunds_are_refused_outside_finance_and_to_outsiders(): void
    {
        $this->refundRequest();

        $this->api('staffRefunds', as: self::CUSTOMER)->assertForbidden();
        $this->api('staffRefunds', as: self::SUPPORT)->assertForbidden()->assertJsonPath('code', 'scope');
        $this->api('staffRefunds', as: 777, token: self::OTHER_TOKEN)->assertUnauthorized();
        $this->api('staffRefunds', as: self::FINANCE)->assertOk()->assertJsonPath('total', 1);
    }

    public function test_approving_the_suggested_share_pays_it_and_closes_the_request(): void
    {
        [$request, $account, $order] = $this->refundRequest();

        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'approve'])->assertOk()
            ->assertJsonPath('refunded', 5000)->assertJsonPath('partial', true)
            ->assertJsonPath('request.status', 'approved');

        $this->assertSame(5000, $this->wallet());
        $this->assertNull(Account::find($account->id));
        $this->assertSame('refunded', $order->fresh()->status);
        $this->assertSame(self::ADMIN, (int) $request->fresh()->decided_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'refund_request.approved', 'subject_id' => $request->id]);
        $this->assertStringContainsString('تأیید شد', implode("\n", $this->sentTo(self::CUSTOMER)));
    }

    public function test_approving_the_whole_price_pays_all_of_it(): void
    {
        [$request] = $this->refundRequest();

        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'full'])->assertOk()->assertJsonPath('refunded', 10000);

        $this->assertSame(10000, $this->wallet());
    }

    public function test_a_second_decision_does_not_pay_twice(): void
    {
        [$request] = $this->refundRequest();
        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'approve'])->assertOk();

        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'full'])->assertStatus(409)
            ->assertJsonPath('code', 'decided')->assertJsonPath('request.status', 'approved');

        $this->assertSame(5000, $this->wallet());
    }

    public function test_rejecting_sends_the_note_and_leaves_the_service(): void
    {
        [$request, $account, $order] = $this->refundRequest();

        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'reject', 'note' => 'بیش از نیمی از حجم مصرف شده'])->assertOk()
            ->assertJsonPath('request.status', 'rejected');

        $this->assertSame('rejected', $request->fresh()->status);
        $this->assertSame('بیش از نیمی از حجم مصرف شده', $request->fresh()->note);
        $this->assertNotNull(Account::find($account->id));
        $this->assertSame('active', $order->fresh()->status);
        $this->assertSame(0, $this->wallet());
        $this->assertStringContainsString('بیش از نیمی از حجم مصرف شده', implode("\n", $this->sentTo(self::CUSTOMER)));
        $this->assertDatabaseHas('audit_logs', ['action' => 'refund_request.rejected', 'subject_id' => $request->id]);

        // A rejection after a rejection is the second tap, not a new decision.
        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'reject'])->assertStatus(409);
    }

    public function test_the_refund_queue_offers_the_bots_canned_reasons_and_one_rejects_with_its_text(): void
    {
        [$request] = $this->refundRequest();

        $reasons = $this->api('staffRefunds')->assertOk()->json('reasons');
        $this->assertSame(array_keys(RefundRequestScreen::REASONS), array_column($reasons, 'code'));

        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'reject', 'note' => $reasons[0]['text']])->assertOk();
        $this->assertSame($reasons[0]['text'], $request->fresh()->note);
        $this->assertStringContainsString($reasons[0]['text'], implode("\n", $this->sentTo(self::CUSTOMER)));
    }

    public function test_a_partial_approval_is_refused_once_the_service_is_gone(): void
    {
        [$request, $account] = $this->refundRequest();
        $account->delete();

        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'approve'])->assertStatus(422)->assertJsonPath('code', 'need_full');

        $this->assertSame(0, $this->wallet());
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_a_decision_with_an_invalid_value_or_a_missing_request_changes_nothing(): void
    {
        [$request] = $this->refundRequest();

        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'refund-everything'])->assertStatus(422);
        $this->api('staffRefundDecide', ['id' => 99999, 'decision' => 'full'])->assertNotFound();

        $this->assertSame('pending', $request->fresh()->status);
        $this->assertSame(0, $this->wallet());
    }

    public function test_a_decision_is_busy_while_another_runs_on_the_same_request(): void
    {
        [$request] = $this->refundRequest();
        $held = Cache::lock('miniapp:staffrefund:'.$request->id, 15);
        $this->assertTrue($held->get());

        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'full'])->assertStatus(429);

        $this->assertSame(0, $this->wallet());
        $held->release();
    }

    public function test_refund_decisions_are_refused_to_outsiders_and_cannot_cross_shops(): void
    {
        [$request, $account] = $this->refundRequest();

        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'full'], as: self::CUSTOMER)->assertForbidden();
        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'full'], as: self::SUPPORT)->assertForbidden();
        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'full'], as: 777, token: self::OTHER_TOKEN)->assertUnauthorized();

        BotUser::create(['tenant_id' => $this->other->id, 'telegram_id' => 777, 'first_name' => 'B']);
        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'full'], as: 777, slug: 'sb', token: self::OTHER_TOKEN)->assertNotFound();

        $this->assertSame('pending', $request->fresh()->status);
        $this->assertNotNull(Account::find($account->id));
        $this->assertSame(0, $this->wallet());
    }

    public function test_an_approval_the_operator_confirmed_at_another_amount_refunds_nothing(): void
    {
        [$request, $account, $order] = $this->refundRequest();

        // The page showed 9999; the recomputed pro-rata share is 5000.
        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'approve', 'expect' => 9999])
            ->assertStatus(409)->assertJsonPath('code', 'amount_changed')->assertJsonPath('request.status', 'pending');

        $this->assertSame(0, $this->wallet());
        $this->assertNotNull(Account::find($account->id));
        $this->assertTrue($request->fresh()->isPending());

        // The figure that matches goes through.
        $this->api('staffRefundDecide', ['id' => $request->id, 'decision' => 'approve', 'expect' => 5000])->assertOk()->assertJsonPath('refunded', 5000);
    }
}
