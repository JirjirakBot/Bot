<?php

namespace App\Panels\Marzneshin;

use App\Panels\Data\NodeInfo;

/**
 * Marzneshin's nodes — GET /api/nodes, a fastapi-pagination page ({items,total,page,size,pages});
 * status is healthy|unhealthy|disabled, with the panel's `message` for an unhealthy one. Sudo admins
 * only (403 otherwise). Verified against marzneshin/marzneshin app/routes/node.py and
 * app/models/node.py.
 */
trait ReadsNodes
{
    public function listNodes(): array
    {
        $out = [];
        foreach ($this->pages('/api/nodes') as $n) {
            if (isset($n['id'])) {
                $out[] = new NodeInfo(
                    remoteId: (string) $n['id'],
                    name: (string) ($n['name'] ?? 'node-'.$n['id']),
                    state: NodeInfo::stateFor($n['status'] ?? null),
                    address: isset($n['address']) ? (string) $n['address'] : null,
                    message: ($n['message'] ?? null) !== null ? (string) $n['message'] : null,
                    version: ($n['xray_version'] ?? null) !== null ? (string) $n['xray_version'] : null,
                );
            }
        }

        return $out;
    }
}
