<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\DirectMessage;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Support\BotText;
use App\Support\EmergencyConfig;
use App\Support\Jalali;
use App\Support\MaintenanceSettings;
use App\Support\Pager;
use App\Support\ResellerApplications;
use App\Support\SupportContact;
use App\Support\Switches;
use App\Support\TicketAttachments;
use App\Support\Ui;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use Throwable;

/**
 * The customer's side of support: open a ticket, read the thread, reply.
 *
 * A thread rather than a message, because the alternative — a customer messaging the bot and an admin
 * messaging back through some other channel — loses the history the moment either of them scrolls.
 *
 * ── The thread is clipped, and the newest end is what survives ──────────────────────────────
 *
 * Telegram refuses a message past a size, so a long thread cannot be shown whole. It keeps the most
 * recent exchanges and says how many were dropped, because the top of a support thread is «my
 * internet stopped» and the bottom is the part anybody is still acting on. Truncating the other way
 * would leave both sides reading history and neither reading the question.
 */
class SupportScreen extends BotScreen
{
    /** How many recent messages a thread renders. See threadText() for why it is bounded. */
    protected const TICKET_THREAD_MESSAGES = 12;

    /** Telegram rejects a message over 4096 characters; stay clear of the edge. */
    protected const TICKET_THREAD_MAX_CHARS = 3800;

    /**
     * Support home — which is whatever the shop actually offers.
     *
     * Two independent halves (see SupportConfigScreen): the ticket queue, and the shop's own contact
     * id shown as something to tap. A seller who answers people in their DMs turns the first off and
     * the second on; one with staff does the opposite; a shop that wants both gets both.
     */
    public function index(BotContext $context, int $page = 0): void
    {
        $user = $context->user();
        $tickets = Switches::enabled($context->tenant, 'support_tickets');
        $direct = SupportContact::offered($context->tenant);

        $open = collect();
        $ticketTotal = 0;
        if ($tickets) {
            $open = Ticket::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)
                ->whereIn('status', ['open', 'pending'])->latest('last_message_at')
                ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();
            $ticketTotal = Ticket::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)
                ->whereIn('status', ['open', 'pending'])->count();
        }

        $kb = InlineKeyboardMarkup::make();
        foreach ($open as $t) {
            $flag = $t->status === 'pending' ? '💬' : '🟢';
            $kb->addRow(InlineKeyboardButton::make("{$flag} تیکت #{$t->id} — ".mb_substr((string) $t->subject, 0, 30), callback_data: "uticket:{$t->id}"));
        }

        // A URL button when the id is a username, and nothing when it is a numeric id — that cannot
        // be a working link for somebody who has never met the account, so it goes in the text
        // instead. See SupportContact.
        if ($direct && ($url = SupportContact::url($context->tenant)) !== null) {
            $kb->addRow(InlineKeyboardButton::make('💬 گفتگو با پشتیبانی', url: $url));
        }


        // The status page is a shop's choice: a seller running one server has nothing to report on
        // it, and a page listing every location is a page that invites questions about each. Its own
        // switch, defaulting on so nothing changes for shops that never touch it. «گزارش مشکل» files
        // a ticket, so it belongs to the ticket half and goes when that goes.
        $secondRow = array_filter([
            Switches::enabled($context->tenant, 'service_status')
                ? InlineKeyboardButton::make('📡 وضعیت سرویس‌ها', callback_data: 'menu:serverstatus')
                : null,
            $tickets ? InlineKeyboardButton::make('🐞 گزارش مشکل', callback_data: 'reportproblem') : null,
        ]);
        if ($secondRow !== []) {
            $kb->addRow(...$secondRow);
        }

        if ($tickets) {
            Pager::addNav($kb, $ticketTotal, $page, fn (int $pg) => "utpage:{$pg}");
            $kb->addRow(InlineKeyboardButton::make('➕ تیکت جدید', callback_data: 'ticketnew'));
            // Only when there is an archive to open. A shop's first customer has no closed tickets,
            // and a button onto an empty screen is a button that teaches people not to tap buttons.
            if ($this->closedCount($context) > 0) {
                $kb->addRow(InlineKeyboardButton::make('🗂 تیکت‌های بسته', callback_data: 'utclosed:0'));
            }
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:main'));

        // The contact is repeated in the text whenever it is offered: a copyable line is the only
        // form that works for a numeric id, and it is the form somebody forwards to a friend.
        $contactLine = $direct
            ? "\n💬 پشتیبانی: ".SupportContact::label($context->tenant)
            : '';

        $text = match (true) {
            ! $tickets && ! $direct => "🆘 پشتیبانی\n━━━━━━━━━━━━━━\nدر حال حاضر راه ارتباطی فعالی ثبت نشده است.",
            ! $tickets => "🆘 پشتیبانی\n━━━━━━━━━━━━━━\nبرای هر سؤال یا مشکلی مستقیماً به پشتیبانی پیام بدهید.{$contactLine}",
            $open->isEmpty() => "🆘 پشتیبانی\n━━━━━━━━━━━━━━\nتیکت بازی ندارید. برای ارسال پیام جدید، «تیکت جدید» را بزنید.{$contactLine}",
            default => "🆘 پشتیبانی\n━━━━━━━━━━━━━━\nتیکت‌های باز شما در زیر آمده — یکی را برای ادامه گفتگو انتخاب کنید، یا تیکت جدیدی بسازید.{$contactLine}",
        };
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    // ── «📡 وضعیت سرویس‌ها» and «🐞 گزارش مشکل» ─────────────────────────────────────────────────

    /**
     * Which servers answer right now, as the customer knows them.
     *
     * Checked on the ACTION and not only on the button: callback data lives in a message on the
     * customer's phone forever, so «📡 وضعیت سرویس‌ها» from last month is still one tap away after the
     * seller switched the page off, and a page that answers a button the shop has withdrawn is the
     * same defect as a plan that can still be bought after being delisted.
     */
    public function serverStatus(BotContext $context): void
    {
        if (! Switches::enabled($context->tenant, 'service_status')) {
            $context->bot->answerCallbackQuery(text: 'این بخش در حال حاضر فعال نیست.', show_alert: true);

            return;
        }

        $panels = $this->reportedPanels($context, $context->user());

        $lines = [];
        $m = MaintenanceSettings::forTenant($this->source($context));
        if (MaintenanceSettings::inWindow($m)) {
            $lines[] = '🛠 '.$m['message'];
            $lines[] = '';
        }

        // One line per SERVER, under the name «🛒 خرید سرویس» and the customer's own service show —
        // never a location's. A location is the panel's inbound as the seller's panel calls it
        // («A», «Data», «8080», «Reality»): words the customer has never seen.
        //
        // «در دسترس», not «فعال»: the probe asks whether the panel's API answers, nothing about how
        // fast the path to it is. A green «فعال» beside a service that crawls is the page telling the
        // customer their problem is not real — so the page says what it measured, and where to go
        // when that is not their problem.
        if ($panels->isEmpty()) {
            $lines[] = 'در حال حاضر سروری برای نمایش وجود ندارد.';
        } else {
            foreach ($panels as $panel) {
                $badge = self::panelIsUp($panel) ? '🟢 در دسترس' : '🔴 اختلال';
                $lines[] = '🖥 '.e($panel->name)." — {$badge}";
            }
        }
        $lines[] = '';
        // WHEN, not «every few minutes»: the question this page answers is «is the shop's 🟢 newer
        // than my problem?», and an old probe is allowed to look old.
        $lines[] = $this->lastCheckedLine($panels);
        if ($panels->isNotEmpty() && Switches::enabled($context->tenant, 'support_tickets')) {
            $lines[] = 'ℹ️ این صفحه در دسترس بودن سرورها را نشان می‌دهد، نه سرعت. اگر سرویس‌تان کند است یا وصل نمی‌شود، «🐞 گزارش مشکل» را بزنید.';
        }

        $kb = InlineKeyboardMarkup::make();
        if (EmergencyConfig::policyFor($context->tenant)['enabled']) {
            $kb->addRow(InlineKeyboardButton::make('🆘 کانفیگ اضطراری', callback_data: 'emgreq'));
        }
        if (Switches::enabled($context->tenant, 'support_tickets')) {
            $kb->addRow(InlineKeyboardButton::make('🐞 گزارش مشکل', callback_data: 'reportproblem'));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:support'));
        $context->bot->editMessageText(text: Ui::screen('📡 وضعیت سرویس‌ها', ...$lines), reply_markup: $kb, parse_mode: 'HTML');
        $context->bot->answerCallbackQuery();
    }

    /** «🟢 در دسترس» or «🔴 اختلال» — what the status page says about one server. */
    public static function panelIsUp(\App\Models\Panel $panel): bool
    {
        return $panel->status === 'active';
    }

    /**
     * «🕗 آخرین بررسی: ۴ دقیقه پیش» — or the plain truth when nothing has been checked.
     *
     * `panels.last_health_at` is stamped by the health monitor. A shop that never switched monitoring
     * on has never stamped it, and saying so is better than implying a check that does not happen.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\Panel>  $panels
     */
    public function lastCheckedLine($panels): string
    {
        $latest = $panels->map(fn ($p) => $p->last_health_at)->filter()->max();

        if (! $latest) {
            return 'ℹ️ پایش خودکار سرورها برای این فروشگاه فعال نیست؛ وضعیت بالا دستی تنظیم می‌شود.';
        }

        $stale = \Illuminate\Support\Carbon::parse($latest)->lt(now()->subHour());

        return ($stale ? '⚠️ ' : '🕗 ').'آخرین بررسی: '.\Illuminate\Support\Carbon::parse($latest)->diffForHumans()
            .($stale ? ' — ممکن است به‌روز نباشد.' : '');
    }

    /**
     * The servers this customer can recognise: the ones on sale to them, and the ones their own
     * services run on.
     *
     * On sale: the same audience, «نمایش در فروشگاه» and hidden-panel rules «🛒 خرید سرویس» applies
     * (BuyScreen::scope), so the page cannot name a server the buy menu hides from this person. A
     * server that is down stays on the list — the buy menu drops an unreachable panel, and this page
     * exists to say exactly that. Their own: a server withdrawn from sale still carries the services
     * already on it, and «is MY server up?» is the question the page is opened with. Never a
     * `disabled` panel — the seller took it out of service.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\Panel>
     */
    public function reportedPanels(BotContext $context, BotUser $user): \Illuminate\Support\Collection
    {
        [$allowed, , $hidden] = app(BuyScreen::class)->scope($context, $user);

        $own = \App\Models\Account::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)
            ->where('status', 'active')->whereNotNull('panel_id')->distinct()->pluck('panel_id')->all();

        return $this->source($context)->panels()
            ->where('status', '!=', 'disabled')
            ->where(fn ($q) => $q->whereIn('id', $own ?: [0])
                ->orWhere(fn ($q) => $q->shopVisible()
                    ->whereIn('audience', $allowed)
                    ->when($hidden, fn ($q) => $q->whereNotIn('id', $hidden))
                    ->whereHas('locations', fn ($l) => $l->where('sale_enabled', true))))
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    /** «🐞 گزارش مشکل» — a lightweight ticket: one prompt, one message (or a screenshot). */
    public function reportForm(BotContext $context): void
    {
        // This files a Ticket, so it belongs to the ticket half of «پشتیبانی» and has to go when the
        // shop switches that off — a report into a queue nobody reads is worse than a refusal,
        // because the customer believes they have been heard.
        if (! $this->ticketsOpen($context)) {
            return;
        }

        $user = $context->user();
        $this->wizard->arm($user, 'reportproblem');
        $context->bot->editMessageText(
            text: "🐞 گزارش مشکل\n━━━━━━━━━━━━━━\nمشکل خود را در یک پیام بنویسید و بفرستید؛ همکاران ما در سریع‌ترین زمان پیگیری می‌کنند.\n".self::ATTACH_HINT,
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * TextRouter `reportproblem` — the report arrives and becomes a ticket of category «report».
     *
     * @param  array<string, mixed>  $attachment  a screenshot or voice note sent instead of (or with) the words
     */
    public function saveReport(BotContext $context, BotUser $user, string $message, array $attachment = []): ?Ticket
    {
        // A step armed before the seller switched the queue off, answered after.
        if (($refusal = self::ticketsOffReason($context->tenant)) !== null) {
            $context->bot->sendMessage(text: $refusal, reply_markup: $this->backTo('menu:support', '🆘 پشتیبانی'));

            return null;
        }

        $message = trim($message);
        if ($message === '' && $attachment === []) {
            $this->reask($context, $user, 'reportproblem', 'پیام خالی است. لطفاً مشکل را بنویسید:');

            return null;
        }
        $ticket = Ticket::create([
            'tenant_id' => $context->tenant->id,
            'bot_user_id' => $user->id,
            'subject' => mb_substr(self::subjectOf($message, $attachment), 0, 120),
            'category' => 'report',
            'status' => 'open',
            'last_message_at' => now(),
        ]);
        $posted = $ticket->post('user', $message, $attachment);
        app(TicketAdminScreen::class)->announce($context, $ticket, $user, $message, $posted);

        $context->bot->sendMessage(
            text: "✅ گزارش شما ثبت شد (کد #{$ticket->id}). پاسخ پشتیبانی از همین‌جا برایتان ارسال می‌شود.",
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:support')),
        );

        return $ticket;
    }

    /** How many of this customer's own tickets have been closed. */
    private function closedCount(BotContext $context): int
    {
        return Ticket::where('tenant_id', $context->tenant->id)
            ->where('bot_user_id', $context->user()->id)
            ->where('status', 'closed')
            ->count();
    }

    /**
     * «🗂 تیکت‌های بسته» — the answer the shop already gave.
     *
     * Support home lists open and pending only, which is right: it is a queue of things still
     * happening. But a closed ticket does not stop being useful the moment it is closed — «چطور روی
     * ویندوز وصل شوم» was answered in it, and with no way back to that thread the customer's only
     * move is to open a second ticket asking the same question. Which is what they did.
     *
     * Read-only by construction: the thread renders, and the reply button is absent because
     * `view()` already withholds it on a closed ticket. Re-opening is «تیکت جدید», deliberately —
     * a thread from March reopened in September is a thread whose first ten messages are wrong.
     */
    public function closed(BotContext $context, int $page = 0): void
    {
        if (! $this->ticketsOpen($context)) {
            return;
        }

        $user = $context->user();
        $query = Ticket::where('tenant_id', $context->tenant->id)
            ->where('bot_user_id', $user->id)
            ->where('status', 'closed');

        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $rows = $query->latest('last_message_at')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($rows as $t) {
            $kb->addRow(InlineKeyboardButton::make(
                '🔒 تیکت #'.$t->id.' — '.mb_substr((string) $t->subject, 0, 30),
                callback_data: "uticket:{$t->id}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "utclosed:{$p}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:support'));

        $lines = ['🗂 تیکت‌های بسته', '━━━━━━━━━━━━━━'];
        $lines[] = $rows->isEmpty()
            ? 'تیکت بسته‌ای ندارید.'
            : 'گفتگوهای پایان‌یافتهٔ شما. برای خواندن یکی را انتخاب کنید؛ برای موضوع تازه «تیکت جدید» بسازید.';
        if (($nav = Pager::label($total, $page)) !== '' && $total > Pager::PER_PAGE) {
            $lines[] = '';
            $lines[] = "📄 {$nav}";
        }

        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * Refuse a ticket action for a shop that has switched the queue off.
     *
     * Checked on the ACTION and not only on the button, for the reason every gate in this bot is:
     * callback data lives in a message on the customer's phone forever, so «➕ تیکت جدید» from last
     * month still reaches this handler — and a ticket filed into a queue nobody reads is worse than
     * a refusal, because the customer believes they have been heard.
     */
    private function ticketsOpen(BotContext $context): bool
    {
        $refusal = self::ticketsOffReason($context->tenant);
        if ($refusal === null) {
            return true;
        }

        $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

        return false;
    }

    /**
     * Why this shop takes no new ticket messages right now, in Persian — or null when it does.
     *
     * One sentence for the bot and the mini-app alike: the mini-app's composer is refused with the
     * same words, so a customer is never told two different things about the same switch.
     */
    public static function ticketsOffReason(Tenant $tenant): ?string
    {
        if (Switches::enabled($tenant, 'support_tickets')) {
            return null;
        }

        return SupportContact::offered($tenant)
            ? 'سیستم تیکت غیرفعال است. لطفاً مستقیماً به پشتیبانی پیام بدهید: '.SupportContact::label($tenant)
            : 'سیستم تیکت در حال حاضر غیرفعال است.';
    }

    /** Told under every ticket prompt: a customer cannot guess that a screenshot or a voice note is welcome. */
    public const ATTACH_HINT = '📎 می‌توانید عکس، فایل یا پیام صوتی هم بفرستید.';

    public function create(BotContext $context): void
    {
        if (! $this->ticketsOpen($context)) {
            return;
        }
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => 'support'])]);
        $supportText = BotText::get($context->tenant, 'support_new')."\n\n".self::ATTACH_HINT;
        $context->bot->editMessageText(text: $supportText, reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    /**
     * @param  array<string, mixed>  $attachment  a photo/voice/file the message carries (see receiveAttachment)
     */
    public function saveMessage(BotContext $context, BotUser $user, string $message, array $attachment = []): Ticket
    {
        $ticket = Ticket::create([
            'tenant_id' => $context->tenant->id,
            'bot_user_id' => $user->id,
            'subject' => mb_substr(self::subjectOf($message, $attachment), 0, 120),
            'status' => 'open',
            'last_message_at' => now(),
        ]);
        $posted = $ticket->post('user', $message, $attachment);

        $context->bot->sendMessage(
            text: "✅ تیکت #{$ticket->id} ثبت شد. پاسخ همینجا ارسال می‌شود؛ می‌توانید همین تیکت را ادامه دهید.",
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🎫 مشاهده تیکت', callback_data: "uticket:{$ticket->id}")),
        );
        app(TicketAdminScreen::class)->announce($context, $ticket, $user, $message, $posted);

        return $ticket;
    }

    /**
     * Does a ticket's text read as «my VPN does not work»? Deliberately loose: a false match costs one
     * helpful button under a ticket that is filed anyway; a miss costs the customer the wait.
     */
    public static function soundsLikeConnectionTrouble(string $text): bool
    {
        $text = mb_strtolower(str_replace("\u{200C}", ' ', $text));

        return preg_match('/وصل|کانکت|قطع|کار\s*نمی|نمی\s*شه|نمیشه|نمی\s*کنه|نمیکنه|سرعت|کنده|کند\s|کند$|پینگ|باز\s*نمی|فیلتر|connect|ping|timeout|slow|disconnect/u', $text) === 1;
    }

    /**
     * A ticket's subject: what the customer wrote, or — for a ticket that opened with only a photo or
     * a voice note — what it carries, so the queue row says «🎤 پیام صوتی» instead of nothing.
     *
     * @param  array<string, mixed>  $attachment
     */
    public static function subjectOf(string $message, array $attachment): string
    {
        $message = trim($message);

        return $message !== '' || $attachment === []
            ? $message
            : (new TicketMessage($attachment))->attachmentLabel();
    }

    // ── Photos, files and voice notes from the bot ──────────────────────────────────────────────
    //
    // A customer composing a ticket used to be able to send TEXT only. A screenshot of the error —
    // the single most useful thing they could send — fell through to the card-receipt queue, which
    // owns every other photo the bot receives, and was filed as a payment receipt or answered with
    // «سفارشی در انتظار رسید ندارید». A voice note reached nothing at all.

    /** The steps a customer is writing to support in: new ticket, reply, problem report, answer to a DM. */
    private const TICKET_STEPS = ['support', 'utreply', 'reportproblem', 'dmreply'];

    /**
     * Claim a photo, file, voice note or video while the customer is in a ticket step.
     *
     * Asked from the media handler chains ahead of the receipt queue, and narrow on purpose: only
     * while one of TICKET_STEPS is armed (or an earlier item of the same album was filed on a ticket a
     * moment ago). Everywhere else it returns false and the photo goes where photos always went.
     */
    public function receiveAttachment(BotContext $context): bool
    {
        $message = $context->bot->message();
        $group = $message?->media_group_id;

        // A ticket step is a private conversation. The same person posting a picture in the shop's
        // group, with «تیکت جدید» still armed in their DM, is talking to the room: filing that picture
        // on a ticket — and announcing «✅ تیکت ثبت شد» to the group — is the wrong answer twice.
        if (! self::inPrivateChat($message)) {
            return false;
        }

        return TicketAttachments::oneAlbumItemAtATime($context->tenant, $context->user(), $group, function () use ($context, $message, $group): bool {
            // Re-read: while this item waited its turn, the album's first item may have disarmed the step.
            $user = $context->user()->fresh() ?? $context->user();
            $awaiting = (string) ($user->meta['awaiting'] ?? '');
            [$step, $arg] = array_pad(explode(':', $awaiting, 2), 2, '');
            $inStep = in_array($step, self::TICKET_STEPS, true);
            $albumTicket = $inStep ? null : TicketAttachments::albumTicket($context->tenant, $user, $group);

            if (! $inStep && $albumTicket === null) {
                return false;
            }

            $attachment = TicketAttachments::fromTelegram($message);
            if ($attachment === null) {
                return false;
            }

            // The rest of an album whose first item was answered WITHOUT a ticket — the step had
            // expired, the queue was off, the ticket was closed. That answer covered the album; left
            // unclaimed, every later photo fell to the receipt queue: «منتظر رسید نیستیم» once per
            // photo, or photo #2 filed as a young card order's payment proof right after photo #1 was
            // told nothing had been recorded.
            if ($albumTicket === 0) {
                return true;
            }

            // The same half-hour the text path gives an armed step: a «تیکت جدید» tapped yesterday
            // must not turn today's card receipt into a support message.
            // A reply on a reseller application's conversation is taken while the general queue is off.
            $refusal = $step === 'utreply' && $this->liveApplicationTicket($context, (int) $arg, $user)
                ? null
                : self::ticketsOffReason($context->tenant);
            if ($inStep && ($this->wizard->hasExpired($user) || $refusal !== null)) {
                $this->wizard->disarm($user);
                if (PaymentReviewScreen::promptedPayment($context, $user->fresh() ?? $user) !== null) {
                    return false;
                }
                $context->bot->sendMessage(
                    text: $refusal ?? '⌛ مرحلهٔ ارسال پیام به پشتیبانی منقضی شده بود و این فایل ثبت نشد. برای ادامه، از «🆘 پشتیبانی» دوباره شروع کنید.',
                    reply_markup: $this->backTo('menu:support', '🆘 پشتیبانی'),
                );
                TicketAttachments::rememberAlbum($context->tenant, $user, $group, 0);

                return true;
            }

            // Refused with the step left armed, so a smaller file or a sentence still lands.
            $why = TicketAttachments::botRefusal($attachment)
                ?? (TicketAttachments::throttled($context->tenant, $user)
                    ? 'در چند دقیقهٔ اخیر فایل زیادی فرستاده‌اید؛ کمی بعد دوباره بفرستید یا مشکل را بنویسید.'
                    : null);
            if ($why !== null) {
                $context->bot->sendMessage(text: "❌ {$why}", reply_markup: $inStep ? $this->stepKeyboard($user) : null);

                return true;
            }
            TicketAttachments::spendBudget($context->tenant, $user);

            $caption = (string) ($message?->caption ?? '');

            if (! $inStep) {
                // The rest of an album whose first item already answered the step.
                $this->saveReply($context, $user, (int) $albumTicket, $caption, $attachment, confirm: false);

                return true;
            }

            // The text path drops the step before routing; so does this.
            $this->wizard->disarm($user);
            $user = $user->fresh() ?? $user;

            $ticket = match ($step) {
                'support' => $this->saveMessage($context, $user, $caption, $attachment),
                'reportproblem' => $this->saveReport($context, $user, $caption, $attachment),
                'utreply' => $this->saveReply($context, $user, (int) $arg, $caption, $attachment),
                'dmreply' => $this->saveDirectReply($context, $user, (int) $arg, $caption, $attachment),
            };
            // 0 when the step answered without a ticket (closed, gone, switched off): the rest of the
            // album is covered by that one answer.
            TicketAttachments::rememberAlbum($context->tenant, $user, $group, $ticket !== null ? $ticket->id : 0);

            return true;
        });
    }

    /** Is this message from a one-to-one chat with the bot? A message with no chat type counts as one. */
    private static function inPrivateChat(?Message $message): bool
    {
        $type = $message?->chat?->type;
        if ($type === null) {
            return true;
        }

        return ($type instanceof ChatType ? $type->value : (string) $type) === 'private';
    }

    // ── Answering an admin's private message ────────────────────────────────────────────────────
    //
    // «✉️ ارسال پیام» from a customer's card reached them as a dead end: a message from support with
    // no way to answer it but to open a ticket and explain from nothing what support had just said.
    // The message now carries «🎫 پاسخ / تیکت» (see DirectMessages), and the ticket it opens starts
    // with the admin's own words, so whoever picks it up reads the question and the answer together.

    /** «🎫 پاسخ / تیکت» under an admin's message — arm the answer; the ticket opens when it arrives. */
    public function replyToDirect(BotContext $context, int $directId): void
    {
        if (! $this->ticketsOpen($context)) {
            return;
        }

        $user = $context->user();
        // The customer's own message in this shop, and nobody else's: the id in a button is not proof.
        $dm = DirectMessage::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->find($directId);
        if (! $dm) {
            $context->bot->answerCallbackQuery(text: 'این پیام پیدا نشد.', show_alert: true);

            return;
        }

        // A second tap continues the conversation the first one opened, while it is still open.
        $ticket = $dm->ticket_id
            ? Ticket::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->where('status', '!=', 'closed')->find($dm->ticket_id)
            : null;

        if ($ticket) {
            $this->wizard->arm($user, "utreply:{$ticket->id}");
            $prompt = "✍️ پاسخ خود را برای تیکت #{$ticket->id} بنویسید:";
        } else {
            $this->wizard->arm($user, "dmreply:{$dm->id}");
            $prompt = "✍️ پاسخ خود را به این پیام بنویسید.\nبرای پشتیبانی یک تیکت باز می‌شود و همین پیام هم در آن نقل می‌شود.";
        }

        // A new message, not an edit: the admin's message is the thing being answered and stays put.
        $context->bot->sendMessage(text: $prompt."\n".self::ATTACH_HINT, reply_markup: $this->stepKeyboard($user->fresh() ?? $user));
        $context->bot->answerCallbackQuery();
    }

    /**
     * TextRouter `dmreply:{id}` — the customer's answer arrives; the ticket opens with the admin's
     * message first in the thread and the answer under it.
     *
     * @param  array<string, mixed>  $attachment
     */
    public function saveDirectReply(BotContext $context, BotUser $user, int $directId, string $reply, array $attachment = []): ?Ticket
    {
        if (($refusal = self::ticketsOffReason($context->tenant)) !== null) {
            $context->bot->sendMessage(text: $refusal, reply_markup: $this->backTo('menu:main', '🏠 منوی اصلی'));

            return null;
        }

        $dm = DirectMessage::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->find($directId);
        if (! $dm) {
            $context->bot->sendMessage(text: 'این پیام پیدا نشد؛ از «🆘 پشتیبانی» تیکت جدید بسازید.', reply_markup: $this->backTo('menu:support', '🆘 پشتیبانی'));

            return null;
        }
        if (trim($reply) === '' && $attachment === []) {
            $this->reask($context, $user, "dmreply:{$dm->id}", 'پیام خالی است. پاسخ خود را بنویسید:');

            return null;
        }

        // Two answers sent in quick succession must land on one ticket, not two — a photo and a
        // sentence sent together arrive as parallel webhooks, both still holding the armed step. The
        // DM row is locked while it is read and claimed, so the second waits for the first and then
        // finds the ticket it opened.
        [$ticket, $posted] = DB::transaction(function () use ($context, $user, $dm, $reply, $attachment): array {
            $dm = DirectMessage::whereKey($dm->id)->lockForUpdate()->first() ?? $dm;
            $open = $dm->ticket_id
                ? Ticket::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->where('status', '!=', 'closed')->find($dm->ticket_id)
                : null;
            if ($open) {
                return [$open, null];
            }

            $ticket = Ticket::create([
                'tenant_id' => $context->tenant->id,
                'bot_user_id' => $user->id,
                'subject' => mb_substr('↩️ '.(self::subjectOf($reply, $attachment) ?: 'پاسخ به پیام پشتیبانی'), 0, 120),
                'status' => 'open',
                'last_message_at' => now(),
                'meta' => ['direct_message_id' => $dm->id],
            ]);
            // The admin's message, as the admin's — already in the customer's chat, so already read.
            $ticket->messages()->create([
                'sender' => 'admin',
                'author_id' => $dm->author_id,
                'body' => mb_substr((string) $dm->body, 0, 2000),
                'read_at' => now(),
                'created_at' => $dm->created_at,
            ]);
            $posted = $ticket->post('user', $reply, $attachment);
            $dm->update(['ticket_id' => $ticket->id]);

            return [$ticket, $posted];
        });
        if ($posted === null) {
            return $this->saveReply($context, $user, $ticket->id, $reply, $attachment);
        }

        $context->bot->sendMessage(
            text: "✅ پاسخ شما ثبت شد و تیکت #{$ticket->id} برایش باز شد. جواب پشتیبانی همینجا می‌رسد.",
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🎫 مشاهده تیکت', callback_data: "uticket:{$ticket->id}")),
        );
        app(TicketAdminScreen::class)->announce(
            $context, $ticket, $user, $reply, $posted,
            '↩️ در پاسخ به پیام مستقیم: «'.Ui::label((string) $dm->body, 120).'»',
        );

        return $ticket;
    }

    /**
     * Render the tail of a ticket thread.
     *
     * This used to render EVERY message. Ticket::post() allows 2000 characters each, so three
     * messages were enough to blow past Telegram's 4096-character limit — at which point the send
     * threw and the ticket became unopenable for the customer AND the admin, with no way back. It
     * also meant loading an unbounded relation to build a string that could never be delivered.
     * Only the recent tail is fetched, and the result is clamped as a backstop.
     */
    /**
     * @param  (callable(int): string)|null  $authorName  names an internal note's author (the admin
     *                                                    screen passes its own adminLabel); notes are
     *                                                    only ever drawn for the admin viewer
     */
    public function threadText(Ticket $ticket, string $viewer = 'user', ?callable $authorName = null): string
    {
        $limit = self::TICKET_THREAD_MESSAGES;
        // reorder() first: the messages() relation bakes in orderBy('id') ascending, so appending
        // latest('id') would leave `ORDER BY id asc, id desc` — ascending wins and we would fetch
        // the OLDEST messages and hide the newest, which is precisely backwards.
        // The staff's internal notes are part of the ADMIN's thread and never of the customer's.
        $recent = $ticket->messages()->reorder()
            ->when($viewer !== 'admin', fn ($q) => $q->forCustomer())
            ->latest('id')->limit($limit + 1)->get();
        $hasOlder = $recent->count() > $limit;
        $recent = $recent->take($limit)->reverse()->values();

        $lines = ["🎫 تیکت #{$ticket->id} — ".$this->statusLabel($ticket->status), '━━━━━━━━━━━━━━'];
        if ($hasOlder) {
            $lines[] = '⋯ پیام‌های قدیمی‌تر نمایش داده نشده‌اند.';
        }
        foreach ($recent as $m) {
            // Labels and ticks belong to whoever is READING the thread. One shared perspective
            // labelled the customer's message «👤 شما» inside the admin view too, so an admin whose
            // reply had never been posted read the customer's own words back under "you" and took
            // the ticket for answered.
            $mine = $m->sender === ($viewer === 'admin' ? 'admin' : 'user');
            $who = match (true) {
                // Unmistakable in the admin's thread, so nobody reads a note as the reply that went out.
                (bool) $m->is_internal => '📝 یادداشت داخلی'.($authorName && $m->author_id ? ' — '.$authorName((int) $m->author_id) : ''),
                $mine => $m->sender === 'admin' ? '👨‍💻 شما' : '👤 شما',
                $m->sender === 'admin' => '👨‍💻 پشتیبانی',
                default => '👤 '.(trim((string) $ticket->botUser?->first_name) ?: 'مشتری'),
            };
            // A tick reports whether the OTHER side has read it, so it only means something on the
            // reader's own messages.
            $tick = $mine && ! $m->is_internal ? ($m->read_at ? ' ✓✓' : ' ✓') : '';
            $react = $m->reaction ? '  '.$m->reaction : '';
            // A Telegram thread is text, so a photo or file is named rather than shown; the admin
            // opens it from «📎 پیوست‌ها», the customer already has it in the chat.
            $body = trim(($m->hasAttachment() ? $m->attachmentLabel()."\n" : '').$m->body);
            $edited = $m->edited_at ? ' · ✏️ ویرایش شد' : '';
            $lines[] = "{$who} — ".Jalali::dateTime($m->created_at).$edited.$tick.$react."\n{$body}";
        }

        $text = implode("\n\n", $lines);

        // Even 12 max-length messages would overflow, so clamp rather than let the send fail.
        return mb_strlen($text) > self::TICKET_THREAD_MAX_CHARS
            ? mb_substr($text, -self::TICKET_THREAD_MAX_CHARS)
            : $text;
    }

    public function statusLabel(string $s): string
    {
        return ['open' => '🟢 باز', 'pending' => '💬 پاسخ داده شد', 'closed' => '🔒 بسته'][$s] ?? $s;
    }

    /** Customer opens their own ticket thread (marks admin replies read → double-tick for admin). */
    public function view(BotContext $context, int $ticketId): void
    {
        $user = $context->user();
        $application = $this->liveApplicationTicket($context, $ticketId, $user);
        if (! $application && ! $this->ticketsOpen($context)) {
            return;
        }

        $ticket = Ticket::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->find($ticketId);
        if (! $ticket) {
            $context->bot->answerCallbackQuery(text: 'تیکت یافت نشد.', show_alert: true);

            return;
        }
        $ticket->markReadBy('user');
        $kb = InlineKeyboardMarkup::make();
        if ($ticket->status !== 'closed' || $application) {
            $kb->addRow(InlineKeyboardButton::make('✏️ پاسخ', callback_data: "utreply:{$ticket->id}"));
        }
        // A reseller application's conversation goes back to the application, not the ticket list.
        $kb->addRow($application
            ? InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rapphome')
            : InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:support'));
        $context->bot->editMessageText(text: $this->threadText($ticket), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function askReply(BotContext $context, int $ticketId): void
    {
        $user = $context->user();
        $application = $this->liveApplicationTicket($context, $ticketId, $user);
        if (! $application && ! $this->ticketsOpen($context)) {
            return;
        }

        $ticket = Ticket::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->find($ticketId);
        if (! $ticket || ($ticket->status === 'closed' && ! $application)) {
            $context->bot->answerCallbackQuery(text: 'این تیکت قابل پاسخ نیست.', show_alert: true);

            return;
        }
        $this->wizard->arm($user, "utreply:{$ticketId}");
        $context->bot->editMessageText(text: "✍️ پاسخ خود را برای تیکت #{$ticketId} بنویسید:\n".self::ATTACH_HINT, reply_markup: $this->stepKeyboard($user));
        $context->bot->answerCallbackQuery();
    }

    /**
     * @param  array<string, mixed>  $attachment  a photo/voice/file the reply carries (see receiveAttachment)
     * @param  bool  $confirm  false for the later items of an album — one «ثبت شد» per album, not per photo
     */
    public function saveReply(BotContext $context, BotUser $user, int $ticketId, string $reply, array $attachment = [], bool $confirm = true): ?Ticket
    {
        $ticket = Ticket::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->find($ticketId);
        if (! $ticket || ($ticket->status === 'closed' && ! $this->liveApplicationTicket($context, $ticketId, $user))) {
            $context->bot->sendMessage(text: 'این تیکت قابل پاسخ نیست.', reply_markup: $this->backTo('menu:main', '🏠 منوی اصلی'));

            return null;
        }
        $posted = $ticket->post('user', $reply, $attachment);
        if ($confirm) {
            $context->bot->sendMessage(
                text: '✅ پاسخ شما ثبت شد.',
                reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🎫 مشاهده تیکت', callback_data: "uticket:{$ticket->id}")),
            );
        }
        app(TicketAdminScreen::class)->announce($context, $ticket, $user, $reply, $posted);
        // Only on the reply that carries the words: the later items of an album have none to answer.
        if ($confirm) {
        }

        return $ticket;
    }

    /**
     * Is this ticket the conversation of the customer's reseller application, still being decided?
     *
     * That conversation stays open when the shop's general ticket queue is switched off, and after an
     * admin closes the ticket: taking applications is the owner asking people to apply, and the
     * applicant must be able to answer «تا حالا فروش داشتی؟» until the application is decided.
     */
    private function liveApplicationTicket(BotContext $context, int $ticketId, BotUser $user): bool
    {
        $ticket = Ticket::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)->find($ticketId);

        return $ticket !== null && (bool) ResellerApplications::ofTicket($ticket)?->isPending();
    }
}
