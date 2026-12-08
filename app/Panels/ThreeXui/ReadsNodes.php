<?php

namespace App\Panels\ThreeXui;

use App\Panels\Data\NodeInfo;
use App\Panels\Exceptions\PanelRequestFailed;

/**
 * 3x-ui's servers, two sources — verified against MHSanaei/3x-ui (v3.11, web/controller/node.go,
 * service/node_contract.go, service/server.go):
 *
 *  • the panel's OWN xray, from GET /panel/api/server/status → `xray.state` (running|stop|error) and
 *    `xray.errorMsg`. Always present, so every 3x-ui panel has at least this one «node»; its health is
 *    the xray core, distinct from the panel answering HTTP (which CheckPanelHealthJob already covers).
 *  • remote nodes (3.x multi-node), GET /panel/api/nodes/list → `status` (online|offline|unknown),
 *    `enable`, `lastError`, and `xrayState`/`xrayError` — the node's panel can be online while its xray
 *    failed. Multi-hop sub-nodes are listed read-only with `id` 0 and a `guid`. An older 3x-ui has no
 *    such route (404), and a token scoped to monitoring is refused it (403): either way the panel's
 *    own xray is still reported.
 */
trait ReadsNodes
{
    public function listNodes(): array
    {
        $status = $this->ok($this->api()->get('/panel/api/server/status'), 'server status');
        $xray = is_array($status) ? ($status['xray'] ?? []) : [];

        $out = [new NodeInfo(
            remoteId: 'local',
            name: 'Xray (همین سرور)',
            state: NodeInfo::stateFor($xray['state'] ?? null),
            message: ($xray['errorMsg'] ?? '') !== '' ? (string) $xray['errorMsg'] : null,
            version: isset($xray['version']) ? (string) $xray['version'] : null,
        )];

        try {
            $nodes = $this->ok($this->api()->get('/panel/api/nodes/list'), 'listNodes');
        } catch (PanelRequestFailed $e) {
            if (in_array($e->status, [403, 404, 405], true)) {
                return $out;
            }
            throw $e;
        }

        foreach (is_array($nodes) ? $nodes : [] as $n) {
            if (! is_array($n)) {
                continue;
            }
            $guid = (string) ($n['guid'] ?? '');
            $remoteId = ($n['id'] ?? 0) > 0 ? (string) $n['id'] : $guid;
            if ($remoteId === '') {
                continue;
            }

            $transitive = (bool) ($n['transitive'] ?? false);
            $state = NodeInfo::stateFor($n['status'] ?? null);
            $message = ($n['lastError'] ?? '') !== '' ? (string) $n['lastError'] : null;

            if (! $transitive && array_key_exists('enable', $n) && $n['enable'] === false) {
                $state = NodeInfo::DISABLED;
            } elseif ($state === NodeInfo::UP && NodeInfo::stateFor($n['xrayState'] ?? null) === NodeInfo::DOWN) {
                // Panel reachable, core dead — exactly what a heartbeat-only «online» hides.
                $state = NodeInfo::DOWN;
                $message = ($n['xrayError'] ?? '') !== '' ? (string) $n['xrayError'] : 'Xray روی نود متوقف است';
            }

            $out[] = new NodeInfo(
                remoteId: $remoteId,
                name: (string) (($n['name'] ?? '') !== '' ? $n['name'] : $remoteId),
                state: $state,
                address: ($n['address'] ?? '') !== '' ? (string) $n['address'] : null,
                message: $message,
                version: ($n['xrayVersion'] ?? '') !== '' ? (string) $n['xrayVersion'] : null,
            );
        }

        return $out;
    }
}
