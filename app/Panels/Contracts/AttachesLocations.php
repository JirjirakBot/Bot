<?php

namespace App\Panels\Contracts;

/**
 * A panel that can add an EXISTING account to another location — or take it off one — without
 * rebuilding it.
 *
 * PasarGuard never needed this: an account belongs to a GROUP, and an inbound added to the group
 * reaches every account in it the moment it is saved. 3x-ui has no group behind a client; a client
 * is attached to an explicit list of inbound ids, fixed when it was created. So a seller who added
 * an inbound on the panel and ticked it on the plan got it on every NEW sale and on none of the
 * services already sold — and on a shop that sells volume and unlimited services from the same
 * panel, the panel's own UI cannot even tell the two apart to fix it by hand. The bot can: it knows
 * which plan every service was sold on.
 *
 * Identity is preserved on both calls — same UUID, same subId — so the customer's subscription link
 * keeps working and simply starts (or stops) listing the location.
 */
interface AttachesLocations
{
    /**
     * Every account on the panel and the location refs it is attached to, in ONE read.
     *
     * Keyed by external id. An account the panel does not list is absent — a caller must treat that
     * as «not on this panel», never as «on nothing».
     *
     * @return array<string, list<string>>
     */
    public function attachments(): array;

    /**
     * Attach these accounts to one more location. Accounts already on it are reported as skipped,
     * not as errors, so a re-run is harmless.
     *
     * @param  list<string>  $externalIds
     * @return array{done: list<string>, skipped: list<string>, errors: list<string>}
     */
    public function attachLocation(array $externalIds, string $ref): array;

    /**
     * Take these accounts off one location. The accounts themselves are kept.
     *
     * @param  list<string>  $externalIds
     * @return array{done: list<string>, skipped: list<string>, errors: list<string>}
     */
    public function detachLocation(array $externalIds, string $ref): array;
}
