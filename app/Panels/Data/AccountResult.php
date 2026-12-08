<?php

namespace App\Panels\Data;

use DateTimeInterface;

/** Normalized view of an account, returned by every adapter. */
final class AccountResult
{
    public function __construct(
        public string $externalId,              // email (3x-ui) / username (PasarGuard)
        public ?string $subscriptionUrl,
        /** @var string[] raw config URIs (vless://…, vmess://…) */
        public array $configs,
        public int $usedTrafficBytes,
        public ?float $dataLimitGb,             // fractional allowed (e.g. 0.1 GB)
        public ?DateTimeInterface $expiresAt,
        public string $status,                  // active|limited|expired|disabled
        /**
         * The account is live but its clock has not started — it is waiting for a first connection.
         *
         * Deliberately separate from `status` rather than a fifth value in it. A held account IS
         * connectable, which is the entire point, so every «is this usable?» check in the app should
         * keep reading it as active; and `status` is a database enum with 114 comparison sites, none
         * of which would know what a new value meant.
         *
         * `expiresAt` is null while this is true: there is no expiry date yet, because nothing has
         * started. That reads correctly through the crons, which all guard on a non-null expiry.
         */
        public bool $notStarted = false,
        /** Days the account will run for once it starts; only meaningful with $notStarted. */
        public ?int $holdDays = null,
        /**
         * WHERE the panel says this account actually is — the inbound ids / tags / group ids it is
         * attached to, as the panel itself reports them back.
         *
         * The one fact the app could never answer about a multi-location service. `accounts` records
         * a single `location_id` (the node the failover loop settled on), and the fan-out beyond it
         * happened entirely inside the adapter: with «📦 همهٔ تیک‌های پلن» the client is attached to
         * three inbounds and nothing above the adapter was told which three. So «سرویس روی چه
         * لوکیشن‌هایی ساخته شد؟» had no answer for the customer, for the admin, or for a support
         * conversation — and a plan whose ticks were edited afterwards made the plan's CURRENT
         * ticks a wrong answer that looked right.
         *
         * Every panel already returns it: 3x-ui as `inboundIds`, Marzban as the `inbounds` map,
         * PasarGuard as `group_ids`. Null means the adapter cannot say (not «none»), and the caller
         * falls back to the set it asked for.
         *
         * @var list<string>|null
         */
        public ?array $locationRefs = null,
        public array $raw = [],
        /**
         * The concurrent-connection cap the PANEL is actually enforcing, when it has one.
         *
         * Read back rather than assumed, because the bot is not the only writer: a seller raising a
         * customer's cap in the panel's own UI left `accounts.ip_limit` behind, and every reader of
         * that column then spoke about a number nobody was enforcing — the doctor quoting «سقف
         * اتصال هم‌زمان این سرویس ۲ است», the sharing threshold computed from a stale base, and
         * «خرید کاربر اضافه» adding its extras on top of it.
         *
         * Null means «this panel cannot tell us», never «no cap»: the Marzban lineage has no such
         * field at all (see Support\DeviceLimit), and writing 0 for those would erase a cap the
         * seller sold on the one family that does enforce it.
         */
        public ?int $ipLimit = null,
    ) {}

    /**
     * Normalise a panel's attachment field into a plain list of refs.
     *
     * Shared because the three shapes are one idea: a flat list (3x-ui inbound ids, PasarGuard
     * group ids) or a protocol-keyed map of lists (Marzban inbound tags). Anything else — a null,
     * a scalar, an empty set — answers null, because «the panel did not tell us» must never be
     * stored as «attached to nothing».
     *
     * @return list<string>|null
     */
    public static function refsFrom(mixed $value): ?array
    {
        if (! is_array($value) || $value === []) {
            return null;
        }

        $out = [];
        foreach ($value as $entry) {
            foreach (is_array($entry) ? $entry : [$entry] as $ref) {
                if (is_scalar($ref) && trim((string) $ref) !== '' && ! in_array(trim((string) $ref), $out, true)) {
                    $out[] = trim((string) $ref);
                }
            }
        }

        return $out !== [] ? $out : null;
    }
}
