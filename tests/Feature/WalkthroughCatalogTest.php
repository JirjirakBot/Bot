<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Walkthrough — the plan wizard with its new unit/hours/fraction steps, and «📏 محدودهٔ سرویس دلخواه»,
 * clicked through the way the owner clicks them: every step, cancel from every step, back, bad input
 * of every shape, stale buttons and double taps, with a catalogue big enough to stress the lists.
 */
class WalkthroughCatalogTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 7101;

    private Tenant $tenant;

    private Panel $panel;

    private Location $loc;

    private Category $cat;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$locations = null;
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'walkcat', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:T', 'bot_username' => 'walkcatbot', 'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'Main <b>&',
            'base_url' => 'http://p.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->loc = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE <i>',
            'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $this->cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'VPN <b>', 'is_visible' => true, 'default_duration_days' => 30]);
    }

    private function owner(): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::OWNER)->first();
    }

    /** Walk the create wizard up to (and including) step $upTo; returns the awaiting state reached. */
    private function planTo(int $upTo, string $unit = 'd'): void
    {
        $t = $this->tenant;
        $steps = [
            1 => fn () => $this->tap($t, 'plannew', self::OWNER),
            2 => fn () => $this->tap($t, "planp:{$this->panel->id}", self::OWNER),
            3 => fn () => $this->tap($t, 'planwlocok', self::OWNER),
            4 => fn () => $this->tap($t, "plancat:{$this->cat->id}", self::OWNER),
            5 => fn () => $this->say($t, 'پلن <b>& ویژه 🚀', self::OWNER),
            6 => fn () => $this->tap($t, "planunit:{$unit}", self::OWNER),
            7 => fn () => $this->say($t, $unit === 'h' ? '۳۶' : '۳۰', self::OWNER),
            8 => fn () => $this->say($t, '۰٫۵', self::OWNER),
            9 => fn () => $this->say($t, '۲', self::OWNER),
            // «🔁 نوع ریست حجم» — a callback step, drawn because the fake panel can run a cycle.
            10 => fn () => $this->tap($t, 'pwreset:no_reset', self::OWNER),
        ];
        foreach ($steps as $i => $step) {
            if ($i > $upTo) {
                break;
            }
            $step();
        }
    }

    public function test_the_plan_wizard_end_to_end_in_hours_with_a_fraction_of_a_gigabyte(): void
    {
        $this->planTo(10, 'h');
        $this->assertArmed($this->owner(), 'planprice');
        $this->say($this->tenant, '۱۲۰٬۰۰۰', self::OWNER);

        $plan = Plan::where('tenant_id', $this->tenant->id)->sole();
        $this->assertSame(1, (int) $plan->duration_days);
        $this->assertSame(12, (int) $plan->duration_hours);
        $this->assertEqualsWithDelta(0.5, (float) $plan->data_limit_gb, 0.0001);
        $this->assertSame(2, (int) $plan->ip_limit);
        $this->assertSame(120000, (int) $plan->price_retail);
        $this->assertNoWizard($this->owner());
        $this->assertButton('admin:plans');

        // The same number sent again after the plan exists is not a second plan.
        $this->say($this->tenant, '120000', self::OWNER);
        $this->assertSame(1, Plan::where('tenant_id', $this->tenant->id)->count());

        // The plan card, and the edit prompts for the new fields.
        $this->tap($this->tenant, "aplan:{$plan->id}", self::OWNER);
        $this->assertStringContainsString('۱ روز و ۱۲ ساعت', $this->screenText());
        $this->tap($this->tenant, "pset:dur:{$plan->id}", self::OWNER);
        $this->assertButton("pdurunit:h:{$plan->id}");
        $this->tap($this->tenant, "pdurunit:h:{$plan->id}", self::OWNER);
        foreach (['', '۰', '1.5', '۱٫۵', 'دوازده', '🙂', '<b>&', '-12'] as $bad) {
            $this->say($this->tenant, $bad, self::OWNER);
            $this->assertSame(12, (int) $plan->fresh()->duration_hours, "«{$bad}» changed the hours");
        }
        $this->tap($this->tenant, 'cancel', self::OWNER);
        $this->assertNoWizard($this->owner());
        $this->assertButton("pset:dur:{$plan->id}", 'cancel from a plan field returns to the plan card');
    }

    public function test_cancel_from_every_step_of_the_plan_wizard_returns_to_the_plan_list(): void
    {
        foreach (['d' => range(1, 9), 'h' => [6, 7]] as $unit => $stepsList) {
            foreach ($stepsList as $upTo) {
                $this->planTo($upTo, $unit);
                $this->tap($this->tenant, 'cancel', self::OWNER);
                if (in_array('cancelyes', $this->callbacks(), true)) {
                    $this->tap($this->tenant, 'cancelyes', self::OWNER);
                }
                $this->assertNoWizard($this->owner());
                $this->assertButton('plannew', "cancel after step {$upTo} ({$unit}) lands on the plan list");
                $this->assertSame(0, Plan::where('tenant_id', $this->tenant->id)->count());
            }
        }
    }

    public function test_back_from_the_typed_steps_goes_one_step_back_and_a_stale_unit_button_is_refused(): void
    {
        $this->planTo(7, 'h'); // at the volume step
        $this->assertArmed($this->owner(), 'plangb');
        $this->tap($this->tenant, 'wizback', self::OWNER);
        $back = $this->owner()->meta['awaiting'] ?? null;
        $this->assertContains($back, ['plandurh', 'plandurunit'], 'back from the volume step returns to the length');

        // Cancel, then press the unit button of the abandoned wizard: it must not resurrect it.
        $this->tap($this->tenant, 'cancel', self::OWNER);
        if (in_array('cancelyes', $this->callbacks(), true)) {
            $this->tap($this->tenant, 'cancelyes', self::OWNER);
        }
        $this->tap($this->tenant, 'planunit:h', self::OWNER);
        $this->assertStringContainsString('منقضی', $this->alerts());
        $this->assertArmed($this->owner(), null);
        $this->tap($this->tenant, 'planunit:x', self::OWNER);
    }

    public function test_bad_input_at_each_typed_plan_step_is_asked_again(): void
    {
        $bad = ['', '   ', '🙂', '<b>&', 'سی', str_repeat('۹', 400)];

        $this->planTo(5);  // unit picker; typed garbage there must not be taken as days
        // Not «۰»: typed at this step it is an answer — «بدون انقضا» (see ManualSaleAdminTest).
        foreach (['', '🙂', '<b>&', '1.5', '۱٫۵'] as $b) {
            $this->say($this->tenant, $b, self::OWNER);
            $this->assertContains($this->owner()->meta['awaiting'] ?? null, ['plandurunit', 'plandur'], "«{$b}» at the unit step");
        }

        $this->planTo(6, 'h');
        foreach ([...$bad, '0', '1.5', '۱٫۵', '-3'] as $b) {
            $this->say($this->tenant, $b, self::OWNER);
            $this->assertArmed($this->owner(), 'plandurh', "«{$b}» at the hours step");
        }
        $this->planTo(7);
        // A huge volume is clamped to the ceiling by design (Plan::parseVolume), not refused.
        foreach ([...array_slice($bad, 0, 5), '0.001', '1,000', '-1'] as $b) {
            $this->say($this->tenant, $b, self::OWNER);
            $this->assertArmed($this->owner(), 'plangb', "«{$b}» at the volume step");
        }
        $this->assertSame(0, Plan::where('tenant_id', $this->tenant->id)->count());
    }

    public function test_the_plan_list_with_sixty_plans_and_long_names_renders_in_limits(): void
    {
        for ($i = 0; $i < 60; $i++) {
            Plan::create([
                'tenant_id' => $this->tenant->id, 'category_id' => $this->cat->id,
                'name' => str_repeat('پلن خیلی خیلی طولانی ', 3).'<b>&'.$i, 'duration_days' => $i % 3 ? 30 : 0,
                'duration_hours' => $i % 3 ? null : 12, 'data_limit_gb' => $i % 2 ? 0.5 : 50,
                'protocols' => ['vless'], 'price_retail' => 1000000 + $i, 'visibility' => 'public', 'is_active' => true,
            ]);
        }
        $this->tap($this->tenant, 'admin:plans', self::OWNER);
        $this->assertButton('plannew');
        $this->tap($this->tenant, 'aplanpg:1', self::OWNER);
        $this->tap($this->tenant, 'aplanpg:99', self::OWNER);
        $first = Plan::where('tenant_id', $this->tenant->id)->orderBy('id')->first();
        $this->tap($this->tenant, "aplan:{$first->id}", self::OWNER);
        $this->tap($this->tenant, "planpreview:{$first->id}", self::OWNER);
    }

    // ── «📏 محدودهٔ سرویس دلخواه» ─────────────────────────────────────

    public function test_custom_limits_walkthrough(): void
    {
        $owner = $this->owner();
        $this->tap($this->tenant, 'admin:tiers', self::OWNER);
        $this->assertButton('cslimits');
        $this->tap($this->tenant, 'cslimits', self::OWNER);
        foreach (['cslimset:min_gb', 'cslimset:max_gb', 'cslimset:min_days', 'cslimset:max_days', 'admin:tiers'] as $cb) {
            $this->assertButton($cb);
        }
        $this->assertNotContains('cslimresetall', $this->callbacks(), 'nothing to reset yet');

        foreach (['min_gb', 'max_gb', 'min_days', 'max_days'] as $field) {
            $this->tap($this->tenant, "cslimset:{$field}", self::OWNER);
            $this->assertArmed($owner, "cslimit:{$field}");
            $this->tap($this->tenant, 'cancel', self::OWNER);
            $this->assertNoWizard($owner);
            $this->assertButton("cslimset:{$field}", "cancel on {$field} returns to the limits screen");
        }

        $this->tap($this->tenant, 'cslimset:max_days', self::OWNER);
        foreach (['', '🙂', '<b>&', 'سی', '1.5', '۱٫۵', '-30', '0', str_repeat('۹', 400)] as $bad) {
            $this->say($this->tenant, $bad, self::OWNER);
            $this->assertArmed($owner, 'cslimit:max_days', "«{$bad}» accepted as max days");
        }
        $this->say($this->tenant, '۳۶۵', self::OWNER);
        $this->assertNoWizard($owner);
        $this->assertButton('cslimits');

        $this->tap($this->tenant, 'cslimset:min_gb', self::OWNER);
        foreach (['', '🙂', '<b>&', '-1', '1,000'] as $bad) {
            $this->say($this->tenant, $bad, self::OWNER);
            $this->assertArmed($owner, 'cslimit:min_gb', "«{$bad}» accepted as min gb");
        }
        $this->say($this->tenant, '۰٫۵', self::OWNER);
        $this->assertNoWizard($owner);

        // Reset one, then everything — the destructive «all» asks first.
        $this->tap($this->tenant, 'cslimits', self::OWNER);
        $this->assertButton('cslimreset:min_gb');
        $this->assertButton('cslimresetall');
        $this->tap($this->tenant, 'cslimreset:min_gb', self::OWNER);
        $this->tap($this->tenant, 'cslimreset:min_gb', self::OWNER); // double tap: harmless
        $this->tap($this->tenant, 'cslimresetall', self::OWNER);
        $this->assertButton('cslimresetallok', 'resetting every limit asks first');
        $this->assertButton('cslimits');
        $this->assertNotNull($this->tenant->fresh()->branding['custom_limits']['max_days'] ?? null, 'asking is not resetting');
        $this->tap($this->tenant, 'cslimresetallok', self::OWNER);
        $this->assertNull($this->tenant->fresh()->branding['custom_limits']['max_days'] ?? null);
        $this->tap($this->tenant, 'cslimresetallok', self::OWNER); // stale confirm: harmless

        $this->tap($this->tenant, 'cslimset:bogus', self::OWNER);
        $this->assertArmed($owner, null);
    }
}
