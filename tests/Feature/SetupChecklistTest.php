<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\BotText;
use App\Support\SetupChecklist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The setup checklist, and the problem it exists for: a shop that cannot sell yet, or has left a
 * basic reminder off, is told so instead of being left to find out.
 *
 * The checklist is computed from real state rather than being a static tutorial, so it can be trusted
 * to disappear when the work is actually done — which is the only reason a seller will believe it.
 */
class SetupChecklistTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(array $attrs = []): Tenant
    {
        return Tenant::create(array_merge([
            'slug' => 'shop-'.uniqid(), 'name' => 'Shop', 'type' => 'seller',
            'currency' => 'IRT', 'status' => 'active', 'branding' => [],
        ], $attrs));
    }

    /** A shop with a panel and a plan but no card is still a shop that cannot be paid. */
    private function sellableTenant(): Tenant
    {
        $tenant = $this->tenant([
            'payment_config' => ['card' => ['cards' => [['number' => '6362141111222239', 'holder' => 'A']]]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 'k', 'status' => 'active', 'audience' => 'all',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '30GB',
            'duration_days' => 30, 'data_limit_gb' => 30, 'price_retail' => 100000,
            'is_active' => true, 'visibility' => 'public', 'protocols' => ['vless'],
        ]);
        $panel->refresh();

        return $tenant->fresh();
    }

            public function test_a_brand_new_shop_is_blocked_from_selling(): void
    {
        $tenant = $this->tenant();

        $this->assertTrue(SetupChecklist::isBlocked($tenant));
        $blocking = array_column(array_filter(SetupChecklist::todo($tenant), fn ($i) => $i['blocking']), 'key');
        $this->assertSame(['panel', 'plan', 'payment'], $blocking);
    }

    /** Blocking items come first — they are the only ones that stop money entirely. */
    public function test_blocking_items_are_listed_before_the_optional_ones(): void
    {
        $todo = SetupChecklist::todo($this->tenant());

        // No blocking item may appear after a non-blocking one.
        $seenOptional = false;
        foreach ($todo as $item) {
            $seenOptional = $seenOptional || ! $item['blocking'];
            $this->assertFalse($seenOptional && $item['blocking'], 'a blocking item was buried below an optional one');
        }
    }

    public function test_a_shop_with_panel_plan_and_card_can_sell(): void
    {
        $this->assertFalse(SetupChecklist::isBlocked($this->sellableTenant()));
    }

    /**
     * The wallet on its own must not count as a payment rail: a customer can only spend from it once
     * they have topped it up, and topping up needs one of the others. Counting it would tell a shop
     * it was ready to take money when it was not.
     */
    public function test_the_wallet_alone_does_not_count_as_a_payment_rail(): void
    {
        $tenant = $this->tenant(['switches' => ['payment_wallet' => true]]);

        $payment = array_values(array_filter(SetupChecklist::for($tenant), fn ($i) => $i['key'] === 'payment'))[0];
        $this->assertFalse($payment['done']);
    }

    /** A configured card that is switched OFF is not a usable rail either. */
    public function test_a_switched_off_card_does_not_count(): void
    {
        $tenant = $this->tenant([
            'payment_config' => ['card' => ['cards' => [['number' => '6362141111222239']]]],
            'switches' => ['payment_card' => false],
        ]);

        $payment = array_values(array_filter(SetupChecklist::for($tenant), fn ($i) => $i['key'] === 'payment'))[0];
        $this->assertFalse($payment['done']);
    }

    // ── the money-on-the-table items ────────────────────────────────────

    /** An off-by-default reminder a fresh shop has not turned on is still on its todo list. */
    public function test_the_expiry_reminder_is_reported_when_it_is_off(): void
    {
        $keys = array_column(SetupChecklist::todo($this->tenant(['switches' => ['cron_expiry' => false]])), 'key');

        $this->assertContains('expiry', $keys);
    }

    public function test_enabling_a_feature_removes_it_from_the_list(): void
    {
        $tenant = $this->tenant(['switches' => ['cron_expiry' => false]]);
        $this->assertContains('expiry', array_column(SetupChecklist::todo($tenant), 'key'));

        $tenant->update(['switches' => ['cron_expiry' => true]]);

        $this->assertNotContains('expiry', array_column(SetupChecklist::todo($tenant->fresh()), 'key'));
    }

    public function test_progress_counts_and_percent_track_the_real_state(): void
    {
        $fresh = SetupChecklist::progress($this->tenant());
        $sellable = SetupChecklist::progress($this->sellableTenant());

        $this->assertSame($fresh['total'], $sellable['total']);
        $this->assertGreaterThan($fresh['done'], $sellable['done']);
        $this->assertGreaterThan($fresh['percent'], $sellable['percent']);
    }

    // ── dismissal ───────────────────────────────────────────────────────

    /**
     * Dismissal must never be able to hide a shop that cannot sell. Whatever the owner clicked, "no
     * panel" has to keep saying so.
     */
    public function test_dismissal_cannot_hide_a_shop_that_cannot_sell(): void
    {
        $tenant = $this->tenant(['branding' => ['setup_dismissed' => true]]);

        $this->assertTrue(SetupChecklist::isBlocked($tenant));
        $this->assertTrue(SetupChecklist::shouldNag($tenant), 'a blocked shop must keep being told');
    }

    public function test_dismissal_hides_the_optional_nag_once_nothing_is_blocking(): void
    {
        $tenant = $this->sellableTenant();
        $this->assertTrue(SetupChecklist::shouldNag($tenant), 'features are still off, so it should nag');

        $tenant->update(['branding' => array_merge($tenant->branding ?? [], ['setup_dismissed' => true])]);

        $this->assertFalse(SetupChecklist::shouldNag($tenant->fresh()));
    }

    public function test_a_fully_configured_shop_is_not_nagged_at_all(): void
    {
        $tenant = $this->sellableTenant();
        foreach (SetupChecklist::todo($tenant) as $item) {
            match ($item['key']) {
                'expiry' => $tenant->update(['switches' => array_merge($tenant->switches ?? [], ['cron_expiry' => true])]),
                'support' => $tenant->update(['branding' => array_merge($tenant->branding ?? [], ['support' => '@help'])]),
                'texts' => $tenant->update(['branding' => array_merge($tenant->branding ?? [], ['welcome_text' => 'سلام'])]),
                default => null,
            };
            $tenant = $tenant->fresh();
        }

        $this->assertSame([], SetupChecklist::todo($tenant), 'something could not be completed: '
            .implode(', ', array_column(SetupChecklist::todo($tenant), 'key')));
        $this->assertFalse(SetupChecklist::shouldNag($tenant));
        $this->assertSame(100, SetupChecklist::progress($tenant)['percent']);
    }

    /**
     * The welcome text has TWO storage locations and the checklist must accept either.
     *
     * `branding['texts']['welcome']` is what «📝 متن‌های ربات» writes — the button this very row links
     * to. `branding['welcome_text']` is the pre-CMS key, still honoured for tenants that set it before
     * the text editor existed. The checklist originally checked only the legacy one, so a seller who
     * edited their welcome through the button it handed them was told, immediately afterwards, that
     * the job was still outstanding. Reported from a live shop sitting at 89% after doing the work.
     */
    public function test_a_welcome_edited_through_the_text_editor_counts_as_done(): void
    {
        $tenant = $this->tenant(['branding' => ['texts' => ['welcome' => 'سلام به فروشگاه ما']]]);

        $this->assertTrue(BotText::isOverridden($tenant, 'welcome'));
        $this->assertNotContains('texts', array_column(SetupChecklist::todo($tenant), 'key'));
    }

    /** The pre-CMS key still counts, so upgrading tenants are not sent back to redo it. */
    public function test_the_legacy_welcome_key_still_counts_as_done(): void
    {
        $tenant = $this->tenant(['branding' => ['welcome_text' => 'سلام قدیمی']]);

        $this->assertTrue(BotText::isOverridden($tenant, 'welcome'));
        $this->assertNotContains('texts', array_column(SetupChecklist::todo($tenant), 'key'));
    }

    public function test_an_untouched_welcome_is_reported_as_outstanding(): void
    {
        $tenant = $this->tenant();

        $this->assertFalse(BotText::isOverridden($tenant, 'welcome'));
        $this->assertContains('texts', array_column(SetupChecklist::todo($tenant), 'key'));
    }

    /** Whitespace is not an override — it would render as a blank welcome screen. */
    public function test_a_blank_welcome_override_does_not_count(): void
    {
        foreach ([['texts' => ['welcome' => '   ']], ['welcome_text' => '  ']] as $branding) {
            $this->assertFalse(BotText::isOverridden($this->tenant(['branding' => $branding]), 'welcome'));
        }
    }

    // ── presentation ────────────────────────────────────────────────────

    /** Every item must carry a callback that goes somewhere, or the checklist is a dead end. */
    public function test_every_item_points_at_a_registered_callback(): void
    {
        $source = $this->botSource();
        preg_match_all("/onCallbackQueryData\(\s*'([^']+)'/", $source, $m);
        $routes = $m[1];

        foreach (SetupChecklist::for($this->tenant()) as $item) {
            $matched = false;
            foreach ($routes as $route) {
                $pattern = '/^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '[^:]+', preg_quote($route, '/')).'$/';
                if (preg_match($pattern, $item['callback'])) {
                    $matched = true;
                    break;
                }
            }
            $this->assertTrue($matched, "[{$item['key']}] points at [{$item['callback']}], which has no handler");
        }
    }

    public function test_the_progress_bar_is_a_fixed_width(): void
    {
        foreach ([0, 1, 50, 99, 100] as $percent) {
            $this->assertSame(10, mb_strlen(SetupChecklist::bar($percent)), "bar broke at {$percent}%");
        }
        $this->assertSame(str_repeat('▱', 10), SetupChecklist::bar(0));
        $this->assertSame(str_repeat('▰', 10), SetupChecklist::bar(100));
    }
}
