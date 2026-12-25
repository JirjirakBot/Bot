<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\MiniApp;
use App\Support\ReplyMenu;
use App\Support\WelcomePhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Screens opened from the shop's notification group.
 *
 * Telegram refuses a whole message that carries a mini-app button outside a private chat
 * (BUTTON_TYPE_INVALID), so «🔙 منوی اصلی» tapped in the group answered nothing at all.
 */
class GroupMainMenuTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const GROUP = -1001234567890;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.webhook_base_url' => 'https://bot.example.com']);
        $this->tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN],
                // The button ships off.
                'main_menu_layout' => ['rows' => [['buy'], ['miniapp']], 'styles' => [], 'hidden' => []]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $this->assertNotNull(MiniApp::url($this->tenant), 'the shop must offer the mini app for this to prove anything');
    }

    /** @return list<array{method: string, body: string}> */
    private function tap(string $data, int $chat): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        (new ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);

        $from = ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'];
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data, 'from' => $from,
            'message' => [
                'message_id' => 77, 'date' => 1000, 'text' => 'notification',
                'chat' => ['id' => $chat, 'type' => $chat > 0 ? 'private' : 'supergroup'], 'from' => $from,
            ],
        ]]));

        $calls = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $calls[] = ['method' => basename($r['request']->getUri()->getPath()), 'body' => urldecode(TelegramRequests::raw($r['request']))];
            }
        }

        return $calls;
    }

    private function body(array $calls, string $method): string
    {
        $bodies = array_column(array_filter($calls, fn (array $c) => $c['method'] === $method), 'body');
        $this->assertNotSame([], $bodies, "no {$method} call");

        return implode("\n", $bodies);
    }

    /** @return array<string, array{string}> */
    public static function doors(): array
    {
        return ['the button' => ['menu:main'], 'the back trail' => ['bk:menu:main']];
    }

    #[DataProvider('doors')]
    public function test_the_main_menu_opens_in_a_group_without_the_mini_app_button(string $data): void
    {
        $body = $this->body($this->tap($data, self::GROUP), 'editMessageText');

        $this->assertStringNotContainsString('web_app', $body);
        $this->assertStringContainsString('menu:buy', $body);
        $this->assertStringContainsString('admin:menu', $body);
    }

    public function test_the_menu_under_a_welcome_picture_opens_in_a_group_too(): void
    {
        WelcomePhoto::put($this->tenant, 'PHOTO');

        $body = $this->body($this->tap('menu:main', self::GROUP), 'sendPhoto');

        $this->assertStringNotContainsString('web_app', $body);
        $this->assertStringContainsString('menu:buy', $body);
    }

    public function test_a_private_chat_keeps_the_mini_app_button(): void
    {
        $this->assertStringContainsString('web_app', $this->body($this->tap('menu:main', self::ADMIN), 'editMessageText'));
    }

    public function test_the_menu_editor_opens_in_a_group(): void
    {
        $this->assertStringContainsString('web_app', $this->body($this->tap('admin:menulayout', self::ADMIN), 'editMessageText'));

        $this->assertStringNotContainsString('web_app', $this->body($this->tap('admin:menulayout', self::GROUP), 'editMessageText'));
    }

    /** The bottom keyboard would appear for every member, and stamp the admin as already having it. */
    public function test_the_bottom_keyboard_is_not_installed_in_a_group(): void
    {
        ReplyMenu::setEnabled($this->tenant, true);

        $this->assertNotContains('sendMessage', array_column($this->tap('menu:main', self::GROUP), 'method'));
        $this->assertStringContainsString('منوی سریع فعال شد', $this->body($this->tap('menu:main', self::ADMIN), 'sendMessage'));
    }
}
