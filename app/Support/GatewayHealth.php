<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Tenant;
use App\Payments\Providers\AbanGatewayProvider;
use App\Payments\Providers\HooshPayProvider;
use App\Payments\Providers\IranPayProvider;
use App\Payments\Providers\NowPaymentsProvider;
use App\Payments\Providers\PlisioProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Whether this SERVER can reach an online payment provider — and the rule that stops a customer being
 * offered a rail we already know is dead.
 *
 * A provider can be unreachable from our server for days (a 10 s timeout on every check) while a shop
 * still offers it, and a customer who chose it then waits ~20 s for an error.
 * Reachability is a fact about OUR network, not about a shop, so it is probed once per provider for the
 * whole server (bot:gateway-health) and kept in cache; PaymentKeyboard::railReady() — the one predicate
 * the bot keyboard, the stale-button check, the top-up hand-off and the mini app all ask — consults it.
 *
 * ── Hysteresis ──────────────────────────────────────────────────────────────────────────────
 * DOWN_AFTER consecutive failures to mark a rail down (one dropped probe is noise, and every flip
 * costs every shop a notice); ONE success to mark it up (a customer should get the rail back at once).
 *
 * ── Fail-open ───────────────────────────────────────────────────────────────────────────────
 * 1. A verdict older than STALE_AFTER is ignored: if the scheduler stops, a rail must not stay hidden
 *    forever on the strength of a probe nobody repeated.
 * 2. A shop's LAST way to take money is never hidden (see hides()): a known-bad rail that is the only
 *    one still fails, but a shop with no rail at all cannot sell anything, and our probe may be wrong
 *    (a host that blocks our probe path but serves invoices). The owner is told which case it is.
 *
 * Payments already created are never touched: nothing here is consulted by verify() or the webhooks.
 * Card-to-card, the wallet, Stars, and the shop's own gateways are not probed —
 * they do not depend on a third-party API host.
 */
final class GatewayHealth
{
    /** The admin switch for the two notices (Switches::NOTIFY_ADMIN). ON by default. */
    public const SWITCH = 'notify_gateway_down';

    /** Consecutive failed probes before a rail is marked down. */
    public const DOWN_AFTER = 3;

    /** A verdict not refreshed for this long is ignored (seconds). */
    public const STALE_AFTER = 3600;

    /** Seconds one probe may take. */
    public const TIMEOUT = 8;

    /** Every rail a shop can still use to be paid, for the «is there another way» question. */
    private const PAYING_RAILS = ['card', 'gateway', 'customgw', 'crypto', 'nowpay', 'plisio', 'hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto', 'offlinecrypto', 'stars'];

    /**
     * rail => the keyless URL probed. ANY HTTP answer below 500 proves we reached the provider and
     * back (a keyless call answered 401 still counts); a connection error, a timeout or a 5xx does not.
     *
     * @return array<string,string>
     */
    public static function probes(): array
    {
        return [
            'plisio' => PlisioProvider::BASE.'/shops',
            'nowpay' => NowPaymentsProvider::LIVE_BASE.'/status',
            'crypto' => 'https://api.cryptomus.com/',
            'hooshpay' => HooshPayProvider::BASE.'/account',
            'tonpays' => 'https://tonpays.online/health',
            'variza' => 'https://variza.ir/api/v1',
            'cubepay' => 'https://cubevps.ir/smspay/api/',
            'iranpay' => IranPayProvider::BASE.'/payments/healthcheck',
            'abangateway' => AbanGatewayProvider::BASE.'/status',
            'cubecrypto' => 'https://cubevps.ir/pay/',
        ];
    }

    /** One probe. Never throws. */
    public static function probe(string $rail): bool
    {
        $url = self::probes()[$rail] ?? null;
        if ($url === null) {
            return true;
        }

        try {
            return Http::timeout(self::TIMEOUT)->connectTimeout(self::TIMEOUT)->get($url)->status() < 500;
        } catch (Throwable) {
            return false;
        }
    }

    private static function key(string $rail): string
    {
        return "gateway-health:{$rail}";
    }

    /** @return array{down:bool, fails:int, since:?int, checked_at:int, notified:list<int>}|null */
    public static function state(string $rail): ?array
    {
        $state = Cache::get(self::key($rail));

        return is_array($state) ? $state : null;
    }

    /**
     * Record one probe result. Returns 'down' / 'up' when the verdict FLIPPED on this call, else null.
     */
    public static function record(string $rail, bool $reachable): ?string
    {
        $state = self::state($rail) ?? ['down' => false, 'fails' => 0, 'since' => null, 'checked_at' => 0, 'notified' => []];
        $flip = null;

        if ($reachable) {
            if ($state['down']) {
                $flip = 'up';
            }
            $state = ['down' => false, 'fails' => 0, 'since' => null, 'notified' => $state['notified']];
        } else {
            $state['fails']++;
            if (! $state['down'] && $state['fails'] >= self::DOWN_AFTER) {
                $state['down'] = true;
                $state['since'] = now()->getTimestamp();
                $flip = 'down';
            }
        }

        $state['checked_at'] = now()->getTimestamp();
        Cache::forever(self::key($rail), $state);

        return $flip;
    }

    /** Keep who was told a rail went down, so the same shops hear it is back. */
    public static function remember(string $rail, array $tenantIds): void
    {
        $state = self::state($rail);
        if ($state !== null) {
            $state['notified'] = array_values($tenantIds);
            Cache::forever(self::key($rail), $state);
        }
    }

    /** Is the rail down according to a probe that is still fresh? */
    public static function down(string $rail): bool
    {
        $state = self::state($rail);

        return $state !== null && $state['down'] && (now()->getTimestamp() - (int) $state['checked_at']) <= self::STALE_AFTER;
    }

    /**
     * Must this shop's customers NOT be offered this rail right now?
     *
     * True only while the rail is down AND the shop has another switched-on, configured way to be
     * paid that is not itself down — the last rail is never hidden.
     */
    public static function hides(Tenant $tenant, string $rail, ?BotUser $buyer = null): bool
    {
        if (! self::down($rail)) {
            return false;
        }

        return self::hasAnotherWay($tenant, $rail, $buyer);
    }

    /**
     * Does THIS buyer have a way to pay other than $rail that is not itself down?
     *
     * Asked per buyer: a rail the shop keeps for trusted customers, or hides from this person, is no
     * way out for them — counting it hid the only rail an untrusted buyer could see and left them
     * with nothing to pay with. With no buyer known, a restricted rail is not counted either, so the
     * answer errs toward keeping the down rail visible.
     */
    public static function hasAnotherWay(Tenant $tenant, string $rail, ?BotUser $buyer = null): bool
    {
        foreach (self::PAYING_RAILS as $other) {
            if ($other !== $rail && ! self::down($other)
                && PaymentRails::live($tenant, $other)
                && PaymentKeyboard::allowsRailFor($tenant, $buyer, $other)
                && PaymentKeyboard::sandboxShows($tenant, $other, $buyer)) {
                return true;
            }
        }

        return false;
    }
}
