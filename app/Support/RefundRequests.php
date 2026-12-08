<?php

namespace App\Support;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\Tenant;
use App\Services\RefundService;

/**
 * Whether a customer may ask for their money back, and on what terms.
 *
 * «دکمه درخواست بازگشت وجه سرویس از سمت کاربر وجود داره؟ که ادمین تأیید کنه» — «البته اگه فعال
 * کرده باشیم اینم میتونه خوب باشه». Both halves of that are requirements: the button, and the shop
 * choosing whether it exists at all.
 *
 * ── Off by default, and not because of caution ──────────────────────────────────────────────
 *
 * A visible refund button changes what a shop is promising. Some sellers want it (it is cheaper than
 * a ticket and it converts an argument into a form); others sell services where a refund is not on
 * offer, and putting the button in front of their customers would create the expectation that it is.
 * That is the seller's commercial decision, so the switch ships off — the same reasoning as
 * `card_exact_amount`.
 *
 * ── The window has a real default, unlike most settings here ────────────────────────────────
 *
 * Seven days. Almost every setting in this application defaults to «no limit» because a limit nobody
 * chose is a limit nobody can explain, but a refund window is the exception: a seller who turns the
 * switch on and never sees the second setting would otherwise be accepting refund requests on
 * services bought eleven months ago. Seven days is the ordinary commercial term, it is stated on the
 * screen next to the switch, and `0` still means «no limit» for a shop that wants that.
 *
 * ── What the customer is told, in one string ─────────────────────────────────────────────────
 *
 * {@see refusal()} returns the reason a request cannot be made, or null. One string rather than an
 * enum because every caller does the same thing with it — shows it — and because a customer refused
 * without a reason opens the ticket the button was there to prevent.
 */
final class RefundRequests
{
    public const SWITCH = 'refund_request';

    /** Branding key for the window, in days. */
    public const WINDOW_KEY = 'refund_request_days';

    /** See the class note: the one place in this file with an opinionated default. */
    public const DEFAULT_WINDOW = 7;

    public static function enabled(Tenant $tenant): bool
    {
        return Switches::enabled($tenant, self::SWITCH);
    }

    /** How many days after the purchase a refund may still be asked for; 0 = no limit. */
    public static function windowDays(Tenant $tenant): int
    {
        $raw = $tenant->branding[self::WINDOW_KEY] ?? null;

        return $raw === null ? self::DEFAULT_WINDOW : max(0, min(3650, (int) $raw));
    }

    /**
     * The request already made on this service, whatever became of it.
     *
     * By the service as well as by its order: a request on a once-free service is filed against the
     * renewal that paid for it (see refundableOrder()), not against `account->order_id`.
     */
    public static function existing(Account $account): ?RefundRequest
    {
        $orders = array_values(array_filter([(int) $account->order_id, (int) self::refundableOrder($account)?->id]));

        return RefundRequest::where(fn ($q) => $q->where('account_id', $account->id)
            ->when($orders !== [], fn ($q) => $q->orWhereIn('order_id', $orders)))
            ->latest('id')
            ->first();
    }

    /**
     * The order a refund would come out of, or null when there is nothing to give back.
     *
     * The account's own originating order — or, for a service that started free and was renewed for
     * money, that renewal (RefundService::payingRenewal) — and only while it is still refundable. The
     * same rule the operator's own button follows, so the customer is never offered something the
     * shop then cannot do.
     */
    public static function refundableOrder(Account $account): ?Order
    {
        $order = RefundService::payingRenewal($account) ?? $account->order;

        return $order !== null
            && (int) $order->amount > 0
            && in_array($order->status, ['paid', 'active'], true)
            && ! ($order->meta['refunded'] ?? false)
                ? $order
                : null;
    }

    /**
     * Why this customer cannot ask for a refund on this service right now, in Persian — or null.
     *
     * The order of the checks is the order a customer would ask the questions in, so the first
     * refusal they see is the most specific one that applies.
     */
    public static function refusal(Tenant $tenant, Account $account): ?string
    {
        if (! self::enabled($tenant)) {
            return 'درخواست بازگشت وجه در این فروشگاه فعال نیست.';
        }

        $order = self::refundableOrder($account);
        if (! $order) {
            return 'برای این سرویس پرداختی قابل بازگشت ثبت نشده است.';
        }

        // NOT refused for a sale that billed a reseller's prepaid credit
        // (RefundService::partialBlocked). It was, on the grounds that such an order can
        // only be refunded in full and «کل مبلغ» is not the customer's decision — but a request is
        // not a refund: the operator decides, and the queue offers exactly what their own service
        // screen does, the whole price or a refusal. Refusing here sent every customer of a reseller
        // sub-bot to a ticket with no button,
        // in a shop whose window read «بدون محدودیت»: «برای بعضی از مشتری‌ها نمایش داده نمی‌شه».

        $window = self::windowDays($tenant);
        if ($window > 0 && $order->created_at !== null && $order->created_at->addDays($window)->isPast()) {
            return 'مهلت درخواست بازگشت وجه برای این سرویس ('
                .Num::persian((string) $window).' روز پس از خرید) گذشته است.';
        }

        $existing = self::existing($account);
        if ($existing !== null) {
            return match ($existing->status) {
                'pending' => 'درخواست بازگشت وجه شما ثبت شده و در انتظار بررسی است.',
                'approved' => 'برای این سرویس قبلاً بازگشت وجه انجام شده است.',
                default => 'درخواست بازگشت وجه شما بررسی و رد شد'
                    .(trim((string) $existing->note) !== '' ? ': '.trim((string) $existing->note) : '.')
                    ."\nاگر توضیحی دارید، از «پشتیبانی» پیام بدهید.",
            };
        }

        return null;
    }

    /**
     * File the request — one per order, however many times it is sent.
     *
     * firstOrCreate against the unique index on order_id, so a double-tap cannot put the same money
     * in the queue twice — the index is the guarantee, this is just the polite path to it. The
     * caller has already asked refusal(); this takes the order from refundableOrder() again so the
     * row names the payment a refund would actually come out of.
     */
    public static function file(Account $account, BotUser $user, string $reason): ?RefundRequest
    {
        $order = self::refundableOrder($account);
        if ($order === null) {
            return null;
        }

        return RefundRequest::firstOrCreate(
            ['order_id' => $order->id],
            [
                'tenant_id' => $account->tenant_id,
                'bot_user_id' => $user->id,
                'account_id' => $account->id,
                'status' => 'pending',
                'reason' => $reason,
            ],
        );
    }

    /** Can this customer ask, right now? */
    public static function allowed(Tenant $tenant, Account $account): bool
    {
        return self::refusal($tenant, $account) === null;
    }

    /**
     * Has this request's order stopped being the one a refund of its service would come out of?
     *
     * A request stores the order that was refundable when the customer asked — and on a renewed
     * service that changes: a newer paid renewal becomes the payment behind it, a later one fails or
     * is refunded and an earlier one is the payment again. Approving it as stored refunded a period
     * the customer had already used and deleted the service with the newer renewal on it. So it is
     * asked again at the moment of the decision, by the same rule every refund follows.
     *
     * Not asked of a request whose service is gone: there is nothing to measure it against, and the
     * whole price stays the operator's to give back, as it always was.
     */
    public static function stale(RefundRequest $request): bool
    {
        $account = $request->account;
        $order = $request->order;

        return $account !== null && $order !== null && ! (self::refundableOrder($account)?->is($order) ?? false);
    }

    /** Why a stale request is closed — sent to the customer and kept as the request's note. */
    public const STALE_NOTE = 'این درخواست برای پرداختی بود که دیگر پرداخت فعلی سرویس شما نیست '
        .'(پس از ثبت آن، سرویس تمدید شده یا وضعیت پرداخت‌هایش تغییر کرده است).';

    /**
     * Money on its way to this service that a refund would strand — or null.
     *
     * MoneyInFlight's question (a renewal receipt waiting, a paid top-up being built), less the order
     * being refunded itself: refunding a renewal that is still `paid` is that renewal's own refund,
     * not a second order the delete would break.
     */
    public static function inFlight(Account $account, Order $refunding): ?Order
    {
        $open = MoneyInFlight::orderFor($account);

        return $open !== null && ! $open->is($refunding) ? $open : null;
    }

    /** The warning both refund screens show while inFlight() names an order. */
    public static function inFlightNote(Order $inFlight): string
    {
        return '⚠️ برای این سرویس پول در جریان است: '.e(MoneyInFlight::describe($inFlight)).'. '
            .'بازگشت وجه سرویس را حذف می‌کند و آن سفارش دیگر انجام نمی‌شود؛ اول تکلیف آن را روشن کنید '
            .'(رد رسید یا صبر تا انجام شدن)، بعد دوباره همین‌جا را باز کنید.';
    }

    /** How many requests are waiting for a decision — for the queue's own button and the checklist. */
    public static function pendingCount(Tenant $tenant): int
    {
        return RefundRequest::where('tenant_id', $tenant->id)->pending()->count();
    }
}
