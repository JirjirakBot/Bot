<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Services\PaymentReviewService;
use App\Support\AdminNotifier;
use App\Support\Stars;
use App\Support\StarSubscriptions;
use App\Support\Ui;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Payment\LabeledPrice;
use SergiX44\Nutgram\Telegram\Types\Payment\SuccessfulPayment;
use Throwable;

/**
 * «⭐ تمدید ماهانه خودکار با استارز» — the customer's side of a Stars subscription, and the three
 * Telegram updates that drive it (pre-checkout, every monthly `successful_payment`, and
 * `subscription` when the customer cancels in Telegram or a charge fails). See StarSubscriptions.
 */
final class StarSubscriptionScreen extends BotScreen
{
    /** The offer: what it costs, what happens every month, and the link that subscribes. */
    public function offer(BotContext $context, int $accountId): void
    {
        $account = $this->own($context, $accountId);
        if (! $account) {
            return;
        }

        $made = $this->makeLink($context->bot, $context->tenant, $account);
        if (is_string($made)) {
            $context->bot->answerCallbackQuery(text: $made, show_alert: true);

            return;
        }
        ['link' => $link, 'quote' => $quote] = $made;

        $context->bot->editMessageText(
            text: Ui::screen('⭐ تمدید ماهانه خودکار با استارز',
                Ui::field('📦', 'سرویس', $account->displayName()),
                Ui::field('⭐', 'هر ۳۰ روز', '<b>'.Stars::label($quote['stars']).'</b>'),
                '',
                'با یک بار پرداخت، تلگرام هر ۳۰ روز همین مبلغ را از استارزهای شما برمی‌دارد و سرویس خودکار تمدید می‌شود — بدون نیاز به شارژ کیف پول.',
                'هر وقت خواستید از همین ربات (یا تنظیمات استارز تلگرام) لغوش کنید؛ دورهٔ پرداخت‌شده تا آخرش کار می‌کند.',
                'اولین پرداخت، همین حالا سرویس را تمدید می‌کند.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('⭐ پرداخت و فعال‌سازی', url: (string) $link, style: Ui::CONFIRM))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "svcmore:{$account->id}")),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public const ACTIVE_ALREADY = 'این سرویس اشتراک ماهانه فعال دارد.';

    public const LINK_FAILED = 'ساخت لینک پرداخت ممکن نشد؛ کمی بعد دوباره امتحان کنید.';

    public const NO_SUBSCRIPTION = 'اشتراکی برای این سرویس پیدا نشد.';

    public const DECLINED = 'تلگرام این تغییر را نپذیرفت؛ کمی بعد دوباره امتحان کنید.';

    /**
     * The payment link that subscribes this service, or the Persian reason it cannot be made.
     *
     * Telegram's invoice API needs only the shop's bot, so the bot's offer screen and the mini app
     * share this: the checks (already active, not offered, no quote), the 30-day subscription
     * invoice at the renewal price in Stars, and the quote kept on the service for pre-checkout to
     * hold the first payment to.
     *
     * @return array{link: string, quote: array{toman: int, stars: int}}|string
     */
    public function makeLink(Nutgram $bot, Tenant $tenant, Account $account): array|string
    {
        if (StarSubscriptions::active($account)) {
            return self::ACTIVE_ALREADY;
        }
        if (($why = StarSubscriptions::refusal($tenant, $account)) !== null) {
            return $why;
        }

        $quote = StarSubscriptions::quote($tenant, $account);
        $title = mb_substr(trim('تمدید ماهانه '.$account->displayName()), 0, 32);

        try {
            $link = $bot->createInvoiceLink(
                title: $title,
                description: mb_substr('هر ۳۰ روز سرویس «'.$account->displayName().'» خودکار تمدید می‌شود. هر وقت بخواهید لغوش کنید.', 0, 255),
                payload: StarSubscriptions::payload((int) $tenant->id, (int) $account->id),
                provider_token: '',
                currency: Stars::CURRENCY,
                prices: [LabeledPrice::make(label: mb_substr($title, 0, 32), amount: $quote['stars'])],
                subscription_period: StarSubscriptions::PERIOD,
            );
        } catch (Throwable $e) {
            report($e);

            return self::LINK_FAILED;
        }

        // What pre-checkout will hold the payment to, and what the books will say each month cost.
        $this->writeSub($account, ['quote' => $quote + ['at' => now()->toIso8601String()]], keepState: true);

        return ['link' => (string) $link, 'quote' => $quote];
    }

    /** «لغو اشتراک ماهانه» — asked once, because it is the end of a standing arrangement. */
    public function confirmCancel(BotContext $context, int $accountId): void
    {
        $account = $this->own($context, $accountId);
        if (! $account || ! StarSubscriptions::active($account)) {
            $context->bot->answerCallbackQuery(text: 'اشتراک فعالی برای این سرویس نیست.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('⭐ لغو اشتراک ماهانه',
                Ui::field('📦', 'سرویس', $account->displayName()),
                '',
                'پس از لغو، دیگر استارزی برداشته نمی‌شود و سرویس خودکار تمدید نمی‌شود. دورهٔ فعلی تا آخرش کار می‌کند.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، لغو شود', callback_data: "svcstarsubxok:{$account->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('🔙 نه، بماند', callback_data: "svcmore:{$account->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function cancel(BotContext $context, int $accountId): void
    {
        $this->setCanceled($context, $accountId, true);
    }

    /** Undo a cancel made HERE, while the paid period still runs (Telegram allows exactly that). */
    public function resume(BotContext $context, int $accountId): void
    {
        $this->setCanceled($context, $accountId, false);
    }

    // ── Telegram's updates ──────────────────────────────────────────────────────────────────

    /**
     * Pre-checkout for the FIRST payment (recurring charges are not asked about). Held to the quote
     * the link was made with, and to the service still being one a subscription can renew.
     */
    public function preCheckout(BotContext $context, int $accountId): void
    {
        $query = $context->bot->preCheckoutQuery();
        $account = Account::where('tenant_id', $context->tenant->id)->find($accountId);
        $payer = $context->user();

        $why = match (true) {
            ! $account || (int) $account->bot_user_id !== (int) $payer->id => 'این فاکتور معتبر نیست.',
            StarSubscriptions::active($account) => 'این سرویس اشتراک ماهانه فعال دارد.',
            ($refusal = StarSubscriptions::refusal($context->tenant, $account)) !== null => $refusal,
            (int) (StarSubscriptions::of($account)['quote']['stars'] ?? 0) !== (int) ($query?->total_amount ?? -1) => 'مبلغ تغییر کرده است؛ لطفاً دوباره از ربات اقدام کنید.',
            default => null,
        };

        try {
            $why === null
                ? $context->bot->answerPreCheckoutQuery(ok: true)
                : $context->bot->answerPreCheckoutQuery(ok: false, error_message: $why);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * One charge of the subscription — the first or any month after — renews the service once.
     *
     * Every charge is its own renewal order and Stars payment, settled through
     * PaymentReviewService::approve() like any other paid renewal (provisioning, audit, the buyer's
     * receipt). The charge id is the idempotency key: Telegram may deliver the same message twice,
     * and a month must not be renewed twice for one charge.
     *
     * A charge for a service that is gone, or that can no longer be renewed, is handed back and the
     * subscription ended: Telegram will keep charging every month otherwise, for nothing.
     */
    public function charged(BotContext $context, SuccessfulPayment $paid, int $accountId): void
    {
        $tenant = $context->tenant;
        $payer = $context->user();
        $charge = (string) ($paid->telegram_payment_charge_id ?? '');
        if ($charge === '') {
            return;
        }

        $account = Account::where('tenant_id', $tenant->id)->find($accountId);
        $renewable = $account && (int) $account->bot_user_id === (int) $payer->id
            && StarSubscriptions::renewalRefusal($tenant, $account) === null;

        if (! $renewable) {
            $this->handBack($context, $payer, $charge, $paid, $account);

            return;
        }

        $sub = StarSubscriptions::of($account) ?? [];
        // Telegram says which charge opened the subscription; that charge's id is the one
        // editUserStarSubscription knows it by, for as long as it runs.
        $first = $paid->is_first_recurring === true || ($paid->is_first_recurring === null && (string) ($sub['charge'] ?? '') === '');
        $subscriptionCharge = $first ? $charge : (string) ($sub['charge'] ?? $charge);
        $stars = (int) ($paid->total_amount ?? 0);
        $toman = (int) (StarSubscriptions::of($account)['quote']['toman'] ?? 0) ?: (int) ($stars * Stars::rate($tenant));

        $payment = DB::transaction(function () use ($tenant, $payer, $account, $charge, $subscriptionCharge, $stars, $toman, $paid): ?Payment {
            Account::whereKey($account->id)->lockForUpdate()->first();
            if (Payment::where('tenant_id', $tenant->id)->where('rail', 'stars')->where('external_ref', $charge)->exists()) {
                return null;   // this charge was already turned into its renewal
            }

            $order = Order::create([
                'tenant_id' => $tenant->id,
                'bot_user_id' => $payer->id,
                'plan_id' => StarSubscriptions::plan($account)?->id,
                'type' => 'renew',
                'status' => 'pending',
                'amount' => $toman,
                'currency' => $tenant->currency ?? 'IRT',
                'meta' => [
                    'account_id' => $account->id,
                    'auto' => true,
                    'stars_subscription' => true,
                    'location_id' => $account->order?->meta['location_id'] ?? $account->location_id,
                ],
            ]);

            $payment = $order->payments()->create([
                'tenant_id' => $tenant->id, 'rail' => 'stars', 'amount' => $toman,
                'currency' => $tenant->currency ?? 'IRT', 'status' => 'pending',
                'external_ref' => $charge,
                'payload' => ['stars' => $stars, 'stars_rate' => Stars::rate($tenant), 'stars_subscription' => true],
            ]);
            $payment->recordForeignPrice((float) $stars, Stars::CURRENCY, Stars::rate($tenant));

            $this->writeSub($account->fresh(), array_filter([
                'state' => StarSubscriptions::ACTIVE,
                'stars' => $stars,
                'until' => $paid->subscription_expiration_date
                    ? Carbon::createFromTimestamp((int) $paid->subscription_expiration_date)->setTimezone(config('app.timezone'))->toIso8601String()
                    : null,
                'last_charge' => $charge,
                'canceled_by' => null,
            ], fn ($v) => $v !== null), keepState: false, extra: [
                'charge' => $subscriptionCharge,
                // One renewal path at a time: a wallet auto-renew on top would renew twice.
                'auto_renew' => false,
            ]);

            return $payment;
        });

        if ($payment === null) {
            return;
        }

        $built = false;
        try {
            $decision = app(PaymentReviewService::class)->approve($payment, null, 'stars', [
                'reference_id' => $charge,
                'stars_paid' => $stars,
            ]);
            // Only a payment that IS confirmed (an earlier attempt whose markPaid never ran): one
            // approve() refused must not be built through this back door.
            $built = $decision['processed'] || $payment->fresh()?->status === 'confirmed';
            if (! $decision['processed'] && $built
                && ($order = $payment->order()->first()) && $order->status === 'pending') {
                app(OrderService::class)->markPaid($order);
            }
        } catch (Throwable $e) {
            report($e);
        }

        if (! $built) {
            AdminNotifier::send($tenant, "⚠️ تمدید اشتراک استارز انجام نشد\n".Ui::RULE."\n"
                .Ui::field('📦', 'سرویس', $account->displayName())."\n"
                .Ui::field('⭐', 'پرداخت‌شده', (string) $stars)."\n"
                .'استارز دریافت شد ولی تمدید ثبت نشد؛ دستی بررسی کنید.', null, 'sales');
            // «تمدید شد» would be a promise nobody is keeping.
            $this->tell($context, (int) $payer->telegram_id, "⭐ پرداخت استارز شما دریافت شد\n".Ui::RULE."\n"
                .'📦 سرویس: '.$account->displayName()."\n"
                .'تمدید هنوز ثبت نشده و پشتیبانی آن را بررسی می‌کند.');

            return;
        }

        $this->tell($context, (int) $payer->telegram_id, $first
            ? "⭐ اشتراک ماهانه فعال شد\n".Ui::RULE."\n"
                .'📦 سرویس: '.$account->displayName()."\n"
                .'سرویس همین حالا تمدید شد و از این پس هر ۳۰ روز '.Stars::label($stars).' برداشته و خودکار تمدید می‌شود.'."\n\n"
                .'برای لغو، از «📦 سرویس‌های من» همین سرویس را باز کنید.'
            : "🔁 سرویس شما با اشتراک استارز تمدید شد\n".Ui::RULE."\n"
                .'📦 سرویس: '.$account->displayName()."\n"
                .'⭐ پرداخت: '.Stars::label($stars));
    }

    /**
     * Telegram's `subscription` update: the customer cancelled from Telegram's own settings, turned it
     * back on, or a monthly charge failed. Recorded on the service and said to the customer.
     */
    public function updated(BotContext $context): void
    {
        $update = $context->bot->update()?->subscription;
        $parsed = StarSubscriptions::parse($update?->invoice_payload ?? null);
        if ($update === null || $parsed === null || $parsed[0] !== (int) $context->tenant->id) {
            return;
        }

        $account = Account::where('tenant_id', $context->tenant->id)->find($parsed[1]);
        if (! $account || StarSubscriptions::of($account) === null) {
            return;
        }

        $state = $update->state instanceof \BackedEnum ? $update->state->value : (string) $update->state;
        $mapped = match ($state) {
            'canceled' => StarSubscriptions::CANCELED,
            'failed' => StarSubscriptions::FAILED,
            'active' => StarSubscriptions::ACTIVE,
            default => null,
        };
        if ($mapped === null) {
            return;
        }

        $this->writeSub($account, ['state' => $mapped] + ($mapped === StarSubscriptions::CANCELED ? ['canceled_by' => 'user'] : []), keepState: false);

        $text = match ($mapped) {
            StarSubscriptions::CANCELED => "⭐ اشتراک ماهانهٔ «{$account->displayName()}» لغو شد.\nسرویس تا پایان دورهٔ پرداخت‌شده کار می‌کند و بعد از آن خودکار تمدید نمی‌شود.",
            StarSubscriptions::FAILED => "⚠️ پرداخت ماهانهٔ استارز برای «{$account->displayName()}» انجام نشد.\nموجودی استارز تلگرام خود را شارژ کنید تا سرویس تمدید شود؛ وگرنه در پایان دوره قطع می‌شود.",
            default => "⭐ اشتراک ماهانهٔ «{$account->displayName()}» دوباره فعال شد.",
        };
        $this->tell($context, (int) $update->user->id, $text);
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────

    private function setCanceled(BotContext $context, int $accountId, bool $canceled): void
    {
        $account = $this->own($context, $accountId);
        if (! $account) {
            return;
        }

        if (($refusal = $this->changeSubscription($context->bot, $context->user(), $account, $canceled)) !== null) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: $canceled ? 'اشتراک ماهانه لغو شد.' : 'اشتراک ماهانه دوباره فعال شد ✅');
        app(ServiceScreen::class)->detail($context, $accountId);
    }

    /**
     * Cancel the subscription — or resume one cancelled here while the paid period still runs, which
     * Telegram allows — on Telegram first, then on the service. Null when done, otherwise the reason.
     *
     * Telegram is asked BEFORE the service is marked: a cancel Telegram declined must not leave the
     * service saying «لغو شده» while the Stars keep being taken.
     */
    public function changeSubscription(Nutgram $bot, BotUser $user, Account $account, bool $canceled): ?string
    {
        $sub = StarSubscriptions::of($account);
        if (! is_array($sub) || (string) ($sub['charge'] ?? '') === '') {
            return self::NO_SUBSCRIPTION;
        }

        try {
            $bot->editUserStarSubscription(
                telegram_payment_charge_id: (string) $sub['charge'],
                is_canceled: $canceled,
                user_id: (int) $user->telegram_id,
            );
        } catch (Throwable $e) {
            report($e);

            return self::DECLINED;
        }

        $this->writeSub($account, $canceled
            ? ['state' => StarSubscriptions::CANCELED, 'canceled_by' => 'bot']
            : ['state' => StarSubscriptions::ACTIVE, 'canceled_by' => null], keepState: false);

        return null;
    }

    /** A charge nothing can be renewed with: the Stars go back and the subscription ends. */
    private function handBack(BotContext $context, BotUser $payer, string $charge, SuccessfulPayment $paid, ?Account $account): void
    {
        $refunded = false;
        try {
            $refunded = (bool) $context->bot->refundStarPayment(user_id: (int) $payer->telegram_id, telegram_payment_charge_id: $charge);
        } catch (Throwable $e) {
            report($e);
        }

        $first = (string) (($account ? StarSubscriptions::of($account) : null)['charge'] ?? '') ?: $charge;
        try {
            $context->bot->editUserStarSubscription(telegram_payment_charge_id: $first, is_canceled: true, user_id: (int) $payer->telegram_id);
        } catch (Throwable $e) {
            report($e);
        }

        if ($account) {
            $this->writeSub($account, ['state' => StarSubscriptions::CANCELED, 'canceled_by' => 'bot'], keepState: false);
        }

        $this->tell($context, (int) $payer->telegram_id, $refunded
            ? '⭐ این سرویس دیگر قابل تمدید نیست، پس اشتراک ماهانه لغو و '.Stars::label((int) ($paid->total_amount ?? 0)).' به حساب شما برگردانده شد.'
            : '⚠️ این سرویس دیگر قابل تمدید نیست و اشتراک ماهانه لغو شد. برای برگشت استارز با پشتیبانی تماس بگیرید.');

        if (! $refunded) {
            AdminNotifier::send($context->tenant, "⚠️ استارز اشتراک برگردانده نشد\n".Ui::RULE."\n"
                .Ui::field('⭐', 'مبلغ', (string) (int) ($paid->total_amount ?? 0))."\n"
                .Ui::field('🧾', 'شناسهٔ پرداخت', $charge)."\n"
                .'سرویس این اشتراک دیگر قابل تمدید نبود و بازگشت خودکار انجام نشد.', null, 'sales');
        }
    }

    /**
     * Merge into the service's subscription record, under a lock, without touching the rest of meta.
     *
     * @param  array<string,mixed>  $changes
     * @param  array<string,mixed>  $extra  top-level meta keys to set beside it
     */
    private function writeSub(Account $account, array $changes, bool $keepState, array $extra = []): void
    {
        DB::transaction(function () use ($account, $changes, $keepState, $extra): void {
            $locked = Account::whereKey($account->id)->lockForUpdate()->first();
            if (! $locked) {
                return;
            }
            $meta = $locked->meta ?? [];
            $sub = is_array($meta[StarSubscriptions::META] ?? null) ? $meta[StarSubscriptions::META] : [];
            if ($keepState) {
                unset($changes['state']);
            }
            foreach ($changes as $key => $value) {
                if ($value === null) {
                    unset($sub[$key]);
                } else {
                    $sub[$key] = $value;
                }
            }
            if (isset($extra['charge'])) {
                $sub['charge'] = $extra['charge'];
                unset($extra['charge']);
            }
            $meta[StarSubscriptions::META] = $sub;
            $locked->update(['meta' => array_merge($meta, $extra)]);
        });
        $account->refresh();
    }

    private function own(BotContext $context, int $accountId): ?Account
    {
        $account = Account::where('tenant_id', $context->tenant->id)
            ->where('bot_user_id', $context->user()->id)
            ->find($accountId);
        if (! $account) {
            $context->bot->answerCallbackQuery(text: 'این سرویس پیدا نشد.', show_alert: true);
        }

        return $account;
    }

    private function tell(BotContext $context, int $chatId, string $text): void
    {
        try {
            $context->bot->sendMessage(
                text: $text,
                chat_id: $chatId,
                reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('📦 سرویس‌های من', callback_data: 'menu:services')),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
