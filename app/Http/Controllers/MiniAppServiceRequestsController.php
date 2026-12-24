<?php

namespace App\Http\Controllers;

use App\Bot\Screens\ImportServiceScreen;
use App\Bot\Screens\MyServicesScreen;
use App\Bot\Screens\RefundRequestScreen;
use App\Bot\Screens\ReplacementScreen;
use App\Bot\Screens\StarSubscriptionScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\Jalali;
use App\Support\PremiumEmoji;
use App\Support\ProRata;
use App\Support\RefundRequests;
use App\Support\Replacements;
use App\Support\ServicePersonalNote;
use App\Support\Stars;
use App\Support\StarSubscriptions;
use App\Support\TelegramSender;
use App\Support\TransferRules;
use App\Support\Ui;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * What a customer asks of their shop about a service they own, in the mini app (v2): a refund, a
 * replacement, a personal note, finding a service among many, adopting one bought elsewhere, and the
 * monthly Stars subscription.
 *
 * Every rule is a Support or screen method the bot's own screens call — RefundRequests,
 * Replacements, ServicePersonalNote, MyServicesScreen::matching, ImportServiceScreen::adopt,
 * StarSubscriptionScreen — and the shop is told through the same notifier. Nothing here moves
 * money: a refund request is a row an operator decides on, and the Stars link is Telegram's own
 * payment page.
 */
class MiniAppServiceRequestsController extends MiniAppController
{
    private const PER_PAGE = 20;

    // ── refund ──────────────────────────────────────────────────────────

    /** Whether this service can be refunded, the estimated amount, the deadline and any request already made. */
    public function refundQuote(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (! $account = $this->ownAccount($tenant, $user, self::scalar($request, 'service'))) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }

        $why = RefundRequests::refusal($tenant, $account);
        $existing = RefundRequests::existing($account);
        $order = RefundRequests::refundableOrder($account);
        $window = RefundRequests::windowDays($tenant);

        $payload = [
            'ok' => true,
            'service' => $this->brief($account),
            'enabled' => RefundRequests::enabled($tenant),
            'offered' => $why === null,
            'reason' => $why,
            'windowDays' => $window,
            'request' => $existing === null ? null : [
                'id' => (int) $existing->id,
                'status' => (string) $existing->status,
                'pending' => $existing->isPending(),
                'note' => trim((string) $existing->note) !== '' ? trim((string) $existing->note) : null,
                'at' => $existing->created_at?->toIso8601String(),
                'atJ' => Jalali::dateTime($existing->created_at, ''),
            ],
        ];

        if ($order === null || ! $payload['enabled']) {
            return response()->json($payload + ['paid' => null, 'estimate' => null, 'deadline' => null, 'lines' => []]);
        }

        $split = ProRata::unused($account, $order);
        $deadline = $window > 0 && $order->created_at !== null ? $order->created_at->copy()->addDays($window) : null;

        return response()->json($payload + [
            'paid' => (int) $order->amount,
            'paidFor' => $order->type === 'renew' ? 'renew' : 'purchase',
            // An estimate, never a promise: ProRata's figure is what the operator is offered as the
            // default, and the decision is the shop's (the wording the bot shows says so).
            'estimate' => (int) $split['refund'],
            'lines' => array_map(fn (string $l) => html_entity_decode(strip_tags($l)), $split['lines']),
            'deadline' => $deadline?->toIso8601String(),
            'deadlineJ' => $deadline ? Jalali::date($deadline) : null,
        ]);
    }

    /** File the refund request with the customer's reason; the shop's admins are told as in the bot. */
    public function refundRequest(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (! $account = $this->ownAccount($tenant, $user, self::scalar($request, 'service'))) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }
        $reason = Ui::clip(self::text($request, 'reason'), 500);
        if ($reason === '') {
            return response()->json(['error' => '❌ دلیل خالی بود. یک توضیح کوتاه بفرستید:', 'code' => 'reason'], 422);
        }

        $lock = Cache::lock('miniapp:refund:'.$user->id.':'.$account->id, 10);
        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
        }

        try {
            // Asked inside the lock, as the bot asks it on the step that files: the window can lapse,
            // or the shop switch the feature off, between the quote and the tap — and a second tap
            // meets the first one's pending request here.
            if (($why = RefundRequests::refusal($tenant, $account)) !== null) {
                $existing = RefundRequests::existing($account);
                $status = ! RefundRequests::enabled($tenant) ? 403 : ($existing !== null ? 409 : 422);

                return response()->json(['error' => $why, 'code' => $status === 403 ? 'off' : ($existing?->isPending() ? 'pending' : 'refused')], $status);
            }

            $filed = RefundRequests::file($account, $user, $reason);
            if ($filed === null) {
                return response()->json(['error' => 'برای این سرویس پرداختی قابل بازگشت ثبت نشده است.', 'code' => 'refused'], 422);
            }
            if ($filed->wasRecentlyCreated) {
                app(RefundRequestScreen::class)->notifyShop($tenant, $filed->loadMissing(['botUser', 'order']));
            }
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'خطا در ثبت درخواست.'], 500);
        } finally {
            $lock->release();
        }

        return response()->json([
            'ok' => true,
            'request' => ['id' => (int) $filed->id, 'status' => (string) $filed->status, 'reason' => $reason],
            'message' => 'درخواست بازگشت وجه شما برای فروشنده ارسال شد.',
        ]);
    }

    // ── replacement ─────────────────────────────────────────────────────

    /** Whether a replacement may be asked for, how long the warranty has left, and any request pending. */
    public function replacement(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (! $account = $this->ownAccount($tenant, $user, self::scalar($request, 'service'))) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }

        $applies = Replacements::applies($account);
        $days = Replacements::windowDays($account);
        $why = Replacements::refusal($tenant, $account);
        $existing = Replacements::existing($account);
        $until = $applies && $days > 0 && $account->created_at ? $account->created_at->copy()->addDays($days) : null;

        return response()->json([
            'ok' => true,
            'service' => $this->brief($account),
            // `offered`: the product is one this feature acts on and carries a warranty at all — what
            // decides whether the app draws the entry. `eligible`: and a request can be filed right now.
            'offered' => $applies && $days > 0,
            'eligible' => $why === null,
            'reason' => $why,
            'warrantyDays' => $days,
            'daysLeft' => $until === null ? null : max(0, (int) ceil(now()->diffInDays($until, false))),
            'until' => $until?->toIso8601String(),
            'untilJ' => $until ? Jalali::date($until) : null,
            'pending' => (bool) $existing?->isPending(),
            'request' => $existing === null ? null : [
                'id' => (int) $existing->id,
                'status' => (string) $existing->status,
                'note' => trim((string) $existing->note) !== '' ? trim((string) $existing->note) : null,
                'atJ' => Jalali::dateTime($existing->created_at, ''),
            ],
        ]);
    }

    /** File the replacement request with what is wrong; the shop's admins are told as in the bot. */
    public function replacementRequest(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (! $account = $this->ownAccount($tenant, $user, self::scalar($request, 'service'))) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }
        $reason = Ui::clip(self::text($request, 'reason'), 500);
        if ($reason === '') {
            return response()->json(['error' => '❌ توضیح خالی بود. کوتاه بنویسید چه مشکلی دارید:', 'code' => 'reason'], 422);
        }

        $lock = Cache::lock('miniapp:replacement:'.$user->id.':'.$account->id, 10);
        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
        }

        try {
            // Inside the lock: the second of two taps finds the first one's pending request here.
            if (($why = Replacements::refusal($tenant, $account)) !== null) {
                $pending = (bool) Replacements::existing($account)?->isPending();

                return response()->json(['error' => $why, 'code' => $pending ? 'pending' : 'refused'], $pending ? 409 : 422);
            }

            $filed = Replacements::file($account, $user, $reason);
            app(ReplacementScreen::class)->notifyShop($tenant, $filed->loadMissing(['botUser', 'account']));
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'خطا در ثبت درخواست.'], 500);
        } finally {
            $lock->release();
        }

        return response()->json([
            'ok' => true,
            'request' => ['id' => (int) $filed->id, 'status' => (string) $filed->status, 'reason' => $reason],
            'message' => 'درخواست شما برای فروشنده ارسال شد.',
        ]);
    }

    // ── note and search ─────────────────────────────────────────────────

    /** Set the personal note on a service, or clear it with `clear: true`. */
    public function serviceNote(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (! $account = $this->ownAccount($tenant, $user, self::scalar($request, 'service'))) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }

        $lock = Cache::lock('miniapp:note:'.$account->id, 10);
        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
        }

        try {
            // Clearing is its own flag, as it is its own button in the bot: an empty text is a mistake
            // there («یادداشت خالی است»), not a request to delete.
            if ($request->boolean('clear')) {
                ServicePersonalNote::clear($account);

                return response()->json(['ok' => true, 'note' => null, 'clipped' => false, 'max' => ServicePersonalNote::MAX]);
            }

            $text = self::text($request, 'note');
            $clipped = ServicePersonalNote::wouldClip($text);
            if (ServicePersonalNote::write($account, $text) === null) {
                return response()->json(['error' => 'یادداشت خالی است. متن یادداشت را بفرستید:', 'code' => 'empty'], 422);
            }
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'خطا در ذخیرهٔ یادداشت.'], 500);
        } finally {
            $lock->release();
        }

        return response()->json([
            'ok' => true,
            'note' => ServicePersonalNote::plain($account->fresh() ?? $account),
            'clipped' => $clipped,
            'max' => ServicePersonalNote::MAX,
        ]);
    }

    /** The customer's own services matching some words — by name, node or status — a page at a time. */
    public function serviceSearch(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [, $user] = $auth;

        $term = MyServicesScreen::searchTerm(self::text($request, 'query'));
        if ($term === null) {
            return response()->json(['error' => '❌ حداقل ۲ حرف بفرستید:', 'code' => 'short'], 422);
        }

        $page = max(0, min(10000, (int) self::scalar($request, 'page')));
        // matching() starts from the customer's own accounts, so the search can never read anyone else's.
        $query = app(MyServicesScreen::class)->matching($user, $term);
        $total = (clone $query)->count();
        $rows = $query->with(['order.plan', 'panel', 'location'])->latest('id')
            ->offset($page * self::PER_PAGE)->limit(self::PER_PAGE)->get()
            ->map(fn (Account $a) => $this->row($a))->all();

        return response()->json([
            'ok' => true,
            'query' => $term,
            'services' => $rows,
            'more' => ($page + 1) * self::PER_PAGE < $total,
            'total' => $total,
        ]);
    }

    // ── import a previous service ───────────────────────────────────────

    /** Attach a service bought elsewhere — a config link or the service's username — to this customer. */
    public function serviceImport(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (! $tenant->switch('import_config', true)) {
            return response()->json(['error' => 'این قابلیت غیرفعال است.', 'code' => 'off'], 403);
        }
        $input = trim(self::text($request, 'input'));
        if ($input === '' || mb_strlen($input) > 4000) {
            return response()->json(['error' => ImportServiceScreen::BAD_INPUT, 'code' => 'invalid'], 422);
        }

        // Two locks: this customer's own double tap, and two customers pasting the same string at
        // once — both would pass «nothing tracks it» and each get a copy of the service.
        $mine = Cache::lock('miniapp:import:'.$user->id, 30);
        if (! $mine->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
        }
        $same = Cache::lock('miniapp:import-input:'.$tenant->id.':'.sha1($input), 30);
        if (! $same->get()) {
            $mine->release();

            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
        }

        try {
            $result = app(ImportServiceScreen::class)->adopt($tenant, $user, $input);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'خطا در افزودن سرویس.'], 500);
        } finally {
            $same->release();
            $mine->release();
        }

        return match ($result['code']) {
            'invalid' => response()->json(['error' => $result['message'], 'code' => 'invalid'], 422),
            'blocked' => response()->json(['error' => $result['message'], 'code' => 'blocked'], 429),
            'notfound' => response()->json(['error' => $result['message'], 'code' => 'notfound'], 404),
            // Somebody else's tracked service: refused, and the answer says nothing about whose.
            'taken' => response()->json(['error' => $result['message'], 'code' => 'taken'], 403),
            'mismatch', 'noproof' => response()->json(['error' => $result['message'], 'code' => $result['code']], 403),
            'yours' => response()->json(['error' => $result['message'], 'code' => 'yours', 'service' => $this->row($result['account'])], 409),
            default => response()->json(['ok' => true, 'message' => $result['message'], 'service' => $this->row($result['account'])]),
        };
    }

    // ── Stars monthly subscription ──────────────────────────────────────

    /** Where this service's Stars subscription stands, and whether it can be offered. */
    public function starSub(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (! $account = $this->ownAccount($tenant, $user, self::scalar($request, 'service'))) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }

        $sub = StarSubscriptions::of($account);
        $active = StarSubscriptions::active($account);
        $why = $active ? null : StarSubscriptions::refusal($tenant, $account);
        $until = isset($sub['until']) ? Carbon::parse($sub['until']) : null;
        $quote = $active || $why === null ? StarSubscriptions::quote($tenant, $account) : null;

        return response()->json([
            'ok' => true,
            'service' => $this->brief($account),
            'state' => $sub['state'] ?? null,
            'active' => $active,
            'offered' => ! $active && $why === null,
            'reason' => $why,
            'stars' => $active ? (int) ($sub['stars'] ?? 0) : ($quote['stars'] ?? null),
            'starsLabel' => ($n = $active ? (int) ($sub['stars'] ?? 0) : (int) ($quote['stars'] ?? 0)) > 0 ? Stars::label($n) : null,
            'toman' => $quote['toman'] ?? null,
            'until' => $until?->toIso8601String(),
            'untilJ' => $until ? Jalali::date($until) : null,
            'canceledBy' => $sub['canceled_by'] ?? null,
            // A cancel made here can be undone while the paid month still runs — Telegram allows
            // exactly that, and the service card's button offers it on the same condition.
            'canResume' => ($sub['state'] ?? null) === StarSubscriptions::CANCELED && ($sub['canceled_by'] ?? null) === 'bot'
                && $until !== null && $until->isFuture(),
            'line' => trim(StarSubscriptions::line($account)),
        ]);
    }

    /** The Telegram payment link that starts the monthly subscription. */
    public function starSubLink(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (! $account = $this->ownAccount($tenant, $user, self::scalar($request, 'service'))) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }

        $lock = Cache::lock('miniapp:starsub:'.$user->id.':'.$account->id, 15);
        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
        }

        try {
            if (! $bot = TelegramSender::bot($tenant)) {
                return response()->json(['error' => StarSubscriptionScreen::LINK_FAILED, 'code' => 'telegram'], 503);
            }
            $made = app(StarSubscriptionScreen::class)->makeLink($bot, $tenant, $account);
        } finally {
            $lock->release();
        }

        if (is_string($made)) {
            return match ($made) {
                StarSubscriptionScreen::ACTIVE_ALREADY => response()->json(['error' => $made, 'code' => 'active'], 409),
                StarSubscriptionScreen::LINK_FAILED => response()->json(['error' => $made, 'code' => 'telegram'], 503),
                default => response()->json(['error' => $made, 'code' => 'refused'], $this->starsOff($tenant) ? 403 : 422),
            };
        }

        return response()->json([
            'ok' => true,
            'link' => $made['link'],
            'stars' => $made['quote']['stars'],
            'starsLabel' => Stars::label($made['quote']['stars']),
            'toman' => $made['quote']['toman'],
        ]);
    }

    /** Cancel the monthly subscription — or, with `resume: true`, take back a cancel made here. */
    public function starSubCancel(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (! $account = $this->ownAccount($tenant, $user, self::scalar($request, 'service'))) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }
        $resume = $request->boolean('resume');

        $lock = Cache::lock('miniapp:starsub:'.$user->id.':'.$account->id, 15);
        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
        }

        try {
            $sub = StarSubscriptions::of($account);
            $state = $sub['state'] ?? null;
            if ($sub === null || (string) ($sub['charge'] ?? '') === '') {
                return response()->json(['error' => StarSubscriptionScreen::NO_SUBSCRIPTION, 'code' => 'none'], 404);
            }
            if ($resume) {
                $until = isset($sub['until']) ? Carbon::parse($sub['until']) : null;
                if ($state === StarSubscriptions::ACTIVE) {
                    return response()->json(['ok' => true, 'already' => true, 'state' => $state]);
                }
                if ($state !== StarSubscriptions::CANCELED || ($sub['canceled_by'] ?? null) !== 'bot' || $until === null || $until->isPast()) {
                    return response()->json(['error' => StarSubscriptionScreen::NO_SUBSCRIPTION, 'code' => 'not_resumable'], 409);
                }
            } elseif ($state !== StarSubscriptions::ACTIVE) {
                // The second of two taps, or a cancel made in Telegram's own settings: already what was asked.
                return $state === StarSubscriptions::CANCELED
                    ? response()->json(['ok' => true, 'already' => true, 'state' => $state])
                    : response()->json(['error' => 'اشتراک فعالی برای این سرویس نیست.', 'code' => 'inactive'], 409);
            }

            if (! $bot = TelegramSender::bot($tenant)) {
                return response()->json(['error' => StarSubscriptionScreen::DECLINED, 'code' => 'telegram'], 503);
            }
            $why = app(StarSubscriptionScreen::class)->changeSubscription($bot, $user, $account, ! $resume);
        } finally {
            $lock->release();
        }

        if ($why !== null) {
            return response()->json(['error' => $why, 'code' => 'telegram'], 503);
        }

        return response()->json([
            'ok' => true,
            'state' => ($account->fresh() ?? $account)->meta[StarSubscriptions::META]['state'] ?? null,
            'message' => $resume ? 'اشتراک ماهانه دوباره فعال شد.' : 'اشتراک ماهانه لغو شد.',
        ]);
    }

    private function starsOff(Tenant $tenant): bool
    {
        return ! Stars::configured($tenant) || ! $tenant->switch('payment_stars', true);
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

    /**
     * A service as a list row. MiniAppController::servicePage() builds the full card but is private,
     * so this is a subset of it — the fields a result list draws — under the same key names.
     *
     * @return array<string, mixed>
     */
    private function row(Account $a): array
    {
        return [
            'id' => (int) $a->id,
            'label' => trim((string) ($a->meta['label'] ?? '')) ?: $a->external_id,
            'status' => $a->status,
            'expires' => $a->expires_at?->format('Y-m-d'),
            'expiresJ' => Jalali::date($a->expires_at, ''),
            'left' => ($a->expires_at && $a->expires_at->isFuture()) ? TransferRules::timeLeft($a->expires_at) : null,
            'usedGb' => round($a->used_traffic_bytes / 1073741824, 2),
            'limitGb' => $a->data_limit_gb && ! $a->isFairUse() ? (float) $a->data_limit_gb : null,
            'fairUse' => $a->isFairUse(),
            'held' => (bool) ($a->starts_on_first_use && ! $a->expires_at),
            'holdDays' => $a->starts_on_first_use ? (int) ($a->hold_days ?? 0) : null,
            'vanished' => $a->hasVanished(),
            'server' => ($name = PremiumEmoji::strip((string) ($a->panel?->name ?? ''))) !== '' ? $name : null,
            'note' => ServicePersonalNote::plain($a),
        ];
    }
}
