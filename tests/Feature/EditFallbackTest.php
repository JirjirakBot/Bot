<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Kernel\EditFallback;
use App\Models\BotUser;
use App\Models\Tenant;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A button older than two days must still do something when tapped.
 *
 * Telegram allows `editMessageText` for 48 hours. Every screen in this bot is drawn that way, and the
 * buttons stay in the chat for ever — so after two days the same tap comes back «message can't be
 * edited», the callback is answered, and the screen simply does not change. Nothing in the product
 * told anybody why; it read as the bot ignoring them.
 */
class EditFallbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        EditFallback::flush();
    }

    protected function tearDown(): void
    {
        EditFallback::flush();
        parent::tearDown();
    }

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'edit', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:EDIT', 'bot_username' => 'editbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function refuseEdit(Nutgram $fake): void
    {
        $handler = (new ReflectionProperty($fake::class, 'mockHandler'))->getValue($fake);
        assert($handler instanceof MockHandler);
        $handler->append(new Response(400, [], json_encode([
            'ok' => false, 'error_code' => 400, 'description' => "Bad Request: message can't be edited",
        ])));
    }

    /** @return list<array{path:string, body:string}> */
    private function calls(Nutgram $fake): array
    {
        $out = [];
        foreach ($fake->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out[] = ['path' => $r['request']->getUri()->getPath(), 'body' => TelegramRequests::raw($r['request'])];
            }
        }

        return $out;
    }

    public function test_a_screen_that_cannot_be_edited_is_sent_as_a_new_message(): void
    {
        $this->shop();
        $fake = Nutgram::fake();
        BotFactory::normalizeOutgoing($fake);
        $this->refuseEdit($fake);

        $fake->editMessageText(
            text: '🛒 پلن را انتخاب کنید',
            chat_id: 900,
            message_id: 5,
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('۱۰ گیگ', callback_data: 'plan:1'),
            ),
        );

        $calls = $this->calls($fake);
        $this->assertStringContainsString('editMessageText', $calls[0]['path']);
        $this->assertArrayHasKey(1, $calls, 'the refused edit has to be followed by something');
        $this->assertStringContainsString('sendMessage', $calls[1]['path']);
        $this->assertStringContainsString('پلن را انتخاب کنید', $calls[1]['body'], 'the same screen, not an apology');
        $this->assertStringContainsString('plan:1', $calls[1]['body'], 'and its buttons, or the screen is a dead end');
        $this->assertStringContainsString('"chat_id":900', $calls[1]['body']);
    }

    /** The interception is scoped to the refusal: any other API error still reaches the caller. */
    public function test_an_unrelated_api_error_still_throws(): void
    {
        $this->shop();
        $fake = Nutgram::fake();
        BotFactory::normalizeOutgoing($fake);

        $handler = (new ReflectionProperty($fake::class, 'mockHandler'))->getValue($fake);
        assert($handler instanceof MockHandler);
        $handler->append(new Response(403, [], json_encode([
            'ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user',
        ])));

        $this->expectExceptionMessage('Forbidden: bot was blocked by the user');
        $fake->sendMessage(text: 'سلام', chat_id: 900);
    }

    /**
     * A channel post that cannot be edited is left alone.
     *
     * Re-sending it would publish the shop's announcement a second time to every subscriber — a
     * worse failure than the one this recovery exists to fix. Channel and group ids are negative;
     * a private chat is a positive user id, which is the whole test.
     */
    public function test_a_channel_post_is_never_re_sent(): void
    {
        $this->shop();
        $fake = Nutgram::fake();
        BotFactory::normalizeOutgoing($fake);
        $this->refuseEdit($fake);

        $fake->editMessageText(text: '📣 اطلاعیه', chat_id: -1001234567890, message_id: 9);

        $this->assertCount(1, $this->calls($fake), 'the refused edit is the only call');
    }

    /** «message is not modified» is a no-op, and must not be reported as a failure or re-sent. */
    public function test_an_unmodified_screen_is_neither_reported_nor_resent(): void
    {
        $this->shop();
        $fake = Nutgram::fake();
        BotFactory::normalizeOutgoing($fake);

        $handler = (new ReflectionProperty($fake::class, 'mockHandler'))->getValue($fake);
        assert($handler instanceof MockHandler);
        $handler->append(new Response(400, [], json_encode([
            'ok' => false, 'error_code' => 400, 'description' => EditFallback::NOT_MODIFIED,
        ])));

        $fake->editMessageText(text: 'همان متن', chat_id: 900, message_id: 5);

        $this->assertCount(1, $this->calls($fake), 'nothing to draw that is not already on screen');
    }
}
