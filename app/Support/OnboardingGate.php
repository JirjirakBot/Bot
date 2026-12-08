<?php

namespace App\Support;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\Guards;
use App\Models\BotUser;
use App\Models\Tenant;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * The door a customer passes before the shop serves them: accept the rules, join the channels.
 *
 * One screen for everything the seller asks of a newcomer, drawn wherever the customer is stopped —
 * on /start, on the main menu, at the top of a purchase or a free test, in the mini app — so the
 * answer to «why can I not continue» is always the same message with the same one button.
 *
 * ── Stages ─────────────────────────────────────────────────────────────────────────────────
 *
 * `start` is «before using the bot at all» (the main menu and every /start deep link); `buy` is
 * «before paying or taking something free». The rules apply at both; the channels at `buy` always,
 * and at `start` too when the shop chose that (RequiredChannels::mode).
 *
 * ── Resuming ───────────────────────────────────────────────────────────────────────────────
 *
 * A customer stopped here was on their way somewhere — often a deep link (a
 * referral, a menu shortcut) that would be lost if accepting simply dropped them on the menu. What
 * they were doing is kept in `meta['gate_resume']` and replayed by GateScreen once they are through.
 * It is deliberately NOT a transient wizard key: «❌ لغو» on some unrelated step must not forget it.
 *
 * Admins are never stopped. They reach the bot to run it, and a gate between the owner and their own
 * panel is how a shop gets locked out of itself.
 */
final class OnboardingGate
{
    public const START = 'start';

    public const BUY = 'buy';

    public const RESUME_KEY = 'gate_resume';

    /**
     * What this customer still owes at this stage.
     *
     * @return array{rules: array{text: string, version: int}|null, channels: list<array{chat: int|string, title: string, url: ?string}>}
     */
    public static function pending(?Nutgram $bot, Tenant $tenant, BotUser $user, string $stage, ?bool $cached = null): array
    {
        $rules = null;
        if (ShopRules::pending($tenant, $user)) {
            $config = ShopRules::config($tenant);
            $rules = ['text' => $config['text'], 'version' => $config['version']];
        }

        // Channels only where the shop enforces them, and from the cache only on the main-menu path
        // (START): that screen is drawn on every «🔙 منوی اصلی», and a purchase asks Telegram live.
        $channels = RequiredChannels::enforcedAt($tenant, $stage)
            ? RequiredChannels::missing($bot, $tenant, (int) $user->telegram_id, cached: $cached ?? $stage === self::START)
            : [];

        // «📱 احراز شماره» → «کل ربات»: the number is owed at every stage (see PhoneGate).
        return ['rules' => $rules, 'channels' => $channels, 'phone' => PhoneGate::lockedFor($tenant, $user)];
    }

    /** @param array{rules: mixed, channels: array, phone?: bool} $pending */
    public static function isClear(array $pending): bool
    {
        return $pending['rules'] === null && $pending['channels'] === [] && empty($pending['phone']);
    }

    /**
     * Stop here unless this customer has met the shop's terms — drawing the gate when not.
     *
     * @param  array<string, string>  $resume  `['start' => payload]` or `['tap' => callback]`: what to do once through
     */
    public static function passes(Nutgram $bot, Tenant $tenant, BotUser $user, string $stage, array $resume): bool
    {
        if (app(Guards::class)->isAdmin($tenant, (int) $user->telegram_id)) {
            return true;
        }

        $pending = self::pending($bot, $tenant, $user, $stage);
        if (self::isClear($pending)) {
            // A customer who joined the channel on their own and simply carried on never taps «✅»:
            // an invite's rewards still owed are settled on the next gate they pass (cheap unless owed).
            if ($user->meta[ReferralRewards::PENDING] ?? false) {
                ReferralRewards::settle(new BotContext($bot, $tenant), $user);
            }

            return true;
        }

        self::remember($user, $stage, $resume);
        if (! empty($pending['phone'])) {
            PhoneGate::markBlockedUser($user);
        }
        self::draw($bot, $pending, tenant: $tenant);

        return false;
    }

    /**
     * passes() at the purchase stage, but only asked when the RULES are owed.
     *
     * For the steps after a purchase's entry point — a plan, a location, a renewal. Membership is a
     * Telegram round trip and stays on the entry points; the rules are a column read, so they are
     * asked on every step: a «پلن» button left in the chat from before the rules existed (or from
     * before «🔁 همه دوباره بپذیرند») must not walk past them to the till.
     *
     * @param  array<string, string>  $resume
     */
    public static function rulesAccepted(Nutgram $bot, Tenant $tenant, BotUser $user, array $resume): bool
    {
        return ! ShopRules::pending($tenant, $user) || self::passes($bot, $tenant, $user, self::BUY, $resume);
    }

    /** When the kept resume was written (a sibling key, so the resume itself keeps its shape). */
    public const RESUME_AT_KEY = 'gate_resume_at';

    /** How long a kept journey outranks a later, weaker stop. */
    public const RESUME_TTL = 86400;

    /**
     * Keep what the customer was on their way to — without letting a later, vaguer stop erase it.
     *
     * A customer stopped by a deep link (a referral, a menu shortcut) very often taps «🔙 منوی
     * اصلی» or types /start next, and each of those is stopped by the same gate. Overwriting on every
     * stop replaced the link with «the main menu» and it was never followed. So the rule:
     *
     *  · a `start` payload (a deep link — its data exists nowhere else) outranks a specific tap,
     *    which outranks the bare menu / an empty /start;
     *  · a later stop replaces the kept one when it is at least as specific — the most recent
     *    intent among equals — and never when it is vaguer, unless the kept one is older than
     *    RESUME_TTL (or predates this rule and carries no time), when anything replaces it;
     *  · the kept one takes the STRICTER stage of the two, so «✅» confirms the gate actually drawn
     *    (a purchase's channels) rather than only the rules of the older stop.
     *
     * @param  array<string, string>  $resume
     */
    public static function remember(BotUser $user, string $stage, array $resume): void
    {
        $meta = $user->meta ?? [];
        $next = array_merge(['stage' => $stage], $resume);

        $kept = is_array($meta[self::RESUME_KEY] ?? null) ? $meta[self::RESUME_KEY] : null;
        $keptAt = (int) ($meta[self::RESUME_AT_KEY] ?? 0);
        $fresh = $kept !== null && $keptAt > 0 && now()->timestamp - $keptAt < self::RESUME_TTL;
        if ($fresh && self::weight($kept) > self::weight($next)) {
            $keptStage = ($kept['stage'] ?? self::START) === self::BUY || $stage === self::BUY ? self::BUY : self::START;
            $next = array_merge($kept, ['stage' => $keptStage]);
        } else {
            $keptAt = now()->timestamp;
        }

        $user->forceFill(['meta' => array_merge($meta, [
            self::RESUME_KEY => $next,
            self::RESUME_AT_KEY => $keptAt,
        ])])->save();
    }

    /** How specific a resume is: a deep link 2, a particular screen 1, the menu 0. */
    private static function weight(array $resume): int
    {
        if (is_string($resume['start'] ?? null) && $resume['start'] !== '') {
            return 2;
        }

        return is_string($resume['tap'] ?? null) && $resume['tap'] !== '' && $resume['tap'] !== 'menu:main' ? 1 : 0;
    }

    /**
     * Take what the customer was on their way to, forgetting it.
     *
     * @return array{stage: string, start?: string, tap?: string}
     */
    public static function consume(BotUser $user): array
    {
        $meta = $user->meta ?? [];
        $resume = is_array($meta[self::RESUME_KEY] ?? null) ? $meta[self::RESUME_KEY] : [];
        if (array_key_exists(self::RESUME_KEY, $meta) || array_key_exists(self::RESUME_AT_KEY, $meta)) {
            unset($meta[self::RESUME_KEY], $meta[self::RESUME_AT_KEY]);
            $user->forceFill(['meta' => $meta])->save();
        }

        $stage = in_array($resume['stage'] ?? null, [self::START, self::BUY], true) ? $resume['stage'] : self::START;
        $out = ['stage' => $stage];
        if (isset($resume['start']) && is_string($resume['start'])) {
            $out['start'] = $resume['start'];
        } elseif (isset($resume['tap']) && is_string($resume['tap']) && $resume['tap'] !== '') {
            $out['tap'] = $resume['tap'];
        }

        return $out;
    }

    /** The stage the customer was stopped at, without consuming it. */
    public static function stageOf(BotUser $user): string
    {
        $stage = ($user->meta ?? [])[self::RESUME_KEY]['stage'] ?? null;

        return in_array($stage, [self::START, self::BUY], true) ? $stage : self::START;
    }

    /** Telegram's cap on a message, counted as Telegram counts it (UTF-16 units of what is read). */
    public const MESSAGE_LIMIT = 4096;

    /**
     * The gate as a screen: the rules (when owed) and one button.
     *
     * Edited over the screen the customer tapped from when there is one; sent otherwise (/start).
     *
     * The rules may be up to ShopRules::MAX_LENGTH and every required channel adds a line, so the two
     * together can pass Telegram's limit — and a refused gate is a customer with no way forward. Then
     * the rules go as a message of their own, above a gate that points at them: the customer still
     * reads every word they accept, which cutting the text would not give them.
     *
     * An edit Telegram refuses outright (an over-long or unparsable text, a message of another kind)
     * is reported and the gate sent as a new message instead; «this message can no longer be edited»
     * is already answered that way by EditFallback.
     */
    public static function draw(Nutgram $bot, array $pending, ?string $alert = null, ?Tenant $tenant = null): void
    {
        // Only the phone number is owed: Telegram's contact button is a reply keyboard, so it is its
        // own message rather than a button on the inline gate. Rules and channels, when owed too, come
        // first — the number is asked once they are through.
        if ($pending['rules'] === null && $pending['channels'] === [] && ! empty($pending['phone'])) {
            try {
                PhoneGate::ask($bot, $tenant);
            } catch (Throwable $e) {
                if (! TelegramSender::recipientGone($e)) {
                    report($e);
                }
            }

            return;
        }

        $rulesApart = self::tooLong(self::text($pending, tenant: $tenant));
        $rulesMessage = $rulesApart ? Ui::screen('📜 قوانین و شرایط استفاده', $pending['rules']['text']) : null;
        $text = self::text($pending, rulesAbove: $rulesApart, tenant: $tenant);
        $keyboard = self::keyboard($pending, $tenant);

        if ($bot->isCallbackQuery()) {
            try {
                if ($rulesMessage !== null) {
                    // The screen tapped from becomes the rules; the gate follows under it.
                    $bot->editMessageText(text: $rulesMessage);
                    $bot->sendMessage(text: $text, reply_markup: $keyboard);
                } else {
                    $bot->editMessageText(text: $text, reply_markup: $keyboard);
                }
            } catch (Throwable $e) {
                report($e);
                self::send($bot, $rulesMessage, $text, $keyboard);
            }
            try {
                $bot->answerCallbackQuery(text: $alert, show_alert: $alert !== null);
            } catch (Throwable $e) {
                report($e);
            }

            return;
        }

        self::send($bot, $rulesMessage, $text, $keyboard);
    }

    /** The gate as new messages — the rules first when they travel apart. Never throws. */
    private static function send(Nutgram $bot, ?string $rulesMessage, string $text, InlineKeyboardMarkup $keyboard): void
    {
        try {
            if ($rulesMessage !== null) {
                $bot->sendMessage(text: $rulesMessage);
            }
            $bot->sendMessage(text: $text, reply_markup: $keyboard);
        } catch (Throwable $e) {
            if (! TelegramSender::recipientGone($e)) {
                report($e);
            }
        }
    }

    /** Would Telegram refuse this as one message? Measured on what is read: a premium tag is one glyph. */
    public static function tooLong(string $text): bool
    {
        return strlen(mb_convert_encoding(PremiumEmoji::strip($text), 'UTF-16LE', 'UTF-8')) / 2 > self::MESSAGE_LIMIT;
    }

    /**
     * One screen for whatever is owed: the rules, the channels, or both at once — «بهبود فرآیند تایید
     * قوانین و کانال». Two gates one after the other is two stops where a newcomer can give up.
     */
    public static function text(array $pending, bool $rulesAbove = false, ?Tenant $tenant = null): string
    {
        $rules = $pending['rules'] !== null;
        $channels = $pending['channels'] !== [];

        $lines = [];
        if ($rules) {
            // `$rulesAbove`: the text went as its own message just above (see draw()).
            $lines[] = $rulesAbove ? '📜 متن کامل قوانین در پیام بالا آمده است؛ آن را بخوانید.' : $pending['rules']['text'];
            $lines[] = '';
        }
        if ($channels) {
            $word = count($pending['channels']) > 1 ? 'کانال‌های' : 'کانال';
            $lines[] = $tenant
                ? BotText::get($tenant, 'gate_channels_prompt', ['channel_word' => $word])
                : '📢 برای ادامه، در '.$word.' زیر عضو شوید:';
            foreach ($pending['channels'] as $chat) {
                $lines[] = '• '.$chat['title'];
            }
            $lines[] = '';
        }
        $lines[] = match (true) {
            $rules && $channels => 'پس از عضویت، «✅ بررسی و ادامه» را بزنید؛ با این کار قوانین بالا را هم می‌پذیرید 👇',
            $rules => 'برای استفاده از ربات، قوانین بالا را بخوانید و بپذیرید 👇',
            default => 'پس از عضویت، «✅ بررسی و ادامه» را بزنید 👇',
        };

        return Ui::screen($rules ? '📜 قوانین و شرایط استفاده' : '📢 عضویت در کانال', ...$lines);
    }

    public static function keyboard(array $pending, ?Tenant $tenant = null): InlineKeyboardMarkup
    {
        $version = (int) ($pending['rules']['version'] ?? 0);
        $kb = InlineKeyboardMarkup::make();

        foreach ($pending['channels'] as $chat) {
            if ($chat['url'] !== null) {
                $kb->addRow(InlineKeyboardButton::make(
                    $tenant
                        ? BotText::get($tenant, 'gate_join_button', ['title' => Ui::label($chat['title'], 40)])
                        : '➕ عضویت در '.Ui::label($chat['title'], 40),
                    url: $chat['url'],
                ));
            }
        }

        return $kb->addRow(InlineKeyboardButton::make(
            $pending['channels'] === []
                ? '✅ قوانین را می‌پذیرم'
                : ($tenant ? BotText::get($tenant, 'gate_check_button') : '✅ بررسی و ادامه'),
            callback_data: "gateok:{$version}",
            style: Ui::CONFIRM,
        ));
    }

    /**
     * The same gate for the mini app, which draws its own sheet: null when nothing is owed.
     *
     * @return array{rules: array{text: string, version: int}|null, channels: list<array{title: string, url: ?string}>}|null
     */
    public static function payload(array $pending): ?array
    {
        if (self::isClear($pending)) {
            return null;
        }

        return [
            'phone' => ! empty($pending['phone']),
            'rules' => $pending['rules'] === null ? null : [
                'text' => PremiumEmoji::strip($pending['rules']['text']),
                'version' => (int) $pending['rules']['version'],
            ],
            'channels' => array_values(array_map(
                fn (array $c): array => ['title' => $c['title'], 'url' => $c['url']],
                $pending['channels'],
            )),
        ];
    }
}
