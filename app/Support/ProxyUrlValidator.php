<?php

namespace App\Support;

/**
 * Validates a proxy a TENANT supplied that this server will route an outgoing request through.
 *
 * «پروکسی ساکس» exists because a seller's payment processor may only answer from inside Iran, or
 * only to an allow-listed address, and the bot is hosted somewhere else. Without it that seller
 * cannot do a server-to-server verification at all and is left approving every online payment by
 * hand.
 *
 * ── Private addresses are refused, and it is the same call verify_url makes ──────────────────
 *
 * A proxy is not a destination, but it is a HOST THIS SERVER CONNECTS TO on a shop admin's say-so —
 * exactly what CustomGatewayScreen refuses for `verify_url`, by the same actor, from inside the same
 * network. `http://169.254.169.254:80` as a "proxy" is a request to the cloud metadata service; a
 * loopback port is whatever else runs beside the bot. So the answer here matches that one rather
 * than the panel gate: always refuse, with no config escape hatch, because when one install
 * serves several shops the person typing this is not the person who owns the network.
 *
 * The cost is real and accepted: an operator who is also the only seller cannot point this at a Tor
 * or Shadowsocks container on the same host. That is one deployment inconvenience for the operator;
 * the alternative is an SSRF primitive handed to every shop admin on the install.
 */
class ProxyUrlValidator
{
    /**
     * Proxy schemes Guzzle/cURL understand. `socks5h` resolves DNS at the proxy, which is normally
     * what a seller reaching a geo-restricted host actually wants.
     *
     * @var list<string>
     */
    public const SCHEMES = ['socks5', 'socks5h', 'socks4', 'socks4a', 'http', 'https'];

    /** @return string|null A Persian error message, or null if the proxy is acceptable. */
    public static function validate(string $proxy): ?string
    {
        $proxy = trim($proxy);
        $parts = parse_url($proxy);

        if (! $parts || empty($parts['scheme']) || empty($parts['host'])) {
            return 'آدرس پروکسی نامعتبر است. نمونه: socks5://user:pass@1.2.3.4:1080';
        }

        if (! in_array(strtolower($parts['scheme']), self::SCHEMES, true)) {
            return 'پروتکل پروکسی باید یکی از این‌ها باشد: '.implode(' · ', self::SCHEMES);
        }

        // A proxy without a port is almost always a typo, and cURL would silently try 1080/8080.
        $port = (int) ($parts['port'] ?? 0);
        if ($port < 1 || $port > 65535) {
            return 'پورت پروکسی را هم وارد کنید. نمونه: socks5://1.2.3.4:1080';
        }

        foreach (self::resolve($parts['host']) as $ip) {
            if (self::isBlocked($ip)) {
                return 'آدرس‌های داخلی/خصوصی برای پروکسی مجاز نیستند.';
            }
        }

        return null;
    }

    /**
     * A host that resolves to nothing is refused too.
     *
     * The panel validator lets an unresolvable host through — a panel that is merely down should
     * still be addable. Here the opposite is right: an empty resolve list would skip the loop and
     * wave the host through unchecked, so a name that resolves only from inside the network (or is
     * repointed at 127.0.0.1 after being saved) is the exact case the check is for.
     */
    private static function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $ips = @gethostbynamel($host);

        return $ips ?: ['127.0.0.1'];
    }

    private static function isBlocked(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) === false;
    }
}
