<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Tenant;

/**
 * «Where customers' money goes just changed» — said to every admin of the shop, so one hijacked or dishonest account
 * cannot point the shop's income at its own wallet and have nobody notice until the books are read.
 */
final class PayoutAddressNotice
{
    public static function send(Tenant $tenant, ?BotUser $by, string $method, ?string $new, ?string $old = null): void
    {
        AdminNotifier::send($tenant, Ui::screen('🔔 آدرس دریافت پول فروشگاه تغییر کرد',
            Ui::field('💳', 'روش پرداخت', e($method)),
            Ui::field('🏦', 'آدرس جدید', $new !== null && $new !== '' ? '<code>'.e($new).'</code>' : 'حذف شد'),
            Ui::field('🗂', 'آدرس قبلی', $old !== null && $old !== '' ? '<code>'.e($old).'</code>' : '—'),
            Ui::field('👤', 'توسط', $by ? e(trim((string) $by->first_name)).' ('.(int) $by->telegram_id.')' : '—'),
            '',
            'اگر شما یا همکارتان این تغییر را نداده‌اید، همین حالا آدرس را از «💳 روش‌های پرداخت» درست کنید.',
        ), parseMode: 'HTML', scope: 'finance');
    }
}
