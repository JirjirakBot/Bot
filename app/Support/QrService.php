<?php

namespace App\Support;

use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;

/** Generates QR PNG bytes for a config / subscription link. */
class QrService
{
    public static function png(string $data, int $size = 420): string
    {
        return (new PngWriter)
            ->write(new QrCode(data: $data, size: $size, margin: 12))
            ->getString();
    }
}
