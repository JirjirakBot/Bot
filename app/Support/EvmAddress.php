<?php

namespace App\Support;

/**
 * An address on an EVM chain (BNB Smart Chain here): «0x» and 40 hex digits.
 *
 * All-lowercase and all-uppercase carry no checksum and are accepted as written. A MIXED-case address
 * is EIP-55: each letter's case spells one bit of keccak256 of the lowercase hex, so a mistyped
 * character is caught here, before the customer pays for a send that can never be taken back.
 */
final class EvmAddress
{
    public static function valid(string $address): bool
    {
        if (preg_match('/^0x[0-9a-fA-F]{40}$/', $address) !== 1) {
            return false;
        }
        $hex = substr($address, 2);
        if ($hex === strtolower($hex) || $hex === strtoupper($hex)) {
            return true;
        }

        return self::checksum($address) === $address;
    }

    /** The EIP-55 spelling of an address: letters upper-cased where keccak256's matching nibble is 8 or more. */
    public static function checksum(string $address): string
    {
        $hex = strtolower(substr($address, 2));
        $hash = Keccak::hash256($hex);
        $out = '0x';
        for ($i = 0; $i < 40; $i++) {
            $out .= ctype_alpha($hex[$i]) && hexdec($hash[$i]) >= 8 ? strtoupper($hex[$i]) : $hex[$i];
        }

        return $out;
    }
}
