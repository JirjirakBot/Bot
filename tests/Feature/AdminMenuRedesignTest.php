<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\AdminMap;
use App\Bot\Kernel\FeatureSwitchboard;
use App\Bot\Kernel\Guards;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\LotteryWheel;
use App\Support\MainMenuLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The owner-approved admin redesign: root with five hubs, a seven-row settings hub with its own sub-screens,
 * one back wording, one wheel switch.
 */
class AdminMenuRedesignTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private const SCOPED = 901;

    private int $n = 0;

    /** @param  array<string,list<string>>  $scopes */
    private function shop(array $scopes = []): Tenant
    {
        $n = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "amr{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:R{$n}", 'bot_username' => "amrbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::OWNER, self::SCOPED], 'admin_scopes' => $scopes],
        ]);
        foreach ([self::OWNER, self::SCOPED] as $id) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $id, 'first_name' => 'A']);
        }

        return $tenant;
    }

    /** @return list<list<array{text:string, callback_data?:string}>> the keyboard of the last message */
    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]));

        $kb = [];
        foreach ($bot->getRequestHistory() as $r) {
            $decoded = TelegramRequests::decode($r['request'] ?? null);
            if (isset($decoded['reply_markup']['inline_keyboard'])) {
                $kb = $decoded['reply_markup']['inline_keyboard'];
            }
        }

        return $kb;
    }

    /** @return list<string> */
    private function labels(array $kb): array
    {
        return array_merge(...array_map(fn ($row) => array_column($row, 'text'), $kb ?: [[]]));
    }

    public function test_the_root_is_receipts_then_five_hubs_search_and_home(): void
    {
        $kb = $this->tap($this->shop(), 'admin:menu');

        $this->assertStringStartsWith('📥 رسیدهای در انتظار', $kb[0][0]['text']);
        // The setup checklist, while it has something open, sits right under the queue — and only on the root.
        $this->assertStringContainsString('راه‌اندازی', $kb[1][0]['text']);
        unset($kb[1]);
        $kb = array_values($kb);
        $this->assertSame(['🖥 سرورها و پلن‌ها', '💳 پرداخت و مالی'], array_column($kb[1], 'text'));
        $this->assertSame(['👥 مشتریان و نمایندگان', '📣 تبلیغات و هدیه'], array_column($kb[2], 'text'));
        $this->assertSame(['⚙️ تنظیمات'], array_column($kb[3], 'text'));
        $this->assertSame('🔎 جستجو', $kb[4][0]['text']);
        $this->assertSame('🏠 منوی اصلی', $kb[5][0]['text']);
    }

    public function test_the_settings_hub_has_exactly_seven_rows(): void
    {
        $kb = $this->tap($this->shop(), 'admin:config');

        $labels = array_slice($this->labels($kb), 0, -1); // minus the back button
        $this->assertSame([
            '🎛 قابلیت‌ها', '🤖 ربات و فروش', '🎨 ظاهر ربات', '🔐 عضویت و امنیت',
            '🔔 اعلان‌ها', '🌐 پنل وب', '🧰 ابزارها و نگهداری',
        ], $labels);
        $this->assertStringNotContainsString('اشتراک', implode(' ', $labels));
        $this->assertNotContains('🚀 راه‌اندازی فروشگاه', $labels, 'the setup checklist lives on the root only');
    }

    public function test_the_look_hub_gathers_menu_texts_emoji_and_miniapp_look(): void
    {
        $kb = $this->tap($this->shop(), 'admin:look');

        $this->assertSame(['📐 چیدمان منو', '📝 متن‌های ربات', '😀 ایموجی پریمیوم', '🎨 ظاهر مینی‌اپ', '🔙 بازگشت'], $this->labels($kb));
        $this->assertSame('admin:config', end($kb)[0]['callback_data'], 'back to the settings hub');
    }

    public function test_the_tools_hub_holds_the_maintenance_screens(): void
    {
        $labels = $this->labels($this->tap($this->shop(), 'admin:tools'));

        foreach (['📜 رویدادها', '⏱ کرون‌ها', '🚧 تعمیرات', '🚚 انتقال از ربات قبلی', '📦 خروجی کامل'] as $row) {
            $this->assertContains($row, $labels);
        }
    }

    public function test_access_screen_holds_channels_and_rules_and_notifications_hold_destinations(): void
    {
        $tenant = $this->shop();

        $access = $this->tap($tenant, 'admin:access');
        $this->assertContains('🔗 کانال‌های اجباری', $this->labels($access));
        $this->assertContains('📜 قوانین ربات', $this->labels($access));

        $notify = $this->tap($tenant, 'admin:notifications');
        $text = implode(' ', $this->labels($notify));
        $this->assertStringContainsString('اعلان فروش به ادمین', $text);
        $this->assertStringContainsString('اعلان ورود کاربر', $text);
        $this->assertContains('📡 مقصد اعلان‌ها', $this->labels($notify));
    }

    public function test_a_scoped_admin_sees_only_the_hubs_and_rows_their_scope_allows(): void
    {
        $tenant = $this->shop([(string) self::SCOPED => ['tickets']]);

        $root = $this->labels($this->tap($tenant, 'admin:menu', self::SCOPED));
        $this->assertContains('👥 مشتریان و نمایندگان', $root);
        $this->assertNotContains('⚙️ تنظیمات', $root);
        $this->assertNotContains('💳 پرداخت و مالی', $root);

        $people = $this->labels($this->tap($tenant, 'admin:people', self::SCOPED));
        $this->assertContains('🎫 تیکت‌ها', $people);
        $this->assertNotContains('🛡 ادمین‌ها', $people);

        // A crafted tap on a hub the scope does not cover changes nothing and draws no keyboard.
        $this->assertSame([], $this->tap($tenant, 'admin:config', self::SCOPED));

        $settings = $this->shop([(string) self::SCOPED => ['settings']]);
        $this->assertContains('🎨 ظاهر ربات', $this->labels($this->tap($settings, 'admin:config', self::SCOPED)));
        $this->assertNotContains('📦 خروجی کامل', $this->labels($this->tap($settings, 'admin:tools', self::SCOPED)), 'full-admin only');
    }

    public function test_search_still_finds_every_moved_screen(): void
    {
        $tenant = $this->shop();
        $allow = AdminMap::opener($tenant, self::OWNER, app(Guards::class));

        foreach (['راه‌اندازی' => 'admin:setup', 'کانال اجباری' => 'admin:channels', 'قوانین' => 'admin:rules', 'مقصد اعلان' => 'admin:notifychannels',
            'ظاهر مینی‌اپ' => 'admin:palette', 'ایموجی' => 'admin:emoji', 'کرون' => 'admin:crons', 'تعمیرات' => 'admin:maintenance', 'خروجی کامل' => 'admin:dataexport',
            'امکانات و تحویل' => 'admin:features', 'سرویس‌های آماده' => 'admin:manual'] as $query => $cb) {
            $hits = array_column(AdminMap::search($query, $allow, 12), 'cb');
            $this->assertContains($cb, $hits, "«{$query}» no longer finds {$cb}");
        }
    }

    public function test_every_back_button_in_the_admin_is_one_of_the_two_wordings(): void
    {
        $tenant = $this->shop();
        foreach (['admin:vpn', 'admin:money', 'admin:people', 'admin:growth', 'admin:config', 'admin:look', 'admin:tools', 'admin:core', 'admin:access', 'admin:notifications', 'admin:features'] as $screen) {
            foreach ($this->labels($this->tap($tenant, $screen)) as $label) {
                if (str_starts_with($label, '🔙') || str_starts_with($label, '🏠')) {
                    $this->assertContains($label, ['🔙 بازگشت', '🏠 منوی اصلی'], "{$screen} has a back button named «{$label}»");
                }
            }
        }
    }

    public function test_the_hubs_use_one_emoji_each(): void
    {
        $emoji = array_map(fn ($h) => mb_substr($h['title'], 0, 2), AdminMap::HUBS);
        $this->assertSame(count($emoji), count(array_unique($emoji)));
    }

    public function test_the_wheel_has_one_switch_and_turning_it_on_shows_its_menu_button(): void
    {
        $tenant = $this->shop();
        MainMenuLayout::save($tenant, MainMenuLayout::toggleVisible(MainMenuLayout::forTenant($tenant), 'lottery'));
        $this->assertFalse(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant->fresh()), 'lottery'));

        $this->tap($tenant, 'lotterytoggle');
        $tenant = $tenant->fresh();
        $this->assertTrue((bool) LotteryWheel::config($tenant)['enabled']);
        $this->assertTrue(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant), 'lottery'));

        // The switchboard has ONE wheel row (no second one for the menu button), and turning it off keeps the button's place.
        $ids = array_column(FeatureSwitchboard::entries(), 'id');
        $this->assertContains('lottery', $ids);
        $this->assertNotContains('m_lottery', $ids);
        $this->tap($tenant, 'fhtg:lottery:0');
        $this->assertFalse((bool) LotteryWheel::config($tenant->fresh())['enabled']);
    }

    public function test_trial_has_one_switch_which_lives_on_the_trial_screen(): void
    {
        $tenant = $this->shop();
        $row = FeatureSwitchboard::find('trial');

        $this->assertSame('link', $row['kind'], 'the board row only leads to the trial screen');
        $this->assertContains('🟢 تست رایگان: روشن', $this->labels($this->tap($tenant, 'admin:trial')));
        $this->tap($tenant, 'fhtg:trial:0');
        $this->assertTrue($tenant->fresh()->switch('trial', true), 'a link row flips nothing');
    }
}
