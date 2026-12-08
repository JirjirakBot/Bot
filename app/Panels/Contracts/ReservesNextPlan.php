<?php

namespace App\Panels\Contracts;

/**
 * A panel that can hold a renewal in reserve and switch the user over when the current plan ends —
 * PasarGuard's user `next_plan`. See App\Support\NextPlanRenewal for when the bot uses it.
 */
interface ReservesNextPlan
{
    /**
     * Store the user's next plan and read it back. Throws unless the panel really holds it afterwards:
     * a panel that ignores the field, refuses the admin's role, or answers an error must never look
     * like a reservation, because a paid renewal would then be neither applied nor queued.
     *
     * @param  float|null  $dataLimitGb  the plan's volume; null = unlimited
     * @param  int  $expireSeconds  the plan's length — PasarGuard starts it from the switch-over, not from now
     */
    public function reserveNextPlan(string $externalId, ?float $dataLimitGb, int $expireSeconds, bool $addRemaining): void;

    /** Remove the reservation (a refund, or the seller cancelling it). Idempotent. */
    public function clearNextPlan(string $externalId): void;
}
