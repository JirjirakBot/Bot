<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Optional «fingerprint / face» confirmation for the mini app's money-moving calls — the server half.
 *
 * ── What Telegram gives, and what it does not ──────────────────────────────────────────────
 *
 * Telegram's `WebApp.BiometricManager` (Bot API 7.2) runs on the phone. It never hands the server a signed
 * statement «this person just passed biometrics»; all it can do is keep a secret string behind the device's
 * biometric and release it to the page only after `authenticate()` succeeds. So the only thing a server can
 * enforce is «the request carries a secret that is released by biometrics», and that is what this does:
 *
 *   1. REGISTER (once per device): the client asks for a secret, the server makes 32 random bytes, keeps only
 *      their sha256 on the customer (`meta.miniapp_biometric`) and returns the secret ONCE. The client stores it with
 *      `BiometricManager.updateBiometricToken(secret)`.
 *   2. PROVE (before each money action): the client runs `BiometricManager.authenticate()`, receives the secret
 *      back and posts it to `biometricProof`. A correct secret is answered with a GRANT — random, valid for
 *      GRANT_SECONDS, usable ONCE, and bound to this customer.
 *   3. ACT: the money call carries `biometricGrant`. The server claims it atomically (the boolean of `Cache::forget` is the claim: only one of two parallel requests
 *      carrying the same grant sees `true`); no grant,
 *      or a spent / expired / foreign one, refuses the call BEFORE anything moves, so the client can prove again
 *      and retry the same confirmation.
 *
 * The grant makes the confirmation fresh: for a customer who REGISTERED earlier, a stolen `initData` alone cannot
 * move money without the secret, and a captured grant is single-use and short-lived. Registration itself is
 * trust-on-first-use: a customer who has registered nothing can register from any fresh session (REGISTER_MAX_AGE),
 * so an attacker holding a fresh session of such a customer can plant their own secret — this protects people who
 * registered before the theft, it does not authenticate the first registration. What it cannot do — and no server-side scheme can — is tell a
 * secret released by a fingerprint from one read earlier by hostile script running inside the mini app's own page.
 * It protects against someone driving a stolen/unlocked session from elsewhere, not against a compromised client.
 *
 * ── Rules ──────────────────────────────────────────────────────────────────────────────────
 *  • Per tenant, OFF by default (SWITCH). Off: nothing here is asked and no call changes.
 *  • On, a customer who has registered nothing is refused with `biometric_setup` (the client shows the
 *    registration flow); one who has is refused with `biometric_required` until a grant is sent.
 *  • A secret replaces another only when the old one is presented (or the customer clears it from the bot's
 *    side with clear()), and REGISTER needs a launch fresher than REGISTER_MAX_AGE seconds.
 *  • FAILED_LIMIT wrong secrets in a quarter hour lock the proof for that customer for LOCK_MINUTES.
 *
 * Guarded calls: the wallet transfer (`wallet`, op `transfer`), the crypto wallet's withdrawal, transfer and sale
 * confirmations (`cryptoExtra`, section savings, ops `wd` / `tr` / `sell`), adding or re-defaulting a sale payout card
 * (`crypto`, ops `card-add` / `card-default`) — the mini app's money-out paths.
 */
final class MiniAppBiometric
{
    public const SWITCH = 'miniapp_biometric';

    public const GRANT_SECONDS = 300;

    public const REGISTER_MAX_AGE = 300;

    public const FAILED_LIMIT = 5;

    public const LOCK_MINUTES = 15;

    private const KEY = 'miniapp_biometric';

    public static function enabled(Tenant $tenant): bool
    {
        return Switches::enabled($tenant, self::SWITCH);
    }

    public static function registered(BotUser $user): bool
    {
        return is_string($user->meta[self::KEY]['hash'] ?? null) && $user->meta[self::KEY]['hash'] !== '';
    }

    /**
     * The refusal for a guarded call, or null when it may go ahead. Consumes the grant when it passes.
     *
     * @return array{error: string, code: string}|null
     */
    public static function refusal(Tenant $tenant, BotUser $user, Request $request): ?array
    {
        if (! self::enabled($tenant)) {
            return null;
        }
        if (! self::registered($user)) {
            return ['error' => 'برای این کار باید اول تأیید با اثر انگشت یا چهره را فعال کنید.', 'code' => 'biometric_setup'];
        }
        $grant = $request->input('biometricGrant');
        if (! is_string($grant) || $grant === '' || ! self::claim(self::grantKey($user, $grant))) {
            return ['error' => 'این کار تأیید با اثر انگشت یا چهره می‌خواهد.', 'code' => 'biometric_required'];
        }

        return null;
    }

    /**
     * Make the secret for a customer; the sha256 is kept, the secret is returned once.
     *
     * @return array{secret: string}|array{error: string, code: string}
     */
    public static function register(Tenant $tenant, BotUser $user, ?string $current): array
    {
        if (self::registered($user) && ! self::matches($user, (string) $current)) {
            return ['error' => 'برای تعویض، باید تأیید قبلی را بدهید.', 'code' => 'biometric_current_required'];
        }

        $secret = Str::random(48);
        $user->update(['meta' => array_merge($user->meta ?? [], [self::KEY => ['hash' => hash('sha256', $secret), 'at' => now()->toIso8601String()]])]);
        AuditLog::record($tenant->id, 'miniapp.biometric_registered', (int) $user->telegram_id, $user);

        return ['secret' => $secret];
    }

    /**
     * A correct secret → a one-time grant. A wrong one counts toward a lock.
     *
     * @return array{grant: string, expiresIn: int}|array{error: string, code: string}
     */
    public static function prove(BotUser $user, string $secret): array
    {
        $lock = 'mab:lock:'.$user->id;
        if (Cache::has($lock)) {
            return ['error' => 'تلاش‌های ناموفق زیاد بود؛ چند دقیقه بعد دوباره امتحان کنید.', 'code' => 'biometric_locked'];
        }
        if (! self::registered($user) || ! self::matches($user, $secret)) {
            $fails = 'mab:fail:'.$user->id;
            Cache::add($fails, 0, 900);
            if ((int) Cache::increment($fails) >= self::FAILED_LIMIT) {
                Cache::put($lock, 1, now()->addMinutes(self::LOCK_MINUTES));
                Cache::forget($fails);
            }

            return ['error' => 'تأیید پذیرفته نشد.', 'code' => 'biometric_invalid'];
        }

        Cache::forget('mab:fail:'.$user->id);
        $grant = Str::random(40);
        Cache::put(self::grantKey($user, $grant), 1, self::GRANT_SECONDS);

        return ['grant' => $grant, 'expiresIn' => self::GRANT_SECONDS];
    }

    /** Forget the customer's secret (from the bot's side — the lost-phone path). */
    public static function clear(Tenant $tenant, BotUser $user, int $actorTelegramId): void
    {
        if (! self::registered($user)) {
            return;
        }
        $user->update(['meta' => array_diff_key($user->meta ?? [], [self::KEY => 1])]);
        AuditLog::record($tenant->id, 'miniapp.biometric_cleared', $actorTelegramId, $user);
    }

    /**
     * Spend a grant exactly once. `has` first because an in-memory cache store keeps an expired key until it is
     * deleted; the boolean of `forget` is the actual claim, so of two parallel requests with one grant only one wins.
     */
    private static function claim(string $key): bool
    {
        return Cache::has($key) && Cache::forget($key);
    }

    private static function matches(BotUser $user, string $secret): bool
    {
        return $secret !== '' && hash_equals((string) $user->meta[self::KEY]['hash'], hash('sha256', $secret));
    }

    private static function grantKey(BotUser $user, string $grant): string
    {
        return 'mab:grant:'.$user->id.':'.hash('sha256', $grant);
    }
}
