<?php

namespace App\Panels\Contracts;

/**
 * A panel that can say which of its clients holds a given secret: a config's UUID or password, or
 * the fixed token behind a subscription link (3x-ui's `subId`).
 *
 * «افزودن سرویس قبلی» needs it when the customer's paste carries no username. A PasarGuard config is
 * named after its server («🇦🇪 UAE 1»), a 3x-ui subscription serves configs named after the inbound,
 * and a bare UUID names nobody, yet each of them carries the secret only the holder has. The panel
 * matching that secret exactly is the proof of ownership, so the caller asks nothing else.
 */
interface FindsAccountsByCredential
{
    /**
     * The external ids of the clients whose credential is exactly `$secret`. Several when the panel
     * gives one client a row per inbound under different names; empty when none has it.
     *
     * @return list<string>
     */
    public function accountsWithCredential(string $secret): array;

    /**
     * The external ids of the clients behind the subscription link whose token is `$token`, where the
     * panel keeps that token fixed per client (3x-ui's `subId`). Empty on a panel whose token is not
     * stored but minted per request (PasarGuard), and when no client has it.
     *
     * @return list<string>
     */
    public function accountsWithSubscriptionToken(string $token): array;
}
