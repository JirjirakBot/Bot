<?php

namespace App\Support;

/**
 * Where the server is allowed to send a request on a user's behalf — checked when it is typed, and again
 * before every call.
 *
 * ── The hole this closes ────────────────────────────────────────────────────────────────────
 *
 * An address typed by a shop admin or a reseller and then used by the server to make requests. That
 * is a server-side request forgery primitive by construction: `http://127.0.0.1:6379`,
 * `http://169.254.169.254/latest/meta-data/` (the cloud metadata service) and `http://10.0.0.5/` are
 * all things this host can reach and the person typing them cannot. When one install serves several shops the
 * person typing is not the person who owns the host.
 *
 * So: http(s) only, no credentials in the URL, no fragment, and the host must not resolve into a
 * loopback, private, link-local, or otherwise reserved range.
 *
 * ── Two checks, and what each may cost ──────────────────────────────────────────────────────
 *
 * At SAVE time — an admin typing an address — the hostname is resolved and every address it answers
 * with is checked. That lookup is a network call with no timeout of its own (`dns_get_record` cannot
 * be bounded from PHP), which is acceptable once, on an admin's own tap.
 *
 * Before EVERY request only the checks that need no network run: a literal address, a reserved
 * name. A DNS lookup here sat on the buy path and inside every job, and the day the
 * resolver stopped answering it hung a worker for ever — which is exactly the worker-starvation
 * outage this codebase has already had once. A name that resolved publicly at save time and to
 * 127.0.0.1 an hour later is the gap that remains; closing it needs a pinned-IP connection, and
 * that is stated here rather than bought with an unbounded call on the hot path.
 *
 * The resolver is swappable (`resolveUsing`) so a test suite never touches DNS at all — a suite
 * that hangs on the network is a suite nobody runs.
 *
 * ── The escape hatch ────────────────────────────────────────────────────────────────────────
 *
 * An `allow_private_host` option does not exist and is not wanted. A seller whose panel is genuinely
 * on a private network is a case nobody has had; the day somebody does, it is a deliberate
 * server-level setting, not a checkbox on a tenant's screen.
 */
final class OutboundUrl
{
    /** Schemes that may be requested. */
    private const SCHEMES = ['http', 'https'];

    /**
     * The URL, normalised — or null with a Persian reason the admin can act on.
     *
     * @return array{0:?string, 1:?string} [url, error]
     */
    public static function normalise(?string $raw): array
    {
        $value = trim((string) $raw);
        if ($value === '') {
            return [null, 'آدرس پنل خالی است.'];
        }
        if (! preg_match('~^[a-z][a-z0-9+.-]*://~i', $value)) {
            $value = 'https://'.$value;   // a seller types «panel.example.com», and means https
        }

        $parts = parse_url($value);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return [null, 'این آدرس معتبر نیست. مثل https://panel.example.com بفرستید.'];
        }
        if (! in_array(strtolower($parts['scheme']), self::SCHEMES, true)) {
            return [null, 'فقط آدرس http یا https پذیرفته می‌شود.'];
        }
        // Credentials in a URL end up in logs, in error messages and in screenshots. The
        // secret belongs in a header or a stored credential, not in the address bar.
        if (isset($parts['user']) || isset($parts['pass'])) {
            return [null, 'نام کاربری و رمز را داخل آدرس نگذارید؛ کلید را در مرحلهٔ بعد می‌پرسیم.'];
        }

        $host = strtolower($parts['host']);
        if ($error = self::hostError($host)) {
            return [null, $error];
        }

        $port = isset($parts['port']) ? ':'.((int) $parts['port']) : '';
        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        return [strtolower($parts['scheme']).'://'.$host.$port.$path, null];
    }

    /**
     * May a request be made to this URL right now? Re-asked before every call — without the network.
     *
     * Literal addresses and reserved names are refused here; a hostname is trusted to what it was
     * when it was saved (see the class docblock for why, and for the gap that leaves).
     */
    public static function isAllowed(?string $url): bool
    {
        $host = parse_url((string) $url, PHP_URL_HOST);

        return is_string($host) && $host !== '' && self::hostError(strtolower($host), resolve: false) === null;
    }

    /** @var (callable(string): list<string>)|null */
    private static $resolver = null;

    /**
     * Replace the DNS lookup — for tests, which must never depend on a resolver answering.
     *
     * @param  (callable(string): list<string>)|null  $resolver  hostname → addresses; null restores DNS
     */
    public static function resolveUsing(?callable $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * Why this host is refused, or null when it is fine.
     *
     * A hostname is resolved, and EVERY address it answers with is checked: a name with one public
     * and one private A record must not be usable, and checking only the first would make which one
     * comes back a matter of luck.
     */
    private static function hostError(string $host, bool $resolve = true): ?string
    {
        // Compared as a resolver reads it: lower-case, without the trailing root dot — `localhost.` is
        // localhost.
        $host = rtrim(strtolower($host), '.');
        if ($host === '' || str_contains($host, '_')) {
            return 'نام دامنهٔ این آدرس معتبر نیست.';
        }
        if (in_array($host, ['localhost', 'localhost.localdomain', 'ip6-localhost'], true) || str_ends_with($host, '.localhost')) {
            return 'آدرس داخلی این سرور پذیرفته نمی‌شود.';
        }

        // An address however it is spelled. `2130706433`, `0x7f.1`, `0177.0.0.1` and `127.1` are all
        // 127.0.0.1 to curl and none of them is an IP to FILTER_VALIDATE_IP — read as a hostname they
        // resolved to nothing, and «unresolvable is not refused» let a reseller's webhook post into
        // this server. Read the way inet_aton reads them, as SubscriptionLinks already does.
        $literal = SubscriptionLinks::literalIp(trim($host, '[]'));
        if ($literal !== null) {
            return $literal !== '' && self::isPublicIp($literal) ? null : 'آدرس‌های داخلی و شبکهٔ محلی پذیرفته نمی‌شوند.';
        }

        if (! $resolve) {
            return null;   // the hot path: no network, see the class docblock
        }

        $addresses = self::resolve($host);
        if ($addresses === []) {
            // Unresolvable is not refused: a DNS hiccup at the moment somebody pastes a URL must not
            // become «your panel is invalid». The request itself will fail and say so honestly.
            return null;
        }
        foreach ($addresses as $address) {
            if (! self::isPublicIp($address)) {
                return 'این دامنه به یک آدرس داخلی اشاره می‌کند و پذیرفته نمی‌شود.';
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return array_values((self::$resolver)($host));
        }

        $out = [];
        foreach ([DNS_A, DNS_AAAA] as $type) {
            $records = @dns_get_record($host, $type) ?: [];
            foreach ($records as $record) {
                foreach (['ip', 'ipv6'] as $key) {
                    if (isset($record[$key]) && is_string($record[$key])) {
                        $out[] = $record[$key];
                    }
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Public, in the sense that matters: not something this host can reach and the internet cannot.
     *
     * PHP's own reserved-range filter covers the well-known cases including 169.254/16 and fc00::/7;
     * the explicit prefixes catch what it does not treat as reserved — 0.0.0.0/8 and the IPv4-mapped
     * IPv6 forms that would otherwise smuggle a private v4 address through a v6 literal.
     */
    private static function isPublicIp(string $ip): bool
    {
        $normalised = self::unmap($ip);

        if (filter_var($normalised, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        foreach (['0.', '127.', '169.254.', '100.64.', '198.18.', '198.19.'] as $prefix) {
            if (str_starts_with($normalised, $prefix)) {
                return false;
            }
        }

        return true;
    }

    /** «::ffff:10.0.0.1» is 10.0.0.1 wearing a hat. */
    private static function unmap(string $ip): string
    {
        if (stripos($ip, '::ffff:') === 0) {
            $tail = substr($ip, 7);
            if (filter_var($tail, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return $tail;
            }
        }

        return $ip;
    }
}
