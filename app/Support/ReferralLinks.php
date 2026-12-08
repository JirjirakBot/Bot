<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Tenant;

class ReferralLinks
{
    public function forUser(Tenant $tenant, BotUser $user): ?string
    {
        $handle = trim((string) $tenant->bot_username);
        $telegramId = (string) $user->telegram_id;
        if ((int) $tenant->id !== (int) $user->tenant_id || ! ctype_digit($telegramId) || (int) $telegramId <= 0
            || preg_match('/\A[A-Za-z0-9_]{5,32}\z/', $handle) !== 1) {
            return null;
        }

        return "https://t.me/{$handle}?start={$telegramId}";
    }
}
