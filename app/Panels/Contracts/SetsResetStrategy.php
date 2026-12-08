<?php

namespace App\Panels\Contracts;

/**
 * A panel that can change the «نوع ریست حجم» of an account that already exists.
 *
 * Creation carries the cycle in AccountSpec. This is the other half: a renewal onto a DIFFERENT plan
 * is a different product, and the panel keeps whatever cycle the account was built with unless it is
 * told otherwise — so a «۵۰ گیگ ماهانه» customer who renews onto a plain one-month plan went on
 * receiving a free refill every month. Separate from PanelAdapter so the many test doubles that
 * implement that contract directly are untouched; AbstractPanelAdapter implements it for every real
 * panel (a no-op on the families with no cycle).
 */
interface SetsResetStrategy
{
    /**
     * Set the account's cycle: one of ResetStrategy::PERIODIC, or null for «بدون ریست».
     *
     * Idempotent — a renewal job that is retried writes the same value again.
     */
    public function setResetStrategy(string $externalId, ?string $strategy): void;
}
