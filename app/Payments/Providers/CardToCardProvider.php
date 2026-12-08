<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\Data\InvoiceData;
use App\Payments\Data\PaymentResult;
use App\Services\PayableAmount;
use App\Support\BankCards;
use App\Support\BotText;
use RuntimeException;

/**
 * Card-to-card + receipt. The invoice shows the seller's card and an EXACT payable
 * amount — the price plus a small unique offset — because a bank deposit notification carries no
 * order number, so the amount is what ties the money to the order. The customer uploads a receipt,
 * then approval (manual today, matcher-assisted next) confirms.
 */
class CardToCardProvider implements PaymentProvider
{
    public function rail(): string
    {
        return 'card';
    }

    public function createInvoice(Payment $payment): InvoiceData
    {
        // Rotate across the seller's ACTIVE cards (spreads volume / avoids per-card limits), and rotate
        // only across the ones THIS buyer's user-group is meant to pay into — a wholesale group can
        // have an account of its own. BankCards also carries the legacy single-card migration, which
        // this site used to miss by reading payment_config directly.
        // …and, among those, only the ones kept for what is being paid for («🏪 بخش»): a shop that
        // sells several kinds of product can collect each in an account of its own.
        // …and before that, the cards kept for the panel the money is for («🖥 پنل»): partners who
        // each run a server collect each in their own account.
        $picked = BankCards::pickFor($payment->tenant, $payment->order?->botUser, BankCards::sectionOf($payment->order), BankCards::panelOf($payment->order));
        if ($picked === null) {
            // No card to show — none added, or every one paused by the seller. This used to print
            // «0000-0000-0000-0000» on the invoice and let a customer pay into nothing. The keyboard
            // and BuyScreen::pay already refuse the rail in that state (PaymentKeyboard::railReady);
            // this is only reached by a card paused in the instant between that check and here, and
            // the caller turns the exception into «خطا در ایجاد پرداخت».
            //
            // The row is closed first. Both callers create it BEFORE asking for the invoice, and the bot
            // also points the customer's `awaiting_payment` at it — so a pending card payment that
            // never showed a card was left open to take the next photo the customer sent as its
            // receipt (and the six-hour unprompted fallback would find it too), putting a payment
            // nobody was ever asked to make into the approval queue.
            $payment->update([
                'status' => 'failed',
                'payload' => array_merge($payment->payload ?? [], ['failure' => 'no_active_card']),
            ]);

            throw new RuntimeException('Card-to-card invoice requested but the shop has no active card.');
        }
        $card = (string) $picked['number'];
        $holder = $picked['holder'] ?? 'صاحب حساب';

        // Remember WHICH card we showed this buyer, so the admin receipt can show the exact
        // destination card they were told to deposit to.
        $payment->update(['payload' => array_merge($payment->payload ?? [], ['card_number' => $card, 'card_holder' => $holder])]);

        // Opt-in per shop (`card_exact_amount`), because it changes what the customer is asked to
        // pay. Off, this behaves exactly as it always did.
        if (! $payment->tenant->switch('card_exact_amount', false)) {
            return new InvoiceData(
                amount: (int) $payment->amount,
                currency: $payment->currency,
                instructions: self::instructions($payment->tenant, 'card_invoice', number_format((int) $payment->amount), $card, $holder, false),
                copyValue: $card,
                copyLabel: '📋 کپی شماره کارت',
            );
        }

        // The payable amount carries a small per-invoice offset, unique among everything this shop
        // is currently waiting on. A bank statement line has no order number in it, so the amount is
        // what identifies the order — 250,347 belongs to exactly one invoice where 250,000 could
        // belong to any of a dozen. It speeds up manual review.
        $payable = app(PayableAmount::class)->allocate($payment);
        $exact = number_format($payable);

        // The copied figure is in RIAL. «کپی مبلغ دقیق» used to copy the Toman figure, and a bank app
        // asks for Rial — so a customer pasted 250,347 where 2,503,470 was owed and paid a tenth:
        // «همونو کپی میکنن توی اپلیکیشن بانک چون تومانه و بانک ریال به اشتباه کم واریز میکنن».
        // The copy exists to be pasted into the bank, so it carries the bank's unit, and the button
        // and the invoice both name the unit so nobody has to guess. {amount} stays Toman: it sits
        // in front of the word «تومان» in every text a seller has already written.
        $rial = $payment->currency === 'IRT' ? $payable * 10 : null;
        $instructions = self::instructions($payment->tenant, 'card_invoice_exact', $exact, $card, $holder, true, $rial);
        if ($rial !== null && ! str_contains($instructions, number_format($rial))) {
            // A seller's own wording from before {amount_rial} existed still gets the figure.
            $instructions .= "\n\n🏦 به ریال (برای اپ بانک): ".number_format($rial).' ریال';
        }

        return new InvoiceData(
            amount: $payable,
            currency: $payment->currency,
            // The exactness is stated twice on purpose. A customer who rounds to 250,000 has made
            // their own payment unmatchable, and the fix costs them a support conversation.
            // The seller's wording («📝 متن‌های ربات» ← کارت‌به‌کارت با مبلغ دقیق); the default is
            // the text this line used to hard-code.
            instructions: $instructions,
            copyValue: (string) ($rial ?? $payable),
            copyLabel: $rial !== null ? '📋 کپی مبلغ دقیق به ریال: '.number_format($rial) : '📋 کپی مبلغ دقیق',
            // And the card number too. With «مبلغ دقیق» off, the card is the only thing to copy and
            // it got the button; on, the amount took it and the sixteen digits went back to being
            // typed by hand — «برای مبلغ دقیق کپی شماره کارت نمیاد». Both values are mandatory and
            // both are unforgiving, so the invoice offers both.
            copies: ['💳 کپی شماره کارت' => $card],
        );
    }

    /**
     * The card-to-card instructions in the SHOP's words — «📝 متن‌های ربات».
     *
     * One renderer for the bot's invoice and the mini app's top-up sheet, which both read
     * InvoiceData::$instructions, so the two can never say different things. `exact_note` goes in
     * FIRST so a seller who writes {amount} inside the warning gets the figure there too. The copy
     * buttons are not in the text at all (InvoiceData::$copyValue / $copies), so a rewording can
     * never cost the customer the button that copies the card.
     */
    private static function instructions(Tenant $tenant, string $key, string $amount, string $card, string $holder, bool $exact, ?int $rial = null): string
    {
        return rtrim(BotText::get($tenant, $key, [
            'exact_note' => $exact ? BotText::get($tenant, 'card_exact_note') : '',
            'amount' => $amount,
            // An alias: sellers copying wording from other bots write {price_toman}, and an unknown
            // placeholder would reach the customer as literal braces.
            'price_toman' => $amount,
            'amount_rial' => $rial !== null ? number_format($rial) : $amount,
            'card' => $card,
            'holder' => $holder,
        ]));
    }

    public function verify(Payment $payment): PaymentResult
    {
        // Confirmed out-of-band once the uploaded receipt is approved.
        return new PaymentResult(status: $payment->status);
    }

    public function handleCallback(array $payload): PaymentResult
    {
        return new PaymentResult(status: 'pending');
    }
}
