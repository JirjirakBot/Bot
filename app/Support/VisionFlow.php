<?php

namespace App\Support;

use App\Models\Location;
use App\Models\Panel;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

/**
 * «🔐 Vision» per inbound — whether a client built on this location gets `flow: xtls-rprx-vision`.
 *
 * 3x-ui 3.x keeps the flow on the CLIENT, and one client spans every inbound of its service, so the
 * bot picked one flow for the whole set: Vision only when every VLESS inbound in it could carry it.
 * A shop selling a Reality-TCP inbound next to WS ones therefore never got Vision anywhere — the
 * panel offers no per-inbound switch to ask for it either, only «Disable Flow» to refuse it. So the
 * seller now says it here, per inbound:
 *
 *  • auto (null) — the old rule, unchanged for every shop that never opens the screen;
 *  • on  — ask for Vision whenever this inbound is in the set. 3x-ui 3.3+ drops the flow on each
 *          inbound that cannot carry it, so the WS ones in the same service stay as they were. An
 *          older panel writes it everywhere, and there `on` falls back to auto rather than break them;
 *  • off — never Vision while this inbound is in the set. A promise the bot can keep only by sending
 *          no flow at all, so it wins over another inbound's `on`.
 *
 * Whether an inbound CAN carry Vision is not ours to decide. It is 3x-ui's `inboundCanEnableTlsFlow`
 * — VLESS over raw TCP with TLS/REALITY, or VLESS encryption on any transport but xdrive — and the
 * inbound's own «Disable Flow». A node sync stores the answer as `protocol_defaults.flow`;
 * createAccount() re-reads it live, so a setting left `on` after the inbound changed asks for nothing.
 */
final class VisionFlow
{
    public const FLOW = 'xtls-rprx-vision';

    /**
     * The only other positive flow 3x-ui takes: Xray's Vision variant that also lets UDP/443 (QUIC)
     * through the tunnel. Checked upstream (MHSanaei/3x-ui v3.11.0): `frontend/src/schemas/primitives/flow.ts`
     * is `z.enum(['', 'xtls-rprx-vision', 'xtls-rprx-vision-udp443'])`, `internal/web/service/client_bulk.go`
     * `bulkFlowAllowed` whitelists exactly those two (+ «none»), and `inbound_clients.go` carries either.
     */
    public const FLOW_UDP443 = 'xtls-rprx-vision-udp443';

    public const ON = 'on';

    /**
     * «روشن، با udp443» — stored in `locations.vision` (string(8)) next to `on`/`off`. A shop that
     * never picks it keeps reading `on`/`off`/null exactly as before; `udp443` is `on` that asks for
     * FLOW_UDP443 instead of FLOW. Everything that asks «is Vision requested here» goes through
     * requests(), so the two cannot drift apart.
     */
    public const UDP443 = 'udp443';

    public const OFF = 'off';

    /** The panel that ships the per-inbound rule above (3.3) and the bulk flow write (3.4). */
    public const STRIPS_SINCE = '3.3.0';

    public const BULK_SINCE = '3.4.0';

    /** Panels whose inbound screen offers the setting. */
    public static function supported(?Panel $panel): bool
    {
        return $panel !== null && $panel->type === '3x-ui';
    }

    /**
     * external_ref => on|off, for this panel's locations that have a setting. Never throws: a failed
     * lookup is the old automatic rule, which is no reason to fail a paid order.
     *
     * @return array<string, string>
     */
    public static function overrides(Panel $panel): array
    {
        if (! $panel->exists) {
            return [];
        }

        try {
            return Location::where('panel_id', $panel->id)
                ->whereIn('vision', [self::ON, self::OFF, self::UDP443])
                ->pluck('vision', 'external_ref')
                ->mapWithKeys(fn ($setting, $ref) => [trim((string) $ref) => (string) $setting])
                ->all();
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * The same inbound as seen by the shop's OTHER bot servers on the same 3x-ui — same type, same
     * address, same inbound id. ApplyVisionFlowJob already treats those as one panel; the setting
     * has to as well.
     *
     * @return Collection<int, Location>
     */
    public static function siblings(Location $location): Collection
    {
        $panel = $location->panel;
        if (! $panel) {
            return new Collection;
        }

        $twins = Panel::where('tenant_id', $panel->tenant_id)
            ->where('type', $panel->type)
            ->where('base_url', $panel->base_url)
            ->whereKeyNot($panel->id)
            ->pluck('id');

        return Location::with('panel')
            ->whereIn('panel_id', $twins)
            ->where('external_ref', $location->external_ref)
            ->get();
    }

    public static function of(Location $location): ?string
    {
        return in_array($location->vision, [self::ON, self::OFF, self::UDP443], true) ? $location->vision : null;
    }

    /** Does this setting ask for Vision (either variant) on the inbound? */
    public static function requests(?string $setting): bool
    {
        return $setting === self::ON || $setting === self::UDP443;
    }

    /** The flow string a setting asks for; FLOW for anything that is not the udp443 variant. */
    public static function flowFor(?string $setting): string
    {
        return $setting === self::UDP443 ? self::FLOW_UDP443 : self::FLOW;
    }

    /** Is this the flow a panel is told to write for a `requests()` setting? */
    public static function isVariant(string $flow): bool
    {
        return in_array($flow, [self::FLOW, self::FLOW_UDP443], true);
    }

    /** Can this inbound carry Vision, as the last sync read it from the panel? */
    public static function eligible(Location $location): bool
    {
        return str_starts_with((string) ($location->protocol_defaults['flow'] ?? ''), self::FLOW);
    }

    public static function label(?string $setting): string
    {
        return match ($setting) {
            self::ON => '✅ روشن',
            self::UDP443 => '✅ روشن + udp443',
            self::OFF => '⛔️ خاموش',
            default => '🔄 خودکار',
        };
    }

    /** «VLESS · TCP · REALITY» — what the last sync saw. */
    public static function describe(Location $location): string
    {
        $pd = $location->protocol_defaults ?? [];

        return implode(' · ', array_filter([
            strtoupper((string) ($pd['protocol'] ?? $location->protocol ?? '')),
            strtoupper((string) ($pd['network'] ?? $pd['transport'] ?? '')),
            strtoupper((string) ($pd['security'] ?? '')),
        ], fn (string $part) => $part !== '')) ?: 'نامشخص';
    }

    /**
     * Why this inbound cannot take Vision, in the seller's words — null when it can. Read from the
     * same stored metadata the sync wrote, in 3x-ui's own order of checks.
     */
    public static function blocker(Location $location): ?string
    {
        if (self::eligible($location)) {
            return null;
        }

        $pd = $location->protocol_defaults ?? [];
        $protocol = strtolower((string) ($pd['protocol'] ?? $location->protocol ?? ''));
        $network = strtolower((string) ($pd['network'] ?? $pd['transport'] ?? ''));
        $security = strtolower((string) ($pd['security'] ?? ''));

        return match (true) {
            $protocol !== 'vless' => 'پروتکل این اینباند '.($protocol !== '' ? strtoupper($protocol) : 'نامشخص').' است؛ Vision فقط مال VLESS است.',
            ! empty($pd['flow_disabled']) => 'در خود پنل تیک «Disable Flow» این اینباند خورده است؛ پنل Vision را از کلاینت‌هایش برمی‌دارد.',
            $network === 'xdrive' => 'شبکهٔ این اینباند XDRIVE است؛ 3x-ui روی آن هیچ‌وقت Vision نمی‌گذارد.',
            ! in_array($network, ['', 'tcp', 'raw'], true) => 'شبکهٔ این اینباند '.strtoupper($network).' است؛ Vision فقط روی TCP کار می‌کند، یا روی شبکه‌های دیگر وقتی VLESS encryption (decryption) روی اینباند روشن باشد.',
            ! in_array($security, ['tls', 'reality'], true) => 'امنیت این اینباند '.($security !== '' ? strtoupper($security) : 'NONE').' است؛ Vision روی TCP به TLS یا REALITY نیاز دارد، یا به VLESS encryption.',
            default => 'پنل در آخرین همگام‌سازی این اینباند را برای Vision مناسب گزارش نکرد؛ یک بار «🔄 همگام‌سازی» بزنید.',
        };
    }
}
