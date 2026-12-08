<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * «🖼 عکس خوش‌آمد» — the picture the main menu is sent under, with the welcome as its caption.
 *
 * Stored as the Telegram file_id the admin's upload came back with, on the shop's OWN branding — the
 * same bucket as the welcome text it decorates. A reseller's bot therefore has its own picture or
 * none, exactly as it has its own welcome sentence: the two are one message and must not come from
 * two different shops.
 *
 * ── The caption limit ───────────────────────────────────────────────────────────────────────
 *
 * Telegram caps a photo caption at 1024 characters and a message at 4096, and the welcome is
 * seller-written. A welcome that fits goes out as ONE message: the photo, the words under it and the
 * menu buttons on it. One that does not is sent as the photo alone followed by the welcome as an
 * ordinary message carrying the menu — worse-looking, still complete, and never a failed /start.
 */
final class WelcomePhoto
{
    public const KEY = 'welcome_photo';

    /** Telegram's cap on a photo caption. */
    public const CAPTION_LIMIT = 1024;

    /** The file_id to send, or null when the shop has no welcome picture. */
    public static function of(Tenant $tenant): ?string
    {
        $photo = trim((string) (($tenant->branding ?? [])[self::KEY] ?? ''));

        return $photo !== '' ? $photo : null;
    }

    /**
     * Would this welcome fit under the photo as its caption?
     *
     * Measured on what the customer reads: a premium-emoji tag is markup that becomes one glyph on
     * the wire, so counting its angle brackets would push a welcome that fits onto the two-message
     * path for no reason.
     */
    public static function fitsCaption(string $text): bool
    {
        return mb_strlen(PremiumEmoji::strip($text)) <= self::CAPTION_LIMIT;
    }

    public static function put(Tenant $tenant, ?string $fileId): void
    {
        $branding = $tenant->branding ?? [];
        $branding[self::KEY] = trim((string) $fileId);
        $tenant->update(['branding' => $branding]);
    }
}
