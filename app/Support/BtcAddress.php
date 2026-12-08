<?php

namespace App\Support;

/**
 * Bitcoin addresses, checksum included, so a mistyped one is refused before anything is paid for it: native
 * segwit (bech32 for v0, bech32m for v1 taproot, BIP173/BIP350: bc1… / tb1…) and the legacy base58check forms
 * (P2PKH 1… and P2SH 3…; m/n and 2 on testnet). The wallet service checks it again before it signs.
 */
final class BtcAddress
{
    private const ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    private const CHARSET = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';

    private const BECH32 = 1;

    private const BECH32M = 0x2BC830A3;

    /** @var array<string, array{hrp:string, versions:list<int>}> */
    private const NETWORKS = [
        'mainnet' => ['hrp' => 'bc', 'versions' => [0x00, 0x05]],
        'testnet' => ['hrp' => 'tb', 'versions' => [0x6F, 0xC4]],
    ];

    public static function valid(string $address, string $network = 'mainnet'): bool
    {
        $net = self::NETWORKS[$network] ?? self::NETWORKS['mainnet'];

        return self::segwit($address, $net['hrp']) || self::base58($address, $net['versions']);
    }

    private static function segwit(string $address, string $hrp): bool
    {
        $len = strlen($address);
        if ($len < 14 || $len > 90 || (strtolower($address) !== $address && strtoupper($address) !== $address)) {
            return false;
        }
        $a = strtolower($address);
        $sep = strrpos($a, '1');
        if ($sep === false || substr($a, 0, $sep) !== $hrp || $len - $sep - 1 < 7) {
            return false;
        }
        $data = [];
        foreach (str_split(substr($a, $sep + 1)) as $ch) {
            $v = strpos(self::CHARSET, $ch);
            if ($v === false) {
                return false;
            }
            $data[] = $v;
        }
        $check = self::polymod(array_merge(self::expand($hrp), $data));
        $version = $data[0];
        if ($version > 16 || $check !== ($version === 0 ? self::BECH32 : self::BECH32M)) {
            return false;
        }
        $program = self::regroup(array_slice($data, 1, -6));
        if ($program === null) {
            return false;
        }
        $size = count($program);

        // v0 (P2WPKH, P2WSH) and v1 taproot only: a later witness version is a valid string nobody here can vouch for.
        return $version === 0 ? ($size === 20 || $size === 32) : ($version === 1 && $size === 32);
    }

    /** @param  list<int>  $values */
    private static function polymod(array $values): int
    {
        $gen = [0x3B6A57B2, 0x26508E6D, 0x1EA119FA, 0x3D4233DD, 0x2A1462B3];
        $chk = 1;
        foreach ($values as $v) {
            $top = $chk >> 25;
            $chk = (($chk & 0x1FFFFFF) << 5) ^ $v;
            for ($i = 0; $i < 5; $i++) {
                if (($top >> $i) & 1) {
                    $chk ^= $gen[$i];
                }
            }
        }

        return $chk;
    }

    /** @return list<int> */
    private static function expand(string $hrp): array
    {
        $out = [];
        foreach (str_split($hrp) as $c) {
            $out[] = ord($c) >> 5;
        }
        $out[] = 0;
        foreach (str_split($hrp) as $c) {
            $out[] = ord($c) & 31;
        }

        return $out;
    }

    /**
     * 5-bit groups back to bytes; null when the padding is not the zero bits of at most one group.
     *
     * @param  list<int>  $data
     * @return ?list<int>
     */
    private static function regroup(array $data): ?array
    {
        $acc = 0;
        $bits = 0;
        $out = [];
        foreach ($data as $v) {
            $acc = ($acc << 5) | $v;
            $bits += 5;
            while ($bits >= 8) {
                $bits -= 8;
                $out[] = ($acc >> $bits) & 0xFF;
            }
        }
        if ($bits >= 5 || (($acc << (8 - $bits)) & 0xFF) !== 0) {
            return null;
        }

        return $out;
    }

    /** @param  list<int>  $versions */
    private static function base58(string $address, array $versions): bool
    {
        $len = strlen($address);
        if ($len < 26 || $len > 35) {
            return false;
        }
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
        // Each leading «1» is a zero byte the arithmetic above drops.
        $zeros = strspn($address, '1');
        $bin = str_repeat("\0", $zeros).ltrim(pack('C*', ...$num), "\0");
        if (strlen($bin) !== 25 || ! in_array(ord($bin[0]), $versions, true)) {
            return false;
        }

        return substr(hash('sha256', hash('sha256', substr($bin, 0, 21), true), true), 0, 4) === substr($bin, 21);
    }
}
