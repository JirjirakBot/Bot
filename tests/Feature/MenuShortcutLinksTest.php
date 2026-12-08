<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\CustomMenuButtons;
use App\Support\MainMenuLayout;
use App\Support\MenuShortcuts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * `t.me/<bot>?start=menu_<id>` for every main-menu button, and the admin screen that lists them.
 *
 * The deep link answered only the eight ids a broadcast offers, so «🧾 سوابق خرید», the mini app,
 * «🤝 درخواست نمایندگی» and every custom button had no shortcut: the link fell through to the front
 * door, which is the failure the route exists to prevent.
 */
class MenuShortcutLinksTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5001;

    private int $shops = 0;

    private function shop(array $branding = [], array $attrs = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create(array_merge([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ], $attrs));
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    /**
     * `$gated` runs the update the way the webhook does — through the global middleware (ban, sales,
     * master switch), which Nutgram only wraps around the handlers in run()'s preflight. The replayed
     * tap of a shortcut runs through those same wrapped handlers in production.
     */
    private function dispatch(Tenant $tenant, array $payload, bool $gated = false): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        if ($gated) {
            (new \ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        }
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= $this->leaves(TelegramRequests::decode($r['request']))."\n";
            }
        }

        return $out;
    }

    private function leaves(mixed $value): string
    {
        if (is_string($value)) {
            $inner = json_decode($value, true);

            return is_array($inner) ? $this->leaves($inner) : $value;
        }
        if (is_array($value)) {
            return implode("\n", array_map(fn ($v) => $this->leaves($v), $value));
        }

        return (string) $value;
    }

    private function start(Tenant $tenant, string $payload, int $from = self::CUSTOMER, bool $gated = false): string
    {
        return $this->dispatch($tenant, gated: $gated, payload: ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => '/start '.$payload,
        ]]);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    // ── the registry ────────────────────────────────────────────────────

    public function test_every_built_in_menu_button_has_a_shortcut(): void
    {
        $tenant = $this->shop();

        foreach (array_keys(MainMenuLayout::BUTTONS) as $id) {
            $this->assertContains($id, MenuShortcuts::ids($tenant), "{$id} is listed");
            $this->assertSame("https://t.me/{$tenant->bot_username}?start=menu_{$id}", MenuShortcuts::link($tenant, $id));
            if ($id !== 'miniapp') {
                $this->assertNotNull(MenuShortcuts::callback($tenant, $id), "{$id} has a callback to replay");
            }
        }
    }

    public function test_callbacks_map_to_what_the_menu_button_itself_sends(): void
    {
        $tenant = $this->shop();
        $custom = CustomMenuButtons::add($tenant, 'کانال ما', 'text', 'سلام');

        $this->assertSame('menu:orders', MenuShortcuts::callback($tenant, 'orders'));
        $this->assertSame('reseller:menu', MenuShortcuts::callback($tenant, 'reseller'));
        $this->assertSame('cbtn:'.$custom, MenuShortcuts::callback($tenant->fresh(), $custom));
        $this->assertNull(MenuShortcuts::callback($tenant, 'miniapp'));
        $this->assertNull(MenuShortcuts::callback($tenant, 'admin'), 'never anything outside the menu');
        $this->assertNull(MenuShortcuts::callback($tenant, 'c_99'), 'nor a custom id this shop does not have');
    }

    public function test_no_link_without_a_bot_username(): void
    {
        $this->assertNull(MenuShortcuts::link($this->shop(attrs: ['bot_username' => null]), 'buy'));
    }

    // ── the deep link itself ────────────────────────────────────────────

    public function test_the_orders_link_opens_the_order_history(): void
    {
        $body = $this->start($this->shop(), 'menu_orders');

        $this->assertStringContainsString('🧾 سوابق خرید', $body);
        $this->assertStringContainsString('هنوز خریدی ثبت نشده است', $body);
    }

    public function test_the_reseller_link_opens_the_reseller_offer(): void
    {
        $body = $this->start($this->shop(attrs: []), 'menu_reseller');

        $this->assertStringContainsString('reseller:request', $body);
    }

    public function test_the_reseller_link_with_applications_closed_goes_to_the_front_door(): void
    {
        $body = $this->start($this->shop(['reseller_apply_closed' => true]), 'menu_reseller');

        $this->assertStringNotContainsString('reseller:request', $body);
        $this->assertStringContainsString('menu:buy', $body);
    }

    public function test_an_approved_reseller_reaches_their_own_panel_even_with_the_offer_hidden(): void
    {
        $tenant = $this->shop(['reseller_apply_closed' => true]);
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first();
        Reseller::create([
            'parent_tenant_id' => $tenant->id, 'bot_user_id' => $customer->id,
            'status' => 'active', 'tier' => 'normal', 'credit' => 0, 'discount_percent' => 10,
        ]);

        $body = $this->start($tenant->fresh(), 'menu_reseller');

        // The panel itself (its credit line), not the main menu's «🤝 مدیریت نمایندگی» entry to it.
        $this->assertStringContainsString('💳 اعتبار', $body);
    }

    public function test_a_custom_button_link_sends_what_the_seller_wrote(): void
    {
        $tenant = $this->shop();
        $id = CustomMenuButtons::add($tenant, 'قوانین', 'text', 'متن قوانین فروشگاه');

        $body = $this->start($tenant->fresh(), 'menu_'.$id);

        $this->assertStringContainsString('متن قوانین فروشگاه', $body);
    }

    public function test_the_miniapp_link_hands_over_a_web_app_button(): void
    {
        config(['services.telegram.webhook_base_url' => 'https://bot.example.com']);
        // The button ships off, so a shortcut to it only works once the seller shows it.
        $tenant = $this->shop(['main_menu_layout' => ['rows' => [['miniapp']], 'styles' => [], 'hidden' => []]]);

        $body = $this->start($tenant, 'menu_miniapp');

        $this->assertStringContainsString('https://bot.example.com', $body, 'the web_app url is on a button');
        $this->assertStringContainsString('برای باز کردن مینی‌اپ', $body, 'the hand-off, not the front door');
    }

    public function test_the_miniapp_link_without_a_public_address_goes_to_the_front_door(): void
    {
        config(['services.telegram.webhook_base_url' => 'http://localhost']);

        $body = $this->start($this->shop(), 'menu_miniapp');

        $this->assertStringContainsString('menu:buy', $body);
        $this->assertStringNotContainsString('web_app', $body);
    }

    public function test_a_hidden_button_link_goes_to_the_front_door_for_a_customer(): void
    {
        $tenant = $this->shop(['main_menu_layout' => ['hidden' => ['wallet']]]);

        $body = $this->start($tenant, 'menu_wallet');

        $this->assertStringNotContainsString('wallet:history', $body, 'the wallet screen did not open');
        $this->assertStringContainsString('menu:buy', $body);
    }

    public function test_a_payload_naming_an_admin_screen_opens_nothing_but_the_front_door(): void
    {
        $body = $this->start($this->shop(), 'menu_admin', from: self::ADMIN);

        $this->assertStringNotContainsString('admin:menulayout', $body);
    }

    // ── the shop's other gates still apply ─────────────────────────────

    /**
     * An invite-only shop turns strangers away at `/start`. The `menu_` route ran BEFORE that gate,
     * so the same stranger holding a shortcut link — a channel bio, a pinned post — walked past the
     * closed door into the menu, the invite screen (their own referral link, which then admits
     * anybody), support, or a custom button.
     */
    public function test_an_invite_only_shop_turns_a_stranger_away_on_a_shortcut_link_too(): void
    {
        $tenant = $this->shop(attrs: ['switches' => ['invite_only' => true]]);

        foreach (['menu_invite', 'menu_support', 'menu_nothing', 'topup'] as $payload) {
            $body = $this->start($tenant, $payload, from: 7777);

            $this->assertStringContainsString('ورود با دعوت', $body, "{$payload}: the closed door");
            $this->assertStringNotContainsString('menu:buy', $body, "{$payload}: no storefront");
        }
    }

    public function test_an_invited_customer_still_opens_the_shortcut_in_an_invite_only_shop(): void
    {
        $tenant = $this->shop(attrs: ['switches' => ['invite_only' => true]]);
        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first();
        BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->update(['referrer_id' => $admin->id]);

        $body = $this->start($tenant, 'menu_orders');

        $this->assertStringNotContainsString('ورود با دعوت', $body);
        $this->assertStringContainsString('🧾 سوابق خرید', $body);
    }

    public function test_a_banned_customer_gets_nothing_from_a_shortcut_link(): void
    {
        $tenant = $this->shop();
        BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->update(['is_banned' => true]);
        $body = $this->start($tenant, 'menu_orders', gated: true);

        $this->assertStringNotContainsString('🧾 سوابق خرید', $body);
        $this->assertStringNotContainsString('menu:buy', $body);
        $this->assertStringContainsString('مسدود', $body, 'told why');
    }

    public function test_a_shortcut_to_buy_says_sales_are_closed_when_they_are(): void
    {
        $tenant = $this->shop(attrs: ['switches' => ['sales' => false]]);

        $body = $this->start($tenant, 'menu_buy', gated: true);

        // The gate answers the replayed tap with an alert, which the synthetic tap writes into the
        // anchor instead of leaving a bare «⏳ …».
        $this->assertStringContainsString('فروش موقتاً بسته است', $body);
    }

    public function test_a_new_person_arriving_on_a_shortcut_is_registered(): void
    {
        $tenant = $this->shop();

        $this->start($tenant, 'menu_help', from: 8888);

        $this->assertTrue(BotUser::where('tenant_id', $tenant->id)->where('telegram_id', 8888)->exists());
    }

    public function test_a_reseller_sub_bot_links_to_its_own_bot_and_never_offers_the_reseller_programme(): void
    {
        $parent = $this->shop(attrs: []);
        $sub = Tenant::create([
            'slug' => 'subshop', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '9:SUB', 'bot_username' => 'subbot',
            'parent_tenant_id' => $parent->id, 'branding' => ['admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        $this->assertSame('https://t.me/subbot?start=menu_buy', MenuShortcuts::link($sub, 'buy'));
        $this->assertFalse(MenuShortcuts::reachable($sub, null, 'reseller'));

        $body = $this->start($sub->fresh(), 'menu_reseller');
        $this->assertStringNotContainsString('reseller:request', $body);
    }

    // ── the admin screen ────────────────────────────────────────────────

    public function test_the_admin_screen_lists_every_button_with_its_copyable_link(): void
    {
        $tenant = $this->shop();
        $custom = CustomMenuButtons::add($tenant, 'کانال ما', 'url', 'https://t.me/ourchannel');

        $body = $this->tap($tenant->fresh(), 'mlshortcuts');

        $this->assertStringNotContainsString('start=menu_orders', $body, 'moved into the account screen');
        foreach ([...array_keys(MainMenuLayout::BUTTONS), $custom] as $id) {
            $this->assertStringContainsString("<code>https://t.me/{$tenant->bot_username}?start=menu_{$id}</code>", $body, $id);
        }
        $this->assertStringContainsString('کانال ما', $body);
        $this->assertStringContainsString('admin:menulayout', $body, 'a way back');
        $this->assertStringContainsString('cbtnadd', $body, 'and an add button, as every list has');
    }

    public function test_the_menu_layout_screen_links_to_the_shortcuts(): void
    {
        $this->assertStringContainsString('mlshortcuts', $this->tap($this->shop(), 'admin:menulayout'));
    }

    public function test_a_hidden_button_is_marked_off_on_the_admin_screen(): void
    {
        $tenant = $this->shop(['main_menu_layout' => ['hidden' => ['wallet']]]);

        $body = $this->tap($tenant, 'mlshortcuts');

        $this->assertMatchesRegularExpression('/🔴 [^\n]*کیف پول/u', $body);
    }

    public function test_a_customer_cannot_open_the_admin_screen(): void
    {
        $body = $this->tap($this->shop(), 'mlshortcuts', from: self::CUSTOMER);

        $this->assertStringNotContainsString('start=menu_', $body);
    }
}
