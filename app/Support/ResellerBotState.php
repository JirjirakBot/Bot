<?php

namespace App\Support;

use App\Models\Reseller;
use App\Models\Tenant;

/**
 * How a reseller bot's running state is SHOWN — the same icon and words on the reseller's own list
 * and on the parent admin's, so the two people talking about one bot see the same thing.
 *
 * The state itself is decided by {@see Tenant::resellerBotState()}.
 */
final class ResellerBotState
{
    public static function icon(string $state): string
    {
        return match ($state) {
            'active' => '✅',
            'paused' => '⏸',
            'disabled' => '⛔',
            'suspended' => '🔒',
            'removed' => '🗑',
            default => '⚪️',
        };
    }

    public static function label(string $state): string
    {
        return match ($state) {
            'active' => 'فعال',
            'paused' => 'متوقف‌شده توسط نماینده',
            'disabled' => 'غیرفعال‌شده توسط مدیر',
            'suspended' => 'تعلیق به‌خاطر تعلیق نمایندگی',
            'removed' => 'حذف‌شده توسط نماینده',
            default => $state,
        };
    }

    /** «✅ @shop_bot» — one bot as a list row. */
    public static function row(Tenant $bot, ?Reseller $owner = null): string
    {
        $name = $bot->bot_username ? '@'.$bot->bot_username : $bot->brandName();

        return self::icon($bot->resellerBotState($owner)).' '.$name;
    }
}
