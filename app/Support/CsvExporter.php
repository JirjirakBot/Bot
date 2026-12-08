<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\StreamedResponse;

/** Builds/streams CSV downloads for the admin tables. */
class CsvExporter
{
    /**
     * Build a CSV string from a header row and an iterable of row arrays.
     *
     * @param  string[]  $headers
     * @param  iterable<array<int, mixed>>  $rows
     */
    public static function build(array $headers, iterable $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, $headers);

        foreach ($rows as $row) {
            fputcsv($out, array_map(self::cell(...), $row));
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /**
     * One cell, made safe for a spreadsheet.
     *
     * Neutralises CSV/spreadsheet formula injection: a TEXT cell that opens with = + - @ (or a
     * leading control char) is prefixed with ' so Excel/Sheets treat it as text, not a formula.
     * Numeric cells (incl. negatives) are left untouched. Public so the full shop export
     * (Services\ShopExport) writes its CSVs through the same guard as these downloads.
     */
    public static function cell(mixed $v): mixed
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->format('Y-m-d H:i');
        }
        if (is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$v;
        }

        return $v;
    }

    /**
     * @param  string[]  $headers
     * @param  iterable<array<int, mixed>>  $rows
     */
    public static function stream(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        $csv = "\xEF\xBB\xBF".self::build($headers, $rows); // BOM so Excel reads UTF-8 (Persian) correctly

        return response()->streamDownload(
            fn () => print ($csv),
            $filename,
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }
}
