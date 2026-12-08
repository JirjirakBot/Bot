<?php

namespace App\Support;

/**
 * Keccak-256, the hash Ethereum (and BNB Smart Chain) uses for address checksums.
 *
 * It is NOT PHP's `sha3-256`: NIST changed the padding byte (0x06) when it standardised SHA-3, and
 * Ethereum kept the original Keccak one (0x01), so the two give different digests for the same input.
 * PHP has no native Keccak and the codebase had none, so this is the permutation written out: 24
 * rounds of Keccak-f[1600] on 25 lanes of 64 bits, rate 136 bytes. PHP ints are signed 64-bit, which
 * is exactly what the lanes need as long as right shifts are made logical (see rotl()).
 */
final class Keccak
{
    private const ROUND_CONSTANTS = [
        '0000000000000001', '0000000000008082', '800000000000808a', '8000000080008000',
        '000000000000808b', '0000000080000001', '8000000080008081', '8000000000008009',
        '000000000000008a', '0000000000000088', '0000000080008009', '000000008000000a',
        '000000008000808b', '800000000000008b', '8000000000008089', '8000000000008003',
        '8000000000008002', '8000000000000080', '000000000000800a', '800000008000000a',
        '8000000080008081', '8000000000008080', '0000000080000001', '8000000080008008',
    ];

    /** Rotation offsets for lane (x, y), indexed x + 5y. */
    private const ROTATIONS = [
        0, 1, 62, 28, 27,
        36, 44, 6, 55, 20,
        3, 10, 43, 25, 39,
        41, 45, 15, 21, 8,
        18, 2, 61, 56, 14,
    ];

    private const RATE = 136;

    /** The 32-byte digest, as 64 lowercase hex characters. */
    public static function hash256(string $data): string
    {
        $state = array_fill(0, 25, 0);
        // Keccak padding: 0x01 after the message, 0x80 at the end of the block (they share a byte when one is left).
        $padLen = self::RATE - (strlen($data) % self::RATE);
        $data .= $padLen === 1 ? "\x81" : "\x01".str_repeat("\0", $padLen - 2)."\x80";

        foreach (str_split($data, self::RATE) as $block) {
            $lanes = array_values(unpack('P17', $block));   // 17 little-endian 64-bit lanes
            foreach ($lanes as $i => $lane) {
                $state[$i] ^= $lane;
            }
            $state = self::permute($state);
        }

        $out = '';
        for ($i = 0; $i < 4; $i++) {
            $out .= pack('P', $state[$i]);
        }

        return bin2hex($out);
    }

    /** @param  int[]  $a */
    private static function permute(array $a): array
    {
        foreach (self::ROUND_CONSTANTS as $rc) {
            // θ
            $c = [];
            for ($x = 0; $x < 5; $x++) {
                $c[$x] = $a[$x] ^ $a[$x + 5] ^ $a[$x + 10] ^ $a[$x + 15] ^ $a[$x + 20];
            }
            for ($x = 0; $x < 5; $x++) {
                $d = $c[($x + 4) % 5] ^ self::rotl($c[($x + 1) % 5], 1);
                for ($y = 0; $y < 25; $y += 5) {
                    $a[$x + $y] ^= $d;
                }
            }
            // ρ and π
            $b = [];
            for ($x = 0; $x < 5; $x++) {
                for ($y = 0; $y < 5; $y++) {
                    $b[$y + 5 * ((2 * $x + 3 * $y) % 5)] = self::rotl($a[$x + 5 * $y], self::ROTATIONS[$x + 5 * $y]);
                }
            }
            // χ
            for ($y = 0; $y < 25; $y += 5) {
                for ($x = 0; $x < 5; $x++) {
                    $a[$x + $y] = $b[$x + $y] ^ (~$b[(($x + 1) % 5) + $y] & $b[(($x + 2) % 5) + $y]);
                }
            }
            // ι
            $a[0] ^= self::lane($rc);
        }

        return $a;
    }

    private static function rotl(int $v, int $n): int
    {
        if ($n === 0) {
            return $v;
        }

        // `>>` is arithmetic on a signed int: mask off the sign bits it smears in.
        return ($v << $n) | (($v >> (64 - $n)) & ((1 << $n) - 1));
    }

    private static function lane(string $hex): int
    {
        return (int) unpack('J', (string) hex2bin($hex))[1];
    }
}
