<?php

namespace App\Support;

use App\Models\Panel;
use App\Models\Payment;
use App\Models\Reseller;
use Illuminate\Support\Facades\Cache;

/**
 * The Super Admin sidebar's counts — only what needs a person: resellers
 * waiting for approval, receipts waiting for review, servers out of reach. Cached for a minute: every page of the panel draws the sidebar.
 */
final class AdminBadges
{
    /** @return array{resellers:int, receipts:int, servers:int} */
    public static function counts(): array
    {
        return Cache::remember('admin:nav-badges', now()->addMinute(), fn () => [
            'resellers' => Reseller::where('status', 'pending')->count(),
            'receipts' => Payment::query()->awaitingReview()->count(),
            'servers' => Panel::where('status', '!=', 'active')->count(),
        ]);
    }

    /** The badge text, or null when there is nothing to do — an empty «۰» badge is noise. */
    public static function label(string $key): ?string
    {
        $n = self::counts()[$key] ?? 0;

        return $n > 0 ? Jalali::digits((string) $n) : null;
    }
}
