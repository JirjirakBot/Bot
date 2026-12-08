<?php

namespace App\Panels\Contracts;

use App\Panels\Data\NodeInfo;

/**
 * A panel that reports the servers it runs on, with a health state for each («🛰 نودها»).
 *
 * Only an adapter whose panel REALLY exposes that implements this — PasarGuard, Marzban, Marzneshin,
 * Rebecca and 3x-ui (3.x multi-node, plus its own xray). The rest have no node API, and the screen
 * says so rather than inventing a state from a reachability probe.
 */
interface ListsNodes
{
    /**
     * Every node the panel lists, in ONE read.
     *
     * A refusal for lack of permission (a non-sudo Marzban/Marzneshin admin, a PasarGuard role without
     * `nodes.read`) throws PanelRequestFailed with status 403: «cannot read» is not «no nodes», and the
     * monitor must tell them apart or it would treat every node as gone.
     *
     * @return list<NodeInfo>
     */
    public function listNodes(): array;
}
