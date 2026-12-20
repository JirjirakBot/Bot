<?php

namespace App\Bot\Screens;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\DiscountReservation;
use App\Support\BotText;
use App\Support\CodeGuesses;
use App\Support\Jalali;
use App\Support\OfferCode;
use App\Support\OrderPricing;
use App\Support\PaymentKeyboard;
use App\Support\PromoCode;
use App\Support\ReferralGift;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Typing a discount code into an existing invoice.
 *
 * The customer's half of the discount feature — DiscountScreen is where a seller creates codes, this
 * is where somebody uses one. It lives beside service migration only because both edit an order in
 * flight; the split gives each its own file.
 *
 * ── Reserved on apply, released on remove ───────────────────────────────────────────────────
 *
 * A code capped at 100 uses is claimed the moment it is applied, not when the invoice is paid.
 * Counting at payment time would let several hundred people apply the same code and sit on unpaid
 * invoices, and every one of them would be entitled to the discount. `remove` gives the reservation
 * back, which is what makes it safe to try a code and change your mind.
 */
class DiscountEntryScreen extends BotScreen
{
    public function askCode(BotContext $context, int $orderId): void
    {
        $user = $context->user();
        $order = Order::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->whereKey($orderId)->where('status', 'pending')->first();
        if (! $order) {
            $context->bot->answerCallbackQuery(text: 'سفارش نامعتبر.', show_alert: true);

            return;
        }
        // The button is not drawn where codes cannot apply (PaymentKeyboard), but an invoice outlives
        // the switch that drew it: a reseller's codes switched off after the invoice was sent still
        // leaves an old «🎟 کد تخفیف» to tap. Say why now, rather than after the code is typed.
        if ($closed = DiscountCode::closedFor($context->tenant, $order, $user)) {
            $context->bot->answerCallbackQuery(text: $closed, show_alert: true);

            return;
        }

        $this->wizard->arm($user, "discount:{$orderId}");
        $context->bot->sendMessage(text: BotText::get($context->tenant, 'discount_prompt'), reply_markup: $this->stepKeyboard($user));
        $context->bot->answerCallbackQuery();
    }

    /**
     * The customer typing a code into their own invoice.
     *
     * Thin on purpose: the rules live in applyTo(), because they are also asked — silently, with no
     * prompt to retry into — of a code the customer's pocket held before any order existed.
     */
    public function apply(BotContext $context, BotUser $user, int $orderId, string $code): void
    {
        $order = Order::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->whereKey($orderId)->where('status', 'pending')->first();
        if (! $order) {
            $context->bot->sendMessage(text: 'سفارش نامعتبر است.', reply_markup: $this->backTo('menu:buy'));

            return;
        }

        if (OrderPricing::underReview($order)) {
            $context->bot->sendMessage(text: '❌ '.OrderPricing::UNDER_REVIEW, reply_markup: $this->backTo('menu:services', '📦 سرویس‌های من'));

            return;
        }

        // No code can apply to this order — «کد دیگری ارسال کنید» would only invite a second try at
        // the same wall. Back to the invoice, the step disarmed by the router that brought us here.
        if ($closed = DiscountCode::closedFor($context->tenant, $order, $user)) {
            $context->bot->sendMessage(
                text: "❌ {$closed}",
                reply_markup: PaymentKeyboard::forOrder($context->tenant, $order->id, (string) ($order->meta['payment_back'] ?? 'menu:main')),
            );

            return;
        }

        // A wrong code is a free guess at the shop's codes; see CodeGuesses.
        $source = OfferCode::source($context->tenant);
        if (CodeGuesses::blocked('discount', $source, $user)) {
            $context->bot->sendMessage(
                text: CodeGuesses::BLOCKED_TEXT,
                reply_markup: PaymentKeyboard::forOrder($context->tenant, $order->id, (string) ($order->meta['payment_back'] ?? 'menu:main')),
            );

            return;
        }
        if ($this->find($context->tenant, $code, live: false) === null) {
            CodeGuesses::miss('discount', $source, $user);
        }

        if ($error = $this->applyTo($context->tenant, $user, $order, $code)) {
            // The invoice closed under us — paid in another tap. «کد دیگری ارسال کنید» would arm a step
            // whose next answer can only get «سفارش نامعتبر است»; say it once and point at the services.
            if ($order->fresh()?->status !== 'pending') {
                $context->bot->sendMessage(text: "❌ {$error}", reply_markup: $this->backTo('menu:services', '📦 سرویس‌های من'));

                return;
            }
            $this->retry($context, $user, $orderId, $error);

            return;
        }

        $order->refresh();
        $base = (int) ($order->meta['base_amount'] ?? $order->amount);

        $context->bot->sendMessage(
            text: "✅ کد تخفیف با موفقیت اعمال شد.\n🎟 مبلغ تخفیف: ".number_format($base - (int) $order->amount)." تومان\n💰 مبلغ نهایی: ".number_format((int) $order->amount)." تومان\n\nروش پرداخت را انتخاب کنید:",
            reply_markup: PaymentKeyboard::forOrder($context->tenant, $order->id, (string) ($order->meta['payment_back'] ?? 'menu:main')),
        );
    }

    /**
     * Spend whatever offer this customer is carrying onto the invoice they have just been given.
     *
     * Called by every screen that mints a pending order a customer is about to pay for — the plan
     * checkout, a ready product, a custom build. It lived inside BuyScreen, which meant it ran on
     * exactly one of those three: somebody who followed a referral link, was told «هنگام خرید
     * خودکار اعمال می‌شود», and then bought a ready product watched the bot not do that. An offer
     * that applies on some of a shop's products is worse than one that applies on none, because
     * only the first kind makes the promise and then breaks it.
     *
     * The pocketed offer is the REFERRAL welcome code — kept until it is spent or expires, because
     * it has to survive a declined card and still be there on the retry.
     *
     * An order that already carries a code is left alone: a customer who typed a better one
     * themselves has out-chosen the shop, and replacing it would be the bot arguing with somebody
     * about their own invoice.
     */
    public function spendPendingOffer(Tenant $tenant, BotUser $user, Order $order): void
    {
        if ($order->discount_code) {
            return;
        }

        $this->spendReferralOffer($tenant, $user, $order);
    }

    /**
     * The welcome code an invited customer was given when they followed the referral link.
     *
     * The slot held on any older, abandoned invoice is released first: `per_user_limit = 1` means a
     * reservation left behind by an invoice that was never paid would refuse the code here — on the
     * retry, which is the one attempt that most needs it. See ReferralGift::reclaim().
     */
    private function spendReferralOffer(Tenant $tenant, BotUser $user, Order $order): void
    {
        $code = ReferralGift::pocket($user);

        if ($code === null) {
            return;
        }

        // Gone, or out of time: empty the pocket rather than re-attempting it on every invoice this
        // customer ever opens.
        $row = ReferralGift::codeOf($tenant, $code);
        if (! $row || ! $row->is_active || ($row->expires_at !== null && $row->expires_at->isPast())) {
            ReferralGift::emptyPocket($user);

            return;
        }

        // Already a customer, and so no longer eligible — the minted code carries
        // `first_purchase_only` and the engine would refuse it below.
        //
        // Checked BEFORE reclaim(), and that order matters: reclaiming takes the code off the
        // buyer's other unpaid invoices, so doing it first and then being refused would strip a
        // discount they were legitimately holding on an older invoice and put it nowhere. That is
        // reachable — a customer can complete a purchase that never carried this code (paid from
        // their wallet on a different plan, say), which leaves the pocket full and the prior sale
        // on the books.
        if (ReferralGift::hasPriorSale($user)) {
            ReferralGift::emptyPocket($user);

            return;
        }

        ReferralGift::reclaim($user, $code, $order->id);

        $this->autoApply($tenant, $user->fresh() ?? $user, $order, $code);
    }

    /**
     * Apply a code the customer's pocket held, saying nothing if it will not stick.
     *
     * The offer was made at `/start`, possibly days before this invoice, and the shop may have
     * retired or exhausted the code since. A silent skip is right for the same reason the typed path
     * is loud: a code somebody just typed is a question that deserves an answer, while this one is a
     * promise the shop made and either keeps or quietly does not.
     */
    public function autoApply(Tenant $tenant, BotUser $user, Order $order, string $code): bool
    {
        return $this->applyTo($tenant, $user, $order, $code) === null;
    }

    /**
     * A code the customer typed somewhere that is not a chat — the mini app's checkout sheet.
     *
     * The guards of apply() in the order apply() asks them, with the refusal handed back as a sentence
     * instead of sent as a message: a receipt under review, an order no code can apply to, the pause
     * after too many wrong guesses (a wrong code here is the same free guess at the shop's codes), and
     * then applyTo() — the one definition of «may this code be used on this order».
     *
     * @return string|null the reason it was refused, or null once the order carries the discount
     */
    public function applyTyped(Tenant $tenant, BotUser $user, Order $order, string $code): ?string
    {
        if ($order->status !== 'pending') {
            return 'این فاکتور دیگر باز نیست؛ کد تخفیف روی آن اعمال نشد.';
        }
        if (OrderPricing::underReview($order)) {
            return OrderPricing::UNDER_REVIEW;
        }
        if ($closed = DiscountCode::closedFor($tenant, $order, $user)) {
            return $closed;
        }

        $source = OfferCode::source($tenant);
        if (CodeGuesses::blocked('discount', $source, $user)) {
            return CodeGuesses::BLOCKED_TEXT;
        }
        if ($this->find($tenant, $code, live: false) === null) {
            CodeGuesses::miss('discount', $source, $user);
        }

        return $this->applyTo($tenant, $user, $order, $code);
    }

    /**
     * Take the code off a pending order and give its reservation back — remove() without the chat.
     *
     * @return string|null the reason nothing was removed, or null once the order is back at its base price
     */
    public function removeFrom(Order $order): ?string
    {
        if ($order->status !== 'pending' || ! $order->discount_code) {
            return 'کد تخفیفی روی این سفارش نیست.';
        }
        if (OrderPricing::underReview($order)) {
            return OrderPricing::UNDER_REVIEW;
        }

        DiscountReservation::release($order);

        $meta = $order->meta ?? [];
        $base = (int) ($meta['base_amount'] ?? $order->amount);
        unset($meta['discount_id']);
        $order->update(['amount' => max(0, $base), 'discount_code' => null, 'meta' => $meta]);
        OrderPricing::retirePendingPayments($order);
        $order->refresh();

        return null;
    }

    /**
     * Every rule that decides whether this code may be used on this order, and the write if it may.
     *
     * Extracted verbatim from apply() so «may this code be used here» has one definition. Two copies
     * is how a discount ends up allowed on the path nobody was looking at.
     *
     * @return string|null the reason it was refused, or null once the order carries the discount
     */
    private function applyTo(Tenant $tenant, BotUser $user, Order $order, string $code): ?string
    {
        // Before the lookup: no code applies here at all (a wallet top-up, a reseller with codes
        // switched off), so «نامعتبر است» about a perfectly good code would send the customer
        // hunting for a typo. scopeRefusal() below asks the same again, for the charge-time path.
        if ($closed = DiscountCode::closedFor($tenant, $order, $user)) {
            return $closed;
        }
        // Either the shop's own codes or — inside a reseller's bot — the OWNER's, because a reseller
        // sells the owner's catalogue and the owner's campaign codes have to work there too. The
        // reseller's own codes are found by the same query and cost the reseller their own margin,
        // which is what makes it safe to let them create codes at all.
        $discount = $this->find($tenant, $code, live: true);

        if (! $discount) {
            // A real code that simply has not opened yet says when it does — «نامعتبر» would send the
            // customer hunting for a typo in a code they copied correctly from the shop's own post.
            $later = $this->find($tenant, $code, live: false);
            if ($later?->is_active && $later->starts_at?->isFuture()) {
                return 'این کد تخفیف از '.Jalali::dateTime($later->starts_at).' فعال می‌شود.';
            }

            return 'کد تخفیف نامعتبر است یا منقضی شده است.';
        }
        // The code as the SHOP wrote it, whatever the customer typed: «off20», «۱۴۰۴», a pasted
        // direction mark — the invoice, the receipt and the reports all read this column.
        $code = (string) $discount->code;
        // Scope: product, server, order type, customer group — one definition on the model, because
        // OrderPricing asks the same four questions again at the moment the invoice is charged.
        if ($refusal = $discount->scopeRefusal($order, $user)) {
            return $refusal;
        }
        if ($discount->min_amount && (int) ($order->meta['base_amount'] ?? $order->amount) < (int) $discount->min_amount) {
            return 'حداقل مبلغ خرید برای این کد '.number_format($discount->min_amount).' تومان است.';
        }
        if ($discount->first_purchase_only) {
            // A prior SALE disqualifies them — not a free trial. That is type=new, status=paid,
            // amount=0, so the old check treated a trial as "you have already bought from us" and
            // permanently burnt the customer's first-purchase eligibility without them ever having
            // paid anything.
            $hasPrior = Order::where('bot_user_id', $user->id)->where('type', 'new')->sales()->exists();
            if ($hasPrior) {
                return 'این کد فقط برای اولین خرید قابل استفاده است.';
            }
        }

        $reserved = $this->reserve($discount, $user, $order);

        if ($reserved === 'max_uses') {
            return 'ظرفیت استفاده از این کد تخفیف تکمیل شده است.';
        }
        if ($reserved === 'per_user') {
            return 'شما به سقف مجاز استفاده از این کد رسیده‌اید.';
        }
        if ($reserved === 'closed') {
            return 'این فاکتور دیگر باز نیست؛ کد تخفیف روی آن اعمال نشد.';
        }

        // Always discount off the ORIGINAL price, never the already-discounted amount,
        // so a code cannot be stacked/re-applied to drive the total toward zero.
        // Applying a different code simply replaces the previous one.
        $base = (int) ($order->meta['base_amount'] ?? $order->amount);

        // The arithmetic itself lives in OrderPricing, which is also what re-applies this code every
        // time the buyer changes their bundle. Computing it here a second time is how the two paths
        // drifted before, and it is what would have let the shop's discount ceiling hold on one of
        // them and not the other.
        $newAmount = max(0, $base - OrderPricing::discountOff($order, $discount, $base, $order->meta ?? []));
        $order->update([
            'amount' => $newAmount,
            'discount_code' => $code,
            'meta' => array_merge($order->meta ?? [], ['base_amount' => $base, 'discount_id' => $discount->id]),
        ]);
        OrderPricing::retirePendingPayments($order);

        return null;
    }

    /**
     * The code a customer typed, among this shop's codes (and, in a reseller's bot, the owner's).
     *
     * As typed first — a code stored before codes were canonicalised keeps working exactly as it
     * did — then canonical (PromoCode), the form every code is written in now: a Persian keyboard
     * types «۲۰» for «20», a copied code often carries an invisible direction mark, and lower case is
     * the same code. None of them equalled the stored code, so a real code was answered «نامعتبر».
     * The bot's own codes win over the owner's when both use the same word.
     *
     * `$live` false finds a code whatever its state — to tell a code that has not opened yet from a typo.
     */
    private function find(Tenant $tenant, string $typed, bool $live): ?DiscountCode
    {
        $lookup = function (string $code) use ($tenant, $live): ?DiscountCode {
            return DiscountCode::whereIn('tenant_id', array_unique([OfferCode::source($tenant)->id, $tenant->id]))
                ->where('code', $code)
                ->when($live, fn ($q) => $q->where('is_active', true)
                    ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                    ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now())))
                ->orderByRaw('tenant_id = ? desc', [$tenant->id])
                ->liveFirst()
                ->first();
        };

        $typed = trim($typed);
        $found = $typed !== '' ? $lookup($typed) : null;
        $canonical = PromoCode::canonical($typed);

        return $found ?? ($canonical !== null && $canonical !== $typed ? $lookup($canonical) : null);
    }

    /**
     * Reserve a redemption slot ATOMICALLY at apply-time — not at payment. The old code checked
     * max_uses/per_user_limit against counters that were only written on payment (recordDiscount),
     * so a buyer could stage N orders, apply a one-use code to each (every check saw
     * used_count = 0), then pay them all → unlimited redemptions, and a fixed code ≥ price made
     * each order free. The slot is taken up-front under a row lock.
     *
     * @return 'ok'|'per_user'|'max_uses'|'closed'
     */
    private function reserve(DiscountCode $discount, BotUser $user, Order $order): string
    {
        return DB::transaction(function () use ($discount, $user, $order) {
            // Serialize swaps on this invoice: two workers applying different codes used to
            // each insert then delete the other, leaving the discounted price and no slot.
            //
            // …and re-read its status under that lock. The caller found it pending BEFORE the code was
            // looked up; a pay tap (or the hybrid settlement) in another worker can complete it in
            // between, and a slot reserved then — with `amount` rewritten after it — took a use off
            // the code and rewrote the price of a sale that had already been paid in full.
            $current = Order::whereKey($order->id)->lockForUpdate()->first();
            if (! $current || $current->status !== 'pending') {
                return 'closed';
            }

            $locked = DiscountCode::whereKey($discount->id)->lockForUpdate()->first();

            // Re-applying the same code to the same order is idempotent (slot already held).
            $held = DB::table('discount_code_redemptions')
                ->where('discount_code_id', $locked->id)->where('order_id', $order->id)->exists();
            if ($held) {
                return 'ok';
            }

            $userUses = DB::table('discount_code_redemptions')
                ->where('discount_code_id', $locked->id)->where('bot_user_id', $user->id)->count();
            if (($locked->first_purchase_only && $userUses >= 1)
                || ($locked->per_user_limit && $userUses >= (int) $locked->per_user_limit)) {
                return 'per_user';
            }
            if ($locked->max_uses && (int) $locked->used_count >= (int) $locked->max_uses) {
                return 'max_uses';
            }

            try {
                DB::table('discount_code_redemptions')->insert([
                    'discount_code_id' => $locked->id,
                    'bot_user_id' => $user->id,
                    'order_id' => $order->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                return 'ok'; // a concurrent apply on this order already reserved it
            }
            $locked->increment('used_count');

            // Swapped code on this order → give back the previously-held slot, but only now that
            // the NEW one is secured. Freeing it first (as this used to) meant a rejected new code
            // — full, or over the per-user limit — left the buyer holding no reservation at all
            // while the order kept the old code and its discounted price.
            DB::table('discount_code_redemptions')
                ->where('order_id', $order->id)
                ->where('discount_code_id', '!=', $locked->id)
                ->get(['id', 'discount_code_id'])
                ->groupBy('discount_code_id')
                ->each(function ($group, $prevId) {
                    $freed = DB::table('discount_code_redemptions')->whereIn('id', $group->pluck('id'))->delete();
                    if ($freed > 0) {
                        DiscountCode::whereKey($prevId)->where('used_count', '>=', $freed)->decrement('used_count', $freed);
                    }
                });

            return 'ok';
        });
    }

    /**
     * Take an applied code back off a pending order («❌ حذف تخفیف»).
     *
     * A slot is RESERVED at apply-time, so removing the code has to hand that slot back — both to
     * the buyer's per-user allowance and to the code's global cap — otherwise trying a code and
     * changing your mind silently burned it. `base_amount` is the pre-discount price stamped by
     * applyDiscount(), which is what the total returns to.
     */
    public function remove(BotContext $context, int $orderId): void
    {
        $user = $context->user();
        $order = Order::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)
            ->whereKey($orderId)->where('status', 'pending')->first();

        if (! $order || ! $order->discount_code) {
            $context->bot->answerCallbackQuery(text: 'کد تخفیفی روی این سفارش نیست.', show_alert: true);

            return;
        }
        if ($refusal = $this->removeFrom($order)) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'کد تخفیف حذف شد.');
        BotHandlers::renderPaymentScreenFor($context->bot, $context->tenant, $order);
    }

    private function retry(BotContext $context, BotUser $user, int $orderId, string $message): void
    {
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => "discount:{$orderId}"])]);
        $context->bot->sendMessage(
            text: "❌ {$message}\nلطفاً کد دیگری ارسال کنید:",
            reply_markup: $this->cancelRow(false),
        );
    }
}
