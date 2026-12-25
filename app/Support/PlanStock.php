<?php

namespace App\Support;

use App\Models\ManualConfig;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Support\Collection;

/**
 * Whether a plan has anything left to sell — and, until now, nothing asked.
 *
 * `plans.stock` has been in the schema since the catalogue was written. It is edited in the web
 * panel, decremented on every real sale under a row lock, and it raises two admin alerts:
 *
 *     «⛔️ اتمام موجودی — موجودی پلن «X» به پایان رسید. برای ادامه فروش، موجودی را افزایش دهید.»
 *
 * That sentence promises the shop that selling STOPS. It did not. The buy flow never read the
 * column, so a plan at zero stayed listed, kept issuing invoices, and `max(0, stock - 1)` held it at
 * zero while the eleventh customer paid for the tenth item. The seller's only clue was an alert that
 * told them to do something they had already done.
 *
 * So this is the reader that makes the promise true, and it is deliberately ONE function: a
 * sold-out test that lives in the buy list but not on the confirm step is a plan that cannot be
 * tapped and can still be bought from a stale message.
 *
 * ── Two kinds of «none left» ────────────────────────────────────────────────────────────────
 *
 * A normal plan counts down `stock`. A manual plan has no stock column at all — what it has is a
 * pool of pre-written configs, and it is sold out when the pool is empty. ProvisioningService
 * already alerts on both and calls them the same thing to the admin; they are the same thing here
 * too, so a seller does not have to learn which kind of «موجودی» their product has.
 *
 * `null` stock means unlimited and always has. That is the default for every plan ever created, so
 * enforcing the column changes nothing for a shop that never set one.
 */
final class PlanStock
{
    /** Unlimited, or a finite count of what is left. Null means «no ceiling». */
    public static function remaining(Plan $plan): ?int
    {
        if ($plan->is_manual) {
            // `sellable()`, not «unsold»: stock whose own expiry has passed is not stock. Counting it
            // would leave the plan looking available right up to the moment a customer pays for an
            // item the sale then refuses to hand over.
            return ManualConfig::where('plan_id', $plan->id)->sellable($plan)->count();
        }

        return $plan->stock === null ? null : max(0, (int) $plan->stock);
    }

    /** Is there nothing left to sell? False for every unlimited plan. */
    public static function soldOut(Plan $plan): bool
    {
        return self::remaining($plan) === 0;
    }

    /**
     * Does this plan track a finite quantity at all?
     *
     * Used to decide whether «موجودی» is worth SAYING. Printing «نامحدود» beside every plan in a
     * shop that has never used stock is noise, and noise on a buy screen costs sales.
     */
    public static function isLimited(Plan $plan): bool
    {
        return self::remaining($plan) !== null;
    }

    /** «🔥 فقط ۳ عدد مانده» shown to customers at all. Default on — it always has been. */
    public const SCARCITY_SWITCH = 'stock_scarcity';

    /** A sold-out product still listed (as «⛔️»). Default on — it always was. */
    public const SOLDOUT_SWITCH = 'stock_soldout_visible';

    /**
     * The mark a product's BUTTON wears: «🔥» when few are left, nothing otherwise.
     *
     * The count used to ride on the button as a whole sentence — «🔥 فقط ۱ عدد باقی مانده» — and a
     * button has the width of a phone: «۳۶ گیگ | ۳۴۹٬۰۰۰ تومان · 🔥 فقط ۱ عدد باقی مانده» cut the
     * product's own name off, however short the seller made it. The button keeps one glyph; the
     * sentence moves into the screen's text (note()).
     */
    public static function mark(Plan $plan, Tenant $tenant): string
    {
        return self::scarceShown($plan, $tenant) ? '🔥 ' : '';
    }

    /**
     * «🔥 ۳۶ گیگ: فقط ۱ عدد» — the line under the screen's title, or null. In a numbered list
     * (ProductShelf) the row is named by its number: the full name is already written above.
     */
    public static function note(Plan $plan, Tenant $tenant, string $number = ''): ?string
    {
        return self::scarceShown($plan, $tenant)
            ? '🔥 '.($number !== '' ? 'شمارهٔ '.rtrim($number, '. ') : $plan->name).': فقط '.Num::persian((string) self::remaining($plan)).' عدد'
            : null;
    }

    /**
     * Is a sold-out product listed at all in this bot?
     *
     * Read on the bot itself, not its catalogue's owner: how the shelf LOOKS is each bot's choice,
     * and these are the switches a reseller's own admin can reach — reading the parent's made the
     * reseller's buttons flip and nothing change.
     */
    public static function soldOutListed(Tenant $tenant): bool
    {
        return Switches::enabled($tenant, self::SOLDOUT_SWITCH);
    }

    /**
     * The plans a buy menu lists: all of them, or — with «نمایش ناموجودها» off — the ones in stock.
     *
     * Applied to the COLLECTION, before a screen asks whether it is empty or splits it into duration
     * tabs, so a shelf whose products are all sold out says «پلنی موجود نیست» instead of opening onto
     * a title and a back button, and no tab is drawn that holds nothing.
     */
    public static function listable(Collection $plans, Tenant $tenant): Collection
    {
        return self::soldOutListed($tenant) ? $plans : $plans->reject(fn (Plan $p) => self::soldOut($p))->values();
    }

    private static function scarceShown(Plan $plan, Tenant $tenant): bool
    {
        $left = self::remaining($plan);

        return $left !== null && $left > 0 && $left <= self::SCARCE
            && Switches::enabled($tenant, self::SCARCITY_SWITCH);
    }

    /** How the remaining count reads to a customer, or null when there is nothing worth saying. */
    public static function label(Plan $plan): ?string
    {
        $left = self::remaining($plan);

        return match (true) {
            $left === null => null,
            $left === 0 => '⛔️ ناموجود',
            // A number only when it is small enough to be a reason to hurry. «۴۰۰ عدد باقی مانده»
            // is not scarcity, it is a stock report the customer did not ask for.
            $left <= self::SCARCE => '🔥 فقط '.Num::persian((string) $left).' عدد باقی مانده',
            default => null,
        };
    }

    /** Below this many, the count is worth showing a customer. */
    public const SCARCE = 5;
}
