<?php

namespace App\Panels\Concerns;

use DateTimeInterface;

/**
 * The Marzban lineage's `on_hold` user — «شروع از اولین اتصال» — through the writes that follow a sale.
 *
 * Marzban, PasarGuard and Rebecca share the same two rules (read in the source of v0.8.4, v5.6.0 and
 * v1.13.1), and both cost somebody money when ignored:
 *
 *  - On the first connection the panel writes `expire = now + on_hold_expire_duration`, over whatever
 *    `expire` held. A renewal or extra days written as a date on a held user are gone at that moment.
 *  - `status: active` on a held user drops the hold without writing any `expire`: a thirty-day
 *    service that never ends.
 *
 * So a held user has its hold lengthened instead of a date written, and goes back to `on_hold`, not to
 * `active`, when it is switched on again.
 */
trait KeepsFirstUseHold
{
    /** Still waiting for its first connection — a paused one included: the panel keeps its hold. */
    private static function isHeld(array $u): bool
    {
        return in_array($u['status'] ?? null, ['on_hold', 'disabled'], true)
            && empty($u['expire'])
            && (int) ($u['on_hold_expire_duration'] ?? 0) > 0;
    }

    /**
     * What an extension writes. Never a shorter hold than the user already has.
     *
     * @return array<string, int>
     */
    private static function extendFields(array $u, DateTimeInterface $newExpiry): array
    {
        if (! self::isHeld($u)) {
            return ['expire' => $newExpiry->getTimestamp()];
        }

        return ['on_hold_expire_duration' => max(
            $newExpiry->getTimestamp() - now()->getTimestamp(),
            (int) $u['on_hold_expire_duration'],
        )];
    }

    /**
     * What switching a user on writes.
     *
     * @return array<string, mixed>
     */
    private static function enableFields(array $u): array
    {
        return self::isHeld($u)
            ? ['status' => 'on_hold', 'on_hold_expire_duration' => (int) $u['on_hold_expire_duration']]
            : ['status' => 'active'];
    }
}
