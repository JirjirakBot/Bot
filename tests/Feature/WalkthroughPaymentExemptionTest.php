<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\Exemptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Walkthrough — «🆓 معافیت از پرداخت»: the admin's panel (toggles, 💾, discard by leaving, ↩️
 * default), the reseller's panel, «🆓 خریدهای معاف» at the size a busy shop reaches, the free option
 * on the invoice of every kind of order, the exempt reseller's stock choice, the trial bypass — and
 * the stale and doubled taps each of them meets on a phone.
 */
class WalkthroughPaymentExemptionTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 7801;

    private const SCOPED = 7802;

    private const CUSTOMER = 7803;

    private const RESELLER = 7804;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => Nutgram::fake());

        $this->tenant = Tenant::create([
            'slug' => 'walkexm', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:WEXM', 'bot_username' => 'walkexmbot',
            'branding' => [
                'name' => 'Shop',
                'admin_ids' => [self::OWNER, self::SCOPED],
                'admin_scopes' => [(string) self::SCOPED => ['tickets']],
            ],
            'switches' => ['service_name' => false],
        ]);
        foreach ([self::OWNER => 'Owner', self::SCOPED => 'Scoped', self::CUSTOMER => 'Cust <b>&', self::RESELLER => 'Sara <b>&'] as $id => $name) {
            BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => $id, 'first_name' => $name]);
        }
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function user(int $telegramId, ?Tenant $tenant = null): BotUser
    {
        return BotUser::where('tenant_id', ($tenant ?? $this->tenant)->id)->where('telegram_id', $telegramId)->firstOrFail();
    }

    private function node(?Tenant $tenant = null): Location
    {
        $tenant ??= $this->tenant;
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P'.random_int(1, 99999),
            'base_url' => 'http://p.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);

        return Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
    }

    private function plan(array $attrs = [], ?Location $at = null): Plan
    {
        $category = Category::firstOrCreate(['tenant_id' => $this->tenant->id, 'name' => 'دسته <i>&'], ['is_visible' => true]);
        $plan = Plan::create(array_merge([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id,
            'name' => str_repeat('پلن بسیار بلند ', 5).'<b>&',
            'duration_days' => 30, 'data_limit_gb' => 30, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true, 'is_manual' => false,
        ], $attrs));
        if ($at) {
            $plan->locations()->sync([$at->id => ['price_delta' => 0]]);
        }

        return $plan;
    }

    private function reseller(array $attrs = []): Reseller
    {
        return Reseller::create(array_merge([
            'parent_tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user(self::RESELLER)->id,
            'status' => 'active', 'tier' => 'normal', 'credit' => 500000, 'discount_percent' => 20,
        ], $attrs));
    }

    /** @return array{0: Tenant, 1: Reseller, 2: Plan, 3: Location} */
    private function resellerBot(): array
    {
        $reseller = $this->reseller();
        $sub = Tenant::create([
            'slug' => 'walkexm-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $this->tenant->id, 'reseller_id' => $reseller->id, 'currency' => 'IRT',
            'bot_token' => '2:WSUB', 'bot_username' => 'walkexmsubbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::RESELLER]],
            'switches' => ['service_name' => false],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Sara <b>&']);
        $node = $this->node();
        $plan = $this->plan([], $node);

        return [$sub, $reseller, $plan, $node];
    }

    /** An active service of $buyer's on $plan, for the renew / add-on invoices. */
    private function service(BotUser $buyer, Plan $plan, Location $node): Account
    {
        $sold = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => ['location_id' => $node->id],
        ]);

        return Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'order_id' => $sold->id,
            'panel_id' => $node->panel_id, 'location_id' => $node->id, 'external_id' => 'u'.$sold->id,
            'status' => 'active', 'data_limit_gb' => 30, 'used_traffic_bytes' => 0, 'expires_at' => now()->addDays(10),
        ]);
    }

    private function freeButtonOf(int $orderId): ?string
    {
        return $this->buttonLabelFor("payexempt:{$orderId}");
    }

    // ── the admin's panel ───────────────────────────────────────────────

    public function test_the_admin_panel_toggles_saves_discards_and_resets(): void
    {
        $this->tap($this->tenant, 'admin:admins', self::OWNER);
        $this->assertButton('exmlog:0', 'the audit list is reachable from the team screen');
        $this->assertButton('admscopes:'.self::SCOPED);

        $this->tap($this->tenant, 'admscopes:'.self::SCOPED, self::OWNER);
        $this->assertStringContainsString('(۵ از ۵)', (string) $this->buttonLabelFor('admexm:'.self::SCOPED));

        $this->tap($this->tenant, 'admexm:'.self::SCOPED, self::OWNER);
        foreach (array_keys(Exemptions::KINDS) as $kind) {
            $this->assertStringStartsWith('✅', (string) $this->buttonLabelFor('admexmt:'.self::SCOPED.":{$kind}"), $kind);
        }
        $this->assertButton('admexms:'.self::SCOPED);
        $this->assertButton('admscopes:'.self::SCOPED, 'the way back');
        $this->assertNotContains('admexmd:'.self::SCOPED, $this->callbacks(), 'no reset while on the default');
        $this->assertStringContainsString('حالت پیش‌فرض', $this->screenText());

        // A tap edits the draft only; tapping it back leaves nothing unsaved.
        $this->tap($this->tenant, 'admexmt:'.self::SCOPED.':purchase', self::OWNER);
        $this->assertStringStartsWith('❌', (string) $this->buttonLabelFor('admexmt:'.self::SCOPED.':purchase'));
        $this->assertStringContainsString('تغییرات ذخیره‌نشده', $this->screenText());
        $this->assertSame(array_keys(Exemptions::KINDS), Exemptions::forAdmin($this->tenant->fresh(), self::SCOPED));
        $this->tap($this->tenant, 'admexmt:'.self::SCOPED.':purchase', self::OWNER);
        $this->assertStringNotContainsString('تغییرات ذخیره‌نشده', $this->screenText());

        // Two off, 💾.
        $this->tap($this->tenant, 'admexmt:'.self::SCOPED.':purchase', self::OWNER);
        $this->tap($this->tenant, 'admexmt:'.self::SCOPED.':trial', self::OWNER);
        $this->tap($this->tenant, 'admexms:'.self::SCOPED, self::OWNER);
        $this->assertStringContainsString('ذخیره شد', $this->alerts());
        $this->assertSame(['digital', 'renew', 'upgrade'], Exemptions::forAdmin($this->tenant->fresh(), self::SCOPED));
        $this->assertStringNotContainsString('تغییرات ذخیره‌نشده', $this->screenText());
        $this->assertButton('admexmd:'.self::SCOPED, 'a saved setting can go back to the default');
        $this->assertSame(1, AuditLog::where('action', 'admins.exemptions')->count());

        // Leaving without saving discards: the next visit starts from what is saved.
        $this->tap($this->tenant, 'admexmt:'.self::SCOPED.':renew', self::OWNER);
        $this->tap($this->tenant, 'admscopes:'.self::SCOPED, self::OWNER);
        $this->assertStringContainsString('(۳ از ۵)', (string) $this->buttonLabelFor('admexm:'.self::SCOPED));
        $this->tap($this->tenant, 'admexm:'.self::SCOPED, self::OWNER);
        $this->assertStringStartsWith('✅', (string) $this->buttonLabelFor('admexmt:'.self::SCOPED.':renew'));
        $this->assertStringNotContainsString('تغییرات ذخیره‌نشده', $this->screenText());

        // ↩️ default, and the doubled tap of it changes nothing further.
        $this->tap($this->tenant, 'admexmd:'.self::SCOPED, self::OWNER);
        $this->assertFalse(Exemptions::adminCustomised($this->tenant->fresh(), self::SCOPED));
        $this->assertNotContains('admexmd:'.self::SCOPED, $this->callbacks());
        $this->tap($this->tenant, 'admexmd:'.self::SCOPED, self::OWNER);
        $this->assertFalse(Exemptions::adminCustomised($this->tenant->fresh(), self::SCOPED));
        $this->assertSame(2, AuditLog::where('action', 'admins.exemptions')->count(), 'one save, one reset — the doubled reset audits nothing');
    }

    public function test_saving_with_nothing_changed_writes_nothing_and_keeps_the_default(): void
    {
        $this->tap($this->tenant, 'admexm:'.self::SCOPED, self::OWNER);
        $this->tap($this->tenant, 'admexms:'.self::SCOPED, self::OWNER);
        $this->tap($this->tenant, 'admexms:'.self::SCOPED, self::OWNER);

        $this->assertFalse(Exemptions::adminCustomised($this->tenant->fresh(), self::SCOPED), 'an unchanged 💾 is not a customisation');
        $this->assertSame(0, AuditLog::where('action', 'admins.exemptions')->count(), 'nothing changed, nothing to audit');
        $this->assertNotContains('admexmd:'.self::SCOPED, $this->callbacks());
    }

    public function test_a_save_from_an_older_panel_whose_draft_was_replaced_does_not_claim_success(): void
    {
        // Purchase switched off on SCOPED's panel…
        $this->tap($this->tenant, 'admexm:'.self::SCOPED, self::OWNER);
        $this->tap($this->tenant, 'admexmt:'.self::SCOPED.':purchase', self::OWNER);
        // …then another admin's panel opened, which starts a draft of its own.
        $this->tap($this->tenant, 'admexm:'.self::OWNER, self::OWNER);

        // 💾 on the first panel's message, still on screen above.
        $this->tap($this->tenant, 'admexms:'.self::SCOPED, self::OWNER);

        $this->assertContains(Exemptions::PURCHASE, Exemptions::forAdmin($this->tenant->fresh(), self::SCOPED), 'nothing saved that the admin did not see');
        $this->assertStringNotContainsString('ذخیره شد', $this->alerts(), 'and it does not say it saved');
        $this->assertStringStartsWith('✅', (string) $this->buttonLabelFor('admexmt:'.self::SCOPED.':purchase'), 'redrawn as it really is');
    }

    public function test_the_panel_for_someone_no_longer_an_admin_and_for_unknown_kinds_refuses(): void
    {
        $this->tap($this->tenant, 'admexm:'.self::SCOPED, self::OWNER);

        $branding = $this->tenant->branding;
        $branding['admin_ids'] = [self::OWNER];
        $this->tenant->update(['branding' => $branding]);

        foreach (['admexm:', 'admexmt:', 'admexms:', 'admexmd:'] as $prefix) {
            $data = $prefix.self::SCOPED.($prefix === 'admexmt:' ? ':purchase' : '');
            $this->tap($this->tenant, $data, self::OWNER);
            $this->assertStringContainsString('دیگر ادمین نیست', $this->alerts(), $data);
        }
        $this->assertArrayNotHasKey((string) self::SCOPED, $this->tenant->fresh()->branding['admin_exemptions'] ?? []);

        $this->tap($this->tenant, 'admexmt:'.self::OWNER.':<b>', self::OWNER);
        $this->assertStringContainsString('وجود ندارد', $this->alerts());
        $this->tap($this->tenant, 'admexm:abc', self::OWNER);
        $this->assertStringContainsString('دیگر ادمین نیست', $this->alerts());
    }

    public function test_a_scoped_admin_is_turned_away_at_every_step(): void
    {
        foreach (['admexm:'.self::SCOPED, 'admexmt:'.self::SCOPED.':purchase', 'admexms:'.self::SCOPED, 'admexmd:'.self::SCOPED] as $data) {
            $this->tap($this->tenant, $data, self::SCOPED);
            $this->assertNotContains('admexms:'.self::SCOPED, $this->callbacks(), $data);
        }
        $this->assertFalse(Exemptions::adminCustomised($this->tenant->fresh(), self::SCOPED));
    }

    // ── the reseller's panel ────────────────────────────────────────────

    public function test_the_reseller_panel_from_the_resellers_page(): void
    {
        $reseller = $this->reseller();

        $this->tap($this->tenant, 'admin:resellers', self::OWNER);
        $this->assertButton("adminres:{$reseller->id}");
        $this->tap($this->tenant, "adminres:{$reseller->id}", self::OWNER);
        $this->assertStringContainsString('ندارد', (string) $this->buttonLabelFor("resexm:{$reseller->id}"));

        $this->tap($this->tenant, "resexm:{$reseller->id}", self::OWNER);
        $this->assertStringContainsString('Sara <b>&', $this->screenText(), 'the name shown as written, plain text');
        foreach (array_keys(Exemptions::KINDS) as $kind) {
            $this->assertStringStartsWith('❌', (string) $this->buttonLabelFor("resexmt:{$reseller->id}:{$kind}"), $kind);
        }
        $this->assertButton("adminres:{$reseller->id}");

        $this->tap($this->tenant, "resexmt:{$reseller->id}:purchase", self::OWNER);
        $this->assertStringContainsString('تغییرات ذخیره‌نشده', $this->screenText());
        $this->assertSame([], Exemptions::forReseller($reseller->fresh()));
        $this->tap($this->tenant, "resexms:{$reseller->id}", self::OWNER);
        $this->assertSame([Exemptions::PURCHASE], Exemptions::forReseller($reseller->fresh()));
        $this->assertStringContainsString('ذخیره شد', $this->alerts());

        $this->tap($this->tenant, "adminres:{$reseller->id}", self::OWNER);
        $this->assertStringContainsString('(۱ از ۵)', (string) $this->buttonLabelFor("resexm:{$reseller->id}"));

        // Deleted meanwhile: every stale button says so.
        $id = $reseller->id;
        $reseller->delete();
        foreach (["resexm:{$id}", "resexmt:{$id}:purchase", "resexms:{$id}"] as $data) {
            $this->tap($this->tenant, $data, self::OWNER);
            $this->assertStringContainsString('پیدا نشد', $this->alerts(), $data);
        }
    }

    // ── «🆓 خریدهای معاف» ────────────────────────────────────────────────

    public function test_the_exempt_list_pages_a_busy_shop_within_telegrams_limits(): void
    {
        $owner = $this->user(self::OWNER);
        $owner->update(['first_name' => str_repeat('نام بسیار بلند ادمین ', 6).'<b>&']);
        $plan = $this->plan();
        for ($i = 0; $i < 45; $i++) {
            Order::create([
                'tenant_id' => $this->tenant->id, 'bot_user_id' => $owner->id, 'plan_id' => $i % 3 === 0 ? null : $plan->id,
                'type' => $i % 2 ? 'renew' : 'new', 'status' => 'active', 'amount' => 0, 'currency' => 'IRT',
                'meta' => [
                    'exempt_free' => true,
                    'custom' => $i % 3 === 0,
                    'exempt' => ['by' => self::OWNER, 'role' => 'admin', 'kind' => $i % 2 ? 'renew' : 'purchase', 'list_price' => 1_250_000 + $i],
                ],
            ]);
        }
        // A paid order is not on it.
        Order::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $owner->id, 'plan_id' => $plan->id, 'type' => 'new', 'status' => 'active', 'amount' => 9, 'currency' => 'IRT', 'meta' => []]);

        $this->tap($this->tenant, 'exmlog:0', self::OWNER);
        $this->assertStringContainsString('۴۵', $this->screenText());
        $this->assertStringContainsString('صفحه ۱ از ۶', $this->screenText());
        $this->assertButton('exmlog:1');
        $this->assertButton('admin:admins');

        $seen = [];
        for ($page = 0; $page < 6; $page++) {
            $this->tap($this->tenant, "exmlog:{$page}", self::OWNER);
            preg_match_all('/· (\S+)$/mu', $this->screenText(), $m);
            $seen = [...$seen, ...$m[1]];
        }
        $this->assertCount(45, array_unique($seen), 'every exempt order is reachable, once');

        // Out-of-range pages land on a real one.
        $this->tap($this->tenant, 'exmlog:999', self::OWNER);
        $this->assertStringContainsString('صفحه ۶ از ۶', $this->screenText());
        $this->tap($this->tenant, 'exmlog:-3', self::OWNER);
        $this->assertStringContainsString('صفحه ۱ از ۶', $this->screenText());

        // A customer sees none of it.
        $this->tap($this->tenant, 'exmlog:0', self::CUSTOMER);
        $this->assertStringNotContainsString('خریدهای معاف', $this->screenText());
    }

    public function test_the_exempt_list_when_empty(): void
    {
        $this->tap($this->tenant, 'exmlog:0', self::OWNER);

        $this->assertStringContainsString('هنوز خرید معافی ثبت نشده است', $this->screenText());
        $this->assertButton('admin:admins');
    }

    // ── the free option on each kind of invoice ─────────────────────────

    public function test_a_new_purchase_invoice_offers_it_to_an_admin_only_and_settles_once(): void
    {
        $node = $this->node();
        $plan = $this->plan([], $node);

        $this->tap($this->tenant, "buypp:{$node->panel_id}:{$plan->id}", self::CUSTOMER);
        $theirs = Order::where('bot_user_id', $this->user(self::CUSTOMER)->id)->firstOrFail();
        $this->assertNull($this->freeButtonOf($theirs->id), 'a customer is never offered it');

        $this->tap($this->tenant, "buypp:{$node->panel_id}:{$plan->id}", self::OWNER);
        $order = Order::where('bot_user_id', $this->user(self::OWNER)->id)->firstOrFail();
        $this->assertSame('✅ دریافت رایگان (معاف)', $this->freeButtonOf($order->id));
        $this->assertSame("payexempt:{$order->id}", $this->callbacks()[0], 'first, above the rails');

        $this->tap($this->tenant, "payexempt:{$order->id}", self::OWNER);
        $this->assertStringContainsString('دریافت رایگان ثبت شد', $this->screenText());
        $this->assertStringContainsString('200,000 تومان', $this->screenText());
        $this->assertButton('menu:services');
        $this->assertSame('paid', $order->fresh()->status);

        // The doubled tap, and the customer's crafted one.
        $this->tap($this->tenant, "payexempt:{$order->id}", self::OWNER);
        $this->assertStringContainsString('نامعتبر', $this->alerts());
        $this->tap($this->tenant, "payexempt:{$theirs->id}", self::CUSTOMER);
        $this->assertSame('pending', $theirs->fresh()->status);
        $this->assertSame(1, AuditLog::where('action', 'order.exempt')->count());
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }

    public function test_a_renewal_invoice_offers_it_and_settles_it(): void
    {
        $node = $this->node();
        $plan = $this->plan([], $node);
        $account = $this->service($this->user(self::OWNER), $plan, $node);

        $this->tap($this->tenant, "svcrenew:{$account->id}", self::OWNER);
        $renew = Order::where('type', 'renew')->firstOrFail();
        $this->assertNotNull($this->freeButtonOf($renew->id), 'renew invoice: '.implode(' ', $this->callbacks()));

        Exemptions::saveAdmin($this->tenant->fresh(), self::OWNER, [Exemptions::PURCHASE]);
        $this->tap($this->tenant, "payexempt:{$renew->id}", self::OWNER);
        $this->assertStringContainsString('فعال نیست', $this->alerts(), 'a stale button after the exemption was narrowed');
        $this->assertSame('pending', $renew->fresh()->status);

        Exemptions::resetAdmin($this->tenant->fresh(), self::OWNER);
        $this->tap($this->tenant, "payexempt:{$renew->id}", self::OWNER);
        $this->assertSame('paid', $renew->fresh()->status);
        $this->assertSame('renew', $renew->fresh()->meta['exempt']['kind']);
    }

    public function test_an_add_on_invoice_offers_it(): void
    {
        $node = $this->node();
        $plan = $this->plan([], $node);
        $account = $this->service($this->user(self::OWNER), $plan, $node);
        $this->tenant->update(['branding' => array_merge($this->tenant->fresh()->branding, ['extra_gb_price' => 5000])]);

        $this->tap($this->tenant, "svcaddgb:{$account->id}:10", self::OWNER);
        $topup = Order::where('type', 'topup')->first();
        $this->assertNotNull($topup, 'an add-on invoice: '.$this->everything());
        $this->assertNotNull($this->freeButtonOf($topup->id));

        Exemptions::saveAdmin($this->tenant->fresh(), self::OWNER, [Exemptions::PURCHASE]);
        $this->tap($this->tenant, "svcaddgb:{$account->id}:10", self::OWNER);
        $this->assertSame([], array_values(array_filter($this->callbacks(), fn ($c) => str_starts_with($c, 'payexempt:'))), 'no upgrade exemption, no free option');
    }

    public function test_a_digital_product_invoice_offers_it(): void
    {
        $manual = $this->plan(['is_manual' => true, 'name' => 'Spotify <b>&', 'protocols' => ['manual'], 'data_limit_gb' => null]);
        ManualConfig::create(['tenant_id' => $this->tenant->id, 'plan_id' => $manual->id, 'config' => 'code-1']);

        $this->tap($this->tenant, "buyprod:{$manual->id}", self::OWNER);
        $order = Order::where('plan_id', $manual->id)->first();
        $this->assertNotNull($order, 'a digital invoice: '.$this->everything());
        $this->assertNotNull($this->freeButtonOf($order->id));

        Exemptions::saveAdmin($this->tenant->fresh(), self::OWNER, [Exemptions::PURCHASE]);
        $this->tap($this->tenant, "payexempt:{$order->id}", self::OWNER);
        $this->assertSame('pending', $order->fresh()->status, 'digital is its own kind');
    }

    public function test_the_wallet_top_up_invoice_never_offers_it(): void
    {
        $owner = $this->user(self::OWNER);
        $topup = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $owner->id, 'type' => 'topup', 'status' => 'pending',
            'amount' => 50000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true],
        ]);

        $this->tap($this->tenant, "payexempt:{$topup->id}", self::OWNER);

        $this->assertStringContainsString('مشمول معافیت نمی‌شود', $this->alerts());
        $this->assertSame('pending', $topup->fresh()->status);
    }

    // ── an exempt reseller's stock ──────────────────────────────────────

    public function test_an_exempt_reseller_walks_to_the_choice_and_takes_it_free_once(): void
    {
        [$sub, $reseller, $plan, $node] = $this->resellerBot();
        Exemptions::saveReseller($reseller, [Exemptions::PURCHASE]);

        $this->tap($sub, 'rbuy', self::RESELLER);
        $cat = $this->assertButtonLike('/^rbuycat:\d+$/');
        $this->tap($sub, $cat, self::RESELLER);
        $this->assertButton("rbuyplan:{$plan->id}");
        $this->tap($sub, "rbuyplan:{$plan->id}", self::RESELLER);
        $this->assertButton("rbuyloc:{$plan->id}:{$node->id}");
        $this->tap($sub, "rbuyloc:{$plan->id}:{$node->id}", self::RESELLER);
        $this->assertButton("rbuyfree:{$plan->id}:{$node->id}");
        $this->assertButton("rbuypay:{$plan->id}:{$node->id}");
        $this->assertButton("rbuyplan:{$plan->id}", 'and a way back');
        $this->assertSame(500000, (int) $reseller->fresh()->credit, 'asked, not charged');

        $this->tap($sub, "rbuyfree:{$plan->id}:{$node->id}", self::RESELLER);
        $this->assertStringContainsString('دریافت رایگان ثبت شد', $this->screenText());
        $this->assertButton('rgrp:sales');

        // The same choice tapped again — a double tap, or the older copy of the message.
        $this->tap($sub, "rbuyfree:{$plan->id}:{$node->id}", self::RESELLER);
        $this->tap($sub, "rbuypay:{$plan->id}:{$node->id}", self::RESELLER);

        $this->assertSame(1, Order::where('tenant_id', $sub->id)->count(), 'one choice, one service');
        $this->assertSame(500000, (int) $reseller->fresh()->credit);
        $this->assertSame(0, ResellerTransaction::count());

        // Chosen afresh, it works again.
        $this->tap($sub, "rbuyloc:{$plan->id}:{$node->id}", self::RESELLER);
        $this->tap($sub, "rbuypay:{$plan->id}:{$node->id}", self::RESELLER);
        $this->assertSame(2, Order::where('tenant_id', $sub->id)->count());
        $this->assertSame(500000 - 160000, (int) $reseller->fresh()->credit);
    }

    public function test_an_exempt_resellers_choice_screen_goes_stale_when_the_exemption_or_the_reseller_changes(): void
    {
        [$sub, $reseller, $plan, $node] = $this->resellerBot();
        Exemptions::saveReseller($reseller, [Exemptions::PURCHASE]);
        $this->tap($sub, "rbuyloc:{$plan->id}:{$node->id}", self::RESELLER);

        Exemptions::saveReseller($reseller->fresh(), []);
        $this->tap($sub, "rbuyfree:{$plan->id}:{$node->id}", self::RESELLER);
        $this->assertStringContainsString('فعال نیست', $this->alerts());
        $this->assertSame(0, Order::where('tenant_id', $sub->id)->count());

        Exemptions::saveReseller($reseller->fresh(), [Exemptions::PURCHASE]);
        $reseller->update(['status' => 'suspended']);
        $this->tap($sub, "rbuyfree:{$plan->id}:{$node->id}", self::RESELLER);
        $this->tap($sub, "rbuypay:{$plan->id}:{$node->id}", self::RESELLER);
        $this->assertSame(0, Order::where('tenant_id', $sub->id)->count());
        $this->assertSame(500000, (int) $reseller->fresh()->credit);
    }

    public function test_an_unexempt_reseller_is_charged_on_the_location_tap_as_before(): void
    {
        [$sub, $reseller, $plan, $node] = $this->resellerBot();

        $this->tap($sub, "rbuyplan:{$plan->id}", self::RESELLER);
        $this->tap($sub, "rbuyloc:{$plan->id}:{$node->id}", self::RESELLER);

        $this->assertNotContains("rbuyfree:{$plan->id}:{$node->id}", $this->callbacks());
        $this->assertStringContainsString('کسر شد', $this->screenText());
        $this->assertSame(500000 - 160000, (int) $reseller->fresh()->credit);
    }

    // ── the trial bypass ────────────────────────────────────────────────

    public function test_an_exempt_admin_is_told_and_takes_a_test_past_the_cap(): void
    {
        $node = $this->node();
        $used = ['trials' => [['panel_id' => $node->panel_id, 'at' => now()->toIso8601String()]], 'trial_used' => true];
        $this->user(self::OWNER)->update(['meta' => $used]);
        $this->user(self::CUSTOMER)->update(['meta' => $used]);

        $this->tap($this->tenant, 'menu:trial', self::CUSTOMER);
        $this->assertStringNotContainsString('معاف', $this->everything());

        $this->tap($this->tenant, 'menu:trial', self::OWNER);
        $this->assertStringContainsString('بدون محدودیت (معاف)', $this->screenText());
        $this->assertButton("trialpanel:{$node->panel_id}");

        $this->tap($this->tenant, "trialpanel:{$node->panel_id}", self::OWNER);
        $this->tap($this->tenant, "trialpanel:{$node->panel_id}", self::CUSTOMER);
        $this->assertSame(1, Order::where('meta->trial', true)->count());
        $this->assertSame(1, AuditLog::where('action', 'order.exempt_trial')->count());
    }
}
