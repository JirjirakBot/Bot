<?php

namespace App\Support;

use App\Models\AuditLog;

/**
 * «Whose link is this?» — the answer to a customer who pastes a subscription link that returns 404.
 *
 * A link dies two ways, and neither left a trace: «تعویض لینک» overwrote `subscription_url` and kept
 * only a timestamp, and a deleted service's row is removed. So an operator holding a dead link could
 * not tell a customer's own old link from a stranger's. Now a rotation keeps the replaced link in the
 * account's `meta['past_links']`, and the deletion audit (MoneyInFlight::recordDeletion) records the
 * link the service had; CustomerSearch and the admin search read both.
 *
 * A link is matched on its credential — the subId / token / uuid segment — not on the whole URL: the
 * same credential is served from more than one host and port, and a customer pastes whichever their
 * app shows.
 */
final class LinkTrace
{
    /** How many replaced links an account keeps; a rotation older than that is not worth the row. */
    public const PAST_LINKS = 5;

    /** Shorter than this is not a credential: «sub», «json», a proxy path — it would match everyone. */
    private const MIN_SEGMENT = 12;

    /** Audit actions a service deletion is written under — see MoneyInFlight::recordDeletion. */
    public const DELETION_ACTIONS = ['service.deleted', 'service.deleted_by_admin'];

    /**
     * The account's meta with the link a rotation replaced kept in `past_links`, newest last.
     *
     * Nothing is kept when there was no link, or the panel handed back the same one (a rotation that
     * changed nothing must not push a live link off the list).
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public static function rememberReplaced(array $meta, ?string $old, ?string $new): array
    {
        $old = trim((string) $old);
        if ($old === '' || $old === trim((string) $new)) {
            return $meta;
        }
        $past = array_values(array_filter(
            is_array($meta['past_links'] ?? null) ? $meta['past_links'] : [],
            fn ($link) => is_string($link) && $link !== $old,
        ));
        $past[] = $old;
        $meta['past_links'] = array_slice($past, -self::PAST_LINKS);

        return $meta;
    }

    /**
     * The credential to look for when a search query is a link, or null when it is not one.
     *
     * A URL gives its last path segment long enough to be a credential — Hiddify's links end in
     * «/{uuid}/sub/» or similar, where the last segment is a format, not the key. A bare token (12+
     * characters, no spaces — what is left after a customer copies only the tail) is used as it is.
     *
     * A lowercase word is never the credential, however long: «full-singbox.json» is a Hiddify format
     * and «mysubscription» an x-ui sub path, and either is in every link on that server. Walking past a
     * short subId onto the path named whichever deleted service came last, and listed every customer.
     */
    public static function needle(string $query): ?string
    {
        $q = trim($query);
        if ($q === '' || preg_match('/\s/u', $q)) {
            return null;
        }

        // «sub.example.com:2096/sub/abc…» — copied without its scheme — is still a URL.
        if (! preg_match('~^[a-z][a-z0-9+.\-]*://~i', $q) && str_contains($q, '/')) {
            $q = 'https://'.ltrim($q, '/');
        }

        if (preg_match('~^[a-z][a-z0-9+.\-]*://~i', $q)) {
            $path = (string) (parse_url($q, PHP_URL_PATH) ?? '');
            $segments = array_values(array_filter(explode('/', $path), fn ($s) => $s !== ''));
            foreach (array_reverse($segments) as $segment) {
                $segment = rawurldecode($segment);
                if (mb_strlen($segment) >= self::MIN_SEGMENT && ! preg_match('/^[a-z._\-]+$/', $segment)) {
                    return $segment;
                }
            }

            return null;
        }

        // A phone number is 12+ characters too, and never a credential.
        return mb_strlen($q) >= self::MIN_SEGMENT && preg_match('/\p{L}/u', $q) ? $q : null;
    }

    /** Is the query a pasted URL — with its scheme, or a host/path copied without one? */
    public static function isUrl(string $query): bool
    {
        $q = trim($query);

        return ! preg_match('/\s/u', $q) && (preg_match('~^[a-z][a-z0-9+.\-]*://~i', $q) === 1 || str_contains($q, '/'));
    }

    /** A LIKE pattern matching `$s` anywhere, its «%» «_» «!» taken as letters (ESCAPE '!'). */
    public static function contains(string $s): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $s).'%';
    }

    /** Deletions a shop did to its OWN servers — the only kind it may trace into its resellers' bots. */
    public const PANEL_DELETES = ['admin:panel', 'platform:panel'];

    /**
     * The newest deletion of a service of this shop whose link carried `$needle`, if one was recorded.
     *
     * `$resellerBots` widens it by exactly one kind of row: a reseller's customer whose service the
     * SHOP removed by deleting its own panel (PANEL_DELETES). Those services ran on the shop's server
     * under the sub-bot's tenant, the shop is who deleted them and who gets asked; anything else in a
     * reseller's bot — the customer's own delete, the reseller's — stays the reseller's business, as
     * every other search keeps it. Across tenants on purpose: the ids are the scope, and the shop's
     * own context would hide the sub-bot's rows.
     *
     * @param  list<int>  $resellerBots
     */
    public static function deletion(int $tenantId, string $needle, array $resellerBots = []): ?AuditLog
    {
        if ($needle === '') {
            return null;
        }
        $grammar = (new AuditLog)->getConnection()->getQueryGrammar();
        $url = $grammar->wrap('changes->subscription_url');
        $token = $grammar->wrap('changes->sub_token');

        return AuditLog::acrossTenants()
            ->where(fn ($w) => $w->where('tenant_id', $tenantId)
                ->when($resellerBots !== [], fn ($w) => $w->orWhere(fn ($r) => $r
                    ->whereIn('tenant_id', $resellerBots)
                    ->whereIn('changes->by', self::PANEL_DELETES))))
            ->whereIn('action', self::DELETION_ACTIONS)
            ->where(fn ($w) => $w->whereRaw("{$url} LIKE ? ESCAPE '!'", [self::contains($needle)])
                ->orWhereRaw("{$token} = ?", [$needle]))
            ->latest('id')
            ->first();
    }

    /** Who a deletion's `by` names, the way an operator says it. */
    public static function deletedBy(string $by): string
    {
        return match ($by) {
            'customer' => 'خود مشتری، از ربات',
            'customer:miniapp' => 'خود مشتری، از مینی‌اپ',
            'admin' => 'ادمین',
            'admin:panel' => 'ادمین، با حذف پنل بدون انتقال سرویس‌ها',
            'platform:panel' => 'مدیر پنل وب، با حذف سرور از پنل مدیریت',
            'reseller:api' => 'نماینده، از طریق API',
            'system:purge' => 'پاک‌سازی خودکار سرویس‌های منقضی',
            'system:cleanup-trials' => 'پاک‌سازی خودکار تست‌های رایگان',
            'refund' => 'بازگشت وجه سفارش',
            default => $by,
        };
    }
}
