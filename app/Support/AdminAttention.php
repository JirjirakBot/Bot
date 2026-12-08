<?php

namespace App\Support;

use App\Filament\Resources\Panels\PanelResource;
use App\Filament\Resources\Payments\PaymentResource;
use App\Filament\Resources\Resellers\ResellerResource;
use App\Services\AdminDashboard;

/**
 * What is waiting for a person right now, each with the screen that settles it. One list for the
 * header's bell and the dashboard's «نیازمند توجه» card, so the two never disagree.
 */
final class AdminAttention
{
    /**
     * Only the items that have something waiting.
     *
     * @return list<array{n: int, label: string, hint: string, icon: string, tone: string, url: string}>
     */
    public static function open(): array
    {
        $a = app(AdminDashboard::class)->attention();

        $items = [
            ['n' => $a['receipts'], 'label' => 'رسید در انتظار بررسی', 'hint' => 'منتظر تأیید یا رد شما', 'icon' => 'heroicon-o-receipt-percent', 'tone' => 'amber', 'url' => PaymentResource::getUrl('index')],
            ['n' => $a['resellers'], 'label' => 'نمایندگی منتظر تأیید', 'hint' => 'درخواست‌های تازه', 'icon' => 'heroicon-o-user-plus', 'tone' => 'primary', 'url' => ResellerResource::getUrl('index')],
            ['n' => $a['servers'], 'label' => 'سرور در دسترس نیست', 'hint' => 'بر اساس آخرین بررسی سلامت', 'icon' => 'heroicon-o-signal-slash', 'tone' => 'rose', 'url' => PanelResource::getUrl('index')],
        ];

        return array_values(array_filter($items, fn (array $i) => $i['n'] > 0));
    }
}
