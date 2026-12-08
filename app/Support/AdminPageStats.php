<?php

namespace App\Support;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;

/**
 * The counts under each Super Admin page's title (HasJirjirakHeader): real, install-wide, cached
 * for a minute. Plain arrays only — what is cached must come back out of Redis as it went in.
 */
final class AdminPageStats
{
    /**
     * The page's counts as cards: label, value, colour and icon. When the first count is the whole
     * («همهٔ …»), each later one also carries its share of it, for the card's thin bar.
     *
     * @return list<array{label: string, value: string, tone: string, icon: string, share: int|null}>
     */
    public static function for(string $page): array
    {
        $rows = Cache::remember("admin-page-stats:v2:{$page}", now()->addMinute(), fn () => self::compute($page));
        $whole = isset($rows[0]) && str_starts_with($rows[0][0], 'همهٔ') && ($rows[0][4] ?? null) !== 'money' ? max(0, (int) $rows[0][1]) : null;

        return array_map(fn (array $r) => [
            'label' => $r[0],
            // A row may be money (5th element «money»): toman, shortened the way the dashboard does.
            'value' => ($r[4] ?? null) === 'money' ? AdminFormat::compact((int) $r[1]).' تومان' : AdminFormat::num($r[1]),
            'tone' => $r[2],
            'icon' => $r[3] ?? self::ICONS[$r[2]] ?? 'heroicon-o-chart-bar',
            'share' => $whole !== null && $whole > 0 && $r !== $rows[0] ? (int) round($r[1] * 100 / $whole) : null,
        ], $rows);
    }

    /** A card's icon when its row names none: by what its colour means. */
    private const ICONS = [
        'primary' => 'heroicon-o-squares-2x2',
        'green' => 'heroicon-o-check-circle',
        'rose' => 'heroicon-o-x-circle',
        'amber' => 'heroicon-o-clock',
        'sky' => 'heroicon-o-chart-bar',
        'gray' => 'heroicon-o-minus-circle',
        'pink' => 'heroicon-o-sparkles',
    ];

    /** @return list<array{0: string, 1: int, 2: string, 3?: string, 4?: string}> */
    private static function compute(string $page): array
    {
        $month = now()->subDays(29)->startOfDay();

        return match ($page) {
            'resellers' => [
                ['اعتبار کل نماینده‌ها', (int) Reseller::sum('credit'), 'green', 'heroicon-o-wallet', 'money'],
                ['ربات‌های نمایندگان', Tenant::whereNotNull('reseller_id')->whereNull('removed_at')->count(), 'primary', 'heroicon-o-cpu-chip'],
                ['منتظر تأیید', Reseller::where('status', 'pending')->count(), 'amber', 'heroicon-o-user-plus'],
            ],
            'orders' => [
                ['درآمد ۳۰ روز', (int) Order::query()->sales()->where('created_at', '>=', $month)->sum('amount'), 'green', 'heroicon-o-banknotes', 'money'],
                ['فروش امروز', Order::query()->sales()->where('created_at', '>=', now()->startOfDay())->count(), 'sky', 'heroicon-o-shopping-bag'],
                ['فروش ۳۰ روز', Order::query()->sales()->where('created_at', '>=', $month)->count(), 'primary', 'heroicon-o-chart-bar'],
                ['منتظر پرداخت', Order::where('status', 'pending')->where('created_at', '>=', $month)->count(), 'amber'],
            ],
            'payments' => [
                ['منتظر بررسی', Payment::query()->awaitingReview()->count(), 'amber', 'heroicon-o-receipt-percent'],
                ['تأییدشدهٔ امروز', Payment::where('status', 'confirmed')->where('updated_at', '>=', now()->startOfDay())->count(), 'green'],
                ['ناموفق ۳۰ روز', Payment::where('status', 'failed')->where('updated_at', '>=', $month)->count(), 'rose'],
            ],
            'customers' => [
                ['تازهٔ ۳۰ روز', BotUser::where('created_at', '>=', $month)->count(), 'green', 'heroicon-o-user-plus'],
                ['با سرویس فعال', BotUser::whereHas('accounts', fn ($q) => $q->where('status', 'active'))->count(), 'primary', 'heroicon-o-bolt'],
                ['موجودی کیف پول‌ها', (int) BotUser::sum('wallet_balance'), 'sky', 'heroicon-o-wallet', 'money'],
                ['مسدود', BotUser::where('is_banned', true)->count(), 'rose', 'heroicon-o-no-symbol'],
            ],
            'categories' => [
                ['همهٔ دسته‌ها', Category::count(), 'primary', 'heroicon-o-rectangle-stack'],
                ['نمایش در ربات', Category::where('is_visible', true)->count(), 'green', 'heroicon-o-eye'],
            ],
            'plans' => [
                ['همهٔ پلن‌ها', Plan::count(), 'primary', 'heroicon-o-cube'],
                ['فعال', Plan::where('is_active', true)->count(), 'green'],
                ['غیرفعال', Plan::where('is_active', false)->count(), 'gray'],
            ],
            'panels' => [
                ['سرویس فعال روی سرورها', Account::where('status', 'active')->count(), 'primary', 'heroicon-o-bolt'],
                ['در دسترس', Panel::where('status', 'active')->count(), 'green', 'heroicon-o-signal'],
                ['در دسترس نیست', Panel::where('status', '!=', 'active')->count(), 'rose', 'heroicon-o-signal-slash'],
            ],
            // Changes, not report views — the same line the list draws by default.
            'audit' => [
                ['تغییرات امروز', AuditLog::where('action', 'not like', '%.viewed')->where('created_at', '>=', now()->startOfDay())->count(), 'primary', 'heroicon-o-bolt'],
                ['تغییرات ۷ روز اخیر', AuditLog::where('action', 'not like', '%.viewed')->where('created_at', '>=', now()->subDays(6)->startOfDay())->count(), 'sky', 'heroicon-o-calendar-days'],
                ['خطا و حذف ۷ روز', AuditLog::where(fn ($q) => $q->where('action', 'like', '%.failed')->orWhere('action', 'like', '%.deleted%')->orWhere('action', 'like', '%.rejected'))->where('created_at', '>=', now()->subDays(6)->startOfDay())->count(), 'rose', 'heroicon-o-exclamation-triangle'],
            ],
            default => [],
        };
    }
}
