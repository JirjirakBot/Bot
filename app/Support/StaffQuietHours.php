<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * Not waking the seller at three in the morning for something that can wait until nine.
 *
 * A shop's staff alerts all arrive the same way: one Telegram message per event, at the moment it
 * happens. That is right for a customer waiting to be served and wrong for «موجودی پلن کم شد» — and
 * because they share one channel, the seller's only lever was to mute the channel, which switches
 * off the urgent ones too. Every shop that grows past a few sales a day ends up doing exactly that,
 * and after it the notification system is decoration.
 *
 * ── Held, not buffered ──────────────────────────────────────────────────────────────────────
 *
 * The obvious design is a digest: hold everything, send one summary in the morning. It is the wrong
 * one here. A digest has to store messages, flush them on a cron, and survive that cron failing — and
 * the thing it would be storing is a message whose whole value is the BUTTON on it («💬 مشاهده و
 * پاسخ», «📦 افزایش موجودی»), which a summary line cannot carry.
 *
 * So quiet hours simply do not send the quiet streams, and nothing is stored. That is only honest
 * because the backlog is now visible without them: AdminInbox puts every waiting item on the admin
 * root as «📌 امروز», the hub rows carry counts, and the ticket queue marks anything past the shop's
 * own SLA. The morning summary already exists — it is the screen the operator opens anyway.
 *
 * ── What is held, and what never is ─────────────────────────────────────────────────────────
 *
 * Only `ops` — stock, capacity, health, housekeeping — is held, because every one of those is a
 * thing the operator acts on at a desk. Everything else goes out whatever the hour: `orders` and
 * `tickets` are a person waiting on the other end; `sales` is money that just arrived, which nobody
 * has ever asked to hear about later; and `reports` is a digest that runs ONCE, on a schedule, so a
 * hold would not delay it but delete it — a shop whose quiet window covered 08:00 would simply never
 * receive its morning report. A shop that wants none of these at night wants the channel muted,
 * which is theirs to do.
 *
 * Stated as the one stream that IS held rather than the list that is not, so that a stream added
 * later is loud by default and has to be put here on purpose.
 */
final class StaffQuietHours
{
    /** The streams the window applies to. See the class note. */
    private const HELD = ['ops'];

    /**
     * @return array{enabled:bool, from:int, to:int}
     */
    public static function forTenant(Tenant $tenant): array
    {
        $raw = $tenant->branding['staff_quiet'] ?? [];

        return [
            'enabled' => (bool) ($raw['enabled'] ?? false),
            'from' => max(0, min(23, (int) ($raw['from'] ?? 23))),
            'to' => max(0, min(23, (int) ($raw['to'] ?? 9))),
        ];
    }

    public static function save(Tenant $tenant, array $settings): void
    {
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], [
            'staff_quiet' => array_merge(self::forTenant($tenant), $settings),
        ])]);
        $tenant->refresh();
    }

    /**
     * Should this stream be held right now?
     *
     * A null stream is a DM to the admins, which is only ever used for something addressed to a
     * specific person — never held.
     */
    public static function holds(Tenant $tenant, ?string $stream, ?Carbon $at = null): bool
    {
        if ($stream === null || ! in_array($stream, self::HELD, true)) {
            return false;
        }

        $settings = self::forTenant($tenant);
        if (! $settings['enabled']) {
            return false;
        }

        return self::inWindow((int) ($at ?? now())->hour, $settings['from'], $settings['to']);
    }

    /**
     * Is `$hour` inside the window?
     *
     * The window wraps midnight, which is the whole point of it — 23 → 9 is the ordinary setting, and
     * a naive `from <= h && h < to` makes that window empty.
     */
    public static function inWindow(int $hour, int $from, int $to): bool
    {
        if ($from === $to) {
            return false;   // a zero-width window is «off», not «always»
        }

        return $from < $to
            ? ($hour >= $from && $hour < $to)
            : ($hour >= $from || $hour < $to);
    }

    /** «۲۳ تا ۹» — or «خاموش». */
    public static function label(Tenant $tenant): string
    {
        $s = self::forTenant($tenant);

        return $s['enabled']
            ? Num::persian((string) $s['from']).' تا '.Num::persian((string) $s['to'])
            : 'خاموش';
    }
}
