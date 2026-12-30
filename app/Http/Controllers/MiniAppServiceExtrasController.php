<?php

namespace App\Http\Controllers;

use App\Bot\Screens\ServiceMigrationScreen;
use App\Bot\Screens\ServiceTopUpScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Services\Provisioning\ProvisioningService;
use App\Support\DeviceMode;
use App\Support\Jalali;
use App\Support\LocationChange;
use App\Support\MigrationTargets;
use App\Support\MiniAppInvoice;
use App\Support\MoneyInFlight;
use App\Support\Num;
use App\Support\PremiumEmoji;
use App\Support\TopUpPresets;
use App\Support\TransferRules;
use App\Support\UserCount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * What a customer buys for, or does to, a service they already own — in the mini app (v2): extra
 * volume, days and users, and the move to another server.
 *
 * Both flows are the bot's own and neither is a new money path. An add-on is the order
 * ServiceTopUpScreen mints, a move is the one ServiceMigrationScreen mints; the app stamps it
 * (MiniAppInvoice) and returns the invoice, and the customer pays it with `checkoutPay` like any
 * other — wallet, with every guard that endpoint has. Nothing here debits, creates a Payment or
 * calls markPaid for a priced order. The one exception is the free move: the bot provisions it on
 * the tap without an invoice, because there is nothing to pay, and so does this.
 *
 * The rules are not restated. Whether a service may be sold volume, days or users, what a move
 * costs and what survives it are the screens' public methods, which the bot's own buttons call.
 */
class MiniAppServiceExtrasController extends MiniAppController
{
    /** How long an untouched add-on or move invoice for the same thing is handed back instead of a new one. */
    private const REUSE_MINUTES = 30;

    /** The add-on kind a request names → the screen's order key and the invoice kind. */
    private const KINDS = ['gb' => 'add_gb', 'days' => 'add_days', 'users' => 'add_users'];

    // ── add-ons ─────────────────────────────────────────────────────────

    /** What can be bought on one service, per kind, with the bot's own refusal when it cannot. */
    public function addons(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (! $account = $this->ownAccount($tenant, $user, self::scalar($request, 'service'))) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }

        $screen = app(ServiceTopUpScreen::class);
        $hwid = DeviceMode::isHwid($account->panel);
        $current = (int) ($account->ip_limit ?? 0);

        $volumeWhy = $screen->volumeRefusal($account);
        $daysWhy = $screen->daysRefusal($account);
        $usersWhy = $screen->usersRefusal($tenant, $account);

        return response()->json([
            'ok' => true,
            'service' => $this->brief($account),
            'volume' => [
                'offered' => $volumeWhy === null,
                'reason' => $volumeWhy,
                'code' => $this->reasonCode($volumeWhy),
                'unitPrice' => $volumeWhy === null ? $screen->volumeUnitPrice($tenant, $user, $account) : null,
                // The shop's brackets, so the page prices an amount as the invoice will (empty: one flat price).
                'tiers' => $volumeWhy === null ? $screen->volumeTiers($tenant, $user, $account) : [],
                'presets' => TopUpPresets::get($tenant, TopUpPresets::GB),
                'min' => 1,
                'max' => TopUpPresets::range(TopUpPresets::GB)[1],
            ],
            'days' => [
                'offered' => $daysWhy === null,
                'reason' => $daysWhy,
                'code' => $this->reasonCode($daysWhy),
                'unitPrice' => $daysWhy === null ? $screen->daysUnitPrice($tenant, $account) : null,
                'tiers' => $daysWhy === null ? $screen->daysTiers($tenant, $account) : [],
                'presets' => TopUpPresets::get($tenant, TopUpPresets::DAYS),
                'min' => 1,
                'max' => TopUpPresets::range(TopUpPresets::DAYS)[1],
            ],
            'users' => [
                'offered' => $usersWhy === null,
                'reason' => $usersWhy,
                'code' => $this->reasonCode($usersWhy),
                'unitPrice' => $usersWhy === null ? $screen->userUnitPrice($tenant) : null,
                'presets' => ServiceTopUpScreen::USER_PRESETS,
                'min' => 1,
                'max' => 100,
                'current' => $current,
                // On a panel that enforces HWID the same number is a device cap and must say so
                // (DeviceMode::customerLine) — or a customer on a third device is refused by a limit
                // the screen described as something else.
                'hwid' => $hwid,
                'noun' => $hwid ? 'دستگاه' : 'کاربر',
                'title' => $hwid ? 'افزایش تعداد دستگاه (HWID)' : 'افزایش اتصال هم‌زمان (کاربر)',
                'currentLine' => $hwid ? "تعداد دستگاه فعلی: {$current} دستگاه" : "اتصال هم‌زمان فعلی: {$current} کاربر",
            ],
        ]);
    }

    /** Mint the invoice for an add-on: `kind` is gb|days|users, `amount` how many. */
    public function addonOrder(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $kind = self::text($request, 'kind');
        if (! isset(self::KINDS[$kind])) {
            return response()->json(['error' => 'نوع افزونه نامعتبر است.', 'code' => 'kind'], 422);
        }
        if (! $account = $this->ownAccount($tenant, $user, self::scalar($request, 'service'))) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }

        $lock = Cache::lock('miniapp:addon:'.$user->id, 10);
        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
        }

        try {
            $screen = app(ServiceTopUpScreen::class);

            // The menu's refusal first, as the bot asks it, then the amount — the builder repeats both.
            $why = match ($kind) {
                'gb' => $screen->volumeRefusal($account),
                'days' => $screen->daysRefusal($account),
                default => $screen->usersRefusal($tenant, $account),
            };
            if ($why !== null) {
                // «Closed» is the shop's or the server's switch. The users sentence is also the answer for
                // a service that simply has no device cap to raise, which is the service's state instead.
                $closed = in_array($why, [ServiceTopUpScreen::GB_OFF, ServiceTopUpScreen::DAYS_OFF, ServiceTopUpScreen::USERS_OFF], true)
                    && ! ($kind === 'users' && $screen->userUnitPrice($tenant) > 0 && UserCount::afterOpenOn($tenant, $account));

                return response()->json(['error' => $why, 'code' => $closed ? 'off' : 'refused'], $closed ? 403 : 422);
            }

            [$min, $max, $invalid] = match ($kind) {
                'gb' => [1, 10000, ServiceTopUpScreen::INVALID_GB],
                'days' => [1, 3650, ServiceTopUpScreen::INVALID_DAYS],
                default => [1, 100, ServiceTopUpScreen::INVALID_USERS],
            };
            $amount = Num::wholeOrNull(Num::normalize(self::text($request, 'amount')));
            if ($amount === null || $amount < $min || $amount > $max) {
                return response()->json(['error' => $invalid, 'code' => 'amount'], 422);
            }

            $key = self::KINDS[$kind];
            $price = match ($kind) {
                'gb' => $screen->volumePrice($tenant, $account, $user, $amount),
                'days' => $screen->daysPrice($tenant, $account, $user, $amount),
                default => $screen->usersPrice($tenant, $user, $amount),
            };

            // Opening the sheet twice, or a retry after a response that never arrived, must not leave
            // a second invoice behind. Reused only at
            // the price it would be minted at today.
            $order = Order::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)
                ->where('type', 'topup')->where('status', 'pending')
                ->where('meta->checkout', MiniAppInvoice::VIA)
                ->where('meta->checkout_kind', $key)
                ->where('meta->account_id', $account->id)
                ->where('meta->'.$key, $amount)
                ->where('amount', $price)
                ->where('created_at', '>=', now()->subMinutes(self::REUSE_MINUTES))
                ->whereDoesntHave('payments')
                ->latest('id')->first();
            $reused = $order !== null;

            if (! $order) {
                $order = match ($kind) {
                    'gb' => $screen->mintVolumeOrder($tenant, $account, $user, $amount),
                    'days' => $screen->mintDaysOrder($tenant, $account, $user, $amount),
                    default => $screen->mintUsersOrder($tenant, $account, $user, $amount),
                };
                if (! $order) {
                    return response()->json(['error' => $invalid, 'code' => 'amount'], 422);
                }
                // Stamped with the same meta keys the bot's order carries (`account_id` and the one
                // add-on key): fulfilment, MoneyInFlight and the discount fence read those.
                MiniAppInvoice::stamp($order, $key, $this->addonTitle($kind, $amount, DeviceMode::isHwid($account->panel)));
            }
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'خطا در ساخت فاکتور.'], 500);
        } finally {
            $lock->release();
        }

        return response()->json([
            'ok' => true,
            'reused' => $reused,
            'service' => $this->brief($account),
            'order' => MiniAppInvoice::view($order->refresh(), $user),
        ]);
    }

    // ── change location ─────────────────────────────────────────────────

    /** The destinations this service may move to, and how many moves it has left. */
    public function moveTargets(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (! $account = $this->ownAccount($tenant, $user, self::scalar($request, 'service'))) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }

        $screen = app(ServiceMigrationScreen::class);
        $policy = LocationChange::policyFor($tenant);
        $state = [
            'ok' => true,
            'service' => $this->brief($account),
            'used' => LocationChange::movesUsed($account, $policy),
            'cap' => $policy['max'],
            'fee' => $policy['fee'],
            'mode' => $policy['mode'],
        ];

        $why = $screen->gateRefusal($policy, $account) ?? $screen->capRefusal($policy, $account) ?? $screen->planRefusal($account);
        if ($why !== null) {
            return response()->json($state + ['offered' => false, 'reason' => $why, 'targets' => []]);
        }

        $targets = MigrationTargets::forAccount($account, $tenant, $user);
        if ($targets->isEmpty()) {
            return response()->json($state + ['offered' => false, 'reason' => 'لوکیشن دیگری برای انتقال موجود نیست.', 'targets' => []]);
        }

        $remaining = ProvisioningService::remainingGb($account);
        $held = TransferRules::heldDays($account, $account->currentPlan());
        $perPanel = $targets->groupBy(fn (array $t) => (int) ($t['location']->panel_id ?? 0))->map->count();

        $rows = $targets->map(function (array $target) use ($screen, $account, $policy, $remaining, $held, $perPanel): array {
            $location = $target['location'];
            $offer = $screen->offerFor($target, $account, $policy, $remaining, $held);

            return [
                'location' => (int) $location->id,
                'name' => PremiumEmoji::strip(LocationChange::destination($location)),
                'flag' => $location->flag,
                // The inbound is named only where one server offers several, as the bot's buttons do.
                'node' => ($perPanel[(int) ($location->panel_id ?? 0)] ?? 1) > 1 ? PremiumEmoji::strip((string) $location->name) : null,
                'ruled' => (bool) $target['ruled'],
                // This destination's change fee (the shop's, times its server's multiplier).
                'fee' => LocationChange::feeTo($policy, $location),
                // The part of the node the customer has not paid for: billed under CHARGE, taken off the
                // volume under SHRINK (volume_ratio already carries that ratio), absent otherwise.
                'extra' => $policy['mode'] === LocationChange::CHARGE ? (int) $target['gap'] : 0,
                'dearer' => (int) $target['gap'] > 0,
                'keptGb' => $offer['keptGb'],
                'keptLeft' => $account->expires_at && $target['time_ratio'] != 1.0 ? TransferRules::timeLeft($offer['keptExpiry']) : null,
                'keptHoldDays' => $held !== null ? $offer['keptHoldDays'] : null,
            ];
        })->values()->all();

        return response()->json($state + [
            'offered' => true,
            'reason' => null,
            'remainingGb' => $remaining,
            'left' => $account->expires_at && $account->expires_at->isFuture() ? TransferRules::timeLeft($account->expires_at) : null,
            'targets' => $rows,
        ]);
    }

    /** What moving to one destination keeps and costs — and the token its confirm must carry back. */
    public function movePreview(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (! $account = $this->ownAccount($tenant, $user, self::scalar($request, 'service'))) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }

        $policy = LocationChange::policyFor($tenant);
        $terms = $this->movable($tenant, $user, $account, $policy, (int) self::scalar($request, 'location'));
        if ($terms instanceof JsonResponse) {
            return $terms;
        }

        return response()->json(['ok' => true] + $this->previewPayload($account, $terms, $policy));
    }

    /**
     * Do the move the bot's way: a priced one answers with the invoice, a free one is provisioned.
     *
     * `token` is the one movePreview handed back. The bot compares the terms its preview showed with
     * the ones about to be applied (ServiceMigrationScreen's TERMS) and refuses a stale confirm; the
     * token is that comparison without a place on the customer's row to keep it, and it also covers
     * the price, because here a confirm can be a free move or an invoice nobody looked at.
     */
    public function moveConfirm(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (! $account = $this->ownAccount($tenant, $user, self::scalar($request, 'service'))) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }

        $lock = Cache::lock('move:'.$account->id, 15);
        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
        }

        try {
            // Re-read under the lock: a tap that waited behind another must see what it did.
            $account = $account->fresh(['panel', 'order.plan']) ?? $account;
            $policy = LocationChange::policyFor($tenant);
            $terms = $this->movable($tenant, $user, $account, $policy, (int) self::scalar($request, 'location'));
            if ($terms instanceof JsonResponse) {
                return $terms;
            }

            if (($held = MoneyInFlight::orderFor($account)) !== null) {
                return response()->json(['error' => MoneyInFlight::moveRefusal($held), 'code' => 'in_flight'], 422);
            }

            $preview = $this->previewPayload($account, $terms, $policy);
            if (! hash_equals($preview['token'], self::text($request, 'token'))) {
                return response()->json([
                    'error' => ServiceMigrationScreen::termsChangedLine($terms['destination']),
                    'code' => 'terms_changed',
                    'preview' => $preview,
                ], 409);
            }

            $screen = app(ServiceMigrationScreen::class);
            $total = (int) $terms['fee'] + (int) $terms['gap'];
            $title = 'تغییر لوکیشن به «'.PremiumEmoji::strip($terms['destination']).'»';

            $order = $total > 0 ? Order::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)
                ->where('type', 'migrate')->where('status', 'pending')
                ->where('meta->checkout', MiniAppInvoice::VIA)
                ->where('meta->account_id', $account->id)
                ->where('meta->location_id', $terms['location']->id)
                ->where('amount', $total)
                ->where('created_at', '>=', now()->subMinutes(self::REUSE_MINUTES))
                ->whereDoesntHave('payments')
                ->latest('id')->first() : null;
            $reused = $order !== null;

            if (! $order) {
                $order = $screen->mintMoveOrder($tenant, $user, $account, $terms);
                MiniAppInvoice::stamp($order, 'move', $title);
            }

            if ($total <= 0) {
                // The bot provisions a free move on the tap — there is no invoice to pay — and so does
                // this. markPaid is the bot's own call and is idempotent.
                app(OrderService::class)->markPaid($order);

                return response()->json([
                    'ok' => true,
                    'moved' => true,
                    'order' => MiniAppInvoice::view($order->fresh() ?? $order, $user),
                    'message' => "در حال انتقال سرویس به «{$terms['destination']}»؛ لینک و کانفیگ جدید به‌زودی ارسال می‌شود.",
                ]);
            }
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'خطا در ثبت انتقال.'], 500);
        } finally {
            $lock->release();
        }

        return response()->json([
            'ok' => true,
            'moved' => false,
            'reused' => $reused,
            'order' => MiniAppInvoice::view($order->refresh(), $user),
        ]);
    }

    /**
     * The terms of a move the customer may make, or the refusal to answer with.
     *
     * The bot's own order in moveTo(): the shop's switch and hold, the destination re-resolved (an id
     * from the request is never trusted), then the cap.
     *
     * @param  array{enabled: bool, max: int, fee: int, mode: string}  $policy
     * @return array<string, mixed>|JsonResponse
     */
    private function movable(Tenant $tenant, BotUser $user, Account $account, array $policy, int $locationId): array|JsonResponse
    {
        $screen = app(ServiceMigrationScreen::class);

        if (($why = $screen->gateRefusal($policy, $account)) !== null) {
            return response()->json(['error' => $why, 'code' => $policy['enabled'] ? 'hold' : 'off'], $policy['enabled'] ? 422 : 403);
        }
        if (($why = $screen->planRefusal($account)) !== null) {
            return response()->json(['error' => $why, 'code' => 'no_plan'], 422);
        }
        $terms = $screen->termsFor($tenant, $user, $account, $locationId, $policy);
        if ($terms === null) {
            return response()->json(['error' => 'لوکیشن نامعتبر.', 'code' => 'gone'], 422);
        }
        if (($why = $screen->capRefusal($policy, $account)) !== null) {
            return response()->json(['error' => $why, 'code' => 'cap'], 422);
        }

        return $terms;
    }

    /**
     * One destination's preview, with the token that pins it.
     *
     * @param  array<string, mixed>  $terms  ServiceMigrationScreen::termsFor()
     * @param  array{enabled: bool, max: int, fee: int, mode: string}  $policy
     * @return array<string, mixed>
     */
    private function previewPayload(Account $account, array $terms, array $policy): array
    {
        $screen = app(ServiceMigrationScreen::class);
        $offer = $screen->offerFor($terms['target'], $account, $policy, $terms['remaining'], $terms['held']);
        $total = (int) $terms['fee'] + (int) $terms['gap'];

        return [
            'destination' => [
                'location' => (int) $terms['location']->id,
                'name' => PremiumEmoji::strip($terms['destination']),
            ],
            'fee' => (int) $terms['fee'],
            'gap' => (int) $terms['gap'],
            'total' => $total,
            'free' => $total <= 0,
            'ruled' => (bool) $terms['target']['ruled'],
            // An unlimited service landing under a capped plan: the volume it starts from there.
            'capGb' => $terms['capGb'],
            // Before → after on the axes a move can change. `after` is what arrives once the route's
            // coefficients (or the SHRINK ratio) are applied.
            'before' => [
                'gb' => $terms['remaining'],
                'left' => $account->expires_at && $account->expires_at->isFuture() ? TransferRules::timeLeft($account->expires_at) : null,
                'holdDays' => $terms['held'],
            ],
            'after' => [
                'gb' => $offer['keptGb'],
                'left' => $account->expires_at && $account->expires_at->isFuture() ? TransferRules::timeLeft($offer['keptExpiry']) : null,
                'holdDays' => $terms['held'] !== null ? $offer['keptHoldDays'] : null,
            ],
            'lines' => $terms['lines'],
            'movesLeft' => $policy['max'] > 0 ? max(0, $policy['max'] - LocationChange::movesUsed($account, $policy)) : null,
            'token' => $this->termsToken($account, $terms),
        ];
    }

    /**
     * A digest of the figures a confirm is agreeing to: the route's two ratios (what the bot
     * compares), the amount, the destination and the plan it is offered under. Recomputed on the
     * confirm and compared, so a seller editing the route or the price in between stops the move.
     *
     * @param  array<string, mixed>  $terms
     */
    private function termsToken(Account $account, array $terms): string
    {
        return substr(hash_hmac('sha256', json_encode([
            (int) $account->id,
            (int) $terms['location']->id,
            (int) $terms['target']['plan']->id,
            round((float) $terms['ratio'], 3),
            round((float) $terms['timeRatio'], 3),
            (int) $terms['fee'],
            (int) $terms['gap'],
            $terms['capGb'] !== null ? round((float) $terms['capGb'], 3) : null,
        ], JSON_THROW_ON_ERROR), (string) config('app.key')), 0, 32);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** One of the caller's own services — tenant and owner both in the query; an id from the request is never trusted. */
    private function ownAccount(Tenant $tenant, BotUser $user, int|string|null $id): ?Account
    {
        if ($id === null) {
            return null;
        }

        return Account::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)
            ->with(['panel', 'order.plan'])->find($id);
    }

    /** @return array<string, mixed> */
    private function brief(Account $account): array
    {
        return [
            'id' => (int) $account->id,
            'label' => PremiumEmoji::strip($account->displayName()),
            'status' => (string) $account->status,
            'expires' => $account->expires_at?->toIso8601String(),
            'expiresJ' => Jalali::date($account->expires_at, ''),
        ];
    }

    private function addonTitle(string $kind, int $amount, bool $hwid): string
    {
        $n = Num::persian((string) $amount);

        return match ($kind) {
            'gb' => "{$n} گیگ حجم اضافه",
            'days' => "{$n} روز زمان اضافه",
            default => $hwid ? "{$n} دستگاه اضافه" : "{$n} کاربر اضافه",
        };
    }

    /** A stable word for the bot's refusal sentence, so the app can pick an illustration without parsing Persian. */
    private function reasonCode(?string $sentence): ?string
    {
        return match ($sentence) {
            null => null,
            ServiceTopUpScreen::FAIR_USE => 'fair_use',
            ServiceTopUpScreen::UNLIMITED_GB => 'unlimited',
            ServiceTopUpScreen::NO_PANEL => 'no_panel',
            ServiceTopUpScreen::GB_OFF, ServiceTopUpScreen::DAYS_OFF, ServiceTopUpScreen::USERS_OFF => 'off',
            ServiceTopUpScreen::PANEL_BLOCKED => 'blocked',
            ServiceTopUpScreen::LAPSED => 'lapsed',
            ServiceTopUpScreen::NO_EXPIRY => 'no_expiry',
            default => 'refused',
        };
    }
}
