<?php

namespace App\Support;

use Closure;

/**
 * Validates a URL a TENANT supplied that this server will fetch — a panel base URL, or the custom
 * payment gateway's verify endpoint.
 *
 * Format checks (scheme + host) always run. Private/loopback/link-local blocking is
 * gated behind config('services.panels.block_private_hosts') so self-hosted, single-
 * tenant deployments can still point at internal panels (e.g. http://3x-ui:2053),
 * while an install with untrusted resellers can turn it on to stop reseller-driven SSRF.
 *
 * That gate is right for PANELS and wrong for anything a tenant supplies that this server then
 * calls on its own initiative. A panel address is the shop owner describing their own machine, and
 * on a single-tenant install the operator and the shop owner are the same person. The custom
 * gateway's verify_url is not: when one install serves several shops it is typed by someone who is not the
 * operator, and it is POSTed to from inside the install's network with a secret in the body and
 * the reply read back into the payment's outcome. Callers in that position pass
 * `blockPrivate: true` and do not get the escape hatch.
 */
class PanelUrlValidator
{
    /** @var (Closure(string): list<string>)|null */
    private static ?Closure $resolver = null;

    /**
     * Tests hand in a resolver; null restores the real one.
     *
     * @param  (Closure(string): list<string>)|null  $resolver
     */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * @param  string|null  $invalidMessage  wording for a malformed URL, for callers that are not
     *                                       validating a panel address
     * @param  bool|null  $blockPrivate  override the config gate — true to always refuse
     *                                   private/loopback/link-local hosts, whatever the deployment
     *                                   allows for panels. Null follows the config.
     * @return string|null A Persian error message, or null if the URL is acceptable.
     */
    public static function validate(string $url, ?string $invalidMessage = null, ?bool $blockPrivate = null): ?string
    {
        $url = trim($url);
        $parts = parse_url($url);

        if (! $parts || empty($parts['scheme']) || empty($parts['host'])) {
            return $invalidMessage ?? 'آدرس پنل نامعتبر است. نمونه: https://panel.example.com:2053';
        }

        if (! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return 'فقط آدرس‌های http یا https مجاز هستند.';
        }

        // A host that does not exist is refused HERE, with the typo named, instead of being saved
        // and then failed by every health check after it. The case that taught this: a seller
        // following «بدون /dashboard و بدون «/» در انتها» took the slashes out of
        // `panel.example.ir/panel/` by hand and sent the host `panel.example.irpanel` — a perfectly
        // well-formed name that resolves to nothing, accepted, and probed 109 times before anybody
        // understood why «the bot does not see the panel». The lookup is skipped for an IP literal
        // and is switchable off (services.panels.resolve_hosts) for a box with no resolver.
        if ((bool) config('services.panels.resolve_hosts', true)
            && ! filter_var($parts['host'], FILTER_VALIDATE_IP)
            && self::resolve($parts['host']) === []) {
            return self::unresolvableMessage($parts);
        }

        $blockPrivate ??= (bool) config('services.panels.block_private_hosts', false);

        if (! $blockPrivate) {
            return null;
        }

        foreach (self::resolve($parts['host']) as $ip) {
            if (self::isBlocked($ip)) {
                return 'آدرس‌های داخلی/خصوصی مجاز نیستند.';
            }
        }

        return null;
    }

    /** @return string[] resolved IPs for a host (or the host itself if already an IP). */
    private static function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        if (self::$resolver !== null) {
            return array_values((self::$resolver)($host));
        }

        $ips = @gethostbynamel($host);

        return $ips ?: [];
    }

    /** @param  array<string,mixed>  $parts */
    private static function unresolvableMessage(array $parts): string
    {
        $text = 'دامنهٔ «'.$parts['host'].'» پیدا نشد.';
        if (($meant = self::unglued($parts)) !== null) {
            $text .= "\nبه نظر می‌رسد یک «/» از وسط آدرس افتاده؛ منظورتان این بود؟\n".$meant;
        }

        return $text."\nآدرس را دقیقاً از نوار آدرس مرورگر کپی کنید و همان را بفرستید — مسیر داشبورد را خودمان کنار می‌گذاریم.";
    }

    /**
     * `panel.example.irpanel` → `https://panel.example.ir/panel/`: a known top-level domain with letters
     * glued straight after it is a path whose slash was deleted. Offered only as «did you mean»,
     * and only once the host has already failed to resolve, so a real `.company` is never corrected.
     *
     * @param  array<string,mixed>  $parts
     */
    private static function unglued(array $parts): ?string
    {
        $tlds = 'ir|com|net|org|xyz|site|online|info|me|io|co|top|cloud|app|shop|sbs|dev|pro|vip|fun|club|store|tech|space|website|link|live|one|run';
        if (! preg_match('/^(.+\.(?:'.$tlds.'))([a-z][a-z0-9-]{2,})$/i', (string) $parts['host'], $m)) {
            return null;
        }
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return strtolower((string) $parts['scheme']).'://'.$m[1].$port.'/'.$m[2].'/';
    }

    private static function isBlocked(string $ip): bool
    {
        // Reject anything outside public unicast ranges (RFC1918, loopback, link-local, reserved).
        $publicOnly = filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );

        return $publicOnly === false;
    }
}
