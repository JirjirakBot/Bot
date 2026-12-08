<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\AdminMap;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\MainMenuLayout;
use App\Support\MiniApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🔗 لینک مینی‌اپ» — the address a seller asked for «to give BotFather so the mini app shows in the
 * main menu», with the plain answer that the bot already sets that button itself.
 */
class MiniAppLinkScreenTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private const CUSTOMER = 501;

    public function test_the_owner_gets_the_exact_address_a_copy_button_and_the_botfather_steps(): void
    {
        config(['services.telegram.webhook_base_url' => 'https://shop.example.com']);
        $shop = $this->shop();

        $screen = $this->tap($shop, self::OWNER, 'admin:miniapplink');

        $this->assertNotNull($screen);
        $this->assertStringContainsString('<code>https://shop.example.com/app/'.$shop->slug.'</code>', $screen['text']);
        $this->assertStringContainsString('ربات خودش دکمهٔ منوی کنار کادر پیام را روی همین آدرس می‌گذارد', $screen['text']);
        $this->assertStringContainsString('Bot Settings ← Menu Button', $screen['text']);
        $buttons = array_merge(...$screen['reply_markup']['inline_keyboard']);
        $copy = array_values(array_filter($buttons, fn (array $b) => isset($b['copy_text'])));
        $this->assertSame('https://shop.example.com/app/'.$shop->slug, $copy[0]['copy_text']['text']);
    }

    public function test_a_shop_that_keeps_the_app_from_customers_is_told_how_to_turn_it_on_not_given_a_dead_link(): void
    {
        config(['services.telegram.webhook_base_url' => 'https://shop.example.com']);
        $shop = $this->shop();
        MiniApp::setClosed($shop, true);

        $screen = $this->tap($shop->fresh(), self::OWNER, 'admin:miniapplink');

        $this->assertStringContainsString('مینی‌اپ الان برای مشتری‌ها خاموش است', $screen['text']);
        $this->assertStringNotContainsString('https://shop.example.com/app/', $screen['text']);
    }

    public function test_without_a_public_https_address_there_is_no_link_to_give(): void
    {
        config(['services.telegram.webhook_base_url' => 'http://localhost:8091']);
        $shop = $this->shop();

        $screen = $this->tap($shop, self::OWNER, 'admin:miniapplink');

        $this->assertStringContainsString('آدرس عمومی HTTPS ندارد', $screen['text']);
        $this->assertStringNotContainsString('<code>', $screen['text']);
    }

    public function test_a_customer_gets_no_link(): void
    {
        config(['services.telegram.webhook_base_url' => 'https://shop.example.com']);
        $shop = $this->shop();

        $screen = $this->tap($shop, self::CUSTOMER, 'admin:miniapplink');

        $this->assertTrue($screen === null || ! str_contains((string) ($screen['text'] ?? ''), '/app/'));
    }

    public function test_admin_search_finds_it_by_botfather(): void
    {
        $this->assertContains('admin:palette', array_column(AdminMap::search('botfather', fn () => true), 'cb'));
    }

    private function shop(): Tenant
    {
        $shop = Tenant::create([
            'slug' => 'shop'.random_int(100, 999), 'name' => 'Store', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::OWNER]],
        ]);
        foreach ([self::OWNER, self::CUSTOMER] as $id) {
            BotUser::create(['tenant_id' => $shop->id, 'telegram_id' => $id, 'first_name' => 'A']);
        }

        return $shop;
    }

    /** The screen the tap drew, decoded, or null when nothing was drawn. */
    private function tap(Tenant $tenant, int $from, string $data): ?array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => (string) random_int(1, 99999), 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => time(),
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], Update::class));

        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'editMessageText')) {
                return TelegramRequests::decode($r['request']);
            }
        }

        return null;
    }
}
