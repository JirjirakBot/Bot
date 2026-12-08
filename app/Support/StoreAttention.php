<?php

namespace App\Support;

use App\Filament\Store\Resources\Panels\PanelResource;
use App\Filament\Store\Resources\Payments\PaymentResource;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;

/**
 * What is waiting for a shop owner right now — their own shop's, never another's: receipts to review,
 * a server down, the subscription about to end. One list for the header's bell and the dashboard's
 * banner, as AdminAttention is for the install. Counts are cached for a minute per shop.
 */
final class StoreAttention
{
    /**
     * Only the items that have something waiting.
     *
     * @return list<array{n: int, label: string, hint: string, icon: string, tone: string, url: string|null}>
     */
    public static function open(?Tenant $shop): array
    {
        if ($shop === null) {
            return [];
        }

        $a = Cache::remember("store-attention:{$shop->id}", now()->addMinute(), fn () => [
            'receipts' => Payment::query()->where('tenant_id', $shop->id)->awaitingReview()->count(),
            'servers' => Panel::query()->where('tenant_id', $shop->id)->where('status', 'unreachable')->count(),
        ]);

        $items = [
            ['n' => $a['receipts'], 'label' => 'رسید در انتظار بررسی', 'hint' => 'در ربات تأیید یا رد کنید', 'icon' => 'heroicon-o-receipt-percent', 'tone' => 'amber', 'url' => PaymentResource::getUrl('index', panel: 'store')],
            ['n' => $a['servers'], 'label' => 'سرور در دسترس نیست', 'hint' => 'بر اساس آخرین بررسی سلامت', 'icon' => 'heroicon-o-signal-slash', 'tone' => 'rose', 'url' => PanelResource::getUrl('index', panel: 'store')],
        ];

        return array_values(array_filter($items, fn (array $i) => $i['n'] > 0 || $i['url'] === null));
    }
}
