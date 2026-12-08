<?php

namespace App\Services\Migration;

/**
 * Foxima — a Mirzabot fork, told apart only so the seller sees the right name and a backup imported
 * under the old key is updated rather than duplicated.
 *
 * Everything this class used to read differently — the nine statuses and `disabledn` meaning «gone»,
 * the trial in MEGABYTES and HOURS, renewals as their own sale, «low balance by admin» as a
 * clawback, the `product` catalogue, the cached subscription link — turned out to be Mirzabot's own
 * dialect, met first here. A plain Mirzabot-derived backup carried all of it, so it lives in
 * MirzaSource now and every fork that falls through to it is read correctly. The crypto, source-panel
 * and sub-bot columns Foxima adds are read there too, null-safe, so nothing is lost by inheriting.
 *
 * `bottype` is Foxima's sub-bot column (its `botsaz` bot-builder). Every row in every shop seen so
 * far is blank, and a shop that did use it would need to be ASKED which sub-bot is moving rather
 * than have all of them merged into one tenant — so it is recorded in meta, and not acted on.
 */
class FoximaSource extends MirzaSource
{
    /**
     * Columns Mirzabot does not have, per table — how a fork is told from what it was forked from.
     *
     * Columns rather than tables because `SqlDump::hasTable()` needs a ROW: a shop that has never
     * taken a crypto payment has an empty `crypto_wallets`, and would then read as Mirza. A
     * `CREATE TABLE` is in the file either way.
     *
     * Several per table, and only two of the four tables need to answer, so a Foxima a few versions
     * older or newer than this one is still recognised rather than silently falling through to
     * MirzaSource — which is the failure this whole class exists to prevent.
     */
    private const MARKERS = [
        'invoice' => ['source_panel_code'],
        'Payment_report' => ['crypto_iranian_mode', 'crypto_sender_address', 'charge_bonus'],
        'user' => ['antispam_muted_until', 'hide_mini_app_instruction', 'auth_exempt'],
        'marzban_panel' => ['stock_source_panel', 'emergency_source_panel', 'national_net_status', 'guard_service_ids'],
    ];

    public static function label(): string
    {
        return 'فوکسیما';
    }

    public function matches(): bool
    {
        // Mirza's own test first: this is that schema, so a file that is not even that is not this.
        if (! parent::matches()) {
            return false;
        }

        $witnesses = 0;
        foreach (self::MARKERS as $table => $columns) {
            foreach ($columns as $column) {
                if ($this->dump->hasColumns($table, $column)) {
                    // One marker per table is enough; what is being counted is TABLES that agree,
                    // so three crypto columns in one table do not add up to a second opinion.
                    $witnesses++;
                    break;
                }
            }
        }

        return $witnesses >= 2;
    }

    /** Every Foxima backup imported before this class existed went in as Mirza. */
    public function wasKnownAs(): array
    {
        return ['mirza'];
    }
}
