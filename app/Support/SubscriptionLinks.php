<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Panel;
use App\Panels\AbstractPanelAdapter;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\TransferStats;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Throwable;

/**
 * The config links inside a subscription — read once, the same way, for every caller.
 *
 * Two adapters (Alireza, vpn-ui) used to carry their own copy of «GET the sub, base64-decode it if it
 * does not already look like links, keep the lines with a scheme». They drifted: one accepted
 * `naive+https://`, the other did not; neither coped with URL-safe base64 or a body wrapped at 76
 * columns, and both silently answered «no configs» for either. The customer-facing «🔗 همهٔ لینک‌های
 * ساب» needed the same reader a third time, and with reasons rather than an empty list — a customer
 * told «nothing here» when the panel was merely slow goes and opens a ticket.
 *
 * ── What a subscription body can be ─────────────────────────────────────────────────────────
 *
 *  • base64 of newline-separated URIs — the default everywhere (3x-ui `subEncrypt`, Marzban, …),
 *    sometimes URL-safe, sometimes unpadded, sometimes wrapped;
 *  • the same URIs as plain text;
 *  • Clash/Mihomo YAML (`proxies:`) or a sing-box/Xray JSON document, when the panel picks a format
 *    by User-Agent or the shop pointed the link at a Clash endpoint. Those carry no share links to
 *    list; they are recognised and reported as such rather than shown as garbage or as «empty».
 *
 * ── Whose URL this fetches ──────────────────────────────────────────────────────────────────
 *
 * Only the service's own `subscription_url`, which the panel reported when the account was built (or
 * the admin's pool stock carried). Nothing a customer types ever reaches fetch(): the callback carries
 * an account id, the account is resolved against the person asking, and the URL comes off that row.
 * hostAllowed() is the second line — a private or loopback literal is refused unless it IS the
 * panel's own host, and the bot never fetches itself — and every redirect is held to the same rule.
 */
final class SubscriptionLinks
{
    /**
     * The shop's switch for «🔗 همهٔ لینک‌های ساب» on the customer's service card (defaults ON). A
     * shop that deliberately hands out only the subscription link can take the list away; the
     * «📋 کپی همه» of configs the service already stores is not behind it.
     */
    public const SWITCH = 'sub_links';

    /** How long a fetched list is reused. Repeated taps on «همهٔ لینک‌ها» must not hammer the panel. */
    public const CACHE_TTL = 300;

    /** A failure is remembered briefly too, so a customer tapping again at a dead panel waits on nothing. */
    public const FAILURE_TTL = 30;

    /** Bigger than any real subscription by two orders of magnitude; past it, something else answered. */
    public const MAX_BYTES = 2_000_000;

    /** A panel listing more than this is not a subscription a person is going to pick from. */
    public const MAX_LINKS = 500;

    public const ERR_UNAVAILABLE = 'unavailable';  // timeout, refused, DNS, TLS

    public const ERR_HTTP = 'http';                // the panel answered, with an error status

    public const ERR_EMPTY = 'empty';              // a valid answer with no link in it

    public const ERR_CLASH = 'clash';              // Clash/Mihomo YAML

    public const ERR_JSON = 'json';                // sing-box / Xray JSON

    public const ERR_UNREADABLE = 'unreadable';    // garbage, HTML, a login page

    public const ERR_TOO_LARGE = 'too_large';

    public const ERR_NO_URL = 'no_url';            // the service has no http(s) sub link at all

    public const ERR_REFUSED = 'refused';          // the URL failed hostAllowed()

    /**
     * The links in a subscription body, in the order the panel wrote them, deduplicated.
     *
     * Pure: no I/O, so every body shape is testable without a panel.
     *
     * @return list<string>
     */
    public static function parse(string $body): array
    {
        return self::decode($body)['links'];
    }

    /**
     * parse(), with the reason when there is nothing to list.
     *
     * @return array{links: list<string>, error: ?string}
     */
    public static function decode(string $body): array
    {
        // A BOM in front of the first link turns `vless://` into `\u{FEFF}vless://`, which no
        // scheme pattern matches — so a perfectly good plain sub read as empty.
        $body = trim(preg_replace('/^\x{FEFF}/u', '', $body) ?? $body);

        if ($body === '') {
            return ['links' => [], 'error' => self::ERR_EMPTY];
        }

        $text = str_contains($body, '://') ? $body : self::base64($body);

        if ($text === null) {
            return ['links' => [], 'error' => self::shape($body) ?? self::ERR_UNREADABLE];
        }

        $links = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            // A scheme, then something. http(s) lines are not configs — they are what an HTML page,
            // a Clash `url:` or a panel's error text carries, and listing them as «configs» would
            // hand the customer a web page to paste into their VPN client. `naive+https://` keeps its
            // place: its scheme is the whole `naive+https`.
            if (preg_match('#^([a-z][a-z0-9+.-]*)://\S#i', $line, $m) !== 1 || in_array(strtolower($m[1]), ['http', 'https'], true)) {
                continue;
            }
            $links[$line] = true;
            if (count($links) >= self::MAX_LINKS) {
                break;
            }
        }

        $links = array_keys($links);

        if ($links === []) {
            // No scheme anywhere means it was never a list of links — random text that happened to
            // fit the base64 alphabet, say — which is a different thing to tell a customer than «the
            // panel sent a list with nothing in it».
            $fallback = str_contains($text, '://') ? self::ERR_EMPTY : self::ERR_UNREADABLE;

            return ['links' => [], 'error' => self::shape($text) ?? self::shape($body) ?? $fallback];
        }

        return ['links' => $links, 'error' => null];
    }

    /**
     * Fetch and parse one subscription URL over the panel's transport settings.
     *
     * Never throws: a timeout, a 500 or a body of garbage all come back as an error code, which is
     * what lets a customer-facing caller say something kinder than an exception and an adapter fall
     * back to the subscription link. The TLS options are the panel's own (verify flag, and the
     * classic-curves pin that keeps OpenSSL 3.5's post-quantum ClientHello from being dropped on the
     * way to Iranian-hosted panels — see AbstractPanelAdapter::TLS_CURVES, and its proxy if it has
     * one), so a sub that loads for the provisioning code loads here too.
     *
     * MAX_BYTES is enforced WHILE the body arrives, not after: the transfer is aborted once more than
     * that has come down the wire, and a compressed body is inflated here, in small steps, up to the
     * same cap. Checking strlen() of a finished body meant the whole thing was already in memory — an
     * endless or gzip-bomb answer would take the worker down before the check ever ran.
     *
     * `$peerCheck` (the customer-facing list) also refuses a body whose connection actually landed on
     * a private or loopback address that is not the panel's own: a public-looking name can resolve to
     * 127.0.0.1, or re-resolve there between a check and the connect. It is read off the connection
     * curl made, so it costs no DNS lookup of its own (see OutboundUrl on why a lookup on the hot path
     * is not acceptable here) and it covers every redirect hop. Through a proxy that address is the
     * proxy's, so there it is the proxy that must be public; the destination is reached from the
     * proxy's network, not this server's.
     *
     * @return array{links: list<string>, error: ?string}
     */
    public static function fetch(string $url, ?Panel $panel, int $timeout = 8, bool $peerCheck = false): array
    {
        $raw = self::fetchRaw($url, $panel, $timeout, $peerCheck);

        return $raw['body'] === null ? ['links' => [], 'error' => $raw['error']] : self::decode($raw['body']);
    }

    /**
     * The subscription's body exactly as the panel serves it (inflated, size-capped, peer-checked),
     * with the headers a proxy may relay — what the bot-hosted subscription answers with. fetch() is
     * this plus decode(), so both go through the same guards.
     *
     * @return array{body: ?string, error: ?string, content_type: ?string, content_disposition: ?string, status?: int}
     */
    public static function fetchRaw(string $url, ?Panel $panel, int $timeout = 8, bool $peerCheck = false): array
    {
        $fail = static fn (string $error): array => ['body' => null, 'error' => $error, 'content_type' => null, 'content_disposition' => null];

        if (! self::isHttp($url)) {
            return $fail(self::ERR_NO_URL);
        }

        $state = ['too_large' => false, 'private_peer' => false];

        try {
            $res = Http::timeout($timeout)
                ->connectTimeout(min(5, $timeout))
                ->withOptions(self::transport($panel, $state, $peerCheck))
                ->get($url);
        } catch (Throwable) {
            // Expected and frequent (the sub service is often on a port this server cannot reach),
            // so not reported: the caller already turns it into the fallback or the friendly line.
            return $fail(match (true) {
                $state['private_peer'] => self::ERR_REFUSED,
                $state['too_large'] => self::ERR_TOO_LARGE,
                default => self::ERR_UNAVAILABLE,
            });
        }

        if ($state['private_peer']) {
            return $fail(self::ERR_REFUSED);
        }

        if (! $res->successful()) {
            // The status rides along: a 404 says «no such subscription», a 502 only «not now».
            return $fail(self::ERR_HTTP) + ['status' => $res->status()];
        }

        $body = $res->body();
        if (strlen($body) > self::MAX_BYTES) {
            return $fail(self::ERR_TOO_LARGE);
        }

        $body = self::inflate($body, strtolower(trim($res->header('Content-Encoding'))));
        if ($body === null) {
            return $fail(self::ERR_TOO_LARGE);
        }

        return [
            'body' => $body,
            'error' => null,
            'content_type' => $res->header('Content-Type') ?: null,
            'content_disposition' => $res->header('Content-Disposition') ?: null,
        ];
    }

    /**
     * Every link in this service's subscription, cached briefly per account and URL.
     *
     * The URL is the account's own, and a revoke (which changes it) changes the cache key with it, so
     * a rotated link can never be answered with the old one's configs.
     *
     * @return array{links: list<string>, error: ?string}
     */
    public static function forAccount(Account $account): array
    {
        $url = trim((string) $account->subscription_url);

        if (! self::isHttp($url)) {
            return ['links' => [], 'error' => self::ERR_NO_URL];
        }

        if (! self::hostAllowed(self::host($url), $account->panel)) {
            return ['links' => [], 'error' => self::ERR_REFUSED];
        }

        $key = self::cacheKey($account);
        $cached = Cache::get($key);
        if (is_array($cached) && array_key_exists('links', $cached)) {
            return $cached;
        }

        $result = self::fetch($url, $account->panel, peerCheck: true);

        // vpn-ui's connection cards are an importer's device, not a config (see
        // withoutConnectionCards); the adapter strips them from stored configs and this list must
        // agree with it, or the same service lists a dead trojan node here and not there.
        if ($result['links'] !== [] && $account->panel?->type === 'vpn-ui') {
            $result['links'] = self::withoutConnectionCards($result['links']);
            $result['error'] = $result['links'] === [] ? self::ERR_EMPTY : null;
        }

        Cache::put($key, $result, $result['error'] === null ? self::CACHE_TTL : self::FAILURE_TTL);

        return $result;
    }

    /**
     * Can this service's subscription be listed at all — an http link, on a host the bot may read?
     *
     * What decides whether «🔗 همهٔ لینک‌های ساب» is OFFERED. A service adopted with no panel sub link
     * carries a bot-hosted URL that serves nothing (and fetching ourselves is refused), so a button
     * drawn on «starts with http» alone was a button that could only ever answer «ممکن نشد».
     */
    public static function available(Account $account): bool
    {
        $url = trim((string) $account->subscription_url);

        return self::isHttp($url) && self::hostAllowed(self::host($url), $account->panel);
    }

    /** Only what forAccount() would answer from the cache — for the picker's per-link button. */
    public static function cached(Account $account): ?array
    {
        $cached = Cache::get(self::cacheKey($account));

        return is_array($cached) && array_key_exists('links', $cached) ? $cached : null;
    }

    public static function forget(Account $account): void
    {
        Cache::forget(self::cacheKey($account));
    }

    /** The Persian line a customer is shown for an error code. */
    public static function message(?string $error): string
    {
        return match ($error) {
            self::ERR_NO_URL => 'این سرویس لینک اشتراک ندارد؛ کانفیگ‌ها را از «🔗 دریافت لینک و QR» بگیرید.',
            self::ERR_UNAVAILABLE => 'سرور اشتراک الان پاسخ نمی‌دهد. چند دقیقهٔ دیگر دوباره امتحان کنید.',
            self::ERR_HTTP => 'سرور اشتراک خطا برگرداند. چند دقیقهٔ دیگر دوباره امتحان کنید یا با پشتیبانی تماس بگیرید.',
            self::ERR_CLASH => 'این لینک اشتراک در قالب Clash است و فهرست کانفیگ ندارد. خود لینک اشتراک را در برنامهٔ Clash/Mihomo وارد کنید.',
            self::ERR_JSON => 'این لینک اشتراک در قالب JSON (sing-box) است و فهرست کانفیگ ندارد. خود لینک اشتراک را در برنامه وارد کنید.',
            self::ERR_EMPTY => 'در لینک اشتراک این سرویس هنوز کانفیگی نیست. اگر سرویس فعال است با پشتیبانی تماس بگیرید.',
            self::ERR_TOO_LARGE, self::ERR_UNREADABLE => 'پاسخ سرور اشتراک قابل خواندن نبود. لطفاً با پشتیبانی تماس بگیرید.',
            default => 'دریافت لینک‌های اشتراک ممکن نشد. لطفاً با پشتیبانی تماس بگیرید.',
        };
    }

    /**
     * What a link is called — the remark the panel wrote on it.
     *
     * The «#» fragment for every v2ray-family URI, percent-decoded. `vmess://` is the exception: it is
     * base64 JSON with the name under `ps` and usually no fragment at all, which is why a vmess
     * service used to list as «کانفیگ ۱، کانفیگ ۲…» while its own app showed real names.
     */
    public static function remark(string $link): string
    {
        $fragment = str_contains($link, '#') ? substr($link, strpos($link, '#') + 1) : '';
        $name = trim(rawurldecode($fragment));

        if ($name === '' && str_starts_with(strtolower($link), 'vmess://')) {
            $json = json_decode((string) self::base64(substr($link, 8)), true);
            $name = is_array($json) ? trim((string) ($json['ps'] ?? '')) : '';
        }

        return mb_check_encoding($name, 'UTF-8') ? $name : '';
    }

    /**
     * vpn-ui's «connection cards», which must not be delivered as configs.
     *
     * For the six protocols with no importable URI — openvpn, l2tp, pptp, openconnect, sstp, ikev2,
     * plus the card that accompanies mtproto and ssh — that panel's subscription emits a line shaped
     * `trojan://<secret>@host:port#<remark>-<LABEL> user=… pass=…`. The `trojan` scheme is deliberate
     * on the panel's side: it makes a subscription IMPORTER accept the account and show its quota.
     * Handed to a customer as a config it is a trojan outbound aimed at a port where no trojan server
     * listens, which looks like a broken service. Matched on the fragment, so a genuine trojan config
     * on the same account survives.
     *
     * @param  list<string>  $configs
     * @return list<string>
     */
    public static function withoutConnectionCards(array $configs): array
    {
        // protocolLabel() in vpn-ui's sub/subService.go, for the protocols that get a card.
        $labels = 'OpenVPN|L2TP/IPsec|PPTP|IKEv2|OpenConnect|SSTP|MTProto|SSH';

        return array_values(array_filter($configs, static function (string $line) use ($labels): bool {
            if (! str_starts_with(strtolower($line), 'trojan://')) {
                return true;
            }
            $fragment = str_contains($line, '#') ? rawurldecode(substr($line, strpos($line, '#') + 1)) : '';

            return ! preg_match('#-(?:'.$labels.') (?:user|secret)=#u', $fragment);
        }));
    }

    /**
     * May the bot fetch from this host on behalf of this service?
     *
     * Public hosts: yes — panels live wherever their owner put them. A private, loopback, link-local
     * or reserved literal (and `localhost`): only when it is the panel's own API or sub host, which
     * the admin configured; anything else is how a crafted link would turn this into a probe of the
     * server's own network. And never the bot itself: an account adopted with no panel sub link
     * carries a bot-hosted URL that serves nothing, and fetching ourselves is a loop, not a feature.
     */
    public static function hostAllowed(string $host, ?Panel $panel): bool
    {
        $host = self::normaliseHost($host);
        if ($host === '') {
            return false;
        }

        $own = self::normaliseHost((string) parse_url(PublicUrl::base(), PHP_URL_HOST));
        if ($own !== '' && $host === $own) {
            return false;
        }

        if (in_array($host, self::panelHosts($panel), true)) {
            return true;
        }

        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return false;
        }

        // `2130706433`, `0x7f000001`, `0177.0.0.1` and `127.1` are all 127.0.0.1 to curl, and none of
        // them is an IP to FILTER_VALIDATE_IP — so read as a hostname they sailed through as
        // «public». Anything whose labels are all numbers is read the way inet_aton reads it.
        $ip = self::literalIp($host);
        if ($ip !== null) {
            return $ip !== '' && (self::isPublicIp($ip) || in_array($ip, self::panelHosts($panel), true));
        }

        return true;
    }

    /**
     * A host as compared: lower-case, no IPv6 brackets, no trailing root dot — `127.0.0.1.` and
     * `LOCALHOST.` are the same machine as their plain spellings, and a panel configured as
     * `http://[fd00::5]:2053` is the same host as the `fd00::5` a URL parser hands back.
     */
    private static function normaliseHost(string $host): string
    {
        return rtrim(strtolower(trim($host, "[] \t\n\r\0\x0B")), '.');
    }

    /** @return list<string> the panel's own API and sub hosts, normalised */
    private static function panelHosts(?Panel $panel): array
    {
        return array_values(array_filter(array_map(
            fn ($u) => self::normaliseHost((string) parse_url((string) $u, PHP_URL_HOST)),
            [$panel?->base_url, $panel?->sub_url_base],
        )));
    }

    /**
     * The canonical address of an IP literal — or of a host made only of numeric labels, read the way
     * inet_aton (and curl) read it: `0x` hex, leading-zero octal, and a last part that fills the bytes
     * left. Null for an ordinary hostname; '' for something numeric that is no valid address, which is
     * refused rather than handed to a resolver to interpret.
     */
    public static function literalIp(string $host): ?string
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }

        $parts = explode('.', $host);
        if (count($parts) > 4 || preg_grep('/^(?:0x[0-9a-f]*|[0-9]+)$/iD', $parts) !== $parts) {
            return null;
        }

        $values = [];
        foreach ($parts as $part) {
            if (preg_match('/^0x/i', $part) === 1) {
                $hex = substr($part, 2);
                $values[] = $hex === '' ? 0 : (strlen(ltrim($hex, '0')) > 8 ? PHP_INT_MAX : hexdec($hex));
            } elseif (strlen($part) > 1 && $part[0] === '0') {
                if (preg_match('/^[0-7]+$/D', $part) !== 1) {
                    return '';
                }
                $values[] = strlen(ltrim($part, '0')) > 11 ? PHP_INT_MAX : octdec($part);
            } else {
                $values[] = strlen($part) > 10 ? PHP_INT_MAX : (int) $part;
            }
        }

        $last = array_pop($values);
        foreach ($values as $value) {
            if ($value > 255) {
                return '';
            }
        }
        if ($last >= 256 ** (4 - count($values))) {
            return '';
        }

        $address = 0;
        foreach ($values as $i => $value) {
            $address += $value * 256 ** (3 - $i);
        }

        return long2ip((int) ($address + $last));
    }

    /**
     * Public, in the sense that matters: not something this host can reach and the internet cannot.
     *
     * PHP's reserved-range filter covers loopback, RFC 1918, link-local, 0/8, fc00::/7 and the
     * IPv4-mapped forms; the prefixes below are the ranges it lets through that still lead inward —
     * carrier-grade NAT (100.64/10, where Tailscale lives), the benchmarking block, IETF protocol
     * assignments and multicast — and the NAT64 prefix, which is a private v4 address in a v6 coat.
     */
    private static function isPublicIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 16 && str_starts_with($packed, "\x00\x64\xff\x9b".str_repeat("\x00", 8))) {
            return self::isPublicIp((string) inet_ntop(substr($packed, 12)));
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            $long = (int) ip2long((string) inet_ntop($packed));
            foreach ([['100.64.0.0', 10], ['198.18.0.0', 15], ['192.0.0.0', 24], ['224.0.0.0', 4]] as [$net, $bits]) {
                $mask = -1 << (32 - $bits);
                if (($long & $mask) === (ip2long($net) & $mask)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Guzzle options: the panel's own TLS settings, redirects held to hostAllowed(), the body held to
     * MAX_BYTES as it arrives, and — with `$peerCheck` — the address each hop connected to.
     *
     * Content decoding is OURS (inflate()), not curl's: curl inflates before the size is counted, so
     * a few KB of gzip could still expand into gigabytes in memory. With decoding off curl sends no
     * Accept-Encoding header — exactly what it sent before, when Guzzle suppressed it — so panels
     * answer the same bytes they always did.
     *
     * @param  array{too_large: bool, private_peer: bool}  $state  written by the callbacks
     * @return array<string,mixed>
     */
    private static function transport(?Panel $panel, array &$state, bool $peerCheck): array
    {
        $options = $panel
            ? AbstractPanelAdapter::transportOptions($panel)
            : array_filter(['verify' => true, 'curl' => defined('CURLOPT_SSL_EC_CURVES') ? [CURLOPT_SSL_EC_CURVES => AbstractPanelAdapter::TLS_CURVES] : null]);

        $options['allow_redirects'] = [
            'max' => 3,
            'protocols' => ['http', 'https'],
            'on_redirect' => static function ($request, $response, UriInterface $uri) use ($panel): void {
                if (! self::hostAllowed($uri->getHost(), $panel)) {
                    throw new RuntimeException('Subscription redirect to a disallowed host.');
                }
            },
        ];

        $options['decode_content'] = false;

        // Truthy aborts the transfer (curl handler). Counted per hop, in bytes off the wire.
        $options['progress'] = static function ($expected, $received) use (&$state): bool {
            if ($expected > self::MAX_BYTES || $received > self::MAX_BYTES) {
                $state['too_large'] = true;

                return true;
            }

            return false;
        };

        if ($peerCheck) {
            $proxied = isset($options['proxy']);
            $options['on_stats'] = static function (TransferStats $stats) use ($panel, &$state, $proxied): void {
                $ip = (string) ($stats->getHandlerStat('primary_ip') ?? '');
                if ($ip === '') {
                    return;
                }
                // Through the panel's proxy the peer is the proxy, never the panel: it has to be public
                // (as ProxyUrlValidator required when it was typed), and the panel-host exemption below
                // does not cover it.
                if ($proxied) {
                    if (! self::isPublicIp($ip)) {
                        $state['private_peer'] = true;
                    }

                    return;
                }
                if (in_array(self::normaliseHost($stats->getRequest()->getUri()->getHost()), self::panelHosts($panel), true)) {
                    return;
                }
                if (! self::hostAllowed($ip, $panel)) {
                    $state['private_peer'] = true;
                }
            };
        }

        return $options;
    }

    /**
     * The body, inflated per its Content-Encoding in small steps and never past MAX_BYTES — null when
     * it would be. An identity body (the usual answer) is returned as it is; a corrupt compressed one
     * is returned raw too, and decode() calls it unreadable.
     */
    private static function inflate(string $body, string $encoding): ?string
    {
        $modes = match ($encoding) {
            'gzip', 'x-gzip' => [ZLIB_ENCODING_GZIP],
            // «deflate» is zlib-wrapped by the spec and raw by half the servers that send it.
            'deflate' => [ZLIB_ENCODING_DEFLATE, ZLIB_ENCODING_RAW],
            default => [],
        };

        foreach ($modes as $mode) {
            $context = @inflate_init($mode);
            if ($context === false) {
                continue;
            }
            $out = '';
            foreach (str_split($body, 1024) as $chunk) {
                $piece = @inflate_add($context, $chunk, ZLIB_SYNC_FLUSH);
                if ($piece === false) {
                    continue 2;
                }
                $out .= $piece;
                if (strlen($out) > self::MAX_BYTES) {
                    return null;
                }
            }

            return $out;
        }

        return $body;
    }

    private static function cacheKey(Account $account): string
    {
        return 'sublinks:'.$account->id.':'.sha1((string) $account->subscription_url);
    }

    private static function isHttp(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) && self::host($url) !== '';
    }

    /**
     * The host Guzzle will connect to — read with Guzzle's own parser, so the host checked is the
     * host asked for even where PHP's parse_url() and Guzzle's could read an odd URL differently.
     */
    private static function host(string $url): string
    {
        try {
            return (new Uri($url))->getHost();
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * Lenient base64: wrapped lines, URL-safe alphabet, missing padding. Null when it is not base64
     * or does not decode to text.
     */
    private static function base64(string $body): ?string
    {
        $compact = preg_replace('/\s+/', '', $body) ?? '';
        if ($compact === '' || preg_match('#^[A-Za-z0-9+/_-]+=*$#', $compact) !== 1) {
            return null;
        }

        $compact = strtr(rtrim($compact, '='), '-_', '+/');
        $compact .= str_repeat('=', (4 - strlen($compact) % 4) % 4);

        $decoded = base64_decode($compact, true);

        return ($decoded !== false && $decoded !== '' && mb_check_encoding($decoded, 'UTF-8')) ? $decoded : null;
    }

    /** Recognise the two formats that legitimately carry no share links. */
    private static function shape(string $text): ?string
    {
        $text = ltrim($text);

        if (preg_match('/^(proxies|proxy-groups|proxy-providers)\s*:/m', $text) === 1) {
            return self::ERR_CLASH;
        }

        if (($text[0] ?? '') === '{' || ($text[0] ?? '') === '[') {
            return json_decode($text) !== null ? self::ERR_JSON : null;
        }

        return null;
    }
}
