<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Panel;

/**
 * «آدرس سرور» — where a customer of a username + password service connects (a MikroTik's VPN address, the
 * host an IBSng shop's customers dial). The panel API address is the seller's admin door and is never it, so
 * it is a setting of its own, per panel, optional: empty means the credentials message simply has no such line.
 */
final class ConnectAddress
{
    public const KEY = 'connect_host';

    private const MAX = 253;

    /** Types that deliver a username and a password, and so have somewhere to connect to. */
    public const TYPES = ['mikrotik', 'ibsng'];

    public static function applies(Panel $panel): bool
    {
        return in_array($panel->type, self::TYPES, true);
    }

    public static function of(?Panel $panel): ?string
    {
        $value = trim((string) ($panel?->meta[self::KEY] ?? ''));

        return $value !== '' ? $value : null;
    }

    public static function forAccount(Account $account): ?string
    {
        return self::of($account->panel);
    }

    /**
     * Loosely: a hostname, an IPv4 or an IPv6 (bare, or in brackets before a :port), then an optional :port. No scheme, no path — what a VPN
     * client's «server» field takes.
     *
     * @return string|null the reason it is refused, or null when fine
     */
    public static function validate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > self::MAX) {
            return 'آدرس خالی یا خیلی طولانی است.';
        }
        if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $value) === 1 || str_contains($value, '/') || preg_match('/\s/u', $value) === 1) {
            return 'فقط خود آدرس را بفرستید، بدون http:// و بدون مسیر. مثال: vpn.example.com یا 198.51.100.10:1194';
        }
        // A bare IPv6 («2001:db8::1») is what a VPN client's server field takes; a port needs the brackets.
        if (self::ipv6($value)) {
            return null;
        }
        $ok = preg_match('/^(?:\[([0-9a-f:.]+)\]|[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?)(?::(\d{1,5}))?$/i', $value, $m) === 1
            && (($m[1] ?? '') === '' || self::ipv6($m[1]))
            && (($m[2] ?? '') === '' || ((int) $m[2] >= 1 && (int) $m[2] <= 65535));

        return $ok ? null : 'آدرس معتبر نیست. نمونهٔ درست: vpn.example.com یا 198.51.100.10:1194 یا [2001:db8::1]:1194';
    }

    private static function ipv6(string $value): bool
    {
        return filter_var($value, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) !== false;
    }
}
