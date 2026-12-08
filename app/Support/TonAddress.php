<?php

namespace App\Support;

/**
 * A TON address, checked before a customer is told to send coins to it (the manual crypto rail's wallet list).
 *
 * The friendly form (48 characters, base64 or base64url — «UQ…», «EQ…») carries its own CRC16, so a typo is caught
 * here. The raw form («0:…64 hex») has no checksum and is accepted as written.
 */
final class TonAddress
{
    public static function valid(string $address): bool
    {
        if (preg_match('/^-?\d{1,3}:[0-9a-fA-F]{64}$/', $address) === 1) {
            return true;
        }
        if (preg_match('/^[A-Za-z0-9_+\/-]{48}$/', $address) !== 1) {
            return false;
        }
        $bytes = base64_decode(strtr($address, '-_', '+/'), true);
        if ($bytes === false || strlen($bytes) !== 36) {
            return false;
        }
        // Tag: bounceable 0x11 or non-bounceable 0x51 (mainnet; +0x80 is testnet). Workchain 0 or −1.
        if (! in_array(ord($bytes[0]), [0x11, 0x51], true) || ! in_array(ord($bytes[1]), [0x00, 0xFF], true)) {
            return false;
        }

        return self::crc16(substr($bytes, 0, 34)) === unpack('n', substr($bytes, 34, 2))[1];
    }

    /** CRC-16/XMODEM, the checksum TON's friendly addresses end with. */
    private static function crc16(string $data): int
    {
        $crc = 0;
        for ($i = 0, $n = strlen($data); $i < $n; $i++) {
            $crc ^= ord($data[$i]) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
            }
        }

        return $crc;
    }
}
