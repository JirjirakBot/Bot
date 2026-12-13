<?php

namespace App\Support;

use App\Bot\Kernel\Guards;
use App\Models\Tenant;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Delivers a message to a tenant's staff.
 *
 * Two destinations: the channel configured for the message's STREAM, or — when no channel is
 * set, or the channel rejects the post — a DM to the admins in branding['admin_ids'] it is for.
 *
 * The fallback is the important half. A channel can stop accepting posts at any time (the bot
 * gets demoted, the channel is deleted, the 20-messages-per-minute limit trips), and an alert
 * that silently evaporates is worse than a duplicate one — especially for «orders», where the
 * message is a customer waiting to be served.
 *
 * Everything here goes out through TelegramSender, which matters for two reasons:
 *
 *  1. The bot instance is cached per process. Building it per call meant a fresh Nutgram, Guzzle
 *     client and TLS handshake for every admin alert — including one on the paid-order path.
 *  2. Telegram's send limit is per BOT TOKEN, and staff alerts share that token with customer
 *     deliveries. Sending them ungated meant a fan-out that provisions thousands of services
 *     (a bulk gift dispatches one job, and therefore one admin alert, per service) burnt the
 *     tenant's whole budget on staff traffic and 429'd the customers' own config messages.
 *
 * ── A DM goes to the admins whose SECTION it is ─────────────────────────────────────────────
 *
 * The DM fan-out ignored the bot's admin scopes, so an admin the owner had narrowed to tickets and
 * catalog — «مالی و پرداخت» and «آمار» switched off — still got every payment confirmation, every
 * sale with its amount, and the nightly sales report . The receipts themselves were
 * already right (ReceiptReview::reviewers); everything else that talks about money was not.
 *
 * So a DM now goes to the admins holding the scope that covers it: the stream's own (STREAM_SCOPES),
 * or one the caller names for a message that has no stream. A shop that never narrowed anybody is
 * unaffected — an admin with no recorded scopes holds them all. And when NOBODY holds the scope, every
 * admin is told, exactly as before: a notice reaching too many people is a smaller fault than a
 * deposit nobody hears of. A stream's CHANNEL is the shop's own staff room and is unchanged.
 */
final class AdminNotifier
{
    /**
     * The admin scope(s) a DM on each stream is for, when the caller does not say. Any of them will do;
     * a stream not listed (`ops`, technical alarms) goes to every admin.
     *
     * @var array<string, list<string>>
     */
    public const STREAM_SCOPES = [
        'orders' => ['finance'],
        'sales' => ['finance', 'stats'],
        'reports' => ['stats'],
        'tickets' => ['tickets'],
        'resellers' => ['users'],
        'members' => ['users'],
    ];

    /**
     * The admins a DM on this stream (or under this explicit scope) goes to.
     *
     * `backups` is narrower than any scope: a file with every customer in it reaches only full admins,
     * the rule ExportSchedule::fullAdminChats() keeps for the same file.
     *
     * `$panels` narrows it further, for a message about a sale on particular servers: an admin the
     * owner limited to other panels is left out (AdminPanelScope). Every fallback below keeps that
     * filter — «nobody in the section» widens to the other admins who may SEE it, never to all.
     *
     * @param  string|list<string>|null  $scope  overrides the stream's own scope
     * @param  list<int|null>|null  $panels  null = not about any panel; [] = about a sale on no panel
     * @return list<int>
     */
    public static function recipients(Tenant $tenant, ?string $stream, string|array|null $scope = null, ?array $panels = null): array
    {
        $admins = array_values(array_unique(array_filter(array_map('intval', (array) ($tenant->branding['admin_ids'] ?? [])))));
        $guards = app(Guards::class);

        if ($panels !== null) {
            $admins = array_values(array_filter($admins, fn (int $id): bool => AdminPanelScope::seesAny($tenant, $id, $panels)));
        }

        if ($stream === 'backups' && $scope === null) {
            $full = array_values(array_filter($admins, fn (int $id): bool => $guards->isFullAdmin($tenant, $id)));

            return $full !== [] ? $full : $admins;
        }

        // `$stream === null` checked first: a null array offset is deprecated on PHP 8.5, even inside ??.
        $scopes = $scope !== null ? (array) $scope : ($stream === null ? [] : (self::STREAM_SCOPES[$stream] ?? []));
        if ($scopes === []) {
            return $admins;
        }

        $allowed = array_values(array_filter($admins, fn (int $id): bool => $guards->hasAnyScope($tenant, $id, $scopes)));

        return $allowed !== [] ? $allowed : $admins;
    }

    /**
     * Send to a stream's channel, falling back to admin DMs. Returns the number of chats reached.
     *
     * @param  string|null  $stream  a NotificationChannels stream, or null to always DM
     * @param  string|list<string>|null  $scope  who among the admins it is for, when not the stream's own
     * @param  list<int|null>|null  $panels  the servers the message is about, for AdminPanelScope;
     *                                       while any admin may not see them, the stream's channel is
     *                                       skipped and only the admins who may see it get a DM
     */
    public static function send(Tenant $tenant, string $text, ?InlineKeyboardMarkup $keyboard = null, ?string $stream = null, ?string $parseMode = null, string|array|null $scope = null, ?array $panels = null): int
    {
        // Held rather than queued — the backlog is on the admin root either way, and a summary line
        // cannot carry the button that makes an alert worth sending. See StaffQuietHours.
        if (StaffQuietHours::holds($tenant, $stream)) {
            return 0;
        }

        $bot = TelegramSender::bot($tenant);
        if (! $bot) {
            return 0;
        }

        // A stream may borrow another's channel when it has none of its own — see
        // NotificationChannels::BORROWS. DMs stay the last resort, as they always were.
        // A channel shows a message to all its members alike, so a sale some admin may not see does
        // not go there: the owner who hid a panel from an admin in the sales channel meant it.
        $private = $panels !== null && AdminPanelScope::hiddenFromSomeone($tenant, $panels);
        foreach ($private ? [] : NotificationChannels::route($stream) as $candidate) {
            if (self::toChannel($bot, $tenant, $candidate, $text, $keyboard, $parseMode)) {
                return 1;
            }
        }

        $targets = self::recipients($tenant, $stream, $scope, $panels);
        $sent = self::toAdmins($bot, $tenant, $targets, $text, $keyboard, $parseMode);

        // Narrowed to a section and reached NOBODY in it — blocked the bot, never started it, an old
        // id: the other admins are told, as all of them were before the section rule. A deposit the
        // section never hears of is the worse fault, by the same rule as «nobody holds the scope».
        return $sent > 0 ? $sent : self::toAdmins($bot, $tenant, self::others($tenant, $targets, $panels), $text, $keyboard, $parseMode);
    }

    /**
     * The admins recipients() left out — the fallback when none of those it chose could be reached.
     *
     * @param  list<int>  $targets
     * @param  list<int|null>|null  $panels  as for recipients(): the fallback never reaches an admin
     *                                       the message's panels are hidden from
     * @return list<int>
     */
    private static function others(Tenant $tenant, array $targets, ?array $panels = null): array
    {
        return array_values(array_diff(self::recipients($tenant, null, null, $panels), $targets));
    }

    /**
     * The same routing as send() — stream channel, then admin DMs — for a message that is not text.
     *
     * A ticket attachment is a sendPhoto/sendDocument, and it has to reach exactly the place the
     * ticket's text alert would have: a second, private idea of «where support messages go» is how a
     * shop with a support channel ends up with photos in the owner's DMs. `$send` receives the bot,
     * the target chat and its topic, and performs the call; it runs once per target, so a caller that
     * uploads a file can switch to the file_id the first delivery returned.
     *
     * @param  callable(Nutgram, int|string, ?int): mixed  $send
     * @param  string|list<string>|null  $scope  as for send()
     * @return int chats reached; 0 when staff quiet hours hold the stream or nothing accepted it
     */
    public static function sendVia(Tenant $tenant, callable $send, ?string $stream = null, string|array|null $scope = null): int
    {
        if (StaffQuietHours::holds($tenant, $stream)) {
            return 0;
        }

        $bot = TelegramSender::bot($tenant);
        if (! $bot) {
            return 0;
        }

        foreach (NotificationChannels::route($stream) as $candidate) {
            $channel = NotificationChannels::for($tenant, $candidate);
            if (! $channel) {
                continue;
            }
            [$outcome] = TelegramSender::send((string) $tenant->id, fn () => $send($bot, $channel['chat_id'], $channel['thread_id']));
            if ($outcome === 'sent') {
                return 1;
            }
        }

        $targets = self::recipients($tenant, $stream, $scope);
        $sent = 0;
        // The section first; nobody in it reachable → the others, as in send().
        foreach ([$targets, null] as $round) {
            foreach ($round ?? self::others($tenant, $targets) as $adminId) {
                [$outcome] = TelegramSender::send((string) $tenant->id, fn () => $send($bot, $adminId, null));
                if ($outcome === 'sent') {
                    $sent++;
                }
            }
            if ($sent > 0) {
                break;
            }
        }

        return $sent;
    }

    /** Same as send(), for messages that carry HTML (copyable codes, bold headers). */
    public static function sendHtml(Tenant $tenant, string $text, ?InlineKeyboardMarkup $keyboard = null, ?string $stream = null, string|array|null $scope = null, ?array $panels = null): int
    {
        return self::send($tenant, $text, $keyboard, $stream, 'HTML', $scope, $panels);
    }

    /** DM one specific chat from the tenant's bot (e.g. only the admin who started a job). */
    public static function sendTo(Tenant $tenant, int $chatId, string $text, ?InlineKeyboardMarkup $keyboard = null): bool
    {
        return TelegramSender::toTenantChat($tenant, $chatId, fn (Nutgram $bot) => $bot->sendMessage(
            text: $text,
            chat_id: $chatId,
            reply_markup: $keyboard,
        )) === 'sent';
    }

    /**
     * Post to the stream's channel. Returns false — so the caller falls back to DMs — when no
     * channel is configured OR the post fails for any reason.
     *
     * A 429 is now waited out by TelegramSender rather than counting instantly as a failure, so a
     * momentarily-busy channel no longer spills the same alert into every admin's DMs. The DM
     * fallback still fires for what it was meant for: a channel the bot can genuinely no longer
     * post to (demoted, deleted), which comes back as 'skipped'/'failed' either way.
     */
    private static function toChannel(Nutgram $bot, Tenant $tenant, string $stream, string $text, ?InlineKeyboardMarkup $keyboard, ?string $parseMode = null): bool
    {
        $channel = NotificationChannels::for($tenant, $stream);
        if (! $channel) {
            return false;
        }

        [$outcome] = TelegramSender::send((string) $tenant->id, fn () => $bot->sendMessage(
            text: $text,
            chat_id: $channel['chat_id'],
            message_thread_id: $channel['thread_id'],
            parse_mode: $parseMode,
            reply_markup: $keyboard,
        ));

        return $outcome === 'sent';
    }

    /** @param  list<int>  $adminIds  from recipients() */
    private static function toAdmins(Nutgram $bot, Tenant $tenant, array $adminIds, string $text, ?InlineKeyboardMarkup $keyboard, ?string $parseMode = null): int
    {
        $sent = 0;
        $bucket = (string) $tenant->id;

        foreach ($adminIds as $adminId) {
            [$outcome] = TelegramSender::send($bucket, fn () => $bot->sendMessage(
                text: $text,
                chat_id: $adminId,
                parse_mode: $parseMode,
                reply_markup: $keyboard,
            ));
            if ($outcome === 'sent') {
                $sent++;
            }
        }

        return $sent;
    }
}
