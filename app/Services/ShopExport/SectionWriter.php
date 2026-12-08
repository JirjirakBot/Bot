<?php

namespace App\Services\ShopExport;

use App\Support\CsvExporter;
use LogicException;
use RuntimeException;

/**
 * One section of the export, streamed to disk a record at a time.
 *
 * Nothing is held in memory past the row being written: a shop with a hundred thousand customers
 * produces the same memory profile as one with ten. Every row is checked against ExportSchema before
 * a byte of it is written — see that class for why a key the schema does not name is an exception
 * here rather than a quiet extra column.
 *
 * A file rolls over to `name-2.json` once it passes `$fileBytes`. That is what keeps any one file
 * small enough to fit in one Telegram upload after compression, so the packager can always split
 * the export into parts without having to cut a file in half. Each piece is a complete, valid JSON
 * document (and each CSV piece carries its own BOM and header row), so every part of a split export
 * opens on its own.
 */
final class SectionWriter
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** @var list<string> */
    private array $files = [];

    private int $count = 0;

    private int $piece = 0;

    /** @var resource|null */
    private $json = null;

    /** @var resource|null */
    private $csv = null;

    private int $jsonBytes = 0;

    private bool $firstInPiece = true;

    /** @var list<string> */
    private array $keys;

    public function __construct(
        private readonly string $dir,
        private readonly string $section,
        private readonly int $fileBytes,
    ) {
        $this->keys = array_keys(ExportSchema::fields($section));
    }

    /** @param  array<string,mixed>  $row */
    public function write(array $row): void
    {
        if (array_keys($row) !== $this->keys) {
            // Not a runtime concern — a builder and the schema disagree, which only a code change can
            // cause and the suite catches. Saying which keys differ is the whole message.
            throw new LogicException(sprintf(
                'Export section [%s] produced keys the schema does not list: extra [%s], missing [%s].',
                $this->section,
                implode(', ', array_diff(array_keys($row), $this->keys)),
                implode(', ', array_diff($this->keys, array_keys($row))),
            ));
        }

        if ($this->json === null || $this->jsonBytes >= $this->fileBytes) {
            $this->roll();
        }

        $line = ($this->firstInPiece ? "\n" : ",\n").json_encode($row, self::JSON_FLAGS);
        $this->put($this->json, $line);
        $this->jsonBytes += strlen($line);
        $this->firstInPiece = false;

        if ($this->csv !== null) {
            $this->putCsv($this->csv, array_map(fn ($v) => CsvExporter::cell(self::flat($v)), array_values($row)));
        }

        $this->count++;
    }

    /**
     * Close the last piece. A section with no rows still gets its (empty) file, so the manifest's
     * list of files is the same for every shop and a zero reads as «nothing» rather than «missing».
     *
     * @return array{files:list<string>, records:int}
     */
    public function finish(): array
    {
        if ($this->json === null) {
            $this->roll();
        }
        $this->closePiece();

        return ['files' => $this->files, 'records' => $this->count];
    }

    private function roll(): void
    {
        $this->closePiece();
        $this->piece++;

        $suffix = $this->piece === 1 ? '' : '-'.$this->piece;
        $jsonName = "{$this->section}{$suffix}.json";
        $this->json = $this->open($jsonName);
        $this->files[] = $jsonName;
        $header = '{"format":'.json_encode(ExportSchema::FORMAT).',"version":'.ExportSchema::VERSION
            .',"section":'.json_encode($this->section).',"piece":'.$this->piece.',"records":[';
        $this->put($this->json, $header);
        $this->jsonBytes = strlen($header);
        $this->firstInPiece = true;

        if (ExportSchema::hasCsv($this->section)) {
            $csvName = "{$this->section}{$suffix}.csv";
            $this->csv = $this->open($csvName);
            $this->files[] = $csvName;
            // The BOM is what makes Excel read the file as UTF-8; without it every Persian name is
            // mojibake. Same convention as every other CSV this bot hands out.
            $this->put($this->csv, "\xEF\xBB\xBF");
            $this->putCsv($this->csv, $this->keys);
        }
    }

    private function closePiece(): void
    {
        if ($this->json !== null) {
            $this->put($this->json, "\n]}\n");
            fclose($this->json);
            $this->json = null;
        }
        if ($this->csv !== null) {
            fclose($this->csv);
            $this->csv = null;
        }
    }

    /** @return resource */
    private function open(string $name)
    {
        $handle = @fopen($this->dir.'/'.$name, 'wb');
        if ($handle === false) {
            throw new RuntimeException("Could not open export file {$name} for writing.");
        }

        return $handle;
    }

    /** @param resource $handle */
    private function put($handle, string $bytes): void
    {
        if (fwrite($handle, $bytes) === false) {
            throw new RuntimeException('Writing the export failed (disk full?).');
        }
    }

    /** @param resource $handle */
    private function putCsv($handle, array $cells): void
    {
        if (fputcsv($handle, $cells, ',', '"', '') === false) {
            throw new RuntimeException('Writing the export failed (disk full?).');
        }
    }

    /** A spreadsheet cell holds one value: a nested list becomes its JSON, a boolean 1 or 0. */
    private static function flat(mixed $value): mixed
    {
        return match (true) {
            is_bool($value) => $value ? 1 : 0,
            is_array($value) => $value === [] ? '' : json_encode($value, self::JSON_FLAGS),
            default => $value,
        };
    }
}
