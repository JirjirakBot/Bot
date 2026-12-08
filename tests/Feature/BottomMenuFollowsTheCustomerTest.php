<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\ReplyMirror;
use App\Bot\Kernel\ReplyNav;
use App\Bot\Screens\BuyScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\ProductKind;
use App\Support\ReplyMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The bottom menu moves with the customer, and stops being a second copy of the screen above it.
 *
 * «منو دکمه پایین فعال میکنم باید با منو پایین کار کرد رفت داخل زیر منو ها… ولی منو پایین تغییر
 * نمیکنه. ثابت میمونه.» — pressed three times over two days, because the keyboard was installed once
 * per customer and never again: whatever screen they opened, the buttons under the message box were
 * still the same nine. So the bottom menu could begin a purchase and not continue one.
 *
 * Two things are asserted here, and the second is the other half of the same complaint («یا دکمه
 * شیشه ای باشه یا دکمه معمولی پایین صفحه»): the keyboard CHANGES as the customer goes down the tree,
 * and the screen it lands on does not draw the same buttons a second time.
 */
class BottomMenuFollowsTheCustomerTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 5150;

    private int $n = 0;

    /** @return array{tenant:Tenant,panel:Panel,other:Panel,category:Category,plan:Plan,user:BotUser} */
    private function world(): array
    {
        $i = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "nav{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:NAV{$i}", 'bot_username' => "navbot{$i}",
            'branding' => ['admin_ids' => [1], 'reply_menu' => ['enabled' => true]],
        ]);

        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'آلمان',
            'base_url' => "http://de{$i}.test", 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $other = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'هلند',
            'base_url' => "http://nl{$i}.test", 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);

        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'یک‌ماهه', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'پنجاه گیگ',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);

        foreach ([$panel, $other] as $p) {
            $location = Location::create([
                'tenant_id' => $tenant->id, 'panel_id' => $p->id, 'name' => $p->name.'-1',
                'external_ref' => '1', 'sale_enabled' => true,
            ]);
            $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);
        }

        $user = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali', 'wallet_balance' => 0,
        ]);

        return compact('tenant', 'panel', 'other', 'category', 'plan', 'user');
    }

    /**
     * Send a plain text message — which is what a bottom-keyboard tap actually is.
     *
     * @return array{bodies:list<array<mixed>>, keyboard:list<string>}
     */
    private function press(Tenant $tenant, string $label): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => random_int(2, 9999), 'date' => 1000, 'text' => $label,
                'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
            ],
        ], Update::class));

        $bodies = [];
        $keyboard = [];
        foreach ($bot->getRequestHistory() as $call) {
            if (! isset($call['request'])) {
                continue;
            }
            $body = TelegramRequests::decode($call['request']) ?: [];
            $bodies[] = $body;
            foreach ($body['reply_markup']['keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    $keyboard[] = (string) ($button['text'] ?? '');
                }
            }
        }

        return compact('bodies', 'keyboard');
    }

    /** Every inline button label the bot drew, flattened. @return list<string> */
    private function inlineLabels(array $bodies): array
    {
        $labels = [];
        foreach ($bodies as $body) {
            foreach ($body['reply_markup']['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    $labels[] = (string) ($button['text'] ?? '');
                }
            }
        }

        return $labels;
    }

    // ── the keyboard follows ────────────────────────────────────────────────────────────────

    public function test_pressing_buy_replaces_the_main_menu_with_the_shops_servers(): void
    {
        $w = $this->world();

        $result = $this->press($w['tenant'], '🛒 خرید سرویس');

        $this->assertContains('🖥 آلمان', $result['keyboard'], 'the bottom menu must become the buy menu');
        $this->assertContains('🖥 هلند', $result['keyboard']);
        $this->assertContains('🔙 بازگشت', $result['keyboard']);
        $this->assertContains('🏠 منوی اصلی', $result['keyboard']);
        // And it is no longer the top level.
        $this->assertNotContains('👛 کیف پول', $result['keyboard']);
    }

    public function test_pressing_a_server_at_the_bottom_opens_it_and_lists_its_categories(): void
    {
        $w = $this->world();
        $this->press($w['tenant'], '🛒 خرید سرویس');

        $result = $this->press($w['tenant'], '🖥 آلمان');

        $this->assertContains('یک‌ماهه', $result['keyboard'], 'the categories of that server, at the bottom');
        // The screen it opened is that server's category screen, so the tap routed to buyp:{id}.
        $this->assertStringContainsString('آلمان', json_encode($result['bodies'], JSON_UNESCAPED_UNICODE));
    }

    public function test_the_tree_continues_to_the_plans(): void
    {
        $w = $this->world();
        $this->press($w['tenant'], '🛒 خرید سرویس');
        $this->press($w['tenant'], '🖥 آلمان');

        $result = $this->press($w['tenant'], 'یک‌ماهه');

        $plan = implode(' ', $result['keyboard']);
        $this->assertStringContainsString('پنجاه گیگ', $plan, 'the plans are reachable from the bottom menu');
    }

    public function test_back_climbs_one_level_and_home_returns_to_the_top(): void
    {
        $w = $this->world();
        $this->press($w['tenant'], '🛒 خرید سرویس');
        $this->press($w['tenant'], '🖥 آلمان');

        // Back from a server's categories is the server list.
        $back = $this->press($w['tenant'], '🔙 بازگشت');
        $this->assertContains('🖥 آلمان', $back['keyboard']);
        $this->assertContains('🖥 هلند', $back['keyboard']);

        // Home puts the shop's own menu back, and drops the section map with it.
        $home = $this->press($w['tenant'], '🏠 منوی اصلی');
        $this->assertNull($w['user']->fresh()->meta[ReplyNav::MAP] ?? null);
        $this->assertContains('🛒 خرید سرویس', $home['keyboard']);
        $this->assertContains('👛 کیف پول', $home['keyboard']);
        $this->assertNotContains('🖥 آلمان', $home['keyboard']);
    }

    public function test_the_bottom_menu_carries_the_duration_tabs(): void
    {
        // The tabs shipped on the inline list only, so this keyboard listed every duration mixed
        // together under a message showing one of them.
        $w = $this->world();
        $long = Plan::create([
            'tenant_id' => $w['tenant']->id, 'category_id' => $w['category']->id, 'name' => 'صد گیگ',
            'duration_days' => 90, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 250000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $long->locations()->attach($w['plan']->locations()->where('panel_id', $w['panel']->id)->value('locations.id'));

        $this->press($w['tenant'], '🛒 خرید سرویس');
        $this->press($w['tenant'], '🖥 آلمان');
        $plans = $this->press($w['tenant'], 'یک‌ماهه');

        $this->assertContains('✅ ۳۰ روز', $plans['keyboard'], 'the shortest tab is open');
        $this->assertContains('۹۰ روز', $plans['keyboard'], 'and the other is a tab');
        $this->assertStringContainsString('پنجاه گیگ', implode(' ', $plans['keyboard']));
        $this->assertStringNotContainsString('صد گیگ', implode(' ', $plans['keyboard']), 'a 90-day plan is not on the 30-day tab');

        $tab = $this->press($w['tenant'], '۹۰ روز');

        $this->assertContains('✅ ۹۰ روز', $tab['keyboard']);
        $this->assertStringContainsString('صد گیگ', implode(' ', $tab['keyboard']));
        $this->assertStringNotContainsString('پنجاه گیگ', implode(' ', $tab['keyboard']));

        // Back from a tab is the server's categories, as it is from the list itself.
        $back = $this->press($w['tenant'], '🔙 بازگشت');
        $this->assertContains('یک‌ماهه', $back['keyboard']);
    }

    public function test_a_category_subtitle_is_on_the_bottom_button_too(): void
    {
        $w = $this->world();
        $w['category']->update(['subtitle' => 'حجم محدود']);

        $this->press($w['tenant'], '🛒 خرید سرویس');
        $categories = $this->press($w['tenant'], '🖥 آلمان');

        $this->assertContains('یک‌ماهه | حجم محدود', $categories['keyboard']);

        // …and the label still leads somewhere.
        $plans = $this->press($w['tenant'], 'یک‌ماهه | حجم محدود');
        $this->assertStringContainsString('پنجاه گیگ', implode(' ', $plans['keyboard']));
    }

    // ── the product branch, which had no bottom menu at all ─────────────────────────────────

    /**
     * Two product categories, each with one stocked item.
     *
     * Stocked deliberately: a ready product's «stock» is its pool, so an empty one is sold out and
     * would be drawn as «⛔️» routing to the waiting list rather than as a product.
     *
     * @return array{one:Category,two:Category}
     */
    private function products(Tenant $tenant): array
    {
        $made = [];
        foreach ([['اکانت‌ها', 'اسپاتیفای'], ['گیفت‌کارت', 'گوگل‌پلی']] as [$categoryName, $planName]) {
            $category = Category::create([
                'tenant_id' => $tenant->id, 'name' => $categoryName,
                'is_visible' => true, 'kind' => ProductKind::PRODUCT,
            ]);
            $plan = Plan::create([
                'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $planName,
                'duration_days' => 30, 'price_retail' => 90000, 'visibility' => 'public',
                'is_active' => true, 'is_manual' => true, 'kind' => ProductKind::PRODUCT,
            ]);
            ManualConfig::create([
                'tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => "account-{$planName}",
            ]);
            $made[] = $category;
        }

        return ['one' => $made[0], 'two' => $made[1]];
    }

    /**
     * Both menus offer the SAME door to the products.
     *
     * They did not. When the categorised product root shipped, the inline keyboard moved to
     * «🛍 محصولات آماده» → `buyproducts` and the bottom one stayed on «🧾 سرویس‌های آماده» →
     * `buymanual` — two names for one shelf, with two different trees behind them, chosen by which
     * keyboard the customer happened to tap.
     */
    public function test_both_menus_offer_the_same_door_to_the_products(): void
    {
        $w = $this->world();
        $this->products($w['tenant']);

        $result = $this->press($w['tenant'], '🛒 خرید سرویس');

        $this->assertContains('🛍 سرویس‌های آماده', $result['keyboard'], 'the bottom menu offers the product root');
        $this->assertNotContains('🧾 سرویس‌های آماده', $result['keyboard'], 'and not the old flat-list door');

        // Same label AND same destination as the inline root — which is precisely why ReplyMirror is
        // able to take the glass button away. While the two disagreed (`buymanual` here,
        // `buyproducts` there) the mirror had nothing to match and the screen showed both doors at
        // once. So the missing inline button is the assertion, not a side effect.
        $this->assertSame('buyproducts', ReplyNav::actionFor($w['user']->fresh(), '🛍 سرویس‌های آماده'));
        $this->assertNotContains('🛍 سرویس‌های آماده', $this->inlineLabels($result['bodies']), 'so it is not drawn twice');
    }

    public function test_the_bottom_menu_follows_into_the_product_categories_and_their_products(): void
    {
        $w = $this->world();
        $this->products($w['tenant']);
        $this->press($w['tenant'], '🛒 خرید سرویس');

        $root = $this->press($w['tenant'], '🛍 سرویس‌های آماده');
        $this->assertContains('اکانت‌ها', $root['keyboard'], 'the product categories, at the bottom');
        $this->assertContains('گیفت‌کارت', $root['keyboard']);

        $inside = $this->press($w['tenant'], 'اکانت‌ها');
        $this->assertStringContainsString('اسپاتیفای', implode(' ', $inside['keyboard']), 'and then its products');
        $this->assertStringNotContainsString('گوگل‌پلی', implode(' ', $inside['keyboard']), 'the other category stays out of it');
    }

    /**
     * Back from a product category is the product root — not the server list, and not the top.
     *
     * parentOf() has no arm for this branch, which cost nothing while the bottom menu could not
     * reach it: `buymanual` was unmapped, so the keyboard simply never followed the customer in.
     * Opening the branch is what makes the missing arm matter — every destination in it would
     * otherwise fall to the default, and one «🔙 بازگشت» out of a gift-card category would put the
     * customer at the front door of the shop.
     */
    public function test_back_from_a_product_category_climbs_to_the_product_root(): void
    {
        $w = $this->world();
        $this->products($w['tenant']);
        $this->press($w['tenant'], '🛒 خرید سرویس');
        $this->press($w['tenant'], '🛍 سرویس‌های آماده');
        $this->press($w['tenant'], 'اکانت‌ها');

        $back = $this->press($w['tenant'], '🔙 بازگشت');

        $this->assertContains('گیفت‌کارت', $back['keyboard'], 'back to the product categories');
        $this->assertNotContains('🖥 آلمان', $back['keyboard'], 'and not into the server tree');
    }

    /** A menu of one is a tap that asks nothing — and the keyboard skips it exactly as the screen does. */
    public function test_a_single_product_category_is_skipped_by_both_menus(): void
    {
        $w = $this->world();
        $this->products($w['tenant'])['two']->delete();
        $this->press($w['tenant'], '🛒 خرید سرویس');

        $root = $this->press($w['tenant'], '🛍 سرویس‌های آماده');

        $this->assertStringContainsString('اسپاتیفای', implode(' ', $root['keyboard']), 'straight to the products');
        $this->assertNotContains('اکانت‌ها', $root['keyboard'], 'a keyboard offering the single category would describe a screen the customer is not on');
    }

    /**
     * Coming home costs no second message.
     *
     * The main keyboard rides on the anchor like every section's does. Left to installReplyMenu() it
     * would arrive as its own «⌨️ منوی سریع فعال شد» message — every single time somebody pressed
     * «🏠 منوی اصلی», which on a bottom-menu bot is constantly.
     */
    public function test_returning_home_does_not_announce_the_keyboard_again(): void
    {
        $w = $this->world();
        $this->press($w['tenant'], '🛒 خرید سرویس');

        $home = $this->press($w['tenant'], '🏠 منوی اصلی');

        $this->assertStringNotContainsString('منوی سریع فعال شد', json_encode($home['bodies'], JSON_UNESCAPED_UNICODE));
    }

    public function test_the_customers_own_services_become_the_bottom_menu(): void
    {
        $w = $this->world();
        $order = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['user']->id, 'plan_id' => $w['plan']->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000,
        ]);
        Account::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['user']->id, 'panel_id' => $w['panel']->id,
            'order_id' => $order->id, 'external_id' => 'ali_1', 'data_limit_gb' => 50.0,
            'status' => 'active', 'expires_at' => now()->addDays(10),
        ]);

        $result = $this->press($w['tenant'], '📦 سرویس‌های من');

        $this->assertStringContainsString('ali_1', implode(' ', $result['keyboard']));
    }

    public function test_the_wallet_actions_are_reachable_from_the_bottom(): void
    {
        $w = $this->world();

        $result = $this->press($w['tenant'], '👛 کیف پول');

        $this->assertContains('💳 شارژ کیف پول', $result['keyboard']);
        $this->assertContains('📜 تاریخچه تراکنش‌ها', $result['keyboard']);
    }

    /** A shop that never turned the feature on must be completely unaffected. */
    public function test_a_shop_with_the_bottom_menu_off_gets_no_keyboard_and_no_stripping(): void
    {
        $w = $this->world();
        ReplyMenu::setEnabled($w['tenant'], false);

        $result = $this->press($w['tenant']->fresh(), '🛒 خرید سرویس');

        $this->assertSame([], $result['keyboard']);
        $this->assertNull($w['user']->fresh()->meta[ReplyNav::MAP] ?? null);
        // The label means nothing now, so it falls through to the ordinary «press /start» reply.
        $this->assertStringContainsString('start', json_encode($result['bodies']));
    }

    // ── one menu, not two ───────────────────────────────────────────────────────────────────

    public function test_the_screen_does_not_repeat_the_buttons_the_bottom_menu_carries(): void
    {
        $w = $this->world();

        $result = $this->press($w['tenant'], '🛒 خرید سرویس');
        $inline = $this->inlineLabels($result['bodies']);

        $this->assertContains('🖥 آلمان', $result['keyboard'], 'the servers moved to the bottom…');
        $this->assertNotContains('🖥 آلمان', $inline, '…so the message must not list them again');
    }

    /** The escape hatch: a collapsed keyboard must never leave a screen with no way out. */
    public function test_the_main_menu_button_is_never_stripped_from_a_message(): void
    {
        $w = $this->world();

        // «🔙 بازگشت» on the buy screen carries menu:main — the one callback the mirror keeps.
        $result = $this->press($w['tenant'], '🛒 خرید سرویس');

        $callbacks = [];
        foreach ($result['bodies'] as $body) {
            foreach ($body['reply_markup']['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    $callbacks[] = (string) ($button['callback_data'] ?? '');
                }
            }
        }

        $this->assertContains('menu:main', $callbacks,
            'a customer who has put the keyboard away must still be able to get home');
    }

    /** Navigating by INLINE button leaves the inline keyboard alone — the mirror is armed per tap. */
    public function test_an_inline_tap_is_not_stripped(): void
    {
        $w = $this->world();
        $this->press($w['tenant'], '🛒 خرید سرویس');   // installs the server keyboard

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $w['tenant']);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => 4321,
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => 'menu:buy',
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
                'message' => [
                    'message_id' => 3, 'date' => 1000,
                    'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                    'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
                ],
            ],
        ], Update::class));

        $bodies = [];
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $bodies[] = TelegramRequests::decode($call['request']) ?: [];
            }
        }

        $this->assertContains('🖥 آلمان', $this->inlineLabels($bodies),
            'a customer using the inline keyboard keeps it');
    }

    /**
     * A message to somebody ELSE keeps its buttons.
     *
     * A screen may notify an admin or a channel while it draws, and a third party has no bottom
     * keyboard under their chat to take a stripped button's place.
     */
    public function test_a_message_to_another_chat_is_not_stripped(): void
    {
        $w = $this->world();
        $seen = null;

        ReplyMirror::during(['menu:buy'], self::CUSTOMER, function () use ($w, &$seen): void {
            $bot = Nutgram::fake();
            BotHandlers::register($bot, $w['tenant']);
            $bot->sendMessage(
                text: 'to the admin',
                chat_id: 999999,
                reply_markup: InlineKeyboardMarkup::make()
                    ->addRow(InlineKeyboardButton::make('🛒', callback_data: 'menu:buy')),
            );

            foreach ($bot->getRequestHistory() as $call) {
                if (isset($call['request'])) {
                    $seen = TelegramRequests::decode($call['request']) ?: [];
                }
            }
        });

        $this->assertSame('menu:buy', $seen['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null);
    }

    public function test_the_mirror_disarms_itself_after_the_tap(): void
    {
        $w = $this->world();

        $this->press($w['tenant'], '🛒 خرید سرویس');

        $this->assertFalse(ReplyMirror::armed(),
            'left armed, it would strip the next customer\'s screen under Octane');
    }

    // ── the map ─────────────────────────────────────────────────────────────────────────────

    public function test_a_section_label_only_means_something_while_that_section_is_installed(): void
    {
        $w = $this->world();

        // Nothing installed yet: a server name is just a word somebody typed.
        $this->assertNull(ReplyMenu::actionFor($w['tenant'], '🖥 آلمان', $w['user']));

        $this->press($w['tenant'], '🛒 خرید سرویس');

        $this->assertSame(
            "buyp:{$w['panel']->id}",
            ReplyMenu::actionFor($w['tenant'], '🖥 آلمان', $w['user']->fresh()),
        );
    }

    /** The shop's own menu always wins: a section may not shadow «🛒 خرید سرویس». */
    public function test_the_main_menu_labels_are_resolved_before_the_section_map(): void
    {
        $w = $this->world();
        $user = $w['user'];
        $user->update(['meta' => array_merge($user->meta ?? [], [
            ReplyNav::MAP => ['🛒 خرید سرویس' => 'buyp:999'],
        ])]);

        $this->assertSame('menu:buy', ReplyMenu::actionFor($w['tenant'], '🛒 خرید سرویس', $user->fresh()));
    }

    public function test_a_corrupt_map_is_ignored_rather_than_believed(): void
    {
        $w = $this->world();
        $user = $w['user'];

        foreach (['nonsense', 42, ['🖥 آلمان' => ['not', 'a', 'callback']]] as $stored) {
            $user->update(['meta' => array_merge($user->meta ?? [], [ReplyNav::MAP => $stored])]);
            $this->assertNull(ReplyNav::actionFor($user->fresh(), '🖥 آلمان'));
        }
    }

    // ── one source of truth for what the shop sells ─────────────────────────────────────────

    /**
     * The bottom menu and the inline menu ask the same query, so they cannot disagree about which
     * servers a customer may see. A panel taken out of the shop is absent from BOTH.
     */
    public function test_a_hidden_panel_is_offered_by_neither_menu(): void
    {
        $w = $this->world();
        $w['other']->update(['meta' => ['shop_hidden' => true]]);

        $result = $this->press($w['tenant'], '🛒 خرید سرویس');

        $this->assertNotContains('🖥 هلند', $result['keyboard']);
        $this->assertNotContains('🖥 هلند', $this->inlineLabels($result['bodies']));
        $this->assertContains('🖥 آلمان', $result['keyboard']);
    }

    public function test_the_nav_builder_and_the_buy_screen_read_the_same_panels(): void
    {
        $w = $this->world();
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $w['tenant']);

        // sellablePanels() takes the buyer explicitly, so it needs no update behind it.
        $fromScreen = app(BuyScreen::class)
            ->sellablePanels(new BotContext($bot, $w['tenant']), $w['user'])
            ->pluck('id')->all();

        $this->press($w['tenant'], '🛒 خرید سرویس');

        $fromNav = [];
        foreach (ReplyNav::installedCallbacks($w['user']->fresh()) as $callback) {
            if (str_starts_with($callback, 'buyp:')) {
                $fromNav[] = (int) substr($callback, 5);
            }
        }

        // Compared as SETS. installedCallbacks() reads a label => callback map back out of the
        // user's meta, and MySQL's JSON column re-sorts object keys, so the map's order is storage
        // order, not button order. It is only ever used as a set (which inline rows to drop); the
        // keyboard itself is drawn straight from sellablePanels(), in its order.
        sort($fromScreen);
        sort($fromNav);
        $this->assertNotSame([], $fromScreen);
        $this->assertSame($fromScreen, $fromNav);
    }

    /**
     * A screen that is not a menu — an invoice, a wallet top-up form, a QR — leaves the keyboard
     * where it is, rather than emptying it or freezing a stale one in place.
     */
    public function test_an_unmapped_destination_does_not_change_the_keyboard(): void
    {
        $w = $this->world();
        $this->press($w['tenant'], '👛 کیف پول');
        $before = $w['user']->fresh()->meta[ReplyNav::MAP];
        $this->assertIsArray($before);

        // «💳 شارژ کیف پول» is `wallet:topup` — a form, not a menu, and unmapped.
        $result = $this->press($w['tenant'], '💳 شارژ کیف پول');

        $this->assertSame([], $result['keyboard'], 'no new keyboard is sent…');
        $this->assertSame($before, $w['user']->fresh()->meta[ReplyNav::MAP], '…and the wallet keyboard stands');
    }
}
