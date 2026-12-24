<?php

namespace App\Bot\Kernel;

use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use SergiX44\Hydrator\Hydrator;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «🔙» returns to the screen the tap came from.
 *
 * Every screen draws its back button to one fixed parent, chosen where the screen is written. That is
 * right only while the screen is reached from that parent. The feature board, the admin search, a
 * ticket's customer card, a list's detail page and a setting reached from a hub all open screens
 * from somewhere else, and the fixed back then left the path: the seller went from page 2 of
 * «🧩 مدیریت قابلیت‌ها» into a setting, tapped «🔙» and landed in «امکانات و تحویل», and from
 * there in the admin root — far from where they were.
 *
 * The trail is the record of the screens one chat walked through, kept beside the bot rather than in
 * every screen. As a screen is drawn (an outgoing request, via BotFactory's normalizer), its fixed
 * back target is compared with the screen it was opened from. When they differ, its «🔙» becomes
 * `bk:<fixed target>`, and tapping it goes back one step on the trail:
 *
 *  - to a screen the bot is known to draw without side effects (a fixed back target or a page of a
 *    list, learned from the keyboards themselves), by opening it afresh, so what it shows is current;
 *  - to any other screen by drawing again what it showed, because the tap that opened it may have
 *    done something (saved, toggled, sent) and must never run twice from a «🔙»;
 *  - with no trail (expired, an old message) to the fixed target, exactly as before.
 *
 * Only buttons whose label starts with «🔙» are back buttons. «↩️ بازگشت به پیش‌فرض» and
 * «♻️ بازگشت وجه» are actions, and they are never touched.
 */
final class BackTrail
{
    /** Callback prefix of a rewritten back button; the rest is the screen's own fixed target. */
    public const PREFIX = 'bk:';

    private const LABEL = '🔙 بازگشت';

    private const MAX_FRAMES = 12;

    private const TTL_SECONDS = 6 * 3600;

    private const SCREENS_KEY = 'backtrail:screens:v1';

    /** Roots every bot has, known before any keyboard taught them. */
    private const SEED = ['admin:menu', 'menu:main'];

    /**
     * The roots. A «🔙» to one is rerouted like any other — «کیف پول» opened from «حساب کاربری»
     * names the main menu, and that is exactly the jump out of the path this class exists to
     * stop. The «home» chosen on purpose, after a purchase or a deletion, is kept by COMMIT.
     */
    private const HOME = ['admin:menu', 'menu:main'];

    /**
     * Taps that finish something — pay, buy, confirm, delete, send. The screen after one keeps its
     * own back: returning to the invoice that was just paid, or the item just deleted, is the
     * opposite of what «🔙» should do there.
     */
    private const COMMIT = '/(del|remove|drop|wipe|purge|pay|buy|ok$|:ok|ok:|yes|confirm|approve|rej|send|go$|:go|go:|done|finish|submit|apply|cancel|close|ban|zero|refund|claim)/i';

    /**
     * Backs that take a WIZARD one step back (or return to the draft being written): their handler moves
     * the conversation as well as the screen. Sent along the trail, the old question was drawn while the
     * conversation stayed on the later one, and the next answer landed in the wrong field.
     */
    private const STEP_BACK = '/^(wizback|rappprev|sgback:.+|buyqtyback:.+|sfback:.+|bcpreview|cppreview|polldraft)$/';

    /** @var array<string, true>|null normalised callbacks known to open a screen and nothing more */
    private static ?array $screens = null;

    /** The trail key waiting for the id of a message just sent, set by a send, read by afterResponse(). */
    private static ?string $awaitingSend = null;

    /**
     * The update whose tap has already redrawn its own message. A message the same tap sends after
     * that — the link of «🔗 لینک اتصال» beside the screen it just drew — is not the screen, and
     * must not take the trail from it.
     */
    private static ?int $redrawnBy = null;

    /**
     * Read and, when the screen was opened from somewhere its back button does not go, rewrite one
     * outgoing request. Never throws: a failure here sends the request untouched.
     */
    public static function normalizeRequest(array $request, string $endpoint, Nutgram $bot, ?Tenant $tenant): array
    {
        try {
            return self::handle($request, $endpoint, $bot, $tenant);
        } catch (Throwable $e) {
            report($e);

            return $request;
        }
    }

    /** The id of a message the bot just sent, for the trail of the chat it went to. */
    public static function afterResponse(mixed $json): mixed
    {
        $awaiting = self::$awaitingSend;
        self::$awaitingSend = null;
        if ($awaiting === null) {
            return $json;
        }

        try {
            $id = is_object($json) ? ($json->result->message_id ?? null) : null;
            if (! is_numeric($id)) {
                return $json;   // not a message: the send failed, and the trail keeps «any message»
            }
            $trail = Cache::get($awaiting);
            if (is_array($trail)) {
                $trail['msg'] = (int) $id;
                Cache::put($awaiting, $trail, self::TTL_SECONDS);
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $json;
    }

    /**
     * The tap on a rewritten «🔙»: one step back on the trail, or the fixed target without one.
     *
     * @param  string  $fallback  the screen's own fixed back target
     */
    public static function goBack(Nutgram $bot, ?Tenant $tenant, string $fallback): void
    {
        $chat = $bot->chatId();
        $message = $bot->callbackQuery()?->message?->message_id;
        $key = self::key($tenant, $chat);
        if (preg_match(self::STEP_BACK, $fallback) === 1) {
            // A step prompt drawn before step backs were left alone: its own handler still knows the way.
            if ($key !== null) {
                Cache::forget($key);
            }
            self::replay($bot, $fallback);

            return;
        }
        $trail = $key !== null ? Cache::get($key) : null;

        $frames = is_array($trail) ? ($trail['frames'] ?? []) : [];
        $fresh = is_array($trail) && ($trail['msg'] === null || $message === null || (int) $trail['msg'] === (int) $message);

        if (! $fresh || count($frames) < 2) {
            if ($key !== null) {
                Cache::forget($key);
            }
            self::replay($bot, $fallback);

            return;
        }

        array_pop($frames);
        $previous = $frames[count($frames) - 1];
        $trail['frames'] = $frames;
        Cache::put($key, $trail, self::TTL_SECONDS);

        $entry = $previous['entry'] ?? null;
        if (is_string($entry) && self::isScreen($entry)) {
            self::replay($bot, $entry);

            return;
        }

        if (is_array($previous['render'] ?? null) && $message !== null && self::restore($bot, (int) $chat, (int) $message, $previous['render'])) {
            try {
                $bot->answerCallbackQuery();
            } catch (Throwable) {
            }

            return;
        }

        // Nothing to draw it from: the fixed target, as before the trail existed.
        Cache::forget($key);
        self::replay($bot, $fallback);
    }

    private static function handle(array $request, string $endpoint, Nutgram $bot, ?Tenant $tenant): array
    {
        $fields = OutgoingRequest::fields($request);
        if ($fields === null) {
            return $request;
        }
        $grid = self::grid($fields['reply_markup'] ?? null);
        if ($grid === null) {
            return $request;   // no inline keyboard: nothing to learn, nothing to rewrite
        }

        self::learn($grid);

        $update = $bot->update();
        $chat = $update?->getChat()?->id;
        if ($update === null || $chat === null || (string) ($fields['chat_id'] ?? $chat) !== (string) $chat) {
            return $request;   // outside an update, or a message to somebody else (an admin notice)
        }
        $key = self::key($tenant, $chat);
        if ($key === null) {
            return $request;
        }

        $editing = str_starts_with($endpoint, 'editMessage') || str_contains($endpoint, '/editMessage');
        $back = self::fixedBack($grid);
        $tap = $update->callback_query?->data;

        if (! is_string($tap)) {
            // Typed text, a command or the bottom keyboard: a new walk starts at this screen.
            $trail = ['msg' => null, 'frames' => [self::frame(null, $back, false, $fields, $editing)]];
            self::save($key, $trail, $editing ? ($fields['message_id'] ?? null) : null, $editing);

            return $request;
        }

        if (str_starts_with($tap, self::PREFIX)) {
            return $request;   // goBack() drew it from the trail; its buttons are already final
        }

        $tapped = $update->callback_query?->message?->message_id;
        $updateId = is_int($update->update_id ?? null) ? $update->update_id : null;
        if (! $editing && $updateId !== null && self::$redrawnBy === $updateId) {
            return $request;   // a message sent beside the screen this tap already drew
        }
        if ($editing && $updateId !== null && $tapped !== null && (int) ($fields['message_id'] ?? $tapped) === (int) $tapped) {
            self::$redrawnBy = $updateId;
        }
        $trail = Cache::get($key);
        if (! is_array($trail) || ($trail['msg'] !== null && $tapped !== null && (int) $trail['msg'] !== (int) $tapped)) {
            $trail = ['msg' => null, 'frames' => []];   // a button on an older message: start over from here
        }
        $frames = $trail['frames'];
        $top = $frames === [] ? null : $frames[count($frames) - 1];

        // A tap that goes up the path — the screen's own fixed «🔙», or a button to a screen already
        // on the trail — is a step back, not a screen opened from the one it leaves. Pushed as new,
        // VPN reached by «🔙 VPN» from the panels got a back to the panels, and the two kept swapping.
        $earlier = null;
        if ($top !== null && (self::isScreen($tap) || $tap === $top['back'])) {
            for ($i = count($frames) - 2; $i >= 0; $i--) {
                if ($frames[$i]['entry'] === $tap) {
                    $earlier = $i;
                    break;
                }
            }
        }

        if ($earlier !== null) {
            $frames = array_slice($frames, 0, $earlier + 1);
            $frames[$earlier] = self::frame($tap, $back, $frames[$earlier]['jump'], $fields, $editing);
        } elseif ($top !== null && $back !== $top['back'] && $tap === $top['back']) {
            // Its fixed parent, which the trail never saw (the walk began below it): a fresh walk from there.
            $frames = [self::frame($tap, $back, false, $fields, $editing)];
        } elseif ($top !== null && $tap === $top['entry']) {
            // The same screen drawn again (a refresh, or the screen a «🔙» returned to).
            $frames[count($frames) - 1] = self::frame($tap, $back, $top['jump'], $fields, $editing);
        } elseif ($top !== null && $back !== null && $back === $top['back'] && (self::sameScreen($top['shape'] ?? [], self::shapeOf($grid)) || self::turnsPage($top, $tap))) {
            // A page, a filter or an action drawn on the same level: the same place in the trail. Its
            // tap becomes the way back to it only when it opens screens and nothing more.
            $entry = self::isScreen($tap) ? $tap : $top['entry'];
            $frames[count($frames) - 1] = self::frame($entry, $back, $top['jump'], $fields, $editing);
        } elseif ($top === null) {
            $frames = [self::frame($tap, $back, false, $fields, $editing)];
        } else {
            // A screen further in. When its own back goes to the screen it was opened from, that back
            // is right as it is; anywhere else, it is sent back along the trail instead.
            $jump = $back !== null
                && preg_match(self::STEP_BACK, $back) !== 1
                && self::returnable($top)
                && $back !== $top['entry']
                // Another page of the list it was opened from («helppg:3» under «helppg:9»): the
                // screen's own back already names that list, and the page it computes is its own.
                && ($top['entry'] === null || self::shape($back) !== self::shape($top['entry']))
                // A tap known to open a screen is never a commit, whatever its name holds:
                // «admin:abandoned» has «done» in it and «admin:payments» has «pay».
                && (self::isScreen($tap) || preg_match(self::COMMIT, $tap) !== 1);
            $frames[] = self::frame($tap, $back, $jump, $fields, $editing);
            if (count($frames) > self::MAX_FRAMES) {
                $frames = array_slice($frames, -self::MAX_FRAMES);
            }
        }

        $current = $frames[count($frames) - 1];
        if ($current['jump'] && $back !== null) {
            $rewritten = self::rewrite($bot, $fields['reply_markup'], $back);
            if ($rewritten !== null) {
                $fields['reply_markup'] = $rewritten;
                $request = OutgoingRequest::withFields($request, $fields);
                $frames[count($frames) - 1]['render'] = self::renderOf($fields, $editing);
            }
        }

        $trail['frames'] = $frames;
        self::save($key, $trail, $editing ? ($fields['message_id'] ?? $tapped) : null, $editing);

        return $request;
    }

    /**
     * Whether «🔙» may lead back to this step: a place, not a receipt.
     *
     * A tapped step may, unless the tap was a commit — the «✅ پرداخت شد» after a payment is not
     * where «🔙» from the service it shows should land. A typed one (a command, a search, the
     * answer to a question) has no tap to run again and is drawn from what it showed, so only when
     * its own back is home, like the admin search's results; «✅ ذخیره شد» under a setting names
     * its setting, and stays out.
     */
    private static function returnable(array $frame): bool
    {
        $entry = $frame['entry'];
        if ($entry !== null) {
            return self::isScreen($entry) || preg_match(self::COMMIT, $entry) !== 1;
        }

        return in_array($frame['back'], self::HOME, true) && is_array($frame['render'] ?? null);
    }

    /** @return array{entry: ?string, back: ?string, jump: bool, render: ?array, shape: list<string>} */
    private static function frame(?string $entry, ?string $back, bool $jump, array $fields, bool $editing): array
    {
        $grid = self::grid($fields['reply_markup'] ?? null) ?? [];

        return ['entry' => $entry, 'back' => $back, 'jump' => $jump, 'render' => self::renderOf($fields, $editing), 'shape' => self::shapeOf($grid)];
    }

    /** The screen's buttons as shapes (digits folded), its back apart: what tells one screen from another. @return list<string> */
    private static function shapeOf(array $grid): array
    {
        $out = [];
        foreach ($grid as $row) {
            foreach ((array) $row as $button) {
                $data = is_array($button) ? ($button['callback_data'] ?? null) : null;
                if (is_string($data) && ! self::isBackLabel($button['text'] ?? null)) {
                    $out[self::shape($data)] = true;
                }
            }
        }

        return array_slice(array_keys($out), 0, 80);
    }

    /**
     * The same screen drawn again — another page, another filter, a toggle's new label — rather than a
     * different screen that happens to share its parent. Half the buttons in common is the line: a
     * list's pages share their pager and their row shapes; two settings under one section share
     * little but «🔙».
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function sameScreen(array $a, array $b): bool
    {
        if ($a === [] || $b === []) {
            return $a === $b;
        }

        return count(array_intersect($a, $b)) * 2 >= max(count($a), count($b));
    }

    /**
     * The tap was a page button («بعدی ▶️» / «◀️ قبلی») of the screen it was on: another page of the
     * same list, whatever its first page shares with the next.
     */
    private static function turnsPage(array $top, string $tap): bool
    {
        foreach ((array) ($top['render']['reply_markup']['inline_keyboard'] ?? []) as $row) {
            foreach ((array) $row as $button) {
                if (is_array($button) && ($button['callback_data'] ?? null) === $tap) {
                    return self::isPagerLabel($button['text'] ?? null);
                }
            }
        }

        return false;
    }

    private static function isPagerLabel(mixed $text): bool
    {
        return is_string($text) && preg_match('/^\s*(◀️|⬅️)|(▶️|➡️)\s*$/u', $text) === 1;
    }

    /** What is needed to draw this screen again without running the tap that drew it. */
    private static function renderOf(array $fields, bool $editing): ?array
    {
        $text = $fields['text'] ?? null;
        if (! is_string($text) || $text === '') {
            return null;   // a photo or a document caption: not redrawn from the trail
        }

        $markup = $fields['reply_markup'] ?? null;
        if ($markup instanceof InlineKeyboardMarkup) {
            $markup = json_decode(json_encode($markup), true);
        }

        return array_filter([
            'text' => $text,
            'parse_mode' => $fields['parse_mode'] ?? null,
            'entities' => $fields['entities'] ?? null,
            'link_preview_options' => $fields['link_preview_options'] ?? null,
            'reply_markup' => is_array($markup) ? $markup : null,
        ], fn ($v) => $v !== null);
    }

    private static function save(string $key, array $trail, mixed $message, bool $editing): void
    {
        if ($editing) {
            $trail['msg'] = is_numeric($message) ? (int) $message : null;
            self::$awaitingSend = null;
        } else {
            $trail['msg'] = null;
            self::$awaitingSend = $key;   // afterResponse() fills in the new message's id
        }
        Cache::put($key, $trail, self::TTL_SECONDS);
    }

    /** The inline keyboard of a request as rows of button arrays, or null when it has none. */
    private static function grid(mixed $markup): ?array
    {
        if ($markup instanceof InlineKeyboardMarkup) {
            $markup = json_decode(json_encode($markup), true);
        }
        if (! is_array($markup) || ! is_array($markup['inline_keyboard'] ?? null)) {
            return null;
        }

        return $markup['inline_keyboard'];
    }

    private static function isBackLabel(mixed $text): bool
    {
        return is_string($text) && str_starts_with(ltrim($text), '🔙');
    }

    /** The screen's own back target: the first «🔙» button's callback, as written in its code. */
    private static function fixedBack(array $grid): ?string
    {
        foreach ($grid as $row) {
            foreach ((array) $row as $button) {
                $data = is_array($button) ? ($button['callback_data'] ?? null) : null;
                if (is_string($data) && self::isBackLabel($button['text'] ?? null)) {
                    return str_starts_with($data, self::PREFIX) ? substr($data, strlen(self::PREFIX)) : $data;
                }
            }
        }

        return null;
    }

    /** The keyboard with each «🔙» to `$back` sent along the trail instead. Null when nothing changed. */
    private static function rewrite(Nutgram $bot, mixed $markup, string $back): mixed
    {
        $data = self::PREFIX.$back;
        if (strlen($data) > 64) {
            return null;   // past Telegram's callback limit: the fixed back stays
        }

        $grid = self::grid($markup);
        $changed = false;
        foreach ($grid as $r => $row) {
            foreach ((array) $row as $b => $button) {
                if (is_array($button) && ($button['callback_data'] ?? null) === $back && self::isBackLabel($button['text'] ?? null)) {
                    $grid[$r][$b]['callback_data'] = $data;
                    $grid[$r][$b]['text'] = self::LABEL;
                    $changed = true;
                }
            }
        }
        if (! $changed) {
            return null;
        }

        if ($markup instanceof InlineKeyboardMarkup) {
            // The rows replaced on a copy of the original, not a new keyboard: PromptReply may have
            // set `force_reply` on it, and a fresh object dropped that — the reply field of a step
            // prompt carrying a «🔙» then stopped opening by itself.
            $copy = clone $markup;
            $copy->inline_keyboard = self::markup($bot, $grid)->inline_keyboard;

            return $copy;
        }

        $markup['inline_keyboard'] = $grid;

        return $markup;
    }

    /**
     * A keyboard object from its rows as arrays, through Nutgram's own hydrator: a button can carry
     * typed fields (`copy_text`, `web_app`, `login_url`) that a hand-built button would refuse.
     */
    private static function markup(Nutgram $bot, array $grid): InlineKeyboardMarkup
    {
        return $bot->getContainer()->get(Hydrator::class)->hydrate(InlineKeyboardMarkup::class, ['inline_keyboard' => array_values($grid)]);
    }

    /**
     * Remember which callbacks open a screen and do nothing else: every fixed «🔙» target, and every
     * page of a list («◀️ قبلی» / «بعدی ▶️»). Kept as shapes, digits folded, so «auser:12» teaches
     * «auser:#».
     */
    private static function learn(array $grid): void
    {
        $known = self::screens();
        $new = [];
        foreach ($grid as $row) {
            foreach ((array) $row as $button) {
                $data = is_array($button) ? ($button['callback_data'] ?? null) : null;
                $text = is_array($button) ? (string) ($button['text'] ?? '') : '';
                if (! is_string($data) || str_starts_with($data, self::PREFIX)) {
                    continue;
                }
                $pager = self::isPagerLabel($text);
                if (! self::isBackLabel($text) && ! $pager) {
                    continue;
                }
                $shape = self::shape($data);
                if (! isset($known[$shape])) {
                    $new[$shape] = true;
                }
            }
        }
        if ($new !== []) {
            self::$screens = $known + $new;
            Cache::forever(self::SCREENS_KEY, array_keys(self::$screens));
        }
    }

    private static function isScreen(string $callback): bool
    {
        return isset(self::screens()[self::shape($callback)]);
    }

    /** @return array<string, true> */
    private static function screens(): array
    {
        if (self::$screens === null) {
            $stored = Cache::get(self::SCREENS_KEY, []);
            self::$screens = array_fill_keys([...self::SEED, ...self::mapped(), ...(is_array($stored) ? $stored : [])], true);
        }

        return self::$screens;
    }

    /**
     * Every section, entry and searchable destination of the admin map: screens by construction, known from the first tap
     * after a deploy rather than only once some keyboard has shown a «🔙» to them. An export
     * («admin:export:orders», «acctcsv») sends a file, so it is left out.
     *
     * @return list<string>
     */
    private static function mapped(): array
    {
        $out = array_keys(AdminMap::ITEMS);
        foreach ([...array_merge(...array_values(AdminMap::ITEMS)), ...AdminMap::SEARCH_ONLY] as $item) {
            $out[] = (string) ($item['cb'] ?? '');
        }

        return array_values(array_filter(array_unique($out), fn (string $cb) => $cb !== '' && preg_match('/export|csv/i', $cb) !== 1));
    }

    private static function shape(string $callback): string
    {
        return (string) preg_replace('/\d+/', '#', $callback);
    }

    private static function key(?Tenant $tenant, mixed $chat): ?string
    {
        return $chat === null ? null : 'backtrail:'.($tenant?->id ?? 0).':'.$chat;
    }

    /** Run `$data` as if the button carrying it had been tapped on this same message. */
    private static function replay(Nutgram $bot, string $data): void
    {
        $update = $bot->update();
        $query = $update?->callback_query;
        if ($update === null || $query === null) {
            return;
        }

        $copy = clone $update;
        $copy->callback_query = clone $query;
        $copy->callback_query->data = $data;
        $bot->processUpdate($copy);
    }

    /** Draw a remembered screen into the message again. */
    private static function restore(Nutgram $bot, int $chat, int $message, array $render): bool
    {
        try {
            if (isset($render['entities'])) {
                return false;   // formatting carried as entities is not redrawn from here
            }
            $markup = self::markup($bot, (array) ($render['reply_markup']['inline_keyboard'] ?? []));
            $bot->editMessageText(
                text: (string) $render['text'],
                chat_id: $chat,
                message_id: $message,
                parse_mode: $render['parse_mode'] ?? null,
                reply_markup: $markup,
            );

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** Forget what was learned in this process — for tests, which start every case clean. */
    public static function reset(): void
    {
        self::$screens = null;
        self::$awaitingSend = null;
        self::$redrawnBy = null;
    }
}
