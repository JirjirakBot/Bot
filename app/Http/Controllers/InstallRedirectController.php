<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Support\BotSubscription;
use App\Support\ClientApps;
use App\Support\Journey;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * The https hop between a Telegram button and a VPN client's own URL scheme (see ClientApps for why
 * the hop has to exist at all).
 *
 * It renders a page rather than answering `302 Location: v2box://…` because a bare redirect is
 * where this feature quietly stops working: these buttons open inside Telegram's in-app browser,
 * whose handling of an unknown scheme in a redirect is inconsistent across platforms — on several
 * it neither hands off nor reports anything, so the customer taps and watches a blank page. The
 * page attempts the hand-off itself and then still has somewhere to stand: a store link for the
 * customer who has not installed the app, and the raw link to copy for the one whose client is not
 * on the list at all.
 */
class InstallRedirectController extends Controller
{
    public function __invoke(Request $request, string $app, string $token): View
    {
        // The token is the credential (same one the subscription itself is keyed on), so this is a
        // plain lookup with no user context — and it must not be able to match the accounts whose
        // token was never minted. The route pattern already rejects a short/blank token; the
        // whereNotNull is the belt to that braces.
        $account = Account::query()
            ->whereNotNull('sub_token')
            ->where('sub_token', $token)
            ->with('tenant')
            ->first();

        abort_if($account === null, 404);

        $tenant = $account->tenant;
        abort_if($tenant === null || ! ClientApps::isEnabled($tenant, $app), 404);

        $target = ClientApps::target(
            $app,
            (string) BotSubscription::deliveredUrl($account),
            $account->displayName(),
        );

        // No usable subscription URL — the panel delivers per-config URIs only. Nothing to hand off.
        abort_if($target === null, 404);

        [$label] = ClientApps::APPS[$app];

        // The page was opened: the customer tried to import. Recorded as exactly that — an attempt,
        // never as «connected», which only the customer's own answer to the check-in can say. The
        // token and URL stay out of it; the row carries ids only.
        Journey::mark((int) $account->tenant_id, (int) $account->bot_user_id, Journey::IMPORT, (int) $account->id);

        return view('install', [
            'app' => $app,
            'label' => $label,
            'target' => $target,
            'store' => ClientApps::STORES[$app] ?? null,
            'sub' => (string) BotSubscription::deliveredUrl($account),
            'brand' => $tenant->brandName(),
        ]);
    }
}
