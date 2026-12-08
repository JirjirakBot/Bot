<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\PricingService;
use App\Services\ResellerPurchaseService;
use App\Support\Exemptions;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Walkthrough — «🛒 خرید سرویس از اعتبار» in the reseller's own bot: an ordinary reseller is charged
 * on the location tap itself, so that tap must buy ONE service however many times it arrives — a
 * doubled tap, the older copy of the list still in the chat, a second tap landing while the first is
 * still being served — and a category with more plans than one keyboard holds is paged.
 */
class WalkthroughResellerStockBuyTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 7901;

    private const RESELLER = 7902;

    private Tenant $tenant;

    private Tenant $sub;

    private Reseller $reseller;

    private Category $category;

    private Location $node;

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
            'slug' => 'walkstock', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:WSTK', 'bot_username' => 'walkstockbot', 'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $me = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Sara <b>&']);
        $this->reseller = Reseller::create([
            'parent_tenant_id' => $this->tenant->id, 'bot_user_id' => $me->id,
            'status' => 'active', 'tier' => 'normal', 'credit' => 500000, 'discount_percent' => 20,
        ]);
        $this->sub = Tenant::create([
            'slug' => 'walkstock-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $this->tenant->id, 'reseller_id' => $this->reseller->id, 'currency' => 'IRT',
            'bot_token' => '2:WSTKS', 'bot_username' => 'walkstocksubbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::RESELLER]],
        ]);
        BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Sara <b>&']);

        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->node = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $this->category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'دسته <i>&', 'is_visible' => true]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function plan(string $name = 'پلن <b>&', int $sort = 0): Plan
    {
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $this->category->id, 'name' => $name, 'sort_order' => $sort,
            'duration_days' => 30, 'data_limit_gb' => 30, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true, 'is_manual' => false,
        ]);
        $plan->locations()->sync([$this->node->id => ['price_delta' => 0]]);

        return $plan;
    }

    private function orders(): int
    {
        return Order::where('tenant_id', $this->sub->id)->count();
    }

    private function credit(): int
    {
        return (int) $this->reseller->fresh()->credit;
    }

    // ── one tap, one service ────────────────────────────────────────────

    public function test_the_walk_to_a_location_charges_once_however_often_it_is_tapped(): void
    {
        $plan = $this->plan();

        $this->tap($this->sub, 'rbuy', self::RESELLER);
        $this->tap($this->sub, "rbuycat:{$this->category->id}", self::RESELLER);
        $this->tap($this->sub, "rbuyplan:{$plan->id}", self::RESELLER);
        $loc = "rbuyloc:{$plan->id}:{$this->node->id}";
        $this->assertButton($loc);
        $this->assertSame(500000, $this->credit(), 'a list is not a purchase');

        $this->tap($this->sub, $loc, self::RESELLER);
        $this->assertStringContainsString('کسر شد', $this->screenText());

        // The doubled tap.
        $this->tap($this->sub, $loc, self::RESELLER);
        $this->assertStringContainsString('صفحه قدیمی', $this->alerts());
        $this->assertNull($this->screen(), 'the success screen is left as it was');

        $this->assertSame(1, $this->orders(), 'one tap, one service');
        $this->assertSame(500000 - 160000, $this->credit());
        $this->assertSame(1, ResellerTransaction::count());

        // The list opened again is a new purchase.
        $this->tap($this->sub, "rbuyplan:{$plan->id}", self::RESELLER);
        $this->tap($this->sub, $loc, self::RESELLER);
        $this->assertSame(2, $this->orders());
        $this->assertSame(500000 - 2 * 160000, $this->credit());
    }

    public function test_an_older_copy_of_the_location_list_is_refused(): void
    {
        $plan = $this->plan();
        $other = $this->plan('دیگری');
        $loc = "rbuyloc:{$plan->id}:{$this->node->id}";

        // Two lists of the same plan in the chat; one bought from, then the older one tapped.
        $this->tap($this->sub, "rbuyplan:{$plan->id}", self::RESELLER, messageId: 10);
        $this->tap($this->sub, "rbuyplan:{$plan->id}", self::RESELLER, messageId: 11);
        $this->tap($this->sub, $loc, self::RESELLER, messageId: 11);
        $this->tap($this->sub, $loc, self::RESELLER, messageId: 10);
        $this->assertStringContainsString('صفحه قدیمی', $this->alerts());
        $this->assertSame(1, $this->orders());

        // A list left behind by opening another plan's is stale too.
        $this->tap($this->sub, "rbuyplan:{$plan->id}", self::RESELLER, messageId: 12);
        $this->tap($this->sub, "rbuyplan:{$other->id}", self::RESELLER, messageId: 13);
        $this->tap($this->sub, $loc, self::RESELLER, messageId: 12);
        $this->assertStringContainsString('صفحه قدیمی', $this->alerts());
        $this->assertSame(1, $this->orders());

        // …and a location tap that never had a list — a crafted or ancient callback — buys nothing.
        $this->tap($this->sub, "rbuyloc:{$other->id}:{$this->node->id}", self::RESELLER, messageId: 13);
        $this->assertSame(2, $this->orders(), 'the open list still buys');
        $this->tap($this->sub, "rbuyloc:{$other->id}:{$this->node->id}", self::RESELLER, messageId: 13);
        $this->assertSame(2, $this->orders());
        $this->assertSame(500000 - 2 * 160000, $this->credit());
    }

    public function test_a_second_tap_arriving_while_the_first_is_served_is_refused(): void
    {
        $plan = $this->plan();
        $loc = "rbuyloc:{$plan->id}:{$this->node->id}";
        $this->tap($this->sub, "rbuyplan:{$plan->id}", self::RESELLER);

        // The second tap lands after the first has passed its credit check and loaded the admin row
        // — the list still open in its copy — but before it has bought anything.
        $second = null;
        $this->app->instance(ResellerPurchaseService::class, new class(app(PricingService::class), function () use (&$second, $loc) {
            $second = $this->tap($this->sub, $loc, self::RESELLER);
        }) extends ResellerPurchaseService
        {

            private bool $fired = false;

            public function __construct(PricingService $pricing, private readonly Closure $interleave)
            {
                parent::__construct($pricing);
            }

            public function spendable(Reseller $reseller): int
            {
                if (! $this->fired) {
                    $this->fired = true;
                    ($this->interleave)();
                }

                return parent::spendable($reseller);
            }
        });

        $first = $this->tap($this->sub, $loc, self::RESELLER);

        $this->assertNotNull($second);
        $this->assertSame(1, $this->orders(), 'two taps in flight, one service');
        $this->assertSame(500000 - 160000, $this->credit());
        $this->assertStringContainsString('صفحه قدیمی', implode("\n", array_column(array_column($first, 'params'), 'text')));
    }

    public function test_too_little_credit_leaves_the_list_usable(): void
    {
        $plan = $this->plan();
        $loc = "rbuyloc:{$plan->id}:{$this->node->id}";
        $this->reseller->update(['credit' => 100000]);

        $this->tap($this->sub, "rbuyplan:{$plan->id}", self::RESELLER);
        $this->tap($this->sub, $loc, self::RESELLER);
        $this->assertStringContainsString('اعتبار کافی نیست', $this->alerts());
        $this->assertSame(0, $this->orders());

        // Topped up, the same list buys — it was refused, not spent.
        $this->reseller->update(['credit' => 500000]);
        $this->tap($this->sub, $loc, self::RESELLER);
        $this->assertSame(1, $this->orders());
        $this->assertSame(500000 - 160000, $this->credit());
    }

    public function test_an_exempt_resellers_pay_from_credit_charges_once(): void
    {
        $plan = $this->plan();
        Exemptions::saveReseller($this->reseller, [Exemptions::PURCHASE]);

        $this->tap($this->sub, "rbuyplan:{$plan->id}", self::RESELLER);
        $this->tap($this->sub, "rbuyloc:{$plan->id}:{$this->node->id}", self::RESELLER);
        $this->assertButton("rbuypay:{$plan->id}:{$this->node->id}");
        $this->assertSame(500000, $this->credit(), 'asked, not charged');

        $this->tap($this->sub, "rbuypay:{$plan->id}:{$this->node->id}", self::RESELLER);
        $this->tap($this->sub, "rbuypay:{$plan->id}:{$this->node->id}", self::RESELLER);
        $this->assertStringContainsString('صفحه قدیمی', $this->alerts());
        // …nor does the location list behind the choice screen charge, the exemption since removed.
        Exemptions::saveReseller($this->reseller->fresh(), []);
        $this->tap($this->sub, "rbuyloc:{$plan->id}:{$this->node->id}", self::RESELLER);

        $this->assertSame(2, $this->orders(), 'the list was still open: one purchase from it');
        $this->tap($this->sub, "rbuyloc:{$plan->id}:{$this->node->id}", self::RESELLER);
        $this->assertSame(2, $this->orders());
        $this->assertSame(500000 - 2 * 160000, $this->credit());
    }

    // ── a big category ──────────────────────────────────────────────────

    public function test_a_category_with_more_plans_than_a_keyboard_holds_is_paged(): void
    {
        $plans = [];
        for ($i = 0; $i < 105; $i++) {
            $plans[] = $this->plan("پلن {$i} <b>&", intdiv($i, 3));
        }

        $this->tap($this->sub, "rbuycat:{$this->category->id}", self::RESELLER);
        $this->assertButton("rbuycatpg:{$this->category->id}:1");
        $this->assertButton('rbuy', 'and a way back');
        $this->assertStringContainsString('صفحه ۱ از ۶', $this->screenText());

        // Every plan exactly once across the pages, in the shop's order.
        $seen = [];
        for ($page = 0; $page < 6; $page++) {
            $this->tap($this->sub, "rbuycatpg:{$this->category->id}:{$page}", self::RESELLER);
            foreach ($this->callbacks() as $cb) {
                if (preg_match('/^rbuyplan:(\d+)$/', $cb, $m)) {
                    $seen[] = (int) $m[1];
                }
            }
        }
        $this->assertSame(array_map(fn ($p) => $p->id, $plans), $seen);

        // Past the end is the last page, not an empty one.
        $this->tap($this->sub, "rbuycatpg:{$this->category->id}:99", self::RESELLER);
        $this->assertButton("rbuyplan:{$plans[104]->id}");

        // A plan on page 4 comes back to page 4.
        $this->tap($this->sub, "rbuyplan:{$plans[70]->id}", self::RESELLER);
        $this->assertButton("rbuycatpg:{$this->category->id}:3");
        $this->tap($this->sub, "rbuycatpg:{$this->category->id}:3", self::RESELLER);
        $this->assertButton("rbuyplan:{$plans[70]->id}");
    }

    public function test_a_small_category_shows_no_pager(): void
    {
        $plan = $this->plan();

        $this->tap($this->sub, "rbuycat:{$this->category->id}", self::RESELLER);
        $this->assertButton("rbuyplan:{$plan->id}");
        $this->assertSame([], array_filter($this->callbacks(), fn ($cb) => str_starts_with($cb, 'rbuycatpg:')));
        $this->assertStringNotContainsString('صفحه', $this->screenText());

        $this->tap($this->sub, "rbuyplan:{$plan->id}", self::RESELLER);
        $this->assertButton("rbuycatpg:{$this->category->id}:0");
        $this->tap($this->sub, "rbuycatpg:{$this->category->id}:0", self::RESELLER);
        $this->assertButton("rbuyplan:{$plan->id}");
    }

    }
