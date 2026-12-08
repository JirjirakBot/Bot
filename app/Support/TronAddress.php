<?php

namespace App\Support;

/**
 * TRON addresses between the two spellings TronGrid uses: hex («41…», 21 bytes) in raw transactions
 * and base58check («T…») everywhere a person reads one. Base58 by repeated division over the bytes,
 * so it needs neither gmp nor bcmath.
 */
final class TronAddress
{
    private const ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    public static function fromHex(string $hex): ?string
    {
        if (preg_match('/^41[0-9a-fA-F]{40}$/', $hex) !== 1) {
            return null;
        }
        $bin = (string) hex2bin($hex);

        return self::base58($bin.substr(hash('sha256', hash('sha256', $bin, true), true), 0, 4));
    }

    /** A base58check TRON address whose checksum holds: a mistyped one is refused, never sent to. */
    public static function valid(string $address): bool
    {
        $num = [0];
        foreach (str_split($address) as $ch) {
            $v = strpos(self::ALPHABET, $ch);
            if ($v === false) {
                return false;
            }
            $carry = $v;
            for ($i = count($num) - 1; $i >= 0; $i--) {
                $carry += $num[$i] * 58;
                $num[$i] = $carry & 0xFF;
                $carry >>= 8;
            }
            while ($carry > 0) {
                array_unshift($num, $carry & 0xFF);
                $carry >>= 8;
            }
        }
        $bin = pack('C*', ...$num);
        $bin = str_pad(ltrim($bin, "\0"), 25, "\0", STR_PAD_LEFT);
        if (strlen($bin) !== 25 || $bin[0] !== "\x41") {
            return false;
        }

        return substr(hash('sha256', hash('sha256', substr($bin, 0, 21), true), true), 0, 4) === substr($bin, 21);
    }

    private static function base58(string $bin): string
    {
        $bytes = array_values(unpack('C*', $bin));
        $out = '';
        while ($bytes !== []) {
            $rest = [];
            $carry = 0;
            foreach ($bytes as $b) {
                $carry = $carry * 256 + $b;
                $q = intdiv($carry, 58);
                $carry %= 58;
                if ($rest !== [] || $q > 0) {
                    $rest[] = $q;
                }
            }
            $out = self::ALPHABET[$carry].$out;
            $bytes = $rest;
        }
        // Each leading zero byte is a leading «1».
        for ($i = 0; $i < strlen($bin) && $bin[$i] === "\0"; $i++) {
            $out = '1'.$out;
        }

        return $out;
    }
}
