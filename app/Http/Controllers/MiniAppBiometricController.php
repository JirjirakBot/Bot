<?php

namespace App\Http\Controllers;

use App\Support\MiniAppBiometric;
use App\Support\TelegramWebAppAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The server half of the mini app's optional biometric confirmation — see Support\MiniAppBiometric for the
 * scheme, its guarantees and its limits. Client contract (all POST /app/{slug}/api/<name>, signed initData):
 *
 *  • `biometricStatus`   → {enabled, registered, grantSeconds}. `enabled` false: the shop does not ask; skip all.
 *  • `biometricRegister` → body `current` (the old secret, only when replacing one) → {secret}. Store it with
 *                          `BiometricManager.updateBiometricToken(secret)`. Needs a launch under 5 minutes old.
 *  • `biometricProof`    → body `secret` (released by `BiometricManager.authenticate()`) → {grant, expiresIn}.
 *  • then, on the money call, `biometricGrant: <grant>` — wallet transfer (`wallet`, op `transfer`) and
 *    `cryptoExtra` savings confirms for withdrawals and transfers. Refusals carry `code`:
 *    `biometric_setup` (register first), `biometric_required` (prove, then retry), `biometric_locked`.
 */
class MiniAppBiometricController extends MiniAppController
{
    public function biometricStatus(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        return response()->json([
            'ok' => true,
            'enabled' => MiniAppBiometric::enabled($tenant),
            'registered' => MiniAppBiometric::registered($user),
            'grantSeconds' => MiniAppBiometric::GRANT_SECONDS,
        ]);
    }

    public function biometricRegister(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        if (! MiniAppBiometric::enabled($tenant)) {
            return response()->json(['error' => 'تأیید با اثر انگشت در این فروشگاه فعال نیست.', 'code' => 'biometric_off'], 403);
        }
        // A launch this fresh: someone holding only an old signed payload cannot plant their own secret.
        if (! TelegramWebAppAuth::validate(self::text($request, 'initData'), (string) $tenant->bot_token, MiniAppBiometric::REGISTER_MAX_AGE)) {
            return response()->json(['error' => 'برای فعال‌سازی، مینی‌اپ را دوباره باز کنید.', 'code' => 'biometric_stale'], 403);
        }

        $result = MiniAppBiometric::register($tenant, $user, self::text($request, 'current') ?: null);

        return isset($result['error'])
            ? response()->json($result, 403)
            : response()->json(['ok' => true] + $result);
    }

    public function biometricProof(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        if (! MiniAppBiometric::enabled($tenant)) {
            return response()->json(['ok' => true, 'enabled' => false]);
        }

        $result = MiniAppBiometric::prove($user, self::text($request, 'secret'));

        return isset($result['error'])
            ? response()->json($result, $result['code'] === 'biometric_locked' ? 429 : 403)
            : response()->json(['ok' => true] + $result);
    }
}
