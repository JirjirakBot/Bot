<?php

namespace App\Support;

use App\Bot\Kernel\Guards;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Providers\AbanGatewayProvider;
use App\Payments\Providers\CubeCryptoProvider;
use App\Payments\Providers\CubePayProvider;
use App\Payments\Providers\HooshPayProvider;
use App\Payments\Providers\IranPayProvider;
use App\Payments\Providers\TonPaysProvider;
use App\Payments\Providers\VarizaProvider;
use App\Services\ExchangeRate;
use App\Services\PaymentCashbackService;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The payment rails offered for one order — every way a customer can pay, and nothing they cannot.
 *
 * Extracted for the same reason ServiceKeyboard was, and it sits beside it deliberately: this is one
 * keyboard that several unrelated screens all have to end with. The plan checkout draws it, so does
 * the manual-sale checkout, all three service top-ups, the custom-service builder and the wallet
 * top-up — and while it lived as a `protected static` on the handler layer, none of those screens
 * could leave BotHandlers without taking payments with them. It was the single reason manualBuy
 * stayed behind when manual sales migrated.
 *
 * Nothing about it needed the bot. Given a tenant and an order it reads switches, the payment config,
 * the buyer's hidden rails, their reseller credit and the cashback preview, and returns buttons. The
 * only handler-layer call it had was `source()`, for a reseller sub-bot reading its parent's
 * catalogue switches — which is OfferCode::source(), where that rule already lives.
 */
final class PaymentKeyboard
{
    /**
     * Every rail this class can draw, in the order it has always drawn them.
     *
     * The default is not arbitrary: cheapest-for-the-shop first (credit, wallet), then the rail most
     * Iranian customers actually use (card), then the online ones. A shop that sells mostly through a
     * gateway wants the opposite, which is what the setting is for.
     *
     * @var list<string>
     */
    public const RAILS = ['rcredit', 'wallet', 'card', 'gateway', 'customgw', 'crypto', 'nowpay', 'plisio', 'hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto', 'offlinecrypto', 'stars'];

    /**
     * The rails that only appear once a customer has earned them — and that «پنهان‌کردن درگاه‌ها»
     * hides for one person.
     *
     * A list rather than names typed out at each call site, because that is what it was and it had
     * been wrong for two releases: UserAdminScreen named three of them — gateway, customgw, crypto —
     * so an admin who hid the online rails from a suspicious customer left NowPayments sitting
     * there, the same money one button lower. Every rail added since would have repeated it, which
     * is what this constant is for.
     *
     * @var list<string>
     */
    public const ONLINE_RAILS = ['gateway', 'customgw', 'crypto', 'nowpay', 'plisio', 'hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto'];

    /** «🧩 پرداخت ترکیبی» on/off — a shop switch, default ON (how it has always behaved). */
    public const HYBRID_SWITCH = 'hybrid_pay';

    /** Where the rails that may pay a hybrid shortfall are kept, in branding. Empty = every rail. */
    public const HYBRID_RAILS_KEY = 'hybrid_rails';

    /**
     * The rails a shortfall can be paid on: money coming IN, so never the wallet or reseller credit
     * (forOrder() withholds both from every top-up).
     *
     * @return list<string>
     */
    public static function hybridCandidates(): array
    {
        return array_values(array_diff(self::RAILS, ['wallet', 'rcredit']));
    }

    /**
     * The rails the shop restricted the shortfall to — empty means «no restriction». Unknown keys are
     * dropped (this is read from tenant data), and a list naming every candidate is the same as none.
     *
     * @return list<string>
     */
    public static function hybridRails(Tenant $tenant): array
    {
        $saved = $tenant->branding[self::HYBRID_RAILS_KEY] ?? [];
        $saved = is_array($saved) ? array_values(array_intersect(self::hybridCandidates(), $saved)) : [];

        return count($saved) === count(self::hybridCandidates()) ? [] : $saved;
    }

    /**
     * May THIS order be paid on THIS rail? Always yes for an ordinary order; for the top-up a
     * «پرداخت ترکیبی» raised, only the rails the shop allowed for the difference.
     *
     * Asked by the keyboard AND by BuyScreen::pay() (and the card receipt), because a hybrid invoice
     * outlives the setting: an old button for a rail the shop has since taken off the list must not
     * take the money.
     */
    public static function hybridAllows(Tenant $tenant, ?Order $order, string $rail): bool
    {
        if (! $order || ! ($order->meta['hybrid'] ?? false)) {
            return true;
        }
        $list = self::hybridRails($tenant);

        return $list === [] || in_array($rail, $list, true);
    }

    /** Is there at least one rail this buyer can pay a shortfall on, under a list the shop narrowed? */
    public static function hybridAvailable(Tenant $tenant, ?BotUser $buyer, ?Order $invoice = null): bool
    {
        $allowed = self::hybridRails($tenant);
        // No restriction: the shop's every rail applies, as it always has — a shop with none ready
        // is told so by the invoice keyboard itself. Only a list the shop NARROWED can leave nothing.
        if ($allowed === []) {
            return true;
        }
        foreach (self::hybridCandidates() as $rail) {
            if (! in_array($rail, $allowed, true)
                || ! self::railReady($tenant, $rail)
                || ($rail === 'card' && $invoice !== null && ! self::cardReady($tenant, $invoice))
                || ! Switches::enabled($tenant, 'payment_'.$rail)
                || ! self::allowsRailFor($tenant, $buyer, $rail)) {
                continue;
            }

            return true;
        }

        return false;
    }

    /** What each rail is called on the reorder screen. */
    public const RAIL_LABELS = [
        'rcredit' => '🤝 اعتبار نمایندگی',
        'wallet' => '👛 کیف پول',
        'card' => '💳 کارت‌به‌کارت',
        'gateway' => '🏦 درگاه پرداخت',
        'customgw' => '🏧 درگاه سفارشی',
        'crypto' => '🪙 ارز دیجیتال (Cryptomus)',
        'nowpay' => '🪙 ارز دیجیتال (NowPayments)',
        'plisio' => '🪙 ارز دیجیتال (Plisio)',
        'hooshpay' => '🏦 درگاه هوش‌پی',
        'tonpays' => '🏦 درگاه تون‌پی',
        'variza' => '🏦 درگاه واریزا',
        'cubepay' => '🏦 درگاه کیوب‌پی',
        'iranpay' => '🏦 درگاه ایران‌پی',
        'abangateway' => '🏦 درگاه آبان‌گیت‌وی',
        'cubecrypto' => '🪙 ارز دیجیتال (کیوب‌پی)',
        'offlinecrypto' => '💎 ارز دیجیتال (واریز دستی)',
        'stars' => '⭐ استارز تلگرام',
    ];

    /**
     * The shop's rail order — its own choice first, then anything it never mentioned.
     *
     * Appending the remainder is what makes this safe to add rails to: a shop that saved an order
     * before Stars existed still gets Stars, at the end, rather than losing it because it is absent
     * from a list saved last year. Unknown keys are dropped for the same reason the toggle allow-list
     * exists — this is read from tenant data and used to emit buttons.
     *
     * @return list<string>
     */
    public static function railOrder(Tenant $tenant): array
    {
        $chosen = $tenant->branding['rail_order'] ?? [];
        $chosen = is_array($chosen) ? array_values(array_intersect($chosen, self::RAILS)) : [];

        return array_values(array_unique([...$chosen, ...self::RAILS]));
    }

    /**
     * May THIS buyer be offered this rail at all — the two per-person gates, in one place.
     *
     * Extracted because forOrder() drew the buttons with these and BuyScreen::pay() took the money
     * without them: `pay()` re-checked only the shop's own `payment_<rail>` switch, so an admin who
     * used «پنهان‌کردن درگاه‌ها» on a suspicious customer hid nothing they could not still tap from
     * an invoice already on their screen for a still-pending order. MiniAppController re-applies
     * both gates on its surface and says why in as many words — «a rule enforced on one surface
     * only is not a rule» — and the bot's own point of sale was the surface that did not.
     *
     * The hide list is per-rail and applies to every rail; the membership gates apply only to the
     * online ones, exactly as the keyboard draws them.
     *
     * The third gate is trust: a shop may keep card-to-card and its personal gateways for customers
     * it has marked «⭐ قابل اعتماد» (see TrustedCustomers). Asked here for the same reason as the
     * other two — the invoice on somebody's phone outlives the day the shop tightened the rule.
     */
    public static function allowsRailFor(Tenant $tenant, ?BotUser $buyer, string $rail): bool
    {
        if (! self::shownTo($buyer, $rail)) {
            return false;
        }
        if (! TrustedCustomers::allows($tenant, $buyer, $rail)) {
            return false;
        }

        return ! in_array($rail, self::ONLINE_RAILS, true) || self::onlineAllowedFor($tenant, $buyer);
    }

    /**
     * May this customer file a card-to-card receipt against this payment?
     *
     * The invoice outlives the rule: a card invoice opened while the card was open to everybody can
     * still be sitting in the chat after the shop kept card-to-card for trusted customers (or hid it
     * from this person). pay() already refuses a NEW invoice; without this a receipt for the old one
     * went straight into the approval queue, bot or mini app — the very transfer the shop just said
     * it does not want from this customer.
     *
     * A payment that already carries a receipt is past this point: it is under review, and a rule
     * changed afterwards must not strand it — the admin decides it as before.
     */
    public static function acceptsReceiptFor(Tenant $tenant, ?BotUser $buyer, Payment $payment): bool
    {
        if ($payment->rail !== 'card' || trim((string) $payment->receipt_path) !== '') {
            return true;
        }

        return self::allowsRailFor($tenant, $buyer, 'card')
            && self::hybridAllows($tenant, $payment->order, 'card')
            && ($payment->order === null || RailLimits::refusal($tenant, $buyer, 'card', (int) $payment->order->amount) === null);
    }

    /** What the customer is told when acceptsReceiptFor() says no — the amount range, or the general refusal. */
    public static function receiptRefusal(Tenant $tenant, ?BotUser $buyer, Payment $payment): string
    {
        $why = $payment->order ? RailLimits::refusal($tenant, $buyer, 'card', (int) $payment->order->amount) : null;
        if ($why === null || ! self::allowsRailFor($tenant, $buyer, 'card')) {
            return self::RECEIPT_REFUSED;
        }

        return '⛔ '.$why."\n\nاگر مبلغ را واریز کرده‌اید، با پشتیبانی تماس بگیرید تا بررسی شود.";
    }

    /** What the customer is told when acceptsReceiptFor() says no. */
    public const RECEIPT_REFUSED = "⛔ کارت‌به‌کارت در حال حاضر برای حساب شما فعال نیست و این رسید ثبت نشد.\n\n"
        .'اگر مبلغ را واریز کرده‌اید، با پشتیبانی تماس بگیرید تا بررسی شود؛ در غیر این صورت سفارش را با روش دیگری پرداخت کنید.';

    /** The per-user hide list («پنهان‌کردن درگاه‌ها»), which applies to every rail. */
    private static function shownTo(?BotUser $buyer, string $rail): bool
    {
        $hidden = $buyer?->meta['hidden_rails'] ?? [];

        return ! in_array($rail, is_array($hidden) ? $hidden : [], true);
    }

    /**
     * The membership gates on the ONLINE rails: N successful payments, and an account old enough.
     *
     * Both guard against fresh throwaway accounts abusing gateways, so they are asked together —
     * `gateway_after_n` alone let a day-old account through the moment it paid once by card.
     */
    private static function onlineAllowedFor(Tenant $tenant, ?BotUser $buyer): bool
    {
        $paidCount = TrustedCustomers::paidCount($buyer);
        $memberDays = $buyer?->created_at ? $buyer->created_at->diffInDays(now()) : 0;

        return $paidCount >= (int) ($tenant->branding['gateway_after_n'] ?? 0)
            && $memberDays >= (int) ($tenant->branding['gateway_after_days'] ?? 0);
    }

    /**
     * Does this shop have the credentials a rail needs, so tapping it can actually take money?
     *
     * The keyboard already hides an unconfigured rail. BuyScreen::pay() has to ask the same
     * question, because a button from yesterday's invoice stays tappable after the seller clears
     * the key — and without this check that tap used to throw a generic «خطا در ایجاد پرداخت»
     * instead of saying the rail is gone.
     *
     * Wallet and reseller credit need no key here; card-to-card needs an ACTIVE card (see below).
     * `$gateway` is the custom-gateway id on a stale `paycg:` tap.
     */
    public static function railReady(Tenant $tenant, string $rail, ?int $gateway = null, ?BotUser $buyer = null): bool
    {
        // A rail this server cannot reach is not offered (the shop's last way to be paid excepted) —
        // the keyboard, the stale-button check, the top-up hand-off and the mini app all ask here.
        // Payments already created never come through this predicate.
        return ! GatewayHealth::hides($tenant, $rail, $buyer) && self::credentialsReady($tenant, $rail, $gateway)
            // …nor one with no rate to price a dollar invoice by.
            && app(ExchangeRate::class)->sells($tenant, $rail)
            && self::sandboxShows($tenant, $rail, $buyer);
    }

    /**
     * NowPayments' Sandbox takes play money. Left on after a test, it handed every customer a free service; now only the
     * shop's own admins are offered the rail while it is on.
     */
    public static function sandboxShows(Tenant $tenant, string $rail, ?BotUser $buyer): bool
    {
        return $rail !== 'nowpay' || empty($tenant->payment_config['nowpay']['sandbox'])
            || ($buyer !== null && app(Guards::class)->isAdmin($tenant, (int) $buyer->telegram_id));
    }

    /**
     * Has the shop a card THIS order may be paid into? railReady() asks whether it has any; a card kept
     * for another section («🏪 بخش») is not one for this sale.
     */
    public static function cardReady(Tenant $tenant, ?Order $order): bool
    {
        return BankCards::forOrder($tenant, $order) !== [];
    }

    private static function credentialsReady(Tenant $tenant, string $rail, ?int $gateway = null): bool
    {
        $config = $tenant->payment_config ?? [];
        $crypto = $config['crypto'] ?? [];
        $custom = $gateway !== null ? CustomGateways::find($tenant, $gateway) : null;

        return match ($rail) {
            'wallet', 'rcredit' => true,
            // A card the customer can actually be shown. With none — never added, or every one
            // paused by the seller for the day — the invoice used to print «0000-0000-0000-0000».
            // Asked here so the keyboard does not draw the rail and BuyScreen::pay refuses a stale
            // `pay:{id}:card` button. Receipts for invoices ALREADY issued are not gated by this:
            // acceptsReceiptFor() asks only the per-person rule, and the card sits in the payload.
            'card' => BankCards::active($tenant) !== [],
            'gateway' => trim((string) ($config['gateway']['merchant_id'] ?? $config['gateway']['zarinpal_merchant_id'] ?? '')) !== '',
            'customgw' => $gateway !== null
                ? $custom !== null && trim((string) ($custom['pay_url'] ?? '')) !== ''
                : CustomGateways::enabled($tenant) !== [],
            'crypto' => trim((string) ($crypto['cryptomus_merchant_id'] ?? '')) !== ''
                && trim((string) ($crypto['cryptomus_api_key'] ?? '')) !== '',
            // Trimmed like the rest: the provider trims before it sends the key, so a key of spaces
            // is a rail that draws a button and then refuses at the checkout.
            'nowpay' => trim((string) ($config['nowpay']['api_key'] ?? '')) !== '',
            'plisio' => trim((string) ($config['plisio']['api_key'] ?? '')) !== '',
            'hooshpay' => trim((string) ($config['hooshpay']['api_key'] ?? '')) !== '' && trim((string) ($config['hooshpay']['api_secret'] ?? '')) !== '',
            'tonpays' => trim((string) ($config['tonpays']['api_key'] ?? '')) !== '',
            'variza' => trim((string) ($config['variza']['api_key'] ?? '')) !== '' && trim((string) ($config['variza']['webhook_secret'] ?? '')) !== '',
            'cubepay' => trim((string) ($config['cubepay']['api_token'] ?? '')) !== '',
            'iranpay' => trim((string) ($config['iranpay']['api_key'] ?? '')) !== '',
            'abangateway' => trim((string) ($config['abangateway']['api_token'] ?? '')) !== '' && ! AbanGatewayProvider::isTestToken((string) $config['abangateway']['api_token']) && trim((string) ($config['abangateway']['webhook_secret'] ?? '')) !== '',
            'cubecrypto' => trim((string) ($config['cubecrypto']['api_token'] ?? '')) !== '',
            // A wallet the customer can be shown with a rate to price it by — see OfflineCrypto.
            'offlinecrypto' => $gateway !== null ? OfflineCrypto::ready($tenant, $gateway) : OfflineCrypto::readyWallets($tenant) !== [],
            'stars' => Stars::rate($tenant) > 0,
            default => false,
        };
    }

    /**
     * Can this shop take money from this customer AT ALL, on any rail?
     *
     * Asked by the screens that have to decide whether a payment flow is worth opening before an
     * order exists to draw a keyboard for — the top-up deep link, which used to ask «is card-to-card
     * on?» and treat a no as «this shop cannot be paid», sending a gateway-only shop's customers to
     * the home screen with nothing said.
     *
     * Deliberately generous: it asks only whether a rail is switched on, configured and visible to
     * this buyer, and not whether a particular AMOUNT can go through it (Stars has a ceiling, some
     * gateways a floor). The question here is whether to open the door.
     *
     * The wallet and reseller credit are deliberately absent: they move a balance that already
     * exists rather than bringing money in, which is exactly why forOrder() withholds both from a
     * top-up invoice. A shop whose only «rail» is the wallet cannot be paid.
     */
    public static function anyRailAvailable(Tenant $tenant, ?BotUser $buyer = null): bool
    {
        foreach (['card', 'gateway', 'customgw', 'crypto', 'nowpay', 'plisio', 'hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto', 'offlinecrypto', 'stars'] as $rail) {
            if (self::railReady($tenant, $rail, buyer: $buyer) && Switches::enabled($tenant, 'payment_'.$rail) && self::allowsRailFor($tenant, $buyer, $rail)) {
                return true;
            }
        }

        return false;
    }

    /** Does at least one rail of this list contribute a button? */
    private static function groupHas(callable $rowsOf, array $rails): bool
    {
        foreach ($rails as $rail) {
            if ($rowsOf($rail) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The picker's two groups: when MORE than one rail of a kind is ready for this order, they sit
     * behind one button («🪙 ارز دیجیتال», «🏦 درگاه آنلاین») instead of making the invoice a wall of
     * eight buttons. A single ready rail of a kind stays a direct button — a sub-menu of one is a tap
     * that asks nothing. Card-to-card, the wallet, reseller credit and Stars are never grouped.
     *
     * @var array<string, array{label: string, rails: list<string>}>
     */
    public const GROUPS = [
        'crypto' => ['label' => '🪙 ارز دیجیتال', 'rails' => ['crypto', 'nowpay', 'plisio', 'cubecrypto', 'offlinecrypto']],
        'iran' => ['label' => '🏦 درگاه آنلاین', 'rails' => ['gateway', 'customgw', 'hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway']],
    ];

    /**
     * The invoice keyboard — or, with `$group`, the sub-list of one group (`paygrp:{order}:{group}`).
     *
     * The sub-list is the group's own buttons, in the shop's rail order with every limit, trust rule and
     * floor already applied, and a «🔙 بازگشت» that puts the full keyboard back.
     */
    public static function forOrder(Tenant $tenant, int $orderId, string $back, ?string $group = null): InlineKeyboardMarkup
    {
        // Only show a rail if its master switch is on (and, for the gateways, configured).
        $kb = new InlineKeyboardMarkup;

        $order = Order::where('tenant_id', $tenant->id)->find($orderId); // scope to tenant, like every other lookup
        // Wallet confirmation and discount entry are separate screens. Remember the invoice's
        // real parent so their cancel/back buttons don't unexpectedly jump to the main menu.
        if ($order && ($order->meta['payment_back'] ?? null) !== $back) {
            $order->update(['meta' => array_merge($order->meta ?? [], ['payment_back' => $back])]);
        }
        $buyer = $order?->botUser;
        $isWalletTopup = (bool) ($order?->meta['wallet_topup'] ?? false);
        // The two per-person gates, through the same predicate BuyScreen::pay() now asks — the
        // membership one resolved ONCE here rather than per rail, because it costs a COUNT query.
        $gatewaysAllowed = self::onlineAllowedFor($tenant, $buyer);
        // …and the trust gate, folded into the same per-rail check. It costs a query only for a rail
        // the shop actually restricted, so an unrestricted shop pays nothing for it.
        $trusted = null;
        $show = function (string $rail) use ($tenant, $buyer, $order, &$trusted): bool {
            if (! self::shownTo($buyer, $rail)) {
                return false;
            }
            // A «پرداخت ترکیبی» top-up is offered only the rails the shop allowed for the difference.
            if (! self::hybridAllows($tenant, $order, $rail)) {
                return false;
            }
            if (! TrustedCustomers::restricts($tenant, $rail)) {
                return true;
            }

            return $trusted ??= TrustedCustomers::isTrusted($tenant, $buyer);
        };

        // «✅ دریافت رایگان (معاف)» — first, because for the person it is offered to it is the whole
        // decision. Only a suggestion: ExemptCheckout asks the exemption again on the tap, since an
        // invoice outlives the setting that drew this button. The rails stay below it — an exempt
        // admin may still choose to pay, to test a rail or to keep their figures honest.
        if ($order && Exemptions::forOrder($tenant, $order, $buyer) !== null) {
            $kb->addRow(new InlineKeyboardButton(
                '✅ دریافت رایگان (معاف)',
                callback_data: "payexempt:{$orderId}",
                style: Ui::CONFIRM,
            ));
        }

        // «👥 تعداد کاربر» — on a plan the seller opened it on, on a server that enforces the cap. Above
        // the rails because it changes the number they are about.
        if ($order && ($users = UserCount::planChoice($tenant, $order)) !== null) {
            $kb->addRow(new InlineKeyboardButton(
                '👥 تعداد کاربر: '.Num::persian((string) (UserCount::chosen($order) ?? $users['base'])).' (تغییر)',
                callback_data: "ousers:{$orderId}",
            ));
        }

        // Each offered rail is COLLECTED rather than drawn, so the shop's own order decides the rows
        // (see railOrder). Written in the historical order below purely for readability — the map's
        // insertion order stops mattering the moment it is emitted.
        $rails = [];

        // Active resellers can pay for their own purchases from their prepaid credit.
        $reseller = $buyer?->reseller;
        if (! $isWalletTopup && $reseller?->isTrading() && ! ($order->meta['trial'] ?? false)) {
            $spendable = (int) $reseller->credit - $reseller->creditFloor();
            $rails['rcredit'] = new InlineKeyboardButton('🤝 پرداخت از اعتبار نمایندگی ('.number_format($spendable).' ت)', callback_data: "pay:{$orderId}:rcredit");
        }

        if (! $isWalletTopup && $tenant->switch('payment_wallet', true) && $show('wallet')) {
            // Route through a confirm step so the user sees the deduction before it happens.
            $rails['wallet'] = new InlineKeyboardButton('👛 پرداخت از کیف پول', callback_data: "wconfirm:{$orderId}");
        }
        // The «🎁 +۱۲٬۰۰۰ ت» a rail carries when a cashback rule covers it. Shown for PURCHASES as
        // well as top-ups now that a rule can cover both — the preview and the credit ask the same
        // question with the same scope, so the invoice cannot promise a reward the sale then withholds.
        $cashbackLabel = function (string $base, string $rail) use ($order): string {
            $preview = $order ? app(PaymentCashbackService::class)->previewFor($order, $rail, (int) $order->amount) : null;

            return $preview ? $base.' · 🎁 +'.number_format($preview['amount']).' ت' : $base;
        };
        if ($tenant->switch('payment_card', true) && self::railReady($tenant, 'card', buyer: $buyer) && self::cardReady($tenant, $order) && $show('card')) {
            $rails['card'] = new InlineKeyboardButton($cashbackLabel('💳 کارت‌به‌کارت', 'card'), callback_data: "pay:{$orderId}:card");
        }

        // Whether the shop HAS the credential is asked of railReady(), not spelled out again here.
        // It was spelled out three times in this method, and a fourth copy in Support\PaymentRails
        // had already drifted: it did not know about the legacy `zarinpal_merchant_id`, so a shop
        // still on that key was offered the gateway button by this method and marked «روشن ولی
        // تنظیم نشده» by the settings screen at the same time.
        if (self::railReady($tenant, 'gateway', buyer: $buyer) && $tenant->switch('payment_gateway', true) && $gatewaysAllowed && $show('gateway')) {
            $rails['gateway'] = new InlineKeyboardButton($cashbackLabel('🏦 درگاه پرداخت', 'gateway'), callback_data: "pay:{$orderId}:gateway");
        }
        // The shop's custom gateways — as many as it has configured, in the order it arranged them.
        // They share one rail (and therefore one slot in railOrder, one master switch and one entry
        // in the buyer's hide list); the button carries WHICH gateway, because that is the only
        // thing the invoice has to remember. See CustomGateways.
        $customButtons = [];
        if ($tenant->switch('payment_customgw', true) && $gatewaysAllowed && $show('customgw')) {
            foreach (CustomGateways::enabled($tenant) as $gateway) {
                $customButtons[] = new InlineKeyboardButton(
                    $cashbackLabel(CustomGateways::label($gateway), 'customgw'),
                    callback_data: "paycg:{$orderId}:{$gateway['id']}",
                    style: CustomGateways::style($gateway),
                );
            }
        }
        // The MERCHANT CREDENTIALS, not merely «the crypto block exists»: railReady() is where that rule lives.
        if (self::railReady($tenant, 'crypto', buyer: $buyer) && $tenant->switch('payment_crypto', true) && $gatewaysAllowed && $show('crypto')) {
            $rails['crypto'] = new InlineKeyboardButton($cashbackLabel('🪙 پرداخت ارز دیجیتال', 'crypto'), callback_data: "pay:{$orderId}:crypto");
        }
        if (self::railReady($tenant, 'nowpay', buyer: $buyer) && $tenant->switch('payment_nowpay', true) && $gatewaysAllowed && $show('nowpay')) {
            $rails['nowpay'] = new InlineKeyboardButton($cashbackLabel('🪙 ارز دیجیتال (NowPayments)', 'nowpay'), callback_data: "pay:{$orderId}:nowpay");
        }
        if (self::railReady($tenant, 'plisio', buyer: $buyer) && $tenant->switch('payment_plisio', true) && $gatewaysAllowed && $show('plisio')) {
            $rails['plisio'] = new InlineKeyboardButton($cashbackLabel('🪙 ارز دیجیتال (Plisio)', 'plisio'), callback_data: "pay:{$orderId}:plisio");
        }
        // The two Iranian card gateways. OFF by default (Switches::OFF_BY_DEFAULT), hence
        // Switches::enabled and not `switch(…, true)`, which would offer them to every shop that
        // merely pasted a key and never turned them on.
        // …and HooshPay refuses an invoice under its floor, so a small order is simply not offered it.
        //
        // Under the floor the rail is not hidden but SAID: «درگاه رو وصل کردم ولی توی خرید نمیاره» —
        // a 10 000-toman plan under a gateway's floor simply had no button, and to the seller who
        // had just switched it on that read as the gateway being broken. A disabled row names the
        // floor, so the customer knows to pick another rail and the seller knows why.
        $inert = [];
        foreach ([
            'hooshpay' => ['هوش‌پی', HooshPayProvider::MIN_AMOUNT, Switches::enabled($tenant, 'payment_hooshpay')],
            'tonpays' => ['تون‌پی', TonPaysProvider::MIN_AMOUNT, Switches::enabled($tenant, 'payment_tonpays')],
            'variza' => ['واریزا', VarizaProvider::MIN_AMOUNT, Switches::enabled($tenant, 'payment_variza')],
            'cubepay' => ['کیوب‌پی', CubePayProvider::MIN_AMOUNT, Switches::enabled($tenant, 'payment_cubepay')],
            'iranpay' => ['ایران‌پی', IranPayProvider::MIN_AMOUNT, Switches::enabled($tenant, 'payment_iranpay')],
            'abangateway' => ['آبان‌گیت‌وی', AbanGatewayProvider::MIN_AMOUNT, Switches::enabled($tenant, 'payment_abangateway')],
            'cubecrypto' => ['کیوب‌پی (ارز دیجیتال)', CubeCryptoProvider::MIN_AMOUNT, Switches::enabled($tenant, 'payment_cubecrypto')],
        ] as $rail => [$name, $floor, $on]) {
            if (! $on || ! self::railReady($tenant, $rail, buyer: $buyer) || ! $gatewaysAllowed || ! $show($rail)) {
                continue;
            }
            if ($order && (int) $order->amount < $floor) {
                $rails[$rail] = Ui::inert('🏦 درگاه '.$name.' — برای مبلغ '.Num::persian(number_format($floor)).' تومان به بالا');
                // Said, not payable: it must not count as a way to pay (see the fallback below).
                $inert[$rail] = true;
            } else {
                $rails[$rail] = new InlineKeyboardButton($cashbackLabel('🏦 درگاه '.$name, $rail), callback_data: "pay:{$orderId}:{$rail}");
            }
        }
        // Coins sent by hand to one of the shop's own wallets and approved by a person from the receipt queue. Like
        // card-to-card it is a transfer a human checks, so it is not behind the «earned» gates — and it is OFF until
        // the shop turns it on, with at least one wallet that has a rate (OfflineCrypto::readyWallets).
        if (Switches::enabled($tenant, 'payment_offlinecrypto')) {
            OfflineCrypto::alertStale($tenant);   // a no-op unless a market-priced wallet has gone stale (throttled)
        }
        if (self::railReady($tenant, 'offlinecrypto', buyer: $buyer) && Switches::enabled($tenant, 'payment_offlinecrypto') && $show('offlinecrypto')) {
            $rails['offlinecrypto'] = new InlineKeyboardButton($cashbackLabel('💎 ارز دیجیتال (واریز دستی)', 'offlinecrypto'), callback_data: "pay:{$orderId}:offlinecrypto");
        }
        // Telegram Stars. Priced here rather than «⭐ پرداخت با استارز», because the whole appeal of
        // this rail is that the customer already knows what a star costs them — and because the
        // conversion can put an order above Telegram's per-invoice ceiling, in which case
        // Stars::forToman answers null and the button is simply not offered.
        $stars = $order ? Stars::forToman($tenant, (int) $order->amount) : null;
        if ($stars !== null && $tenant->switch('payment_stars', true) && $show('stars')) {
            $rails['stars'] = new InlineKeyboardButton(
                $cashbackLabel('⭐ پرداخت با استارز تلگرام · '.Stars::label($stars), 'stars'),
                callback_data: "pay:{$orderId}:stars",
            );
        }

        // «📏 حداقل و حداکثر مبلغ» — a rail the amount of THIS invoice is outside of is said, not hidden,
        // exactly like a provider's floor above: an inert row naming the limit. BuyScreen::pay() asks
        // RailLimits again on the tap, so an old button cannot get past it.
        if ($order) {
            $amount = (int) $order->amount;
            foreach (array_keys($rails) as $rail) {
                if (isset($inert[$rail]) || ($why = RailLimits::short($tenant, $buyer, $rail, $amount)) === null) {
                    continue;
                }
                $rails[$rail] = Ui::inert((self::RAIL_LABELS[$rail] ?? $rail).' — '.$why);
                $inert[$rail] = true;
            }
            if ($customButtons !== [] && ($why = RailLimits::short($tenant, $buyer, 'customgw', $amount)) !== null) {
                $customButtons = [];
                $rails['customgw'] = Ui::inert((self::RAIL_LABELS['customgw'] ?? 'درگاه سفارشی').' — '.$why);
                $inert['customgw'] = true;
            }
        }

        // The rows each rail contributes, in the shop's own order. One rail is usually one button, but
        // `customgw` is as many as the shop has gateways (and one inert row when the amount is outside
        // its limits) — see above.
        $rowsOf = function (string $rail) use ($rails, $customButtons, $inert): array {
            if ($rail === 'customgw') {
                $rows = $customButtons;
                if (isset($inert['customgw'], $rails['customgw'])) {
                    $rows[] = $rails['customgw'];
                }

                return $rows;
            }

            return isset($rails[$rail]) ? [$rails[$rail]] : [];
        };

        // A group with more than one button behind it collapses to one; with one it stays direct.
        $grouped = [];
        foreach (self::GROUPS as $key => $def) {
            $count = 0;
            foreach ($def['rails'] as $rail) {
                $count += count($rowsOf($rail));
            }
            if ($count > 1) {
                $grouped[$key] = $def;
            }
        }
        $groupOf = function (string $rail) use ($grouped): ?string {
            foreach ($grouped as $key => $def) {
                if (in_array($rail, $def['rails'], true)) {
                    return $key;
                }
            }

            return null;
        };

        // «🪙 ارز دیجیتال» / «🏦 درگاه آنلاین» opened: only that group's buttons, then the way back.
        if ($group !== null && isset($grouped[$group])) {
            $sub = new InlineKeyboardMarkup;
            foreach (self::railOrder($tenant) as $rail) {
                if (in_array($rail, $grouped[$group]['rails'], true)) {
                    foreach ($rowsOf($rail) as $button) {
                        $sub->addRow($button);
                    }
                }
            }
            $sub->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "paygrp:{$orderId}:main"));

            return $sub;
        }

        // Emit them in the shop's order. Everything BELOW this point (discount, back)
        // is not a rail and keeps its place. A group takes the slot of its FIRST member in that order.
        $drawnGroups = [];
        foreach (self::railOrder($tenant) as $rail) {
            if (($g = $groupOf($rail)) !== null) {
                if (! isset($drawnGroups[$g]) && self::groupHas($rowsOf, $grouped[$g]['rails'])) {
                    $drawnGroups[$g] = true;
                    $kb->addRow(new InlineKeyboardButton($grouped[$g]['label'], callback_data: "paygrp:{$orderId}:{$g}"));
                }

                continue;
            }
            foreach ($rowsOf($rail) as $button) {
                $kb->addRow($button);
            }
        }
        // No way to pay at all — every card paused, the gateways off, the wallet hidden from this
        // buyer. The invoice used to arrive with a discount button and nothing to pay with, and no word
        // about why: a customer reads that as a broken bot and leaves. Said on the keyboard because it
        // is the one thing every invoice screen shares, and pointed at support, the only way forward.
        // A disabled «under its floor» row is not a way to pay: a shop whose only rail is a gateway with a floor, on
        // a 15 000 top-up, still needs the way to support.
        if (array_diff_key($rails, $inert) === [] && $customButtons === [] && ! ($order && Exemptions::forOrder($tenant, $order, $buyer) !== null)) {
            $kb->addRow(new InlineKeyboardButton('⚠️ فعلاً روش پرداختی فعال نیست — پشتیبانی', callback_data: 'menu:support'));
        }
        // Codes can be closed for the whole order, whatever code is typed: a wallet top-up, or a
        // reseller the seller switched codes off for (their own purchases here, or every customer of
        // their bot) — DiscountCode::closedFor, the same gate the entry screen and the charge ask.
        // A button that can only ever answer «فعال نیست» is not drawn.
        $codesClosed = $isWalletTopup || ($order && DiscountCode::closedFor($tenant, $order, $buyer) !== null);
        if ($codesClosed && $order?->discount_code && ! $isWalletTopup) {
            // A code applied before the switch went off: it comes off at the charge anyway, but the
            // buyer is offered to take it off now rather than being surprised at «پرداخت».
            $kb->addRow(new InlineKeyboardButton('❌ حذف تخفیف', callback_data: "discrm:{$orderId}"));
        } elseif (! $codesClosed) {
            // Once a code is on the order, offer to take it OFF. A code could only ever be
            // REPLACED before — apply the wrong one and the buyer was stuck with it, while its
            // reservation stayed held against the code's cap until the stale-order purge ran.
            if ($order?->discount_code) {
                $kb->addRow(
                    new InlineKeyboardButton('🎟 کد دیگر', callback_data: "discount:{$orderId}"),
                    new InlineKeyboardButton('❌ حذف تخفیف', callback_data: "discrm:{$orderId}"),
                );
            } else {
                $kb->addRow(new InlineKeyboardButton('🎟 کد تخفیف', callback_data: "discount:{$orderId}"));
            }
        }

        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: $back));

        return $kb;
    }
}
