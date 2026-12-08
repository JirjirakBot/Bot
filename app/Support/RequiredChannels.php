<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Nutgram;
use Throwable;

/**
 * The channels and groups a shop makes customers join — public and private, and WHEN it asks.
 *
 * ── Two lists, one requirement ──────────────────────────────────────────────────────────────
 *
 * Public channels stay where they always were, as «@username» strings in `branding['channels']`:
 * post targets, and moderation read that list as usernames, and a row of a different
 * shape in it would print «Array» in four places that never asked for private channels.
 *
 * A private channel or group has no username — membership is read by its numeric id and joined
 * through an invite link — so it lives beside them in `branding['private_channels']` as
 * `{id, title, invite}`. This class is where the two become one list for the gate.
 *
 * ── Where it is enforced ────────────────────────────────────────────────────────────────────
 *
 * `branding['join_gate']`: `buy` (the default, and the only behaviour before this existed) asks at a
 * purchase and a free test; `start` asks before the bot is used at all — the main menu and every
 * /start link. Both include the purchase: a shop that wants members before the menu wants them
 * before the till too.
 *
 * ── Fails OPEN ──────────────────────────────────────────────────────────────────────────────
 *
 * getChatMember needs the bot to be an admin of the chat. A demoted bot is a common, innocent seller
 * mistake, and «cannot verify» read as «not a member» would close the shop to everybody. So an
 * unverifiable chat does not block — it is reported, and the setup screen is where it gets caught.
 *
 * ── Exempt ──────────────────────────────────────────────────────────────────────────────────
 *
 * An admin can let one customer past it («📢 عضویت اجباری: معاف» on their card, `meta.join_exempt`).
 * Read in missing(), which every gate asks — /start, the purchase, the mini app, the referral payout.
 */
final class RequiredChannels
{
    public const PRIVATE_KEY = 'private_channels';

    public const MODE_KEY = 'join_gate';

    public const MODE_BUY = 'buy';

    public const MODE_START = 'start';

    /** `BotUser.meta` key: this customer is never asked to join. */
    public const EXEMPT_KEY = 'join_exempt';

    /** How long a confirmed membership is trusted on the main-menu path, in seconds. */
    public const MEMBER_TTL = 300;

    /**
     * How long a chat Telegram would not let us check is left unasked on the main-menu path, and
     * the window its failure is reported once in, in seconds.
     */
    public const UNVERIFIABLE_TTL = 300;

    public static function mode(Tenant $tenant): string
    {
        return (($tenant->branding ?? [])[self::MODE_KEY] ?? null) === self::MODE_START ? self::MODE_START : self::MODE_BUY;
    }

    /** Is membership asked at this gate stage? The purchase stage always asks. */
    public static function enforcedAt(Tenant $tenant, string $stage): bool
    {
        return $stage === OnboardingGate::BUY || self::mode($tenant) === self::MODE_START;
    }

    public static function setMode(Tenant $tenant, string $mode): void
    {
        $branding = $tenant->branding ?? [];
        $branding[self::MODE_KEY] = $mode === self::MODE_START ? self::MODE_START : self::MODE_BUY;
        $tenant->update(['branding' => $branding]);
    }

    /**
     * Every chat the shop requires, public ones first.
     *
     * @return list<array{chat: int|string, title: string, url: ?string, private: bool}>
     */
    public static function all(Tenant $tenant): array
    {
        $out = [];
        foreach ((array) (($tenant->branding ?? [])['channels'] ?? []) as $channel) {
            // The same two shapes ChannelScreen reads: a bare string, or a hand-edited row.
            $name = is_array($channel) ? (string) ($channel['username'] ?? '') : (string) $channel;
            $name = ltrim(trim($name), '@');
            if ($name === '') {
                continue;
            }
            $out[] = ['chat' => '@'.$name, 'title' => '@'.$name, 'url' => 'https://t.me/'.$name, 'private' => false];
        }

        foreach (self::privates($tenant) as $row) {
            $out[] = ['chat' => $row['id'], 'title' => $row['title'], 'url' => $row['invite'] !== '' ? $row['invite'] : null, 'private' => true];
        }

        return $out;
    }

    /** @return list<array{id: int, title: string, invite: string}> */
    public static function privates(Tenant $tenant): array
    {
        $out = [];
        foreach ((array) (($tenant->branding ?? [])[self::PRIVATE_KEY] ?? []) as $row) {
            if (! is_array($row) || (int) ($row['id'] ?? 0) === 0) {
                continue;
            }
            $out[] = [
                'id' => (int) $row['id'],
                'title' => trim((string) ($row['title'] ?? '')) ?: 'کانال خصوصی',
                'invite' => trim((string) ($row['invite'] ?? '')),
            ];
        }

        return $out;
    }

    /** @param list<array{id: int, title: string, invite: string}> $rows */
    public static function putPrivates(Tenant $tenant, array $rows): void
    {
        $branding = $tenant->branding ?? [];
        $branding[self::PRIVATE_KEY] = array_values($rows);
        $tenant->update(['branding' => $branding]);
    }

    /**
     * The required chats this person is NOT in.
     *
     * @param  bool  $cached  trust a membership confirmed in the last few minutes — for the main menu,
     *                        which is drawn far too often to ask Telegram every time. The purchase asks live.
     * @return list<array{chat: int|string, title: string, url: ?string, private: bool}>
     */
    public static function missing(?Nutgram $bot, Tenant $tenant, int $telegramId, bool $cached = false): array
    {
        $chats = self::all($tenant);
        if ($chats === [] || $bot === null || $telegramId <= 0) {
            return [];
        }
        $user = BotUser::acrossTenants()->where('tenant_id', $tenant->id)->where('telegram_id', $telegramId)->first(['id', 'meta']);
        if ($user && self::exempt($user)) {
            return [];
        }

        $missing = [];
        foreach ($chats as $chat) {
            $key = 'joined:'.$tenant->id.':'.$telegramId.':'.$chat['chat'];
            if ($cached && Cache::get($key)) {
                continue;
            }
            // A chat the bot cannot read (demoted, removed) fails the same way for every customer, so
            // on the main-menu path it is not asked again for a while — else every «منوی اصلی» of
            // every customer is a doomed getChatMember and a report. The purchase path still asks
            // live: an error there could be this customer's own, and a sale deserves the real answer.
            $unverifiable = 'joincheck-failed:'.$tenant->id.':'.$chat['chat'];
            if ($cached && Cache::has($unverifiable)) {
                continue;
            }

            try {
                $member = $bot->getChatMember(chat_id: $chat['chat'], user_id: $telegramId);
                if (self::isMember($member)) {
                    Cache::put($key, true, self::MEMBER_TTL);
                } else {
                    $missing[] = $chat;
                }
            } catch (Throwable $e) {
                // Cannot verify (the bot is not an admin there) → do not block. See the class note.
                // Reported once per window per chat: the first failure says it all, the next
                // thousand are the same sentence.
                if (Cache::add($unverifiable, true, self::UNVERIFIABLE_TTL)) {
                    report($e);
                }
            }
        }

        return $missing;
    }

    public static function exempt(BotUser $user): bool
    {
        return (bool) (($user->meta ?? [])[self::EXEMPT_KEY] ?? false);
    }

    /**
     * Does this ChatMember mean «in the chat»?
     *
     * `left` and `kicked` are out. `restricted` is the one that needs reading: in a group a muted
     * member is restricted AND a member, while someone restricted after leaving is not.
     */
    public static function isMember(mixed $member): bool
    {
        $status = (string) ($member->status->value ?? $member->status ?? '');

        return match ($status) {
            'left', 'kicked' => false,
            'restricted' => (bool) ($member->is_member ?? false),
            default => $status !== '',
        };
    }

    /**
     * An invite link a seller may paste: a t.me link of any kind (`+hash`, `joinchat/hash`, a public
     * group's name). Returned normalised with https://, or null.
     */
    public static function inviteLink(string $value): ?string
    {
        $value = trim(Num::normalize($value));
        if (! preg_match('#^(?:https?://)?(?:t\.me|telegram\.me)/([+A-Za-z0-9_/-]{2,})$#i', $value, $m)) {
            return null;
        }

        return 'https://t.me/'.$m[1];
    }

    /** A chat id out of what a seller typed: «-1001234567890», or the bare digits of a channel id. */
    public static function chatId(string $value): ?int
    {
        $value = str_replace(' ', '', Num::normalize(trim($value)));
        if (preg_match('/^-\d{5,}$/', $value)) {
            return (int) $value;
        }
        // A channel's id is -100 followed by its digits; a seller copying it out of a bot that shows
        // the short form types just the digits.
        if (preg_match('/^\d{9,}$/', $value)) {
            return (int) ('-100'.$value);
        }

        return null;
    }
}
