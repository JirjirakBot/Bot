<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * Where a tenant's admin notifications go (stored in branding['notify_channels']).
 *
 * Historically every alert was DM'd to each id in branding['admin_ids'] — so a shop with five
 * admins sent five copies of everything, and nobody could see who had already acted on a
 * receipt. A stream can now be pointed at a channel (or a topic inside one forum supergroup),
 * leaving DMs as the fallback whenever a stream has no channel or its channel rejects the post.
 *
 * Streams are split by AUDIENCE, not by source: «orders» is the only actionable one, and burying
 * it under a firehose of completed-sale notices is exactly what makes people stop reading it.
 *
 * «tickets» exists for the same reason. Support is answered by different people than finance, often on
 * a different rhythm, and a shop that wants its support staff in one place should not have to give them
 * sight of every receipt and outage to get it.
 *
 * ── Channels, groups, and groups with topics ────────────────────────────────────────────────
 *
 * A stream points at a CHAT, and `thread_id` narrows that to one topic inside it. That second field
 * is what lets a shop run everything from a single forum supergroup — «سفارش‌ها» in one topic,
 * «هشدارهای فنی» in another — instead of creating and administering five separate channels. The
 * bot cannot create the group (no bot can), but once it is an admin with «Manage Topics» it can
 * create the topics themselves, which is the part that would otherwise be five manual steps.
 *
 * @phpstan-type ChannelConfig array{chat_id:int, title:string, thread_id:?int, topic_name:?string, is_forum:bool, staff_review:bool}
 */
final class NotificationChannels
{
    /** @var array<string, array{label:string, hint:string}> */
    public const STREAMS = [
        'orders' => [
            'label' => '📥 سفارش‌ها و رسیدها',
            'hint' => 'رسیدهای در انتظار تأیید، با دکمه‌های تأیید و رد',
        ],
        'sales' => [
            'label' => '🛒 فروش‌ها',
            'hint' => 'خرید، تمدید و هدیه‌های انجام‌شده',
        ],
        'tickets' => [
            'label' => '🆘 پشتیبانی و تیکت‌ها',
            'hint' => 'تیکت جدید، پاسخ مشتری و هشدار تیکت بی‌پاسخ',
        ],
        'ops' => [
            'label' => '🚨 هشدارهای فنی',
            'hint' => 'قطعی پنل، خطای ساخت سرویس، اتمام موجودی',
        ],
        'reports' => [
            'label' => '📊 گزارش‌ها',
            'hint' => 'گزارش روزانه فروش، صورتحساب، نتیجهٔ عملیات گروهی، قرعه‌کشی‌ها و جایزه‌های سرویسی',
        ],
        'resellers' => [
            'label' => '🤝 نمایندگان',
            'hint' => 'درخواست نمایندگی جدید و هشدار اعتبار منفی نماینده',
        ],
        'members' => [
            'label' => '👥 کاربران جدید',
            'hint' => 'ورود هر کاربر تازه به ربات، با معرف و لینکی که از آن آمده',
        ],
        'backups' => [
            'label' => '💾 بکاپ اطلاعات',
            'hint' => 'فایل بکاپ خودکار همهٔ اطلاعات فروشگاه (از «📦 خروجی کامل اطلاعات»)',
        ],
    ];

    /**
     * Streams only the shop's OWNER may point anywhere.
     *
     * «بکاپ اطلاعات» carries every customer's phone number and the whole sales history, on a timer.
     * Every other stream is set up by any admin holding «settings» — and one of those, pointing this
     * stream at a channel of their own, would be handed the customer list every few hours without
     * ever being allowed to export it. So it sits behind the same gate as the export itself.
     */
    public const OWNER_ONLY = ['backups'];

    public static function ownerOnly(string $stream): bool
    {
        return in_array($stream, self::OWNER_ONLY, true);
    }

    /**
     * A stream that borrows another's channel when it has none of its own.
     *
     * «کاربران جدید» is new, and every shop that already runs notification channels was receiving
     * join notices in «فروش‌ها» — because that is where the code sent them, a join not being a sale
     * but there having been nowhere else to put it. Giving the new stream nothing but the DM
     * fallback would, on the day of the upgrade, have taken those notices out of the channel the
     * shop reads and scattered them into every admin's private chat.
     *
     * So it falls back to the stream it used to be part of. A shop that wants joins in their own
     * topic points them there and the borrowing stops; a shop that never touches the setting sees
     * exactly what it saw yesterday.
     *
     * @var array<string,string>
     */
    public const BORROWS = [
        'members' => 'sales',
        // Reseller notices went to «هشدارهای فنی» before they had a topic of their own, and keep
        // going there until the shop gives them one.
        'resellers' => 'ops',
    ];

    /**
     * The streams to try, in order, for a message on this one.
     *
     * @return list<string>
     */
    public static function route(?string $stream): array
    {
        if ($stream === null || ! self::isStream($stream)) {
            return [];
        }

        return isset(self::BORROWS[$stream]) ? [$stream, self::BORROWS[$stream]] : [$stream];
    }

    public static function isStream(string $stream): bool
    {
        return array_key_exists($stream, self::STREAMS);
    }

    public static function label(string $stream): string
    {
        return self::STREAMS[$stream]['label'] ?? $stream;
    }

    /** @return array<string, ChannelConfig> */
    public static function all(Tenant $tenant): array
    {
        $raw = $tenant->branding['notify_channels'] ?? [];
        $out = [];

        foreach (self::STREAMS as $stream => $_) {
            $c = is_array($raw[$stream] ?? null) ? $raw[$stream] : null;
            if (! $c || empty($c['chat_id'])) {
                continue;
            }
            $out[$stream] = [
                'chat_id' => (int) $c['chat_id'],
                'title' => (string) ($c['title'] ?? ''),
                'thread_id' => isset($c['thread_id']) && $c['thread_id'] !== null ? (int) $c['thread_id'] : null,
                'topic_name' => isset($c['topic_name']) && $c['topic_name'] !== '' ? (string) $c['topic_name'] : null,
                'is_forum' => (bool) ($c['is_forum'] ?? false),
                'staff_review' => (bool) ($c['staff_review'] ?? false),
            ];
        }

        return $out;
    }

    /** @return ChannelConfig|null */
    public static function for(Tenant $tenant, string $stream): ?array
    {
        return self::all($tenant)[$stream] ?? null;
    }

    /** @param  ChannelConfig  $config */
    public static function put(Tenant $tenant, string $stream, array $config): void
    {
        if (! self::isStream($stream)) {
            return;
        }
        $branding = $tenant->branding ?? [];
        $channels = is_array($branding['notify_channels'] ?? null) ? $branding['notify_channels'] : [];
        $channels[$stream] = $config;
        $branding['notify_channels'] = $channels;
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    public static function forget(Tenant $tenant, string $stream): void
    {
        $branding = $tenant->branding ?? [];
        $channels = is_array($branding['notify_channels'] ?? null) ? $branding['notify_channels'] : [];
        unset($channels[$stream]);
        $branding['notify_channels'] = $channels;
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /**
     * Point one stream at a topic inside the chat it already uses (or back at the chat itself).
     *
     * Separate from put() because everything else about the binding — which chat, its title, whether
     * channel staff may approve receipts — is unchanged by moving between topics, and a caller that
     * has to restate all of it to change one field will eventually restate one of them wrongly.
     */
    public static function setTopic(Tenant $tenant, string $stream, ?int $threadId, ?string $topicName = null): bool
    {
        $config = self::for($tenant, $stream);
        if (! $config) {
            return false;
        }

        $config['thread_id'] = $threadId !== null && $threadId > 0 ? $threadId : null;
        $config['topic_name'] = $config['thread_id'] === null ? null : $topicName;
        self::put($tenant, $stream, $config);

        return true;
    }

    /**
     * Every distinct chat this shop already posts to, newest binding last.
     *
     * @return array<int, array{chat_id:int, title:string, is_forum:bool}>
     */
    public static function chats(Tenant $tenant): array
    {
        $chats = [];
        foreach (self::all($tenant) as $config) {
            $chats[$config['chat_id']] = [
                'chat_id' => $config['chat_id'],
                'title' => $config['title'],
                // Once ANY stream has seen this chat as a forum it is one; a binding made before
                // topics were switched on would otherwise keep saying no.
                'is_forum' => $config['is_forum'] || ($chats[$config['chat_id']]['is_forum'] ?? false),
            ];
        }

        return $chats;
    }

    /** The forum supergroup this shop uses, if exactly one is bound — the topic tools need a target. */
    public static function forum(Tenant $tenant): ?array
    {
        foreach (self::chats($tenant) as $chat) {
            if ($chat['is_forum']) {
                return $chat;
            }
        }

        return null;
    }

    /** Flip «staff of the channel may approve» for one stream. Returns the new value. */
    public static function toggleStaffReview(Tenant $tenant, string $stream): bool
    {
        $config = self::for($tenant, $stream);
        if (! $config) {
            return false;
        }
        $config['staff_review'] = ! $config['staff_review'];
        self::put($tenant, $stream, $config);

        return $config['staff_review'];
    }

    /** Which tenant, if any, routes `$stream` to this chat — used to authorise channel taps. */
    public static function streamOwnsChat(Tenant $tenant, string $stream, int|string|null $chatId): bool
    {
        $config = self::for($tenant, $stream);

        return $config !== null && $chatId !== null && (int) $chatId === $config['chat_id'];
    }
}
