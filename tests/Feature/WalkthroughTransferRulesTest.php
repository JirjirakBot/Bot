<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\PanelTransferRule;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Walkthrough — «🖥 پنل ← 🔀 قوانین انتقال»: ➕ the four-step wizard (target, allowed, volume, time),
 * cancel and bad input at each typed step, skips, the rule card's toggle/edits/clears, 🗑 with confirm,
 * and a shop with enough servers to fill the lists.
 */
class WalkthroughTransferRulesTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 7401;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        FakePanelAdapter::$delayedStart = true;
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->tenant = Tenant::create([
            'slug' => 'walkptr', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:T', 'bot_username' => 'walkptrbot', 'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
    }

    private function owner(): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::OWNER)->first();
    }

    private function panel(string $name): Panel
    {
        return Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://'.uniqid().'.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    public function test_the_create_wizard_every_step_and_its_exits(): void
    {
        $a = $this->panel('آلمان <b>& '.str_repeat('خیلی بلند ', 6));
        $b = $this->panel('هلند <i>');
        $owner = $this->owner();

        $this->tap($this->tenant, "apanel:{$a->id}", self::OWNER);
        $this->assertButton("panelsale:{$a->id}");
        $this->tap($this->tenant, "panelsale:{$a->id}", self::OWNER);
        $this->assertButton("ptrlist:{$a->id}");
        $this->tap($this->tenant, "ptrlist:{$a->id}", self::OWNER);
        $this->assertButton("ptrnew:{$a->id}", 'the list has its ➕');

        // Step 1 → the ❌ there goes back to the list.
        $this->tap($this->tenant, "ptrnew:{$a->id}", self::OWNER);
        $this->assertButton("ptrpick:{$a->id}:{$b->id}");
        $this->assertButton("ptrlist:{$a->id}");
        $this->tap($this->tenant, "ptrpick:{$a->id}:{$a->id}", self::OWNER); // crafted: to itself
        $this->assertStringContainsString('پیدا نشد', $this->alerts());

        // Steps 3 and 4 are typed: cancel from each lands on this panel's rule list, no rule saved.
        foreach (['vol', 'time'] as $at) {
            $this->tap($this->tenant, "ptrpick:{$a->id}:{$b->id}", self::OWNER);
            $this->tap($this->tenant, "ptrallow:{$a->id}:{$b->id}:1", self::OWNER);
            $this->assertArmed($owner, "ptrvol:{$a->id}");
            if ($at === 'time') {
                $this->say($this->tenant, '۰٫۸', self::OWNER);
                $this->assertArmed($owner, "ptrtime:{$a->id}");
            }
            $this->cancelWizard($this->tenant, self::OWNER);
            $this->assertNoWizard($owner);
            $this->assertButton("ptrnew:{$a->id}", "cancel at the {$at} step returns to the rule list");
            $this->assertSame(0, PanelTransferRule::count());
        }

        // Bad ratios are asked again.
        $this->tap($this->tenant, "ptrpick:{$a->id}:{$b->id}", self::OWNER);
        $this->tap($this->tenant, "ptrallow:{$a->id}:{$b->id}:1", self::OWNER);
        foreach (['', '🙂', '<b>&', 'نیم', '0', '0.05', '11', '-1', '1,000', str_repeat('۹', 400)] as $bad) {
            $this->say($this->tenant, $bad, self::OWNER);
            $this->assertArmed($owner, "ptrvol:{$a->id}", "«{$bad}» accepted as a ratio");
        }
        $this->say($this->tenant, '۰٫۸', self::OWNER);
        $this->tap($this->tenant, 'ptrtskip', self::OWNER);
        $rule = PanelTransferRule::sole();
        $this->assertEqualsWithDelta(0.8, (float) $rule->volume_ratio, 0.0001);
        $this->assertNull($rule->time_ratio);
        $this->assertNoWizard($owner);

        // Stale skip buttons from the finished wizard, and a double-tapped skip.
        $this->tap($this->tenant, 'ptrtskip', self::OWNER);
        $this->tap($this->tenant, 'ptrvskip', self::OWNER);
        $this->assertStringContainsString('معتبر نیست', $this->alerts());
        $this->assertSame(1, PanelTransferRule::count());

        // The same route again is refused and the list redrawn.
        $this->tap($this->tenant, "ptrallow:{$a->id}:{$b->id}:0", self::OWNER);
        $this->assertStringContainsString('از قبل قانون دارد', $this->alerts());
        $this->assertTrue((bool) $rule->fresh()->allowed);

        // The card: toggle twice, edit a ratio (cancel, bad, good), clear it.
        $this->tap($this->tenant, "ptrview:{$rule->id}", self::OWNER);
        $this->assertButton("ptrdelask:{$rule->id}");
        $this->tap($this->tenant, "ptrtog:{$rule->id}", self::OWNER);
        $this->tap($this->tenant, "ptrtog:{$rule->id}", self::OWNER);
        $this->assertTrue((bool) $rule->fresh()->allowed);
        $this->tap($this->tenant, "ptredt:{$rule->id}", self::OWNER);
        $this->assertArmed($owner, "ptrtimeed:{$rule->id}");
        $this->tap($this->tenant, 'cancel', self::OWNER);
        $this->assertNoWizard($owner);
        $this->assertButton("ptrtog:{$rule->id}", 'cancel from a ratio edit returns to the rule card');
        $this->tap($this->tenant, "ptredt:{$rule->id}", self::OWNER);
        $this->say($this->tenant, 'دو', self::OWNER);
        $this->assertArmed($owner, "ptrtimeed:{$rule->id}");
        $this->say($this->tenant, '٢', self::OWNER);
        $this->assertEqualsWithDelta(2.0, (float) $rule->fresh()->time_ratio, 0.0001);
        $this->tap($this->tenant, "ptrclrv:{$rule->id}", self::OWNER);
        $this->assertNull($rule->fresh()->volume_ratio);

        // 🗑 asks; the confirm deletes; the stale confirm is harmless.
        $this->tap($this->tenant, "ptrdelask:{$rule->id}", self::OWNER);
        $this->assertButton("ptrdel:{$rule->id}");
        $this->assertSame(1, PanelTransferRule::count());
        $this->tap($this->tenant, "ptrdel:{$rule->id}", self::OWNER);
        $this->assertSame(0, PanelTransferRule::count());
        $this->tap($this->tenant, "ptrdel:{$rule->id}", self::OWNER);
        $this->tap($this->tenant, "ptrview:{$rule->id}", self::OWNER);
        $this->assertStringContainsString('پیدا نشد', $this->alerts());

        // A rule typed into after it was deleted.
        $this->tap($this->tenant, "ptrpick:{$a->id}:{$b->id}", self::OWNER);
        $this->tap($this->tenant, "ptrallow:{$a->id}:{$b->id}:0", self::OWNER);
        $rule = PanelTransferRule::sole();
        $this->tap($this->tenant, "ptrview:{$rule->id}", self::OWNER);
        $this->tap($this->tenant, "ptrtog:{$rule->id}", self::OWNER);
        $this->tap($this->tenant, "ptredv:{$rule->id}", self::OWNER);
        $rule->delete();
        $this->say($this->tenant, '1.5', self::OWNER);
        $this->assertNoWizard($owner);
    }

    public function test_a_shop_with_forty_servers_every_route_ruled(): void
    {
        $panels = [];
        for ($i = 0; $i < 40; $i++) {
            $panels[] = $this->panel('سرور شمارهٔ '.$i.' <b>& '.str_repeat('نام', 10));
        }
        $hub = $panels[0];
        foreach (array_slice($panels, 1) as $i => $p) {
            PanelTransferRule::create([
                'tenant_id' => $this->tenant->id, 'from_panel_id' => $hub->id, 'to_panel_id' => $p->id,
                'allowed' => $i % 3 !== 0, 'volume_ratio' => 0.75, 'time_ratio' => 1.25,
            ]);
            PanelTransferRule::create([
                'tenant_id' => $this->tenant->id, 'from_panel_id' => $p->id, 'to_panel_id' => $hub->id, 'allowed' => true,
            ]);
        }

        $seen = [];
        $this->tap($this->tenant, "ptrlist:{$hub->id}", self::OWNER);
        $this->assertButton("ptrnew:{$hub->id}");
        for ($page = 0; $page < 10; $page++) {
            $this->tap($this->tenant, $page === 0 ? "ptrlist:{$hub->id}" : "ptrlistp:{$hub->id}:{$page}", self::OWNER);
            foreach ($this->callbacks() as $cb) {
                if (preg_match('/^ptrdelask:(\d+)$/', $cb, $m)) {
                    $seen[(int) $m[1]] = true;
                }
            }
        }
        $this->assertCount(39, $seen, 'every outgoing rule is reachable on some page');

        $this->tap($this->tenant, "ptrnew:{$hub->id}", self::OWNER);
        $this->assertStringContainsString('قانون نوشته‌اید', $this->alerts());
        $this->tap($this->tenant, "ptrlist:{$panels[5]->id}", self::OWNER);
        $this->tap($this->tenant, "ptrnew:{$panels[5]->id}", self::OWNER);
    }

    public function test_the_customer_move_picker_and_preview_with_twenty_ruled_destinations(): void
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $locations = [];
        $panels = [];
        for ($i = 0; $i < 20; $i++) {
            $panels[] = $p = $this->panel('سرور '.$i.' <b>& '.str_repeat('بلند', 8));
            $locations[] = Location::create([
                'tenant_id' => $this->tenant->id, 'panel_id' => $p->id, 'name' => '🇩🇪 لوکیشن <i>'.$i.' '.str_repeat('نام', 6),
                'external_ref' => (string) ($i + 1), 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
            ]);
        }
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'p', 'duration_days' => 30,
            'data_limit_gb' => 10, 'protocols' => ['vless'], 'price_retail' => 30000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync(collect($locations)->mapWithKeys(fn (Location $l) => [$l->id => ['price_delta' => 0]])->all());
        foreach (array_slice($panels, 1) as $i => $to) {
            PanelTransferRule::create([
                'tenant_id' => $this->tenant->id, 'from_panel_id' => $panels[0]->id, 'to_panel_id' => $to->id,
                'allowed' => true, 'volume_ratio' => 0.5 + $i / 10, 'time_ratio' => 2 - $i / 20,
            ]);
        }
        $customer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 7499, 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 30000, 'currency' => 'IRT', 'meta' => ['location_id' => $locations[0]->id],
        ]);
        $account = app(ProvisioningService::class)->provision($order);

        $this->tap($this->tenant, "svcmigrate:{$account->id}", 7499);
        $to = $this->assertButtonLike('/^svcmigrateto:'.$account->id.':\d+$/', 'the picker offers the ruled servers');
        $this->tap($this->tenant, $to, 7499);
        $ok = $this->assertButtonLike('/^svcmigrateok:/', 'a ruled route previews before it moves');
        $this->tap($this->tenant, "svcmigrate:{$account->id}", 7499); // «انتخاب سرور دیگر»
        $this->tap($this->tenant, $to, 7499);
        $this->tap($this->tenant, $ok, 7499);
        $this->tap($this->tenant, $ok, 7499); // double tap of the confirm
        $this->assertLessThanOrEqual(1, Order::where('type', 'migrate')->count(), 'one move, not two');
    }
}
