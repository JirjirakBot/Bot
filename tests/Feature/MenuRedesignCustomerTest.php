<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Raffle;
use App\Models\Tenant;
use App\Support\MainMenuLayout;
use App\Support\ReplyMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The customer-side menu redesign (owner-approved 2026-12-08): the shorter main menu, the account
 * screen with its own content, «📚 راهنما» hiding when empty, and the mini-app button shipping off.
 */
class MenuRedesignCustomerTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 4242;

    private const ADMIN = 999;

    /** @return list<list<string>> the callback_data / url of each inline row of the LAST message that carried a keyboard */
    private function rows(Tenant $tenant, string $data, int $from = self::CUSTOMER): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                ],
            ],
        ], Update::class));

        $rows = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (! isset($r['request'])) {
                continue;
            }
            $json = TelegramRequests::decode($r['request']);
            if (is_array($json['reply_markup']['inline_keyboard'] ?? null)) {
                $rows = array_map(
                    fn (array $row): array => array_map(fn (array $b): string => $b['text'].' => '.($b['callback_data'] ?? $b['url'] ?? ($b['web_app']['url'] ?? '')), $row),
                    $json['reply_markup']['inline_keyboard'],
                );
            }
        }

        return $rows;
    }

    private function shop(array $branding = []): Tenant
    {
        $tenant = Tenant::create([
            'type' => 'seller', 'name' => 'Shop', 'slug' => 's-'.Str::lower(Str::random(8)),
            'bot_token' => '123:token', 'bot_username' => 'shopbot', 'status' => 'active', 'currency' => 'IRT',
            'branding' => array_merge(['admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function labels(array $rows): array
    {
        return array_map(fn (array $row): array => array_map(fn (string $b): string => explode(' => ', $b)[0], $row), $rows);
    }

    public function test_the_default_main_menu_is_the_redesigned_one(): void
    {
        $tenant = $this->shop(['faqs' => [['q' => 'چطور وصل شوم؟', 'a' => 'اینطور']], 'lottery' => ['enabled' => false]]);

        $this->assertSame([
            ['🛒 خرید سرویس'],
            ['🎁 تست رایگان'],
            ['📦 سرویس‌های من', '👛 کیف پول'],
            ['👥 دعوت دوستان', '🆘 پشتیبانی'],
            ['📚 راهنما'],
            ['👤 حساب کاربری'],
        ], $this->labels($this->rows($tenant, 'menu:main')));
    }

    public function test_help_is_hidden_when_there_is_no_faq_and_no_app_link(): void
    {
        $empty = $this->shop();
        $flat = array_merge(...$this->labels($this->rows($empty, 'menu:main')));
        $this->assertNotContains('📚 راهنما', $flat);
        $this->assertContains('👤 حساب کاربری', $flat);

        $withApp = $this->shop(['apps' => [['name' => 'v2rayNG', 'url' => 'https://example.com/app', 'platform' => 'android']]]);
        $this->assertContains('📚 راهنما', array_merge(...$this->labels($this->rows($withApp, 'menu:main'))));

        // An app with no link is not content a customer can use.
        $noLink = $this->shop(['apps' => [['name' => 'v2rayNG', 'url' => '', 'platform' => 'android']]]);
        $this->assertNotContains('📚 راهنما', array_merge(...$this->labels($this->rows($noLink, 'menu:main'))));
    }

    public function test_the_miniapp_button_is_off_by_default_and_the_seller_can_turn_it_on(): void
    {
        config(['services.telegram.webhook_base_url' => 'https://bot.example.com']);
        $tenant = $this->shop();
        $this->assertNotContains('🚀 مینی‌اپ', array_merge(...$this->labels($this->rows($tenant, 'menu:main'))));

        $layout = MainMenuLayout::toggleVisible(MainMenuLayout::forTenant($tenant), 'miniapp');
        MainMenuLayout::save($tenant, $layout);

        $this->assertContains('🚀 مینی‌اپ', array_merge(...$this->labels($this->rows($tenant->fresh(), 'menu:main'))));
    }

    public function test_orders_and_reseller_are_not_main_menu_buttons_for_anyone(): void
    {
        $flat = array_merge(...$this->labels($this->rows($this->shop(), 'menu:main')));
        $this->assertNotContains('🧾 سوابق خرید', $flat);
        $this->assertNotContains('🤝 درخواست نمایندگی', $flat);
        $this->assertArrayNotHasKey('orders', MainMenuLayout::buttonsFor($this->shop()));
    }

    public function test_the_account_screen_has_its_own_content(): void
    {
        $tenant = $this->shop();

        $rows = $this->rows($tenant, 'menu:account');

        $this->assertSame([
            ['🧾 سوابق خرید => menu:orders', '📜 تراکنش‌های کیف پول => wallet:history'],
            ['📋 کپی لینک دعوت => '],
            ['🤝 درخواست نمایندگی => reseller:menu'],
            ['🏠 منوی اصلی => menu:main'],
        ], $rows);
        $flat = implode(' ', array_merge(...$rows));
        // No more repeated main-menu doors.
        $this->assertStringNotContainsString('menu:wallet', $flat);
        $this->assertStringNotContainsString('menu:services', $flat);
    }

    public function test_the_account_screen_offers_the_open_raffle(): void
    {
        $tenant = $this->shop();
        $this->assertStringNotContainsString('rafjoin', implode(' ', array_merge(...$this->rows($tenant, 'menu:account'))));

        $raffle = Raffle::create(['tenant_id' => $tenant->id, 'title' => 'جایزه ماهانه', 'status' => Raffle::OPEN, 'prizes' => [], 'conditions' => []]);

        $flat = implode(' ', array_merge(...$this->rows($tenant, 'menu:account')));
        $this->assertStringContainsString('🎟 شرکت در قرعه‌کشی: جایزه ماهانه => rafjoin:'.$raffle->id, $flat);

        $raffle->update(['status' => Raffle::DRAWN]);
        $this->assertStringNotContainsString('rafjoin', implode(' ', array_merge(...$this->rows($tenant, 'menu:account'))));
    }

    public function test_the_bottom_keyboard_follows_the_new_defaults(): void
    {
        $tenant = $this->shop(['faqs' => [['q' => 'x', 'a' => 'y']]]);
        ReplyMenu::setEnabled($tenant, true);

        $rows = [];
        foreach (ReplyMenu::keyboard($tenant->fresh(), ['buy', 'trial', 'services', 'wallet', 'invite', 'support', 'help', 'account'], isAdmin: false)->keyboard as $row) {
            $rows[] = array_map(fn ($b) => $b->text, $row);
        }

        $this->assertSame([
            ['🛒 خرید سرویس'], ['🎁 تست رایگان'], ['📦 سرویس‌های من', '👛 کیف پول'],
            ['👥 دعوت دوستان', '🆘 پشتیبانی'], ['📚 راهنما'], ['👤 حساب کاربری'], ['🏠 منوی اصلی'],
        ], $rows);
    }
}
