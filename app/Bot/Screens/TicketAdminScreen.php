<?php

namespace App\Bot\Screens;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Support\AdminNav;
use App\Support\AdminNotifier;
use App\Support\CustomerNotice;
use App\Support\Jalali;
use App\Support\MiniApp;
use App\Support\NoticeAction;
use App\Support\NotificationSettings;
use App\Support\Num;
use App\Support\Pager;
use App\Support\ResellerApplications;
use App\Support\TicketAttachments;
use App\Support\TicketDesk;
use App\Support\Ui;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use SergiX44\Nutgram\Telegram\Types\WebApp\WebAppInfo;
use Throwable;

/**
 * The operator's side of support: the queue, one ticket, a reply, and closing it.
 *
 * Split from the customer's screen because they are different jobs. A customer has one ticket and
 * wants the thread; an operator has forty and wants the oldest unanswered one — the two screens
 * happen to render the same rows and share nothing else.
 *
 * Every new customer message announces itself to the operator channel, because a support desk that
 * has to be polled is a support desk with an SLA nobody meets.
 */
class TicketAdminScreen extends BotScreen
{
    public function askReply(BotContext $context, int $ticketId): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $admin = $context->user();
        $ticket = Ticket::where('tenant_id', $context->tenant->id)->find($ticketId);
        if (! $ticket) {
            $context->bot->answerCallbackQuery(text: 'تیکت یافت نشد.', show_alert: true);

            return;
        }
        $chatId = (int) ($context->bot->chatId() ?? 0);
        // Only a CHANNEL swallows the author. A group — the other thing a shop can point its
        // notifications at — delivers staff messages with a `from`, so those keep going through the
        // per-user router they already worked with.
        $inChannel = $chatId !== 0 && app(ChannelReplyScreen::class)->inChannelChat($context);

        if ($inChannel) {
            // Ticket cards are delivered to the shop's notify channel, and staff answer where they
            // read. A reply typed there arrives as an author-less channel post, so it is claimed by
            // state held against the CHANNEL — not by this admin's `awaiting`, which nothing in the
            // channel can ever consume and which would sit armed until it swallowed their next
            // private message to the bot as a ticket reply.
            $meta = $admin->meta ?? [];
            unset($meta['awaiting'], $meta['awaiting_at']);
            $admin->update(['meta' => $meta]);
            app(ChannelReplyScreen::class)->arm($admin->fresh() ?? $admin, $chatId, $ticketId);
        } else {
            app(ChannelReplyScreen::class)->clear($admin);
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => "treply:{$ticketId}"])]);
        }

        // The saved answers, offered before the operator starts typing one of them out again — and
        // only when this shop has any, because an empty picker is a button that teaches people not
        // to tap buttons. Not offered in a channel: the picker draws with editMessageText and the
        // channel path is a reply armed against the CHANNEL, not a screen anybody is navigating.
        $canned = ! $inChannel && CannedReplyScreen::all($context->tenant) !== []
            ? InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('📋 پاسخ آماده', callback_data: "tcanpick:{$ticketId}"))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'cancel'))
            : $this->cancelRow(false);

        // «پشتیبانی در حال نوشتن…» in the customer's open thread. See Ticket::TYPING_SECONDS.
        $ticket->staffStartedTyping();

        $context->bot->answerCallbackQuery();
        $context->bot->sendMessage(
            text: "✍️ پاسخ خود را برای تیکت #{$ticketId} بنویسید:"
                .($inChannel
                    ? "\n💡 همین‌جا در کانال بنویسید؛ پاسخ برای مشتری ارسال می‌شود."
                    : "\n📎 می‌توانید عکس، فایل یا پیام صوتی هم بفرستید؛ توضیحِ زیر آن متن پاسخ می‌شود."),
            reply_markup: $canned,
        );
    }

    /**
     * ❌ لغو on «✏️ پاسخ» — clear the typing indicator askReply() raised.
     *
     * Called by the cancel handler whatever is armed, so it looks for either shape of a pending reply:
     * `awaiting = treply:{id}` in a private chat, or the channel arm (ChannelReplyScreen). Anything else
     * is left alone. Tenant-scoped, so a stale meta can never touch another shop's ticket.
     */
    public function abandonReply(Tenant $tenant, BotUser $admin): void
    {
        $awaiting = (string) ($admin->meta['awaiting'] ?? '');
        $channel = $admin->meta['channel_reply'] ?? null;
        $ticketId = str_starts_with($awaiting, 'treply:')
            ? (int) substr($awaiting, strlen('treply:'))
            : (is_array($channel) ? (int) ($channel['ticket_id'] ?? 0) : 0);
        if ($ticketId <= 0) {
            return;
        }

        Ticket::where('tenant_id', $tenant->id)->find($ticketId)?->staffStoppedTyping();
    }

    /** How long a reply armed from a channel stays claimable. */
    protected const CHANNEL_REPLY_TTL_SECONDS = 21600; // 6h

    /** Is this update happening inside a channel, where posts arrive with no author? */
    /**
     * A photo or file sent while «✍️ پاسخ» is armed IS the reply — its caption the text.
     *
     * Claimed from the onPhoto/onDocument chains before the card-receipt queue, which owns every
     * other photo: an admin answering a ticket with a screenshot used to be told «در حال حاضر سفارشی
     * در انتظار رسید ندارید». Narrow on purpose — only an admin, only while a ticket reply is armed.
     */
    public function receiveAttachment(BotContext $context): bool
    {
        $message = $context->bot->message();
        $group = $message?->media_group_id;

        return TicketAttachments::oneAlbumItemAtATime($context->tenant, $context->user(), $group, fn (): bool => $this->claimAttachment($context, $message, $group));
    }

    private function claimAttachment(BotContext $context, ?Message $message, ?string $group): bool
    {
        // Re-read: while this item waited its turn, the album's first item may have disarmed the step.
        $admin = $context->user()->fresh() ?? $context->user();
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return false;
        }
        $awaiting = (string) ($admin->meta['awaiting'] ?? '');
        $armed = str_starts_with($awaiting, 'treply:');
        // The rest of an album whose first photo already answered «✍️ پاسخ».
        $albumTicket = $armed ? null : TicketAttachments::albumTicket($context->tenant, $admin, $group, 'admin');
        if (! $armed && $albumTicket === null) {
            return false;
        }

        $attachment = TicketAttachments::fromTelegram($message);
        if ($attachment === null) {
            return false;
        }

        // The rest of an album whose first item was told the step had expired: that answer covered
        // the album. Unclaimed, each later photo fell to the receipt queue and was answered «منتظر
        // رسید نیستیم» — or filed against a card order of the admin's own.
        if ($albumTicket === 0) {
            return true;
        }

        // The same half-hour the text path gives an armed step. A «✍️ پاسخ» tapped yesterday and never
        // used must not turn the next picture this admin sends the bot — a screenshot, their own card
        // receipt — into a reply delivered to a customer.
        if ($armed && $this->wizard->hasExpired($admin)) {
            $this->wizard->disarm($admin);
            // A card payment this admin was told to send a receipt for owns the photo instead.
            if (PaymentReviewScreen::promptedPayment($context, $admin->fresh() ?? $admin) !== null) {
                return false;
            }
            $context->bot->sendMessage(
                text: '⌛ مرحلهٔ پاسخ به تیکت منقضی شده بود و این فایل برای مشتری فرستاده نشد. برای پاسخ، دوباره «✍️ پاسخ» را بزنید.',
                reply_markup: $this->backTo('admin:tickets'),
            );
            TicketAttachments::rememberAlbum($context->tenant, $admin, $group, 0, 'admin');

            return true;
        }

        // Telegram's getFile stops at 20 MB, so a bigger file could be relayed to the customer but
        // never shown in the mini-app. Refused here, with the step left armed for a smaller one.
        if ((int) $attachment['attachment_size'] > TicketAttachments::ADMIN_MAX_BYTES) {
            $context->bot->sendMessage(
                text: '❌ فایل بزرگ‌تر از ۲۰ مگابایت است. فایل کوچک‌تری بفرستید یا متن پاسخ را بنویسید.',
                reply_markup: $this->cancelRow(false),
            );

            return true;
        }

        $ticketId = $armed ? (int) substr($awaiting, strlen('treply:')) : (int) $albumTicket;
        if ($armed) {
            $this->wizard->disarm($admin);
            TicketAttachments::rememberAlbum($context->tenant, $admin, $group, $ticketId, 'admin');
        }
        $this->saveReply($context, $admin->fresh() ?? $admin, $ticketId, (string) ($message?->caption ?? ''), $attachment);

        return true;
    }

    /**
     * @param  array<string, mixed>  $attachment  a photo/file the reply carries (see receiveAttachment)
     */
    public function saveReply(BotContext $context, BotUser $admin, int $ticketId, string $reply, array $attachment = []): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            // Used to return in silence: the reply was dropped and whoever wrote it was left
            // watching a chat that said nothing either way.
            $context->bot->sendMessage(text: '⛔ دسترسی ادمین ندارید؛ پاسخ ارسال نشد.', reply_markup: $this->backTo('admin:tickets'));

            return;
        }
        $ticket = Ticket::where('tenant_id', $context->tenant->id)->with('botUser')->find($ticketId);
        if (! $ticket) {
            $context->bot->sendMessage(text: 'تیکت یافت نشد.', reply_markup: $this->backTo('admin:tickets'));

            return;
        }
        // The same path the tickets API takes (TicketDesk): record, deliver, keep the delivered id.
        [, $failure] = TicketDesk::reply($context->bot, $ticket, $reply, $attachment, (int) $admin->telegram_id);

        $context->bot->sendMessage(
            text: $failure === null
                ? "✅ پاسخ تیکت #{$ticket->id} ارسال شد."
                : "⚠️ پاسخ در تیکت #{$ticket->id} ثبت شد، اما به مشتری تحویل نشد.\n❗️ {$failure}\nمتن در تیکت می‌ماند و در «تیکت‌های من» برایش دیده می‌شود.",
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🎫 مشاهده تیکت', callback_data: "aticket:{$ticket->id}"),
                InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:tickets'),
            ),
        );
    }

    /** What a reply looks like in the customer's chat — the same words on first send and on correction. */
    private function replyText(Ticket $ticket, string $reply): string
    {
        return TicketDesk::replyText($ticket, $reply);
    }

    /** Appended to a corrected reply's copy — kept whole when a caption has to be cut. */
    private const EDITED_MARKER = "\n\n✏️ ویرایش شد";

    private function replyKeyboard(Ticket $ticket): InlineKeyboardMarkup
    {
        return TicketDesk::replyKeyboard($ticket);
    }

    public function view(BotContext $context, int $ticketId): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $ticket = Ticket::where('tenant_id', $context->tenant->id)->with(['botUser', 'account.panel'])->find($ticketId);
        if (! $ticket) {
            $context->bot->answerCallbackQuery(text: 'این تیکت پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $ticket->markReadBy('admin');
        $u = $ticket->botUser;
        $header = '👤 '.($u?->first_name ?? '-')." ({$u?->telegram_id})\n";

        // A ticket about a specific service (a disruption report) is unanswerable without knowing
        // which service and whether it is even alive — so say so up front instead of making the
        // admin cross-reference it by hand.
        $account = $ticket->account;
        if ($account) {
            $header .= '📦 سرویس: '.Ui::accountName($account).' — '.Ui::serviceStatus($account->status)."\n"
                .'🖥 پنل: '.($account->panel?->name ?? 'دستی')
                .($account->expires_at ? ' · انقضا: '.Jalali::date($account->expires_at) : '')."\n";
        }

        if ($ticket->archived_at) {
            $header .= '🗄 در آرشیو از '.Jalali::date($ticket->archived_at)."\n";
        }
        $header .= $this->waitingLine($context, $ticket);
        $header .= $this->assigneeLine($context, $ticket);

        $notes = $ticket->messages()->where('is_internal', true)->count();
        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('✏️ پاسخ', callback_data: "treply:{$ticket->id}"),
                // Always offered, count or not: the first note is the one most worth leaving.
                InlineKeyboardButton::make('📝 یادداشت داخلی'.($notes > 0 ? ' ('.Num::persian((string) $notes).')' : ''), callback_data: "tnotes:{$ticket->id}:0"),
            );
        // Only once this admin HAS a reply here to correct.
        $mine = $ticket->messages()->forCustomer()->where('sender', 'admin')->where('author_id', (int) $context->bot->userId())->count();
        if ($mine > 0) {
            $kb->addRow(InlineKeyboardButton::make('✏️ ویرایش پاسخ‌هایم', callback_data: "tedits:{$ticket->id}:0"));
        }
        // Only when there is something to open: the thread names a photo, this is where it is seen.
        $files = $ticket->messages()->whereNotNull('attachment_type')->count();
        if ($files > 0) {
            $kb->addRow(InlineKeyboardButton::make('📎 پیوست‌ها ('.Num::persian((string) $files).')', callback_data: "tatts:{$ticket->id}:0"));
        }
        if ($ticket->status !== 'closed') {
            $kb->addRow(
                InlineKeyboardButton::make(
                    $ticket->assigned_to ? '👤 تغییر مسئول' : '👤 واگذاری به یک ادمین',
                    callback_data: "tassign:{$ticket->id}",
                ),
                InlineKeyboardButton::make('🔒 بستن تیکت', callback_data: "tclose:{$ticket->id}"),
            );
            $kb->addRow($ticket->archived_at
                ? InlineKeyboardButton::make('♻️ برگرداندن به صف', callback_data: "tunarch:{$ticket->id}")
                : InlineKeyboardButton::make('🗄 آرشیو', callback_data: "tarch:{$ticket->id}"));
        }
        // Straight to the reported service's server, and to the customer's file.
        if ($account?->panel_id) {
            $kb->addRow(InlineKeyboardButton::make('🖥 بررسی پنل', callback_data: "apanel:{$account->panel_id}"));
        }
        // A reseller application's conversation: its file — the answers, and ✅ / ❌ — one tap away.
        if ($app = ResellerApplications::ofTicket($ticket)) {
            $kb->addRow(InlineKeyboardButton::make('🤝 پروندهٔ درخواست نمایندگی', callback_data: "rapp:{$app->id}"));
        }
        if ($u) {
            $kb->addRow(InlineKeyboardButton::make('👤 پروندهٔ کاربر', callback_data: "auser:{$u->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:tickets'));
        $context->bot->editMessageText(text: $header.app(SupportScreen::class)->threadText($ticket, 'admin', fn (int $id) => $this->adminLabel($context, $id)), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    // ── Correcting a reply ──────────────────────────────────────────────────────────────────
    //
    // A reply with the wrong price or the wrong server in it is worse than no reply: the customer acts
    // on it. The admin may correct their OWN replies — not a colleague's, whose words those are — and
    // the copy already in the customer's chat is corrected too, by the message id saveReply kept.
    // No time limit: Telegram lets a bot edit its own messages at any age, and the mistake is no less
    // wrong on day three.

    /** «✏️ ویرایش پاسخ‌هایم» — this admin's replies on the ticket, newest first. */
    public function ownReplies(BotContext $context, int $ticketId, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $ticket = Ticket::where('tenant_id', $context->tenant->id)->find($ticketId);
        if (! $ticket) {
            $context->bot->answerCallbackQuery(text: 'این تیکت پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $query = $ticket->messages()->reorder()->forCustomer()->where('sender', 'admin')
            ->where('author_id', (int) $context->bot->userId())->latest('id');
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $rows = $query->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($rows as $m) {
            $label = trim((string) $m->body) !== '' ? (string) $m->body : $m->attachmentLabel();
            $kb->addRow(InlineKeyboardButton::make(
                '✏️ '.Ui::label($label, 30).' · '.Jalali::dateTime($m->created_at).($m->edited_at ? ' (ویرایش‌شده)' : ''),
                callback_data: "tedit:{$m->id}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "tedits:{$ticket->id}:{$p}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aticket:{$ticket->id}"));

        $context->bot->editMessageText(
            text: Ui::screen(
                "✏️ پاسخ‌های شما در تیکت #{$ticket->id}",
                $rows->isEmpty()
                    ? 'پاسخی از شما در این تیکت نیست.'
                    : 'پاسخی را که می‌خواهید اصلاح کنید انتخاب کنید. نسخه‌ای که برای مشتری رفته هم اصلاح می‌شود.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Arm the correction, carrying the ticket so ❌ لغو can return to it. */
    public function askEdit(BotContext $context, int $messageId): void
    {
        if (! $this->requireAdmin($context, 'tickets') || $this->refusedInChannel($context, 'اصلاح پاسخ')) {
            return;
        }
        $message = $this->ownReply($context->tenant, (int) $context->bot->userId(), $messageId);
        if (! $message) {
            $context->bot->answerCallbackQuery(text: 'فقط پاسخ‌های خودتان را می‌توانید ویرایش کنید.', show_alert: true);

            return;
        }
        $this->wizard->arm($context->user(), "tedit:{$message->ticket_id}:{$message->id}");
        $context->bot->answerCallbackQuery();
        $context->bot->sendMessage(
            text: "✏️ متن اصلاح‌شدهٔ پاسخ را بفرستید:\n\nمتن فعلی:\n".(trim((string) $message->body) !== '' ? (string) $message->body : '—'),
            reply_markup: $this->cancelRow(false),
        );
    }

    /** TextRouter `tedit:{ticketId}:{messageId}`. */
    public function saveEdit(BotContext $context, BotUser $admin, string $payload, string $text): void
    {
        $messageId = (int) (explode(':', $payload)[1] ?? 0);
        $message = $this->guards->hasScope($context->tenant, (int) $admin->telegram_id, 'tickets')
            ? $this->ownReply($context->tenant, (int) $admin->telegram_id, $messageId)
            : null;
        if (! $message) {
            $context->bot->sendMessage(text: 'این پاسخ پیدا نشد یا مال شما نیست؛ ویرایش نشد.', reply_markup: $this->backTo('admin:tickets'));

            return;
        }
        if ($text === '' && ! $message->hasAttachment()) {
            $this->reask($context, $admin, "tedit:{$message->ticket_id}:{$message->id}", 'متن خالی است. متن اصلاح‌شده را بفرستید:');

            return;
        }

        $before = (string) $message->body;
        $message->update(['body' => mb_substr($text, 0, 2000), 'edited_at' => now()]);
        AuditLog::record($context->tenant->id, 'ticket.reply_edited', (int) $admin->telegram_id, $message->ticket, [
            'message_id' => $message->id, 'before' => $before, 'after' => $message->body,
        ]);

        $ticket = $message->ticket()->with('botUser')->first();
        $result = '✅ پاسخ ویرایش شد؛ در مینی‌اپ و رشتهٔ تیکت با «ویرایش شد» نمایش داده می‌شود.';
        if ($message->delivered_message_id) {
            $failure = CustomerNotice::correct(
                $context->bot,
                $ticket->botUser,
                $message,
                $this->replyText($ticket, (string) $message->body),
                $this->replyKeyboard($ticket),
                self::EDITED_MARKER,
            );
            $result = $failure === null
                ? '✅ پاسخ ویرایش شد و پیامی که برای مشتری رفته بود هم اصلاح شد.'
                : "⚠️ پاسخ در تیکت ویرایش شد، اما پیامی که قبلاً برای مشتری رفته بود اصلاح نشد.\n❗️ {$failure}";
        }

        $context->bot->sendMessage(
            text: $result,
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🎫 مشاهده تیکت', callback_data: "aticket:{$message->ticket_id}"),
                InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:tickets'),
            ),
        );
    }

    /** One of THIS admin's customer-visible replies, in this shop. */
    private function ownReply(Tenant $tenant, int $telegramId, int $messageId): ?TicketMessage
    {
        return TicketMessage::whereKey($messageId)
            ->forCustomer()
            ->where('sender', 'admin')
            ->where('author_id', $telegramId)
            ->whereHas('ticket', fn ($q) => $q->where('tenant_id', $tenant->id))
            ->with('ticket')
            ->first();
    }

    // ── Internal notes ──────────────────────────────────────────────────────────────────────
    //
    // What one admin needs the next one to know — «دو بار رسید جعلی فرستاده», «سرویسش را دستی
    // جابه‌جا کردم» — kept ON the ticket instead of in somebody's head or a side chat. A note is a
    // ticket message with `is_internal`, written by Ticket::note(), shown in this thread and nowhere
    // a customer can see (TicketMessage::scopeForCustomer on every customer path).
    //
    // A collection like any other here: list + ➕ add + view + ✏️ edit + 🗑 delete. Editing and deleting
    // are the author's, or a full admin's — a scoped support agent cannot rewrite what a colleague
    // wrote about a customer.

    /** «📝 یادداشت‌های داخلی» — newest first, with ➕ always on top. */
    public function notes(BotContext $context, int $ticketId, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $ticket = Ticket::where('tenant_id', $context->tenant->id)->find($ticketId);
        if (! $ticket) {
            $context->bot->answerCallbackQuery(text: 'این تیکت پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $query = $ticket->messages()->reorder()->where('is_internal', true)->latest('id');
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $rows = $query->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ افزودن یادداشت', callback_data: "tnoteadd:{$ticket->id}", style: Ui::PRIMARY));
        foreach ($rows as $n) {
            $kb->addRow(
                InlineKeyboardButton::make('📝 '.Ui::label((string) $n->body, 30).' · '.$this->adminLabel($context, (int) $n->author_id), callback_data: "tnote:{$n->id}"),
                ...($this->mayChangeNote($context, $n) ? [InlineKeyboardButton::make('🗑', callback_data: "tnotedelask:{$n->id}")] : []),
            );
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "tnotes:{$ticket->id}:{$p}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aticket:{$ticket->id}"));

        $context->bot->editMessageText(
            text: Ui::screen(
                "📝 یادداشت‌های داخلی تیکت #{$ticket->id}",
                '🔒 فقط ادمین‌ها این‌ها را می‌بینند؛ برای مشتری ارسال یا نمایش داده نمی‌شوند.',
                '',
                $rows->isEmpty() ? 'هنوز یادداشتی ثبت نشده است.' : 'برای دیدن کامل یا ویرایش، روی یادداشت بزنید.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** One note in full. */
    public function note(BotContext $context, int $noteId): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $note = $this->findNote($context, $noteId);
        if (! $note) {
            $context->bot->answerCallbackQuery(text: 'این یادداشت پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $kb = InlineKeyboardMarkup::make();
        if ($this->mayChangeNote($context, $note)) {
            $kb->addRow(
                InlineKeyboardButton::make('✏️ ویرایش', callback_data: "tnoteedit:{$note->id}"),
                InlineKeyboardButton::make('🗑 حذف', callback_data: "tnotedelask:{$note->id}", style: Ui::DESTRUCTIVE),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "tnotes:{$note->ticket_id}:0"));

        $context->bot->editMessageText(
            text: Ui::screen(
                "📝 یادداشت داخلی — تیکت #{$note->ticket_id}",
                Ui::field('👤', 'نویسنده', $this->adminLabel($context, (int) $note->author_id)),
                Ui::field('🗓', 'زمان', Jalali::dateTime($note->created_at)),
                '',
                (string) $note->body,
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** ➕ — arm the one-field wizard. */
    public function askNote(BotContext $context, int $ticketId): void
    {
        if (! $this->requireAdmin($context, 'tickets') || $this->refusedInChannel($context, 'یادداشت داخلی')) {
            return;
        }
        $ticket = Ticket::where('tenant_id', $context->tenant->id)->find($ticketId);
        if (! $ticket) {
            $context->bot->answerCallbackQuery(text: 'این تیکت پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $this->wizard->arm($context->user(), "tnote:{$ticket->id}");
        $context->bot->answerCallbackQuery();
        $context->bot->sendMessage(
            text: "📝 یادداشت داخلی برای تیکت #{$ticket->id} را بنویسید:
🔒 فقط ادمین‌ها آن را می‌بینند و برای مشتری ارسال نمی‌شود.",
            reply_markup: $this->cancelRow(false),
        );
    }

    /** TextRouter `tnote:{ticketId}`. */
    public function saveNote(BotContext $context, BotUser $admin, int $ticketId, string $text): void
    {
        if (! $this->guards->hasScope($context->tenant, (int) $admin->telegram_id, 'tickets')) {
            $context->bot->sendMessage(text: '⛔ دسترسی به پشتیبانی ندارید؛ یادداشت ثبت نشد.', reply_markup: $this->backTo('admin:tickets'));

            return;
        }
        $ticket = Ticket::where('tenant_id', $context->tenant->id)->find($ticketId);
        if (! $ticket) {
            $context->bot->sendMessage(text: 'تیکت یافت نشد.', reply_markup: $this->backTo('admin:tickets'));

            return;
        }
        $text = trim($text);
        if ($text === '') {
            $this->reask($context, $admin, "tnote:{$ticket->id}", 'یادداشت خالی است. متن یادداشت را بفرستید:');

            return;
        }

        $ticket->note((int) $admin->telegram_id, $text);

        $context->bot->sendMessage(
            text: "✅ یادداشت داخلی روی تیکت #{$ticket->id} ثبت شد.
🔒 برای مشتری ارسال نشد.",
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('📝 یادداشت‌ها', callback_data: "tnotes:{$ticket->id}:0"),
                InlineKeyboardButton::make('🎫 مشاهده تیکت', callback_data: "aticket:{$ticket->id}"),
            ),
        );
    }

    /** ✏️ — arm the edit, carrying the ticket so ❌ لغو can return to it. */
    public function askNoteEdit(BotContext $context, int $noteId): void
    {
        if (! $this->requireAdmin($context, 'tickets') || $this->refusedInChannel($context, 'ویرایش یادداشت')) {
            return;
        }
        $note = $this->findNote($context, $noteId);
        if (! $note || ! $this->mayChangeNote($context, $note)) {
            $context->bot->answerCallbackQuery(text: 'فقط نویسندهٔ یادداشت یا مدیر کل می‌تواند آن را ویرایش کند.', show_alert: true);

            return;
        }
        $this->wizard->arm($context->user(), "tnoteedit:{$note->ticket_id}:{$note->id}");
        $context->bot->answerCallbackQuery();
        $context->bot->sendMessage(
            text: '✏️ متن تازهٔ یادداشت را بفرستید:

متن فعلی:
'.(string) $note->body,
            reply_markup: $this->cancelRow(false),
        );
    }

    /** TextRouter `tnoteedit:{ticketId}:{noteId}`. */
    public function saveNoteEdit(BotContext $context, BotUser $admin, string $payload, string $text): void
    {
        $noteId = (int) (explode(':', $payload)[1] ?? 0);
        $note = $this->findNote($context, $noteId);
        if (! $note || ! $this->mayChange($context->tenant, (int) $admin->telegram_id, $note)) {
            $context->bot->sendMessage(text: 'این یادداشت پیدا نشد یا اجازهٔ ویرایشش را ندارید.', reply_markup: $this->backTo('admin:tickets'));

            return;
        }
        if ($text === '') {
            $this->reask($context, $admin, "tnoteedit:{$note->ticket_id}:{$note->id}", 'متن خالی است. متن تازهٔ یادداشت را بفرستید:');

            return;
        }

        $note->update(['body' => mb_substr($text, 0, 2000)]);

        $context->bot->sendMessage(
            text: '✅ یادداشت ویرایش شد.',
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('📝 یادداشت‌ها', callback_data: "tnotes:{$note->ticket_id}:0"),
                InlineKeyboardButton::make('🎫 مشاهده تیکت', callback_data: "aticket:{$note->ticket_id}"),
            ),
        );
    }

    /** 🗑 — two taps, like every other destructive action here. */
    public function askNoteDelete(BotContext $context, int $noteId): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $note = $this->findNote($context, $noteId);
        if (! $note || ! $this->mayChangeNote($context, $note)) {
            $context->bot->answerCallbackQuery(text: 'فقط نویسندهٔ یادداشت یا مدیر کل می‌تواند آن را حذف کند.', show_alert: true);

            return;
        }
        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف یادداشت داخلی؟', Ui::label((string) $note->body, 200), '', 'این کار برگشت‌پذیر نیست.'),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "tnotedelok:{$note->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "tnote:{$note->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function deleteNote(BotContext $context, int $noteId): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $note = $this->findNote($context, $noteId);
        if (! $note || ! $this->mayChangeNote($context, $note)) {
            $context->bot->answerCallbackQuery(text: 'این یادداشت پیدا نشد یا اجازهٔ حذفش را ندارید.', show_alert: true);

            return;
        }
        $ticketId = (int) $note->ticket_id;
        $note->delete();
        $context->bot->answerCallbackQuery(text: 'یادداشت حذف شد ✅');
        $this->notes($context, $ticketId);
    }

    /**
     * A typed step that cannot be taken in a channel — refused there, with this admin's channel reply
     * disarmed.
     *
     * A channel post has no author, so nothing routes it to this admin's `awaiting`: the text would be
     * lost at best. At worst it is taken for a REPLY — «✏️ پاسخ» tapped a moment earlier arms the
     * channel itself (ChannelReplyScreen), and the next post there goes to the customer. That is how
     * an internal note typed under «برای مشتری ارسال نمی‌شود» reached the customer it was about.
     */
    private function refusedInChannel(BotContext $context, string $what): bool
    {
        $channels = app(ChannelReplyScreen::class);
        if (! $channels->inChannelChat($context)) {
            return false;
        }
        $channels->clear($context->user());
        $context->bot->answerCallbackQuery(
            text: "✋ {$what} را در گفتگوی خصوصی با ربات انجام دهید؛ پیامی که در کانال نوشته شود نویسنده ندارد و ممکن است پاسخ تیکت حساب شود.",
            show_alert: true,
        );

        return true;
    }

    /** A note of THIS shop — never a customer-visible message, whatever id arrives. */
    private function findNote(BotContext $context, int $noteId): ?TicketMessage
    {
        return TicketMessage::whereKey($noteId)
            ->where('is_internal', true)
            ->whereHas('ticket', fn ($q) => $q->where('tenant_id', $context->tenant->id))
            ->first();
    }

    private function mayChangeNote(BotContext $context, TicketMessage $note): bool
    {
        return $this->mayChange($context->tenant, (int) $context->bot->userId(), $note);
    }

    /** The author, or a full admin. */
    private function mayChange(Tenant $tenant, int $telegramId, TicketMessage $message): bool
    {
        return ((int) $message->author_id > 0 && (int) $message->author_id === $telegramId)
            || $this->guards->isFullAdmin($tenant, $telegramId);
    }

    // ── Photos and files ────────────────────────────────────────────────────────────────────
    //
    // The thread is a Telegram text message, so it can only NAME an attachment. This is where one is
    // opened: the list, and a tap that sends the file into the admin's own chat. A customer's upload
    // usually reached the support stream already — this is for the admin who was not reading it, and
    // for the upload that arrived in quiet hours and was kept on disk until somebody asked.

    public function attachments(BotContext $context, int $ticketId, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $ticket = Ticket::where('tenant_id', $context->tenant->id)->with('botUser')->find($ticketId);
        if (! $ticket) {
            $context->bot->answerCallbackQuery(text: 'این تیکت پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $query = $ticket->messages()->reorder()->whereNotNull('attachment_type')->latest('id');
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $rows = $query->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($rows as $m) {
            $who = $m->sender === 'admin' ? '👨‍💻' : '👤';
            $kb->addRow(InlineKeyboardButton::make(
                "{$who} ".Ui::label($m->attachmentLabel(), 28).' · '.Jalali::dateTime($m->created_at),
                callback_data: "tatt:{$m->id}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "tatts:{$ticket->id}:{$p}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aticket:{$ticket->id}"));

        $context->bot->editMessageText(
            text: Ui::screen(
                "📎 پیوست‌های تیکت #{$ticket->id}",
                $rows->isEmpty()
                    ? 'این تیکت پیوستی ندارد.'
                    : "👤 از مشتری · 👨‍💻 از پشتیبانی\nروی هر مورد بزنید تا فایل همین‌جا برایتان ارسال شود.",
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Send one attachment into the admin's chat. */
    public function sendAttachment(BotContext $context, int $messageId): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $message = TicketMessage::whereKey($messageId)
            ->whereHas('ticket', fn ($q) => $q->where('tenant_id', $context->tenant->id))
            ->with('ticket')
            ->first();
        if (! $message || ! $message->hasAttachment()) {
            $context->bot->answerCallbackQuery(text: 'این پیوست پیدا نشد.', show_alert: true);

            return;
        }

        try {
            TicketAttachments::deliver(
                $context->bot,
                (int) $context->bot->chatId(),
                $message,
                "📎 تیکت #{$message->ticket_id} — ".($message->sender === 'admin' ? 'پشتیبانی' : 'مشتری')
                    .' — '.Jalali::dateTime($message->created_at)
                    .(trim((string) $message->body) !== '' ? "\n".$message->body : ''),
                InlineKeyboardMarkup::make()->addRow(NoticeAction::button('🎫 مشاهده تیکت', "aticket:{$message->ticket_id}")),
            );
            $context->bot->answerCallbackQuery(text: 'ارسال شد ✅');
        } catch (Throwable $e) {
            report($e);
            $context->bot->answerCallbackQuery(text: 'ارسال فایل ممکن نشد: '.CustomerNotice::reason($e->getMessage()), show_alert: true);
        }
    }

    // ── Who is dealing with this ────────────────────────────────────────────────────────────
    //
    // `tickets.assigned_to` has existed since the table did and had ZERO references in the entire
    // codebase — not written, not read, not displayed. It is the column that answers the one
    // question a shop with two support people asks every day: «این را کی جواب می‌دهد؟» Without it,
    // both of them open the queue, both start typing, and the customer gets two different answers —
    // or neither does, because each assumed the other had.
    //
    // Stored as a TELEGRAM id, matching `branding['admin_ids']` and every other admin reference in
    // the bot. The column is an unsigned bigint, which holds one.
    //
    // Deliberately advisory, not a lock. Any admin can still reply, reassign or close — a support
    // queue where the wrong person cannot answer at 2am is worse than one where two might. What it
    // buys is that the queue SAYS so, on the list and on the card, before anybody starts typing.

    /** «⏰ ۹ ساعت منتظر پاسخ» on the card — the same fact the queue row carries, spelled out. */
    private function waitingLine(BotContext $context, Ticket $ticket): string
    {
        $since = self::waitingSince($ticket);
        if (! $since) {
            return '';
        }

        $hours = (int) $since->diffInHours(now());
        $sla = NotificationSettings::forTenant($context->tenant)['ticket_sla_hours'];

        return ($hours >= $sla ? '⏰ ' : '🕗 ')
            .'منتظر پاسخ: '.($hours < 1 ? 'کمتر از یک ساعت' : Num::persian((string) $hours).' ساعت')
            .($hours >= $sla ? ' (از مهلت گذشته)' : '')."\n";
    }

    /** «🙋 مسئول: …» for the ticket card, or nothing when it is unassigned. */
    private function assigneeLine(BotContext $context, Ticket $ticket): string
    {
        $id = (int) ($ticket->assigned_to ?? 0);
        if ($id <= 0) {
            return '';
        }

        $me = $id === (int) $context->bot->userId();

        return '🙋 مسئول: '.($me ? 'شما' : $this->adminLabel($context, $id))."\n";
    }

    /**
     * A shop admin as a person rather than as a number.
     *
     * `branding['admin_ids']` holds bare Telegram ids, so the name comes from the BotUser row when
     * that admin has ever used the bot — which is every admin who can be assigned anything.
     */
    private function adminLabel(BotContext $context, int $telegramId): string
    {
        return self::adminName($context->tenant, $telegramId);
    }

    /** A shop admin as a person — shared with the mini app's staff pages. */
    public static function adminName(Tenant $tenant, int $telegramId): string
    {
        $user = BotUser::where('tenant_id', $tenant->id)
            ->where('telegram_id', $telegramId)
            ->first();

        $name = trim((string) ($user?->first_name ?? ''));
        $handle = trim((string) ($user?->username ?? ''));

        return match (true) {
            $name !== '' && $handle !== '' => $name.' (@'.$handle.')',
            $name !== '' => $name,
            $handle !== '' => '@'.$handle,
            default => (string) $telegramId,
        };
    }

    /** The picker: every admin of this shop, plus «خودم» and a way to take the assignment off. */
    public function assignPicker(BotContext $context, int $ticketId): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }

        $ticket = Ticket::where('tenant_id', $context->tenant->id)->find($ticketId);
        if (! $ticket) {
            $context->bot->answerCallbackQuery(text: 'این تیکت پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $me = (int) $context->bot->userId();
        $current = (int) ($ticket->assigned_to ?? 0);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                ($current === $me ? '✅ ' : '').'🙋 خودم',
                callback_data: "tassignto:{$ticket->id}:{$me}",
            ));

        // Only admins who hold the `tickets` scope: assigning a support ticket to the person who can
        // only see the accounting screens produces a name on a card and no notification anybody can
        // act on. Self is added above regardless, because whoever opened this screen already passed
        // the same gate.
        foreach ($this->assignableAdmins($context) as $id) {
            if ($id === $me) {
                continue;
            }
            $kb->addRow(InlineKeyboardButton::make(
                ($current === $id ? '✅ ' : '').'👤 '.$this->adminLabel($context, $id),
                callback_data: "tassignto:{$ticket->id}:{$id}",
            ));
        }

        if ($current > 0) {
            $kb->addRow(InlineKeyboardButton::make('🚫 بدون مسئول', callback_data: "tassignto:{$ticket->id}:0"));
        }

        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aticket:{$ticket->id}"));

        $context->bot->editMessageText(
            text: Ui::screen(
                "👤 مسئول تیکت #{$ticket->id}",
                'فعلاً: '.($current > 0 ? $this->adminLabel($context, $current) : 'بدون مسئول'),
                '',
                'واگذاری فقط برای هماهنگی بین شماست — هر ادمینی همچنان می‌تواند پاسخ بدهد یا تیکت را ببندد.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The shop's admins who can actually work a ticket.
     *
     * @return list<int> telegram ids
     */
    private function assignableAdmins(BotContext $context): array
    {
        $ids = array_map('intval', $context->tenant->branding['admin_ids'] ?? []);

        return array_values(array_filter(
            array_unique($ids),
            fn (int $id) => $id > 0 && $this->guards->hasScope($context->tenant, $id, 'tickets'),
        ));
    }

    /** Assign, reassign, or clear. `0` means «بدون مسئول». */
    public function assign(BotContext $context, int $ticketId, int $telegramId): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }

        $ticket = Ticket::where('tenant_id', $context->tenant->id)->find($ticketId);
        if (! $ticket) {
            $context->bot->answerCallbackQuery(text: 'این تیکت پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        // Never trust the id in the callback: this data sits in a message that may be hours old, and
        // an admin removed since must not be assignable through it. Self is always allowed — the
        // scope check at the top of this method already proved it.
        $me = (int) $context->bot->userId();
        if ($telegramId !== 0 && $telegramId !== $me && ! in_array($telegramId, $this->assignableAdmins($context), true)) {
            $context->bot->answerCallbackQuery(
                text: 'این ادمین دیگر به بخش پشتیبانی دسترسی ندارد.',
                show_alert: true,
            );

            return;
        }

        // When it was handed over, so bot:ticket-release can tell a stale assignment from a live one.
        // On the ticket's own meta rather than a column: it is read by one sweep and shown nowhere,
        // and `assigned_to` is the fact — this is only the timestamp beside it.
        $ticket->update([
            'assigned_to' => $telegramId > 0 ? $telegramId : null,
            'meta' => array_merge($ticket->meta ?? [], [
                'assigned_at' => $telegramId > 0 ? now()->toDateTimeString() : null,
            ]),
        ]);

        AuditLog::record($context->tenant->id, 'ticket.assigned', $me, $ticket, [
            'assigned_to' => $telegramId > 0 ? $telegramId : null,
        ]);

        // Told, not merely recorded. An assignment the assignee does not hear about is a name on a
        // screen they were not looking at. Never to yourself — you just tapped the button.
        if ($telegramId > 0 && $telegramId !== $me) {
            BotHandlers::tellUserFrom(
                $context->bot,
                BotUser::where('tenant_id', $context->tenant->id)->where('telegram_id', $telegramId)->first(),
                Ui::screen(
                    '🎫 یک تیکت به شما واگذار شد',
                    Ui::field('🏷', 'تیکت', '#'.$ticket->id),
                    Ui::field('📌', 'موضوع', Ui::label((string) $ticket->subject, 40)),
                    Ui::field('👤', 'واگذارکننده', $this->adminLabel($context, $me)),
                ),
                InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🎫 مشاهده تیکت', callback_data: "aticket:{$ticket->id}"),
                ),
            );
        }

        $context->bot->answerCallbackQuery(text: $telegramId > 0 ? 'واگذار شد ✅' : 'مسئول برداشته شد');
        $this->view($context, $ticketId);
    }

    public function close(BotContext $context, int $ticketId): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $ticket = Ticket::where('tenant_id', $context->tenant->id)->with('botUser')->find($ticketId);
        if (! $ticket) {
            $context->bot->answerCallbackQuery(text: 'این تیکت پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        TicketDesk::close($context->bot, $ticket);
        $context->bot->answerCallbackQuery(text: 'تیکت بسته شد ✅');
        $this->index($context);
    }

    /**
     * The questions an operator opens this queue with.
     *
     * «همه» is what it always was. The other three are the ones that used to be answered by reading
     * every row: which of these is nobody holding, which are mine, and — the one that decides where
     * to start — who has been waiting longest without an answer. «آرشیو» is what they put aside.
     *
     * @var array<string,string>
     */
    public const FILTERS = [
        'all' => '📋 همه',
        'free' => '🆓 بی‌مسئول',
        'mine' => '🙋 مال من',
        'old' => '⏰ منتظرترین',
        'arch' => '🗄 آرشیو',
    ];

    /**
     * The tickets a filter tab shows — one definition for the bot's queue and the mini app's.
     *
     * @return Builder<Ticket>
     */
    public static function queue(Tenant $tenant, string $filter, int $telegramId): Builder
    {
        // Closed ones too, when they were archived before they closed: put aside is put aside.
        if ($filter === 'arch') {
            return Ticket::where('tenant_id', $tenant->id)->whereNotNull('archived_at');
        }
        $base = Ticket::where('tenant_id', $tenant->id)->whereIn('status', ['open', 'pending'])->notArchived();

        return match ($filter) {
            'free' => $base->whereNull('assigned_to'),
            'mine' => $base->where('assigned_to', $telegramId),
            // Only the ones actually waiting on us, oldest first — «where do I start» has one answer
            // and this is it.
            'old' => $base->where('status', 'open'),
            default => $base,
        };
    }

    /**
     * Is this ticket waiting on US?
     *
     * `post()` writes the status from the sender: a customer's message makes it `open`, an admin's
     * makes it `pending`. So «open» IS «the customer is waiting», and `last_message_at` is when they
     * started waiting — no new column, and no way for a waiting-time to disagree with the thread.
     */
    public static function waitingSince(Ticket $ticket): ?Carbon
    {
        return $ticket->status === 'open' ? $ticket->last_message_at : null;
    }

    /**
     * «⏰ ۹ ساعت» — how long this customer has been waiting, marked when it is past the promise.
     *
     * The SLA hours are the shop's own `ticket_sla_hours`, which is what SendOpsAlertsCommand
     * already alerts on. Reusing it rather than inventing a second threshold is the whole point: the
     * queue now SHOWS the same breach the channel messages about, so a muted channel no longer means
     * an invisible one — and the two cannot drift.
     */
    private function waitLabel(Ticket $ticket, int $slaHours): string
    {
        $since = self::waitingSince($ticket);
        if (! $since) {
            return '';
        }

        $hours = (int) $since->diffInHours(now());
        if ($hours < 1) {
            return '';
        }

        $text = $hours >= 24
            ? Num::persian((string) intdiv($hours, 24)).' روز'
            : Num::persian((string) $hours).' ساعت';

        return ($hours >= $slaHours ? ' ⏰ ' : ' · ').$text;
    }

    public function index(BotContext $context, int $page = 0, string $filter = 'all'): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $context->bot->answerCallbackQuery();

        $filter = isset(self::FILTERS[$filter]) ? $filter : 'all';
        $me = (int) $context->bot->userId();
        $slaHours = NotificationSettings::forTenant($context->tenant)['ticket_sla_hours'];

        $base = self::queue($context->tenant, $filter, $me);

        $total = (clone $base)->count();
        $page = Pager::clamp($page, $total);
        $tickets = $base->with('botUser')
            ->when($filter === 'old', fn ($q) => $q->oldest('last_message_at'), fn ($q) => $q->latest('last_message_at'))
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();
        // Offered on BOTH paths. A shop with no open ticket is exactly the shop whose operator is
        // about to message somebody directly, and hanging the button off the list would have hidden
        // it from them.
        $direct = InlineKeyboardButton::make('✉️ پیام مستقیم به کاربر', callback_data: 'audm:tickets');
        // How this shop wants to be contacted at all — the ticket queue, a direct id, or both.
        $settings = InlineKeyboardButton::make('🆘 تنظیمات پشتیبانی', callback_data: 'admin:supportcfg');
        // Offered whether or not the shop gives its customers the web app (MiniApp::ticketsUrl).
        $url = $context->bot->chat()?->type === ChatType::PRIVATE
            ? MiniApp::ticketsUrl($context->tenant)
            : null;
        $kb = InlineKeyboardMarkup::make();
        if ($url !== null) {
            $kb->addRow(InlineKeyboardButton::make('💬 پاسخ به تیکت‌ها در مینی‌اپ', web_app: WebAppInfo::make(url: $url)));
        }

        if ($tickets->isEmpty()) {
            // The tabs stay on an empty result: «هیچ تیکت بی‌مسئولی نیست» is an answer, and a screen
            // that drops its own navigation when it is empty strands whoever filtered into it.
            $this->addFilterRow($kb, $filter);
            $context->bot->editMessageText(
                text: match ($filter) {
                    'all' => 'تیکت بازی وجود ندارد.',
                    'arch' => 'آرشیو خالی است.',
                    default => 'با این فیلتر تیکتی نیست: '.self::FILTERS[$filter],
                },
                reply_markup: $kb
                    ->addRow($direct)
                    ->addRow($settings)
                    ->addRow(AdminNav::sectionBack($context->tenant, 'admin:people')),
            );

            return;
        }

        foreach ($tickets as $t) {
            $flag = match ($t->status) {
                'open' => '🟢',
                'closed' => '🔒',
                default => '💬',
            };
            // Who has it, before anybody starts typing. «🙋» is mine, «👤» is somebody else's, and
            // nothing at all still means nobody has picked it up — which is the row to take.
            $owner = (int) ($t->assigned_to ?? 0);
            $mark = match (true) {
                $owner === 0 => '',
                $owner === $me => ' 🙋',
                default => ' 👤',
            };
            $kb->addRow(InlineKeyboardButton::make(
                "{$flag} #{$t->id}{$mark} — ".($t->botUser?->first_name ?? '-')
                    .' · '.mb_substr((string) $t->subject, 0, 18).($filter === 'arch' ? '' : $this->waitLabel($t, $slaHours)),
                callback_data: "aticket:{$t->id}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "atq:{$filter}:{$p}");
        $this->addFilterRow($kb, $filter);
        if ($filter !== 'arch') {
            $kb->addRow(InlineKeyboardButton::make('🧹 آرشیو گروهی', callback_data: 'tarchmenu'));
        }
        $kb->addRow($direct);
        $kb->addRow($settings);
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:people'));
        $context->bot->editMessageText(
            text: $filter === 'arch' ? "🗄 آرشیو تیکت‌ها\n📄 ".Pager::label($total, $page)."\n"
                ."این تیکت‌ها در صف و یادآوری‌ها نیستند؛ با پیام تازهٔ مشتری خودکار به صف برمی‌گردند.\n"
                .'🟢 مشتری منتظر پاسخ بود · 💬 پاسخ داده‌اید · 🔒 بسته'
                : '🎫 تیکت‌های باز — '.self::FILTERS[$filter]."\n📄 ".Pager::label($total, $page)."\n"
                ."🙋 مسئولش شمایید · 👤 مسئول دیگری دارد · بدون نشان = هنوز کسی برنداشته\n"
                .'⏰ = بیش از '.Num::persian((string) $slaHours)." ساعت بی‌پاسخ مانده\n"
                .'یکی را انتخاب کنید:',
            reply_markup: $kb,
        );
    }

    /** The tabs, with the current one ticked so it is obvious which list is on screen. */
    private function addFilterRow(InlineKeyboardMarkup $kb, string $current): void
    {
        $row = [];
        foreach (self::FILTERS as $key => $label) {
            $row[] = InlineKeyboardButton::make(
                ($key === $current ? '✅ ' : '').$label,
                callback_data: "atq:{$key}:0",
            );
        }
        // Two-up: four of these on one row is four truncated labels on a phone.
        foreach (array_chunk($row, 2) as $pair) {
            $kb->addRow(...$pair);
        }
    }

    /**
     * A reach-back from a migrated screen into a trait that has not moved yet, and deliberately named
     * rather than reached for through `self::`: when tickets migrate this becomes one call site to
     * repoint instead of a grep for a protected static.
     */
    public function announce(BotContext $context, Ticket $ticket, BotUser $user, string $message, ?TicketMessage $posted = null, string $preface = ''): void
    {
        $this->notifyAdmins($context, $ticket, $user, $message, $posted, $preface);
    }

    /**
     * @param  TicketMessage|null  $posted  the message just posted — when it carries a photo, file or
     *                                      voice note, that media IS the alert, captioned with the header
     * @param  string  $preface  one line of context above the message («↩️ در پاسخ به پیام مستقیم…»)
     */
    public function notifyAdmins(BotContext $context, Ticket $ticket, BotUser $user, string $message, ?TicketMessage $posted = null, string $preface = ''): void
    {
        // Reply is the main action, but the customer's file is what an admin usually needs next
        // (their services, wallet, ban state) — so it is one tap away rather than a search.
        $kb = InlineKeyboardMarkup::make()
            // NoticeAction, not raw callbacks: both of these screens draw with editMessageText, so
            // wired directly they replaced the ticket alert itself — and the alert is what carries
            // the customer's message. Now they open beneath it.
            ->addRow(NoticeAction::button('💬 مشاهده و پاسخ', "aticket:{$ticket->id}"))
            ->addRow(NoticeAction::button('👤 پروندهٔ کاربر', "auser:{$user->id}"));
        // A message on a reseller application goes where the application did — the «🤝 نمایندگان»
        // stream — with its file beside it, so whoever decides applications sees the conversation.
        $application = ResellerApplications::ofTicket($ticket);
        if ($application) {
            $kb->addRow(NoticeAction::button('🤝 پروندهٔ درخواست نمایندگی', "rapp:{$application->id}"));
        }

        // Routed through AdminNotifier rather than DM'd in a loop here. The loop predated stream
        // routing and never caught up: it ignored any channel the shop had configured, and it bypassed
        // the shared per-second send budget, so a burst of tickets could push a tenant into Telegram's
        // rate limit and take unrelated sends down with it. DMs remain the fallback when no channel is
        // set, which is what the old code did in every case.
        $body = trim($message);
        if ($posted?->hasAttachment()) {
            $body = trim($posted->attachmentLabel()."\n".$body);
        }
        $text = "🎫 تیکت #{$ticket->id}\nکاربر: ".($user->first_name ?? '-')." ({$user->telegram_id})\n"
            .($preface !== '' ? $preface."\n" : '')
            ."━━━━━━━━━━━━━━\n{$body}";

        // A photo or a voice note goes to the same place the text alert would, as itself: an admin
        // should hear the voice note where they read the ticket, not be told one exists. When no chat
        // took the media the text alert still goes out — it names the attachment, and «📎 پیوست‌ها»
        // on the ticket opens it. (Quiet hours hold both alike.)
        $stream = $application ? 'resellers' : 'tickets';
        if ($posted?->hasAttachment() && TicketAttachments::announce($context->tenant, $posted, $text, $kb, $stream) > 0) {
            return;
        }
        AdminNotifier::send($context->tenant, $text, $kb, $stream);
    }

    /** How many recent messages a thread renders. See threadText() for why it is bounded. */
    protected const TICKET_THREAD_MESSAGES = 12;

    /** Telegram rejects a message over 4096 characters; stay clear of the edge. */
    protected const TICKET_THREAD_MAX_CHARS = 3800;
}
