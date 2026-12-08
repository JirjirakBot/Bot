<?php

namespace Tests\Support;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;

/**
 * Drive the bot the way a person does — one tap or one message at a time through the real handlers,
 * global middleware included — and hold every request it makes to Telegram's own limits.
 *
 * Each dispatch runs a fresh fake bot through `BotHandlers::register()` and `preflight()` (which is
 * where Nutgram attaches the ban/flood/master-switch middleware; `processUpdate()` alone skips it),
 * with a random `update_id` so the per-update memo never answers a later tap from an earlier one.
 *
 * Every outgoing call is decoded and checked on the spot, so a walkthrough that merely clicks
 * through a screen also proves the screen could have been delivered:
 *
 *  • text ≤ 4096 and caption ≤ 1024, measured the way Telegram measures them — UTF-16 units of the
 *    text AFTER entity parsing — and never empty;
 *  • parse_mode HTML only with tags Telegram knows, balanced, and every `&` an entity — so a
 *    customer's «<b>&» name that reached the markup unescaped fails here, not at Telegram's 400;
 *  • a plain-text message carries no `&amp;`-style entity, which is what an e() without
 *    parse_mode looks like on the phone;
 *  • every inline button has a label and exactly one action, callback_data 1–64 BYTES, ≤ 100
 *    buttons and ≤ 8 per row;
 *  • an alert ≤ 200 characters;
 *  • no exception text, SQL or file path in anything a user reads.
 */
trait WalksBot
{
    /** @var list<array{method:string,params:array<string,mixed>}> the requests of the last dispatch */
    protected array $calls = [];

    /** @var list<array{method:string,params:array<string,mixed>}> every request this test made */
    protected array $allCalls = [];

    /** Run one update through the tenant's bot, middleware included, and check what it sent. */
    protected function dispatchUpdate(Tenant $tenant, array $payload): array
    {
        // A walkthrough taps faster than any thumb; the per-user flood cap (20 updates / 10 s) would
        // start dropping its updates silently partway through. It is not what is being walked.
        $from = $payload['callback_query']['from']['id'] ?? $payload['message']['from']['id'] ?? null;
        if ($from !== null) {
            Cache::forget("flood:{$tenant->id}:{$from}");
        }

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());

        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1, 2_000_000_000)] + $payload, Update::class));

        $calls = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (! isset($r['request'])) {
                continue;
            }
            $request = $r['request'];
            $method = basename($request->getUri()->getPath());
            $calls[] = ['method' => $method, 'params' => $this->decodeBody((string) $request->getBody(), $request->getHeaderLine('Content-Type'))];
        }

        foreach ($calls as $call) {
            $this->assertTelegramAccepts($call['method'], $call['params']);
        }

        $this->calls = $calls;
        array_push($this->allCalls, ...$calls);

        // WALK_DUMP=<file> collects every text and label drawn, for reading the copy by eye.
        if (($dump = getenv('WALK_DUMP')) !== false && $dump !== '') {
            foreach ($calls as $call) {
                $bits = [(string) ($call['params']['text'] ?? $call['params']['caption'] ?? '')];
                foreach ($this->buttons($call['params']) as $b) {
                    $bits[] = '[btn] '.($b['text'] ?? '');
                }
                file_put_contents($dump, static::class."\t".$call['method']."\t".implode("\n", $bits)."\n----\n", FILE_APPEND);
            }
        }

        return $calls;
    }

    protected function tap(Tenant $tenant, string $data, int $from, int $messageId = 1): array
    {
        return $this->dispatchUpdate($tenant, [
            'callback_query' => [
                'id' => (string) random_int(1, 999999), 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'U'],
                'message' => [
                    'message_id' => $messageId, 'date' => time(),
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => 999, 'is_bot' => true, 'first_name' => 'Bot'],
                    'text' => '…',
                ],
            ],
        ]);
    }

    /** @param list<array<string,mixed>> $entities e.g. a custom_emoji entity for a premium emoji */
    protected function say(Tenant $tenant, string $text, int $from, array $entities = []): array
    {
        return $this->dispatchUpdate($tenant, [
            'message' => array_filter([
                'message_id' => random_int(2, 999999), 'date' => time(),
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'U'],
                'text' => $text,
                'entities' => $entities ?: null,
            ], fn ($v) => $v !== null),
        ]);
    }

    /** «🔥 <rest>» with the 🔥 sent as a premium (custom) emoji. */
    protected function sayPremium(Tenant $tenant, string $rest, int $from, string $emojiId = '5368324170671202286'): array
    {
        return $this->say($tenant, '🔥 '.$rest, $from, [
            ['type' => 'custom_emoji', 'offset' => 0, 'length' => 2, 'custom_emoji_id' => $emojiId],
        ]);
    }

    /** ❌ لغو, and «بله، لغو کن» too when the bot asks first because answers would be lost. */
    protected function cancelWizard(Tenant $tenant, int $from): array
    {
        $this->tap($tenant, 'cancel', $from);
        if (in_array('cancelyes', $this->callbacks(), true)) {
            $this->tap($tenant, 'cancelyes', $from);
        }

        return $this->calls;
    }

    // ── reading what was sent ─────────────────────────────────────────

    /** The last message drawn (send or edit) in the last dispatch, or null. */
    protected function screen(): ?array
    {
        foreach (array_reverse($this->calls) as $call) {
            if (in_array($call['method'], ['sendMessage', 'editMessageText', 'sendPhoto', 'sendDocument', 'editMessageCaption'], true)) {
                return $call['params'];
            }
        }

        return null;
    }

    /** The visible text of the last screen (tags stripped for HTML). */
    protected function screenText(): string
    {
        $s = $this->screen();
        if ($s === null) {
            return '';
        }
        $raw = (string) ($s['text'] ?? $s['caption'] ?? '');

        return ($s['parse_mode'] ?? null) === 'HTML' ? html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5) : $raw;
    }

    /** Every alert/toast text of the last dispatch. */
    protected function alerts(): string
    {
        return implode("\n", array_map(
            fn ($c) => (string) ($c['params']['text'] ?? ''),
            array_filter($this->calls, fn ($c) => $c['method'] === 'answerCallbackQuery'),
        ));
    }

    /** Every text of the last dispatch — messages, captions and alerts. */
    protected function everything(): string
    {
        return implode("\n", array_map(
            fn ($c) => (string) ($c['params']['text'] ?? $c['params']['caption'] ?? ''),
            $this->calls,
        ));
    }

    /** @return list<array<string,mixed>> the inline buttons of the last screen, flattened */
    protected function buttons(?array $screen = null): array
    {
        $screen ??= $this->screen();
        $markup = $screen['reply_markup'] ?? null;
        if (! is_array($markup) || ! isset($markup['inline_keyboard'])) {
            return [];
        }

        return array_merge(...array_map('array_values', $markup['inline_keyboard'] ?: [[]]));
    }

    /** @return list<string> callback_data of the last screen's buttons */
    protected function callbacks(?array $screen = null): array
    {
        return array_values(array_filter(array_map(fn ($b) => $b['callback_data'] ?? null, $this->buttons($screen))));
    }

    protected function buttonLabelFor(string $callback): ?string
    {
        foreach ($this->buttons() as $b) {
            if (($b['callback_data'] ?? null) === $callback) {
                return (string) $b['text'];
            }
        }

        return null;
    }

    protected function assertButton(string $callback, string $message = ''): void
    {
        $this->assertContains($callback, $this->callbacks(), $message ?: "no «{$callback}» button on:\n".$this->screenText());
    }

    protected function assertButtonLike(string $regex, string $message = ''): string
    {
        foreach ($this->callbacks() as $cb) {
            if (preg_match($regex, $cb)) {
                return $cb;
            }
        }
        $this->fail($message ?: "no button matching {$regex} on:\n".$this->screenText()."\n".implode(' ', $this->callbacks()));
    }

    protected function assertArmed(BotUser $user, ?string $awaiting, string $message = ''): void
    {
        $this->assertSame($awaiting, $user->fresh()->meta['awaiting'] ?? null, $message);
    }

    /** A cancel left no wizard behind: nothing armed, no `*_wizard` bag. */
    protected function assertNoWizard(BotUser $user): void
    {
        $meta = $user->fresh()->meta ?? [];
        $this->assertNull($meta['awaiting'] ?? null, 'still armed: '.json_encode($meta['awaiting'] ?? null));
        foreach ($meta as $key => $value) {
            if (str_ends_with((string) $key, '_wizard')) {
                $this->assertEmpty($value, "«{$key}» survived: ".json_encode($value, JSON_UNESCAPED_UNICODE));
            }
        }
    }

    // ── the invariants ────────────────────────────────────────────────

    protected function assertTelegramAccepts(string $method, array $params): void
    {
        $where = $method.': '.mb_substr((string) ($params['text'] ?? $params['caption'] ?? ''), 0, 120);
        $html = ($params['parse_mode'] ?? null) === 'HTML';

        foreach (['text' => 4096, 'caption' => 1024] as $field => $limit) {
            if (! array_key_exists($field, $params) || $method === 'answerCallbackQuery') {
                continue;
            }
            $raw = (string) $params[$field];
            if ($html) {
                $this->assertValidTelegramHtml($raw, $where);
            } else {
                $this->assertDoesNotMatchRegularExpression('/&(amp|lt|gt|quot|#0?39);/', $raw, "escaped entity shown raw (e() without parse_mode HTML) in {$where}");
                $this->assertStringNotContainsString('<tg-emoji', $raw, "a premium-emoji tag shown raw in a plain-text {$where}");
            }
            $visible = $html ? html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5) : $raw;
            $units = intdiv(strlen(mb_convert_encoding($visible, 'UTF-16LE', 'UTF-8')), 2);
            $this->assertLessThanOrEqual($limit, $units, "{$field} is {$units} UTF-16 units (> {$limit}) in {$where}");
            if ($field === 'text' && in_array($method, ['sendMessage', 'editMessageText'], true)) {
                $this->assertNotSame('', trim($visible), "empty text in {$method}");
            }
            $this->assertNoLeak($visible, $where);
        }

        if ($method === 'answerCallbackQuery' && isset($params['text'])) {
            $this->assertLessThanOrEqual(200, mb_strlen((string) $params['text']), "alert over 200 chars: {$params['text']}");
            $this->assertNoLeak((string) $params['text'], 'alert');
        }

        $markup = $params['reply_markup'] ?? null;
        if (is_array($markup) && isset($markup['inline_keyboard'])) {
            $count = 0;
            foreach ($markup['inline_keyboard'] as $row) {
                $this->assertLessThanOrEqual(8, count($row), "a row of more than 8 buttons in {$where}");
                foreach ($row as $button) {
                    $count++;
                    $label = (string) ($button['text'] ?? '');
                    $this->assertNotSame('', trim($label), "a button with no label in {$where}");
                    $this->assertStringNotContainsString('<tg-emoji', $label, "a premium-emoji tag shown raw on a button in {$where}");
                    $this->assertNoLeak($label, 'button');
                    $actions = array_intersect(array_keys($button), ['callback_data', 'url', 'web_app', 'switch_inline_query', 'switch_inline_query_current_chat', 'copy_text', 'login_url', 'pay', 'callback_game', 'switch_inline_query_chosen_chat', 'disabled']);
                    $this->assertCount(1, $actions, "button «{$label}» must have exactly one action in {$where}");
                    if (isset($button['callback_data'])) {
                        $bytes = strlen((string) $button['callback_data']);
                        $this->assertGreaterThan(0, $bytes, "empty callback_data on «{$label}»");
                        $this->assertLessThanOrEqual(64, $bytes, "callback_data «{$button['callback_data']}» is {$bytes} bytes (> 64) in {$where}");
                    }
                    if (isset($button['url'])) {
                        $this->assertMatchesRegularExpression('#^(https?|tg)://\S+$#', (string) $button['url'], "bad url on «{$label}»");
                    }
                }
            }
            $this->assertLessThanOrEqual(100, $count, "more than 100 buttons in {$where}");
        }
    }

    /** Telegram's HTML subset: known tags, properly nested, every `&` an entity. */
    protected function assertValidTelegramHtml(string $html, string $where): void
    {
        $allowed = ['b', 'strong', 'i', 'em', 'u', 'ins', 's', 'strike', 'del', 'span', 'tg-spoiler', 'a', 'code', 'pre', 'blockquote', 'tg-emoji'];
        $this->assertDoesNotMatchRegularExpression('/&(?!(lt|gt|amp|quot|#\d+|#x[0-9a-fA-F]+);)/', $html, "a bare & in HTML {$where}");

        preg_match_all('/<(\/?)([a-zA-Z][a-zA-Z0-9-]*)([^>]*)>|</', $html, $m, PREG_SET_ORDER);
        $stack = [];
        foreach ($m as $tag) {
            if (! isset($tag[2])) {
                $this->fail("a bare «{$tag[0]}» in HTML {$where}");
            }
            $name = strtolower($tag[2]);
            $this->assertContains($name, $allowed, "unsupported tag <{$name}> in {$where}");
            if ($tag[1] === '/') {
                $this->assertNotEmpty($stack, "closing </{$name}> with nothing open in {$where}");
                $this->assertSame(array_pop($stack), $name, "mis-nested </{$name}> in {$where}");
            } else {
                $stack[] = $name;
            }
        }
        $this->assertSame([], $stack, 'unclosed tags '.implode(',', $stack)." in {$where}");
    }

    protected function assertNoLeak(string $text, string $where): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/SQLSTATE|Stack trace|\bException\b|Illuminate\\\\|App\\\\|vendor\/|\.php\b|Call to (undefined|a member)|Undefined (index|array key|variable|offset)|TypeError|must be of type/',
            $text,
            "internal error text leaked to a user in {$where}",
        );
    }

    private function decodeBody(string $body, string $contentType): array
    {
        if (str_contains($contentType, 'multipart/form-data')) {
            preg_match('/boundary=(.+)$/', $contentType, $b);
            $out = [];
            foreach (explode('--'.($b[1] ?? ''), $body) as $part) {
                if (preg_match('/name="([^"]+)"(?:; filename="([^"]*)")?.*?\r\n\r\n(.*)\r\n$/s', $part, $p)) {
                    $out[$p[1]] = $p[2] !== '' ? ['filename' => $p[2], 'contents' => $p[3]] : $p[3];
                }
            }
            $params = $out;
        } else {
            $params = json_decode($body, true);
            if (! is_array($params)) {
                parse_str($body, $params);
            }
        }
        if (isset($params['reply_markup']) && is_string($params['reply_markup'])) {
            $params['reply_markup'] = json_decode($params['reply_markup'], true);
        }

        return $params;
    }
}
