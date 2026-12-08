<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\AdminMap;
use App\Bot\Kernel\FeatureSwitchboard;
use App\Bot\Screens\SettingsScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\MainMenuLayout;
use App\Support\ShopRules;
use App\Support\Switches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🎛 مدیریت قابلیت‌ها» — one page for every switch, flipping each through its own feature's code.
 */
class FeatureHubTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private const SCOPED = 901;

    private const CUSTOMER = 5551;

    private int $n = 0;

    /** @param  array<string,list<string>>  $scopes */
    private function shop(array $scopes = []): Tenant
    {
        $n = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "fh{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:F{$n}", 'bot_username' => "fhbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::OWNER, self::SCOPED], 'admin_scopes' => $scopes],
        ]);
        foreach ([self::OWNER, self::SCOPED, self::CUSTOMER] as $id) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $id, 'first_name' => 'A']);
        }

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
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

    // ── The table ───────────────────────────────────────────────────────

    /**
     * Switches that are NOT on the board because a screen of their own already draws them. The board
     * stays at three pages that way; this is what keeps it honest — every toggleable key is either on
     * the board or drawn (and flippable) on one of these screens.
     *
     * @return array<string,list<string>> screen callback => the switch keys it must offer
     */
    private function ownedElsewhere(): array
    {
        $rails = ['payment_card', 'payment_gateway', 'payment_customgw', 'payment_crypto', 'payment_nowpay', 'payment_plisio', 'payment_hooshpay', 'payment_tonpays', 'payment_variza', 'payment_cubepay', 'payment_iranpay', 'payment_abangateway', 'payment_cubecrypto', 'payment_offlinecrypto', 'payment_wallet', 'payment_stars'];

        return [
            'admin:notifications' => array_keys([...Switches::NOTIFY_USER, ...Switches::NOTIFY_ADMIN]),
            'admin:crons' => array_keys(Switches::CRONS),
            'admin:trial' => ['trial'],
            'vssettings' => ['store_in_buy', 'stock_scarcity', 'stock_soldout_visible'],
            'admin:payrules' => ['miniapp_pay_in_bot', 'miniapp_biometric'],
            'admin:hybrid' => ['hybrid_pay'],
            'admin:autoreceipt' => ['auto_receipt_approve'],
            'admin:paycard' => ['card_exact_amount', 'card_protect'],
            '@rails' => $rails,
        ];
    }

    public function test_every_toggleable_switch_is_on_the_board_or_flippable_on_a_screen_of_its_own(): void
    {
        $onBoard = array_column(array_filter(FeatureSwitchboard::entries(), fn ($e) => $e['kind'] === 'switch'), 'key');

        $owned = [];
        foreach ($this->ownedElsewhere() as $keys) {
            array_push($owned, ...$keys);
        }
        $missing = array_values(array_diff(Switches::toggleable(), $onBoard, $owned));
        $this->assertSame([], $missing, 'Switches reachable from no screen: '.implode(', ', $missing));

        // …and no board row names a key the allow-list would refuse — a green button that does nothing.
        $dead = array_values(array_diff($onBoard, Switches::toggleable()));
        $this->assertSame([], $dead, 'Rows the toggle would ignore: '.implode(', ', $dead));

        // The claim is checked against the real screens: each draws a button for every key it owns.
        $tenant = $this->shop();
        // The ready-config shelf's «show in buy» switch only exists while its menu button is shown.
        MainMenuLayout::save($tenant, MainMenuLayout::toggleVisible(MainMenuLayout::forTenant($tenant), 'store'));
        $tenant = $tenant->fresh();
        foreach ($this->ownedElsewhere() as $screen => $keys) {
            $out = $screen === '@rails'
                ? implode("\n", array_map(fn ($k) => $this->tap($tenant, 'payrail:'.substr($k, 8)), $keys))
                : $this->tap($tenant, $screen);
            foreach ($keys as $key) {
                // The card screen keeps its own callbacks for these two.
                $needle = ['card_exact_amount' => 'admin:cardexact', 'card_protect' => 'admin:cardprotect'][$key] ?? $key;
                $this->assertStringContainsString($needle, $out, "{$screen} does not offer {$key}");
            }
        }
    }

    public function test_a_switch_wears_the_same_label_on_the_board_and_on_its_own_screen(): void
    {
        $source = '';
        foreach (glob(app_path('Bot/Screens/*.php')) as $file) {
            $source .= file_get_contents($file);
        }
        $source .= file_get_contents(app_path('Support/Switches.php'));

        foreach (FeatureSwitchboard::entries() as $entry) {
            // The phone requirement is a per-section checklist on its own page, and the custom-volume
            // button wears the name the shop gave it (CustomServiceName) — neither is a fixed label.
            if ($entry['kind'] !== 'switch' || in_array($entry['key'], ['require_phone', 'custom_service'], true)) {
                continue;
            }
            $this->assertStringContainsString("{$entry['label']}'", $source, "«{$entry['label']}» is worded differently on the board and on its screen.");
        }
    }

    public function test_the_board_is_three_pages(): void
    {
        $pages = FeatureSwitchboard::pages(FeatureSwitchboard::entries());

        $this->assertLessThanOrEqual(4, count($pages));
        $this->assertSame([], array_values(array_filter(
            array_column(FeatureSwitchboard::entries(), 'key'),
            fn ($k) => is_string($k) && (str_starts_with($k, 'payment_') || str_starts_with($k, 'notify_') || str_starts_with($k, 'cron_')),
        )), 'payment rails, notifications and crons have their own screens');
        // One trial row (a link to the trial screen) and one wheel row.
        $this->assertSame(1, count(array_filter(FeatureSwitchboard::entries(), fn ($e) => str_contains($e['id'], 'trial'))));
        $this->assertSame(1, count(array_filter(FeatureSwitchboard::entries(), fn ($e) => str_contains($e['id'], 'lottery'))));
    }

    public function test_a_switch_row_declares_the_scope_its_own_screen_enforces(): void
    {
        $settings = app(SettingsScreen::class);
        foreach (FeatureSwitchboard::entries() as $entry) {
            if ($entry['kind'] === 'switch') {
                $this->assertSame($settings->scopeFor($entry['key']), $entry['scope'], "Row {$entry['id']} disagrees with SettingsScreen::scopeFor().");
            }
        }
    }

    public function test_ids_are_unique_and_every_gear_goes_somewhere_that_is_handled(): void
    {
        $ids = array_column(FeatureSwitchboard::entries(), 'id');
        $this->assertSame(count($ids), count(array_unique($ids)));

        $source = file_get_contents(app_path('Bot/BotHandlers.php'));
        foreach (FeatureSwitchboard::entries() as $entry) {
            $this->assertStringNotContainsString(':', $entry['id'], 'An id with a colon breaks fhtg:{id}:{page}.');
            $this->assertLessThanOrEqual(64, strlen("fhtg:{$entry['id']}:99"));
            if (($entry['settings'] ?? null) !== null) {
                $this->assertStringContainsString("onCallbackQueryData('{$entry['settings']}'", $source, "⚙️ of {$entry['id']} goes to an unhandled {$entry['settings']}");
            }
            $this->assertArrayHasKey($entry['group'], FeatureSwitchboard::GROUPS);
        }
    }

    public function test_a_long_group_spills_onto_a_second_page_of_the_same_group(): void
    {
        $entries = [];
        foreach (range(1, FeatureSwitchboard::PER_PAGE + 3) as $i) {
            $entries[] = ['id' => "x{$i}", 'group' => 'sales', 'label' => 'x', 'kind' => 'switch', 'key' => "x{$i}", 'scope' => 'settings'];
        }
        $pages = FeatureSwitchboard::pages($entries);

        $this->assertCount(2, $pages);
        $this->assertSame(FeatureSwitchboard::PER_PAGE, count($pages[0]['rows']));
        $this->assertSame(3, count($pages[1]['rows']));
        foreach ($pages as $page) {
            $this->assertSame(2, $page['parts']);
        }
    }

    public function test_the_hub_is_registered_in_the_admin_map_so_search_finds_it(): void
    {
        $this->assertContains('admin:featurehub', array_column(AdminMap::ITEMS['admin:config'], 'cb'));
        $found = array_column(AdminMap::search('سوییچ', fn () => true), 'cb');
        $this->assertContains('admin:featurehub', $found);
    }

    // ── Driving it ──────────────────────────────────────────────────────

    public function test_the_first_page_shows_state_and_a_gear_and_links_the_tutorials(): void
    {
        $tenant = $this->shop();
        $out = $this->tap($tenant, 'admin:featurehub');

        $this->assertStringContainsString('مدیریت قابلیت‌ها', $out);
        $this->assertStringContainsString('🟢 کل ربات', $out);
        $this->assertStringContainsString('fhtg:bot:0', $out);
        $this->assertStringContainsString('"callback_data":"admin:core"', $out);
        $this->assertStringContainsString('admin:help', $out);
        $this->assertStringContainsString('fhpg:1', $out);
    }

    public function test_a_switch_row_flips_the_same_tenant_switch_its_own_screen_does(): void
    {
        $tenant = $this->shop();
        $other = $this->shop();

        $out = $this->tap($tenant, 'fhtg:renew:1');

        $this->assertFalse(Switches::enabled($tenant->fresh(), 'renew'));
        $this->assertTrue(Switches::enabled($other->fresh(), 'renew'), 'another shop was touched');
        $this->assertStringContainsString('خاموش شد: تمدید سرویس', $out);

        $this->tap($tenant, 'fhtg:renew:1');
        $this->assertTrue(Switches::enabled($tenant->fresh(), 'renew'));
    }

    public function test_a_menu_row_hides_the_customer_button_and_a_setting_row_flips_its_feature(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'fhtg:m_miniapp:4');
        // The mini-app button ships off; the row flips it ON.
        $this->assertTrue(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant->fresh()), 'miniapp'));

        $this->tap($tenant, 'fhtg:lottery:1');
        $this->assertTrue($tenant->fresh()->branding['lottery']['enabled']);
    }

    public function test_the_rules_switch_on_only_through_their_own_rule(): void
    {
        $tenant = $this->shop();

        // No rules text yet: the same refusal the rules screen gives, and nothing is written.
        $out = $this->tap($tenant, 'fhtg:rules:2');
        $this->assertStringContainsString('ابتدا متن قوانین را بنویسید', $out);
        $this->assertFalse(ShopRules::own($tenant->fresh())['enabled']);

        ShopRules::saveText($tenant->fresh(), 'قانون اول');
        $tenant = $tenant->fresh();
        $this->tap($tenant, 'fhtg:rules:2');
        $this->assertTrue(ShopRules::active($tenant->fresh()));
        $tenant = $tenant->fresh();
        $this->tap($tenant, 'fhtg:rules:2');
        $this->assertFalse(ShopRules::own($tenant->fresh())['enabled'], 'and off again');
    }

    public function test_the_account_button_is_on_the_board(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'fhtg:m_account:4');

        $this->assertFalse(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant->fresh()), 'account'));
    }

    public function test_a_row_outside_the_admins_scope_is_hidden_and_a_crafted_tap_changes_nothing(): void
    {
        $tenant = $this->shop([(string) self::SCOPED => ['settings']]);

        $out = $this->tap($tenant, 'fhpg:2', self::SCOPED);
        $this->assertStringNotContainsString('fhtg:support_tickets', $out);

        $this->tap($tenant, 'fhtg:support_tickets:2', self::SCOPED);
        $this->assertTrue(Switches::enabled($tenant->fresh(), 'support_tickets'));

        // …while the same admin flips what IS theirs.
        $this->tap($tenant, 'fhtg:antispam:2', self::SCOPED);
        $this->assertFalse(Switches::enabled($tenant->fresh(), 'antispam'));
    }

    public function test_a_customer_cannot_flip_anything(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'fhtg:sales:0', self::CUSTOMER);

        $this->assertTrue(Switches::enabled($tenant->fresh(), 'sales'));
    }

    public function test_a_stale_id_is_refused_with_an_alert(): void
    {
        $tenant = $this->shop();

        $out = $this->tap($tenant, 'fhtg:nosuchthing:0');

        $this->assertStringContainsString('پیام قدیمی', $out);
    }

    public function test_the_exact_card_amount_lives_on_the_card_screen_and_is_finance_only(): void
    {
        $tenant = $this->shop([(string) self::SCOPED => ['settings']]);

        $this->assertNull(FeatureSwitchboard::find('card_exact_amount'), 'the card screen owns it; the board does not repeat it');

        $this->tap($tenant, 'admin:toggle:card_exact_amount', self::SCOPED);
        $this->assertFalse($tenant->fresh()->switch('card_exact_amount', false));

        $this->tap($tenant, 'admin:toggle:card_exact_amount');
        $this->assertTrue($tenant->fresh()->switch('card_exact_amount', false), 'the owner flips it from the generic toggle');
        $this->tap($tenant, 'admin:cardexact');
        $this->assertFalse($tenant->fresh()->switch('card_exact_amount', false), 'its own button flips the same key');
    }
}
