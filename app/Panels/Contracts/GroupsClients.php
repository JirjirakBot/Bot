<?php

namespace App\Panels\Contracts;

/**
 * A panel with a per-client GROUP label the bot can set — 3x-ui's «گروه کاربری» (3.4+).
 *
 * The label is how a seller tells clients apart inside the panel's own UI. One 3x-ui admin account
 * commonly backs several of the bot's servers — a volume product and an unlimited one on the same
 * box — and without it the panel shows one undifferentiated list that cannot be filtered, bulk-edited
 * or exported by product. See App\Support\ClientGroup for which label a server's clients get.
 */
interface GroupsClients
{
    /**
     * Every client's current group, '' for none, keyed by external id.
     *
     * @return array<string, string>
     */
    public function clientGroups(): array;

    /**
     * Put these clients in `$group`, replacing whatever group they had. The panel creates the group
     * if it does not exist yet.
     *
     * @param  list<string>  $externalIds
     * @return array{done: list<string>, skipped: list<string>, errors: list<string>}
     */
    public function assignGroup(array $externalIds, string $group): array;
}
