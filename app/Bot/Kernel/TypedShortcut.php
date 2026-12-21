<?php

namespace App\Bot\Kernel;

use App\Models\BotUser;
use App\Models\Tenant;
use SergiX44\Nutgram\Hydrator\Hydrator;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * A button for the answer a typed step asks to be spelled as «-» or «0».
 *
 * More than a hundred admin prompts end in a line like «برای پاک‌کردن این مقدار، «-» بفرستید» or ««-»
 * برای برگشت به پیش‌فرض». The rule is written on each one, but it is a convention to learn: a seller who
 * wants a field empty looks for a button, finds only «❌ لغو», and cancels instead — keeping the value
 * they meant to clear. The prompts are spread over thirty screens, so the button is added here, on the
 * way out, to every step prompt (a message carrying «❌ لغو») whose text names the dash and what it
 * does. A tap sends the same «-» into the same step the seller would have typed it into, so each step's
 * own handler — its checks, its reply, its next step — is what runs; nothing here decides anything.
 *
 * Only a meaning recognised below gets a button. An unrecognised one is left as text, because a button
 * with the wrong name is worse than none.
 */
final class TypedShortcut
{
    public const PREFIX = 'typed:';

    /** What each sentinel is sent as in callback data. */
    private const VALUES = ['dash' => '-', 'zero' => '0'];

    /**
     * The meaning written next to the dash, and the button it becomes — first match wins, so the
     * narrower meanings come before «حذف / پاک», and «بدون محدودیت (پیش‌فرض)» reads as unlimited.
     *
     * @var list<array{0:string,1:string}>
     */
    private const DASH_MEANINGS = [
        ['/بدون محدودیت|نامحدود/u', '♾ بدون محدودیت'],
        ['/پیش‌فرض|پیش فرض|متن سراسری|پیروی از/u', '♻️ برگشت به پیش‌فرض'],
        ['/دست نخورد/u', '⏭ این مورد بدون تغییر'],
        ['/دوباره دستی/u', '↩️ برگرداندن به حالت دستی'],
        ['/ارسال مستقیم لغو/u', '↩️ بدون ارسال مستقیم'],
        ['/حذف|پاک|برداشتن/u', '🗑 پاک کردن'],
        ['/نرخ بازار/u', '♻️ برگشت به نرخ بازار'],
        ['/حالت خودکار/u', '🔄 برگشت به حالت خودکار'],
        ['/برگشت به/u', '♻️ برگشت به پیش‌فرض'],
    ];

    /** «0» is a sentinel on two steps only, each with its own words. */
    private const ZERO_MEANINGS = [
        ['/«[0۰]» بفرستید تا پاک شود/u', '🗑 پاک کردن (نرخ بازار)'],
        ['/«[0۰]» یعنی خریدار ناشناس/u', '👤 خریدار ناشناس'],
    ];

    /** Add the button to one outgoing step prompt. Never throws: a failure sends the request untouched. */
    public static function normalizeRequest(array $request, string $endpoint, Nutgram $bot, ?Tenant $tenant = null): array
    {
        try {
            return self::handle($request, $endpoint, $bot, $tenant);
        } catch (Throwable $e) {
            report($e);

            return $request;
        }
    }

    /** The label for a prompt's sentinel, and which sentinel — or null when the prompt has none. */
    public static function shortcutFor(string $text): ?array
    {
        if (str_contains($text, '«-»')) {
            // The sentence the dash sits in, not the whole prompt: «الان: پیش‌فرض» above an
            // unrelated ««-» برای حذف» must not turn a delete into «برگشت به پیش‌فرض».
            foreach (preg_split('/[\n.]/u', $text) ?: [] as $sentence) {
                if (! str_contains($sentence, '«-»')) {
                    continue;
                }
                foreach (self::DASH_MEANINGS as [$pattern, $label]) {
                    if (preg_match($pattern, $sentence) === 1) {
                        return [$label, 'dash'];
                    }
                }
            }
        }
        foreach (self::ZERO_MEANINGS as [$pattern, $label]) {
            if (preg_match($pattern, $text) === 1) {
                return [$label, 'zero'];
            }
        }

        return null;
    }

    private static function handle(array $request, string $endpoint, Nutgram $bot, ?Tenant $tenant): array
    {
        if (! preg_match('/(sendMessage|editMessageText)$/', $endpoint)) {
            return $request;
        }
        $fields = OutgoingRequest::fields($request);
        $text = $fields['text'] ?? null;
        $markup = $fields['reply_markup'] ?? null;
        if (! is_string($text) || $markup === null) {
            return $request;
        }
        // Any other keyboard object (ReplyKeyboardRemove, ReplyKeyboardMarkup, ForceReply) has no
        // inline rows; reading it as an array threw, and the throw was reported on every send.
        $grid = match (true) {
            $markup instanceof InlineKeyboardMarkup => json_decode(json_encode($markup), true)['inline_keyboard'] ?? null,
            is_array($markup) => $markup['inline_keyboard'] ?? null,
            default => null,
        };
        if (! is_array($grid)) {
            return $request;
        }

        // A step prompt is a message whose way out is «❌ لغو» — or, on a few steps, «🔙» (the
        // armed step checked below is what makes it a step); and one shortcut is enough.
        $cancelRow = null;
        $backRow = null;
        foreach ($grid as $r => $row) {
            foreach ((array) $row as $button) {
                $data = is_array($button) ? ($button['callback_data'] ?? null) : null;
                if ($data === 'cancel') {
                    $cancelRow ??= $r;
                }
                if (is_string($data) && str_starts_with((string) ($button['text'] ?? ''), '🔙')) {
                    $backRow ??= $r;
                }
                if (is_string($data) && str_starts_with($data, self::PREFIX)) {
                    return $request;
                }
            }
        }
        $cancelRow ??= $backRow;
        if ($cancelRow === null || ($shortcut = self::shortcutFor($text)) === null) {
            return $request;
        }
        // The step this prompt asks for, so the button answers that step and no other: an old
        // prompt's «🗑 پاک کردن» tapped while another step is open must not type «-» into it.
        $step = self::armedStep($tenant, $fields['chat_id'] ?? null);
        if ($step === null) {
            return $request;
        }

        [$label, $value] = $shortcut;
        array_splice($grid, $cancelRow, 0, [[['text' => $label, 'callback_data' => self::PREFIX.$value.':'.self::stamp($step)]]]);

        // The rows replaced on a copy of the original keyboard, so whatever else it carries
        // (PromptReply's `force_reply`) goes out with it.
        if ($markup instanceof InlineKeyboardMarkup) {
            $copy = clone $markup;
            $copy->inline_keyboard = $bot->getContainer()->get(Hydrator::class)
                ->hydrate(['inline_keyboard' => array_values($grid)], InlineKeyboardMarkup::class)->inline_keyboard;
            $fields['reply_markup'] = $copy;
        } else {
            $fields['reply_markup'] = ['inline_keyboard' => array_values($grid)] + (array) $markup;
        }

        return OutgoingRequest::withFields($request, $fields);
    }

    /**
     * The tap: the sentinel goes into the step as a message from this person, through the whole
     * update pipeline (ban, sales-closed and every other gate run exactly as on a typed answer).
     */
    public static function answer(Nutgram $bot, ?Tenant $tenant, string $value, string $stamp): void
    {
        $typed = self::VALUES[$value] ?? null;
        $from = $bot->user();
        $chat = $bot->chat();
        $waiting = self::armedStep($tenant, $from?->id);

        if ($typed === null || $chat === null || $waiting === null || ! hash_equals(self::stamp($waiting), $stamp)) {
            $bot->answerCallbackQuery(text: 'این مرحله دیگر باز نیست؛ از همان بخش دوباره شروع کنید.', show_alert: true);

            return;
        }
        $bot->answerCallbackQuery();

        $update = $bot->getContainer()->get(Hydrator::class)->hydrate([
            'update_id' => (int) ($bot->update()?->update_id ?? 0),
            'message' => [
                'message_id' => (int) ($bot->callbackQuery()?->message?->message_id ?? 0),
                'date' => time(),
                'chat' => ['id' => $chat->id, 'type' => $chat->type instanceof \BackedEnum ? $chat->type->value : (string) ($chat->type ?? 'private')],
                'from' => ['id' => $from->id, 'is_bot' => false, 'first_name' => $from->first_name ?? ''],
                'text' => $typed,
            ],
        ], Update::class);
        $bot->processUpdate($update);
    }

    /** The typed step armed for this chat, or null when none is. */
    private static function armedStep(?Tenant $tenant, mixed $chat): ?string
    {
        if ($tenant === null || ! is_numeric($chat) || (int) $chat <= 0) {
            return null;
        }
        $step = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', (int) $chat)->value('meta')['awaiting'] ?? null;

        return is_string($step) && $step !== '' ? $step : null;
    }

    /** A short fingerprint of a step, small enough for the 64-byte callback data. */
    private static function stamp(string $step): string
    {
        return substr(hash('sha256', $step), 0, 10);
    }
}
