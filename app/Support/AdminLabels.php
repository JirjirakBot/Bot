<?php

namespace App\Support;

/**
 * The words and colours for a status, said the same way in both consoles — a seller's grid must not
 * print `provisioning` where the operator's says «در حال ساخت».
 */
final class AdminLabels
{
    public const ORDER_STATUS = [
        'pending' => ['در انتظار پرداخت', 'warning'],
        'paid' => ['پرداخت‌شده', 'success'],
        'provisioning' => ['در حال ساخت', 'info'],
        'active' => ['فعال', 'success'],
        'failed' => ['ناموفق', 'danger'],
        'canceled' => ['لغوشده', 'gray'],
        'refunded' => ['بازگشت وجه', 'warning'],
    ];

    public const ORDER_TYPE = [
        'new' => 'خرید جدید',
        'renew' => 'تمدید',
        'topup' => 'شارژ کیف پول',
        'migrate' => 'انتقال سرویس',
    ];

    public const PAYMENT_STATUS = [
        'pending' => ['در انتظار', 'warning'],
        'confirmed' => ['تأییدشده', 'success'],
        'failed' => ['ناموفق', 'danger'],
        'expired' => ['منقضی', 'gray'],
        'refunded' => ['بازگشت وجه', 'info'],
    ];

    public static function orderStatus(?string $s): string
    {
        return self::ORDER_STATUS[$s][0] ?? (string) $s;
    }

    public static function orderStatusColor(?string $s): string
    {
        return self::ORDER_STATUS[$s][1] ?? 'gray';
    }

    public static function orderType(?string $s): string
    {
        return self::ORDER_TYPE[$s] ?? (string) $s;
    }

    public static function paymentStatus(?string $s): string
    {
        return self::PAYMENT_STATUS[$s][0] ?? (string) $s;
    }

    public static function paymentStatusColor(?string $s): string
    {
        return self::PAYMENT_STATUS[$s][1] ?? 'gray';
    }

    /** «۱۵۲٬۰۰۰ تومان» for a grid cell. */
    public static function toman(mixed $amount): string
    {
        return AdminFormat::money((int) $amount);
    }
}
