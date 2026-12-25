<?php

namespace App\Bot\Screens;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Services\OrderService;
use App\Services\RefundService;
use App\Support\AdminFormat;
use App\Support\AdminNav;
use App\Support\FormAnswers;
use App\Support\Jalali;
use App\Support\RefundRequests;
use App\Support\TrialPolicy;
use App\Support\Ui;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Giving money back — and the four different situations that mean.
 *
 * A refund by tracking code is the operator's manual case. The other three are automatic offers made
 * when something the shop promised did not happen: provisioning failed, or fulfilment did. Each pairs
 * a refund with a RETRY, because most of the time the customer would rather have the service than the
 * money, and a screen that only offers the refund converts a recoverable failure into a lost sale.
 *
 * The refund optionally deletes the service. That is a separate flag rather than implied, because
 * refunding a customer who has already used half their traffic and refunding one whose config never
 * worked are different decisions and the operator is the only one who knows which this is.
 */
class RefundScreen extends BotScreen
{
    public function refund(BotContext $context, int $orderId, bool $deleteService = false): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $order = Order::where('tenant_id', $context->tenant->id)->with('botUser')->find($orderId);
        if (! $order || ! in_array($order->status, ['paid', 'active'], true) || ($order->meta['refunded'] ?? false)) {
            $context->bot->answerCallbackQuery(text: 'این سفارش قابل بازپرداخت نیست.', show_alert: true);

            return;
        }
        // A wallet / credit top-up — see RefundService::refusal(). Said with its reason, because
        // «قابل بازپرداخت نیست» about a paid order reads as a bug.
        if (($why = RefundService::refusal($order)) !== null) {
            $context->bot->answerCallbackQuery(text: $why, show_alert: true);

            return;
        }

        // Everything from the atomic claim to the audit line lives in RefundService, because
        // «حذف محصول با بازگشت وجه» now walks the same path for every buyer of a plan. What stays
        // here is the part that is about THIS screen: who is told, and what they are told.
        $outcome = app(RefundService::class)->refund($order, $deleteService, (int) $context->bot->userId());

        if ($outcome === null) {
            $context->bot->answerCallbackQuery(text: 'این سفارش قابل بازپرداخت نیست.', show_alert: true);

            return;
        }

        $user = $order->botUser;
        $amount = $outcome['amount'];
        $toCredit = $outcome['to_credit'];
        // What HAPPENED to the service, not what the button asked for: «سرویس غیرفعال گردید» used to
        // be printed over an add-on refund that touched no service, a renewal that settled nothing,
        // and a panel that refused the call. See RefundService::serviceNote().
        $serviceNote = trim(RefundService::customerServiceNote($outcome));
        $adminNote = RefundService::serviceNote($outcome);
        // A reserved renewal the panel would not let go of: the customer was refunded, the panel still holds the plan.
        if (! empty($outcome['next_plan_note'])) {
            $adminNote .= '؛ ⚠️ '.$outcome['next_plan_note'];
        }
        $dest = $toCredit ? 'اعتبار نمایندگی شما' : 'کیف پول شما';
        $adminDest = $toCredit ? 'اعتبار نمایندگی کاربر' : 'کیف پول کاربر';

        // An order that cost nothing — a gift service, a 100٪ discount, an admin-built service — is
        // refundable in the sense that the service can be taken back, and there is no money in it.
        // Saying «۰ تومان به کیف پول شما بازگردانده شد» to that customer is a message about a
        // transaction that did not happen, on the one screen where the words have to be exact.
        $paid = $amount > 0;
        $claw = RefundService::clawbackNote($outcome);

        $serviceNote = $serviceNote !== '' ? ' '.$serviceNote : '';

        BotHandlers::tellUserFrom($context->bot, $user, $paid
            ? '♻️ مبلغ '.number_format($amount)." تومان بابت سفارش {$order->tracking_number} به {$dest} بازگردانده شد{$serviceNote}.".$claw
            : "♻️ سفارش {$order->tracking_number} لغو شد{$serviceNote}. این سفارش پرداختی نداشت، پس مبلغی بازگردانده نشد.");

        $context->bot->answerCallbackQuery(text: $paid
            ? 'بازپرداخت انجام شد ✅'
            : 'این سفارش پرداختی نداشت؛ فقط سرویس تعیین‌تکلیف شد.');
        $context->bot->editMessageText(text: ($paid
            ? "♻️ سفارش {$order->tracking_number} بازپرداخت شد؛ ".number_format($amount)." تومان به {$adminDest} افزوده شد و {$adminNote}.".$claw
            : "ℹ️ سفارش {$order->tracking_number} پرداختی نداشت، پس مبلغی برنگشت — {$adminNote}.")
            // What the panel did NOT do, and what is left to do by hand — see RefundService::operatorNotes().
            .RefundService::operatorNotes($outcome['panel_problems']),
            reply_markup: AdminNav::toRoot());
    }

    /** The reseller who owns this bot, if it's a reseller sub-bot (their record is keyed by sub-tenant). */
    public function askTracking(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $u = $context->user();
        $this->wizard->arm($u, 'refundlookup');
        $context->bot->editMessageText(text: "♻️ بازپرداخت\nکد پیگیری سفارش موردنظر را بفرستید:", reply_markup: $this->stepKeyboard($u));
        $context->bot->answerCallbackQuery();
    }

    public function lookup(BotContext $context, BotUser $admin, string $tracking): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $order = Order::where('tenant_id', $context->tenant->id)->where('tracking_number', trim($tracking))->with('botUser')->first();
        if (! $order) {
            $this->wizard->arm($admin, 'refundlookup');
            $context->bot->sendMessage(text: '❌ سفارشی با این کد پیگیری یافت نشد. کد را بررسی و دوباره ارسال کنید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        $refusal = RefundService::refusal($order);
        $refundable = in_array($order->status, ['paid', 'active'], true) && ! ($order->meta['refunded'] ?? false) && $refusal === null;
        $text = "🧾 سفارش {$order->tracking_number}\n━━━━━━━━━━━━━━\n"
            .'مبلغ: '.number_format((int) $order->amount)." تومان\n"
            .'وضعیت: '.Ui::orderStatus((string) $order->status)."\n"
            .'روش پرداخت: '.Payment::railLabel($order->settlingPayment()?->rail)."\n"
            .'تاریخ: '.Jalali::dateTime($order->created_at)."\n"
            .'کاربر: '.($order->botUser?->telegram_id ?? '-')
            // What was ordered, in the customer's own words — an admin deciding whether to refund a
            // «شارژ بازی» wants to see which account it was for.
            .implode('', array_map(fn (string $line): string => "\n".e($line), FormAnswers::lines($order->meta['answers'] ?? null)));
        $kb = new InlineKeyboardMarkup;
        if ($refundable && RefundService::addOnOf($order) !== null) {
            // An add-on has no service of its own to switch off or delete; its refund takes the
            // add-on back off the service it was bought for, so that is the one button — two that
            // promised «غیرفعال‌سازی» and «حذف کامل» would both be describing something else.
            $kb->addRow(new InlineKeyboardButton('♻️ بازپرداخت + پس‌گرفتن افزودنی از سرویس', callback_data: "refundask:{$order->id}"));
        } elseif ($refundable && ($service = app(RefundService::class)->serviceOf($order)) !== null) {
            if (RefundRequests::refundableOrder($service)?->is($order) && $this->guards->hasScope($context->tenant, (int) $admin->telegram_id, 'users')) {
                $kb->addRow(new InlineKeyboardButton('🧮 فقط سهم مصرف‌نشده (محاسبهٔ خودکار)', callback_data: "asvcref:{$service->id}"));
            }
            $this->serviceButtons($kb, $order);
        } elseif ($refundable && ($newer = RefundService::renewedBy($order)) !== null) {
            // Its period is over; the service runs on a later payment that this refund does not touch.
            $text .= "\n\n⚠️ این سرویس بعد از این سفارش تمدید شده و الان با سفارش <code>".e((string) $newer->tracking_number).'</code> کار می‌کند. '
                .'با این بازپرداخت فقط پول این سفارش برمی‌گردد و سرویس روشن می‌ماند. برای بستن سرویس، کد همان سفارش تمدید را بفرستید.';
            $kb->addRow(new InlineKeyboardButton('♻️ فقط بازگشت پول', callback_data: "refundask:{$order->id}"));
        } elseif ($refundable && $order->type === 'renew') {
            $text .= "\n\n⚠️ این یک تمدید قدیمی است؛ فقط پول برمی‌گردد و سرویس مشتری تغییری نمی‌کند.";
            $kb->addRow(new InlineKeyboardButton('♻️ فقط بازگشت پول', callback_data: "refundask:{$order->id}"));
        } elseif ($refundable) {
            $this->serviceButtons($kb, $order);
        } else {
            $text .= "\n\n(".($refusal ?? 'این سفارش قابل بازپرداخت نیست').')';
        }
        // The refund flow is entered from «💳 پرداخت و مالی», so that is where back belongs.
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:money'));
        $context->bot->sendMessage(text: $text, reply_markup: $kb, parse_mode: 'HTML');
    }

    private function serviceButtons(InlineKeyboardMarkup $kb, Order $order): void
    {
        $kb->addRow(new InlineKeyboardButton('♻️ بازپرداخت + غیرفعال‌سازی سرویس', callback_data: "refundask:{$order->id}"));
        $kb->addRow(new InlineKeyboardButton('🗑 بازپرداخت + حذف کامل سرویس', callback_data: "refunddelask:{$order->id}"));
    }

    /** The one step between a tracking code and somebody's money. These buttons used to pay out on the first tap. */
    public function confirm(BotContext $context, int $orderId, bool $deleteService): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $order = Order::where('tenant_id', $context->tenant->id)->with('botUser')->find($orderId);
        if (! $order || ! in_array($order->status, ['paid', 'active'], true) || ($order->meta['refunded'] ?? false)) {
            $context->bot->answerCallbackQuery(text: 'این سفارش قابل بازپرداخت نیست.', show_alert: true);

            return;
        }

        $kb = new InlineKeyboardMarkup;
        // Spelled out whole in each branch: BotUiIntegrityTest reads this file for literal callbacks.
        $deleteService
            ? $kb->addRow(new InlineKeyboardButton('✅ بله، پول را برگردان و حذف کن', callback_data: "refunddel:{$order->id}", style: Ui::DESTRUCTIVE))
            : $kb->addRow(new InlineKeyboardButton('✅ بله، پول را برگردان', callback_data: "refund:{$order->id}", style: Ui::DESTRUCTIVE));
        $kb->addRow(new InlineKeyboardButton('❌ انصراف', callback_data: 'admin:money'));

        $context->bot->editMessageText(
            text: Ui::screen('♻️ تأیید بازپرداخت',
                Ui::field('🧾', 'سفارش', '<code>'.e((string) $order->tracking_number).'</code>'),
                Ui::field('👤', 'مشتری', e(trim((string) $order->botUser?->first_name) ?: (string) $order->botUser?->telegram_id)),
                Ui::field('💰', 'مبلغ', AdminFormat::money((int) $order->amount)),
                '',
                'کل مبلغ به کیف پول مشتری (یا اعتبار نماینده، اگر از آن پرداخت شده) برمی‌گردد و به مشتری خبر داده می‌شود.',
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** Admin-only: refund a failed paid order to the buyer (when the panel is permanently unavailable). */
    public function refundProvisioning(BotContext $context, int $orderId): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $order = Order::where('tenant_id', $context->tenant->id)->find($orderId);
        if (! $order) {
            $context->bot->answerCallbackQuery(text: 'سفارش یافت نشد.', show_alert: true);

            return;
        }
        if ($order->status === 'refunded') {
            $context->bot->answerCallbackQuery(text: 'این سفارش قبلاً بازپرداخت شده است.', show_alert: true);

            return;
        }
        if ($order->status === 'active') {
            $context->bot->answerCallbackQuery(text: 'این سفارش فعال است و بازپرداخت نمی‌شود.', show_alert: true);

            return;
        }
        // A fast answer only — refundOrder() asks the same question again under the row lock.
        if ($order->status === 'provisioning') {
            $context->bot->answerCallbackQuery(text: 'سرویس این سفارش همین حالا در حال ساخت است؛ چند لحظه بعد نتیجه را ببینید.', show_alert: true);

            return;
        }

        // Say what actually happened. This used to answer «بازپرداخت انجام شد ✅» whatever came back,
        // so an order with nothing to refund — a gift service, a 100٪ discount, anything that never
        // had a confirmed payment — reported money moving that never moved: «بازپرداخت هم زدم، پولش
        // نزد به کاربر». For those the honest answer also has to say what IS left to do, because the
        // customer is still standing there without the service they were promised.
        $result = ProvisionAccountJob::refundOrder($order);

        [$alert, $note] = match ($result) {
            ProvisionAccountJob::REFUNDED => [
                'بازپرداخت انجام شد ✅',
                "↩️ سفارش «{$order->tracking_number}» بازپرداخت شد و مبلغ به کاربر برگشت.",
            ],
            ProvisionAccountJob::ALREADY_REFUNDED => [
                'این سفارش قبلاً بازپرداخت شده است.',
                null,
            ],
            // Built (or being built) after all — the customer has a service, so this is a normal
            // refund now, and that one also switches the service off.
            ProvisionAccountJob::IN_PROGRESS => [
                'سرویس این سفارش در حال ساخت است یا ساخته شده؛ این دکمه بازپرداخت نمی‌کند. در صورت نیاز از «♻️ بازپرداخت» با کد پیگیری اقدام کنید.',
                null,
            ],
            // The panel already took the gigabytes or the period: this button would return the money
            // and leave them on the service. Finishing the order is the retry; settling it is «♻️».
            ProvisionAccountJob::ADD_ON_APPLIED => [
                'تمدید یا افزودنیِ این سفارش روی پنل اعمال شده و این دکمه آن را پس نمی‌گیرد. «🔄 تلاش مجدد» را بزنید تا سفارش کامل شود؛ اگر بازپرداخت لازم است، بعد از آن «♻️ بازپرداخت» با کد پیگیری.',
                null,
            ],
            // The customer paid nothing (a 100٪ code), but the sale billed the reseller wholesale.
            ProvisionAccountJob::WHOLESALE_RETURNED => [
                'سفارش لغو شد ✅ مشتری مبلغی نپرداخته بود؛ هزینهٔ عمده‌ای که از اعتبار نماینده کسر شده بود برگشت.',
                "↩️ سفارش «{$order->tracking_number}» لغو شد. مشتری پرداختی نداشت، پس مبلغی به او برنگشت؛ هزینهٔ عمدهٔ نماینده به اعتبارش برگشت.",
            ],
            default => [
                'این سفارش پرداختی نداشته (مبلغ ۰ یا بدون پرداخت تأییدشده)، پس چیزی برای بازگشت نیست. با «🔄 تلاش مجدد» سرویس را دوباره بسازید.',
                "ℹ️ سفارش «{$order->tracking_number}» پرداختی نداشت، پس بازپرداختی هم انجام نشد — سرویس همچنان ساخته نشده است.",
            ],
        };

        $context->bot->answerCallbackQuery(text: $alert, show_alert: true);
        if ($note !== null) {
            try {
                $context->bot->editMessageText(text: $note);
            } catch (Throwable) {
            }
        }
    }

    /** Re-run provisioning for a failed (paid) order — tappable by the order's own customer or an admin. */
    public function retryProvisioning(BotContext $context, int $orderId): void
    {
        $user = $context->user();
        $order = Order::where('tenant_id', $context->tenant->id)->find($orderId);
        if (! $order) {
            $context->bot->answerCallbackQuery(text: 'سفارش یافت نشد.', show_alert: true);

            return;
        }
        $isOwner = (int) $order->bot_user_id === (int) $user->id;
        $isAdmin = $this->guards->isAdmin($context->tenant, (int) $context->bot->userId());
        if (! $isOwner && ! $isAdmin) {
            $context->bot->answerCallbackQuery(text: 'اجازه ندارید.', show_alert: true);

            return;
        }
        if (in_array($order->status, ['active', 'refunded'], true)) {
            $context->bot->answerCallbackQuery(text: $order->status === 'active' ? 'این سفارش قبلاً فعال شده است.' : 'این سفارش بازپرداخت شده است.', show_alert: true);

            return;
        }
        // The customer's button sits under a FAILURE message. On an order still queued or being built,
        // a second run re-applies a renewal or a move that may already have landed — the admin's call.
        if (! $isAdmin && $order->status !== 'failed') {
            $context->bot->answerCallbackQuery(text: 'این سفارش در حال انجام است؛ چند لحظه بعد نتیجه را ببینید.', show_alert: true);

            return;
        }
        // Only what was PAID for is built. The callback is the customer's to tap, so it is the
        // customer's to forge: `provretry:<id>` on an order still `pending` — an invoice opened and
        // never paid — dispatched the job, which builds whatever the order says, and a free service
        // came out the other end. A paid order is paid/provisioning/failed;
        // a zero-amount pending order (a trial, a gift claim) never had anything to pay.
        if (! in_array($order->status, ['paid', 'provisioning', 'failed'], true)
            && ! ($order->status === 'pending' && (int) $order->amount <= 0)) {
            $context->bot->answerCallbackQuery(text: 'این سفارش هنوز پرداخت نشده است.', show_alert: true);

            return;
        }

        // A FAILED trial already gave its test back (ProvisionAccountJob::resetTrial), so re-running
        // it builds a test nobody counted — and one more besides, since the menu offers the returned
        // test again. The customer is sent to the menu, which counts it and checks every rule; an
        // admin's retry is their call, and is counted again before it runs.
        if (($order->meta['trial'] ?? false) && $order->status === 'failed') {
            if (! $isAdmin) {
                $context->bot->answerCallbackQuery(text: 'این تست ساخته نشد و از سهمیهٔ شما کم نشد؛ از «🎁 تست رایگان» دوباره بگیرید.', show_alert: true);

                return;
            }
            $this->recountTrial($order);
        }

        ProvisionAccountJob::dispatch($order->id);
        $context->bot->answerCallbackQuery(text: 'در حال تلاش مجدد… ⏳ نتیجه به‌زودی اعلام می‌شود.', show_alert: true);
        try {
            $context->bot->editMessageText(text: "⏳ تلاش مجدد برای ساخت سرویس «{$order->tracking_number}» آغاز شد؛ نتیجه اطلاع داده می‌شود.");
        } catch (Throwable) {
        }
    }

    /**
     * Stamp a failed trial's test back on its customer before an admin re-runs it — the mark
     * resetTrial() removed when it failed. Not checked against the allowance: the admin decided.
     *
     * Once per failure: the order leaves `failed` in the same transaction, and only the tap that
     * moved it stamps — a double tap (or two admins on the same alert) would otherwise count one
     * test twice. A later failure puts it back to `failed` and takes the mark off again.
     */
    private function recountTrial(Order $order): void
    {
        $panelId = ($order->meta['trial_panel_id'] ?? null) !== null ? (int) $order->meta['trial_panel_id'] : null;

        DB::transaction(function () use ($order, $panelId) {
            if (Order::whereKey($order->id)->where('status', 'failed')->update(['status' => 'paid']) !== 1) {
                return;
            }
            $locked = BotUser::whereKey($order->bot_user_id)->lockForUpdate()->first();
            $locked?->forceFill(['meta' => TrialPolicy::stamp($locked, $panelId)])->save();
        });
    }

    /** Admin taps «💸 عودت» on a failed-fulfilment alert → refund the order to whatever paid it. */
    public function refundFulfilment(BotContext $context, int $orderId): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $order = Order::where('tenant_id', $context->tenant->id)->whereKey($orderId)->first();
        if (! $order) {
            $context->bot->answerCallbackQuery(text: 'سفارش یافت نشد.', show_alert: true);

            return;
        }
        // Read the destination BEFORE the refund: it follows the rail that paid, so a
        // reseller-credit purchase goes back to credit rather than to a wallet.
        // Same resolver and rule as OrderService::refundToWallet(), so a reseller stock buy is
        // announced as going back to credit — which is where it goes.
        $paidByCredit = ($order->settlingPayment()?->rail === 'rcredit' || ($order->meta['reseller_buy'] ?? false))
            && app(OrderService::class)->resellerForRefund($order);
        $dest = $paidByCredit ? 'اعتبار نمایندگی کاربر' : 'کیف پول کاربر';

        if (app(OrderService::class)->refundToWallet($order)) {
            // A zero-priced sale (a 100٪ code) still billed its reseller wholesale; that is the only
            // money a refund of it moves, and «۰ تومان بازگردانده شد» would describe nothing.
            $context->bot->editMessageText(text: ((int) $order->amount > 0
                ? '✅ مبلغ '.number_format((int) $order->amount)." تومان به {$dest} بازگردانده شد."
                : '✅ سفارش لغو شد. مشتری پرداختی نداشت؛ هزینهٔ عمدهٔ نماینده به اعتبارش برگشت.')
                ."\n🏷 کد پیگیری: {$order->tracking_number}");
            $context->bot->answerCallbackQuery(text: 'عودت انجام شد.');
        } else {
            $context->bot->answerCallbackQuery(text: 'این سفارش قبلاً عودت شده یا قابل عودت نیست.', show_alert: true);
        }
    }

    /** Admin taps «🔄 تلاش مجدد» on a failed-fulfilment alert → re-run the gift/family/service build. */
    public function retryFulfilment(BotContext $context, int $orderId): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $order = Order::where('tenant_id', $context->tenant->id)->whereKey($orderId)->first();
        if (! $order) {
            $context->bot->answerCallbackQuery(text: 'سفارش یافت نشد.', show_alert: true);

            return;
        }
        $result = app(OrderService::class)->retryFulfilment($order);
        if ($result === 'busy') {
            $context->bot->answerCallbackQuery(text: 'ساخت سرویس همین حالا در حال انجام است؛ کمی صبر کنید.', show_alert: true);
        } elseif ($result === 'done') {
            $context->bot->editMessageText(text: "🔄 تلاش مجدد: سرویس/هدیه از قبل آماده است.\n🏷 کد پیگیری: {$order->tracking_number}");
            $context->bot->answerCallbackQuery(text: 'از قبل آماده بود.');
        } elseif ($result === 'started') {
            $context->bot->editMessageText(text: "🔄 تلاش مجدد شروع شد؛ سرویس در صف ساخت است.\n🏷 کد پیگیری: {$order->tracking_number}");
            $context->bot->answerCallbackQuery(text: 'شروع شد.');
        } else {
            $context->bot->answerCallbackQuery(text: 'تلاش مجدد ناموفق بود؛ جزئیات خطا ارسال شد.', show_alert: true);
        }
    }

    // ── Mass wallet credit (شارژ همگانی) ─────────────────────────────────
}
