<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\ResellerProgram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * A reseller's `limits` JSON is free-form — a hand edit, a restore from an older dump — and the
 * owner's «🔐 پنل‌های مجاز» list inside it was read three different ways: the sub-bot's catalogue
 * normalised it to ints, the stock-buy screen and the owner's own toggle screen compared it strictly
 * as it came, and a non-list value crashed the toggle outright.
 */
class ResellerLimitsGarbageTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 7901;

    private const RESELLER = 7902;

    private Tenant $shop;

    private Tenant $sub;

    private Reseller $reseller;

    private Panel $panel;

    private Plan $plan;

    private Location $node;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => Nutgram::fake());

        $this->shop = Tenant::create([
            'slug' => 'garb', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:GARB', 'bot_username' => 'garbbot', 'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $me = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Sara']);
        $this->reseller = Reseller::create([
            'parent_tenant_id' => $this->shop->id, 'bot_user_id' => $me->id,
            'status' => 'active', 'tier' => 'normal', 'credit' => 500000, 'discount_percent' => 20,
        ]);
        $this->sub = Tenant::create([
            'slug' => 'garb-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $this->shop->id, 'reseller_id' => $this->reseller->id, 'currency' => 'IRT',
            'bot_token' => '2:GARBS', 'bot_username' => 'garbsubbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::RESELLER]],
        ]);
        BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Sara']);

        $this->panel = Panel::create([
            'tenant_id' => $this->shop->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->node = Location::create([
            'tenant_id' => $this->shop->id, 'panel_id' => $this->panel->id, 'name' => 'DE', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $category = Category::create(['tenant_id' => $this->shop->id, 'name' => 'C', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->shop->id, 'category_id' => $category->id, 'name' => 'P',
            'duration_days' => 30, 'data_limit_gb' => 30, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true, 'is_manual' => false,
        ]);
        $this->plan->locations()->sync([$this->node->id => ['price_delta' => 0]]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** A panel id stored as a string is still hidden from this reseller's stock buy. */
    public function test_a_hidden_panel_written_as_a_string_is_hidden_from_the_stock_buy(): void
    {
        $this->reseller->update(['limits' => ['hidden_panels' => [(string) $this->panel->id]]]);

        $this->tap($this->sub, "rbuyplan:{$this->plan->id}", self::RESELLER);

        $this->assertNotContains("rbuyloc:{$this->plan->id}:{$this->node->id}", $this->callbacks(), 'the hidden server is not offered');
    }

    /** …and the owner's own list shows it hidden, so one tap shows it again rather than hiding it twice. */
    public function test_the_owners_panel_list_reads_a_string_id_as_hidden(): void
    {
        $this->reseller->update(['limits' => ['hidden_panels' => [(string) $this->panel->id]]]);

        $this->tap($this->shop, "arespanels:{$this->reseller->id}", self::OWNER);
        $this->assertStringContainsString('🔴', (string) $this->buttonLabelFor("arespaneltog:{$this->reseller->id}:{$this->panel->id}"));

        $this->tap($this->shop, "arespaneltog:{$this->reseller->id}:{$this->panel->id}", self::OWNER);
        $this->assertSame([], $this->reseller->fresh()->limits['hidden_panels']);
    }

    /** Limits that are not a list at all neither crash the owner's toggle nor approval. */
    public function test_garbage_limits_do_not_break_the_toggle_or_approval(): void
    {
        $this->reseller->update(['limits' => 'garbage']);

        $this->tap($this->shop, "arespaneltog:{$this->reseller->id}:{$this->panel->id}", self::OWNER);
        $this->assertSame([$this->panel->id], $this->reseller->fresh()->limits['hidden_panels']);

        $this->reseller->update(['limits' => ['hidden_panels' => 'nonsense'], 'status' => 'pending']);
        ResellerProgram::activate($this->reseller->fresh(), $this->shop);
        $this->assertSame('active', $this->reseller->fresh()->status);
        $this->assertSame([], $this->reseller->fresh()->limits['hidden_panels']);
    }
}
