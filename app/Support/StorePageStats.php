<?php

namespace App\Support;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use Illuminate\Support\Facades\Cache;

/**
 * The count cards under each shop-console page's banner (HasJirjirakHeader), as AdminPageStats is
 * for the install — but every figure is ONE shop's: each query carries `tenant_id = $shop`, and the
 * cache key carries the shop too, so a busy shop's numbers can never be served to another.
 */
final class StorePageStats
{
    /** @return list<array{label: string, value: string, tone: string, icon: string, share: int|null}> */
    public static function for(string $page, int $shop): array
    {
        if ($shop <= 0) {
            return [];
        }
        $rows = Cache::remember("store-page-stats:{$shop}:{$page}", now()->addMinute(), fn () => self::compute($page, $shop));
        $whole = isset($rows[0]) && str_starts_with($rows[0][0], 'همهٔ') && ($rows[0][4] ?? null) !== 'money' ? max(0, (int) $rows[0][1]) : null;

        return array_map(fn (array $r) => [
            'label' => $r[0],
            'value' => ($r[4] ?? null) === 'money' ? AdminFormat::compact((int) $r[1]).' تومان' : AdminFormat::num($r[1]),
            'tone' => $r[2],
            'icon' => $r[3],
            'share' => $whole !== null && $whole > 0 && $r !== $rows[0] ? (int) round($r[1] * 100 / $whole) : null,
        ], $rows);
    }

    /** @return list<array{0: string, 1: int, 2: string, 3: string, 4?: string}> */
    private static function compute(string $page, int $shop): array
    {
        $month = now()->subDays(29)->startOfDay();
        $orders = fn () => Order::query()->where('tenant_id', $shop);

        return match ($page) {
            'orders' => [
                ['فروش ۳۰ روز', (int) $orders()->sales()->where('created_at', '>=', $month)->sum('amount'), 'green', 'heroicon-o-banknotes', 'money'],
                ['سفارش‌های امروز', $orders()->sales()->where('created_at', '>=', now()->startOfDay())->count(), 'sky', 'heroicon-o-shopping-bag'],
                ['سفارش‌های ۳۰ روز', $orders()->sales()->where('created_at', '>=', $month)->count(), 'primary', 'heroicon-o-chart-bar'],
                ['منتظر پرداخت', $orders()->where('status', 'pending')->where('created_at', '>=', $month)->count(), 'amber', 'heroicon-o-clock'],
            ],
            'payments' => [
                ['منتظر بررسی', Payment::query()->where('tenant_id', $shop)->awaitingReview()->count(), 'amber', 'heroicon-o-receipt-percent'],
                ['تأییدشدهٔ امروز', Payment::query()->where('tenant_id', $shop)->where('status', 'confirmed')->where('updated_at', '>=', now()->startOfDay())->count(), 'green', 'heroicon-o-check-circle'],
                ['ناموفق ۳۰ روز', Payment::query()->where('tenant_id', $shop)->where('status', 'failed')->where('updated_at', '>=', $month)->count(), 'rose', 'heroicon-o-x-circle'],
            ],
            'customers' => [
                ['همهٔ مشتریان', BotUser::query()->where('tenant_id', $shop)->count(), 'primary', 'heroicon-o-users'],
                ['تازهٔ ۳۰ روز', BotUser::query()->where('tenant_id', $shop)->where('created_at', '>=', $month)->count(), 'green', 'heroicon-o-user-plus'],
                ['با سرویس فعال', BotUser::query()->where('tenant_id', $shop)->whereHas('accounts', fn ($q) => $q->where('status', 'active'))->count(), 'sky', 'heroicon-o-bolt'],
                ['مسدود', BotUser::query()->where('tenant_id', $shop)->where('is_banned', true)->count(), 'rose', 'heroicon-o-no-symbol'],
            ],
            'plans' => [
                ['همهٔ پلن‌ها', Plan::query()->where('tenant_id', $shop)->count(), 'primary', 'heroicon-o-cube'],
                ['فعال', Plan::query()->where('tenant_id', $shop)->where('is_active', true)->count(), 'green', 'heroicon-o-check-circle'],
                ['غیرفعال', Plan::query()->where('tenant_id', $shop)->where('is_active', false)->count(), 'gray', 'heroicon-o-minus-circle'],
            ],
            'categories' => [
                ['همهٔ دسته‌ها', Category::query()->where('tenant_id', $shop)->count(), 'primary', 'heroicon-o-rectangle-stack'],
                ['نمایش در ربات', Category::query()->where('tenant_id', $shop)->where('is_visible', true)->count(), 'green', 'heroicon-o-eye'],
            ],
            'panels' => [
                ['سرویس فعال روی سرورها', Account::query()->where('tenant_id', $shop)->where('status', 'active')->count(), 'primary', 'heroicon-o-bolt'],
                ['در دسترس', Panel::query()->where('tenant_id', $shop)->where('status', 'active')->count(), 'green', 'heroicon-o-signal'],
                ['در دسترس نیست', Panel::query()->where('tenant_id', $shop)->where('status', 'unreachable')->count(), 'rose', 'heroicon-o-signal-slash'],
            ],
            default => [],
        };
    }
}
