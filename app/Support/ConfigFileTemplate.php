<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Tenant;
use App\Panels\Data\ConfigFile;

/**
 * «📄 نام و توضیح فایل کانفیگ» — the shop's own wording for the WireGuard / AmneziaWG / OpenVPN
 * files it sends as documents.
 *
 * A panel names the file after its own account («wg-1.conf») and the caption is the profile's label;
 * a seller wants the customer to see their brand and service name instead. The panel's file CONTENT
 * is never touched — only the filename and the caption Telegram shows — and the extension always
 * stays the panel's, because that is what the customer's app opens it by.
 *
 * Storage: `tenants.branding['config_file'] = {filename, caption}`, both optional. Nothing set means
 * nothing changes, which is how every shop behaves today.
 *
 * Placeholders: {name} the service's name, {id} its number, {shop} the shop's name, {protocol} the
 * profile's protocol, {label} the panel's own label (caption only meaningful). An unknown {word} is
 * left as typed so a typo is visible rather than silently dropped.
 */
final class ConfigFileTemplate
{
    public const KEY = 'config_file';

    public const MAX_LENGTH = 120;

    /** The expanded caption's cap — under Telegram's 1024 with room for the prefix. */
    public const MAX_CAPTION = 900;

    /** The official WireGuard app names a tunnel after the file and takes at most 15 of these characters. */
    private const WIREGUARD_NAME = 15;

    public static function filename(Tenant $tenant): string
    {
        return trim((string) (($tenant->branding[self::KEY] ?? [])['filename'] ?? ''));
    }

    public static function caption(Tenant $tenant): string
    {
        return trim((string) (($tenant->branding[self::KEY] ?? [])['caption'] ?? ''));
    }

    /** @param  'filename'|'caption'  $field */
    public static function set(Tenant $tenant, string $field, string $value): void
    {
        $branding = $tenant->branding ?? [];
        $current = $branding[self::KEY] ?? [];
        $value = mb_substr(trim($value), 0, self::MAX_LENGTH);
        if ($value === '') {
            unset($current[$field]);
        } else {
            $current[$field] = $value;
        }
        if ($current === []) {
            unset($branding[self::KEY]);
        } else {
            $branding[self::KEY] = $current;
        }
        $tenant->update(['branding' => $branding]);
    }

    /** The file as it should be sent: the panel's content, the shop's name and caption (when set). */
    public static function apply(ConfigFile $file, Account $account): ConfigFile
    {
        $tenant = $account->tenant;
        if (! $tenant) {
            return $file;
        }

        $filename = self::filename($tenant);
        $caption = self::caption($tenant);
        if ($filename === '' && $caption === '') {
            return $file;
        }

        // A copy, so a caller holding the panel's own object (or an adapter that caches it) keeps it.
        $file = clone $file;

        $values = [
            '{name}' => $account->displayName(),
            '{id}' => (string) $account->id,
            '{shop}' => $tenant->brandName(),
            '{protocol}' => $file->protocol,
            '{label}' => $file->label,
        ];

        if ($filename !== '') {
            $extension = pathinfo($file->filename, PATHINFO_EXTENSION);
            $base = self::safeBase(strtr($filename, $values), $file->protocol === 'wireguard' ? self::WIREGUARD_NAME : 60);
            if ($base !== '') {
                $file->filename = $base.($extension !== '' ? '.'.$extension : '');
            }
        }
        if ($caption !== '') {
            // Telegram refuses a caption over 1024 characters, and «📄 » is added in front.
            $file->label = mb_substr(trim(strtr($caption, $values)), 0, self::MAX_CAPTION) ?: $file->label;
        }

        return $file;
    }

    /**
     * A name every messenger and every VPN app will take: ASCII letters, digits and `_=+.-` only. A
     * Persian service name has none of those, so it drops out and the caller keeps the panel's name
     * rather than sending a file called «.conf».
     */
    private static function safeBase(string $name, int $max): string
    {
        $clean = (string) preg_replace('/[^A-Za-z0-9_=+.-]+/', '', $name);

        return substr(trim($clean, '.-'), 0, $max);
    }
}
