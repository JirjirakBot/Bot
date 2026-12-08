<?php

namespace App\Panels\Data;

final class PanelHealth
{
    public function __construct(
        public bool $reachable,
        public ?string $version = null,
        public ?int $latencyMs = null,
        public ?string $error = null,
    ) {}
}
