<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Panels\PanelType;
use App\Services\MeteredBilling;
use App\Services\PricingService;
use App\Support\ConfigDelivery;
use App\Support\CopyButton;
use App\Support\DeviceMode;
use App\Support\EmergencyConfig;
use App\Support\FixedTerms;
use App\Support\FormAnswers;
use App\Support\Jalali;
use App\Support\LinkTrace;
use App\Support\LocationChange;
use App\Support\LoginCredential;
use App\Support\MoneyInFlight;
use App\Support\NextPlanRenewal;
use App\Support\Num;
use App\Support\PanelLeftovers;
use App\Support\PaymentKeyboard;
use App\Support\ProductKind;
use App\Support\ProRata;
use App\Support\RefundRequests;
use App\Support\Replacements;
use App\Support\ServicePersonalNote;
use App\Support\ServiceView;
use App\Support\ServiceWayForward;
use App\Support\StarSubscriptions;
use App\Support\SubscriptionLinks;
use App\Support\Switches;
use App\Support\Ui;
use App\Support\WgSubscriptionPage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * One service, as its owner sees it — usage, expiry, the link, and what can be done to it.
 *
 * The screen a customer opens most, and the one where every action names a resource by id from
 * callback data. That is why nothing here resolves an account directly: BotScreen::account() ties the
 * id to the person asking, in one place, because an ownership clause that must be remembered at
 * twelve call sites is one that will be forgotten at one of them.
 *
 * ── Pool-sold configs have no panel, and the screen says so ─────────────────────────────────
 *
 * A manual config comes from a pre-loaded pool and belongs to no panel, so there is nothing to renew,
 * revoke or top up — isPanelBacked() is what stops those buttons being offered, and the notice
 * explains why rather than leaving a customer tapping something that quietly fails.
 */
class ServiceScreen extends BotScreen
{
    /**
     * «⏸ غیرفعال» inside the customer's «⚙️ مدیریت سرویس». On by default; off, a customer cannot pause a
     * service — but one they already paused keeps its «▶️ فعال‌سازی», so nobody is left stuck.
     */
    public const PAUSE_SWITCH = 'service_pause';

    public function askName(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        $user = $context->user();
        $this->wizard->arm($user, "svcname:{$accountId}");
        $context->bot->editMessageText(text: 'نام دلخواه برای این سرویس را بفرستید:', reply_markup: $this->stepKeyboard($user));
        $context->bot->answerCallbackQuery();
    }

    public function saveName(BotContext $context, BotUser $user, string $payload, string $text): void
    {
        $account = Account::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->find((int) $payload);
        if (! $account) {
            $context->bot->sendMessage(text: 'سرویس یافت نشد.', reply_markup: $this->backTo('menu:services'));

            return;
        }
        $account->update(['meta' => array_merge($account->meta ?? [], ['label' => Ui::label($text, 40)])]);
        $context->bot->sendMessage(
            text: '✅ نام سرویس تغییر کرد.',
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "svc:{$account->id}")),
        );
    }

    /**
     * «📝 یادداشت» — a free-text note the owner keeps on their own service.
     *
     * One step, cancelable, and owned: account() ties the id to the person tapping, and saveNote()
     * re-checks it against the person TYPING, because the step's payload is just a number.
     */
    public function askNote(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        $user = $context->user();
        $current = ServicePersonalNote::plain($account);
        $this->wizard->arm($user, "svcnote:{$accountId}");
        $lines = $current !== null ? ["یادداشت فعلی:\n{$current}", ''] : [];
        $lines[] = 'متن یادداشت را بفرستید (حداکثر '.Num::persian((string) ServicePersonalNote::MAX).' کاراکتر). فقط خودتان آن را می‌بینید.';
        $context->bot->editMessageText(
            text: Ui::screen('📝 یادداشت سرویس «'.Ui::accountName($account).'»', ...$lines),
            reply_markup: $this->stepKeyboard($user),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveNote(BotContext $context, BotUser $user, string $payload, string $text): void
    {
        // Owner-scoped on the TYPIST, not only on whoever armed the step: the payload is a bare id.
        $account = Account::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->find((int) $payload);
        if (! $account) {
            $context->bot->sendMessage(text: 'سرویس یافت نشد.', reply_markup: $this->backTo('menu:services'));

            return;
        }
        $clipped = ServicePersonalNote::wouldClip($text);
        if (ServicePersonalNote::write($account, $text) === null) {
            $this->reask($context, $user, "svcnote:{$account->id}", 'یادداشت خالی است. متن یادداشت را بفرستید:');

            return;
        }
        $context->bot->sendMessage(
            text: '✅ یادداشت ذخیره شد.'
                .($clipped ? "\n✂️ متن بیش از ".Num::persian((string) ServicePersonalNote::MAX).' کاراکتر بود و کوتاه شد.' : ''),
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "svc:{$account->id}")),
        );
    }

    public function confirmDeleteNote(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        $note = ServicePersonalNote::plain($account);
        if ($note === null) {
            $context->bot->answerCallbackQuery(text: 'این سرویس یادداشتی ندارد.', show_alert: true);

            return;
        }
        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف یادداشت', $note, '', 'حذف شود؟'),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "svcnotedelok:{$account->id}"))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "svcmore:{$account->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function deleteNote(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        ServicePersonalNote::clear($account);
        $context->bot->answerCallbackQuery(text: 'یادداشت حذف شد 🗑');
        $this->detail($context, $account->id);
    }

    /** Said on both halves of the delete, so the wording cannot drift between them. */
    private const REFUND_PENDING = 'برای این سرویس درخواست بازگشت وجه ثبت شده و در انتظار بررسی است؛ تا تعیین نتیجه قابل حذف نیست.';

    /**
     * A service with an open refund request must not be deleted by its owner.
     *
     * Not a nicety: deleting it detaches the account from the request, and the unused share can then
     * no longer be measured — so «request a refund, then delete the service» would leave the operator
     * with only «بازگشت کل مبلغ» to offer on a service the customer had used half of. The money hole
     * is small per case and entirely reliable, which is the kind that gets shared.
     */
    private function awaitingRefund(Account $account): bool
    {
        $existing = RefundRequests::existing($account);

        return $existing !== null && $existing->isPending();
    }

    /**
     * Refuse the delete while an order is holding money for this service — and say which, and where to ask.
     *
     * A renewal whose receipt is waiting, or one already paid and being built, looks its service up
     * by id when it runs. Deleting the service first turns the customer's own payment into a failure
     * loop and a refund hours later. A screen rather than an alert,
     * because the customer needs the way to support, and an alert cannot carry a button.
     */
    private function refuseWhileMoneyInFlight(BotContext $context, Account $account): bool
    {
        $order = MoneyInFlight::orderFor($account);
        if ($order === null) {
            return false;
        }

        $context->bot->answerCallbackQuery();
        $context->bot->editMessageText(
            text: MoneyInFlight::customerRefusal($order),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🆘 پشتیبانی', callback_data: 'menu:support'))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "svc:{$account->id}")),
        );

        return true;
    }

    /**
     * «درخواست بازگشت وجه» — the customer's side of a refund.
     *
     * Before this, the only way to ask was a ticket: the customer described a service in prose, and
     * an operator went looking for the order. So the commonest money question in the shop was the
     * one with no path through the bot, and it arrived as free text at whatever hour it was written.
     *
     * The customer is shown the ESTIMATE, not a promise. ProRata's figure is what the operator will
     * be offered as the default, and saying it out loud here is what stops «۱۰۰ هزار دادم، پس ۱۰۰
     * هزار بده» — but the decision, and whether it is the unused share or the whole price, is the
     * shop's. The wording says so.
     */
    public function refundRequest(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }

        if (($refusal = RefundRequests::refusal($context->tenant, $account)) !== null) {
            $context->bot->editMessageText(
                text: Ui::screen('♻️ درخواست بازگشت وجه', $refusal),
                reply_markup: $this->backTo("svc:{$account->id}", '🔙 بازگشت'),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        $order = RefundRequests::refundableOrder($account);
        $split = ProRata::unused($account, $order);
        $window = RefundRequests::windowDays($context->tenant);

        $lines = [
            Ui::field('📦', 'سرویس', e(Ui::accountName($account))),
            Ui::field('💰', $order->type === 'renew' ? 'مبلغ پرداختی (آخرین تمدید)' : 'مبلغ پرداختی', Ui::toman((int) $order->amount)),
            '',
            ...$split['lines'],
            Ui::field('♻️', 'مبلغ تخمینی بازگشت', Ui::toman($split['refund'])),
            '',
            'با ثبت درخواست، سرویس شما پس از تأیید فروشنده حذف می‌شود و مبلغ به کیف پول شما اضافه می‌گردد.',
            'مبلغ بالا تخمینی است و بر اساس بخش مصرف‌نشدهٔ سرویس حساب شده؛ تصمیم نهایی با فروشنده است.',
        ];
        if ($window > 0) {
            $lines[] = 'مهلت درخواست: تا '.Num::persian((string) $window).' روز پس از خرید.';
        }

        $context->bot->editMessageText(
            text: Ui::screen('♻️ درخواست بازگشت وجه', ...$lines),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✍️ ثبت درخواست', callback_data: "svcrefgo:{$account->id}", style: Ui::CONFIRM))
                ->addRow(InlineKeyboardButton::make('↩️ انصراف', callback_data: "svcmore:{$account->id}")),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** Ask why. One field, one prompt, cancelable — and the answer is what the operator reads first. */
    public function askRefundReason(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        if (! RefundRequests::allowed($context->tenant, $account)) {
            $context->bot->answerCallbackQuery(text: 'این درخواست در حال حاضر امکان‌پذیر نیست.', show_alert: true);

            return;
        }

        $user = $context->user();
        $this->wizard->arm($user, "refreqwhy:{$account->id}");
        $context->bot->editMessageText(
            text: "✍️ دلیل درخواست\n━━━━━━━━━━━━━━\nکوتاه بنویسید چرا می‌خواهید مبلغ برگردد؛ همین متن برای فروشنده ارسال می‌شود:",
            reply_markup: $this->stepKeyboard($user),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveRefundReason(BotContext $context, BotUser $user, string $payload, string $reason): void
    {
        $account = Account::where('tenant_id', $context->tenant->id)
            ->where('bot_user_id', $user->id)
            ->find((int) $payload);

        if (! $account) {
            $context->bot->sendMessage(text: 'این سرویس پیدا نشد.', reply_markup: $this->backTo('menu:services', '🔙 بازگشت'));

            return;
        }

        $reason = Ui::clip($reason, 500);
        if ($reason === '') {
            $this->wizard->arm($user, "refreqwhy:{$account->id}");
            $context->bot->sendMessage(text: '❌ دلیل خالی بود. یک توضیح کوتاه بفرستید:', reply_markup: $this->stepKeyboard($user));

            return;
        }

        // Re-checked here, not only on the button: the prompt sits on the customer's phone, and the
        // window can expire — or the shop can switch the whole feature off — between the two.
        if (($refusal = RefundRequests::refusal($context->tenant, $account)) !== null) {
            $context->bot->sendMessage(text: '❌ '.$refusal, reply_markup: $this->backTo("svc:{$account->id}", '🔙 بازگشت'));

            return;
        }

        $request = RefundRequests::file($account, $user, $reason);

        $context->bot->sendMessage(
            text: Ui::screen('✅ درخواست ثبت شد',
                'درخواست بازگشت وجه شما برای فروشنده ارسال شد.',
                'نتیجه از همین‌جا به شما اطلاع داده می‌شود.',
            ),
            reply_markup: $this->backTo("svc:{$account->id}", '🔙 بازگشت'),
        );

        app(RefundRequestScreen::class)->notifyShop($context->tenant, $request);
    }

    public function confirmDelete(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        if ($this->awaitingRefund($account)) {
            $context->bot->answerCallbackQuery(text: self::REFUND_PENDING, show_alert: true);

            return;
        }
        if ($this->refuseWhileMoneyInFlight($context, $account)) {
            return;
        }
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "svcdelok:{$accountId}"))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "svcmore:{$accountId}"));
        $context->bot->editMessageText(
            text: "⚠️ حذف سرویس\n\nبا حذف، اتصال شما قطع می‌شود و این کار قابل بازگشت نیست (حتی اگر زمان یا حجم باقی مانده باشد). مطمئنید؟",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        // Asked again on the confirmation, not only on the button that opened it: the confirm sits on
        // the customer's phone, and a request made in between must still stop the delete.
        if ($this->awaitingRefund($account)) {
            $context->bot->answerCallbackQuery(text: self::REFUND_PENDING, show_alert: true);

            return;
        }
        // Same reason, same double check: a renewal receipt sent between the two taps is money the
        // shop has to act on, and the service it renews has to still be there when they do.
        if ($this->refuseWhileMoneyInFlight($context, $account)) {
            return;
        }
        $context->bot->answerCallbackQuery(text: 'در حال حذف...');

        $adopted = $this->remove($account, (int) $context->bot->userId(), 'customer deleted it from «سرویس‌های من»');
        $context->bot->editMessageText(
            // An adopted service was on the seller's panel before the bot knew about it, so removing
            // it from the shop does not remove it from there. Said out loud rather than implied:
            // «حذف شد» about an account that is still live is the sentence a customer repeats to
            // support a week later.
            text: $adopted
                ? "🗑 سرویس از حساب شما حذف شد.\nℹ️ این سرویس روی سرور فروشنده ساخته شده بود و از آنجا حذف نمی‌شود."
                : '🗑 سرویس شما حذف شد.',
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:services')),
        );
    }

    /** What «🧹 حذف سرویس‌های تمام‌شده» takes: out of time, or out of volume. */
    public const FINISHED = ['expired', 'limited'];

    // shortcut: 10 per tap, each a panel call inside this request; the rest on the next tap — a queued job if resellers holding hundreds use it.
    private const CLEAN_BATCH = 10;

    /** «🧹 حذف سرویس‌های تمام‌شده» — say how many, and that a deleted service cannot be renewed. */
    public function confirmClean(BotContext $context): void
    {
        $count = $context->user()->accounts()->whereIn('status', self::FINISHED)->count();
        if ($count === 0) {
            $context->bot->answerCallbackQuery(text: 'سرویس تمام‌شده‌ای ندارید.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('🧹 حذف سرویس‌های تمام‌شده',
                Num::persian((string) $count).' سرویس منقضی یا تمام‌حجم دارید.',
                '',
                'سرویس حذف‌شده دیگر تمدید نمی‌شود و حجم اضافه هم نمی‌گیرد؛ برای ادامه باید سرویس تازه بخرید. این کار قابل بازگشت نیست.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، همه حذف شوند', callback_data: 'svccleanok'))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'menu:services')),
        );
        $context->bot->answerCallbackQuery();
    }

    /** Delete the customer's finished services, with the single delete's guards on each one. */
    public function clean(BotContext $context): void
    {
        $user = $context->user();
        // A double tap on the confirm would run twice over the same rows: two panel calls and two
        // deletion records for every service.
        $lock = Cache::lock('svcclean:'.$user->id, 120);
        if (! $lock->get()) {
            $context->bot->answerCallbackQuery(text: 'در حال حذف...');

            return;
        }
        $context->bot->answerCallbackQuery(text: 'در حال حذف...');

        $deleted = 0;
        $held = 0;
        $adopted = 0;
        try {
            $accounts = $user->accounts()->whereIn('status', self::FINISHED)->orderBy('id')->get();
            foreach ($accounts as $account) {
                if ($deleted >= self::CLEAN_BATCH) {
                    break;
                }
                // Kept for the reasons the single delete refuses: a refund still being decided, or a
                // renewal paid for it that looks the service up by id when it runs.
                if ($this->awaitingRefund($account) || MoneyInFlight::orderFor($account) !== null) {
                    $held++;

                    continue;
                }
                $adopted += $this->remove($account, (int) $context->bot->userId(), 'customer deleted it with «🧹 حذف سرویس‌های تمام‌شده»') ? 1 : 0;
                $deleted++;
            }
        } finally {
            $lock->release();
        }

        $more = $accounts->count() > $deleted + $held;
        $kb = InlineKeyboardMarkup::make();
        if ($more) {
            $kb->addRow(InlineKeyboardButton::make('🧹 حذف بقیه', callback_data: 'svcclean'));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:services'));

        $context->bot->editMessageText(
            text: Ui::screen('🧹 حذف سرویس‌های تمام‌شده', ...array_values(array_filter([
                '🗑 '.Num::persian((string) $deleted).' سرویس حذف شد.',
                $held > 0 ? 'ℹ️ '.Num::persian((string) $held).' سرویس به‌خاطر درخواست بازگشت وجه یا پرداختِ در جریان حذف نشد.' : null,
                $adopted > 0 ? 'ℹ️ سرویس‌هایی که روی سرور فروشنده ساخته شده بودند فقط از حساب شما حذف شدند.' : null,
                $more ? 'چند سرویس دیگر هم مانده؛ «🧹 حذف بقیه» را بزنید.' : null,
            ]))),
            reply_markup: $kb,
        );
    }

    /**
     * Panel first, then the deletion record, then the row — the order every delete in the app keeps.
     *
     * @return bool whether the service was adopted (it stays on the seller's panel; only the row goes)
     */
    private function remove(Account $account, int $actor, string $why): bool
    {
        $onPanel = false;
        try {
            $onPanel = $account->deleteOnPanel();
        } catch (Throwable $e) {
            report($e);
            PanelLeftovers::remember($account, 'customer', $e);
        }

        $adopted = $account->panel && ! $account->builtByBot();
        MoneyInFlight::recordDeletion($account, 'customer', $actor, $why, ['panel_deleted' => $onPanel]);
        $account->delete();

        return $adopted;
    }

    /**
     * Can this service take a panel-side change (renew / add volume / add time / add users)?
     * False for a pool-sold config, which has no panel behind it. Checked at every point of
     * SALE — taking payment for a change that can never be pushed is the actual harm; the
     * provisioning service only gets to refuse it after the customer has already been charged.
     */
    public function detail(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }

        // A ready product is not a connection, and the card that describes one is wrong for it:
        // «📊 مصرف: ۰ GB از نامحدود» over a Spotify account is a number that means nothing, and
        // «🧩 تغییر لوکیشن» is a button that cannot do anything. Drawn by its own renderer.
        if (ProductKind::isProduct($account->order?->plan)) {
            $this->productCard($context, $account);

            return;
        }

        $used = round($account->used_traffic_bytes / 1073741824, 2);
        $limit = $account->usageCapLabel();
        $metered = MeteredBilling::planFor($account) !== null;
        $devices = (int) ($account->ip_limit ?? 0);
        // «کاربر» (IP) or «دستگاه (HWID)» by what the panel really enforces — see DeviceMode.
        $deviceLine = DeviceMode::customerLine($account, $devices)
            .NextPlanRenewal::serviceLine($account);

        // The panel username — «ali_6788755» — under a customer's own label for the service. It is
        // the string support asks for and the one the service is filed under on the panel, so it is
        // worth a line whenever the name shown above it is not already that string.
        $subName = $account->external_id && Ui::accountName($account) !== $account->external_id
            ? '🔖 نام اشتراک: '.$account->external_id."\n"
            : '';

        // Which nodes this service is on. A customer's services are named for their panel account,
        // and that name is unique per panel — so somebody with a service on several nodes sees the
        // same name on each and, without this line, no way to tell which screen they are on.
        //
        // Every location, not just one. A service sold under «📦 همهٔ تیک‌های پلن» is built on three
        // or five inbounds and this line named exactly one of them — the node the selector happened
        // to settle on — so a customer holding five configs was shown a single server and reasonably
        // concluded the other four belonged to something else. The list comes from what the panel
        // reported at creation (accounts.location_refs), so it stays right after the plan's ticks
        // are edited.
        $names = $account->locationNames();
        $where = match (true) {
            $names === [] => '',
            count($names) === 1 => '🌍 سرور: '.$names[0]."\n",
            default => '🌍 سرورها ('.Num::persian((string) count($names)).'): '.implode('، ', $names)."\n",
        };

        // The dot says «👻», and a dot is not an explanation. A customer looking at a service whose
        // expiry is months away needs to be told, in words, that the numbers above are the last ones
        // the server reported and that renewing is refused — otherwise the first they hear of it is
        // the renew button saying no. Deliberately not phrased as their fault or their problem to
        // solve: the shop's support is the only party that can put it back.
        $vanished = $account->hasVanished()
            ? "\n\n👻 این سرویس روی سرور پیدا نمی‌شود. مصرف و تاریخ بالا آخرین چیزی است که سرور گزارش کرده"
                ."\nو تا وقتی برنگردد، تمدید انجام نمی‌شود تا بابت سرویسی که وجود ندارد پولی کسر نشود."
                ."\nلطفاً از «🎫 پشتیبانی» به ما اطلاع دهید."
            : '';

        $text = '📦 سرویس: '.Ui::accountName($account)."\n".$subName.$where."\n"
            .Ui::accountDot($account).' وضعیت: '.Ui::accountStatus($account)."\n"
            .($metered
                ? $this->meteredLines($context, $account)
                : "📊 مصرف: {$used} GB از {$limit}\n".$this->usageBar($account))
            .ServiceView::expiryLine($account).$deviceLine
            ."\n".$this->lastConnectLine($account)
            .$this->autoRenewLine($context, $account)
            .StarSubscriptions::line($account)
            .(($note = ServicePersonalNote::plain($account)) !== null ? "\n\n📝 یادداشت شما:\n{$note}" : '')
            .$vanished;

        // Whether this SERVER still sells the two add-ons. A pool-sold config has no panel and keeps
        // its buttons, which refuse with the «no panel» reason the customer needs to hear instead.
        // A fair-use service is sold as unlimited, so there is no extra volume to offer it.
        $sellsGb = ($account->panel === null || ($account->panel->sellsExtraGb() && $account->panel->acceptsWrites())) && ! $account->isFairUse();
        // …and extra days only on a service that has, or is waiting for, an end date: unlimited time
        // has nothing to extend (see ServiceTopUpScreen::timeless()).
        $sellsDays = $account->panel === null
            || ($account->panel->sellsExtraDays() && $account->panel->acceptsWrites() && ($account->expires_at || $account->starts_on_first_use) && ! FixedTerms::partialTimeBlocked($account));

        $autoRenew = (bool) ($account->meta['auto_renew'] ?? false);
        // Concurrent-connection limit is a 3x-ui capability; only offer "buy extra user" for a
        // 3x-ui service that already has a finite limit (adding users to an unlimited one is moot).
        $supportsUsers = (bool) $account->panel?->supportsIpLimit()
            && (int) ($this->source($context)->branding['price_per_user'] ?? 0) > 0
            && (int) ($account->ip_limit ?? 0) >= 1;

        // Four rows, whatever the service is (menu redesign): the link and how to use it, renew, the
        // two add-ons, and one door to everything else — «⚙️ مدیریت سرویس». Nothing a customer needs
        // every week is behind that door; nothing they need once a year is in front of it.
        $kb = InlineKeyboardMarkup::make();
        // Beside the link, the way to USE it: which app for this device, the steps, the fallback.
        // Only for a service with a subscription link, which is what the guide hands to an app.
        str_starts_with((string) $account->subscription_url, 'http')
            ? $kb->addRow(
                InlineKeyboardButton::make('🔗 لینک و QR', callback_data: "svclink:{$account->id}"),
                InlineKeyboardButton::make('🧭 راهنمای اتصال', callback_data: "cguide:{$account->id}"),
            )
            : $kb->addRow(InlineKeyboardButton::make(
                // A username + password service has no link or QR to «get»: the same button resends the credentials.
                LoginCredential::in((array) ($account->configs ?? [])) !== null ? '🔐 اطلاعات اتصال' : '🔗 لینک و QR',
                callback_data: "svclink:{$account->id}",
            ));

        // An unlimited service has no cap to raise, so don't offer to sell one. Every variant is
        // spelled out as literal addRow() calls so BotUiIntegrityTest's source scan keeps checking
        // their row widths — building the row into a spread array hides it from that guard.
        if ($metered) {
            // Topping up the wallet IS the top-up here, and it is the only one that keeps the service
            // running — «حجم اضافه» would sell a cap to a service that has none. The button is built
            // once and placed either way round: two literal PRIMARY buttons in one keyboard is the
            // fault BotUiIntegrityTest exists to catch, even in branches that cannot both run.
            $wallet = InlineKeyboardButton::make('👛 شارژ کیف پول', callback_data: 'menu:wallet', style: Ui::PRIMARY);
            if ($sellsDays) {
                $kb->addRow($wallet, InlineKeyboardButton::make('📅 زمان اضافه', callback_data: "svcaddtime:{$account->id}"));
            } else {
                $kb->addRow($wallet);
            }
        } else {
            // The server sells no add-on for this service: renewal is the whole offer, which is what
            // a seller closing them is asking for. A live-looking button that answers «فعال نیست»
            // on every tap is worse than no button. See Panel::sellsExtraGb().
            $kb->addRow(InlineKeyboardButton::make('🔄 تمدید', callback_data: "svcrenew:{$account->id}"));
            if ((float) ($account->data_limit_gb ?? 0) > 0 && $sellsGb && $sellsDays) {
                $kb->addRow(
                    InlineKeyboardButton::make('➕ حجم اضافه', callback_data: "svctraffic:{$account->id}"),
                    InlineKeyboardButton::make('📅 زمان اضافه', callback_data: "svcaddtime:{$account->id}"),
                );
            } elseif ((float) ($account->data_limit_gb ?? 0) > 0 && $sellsGb) {
                $kb->addRow(InlineKeyboardButton::make('➕ حجم اضافه', callback_data: "svctraffic:{$account->id}"));
            } elseif ($sellsDays) {
                $kb->addRow(InlineKeyboardButton::make('📅 زمان اضافه', callback_data: "svcaddtime:{$account->id}"));
            }
        }

        // …and on a server that cannot extend a user at all, the renew button goes entirely — by
        // the same rule the branches above follow. Done as a filter rather than another arm on that
        // chain because it is orthogonal to which ADD-ONS are sold: every branch can offer it.
        // The same answer ServiceWayForward gives the out-of-volume notice — the shop's «تمدید» switch,
        // a server that renews — so the card and the
        // notice can never disagree about whether «🔄 تمدید» leads anywhere.
        if (! ServiceWayForward::renews($account)) {
            $kb->inline_keyboard = array_values(array_filter(array_map(
                fn (array $row) => array_values(array_filter(
                    $row,
                    fn ($b) => ($b->callback_data ?? null) !== "svcrenew:{$account->id}",
                )),
                $kb->inline_keyboard,
            ), fn (array $row) => $row !== []));
        }

        // A service that ran out — of volume or of time — on a server that neither renews it nor sells
        // it more has one way forward left, and the card says so rather than ending in silence
        // (ServiceWayForward). Asked of what was actually drawn above, so it can never sit beside a
        // button that does continue the service.
        if (in_array($account->status, ['limited', 'expired'], true)) {
            // Extra TIME continues an expired service, not one whose volume is spent.
            $continues = ["svcrenew:{$account->id}", "svctraffic:{$account->id}"];
            if ($account->status === 'expired') {
                $continues[] = "svcaddtime:{$account->id}";
            }
            $drawn = array_map(fn ($b) => $b->callback_data ?? null, array_merge(...array_values($kb->inline_keyboard ?: [[]])));
            if (array_intersect($continues, $drawn) === []) {
                $kb->addRow(ServiceWayForward::buyable($account)
                    ? InlineKeyboardButton::make('🛒 خرید سرویس جدید', callback_data: 'menu:buy')
                    : InlineKeyboardButton::make('🆘 پشتیبانی', callback_data: 'menu:support'));
            }
        }

        // Emergency config: only when this service is expired and the shop offers it — a lifeline so a
        // customer with no working VPN can get online just long enough to renew.
        if ($account->status === 'expired' && EmergencyConfig::policyFor($context->tenant)['enabled']) {
            $kb->addRow(InlineKeyboardButton::make('🆘 کانفیگ اضطراری', callback_data: "svcemg:{$account->id}"));
        }

        $kb
            ->addRow(InlineKeyboardButton::make('⚙️ مدیریت سرویس', callback_data: "svcmore:{$account->id}"))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:services'));

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** On-demand emergency config from an expired service (also offered proactively on expiry). */
    public function emergency(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        $status = EmergencyConfig::issue($context->tenant, $context->user());
        $context->bot->answerCallbackQuery(text: EmergencyConfig::message($status), show_alert: true);
    }

    /**
     * «⚙️ مدیریت سرویس» — everything about one service that is not «use it» or «extend it».
     *
     * One door from the card instead of a dozen buttons on it. Every row is gated exactly as it was
     * on the card: the panel's capabilities (extra users need a 3x-ui limit and a price, a location
     * move needs the shop's switch and a service the shop has not stopped), the shop's switches
     * (Stars, pause, refunds, replacements) and what the service is (a pool-sold config has a file,
     * a panel-backed one has a link to rotate). A button that only ever answers «فعال نیست» is not
     * drawn. «🗑 حذف سرویس» stays last and ALONE.
     */
    public function manage(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }

        $kb = InlineKeyboardMarkup::make();

        // WGPanel's own mobile page for this service — usage, days left, QR and the app links.
        if ($page = WgSubscriptionPage::button($account)) {
            $kb->addRow($page);
        }
        // Every link inside the subscription, on demand, and all of them as one copyable block. The
        // list matters most where the service stores none of its own — Sui and Marzneshin keep
        // `configs: []`, and a shop on «فقط لینک اشتراک» hands out only the sub — and is what lets a
        // customer whose app takes single configs get at them without asking support.
        $subList = $this->offersSubLinks($context, $account);
        $delivery = [];
        if ($subList) {
            $delivery[] = InlineKeyboardButton::make('🔗 همهٔ لینک‌های ساب', callback_data: "svcsub:{$account->id}:0");
        }
        // The copy reads the configs the service stores when it has them (no panel request at all),
        // and the subscription's links otherwise.
        if ($this->copiesStoredConfigs($account)) {
            $delivery[] = InlineKeyboardButton::make('📋 کپی همه کانفیگ‌ها', callback_data: "svccopy:{$account->id}");
        } elseif ($subList) {
            $delivery[] = InlineKeyboardButton::make('📋 کپی همه کانفیگ‌ها', callback_data: "svcsubcp:{$account->id}");
        }
        if ($delivery !== []) {
            $kb->addRow(...$delivery);
        }

        $autoRenew = (bool) ($account->meta['auto_renew'] ?? false);
        // Concurrent-connection limit is a 3x-ui capability; only offer "buy extra user" for a
        // 3x-ui service that already has a finite limit (adding users to an unlimited one is moot).
        $supportsUsers = (bool) $account->panel?->supportsIpLimit()
            && (int) ($this->source($context)->branding['price_per_user'] ?? 0) > 0
            && (int) ($account->ip_limit ?? 0) >= 1;

        $manage = [];
        // Short «✅/❌» state beats «: روشن/خاموش» — it survives a two-up row without wrapping.
        $manage[] = InlineKeyboardButton::make($autoRenew ? '🔁 تمدید خودکار ✅' : '🔁 تمدید خودکار ❌', callback_data: "svcauto:{$account->id}");
        // The Stars subscription beside it — the other way a service renews itself. Its state on the
        // button, and a way back for a cancel made here while the paid month still runs.
        $starSub = StarSubscriptions::of($account);
        if (StarSubscriptions::active($account)) {
            $manage[] = InlineKeyboardButton::make('⭐ اشتراک ماهانه ✅', callback_data: "svcstarsubx:{$account->id}");
        } elseif (($starSub['state'] ?? null) === StarSubscriptions::CANCELED && ($starSub['canceled_by'] ?? null) === 'bot'
            && isset($starSub['until']) && Carbon::parse($starSub['until'])->isFuture()) {
            $manage[] = InlineKeyboardButton::make('⭐ ادامهٔ اشتراک ماهانه', callback_data: "svcstarsubon:{$account->id}");
        } elseif (StarSubscriptions::offered($context->tenant, $account)) {
            $manage[] = InlineKeyboardButton::make('⭐ تمدید ماهانه با استارز', callback_data: "svcstarsub:{$account->id}");
        }
        if ($supportsUsers) {
            $manage[] = InlineKeyboardButton::make('👥 کاربر اضافه', callback_data: "svcusers:{$account->id}");
        }
        // Only when the shop allows moves at all — a live-looking button whose every tap answers
        // «فعال نیست» is worse than no button, and the switch exists for the seller who wants the
        // feature off except «مواقع خاص».
        // Nor on a service the shop stopped (Account::shopHold): a move rebuilds it as active.
        $shopHold = $account->shopHold();
        if (LocationChange::policyFor($context->tenant)['enabled'] && $shopHold === null) {
            $manage[] = InlineKeyboardButton::make('🧩 تغییر لوکیشن', callback_data: "svcmigrate:{$account->id}");
        }
        // Not on a service whose panel cannot change a running account (IBSng: no new password, no lock).
        $controls = $account->panel === null || $account->panel->controlsRunningAccounts();
        if ($controls) {
            $manage[] = InlineKeyboardButton::make('🔄 تعویض لینک', callback_data: "svcrevoke:{$account->id}");
        }
        $manage[] = InlineKeyboardButton::make('✏️ تغییر نام', callback_data: "svcrename:{$account->id}");
        // «⏸» only while the shop allows pausing — and a service the customer already paused keeps its
        // «▶️», so turning the switch off never strands one. Not on one the SHOP stopped: only what the
        // owner paused is theirs to resume (Account::shopHold), and a pool-sold config has no panel.
        $isDisabled = $account->status === 'disabled';
        if ($controls && $account->panel !== null && ($isDisabled ? $shopHold === null : ($account->status === 'active' && Switches::enabled($context->tenant, self::PAUSE_SWITCH)))) {
            // A pause asks first (confirmPause); a resume needs no second thought.
            $manage[] = InlineKeyboardButton::make($isDisabled ? '▶️ فعال‌سازی' : '⏸ غیرفعال', callback_data: $isDisabled ? "svcstatus:{$account->id}" : "svcpause:{$account->id}");
        }
        foreach (array_chunk($manage, 2) as $row) {
            $kb->addRow(...$row);
        }
        // The owner's own note: write it, or — once there is one — edit it or remove it.
        if (ServicePersonalNote::of($account) === null) {
            $kb->addRow(InlineKeyboardButton::make('📝 افزودن یادداشت', callback_data: "svcnote:{$account->id}"));
        } else {
            $kb->addRow(
                InlineKeyboardButton::make('📝 ویرایش یادداشت', callback_data: "svcnote:{$account->id}"),
                InlineKeyboardButton::make('🗑 حذف یادداشت', callback_data: "svcnotedelask:{$account->id}"),
            );
        }

        // Asking for the money back, when the shop offers it. Above the delete, and never beside it:
        // one of these two ends the service AND returns money, the other just ends it, and they must
        // not be a mis-tap apart. A request already made shows its own state instead of the button —
        // see RefundRequests::refusal().
        // A dead pre-made config is a stock problem, not a money one — and the customer should be
        // offered the cheaper remedy FIRST, above «بازگشت وجه», because for most of them it is also
        // the one they actually want: a working service rather than their money back.
        // A pool-sold item's attached file, on whichever card the account reached — see productCard().
        if (trim((string) ($account->meta['file_id'] ?? '')) !== '') {
            $kb->addRow(InlineKeyboardButton::make('📎 دریافت فایل', callback_data: "svcfile:{$account->id}"));
        }
        if (Replacements::allowed($context->tenant, $account)) {
            $kb->addRow(InlineKeyboardButton::make('🔁 درخواست تعویض', callback_data: "repask:{$account->id}"));
        } elseif (Replacements::applies($account) && ($pendingSwap = Replacements::existing($account))?->isPending()) {
            $kb->addRow(InlineKeyboardButton::make('⏳ درخواست تعویض: در انتظار بررسی', callback_data: "repask:{$account->id}"));
        }

        if (RefundRequests::allowed($context->tenant, $account)) {
            $kb->addRow(InlineKeyboardButton::make('♻️ درخواست بازگشت وجه', callback_data: "svcref:{$account->id}"));
        } elseif (RefundRequests::enabled($context->tenant) && ($pending = RefundRequests::existing($account)) !== null && $pending->isPending()) {
            $kb->addRow(InlineKeyboardButton::make('⏳ درخواست بازگشت وجه: در انتظار بررسی', callback_data: "svcref:{$account->id}"));
        }

        $kb
            ->addRow(InlineKeyboardButton::make('🗑 حذف سرویس', callback_data: "svcdelask:{$account->id}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "svc:{$account->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('⚙️ مدیریت سرویس', '📦 '.e(Ui::accountName($account)), '', $this->manageHint($account)),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** The one line under «⚙️ مدیریت سرویس» that says what state matters on it right now. */
    private function manageHint(Account $account): string
    {
        $lines = [];
        $lines[] = ($account->meta['auto_renew'] ?? false) ? '🔁 تمدید خودکار: روشن' : '🔁 تمدید خودکار: خاموش';
        if ($account->status === 'disabled') {
            $lines[] = '⏸ این سرویس غیرفعال است؛ زمان اعتبار آن همچنان می‌گذرد.';
        }

        return implode("\n", $lines);
    }

    /**
     * A ready product, as its buyer sees it.
     *
     * What a customer holding one actually needs: what it is, what they were given, until when, and
     * the two things they can do about it — ask for a replacement, or ask a person. Everything the
     * VPN card carries — usage, the link and QR, location change, add-ons — is either
     * meaningless here or a button that refuses, and a card full of buttons that refuse is how a
     * customer learns to stop tapping them.
     */
    private function productCard(BotContext $context, Account $account): void
    {
        $plan = $account->order?->plan;
        $configs = is_array($account->configs) ? $account->configs : [];
        $lines = [
            Ui::field('🛍', 'محصول', e((string) ($plan?->name ?? Ui::accountName($account)))),
            Ui::field('📅', 'اعتبار تا', $account->expires_at
                ? Jalali::date($account->expires_at)
                : 'بدون انقضا'),
        ];
        $warranty = Replacements::windowDays($account);
        if ($warranty > 0 && $account->created_at) {
            $until = $account->created_at->copy()->addDays($warranty);
            $lines[] = Ui::field('🛡', 'گارانتی تعویض', $until->isPast()
                ? 'به پایان رسیده'
                : 'تا '.Jalali::date($until));
        }

        // Their own answers, kept with the thing they bought — «کدام حساب را گفته بودم؟» is a
        // question a customer asks their service card, not their invoice from last month.
        if (($answers = FormAnswers::lines($account->order?->meta['answers'] ?? null, html: true)) !== []) {
            array_push($lines, '', ...$answers);
        }

        if (($note = ServicePersonalNote::html($account)) !== null) {
            array_push($lines, '', "📝 یادداشت شما:\n{$note}");
        }

        if ($configs !== []) {
            $lines[] = '';
            $lines[] = '<code>'.htmlspecialchars((string) $configs[0], ENT_QUOTES).'</code>';
        }

        $kb = InlineKeyboardMarkup::make();
        if ($configs !== []) {
            CopyButton::addTo($kb, CopyButton::for('📋 کپی', (string) $configs[0]));
        }
        // The file the seller attached to the stock item, re-sent on demand. «کانفیگی که خریدم پاک
        // شد» is a weekly event, and for a file the answer used to be a ticket.
        if (trim((string) ($account->meta['file_id'] ?? '')) !== '') {
            $lines[] = Ui::field('📎', 'فایل', e((string) ($account->meta['file_name'] ?? 'فایل سرویس')));
            $kb->addRow(InlineKeyboardButton::make('📎 دریافت فایل', callback_data: "svcfile:{$account->id}"));
        }
        if (Replacements::allowed($context->tenant, $account)) {
            $kb->addRow(InlineKeyboardButton::make('🔁 درخواست تعویض', callback_data: "repask:{$account->id}"));
        } elseif (Replacements::existing($account)?->isPending()) {
            $kb->addRow(InlineKeyboardButton::make('⏳ درخواست تعویض: در انتظار بررسی', callback_data: "repask:{$account->id}"));
        }
        if (RefundRequests::allowed($context->tenant, $account)) {
            $kb->addRow(InlineKeyboardButton::make('♻️ درخواست بازگشت وجه', callback_data: "svcref:{$account->id}"));
        }
        if (ServicePersonalNote::of($account) === null) {
            $kb->addRow(InlineKeyboardButton::make('📝 افزودن یادداشت', callback_data: "svcnote:{$account->id}"));
        } else {
            $kb->addRow(
                InlineKeyboardButton::make('📝 ویرایش یادداشت', callback_data: "svcnote:{$account->id}"),
                InlineKeyboardButton::make('🗑 حذف یادداشت', callback_data: "svcnotedelask:{$account->id}"),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('🆘 پشتیبانی', callback_data: 'menu:support'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:services'));

        $context->bot->editMessageText(
            text: Ui::screen('🛍 '.Ui::accountName($account), ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * «📎 دریافت فایل» — the product's attached file, again.
     *
     * By the file_id kept on the service, so it is exactly the file the seller stocked and exactly
     * what was delivered at the sale — not a new upload and not something re-read from the pool row,
     * which a replacement may since have retired.
     */
    public function sendFile(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }

        $fileId = trim((string) ($account->meta['file_id'] ?? ''));
        if ($fileId === '') {
            $context->bot->answerCallbackQuery(text: 'فایلی برای این سرویس ثبت نشده است.', show_alert: true);

            return;
        }

        try {
            $context->bot->sendDocument(
                document: $fileId,
                chat_id: (int) $context->bot->userId(),
                caption: '📎 '.((string) ($account->meta['file_name'] ?? '') ?: 'فایل سرویس'),
            );
            $context->bot->answerCallbackQuery(text: 'فایل فرستاده شد 📎');
        } catch (Throwable $e) {
            report($e);
            $context->bot->answerCallbackQuery(text: 'ارسال فایل ناموفق بود. از «🎫 پشتیبانی» بخواهید دوباره بفرستند.', show_alert: true);
        }
    }

    /**
     * «آخرین اتصال» — when the panel last reported this client online.
     *
     * SyncPanelAccountsJob has stamped `last_connect_at` on every pass for a long time, but the
     * only code that ever READ it was NotifyInactiveCommand's `whereNull`. It answers the single
     * most common support question — "is my config actually working?" — without a ticket, so it
     * belongs on the service card. Panels that expose no online list (Marzban/PasarGuard today)
     * simply never stamp it, hence the honest "not recorded" wording rather than "never connected".
     */
    private function lastConnectLine(Account $account): string
    {
        return ServiceView::lastConnect($account);
    }

    /**
     * What a metered service is costing, and how much further the wallet will carry it.
     *
     * The figure that matters is not «how much have I used» — a number with no cap to measure itself
     * against — but «how long can I keep going». So the balance is restated in gigabytes at this
     * service's own rate, which is the unit the customer is actually spending.
     */
    private function meteredLines(BotContext $context, Account $account): string
    {
        $billing = app(MeteredBilling::class);
        $rate = $billing->rateFor($account);
        $used = $account->used_traffic_bytes / MeteredBilling::BYTES_PER_GB;
        $balance = (int) $context->user()->wallet_balance;
        $left = $rate > 0 ? MeteredBilling::bytesFor($balance, $rate) / MeteredBilling::BYTES_PER_GB : 0;

        $lines = [
            '💳 نوع صورتحساب: مصرفی · هر گیگ '.Ui::toman($rate),
            '📊 مصرف تا این لحظه: '.Ui::gb($used).' گیگ',
            '🧾 هزینهٔ پرداخت‌شده: '.Ui::toman((int) $account->metered_spent),
            '👛 موجودی کیف پول: '.Ui::toman($balance).($rate > 0 ? ' (حدود '.Ui::gb($left).' گیگ)' : ''),
        ];

        if ($account->metered_suspended) {
            $lines[] = '⏸ سرویس به دلیل اتمام موجودی متوقف است؛ پس از شارژ خودکار وصل می‌شود.';
        }

        return implode("\n", $lines)."\n";
    }

    /** The usage line as a bar, for a service with a cap — the number above reads, the bar is seen. */
    private function usageBar(Account $account): string
    {
        $cap = (float) ($account->data_limit_gb ?? 0);
        // A fair-use service is SOLD as unlimited: its real cap is hidden on purpose (the card says
        // «نامحدود (مصرف منصفانه)», the mini app sends no limit), and a bar drawn against it would
        // tell the customer the number — «unlimited, ۸۰٪ full».
        if ($cap <= 0 || $account->isFairUse()) {
            return '';
        }

        return Ui::bar(($account->used_traffic_bytes / 1073741824) / $cap)."\n";
    }

    // ── «⏸ غیرفعال» / «▶️ فعال‌سازی» ────────────────────────────────────

    /**
     * «⏸ غیرفعال» asks first. One tap used to cut the customer's connection on the spot — and what it
     * does NOT do was said nowhere: the expiry keeps running while the service is paused, which is
     * exactly what a customer pausing to «save» days believes it stops. The pause itself is still
     * svcstatus (toggleStatus()), so old cards keep working.
     */
    public function confirmPause(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        if ($account->status === 'disabled') {
            $this->manage($context, $accountId);

            return;
        }

        // What flipStatus() would refuse is refused here, before the question: an old «⏸» must not
        // ask «مطمئنید؟» about a pause that cannot happen.
        $refusal = match (true) {
            ! $account->panel => 'این سرویس روی پنل نیست و وضعیتش قابل تغییر نیست.',
            ! Switches::enabled($context->tenant, self::PAUSE_SWITCH) => 'غیرفعال کردن سرویس در این فروشگاه امکان‌پذیر نیست.',
            $account->status !== 'active' => 'فقط سرویس فعال را می‌شود غیرفعال کرد.',
            ! $account->panel->controlsRunningAccounts() => 'روی این نوع سرویس، غیرفعال و فعال‌سازی از ربات ممکن نیست؛ از پشتیبانی بخواهید.',
            default => null,
        };
        if ($refusal !== null) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen(
                '⏸ غیرفعال کردن «'.$account->displayName().'»',
                'تا وقتی دوباره فعالش نکنید، این سرویس وصل نمی‌شود.',
                '',
                '⚠️ زمان سرویس در این مدت متوقف نمی‌شود؛ تاریخ انقضا همان می‌ماند و روزهای غیرفعال جبران نمی‌شوند.',
                '',
                'هر وقت خواستید، از «⚙️ مدیریت سرویس» همین سرویس «▶️ فعال‌سازی» را بزنید.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('⏸ بله، غیرفعال شود', callback_data: "svcstatus:{$account->id}"))
                ->addRow(InlineKeyboardButton::make('🔙 انصراف', callback_data: "svcmore:{$account->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function toggleStatus(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }

        $result = $this->flipStatus($context->tenant, $account);
        $context->bot->answerCallbackQuery(text: $result['message'], show_alert: ! $result['ok']);
        if ($result['ok']) {
            $this->manage($context, $accountId);
        }
    }

    /**
     * Pause the service if it is running, resume it if the customer paused it — the rules of the
     * «⏸ / ▶️» button without the Telegram around them.
     *
     * @return array{ok:bool, enabled:bool, message:string, code:?string} `enabled` is what the
     *                                                                    service is NOW; `code` names the refusal (no_panel, forbidden, hold, panel_error)
     */
    public function flipStatus(Tenant $tenant, Account $account): array
    {
        $enabled = $account->status !== 'disabled';
        if (! $account->panel) {
            return ['ok' => false, 'enabled' => $enabled, 'code' => 'no_panel', 'message' => 'این سرویس روی پنل نیست و وضعیتش قابل تغییر نیست.'];
        }
        $enable = $account->status === 'disabled';
        // An old card's «⏸» outlives the switch. Resuming is never refused here: a service the
        // customer paused before the shop turned this off must not be stuck that way.
        if (! $enable && ! Switches::enabled($tenant, self::PAUSE_SWITCH)) {
            return ['ok' => false, 'enabled' => $enabled, 'code' => 'forbidden', 'message' => 'غیرفعال کردن سرویس در این فروشگاه امکان‌پذیر نیست.'];
        }
        // Only what the OWNER paused is theirs to resume — see Account::shopHold().
        if ($enable && ($hold = $account->shopHold()) !== null) {
            return ['ok' => false, 'enabled' => $enabled, 'code' => 'hold', 'message' => self::shopHoldMessage($hold)];
        }
        // Only a service that is running may be paused: an expired or limited one is not «on» to turn off.
        if (! $enable && $account->status !== 'active') {
            return ['ok' => false, 'enabled' => $enabled, 'code' => 'not_active', 'message' => 'فقط سرویس فعال را می‌شود غیرفعال کرد.'];
        }
        if (! $account->panel->controlsRunningAccounts()) {
            return ['ok' => false, 'enabled' => $enabled, 'code' => 'unsupported', 'message' => 'روی این نوع سرویس، غیرفعال و فعال‌سازی از ربات ممکن نیست؛ از پشتیبانی بخواهید.'];
        }
        try {
            app(PanelAdapterFactory::class)->make($account->panel)->setEnabled($account->external_id, $enable);
            // When the pause started, so bot:paused-reminder can tell a customer three days later
            // that their expiry has been running the whole time. Cleared on resume — and the
            // reminder stamp with it, so a second pause is reminded about like the first.
            $account->update([
                'status' => $enable ? 'active' : 'disabled',
                'meta' => array_merge($account->meta ?? [], $enable
                    ? ['paused_at' => null, 'paused_reminded_at' => null]
                    : ['paused_at' => now()->toDateTimeString(), 'paused_reminded_at' => null]),
            ]);
        } catch (Throwable $e) {
            report($e);

            return ['ok' => false, 'enabled' => $enabled, 'code' => 'panel_error', 'message' => 'خطا در تغییر وضعیت سرویس. بعداً دوباره تلاش کنید.'];
        }

        return ['ok' => true, 'enabled' => $enable, 'code' => null, 'message' => $enable ? 'سرویس فعال شد ✅' : 'سرویس غیرفعال شد ⏸'];
    }

    /** What the customer is told when the shop, not they, stopped the service (Account::shopHold). */
    public static function shopHoldMessage(string $hold): string
    {
        return $hold === 'metered'
            ? 'این سرویس به دلیل اتمام موجودی کیف پول متوقف شده است. با شارژ کیف پول، سرویس خودکار دوباره وصل می‌شود.'
            : 'این سرویس از طرف فروشگاه متوقف شده (سفارش آن بازپرداخت شده است) و از اینجا فعال نمی‌شود. برای پیگیری با پشتیبانی در تماس باشید.';
    }

    public function toggleAutoRenew(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        $on = ! (bool) ($account->meta['auto_renew'] ?? false);
        if ($on) {
            $this->switchAutoRenewOn($context, $account);
        } else {
            $account->update(['meta' => array_merge($account->meta ?? [], ['auto_renew' => false])]);
            $context->bot->answerCallbackQuery(text: 'تمدید خودکار خاموش شد');
        }
        // The toggle lives in «⚙️ مدیریت سرویس», so that is where the customer lands again.
        $this->manage($context, $accountId);
    }

    /**
     * «🔁 روشن کردن تمدید خودکار» under the invitation sent after a hand-paid renewal (AutoRenewInvite).
     *
     * Only ever turns it ON — a second tap, or a tap after the customer already switched it on from the
     * card, must not flip it back off the way the toggle does. Same guards and same promise as the toggle
     * (switchAutoRenewOn); the message it sits under becomes the confirmation.
     */
    public function enableAutoRenew(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        if ($account->meta['auto_renew'] ?? false) {
            $context->bot->answerCallbackQuery(text: 'تمدید خودکار از قبل برای این سرویس روشن است ✅', show_alert: true);

            return;
        }
        // The invite's button outlives the service it was sent for: a service that has gone from the
        // panel, or is no longer running, is told so instead of «روشن شد» on something the cron
        // will never touch.
        if ($account->hasVanished() || ! in_array($account->status, ['active', 'limited'], true)) {
            $context->bot->answerCallbackQuery(text: 'این سرویس دیگر فعال نیست؛ تمدید خودکار برایش روشن نمی‌شود.', show_alert: true);

            return;
        }
        if (! $this->switchAutoRenewOn($context, $account)) {
            return;
        }

        $context->bot->editMessageText(
            text: "🔁 تمدید خودکار «{$account->displayName()}» روشن شد ✅\n━━━━━━━━━━━━━━\n"
                .$this->autoRenewVerdict($context, $account->fresh() ?? $account),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('📦 مشاهدهٔ سرویس', callback_data: "svc:{$account->id}")),
        );
    }

    /**
     * Switch auto-renew ON for one service, behind the guards both entry points share: one renewal
     * path at a time (a Stars subscription already renews it), and a service the cron could actually
     * renew — on a panel that takes a renewal. Answers the callback either way.
     *
     * @return bool whether it is now on
     */
    private function switchAutoRenewOn(BotContext $context, Account $account): bool
    {
        // One renewal path at a time: with a Stars subscription paying every month, a wallet renewal
        // on top would renew the service twice and take the money twice.
        if (StarSubscriptions::active($account)) {
            $context->bot->answerCallbackQuery(
                text: 'این سرویس با اشتراک ماهانه استارز تمدید می‌شود؛ برای تمدید از کیف پول، اول آن اشتراک را لغو کنید.',
                show_alert: true,
            );

            return false;
        }
        if (FixedTerms::neverAutoRenews($account)) {
            $context->bot->answerCallbackQuery(text: FixedTerms::NO_AUTO_RENEW_TIMELESS, show_alert: true);

            return false;
        }
        // No panel to extend (a pool-sold config), or a server that is not taking renewals right now:
        // «روشن شد» would be a promise the cron cannot keep.
        if ($account->panel === null || ! $account->panel->renewable() || FixedTerms::renewalRefusal($account) !== null) {
            // A panel whose admin quota is spent refuses writes only for now (PanelAdminLimits) —
            // «try again later» there; a server that does not renew at all says so plainly.
            $context->bot->answerCallbackQuery(
                text: $account->panel !== null && $account->panel->allowsRenew() && ! $account->panel->acceptsWrites()
                    ? 'سرور این سرویس فعلاً تغییری قبول نمی‌کند؛ کمی بعد دوباره امتحان کنید.'
                    : (PanelType::fixedPlan((string) $account->panel?->type)
                        ? 'این سرویس تمدید نمی‌شود؛ پس از پایان آن، سرویس جدید بخرید. برای همین تمدید خودکار هم برایش روشن نمی‌شود.'
                        : 'تمدید این سرویس فعلاً ممکن نیست، برای همین تمدید خودکار هم برایش روشن نمی‌شود.'),
                show_alert: true,
            );

            return false;
        }
        if (! Switches::enabled($context->tenant, 'payment_wallet')
            || ! PaymentKeyboard::allowsRailFor($context->tenant, $context->user(), 'wallet')) {
            $context->bot->answerCallbackQuery(
                text: 'پرداخت از کیف پول در حال حاضر برای شما فعال نیست، برای همین تمدید خودکار روشن نمی‌شود.',
                show_alert: true,
            );

            return false;
        }
        $account->update(['meta' => array_merge($account->meta ?? [], ['auto_renew' => true])]);

        // Switching it ON is a promise about money, so the answer says whether the promise can be
        // kept. «روشن شد» on a wallet that cannot cover the renewal is the worst possible outcome:
        // the customer stops watching their expiry, and the cron's refusal reaches them the morning
        // after the service is already gone.
        $context->bot->answerCallbackQuery(
            text: 'تمدید خودکار روشن شد ✅ (از کیف پول)'."\n".$this->autoRenewVerdict($context, $account->fresh() ?? $account),
            show_alert: true,
        );

        return true;
    }

    /**
     * Can this wallet actually pay for the next renewal?
     *
     * Priced through the same PricingService call AutoRenewCommand uses — reseller discount and the
     * per-location surcharge included — because a figure quoted here that the cron then disagrees
     * with is worse than no figure.
     */
    private function autoRenewVerdict(BotContext $context, Account $account): string
    {
        $price = $this->autoRenewPrice($context, $account);
        if ($price === null) {
            // No plan to renew on — a migrated or adopted service — so the cron cannot renew it until
            // the customer has renewed once by hand and picked one (AutoRenewCommand::tellPlanless).
            return 'این سرویس هنوز پلنی برای تمدید ندارد؛ یک بار از «🔄 تمدید» دستی تمدیدش کنید تا از دورهٔ بعد خودکار تمدید شود.';
        }

        $balance = (int) $context->user()->wallet_balance;

        return $balance >= $price
            ? '💰 هزینهٔ تمدید: '.Ui::toman($price).' · موجودی شما کافی است.'
            : '⚠️ هزینهٔ تمدید '.Ui::toman($price).' است و موجودی شما '.Ui::toman($balance)
                .'. تا شارژ نکنید، تمدید خودکار انجام نمی‌شود.';
    }

    /**
     * «🔁 تمدید خودکار: روشن — ۱۲۰٬۰۰۰ تومان · موجودی کافی» on the card, or nothing when it is off.
     *
     * On the CARD as well as in the toggle's alert, because the alert is read once and the promise
     * lasts a month. A customer who turned it on in March and spent their balance in April has no
     * other place to find out that the arrangement has quietly stopped working.
     */
    private function autoRenewLine(BotContext $context, Account $account): string
    {
        if (! ($account->meta['auto_renew'] ?? false)) {
            return '';
        }

        $price = $this->autoRenewPrice($context, $account);
        if ($price === null) {
            return "\n🔁 تمدید خودکار: روشن (از کیف پول)";
        }

        $balance = (int) $context->user()->wallet_balance;

        return "\n🔁 تمدید خودکار: ".Ui::toman($price).' از کیف پول · '
            .($balance >= $price ? 'موجودی کافی ✅' : '⚠️ موجودی کافی نیست');
    }

    /** The next renewal's price, or null for a service with no plan behind it to quote from. */
    private function autoRenewPrice(BotContext $context, Account $account): ?int
    {
        $plan = $account->currentPlan();
        if (! $plan) {
            return null;
        }

        $location = ($account->order?->meta['location_id'] ?? null)
            ? Location::find($account->order->meta['location_id'])
            : null;

        $user = $context->user();

        return (int) app(PricingService::class)->planPrice($plan, $location, $user->activeReseller(), $user);
    }

    /**
     * How many link rotations this shop allows per service in a rolling 30 days. 0 = no cap.
     *
     * Read from the SOURCE shop, like every other policy: a reseller sells the seller's rules.
     */
    private function revokeCap(BotContext $context): int
    {
        return max(0, (int) ($this->source($context)->branding['max_revokes_month'] ?? 0));
    }

    /**
     * Rotations of THIS service inside the window, counted from the stamps the rotation leaves.
     *
     * Kept as a list of timestamps rather than a counter with a reset date, because a counter has to
     * be reset by something — a cron nobody wrote, or a check on read that has to know when the month
     * started. A list answers «how many in the last 30 days» from the data itself, and old entries
     * are dropped as they are written so it cannot grow without bound.
     *
     * @return list<string>
     */
    private function revokeStamps(Account $account): array
    {
        $stamps = $account->meta['revokes'] ?? [];
        if (! is_array($stamps)) {
            return [];
        }

        $since = now()->subDays(30);

        // Parsed defensively: `meta` is a JSON blob that has been written by several versions of
        // this app and restored from backups, and a stamp that cannot be read must not be able to
        // throw on the screen a customer opens most. An unparsable entry is simply not a rotation
        // inside the window.
        return array_values(array_filter(
            array_map(fn ($s) => is_string($s) ? $s : null, $stamps),
            function (?string $s) use ($since): bool {
                if ($s === null) {
                    return false;
                }

                try {
                    return Carbon::parse($s)->gt($since);
                } catch (Throwable) {
                    return false;
                }
            },
        ));
    }

    /**
     * «۲ بار از ۳ بار» — or the refusal, when they have spent them all.
     *
     * Rotating is free, and each one is a write to the panel plus a new credential every device has
     * to be given. Uncapped, it is the button somebody who posted their link in a public group taps
     * daily instead of buying a second service, and the shop pays for both.
     *
     * @return array{allowed:bool, used:int, cap:int}
     */
    private function revokeBudget(BotContext $context, Account $account): array
    {
        $cap = $this->revokeCap($context);
        $used = count($this->revokeStamps($account));

        return ['allowed' => $cap === 0 || $used < $cap, 'used' => $used, 'cap' => $cap];
    }

    /** What a customer is told when they ask for something their panel type cannot do to a running service. */
    private const NO_CONTROL = 'روی این نوع سرویس، تعویض رمز و غیرفعال‌سازی از ربات ممکن نیست. اگر رمزتان لو رفته، از «🆘 پشتیبانی» به ما بگویید.';

    public function confirmRevoke(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        if ($account->panel !== null && ! $account->panel->controlsRunningAccounts()) {
            $context->bot->answerCallbackQuery(text: self::NO_CONTROL, show_alert: true);

            return;
        }

        $budget = $this->revokeBudget($context, $account);
        if (! $budget['allowed']) {
            $context->bot->answerCallbackQuery(text: $this->revokeRefusal($budget), show_alert: true);

            return;
        }

        // The remaining count is stated BEFORE the tap, not after it. A customer who learns they had
        // a budget by running out of it has been given a limit and no way to plan around it.
        $left = $budget['cap'] > 0
            ? "\n\n🔄 تعویض باقی‌مانده در ۳۰ روز گذشته: ".Num::persian((string) ($budget['cap'] - $budget['used']))
                .' از '.Num::persian((string) $budget['cap'])
            : '';

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ بله، لینک را عوض کن', callback_data: "svcrevokeok:{$accountId}"))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "svcmore:{$accountId}"));
        $context->bot->editMessageText(
            text: "⚠️ تعویض لینک اشتراک\n\nبا این کار، لینک و کانفیگ‌های فعلی شما از کار می‌افتند و لینک تازه‌ای دریافت می‌کنید. مناسب زمانی است که لینک شما لو رفته باشد. مطمئنید؟".$left,
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** @param array{allowed:bool, used:int, cap:int} $budget */
    private function revokeRefusal(array $budget): string
    {
        return 'شما در ۳۰ روز گذشته '.Num::persian((string) $budget['used'])
            .' بار لینک این سرویس را عوض کرده‌اید و به سقف '.Num::persian((string) $budget['cap'])
            .' باری رسیده‌اید. اگر لینکتان لو رفته، از «🆘 پشتیبانی» به ما بگویید.';
    }

    public function revoke(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        if (! $account->panel) {
            $context->bot->answerCallbackQuery(text: 'پنل این سرویس در دسترس نیست. با پشتیبانی تماس بگیرید.', show_alert: true);

            return;
        }
        if (! $account->panel->controlsRunningAccounts()) {
            $context->bot->answerCallbackQuery(text: self::NO_CONTROL, show_alert: true);

            return;
        }

        // Asked again on the confirm, not only on the button that opened it: the confirm sits on the
        // customer's phone, and the budget can be spent from another chat — or by tapping this twice.
        $budget = $this->revokeBudget($context, $account);
        if (! $budget['allowed']) {
            $context->bot->answerCallbackQuery(text: $this->revokeRefusal($budget), show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'در حال تعویض لینک...');

        try {
            $result = app(PanelAdapterFactory::class)->make($account->panel)->revokeSubscription($account->external_id);
            // Refresh configs and the panel sub URL (it rotates with the new subId); keep the
            // existing URL only if the panel reports nothing usable.
            $url = ($result->subscriptionUrl && str_starts_with($result->subscriptionUrl, 'http'))
                ? $result->subscriptionUrl : $account->subscription_url;
            $account->update([
                // Stamped only on a rotation that actually happened: a failed one costs the customer
                // nothing and must not cost them a turn either. The replaced link is kept, so the
                // old one a customer pastes later is still theirs — see LinkTrace.
                'meta' => LinkTrace::rememberReplaced(array_merge($account->meta ?? [], [
                    'revokes' => [...$this->revokeStamps($account), now()->toDateTimeString()],
                ]), $account->subscription_url, $url),
                // On most panels the account keeps its name and only the sub token rotates. On
                // Hiddify the uuid IS the credential, so a rotation renames the account — take the
                // new external id or every later call would address a user that no longer exists.
                'external_id' => $result->externalId ?: $account->external_id,
                'subscription_url' => $url,
                'configs' => $result->configs,
                'last_sync_at' => now(),
            ]);
            $context->bot->editMessageText(
                text: LoginCredential::in((array) ($result->configs ?? [])) !== null
                    ? '✅ رمز عبور سرویس شما تعویض شد. رمز قبلی دیگر کار نمی‌کند.'
                    : '✅ لینک اشتراک شما با موفقیت تعویض شد. لینک قبلی دیگر کار نمی‌کند.',
                reply_markup: InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make(
                        LoginCredential::in((array) ($result->configs ?? [])) !== null ? '🔐 دریافت رمز جدید' : '🔗 دریافت لینک جدید و QR',
                        callback_data: "svclink:{$accountId}",
                    ),
                )->addRow(InlineKeyboardButton::make('🔙 سرویس', callback_data: "svc:{$accountId}")),
            );
            // A WireGuard profile is not refreshed by a new link — its key was just replaced, so the
            // imported `.conf` is dead. Sent now, not left behind the button. Nothing for a service
            // without one: see ConfigDelivery::wireguardFiles().
            ConfigDelivery::wireguardFiles($context->bot, (int) $context->bot->chatId(), $account->fresh() ?? $account);
        } catch (Throwable $e) {
            report($e);
            $context->bot->editMessageText(text: '❌ تعویض لینک ناموفق بود. لطفاً بعداً دوباره تلاش کنید یا با پشتیبانی تماس بگیرید.');
        }
    }

    public function link(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }

        $context->bot->answerCallbackQuery(text: 'در حال ارسال...');

        // Sublink / configs / both — one message each with QR + copyable text.
        ConfigDelivery::send($context->bot, (int) $account->botUser?->telegram_id ?: (int) $context->bot->userId(), $account);
    }

    /**
     * Does the card offer «🔗 همهٔ لینک‌های ساب»? Only for a service with an http subscription link,
     * in a shop that has not switched the list off.
     */
    private function offersSubLinks(BotContext $context, Account $account): bool
    {
        // available(), not «starts with http»: an adopted service's bot-hosted placeholder link is
        // http too, serves nothing, and drew a button that could only ever answer «ممکن نشد».
        return SubscriptionLinks::available($account)
            && Switches::enabled($context->tenant, SubscriptionLinks::SWITCH);
    }

    /**
     * Does «📋 کپی همه» copy the configs the service stores? Only when it stores some AND the delivery
     * mode hands configs out — a shop on «فقط لینک اشتراک» chose not to, and the copy of the
     * subscription's links (behind the shop's own switch) is the door it left open instead.
     */
    private function copiesStoredConfigs(Account $account): bool
    {
        $configs = array_filter((array) ($account->configs ?? []));
        $hasSub = str_starts_with((string) $account->subscription_url, 'http');

        return $configs !== [] && (ConfigDelivery::mode($account) !== 'sublink' || ! $hasSub);
    }

    /**
     * «🔗 همهٔ لینک‌های ساب» — the subscription fetched now, every link inside it listed by name.
     *
     * From the card it arrives as a NEW message, so the card stays where it was; the pager edits that
     * message in place (`$edit`). The fetch is cached per account for a few minutes, so a customer
     * paging back and forth, or tapping twice because the first tap felt slow, asks the panel once.
     */
    public function subLinks(BotContext $context, int $accountId, int $page, bool $edit = false): void
    {
        $account = $this->account($context, $accountId);
        if (! $account || ! $this->subLinksAllowed($context, $account)) {
            return;
        }

        $result = SubscriptionLinks::forAccount($account);
        if ($result['links'] === []) {
            $context->bot->answerCallbackQuery(text: SubscriptionLinks::message($result['error']), show_alert: true);

            return;
        }

        [$text, $kb] = ConfigDelivery::subPickerView($account, $result['links'], $page);

        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);
        } else {
            $context->bot->sendMessage(text: $text, chat_id: $this->chatFor($context, $account), reply_markup: $kb);
        }
        $context->bot->answerCallbackQuery();
    }

    /**
     * One link from the subscription picker.
     *
     * The index points into the list as it was when the picker was drawn. A list re-read since (the
     * cache ran out and the shop changed its inbounds) may have moved; the link sent is the one at
     * that position now, which is the same one unless the panel changed — and a position past the
     * end says so, with a way to get the fresh list.
     */
    public function subLink(BotContext $context, int $accountId, int $index): void
    {
        $account = $this->account($context, $accountId);
        if (! $account || ! $this->subLinksAllowed($context, $account)) {
            return;
        }

        $result = SubscriptionLinks::forAccount($account);
        $chatId = $this->chatFor($context, $account);

        if ($result['links'] === []) {
            $context->bot->answerCallbackQuery(text: SubscriptionLinks::message($result['error']), show_alert: true);

            return;
        }

        if (! isset($result['links'][$index])) {
            $context->bot->answerCallbackQuery();
            $context->bot->sendMessage(
                text: 'این لینک دیگر در اشتراک نیست؛ فهرست تازه را از دکمهٔ زیر بگیرید.',
                chat_id: $chatId,
                reply_markup: InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🔗 فهرست تازهٔ لینک‌ها', callback_data: "svcsub:{$account->id}:0"),
                ),
            );

            return;
        }

        $context->bot->answerCallbackQuery(text: 'در حال ارسال...');
        ConfigDelivery::sendLink($context->bot, $chatId, $account, $result['links'][$index], $index);
    }

    /** «📋 کپی همه کانفیگ‌ها» over the configs the service stores. */
    public function copyConfigs(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }

        $configs = array_values(array_filter((array) ($account->configs ?? []), 'is_string'));
        if ($configs === [] || ! $this->copiesStoredConfigs($account)) {
            $context->bot->answerCallbackQuery(text: 'این سرویس کانفیگ ذخیره‌شده‌ای ندارد؛ از «🔗 دریافت لینک و QR» استفاده کنید.', show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'در حال ارسال...');
        ConfigDelivery::copyAll($context->bot, $this->chatFor($context, $account), $account, $configs);
    }

    /** «📋 کپی همه» over the links read from the subscription. */
    public function copySubLinks(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account || ! $this->subLinksAllowed($context, $account)) {
            return;
        }

        $result = SubscriptionLinks::forAccount($account);
        if ($result['links'] === []) {
            $context->bot->answerCallbackQuery(text: SubscriptionLinks::message($result['error']), show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'در حال ارسال...');
        ConfigDelivery::copyAll($context->bot, $this->chatFor($context, $account), $account, $result['links']);
    }

    /** The switch, checked on every tap — a button drawn before the shop turned it off is still out there. */
    private function subLinksAllowed(BotContext $context, Account $account): bool
    {
        if (! Switches::enabled($context->tenant, SubscriptionLinks::SWITCH)) {
            $context->bot->answerCallbackQuery(text: 'این قابلیت غیرفعال است.', show_alert: true);

            return false;
        }

        if (! SubscriptionLinks::available($account)) {
            $context->bot->answerCallbackQuery(text: SubscriptionLinks::message(SubscriptionLinks::ERR_NO_URL), show_alert: true);

            return false;
        }

        return true;
    }

    private function chatFor(BotContext $context, Account $account): int
    {
        return (int) $account->botUser?->telegram_id ?: (int) $context->bot->userId();
    }

    /**
     * One config from the picker.
     *
     * `account()` is doing the security here, not the callback data: it scopes to the tenant AND
     * to the requesting customer. The id in the button is whatever the sender chose to send, so
     * without that scope any customer could read another customer's config by editing a number.
     */
    public function sendConfig(BotContext $context, int $accountId, int $index): void
    {
        $account = $this->account($context, $accountId);

        if (! $account) {
            return;
        }

        $context->bot->answerCallbackQuery(text: 'در حال ارسال...');

        $chatId = (int) $account->botUser?->telegram_id ?: (int) $context->bot->userId();

        if (! ConfigDelivery::sendOne($context->bot, $chatId, $account, $index)) {
            // The old text named the button — «از «🔗 دریافت لینک و QR» فهرست تازه را بگیرید» —
            // which is a navigation instruction standing in for the thing itself, handed to a
            // customer whose config has just stopped working.
            $context->bot->sendMessage(
                text: 'این کانفیگ دیگر در دسترس نیست؛ فهرست تازه را از دکمهٔ زیر بگیرید.',
                chat_id: $chatId,
                reply_markup: InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🔗 دریافت لینک و QR', callback_data: "svclink:{$account->id}"),
                ),
            );
        }
    }
}
