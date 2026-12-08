<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Tenant;
use SergiX44\Nutgram\Nutgram;
use Throwable;

/**
 * Keeps a ban meaningful outside the bot chat.
 *
 * Blocking someone stops the bot answering them, but if the shop uses force-join channels the
 * blocked account stays inside them — still reading announcements, still counted as a member,
 * and (for a receipt-fraud ban) still able to see how the shop operates. Banning propagates the
 * decision to every force-join channel; unbanning lets them back in.
 *
 * Entirely best-effort: the bot may not be an admin of a channel, or may lack
 * can_restrict_members. A channel we cannot moderate must never break the ban itself.
 */
final class ChannelModeration
{
    /**
     * Ban a user from every force-join channel. Returns the channels actually acted on.
     *
     * @return list<string>
     */
    public static function banEverywhere(Tenant $tenant, BotUser $user): array
    {
        return self::apply($tenant, $user, ban: true);
    }

    /**
     * Lift the channel ban so an un-blocked user can rejoin.
     *
     * `only_if_banned` keeps this from touching someone who left on their own — an unban on a
     * non-banned member would otherwise read as a "kick" to Telegram.
     *
     * @return list<string>
     */
    public static function unbanEverywhere(Tenant $tenant, BotUser $user): array
    {
        return self::apply($tenant, $user, ban: false);
    }

    /** @return list<string> */
    private static function apply(Tenant $tenant, BotUser $user, bool $ban): array
    {
        $channels = array_values(array_filter((array) ($tenant->branding['channels'] ?? [])));
        $telegramId = (int) $user->telegram_id;

        if ($channels === [] || $telegramId <= 0) {
            return [];
        }

        // Cached bot rather than a fresh Nutgram: banning across a tenant's channel list is several
        // API calls in a row, and each one used to open its own connection.
        $bot = TelegramSender::bot($tenant);
        if (! $bot) {
            return [];
        }

        $done = [];
        foreach ($channels as $channel) {
            if (self::moderate($bot, (string) $channel, $telegramId, $ban)) {
                $done[] = (string) $channel;
            }
        }

        return $done;
    }

    /**
     * Success is "the call did not throw". Nutgram raises on any Telegram error (not an admin
     * there, no can_restrict_members, channel gone), so the boolean the API returns carries no
     * extra information — and treating a falsy return as failure would mis-report channels that
     * were in fact moderated.
     */
    private static function moderate(Nutgram $bot, string $channel, int $telegramId, bool $ban): bool
    {
        try {
            if ($ban) {
                // A plain ban (no until_date) is permanent, which is what a bot-level block means.
                $bot->banChatMember(chat_id: $channel, user_id: $telegramId);
            } else {
                $bot->unbanChatMember(chat_id: $channel, user_id: $telegramId, only_if_banned: true);
            }

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
