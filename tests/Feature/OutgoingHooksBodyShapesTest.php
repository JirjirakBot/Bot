<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Kernel\EditFallback;
use App\Bot\Kernel\OutgoingRequest;
use App\Bot\Kernel\ReplyMirror;
use App\Bot\Kernel\SyntheticTap;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The three request hooks that read Nutgram's outgoing body — ReplyMirror, SyntheticTap, EditFallback —
 * on BOTH shapes it can arrive in.
 *
 * Nutgram 4.50.3 moved editMessageText from a JSON body (`['json' => fields]`) to multipart
 * (`['multipart' => [['name' => …, 'contents' => …]]]`, reply_markup JSON-encoded inside it). Hooks that
 * read only `json` went quiet without an error: a refused edit was never re-sent, a notification
 * button's alert never reached its anchor, and the bottom keyboard stopped removing the buttons it
 * duplicates. Each test here runs the same scenario through both shapes.
 */
class OutgoingHooksBodyShapesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        EditFallback::flush();
    }

    protected function tearDown(): void
    {
        EditFallback::flush();
        $this->resetTap();
        parent::tearDown();
    }

    private function keyboardArray(): array
    {
        return ['inline_keyboard' => [
            [['text' => '💰 کیف پول', 'callback_data' => 'menu:wallet']],
            [['text' => '🛒 خرید', 'callback_data' => 'menu:buy'], ['text' => '🔗 لینک', 'url' => 'https://example.test']],
            [['text' => '🏠 منوی اصلی', 'callback_data' => 'menu:main']],
        ]];
    }

    private function markupObject(): InlineKeyboardMarkup
    {
        $m = InlineKeyboardMarkup::make();
        $m->addRow(InlineKeyboardButton::make('💰 کیف پول', callback_data: 'menu:wallet'));
        $m->addRow(InlineKeyboardButton::make('🛒 خرید', callback_data: 'menu:buy'), InlineKeyboardButton::make('🔗 لینک', url: 'https://example.test'));
        $m->addRow(InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:main'));

        return $m;
    }

    /** @return array<string, array{0:string}> */
    public static function shapes(): array
    {
        return ['json' => ['json'], 'multipart' => ['multipart']];
    }

    /** An editMessageText request in the given shape, as the hooks receive it. */
    private function edit(string $shape, array $extra = []): array
    {
        $fields = ['chat_id' => 7, 'message_id' => 3, 'text' => 'سلام', ...$extra];

        if ($shape === 'json') {
            $fields['reply_markup'] ??= $this->markupObject();

            return ['json' => $fields];
        }

        $fields['reply_markup'] ??= json_encode($this->keyboardArray());
        $parts = [];
        foreach ($fields as $name => $contents) {
            $parts[] = ['name' => $name, 'contents' => is_array($contents) ? json_encode($contents) : $contents];
        }

        return ['multipart' => $parts];
    }

    /** The callback_data left in a request's keyboard, whatever shape it is in. */
    private function callbacks(array $request): array
    {
        $markup = OutgoingRequest::fields($request)['reply_markup'] ?? null;
        if ($markup instanceof InlineKeyboardMarkup) {
            $markup = json_decode(json_encode($markup), true);
        }
        $out = [];
        foreach ($markup['inline_keyboard'] ?? [] as $row) {
            foreach ($row as $button) {
                $out[] = $button['callback_data'] ?? $button['url'];
            }
        }

        return $out;
    }

    // ── the shared reader ───────────────────────────────────────────────────────

    #[DataProvider('shapes')]
    public function test_fields_reads_both_shapes_alike(string $shape): void
    {
        $fields = OutgoingRequest::fields($this->edit($shape));

        $this->assertSame(7, (int) $fields['chat_id']);
        $this->assertSame('سلام', $fields['text']);
        $markup = $fields['reply_markup'];
        $this->assertSame(
            ['menu:wallet', 'menu:buy', 'https://example.test', 'menu:main'],
            $this->callbacks($this->edit($shape)),
        );
        $this->assertNotNull($markup);
    }

    public function test_with_fields_never_touches_a_file_part(): void
    {
        $file = fopen('php://memory', 'r');
        $request = ['multipart' => [
            ['name' => 'chat_id', 'contents' => 7],
            ['name' => 'photo', 'contents' => $file, 'filename' => 'a.jpg'],
            ['name' => 'caption', 'contents' => 'x'],
        ]];

        $out = OutgoingRequest::withFields($request, ['chat_id' => 7, 'caption' => 'y', 'parse_mode' => 'HTML']);

        $this->assertSame($file, $out['multipart'][1]['contents']);
        $this->assertSame('a.jpg', $out['multipart'][1]['filename']);
        $this->assertSame('y', $out['multipart'][2]['contents']);
        $this->assertSame(['name' => 'parse_mode', 'contents' => 'HTML'], $out['multipart'][3]);
        $this->assertArrayNotHasKey('photo', OutgoingRequest::fields($request));
    }

    // ── ReplyMirror ─────────────────────────────────────────────────────────────

    #[DataProvider('shapes')]
    public function test_reply_mirror_drops_the_covered_buttons_on_both_shapes(string $shape): void
    {
        $out = ReplyMirror::during(['menu:wallet', 'menu:buy'], 7, fn () => ReplyMirror::normalizeRequest($this->edit($shape)));

        $this->assertSame(['https://example.test', 'menu:main'], $this->callbacks($out));
        $this->assertSame('سلام', OutgoingRequest::fields($out)['text'], 'the rest of the request is untouched');
    }

    #[DataProvider('shapes')]
    public function test_reply_mirror_leaves_another_chat_alone(string $shape): void
    {
        $request = $this->edit($shape, ['chat_id' => 99]);

        $out = ReplyMirror::during(['menu:wallet'], 7, fn () => ReplyMirror::normalizeRequest($request));

        $this->assertSame($request, $out);
    }

    #[DataProvider('shapes')]
    public function test_reply_mirror_drops_an_emptied_keyboard_instead_of_sending_it(string $shape): void
    {
        $only = ['inline_keyboard' => [[['text' => 'w', 'callback_data' => 'menu:wallet']]]];
        $request = $shape === 'json'
            ? ['json' => ['chat_id' => 7, 'text' => 't', 'reply_markup' => InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('w', callback_data: 'menu:wallet'))]]
            : ['multipart' => [['name' => 'chat_id', 'contents' => 7], ['name' => 'text', 'contents' => 't'], ['name' => 'reply_markup', 'contents' => json_encode($only)]]];

        $out = ReplyMirror::during(['menu:wallet'], 7, fn () => ReplyMirror::normalizeRequest($request));

        $this->assertArrayNotHasKey('reply_markup', OutgoingRequest::fields($out));
        $this->assertSame('t', OutgoingRequest::fields($out)['text']);
    }

    public function test_the_multipart_keyboard_stays_a_json_string_for_telegram(): void
    {
        $out = ReplyMirror::during(['menu:wallet'], 7, fn () => ReplyMirror::normalizeRequest($this->edit('multipart')));

        $contents = collect($out['multipart'])->firstWhere('name', 'reply_markup')['contents'];
        $this->assertIsString($contents);
        $this->assertSame('menu:buy', json_decode($contents, true)['inline_keyboard'][0][0]['callback_data']);
    }

    // ── SyntheticTap ────────────────────────────────────────────────────────────

    private function armTap(): void
    {
        (new ReflectionProperty(SyntheticTap::class, 'anchor'))->setValue(null, ['chat' => 7, 'message' => 3]);
    }

    private function resetTap(): void
    {
        (new ReflectionProperty(SyntheticTap::class, 'anchor'))->setValue(null, null);
        (new ReflectionProperty(SyntheticTap::class, 'produced'))->setValue(null, false);
        (new ReflectionProperty(SyntheticTap::class, 'alert'))->setValue(null, null);
    }

    private function tapState(): array
    {
        return [
            'produced' => (new ReflectionProperty(SyntheticTap::class, 'produced'))->getValue(),
            'alert' => (new ReflectionProperty(SyntheticTap::class, 'alert'))->getValue(),
        ];
    }

    #[DataProvider('shapes')]
    public function test_synthetic_tap_sees_the_screen_draw_on_both_shapes(string $shape): void
    {
        $this->armTap();

        $request = $this->edit($shape);
        $returned = SyntheticTap::watch($request, 'editMessageText');

        $this->assertTrue($this->tapState()['produced']);
        $this->assertSame($request, $returned, 'watching never alters the request');
    }

    #[DataProvider('shapes')]
    public function test_synthetic_tap_catches_the_refused_alert_on_both_shapes(string $shape): void
    {
        $this->armTap();
        $fields = ['callback_query_id' => SyntheticTap::SENTINEL, 'text' => 'حجم نامحدود است', 'show_alert' => 1];
        $request = $shape === 'json'
            ? ['json' => $fields]
            : ['multipart' => array_map(fn ($k, $v) => ['name' => $k, 'contents' => $v], array_keys($fields), $fields)];

        SyntheticTap::watch($request, 'answerCallbackQuery');

        $state = $this->tapState();
        $this->assertSame('حجم نامحدود است', $state['alert']);
        $this->assertFalse($state['produced'], 'an alert is not a drawn screen');
    }

    #[DataProvider('shapes')]
    public function test_synthetic_tap_ignores_a_real_query_answered_mid_tap(string $shape): void
    {
        $this->armTap();
        $request = $shape === 'json'
            ? ['json' => ['callback_query_id' => 'real', 'text' => 'x']]
            : ['multipart' => [['name' => 'callback_query_id', 'contents' => 'real'], ['name' => 'text', 'contents' => 'x']]];

        SyntheticTap::watch($request, 'answerCallbackQuery');

        $this->assertNull($this->tapState()['alert']);
    }

    // ── EditFallback ────────────────────────────────────────────────────────────

    #[DataProvider('shapes')]
    public function test_edit_fallback_remembers_and_resends_both_shapes_as_a_valid_send_message(string $shape): void
    {
        $fake = Nutgram::fake();
        EditFallback::remember($this->edit($shape, ['parse_mode' => 'HTML']), 'editMessageText');

        EditFallback::resend($fake);

        $sent = TelegramRequests::decodeOf($fake->getRequestHistory()[0]);
        $this->assertStringContainsString('sendMessage', $fake->getRequestHistory()[0]['request']->getUri()->getPath());
        $this->assertSame(7, (int) $sent['chat_id']);
        $this->assertSame('سلام', $sent['text']);
        $this->assertSame('HTML', $sent['parse_mode']);
        $this->assertSame('menu:wallet', $sent['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->assertSame('https://example.test', $sent['reply_markup']['inline_keyboard'][1][1]['url']);
    }

    /** The real thing: nutgram's own editMessageText, refused, comes back as a new message. */
    public function test_a_refused_real_edit_is_resent_whatever_shape_nutgram_sends(): void
    {
        $fake = Nutgram::fake();
        BotFactory::normalizeOutgoing($fake);
        $handler = (new ReflectionProperty($fake::class, 'mockHandler'))->getValue($fake);
        assert($handler instanceof MockHandler);
        $handler->append(new Response(400, [], json_encode([
            'ok' => false, 'error_code' => 400, 'description' => "Bad Request: message can't be edited",
        ])));

        $fake->editMessageText(text: 'صفحه', chat_id: 7, message_id: 3, reply_markup: $this->markupObject());

        $history = $fake->getRequestHistory();
        $this->assertCount(2, $history);
        $this->assertStringContainsString('sendMessage', $history[1]['request']->getUri()->getPath());
        $this->assertSame('menu:buy', TelegramRequests::decodeOf($history[1])['reply_markup']['inline_keyboard'][1][0]['callback_data']);
    }

    public function test_edit_fallback_ignores_a_request_in_neither_shape(): void
    {
        $fake = Nutgram::fake();
        EditFallback::remember(['query' => ['x' => 1]], 'editMessageText');

        EditFallback::resend($fake);

        $this->assertCount(0, $fake->getRequestHistory());
    }
}
