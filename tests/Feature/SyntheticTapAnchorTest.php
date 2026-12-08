<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\SyntheticTap;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Telegram\Types\Keyboard\KeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * What happens to the «⏳ …» anchor when the screen answers with a NEW message beside it.
 *
 * Without a bottom keyboard on it, the anchor has nothing left to say and is deleted. WITH one it
 * stays: a reply keyboard only arrives on a message the bot sends, the anchor is that message
 * (ReplyNav), and deleting it would take the customer's bottom menu with it.
 */
class SyntheticTapAnchorTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 5151;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'sta'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:STA', 'bot_username' => 'stabot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [1]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);
    }

    /** @return list<array{method:string, body:array}> */
    private function open(bool $withKeyboard): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        // A screen that answers beside the anchor, never on it.
        $bot->onCallbackQueryData('zzbeside', fn (Nutgram $bot) => $bot->sendMessage(text: 'beside'));
        $bot->onCommand('zzopen', fn (Nutgram $bot) => SyntheticTap::open(
            $bot,
            'zzbeside',
            keyboard: $withKeyboard ? ReplyKeyboardMarkup::make(resize_keyboard: true)->addRow(KeyboardButton::make('🛒 خرید')) : null,
        ));

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'message' => [
            'message_id' => 9, 'date' => time(), 'text' => '/zzopen',
            'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => 7]],
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
        ]], Update::class));

        $calls = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $calls[] = ['method' => basename((string) $r['request']->getUri()), 'body' => TelegramRequests::decode($r['request']) ?: []];
            }
        }

        return $calls;
    }

    public function test_a_bare_anchor_goes_when_the_screen_answers_beside_it(): void
    {
        $calls = $this->open(false);

        $this->assertNotEmpty(array_filter($calls, fn ($c) => $c['method'] === 'sendMessage' && ($c['body']['text'] ?? '') === 'beside'), 'the screen answered');
        $this->assertNotEmpty(array_filter($calls, fn ($c) => $c['method'] === 'deleteMessage'), 'the bare «⏳ …» is removed');
    }

    public function test_an_anchor_carrying_the_bottom_menu_is_never_deleted(): void
    {
        $calls = $this->open(true);

        $this->assertNotEmpty(array_filter($calls, fn ($c) => $c['method'] === 'sendMessage' && ($c['body']['text'] ?? '') === 'beside'), 'the screen answered');
        $this->assertEmpty(array_filter($calls, fn ($c) => $c['method'] === 'deleteMessage'), 'deleting it would take the reply keyboard with it');
    }
}
