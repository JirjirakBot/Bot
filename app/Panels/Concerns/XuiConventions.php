<?php

namespace App\Panels\Concerns;

use App\Panels\Data\AccountSpec;
use App\Panels\Data\LocationInfo;
use App\Support\VisionFlow;

/**
 * The conventions every x-ui descendant shares, regardless of how its API is authenticated.
 *
 * 3x-ui (MHSanaei) and x-ui (alireza0) are separate forks with different route trees, different
 * credentials and a different client-add payload — but they inherited the same DATA model from
 * vaxilu/x-ui, and that is where the subtle, expensive mistakes live:
 *
 *  • «start after first use» is a NEGATIVE `expiryTime` whose magnitude is the duration, not a
 *    status field. Read the sign wrong and a held account looks like it expired in 1970.
 *  • a VLESS client on a Reality/TLS inbound needs an explicit `flow`, and a client on a plain
 *    VLESS inbound must NOT have one — get it backwards and the delivered config is broken.
 *  • the subscription link is assembled by the caller from the panel's own subEnable/subPort/
 *    subPath/subDomain/subURI settings plus the client's `subId`.
 *
 * Keeping one implementation means a fix to any of the above lands on both panels at once.
 */
trait XuiConventions
{
    private const XUI_GB = 1073741824; // 1024^3 bytes

    /** The panel's subscription settings, as returned by its own settings endpoint. */
    abstract protected function subSettings(): array;

    /**
     * Map an x-ui inbound list into LocationInfo objects.
     *
     * `settings`/`streamSettings` come back as JSON *strings* on some builds and as objects on
     * others, so both shapes are decoded rather than assumed.
     *
     * 3x-ui 3.7 added a per-inbound `disableFlow` — the admin's «never auto-assign Vision here»
     * switch. The panel strips the flow itself when it is set, so honouring it changes no
     * provisioning outcome; what it changes is the premise visionFlow() reasons from, which
     * decides the flow for the WHOLE target set from each inbound's answer. A location claiming
     * a flow the panel will discard is the kind of wrong that only shows up in a mixed set.
     * Older builds and the alireza fork never send the key, which reads as «not disabled».
     *
     * @param  array<int,array<string,mixed>>  $inbounds
     * @return LocationInfo[]
     */
    protected function mapInbounds(array $inbounds): array
    {
        return array_map(function (array $i) {
            $stream = $i['streamSettings'] ?? null;
            if (is_string($stream)) {
                $stream = json_decode($stream, true) ?: [];
            }
            // Coerced, not trusted. Every one of these comes straight off a panel's JSON, and the
            // panel is a separate program on somebody else's release schedule: `protocol` arriving
            // as an array — a fork that lists the protocols an inbound serves rather than naming one
            // — walked into LocationInfo::visionFlow(?string) and raised a TypeError, which took
            // listLocations() down entirely. Not «this inbound is odd»: the whole server stopped
            // being sellable, and the reason was a stack trace.
            //
            // A scalar becomes a string, anything else becomes null, and the inbound is listed
            // without a protocol instead of not being listed at all.
            $protocol = is_scalar($i['protocol'] ?? null) ? (string) $i['protocol'] : null;
            $security = is_scalar($stream['security'] ?? null) ? strtolower((string) $stream['security']) : null;
            $network = is_scalar($stream['network'] ?? null) ? strtolower((string) $stream['network']) : null;
            $ref = is_scalar($i['id'] ?? null) ? (string) $i['id'] : '';
            $name = is_scalar($i['remark'] ?? null) && trim((string) $i['remark']) !== ''
                ? (string) $i['remark']
                : 'inbound-'.$ref;

            return new LocationInfo(
                ref: $ref,
                name: $name,
                protocol: $protocol,
                enabled: (bool) ($i['enable'] ?? true),
                security: $security,
                network: $network,
                flow: ($i['disableFlow'] ?? false) ? null : LocationInfo::visionFlow($protocol, $security, $network ?? '', self::vlessEncrypted($i)),
                raw: $i,
            );
        }, $inbounds);
    }

    /**
     * Does this inbound run VLESS encryption (`settings.decryption` set to something other than
     * «none»)? With it, Xray carries Vision on any transport.
     *
     * @param  array<string,mixed>  $inbound
     */
    private static function vlessEncrypted(array $inbound): bool
    {
        $settings = $inbound['settings'] ?? null;
        if (is_string($settings)) {
            $settings = json_decode($settings, true) ?: [];
        }
        $decryption = is_array($settings) && is_scalar($settings['decryption'] ?? null) ? strtolower(trim((string) $settings['decryption'])) : '';

        return $decryption !== '' && $decryption !== 'none';
    }

    /**
     * Returns the client flow to use, or '' for none.
     *
     * Automatically, Vision only when every VLESS inbound in the target set can carry it — a set
     * mixing VLESS-Reality with VLESS-WS gets no flow, because a panel that writes one flow into
     * every inbound would break the WS configs. The seller's per-inbound «🔐 Vision» (VisionFlow)
     * changes two things: `off` on an inbound that could carry it sends no flow, and `on` asks for
     * Vision in a mixed set too — but only on a panel that drops it from the inbounds that cannot
     * carry it (stripsFlowPerInbound()).
     *
     * @param  array<int,int>  $inboundIds
     * @param  array<string,LocationInfo>  $byRef
     */
    private function visionFlow(array $inboundIds, array $byRef): string
    {
        $settings = $this->visionOverrides();
        $flow = '';
        $requested = false;
        $plainAsked = false;
        $udp443Asked = false;
        $refused = false;
        $mixed = false;
        foreach ($inboundIds as $id) {
            $loc = $byRef[(string) $id] ?? null;
            if (! $loc) {
                return ''; // unknown inbound → play safe, set no flow
            }
            if ($loc->flow) {
                $flow = $loc->flow;
                $setting = $settings[(string) $id] ?? null;
                $requested = $requested || VisionFlow::requests($setting);
                $plainAsked = $plainAsked || $setting === VisionFlow::ON;
                $udp443Asked = $udp443Asked || $setting === VisionFlow::UDP443;
                $refused = $refused || ($settings[(string) $id] ?? null) === VisionFlow::OFF;
            } elseif (strtolower((string) $loc->protocol) === 'vless') {
                // A VLESS inbound that cannot carry Vision (ws/xhttp without encryption, no TLS, or
                // «Disable Flow») — a flow written there is a config the client cannot connect with.
                $mixed = true;
            }
            // vmess/trojan/ss: tolerate an ignored `flow` field, so they don't block it.
        }

        if ($refused) {
            return '';
        }
        // A client has ONE flow across its inbounds: the udp443 variant only when the seller asked
        // for it and nobody in the set asked for the plain one — plain Vision is the safe common
        // denominator (every Vision-capable inbound carries it).
        if ($flow !== '' && $udp443Asked && ! $plainAsked) {
            $flow = VisionFlow::FLOW_UDP443;
        }
        if (! $mixed) {
            return $flow;
        }

        return $requested && $this->stripsFlowPerInbound() ? $flow : '';
    }

    /** The seller's per-inbound «🔐 Vision», keyed by inbound id. */
    private function visionOverrides(): array
    {
        // Unset only on an adapter built without its panel — the flow tests do that.
        return isset($this->panel) ? VisionFlow::overrides($this->panel) : [];
    }

    /**
     * Does the panel drop a client's flow on each inbound that cannot carry it? Only then is Vision
     * safe to send for a set that mixes such an inbound in. No by default; 3x-ui answers for itself.
     */
    protected function stripsFlowPerInbound(): bool
    {
        return false;
    }

    /**
     * x-ui's encoding of «start after first use»: a NEGATIVE expiryTime.
     *
     * There is no status field for this and no separate endpoint — the panel stores the duration as a
     * negative millisecond value and, on the client's first connection, replaces it with a real
     * absolute timestamp. Both forks' UIs read the sign exactly this way (`if (et < 0) delayedStart =
     * true`), with the magnitude shown as «شروع پس از اولین استفاده» over a day count.
     *
     * Two consequences worth stating, because they differ from Marzban/PasarGuard. There is no
     * equivalent of `on_hold_timeout`, so an x-ui account that is never used waits indefinitely. And
     * because the state lives in the same field as the expiry, a held account has no expiry date at
     * all until it starts — which is why AccountResult reports `notStarted` rather than a date.
     */
    private static function expiryTimeFor(AccountSpec $spec): int
    {
        if ($spec->isHeld()) {
            return -1 * $spec->holdDays * 86400 * 1000;
        }

        return $spec->expiresAt ? $spec->expiresAt->getTimestamp() * 1000 : 0;
    }

    private static function isHeldExpiry(mixed $expiryTime): bool
    {
        return is_numeric($expiryTime) && (int) $expiryTime < 0;
    }

    /** The magnitude of a negative expiryTime is the hold duration, in milliseconds. */
    private static function holdDaysFromExpiry(mixed $expiryTime): ?int
    {
        if (! self::isHeldExpiry($expiryTime)) {
            return null;
        }

        return max(1, (int) round(abs((int) $expiryTime) / 86400000));
    }

    /**
     * http or https for the subscription server — which listens on its own port, with its own certificate.
     *
     * The panel itself decides by its two certificate settings, and so does this when it states them; the
     * panel's own address says nothing about it. Port 443 with no certificate is a proxy in front, which
     * serves https. A build that does not state them is judged by the panel's address, as before.
     *
     * @param  array<string,mixed>  $s  the panel's settings
     */
    public static function subScheme(array $s, string $baseUrl): string
    {
        $guess = str_starts_with($baseUrl, 'https') ? 'https' : 'http';
        if (! array_key_exists('subCertFile', $s) || ! array_key_exists('subKeyFile', $s)) {
            return $guess;
        }
        if (! empty($s['subCertFile']) && ! empty($s['subKeyFile'])) {
            return 'https';
        }

        return (int) ($s['subPort'] ?? 0) === 443 ? $guess : 'http';
    }

    /** Build the panel's subscription URL for a subId, or null if the sub service is off. */
    private function buildSubUrl(?string $subId): ?string
    {
        if (! $subId) {
            return null;
        }
        $s = $this->subSettings();
        if (empty($s['subEnable'])) {
            return null;
        }
        // Explicit full base URI wins if the panel defines one.
        if (! empty($s['subURI'])) {
            return rtrim((string) $s['subURI'], '/').'/'.$subId;
        }

        $host = $s['subDomain'] ?: parse_url((string) $this->panel->base_url, PHP_URL_HOST);
        if (! $host) {
            return null;
        }
        $port = (int) ($s['subPort'] ?? 0);
        $scheme = self::subScheme($s, (string) $this->panel->base_url);
        $portPart = ($port && ! in_array($port, [80, 443], true)) ? ':'.$port : '';
        $path = '/'.trim((string) ($s['subPath'] ?? '/sub/'), '/').'/';

        return $scheme.'://'.$host.$portPart.$path.$subId;
    }
}
