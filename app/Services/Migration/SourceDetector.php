<?php

namespace App\Services\Migration;

use App\Support\BackupDump;

/**
 * Which bot produced this backup.
 *
 * The seller is not asked, because they should not have to be: the tables in the file already say
 * it, and a seller who picks the wrong one from a menu gets an import that reads zero rows and calls
 * it a success. Each source is asked in turn whether the dump is one of its own; the first to claim
 * it wins, and nothing claiming it is an answer worth giving back («این فایل شبیه پشتیبان … نیست»).
 *
 * Adding a third bot is one line here plus its source class.
 */
final class SourceDetector
{
    /**
     * @var array<string,class-string<MigrationSource>> key stamped on imported rows => its source
     *
     * ORDER MATTERS, and only between a fork and what it was forked from. Foxima's schema is
     * Mirza's plus columns, so MirzaSource::matches() says yes to a Foxima backup — first claim
     * wins, so the more specific source has to be asked first. Put a new fork ABOVE its parent.
     *
     * WizSky is first only because it is cheapest to rule out: it claims nothing but a JSON
     * document, so asking it about a mysqldump costs one instanceof.
     */
    public const SOURCES = [
        'wizsky' => WizSkySource::class,
        'wizwiz' => WizWizSource::class,
        'foxima' => FoximaSource::class,
        'mirza' => MirzaSource::class,
    ];

    /**
     * @return array{key:string, source:MigrationSource}|null
     */
    public static function detect(BackupDump $dump): ?array
    {
        foreach (self::SOURCES as $key => $class) {
            $source = new $class($dump);

            if ($source->matches()) {
                return ['key' => $key, 'source' => $source];
            }
        }

        return null;
    }

    public static function make(string $key, BackupDump $dump): MigrationSource
    {
        $class = self::SOURCES[$key] ?? null;

        if ($class === null) {
            throw new \InvalidArgumentException("Unknown migration source [{$key}].");
        }

        return new $class($dump);
    }

    /** «ویزویز» / «میرزا» — what the seller calls it. */
    public static function label(string $key): string
    {
        $class = self::SOURCES[$key] ?? null;

        return $class === null ? $key : $class::label();
    }

    /** Every bot that can be migrated from, for the screen that says so. */
    public static function labels(): array
    {
        return array_map(fn (string $class) => $class::label(), self::SOURCES);
    }
}
