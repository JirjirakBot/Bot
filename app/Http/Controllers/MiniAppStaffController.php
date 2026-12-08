<?php

namespace App\Http\Controllers;

use App\Bot\Kernel\Guards;
use App\Bot\Kernel\Verdict;
use App\Bot\Screens\RefundRequestScreen;
use App\Models\BotUser;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\Tenant;
use App\Services\PaymentReviewService;
use App\Services\RefundService;
use App\Support\AdminInbox;
use App\Support\Jalali;
use App\Support\MiniApp;
use App\Support\Num;
use App\Support\PremiumEmoji;
use App\Support\ReceiptDecision;
use App\Support\ReceiptImage;
use App\Support\ReceiptReview;
use App\Support\RefundRequests;
use App\Support\RejectNotice;
use App\Support\TelegramSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * The mini app's seller pages (v2): the same queues the bot's admin area has, for the people who run
 * the shop from a phone.
 *
 * ── Authorisation is the point of this file ─────────────────────────────────────────────────
 *
 * Every endpoint asks the question the bot screen it mirrors asks, from the same place: the caller
 * must be an admin of THIS shop (BotUser looked up by the signed Telegram id in THIS tenant) and hold
 * the scope that screen requires (Guards::admin). The scope table is the bot's:
 *
 *   today      — each line only with its own scope (AdminInbox::COUNT_SCOPES)
 *   receipts   — list: `finance` (PaymentReviewScreen::queue); decide: ReceiptReview::mayReview
 *                (`finance`, falling back to every admin when nobody holds it — who is sent a receipt)
 *   refunds    — `finance` (RefundRequestScreen)
 *   tickets    — `tickets` (TicketAdminScreen)
 *
 * A helper admin («ادمین کمکی») is exactly an admin whose scopes were narrowed, so «refused outside
 * its scope» is Guards' answer, not a second rule here. `isAdmin` in the `me` payload only draws the
 * tab; THIS is the boundary, and a record id from the request is never trusted — every row is loaded
 * with the caller's tenant id.
 *
 * Nothing here is a new money path: approving a receipt is PaymentReviewService::approve (its locks,
 * its double-approval refusal, its customer notice and audit entry), a refund is RefundService through
 * RefundRequestScreen::approveRequest, and the words around both come from ReceiptDecision.
 */
class MiniAppStaffController extends MiniAppController
{
    protected const PER_PAGE = 20;

    // ── authorisation ───────────────────────────────────────────────────

    /**
     * The caller as staff: `[tenant, botUser]`, or the refusal to return.
     *
     * 403 for «not an admin here» and for «an admin without this scope» (with the bot's own sentence
     * naming the section), 401/404 from deny() for a bad signature or an unknown user.
     *
     * @return array{0: Tenant, 1: BotUser}|JsonResponse
     */
    protected function staff(Request $request, string $slug, ?string $scope, bool $owner = false): array|JsonResponse
    {
        $auth = $this->auth($request, $slug);
        // The ticket queue answers for a shop that keeps the web app from its customers
        // (MiniApp::ticketsUrl): support goes on whether or not customers were given the app. Only when
        // that switch is what refused — a phone lock or a bad signature on a shop that offers the app
        // is still a refusal — and every other staff screen stays inside the customer app.
        if (! $auth && $scope === 'tickets' && ($signed = $this->resolve($request, $slug)) && ! MiniApp::offered($signed[0])) {
            $auth = $signed;
        }
        if (! $auth) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        // `$owner` is the bot's requireOwner(): the same scope, and not inside a reseller's own bot,
        // whose customers, wallets and catalogue belong to the shop that sells through it.
        $guards = app(Guards::class);
        $verdict = $owner
            ? $guards->owner($tenant, (int) $user->telegram_id, $scope)
            : $guards->admin($tenant, (int) $user->telegram_id, $scope);
        if ($verdict->denied()) {
            return response()->json([
                'error' => $verdict->alert() ?? 'این بخش مخصوص صاحب فروشگاه است.',
                'code' => match ($verdict->reason) {
                    Verdict::OUT_OF_SCOPE => 'scope',
                    Verdict::RESELLER_NOT_OWNER => 'owner',
                    default => 'forbidden',
                },
            ], 403);
        }

        return $auth;
    }

    /**
     * Why a signed staff file link is refused, or null when it is good — shared by every file route.
     *
     * The signature proves the link was minted for this admin by an authenticated call; the admin
     * check is repeated here so a link outlives neither a removal from the admin list, a narrowed
     * scope, a ban, nor the shop being switched off.
     *
     * @return array{0: Tenant, 1: BotUser}|JsonResponse
     */
    protected function staffFile(Request $request, string $slug, ?string $scope): array|JsonResponse
    {
        if (! $request->hasValidSignature(false)) {
            return response()->json(['error' => 'لینک نامعتبر یا منقضی است.'], 403);
        }
        $tenant = Tenant::where('slug', $slug)->first();
        if (! $tenant || ! $tenant->isOperational()) {
            return response()->json(['error' => 'یافت نشد.'], 404);
        }
        $user = BotUser::where('tenant_id', $tenant->id)->find((int) $request->query('u'));
        if (! $user || $user->is_banned || app(Guards::class)->admin($tenant, (int) $user->telegram_id, $scope)->denied()) {
            return response()->json(['error' => 'دسترسی ندارید.'], 403);
        }

        return [$tenant, $user];
    }

    /** The 20-row page window: `page` is 0-based, as in the customer endpoints. */
    protected static function pageOf(Request $request): int
    {
        return max(0, min(100000, (int) Num::normalize(self::text($request, 'page'))));
    }

    /**
     * Claim a client-generated idempotency key for a few minutes: true the first time it is seen.
     *
     * For writes the server cannot make idempotent by their own state (a wallet adjustment, a reply
     * that would otherwise be posted twice by a retried request). The key is per shop and per admin,
     * so one admin's key can never replay another's.
     */
    protected function firstUse(Tenant $tenant, BotUser $user, string $name, string $key): bool
    {
        return Cache::add("miniapp:{$name}:key:{$tenant->id}:{$user->id}:".hash('sha256', $key), 1, 600);
    }

    /** A usable idempotency key from the body, or null. */
    protected static function keyOf(Request $request): ?string
    {
        $key = self::text($request, 'key');

        return preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $key) === 1 ? $key : null;
    }

    protected static function busy(): JsonResponse
    {
        return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
    }

    /** @return array<string, mixed> a customer as the staff pages show them — what the bot's cards show */
    protected static function personOf(?BotUser $user): array
    {
        return [
            // The customer's file is opened by this id (staffCustomer), not by searching the Telegram id,
            // which needs a wider scope than the receipt review that shows it.
            'id' => $user?->id,
            'name' => $user ? PremiumEmoji::strip(trim((string) $user->first_name)) ?: 'کاربر' : '—',
            'username' => $user?->username,
            'telegramId' => $user ? (string) $user->telegram_id : null,
        ];
    }

    /** @return array{iso: string|null, label: string} */
    protected static function whenOf(mixed $at): array
    {
        return ['iso' => $at?->toIso8601String(), 'label' => Jalali::dateTime($at)];
    }

    // ── A2: today ───────────────────────────────────────────────────────

    /**
     * «📌 امروز» — what is waiting for an operator, each line only for the admin who holds its scope.
     *
     * Zero is returned as zero for a line the caller may see (the app decides whether to draw it) and
     * the key is ABSENT for one they may not: absence is the signal, so a support agent's payload
     * does not even contain a refunds figure.
     */
    public function staffToday(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, null);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant, $user] = $auth;
        $guards = app(Guards::class);

        return response()->json([
            'ok' => true,
            'counts' => AdminInbox::visibleCounts($tenant, (int) $user->telegram_id, $guards),
            'scopes' => $guards->scopesFor($tenant, (int) $user->telegram_id),
            'offered' => [
                'miniApp' => MiniApp::offered($tenant),
                'refunds' => RefundRequests::enabled($tenant),
            ],
        ]);
    }

    // ── A1: receipts ────────────────────────────────────────────────────

    /** The receipts waiting for a person, oldest first (longest wait, first seen), 20 a page. */
    public function staffReceipts(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'finance');
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant, $user] = $auth;

        $page = self::pageOf($request);
        $base = Payment::where('tenant_id', $tenant->id)->whereIn('rail', Payment::REVIEWED_RAILS)->awaitingReview();
        $total = (clone $base)->count();
        $rows = $base->with(['order.botUser', 'order.plan'])->oldest('id')
            ->offset($page * self::PER_PAGE)->limit(self::PER_PAGE)->get();
        $mayDecide = ReceiptReview::mayReview($tenant, (int) $user->telegram_id);

        return response()->json([
            'ok' => true,
            'receipts' => $rows->map(fn (Payment $p) => $this->receiptRow($tenant, $user, $p))->values(),
            'page' => $page,
            'total' => $total,
            'more' => ($page + 1) * self::PER_PAGE < $total,
            // Whether THIS admin may approve or reject (the bot's reviewer test), so the app can draw
            // the buttons or a read-only list; the decision endpoints ask again.
            'canDecide' => $mayDecide,
            'reasons' => collect(PaymentReviewService::REASONS)->map(
                fn (array $r, string $code) => ['code' => $code, 'label' => $r['admin'], 'fraud' => $r['fraud']],
            )->values(),
        ]);
    }

    /** @return array<string, mixed> */
    private function receiptRow(Tenant $tenant, BotUser $staff, Payment $p): array
    {
        $order = $p->order;

        return [
            'id' => $p->id,
            'rail' => $p->rail,
            'railLabel' => Payment::railLabel($p->rail),
            'amount' => (int) ($p->expected_amount ?: $p->amount),
            // The order's own title; a wallet load has no plan.
            'title' => $order?->plan?->name ?? (($order?->meta['wallet_topup'] ?? false) ? 'شارژ کیف پول' : null),
            'topup' => (bool) ($order?->meta['wallet_topup'] ?? false),
            'tracking' => $order?->tracking_number ?? $p->tracking_number,
            'customer' => self::personOf($order?->botUser) + [
                'phone' => $order?->botUser?->phone,
                'banned' => (bool) $order?->botUser?->is_banned,
            ],
            'txid' => $p->txid,
            'hasImage' => trim((string) $p->receipt_path) !== '',
            'image' => trim((string) $p->receipt_path) !== '' ? $this->receiptImageUrl($tenant, $staff, $p) : null,
            // The filing time where it was recorded; older receipts only have the invoice's own
            // creation time, and `submittedRecorded` says which one this is.
            'submitted' => self::whenOf($p->submittedAt() ?? $p->created_at),
            'submittedRecorded' => $p->submittedAt() !== null,
        ];
    }

    /** A signed, expiring link to one receipt's photo, bound to the admin who asked. */
    private function receiptImageUrl(Tenant $tenant, BotUser $staff, Payment $p): string
    {
        return URL::temporarySignedRoute(
            'miniapp.staffReceiptImage',
            now()->addHours(2)->startOfHour(),
            ['slug' => $tenant->slug, 'payment' => $p->id, 'u' => $staff->id],
            absolute: false,
        );
    }

    /**
     * A receipt's photo, streamed through us (a Telegram file URL carries the bot token).
     *
     * GET + signature so an <img> can load it, like the ticket attachments — and, as there, the
     * reviewer test is re-asked on every request, so the link is no credential on its own.
     */
    public function staffReceiptImage(Request $request, string $slug, string $payment): Response|JsonResponse
    {
        $auth = $this->staffFile($request, $slug, 'finance');
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant] = $auth;

        $p = Payment::where('tenant_id', $tenant->id)->whereIn('rail', Payment::REVIEWED_RAILS)->find((int) $payment);
        if (! $p || trim((string) $p->receipt_path) === '') {
            return response()->json(['error' => 'فایل یافت نشد.'], 404);
        }
        $image = ReceiptImage::fetch($tenant, $p);
        if ($image === null) {
            return response()->json(['error' => 'دریافت تصویر ممکن نشد.'], 502);
        }

        // Only a picture is named as one; anything else is bytes to download, never a page on our origin.
        $mime = in_array(strtolower($image['mime']), ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)
            ? strtolower($image['mime']) : 'application/octet-stream';

        return response($image['bytes'], 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => $mime === 'application/octet-stream' ? 'attachment; filename="receipt"' : 'inline',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; sandbox",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * Load the receipt a decision acts on — or the refusal.
     *
     * The caller must pass the bot's reviewer test (not merely «has finance»: ReceiptReview::mayReview
     * is also who the receipt was sent to). A receipt that is no longer awaiting review is 409 and
     * carries its state, not 404: the second reviewer's tap is the ordinary case.
     *
     * @return array{0: Tenant, 1: BotUser, 2: Payment}|JsonResponse
     */
    private function decidable(Request $request, string $slug): array|JsonResponse
    {
        $auth = $this->staff($request, $slug, null);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant, $user] = $auth;
        if (! ReceiptReview::mayReview($tenant, (int) $user->telegram_id)) {
            return response()->json(['error' => 'دسترسی ندارید.', 'code' => 'scope'], 403);
        }

        $payment = Payment::where('tenant_id', $tenant->id)->whereIn('rail', Payment::REVIEWED_RAILS)
            ->with('order.botUser')->find(self::scalar($request, 'id'));
        if (! $payment) {
            return response()->json(['error' => 'پرداخت یافت نشد.'], 404);
        }
        if ($payment->status !== 'pending') {
            return response()->json(['error' => 'این پرداخت قبلاً بررسی شده است.', 'code' => 'decided', 'status' => $payment->status], 409);
        }

        return [$tenant, $user, $payment];
    }

    /**
     * «✅ تأیید» — the bot's own approval: PaymentReviewScreen::decide's path, minus the chat.
     *
     * The claim, the order lock, the double-approval refusal, the audit entry, fulfilment and the
     * customer's message all live in PaymentReviewService::approve(); this adds what the bot's tap
     * adds around it — the verdict written onto every copy of the receipt in Telegram — and answers
     * the reviewer's own sentences (ReceiptDecision) for an approval that did not go through.
     */
    public function staffReceiptApprove(Request $request, string $slug): JsonResponse
    {
        $auth = $this->decidable($request, $slug);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant, $user, $payment] = $auth;
        if (! $payment->receipt_path && ! $payment->txid) {
            // The bot's own query only ever offered a receipt (or TXID) that was filed.
            return response()->json(['error' => 'نامعتبر یا قبلاً بررسی شده.', 'code' => 'not_filed'], 422);
        }

        $lock = Cache::lock('miniapp:staffreceipt:'.$payment->id, 15);
        if (! $lock->get()) {
            return self::busy();
        }

        try {
            try {
                $result = app(PaymentReviewService::class)->approve($payment, (int) $user->telegram_id);
            } catch (Throwable $e) {
                report($e);
                // The money side may have committed before provisioning threw: a confirmed payment is
                // an approval that happened, and only the unconfirmed one is a failure to report.
                if ($payment->fresh()?->status !== 'confirmed') {
                    return response()->json(['error' => 'تأیید انجام نشد؛ دوباره تلاش کنید یا از ربات تأیید کنید.', 'code' => 'failed'], 500);
                }
                $result = ['processed' => true, 'payment' => $payment->fresh(), 'order' => $payment->order, 'topup' => (bool) ($payment->order?->meta['wallet_topup'] ?? false), 'cashback' => null];
            }

            if (! $result['processed']) {
                $notice = ReceiptDecision::unprocessed($result, $payment);

                return response()->json([
                    'error' => $notice['text'] ?? ReceiptDecision::CONCURRENT,
                    'code' => $notice['code'] ?? 'decided',
                ], 409);
            }

            $verdict = ReceiptDecision::approvedVerdict($result, ReceiptDecision::actorName($user->username, $user->first_name, (int) $user->telegram_id));
            $this->settleCopies($tenant, $payment, $verdict);
        } finally {
            $lock->release();
        }

        return response()->json([
            'ok' => true,
            'status' => 'confirmed',
            'topup' => (bool) $result['topup'],
            'cashback' => $result['cashback'] !== null ? (int) $result['cashback'] : null,
        ]);
    }

    /**
     * «❌ رد رسید» with one of the bot's canned reasons, optionally «⛔ رد + بلاک».
     *
     * The reasons are PaymentReviewService::REASONS — the customer is told that reason's own sentence.
     * The bot offers the block only beside the reasons marked fraud (a fake or a re-used receipt), so
     * the same is enforced here; an admin's own account is never blocked (the service refuses it and
     * the answer says so, as the bot's alert does).
     */
    public function staffReceiptReject(Request $request, string $slug): JsonResponse
    {
        $auth = $this->decidable($request, $slug);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant, $user, $payment] = $auth;

        $code = self::text($request, 'reason');
        if (! isset(PaymentReviewService::REASONS[$code])) {
            return response()->json(['error' => 'علت رد نامعتبر است.', 'code' => 'reason'], 422);
        }
        $block = $request->boolean('block');
        if ($block && ! PaymentReviewService::REASONS[$code]['fraud']) {
            return response()->json(['error' => 'بلاک کردن فقط برای رسید جعلی یا تکراری ممکن است.', 'code' => 'block'], 422);
        }

        $lock = Cache::lock('miniapp:staffreceipt:'.$payment->id, 15);
        if (! $lock->get()) {
            return self::busy();
        }

        try {
            $guards = app(Guards::class);
            $protectedAdmin = $block && ReceiptDecision::buyerIsAdmin($guards, $tenant, $payment);
            $result = app(PaymentReviewService::class)->reject($payment, $code, (int) $user->telegram_id, $block && ! $protectedAdmin);
            if (! $result['processed']) {
                return response()->json(['error' => 'این پرداخت قبلاً بررسی شده است.', 'code' => 'decided'], 409);
            }

            // Told exactly as a reject in the bot tells them: the reason, the tracking code, support.
            try {
                if ($bot = TelegramSender::bot($tenant)) {
                    RejectNotice::tell($bot, $payment, $result);
                }
            } catch (Throwable $e) {
                report($e);
            }

            $verdict = ReceiptDecision::rejectedVerdict($result, ReceiptDecision::actorName($user->username, $user->first_name, (int) $user->telegram_id), $protectedAdmin);
            $this->settleCopies($tenant, $payment, $verdict);
        } finally {
            $lock->release();
        }

        return response()->json([
            'ok' => true,
            'status' => 'rejected',
            'blocked' => (bool) $result['blocked'],
            'adminProtected' => $protectedAdmin,
        ]);
    }

    /** Every copy of the receipt in Telegram stops saying «waiting» — best effort, as after a tap in the bot. */
    private function settleCopies(Tenant $tenant, Payment $payment, string $verdict): void
    {
        ReceiptReview::settleFromOutside($tenant, $payment, $verdict);
    }

    // ── A5: refund requests ─────────────────────────────────────────────

    /** The customers' refund requests waiting for a decision, oldest first, with what the bot's card shows. */
    public function staffRefunds(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'finance');
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant] = $auth;

        $page = self::pageOf($request);
        $base = RefundRequest::where('tenant_id', $tenant->id)->pending();
        $total = (clone $base)->count();
        $rows = $base->with(['botUser', 'order', 'account.panel'])->orderBy('id')
            ->offset($page * self::PER_PAGE)->limit(self::PER_PAGE)->get();
        $screen = app(RefundRequestScreen::class);

        return response()->json([
            'ok' => true,
            // Whether customers are offered the button at all; pending requests stay decidable regardless.
            'offered' => RefundRequests::enabled($tenant),
            'windowDays' => RefundRequests::windowDays($tenant),
            // The bot's canned «no» sentences, so the reject sheet offers the same one-tap reasons.
            'reasons' => collect(RefundRequestScreen::REASONS)
                ->map(fn (array $reason, string $code) => ['code' => $code, 'label' => $reason['admin'], 'text' => $reason['customer']])
                ->values(),
            'requests' => $rows->map(fn (RefundRequest $r) => $this->refundRow($r, $screen->assessment($r)))->values(),
            'page' => $page,
            'total' => $total,
            'more' => ($page + 1) * self::PER_PAGE < $total,
        ]);
    }

    /**
     * @param  array{paid: int, suggested: int, blocked: bool, split: array<string, mixed>|null, refundable: bool, hold: string|null}  $a
     * @return array<string, mixed>
     */
    private function refundRow(RefundRequest $r, array $a): array
    {
        $order = $r->order;
        $account = $r->account;
        $pending = $r->isPending();

        return [
            'id' => $r->id,
            'status' => $r->status,
            'customer' => self::personOf($r->botUser),
            'tracking' => $order?->tracking_number,
            'renewal' => $order?->type === 'renew',
            'paid' => $a['paid'],
            'service' => $account ? PremiumEmoji::strip($account->displayName()) : null,
            'unusedPercent' => $a['split'] ? (int) round($a['split']['fraction'] * 100) : null,
            // The pro-rata figure the bot offers as «✅ تأیید — بازگشت N»; null when it cannot be offered.
            'suggested' => $pending && ! $a['blocked'] && $a['suggested'] > 0 && $a['suggested'] < $a['paid'] && $a['hold'] === null ? $a['suggested'] : null,
            'canFull' => $pending && $a['hold'] === null,
            // The reason an open request can only be rejected, in the bot's own sentence.
            'hold' => $a['hold'],
            'fullOnly' => $a['blocked'] || $account === null,
            'reason' => trim((string) $r->reason) ?: null,
            'note' => $r->note,
            'refunded' => $r->status === 'approved' ? (int) $r->amount : null,
            'requested' => self::whenOf($r->created_at),
            'purchased' => self::whenOf($order?->created_at),
        ];
    }

    /**
     * Decide one request: `decision` is `approve` (the suggested pro-rata amount), `full` (the whole
     * price) or `reject` (with an optional `note`, sent to the customer as the bot's does).
     *
     * RefundRequestScreen::approveRequest / rejectRequest are the bot's decision, called unchanged:
     * the ladder of refusals, the claim under the order's lock, RefundService, the audit entry and the
     * customer's message. Every refusal there is a 409/422 here with the bot's sentence.
     */
    public function staffRefundDecide(Request $request, string $slug): JsonResponse
    {
        $auth = $this->staff($request, $slug, 'finance');
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$tenant, $user] = $auth;

        $decision = self::text($request, 'decision');
        if (! in_array($decision, ['approve', 'full', 'reject'], true)) {
            return response()->json(['error' => 'تصمیم نامعتبر است.', 'code' => 'decision'], 422);
        }
        $note = mb_substr(trim(self::text($request, 'note')), 0, 500);

        $refund = RefundRequest::where('tenant_id', $tenant->id)->with(['botUser', 'order', 'account.panel'])->find(self::scalar($request, 'id'));
        if (! $refund) {
            return response()->json(['error' => 'این درخواست پیدا نشد؛ ممکن است حذف شده باشد.'], 404);
        }

        $lock = Cache::lock('miniapp:staffrefund:'.$refund->id, 15);
        if (! $lock->get()) {
            return self::busy();
        }

        try {
            $screen = app(RefundRequestScreen::class);
            $adminId = (int) $user->telegram_id;

            if ($decision === 'reject') {
                if (! $refund->isPending() || ! $screen->rejectRequest($tenant, $refund, $adminId, $note)) {
                    return $this->refundConflict($tenant, $refund, 'این درخواست پیدا نشد یا قبلاً بررسی شده است.', 'decided');
                }

                return response()->json(['ok' => true, 'request' => $this->refundView($tenant, $refund)]);
            }

            $expect = $request->input('expect');
            $answer = $screen->approveRequest($tenant, $refund, $adminId, $decision === 'full', null, is_numeric($expect) ? (int) $expect : null);
        } finally {
            $lock->release();
        }

        if ($answer['status'] === 'ok') {
            return response()->json([
                'ok' => true,
                'refunded' => (int) $answer['outcome']['amount'],
                'partial' => (bool) $answer['outcome']['partial'],
                'notes' => RefundService::operatorNotes($answer['outcome']['panel_problems']),
                'request' => $this->refundView($tenant, $refund),
            ]);
        }

        $http = match ($answer['code']) {
            'no_order' => 404,
            'decided', 'not_refundable', 'stale', 'amount_changed' => 409,
            default => 422,
        };

        return $this->refundConflict($tenant, $refund, $answer['message'], $answer['code'], $http);
    }

    /** The refusal carrying the request as it stands now, so the app redraws it instead of guessing. */
    private function refundConflict(Tenant $tenant, RefundRequest $refund, string $message, string $code, int $http = 409): JsonResponse
    {
        return response()->json(['error' => $message, 'code' => $code, 'request' => $this->refundView($tenant, $refund)], $http);
    }

    /** @return array<string, mixed> */
    private function refundView(Tenant $tenant, RefundRequest $refund): array
    {
        $fresh = RefundRequest::where('tenant_id', $tenant->id)->with(['botUser', 'order', 'account.panel'])->find($refund->id) ?? $refund;

        return $this->refundRow($fresh, app(RefundRequestScreen::class)->assessment($fresh));
    }
}
