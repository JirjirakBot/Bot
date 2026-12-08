<?php

namespace App\Panels\Rebecca;

use App\Panels\Data\NodeInfo;
use App\Panels\Exceptions\PanelRequestFailed;

/**
 * Rebecca's nodes — GET /api/nodes (sudo only), a plain list of flattened node items: `status`
 * (connected|connecting|error|disabled|limited), `agent_status`, `xray_status`, `message`,
 * `xray_version`. A node the panel reports connected whose xray is stopped or in error is down for
 * selling purposes, so xray_status downgrades it. Verified against rebeccapanel/Rebecca
 * internal/app/api (handleNodes, flattenNodeItem).
 */
trait ReadsNodes
{
    public function listNodes(): array
    {
        $body = $this->ok($this->api()->get('/api/nodes'), 'listNodes');
        if (! is_array($body)) {
            throw new PanelRequestFailed('Rebecca listNodes: unreadable payload', 0);
        }
        $rows = is_array($body) ? ($body['nodes'] ?? $body) : [];

        $out = [];
        foreach (is_array($rows) ? $rows : [] as $n) {
            if (! is_array($n) || ! isset($n['id'])) {
                continue;
            }
            $state = NodeInfo::stateFor($n['status'] ?? null);
            $xray = NodeInfo::stateFor($n['xray_status'] ?? null);
            if ($state === NodeInfo::UP && $xray === NodeInfo::DOWN) {
                $state = NodeInfo::DOWN;
            }
            $out[] = new NodeInfo(
                remoteId: (string) $n['id'],
                name: (string) ($n['name'] ?? 'node-'.$n['id']),
                state: $state,
                address: isset($n['address']) ? (string) $n['address'] : null,
                message: ($n['message'] ?? null) !== null && $n['message'] !== '' ? (string) $n['message'] : null,
                version: ($n['xray_version'] ?? null) !== null ? (string) $n['xray_version'] : null,
            );
        }

        return $out;
    }
}
