<?php

namespace App\Panels\Data;

/** A unified provisionable node: 3x-ui inbound, Marzban inbound tag, or PasarGuard group. */
final class LocationInfo
{
    public function __construct(
        public string $ref,
        public string $name,
        public ?string $protocol = null,
        public bool $enabled = true,
        public ?string $security = null,   // none | tls | reality (from the inbound stream)
        public ?string $network = null,    // tcp | ws | grpc | ... (transport)
        public ?string $flow = null,       // e.g. xtls-rprx-vision (VLESS + Reality/TLS)
        public array $raw = [],
    ) {}

    /** The client `flow` a VLESS inbound needs for Reality/TLS (Vision); null otherwise. */
    /**
     * Xray runs Vision only on VLESS over raw TCP with TLS or REALITY — or on VLESS encryption, over
     * any transport. A Vision flow on a ws/grpc/xhttp inbound is a config the client cannot connect
     * with (3x-ui 3.10 stopped emitting it there server-side; older panels and every other fork did
     * not). `$network` null means «not reported», which keeps the old answer for the adapters that
     * never pass one.
     */
    public static function visionFlow(?string $protocol, ?string $security, ?string $network = null, bool $encrypted = false): ?string
    {
        if (strtolower((string) $protocol) !== 'vless') {
            return null;
        }
        // 3x-ui's inboundCanEnableTlsFlow refuses xdrive before it looks at encryption.
        if (strtolower((string) $network) === 'xdrive') {
            return null;
        }
        if ($encrypted) {
            return 'xtls-rprx-vision';
        }
        $rawTcp = $network === null || in_array(strtolower($network), ['', 'tcp', 'raw'], true);

        return $rawTcp && in_array(strtolower((string) $security), ['reality', 'tls'], true)
            ? 'xtls-rprx-vision'
            : null;
    }
}
