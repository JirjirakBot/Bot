<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A pause on guessing codes — gift cards, discount codes — after too many wrong ones.
 *
 * Both are a short word a seller chose («WELCOME», «NOROOZ», «VIP50») standing in front of money,
 * and both steps re-arm themselves after a miss so a customer can fix a typo in place. Without a
 * limit that is also a free oracle: a script could walk a dictionary through the bot at whatever pace
 * the flood limiter allowed. Counted per PERSON (Telegram id) on the shop's catalogue, and per kind,
 * so a mistyped gift card does not cost anybody their discount code.
 */
final class CodeGuesses
{
    /** Wrong codes one person may try in a shop before guessing is paused. */
    public const MAX_MISSES = 10;

    /** How long the pause lasts, and the window the misses are counted in. */
    public const WINDOW_SECONDS = 3600;

    /**
     * Not «an hour» and not «in a row»: the window opens at the FIRST miss, so the pause can end any
     * minute up to an hour, and the misses are counted wherever they fell inside it.
     */
    public const BLOCKED_TEXT = '⏳ تعداد کدهای اشتباه از حد مجاز گذشت. لطفاً کمی بعد (حداکثر یک ساعت) دوباره امتحان کنید.';

    public static function blocked(string $kind, Tenant $source, BotUser $user): bool
    {
        return RateLimiter::tooManyAttempts(self::key($kind, $source, $user), self::MAX_MISSES);
    }

    /** One wrong code. A right one does not wipe the count: a hit among guesses is still guessing. */
    public static function miss(string $kind, Tenant $source, BotUser $user): void
    {
        RateLimiter::hit(self::key($kind, $source, $user), self::WINDOW_SECONDS);
    }

    private static function key(string $kind, Tenant $source, BotUser $user): string
    {
        return "{$kind}miss:".$source->id.':'.$user->telegram_id;
    }
}
