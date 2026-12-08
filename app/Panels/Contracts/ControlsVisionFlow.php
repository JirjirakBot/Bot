<?php

namespace App\Panels\Contracts;

/**
 * A panel whose existing clients can be switched to (or off) the Vision flow in bulk — 3x-ui's
 * `clients/bulkAdjust` (3.4+). See App\Support\VisionFlow for the per-inbound setting this serves.
 */
interface ControlsVisionFlow
{
    /**
     * Every client on this inbound and the flow it has THERE, '' for none, keyed by external id.
     *
     * @return array<string, string>
     */
    public function inboundFlows(string $ref): array;

    /**
     * Give these clients Vision, or take it away. The panel applies it on each of their inbounds
     * that can carry it and leaves the rest alone.
     *
     * @param  list<string>  $externalIds
     * @param  string|null  $flow  which Vision variant to write when $on (null = xtls-rprx-vision)
     * @return array{done: list<string>, skipped: list<string>, errors: list<string>}
     */
    public function setVisionFlow(array $externalIds, bool $on, ?string $flow = null): array;
}
