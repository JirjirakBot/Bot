<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Plan;

/**
 * What a catalogue row IS — the question that decides which screens to draw.
 *
 * Deliberately not the same question as `is_manual`. That one says «delivered from a pool rather
 * than built on a panel», which is a mechanism; this says what the seller is selling, which is what
 * the create wizard and the customer's card have to branch on.
 *
 * Two values today, and the set is closed on purpose: a `kind` read out of the database that is
 * neither is treated as `vpn`, so a hand-edited row cannot produce a screen nobody wrote.
 */
final class ProductKind
{
    /** Built on a panel, sold by location, and managed as a connection. */
    public const VPN = 'vpn';

    /** Handed over as-is from stock: a credential, a file, a code. */
    public const PRODUCT = 'product';

    /** @var array<string,string> */
    public const LABELS = [
        self::VPN => '🌐 پلن VPN',
        self::PRODUCT => '🛍 سرویس آماده',
    ];

    public static function of(Plan|Category|null $row): string
    {
        $kind = (string) ($row->kind ?? self::VPN);

        return isset(self::LABELS[$kind]) ? $kind : self::VPN;
    }

    public static function isProduct(Plan|Category|null $row): bool
    {
        return self::of($row) === self::PRODUCT;
    }

    public static function label(Plan|Category|null $row): string
    {
        return self::LABELS[self::of($row)];
    }

    /**
     * The one glyph that says which of the two this is — for the places a full label will not fit.
     *
     * Every picker of a category is a picker of a KIND, whether or not it says so: the plan wizard
     * branches its own questions on it and stamps `plans.kind` from it, and the ready-product wizard
     * attaches to it. Both drew a bare name, so a seller with «هوش مصنوعی» and «آلمان» side by side
     * chose between a product and a VPN plan without being told that was the choice.
     */
    public static function badge(Plan|Category|null $row): string
    {
        return self::isProduct($row) ? '🛍' : '🌐';
    }

    /**
     * Which fields this kind is worth asking a seller about.
     *
     * The list the create wizard and the edit card both read, so a product can never be asked for a
     * gigabyte figure on one screen and not the other. Volume, devices and protocols are properties
     * of a connection: a pre-made account has none of them, and «۰» is the answer a seller is forced
     * to invent when the question is asked anyway.
     *
     * @return list<string>
     */
    public static function fields(Plan|Category|null $row): array
    {
        return self::isProduct($row)
            ? ['price', 'dur', 'warranty']
            : ['price', 'gb', 'dur', 'iplimit', 'protocols'];
    }

    public static function asks(Plan|Category|null $row, string $field): bool
    {
        return in_array($field, self::fields($row), true);
    }
}
