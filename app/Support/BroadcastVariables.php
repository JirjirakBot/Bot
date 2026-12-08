<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Tenant;

/**
 * «{name}، تخفیف ویژهٔ شما…» — per-recipient words in a composed broadcast.
 *
 * Filled in for each recipient as it is sent, and for the admin's own preview and «ارسال آزمایشی»
 * with the admin's details, so what they approved is what each customer reads with their own name.
 * Only a COMPOSED message can carry them: a forwarded or copied message is Telegram's to deliver
 * unchanged, so its `{name}` would arrive as the literal text — the composer says so.
 */
final class BroadcastVariables
{
    /** token => what the admin is told it becomes */
    public const TOKENS = [
        '{name}' => 'نام کوچک مشتری',
        '{fullname}' => 'نام و نام خانوادگی',
        '{username}' => 'یوزرنیم تلگرام (با @)',
        '{wallet}' => 'موجودی کیف پول (تومان)',
        '{id}' => 'شناسهٔ عددی تلگرام',
        '{shop}' => 'نام فروشگاه',
    ];

    public static function present(string $text): bool
    {
        foreach (array_keys(self::TOKENS) as $token) {
            if (str_contains($text, $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The text with each token replaced for this recipient. HTML-escaped when the message is HTML:
     * a customer named «<b>» must not break the message for themselves.
     */
    public static function fill(string $text, ?BotUser $user, Tenant $tenant, bool $html): string
    {
        if (! self::present($text)) {
            return $text;
        }
        $first = trim((string) ($user->first_name ?? '')) ?: 'دوست عزیز';
        $full = trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: $first;
        $values = [
            '{name}' => $first,
            '{fullname}' => $full,
            '{username}' => $user?->username ? '@'.$user->username : $first,
            '{wallet}' => number_format((int) ($user->wallet_balance ?? 0)),
            '{id}' => (string) ($user->telegram_id ?? ''),
            '{shop}' => (string) ($tenant->branding['name'] ?? $tenant->name),
        ];
        if ($html) {
            $values = array_map(fn ($v) => htmlspecialchars($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $values);
        }

        return strtr($text, $values);
    }

    /** The help line under the composer prompt. */
    public static function help(): string
    {
        $lines = [];
        foreach (self::TOKENS as $token => $meaning) {
            $lines[] = $token.' ← '.$meaning;
        }

        return "متغیرها (برای هر مشتری جدا پر می‌شوند):\n".implode("\n", $lines);
    }
}
