<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * The channels a shop can PUBLISH to — the audience that is not a list of customers.
 *
 * A broadcast reaches the people who already opened the bot. A channel post reaches everyone who
 * follows the shop, gets forwarded, and stays there to be read by people who arrive next week. They
 * are different jobs, so this is a different audience list — but it is built mostly out of channels
 * the shop has ALREADY told the bot about, because a seller who connected their channel once should
 * not have to connect it again per feature:
 *
 *  • `join`   — the force-join channels (branding['channels']). ChannelScreen already refuses to save
 *               one the bot is not an admin of, so these are known-postable by construction.
 *  • `notify` — chats bound to a notification stream (NotificationChannels). The bot posts there
 *               already; the id came from a real update, so it cannot be a typo.
 *  • `post`   — channels connected from the post screen itself, for the common case of a public
 *               channel that gates nothing and carries no admin notifications.
 *
 * ── Why keys, not ids ───────────────────────────────────────────────────────────────────────
 *
 * A target is addressed by a stable string key rather than by its chat id, because the two kinds of
 * id are not interchangeable: a force-join channel is «@name» and everything else is a negative
 * integer. The key has no colon in it because callback data is «cptg:<key>» and one more colon there
 * is one more thing for the router to get wrong.
 *
 * Keying by `c_<id>` / `u_<name>` also DE-DUPLICATES — a channel that is both force-join and a notify
 * stream is one line in the picker instead of the same channel offered twice — and it is what a draft
 * stores, so a selection made before the channel list changed still means one channel.
 */
final class PostChannels
{
    /**
     * Every channel this shop could post to, keyed by target key.
     *
     * @return array<string, array{key:string, id:int|string, title:string, source:string, removable:bool}>
     */
    public static function targets(Tenant $tenant): array
    {
        $out = [];

        // Connected from the post screen — listed first, because these were added FOR posting.
        foreach (self::saved($tenant) as $c) {
            $key = 'c_'.$c['chat_id'];
            $out[$key] = [
                'key' => $key,
                'id' => (int) $c['chat_id'],
                'title' => $c['title'] !== '' ? $c['title'] : 'کانال '.$c['chat_id'],
                'source' => 'post',
                // Only what this screen added may be deleted here. A force-join channel removed from
                // the post picker would silently stop gating sales, and a notify stream removed from
                // it would silently stop delivering receipts — both are somebody else's screen.
                'removable' => true,
            ];
        }

        foreach (NotificationChannels::chats($tenant) as $chat) {
            $key = 'c_'.$chat['chat_id'];
            if (isset($out[$key])) {
                continue;
            }
            $out[$key] = [
                'key' => $key,
                'id' => (int) $chat['chat_id'],
                'title' => ($chat['title'] !== '' ? $chat['title'] : 'کانال '.$chat['chat_id']).' (اطلاع‌رسانی)',
                'source' => 'notify',
                'removable' => false,
            ];
        }

        foreach ($tenant->branding['channels'] ?? [] as $username) {
            $username = '@'.ltrim(trim((string) $username), '@');
            if (mb_strlen($username) < 2) {
                continue;
            }
            $key = 'u_'.mb_strtolower(ltrim($username, '@'));
            if (isset($out[$key])) {
                continue;
            }
            $out[$key] = [
                'key' => $key,
                'id' => $username,
                'title' => $username.' (عضویت اجباری)',
                'source' => 'join',
                'removable' => false,
            ];
        }

        return $out;
    }

    /**
     * The channels connected from the post screen, as stored.
     *
     * @return list<array{chat_id:int, title:string}>
     */
    public static function saved(Tenant $tenant): array
    {
        $raw = $tenant->branding['post_channels'] ?? [];
        $out = [];

        foreach (is_array($raw) ? $raw : [] as $c) {
            if (! is_array($c) || empty($c['chat_id'])) {
                continue;
            }
            $out[(int) $c['chat_id']] = ['chat_id' => (int) $c['chat_id'], 'title' => (string) ($c['title'] ?? '')];
        }

        return array_values($out);
    }

    /** Connect a channel for posting. Returns false when it was already there. */
    public static function add(Tenant $tenant, int $chatId, string $title): bool
    {
        $saved = self::saved($tenant);
        foreach ($saved as $i => $c) {
            if ($c['chat_id'] === $chatId) {
                // Not «already added, nothing to do»: a channel renamed since it was connected should
                // show its new name rather than the one it had months ago.
                $saved[$i]['title'] = $title;
                self::write($tenant, $saved);

                return false;
            }
        }

        $saved[] = ['chat_id' => $chatId, 'title' => $title];
        self::write($tenant, $saved);

        return true;
    }

    public static function forget(Tenant $tenant, int $chatId): void
    {
        self::write($tenant, array_values(array_filter(
            self::saved($tenant),
            fn (array $c) => $c['chat_id'] !== $chatId,
        )));
    }

    /**
     * The chat ids behind a draft's selected keys, in the order the picker shows them.
     *
     * Resolved at SEND time, not at selection time, because the two are hours apart for a scheduled
     * post: a channel disconnected in between must drop out of the send rather than be posted to by
     * an id nobody can see any more.
     *
     * @param  list<string>  $keys
     * @return list<array{id:int|string, title:string}>
     */
    public static function resolve(Tenant $tenant, array $keys): array
    {
        $targets = self::targets($tenant);
        $out = [];

        foreach ($keys as $key) {
            $t = $targets[(string) $key] ?? null;
            if ($t !== null) {
                $out[] = ['id' => $t['id'], 'title' => $t['title']];
            }
        }

        return $out;
    }

    /** @param  list<array{chat_id:int, title:string}>  $channels */
    private static function write(Tenant $tenant, array $channels): void
    {
        $branding = $tenant->branding ?? [];
        $branding['post_channels'] = $channels;
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }
}
