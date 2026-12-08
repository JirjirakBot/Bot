<?php

namespace Tests\Support;

use App\Services\Migration\MigrationSource;
use App\Support\JsonDump;
use Generator;

/** A migration source that is only the rows it was handed. */
final class ArraySource extends MigrationSource
{
    public function __construct(JsonDump $dump, private readonly array $c, private readonly array $s, private readonly array $p)
    {
        parent::__construct($dump);
    }

    public static function label(): string
    {
        return 'آرایه';
    }

    public function matches(): bool
    {
        return false;
    }

    public function summary(): array
    {
        return ['counts' => [], 'servers' => [], 'plans' => []];
    }

    public function customers(): Generator
    {
        yield from $this->c;
    }

    public function walletMovements(): Generator
    {
        yield from [];
    }

    public function services(): Generator
    {
        yield from $this->s;
    }

    public function payments(): Generator
    {
        yield from $this->p;
    }
}
