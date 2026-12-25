<?php

namespace App\Accounting;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\Ui;

/**
 * «کارمزد درگاه» paid by the customer, per online rail — and the one place a payable total is set.
 *
 * A rail takes a cut from the SELLER. This lets the seller pass some of it on: off, or a flat X٪ of
 * the amount charged to the customer. Stored per shop in branding['rail_surcharge'].
 *
 * ── One place, and what it is added to ──────────────────────────────────────────────────────
 *
 * payableFor() is called wherever a payment is opened for an external rail (the bot's invoice and
 * the mini-app's top-up), with the ORDER's amount — which is already after every discount, gift and
 * group price — so a surcharge is never charged on money the customer was not asked for. What comes
 * back is written onto the payment: `amount` = what the gateway is asked for and verifies against,
 * `surcharge_amount` = the part of it that is the fee. Nothing downstream recomputes it, so a seller
 * changing the rate while a customer sits at their bank cannot move what that customer owes.
 *
 * ── Which rails ─────────────────────────────────────────────────────────────────────────────
 *
 * The online ones: the Iranian gateways, the shop's own gateways and the three crypto processors.
 * Not HooshPay, Variza or CubePay's crypto: they add their fee to the customer themselves, and this would be a second one.
 * Not card-to-card — there is no processor taking a cut, and its exact-amount fingerprint
 * (PayableAmount) must stay the only thing that moves that figure. Not Stars — Telegram prices those
 * itself. Not the wallet or reseller credit, which move money the shop already holds.
 */
final class RailSurcharge
{
    private const KEY = 'rail_surcharge';

    /** @var list<string> */
    public const RAILS = ['gateway', 'customgw', 'crypto', 'nowpay', 'plisio', 'tonpays', 'cubepay', 'iranpay', 'abangateway'];

    public const OFF = 'off';

    /** The customer pays this percent OF THE AMOUNT, whatever the rail charges. */
    public const PERCENT = 'percent';

    public const MODES = [
        self::OFF => '🔴 خاموش — کارمزد با فروشنده',
        self::PERCENT => '٪ درصد ثابت از مبلغ',
    ];

    /** A flat percent of the price. Capped well below the price itself: this is a fee, not a markup. */
    public const MAX_PERCENT = 20.0;

    /** @return array{mode:string, value:float} */
    public static function for(Tenant $tenant, string $rail): array
    {
        $row = ($tenant->branding[self::KEY] ?? [])[$rail] ?? [];
        $row = is_array($row) ? $row : [];
        $known = in_array($rail, self::RAILS, true) && isset(self::MODES[$row['mode'] ?? null]);
        $mode = $known ? $row['mode'] : self::OFF;

        // A mode this edition no longer has is read as «off» with no leftover number.
        return ['mode' => $mode, 'value' => $known ? max(0.0, min(self::MAX_PERCENT, (float) ($row['value'] ?? 0))) : 0.0];
    }

    public static function set(Tenant $tenant, string $rail, string $mode, ?float $value = null): void
    {
        if (! in_array($rail, self::RAILS, true) || ! isset(self::MODES[$mode])) {
            return;
        }
        $branding = $tenant->branding ?? [];
        $all = is_array($branding[self::KEY] ?? null) ? $branding[self::KEY] : [];
        $current = is_array($all[$rail] ?? null) ? $all[$rail] : [];
        $max = self::MAX_PERCENT;
        $all[$rail] = [
            'mode' => $mode,
            'value' => round(max(0.0, min($max, $value ?? (float) ($current['value'] ?? 0))), 1),
        ];
        $branding[self::KEY] = $all;
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /**
     * The customer's surcharge on this base amount, in whole Toman. Zero for a zero or negative base.
     */
    public static function on(Tenant $tenant, string $rail, int $base): int
    {
        if ($base <= 0) {
            return 0;
        }
        $config = self::for($tenant, $rail);

        $surcharge = match ($config['mode']) {
            self::PERCENT => (int) round($base * $config['value'] / 100),
            default => 0,
        };

        return max(0, $surcharge);
    }

    /**
     * THE payable total for a new payment on this rail — the only place it is computed.
     *
     * @return array{amount:int, surcharge_amount:?int} ready to merge into Payment::create()
     */
    public static function payableFor(Order $order, string $rail, ?int $base = null): array
    {
        $base ??= (int) $order->amount;
        $tenant = $order->tenant;
        $surcharge = $tenant ? self::on($tenant, $rail, $base) : 0;

        return ['amount' => $base + $surcharge, 'surcharge_amount' => $surcharge > 0 ? $surcharge : null];
    }

    /** What the price was before the surcharge — what a top-up credits and cashback is priced on. */
    public static function baseOf(Payment $payment): int
    {
        return max(0, (int) $payment->amount - (int) ($payment->surcharge_amount ?? 0));
    }

    /** «۲٪ مبلغ» / «خاموش» — the setting in one line, for a list row. */
    public static function describe(Tenant $tenant, string $rail): string
    {
        $config = self::for($tenant, $rail);
        $value = Jalali::digits(rtrim(rtrim(number_format($config['value'], 1), '0'), '.')).'٪';

        return match ($config['mode']) {
            self::PERCENT => $value.' مبلغ',
            default => 'خاموش',
        };
    }

    /** «۱٫۵» / «1.5» / «۲» → a float, or null for anything that is not a plain non-negative number. */
    public static function parsePercent(string $input): ?float
    {
        $normalised = str_replace(['٫', '،', ','], '.', Num::normalize(trim($input)));

        return preg_match('/^\d+(\.\d+)?$/', $normalised) === 1 ? (float) $normalised : null;
    }

    /**
     * The invoice's money lines: price, «کارمزد درگاه», total — or just the amount when there is none.
     *
     * @return list<string>
     */
    public static function invoiceLines(Payment $payment): array
    {
        $surcharge = (int) ($payment->surcharge_amount ?? 0);
        if ($surcharge <= 0) {
            return [Ui::field('💰', 'مبلغ', '<b>'.Ui::toman((int) $payment->amount).'</b>')];
        }

        return [
            Ui::field('🧾', 'مبلغ سفارش', Ui::toman(self::baseOf($payment))),
            Ui::field('🏦', 'کارمزد درگاه', Ui::toman($surcharge)),
            Ui::field('💰', 'مبلغ قابل پرداخت', '<b>'.Ui::toman((int) $payment->amount).'</b>'),
        ];
    }
}
