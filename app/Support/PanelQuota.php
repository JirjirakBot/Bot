<?php

namespace App\Support;

use App\Models\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «چقدر اجازه داریم روی این سرور حجم بفروشیم» — the panel's sellable-volume ceiling.
 *
 * A shop that rents capacity on somebody else's panel has bought a finite traffic package on it. The
 * bot used to know nothing about that number, so the only way to stop selling before the upstream
 * cut the seller off was to notice in time and switch «نمایش در فروشگاه» off by hand — with the
 * trial, which is the cheapest way to burn a package, left running either way.
 *
 * ── The meter counts what we HAND OUT, not what customers use ────────────────────────────────
 *
 * `sold_gb` rises when a service is given volume on this panel: a purchase, a trial, an emergency
 * config, a top-up, a renewal that restores the quota, an operator's manual adjustment, and a
 * service that moves ONTO the panel. It is deliberately cumulative and it never falls on its own,
 * because the seller's package is spent at allocation time — a customer who expires with 40 GB
 * unused does not hand those gigabytes back to the seller's upstream purchase. What a seller
 * actually does when they buy more capacity is a single tap: «صفر کردن مصرف».
 *
 * Under-counting is the safe direction and is why every writer is one line at the point volume is
 * granted rather than a derived query: a missed site leaves the panel selling exactly as it did
 * before this existed, while a derived «currently allocated» sum would quietly re-open a panel the
 * moment a service expired — and blow through a package that is gone.
 *
 * ── What exhaustion does, and what it deliberately does not ──────────────────────────────────
 *
 * An exhausted panel drops out of the shop (ServiceTargets, which every sale and every failover
 * attempt is filtered through) and out of the free-test menu. It does NOT touch the accounts already
 * on it: they keep working, they keep syncing, and they can still be renewed by the same
 * `status`-vs-`shop_hidden`-vs-trial-list separation Panel::sellsInShop() documents. Exhaustion is a
 * fourth reason to stop SELLING from a server, on the same footing as the seller switching it off —
 * not a reason to break what is on it.
 */
final class PanelQuota
{
    /**
     * The smallest delta worth metering. Not a threshold for «spent» — see exhausted().
     *
     * `sale_quota_gb`/`sold_gb` are `decimal(14,3)`, so a gigabyte figure below this rounds to zero
     * in the column anyway and a write of it would be a query that changes nothing.
     */
    private const EPSILON = 0.001;

    /** The panel's ceiling in gigabytes, or null when the seller has not set one. */
    public static function limitGb(Panel $panel): ?float
    {
        $limit = $panel->sale_quota_gb;

        return $limit !== null && (float) $limit > 0 ? (float) $limit : null;
    }

    /** How much has been handed out on this panel so far. */
    public static function soldGb(Panel $panel): float
    {
        return max(0.0, (float) ($panel->sold_gb ?? 0));
    }

    /** What is left of the ceiling, or null when there is no ceiling. */
    public static function remainingGb(Panel $panel): ?float
    {
        $limit = self::limitGb($panel);

        return $limit === null ? null : max(0.0, $limit - self::soldGb($panel));
    }

    /**
     * Has this panel used up the volume the seller may sell on it?
     *
     * `<= 0`, deliberately, and NOT `< EPSILON`: this is the in-memory twin of the SQL clause in
     * withinQuota() (`sold_gb < sale_quota_gb`), and the two are asked about the same panel on the
     * same tap — the buy menu picks servers in SQL and the location check re-asks in PHP. An epsilon
     * on one side only made them disagree for a panel sitting exactly one 0.001 GB step short of its
     * ceiling: the menu offered the server and then every plan inside it answered «no locations»,
     * which reads as a broken shop rather than a full quota. Both columns are decimal(14,3), so
     * equal values subtract to exactly 0.0 and a real gap is never smaller than one step.
     */
    public static function exhausted(Panel $panel): bool
    {
        $remaining = self::remainingGb($panel);

        return $remaining !== null && $remaining <= 0;
    }

    /**
     * Panels that still have room to sell — the SQL half, for the sale predicate.
     *
     * Written with whereColumn rather than a JSON comparison on purpose; see the migration.
     */
    public static function withinQuota(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereNull('panels.sale_quota_gb')
            ->orWhere('panels.sale_quota_gb', '<=', 0)
            ->orWhereColumn('panels.sold_gb', '<', 'panels.sale_quota_gb'));
    }

    /**
     * Meter volume granted on a panel.
     *
     * An UPDATE with an expression, not a read-modify-write: two purchases confirmed in the same
     * second are two jobs on two Horizon workers, and `$panel->sold_gb + $gb` would lose one of
     * them — silently, and in the direction that oversells.
     *
     * Best-effort by design. A service that exists must never be reported as failed because its
     * meter could not be written, so this reports and returns instead of throwing into a
     * provisioning path that has already created the customer's account.
     */
    public static function record(?Panel $panel, ?float $gb): void
    {
        if ($panel === null || $gb === null || abs($gb) < self::EPSILON) {
            return;
        }

        try {
            $before = self::soldGb($panel);

            Panel::whereKey($panel->id)->update([
                'sold_gb' => DB::raw('COALESCE(sold_gb, 0) + '.self::literal($gb)),
            ]);

            // Floored in a second statement rather than with GREATEST/MAX inside the first: MySQL's
            // two-argument maximum is GREATEST and sqlite's is MAX, so either spelling would work in
            // production and fail in the test suite (or the reverse). An operator taking volume back
            // off a service must not be able to adjust the meter negative and then sell past the
            // ceiling with it.
            Panel::whereKey($panel->id)->where('sold_gb', '<', 0)->update(['sold_gb' => 0]);

            $panel->refresh();

            self::alertIfSpent($panel, $before);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Put the meter back to zero — the seller has bought more capacity on this server. */
    public static function reset(Panel $panel): void
    {
        $panel->update(['sold_gb' => 0]);
        $panel->refresh();
    }

    /**
     * Tell the admins the moment a panel stops selling, once.
     *
     * The whole feature is worthless if the seller learns about it the way they learned about the
     * upstream cut-off — by a customer complaining. Fired on the CROSSING (the write that took it
     * over the line) so a busy panel does not repeat it on every subsequent attempt.
     */
    private static function alertIfSpent(Panel $panel, float $before): void
    {
        $limit = self::limitGb($panel);
        if ($limit === null || $before >= $limit || ! self::exhausted($panel)) {
            return;
        }

        $tenant = $panel->tenant;
        if (! $tenant) {
            return;
        }

        AdminNotifier::send(
            $tenant,
            "⛔️ سهمیهٔ فروش این سرور تمام شد\n".Ui::RULE."\n"
            ."🖥 سرور: {$panel->name}\n"
            .'📦 سهمیه: '.Ui::gb($limit)." گیگ\n"
            .'📤 فروخته‌شده: '.Ui::gb(self::soldGb($panel))." گیگ\n\n"
            .'از این پس این سرور در فروشگاه و در تست رایگان نمایش داده نمی‌شود. '
            .'سرویس‌های فعلی رویش دست‌نخورده کار می‌کنند.'."\n"
            .'اگر حجم تازه خریده‌اید، شمارنده را از همین‌جا صفر کنید.',
            // The old text named the path — «تنظیمات پیشرفتهٔ پنل ← سهمیهٔ فروش» — which is a
            // navigation instruction standing in for a button, on the one alert that stops the shop
            // selling on a server.
            InlineKeyboardMarkup::make()->addRow(
                NoticeAction::button('🖥 تنظیمات این سرور', "apanel:{$panel->id}"),
            ),
            stream: 'ops',
        );
    }

    /**
     * The delta as a SQL literal.
     *
     * Bindings are not usable inside DB::raw, so the value is rendered — and it is rendered from a
     * float that has already been cast, through sprintf with a fixed precision, so nothing but
     * digits, a dot and a sign can reach the statement.
     */
    private static function literal(float $gb): string
    {
        return sprintf('%.3F', $gb);
    }
}
