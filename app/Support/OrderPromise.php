<?php

namespace App\Support;

use App\Models\Order;

/**
 * What the shop is allowed to tell a customer their payment is about to do.
 *
 * ── Why this is a class and not a `match` at each call site ──────────────────────────────────
 *
 * Three screens say a version of «پرداخت شد، حالا این اتفاق می‌افتد», and each had written its own
 * list of order shapes with its own `default` arm. A `default` that promises a service is a claim
 * about every order shape its author did not think of, and the shapes keep arriving: a wallet
 * top-up, a gift bought for somebody else, a hybrid top-up that pays an invoice, a location change,
 * three flavours of «add more» that change a service rather than create one.
 *
 * The concrete failure this exists to stop was «✅ سرویس شما فعال می‌شود» on a شارژ کیف پول — a
 * message that activates nothing and hands out no link, sent because the top-up was simply not one
 * of the branches. It was fixed once, on the receipt path, by adding a single `isTopup()` test
 * there; the same sentence stayed wrong on the instant-payment path, where it was held back only by
 * a different screen happening to hide the rails that reach it.
 *
 * So the question «what does this order actually do» gets ONE answer, and the callers choose only
 * the tense they need.
 *
 * ── The order of the tests is load-bearing ──────────────────────────────────────────────────
 *
 * It follows `ProvisionAccountJob`'s own header match, which is the list the admin-facing notice has
 * been using for longer. A hybrid top-up is tested before a plain one because it is both; a gift is
 * tested before the add-* branches because a gift order can carry nothing else that distinguishes
 * it; `type` is tested last because it is the coarsest signal on the row.
 */
final class OrderPromise
{
    /**
     * What is about to happen, for a payment that has ALREADY gone through.
     *
     * «پرداخت انجام شد! …» — the caller supplies the headline, this supplies the consequence.
     */
    public static function afterPayment(Order $order): string
    {
        $meta = $order->meta ?? [];

        return match (true) {
            self::isHybridTopUp($order) => 'کیف پول شما شارژ و همان لحظه صرف تکمیل سفارش شد؛ سرویس به‌زودی فعال می‌شود.',
            isset($meta['reseller_credit']) => 'اعتبار نمایندگی شما شارژ شد.',
            self::isWalletTopUp($order) => 'کیف پول شما شارژ شد. (این پرداخت سرویسی فعال نمی‌کند — از «🛒 خرید» اقدام کنید.)',
            is_array($meta['panel_seat'] ?? null) => self::seat((string) ($meta['panel_seat']['action'] ?? 'buy'), false),
            $order->type === 'migrate' => 'لوکیشن سرویس شما در حال تغییر است.',
            (int) ($meta['add_gb'] ?? 0) > 0 => 'حجم سرویس شما افزوده می‌شود.',
            (int) ($meta['add_days'] ?? 0) > 0 => 'به مدت سرویس شما افزوده می‌شود.',
            (int) ($meta['add_users'] ?? 0) > 0 => 'ظرفیت اتصال هم‌زمان سرویس شما افزوده می‌شود.',
            $order->type === 'renew' => 'سرویس شما در حال تمدید است.',
            default => 'سرویس شما به‌زودی فعال و لینک اشتراک ارسال می‌شود.',
        };
    }

    /**
     * What WILL happen once a human approves the money — the card-to-card receipt wording.
     *
     * Same branches, future tense, and «پس از تأیید پرداخت،» prefixed by the caller. Kept beside
     * afterPayment() rather than derived from it because a couple of the sentences genuinely differ
     * in more than tense, and a clever transformation between them would be the thing that breaks.
     */
    public static function afterApproval(Order $order): string
    {
        $meta = $order->meta ?? [];

        return match (true) {
            self::isHybridTopUp($order) => 'کیف پول شما شارژ و صرف تکمیل همان سفارش می‌شود و سرویس فعال خواهد شد.',
            isset($meta['reseller_credit']) => 'همین مبلغ به اعتبار نمایندگی شما اضافه می‌شود.',
            self::isWalletTopUp($order) => 'کیف پول شما شارژ می‌شود. (این پرداخت سرویسی فعال نمی‌کند.)',
            is_array($meta['panel_seat'] ?? null) => self::seat((string) ($meta['panel_seat']['action'] ?? 'buy'), true),
            $order->type === 'migrate' => 'لوکیشن سرویس شما تغییر می‌کند.',
            (int) ($meta['add_gb'] ?? 0) > 0 => 'حجم سرویس شما افزوده می‌شود.',
            (int) ($meta['add_days'] ?? 0) > 0 => 'به مدت سرویس شما افزوده می‌شود.',
            (int) ($meta['add_users'] ?? 0) > 0 => 'ظرفیت اتصال هم‌زمان سرویس شما افزوده می‌شود.',
            $order->type === 'renew' => 'سرویس شما تمدید می‌شود.',
            default => 'سرویس شما فعال می‌شود.',
        };
    }

    /** «🧑‍💼 پنل نمایندگی»: a dashboard login, not a subscription link — said as what it is. */
    private static function seat(string $action, bool $future): string
    {
        return match ($action) {
            'renew' => $future ? 'پنل نمایندگی شما تمدید می‌شود.' : 'پنل نمایندگی شما در حال تمدید است.',
            'gb' => 'حجم پنل نمایندگی شما افزوده می‌شود.',
            'users' => 'ظرفیت کاربر پنل نمایندگی شما افزوده می‌شود.',
            default => $future
                ? 'پنل نمایندگی شما ساخته و اطلاعات ورود برایتان فرستاده می‌شود.'
                : 'پنل نمایندگی شما به‌زودی ساخته و اطلاعات ورود ارسال می‌شود.',
        };
    }

    /**
     * A wallet load — the discriminator is `meta['wallet_topup']`, never `type='topup'`.
     *
     * Buying extra gigabytes or extra days is written with the same `type` and those DO change a
     * service, which is why the type test is the wrong one and has been since the flag existed.
     */
    public static function isWalletTopUp(Order $order): bool
    {
        return (bool) ($order->meta['wallet_topup'] ?? false);
    }

    /**
     * A top-up the customer did not ask for: they were short on an invoice and the shop charged the
     * gap so it could pay it. Still a `wallet_topup`, so it must be tested first.
     */
    public static function isHybridTopUp(Order $order): bool
    {
        return self::isWalletTopUp($order) && (bool) ($order->meta['hybrid'] ?? false);
    }
}
