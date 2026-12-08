<?php

namespace App\Support;

use App\Panels\Data\AccountResult;

/**
 * A service that is a USERNAME and PASSWORD rather than a link — MikroTik User Manager and IBSng accounts.
 *
 * Accounts store whatever the panel adapter returned as `configs`, a list of strings, and every reader
 * (the delivery, «سرویس‌های من», the resend buttons, the mini-app, the reseller API) walks that list.
 * Rather than a second column nothing existing would read, the pair travels inside one such string —
 * `login://<user>:<password>` with both parts percent-encoded — and the places that SHOW configs
 * recognise it and draw a credentials message instead of a QR of a link nobody can scan.
 */
final class LoginCredential
{
    private const PREFIX = 'login://';

    public static function make(string $username, string $password): string
    {
        return self::PREFIX.rawurlencode($username).':'.rawurlencode($password);
    }

    public static function is(mixed $config): bool
    {
        return is_string($config) && str_starts_with($config, self::PREFIX) && str_contains(substr($config, strlen(self::PREFIX)), ':');
    }

    /** @return array{username:string,password:string}|null */
    public static function parse(mixed $config): ?array
    {
        if (! self::is($config)) {
            return null;
        }
        $rest = substr((string) $config, strlen(self::PREFIX));
        $colon = strpos($rest, ':');
        if ($colon === false) {
            return null;
        }

        return ['username' => rawurldecode(substr($rest, 0, $colon)), 'password' => rawurldecode(substr($rest, $colon + 1))];
    }

    /** The configs that are real links — what a QR or a picker can carry. @param  list<mixed>  $configs @return list<string> */
    public static function links(array $configs): array
    {
        return array_values(array_filter($configs, fn ($c) => is_string($c) && $c !== '' && ! self::is($c)));
    }

    /** The first credential among the configs, or null. */
    public static function in(array $configs): ?array
    {
        foreach ($configs as $config) {
            if (($parsed = self::parse($config)) !== null) {
                return $parsed;
            }
        }

        return null;
    }

    /** Plain text for the places that show configs as text (the mini-app, the PV copy, exports). */
    public static function text(string $config, ?string $address = null): string
    {
        $p = self::parse($config);

        return $p === null ? $config
            : ($address !== null && $address !== '' ? 'آدرس سرور: '.$address."\n" : '').'نام کاربری: '.$p['username']."\n".'رمز عبور: '.$p['password'];
    }

    /** @param  list<mixed>  $configs @return list<string> the list with every credential turned into text */
    public static function texts(array $configs, ?string $address = null): array
    {
        return array_values(array_map(fn ($c) => is_string($c) ? self::text($c, $address) : $c, $configs));
    }

    /**
     * The account read back from the panel, guaranteed to carry a usable password.
     *
     * A panel that does not echo the password (a hidden field, a lapsed session answering a login form where
     * the page should be) reads back with none; the adapters then report NO credential rather than a blank
     * one, so a sync never overwrites a stored password. A create or a password rotation KNOWS the password it
     * just set, so it puts it back here — the customer must never be handed «login://name:».
     */
    public static function ensure(AccountResult $result, string $username, string $password): AccountResult
    {
        $have = self::in($result->configs);
        if ($have === null || $have['password'] === '') {
            $result->configs = [self::make($username, $password), ...self::links($result->configs)];
        }

        return $result;
    }

    /**
     * What an API returns for a credential service: the pair (and the connect address) as structured data,
     * never the internal `login://` string.
     *
     * @param  list<mixed>  $configs
     * @return array{username:string,password:string,address:?string}|null
     */
    public static function payload(array $configs, ?string $address = null): ?array
    {
        $login = self::in($configs);

        return $login === null ? null : $login + ['address' => $address];
    }
}
