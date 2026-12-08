<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\FeatureSwitchboard;
use App\Bot\Screens\BuyScreen;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\MainMenuLayout;
use App\Support\MenuLabels;
use App\Support\MenuShortcuts;
use App\Support\OnboardingGate;
use App\Support\ReplyMenu;
use App\Support\Switches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🛍 سرویس‌های آماده» — the ready/virtual products, one tap from the customer's main menu.
 *
 * The shelf used to be reachable only through «خرید سرویس», beside the VPN servers. The seller asked
 * for a second door on the main menu that they can switch on and off; the first door stays. So: off
 * until the seller turns it on, drawn only while there is something on the shelf for this customer,
 * the same screens as `buyproducts` behind it, and «بازگشت» going back to the door they came in by.
 */
class DigitalStoreShortcutTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7701;

    private const CUSTOMER = 7702;

    private int $shops = 0;

    private function shop(array $branding = [], array $switches = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "dstore{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:DS{$n}", 'bot_username' => "dstorebot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
            'switches' => $switches ?: null,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function product(Tenant $tenant, string $name, ?Category $category = null, array $attrs = []): Plan
    {
        $category ??= Category::create(['tenant_id' => $tenant->id, 'name' => 'گیفت‌کارت', 'is_visible' => true]);

        return Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 0, 'protocols' => ['manual'], 'is_manual' => true, 'is_active' => true,
            'visibility' => 'public', 'price_retail' => 50000,
        ], $attrs));
    }

    private function turnOn(Tenant $tenant): Tenant
    {
        MainMenuLayout::save($tenant, MainMenuLayout::toggleVisible(MainMenuLayout::forTenant($tenant), 'store'));

        return $tenant->fresh();
    }

    /**
     * Run one update. `$gated` runs it through the global middleware (sales switch, hidden-button
     * guard), which Nutgram only attaches in run()'s preflight.
     */
    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER, bool $gated = false): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        if ($gated) {
            (new \ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        }
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function menu(Tenant $tenant, int $from = self::CUSTOMER): string
    {
        return $this->tap($tenant, 'menu:main', $from);
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    // ── off by default ──────────────────────────────────────────────────

    public function test_the_shortcut_ships_off_so_an_untouched_menu_does_not_change(): void
    {
        $tenant = $this->shop();
        $this->product($tenant, 'اسپاتیفای');

        $this->assertFalse(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant), 'store'));
        $this->assertStringNotContainsString('menu:store', $this->menu($tenant));
        // The first door is untouched: the shelf is still listed inside «خرید سرویس».
        $this->assertStringContainsString('buyproducts', $this->tap($tenant, 'menu:buy'));
    }

    public function test_a_shop_with_a_saved_layout_gets_it_off_too_and_a_reset_keeps_it_off(): void
    {
        // A layout saved before the button existed: the normalizer appends it — switched off.
        $tenant = $this->shop(['main_menu_layout' => ['rows' => [['wallet'], ['buy']], 'styles' => [], 'hidden' => ['trial']]]);

        $layout = MainMenuLayout::forTenant($tenant);
        $this->assertContains('store', array_merge(...$layout['rows']));
        $this->assertSame(['trial', 'store', 'miniapp'], $layout['hidden'], 'the seller\'s own hidden button is kept, the new one joins it');

        // «بازنشانی» returns to the shipped defaults, which have it off.
        $this->tap($tenant, 'mlresetok', self::ADMIN);
        $this->assertFalse(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant->fresh()), 'store'));
    }

    public function test_once_switched_on_it_stays_on_through_later_saves(): void
    {
        $tenant = $this->turnOn($this->shop());

        // Any later save of the layout (a move, a recolour) re-normalizes it; the choice survives.
        MainMenuLayout::save($tenant, MainMenuLayout::move(MainMenuLayout::forTenant($tenant), 'store', 'previous'));

        $this->assertTrue(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant->fresh()), 'store'));
    }

    // ── shown only when there is a shelf ────────────────────────────────

    public function test_switched_on_with_a_product_the_customer_sees_the_button(): void
    {
        $tenant = $this->turnOn($this->shop());
        $this->product($tenant, 'اسپاتیفای');

        $out = $this->menu($tenant);

        $this->assertStringContainsString('menu:store', $out);
        $this->assertStringContainsString('سرویس‌های آماده', $out);
    }

    public function test_switched_on_with_nothing_to_sell_it_stays_hidden(): void
    {
        $tenant = $this->turnOn($this->shop());

        $this->assertStringNotContainsString('menu:store', $this->menu($tenant), 'no products at all');

        // A withdrawn product and a reseller-only one are not a shelf for an ordinary customer, and a
        // VPN plan (not a product) is not one either.
        $this->product($tenant, 'غیرفعال', attrs: ['is_active' => false]);
        $this->product($tenant, 'فقط نماینده', attrs: ['visibility' => 'reseller_only']);
        $this->product($tenant, 'پلن وی‌پی‌ان', attrs: ['is_manual' => false, 'protocols' => ['vless'], 'duration_days' => 30]);

        $this->assertStringNotContainsString('menu:store', $this->menu($tenant));
        $this->assertFalse(app(BuyScreen::class)->storeOffered($tenant->fresh(), $this->customer($tenant)));
    }

    public function test_with_selling_switched_off_the_button_is_hidden_and_the_tap_is_refused(): void
    {
        $tenant = $this->turnOn($this->shop(switches: ['sales' => false]));
        $this->product($tenant, 'اسپاتیفای');

        $this->assertStringNotContainsString('menu:store', $this->menu($tenant));

        $out = $this->tap($tenant, 'menu:store', gated: true);
        $this->assertStringContainsString('فروش موقتاً', $out);
        $this->assertStringNotContainsString('اسپاتیفای', $out);
    }

    // ── the tap ─────────────────────────────────────────────────────────

    public function test_the_tap_opens_the_shelf_with_the_way_back_to_the_main_menu(): void
    {
        $tenant = $this->turnOn($this->shop());
        $this->product($tenant, 'اسپاتیفای');

        $out = $this->tap($tenant, 'menu:store');

        // One group: the shelf skips the menu of one and lists its products, as `buyproducts` does.
        $this->assertStringContainsString('اسپاتیفای', $out);
        $this->assertStringContainsString('menu:main', $out);
        $this->assertStringNotContainsString('menu:buy', $out, 'not back into a VPN screen the customer never opened');
    }

    public function test_back_climbs_the_tree_to_the_main_menu_and_the_buy_door_restores_its_own_way_back(): void
    {
        $tenant = $this->turnOn($this->shop());
        $gift = Category::create(['tenant_id' => $tenant->id, 'name' => 'گیفت‌کارت', 'is_visible' => true]);
        $ai = Category::create(['tenant_id' => $tenant->id, 'name' => 'هوش مصنوعی', 'is_visible' => true]);
        $this->product($tenant, 'اپل', $gift);
        $this->product($tenant, 'جمنای', $ai);

        // Two groups: the root lists them, and its «بازگشت» is the main menu.
        $root = $this->tap($tenant, 'menu:store');
        $this->assertStringContainsString("buypcat:{$gift->id}", $root);
        $this->assertStringContainsString('menu:main', $root);
        $this->assertStringNotContainsString('menu:buy', $root);

        // A group climbs to the root…
        $this->assertStringContainsString('buyproducts', $this->tap($tenant, "buypcat:{$gift->id}"));
        // …and the root, reached again by that «بازگشت», still climbs to the main menu.
        $again = $this->tap($tenant, 'buyproducts');
        $this->assertStringContainsString('menu:main', $again);
        $this->assertStringNotContainsString('menu:buy', $again);

        // In through «خرید سرویس» instead: the shelf's «بازگشت» is the buy screen again.
        $this->tap($tenant, 'menu:buy');
        $this->assertArrayNotHasKey(BuyScreen::STORE_ENTRY, $this->customer($tenant)->meta ?? []);
        $this->assertStringContainsString('menu:buy', $this->tap($tenant, 'buyproducts'));
    }

    public function test_switched_off_a_stale_button_is_refused_by_the_hidden_button_guard(): void
    {
        $tenant = $this->shop();
        $this->product($tenant, 'اسپاتیفای');

        $out = $this->tap($tenant, 'menu:store', gated: true);

        $this->assertStringContainsString('غیرفعال', $out);
        $this->assertStringNotContainsString('اسپاتیفای', $out);
    }

    public function test_the_deep_link_and_the_bottom_menu_follow_the_same_rules(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);

        $this->assertSame('menu:store', MenuShortcuts::callback($tenant, 'store'));
        $this->assertSame('menu:store', ReplyMenu::ACTIONS['store']);
        $this->assertFalse(MenuShortcuts::reachable($tenant, $customer, 'store'), 'off');

        $tenant = $this->turnOn($tenant);
        $this->assertFalse(MenuShortcuts::reachable($tenant, $customer, 'store'), 'on, but nothing to sell');

        $this->product($tenant, 'اسپاتیفای');
        $this->assertTrue(MenuShortcuts::reachable($tenant, $customer, 'store'));
    }

    // ── who may switch it ───────────────────────────────────────────────

    public function test_the_admin_switches_it_from_the_layout_editor_and_the_board_does_not_repeat_it(): void
    {
        $tenant = $this->shop();

        // «چیدمان منوی کاربر» → «🛍 سرویس‌های آماده» → 🔴/🟢
        $screen = $this->tap($tenant, 'admin:menulayout', self::ADMIN);
        $this->assertStringContainsString('mlbtn:store', $screen);
        $this->assertStringContainsString('mltoggle:store', $this->tap($tenant, 'mlbtn:store', self::ADMIN));

        $this->tap($tenant, 'mltoggle:store', self::ADMIN);
        $this->assertTrue(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant->fresh()), 'store'));

        // «🎛 مدیریت قابلیت‌ها» does NOT repeat it: the button lives in the editor, its toggles on its own screen.
        $this->assertNull(FeatureSwitchboard::find('m_store'));
        foreach (FeatureSwitchboard::pages(FeatureSwitchboard::entries()) as $i => $page) {
            $this->assertStringNotContainsString('m_store', $this->tap($tenant, 'fhpg:'.$i, self::ADMIN));
        }
    }

    public function test_a_customer_cannot_switch_it_either_way(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'mltoggle:store');
        $this->tap($tenant, 'vsmenubtn');
        $this->assertFalse(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant->fresh()), 'store'), 'still off');

        $tenant = $this->turnOn($tenant);
        $this->tap($tenant, 'mltoggle:store');
        $this->tap($tenant, 'vsmenubtn');
        $this->assertTrue(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant->fresh()), 'store'), 'still on');
    }

    // ── whose shelf, and for whom ───────────────────────────────────────

    /** A product only resellers may buy is a shelf for an approved reseller and nobody else. */
    public function test_a_reseller_only_product_is_a_shelf_for_an_active_reseller_alone(): void
    {
        $tenant = $this->turnOn($this->shop());
        $this->product($tenant, 'فقط نماینده', attrs: ['visibility' => 'reseller_only']);
        $customer = $this->customer($tenant);

        $this->assertStringNotContainsString('menu:store', $this->menu($tenant));

        $reseller = Reseller::create([
            'parent_tenant_id' => $tenant->id, 'bot_user_id' => $customer->id,
            'status' => 'pending', 'tier' => 'normal', 'credit' => 0,
        ]);
        $this->assertFalse(app(BuyScreen::class)->storeOffered($tenant->fresh(), $customer->fresh()), 'an application is not an approval');

        $reseller->update(['status' => 'active']);
        $this->assertTrue(app(BuyScreen::class)->storeOffered($tenant->fresh(), $customer->fresh()));
        $this->assertStringContainsString('فقط نماینده', $this->tap($tenant, 'menu:store'));
    }

    /**
     * A reseller's sub-bot sells its PARENT's products — the shortcut asks the parent's shelf, as
     * «خرید سرویس» does — minus those the reseller took off their own bot, and minus the hand-fulfilled
     * ones a sub-bot never sells.
     */
    public function test_a_sub_bot_offers_the_parents_shelf_minus_what_the_reseller_hid(): void
    {
        $parent = $this->shop(switches: ['virtual_services' => true]);
        $sub = $this->turnOn($this->shop());
        $sub->update(['type' => 'reseller', 'parent_tenant_id' => $parent->id]);
        $sub = $sub->fresh();
        $buy = app(BuyScreen::class);

        $this->assertFalse($buy->storeOffered($sub, $this->customer($sub)), 'the parent sells nothing yet');

        $pool = $this->product($parent, 'اسپاتیفای');
        $this->assertTrue($buy->storeOffered($sub, $this->customer($sub)));
        $this->assertStringContainsString('menu:store', $this->menu($sub));

        $sub->update(['branding' => array_merge($sub->branding, ['reseller_catalog' => ['hidden_plans' => [$pool->id]]])]);
        $this->assertFalse($buy->storeOffered($sub->fresh(), $this->customer($sub)));
        $this->assertStringNotContainsString('menu:store', $this->menu($sub));
    }

    /**
     * A product filed in a hidden group still sells (its link works), so it still counts as a shelf —
     * and the tap must then show it rather than an empty screen.
     */
    public function test_a_product_in_a_hidden_group_still_opens_onto_something(): void
    {
        $tenant = $this->turnOn($this->shop());
        $hidden = Category::create(['tenant_id' => $tenant->id, 'name' => 'پنهان', 'is_visible' => false]);
        $this->product($tenant, 'اسپاتیفای', $hidden);

        $this->assertStringContainsString('menu:store', $this->menu($tenant));
        $out = $this->tap($tenant, 'menu:store');
        $this->assertStringContainsString('اسپاتیفای', $out);
        $this->assertStringContainsString('menu:main', $out);
    }

    // ── the gates in front of the shelf ─────────────────────────────────

    /** Invite-only and «شماره لازم است» stand in front of this door exactly as in front of «خرید سرویس». */
    public function test_invite_only_and_the_phone_requirement_stand_in_front_of_the_shortcut(): void
    {
        $tenant = $this->turnOn($this->shop(switches: ['invite_only' => true]));
        $this->product($tenant, 'اسپاتیفای');

        $out = $this->tap($tenant, 'menu:store');
        $this->assertStringNotContainsString('اسپاتیفای', $out);
        $this->assertArrayNotHasKey(BuyScreen::STORE_ENTRY, $this->customer($tenant)->meta ?? []);

        $tenant->update(['switches' => ['require_phone' => true]]);
        $out = $this->tap($tenant->fresh(), 'menu:store');
        $this->assertStringNotContainsString('اسپاتیفای', $out);
        $this->assertStringContainsString('request_contact', $out);
    }

    /**
     * A customer stopped by the shop's rules on the way in is taken back through THIS door once they
     * accept — the shelf, not «خرید سرویس», which they never opened.
     */
    public function test_a_customer_stopped_by_the_rules_resumes_into_the_shelf(): void
    {
        $tenant = $this->turnOn($this->shop(['rules' => ['enabled' => true, 'text' => 'بند یک', 'version' => 1, 'reaccept' => true]]));
        $this->product($tenant, 'اسپاتیفای');

        $out = $this->tap($tenant, 'menu:store');

        $this->assertStringNotContainsString('اسپاتیفای', $out, 'the rules come first');
        $this->assertSame('menu:store', $this->customer($tenant)->meta[OnboardingGate::RESUME_KEY]['tap'] ?? null);
    }

    /** A product withdrawn after the menu was drawn: a screen with a way home, not a dead tap. */
    public function test_a_stale_button_after_the_last_product_went_lands_on_a_screen_with_a_way_home(): void
    {
        $tenant = $this->turnOn($this->shop());
        $plan = $this->product($tenant, 'اسپاتیفای');
        $this->assertStringContainsString('menu:store', $this->menu($tenant));

        $plan->update(['is_active' => false]);
        $out = $this->tap($tenant, 'menu:store', gated: true);

        $this->assertStringContainsString('محصولی برای فروش موجود نیست', $out);
        $this->assertStringContainsString('menu:main', $out);
    }

    /** The deep link with the button off lands on the main menu, not on the shelf. */
    public function test_the_deep_link_with_the_button_off_lands_on_the_main_menu(): void
    {
        $tenant = $this->shop();
        $this->product($tenant, 'اسپاتیفای');

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'message' => [
            'message_id' => 3, 'date' => 1000, 'text' => '/start '.MenuShortcuts::payload('store'),
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
        ]], Update::class));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        $this->assertStringNotContainsString('اسپاتیفای', $out);
        $this->assertStringContainsString('menu:buy', $out, 'the main menu was drawn instead');
        $this->assertArrayNotHasKey(BuyScreen::STORE_ENTRY, $this->customer($tenant)->meta ?? []);
    }

    // ── the seller's own wording and colour ─────────────────────────────

    public function test_a_renamed_and_recoloured_shortcut_is_drawn_the_sellers_way(): void
    {
        $tenant = $this->turnOn($this->shop());
        $this->product($tenant, 'اسپاتیفای');
        MenuLabels::set($tenant, 'store', '🎮 گیفت‌کارت‌ها');
        MainMenuLayout::save($tenant->fresh(), MainMenuLayout::withStyle(MainMenuLayout::forTenant($tenant->fresh()), 'store', 'success'));

        $out = $this->menu($tenant->fresh());

        $this->assertMatchesRegularExpression('/\{"text":"🎮 گیفت‌کارت‌ها"[^}]*\}/u', $out);
        preg_match('/\{"text":"🎮 گیفت‌کارت‌ها"[^}]*\}/u', $out, $button);
        $this->assertEquals(['text' => '🎮 گیفت‌کارت‌ها', 'style' => 'success', 'callback_data' => 'menu:store'], json_decode($button[0], true));
        $this->assertStringNotContainsString('سرویس‌های آماده', $out);
        $this->assertTrue(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant->fresh()), 'store'), 'the recolour kept it on');
    }

    // ── what it costs every other shop ──────────────────────────────────

    /**
     * Every main-menu render of every shop runs this, and the button is off in nearly all of them:
     * off, the shelf is not even asked.
     */
    public function test_a_switched_off_shortcut_does_not_query_the_shelf_on_the_main_menu(): void
    {
        $tenant = $this->shop();
        $this->product($tenant, 'اسپاتیفای');
        $this->partialMock(BuyScreen::class, fn ($mock) => $mock->shouldNotReceive('storeOffered'));

        $this->assertStringContainsString('menu:buy', $this->menu($tenant));
    }

    /** Switched on, it is a fixed handful of queries however big the catalogue — one EXISTS, no N+1. */
    public function test_the_shelf_check_is_a_fixed_number_of_queries(): void
    {
        $tenant = $this->turnOn($this->shop());
        $this->product($tenant, 'اسپاتیفای');
        $customer = $this->customer($tenant);

        $count = function () use ($tenant, $customer): int {
            $fresh = $tenant->fresh();
            $person = $customer->fresh();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertTrue(app(BuyScreen::class)->storeOffered($fresh, $person));
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $small = $count();
        for ($i = 0; $i < 12; $i++) {
            $this->product($tenant, "محصول {$i}", Category::create(['tenant_id' => $tenant->id, 'name' => "دسته {$i}", 'is_visible' => true]));
        }

        $this->assertSame($small, $count(), 'the query count grew with the catalogue');
        $this->assertLessThanOrEqual(3, $small);
    }

    // ── the bottom keyboard ─────────────────────────────────────────────

    /**
     * A bottom-keyboard tap: the label as a message.
     *
     * @return list<string> every reply-keyboard label the bot drew
     */
    // ── «نمایش در خرید سرویس هم» — the shelf behind one door or two ───────────────────────────

    /** Default: both doors. The switch off (with the shortcut showing): «خرید سرویس» drops the shelf. */
    public function test_the_shelf_can_live_behind_the_main_menu_shortcut_only(): void
    {
        $tenant = $this->turnOn($this->shop(['price_per_gb' => 1000], ['custom_service' => true]));
        $this->product($tenant, 'اسپاتیفای');

        $this->assertStringContainsString('buyproducts', $this->tap($tenant, 'menu:buy'), 'default: both doors');

        $tenant->update(['switches' => array_merge($tenant->switches ?? [], [MainMenuLayout::STORE_IN_BUY => false])]);
        $buy = $this->tap($tenant->fresh(), 'menu:buy');
        $this->assertStringNotContainsString('buyproducts', $buy, 'not in «خرید سرویس» any more');
        $this->assertStringContainsString('custom:start', $buy, 'the rest of the buy screen is untouched');
        $this->assertStringContainsString('menu:store', $this->menu($tenant->fresh()), 'still on the main menu');
    }

    /** Never unreachable: with the shortcut switched off too, the shelf comes back into «خرید سرویس». */
    public function test_with_the_shortcut_off_the_shelf_returns_to_the_buy_screen_whatever_the_switch_says(): void
    {
        $tenant = $this->shop([], [MainMenuLayout::STORE_IN_BUY => false]);   // shortcut ships off
        $this->product($tenant, 'اسپاتیفای');

        $this->assertStringContainsString('buyproducts', $this->tap($tenant, 'menu:buy'));
        $this->assertTrue(MainMenuLayout::storeInBuy($tenant->fresh()));
    }

    /** A products-only shop with the shelf moved out is not told «nothing for sale» — it is pointed at the shelf. */
    public function test_a_products_only_shop_points_the_buy_screen_at_the_shortcut(): void
    {
        $tenant = $this->turnOn($this->shop([], [MainMenuLayout::STORE_IN_BUY => false]));
        $this->product($tenant, 'اسپاتیفای');

        $buy = $this->tap($tenant, 'menu:buy');
        $this->assertStringNotContainsString('سرویسی برای فروش موجود نیست', $buy);
        $this->assertStringContainsString('menu:store', $buy);
    }

        /** The admin flips it on the shortcut's own screen; a customer cannot. */
    public function test_the_admin_flips_it_on_the_shortcuts_screen_and_a_customer_cannot(): void
    {
        $tenant = $this->turnOn($this->shop());
        $this->product($tenant, 'اسپاتیفای');

        // The menu editor's per-button page carries the button's own visibility only — the shelf's toggles
        // live on «⚙️ تنظیمات» of the shelf (vssettings).
        $this->assertStringNotContainsString(MainMenuLayout::STORE_IN_BUY, $this->tap($tenant, 'mlbtn:store', self::ADMIN));
        $this->assertStringContainsString('vstoggle:'.MainMenuLayout::STORE_IN_BUY, $this->tap($tenant, 'vssettings', self::ADMIN));

        $this->tap($tenant, 'vstoggle:'.MainMenuLayout::STORE_IN_BUY, self::CUSTOMER);
        $this->assertTrue(Switches::enabled($tenant->fresh(), MainMenuLayout::STORE_IN_BUY), 'a customer changes nothing');

        $this->tap($tenant, 'vstoggle:'.MainMenuLayout::STORE_IN_BUY, self::ADMIN);
        $this->assertFalse(Switches::enabled($tenant->fresh(), MainMenuLayout::STORE_IN_BUY));
    }

    private function press(Tenant $tenant, string $label): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'message' => [
            'message_id' => random_int(2, 9999), 'date' => 1000, 'text' => $label,
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
        ]], Update::class));

        $keyboard = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                foreach ((TelegramRequests::decode($r['request']) ?: [])['reply_markup']['keyboard'] ?? [] as $row) {
                    foreach ($row as $button) {
                        $keyboard[] = (string) ($button['text'] ?? '');
                    }
                }
            }
        }

        return $keyboard;
    }

    /**
     * On the bottom menu the shortcut is a label like any other: it opens the shelf's groups, a group
     * climbs to them, and their «🔙 بازگشت» is the main menu — not «خرید سرویس».
     */
    public function test_the_bottom_menu_label_opens_the_shelf_and_climbs_back_to_the_main_menu(): void
    {
        $tenant = $this->turnOn($this->shop(['reply_menu' => ['enabled' => true]]));
        $accounts = Category::create(['tenant_id' => $tenant->id, 'name' => 'اکانت‌ها', 'is_visible' => true]);
        $gifts = Category::create(['tenant_id' => $tenant->id, 'name' => 'گیفت‌کارت', 'is_visible' => true]);
        $this->product($tenant, 'اسپاتیفای', $accounts);
        $this->product($tenant, 'گوگل‌پلی', $gifts);

        $root = $this->press($tenant, '🛍 سرویس‌های آماده');
        $this->assertContains('اکانت‌ها', $root);
        $this->assertContains('گیفت‌کارت', $root);
        $this->assertContains('🔙 بازگشت', $root);

        $inside = $this->press($tenant, 'اکانت‌ها');
        $this->assertStringContainsString('اسپاتیفای', implode(' ', $inside));

        $up = $this->press($tenant, '🔙 بازگشت');
        $this->assertContains('گیفت‌کارت', $up, 'a group climbs to the shelf');

        $home = $this->press($tenant, '🔙 بازگشت');
        $this->assertContains('🛍 سرویس‌های آماده', $home, 'and the shelf climbs to the main menu');
        $this->assertContains('🛒 خرید سرویس', $home);
    }

    }
