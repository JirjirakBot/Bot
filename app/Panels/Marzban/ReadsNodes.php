<?php

namespace App\Panels\Marzban;

use App\Panels\Data\NodeInfo;
use App\Panels\Exceptions\PanelRequestFailed;

/**
 * Marzban's nodes — GET /api/nodes, a plain list of {id, name, address, status, message,
 * xray_version}; status is connected|connecting|error|disabled. Sudo admins only: any other admin
 * is refused 403, which PanelRequestFailed carries to the monitor as «cannot read», not «no nodes».
 * Verified against Gozargah/Marzban app/routers/node.py and app/models/node.py.
 */
trait ReadsNodes
{
    public function listNodes(): array
    {
        $body = $this->ok($this->api()->get('/api/nodes'), 'listNodes');
        if (! is_array($body)) {
            throw new PanelRequestFailed('Marzban listNodes: unreadable payload', 0);
        }

        $out = [];
        foreach (is_array($body) ? $body : [] as $n) {
            if (is_array($n) && isset($n['id'])) {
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
