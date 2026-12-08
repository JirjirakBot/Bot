<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\ReplacementRequest;
use App\Models\Tenant;
use App\Services\Provisioning\ProvisioningService;
use App\Support\Replacements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🔁 تعویض» — the remedy a dead pre-made config actually needs.
 *
 * Stock dies: a config is filtered, the account behind it is closed, it stops working. Until now the
 * customer's only route through the bot was «♻️ درخواست بازگشت وجه», which is the wrong remedy for
 * both sides — it costs the seller the whole price for a problem that costs them one item of stock,
 * and it costs the customer their service when what they wanted was a working one.
 *
 * Three properties carry the design:
 *
 *   • the expiry is NEVER shortened — they paid for that time, so a replacement that could not cover
 *     it is refused rather than quietly handed over
 *   • the dead item is kept (`replaced_at`), because that row is the record of what they held
 *   • a refusal always carries its reason, since «رد شد» on its own is the answer that becomes a
 *     ticket
 */
class ReplacementRequestTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 8801;

    private const BUYER = 8802;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private int $shops = 0;

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "rep{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:REP{$n}", 'bot_username' => "repbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Ali']);

        return $tenant;
    }

    private function product(Tenant $tenant, int $warranty = 7): Plan
    {
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'آماده', 'is_visible' => true]);

        return Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'کانفیگ آماده',
            'data_limit_gb' => 30, 'duration_days' => 30, 'price_retail' => 90000,
            'is_active' => true, 'is_manual' => true, 'visibility' => 'public',
            'warranty_days' => $warranty,
        ]);
    }

    private function stock(Tenant $tenant, Plan $plan, string $config, array $attrs = []): ManualConfig
    {
        return ManualConfig::create(array_merge([
            'tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => $config,
        ], $attrs));
    }

    private function buyer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::BUYER)->firstOrFail();
    }

    /** Sell one item from the pool the way a paid order does. */
    private function sell(Tenant $tenant, Plan $plan): Account
    {
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->buyer($tenant)->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 90000, 'currency' => 'IRT', 'meta' => [],
        ]);

        $claim = new \ReflectionMethod(ProvisioningService::class, 'claimManualConfig');
        $claim->setAccessible(true);

        return $claim->invoke(app(ProvisioningService::class), $order, $plan);
    }

    /** A service, a warranty, and a spare in the pool — the ordinary case. */
    private function world(int $warranty = 7, bool $spare = true): array
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant, $warranty);
        $this->stock($tenant, $plan, 'vless://dead@host:443#dead');
        if ($spare) {
            $this->stock($tenant, $plan, 'vless://fresh@host:443#fresh');
        }
        $account = $this->sell($tenant, $plan);

        return [$tenant, $plan, $account];
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => $from === self::ADMIN ? 'Admin' : 'Ali'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => $from === self::ADMIN ? 'Admin' : 'Ali'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => $from === self::ADMIN ? 'Admin' : 'Ali'],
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

    /** File a request the way a customer does. */
    private function request(Tenant $tenant, Account $account, string $why = 'وصل نمی‌شود'): ReplacementRequest
    {
        $this->tap($tenant, "repgo:{$account->id}", from: self::BUYER);
        $this->type($tenant, $why, from: self::BUYER);

        return ReplacementRequest::where('account_id', $account->id)->latest('id')->firstOrFail();
    }

    // ── the customer's side ─────────────────────────────────────────────

    public function test_the_button_is_absent_until_the_product_offers_a_warranty(): void
    {
        [$tenant, , $account] = $this->world(warranty: 0);

        $this->assertStringNotContainsString("repask:{$account->id}", $this->tap($tenant, "svcmore:{$account->id}", from: self::BUYER));
    }

    public function test_a_warranted_product_offers_it_above_the_refund(): void
    {
        [$tenant, , $account] = $this->world();
        // Both remedies on one card is the case worth pinning: a customer reading top-to-bottom must
        // meet the one that keeps their service before the one that ends it.
        $tenant->update(['switches' => ['refund_request' => true]]);

        $body = $this->tap($tenant->fresh(), "svcmore:{$account->id}", from: self::BUYER);

        $this->assertStringContainsString("repask:{$account->id}", $body);
        $this->assertLessThan(
            strpos($body, 'svcref:'),
            strpos($body, 'repask:'),
            'the cheaper remedy is the one to offer first',
        );
    }

    /**
     * A panel-backed service already has «🔄 تعویض لینک», which rotates the credential in one tap.
     *
     * Offering a replacement REQUEST beside it would be a slower way to do something the customer
     * can already do for themselves, and a queue for the seller that need not exist.
     */
    public function test_a_panel_backed_service_is_never_offered_a_replacement(): void
    {
        $tenant = $this->shop();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'DE',
            'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $plan = $this->product($tenant);
        $plan->update(['is_manual' => false]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->buyer($tenant)->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 90000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->buyer($tenant)->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'external_id' => 'e1', 'sub_token' => 't1',
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 30,
            'expires_at' => now()->addMonth(),
        ]);

        $body = $this->tap($tenant, "svcmore:{$account->id}", from: self::BUYER);

        $this->assertStringNotContainsString("repask:{$account->id}", $body);
        $this->assertStringContainsString("svcrevoke:{$account->id}", $body, 'they rotate it themselves instead');
    }

    public function test_the_warranty_expires_and_says_so(): void
    {
        [$tenant, , $account] = $this->world(warranty: 3);
        $account->update(['created_at' => now()->subDays(10)]);

        $body = $this->tap($tenant, "repask:{$account->id}", from: self::BUYER);

        $this->assertStringContainsString('مهلت گارانتی', $body);
        $this->assertStringContainsString("svc:{$account->id}", $body, 'with a way back rather than a dead screen');
    }

    public function test_the_offer_states_that_the_expiry_will_not_move(): void
    {
        [$tenant, , $account] = $this->world();

        $body = $this->tap($tenant, "repask:{$account->id}", from: self::BUYER);

        $this->assertStringContainsString('تاریخ انقضای سرویس شما تغییر نمی‌کند', $body);
        $this->assertStringContainsString("repgo:{$account->id}", $body);
    }

    public function test_the_request_records_the_customers_own_words(): void
    {
        [$tenant, , $account] = $this->world();

        $request = $this->request($tenant, $account, 'از دیروز وصل نمی‌شود');

        $this->assertSame('pending', $request->status);
        $this->assertSame('از دیروز وصل نمی‌شود', $request->reason);
        $this->assertSame($this->buyer($tenant)->id, (int) $request->bot_user_id);
    }

    public function test_an_empty_explanation_is_asked_for_again(): void
    {
        [$tenant, , $account] = $this->world();

        $this->tap($tenant, "repgo:{$account->id}", from: self::BUYER);
        $body = $this->type($tenant, '   ', from: self::BUYER);

        $this->assertStringContainsString('توضیح خالی بود', $body);
        $this->assertSame(0, ReplacementRequest::count());
    }

    public function test_a_second_request_is_refused_while_the_first_is_open(): void
    {
        [$tenant, , $account] = $this->world();
        $this->request($tenant, $account);

        $body = $this->tap($tenant, "repask:{$account->id}", from: self::BUYER);

        $this->assertStringContainsString('در انتظار بررسی', $body);
        $this->assertSame(1, ReplacementRequest::count());
    }

    public function test_a_warranty_that_lapsed_between_the_prompt_and_the_answer_still_refuses(): void
    {
        [$tenant, , $account] = $this->world(warranty: 3);

        $this->tap($tenant, "repgo:{$account->id}", from: self::BUYER);
        $account->update(['created_at' => now()->subDays(10)]);
        $body = $this->type($tenant, 'خراب است', from: self::BUYER);

        $this->assertSame(0, ReplacementRequest::count());
        $this->assertStringContainsString('مهلت گارانتی', $body);
    }

    public function test_a_customer_cannot_file_against_somebody_elses_service(): void
    {
        [$tenant, , $account] = $this->world();

        $this->tap($tenant, "repgo:{$account->id}", from: self::ADMIN);
        $this->type($tenant, 'مال من نیست', from: self::ADMIN);

        $this->assertSame(0, ReplacementRequest::count());
    }

    // ── the seller's side ───────────────────────────────────────────────

    public function test_approving_swaps_the_credential_and_keeps_the_expiry(): void
    {
        [$tenant, , $account] = $this->world();
        $expiry = $account->expires_at->toDateTimeString();
        $request = $this->request($tenant, $account);

        $body = $this->tap($tenant, "repok:{$request->id}");

        $fresh = $account->fresh();
        $this->assertSame(['vless://fresh@host:443#fresh'], $fresh->configs);
        $this->assertSame($expiry, $fresh->expires_at->toDateTimeString(), 'they paid for that time');
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertStringContainsString('تعویض شد', $body);
    }

    public function test_the_customer_is_sent_the_new_config(): void
    {
        [$tenant, , $account] = $this->world();
        $request = $this->request($tenant, $account);

        $body = $this->tap($tenant, "repok:{$request->id}");

        $this->assertStringContainsString('"chat_id":'.self::BUYER, $body);
        $this->assertStringContainsString('vless://fresh@host:443', $body);
        $this->assertStringContainsString('کانفیگ قبلی دیگر کار نمی‌کند', $body);
    }

    /** That row is the record of what the customer held; support conversations are about it. */
    public function test_the_dead_item_is_kept_and_marked_rather_than_deleted(): void
    {
        [$tenant, $plan, $account] = $this->world();
        $request = $this->request($tenant, $account);

        $this->tap($tenant, "repok:{$request->id}");

        $dead = ManualConfig::where('plan_id', $plan->id)->where('config', 'vless://dead@host:443#dead')->first();
        $this->assertNotNull($dead, 'the record of what they held has to survive');
        $this->assertNotNull($dead->replaced_at);
    }

    public function test_the_replacement_leaves_the_pool_so_it_cannot_be_sold_twice(): void
    {
        [$tenant, $plan, $account] = $this->world();
        $request = $this->request($tenant, $account);

        $this->tap($tenant, "repok:{$request->id}");

        $fresh = ManualConfig::where('plan_id', $plan->id)->where('config', 'vless://fresh@host:443#fresh')->first();
        $this->assertNotNull($fresh->sold_at);
        $this->assertSame((int) $account->order_id, (int) $fresh->order_id, 'the service and its purchase stay one chain');
    }

    /**
     * A replacement that dies before the service does would turn one warranty claim into two.
     *
     * The second one arrives as «باز هم خراب شد», which reads as the shop having sold the same fault
     * twice — so the approval is refused with a reason the seller can act on instead.
     */
    public function test_stock_that_cannot_cover_the_remaining_time_is_not_offered(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->stock($tenant, $plan, 'vless://dead@host:443#dead');
        $account = $this->sell($tenant, $plan);
        // The only spare dies a week before the customer's service does.
        $this->stock($tenant, $plan, 'vless://short@host:443#short', [
            'expires_on' => $account->expires_at->copy()->subWeek()->toDateString(),
        ]);

        $request = $this->request($tenant, $account);
        $card = $this->tap($tenant, "rep:{$request->id}");

        $this->assertStringContainsString('کانفیگی که تا تاریخ انقضای این سرویس اعتبار داشته باشد نیست', $card);
        $this->assertStringNotContainsString("repok:{$request->id}", $card, 'and no approve button to fail on');
    }

    public function test_an_empty_pool_refuses_the_approval_rather_than_half_doing_it(): void
    {
        [$tenant, , $account] = $this->world(spare: false);
        $request = $this->request($tenant, $account);

        $body = $this->tap($tenant, "repok:{$request->id}");

        $this->assertStringContainsString('انبار این محصول خالی', $body);
        $this->assertSame('pending', $request->fresh()->status);
        $this->assertSame(['vless://dead@host:443#dead'], $account->fresh()->configs);
    }

    public function test_rejecting_asks_for_a_reason_and_sends_it_to_the_customer(): void
    {
        [$tenant, , $account] = $this->world();
        $request = $this->request($tenant, $account);

        $this->tap($tenant, "repnoask:{$request->id}");
        $body = $this->type($tenant, 'کانفیگ روی دستگاه دیگری تست شد و کار می‌کند');

        $this->assertSame('rejected', $request->fresh()->status);
        $this->assertStringContainsString('"chat_id":'.self::BUYER, $body);
        $this->assertStringContainsString('روی دستگاه دیگری تست شد', $body, '«رد شد» on its own is the answer that becomes a ticket');
        $this->assertSame(['vless://dead@host:443#dead'], $account->fresh()->configs, 'a rejection changes nothing');
    }

    public function test_an_empty_rejection_reason_is_asked_for_again(): void
    {
        [$tenant, , $account] = $this->world();
        $request = $this->request($tenant, $account);

        $this->tap($tenant, "repnoask:{$request->id}");
        $body = $this->type($tenant, '  ');

        $this->assertSame('pending', $request->fresh()->status);
        $this->assertStringContainsString('دلیل خالی بود', $body);
    }

    public function test_a_decided_request_cannot_be_decided_again(): void
    {
        [$tenant, , $account] = $this->world();
        $request = $this->request($tenant, $account);
        $this->tap($tenant, "repok:{$request->id}");

        $body = $this->tap($tenant, "repok:{$request->id}");

        $this->assertStringContainsString('قبلاً بررسی شده', $body);
    }

    public function test_the_queue_lists_what_is_waiting_oldest_first(): void
    {
        [$tenant, , $account] = $this->world();
        $this->request($tenant, $account, 'اولی');

        $body = $this->tap($tenant, 'admin:replacements');

        $this->assertStringContainsString('اولی', $body);
        $this->assertStringContainsString('Ali', $body);
    }

    public function test_an_empty_queue_says_so(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('درخواست تعویضی در انتظار بررسی نیست', $this->tap($tenant, 'admin:replacements'));
    }

    public function test_the_swap_is_recorded(): void
    {
        [$tenant, , $account] = $this->world();
        $request = $this->request($tenant, $account);

        $this->tap($tenant, "repok:{$request->id}");

        $log = AuditLog::where('tenant_id', $tenant->id)->where('action', 'replacement.approved')->first();
        $this->assertNotNull($log);
        $this->assertSame(self::ADMIN, (int) $log->actor_id);
    }

    // ── nobody else decides anything ───────────────────────────────────

    public function test_a_customer_cannot_approve_their_own_request(): void
    {
        [$tenant, , $account] = $this->world();
        $request = $this->request($tenant, $account);

        $this->tap($tenant, "repok:{$request->id}", from: self::BUYER);

        $this->assertSame('pending', $request->fresh()->status);
        $this->assertSame(['vless://dead@host:443#dead'], $account->fresh()->configs);
    }

    public function test_another_shops_request_cannot_be_opened_or_decided(): void
    {
        $mine = $this->shop();
        [$other, , $account] = $this->world();
        $request = $this->request($other, $account);

        $body = $this->tap($mine, "rep:{$request->id}");

        $this->assertStringContainsString('پیدا نشد', $body);
        $this->tap($mine, "repok:{$request->id}");
        $this->assertSame('pending', $request->fresh()->status);
    }

    // ── the item's file, and a service that never expires ──────────────

    /**
     * The spare's file replaces the dead item's on the service. Left as it was, «📎 دریافت فایل»
     * would keep handing out the retired item's file beside a credential it no longer belongs to.
     */
    public function test_an_approved_swap_carries_the_new_items_file_and_drops_the_old_one(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->stock($tenant, $plan, 'acct-dead', ['file_id' => 'OLD-FILE', 'file_name' => 'old.ovpn']);
        $this->stock($tenant, $plan, 'acct-fresh', ['file_id' => 'NEW-FILE', 'file_name' => 'new.ovpn']);
        $account = $this->sell($tenant, $plan);
        $this->assertSame('OLD-FILE', $account->meta['file_id'] ?? null);
        $request = $this->request($tenant, $account);

        $body = $this->tap($tenant, "repok:{$request->id}");

        $meta = $account->fresh()->meta;
        $this->assertSame('NEW-FILE', $meta['file_id'] ?? null);
        $this->assertSame('new.ovpn', $meta['file_name'] ?? null);
        $this->assertStringContainsString('NEW-FILE', $body, 'and the customer is sent it');
        $this->assertStringNotContainsString('OLD-FILE', $body);
    }

    public function test_a_spare_without_a_file_clears_the_old_one(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->stock($tenant, $plan, 'acct-dead', ['file_id' => 'OLD-FILE', 'file_name' => 'old.ovpn']);
        $this->stock($tenant, $plan, 'acct-fresh');
        $account = $this->sell($tenant, $plan);
        $request = $this->request($tenant, $account);

        $this->tap($tenant, "repok:{$request->id}");

        $this->assertArrayNotHasKey('file_id', $account->fresh()->meta);
    }

    /**
     * Nothing dated can cover «forever». For a service with no expiry only undated stock qualifies —
     * and the soonest-first ordering the pool sells in would otherwise have picked exactly the item
     * that dies first.
     */
    public function test_a_service_that_never_expires_is_given_undated_stock_only(): void
    {
        $tenant = $this->shop();
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => Category::create(['tenant_id' => $tenant->id, 'name' => 'x', 'is_visible' => true])->id,
            'name' => 'بی‌انقضا', 'duration_days' => 0, 'price_retail' => 90000,
            'is_active' => true, 'is_manual' => true, 'visibility' => 'public', 'warranty_days' => 7,
        ]);
        $this->stock($tenant, $plan, 'vless://dead@host:443#dead');
        $account = $this->sell($tenant, $plan);
        $this->assertNull($account->expires_at);
        $this->stock($tenant, $plan, 'vless://dated@host:443#dated', ['expires_on' => now()->addDays(60)->toDateString()]);
        $this->stock($tenant, $plan, 'vless://forever@host:443#forever');

        $this->assertSame('vless://forever@host:443#forever', Replacements::replacementFor($account)?->config);
    }
}
