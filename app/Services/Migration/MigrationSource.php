<?php

namespace App\Services\Migration;

use App\Support\BackupDump;
use Generator;

/**
 * One other bot's database, described in terms this one understands.
 *
 * WizWiz and Mirza store the same shop in schemas that agree about almost nothing: WizWiz keeps
 * services in `orders_list` keyed to a numeric `server_id`, Mirza keeps them in `invoice` keyed to a
 * panel NAME; WizWiz has a wallet ledger, Mirza has only a balance; WizWiz stamps unix timestamps,
 * Mirza writes `2026/08/13 01:42:12` in some columns and unix in others.
 *
 * None of that is interesting to the part that WRITES. Creating a customer, replaying a wallet, and
 * attaching a service to a panel is one piece of work with one set of rules about idempotency and
 * tenancy — so it is written once (ShopImport) and each source translates its own dialect into these
 * four generators. Adding a third bot is a class here, not a second copy of the importer.
 *
 * ── Everything is a string or null, deliberately ────────────────────────────────────────────
 *
 * A source normalises SHAPE, not types. `volume_gb` of `0` meaning «unlimited» is a decision that
 * belongs to the source that knows its own conventions, so it is made here and handed over as a real
 * null; but a price stays the text the file held, and ShopImport casts it once, in one place.
 */
abstract class MigrationSource
{
    public function __construct(protected readonly BackupDump $dump) {}

    /** What a seller calls this bot, for the screens. */
    abstract public static function label(): string;

    /** Is this dump one of mine? Asked of each source in turn, so it must be specific. */
    abstract public function matches(): bool;

    /**
     * Keys this source's rows may ALREADY be stamped with, from before it could be told apart.
     *
     * Foxima is a Mirzabot fork, and until it had a class here a Foxima backup was detected as Mirza
     * and imported under that key. Idempotency is the stamp, so without this a seller who rehearsed
     * the migration before the update and ran it again after would not get the second pass the
     * importer promises — they would get a second copy of their shop.
     *
     * @return list<string>
     */
    public function wasKnownAs(): array
    {
        return [];
    }

    /**
     * What is in the file, without writing anything.
     *
     * `plans` is the other bot's own products, and it is there for the same reason `servers` is:
     * only the seller knows which of their plans each one became, and a service with no plan behind
     * it cannot be renewed, auto-renewed or sized. WizWiz keeps them in `server_plans` and names
     * each service's one in `orders_list.fileid`; Mirza writes the product's NAME onto the invoice.
     * A source whose dump carries no products at all yields an empty list and the mapping screen
     * simply has nothing to ask.
     *
     * @return array{counts:array<string,int>,
     *               servers:array<string,array{label:string,services:int}>,
     *               plans:array<string,array{label:string,services:int,volume_gb:?float,days:?int,price:?int}>}
     */
    abstract public function summary(): array;

    /**
     * `banned`, `trials` and `bought` are optional: a ban the old bot held; the free tests the customer
     * already took there (one unix time — or null when undated — per test), so moving shops is not a
     * fresh free test for everyone; and the old bot's own word on whether they have made a purchase,
     * which settles their referrer's one-time reward.
     *
     * @return Generator<int, array{ref:string, telegram_id:int, name:?string, username:?string,
     *                              phone:?string, wallet:int, joined_at:?int, referred_by:?int,
     *                              is_agent:bool, banned?:bool, trials?:list<?int>, bought?:bool}>
     */
    abstract public function customers(): Generator;

    /**
     * Movements in a customer's wallet, oldest first.
     *
     * A source whose bot keeps only a balance yields nothing — the balance still arrives with the
     * customer. An empty ledger is a fact about the other bot, not a failure.
     *
     * `type` (a `wallet_transactions.type`) and `balance_after` are optional; without them the type is
     * read off the sign and the balance is replayed from zero.
     *
     * @return Generator<int, array{ref:string, telegram_id:int, amount:int, description:?string, at:?int,
     *                              type?:string, balance_after?:int}>
     */
    abstract public function walletMovements(): Generator;

    /**
     * A service of theirs, and where it lives.
     *
     * `status` is a word ShopImport understands rather than the other bot's own: `none` for an
     * invoice that never became an account on any panel (importing one puts a config in «سرویس‌های
     * من» that has never existed), and `disabled`/`expired`/`limited` for an account that is there
     * but not usable. Anything else is a live service.
     *
     * `sub_url` is optional and fill-if-empty — the subscription link the other bot recorded, for
     * the window before `bot:sync-accounts` has read the real one off the panel.
     *
     * `trial` marks a free test, so its order is never mistaken for a sale.
     *
     * @return Generator<int, array{ref:string, telegram_id:int, server:string, plan:?string,
     *                              remark:string, volume_gb:?float, ip_limit:?int, expires_at:?int,
     *                              created_at:?int, amount:int, configs:?array, sub_url?:?string,
     *                              status:?string, trial?:bool, extra:array}>
     */
    abstract public function services(): Generator;

    /**
     * @return Generator<int, array{ref:string, telegram_id:int, service_ref:?string, amount:int,
     *                              at:?int, status:string, rail:string, kind:string, extra:array}>
     */
    abstract public function payments(): Generator;

    // ── shared helpers for the dialects ─────────────────────────────────────────────────────

    /** A trimmed value, or null for the blanks and zeroes these dumps are full of. */
    protected function text(mixed $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * A unix timestamp, whatever shape the column held.
     *
     * Below a plausible floor it is a placeholder rather than a date — both bots write `0` and `''`
     * freely, and a service that «expired in 1970» reads as data loss to the seller looking at it.
     *
     * Above a ceiling it is clamped, not trusted. Every date column here is a MySQL TIMESTAMP, which
     * ends in January 2038, and in strict mode one «lifetime» expiry written as 2099 refused its whole
     * row. A value in MILLISECONDS (13 digits — what JavaScript-flavoured bots write) is read as the
     * seconds it means rather than as the year 56 000.
     */
    protected function moment(mixed $value): ?int
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^-?\d+(\.\d+)?$/', $raw)) {
            $ts = (int) $raw;
            if ($ts > 99_999_999_999) {
                $ts = intdiv($ts, 1000);
            }
        } else {
            // Mirza stamps some columns `2026/08/13 01:42:12`, WizSky `2026-09-16T12:10:45+00:00`.
            // Only something with a four-digit year in it is handed to strtotime, which otherwise
            // reads «-1» or «tomorrow» as a real moment — a relative time is never a stored date.
            if (! preg_match('/\d{4}/', $raw)) {
                return null;
            }
            $parsed = strtotime(str_replace('/', '-', $raw));
            if ($parsed === false) {
                return null;
            }
            $ts = $parsed;
        }

        return $ts > 946684800 ? min($ts, self::LATEST_MOMENT) : null;
    }

    /** 2038-01-01 — safely inside a MySQL TIMESTAMP whatever the connection's time zone. */
    protected const LATEST_MOMENT = 2145916800;

    /** Whole gigabytes, with 0 meaning «unlimited» in both bots — which here is no cap at all. */
    protected function volume(mixed $value): ?float
    {
        $gb = (float) $value;

        return $gb > 0 ? $gb : null;
    }
}
