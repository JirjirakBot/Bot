<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\CustomServiceScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerLevel;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Services\ResellerPurchaseService;
use App\Support\ServiceTargets;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «💲 سطح‌های قیمت نمایندگی» — a reseller's price per gigabyte, decided by the level they are on.
 *
 * From a shop's request: predefined plans for resellers, «قیمت هر گیگ رو بر اساس سطح نماینده
 * بتونیم تغییر بدیم», custom volume at reseller price, and reseller plans and categories built on
 * the panels already in the bot. The owner's answers: levels are a list of their own (not N/N2), a
 * plan costs a reseller volume × their level's per-GB price, and a reseller is admitted the way they
 * are today — by the admin's approval.
 */
class ResellerPriceLevelTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private const PERSON = 7771;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Pricing and screens only: nothing here may reach a panel.
        Http::preventStrayRequests();
    }

    /** @return array{parent:Tenant,reseller:Reseller,user:BotUser,panel:Panel,node:Location,category:Category} */
    private function world(float $discount = 15): array
    {
        $n = ++$this->shops;
        $parent = Tenant::create([
            'slug' => "rpl{$n}", 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT', 'status' => 'active',
            'bot_token' => "1:RPL{$n}", 'bot_username' => "rpl_bot{$n}",
            'branding' => ['name' => 'Acme', 'admin_ids' => [self::OWNER]],
            'switches' => ['bot' => true, 'sales' => true],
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

    private function level(Tenant $tenant, int $perGb, string $name = 'طلایی'): ResellerLevel
    {
        return ResellerLevel::create(['tenant_id' => $tenant->id, 'name' => $name, 'price_per_gb' => $perGb]);
    }

    private function onLevel(Reseller $r, ResellerLevel $level): Reseller
    {
        $r->update(['price_level_id' => $level->id]);

        return $r->fresh();
    }

    // ── the price ───────────────────────────────────────────────────────

    public function test_a_reseller_on_a_level_pays_volume_times_the_levels_price(): void
    {
        $w = $this->world(discount: 15);
        // A typed wholesale price too: the level outranks it, as it outranks the percent.
        $plan = $this->plan($w, ['price_reseller' => 150000]);
        $pricing = app(PricingService::class);

        $this->assertSame(150000, $pricing->planPrice($plan, null, $w['reseller']), 'before: the typed price');

        $r = $this->onLevel($w['reseller'], $this->level($w['parent'], 2000));

        $this->assertSame(100000, $pricing->planPrice($plan, null, $r), '50 GB × 2,000');
        $this->assertSame(100000, app(ResellerPurchaseService::class)->priceFor($r, $plan), 'own-credit buy and the API');
        $this->assertSame(100000, $pricing->planPrice($plan, null, $r, requireTrading: false), 'what a sale in their own bot costs them');
        $this->assertSame(100000, (int) app(OrderService::class)->createNew($w['user']->fresh(), $plan)->amount, 'the invoice itself');

        $quote = $pricing->quote($plan, null, $r);
        $this->assertSame('reseller', $quote['source']);
        $this->assertSame('طلایی', $quote['name'], 'the invoice can say which level');
        $this->assertSame(0, $quote['percent'], 'no percent was applied');
    }

    public function test_a_level_prices_a_reseller_with_no_discount_too(): void
    {
        // «🗑 حذف تخفیف» means «full price» only for a reseller the shop has not put on a price list.
        $w = $this->world(discount: 0);
        $plan = $this->plan($w);
        $r = $this->onLevel($w['reseller'], $this->level($w['parent'], 1500));

        $this->assertSame(75000, app(PricingService::class)->planPrice($plan, null, $r));
    }

    public function test_a_nodes_surcharge_is_added_whole_on_top_of_the_level_price(): void
    {
        $w = $this->world();
        $plan = $this->plan($w);
        $plan->locations()->sync([$w['node']->id => ['price_delta' => 20000]]);
        $r = $this->onLevel($w['reseller'], $this->level($w['parent'], 2000));

        $this->assertSame(120000, app(PricingService::class)->planPrice($plan, $w['node'], $r));
    }

    public function test_plans_a_level_cannot_price_keep_the_resellers_own_terms(): void
    {
        $w = $this->world(discount: 10);
        $r = $this->onLevel($w['reseller'], $this->level($w['parent'], 2000));
        $pricing = app(PricingService::class);

        $unlimited = $this->plan($w, ['name' => 'Unlimited', 'data_limit_gb' => null, 'price_retail' => 300000]);
        $this->assertSame(270000, $pricing->planPrice($unlimited, null, $r), 'unlimited: their 10%');

        $metered = $this->plan($w, ['name' => 'Metered', 'billing' => 'metered', 'price_per_gb' => 3000]);
        $this->assertNull($pricing->levelPrice($metered, $r), 'metered: a rate, not a volume');

        $pool = $this->plan($w, ['name' => 'Pool', 'is_manual' => true]);
        $this->assertNull($pricing->levelPrice($pool, $r), 'a pool product');
    }

    public function test_a_lapsed_reseller_is_priced_and_shown_as_a_customer(): void
    {
        $w = $this->world();
        $plan = $this->plan($w);
        $r = $this->onLevel($w['reseller'], $this->level($w['parent'], 2000));
        $r->update(['tier' => 'advanced', 'expires_at' => now()->subDay()]);
        $user = $w['user']->fresh();

        $this->assertSame(200000, (int) app(OrderService::class)->createNew($user, $plan)->amount, 'retail');
        $this->assertSame(['all', 'customer'], ServiceTargets::audiencesFor($user), 'no reseller-only panels');
        $this->assertFalse(CustomServiceScreen::availableTo($w['parent'], $user), 'no custom build on the level');
    }

    public function test_repricing_a_level_reprices_the_next_quote(): void
    {
        $w = $this->world();
        $plan = $this->plan($w);
        $level = $this->level($w['parent'], 2000);
        $r = $this->onLevel($w['reseller'], $level);
        $pricing = app(PricingService::class);

        $this->assertSame(100000, $pricing->planPrice($plan, null, $r));
        $level->update(['price_per_gb' => 1800]);
        $this->assertSame(90000, $pricing->planPrice($plan, null, $r->fresh()));
    }

    public function test_a_level_priced_at_zero_prices_nothing(): void
    {
        // «0 per GB» is a level nobody has priced yet — not the whole catalogue for free.
        $w = $this->world(discount: 15);
        $plan = $this->plan($w);
        $r = $this->onLevel($w['reseller'], $this->level($w['parent'], 0));

        $this->assertNull($r->levelPerGb());
        $this->assertSame(170000, app(PricingService::class)->planPrice($plan, null, $r), 'their 15% as before');
    }

    public function test_the_shelf_shows_a_reseller_their_level_price(): void
    {
        $w = $this->world();
        $plan = $this->plan($w);
        $unlimited = $this->plan($w, ['name' => 'U', 'data_limit_gb' => null]);
        $this->onLevel($w['reseller'], $this->level($w['parent'], 2000));

        $map = app(PricingService::class)->shelfPrices($w['user']->fresh(), [$plan, $unlimited]);

        $this->assertSame([$plan->id => 100000], $map, 'the unlimited one keeps its own label');
    }

    public function test_extra_volume_and_custom_volume_are_bought_at_the_level_price(): void
    {
        $w = $this->world(discount: 10);
        $this->onLevel($w['reseller'], $this->level($w['parent'], 2000));
        $user = $w['user']->fresh();
        $pricing = app(PricingService::class);
        $w['parent']->update(['branding' => array_merge($w['parent']->branding, ['price_per_gb' => 5000, 'price_per_day' => 1000])]);

        $this->assertSame(20000, $pricing->forBuyerGb($user, 10, 50000), 'ten extra GB');

        // 20 GB at the level + 30 days at the shop's 1,000 less their 10% = 40,000 + 27,000.
        $this->assertSame(67000, $pricing->customLevelPrice($w['parent']->fresh(), 20, 30, $user->reseller));
        $this->assertNull($pricing->customLevelPrice($w['parent']->fresh(), 0, 30, $user->reseller), 'unlimited: no volume to price');

        $this->assertTrue(CustomServiceScreen::availableTo($w['parent'], $user), 'open to them with the retail switch off');
        $this->assertFalse(CustomServiceScreen::availableTo($w['parent'], BotUser::where('telegram_id', self::OWNER)->first()), 'not to a customer');
    }

    // ── «💲 سطح‌های قیمت» ──────────────────────────────────────────────────

    public function test_a_level_is_made_in_two_steps_and_audited(): void
    {
        ['parent' => $parent] = $this->world();

        $this->assertStringContainsString('rlvlnew', $this->tap($parent, 'rlvls'), 'the ➕ is on the list');
        $this->tap($parent, 'rlvlnew');
        $this->type($parent, 'طلایی');
        $this->assertStringContainsString('بیشتر از صفر', $this->type($parent, '0'), 'zero is refused');
        $this->assertStringContainsString('بیشتر از صفر', $this->type($parent, 'هزار'), 'so are words');
        $done = $this->type($parent, '۱۵۰۰');

        $level = ResellerLevel::where('tenant_id', $parent->id)->sole();
        $this->assertSame('طلایی', $level->name);
        $this->assertSame(1500, $level->price_per_gb, 'Persian digits read');
        $this->assertStringContainsString('ساخته شد', $done);
        $this->assertTrue(AuditLog::where('action', 'reseller_level.created')->where('actor_id', self::OWNER)->exists());
        $this->assertArrayNotHasKey('rlevel_wizard', BotUser::where('telegram_id', self::OWNER)->first()->meta ?? []);
    }

    public function test_the_card_renames_and_reprices_a_level(): void
    {
        ['parent' => $parent] = $this->world();
        $level = $this->level($parent, 2000);

        $card = $this->tap($parent, "rlvl:{$level->id}");
        $this->assertStringContainsString("rlvlprice:{$level->id}", $card);
        $this->assertStringContainsString("rlvldelask:{$level->id}", $card);

        $this->tap($parent, "rlvlprice:{$level->id}");
        $this->type($parent, '1800');
        $this->tap($parent, "rlvlname:{$level->id}");
        $this->type($parent, 'نقره‌ای');

        $level->refresh();
        $this->assertSame(1800, $level->price_per_gb);
        $this->assertSame('نقره‌ای', $level->name);
        $repriced = AuditLog::where('action', 'reseller_level.repriced')->sole();
        $this->assertSame(2000, (int) $repriced->changes['from']);
    }

    public function test_deleting_a_level_asks_first_and_puts_its_resellers_back_on_their_own_terms(): void
    {
        $w = $this->world(discount: 15);
        $plan = $this->plan($w);
        $level = $this->level($w['parent'], 2000);
        $r = $this->onLevel($w['reseller'], $level);

        $ask = $this->tap($w['parent'], "rlvldelask:{$level->id}");
        $this->assertNotNull(ResellerLevel::find($level->id), 'the ask alone deletes nothing');
        $this->assertStringContainsString('بی‌سطح', $ask, 'says who falls back');

        $this->tap($w['parent'], "rlvldel:{$level->id}");

        $this->assertNull(ResellerLevel::find($level->id));
        $this->assertNull($r->fresh()->price_level_id);
        $this->assertSame(170000, app(PricingService::class)->planPrice($plan, null, $r->fresh()), 'their 15% again');
        $this->assertSame(1, (int) AuditLog::where('action', 'reseller_level.deleted')->sole()->changes['resellers']);
    }

    // ── the reseller card ───────────────────────────────────────────────

    public function test_the_reseller_card_puts_a_reseller_on_a_level_and_takes_them_off(): void
    {
        $w = $this->world();
        $level = $this->level($w['parent'], 2000);
        $r = $w['reseller'];

        $this->assertStringContainsString("areslvl:{$r->id}", $this->tap($w['parent'], "adminres:{$r->id}"));
        $this->assertStringContainsString("areslvlset:{$r->id}:{$level->id}", $this->tap($w['parent'], "areslvl:{$r->id}"));

        $card = $this->tap($w['parent'], "areslvlset:{$r->id}:{$level->id}");
        $this->assertSame($level->id, $r->fresh()->price_level_id);
        $this->assertStringContainsString('سطح قیمت: طلایی', $card);
        $this->assertTrue(AuditLog::where('action', 'reseller.price_level_set')->exists());

        $this->tap($w['parent'], "areslvlset:{$r->id}:0");
        $this->assertNull($r->fresh()->price_level_id);
    }

    public function test_another_shops_level_cannot_be_assigned_and_a_stranger_reaches_nothing(): void
    {
        $w = $this->world();
        $other = $this->world();
        $theirs = $this->level($other['parent'], 1);

        $this->tap($w['parent'], "areslvlset:{$w['reseller']->id}:{$theirs->id}");
        $this->assertNull($w['reseller']->fresh()->price_level_id, 'a one-toman level from another shop');

        $this->tap($w['parent'], 'rlvlnew', from: 4242);
        $this->tap($w['parent'], "rlvldel:{$theirs->id}");
        $this->assertNotNull(ResellerLevel::find($theirs->id), 'another shop\'s level survives');
        $this->assertSame(1, ResellerLevel::count());
    }

    // ── reseller plans ──────────────────────────────────────────────────

    public function test_reseller_plans_list_their_price_on_every_level(): void
    {
        $w = $this->world();
        $this->plan($w, ['name' => 'R50', 'visibility' => 'reseller_only']);
        $this->level($w['parent'], 2000, 'طلایی');
        $this->level($w['parent'], 2500, 'نقره‌ای');

        $list = $this->tap($w['parent'], 'rlvlplans');

        $this->assertStringContainsString('R50', $list);
        $this->assertStringContainsString('100,000', $list, 'gold: 50 × 2,000');
        $this->assertStringContainsString('125,000', $list, 'silver: 50 × 2,500');
        $this->assertStringContainsString('rlvlplannew', $list);
    }

    public function test_a_new_reseller_plan_is_born_reseller_only(): void
    {
        $w = $this->world();

        $this->tap($w['parent'], 'rlvlplannew');
        $this->tap($w['parent'], "planp:{$w['panel']->id}");
        $this->tap($w['parent'], 'planwlocok');
        $this->tap($w['parent'], "plancat:{$w['category']->id}");
        $this->type($w['parent'], 'ویژه نماینده');
        $this->type($w['parent'], '30');
        $this->type($w['parent'], '40');
        $this->type($w['parent'], '0');
        $this->tap($w['parent'], 'pwreset:no_reset');
        $done = $this->type($w['parent'], '160000');

        $plan = Plan::where('tenant_id', $w['parent']->id)->where('name', 'ویژه نماینده')->sole();
        $this->assertSame('reseller_only', $plan->visibility);
        $this->assertStringContainsString('فقط نماینده‌ها', $done);

        // …and the ordinary «➕» still makes a public plan: the preset does not leak into the next one.
        $this->tap($w['parent'], 'plannew');
        $this->assertArrayNotHasKey('visibility', BotUser::where('telegram_id', self::OWNER)->first()->meta['plan_wizard'] ?? []);
    }

    // ── the API buys only what its catalogue shows ──────────────────────

    public function test_the_api_refuses_a_hidden_plan_by_id(): void
    {
        $w = $this->world();
        $hidden = $this->plan($w, ['visibility' => 'hidden']);
        $sub = Tenant::create([
            'slug' => 'rplsub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $w['parent']->id, 'reseller_id' => $w['reseller']->id, 'currency' => 'IRT',
            'bot_token' => '2:RPLSUB', 'bot_username' => 'rplsubbot', 'branding' => ['name' => 'Sub'],
        ]);
        $w['reseller']->update(['tenant_id' => $sub->id, 'api_enabled' => true]);
        $token = $w['reseller']->fresh()->issuePanelToken();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/reseller/services', ['plan_id' => $hidden->id, 'location_id' => $w['node']->id])
            ->assertStatus(422);
    }

    // ── harness ─────────────────────────────────────────────────────────

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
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

    private function type(Tenant $tenant, string $text, int $from = self::OWNER): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $tenant = $tenant->fresh();
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $update = $hydrator->hydrate(array_merge(['update_id' => random_int(1000, 999999)], $payload), Update::class);
        TenantContext::for($tenant, fn () => $bot->processUpdate($update));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }
}
