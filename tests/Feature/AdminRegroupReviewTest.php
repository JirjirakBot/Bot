<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Kernel\AdminMap;
use App\Bot\Screens\SettingsScreen;
use App\Models\BotUser;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use ReflectionClass;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\WalksBot;
use Tests\TestCase;
use App\Models\Category;
use App\Models\Location;

/**
 * The independent review of the admin regroup (c2231f30), as tests: the shop type and the viewer's
 * scope across every door, the rail pages, the advanced/sale wizards, resellers.
 */
class AdminRegroupReviewTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 8801;

    private const SCOPED = 8802;

    private Tenant $tenant;

    private Plan $plan;

    private Panel $panel;

    protected function setUp(): void
    {
        parent::setUp();
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        Http::fake(fn () => Http::response(['success' => true, 'obj' => [], 'data' => []]));
        $this->tenant = $this->shop();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        Mockery::close();
        parent::tearDown();
    }

        private function refused(): bool
    {
        return str_contains($this->alerts(), 'دسترسی') || str_contains($this->alerts(), 'اجازه');
    }

                                    // ── the rail pages ───────────────────────────────────────────────────────────────────────

    public function test_every_rail_page_offers_its_settings_and_each_settings_screen_returns_to_it(): void
    {
        $names = (new ReflectionClass(SettingsScreen::class))->getConstant('RAIL_NAMES');
        $settings = (new ReflectionClass(SettingsScreen::class))->getConstant('RAIL_SETTINGS');

        foreach (array_keys($names) as $rail) {
            if ($rail === 'stars') {
                continue;   // straight to «⭐ استارز تلگرام», which has its own switch
            }
            $this->tap($this->tenant, "payrail:{$rail}", self::OWNER);
            $this->assertContains("admin:toggle:payment_{$rail}", $this->callbacks(), "{$rail} has no switch");
            foreach ($settings[$rail] ?? [] as [, $cb]) {
                $this->assertContains($cb, $this->callbacks(), "{$rail} page lost {$cb}");
            }

            // The first settings screen leads back to this rail's page — unless it is a wizard prompt,
            // or a screen of its own that the rail only borrows (the coin exchange, under «🛍»).
            if (($first = $settings[$rail][0][1] ?? null) !== null && ! in_array($first, ['admin:gwcred', 'admin:cryptoshop'], true)) {
                $this->tap($this->tenant, $first, self::OWNER);
                $this->assertContains("payrail:{$rail}", $this->callbacks(), "{$first} does not return to {$rail}’s page");
            }

            // The switch redraws the rail's own page.
            $this->tap($this->tenant, "admin:toggle:payment_{$rail}", self::OWNER);
            $this->assertStringContainsString($names[$rail], $this->screenText(), "toggling {$rail} left its page");
            $this->tap($this->tenant, "admin:toggle:payment_{$rail}", self::OWNER);
        }
    }

    // ── wizards opened from the advanced and the sale pages ─────────────────────────────────

    public function test_a_field_asked_from_a_plans_advanced_page_returns_there_on_cancel_and_on_save(): void
    {
        $id = $this->plan->id;
        $this->tap($this->tenant, "pset:badge:{$id}", self::OWNER);
        $this->cancelWizard($this->tenant, self::OWNER);
        $this->assertContains("planfair:{$id}", $this->callbacks(), 'cancel lands on the advanced page');

        $this->tap($this->tenant, "pset:badge:{$id}", self::OWNER);
        $this->say($this->tenant, 'جدید', self::OWNER);
        $this->assertContains("planadv:{$id}", $this->callbacks(), 'saving offers the way back to the advanced page');

        // The device cap moved onto the card (item 16): its wizard returns to the card.
        $this->tap($this->tenant, "pset:iplimit:{$id}", self::OWNER);
        $this->cancelWizard($this->tenant, self::OWNER);
        $this->assertContains("plandelask:{$id}", $this->callbacks(), 'a field now on the card returns to the card');

        // A field from the card still returns to the card.
        $this->tap($this->tenant, "pset:price:{$id}", self::OWNER);
        $this->say($this->tenant, '120000', self::OWNER);
        $this->assertContains("aplan:{$id}", $this->callbacks());
    }

    public function test_a_field_asked_from_a_servers_sale_page_returns_there_on_cancel_and_on_save(): void
    {
        $id = $this->panel->id;
        $this->tap($this->tenant, "peset:cgb:{$id}", self::OWNER);
        $this->cancelWizard($this->tenant, self::OWNER);
        $this->assertContains("panelxgb:{$id}", $this->callbacks(), 'cancel lands on the sale page');

        // The add-on prices moved onto the card (item 17): their wizard returns to the card.
        $this->tap($this->tenant, "peset:pergb:{$id}", self::OWNER);
        $this->cancelWizard($this->tenant, self::OWNER);
        $this->assertContains("paneltest:{$id}", $this->callbacks(), 'a field now on the card returns to the card');

        $this->tap($this->tenant, "peset:note:{$id}", self::OWNER);
        $this->say($this->tenant, 'همه بدون محدودیت', self::OWNER);
        $this->assertContains("panelsale:{$id}", $this->callbacks(), 'saving offers the way back to the sale page');
    }

    // ── resellers ────────────────────────────────────────────────────────────────────────────

    public function test_a_reseller_bot_tapping_the_new_doors_gets_its_own_panel_not_the_shops(): void
    {
        $sub = Tenant::create([
            'slug' => 'sub'.random_int(1000, 9999), 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->tenant->id, 'bot_token' => '1:SUB', 'bot_username' => 'subbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::OWNER, 'first_name' => 'R']);

        foreach (['admin:vpn', 'admin:virtual', 'admin:money', 'admin:tools', 'payrail:card', 'admin:payrules'] as $cb) {
            $this->tap($sub, $cb, self::OWNER);
            $this->assertNotContains('admin:plans', $this->callbacks(), "{$cb} drew the parent shop’s catalogue");
            $this->assertNotContains('admin:toggle:payment_card', $this->callbacks(), "{$cb} drew the parent shop’s rails");
        }
    }

        // ── the map itself ───────────────────────────────────────────────────────────────────────

    /**
     * Every callback the map and the rail pages promise is answered by exactly ONE registered
     * handler. Nutgram fires every match, so two is a screen drawn over by a refusal.
     */
    public function test_every_promised_callback_has_exactly_one_handler(): void
    {
        $source = file_get_contents(app_path('Bot/BotHandlers.php'));
        preg_match_all("/onCallbackQueryData\(\s*'([^']+)'/", $source, $m);
        $patterns = array_map(
            fn (string $route) => '/^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '(.*?)', preg_quote($route, '/')).'$/',
            $m[1],
        );

        $callbacks = array_column(AdminMap::all(), 'cb');
        foreach ((new ReflectionClass(SettingsScreen::class))->getConstant('RAIL_SETTINGS') as $rows) {
            foreach ($rows as [, $cb]) {
                $callbacks[] = $cb;
            }
        }
        $callbacks = [...$callbacks, 'payrail:card', 'admin:payrules', 'planadv:1', 'panelsale:1', ...array_keys(AdminMap::HUBS)];

        foreach (array_unique($callbacks) as $cb) {
            $hits = count(array_filter($patterns, fn (string $p) => preg_match($p, $cb) === 1));
            $this->assertSame(1, $hits, "[{$cb}] is answered by {$hits} handlers");
        }
    }

    /** @param  list<string>|null  $scopes  the scoped admin's scopes; null = no scoped admin */
    private function shop(?array $scopes = null, bool $withPanel = true): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'rv'.random_int(1000, 99999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:RV'.random_int(1000, 99999), 'bot_username' => 'rvbot',
            'branding' => [
                'name' => 'Shop', 'admin_ids' => [self::OWNER, self::SCOPED],
                'admin_scopes' => $scopes === null ? [] : [(string) self::SCOPED => $scopes],
            ],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'O']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::SCOPED, 'first_name' => 'S']);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '۵۰ گیگ', 'duration_days' => 30,
            'data_limit_gb' => 50, 'price_retail' => 100000, 'is_active' => true, 'visibility' => 'public', 'ip_limit' => 2,
        ]);
        if ($withPanel) {
            $this->panel = Panel::create([
                'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'DE', 'base_url' => 'http://p.test',
                'token' => 'k', 'status' => 'active', 'audience' => 'all',
            ]);
            $location = Location::create(['tenant_id' => $tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE', 'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true]);
            $this->plan->locations()->attach($location->id, ['price_delta' => 0]);
        }

        return $tenant;
    }}
