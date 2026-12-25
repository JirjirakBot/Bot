<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\RefundRequest;
use App\Models\Tenant;
use App\Services\RefundService;
use App\Support\AdminNav;
use App\Support\AdminNotifier;
use App\Support\CustomerNotice;
use App\Support\Jalali;
use App\Support\MoneyInFlight;
use App\Support\NoticeAction;
use App\Support\Num;
use App\Support\ProRata;
use App\Support\RefundRequests;
use App\Support\Switches;
use App\Support\TelegramSender;
use App\Support\Ui;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The queue of customers asking for their money back, and the decision at the end of it.
 *
 * «دکمه درخواست بازگشت وجه سرویس از سمت کاربر وجود داره؟ که ادمین تأیید کنه» — the second half is
 * this screen. A request is not a refund: it is a customer's claim plus a service the operator can
 * look at, and the money only moves when somebody says so.
 *
 * ── Why it is a queue and not a notification ────────────────────────────────────────────────
 *
 * The notification is sent too, but a notification is a thing that scrolls away. A shop with three
 * admins and a busy channel needs a list that still holds the request tomorrow morning — the same
 * reason pending card receipts have one. So this screen is where the work is done, and the
 * notification is a shortcut into it.
 *
 * ── The switch and the window live HERE ─────────────────────────────────────────────────────
 *
 * Not on a settings screen three sections away. An operator opening this queue for the first time
 * is the person deciding whether the shop offers refunds at all and for how long after a purchase,
 * and those two questions belong beside the answers they produce.
 *
 * ── The decision reuses the operator's own path ─────────────────────────────────────────────
 *
 * Approving runs RefundService with ProRata's figure, exactly as «♻️ حذف سرویس + بازگشت مبلغ» does
 * from the service screen. Nothing about a customer-initiated refund is different once it is agreed,
 * and a second implementation of «money back, service gone» is the one place a copy would diverge
 * expensively.
 */
class RefundRequestScreen extends BotScreen
{
    /** How many requests one page of the queue shows. */
    private const PAGE = 10;

    /**
     * Canned reasons for refusing a request, so the usual «no» is one tap and the customer always gets
     * a clear sentence (the same idea as PaymentReviewService::REASONS for receipts). Keyed by a code
     * the buttons carry, never by the text, so rewording a reason cannot orphan a tap on an old card.
     * «دلیل دیگر» stays as the free-text path for everything else.
     *
     * @var array<string, array{admin: string, customer: string}>
     */
    public const REASONS = [
        'used' => [
            'admin' => 'بیش از نیمی از سرویس مصرف شده',
            'customer' => 'بخش زیادی از حجم یا زمان این سرویس مصرف شده است.',
        ],
        'late' => [
            'admin' => 'مهلت درخواست گذشته',
            'customer' => 'مهلت درخواست بازگشت وجه برای این سرویس تمام شده است.',
        ],
        'not_eligible' => [
            'admin' => 'سرویس مشمول بازگشت وجه نیست',
            'customer' => 'این سرویس طبق شرایط فروشگاه مشمول بازگشت وجه نیست.',
        ],
        'fixed' => [
            'admin' => 'مشکل سرویس برطرف شده',
            'customer' => 'مشکل گزارش‌شده برطرف شده است؛ اگر هنوز ادامه دارد از «پشتیبانی» پیام بدهید.',
        ],
    ];

    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }

        $tenant = $context->tenant;
        $pending = RefundRequest::where('tenant_id', $tenant->id)->pending()
            ->with(['botUser', 'order'])
            ->orderBy('id')
            ->limit(self::PAGE)
            ->get();
        $total = RefundRequests::pendingCount($tenant);
        $window = RefundRequests::windowDays($tenant);

        $kb = new InlineKeyboardMarkup()
            ->addRow(Switches::button($tenant, RefundRequests::SWITCH, 'درخواست بازگشت وجه توسط مشتری'))
            ->addRow(new InlineKeyboardButton(
                '📅 مهلت درخواست: '.($window > 0 ? Num::persian((string) $window).' روز' : 'بدون محدودیت'),
                callback_data: 'setval:refund_request_days',
            ));

        foreach ($pending as $request) {
            $who = trim((string) ($request->botUser?->first_name ?? '')) ?: (string) ($request->botUser?->telegram_id ?? '—');
            $kb->addRow(new InlineKeyboardButton(
                '📨 '.Ui::label($who, 16).' — '.Ui::toman((int) ($request->order?->amount ?? 0))
                    .(($waited = (int) $request->created_at?->diffInDays(now())) > 0 ? ' · '.Num::persian((string) $waited).' روز پیش' : ''),
                callback_data: "refreq:{$request->id}",
            ));
        }

        $kb->addRow(AdminNav::sectionBack($tenant, 'admin:money'));

        $body = match (true) {
            ! RefundRequests::enabled($tenant) => 'این قابلیت خاموش است، پس مشتری‌ها دکمهٔ «درخواست بازگشت وجه» را '
                ."نمی‌بینند.\nبا روشن‌کردنش، هر مشتری می‌تواند برای سرویسی که خریده درخواست بازگشت وجه بدهد و شما "
                .'تأیید یا رد می‌کنید.',
            $total === 0 => 'درخواست بازگشت وجهی در انتظار بررسی نیست.',
            default => Num::persian((string) $total).' درخواست در انتظار بررسی'
                .($total > self::PAGE ? ' (قدیمی‌ترین '.Num::persian((string) self::PAGE).' مورد نشان داده شده)' : '')
                ."\nروی هر مورد بزنید تا سرویس، مبلغ و دلیل مشتری را ببینید.",
        };

        // Where the customer's button is, and the reasons it is not there.
        //
        // «درخواست بازگشت وجه توسط مشتری وقتی فعال میکنم داخل منو مشتری نمیاد.» It is not a menu
        // entry: it is a button on ONE service, because a refund is of one purchase. So a seller who
        // switches it on and looks at the main menu — or at their own free test service, or at a
        // service they bought last month — correctly sees nothing, and had no way to find out why.
        // Each of those silences is right in front of a customer and wrong in front of the seller who
        // owns the setting, so the conditions are stated here, where the switch is.
        if (RefundRequests::enabled($tenant)) {
            $body .= "\n\n📍 مشتری این دکمه را در «📦 سرویس‌های من ← همان سرویس» می‌بیند، نه در منوی اصلی."
                ."\n\nبرای این سرویس‌ها نمایش داده نمی‌شود:"
                ."\n• سرویس رایگان یا تست که با پرداخت تمدید نشده (پرداختی برای بازگشت وجود ندارد)"
                ."\n• خریدی قدیمی‌تر از مهلت"
                .($window > 0 ? ' (الان: '.Num::persian((string) $window).' روز)' : ' (الان: بدون محدودیت)')
                ."\n• سرویسی که قبلاً درخواست داده یا بازگشت وجه گرفته";
        }

        $context->bot->editMessageText(text: "♻️ درخواست‌های بازگشت وجه\n━━━━━━━━━━━━━━\n{$body}", reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * What an operator needs to decide one request, as values — the bot draws them as lines, the mini
     * app as fields, and neither re-derives them.
     *
     * `hold` is the sentence for a pending request that cannot be approved right now (the order is
     * already refunded, is no longer the payment behind the service, or has money still on its way);
     * the request can then only be rejected. `split` is ProRata's reading of the unused part, null
     * when the service or the order is gone.
     *
     * @return array{paid: int, suggested: int, blocked: bool, split: array<string, mixed>|null, refundable: bool, hold: string|null}
     */
    public function assessment(RefundRequest $request): array
    {
        $order = $request->order;
        $account = $request->account;
        $paid = (int) ($order?->amount ?? 0);
        $blocked = $order !== null && RefundService::partialBlocked($order);
        $split = $account !== null && $order !== null ? ProRata::unused($account, $order, adminView: true) : null;

        $refundable = $order !== null && in_array($order->status, ['paid', 'active'], true) && ! ($order->meta['refunded'] ?? false);
        // Asked of a pending request only, and in the order the operator needs the answers: an order
        // that cannot be refunded at all, then one that is no longer the payment behind the service,
        // then one that can — once the money already on its way to the service has landed.
        $hold = match (true) {
            ! $request->isPending() => null,
            ! $refundable => '⚠️ سفارش این درخواست دیگر قابل بازپرداخت نیست (بازپرداخت‌شده یا لغو‌شده).',
            RefundRequests::stale($request) => '⚠️ '.RefundRequests::STALE_NOTE.' بازگشت وجه فقط از پرداخت فعلی سرویس ممکن است؛ '
                .'این درخواست را رد کنید — مشتری می‌تواند درخواست تازه‌ای بدهد یا از پشتیبانی پیام بدهد.',
            $account !== null && ($inFlight = RefundRequests::inFlight($account, $order)) !== null => RefundRequests::inFlightNote($inFlight),
            default => null,
        };

        return [
            'paid' => $paid,
            'suggested' => $split['refund'] ?? 0,
            'blocked' => $blocked,
            'split' => $split,
            'refundable' => $refundable,
            'hold' => $hold,
        ];
    }

    /**
     * One request: what they bought, what is left of it, and what they said.
     *
     * `$notice` is what the decision just taken left for the operator to know — a panel that refused
     * the delete, an account the bot did not build — drawn under the request rather than lost in a
     * popup that disappears.
     */
    public function detail(BotContext $context, int $id, string $notice = ''): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $request = $this->find($context, $id);
        if (! $request) {
            return;
        }

        $order = $request->order;
        $account = $request->account;
        $who = $request->botUser;
        $paid = (int) ($order?->amount ?? 0);
        $lines = [
            Ui::field('👤', 'مشتری', e(trim((string) ($who?->first_name ?? '')) ?: '—')
                .($who?->username ? ' (@'.e((string) $who->username).')' : '')),
            Ui::field('🆔', 'شناسه', (string) ($who?->telegram_id ?? '—')),
            Ui::field('🧾', 'سفارش', e((string) ($order?->tracking_number ?? '—')).' — '.Ui::toman($paid)
                .($order?->type === 'renew' ? ' (تمدید)' : '')),
            Ui::field('📅', 'تاریخ خرید', Jalali::date($order?->created_at, '—')),
            Ui::field('📨', 'تاریخ درخواست', Jalali::date($request->created_at, '—')),
        ];

        $kb = new InlineKeyboardMarkup;
        $assessment = $this->assessment($request);
        $suggested = $assessment['suggested'];
        // Full refund only — see RefundService::partialBlocked(). The customer may ask on such an
        // order like any other; what changes is which answers the operator is offered.
        $blocked = $assessment['blocked'];
        $split = $assessment['split'];

        if ($account === null || $order === null) {
            // Only worth saying while a decision is still open: after approval the service is GONE by
            // design, and repeating it there reads as something having gone wrong.
            if ($request->isPending()) {
                $lines[] = '';
                $lines[] = '⚠️ سرویس این درخواست دیگر وجود ندارد (حذف شده)، پس سهم مصرف‌نشده قابل محاسبه نیست '
                    .'و فقط بازگشت کل مبلغ ممکن است.';
            }
        } else {
            $lines[] = Ui::field('📦', 'سرویس', e($account->displayName()));
            $lines[] = '';
            foreach ($split['lines'] as $line) {
                $lines[] = $line;
            }
            $lines[] = Ui::field('💵', 'سهم مصرف‌نشده', Num::persian((string) (int) round($split['fraction'] * 100)).'٪');
            $lines[] = Ui::field('♻️', 'مبلغ پیشنهادی بازگشت', Ui::toman($suggested));
            if ($blocked && $request->isPending()) {
                $lines[] = '';
                $lines[] = '⚠️ این سفارش از اعتبار نمایندگی عبور کرده است، پس فقط بازگشت کل مبلغ '
                    .'ممکن است — بازگشت جزئی باید سهم آن‌ها را هم به همان نسبت برگرداند و آن کار جداگانه‌ای است.';
            }
        }

        $lines[] = '';
        $lines[] = '✍️ دلیل مشتری: '.e(trim((string) $request->reason) ?: '—');

        $hold = $assessment['hold'];

        if ($request->isPending() && $hold === null) {
            if (! $blocked && $suggested > 0 && $suggested < $paid) {
                $kb->addRow(new InlineKeyboardButton(
                    '✅ تأیید — بازگشت '.Ui::toman($suggested),
                    callback_data: "refreqok:{$request->id}",
                    style: Ui::CONFIRM,
                ));
            }
            $kb->addRow(new InlineKeyboardButton('💰 تأیید — بازگشت کل مبلغ ('.Ui::toman($paid).')', callback_data: "refreqfull:{$request->id}"));
            $kb->addRow(new InlineKeyboardButton('❌ رد درخواست', callback_data: "refreqnoask:{$request->id}"));
        } elseif ($request->isPending()) {
            // Still the operator's to close. It used to be drawn with no buttons at all, so a request
            // whose order had been refunded some other way sat in the queue — and blocked the
            // customer's own «🗑 حذف سرویس» — for ever.
            $lines[] = '';
            $lines[] = $hold;
            $kb->addRow(new InlineKeyboardButton('❌ رد درخواست', callback_data: "refreqnoask:{$request->id}"));
        } else {
            $lines[] = '';
            $lines[] = match ($request->status) {
                'approved' => '✅ این درخواست تأیید شده و '.Ui::toman((int) $request->amount).' برگشت داده شده است.',
                'rejected' => '❌ این درخواست رد شده است'.(trim((string) $request->note) !== '' ? ': '.e(trim((string) $request->note)) : '.'),
                default => '⚠️ سفارش این درخواست دیگر قابل بازپرداخت نیست (بازپرداخت‌شده یا لغو‌شده).',
            };
        }

        if (trim($notice) !== '') {
            $lines[] = '';
            $lines[] = e(trim($notice));
        }

        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:refreq'));

        $context->bot->editMessageText(
            text: Ui::screen('♻️ درخواست بازگشت وجه', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** Agreed: money to the wallet, service gone, customer told. */
    public function approve(BotContext $context, int $id, bool $full): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $request = $this->find($context, $id);
        if (! $request) {
            return;
        }

        $answer = $this->approveRequest($context->tenant, $request, (int) $context->bot->userId(), $full, $context->bot);

        if ($answer['status'] === 'ok') {
            $context->bot->answerCallbackQuery(text: 'تأیید شد ✅');
            $this->detail($context, $id, RefundService::operatorNotes($answer['outcome']['panel_problems']));

            return;
        }

        $context->bot->answerCallbackQuery(text: $answer['message'], show_alert: true);
        // The request moved or the operator's choice no longer fits it: draw it again as it stands.
        if ($answer['redraw']) {
            $this->detail($context, $id);
        }
    }

    /**
     * Decide a refund request in the customer's favour — the whole rule set, free of any chat.
     *
     * The bot's «✅ تأیید» and the mini app's staff page both call this, so there is one answer to
     * «may this request be approved, for how much, and what is the customer told». Every refusal is
     * a sentence plus whether the screen should be redrawn (the request changed under the operator's
     * hands) so a caller can show it however it shows things.
     *
     * @param  int|null  $expect  the amount the operator confirmed, when the caller shows one
     * @return array{status: 'ok', outcome: array<string, mixed>}|array{status: 'refused'|'closed', code: string, message: string, redraw: bool}
     */
    public function approveRequest(Tenant $tenant, RefundRequest $request, int $adminId, bool $full, ?Nutgram $bot = null, ?int $expect = null): array
    {
        if (! $request->isPending()) {
            return $this->refusal('decided', 'این درخواست قبلاً بررسی شده است.', false);
        }

        $order = $request->order;
        $account = $request->account;
        if (! $order) {
            return $this->refusal('no_order', 'سفارش این درخواست پیدا نشد.', false);
        }

        // A partial approval needs the service to measure. If it has gone since this message was
        // drawn — the customer deleted it, or another operator did — falling through to `null` would
        // refund the WHOLE price from a button that said «بازگشت ۵٫۰۰۰», which is the one outcome
        // worse than refusing.
        if (! $full && $account === null) {
            return $this->refusal('need_full', 'سرویس این درخواست حذف شده و سهم مصرف‌نشده قابل محاسبه نیست. صفحه را باز کنید و «بازگشت کل مبلغ» را انتخاب کنید.', true);
        }

        // Same reason a partial refund is refused in RefundService: the reseller-credit
        // reversal is all-or-nothing. Said here so the operator is told what to do instead, rather
        // than reading «قابل بازپرداخت نیست» about an order that is perfectly refundable in full.
        if (! $full && RefundService::partialBlocked($order)) {
            return $this->refusal('partial_blocked', 'این سفارش از اعتبار نمایندگی عبور کرده؛ فقط «بازگشت کل مبلغ» ممکن است.', true);
        }

        // No longer the payment behind the service — see RefundRequests::stale(). Closed rather than
        // paid, and rather than left pending: the stored order is a period the customer has used,
        // and the service it would delete carries a newer payment nobody is refunding.
        if (RefundRequests::stale($request)) {
            return $this->closeStale($tenant, $request, $adminId, $bot);
        }

        // Money still on its way to this service. Approving deletes the service, and that order
        // then fails «account not found» — the plain delete refuses this for the same reason.
        if ($account !== null && ($inFlight = RefundRequests::inFlight($account, $order)) !== null) {
            return $this->refusal('in_flight', '⚠️ برای این سرویس سفارش پرداخت‌شده‌ای در جریان است ('.MoneyInFlight::kindLabel($inFlight).')؛ اول تکلیف آن را روشن کنید.', true);
        }

        // Recomputed now, not carried in the callback data: this message stays on the operator's
        // phone and the customer can keep using the service while it sits there.
        $amount = $full ? null : ProRata::unused($account, $order)['refund'];
        // Used up between the drawing and the tap: «بازگشت ۵٬۰۰۰» would have deleted the service and paid nothing.
        if ($amount !== null && $amount <= 0) {
            return $this->refusal('nothing_left', 'از وقتی این صفحه باز شده، سرویس کامل مصرف شده و سهم مصرف‌نشده صفر است. «بازگشت کل مبلغ» یا «رد» را انتخاب کنید.', true);
        }

        // The figure the operator confirmed (the mini app sends it) against the one just computed: a
        // service used in between moves the pro-rata share, and the money must not follow a number
        // nobody looked at. The bot's buttons carry no figure, so `null` asks nothing.
        if ($expect !== null && $expect !== (int) ($amount ?? $order->amount)) {
            return $this->refusal('amount_changed', 'مبلغ بازگشت وجه تغییر کرده است؛ مبلغ جدید را ببینید و دوباره تأیید کنید.', true);
        }

        // The request rides into the refund and is claimed there, under the order's lock, and marked
        // approved in the same transaction as the money — see RefundService::refund(). Checking it
        // here and writing it afterwards let a rejection land in between.
        $outcome = app(RefundService::class)->refund($order, true, $adminId, $amount, $request);

        if ($outcome === null) {
            $decided = ! (RefundRequest::where('tenant_id', $tenant->id)->whereKey($request->id)->first()?->isPending() ?? false);

            return $this->refusal(
                $decided ? 'decided' : 'not_refundable',
                $decided ? 'این درخواست قبلاً بررسی شده است.' : 'این سفارش قابل بازپرداخت نیست.',
                false,
            );
        }

        AuditLog::record($tenant->id, 'refund_request.approved', $adminId, $request, [
            'amount' => $outcome['amount'],
            'partial' => $outcome['partial'],
        ]);

        $dest = $outcome['to_credit'] ? 'اعتبار نمایندگی شما' : 'کیف پول شما';
        $share = $outcome['partial'] ? ' (سهم مصرف‌نشدهٔ سرویس)' : '';
        $this->tellCustomer($tenant, $bot, $request,
            '✅ درخواست بازگشت وجه شما تأیید شد.'."\n"
            .Ui::toman($outcome['amount'])." به {$dest} اضافه شد{$share}".RefundService::customerServiceNote($outcome).'.'
            .RefundService::clawbackNote($outcome));

        return ['status' => 'ok', 'outcome' => $outcome];
    }

    /**
     * A stale request (RefundRequests::stale) answered: closed, with the reason, and the customer told.
     *
     * A compare-and-set on `pending`, like every other decision on the row, so it cannot overwrite an
     * approval or a refusal that got there first.
     *
     * @return array{status: 'refused'|'closed', code: string, message: string, redraw: bool}
     */
    private function closeStale(Tenant $tenant, RefundRequest $request, int $adminId, ?Nutgram $bot): array
    {
        $closed = RefundRequest::where('tenant_id', $tenant->id)->whereKey($request->id)->pending()->update([
            'status' => 'rejected',
            'note' => RefundRequests::STALE_NOTE,
            'decided_by' => $adminId,
            'decided_at' => now(),
        ]);
        if ($closed === 0) {
            return $this->refusal('decided', 'این درخواست قبلاً بررسی شده است.', true);
        }

        AuditLog::record($tenant->id, 'refund_request.closed', $adminId, $request, [
            'reason' => 'stale',
            'order_id' => $request->order_id,
            'refundable_order_id' => $request->account ? RefundRequests::refundableOrder($request->account)?->id : null,
        ]);

        $this->tellCustomer($tenant, $bot, $request,
            '❌ درخواست بازگشت وجه شما بسته شد: '.RefundRequests::STALE_NOTE
            ."\nسرویس شما بدون تغییر باقی می‌ماند. اگر هنوز بازگشت وجه می‌خواهید، از «پشتیبانی» پیام بدهید.");

        return ['status' => 'closed', 'code' => 'stale', 'message' => 'این درخواست دیگر مربوط به پرداخت فعلی سرویس نیست، پس بسته شد و مبلغی برنگشت.', 'redraw' => true];
    }

    /** @return array{status: 'refused', code: string, message: string, redraw: bool} */
    private function refusal(string $code, string $message, bool $redraw): array
    {
        return ['status' => 'refused', 'code' => $code, 'message' => $message, 'redraw' => $redraw];
    }

    /**
     * Tell the customer what was decided — through the chat's own bot when there is one, else the shop's.
     *
     * Best-effort: the decision is made and recorded, and a customer who has blocked the bot must not
     * turn a refund into an error.
     */
    private function tellCustomer(Tenant $tenant, ?Nutgram $bot, RefundRequest $request, string $text): void
    {
        $bot ??= TelegramSender::bot($tenant);
        if ($bot === null) {
            return;
        }

        CustomerNotice::tell($bot, $request->botUser, $text);
    }

    /** Refused — and «رد شد» is never the whole answer, so a note is asked for. */
    public function askNote(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $request = $this->find($context, $id);
        if (! $request) {
            return;
        }
        if (! $request->isPending()) {
            $context->bot->answerCallbackQuery(text: 'این درخواست قبلاً بررسی شده است.', show_alert: true);

            return;
        }

        $kb = new InlineKeyboardMarkup;
        foreach (self::REASONS as $code => $reason) {
            $kb->addRow(new InlineKeyboardButton('❌ '.$reason['admin'], callback_data: "refreqrj:{$request->id}:{$code}", style: Ui::DESTRUCTIVE));
        }
        $kb->addRow(new InlineKeyboardButton('✍️ دلیل دیگر', callback_data: "refreqnoother:{$request->id}"));
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "refreq:{$request->id}"));

        $context->bot->editMessageText(
            text: "❌ رد درخواست\n━━━━━━━━━━━━━━\nدلیل رد را انتخاب کنید؛ متن آن برای مشتری فرستاده می‌شود.",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** «✍️ دلیل دیگر» — the free-text path. */
    public function askOtherNote(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $request = $this->find($context, $id);
        if (! $request) {
            return;
        }
        if (! $request->isPending()) {
            $context->bot->answerCallbackQuery(text: 'این درخواست قبلاً بررسی شده است.', show_alert: true);

            return;
        }

        $admin = $context->user();
        $this->wizard->arm($admin, "refreqno:{$request->id}");
        $context->bot->editMessageText(
            text: "❌ رد درخواست\n━━━━━━━━━━━━━━\nدلیل رد را بنویسید؛ همین متن برای مشتری فرستاده می‌شود.\n"
                .'اگر دلیلی ندارید، «-» بفرستید.',
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    /** A canned reason tapped — refused with its customer sentence, through the same path as typed notes. */
    public function rejectWithReason(BotContext $context, int $id, string $code): void
    {
        if (! $this->requireAdmin($context, 'finance')) {
            return;
        }
        $reason = self::REASONS[$code] ?? null;
        $request = $this->find($context, $id);
        if (! $request || $reason === null) {
            $context->bot->answerCallbackQuery(text: 'این گزینه دیگر معتبر نیست.', show_alert: true);

            return;
        }

        $admin = $context->user();
        if (! $request->isPending() || ! $this->rejectRequest($context->tenant, $request, (int) $admin->telegram_id, $reason['customer'], $context->bot)) {
            $context->bot->answerCallbackQuery(text: 'این درخواست قبلاً بررسی شده است.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: '❌ درخواست رد شد و به مشتری اطلاع داده شد.',
            reply_markup: $this->backTo("refreq:{$request->id}", '🔙 بازگشت'),
        );
        $context->bot->answerCallbackQuery();
    }

    public function reject(BotContext $context, BotUser $admin, string $payload, string $note): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $request = RefundRequest::where('tenant_id', $context->tenant->id)->find((int) $payload);
        if (! $request || ! $request->isPending()) {
            $context->bot->sendMessage(text: 'این درخواست پیدا نشد یا قبلاً بررسی شده است.', reply_markup: $this->backTo('admin:refreq', '🔙 بازگشت'));

            return;
        }

        if (! $this->rejectRequest($context->tenant, $request, (int) $admin->telegram_id, $note, $context->bot)) {
            $context->bot->sendMessage(text: 'این درخواست پیدا نشد یا قبلاً بررسی شده است.', reply_markup: $this->backTo("refreq:{$request->id}", '🔙 بازگشت'));

            return;
        }

        $context->bot->sendMessage(
            text: '❌ درخواست رد شد و به مشتری اطلاع داده شد.',
            reply_markup: $this->backTo("refreq:{$request->id}", '🔙 بازگشت'),
        );
    }

    /**
     * Refuse a pending request with a note and tell the customer — false when it was no longer pending.
     *
     * A compare-and-set on `pending`, not a save of the row read above. The note is typed in a
     * second message, often a minute later, and an approval that landed in between had already
     * paid the customer and deleted the service — overwriting it with «rejected» then told them
     * «سرویس شما بدون تغییر باقی می‌ماند» about money and a service that had both moved.
     */
    public function rejectRequest(Tenant $tenant, RefundRequest $request, int $adminId, string $note, ?Nutgram $bot = null): bool
    {
        $note = trim($note) === '-' ? '' : Ui::clip($note, 500);
        $closed = RefundRequest::where('tenant_id', $tenant->id)->whereKey($request->id)->pending()->update([
            'status' => 'rejected',
            'note' => $note !== '' ? $note : null,
            'decided_by' => $adminId,
            'decided_at' => now(),
        ]);
        if ($closed === 0) {
            return false;
        }
        $request->refresh();
        AuditLog::record($tenant->id, 'refund_request.rejected', $adminId, $request, [
            'note' => $note,
        ]);

        $this->tellCustomer($tenant, $bot, $request,
            '❌ درخواست بازگشت وجه شما تأیید نشد'.($note !== '' ? ": {$note}" : '.')
            ."\nسرویس شما بدون تغییر باقی می‌ماند. اگر توضیحی دارید، از «پشتیبانی» پیام بدهید.");

        return true;
    }

    /**
     * Tell the shop a request has arrived, with a button straight into it.
     *
     * On the `orders` stream, which is where everything waiting for an approval already goes — a
     * refund request is the same shape as a card receipt: somebody is waiting for a yes or a no.
     */
    public function notifyShop(Tenant $tenant, RefundRequest $request): void
    {
        $who = trim((string) ($request->botUser?->first_name ?? '')) ?: (string) ($request->botUser?->telegram_id ?? '—');

        AdminNotifier::send(
            $tenant,
            "♻️ درخواست بازگشت وجه\n━━━━━━━━━━━━━━\n"
                .'👤 '.$who."\n"
                .'🧾 سفارش '.($request->order?->tracking_number ?? '—').' — '.Ui::toman((int) ($request->order?->amount ?? 0))."\n"
                .'✍️ '.(trim((string) $request->reason) ?: '—'),
            // NoticeAction: `refreq:` draws with editMessageText, so this button used to replace the
            // request notification with the review screen — and the notification is the shop's
            // record that a refund was asked for at all.
            new InlineKeyboardMarkup()->addRow(
                NoticeAction::button('بررسی درخواست', "refreq:{$request->id}"),
            ),
            stream: 'orders',
        );
    }

    private function find(BotContext $context, int $id): ?RefundRequest
    {
        $request = RefundRequest::where('tenant_id', $context->tenant->id)
            ->with(['botUser', 'order', 'account.panel'])
            ->find($id);

        if (! $request) {
            $context->bot->answerCallbackQuery(text: 'این درخواست پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $request;
    }
}
