<?php

namespace App\Panels\Data;

/**
 * A connection profile the customer DOWNLOADS rather than scans.
 *
 * Most protocols this bot sells hand the customer a URI: `vless://…`, `vmess://…`. It fits in
 * a QR, it pastes into a client, and ConfigDelivery has always treated «a config» and «a URI» as
 * the same thing.
 *
 * Several protocols cannot be expressed that way at all. An OpenVPN profile is a multi-line file
 * with an embedded CA, certificate and tls-crypt key; a WireGuard profile is an `[Interface]` /
 * `[Peer]` block; a GRE tunnel is a recipe you type into a router. There is no URI for any of them,
 * and the panel does not pretend otherwise — it serves each from its own endpoint as a FILE.
 *
 * Delivering those as text or as a QR is not a lesser version of the right answer, it is the wrong
 * artifact: nothing consumes it. So they travel as this, and are sent as Telegram documents.
 */
final class ConfigFile
{
    public function __construct(
        /** Downloadable filename, extension included — this is what the customer's app opens. */
        public string $filename,
        public string $contents,
        /** A human label for the caption: «OpenVPN (UDP)», «WireGuard — دستگاه ۱». */
        public string $label,
        /** The protocol it belongs to, so a caller can group or filter without parsing the name. */
        public string $protocol,
        public string $mime = 'text/plain',
        /**
         * Also send it as a QR of the file's text. Only for a profile short enough to scan and a
         * client that scans one — the official WireGuard app does («Create from QR code»).
         */
        public bool $qr = false,
    ) {}

    public function sizeBytes(): int
    {
        return strlen($this->contents);
    }
}
