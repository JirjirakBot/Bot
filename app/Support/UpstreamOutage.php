<?php

namespace App\Support;

use App\Jobs\SendUpstreamOutageNoticeJob;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;

/**
 * A bot that is up itself but sits under a shop that is not — a reseller bot whose
 * parent's subscription lapsed (Tenant::isOperational walks the ancestors).
 *
 * By design such a bot does nothing: it sells the parent's servers, so it must not go on selling them.
 * But it used to answer its webhook with a bare 403, which left three people in the dark:
 *
 *   · its CUSTOMERS — silence, as if the bot were dead;
 *   · its OWNER, who was never told why the bot went quiet (only
 *     the parent's owner hears about the parent's expiry): a sub-bot under its parent shop, for nine days;
 *   · Telegram, which kept the refused updates queued and retried them, and the deploy report, which
 *     listed the bot as broken on every release.
 *
 * Now the webhook answers 200 (nothing queued, nothing retried), a customer who writes is told once
 * in a while that the bot is unavailable for now, and the owners are told why — from the webhook when
 * they write to their own bot, and by the hourly sweep (bot:upstream-outage) whether or not they do,
 * once a week while it lasts. Nothing is undone: when the parent renews, the bot simply answers again.
 */
final class UpstreamOutage
{
    /** A customer hears «unavailable» at most this often. */
    public const CUSTOMER_EVERY_HOURS = 6;

    /** The owners are reminded this often while the parent stays down. */
    public const OWNER_EVERY_DAYS = 7;

    public const CUSTOMER_TEXT = "⏸ این ربات موقتاً در دسترس نیست.\n\nبه‌زودی دوباره فعال می‌شود؛ سرویس‌ها و موجودی کیف پول شما سر جایش است. لطفاً کمی بعد دوباره سر بزنید.";

    /**
     * The first ancestor that is down, for a bot that is up itself — or null when this bot is not in
     * that state (it is fine, or it is down on its own account). The same walk as isOperational.
     */
    public static function downAncestor(Tenant $tenant): ?Tenant
    {
        if (! $tenant->isActive() || $tenant->isRemoved()) {
            return null;
        }
        $node = $tenant;
        $seen = [(int) $tenant->id => true];
        for ($depth = 0; $depth < 6 && $node->parent_tenant_id !== null; $depth++) {
            $parent = $node->parent;
            if ($parent === null) {
                return null;   // a parent row that is gone: not a lapsed shop to name — the old 403 stands
            }
            if (! $parent->isActive() || $parent->isRemoved()) {
                return $parent;
            }
            if (isset($seen[(int) $parent->id])) {
                return null;
            }
            $seen[(int) $parent->id] = true;
            $node = $parent;
        }

        return null;
    }

    /** What the owners are told: why, and who can bring it back. */
    public static function ownerText(Tenant $tenant, Tenant $down): string
    {
        $who = $down->bot_username ? '@'.$down->bot_username : '«'.$down->name.'»';

        return "⚠️ ربات شما فعلاً به مشتری‌ها پاسخ نمی‌دهد\n\n"
            ."این ربات زیرمجموعهٔ فروشگاه {$who} است و اشتراک آن فروشگاه به پایان رسیده (معلق شده). "
            .'تا وقتی آن اشتراک تمدید نشود، ربات شما هم کار نمی‌کند و مشتری‌هایتان فقط پیام «موقتاً در دسترس نیست» می‌بینند.'
            ."\n\nبرای برگشتن ربات با مدیر {$who} تماس بگیرید. پس از تمدید، ربات خودکار دوباره کار می‌کند و اطلاعات ربات و مشتری‌ها سر جایش است.";
    }

    /**
     * An update to a bot in this state: tell whoever wrote, at most once per window. Queued, so the
     * webhook answers Telegram at once. Only private chats — a group or channel post is nobody's question.
     */
    public static function answer(Tenant $tenant, Tenant $down, array $update): void
    {
        $chat = $update['message']['chat'] ?? $update['edited_message']['chat'] ?? $update['callback_query']['message']['chat'] ?? null;
        $from = (int) ($update['message']['from']['id'] ?? $update['edited_message']['from']['id'] ?? $update['callback_query']['from']['id'] ?? 0);
        if ($from <= 0 || ! is_array($chat) || ($chat['type'] ?? null) !== 'private' || (int) ($chat['id'] ?? 0) !== $from) {
            return;
        }

        $owners = self::owners($tenant);
        if (in_array($from, $owners, true)) {
            if (Cache::add("upstream:owner-chat:{$tenant->id}:{$from}", true, now()->addHours(self::CUSTOMER_EVERY_HOURS))) {
                SendUpstreamOutageNoticeJob::dispatch((int) $tenant->id, $from, self::ownerText($tenant, $down));
            }

            return;
        }
        if (Cache::add("upstream:customer:{$tenant->id}:{$from}", true, now()->addHours(self::CUSTOMER_EVERY_HOURS))) {
            SendUpstreamOutageNoticeJob::dispatch((int) $tenant->id, $from, self::CUSTOMER_TEXT);
        }
    }

    /**
     * The sweep: every bot that is up itself under a shop that is down, its owners told once a week.
     *
     * @return int how many bots' owners were told now
     */
    public static function notifyOwners(): int
    {
        $told = 0;
        $bots = Tenant::query()->where('status', 'active')->whereNull('removed_at')
            ->whereNotNull('parent_tenant_id')->whereNotNull('bot_token')->get();
        foreach ($bots as $tenant) {
            $down = self::downAncestor($tenant);
            $owners = self::owners($tenant);
            if ($down === null || $owners === []
                || ! Cache::add("upstream:owners:{$tenant->id}:{$down->id}", true, now()->addDays(self::OWNER_EVERY_DAYS))) {
                continue;
            }
            foreach ($owners as $owner) {
                SendUpstreamOutageNoticeJob::dispatch((int) $tenant->id, $owner, self::ownerText($tenant, $down));
            }
            $told++;
        }

        return $told;
    }

    /**
     * The Telegram ids that run this bot: its admins, and for a reseller's bot the reseller themself —
     * whose id need not be on the bot's admin list.
     *
     * @return list<int>
     */
    private static function owners(Tenant $tenant): array
    {
        $ids = array_map('intval', (array) ($tenant->branding['admin_ids'] ?? []));
        if ($tenant->reseller_id !== null) {
            $ids[] = (int) ($tenant->owningReseller()->withoutGlobalScopes()->first()?->botUser?->telegram_id ?? 0);
        }

        return array_values(array_unique(array_filter($ids)));
    }
}
