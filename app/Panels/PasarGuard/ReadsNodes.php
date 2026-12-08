<?php

namespace App\Panels\PasarGuard;

use App\Panels\Data\NodeInfo;
use App\Panels\Exceptions\PanelRequestFailed;

/**
 * PasarGuard's nodes — GET /api/nodes (permission `nodes.read`): each carries `status`
 * (connected|connecting|error|disabled|limited), the panel's own `message` for an error, and the
 * xray version. The response has no «last status change», so that time is kept on our side.
 *
 * A role granted only `nodes.read_simple` is refused the full list and served /api/nodes/simple:
 * id, name and status, with no message — enough to alert on, and the screen shows the gap.
 * Verified against PasarGuard/panel app/routers/node.py (`/api/node` router, `s` and `s/simple`).
 */
trait ReadsNodes
{
    public function listNodes(): array
    {
        $out = [];
        $limit = 100;

        for ($offset = 0, $pages = 0; $pages < 50; $offset += $limit, $pages++) {
            $res = $this->api()->get('/api/nodes', ['offset' => $offset, 'limit' => $limit]);

            if ($res->status() === 403) {
                $this->gaps['nodes.read'] = true;

                return $this->listNodesSimple();
            }

            $body = $this->ok($res, 'listNodes');
            if (! is_array($body)) {
                throw new PanelRequestFailed('PasarGuard listNodes: unreadable payload', 0);
            }
            $rows = is_array($body) ? ($body['nodes'] ?? (array_is_list($body) ? $body : [])) : [];
            foreach ($rows as $n) {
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

            $total = is_array($body) && isset($body['total']) ? (int) $body['total'] : null;
            if (count($rows) < $limit || ($total !== null && $offset + $limit >= $total)) {
                break;
            }
        }

        return $out;
    }

    /** @return list<NodeInfo> */
    private function listNodesSimple(): array
    {
        $body = $this->ok($this->api()->get('/api/nodes/simple', ['all' => 'true']), 'listNodes');
        $rows = is_array($body) ? ($body['nodes'] ?? (array_is_list($body) ? $body : [])) : [];

        $out = [];
        foreach ($rows as $n) {
            if (is_array($n) && isset($n['id'])) {
                $out[] = new NodeInfo(
                    remoteId: (string) $n['id'],
                    name: (string) ($n['name'] ?? 'node-'.$n['id']),
                    state: NodeInfo::stateFor($n['status'] ?? null),
                );
            }
        }

        return $out;
    }
}
