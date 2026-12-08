<?php

namespace App\Panels\Contracts;

use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\ConfigFile;
use App\Panels\Data\LocationInfo;
use App\Panels\Data\PanelHealth;
use DateTimeInterface;

/**
 * One interface over 3x-ui, x-ui (alireza0), Marzban and PasarGuard. Nothing above this
 * layer branches on panel type — the factory resolves the concrete adapter, and the differences
 * that callers genuinely have to know about are exposed as capabilities on the Panel model.
 */
interface PanelAdapter
{
    public function health(): PanelHealth;

    /**
     * Can this panel hold an account until its first use («شروع پس از اولین استفاده»)?
     *
     * Only the panel sees the first connection, so this cannot be emulated above the adapter — a
     * panel that cannot do it cannot sell the plan at all, and the catalog has to know that before an
     * admin puts a plan on it rather than after a customer has paid for one.
     */
    public function supportsDelayedStart(): bool;

    /**
     * Which periodic data-cap refills («نوع ریست حجم») this panel can run on an account.
     *
     * A subset of ResetStrategy::PERIODIC (day/week/month/year). Like the delayed start above, only
     * the panel counts the bytes, so a cycle cannot be emulated above the adapter — the plan screen
     * reads this to offer only what the plan's servers will actually honour. Empty: none.
     *
     * @return list<string>
     */
    public function supportedResetStrategies(): array;

    /** @return LocationInfo[] */
    public function listLocations(): array;

    /**
     * The panel permissions the configured account turned out NOT to hold, as the panel names them
     * (`cores.read`, `groups.read`, …), learned from the refusals the calls so far ran into.
     *
     * A restricted operator account is the normal way a reseller is given someone else's panel, and
     * what it cannot read decides what the bot cannot know — a WireGuard group on PasarGuard is told
     * apart by the panel's cores, and an account refused `cores.read` leaves every group unlabelled.
     * Degrading quietly there was a bug report («the bot does not recognise WireGuard»); the gap is
     * reported so the screens can say what the seller has to grant, or set by hand.
     *
     * @return list<string> empty for a panel without graded permissions, or an account with them all
     */
    public function permissionGaps(): array;

    public function createAccount(AccountSpec $spec): AccountResult;

    public function getAccount(string $externalId): AccountResult;

    /**
     * Read many accounts in as few round-trips as the panel allows — the reconciliation path.
     *
     * getAccount() per account is what capped usage freshness across the install: on 3x-ui it is
     * TWO HTTP calls each, so a page of 500 accounts was 1 000 sequential requests, and a panel with
     * 10 000 services needed ten hours of half-hourly runs for a single full pass. Traffic figures
     * and the 80/95/100% quota warnings therefore ran up to a day behind on exactly the panels that
     * mattered most.
     *
     * Adapters that have a bulk endpoint override this; AbstractPanelAdapter's default loops
     * getAccount(), so an adapter without one keeps working unchanged.
     *
     * A missing id is simply absent from the result rather than an error — an account deleted on the
     * panel must not fail the whole page.
     *
     * @param  list<string>  $externalIds
     * @return array<string, AccountResult> keyed by external id
     */
    public function getAccounts(array $externalIds): array;

    /**
     * The ids the LAST getAccounts() could not read — as opposed to read and found absent.
     *
     * The distinction is the whole point, and its absence was a real defect. A read that threw was
     * simply left out of the result, which is byte-for-byte what a deleted account looks like, so
     * the sync counted a 404 from a mis-routed path, a proxy 502 or a timeout as «the panel does not
     * know this account» — three passes and the shop was told a customer's service had vanished
     * while the seller was looking at it in the panel.
     *
     * A caller deciding whether something is GONE has to consult this first: absence means nothing
     * about an id whose read never completed.
     *
     * @return list<string>
     */
    public function unreadable(): array;

    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult;

    public function addTraffic(string $externalId, int $extraGb): AccountResult;

    /**
     * Set the account's data cap to an ABSOLUTE value (null / <= 0 = unlimited). Unlike
     * addTraffic() this can lower the cap as well as raise it, which is what a renewal needs in
     * order to hand the plan's full quota back after a node change shrank it to the leftover.
     */
    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult;

    public function resetTraffic(string $externalId): AccountResult;

    public function setEnabled(string $externalId, bool $enabled): AccountResult;

    /** Set the concurrent-connection (device/IP) limit for an existing account. */
    public function setIpLimit(string $externalId, int $ipLimit): AccountResult;

    /** Rotate the credential/subscription so a leaked link/config stops working. */
    public function revokeSubscription(string $externalId): AccountResult;

    public function deleteAccount(string $externalId): void;

    /** @return string[] external ids currently online */
    public function listOnline(): array;

    /**
     * Connection profiles that can only be DOWNLOADED, not scanned or pasted.
     *
     * OpenVPN, WireGuard, AmneziaWG, GRE and SSH have no share URI — an OpenVPN profile carries an
     * embedded CA and tls-crypt key, a WireGuard one is an `[Interface]`/`[Peer]` block, a GRE one
     * is a recipe for a router. A panel that sells them serves each from its own endpoint as a
     * file, and handing the customer a QR of something else is not a degraded delivery, it is an
     * artifact nothing can open.
     *
     * Empty for every panel that sells only URI protocols, which is why AbstractPanelAdapter
     * defaults it — an adapter that has no files to offer says so by inheriting.
     *
     * @return list<ConfigFile>
     */
    public function configFiles(string $externalId): array;

    /**
     * Current number of distinct connected IPs/devices for an account, or null when the panel
     * cannot report it. Used for IP-limit-reached alerts and as the device signal behind sharing
     * detection.
     *
     * Answered by 3x-ui, Marzneshin, Rebecca and S-UI; null everywhere else, which callers must read
     * as «unknown» rather than «zero». The comment here used to say 3x-ui alone and had fallen three
     * adapters behind the code.
     */
    public function getOnlineIpCount(string $externalId): ?int;
}
