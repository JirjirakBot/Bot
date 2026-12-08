<?php

namespace App\Panels\Data;

/**
 * One server a panel runs ON — a PasarGuard/Marzban/Marzneshin/Rebecca node, a 3x-ui node, or the
 * panel's own local xray — as the panel itself reports it.
 *
 * Not a «location»: a location is something the shop SELLS (an inbound, a group, a service); a node
 * is the machine behind it. The panel can be perfectly reachable while its node is dead, and that is
 * the outage this exists to report — the panel monitor (CheckPanelHealthJob) cannot see it.
 */
final class NodeInfo
{
    public const UP = 'up';

    public const DOWN = 'down';

    /** Mid-handshake — neither good nor bad yet; the monitor neither counts it nor clears a streak. */
    public const CONNECTING = 'connecting';

    /** Switched off (or quota-limited) on the panel by its admin: deliberate, never alerted. */
    public const DISABLED = 'disabled';

    /** The panel has not reported yet (3x-ui before a node's first heartbeat). */
    public const UNKNOWN = 'unknown';

    public function __construct(
        public string $remoteId,
        public string $name,
        public string $state,
        public ?string $address = null,
        public ?string $message = null,
        public ?string $version = null,
    ) {}

    /**
     * The panels' own words for a node's state, folded onto ours.
     *
     * PasarGuard/Marzban/Rebecca say connected|connecting|error|disabled (+limited), Marzneshin
     * healthy|unhealthy|disabled, 3x-ui online|offline|unknown, and 3x-ui's xray running|stop|error.
     * An unrecognised word is UNKNOWN, never DOWN: a fork's new status must not page anybody.
     */
    public static function stateFor(?string $raw): string
    {
        return match (strtolower(trim((string) $raw))) {
            'connected', 'healthy', 'online', 'running', 'up' => self::UP,
            'error', 'unhealthy', 'offline', 'failed', 'stop', 'stopped', 'down' => self::DOWN,
            'connecting', 'pending' => self::CONNECTING,
            'disabled', 'limited', 'deleted' => self::DISABLED,
            default => self::UNKNOWN,
        };
    }
}
