<?php

namespace App\Panels\Contracts;

use App\Panels\Data\AccountResult;

/**
 * A panel that can put ONE existing account on an exact set of locations, without rebuilding it: same
 * credentials, same subscription link, other configs behind it.
 *
 * Apart from AttachesLocations on purpose. That one also switches on the panel-wide sync of services
 * already sold (PanelServiceSync), which a panel with groups neither needs nor should start by itself.
 */
interface PlacesAccounts
{
    /**
     * Put the account on exactly these locations. Asking again for the set it is on changes nothing.
     *
     * @param  non-empty-list<string>  $refs
     */
    public function placeAccount(string $externalId, array $refs): AccountResult;
}
