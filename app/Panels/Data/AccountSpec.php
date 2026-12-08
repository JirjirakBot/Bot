<?php

namespace App\Panels\Data;

use DateTimeInterface;

/** What to provision, panel-agnostic. */
final class AccountSpec
{
    public function __construct(
        public string $label,
        /** @var string[] e.g. ['vless','vmess','trojan'] */
        public array $protocols,
        public ?float $dataLimitGb,             // null = unlimited; fractional allowed (e.g. 0.1 GB)
        public ?DateTimeInterface $expiresAt,
        public ?string $locationRef = null,     // 3x-ui inbound id / Marzban tag / PasarGuard group id
        public ?int $ipLimit = null,
        public ?string $security = null,        // none | tls | reality (from the location)
        public ?string $network = null,         // tcp | ws | grpc | ... (transport)
        public ?string $flow = null,            // e.g. xtls-rprx-vision (VLESS + Reality/TLS)
        /**
         * Days to run once the customer FIRST connects, instead of from now.
         *
         * «شروع پس از اولین استفاده». When set, `expiresAt` is ignored: the panel holds the account
         * and computes the real expiry itself on first use, which is the only way to get this right —
         * only the panel sees the connection. Every supported panel can do it, by different means:
         * Marzban and PasarGuard have a first-class `on_hold` status, 3x-ui encodes it as a NEGATIVE
         * `expiryTime` whose magnitude is the duration.
         */
        public ?int $holdDays = null,
        /**
         * A human line for the panel's own note field — «115027650 | hakimham | buy».
         *
         * Not part of the service: it changes nothing about what the customer gets. It exists so an
         * admin reading a row IN THE PANEL can tell whose it is and how it was bought, which is the
         * one question the panel cannot answer on its own. Every adapter puts it wherever its panel
         * keeps such a thing (`note`, `comment`, `desc`); a panel with nowhere for it ignores it.
         */
        public ?string $note = null,
        public array $meta = [],
        /**
         * «Is this account, already sitting on the panel under our name, OURS?»
         *
         * Answered by the caller, because only the caller knows which order it is provisioning. It
         * decides what happens when the panel says the name is taken: an account this order already
         * made is adopted (that is a retry finding its own work), and anything else is stepped over
         * under the next free name. See AbstractPanelAdapter::createUnderFreeName().
         *
         * Left null by callers with no order behind them — a probe, a test, a manual build. Null
         * means «cannot prove it, so do not adopt», which is the safe answer: creating one account
         * too many costs the seller a row on a panel, and adopting the wrong one hands a paying
         * customer somebody else's service.
         *
         * @var (callable(string, AccountResult): bool)|null
         */
        public $claim = null,
        /**
         * «نوع ریست حجم» — one of ResetStrategy's periodic keys (day/week/month/year), or null for
         * none. An adapter maps it onto its panel's own field when supportedResetStrategies() lists
         * it, and ignores it otherwise; the catalog warns about a panel that cannot run it.
         */
        public ?string $resetStrategy = null,
        /**
         * A stable key for THIS order's account, for a panel that takes an idempotency key
         * (WGPanel's unique `external_ref`): the same on every retry of the order, different for
         * every other order. A panel without one ignores it.
         */
        public ?string $reference = null,
    ) {}

    /** Is this account meant to start counting only when the customer first connects? */
    public function isHeld(): bool
    {
        return $this->holdDays !== null && $this->holdDays > 0;
    }
}
