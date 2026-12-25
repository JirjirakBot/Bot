<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Filament\Resources\Resellers\Pages\ListResellers;
use App\Jobs\SendCustomerNoticeJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerLevel;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Support\PriceBreakdown;
use App\Support\ResellerProgram;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The review of «💲 سطح‌های قیمت نمایندگی» and of the reseller card's terms.
 *
 * A level prices VOLUME: a reseller on one pays gigabytes × the level's price — never more than a
 * retail customer pays for the same thing, never for a volume that renews every cycle, and never for
 * an unlimited build the shop does not sell to anybody else. The card's levers keep what the owner
 * set, say what they do, and read what the owner types the way it was meant.
 */
class ResellerLevelReviewTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private const PERSON = 7771;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /** @return array{parent:Tenant,reseller:Reseller,user:BotUser,panel:Panel,node:Location,category:Category} */
    private function world(float $discount = 10, array $branding = [], array $switches = []): array
    {
        $n = ++$this->shops;
        $parent = Tenant::create([
            'slug' => "rlr{$n}", 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT', 'status' => 'active',
            'bot_token' => "1:RLR{$n}", 'bot_username' => "rlr_bot{$n}",
            'branding' => array_merge(['name' => 'Acme', 'admin_ids' => [self::OWNER], 'price_per_gb' => 5000, 'price_per_day' => 1000], $branding),
            'switches' => array_merge(['bot' => true, 'sales' => true, 'service_name' => false], $switches),
        ]);
        BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $user = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => self::PERSON + $n, 'first_name' => 'Soheyl']);
        $user->forceFill(['role' => 'reseller'])->save();
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'bot_user_id' => $user->id, 'status' => 'active',
            'tier' => 'normal', 'credit' => 1000000, 'discount_percent' => $discount,
        ]);
        $panel = Panel::create([
            'tenant_id' => $parent->id, 'name' => 'DE-1', 'type' => '3x-ui',
            'base_url' => "https://p{$n}.test:2053/x", 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $node = Location::create([
            'tenant_id' => $parent->id, 'panel_id' => $panel->id, 'name' => 'inbound-1',
            'external_ref' => '1', 'sale_enabled' => true, 'sort_order' => 1,
        ]);
        $category = Category::create(['tenant_id' => $parent->id, 'name' => 'VPN', 'default_duration_days' => 30, 'sort_order' => 1]);

        return compact('parent', 'reseller', 'user', 'panel', 'node', 'category');
    }

    private function plan(array $w, array $attrs = []): Plan
    {
        $plan = Plan::create(array_merge([
            'tenant_id' => $w['parent']->id, 'category_id' => $w['category']->id, 'name' => 'P50',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ], $attrs));
        $plan->locations()->sync([$w['node']->id => ['price_delta' => 0]]);

        return $plan;
    }

    private function onLevel(array $w, int $perGb, string $name = 'طلایی'): Reseller
    {
        $level = ResellerLevel::create(['tenant_id' => $w['parent']->id, 'name' => $name, 'price_per_gb' => $perGb]);
        $w['reseller']->update(['price_level_id' => $level->id]);

        return $w['reseller']->fresh();
    }

    private function owner(Tenant $tenant): BotUser
    {
        return BotUser::acrossTenants()->where('tenant_id', $tenant->id)->where('telegram_id', self::OWNER)->sole();
    }

    // ── B1: an unlimited custom build is not sold on the level alone ─────────────────────────────

    public function test_a_level_only_custom_build_refuses_unlimited_at_the_volume_step(): void
    {
        $w = $this->world();
        $this->onLevel($w, 2000);
        $who = (int) $w['user']->telegram_id;

        $ask = $this->tap($w['parent'], 'custom:start', $who);
        $this->assertStringNotContainsString('۰ = نامحدود', $ask, 'the prompt does not offer it');

        $reply = $this->type($w['parent'], '0', $who);
        $this->assertStringContainsString('نامحدود', $reply);
        $this->assertStringNotContainsString('مدت را به روز', $reply, 'not on to the days');
        $this->assertSame('customgb', $w['user']->fresh()->meta['awaiting'] ?? null, 'asked again');
        $this->assertArrayNotHasKey('gb', $w['user']->fresh()->meta['custom_wizard'] ?? []);

        // A capped build goes on as before.
        $this->assertStringContainsString('مدت را به روز', $this->type($w['parent'], '20', $who));
    }

    public function test_a_level_only_custom_build_refuses_unlimited_at_finish(): void
    {
        $w = $this->world();
        $this->onLevel($w, 2000);
        $w['user']->update(['meta' => ['custom_wizard' => ['gb' => 0, 'days' => 30, 'name' => 'x']]]);

        $reply = $this->tap($w['parent'], "customloc:{$w['node']->id}", (int) $w['user']->telegram_id);

        $this->assertStringContainsString('نامحدود', $reply);
        $this->assertSame(0, Order::where('tenant_id', $w['parent']->id)->count(), 'no invoice for days alone');
    }

    public function test_with_the_retail_switch_on_a_level_reseller_may_still_build_unlimited(): void
    {
        $w = $this->world(switches: ['custom_service' => true]);
        $this->onLevel($w, 2000);
        $who = (int) $w['user']->telegram_id;

        $this->tap($w['parent'], 'custom:start', $who);
        $this->assertStringContainsString('مدت را به روز', $this->type($w['parent'], '0', $who), 'offered to everybody, so to them');
    }

    // ── B2: a volume that renews every cycle is not «volume × per GB» ────────────────────────────

    public function test_a_plan_with_a_periodic_volume_reset_keeps_the_resellers_own_terms(): void
    {
        $w = $this->world(discount: 10);
        $r = $this->onLevel($w, 2000);
        $monthly = $this->plan($w, ['name' => 'M50', 'data_reset' => 'month', 'duration_days' => 90, 'price_retail' => 300000, 'visibility' => 'reseller_only']);
        $pricing = app(PricingService::class);

        $this->assertNull($pricing->levelPrice($monthly, $r), '50 GB a month is not a 50 GB product');
        $this->assertFalse(PricingService::pricedByVolume($monthly));
        $this->assertSame(270000, $pricing->planPrice($monthly, null, $r), 'their 10%');
        $this->assertSame([], $pricing->shelfPrices($w['user']->fresh(), [$monthly]));

        $list = $this->tap($w['parent'], 'rlvlplans');
        $this->assertStringContainsString('ریست', $list, 'the list says why it has no level price');
        $this->assertStringNotContainsString('100,000', $list);
    }

    // ── B3: never more than retail ────────────────────────────────────────────────────────────

    public function test_a_level_price_is_capped_at_the_retail_price_of_the_same_thing(): void
    {
        $w = $this->world(discount: 10);
        $r = $this->onLevel($w, 2000);
        $big = $this->plan($w, ['name' => 'P200', 'data_limit_gb' => 200, 'price_retail' => 350000]);
        $pricing = app(PricingService::class);

        $this->assertSame(350000, $pricing->levelPrice($big, $r), 'not 200 × 2,000 = 400,000');
        $this->assertSame(350000, $pricing->planPrice($big, null, $r));
        $this->assertSame(350000, $pricing->planPrice($big, null, $r, requireTrading: false), 'what a sale in their own bot costs them');
        $this->assertSame([$big->id => 350000], $pricing->shelfPrices($w['user']->fresh(), [$big]));
        $this->assertSame(350000, (int) app(OrderService::class)->createNew($w['user']->fresh(), $big)->amount);

        // Extra volume: 10 GB at the shop's 1,500 is 15,000 — the level's 2,000 would be 20,000.
        $this->assertSame(15000, $pricing->forBuyerGb($w['user']->fresh(), 10, 15000));

        // A custom build: 20 GB × 6,000 + 30 days (27,000 after their 10%) is dearer than the retail
        // 20 × 5,000 + 30 × 1,000 = 130,000.
        $dear = $this->onLevel($w, 6000, 'گران');
        $this->assertSame(130000, $pricing->customLevelPrice($w['parent']->fresh(), 20, 30, $dear));
    }

    public function test_the_reseller_plans_list_shows_the_effective_capped_price(): void
    {
        $w = $this->world();
        $this->plan($w, ['name' => 'R200', 'data_limit_gb' => 200, 'price_retail' => 350000, 'visibility' => 'reseller_only']);
        ResellerLevel::create(['tenant_id' => $w['parent']->id, 'name' => 'طلایی', 'price_per_gb' => 2000]);
        ResellerLevel::create(['tenant_id' => $w['parent']->id, 'name' => 'نقره‌ای', 'price_per_gb' => 1500]);

        $list = $this->tap($w['parent'], 'rlvlplans');

        $this->assertStringContainsString('300,000', $list, 'silver: 200 × 1,500');
        $this->assertStringContainsString('350,000 (سقف)', $list, 'gold is capped at retail, and says so');
        $this->assertStringNotContainsString('400,000', $list);
    }

    // ── B4: «◀️ مرحله قبل» keeps a reseller plan a reseller plan ───────────────────────────────

    public function test_stepping_back_to_the_first_step_keeps_the_reseller_only_preset(): void
    {
        $w = $this->world();
        // Two servers with a choice of location: a question with one answer is not asked.
        $w['panel']->replicate()->fill(['name' => 'P-2', 'base_url' => 'https://second.test'])->save();
        Location::where('panel_id', $w['panel']->id)->firstOrFail()->replicate()->fill(['external_ref' => '99'])->save();

        $this->tap($w['parent'], 'rlvlplannew');
        $this->tap($w['parent'], "planp:{$w['panel']->id}");
        $back = $this->tap($w['parent'], 'wizback');
        $this->assertStringContainsString('پلن نمایندگی جدید', $back, 'step one, as it was started');
        $this->assertSame('reseller_only', $this->owner($w['parent'])->meta['plan_wizard']['visibility'] ?? null);

        $this->tap($w['parent'], "planp:{$w['panel']->id}");
        $this->tap($w['parent'], 'planwlocok');
        $this->tap($w['parent'], "plancat:{$w['category']->id}");
        $this->type($w['parent'], 'برگشته');
        $this->type($w['parent'], '30');
        $this->type($w['parent'], '40');
        $this->type($w['parent'], '0');
        $this->tap($w['parent'], 'pwreset:no_reset');
        $this->type($w['parent'], '160000');

        $plan = Plan::where('tenant_id', $w['parent']->id)->where('name', 'برگشته')->sole();
        $this->assertSame('reseller_only', $plan->visibility);
    }

    // ── B5: a «➕ گیگ» on the invoice follows the level ──────────────────────────────────────────

    // ── B6: the texts say what a level reseller at 0% actually pays ─────────────────────────────

    public function test_the_texts_say_a_reseller_without_a_discount_pays_full_price_on_what_the_level_cannot_price(): void
    {
        $w = $this->world(discount: 0);
        $this->plan($w, ['name' => 'Fixed50', 'price_reseller' => 150000]);
        $this->plan($w, ['name' => 'FixedU', 'data_limit_gb' => null, 'price_reseller' => 250000, 'price_retail' => 300000]);
        $r = $this->onLevel($w, 2000);

        $card = $this->tap($w['parent'], "adminres:{$r->id}");
        $this->assertStringContainsString('پلن‌های حجمی با قیمت سطح', $card);
        $this->assertStringContainsString('حتی روی ۱ پلنی که «🤝 قیمت نماینده» ثابت دارد', $card, 'only the one the level cannot price');

        $levels = $this->tap($w['parent'], 'rlvls');
        $this->assertStringContainsString('قیمت کامل', $levels);
        $this->assertStringNotContainsString('با همان شرایط قبلی نماینده', $levels);

        $picker = $this->tap($w['parent'], "areslvl:{$r->id}");
        $this->assertStringContainsString('قیمت کامل', $picker);

        $level = ResellerLevel::where('tenant_id', $w['parent']->id)->sole();
        $this->assertStringContainsString('قیمت کامل', $this->tap($w['parent'], "rlvldelask:{$level->id}"));
    }

    // ── B7: «📦 پلن‌های نمایندگی» pages, and every page fits a message ────────────────────────────

    public function test_the_reseller_plans_list_pages_and_stays_under_telegrams_limit(): void
    {
        $w = $this->world();
        for ($i = 1; $i <= 20; $i++) {
            ResellerLevel::create(['tenant_id' => $w['parent']->id, 'name' => 'سطح '.str_repeat('ط', 24).$i, 'price_per_gb' => 1000 + $i]);
        }
        $ids = [];
        for ($i = 1; $i <= 30; $i++) {
            $ids[] = $this->plan($w, [
                'name' => 'پلن نمایندگی '.str_repeat('پ', 24).$i, 'visibility' => 'reseller_only',
                'data_limit_gb' => 900 + $i, 'price_retail' => 999_000_000,
            ])->id;
        }

        $seen = [];
        $page = 0;
        $pages = 0;
        do {
            $sent = $this->sent($w['parent'], $page === 0 ? 'rlvlplans' : "rlvlplanpg:{$page}");
            $edit = collect($sent)->firstWhere('method', 'editMessageText');
            $this->assertNotNull($edit, "page {$page} is drawn");
            $this->assertLessThan(4096, mb_strlen(html_entity_decode((string) $edit['data']['text'])), "page {$page} fits one message");
            preg_match_all('/aplan:(\d+)/', $edit['raw'], $m);
            $seen = array_merge($seen, array_map('intval', $m[1]));
            $hasNext = str_contains($edit['raw'], '"rlvlplanpg:'.($page + 1).'"');
            $page++;
            $pages++;
        } while ($hasNext && $pages < 40);

        sort($seen);
        $this->assertSame($ids, array_values(array_unique($seen)), 'every reseller plan is reachable');
        $this->assertGreaterThan(1, $pages);
    }

    // ── B8: the invoice names the level ────────────────────────────────────────────────────────

    public function test_the_invoice_names_the_level_that_priced_it(): void
    {
        $w = $this->world();
        $this->onLevel($w, 2000, 'طلایی');
        $order = app(OrderService::class)->createNew($w['user']->fresh(), $this->plan($w));

        $lines = implode("\n", PriceBreakdown::lines($order->fresh()));

        $this->assertStringContainsString('قیمت سطح «طلایی»', $lines);
    }

    // ── B9: a per-GB price is a whole number ─────────────────────────────────────────────────────

    public function test_a_level_price_with_a_fraction_or_garbage_is_asked_again(): void
    {
        $w = $this->world();
        $this->tap($w['parent'], 'rlvlnew');
        $this->type($w['parent'], 'طلایی');

        foreach (['1500.5', '1.5', '۱٫۵', '15 00 تومان یا کمتر'] as $bad) {
            $this->assertStringContainsString('بیشتر از صفر', $this->type($w['parent'], $bad), $bad);
            $this->assertSame(0, ResellerLevel::count(), $bad);
            $this->assertSame('rlvladdprice', $this->owner($w['parent'])->meta['awaiting'] ?? null, $bad);
        }
        $this->type($w['parent'], '۱٬۵۰۰');
        $this->assertSame(1500, ResellerLevel::sole()->price_per_gb, 'grouped thousands are one number');

        $level = ResellerLevel::sole();
        $this->tap($w['parent'], "rlvlprice:{$level->id}");
        $this->type($w['parent'], '2.5');
        $this->assertSame(1500, $level->fresh()->price_per_gb, 'not 25');
    }

    // ── B10: a lapsed reseller is not shown a level they cannot buy at ──────────────────────────

    public function test_a_lapsed_reseller_is_not_shown_their_level(): void
    {
        $w = $this->world();
        $r = $this->onLevel($w, 2000);
        $who = (int) $w['user']->telegram_id;

        $this->assertStringContainsString('سطح قیمت', $this->tap($w['parent'], 'reseller:menu', $who), 'trading: shown');

        $r->update(['tier' => 'advanced', 'expires_at' => now()->subDay()]);
        $this->assertStringNotContainsString('سطح قیمت', $this->tap($w['parent'], 'reseller:menu', $who), 'lapsed: not');
    }

    // ── R3: approving keeps what the owner set while the application waited ─────────────────────

    public function test_approving_keeps_terms_the_owner_set_while_pending_and_defaults_the_rest(): void
    {
        $w = $this->world();
        ResellerProgram::save($w['parent'], ['tier' => 'normal', 'discount_percent' => 25, 'credit_ceiling' => 0, 'max_bots' => 1]);
        $r = $w['reseller'];
        $r->update(['status' => 'pending', 'tier' => 'bronze', 'discount_percent' => 0]);

        $this->tap($w['parent'], "aresdisc:{$r->id}:0");
        $this->tap($w['parent'], "arestier:{$r->id}");
        $this->tap($w['parent'], "aresceil:{$r->id}");
        $this->type($w['parent'], '250000');

        $this->tap($w['parent']->fresh(), "rapprove:{$r->id}");
        $r->refresh();

        $this->assertSame('active', $r->status);
        $this->assertSame(0.0, (float) $r->discount_percent, '«0 here is final»');
        $this->assertSame('advanced', $r->tier);
        $this->assertSame(250000, $r->credit_ceiling);
        $this->assertSame(1, $r->max_bots, 'untouched: the programme default');
        $this->assertArrayNotHasKey(ResellerProgram::OWNER_SET, $r->limits ?? [], 'the marker is spent');
    }

    public function test_adding_a_pending_applicant_keeps_the_discount_the_owner_set(): void
    {
        $w = $this->world();
        ResellerProgram::save($w['parent'], ['discount_percent' => 25]);
        $r = $w['reseller'];
        $r->update(['status' => 'pending', 'discount_percent' => 0]);
        $this->tap($w['parent'], "aresdisc:{$r->id}:12");

        $this->tap($w['parent'], 'rshadd');
        $shown = $this->type($w['parent'], (string) $w['user']->telegram_id);
        $this->assertStringContainsString('۱۲٪', $shown, 'the confirmation shows what they will start with');
        $this->tap($w['parent'], 'rshaddok');

        $this->assertSame('active', $r->fresh()->status);
        $this->assertSame(12.0, (float) $r->fresh()->discount_percent);
    }

    public function test_an_active_resellers_card_edits_leave_no_marker_behind(): void
    {
        $w = $this->world();
        $this->tap($w['parent'], "aresdisc:{$w['reseller']->id}:20");

        $this->assertArrayNotHasKey(ResellerProgram::OWNER_SET, $w['reseller']->fresh()->limits ?? []);
    }

    // ── R6: fractional percents ──────────────────────────────────────────────────────────────

    public function test_a_fractional_percent_is_shown_as_it_is_on_the_invoice(): void
    {
        $w = $this->world(discount: 12.5);
        $order = app(OrderService::class)->createNew($w['user']->fresh(), $this->plan($w));

        $this->assertSame(175000, (int) $order->amount);
        $lines = implode("\n", PriceBreakdown::lines($order->fresh()));
        $this->assertStringContainsString('۱۲.۵٪', $lines);
        $this->assertStringNotContainsString('۱۳٪', $lines);
    }

    public function test_a_percent_that_rounds_to_nothing_says_the_discount_was_removed(): void
    {
        $w = $this->world(discount: 15);
        $this->tap($w['parent'], "aresdiscset:{$w['reseller']->id}");
        $reply = $this->type($w['parent'], '0.004');

        $this->assertSame(0.0, (float) $w['reseller']->fresh()->discount_percent);
        $this->assertStringNotContainsString('ندارد شد', $reply);
        $this->assertStringContainsString('برداشته شد', $reply);
    }

    public function test_a_percent_typed_with_its_sign_is_read(): void
    {
        $w = $this->world(discount: 15);
        $id = $w['reseller']->id;

        $this->tap($w['parent'], "aresdiscset:{$id}");
        $this->type($w['parent'], '۱۲٫۵٪');
        $this->assertSame(12.5, (float) $w['reseller']->fresh()->discount_percent);

        $this->tap($w['parent'], "aresdiscset:{$id}");
        $this->type($w['parent'], '20 %');
        $this->assertSame(20.0, (float) $w['reseller']->fresh()->discount_percent);
    }

    // ── R8: a stale «⏭ بدون توضیح» does not drop a typed reason ───────────────────────────────

    public function test_a_stale_skip_does_not_drop_the_reason_already_typed(): void
    {
        $w = $this->world();
        $r = $w['reseller'];

        $this->tap($w['parent'], "aresdebit:{$r->id}");
        $this->type($w['parent'], '20000');
        $this->type($w['parent'], 'شارژ اشتباه');
        $this->tap($w['parent'], "aresdebskip:{$r->id}");

        $this->assertSame('شارژ اشتباه', $this->owner($w['parent'])->meta['resdebit_wizard']['note'] ?? null);
        $this->tap($w['parent'], "aresdebok:{$r->id}:20000");

        $this->assertSame(980000, (int) $r->fresh()->credit);
        $this->assertStringContainsString('شارژ اشتباه', (string) ResellerTransaction::where('reseller_id', $r->id)->sole()->description);
    }

    // ── F2: the panel's «اصلاح اعتبار» deducts by the bot's rules ───────────────────────────────

    public function test_the_panels_negative_credit_correction_never_passes_the_balance_and_tells_the_reseller(): void
    {
        Queue::fake();
        $w = $this->world();
        $r = $w['reseller'];
        $r->update(['credit' => 100000]);
        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'credit@example.com', 'password' => 'password']));
        Filament::setCurrentPanel('admin');

        Livewire::test(ListResellers::class)->callTableAction('adjustCredit', $r, data: ['amount' => -150000]);
        $this->assertSame(100000, (int) $r->fresh()->credit, 'never past what they hold');
        $this->assertSame(0, ResellerTransaction::count());
        Queue::assertNotPushed(SendCustomerNoticeJob::class);

        Livewire::test(ListResellers::class)->callTableAction('adjustCredit', $r, data: ['amount' => -30000]);
        $this->assertSame(70000, (int) $r->fresh()->credit);
        $row = ResellerTransaction::where('reseller_id', $r->id)->sole();
        $this->assertSame(-30000, (int) $row->amount);
        $this->assertSame('adjustment', $row->type);
        $this->assertTrue(AuditLog::where('action', 'reseller.credit_deducted')->exists());
        Queue::assertPushed(SendCustomerNoticeJob::class, fn (SendCustomerNoticeJob $job) => $job->botUserId === (int) $w['user']->id
            && str_contains($job->text, '30,000 تومان از اعتبار نمایندگی شما کسر شد')
            && str_contains($job->text, '70,000 تومان'));

        // A credit is unchanged: it still adds and logs.
        Livewire::test(ListResellers::class)->callTableAction('adjustCredit', $r, data: ['amount' => 5000]);
        $this->assertSame(75000, (int) $r->fresh()->credit);
    }

    // ── harness ──────────────────────────────────────────────────────────────────────────────

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
    {
        return implode("\n", array_column($this->sent($tenant, $data, $from), 'raw'));
    }

    private function type(Tenant $tenant, string $text, int $from = self::OWNER): string
    {
        return implode("\n", array_column($this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ]]), 'raw'));
    }

    /** @return list<array{method:string,data:array<string,mixed>,raw:string}> */
    private function sent(Tenant $tenant, string $data, int $from = self::OWNER): array
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => (string) random_int(1, 99999), 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    /** @return list<array{method:string,data:array<string,mixed>,raw:string}> */
    private function dispatch(Tenant $tenant, array $payload): array
    {
        $tenant = $tenant->fresh();
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $update = $hydrator->hydrate(Update::class, array_merge(['update_id' => random_int(1000, 999999)], $payload));
        TenantContext::for($tenant, fn () => $bot->processUpdate($update));

        $out = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out[] = [
                    'method' => basename($r['request']->getUri()->getPath()),
                    'data' => TelegramRequests::decode($r['request']),
                    'raw' => urldecode(TelegramRequests::raw($r['request'])),
                ];
            }
        }

        return $out;
    }
}
