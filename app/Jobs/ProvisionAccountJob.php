<?php

namespace App\Jobs;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Panels\Exceptions\UnsupportedPanelOperation;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\Provisioning\ProvisioningService;
use App\Services\RefundService;
use App\Services\SaleReversal;
use App\Services\WalletService;
use App\Support\AdminNotifier;
use App\Support\AutoRenewInvite;
use App\Support\BotText;
use App\Support\ConfigDelivery;
use App\Support\ConnectAddress;
use App\Support\CopyButton;
use App\Support\CustomServiceName;
use App\Support\DeliveryText;
use App\Support\FormAnswers;
use App\Support\Jalali;
use App\Support\Journey;
use App\Support\LinkTrace;
use App\Support\LoginCredential;
use App\Support\MoveReport;
use App\Support\NextPlanRenewal;
use App\Support\NoticeAction;
use App\Support\Num;
use App\Support\OfferCode;
use App\Support\PriceBreakdown;
use App\Support\PrizeReport;
use App\Support\ProvisionErrorText;
use App\Support\ProvisionProgress;
use App\Support\ReferralReceipt;
use App\Support\ServiceKeyboard;
use App\Support\ServiceView;
use App\Support\Switches;
use App\Support\TelegramSender;
use App\Support\TrialPolicy;
use App\Support\Ui;
use Illuminate\Bus\Queueable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/** Provisions a paid order on a panel, with retries. */
class ProvisionAccountJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Five attempts in all: a wait on renew()'s lock is released, not failed, and counts as one… */
    public int $tries = 5;

    /** …while three real failures end it, as they always have. */
    public int $maxExceptions = 3;

    public int $backoff = 10;

    /**
     * ONE worker per order at a time.
     *
     * The account row is written by `Account::updateOrCreate(['order_id' => …])` AFTER the panel has
     * been asked to build the account, so two workers on one order both reach the panel before
     * either has anything to collide over locally. What has been holding that together is the
     * username: it is derived from the order, so the second attempt asks for a name the first
     * already took, and `claim` adopts it rather than building a twin. That is a real defence and it
     * depends on every adapter reporting a duplicate name as a duplicate — eight adapters, eight
     * chances for one of them to answer differently and leave a customer's panel with two users and
     * the shop paying for both.
     *
     * A lock is the cheaper guarantee. Queue-level, so it also covers the case the row lock never
     * could: a job whose worker was killed mid-provision and whose replacement starts while the
     * first is still talking to the panel.
     */
    public function uniqueId(): string
    {
        return (string) $this->orderId;
    }

    /**
     * Long enough to cover the whole retry chain (at most five attempts — a failure retried ten
     * seconds on, a wait on renew()'s lock about a minute), short enough that a lock leaked by a
     * hard crash frees itself before anybody notices.
     *
     * Laravel releases it on completion and on final failure, and deliberately HOLDS it between
     * retries — which is what makes «🔄 تلاش مجدد» a no-op while an attempt is still in flight
     * rather than a second worker racing the first. This is only the backstop for a process that
     * dies without reaching either end.
     */
    public int $uniqueFor = 300;

    /**
     * Is a worker already building this order?
     *
     * Laravel's unique lock is acquired at dispatch and held until the job finishes (or the TTL).
     * A second `dispatch()` against a held lock is dropped with no error, which is the right
     * defence against two workers and the wrong answer to an admin tapping «تلاش مجدد»: they were
     * told it started. Asking the lock itself is the only way to distinguish the two.
     */
    public static function isInFlight(int $orderId): bool
    {
        $job = new self($orderId);
        $lock = new UniqueLock(Cache::store());
        if ($lock->acquire($job)) {
            $lock->release($job);

            return false;
        }

        return true;
    }

    /**
     * A customer is staring at "your service is being prepared", so this rides the low-latency
     * queue by default. Fan-outs that provision thousands of accounts at once (bulk gifts) re-route themselves onto `bulk` so a campaign can never queue in front of
     * someone who has just paid.
     */
    public function __construct(public int $orderId)
    {
        $this->onQueue('high');
    }

    public function handle(ProvisioningService $provisioning): void
    {
        $order = Order::find($this->orderId);

        if (! $order || in_array($order->status, ['active', 'refunded'], true)) {
            return;
        }

        // Every status write here is compare-and-set against the row, never a save of the copy
        // loaded above. A refund can commit while the panel call is in flight, and writing
        // `active`/`failed` (with the whole stale meta) from that copy un-refunded the order and
        // erased `refunded` / `reseller_charge_reversed` / `cashback_reversed` with it.
        if (! self::transition($order, 'provisioning')) {
            return;
        }

        ProvisionProgress::step($order, 0.15, '🔌 در حال اتصال به سرور…');

        try {
            $account = match (true) {
                $order->type === 'renew' => $provisioning->renew($order),
                $order->type === 'migrate' => $provisioning->migrate($order),
                (bool) ($order->meta['add_gb'] ?? false) => $provisioning->addTraffic($order),
                (bool) ($order->meta['add_days'] ?? false) => $provisioning->addTime($order),
                (bool) ($order->meta['add_users'] ?? false) => $provisioning->addUsers($order),
                default => $provisioning->provision($order),
            };
        } catch (Throwable $e) {
            // Only waited out another renewal of this service (renew()'s lock): nothing reached the
            // panel, so it is neither a failure nor a «مشکل موقت سرور» — back in line, still paid.
            if ($e instanceof LockTimeoutException && $this->job) {
                self::transition($order, 'paid');
                $this->release(30);

                return;
            }
            self::transition($order, 'failed');
            $order->stampMeta(['error' => $e->getMessage()]);

            // The service this order was paid to change no longer exists. No retry can bring it
            // back, and the three attempts only delayed the refund prompt — an order waited six
            // hours on «Renew: account not found». Straight to failed(), which offers the refund.
            // …and so is an operation the panel type cannot do at all (a renewal on IBSng, a partial extension on a
            // MikroTik profile): the same call fails the same way, so it fails fast — no retries, no error report.
            if ($e instanceof UnsupportedPanelOperation) {
                $this->job ? $this->fail($e) : $this->failed($e);

                return;
            }
            if (preg_match('/account not found for order/i', $e->getMessage()) === 1) {
                $this->job ? $this->fail($e) : $this->failed($e);

                return;
            }

            throw $e; // let the queue retry (a refunded order stops at the guard at the top)
        }

        ProvisionProgress::step($order, 0.7, '🔑 کاربر روی سرور ساخته شد؛ در حال دریافت لینک…');

        if (! self::transition($order, 'active')) {
            ProvisionProgress::finish($order);
            $this->builtForRefundedOrder($order, $account);

            return;
        }

        // Telling people is NOT provisioning, and it lives outside that try for one reason: the
        // service already exists.
        //
        // Inside it, any throw from a notification — a caption Telegram refused, a reseller row
        // that had gone, an admin message built from an order shape nobody anticipated — marked a
        // LIVE order `failed` and re-threw, so the queue ran provision() again against the panel.
        // That is the whole «ساخته میشه ولی ارسال نمیشه» shape: the customer has a service, is told
        // nothing, and the retry rebuilds the account underneath them — which on a panel that mints
        // a fresh credential per create (Hiddify's uuid) hands them a config that has already
        // stopped working. After three tries `failed()` then told them their paid order had failed,
        // about a service that was running the whole time.
        //
        // So provisioning owns the retry, and delivery owns its own failure.
        ProvisionProgress::step($order, 0.9, '📤 در حال ارسال لینک و کانفیگ…');
        ProvisionProgress::finish($order);
        $this->announce($order, $account);
    }

    /**
     * Move the order to `$to` unless it has reached a terminal state (active/refunded) meanwhile.
     * Keeps the in-memory copy in step; false means somebody else decided the order's fate first.
     */
    private static function transition(Order $order, string $to): bool
    {
        $moved = Order::whereKey($order->id)
            ->whereNotIn('status', ['active', 'refunded'])
            ->update(['status' => $to]) > 0;

        // MySQL reports CHANGED rows, so re-writing a status the row already holds (a retry that
        // is `provisioning` again, failed() after the catch below wrote `failed`) answers 0. Only a
        // non-terminal target may be confirmed this way — an order already `active` must stay a no.
        if (! $moved && ! in_array($to, ['active', 'refunded'], true)) {
            $moved = Order::whereKey($order->id)->value('status') === $to;
        }

        if ($moved) {
            $order->setAttribute('status', $to);
            $order->syncOriginalAttribute('status');
            // A query write skips the Order model's own hook, which records the plan a renewed or
            // moved service is on from now on (Account::currentPlan).
            if ($to === 'active') {
                Account::recordAppliedPlan($order);
            }
        }

        return $moved;
    }

    /**
     * The panel finished, but the order was refunded (or completed) while it worked.
     *
     * Never announced — the customer has their money back. A service this order BUILT is switched
     * off, the same thing a refund does by default (RefundService::settleService): reversible,
     * and it takes nothing that cannot be handed back. It is not deleted, because an admin may
     * decide the refund was the mistake. A renewal / add-on applied to an EXISTING service is left
     * alone — that account belongs to an earlier sale the customer still owns — and the shop is
     * told, since only a person can decide whether to take the extra days/volume back.
     */
    private function builtForRefundedOrder(Order $order, Account $account): void
    {
        $order->refresh();
        if ($order->status !== 'refunded') {
            return; // completed by someone else — nothing to undo, nothing to announce twice
        }

        $ownService = (int) $account->order_id === (int) $order->id;
        if ($ownService) {
            try {
                if ($account->panel) {
                    app(PanelAdapterFactory::class)->make($account->panel)->setEnabled($account->external_id, false);
                }
            } catch (Throwable $e) {
                report($e);
            }
            $account->update(['status' => 'disabled']);
        }

        $order->stampMeta(['built_after_refund' => ['account_id' => $account->id, 'at' => now()->toDateTimeString()]]);

        try {
            if ($order->tenant) {
                AdminNotifier::send($order->tenant, Ui::screen(
                    '⚠️ سفارش حین ساخت سرویس بازپرداخت شد',
                    Ui::field('🏷', 'کد پیگیری', (string) $order->tracking_number),
                    Ui::field('📦', 'سرویس', $account->displayName()),
                    '',
                    $ownService
                        ? 'سرویسِ این سفارش روی پنل ساخته شد ولی چون مبلغ برگشته بود، غیرفعال شد و برای مشتری ارسال نشد.'
                        : 'تمدید/افزودنیِ این سفارش روی سرویس موجود مشتری اعمال شد، در حالی که مبلغش برگشته بود؛ در صورت نیاز آن را دستی برگردانید.',
                ), stream: 'ops');
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The three people who have to hear about a finished order, each isolated from the others.
     *
     * One step's failure must not swallow the next two: the customer's config used to be the first
     * of the three, so an exception there also cost the shop its sale alert and the reseller their
     * webhook — and vice versa, an admin-message failure lost nothing of the customer's but did
     * fail the order.
     *
     * Nothing here re-throws. A delivery that cannot be made is recorded on the order and reported
     * to the shop instead, because the recovery for it is «🔗 لینک و QR», not rebuilding the
     * account.
     */
    private function announce(Order $order, Account $account): void
    {
        $steps = [
            'customer' => fn (): bool => $this->notifyCustomer($order, $account),
            'admins' => fn (): bool => $this->notifyAdmins($order, $account) !== false,
            'reseller' => fn (): bool => $this->notifyResellerWebhook($order, $account) !== false,
        ];

        foreach ($steps as $step => $run) {
            try {
                // An exception is the RARE way a delivery fails. The ordinary way is Telegram
                // refusing it — the customer blocked the bot, the chat id is stale, the rate gate
                // gave up — and every one of those comes back as a return value, not a throw. Both
                // are the same fact to the shop: the service exists and its owner has not got it.
                if ($run() === false) {
                    $this->deliveryFailed($order, $account, $step, null);
                }
            } catch (Throwable $e) {
                report($e);
                $this->deliveryFailed($order, $account, $step, $e);
            }
        }
    }

    /**
     * A notification that could not be made — recorded, and for the customer's one, reported.
     *
     * Silence here is the expensive half. The seller's own screens show the service as active and
     * the order as complete, so «مشتری می‌گوید چیزی دریافت نکرده» had no answer anywhere in the
     * shop; the config sat in the database and nobody knew it had never left. The stamp is what an
     * operator (and «📜 رویدادها») can read afterwards, and the message is what stops them finding
     * out from the customer.
     */
    private function deliveryFailed(Order $order, Account $account, string $step, ?Throwable $e): void
    {
        $reason = $e !== null
            ? mb_substr($e->getMessage(), 0, 300)
            : 'تلگرام پیام را نپذیرفت (احتمالاً ربات بلاک شده یا چت در دسترس نیست).';

        try {
            // Key-level: `$order` is the copy loaded before the panel call.
            $order->stampMeta([
                'delivery_failed' => [
                    'step' => $step,
                    'error' => $reason,
                    'at' => now()->toDateTimeString(),
                ],
            ]);
        } catch (Throwable $inner) {
            report($inner);
        }

        // Only the customer's. A failed admin alert is already visible — nothing arrived — and a
        // reseller webhook has its own retry; announcing those here would be an alert about an
        // alert.
        if ($step !== 'customer') {
            return;
        }

        try {
            $tenant = $order->tenant;
            if (! $tenant) {
                return;
            }

            AdminNotifier::send($tenant, Ui::screen(
                '⚠️ سرویس ساخته شد ولی تحویل نشد',
                Ui::field('👤', 'مشتری', (string) ($order->botUser?->first_name ?? $order->botUser?->telegram_id ?? '—')),
                Ui::field('📦', 'سرویس', $account->displayName()),
                Ui::field('❗️', 'خطا', Ui::label($reason, 120)),
                '',
                'سرویس روی پنل ساخته شده و سالم است؛ فقط پیامش به مشتری نرسید. از دکمهٔ زیر دوباره برایش بفرستید.',
            ), new InlineKeyboardMarkup()->addRow(
                // The ADMIN's resend, not the customer's «🔗 لینک و QR». That one is scoped to the
                // requesting customer on purpose — the id in a callback is whatever the sender
                // typed — so an operator tapping it gets «پیدا نشد», and an alert whose only button
                // is a dead end is worth less than no alert.
                NoticeAction::button('📤 ارسال دوبارهٔ کانفیگ', "asvcsend:{$account->id}"),
            ), stream: 'ops');
        } catch (Throwable $inner) {
            report($inner);
        }
    }

    /**
     * Terminal failure after all retries (e.g. the panel was down). The customer already paid,
     * so we must NOT silently lose the order: keep it recoverable and offer a one-tap RETRY to
     * the customer + admins (and a manual refund to admins). No auto-refund — retrying once the
     * panel is back completes the SAME paid order instead of forcing a re-purchase.
     */
    public function failed(Throwable $e): void
    {
        $order = Order::find($this->orderId);

        if (! $order || in_array($order->status, ['active', 'refunded'], true)) {
            return;
        }

        if (! self::transition($order, 'failed')) {
            return;
        }
        $order->stampMeta(['error' => $e->getMessage()]);
        ProvisionProgress::finish($order);

        // Into the audit log, not just onto the order and the ops channel.
        //
        // "I paid and got nothing" is answered by looking the tracking number up and reading what
        // happened to it — and audit_logs is where an operator looks. It already records
        // payment.approved and order.refunded, so a terminal provisioning failure was the one gap
        // in exactly the timeline that question is about: the trail went quiet at the moment
        // things went wrong, and the reason lived only in a meta key and a chat message that
        // scrolls away.
        AuditLog::record($order->tenant_id, 'provision.failed', null, $order, [
            'error' => mb_substr($e->getMessage(), 0, 500),
            'tracking_number' => $order->tracking_number,
            'amount' => (int) $order->amount,
        ]);

        // A free trial has no payment → just free the burnt trial so it can be retried.
        if ($order->meta['trial'] ?? false) {
            $this->resetTrial($order);
        }
        // A failed emergency config must not lock the customer out of the cooldown for nothing.
        if ($order->meta['emergency'] ?? false) {
            $this->resetEmergency($order);
        }

        if ($this->refundForCapacity($order, $e)) {
            return;
        }

        $this->notifyFailure($order);
    }

    /** «💸 بازپرداخت خودکار هنگام پر بودن ظرفیت» — OFF unless the shop turns it on. */
    public const CAPACITY_REFUND_SWITCH = 'auto_refund_capacity';

    /**
     * A new sale that failed because every server is full, handed back at once when the shop asked for that.
     *
     * Off by default: a failed order is normally kept recoverable, because «retry» finishes the SAME paid
     * order once the panel is back. A full server is different — nothing the customer does fixes it, and a
     * shop that would rather return the money than make the customer wait for new capacity can say so.
     * The refund is refundOrder(), the one the admin's button uses, so it is idempotent under the order's
     * row lock: a second call (a retried failure handler, an admin tapping the button) finds it done.
     * Trials and orders that cost nothing never come here — there is no money to return.
     *
     * Returns true only when money went back, so any other outcome falls through to the usual notice
     * with its retry button instead of leaving the customer with silence.
     */
    private function refundForCapacity(Order $order, Throwable $e): bool
    {
        $tenant = $order->tenant;
        if (! $tenant || ! Switches::enabled(OfferCode::source($tenant), self::CAPACITY_REFUND_SWITCH)) {
            return false;
        }
        if ($order->type !== 'new' || ($order->meta['trial'] ?? false) || (int) $order->amount <= 0) {
            return false;
        }
        if (! ProvisionErrorText::isCapacity($e->getMessage())) {
            return false;
        }

        $result = (new self($order->id))->refundToWallet($order, 'پُر بودن ظرفیت سرور');
        if ($result !== self::REFUNDED) {
            return false;
        }

        AuditLog::record($order->tenant_id, 'provision.auto_refunded', null, $order, [
            'reason' => 'capacity',
            'error' => mb_substr($e->getMessage(), 0, 300),
            'amount' => (int) $order->amount,
        ]);

        try {
            AdminNotifier::send($tenant, Ui::screen(
                '↩️ بازپرداخت خودکار — ظرفیت پر',
                Ui::field('🏷', 'کد پیگیری', (string) $order->tracking_number),
                Ui::field('💰', 'مبلغ', number_format((int) $order->amount).' تومان'),
                Ui::field('❗️', 'علت', Ui::label($e->getMessage(), 120)),
                '',
                'ظرفیت سرور برای این سفارش پر بود؛ طبق تنظیم «بازپرداخت خودکار هنگام پر بودن ظرفیت» مبلغ به مشتری برگشت و به او خبر داده شد. برای ساخت سرویس، ظرفیت اضافه کنید.',
            ), stream: 'ops');
        } catch (Throwable $inner) {
            report($inner);
        }

        return true;
    }

    /** Tell the customer + admins a paid order failed, with a retry button (and refund for admins). */
    private function notifyFailure(Order $order): void
    {
        $tenant = $order->tenant;
        if (! $tenant?->bot_token) {
            return;
        }
        $isTrial = (bool) ($order->meta['trial'] ?? false);
        // A service nobody paid for — a prize, a gift, a referral reward — has no «payment» to be safe,
        // and no money for an admin's refund button to hand back.
        $isFree = ! $isTrial && (int) $order->amount === 0;

        // ── customer ──
        // A renewal refused because it would change nothing is not a server hiccup: «🔄 تلاش مجدد»
        // fails the same way each time, and every failure kept the service's other renewals blocked.
        // The customer hears the reason; the seller, who can fix the plan or refund, keeps the buttons.
        $error = (string) ($order->meta['error'] ?? '');
        if (str_starts_with($error, ProvisioningService::RENEW_REFUSED) && ($chatId = $order->botUser?->telegram_id)) {
            $why = trim(substr($error, strlen(ProvisioningService::RENEW_REFUSED)));
            TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
                text: "⚠️ تمدید سرویس شما انجام نشد.\n{$why}\n\n".($isFree
                    ? 'برای این تمدید مبلغی از شما کم نشده است.'
                    : '💰 مبلغ پرداختی شما محفوظ است و فروشگاه آن را پیگیری می‌کند.'),
                chat_id: (int) $chatId,
            ));
        } elseif ($chatId = $order->botUser?->telegram_id) {
            // «مبلغ پرداختی شما محفوظ است» only when there IS a payment: a prize (wheel config, raffle
            // plan) or a gift is a zero-toman order its customer paid nothing for.
            $custText = match (true) {
                $isTrial => "⚠️ ساخت سرویس تست به‌دلیل مشکل موقت سرور انجام نشد و از سهمیهٔ تست شما کم نشد.\nلطفاً با دکمهٔ زیر دوباره تلاش کنید 👇",
                $isFree => "⚠️ سرویس هدیهٔ شما به‌دلیل مشکل موقت سرور ساخته نشد، ولی هنوز مال شماست.\n\nبا دکمهٔ «🔄 تلاش مجدد» دوباره امتحان کنید؛ اگر مشکل ادامه داشت، با پشتیبانی در تماس باشید.",
                default => "⚠️ سرویس شما به‌دلیل مشکل موقت سرور ساخته نشد.\n💰 مبلغ پرداختی شما محفوظ است.\n\nبا دکمهٔ «🔄 تلاش مجدد» دوباره امتحان کنید؛ اگر مشکل ادامه داشت، با پشتیبانی در تماس باشید.",
            };
            // A failed trial goes back through the test menu, not «provretry»: resetTrial() above has
            // just handed the test back, so re-running THIS order would build a test nobody counted —
            // on top of the one the menu now offers again — and skip every rule the claim checks.
            $retry = $isTrial
                ? new InlineKeyboardButton('🎁 تست رایگان', callback_data: 'menu:trial')
                : new InlineKeyboardButton('🔄 تلاش مجدد', callback_data: "provretry:{$order->id}");
            TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
                text: $custText,
                chat_id: (int) $chatId,
                reply_markup: new InlineKeyboardMarkup()->addRow($retry),
            ));
        }

        // ── admins ──
        $u = $order->botUser;
        $adminText = "⚠️ <b>خطا در ساخت سرویس</b>\n━━━━━━━━━━━━━━\n"
            .'🏷 کد پیگیری: <code>'.e($order->tracking_number).'</code>'."\n"
            .'👤 کاربر: '.e(trim((string) ($u->first_name ?? 'کاربر'))).($u?->username ? ' (@'.e($u->username).')' : '')."\n"
            .'🆔 شناسهٔ تلگرام: <code>'.($u?->telegram_id ?? '—').'</code>'."\n"
            .'💰 مبلغ: '.number_format((int) $order->amount).' تومان'."\n"
            .'🗓 '.Jalali::dateTime($order->created_at)."\n"
            .$this->errorLines((string) ($order->meta['error'] ?? '—'));

        $adminKb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('🔄 تلاش مجدد', callback_data: "provretry:{$order->id}"));
        if (! $isTrial && ! $isFree) {
            $adminKb->addRow(new InlineKeyboardButton('↩️ بازپرداخت به کاربر', callback_data: "provrefund:{$order->id}"));
        } elseif ($isFree && ($order->meta['reseller_charged'] ?? false) && ! ($order->meta['reseller_charge_reversed'] ?? false)) {
            // Free to the customer (a 100٪ code), billed to the reseller all the same: the only money
            // to hand back is the wholesale, and the button says so rather than promising the customer
            // a refund of nothing. See refundToWallet()'s WHOLESALE_RETURNED.
            $adminKb->addRow(new InlineKeyboardButton('↩️ لغو سفارش + برگشت هزینهٔ نماینده', callback_data: "provrefund:{$order->id}"));
        }
        // Already <code>-wrapped in the text, but a button copies reliably on every client — and
        // this is the value an admin pastes into a search or a reply to the customer.
        CopyButton::addTo($adminKb, CopyButton::for('📋 کپی کد پیگیری', $order->tracking_number));

        // Technical failure on a PAID order — goes to the ops channel with its retry/refund
        // buttons intact (HTML, so it keeps the copyable tracking code).
        AdminNotifier::sendHtml($tenant, $adminText, $adminKb, 'ops');
    }

    /**
     * The «❗️ خطا:» block — the seller's sentence first, the panel's own words underneath.
     *
     * Both halves earn their place. The Persian line is the only part a shop owner can act on; the
     * raw English is what makes a report answerable — it names the panel, the HTTP status and the
     * upstream wording, and stripping it would cost the one detail worth searching for. So it stays,
     * in <code>, below the explanation rather than instead of it.
     *
     * When nothing matches, the raw message is shown alone exactly as before: an invented
     * explanation would point the seller at the wrong setting.
     */
    private function errorLines(string $raw): string
    {
        $human = ProvisionErrorText::explain($raw);

        if ($human === null) {
            return '❗️ خطا: '.e(mb_substr($raw, 0, 300));
        }

        $line = '❗️ خطا: '.e($human);

        // Retrying a deleted panel user or a wrong password cannot work, and the notice carries a
        // «🔄 تلاش مجدد» button right under this text — so say which kind of failure this is rather
        // than letting a seller tap it three times and conclude the bot is broken.
        if (ProvisionErrorText::isPermanent($raw)) {
            $line .= "\n⛔️ تلاش مجدد این مورد را درست نمی‌کند.";
        }

        return $line."\n<code>".e(mb_substr($raw, 0, 200)).'</code>';
    }

    /** A refund that did not happen must not be reported as one. */
    public const REFUNDED = 'refunded';

    public const ALREADY_REFUNDED = 'already';

    /** Nothing to hand back: a gift, a zero-amount order, or one that never had a confirmed payment. */
    public const NOTHING_TO_REFUND = 'nothing';

    /** Not a failed order (yet): a worker is building it, or the service already exists. */
    public const IN_PROGRESS = 'in_progress';

    /**
     * A failed add-on or renewal whose change the panel already ACCEPTED (RefundService::applied —
     * `add_gb_applied` / `renew_applied` are stamped the moment it does, and the order can still fail
     * after that). Refunding it here returned the money and left the gigabytes or the days on the
     * service; the retry finishes it, and «♻️ بازپرداخت» is the refund that settles it.
     */
    public const ADD_ON_APPLIED = 'applied';

    /**
     * The customer paid nothing — a 100٪ code — but the sale billed a reseller's credit wholesale,
     * and that charge is what went back. The order is closed with it: left `failed`, a retry would
     * build the service with the reseller's charge already reversed, free to everyone.
     */
    public const WHOLESALE_RETURNED = 'wholesale';

    /**
     * Admin-triggered compensating refund for a failed paid order (idempotent).
     *
     * Returns WHICH of the three things happened, because the button's own screen used to answer
     * «بازپرداخت انجام شد ✅» unconditionally — including for the orders this method deliberately
     * declines to touch. A seller whose free gift-service order failed tapped it and was told the
     * money had gone back: «بازپرداخت هم زدم، پولش نزد به کاربر». There was no money; the message was
     * the only thing wrong.
     */
    public static function refundOrder(Order $order): string
    {
        return (new self($order->id))->refundToWallet($order);
    }

    /**
     * Is this service gone with its panel — the panel removed, or the row deleted by deleting the
     * panel (its MoneyInFlight::recordDeletion audit)? Deleted any other way — the customer, an
     * admin, a purge — the period it was given was there to use, and is not handed back here.
     */
    private static function lostWithItsPanel(int $accountId): bool
    {
        $account = Account::with('panel')->find($accountId);
        if ($account !== null) {
            return $account->panel === null;
        }

        return AuditLog::where('subject_type', Account::class)
            ->where('subject_id', $accountId)
            ->whereIn('action', LinkTrace::DELETION_ACTIONS)
            ->whereIn('changes->by', LinkTrace::PANEL_DELETES)
            ->exists();
    }

    /**
     * Compensating refund for any confirmed payment on a failed order (once), to the rail that paid.
     *
     * The "have we refunded already?" test and the money movement happen under one row lock, in one
     * transaction. Reading `meta.refunded` and then acting on it was a check-then-act race, and a
     * reachable one rather than a theoretical one: the admin's «بازپرداخت به کاربر» button stays on
     * the failure message, so a double-tap — or two admins reacting to the same ops alert — had both
     * invocations read "not yet refunded" and both credit the customer. The status guard in the
     * callback handler does not help, because it is the same unlocked read one level up.
     *
     * Claiming and paying in a single transaction also closes the other half: the flag used to be
     * written AFTER the money moved, so a crash in between left a refund that would be paid again
     * on the next attempt.
     */
    private function refundToWallet(Order $order, string $cause = 'خطای فنی'): string
    {
        /** @var array{amount:int,toCredit:bool,user:?BotUser,clawed:int,wholesale:bool}|string $done */
        $done = DB::transaction(function () use ($order): array|string {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();

            // Whoever lost the race arrives here only after the winner committed, and sees the flag.
            // All three of them: the other two refund paths stamp `ff_refunded` and flip the status,
            // and reading only this path's own key would let a refund that has already happened be
            // paid a second time by a different button.
            if (! $locked || ($locked->meta['refunded'] ?? false)
                || ($locked->meta['ff_refunded'] ?? false)
                || $locked->status === 'refunded') {
                return self::ALREADY_REFUNDED;
            }

            $amount = (int) $locked->amount;
            $payment = $locked->payments()->where('status', 'confirmed')->latest('id')->first();
            $user = $locked->botUser;

            // Nothing the CUSTOMER paid — but the sale may still have billed somebody. A 100٪ code
            // on a reseller sub-bot's sale is billed to the reseller at wholesale all the same
            // (OrderService::addOnSale: «a code that takes it to zero is still a sale»), and stopping
            // here at «nothing to refund» kept that charge for a service that was never delivered.
            $wholesaleOnly = $amount <= 0
                && ($locked->meta['reseller_charged'] ?? false)
                && ! ($locked->meta['reseller_charge_reversed'] ?? false);

            if ((! $payment || $amount <= 0) && ! $wholesaleOnly) {
                return self::NOTHING_TO_REFUND;
            }

            // This button refunds an order that FAILED to build. While a worker is building it the
            // outcome is not known yet, and once an account exists the customer has a service —
            // refunding that here would leave it running; it belongs to «♻️ بازپرداخت», which
            // also switches the service off. Asked under the lock, so it cannot race the job.
            if (in_array($locked->status, ['provisioning', 'active'], true)
                || Account::where('order_id', $locked->id)->exists()) {
                return self::IN_PROGRESS;
            }

            // The same reasoning for an add-on or a renewal: «failed» does not mean «never reached the panel».
            // Unless the service it reached went with its panel: a retry can never finish it, and a
            // period on a service nobody can use is no reason to keep the money.
            if ((RefundService::addOnOf($locked) !== null || $locked->type === 'renew') && RefundService::applied($locked)
                && ! self::lostWithItsPanel((int) ($locked->meta['account_id'] ?? 0))) {
                return self::ADD_ON_APPLIED;
            }

            if ($wholesaleOnly) {
                $clawed = app(SaleReversal::class)->reverse($locked);
                $locked->update([
                    'status' => 'refunded',
                    'refunded_at' => $locked->refunded_at ?? now(),
                    'meta' => array_merge($locked->meta ?? [], ['refunded' => true], RefundService::unappliedStamp($locked)),
                ]);

                return ['amount' => 0, 'toCredit' => false, 'user' => $user, 'clawed' => $clawed, 'wholesale' => true];
            }

            // Refund to whatever actually paid: a reseller-credit purchase restores the reseller's
            // credit; every other rail (wallet/gateway/card/crypto) becomes wallet store-credit.
            // The same resolver the other two refund paths use: a stock buy (`reseller_buy`) is
            // provisioned to the reseller's END CUSTOMER, who has no reseller row — `$user->reseller`
            // was null, so the reseller's debited credit stayed gone and the customer's wallet got it.
            $reseller = app(OrderService::class)->resellerForRefund($locked, $user);
            $toCredit = ($payment->rail === 'rcredit' || ($locked->meta['reseller_buy'] ?? false)) && $reseller;

            if ($toCredit) {
                $lockedReseller = Reseller::whereKey($reseller->id)->lockForUpdate()->first();
                if (! $lockedReseller) {
                    return self::NOTHING_TO_REFUND;
                }
                $lockedReseller->increment('credit', $amount);
                // Every credit movement gets a ledger row, so the reseller panel can account for it.
                ResellerTransaction::log($lockedReseller, $amount, 'refund', 'بازپرداخت سفارش '.$locked->tracking_number, $locked);
            } elseif ($user) {
                app(WalletService::class)->credit($user, $amount, 'refund', 'Refund '.$locked->tracking_number, $locked);
            } else {
                return self::NOTHING_TO_REFUND;
            }

            // Everything the sale paid out, handed back with the price: the reseller's wholesale
            // charge (billed at markPaid, and the reseller's loss if it never provisioned) and the
            // buyer's cashback. After the money lands, so the
            // cashback comes out of the refund rather than out of an emptied wallet — see
            // SaleReversal and RefundService.
            $clawed = app(SaleReversal::class)->reverse($locked);

            // `refunded_at` is what the reports date a refund by (RefundService); this path never
            // wrote it, so its refunds fell back to `updated_at` and moved with every later stamp.
            $locked->update([
                'status' => 'refunded',
                'refunded_at' => $locked->refunded_at ?? now(),
                'meta' => array_merge($locked->meta ?? [], ['refunded' => true], RefundService::unappliedStamp($locked)),
            ]);
            // A customer's request on this order is answered by this refund too — see closeRequests().
            app(RefundService::class)->closeRequests($locked, amount: $amount);

            return ['amount' => $amount, 'toCredit' => $toCredit, 'user' => $user, 'clawed' => $clawed, 'wholesale' => false];
        });

        if (is_string($done)) {
            return $done;
        }

        [$amount, $toCredit, $user, $clawed] = [$done['amount'], $done['toCredit'], $done['user'], $done['clawed']];
        // A renewal that was queued as the user's next plan on the panel is taken back with the money.
        NextPlanRenewal::onRefund($order->fresh() ?? $order);

        // The customer paid nothing and gets nothing back — only told the order is closed, so a
        // «🔄 تلاش مجدد» still under their failure message does not read as a way to get it.
        if ($done['wholesale']) {
            if ($order->tenant && $user?->telegram_id) {
                TelegramSender::toTenantChat($order->tenant, $user->telegram_id, fn ($bot) => $bot->sendMessage(
                    text: "♻️ سفارش {$order->tracking_number} به‌دلیل خطای فنی انجام نشد و لغو شد.\nاین سفارش پرداختی نداشت، پس مبلغی بازگردانده نشد.",
                    chat_id: $user->telegram_id,
                    reply_markup: new InlineKeyboardMarkup()->addRow(NoticeAction::button('🆘 پشتیبانی', 'menu:support')),
                ));
            }

            return self::WHOLESALE_RETURNED;
        }

        // Outside the transaction: a Telegram call must never be made with row locks held.
        if ($order->tenant && $user?->telegram_id) {
            $dest = $toCredit ? 'اعتبار نمایندگی شما' : 'کیف پول شما';
            TelegramSender::toTenantChat($order->tenant, $user->telegram_id, fn ($bot) => $bot->sendMessage(
                text: "♻️ بازپرداخت انجام شد.\n━━━━━━━━━━━━━━\nسرویس شما به‌دلیل {$cause} فعال نشد.\n💰 مبلغ ".number_format($amount).
                      " تومان به {$dest} بازگردانده شد.".RefundService::clawbackNote(['clawed' => $clawed]).
                      "\n\nمی‌توانید دوباره تلاش کنید یا با پشتیبانی تماس بگیرید.",
                chat_id: $user->telegram_id,
                // The sentence above names both moves; the message offered neither. This is a
                // customer who paid, got nothing, and now has the money back in a wallet — the one
                // moment a shop most wants the «خرید» button under their thumb.
                reply_markup: new InlineKeyboardMarkup()->addRow(
                    NoticeAction::button('🛒 خرید دوباره', 'menu:buy'),
                    NoticeAction::button('🆘 پشتیبانی', 'menu:support'),
                ),
            ));
        }

        return self::REFUNDED;
    }

    /** Clear the emergency cooldown stamp so a failed emergency config can be requested again. */
    private function resetEmergency(Order $order): void
    {
        $user = $order->botUser;
        if ($user) {
            $meta = $user->meta ?? [];
            unset($meta['emergency_last_at']);
            $user->update(['meta' => $meta]);
        }
    }

    /**
     * A trial that failed to provision must not consume the customer's allowance.
     *
     * Rolls back the ONE mark this order added — the entry for the server that was tested — rather
     * than every trial the customer has ever taken: with a cap above one, clearing the whole log would
     * hand back tests that were delivered perfectly well.
     */
    private function resetTrial(Order $order): void
    {
        if (! ($order->meta['trial'] ?? false)) {
            return;
        }

        $user = $order->botUser;
        if ($user) {
            $panelId = ($order->meta['trial_panel_id'] ?? null) !== null ? (int) $order->meta['trial_panel_id'] : null;
            $user->update(['meta' => TrialPolicy::rollback($user, $panelId)]);
        }
    }

    /**
     * «📅 تاریخ انقضای جدید: …» — or, for a service the panel kept waiting for its first connection (WGPanel
     * lengthens the hold instead of starting the clock), the days it will run once it starts: it has no date.
     */
    private static function newExpiryLine(Account $account): string
    {
        return $account->starts_on_first_use && ! $account->expires_at
            ? ServiceView::expiryLine($account)
            : '📅 تاریخ انقضای جدید: '.Jalali::date($account->expires_at);
    }

    /** Did the customer actually receive it? False means the shop has to be told. */
    private function notifyCustomer(Order $order, Account $account): bool
    {
        $tenant = $order->tenant;
        $chatId = $order->botUser?->telegram_id;

        if (! $tenant?->bot_token || ! $chatId) {
            // Nothing to deliver TO. A shop with no token has bigger problems than this order, and
            // an account with no Telegram id behind it (an API-provisioned reseller service) was
            // never going to be messaged — neither is a delivery that failed.
            return true;
        }

        // Every one of these messages is about ONE specific service. A customer with several
        // configs cannot act on "your service" without being told which one, so name it.
        $svc = $account->displayName();

        if ($order->type === 'renew') {
            // «🗓 تمدید رزروی»: queued behind the running period, not applied — said as such. And when
            // the shop reserves but the panel would not, the renewal was applied now: said too.
            $reserved = $order->meta['next_plan_reserved'] ?? null;
            $fallback = $order->meta['next_plan_fallback'] ?? null;
            $renewedText = is_array($reserved)
                ? "🗓 تمدید سرویس «{$svc}» رزرو شد.\n📦 ".NextPlanRenewal::describe($reserved)
                    ."\nسرویس فعلی تا پایان زمان یا حجمش کار می‌کند و بعد از آن، تمدید خودکار شروع می‌شود.\n"
                    .'📅 پایان دورهٔ فعلی: '.Jalali::date($account->expires_at)
                : "✅ سرویس «{$svc}» با موفقیت تمدید شد.\n".self::newExpiryLine($account)
                    .($fallback === 'refused' ? "\nℹ️ رزرو تمدید روی سرور ممکن نشد، برای همین تمدید همین الان اعمال شد." : '');
            // A free test or emergency config that became this plan moved to the plan's servers.
            if ($order->meta[ProvisioningService::PLACED_MARK] ?? false) {
                $renewedText .= "\n\n🔄 سرورهای این سرویس با پلن شما هماهنگ شد و کانفیگ‌های قبلی دیگر وصل نمی‌شوند. "
                    .'لینک اشتراک را یک بار در برنامه آپدیت کنید؛ خود لینک عوض نشده است.';
            }
            [$renewedText, $keyboard] = ReferralReceipt::append($order, $renewedText, ServiceKeyboard::forAccount($account));
            $renewed = TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
                text: $renewedText,
                chat_id: $chatId,
                reply_markup: $keyboard,
            )) === 'sent';

            // «🔁 دفعهٔ بعد خودکار تمدید شود؟» — a renewal paid by hand, once the notice arrived. Its own
            // try/catch inside: the renewal is done and an invitation must never un-do or delay it.
            if ($renewed && ! is_array($reserved)) {
                AutoRenewInvite::afterRenewal($order, $account);
            }

            return $renewed;
        }

        if ($order->type === 'migrate') {
            $bot = TelegramSender::bot($tenant);
            if (! $bot) {
                return false;
            }
            TelegramSender::send((string) $tenant->id, fn () => $bot->sendMessage(
                text: "✅ لوکیشن سرویس «{$svc}» با موفقیت تغییر کرد.\n"
                    .MoveReport::summary($order, $account)
                    .'لینک و کانفیگ جدید در ادامه ارسال می‌شود 👇',
                chat_id: $chatId,
                reply_markup: ServiceKeyboard::forAccount($account),
            ));

            return ConfigDelivery::send($bot, $chatId, $account);
        }

        // Emergency config: a small, short-lived link so an expired customer can get online just
        // long enough to renew. Delivered with a renew shortcut and a clear "temporary" framing.
        if ($order->meta['emergency'] ?? false) {
            $bot = TelegramSender::bot($tenant);
            if (! $bot) {
                return false;
            }
            $gb = (float) ($order->meta['emergency_gb'] ?? 0);
            $hours = (int) ($order->meta['emergency_hours'] ?? 0);
            TelegramSender::send((string) $tenant->id, fn () => $bot->sendMessage(
                text: "🆘 کانفیگ اضطراری شما آماده شد\n━━━━━━━━━━━━━━\n"
                    .'این کانفیگ موقت (حدود '.rtrim(rtrim((string) $gb, '0'), '.')." گیگ / {$hours} ساعت) فقط برای اتصال کوتاه جهت تمدید سرویس است.\n"
                    .'پس از اتصال، لطفاً سرویس اصلی خود را تمدید کنید 👇',
                chat_id: $chatId,
                reply_markup: new InlineKeyboardMarkup()
                    ->addRow(new InlineKeyboardButton('📦 سرویس‌های من', callback_data: 'menu:services')),
            ));

            return ConfigDelivery::send($bot, $chatId, $account);
        }

        // A bulk gift arrives unasked-for, so it must read as a gift — not as a confirmation of
        // an upgrade the customer never bought. A referral reward is the same problem with a reason
        // attached: «حجم سرویس افزایش یافت» reads as something they bought, and the referrer never
        // learns that inviting a friend is what paid for it.
        $isGift = (bool) (($order->meta['bulk_gift'] ?? false));
        $isReferral = (bool) (($order->meta['referral_volume'] ?? false) || ($order->meta['referral_days'] ?? false));

        if ($order->meta['add_gb'] ?? false) {
            $gb = (int) $order->meta['add_gb'];

            return TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
                text: match (true) {
                    $isReferral => "🎁 پاداش معرفی دوستان!\n━━━━━━━━━━━━━━\n📦 سرویس: {$svc}\n📊 حجم هدیه: {$gb} گیگابایت\n💾 حجم کل سرویس: ".$account->customerVolumeLabel()."\nممنون که ما را به دوستانتان معرفی کردید 💚",
                    $isGift => "🎁 هدیه ویژه برای شما!\n━━━━━━━━━━━━━━\n📦 سرویس: {$svc}\n📊 حجم هدیه: {$gb} گیگابایت\n💾 حجم کل سرویس: ".$account->customerVolumeLabel()."\nنوش جانتان — از سرویس لذت ببرید 💚",
                    default => "✅ حجم سرویس «{$svc}» با موفقیت افزایش یافت.\n📊 حجم افزوده‌شده: {$gb} گیگابایت\n💾 حجم کل سرویس: ".$account->customerVolumeLabel(),
                },
                chat_id: $chatId,
                reply_markup: ServiceKeyboard::forAccount($account),
            )) === 'sent';
        }

        if ($order->meta['add_days'] ?? false) {
            $days = (int) $order->meta['add_days'];
            $expiry = self::newExpiryLine($account);

            return TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
                text: match (true) {
                    $isReferral => "🎁 پاداش معرفی دوستان!\n━━━━━━━━━━━━━━\n📦 سرویس: {$svc}\n⏳ زمان هدیه: {$days} روز\n{$expiry}\nممنون که ما را به دوستانتان معرفی کردید 💚",
                    $isGift => "🎁 هدیه ویژه برای شما!\n━━━━━━━━━━━━━━\n📦 سرویس: {$svc}\n⏳ زمان هدیه: {$days} روز\n{$expiry}",
                    default => "✅ اعتبار زمانی سرویس «{$svc}» افزایش یافت.\n⏳ زمان افزوده‌شده: {$days} روز\n{$expiry}",
                },
                chat_id: $chatId,
                reply_markup: ServiceKeyboard::forAccount($account),
            )) === 'sent';
        }

        if ($order->meta['add_users'] ?? false) {
            return TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
                text: "✅ ظرفیت اتصال هم‌زمان سرویس «{$svc}» افزایش یافت.\n➕ تعداد افزوده‌شده: ".(int) $order->meta['add_users']." کاربر\n👥 ظرفیت جدید: ".(int) $account->ip_limit.' کاربر',
                chat_id: $chatId,
                reply_markup: ServiceKeyboard::forAccount($account),
            )) === 'sent';
        }

        $bot = TelegramSender::bot($tenant);
        if (! $bot) {
            return false;
        }

        // A whole free service earned by inviting a friend — announced as one.
        //
        // The other two referral payouts already say so: «🎁 پاداش معرفی دوستان» rides on the volume
        // and the days branches above, for the same reason stated there. The service payout, which
        // is the largest of the three, had no branch at all — so a referrer who bought nothing was
        // handed «✅ سرویس شما با موفقیت فعال شد» and a config, with nothing anywhere saying what it
        // was for or that it was free. A seller watching that cannot tell it apart from a reward
        // that never arrived, and reported it as exactly that.
        //
        // A milestone's service is the same kind of payout for a different reason — not one friend's
        // purchase but the Nth friend through the door — so it says THAT, with the count it was for.
        $milestone = (int) ($order->meta['referral_milestone'] ?? 0);
        $expiresLine = $account->expires_at ? Jalali::date($account->expires_at) : 'بدون انقضا';
        $rewardRep = [
            'service' => $svc,
            'count' => Num::persian((string) $milestone),
            'volume' => $account->customerVolumeLabel(),
            'expires' => $expiresLine,
        ];
        $activated = match (true) {
            $milestone > 0 => BotText::get($tenant, 'referral_milestone_service', $rewardRep),
            (bool) ($order->meta['referral_config'] ?? false) => BotText::get($tenant, 'referral_config_reward', $rewardRep),
            // The plan's own delivery text when it has one, else the shop's — see DeliveryText.
            default => DeliveryText::activation($tenant, $order, $account),
        };
        [$activated, $keyboard] = ReferralReceipt::append($order, $activated);
        [$outcome, $m] = TelegramSender::send((string) $tenant->id, fn () => $bot->sendMessage(
            text: $activated,
            chat_id: $chatId,
            reply_markup: $keyboard,
        ));
        // Remember this message so the end-of-trial satisfaction survey can reply to it.
        if (($order->meta['trial'] ?? false) && ($mid = $m?->message_id ?? null)) {
            $account->update(['meta' => array_merge($account->meta ?? [], ['trial_msg_id' => $mid])]);
        }

        // Delivered per the tenant's mode (sublink / configs / both), one message each with QR.
        // The CONFIG is what the customer needs; the activation line above is framing. So the
        // delivery decides the outcome, and the framing only rescues the case where the config
        // itself had nothing to send.
        $delivered = ConfigDelivery::send($bot, $chatId, $account, wayBack: true);

        // «Delivered» here means Telegram accepted the message with the service in it — not that the
        // customer read it, and not that it connects.
        Journey::event('delivery.'.(($delivered || $outcome === 'sent') ? 'sent' : 'failed'), [
            'tenant_id' => (int) $tenant->id,
            'order_id' => (int) $order->id,
            'account_id' => (int) $account->id,
            'type' => (string) $order->type,
        ]);

        return $delivered || $outcome === 'sent';
    }

    /**
     * Tell a reseller's own site that the service it sold through the API is ready.
     *
     * Only fires for an order that came from a reseller, and only when they configured an endpoint —
     * a reseller who sells through Telegram alone never sees this. It carries the connection details
     * because that is the entire point: the API's POST /services could not, provisioning being
     * asynchronous, so without this their storefront has nothing to hand its customer but a poll
     * loop.
     */
    private function notifyResellerWebhook(Order $order, Account $account): void
    {
        $reseller = $order->reseller_id ? Reseller::find($order->reseller_id) : null;
        if (! $reseller || ! $reseller->api_enabled || empty($reseller->webhook_url)) {
            return;
        }

        ResellerWebhookJob::dispatch($reseller->id, $order->type === 'renew' ? 'service.renewed' : 'service.provisioned', [
            'order_id' => (int) $order->id,
            'tracking_number' => $order->tracking_number,
            'service_id' => (int) $account->id,
            'name' => $account->displayName(),
            'status' => (string) $account->status,
            'plan' => $order->plan?->name,
            'data_limit_gb' => $account->data_limit_gb !== null ? (float) $account->data_limit_gb : null,
            'expires_at' => $account->expires_at?->toIso8601String(),
            'subscription_url' => $account->subscription_url,
            'configs' => LoginCredential::links(array_values(array_filter($account->configs ?? []))),
            'credentials' => LoginCredential::payload((array) ($account->configs ?? []), ConnectAddress::forAccount($account)),
        ]);
    }

    /**
     * Notify the tenant's admins about a completed sale/renewal — in full. Fires once the order
     * is actually provisioned (so the figures are final), for every order type: new purchase,
     * renewal (incl. auto-renew), add-volume, add-time, location change, reseller-credit buy,
     * and free trial. Gated by the `notify_admin_sales` switch (default on).
     */
    private function notifyAdmins(Order $order, Account $account): void
    {
        $tenant = $order->tenant;

        // A giveaway service — a wheel's «🎁 کانفیگ», a raffle rank's plan — is not a sale, and is kept
        // out of the sales alert below. It gets its own report instead, on «📊 گزارش‌ها»: who won it,
        // from which giveaway, and the service's username. See Support\PrizeReport.
        if (PrizeReport::source($order) !== null) {
            PrizeReport::send($order, $account);

            return;
        }

        // Auto-relocations are a bulk system action — a summary is sent by MonitorPanels instead,
        // so don't fire a per-account sale notification for each moved service.
        // A bulk gift is a zero-amount shape — one summary from BulkServiceGiftJob beats N zero-amount
        // «sale» alerts, one per gifted service.
        // A referral payout is the shop giving its own stock away, like the gift beside it here: without this it arrived as «🛒 خرید جدید · ۰ تومان · روش پرداخت: —», which is a
        // seller reading a zero-Toman sale at midnight and wondering what broke. The referrer's
        // own «🎁 پاداش معرفی دوستان» message is the record that it happened.
        if (! $tenant?->bot_token || ($order->meta['auto_relocate'] ?? false)
            || ($order->meta['referral_config'] ?? false)
            || ($order->meta['bulk_gift'] ?? false)
            // A raffle prize: the raffle card and its «🎲 raffle.drawn» record are the trace of it, and
            // «🛒 خرید جدید · ۰ تومان» is the alert this list exists to keep out of the seller's chat.
            || ($order->meta['raffle_id'] ?? false)
            // A prize-wheel config is the same giveaway shape, won on a spin instead of a draw.
            || ($order->meta['wheel_prize'] ?? false)) {
            return;
        }
        // Routine sale/renew alerts are toggleable; a free-trial grant ALWAYS alerts admins (abuse watch).
        if (! ($order->meta['trial'] ?? false) && ! $tenant->switch('notify_admin_sales', true)) {
            return;
        }

        // sendHtml, not send: the message carries <blockquote> sections and a copyable tracking
        // code, which would arrive as literal tag text without the HTML parse mode.
        // A free grant (test, gift) is an abuse watch, and the people who act on it
        // manage customers («users»); a paid one is a sale, the stream's own finance/stats.
        // `panels:` the server the stats credit this sale to (Order::panelIds), else where it landed —
        // an admin the owner limited to other panels does not hear of it (AdminPanelScope).
        $panelId = Order::panelIds([$order])[$order->id] ?? ((int) $account->panel_id ?: null);
        AdminNotifier::sendHtml($tenant, self::adminSaleMessage($order, $account), new InlineKeyboardMarkup()->addRow(
            NoticeAction::button('📦 سرویس', "asvc:{$account->id}"),
            NoticeAction::button('👤 مشتری', 'auser:'.(int) $order->bot_user_id),
        ), 'sales', scope: self::isFreeGrant($order) ? ['users', 'finance', 'stats'] : null, panels: [$panelId]);
    }

    /** A service the shop GAVE — a free test, an emergency config, a gift — rather than sold. */
    private static function isFreeGrant(Order $order): bool
    {
        return (bool) ($order->meta['trial'] ?? false)
            || (bool) ($order->meta['emergency'] ?? false)
            || (bool) ($order->meta['bulk_gift'] ?? false)
            || (bool) ($order->meta['admin_gift'] ?? false);
    }

    /**
     * Build the full sale/renewal notification for the admins (pure — unit-testable). HTML.
     *
     * Every interpolated value is escaped. That is not decoration: this is now sent with HTML parse
     * mode, and a customer whose Telegram display name contains a `<` would otherwise produce
     * malformed markup, which Telegram REJECTS — so the one message telling the shop it made a sale
     * would silently fail for exactly the customers with unusual names.
     */
    public static function adminSaleMessage(Order $order, Account $account): string
    {
        $u = $order->botUser;
        $who = trim((string) ($u?->first_name ?? ''));
        $who = $who !== '' ? $who : 'کاربر';

        $isTrial = (bool) ($order->meta['trial'] ?? false);
        // The other one the shop GIVES away. A gift and an emergency config are `type = new`, amount 0,
        // no payment and no plan — «خرید» is the one word this message must not use for a service
        // nobody bought.
        $isEmergency = (bool) ($order->meta['emergency'] ?? false);
        $isGift = (bool) ($order->meta['bulk_gift'] ?? false) || (bool) ($order->meta['admin_gift'] ?? false);
        $free = self::isFreeGrant($order);
        $addGb = (int) ($order->meta['add_gb'] ?? 0);
        $addDays = (int) ($order->meta['add_days'] ?? 0);
        $addUsers = (int) ($order->meta['add_users'] ?? 0);
        $auto = (bool) ($order->meta['auto'] ?? false);

        $header = match (true) {
            $isTrial => '🎁 تست رایگان جدید',
            // Ahead of the add-* branches: an emergency config is minted as its own service, and a
            // seller needs to read it as an OUTAGE happening, not as a sale.
            $isEmergency => '🆘 کانفیگ اضطراری',
            $isGift => '🎀 سرویس هدیه',
            $order->type === 'migrate' => '🧩 تغییر لوکیشن',
            $addGb > 0 => '➕ افزایش حجم',
            $addDays > 0 => '➕ افزایش زمان',
            $addUsers > 0 => '➕ افزایش ظرفیت اتصال هم‌زمان',
            $order->type === 'renew' => $auto ? '🔁 تمدید خودکار' : '🔁 تمدید سرویس',
            default => '🛒 خرید جدید',
        };

        // Settled by an exemption («معافیت»): said as such, with what it would have cost, so the team
        // reads «an admin took this for free» rather than a zero-Toman sale — see ExemptCheckout.
        $exempt = ($order->meta['exempt_free'] ?? false) ? (array) ($order->meta['exempt'] ?? []) : null;
        if ($exempt !== null) {
            $header = '🆓 '.$header.' (معاف از پرداخت)';
        }

        $rail = $order->settlingPayment()?->rail
            ?: (($order->meta['reseller_buy'] ?? false) && $exempt === null ? 'rcredit' : null);
        $railLabel = $exempt !== null
            ? 'معاف (رایگان) — قیمت فهرست '.number_format((int) ($exempt['list_price'] ?? 0)).' تومان'
            : Payment::railLabel($rail, $free ? 'رایگان' : '—');

        $planName = $order->plan?->name ?? match (true) {
            (bool) ($order->meta['custom'] ?? false) => CustomServiceName::of($order->tenant),
            $isTrial => 'تست رایگان',
            $isEmergency => 'کانفیگ اضطراری',
            $isGift => 'سرویس هدیه',
            default => '—',
        };

        // Same three-section shape as the card-to-card review caption, so an admin reads one
        // consistent layout whichever way the money arrived. A wallet, gateway or crypto purchase
        // never produces a receipt to review, so THIS is the only message it generates — it has to
        // stand on its own.
        $user = [
            '🆔 آیدی کاربر: <code>'.($u?->telegram_id ?? '—').'</code>',
            '👤 اسم کاربر: '.e($who),
            '⚡️ نام کاربری: '.($u?->username ? '@'.e($u->username) : '—'),
        ];
        if ($phone = trim((string) ($u?->phone ?? ''))) {
            $user[] = '📞 شماره تماس: <code>'.e($phone).'</code>';
        }
        $user[] = '👛 موجودی کاربر: '.number_format((int) ($u?->wallet_balance ?? 0)).' تومان';

        $service = [];

        // WHICH server the service landed on — the line a seller asked for, having realised the only
        // way to tell two «۱۰ گیگ» sales apart was by their price. «کدوم سرویس رو خریده» is not a
        // question about the plan name when a shop runs several panels; it is a question about the
        // panel, and this message was the one report that never said.
        //
        // Read from the ACCOUNT, not from the order's intended location, because the two differ
        // exactly when it matters most: a fallback panel picked because the first choice was full or
        // unreachable, or a service moved since by automatic relocation. The account records where
        // the config actually is, which is the only answer worth printing.
        if ($panel = trim((string) $account->panel?->name)) {
            $where = e(Str::limit($panel, 40, ''));

            if ($node = trim((string) $account->location?->name)) {
                $where .= ' — '.e(Str::limit($node, 40, ''));
            }

            $service[] = '🌍 سرور: '.$where;
        }

        $service[] = '📝 نام سرویس: '.e($planName);
        if ($addGb > 0) {
            $service[] = "➕ حجم افزوده‌شده: {$addGb} گیگ";
        }
        if ($addDays > 0) {
            $service[] = "➕ زمان افزوده‌شده: {$addDays} روز";
        }
        if ($addUsers > 0) {
            $service[] = "➕ ظرفیت افزوده‌شده: {$addUsers} کاربر";
        }
        $service[] = '📊 حجم کل: '.($account->data_limit_gb ? $account->data_limit_gb.' گیگ' : 'نامحدود');
        $service[] = '📅 انقضا: '.Jalali::date($account->expires_at, 'نامحدود');
        $service[] = '🔖 شناسه سرویس: <code>'.e($account->external_id).'</code>';
        // The link itself, because «سرویس ساخته شد» without it is a report an admin cannot act on.
        // It is the one thing they need to answer «is this customer's config actually working?» —
        // paste it into a client and see — and the alternative is looking the account up in the panel
        // to copy something the bot already had in hand.
        if ($sub = trim((string) $account->subscription_url)) {
            $service[] = '🔗 لینک اشتراک: <code>'.e($sub).'</code>';
        }

        // The same «list → quote → code → paid» explanation the buyer saw on their invoice. Without
        // it a shop watches a sale land at 160,000 against a 200,000 catalogue price with nothing
        // anywhere naming the code that took the rest off — and since a pocketed referral code is applied
        // by itself, the customer may never have typed it either.
        $payment = [
            '💳 روش پرداخت: '.e($railLabel),
            ...PriceBreakdown::lines($order),
            '💰 مبلغ پرداختی: <b>'.number_format((int) $order->amount).'</b> تومان',
        ];

        // What the customer answered before paying. A pool-fulfilled product never reaches the
        // delivery queue, so for that whole shelf this alert is where the seller reads the form.
        $form = FormAnswers::lines($order->meta['answers'] ?? null, html: true);

        $quote = fn (string $title, array $lines) => '<blockquote><b>'.$title.'</b>'."\n".implode("\n", $lines).'</blockquote>';

        return implode("\n\n", [
            '<b>❗️ | '.$header.'</b>',
            $quote('👥 مشخصات کاربر', $user),
            $quote('📦 مشخصات سرویس', $service),
            $quote('🏦 اطلاعات پرداخت', $payment),
            ...($form === [] ? [] : [$quote('📝 پاسخ‌های فرم', array_slice($form, 1))]),
            '🏷 <code>'.e($order->tracking_number).'</code>'
                .' · 🗓 '.Jalali::dateTime($order->created_at ?? $account->created_at),
        ]);
    }
}
