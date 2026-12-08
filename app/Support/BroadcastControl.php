<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A broadcast the admin can still reach after pressing «ارسال»: stop it mid-way, or take it back
 * out of the recipients' chats afterwards.
 *
 * «میشه پیام همگانی رو وسط ارسال کنسل کرد؟ یا پاک کرد برا مشتری ها؟» — neither was possible. A
 * broadcast is a chain of hundred-recipient chunks (BroadcastMessageJob) whose batch id is minted
 * inside the queue, long after the admin's «ارسال آغاز شد» message has been drawn. So the handle here
 * is a REF minted at the moment of sending, carried by every chunk of the chain, and named in the
 * buttons: «⛔️ توقف ارسال» under the start message and «🗑 حذف از چت گیرنده‌ها» under the summary.
 *
 * Everything is kept in the cache, per shop: a ref from one shop names nothing in another.
 *
 *  · stop — a flag the chunks read while they send (every few recipients), after which the chain
 *    hands on to nobody and the summary says it was stopped;
 *  · delete — each chunk records the message id it delivered to each chat; a delete job walks the
 *    record and deletes. Telegram lets a bot delete its own messages in a private chat for 48 hours,
 *    so the record lives that long and the button refuses after it.
 */
final class BroadcastControl
{
    /** Telegram's own limit on a bot deleting its messages in a private chat. */
    public const DELETE_WINDOW_HOURS = 48;

    /** Every chunk checks the stop flag this often, in recipients: a cache read, not one per send. */
    public const STOP_CHECK_EVERY = 10;

    /** A new broadcast's handle, remembered with the moment it was sent. */
    public static function mint(int $tenantId): string
    {
        $ref = Str::lower(Str::random(12));
        Cache::put(self::key($tenantId, $ref, 'meta'), ['at' => now()->timestamp], now()->addHours(self::DELETE_WINDOW_HOURS + 24));

        return $ref;
    }

    /** @return array{at:int, finished?:bool}|null this shop's broadcast, if the ref is one */
    public static function find(int $tenantId, string $ref): ?array
    {
        if (! preg_match('/^[a-z0-9]{12}$/', $ref)) {
            return null;
        }
        $meta = Cache::get(self::key($tenantId, $ref, 'meta'));

        return is_array($meta) ? $meta : null;
    }

    /** The summary has gone: «⛔️ توقف» on the old start message must say so, not claim a stop. */
    public static function finish(int $tenantId, ?string $ref): void
    {
        if ($ref === null || ($meta = self::find($tenantId, $ref)) === null) {
            return;
        }
        Cache::put(self::key($tenantId, $ref, 'meta'), ['finished' => true] + $meta, now()->addHours(self::DELETE_WINDOW_HOURS + 24));
    }

    public static function stop(int $tenantId, string $ref): void
    {
        Cache::put(self::key($tenantId, $ref, 'stop'), true, now()->addHours(self::DELETE_WINDOW_HOURS + 24));
    }

    public static function stopped(int $tenantId, ?string $ref): bool
    {
        return $ref !== null && Cache::has(self::key($tenantId, $ref, 'stop'));
    }

    /**
     * One chunk's deliveries: chat id => message id. Merged, so a retried chunk adds to its first run.
     *
     * @param  array<int, int>  $delivered
     */
    public static function record(int $tenantId, ?string $ref, int $seq, array $delivered): void
    {
        if ($ref === null || $seq <= 0 || $delivered === []) {
            return;
        }
        $ttl = now()->addHours(self::DELETE_WINDOW_HOURS);
        $key = self::key($tenantId, $ref, "msgs:{$seq}");
        Cache::put($key, (array) Cache::get($key, []) + $delivered, $ttl);

        // Telegram's 48 hours run from the message, not from the tap: a broadcast that waited its turn
        // behind another for an hour still has its whole window.
        Cache::add(self::key($tenantId, $ref, 'first'), now()->timestamp, now()->addHours(self::DELETE_WINDOW_HOURS + 24));

        $last = self::key($tenantId, $ref, 'chunks');
        if ((int) Cache::get($last, 0) < $seq) {
            Cache::put($last, $seq, $ttl);
        }
    }

    /**
     * Every recorded delivery, chunk by chunk.
     *
     * @return \Generator<int, array<int, int>> chunk number => (chat id => message id)
     */
    public static function deliveries(int $tenantId, string $ref): \Generator
    {
        $chunks = (int) Cache::get(self::key($tenantId, $ref, 'chunks'), 0);
        for ($seq = 1; $seq <= $chunks; $seq++) {
            $map = Cache::get(self::key($tenantId, $ref, "msgs:{$seq}"));
            if (is_array($map) && $map !== []) {
                yield $seq => $map;
            }
        }
    }

    /** The record is spent once deleted: a second delete would only report failures. */
    public static function forget(int $tenantId, string $ref): void
    {
        $chunks = (int) Cache::get(self::key($tenantId, $ref, 'chunks'), 0);
        for ($seq = 1; $seq <= $chunks; $seq++) {
            Cache::forget(self::key($tenantId, $ref, "msgs:{$seq}"));
        }
        Cache::forget(self::key($tenantId, $ref, 'chunks'));
    }

    public static function forgetChunk(int $tenantId, string $ref, int $seq): void
    {
        Cache::forget(self::key($tenantId, $ref, "msgs:{$seq}"));
    }

    public static function hasDeliveries(int $tenantId, ?string $ref): bool
    {
        if ($ref === null) {
            return false;
        }
        $chunks = (int) Cache::get(self::key($tenantId, $ref, 'chunks'), 0);
        for ($seq = 1; $seq <= $chunks; $seq++) {
            if (Cache::has(self::key($tenantId, $ref, "msgs:{$seq}"))) {
                return true;
            }
        }

        return false;
    }

    /** Can this broadcast still be deleted from the chats it reached? */
    public static function deletable(int $tenantId, string $ref): bool
    {
        $meta = self::find($tenantId, $ref);
        $from = (int) (Cache::get(self::key($tenantId, $ref, 'first')) ?? ($meta['at'] ?? 0));

        return $meta !== null
            && now()->timestamp - $from < self::DELETE_WINDOW_HOURS * 3600
            && self::hasDeliveries($tenantId, $ref);
    }

    /** Claim the one delete run this broadcast gets; false when one already started. */
    public static function claimDelete(int $tenantId, string $ref): bool
    {
        return Cache::add(self::key($tenantId, $ref, 'deleting'), true, now()->addHours(self::DELETE_WINDOW_HOURS + 24));
    }

    /** Let the delete be started again — the run that held it could not finish. */
    public static function releaseDelete(int $tenantId, string $ref): void
    {
        Cache::forget(self::key($tenantId, $ref, 'deleting'));
    }

    private static function key(int $tenantId, string $ref, string $part): string
    {
        return "bcast-ref:{$tenantId}:{$ref}:{$part}";
    }
}
