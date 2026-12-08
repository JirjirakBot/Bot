<?php

namespace App\Bot\Screens;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\AdminNav;
use App\Support\AdminNotifier;
use App\Support\ExportSchedule;
use App\Support\NoticeAction;
use App\Support\NotificationChannels;
use App\Support\ReceiptReview;
use App\Support\Ui;
use Illuminate\Support\Carbon;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatMemberUpdated;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Where the bot posts what an operator needs to see: sales, receipts, outages, tickets.
 *
 * Separate streams rather than one firehose, because the people who watch them differ — a support
 * agent wants tickets and nothing else, an owner wants sales, and the shop that routes all four into
 * one channel ends up reading none of them.
 *
 * ── Connecting a channel is a capture, not a form ───────────────────────────────────────────
 *
 * The admin arms a stream and then FORWARDS a message from the channel, or posts in it. The bot reads
 * the real chat id from the update it receives, which is the only way to get an id that is certainly
 * right — a numeric id typed by hand is one digit away from posting a shop's revenue into a stranger's
 * channel, and a @username stops working the moment the channel is made private.
 *
 * warnIfLost() exists because a channel can be deleted or the bot removed from it long after setup,
 * and a notification stream that has silently stopped is worse than one never configured: the shop
 * believes it is being told.
 */
class NotifyChannelScreen extends BotScreen
{
    /**
     * The owner-only streams (NotificationChannels::OWNER_ONLY) behind the export's own gate: the
     * owner and a full admin, or — in a reseller's bot — its full admin. See ShopExportScreen.
     */
    private function mayManage(BotContext $context, string $stream): bool
    {
        if (! NotificationChannels::ownerOnly($stream)) {
            return true;
        }

        return $context->isReseller()
            ? $this->requireFullAdmin($context)
            : $this->requireOwner($context, 'settings') && $this->requireFullAdmin($context);
    }

    /**
     * mayManage() without the alert — for deciding what to DRAW, and for re-asking about somebody who
     * is not the one tapping (the admin who armed a stream, when the bot's promotion arrives).
     */
    private function managesQuietly(BotContext $context, string $stream, ?int $telegramId = null): bool
    {
        if (! NotificationChannels::ownerOnly($stream)) {
            return true;
        }
        $id = $telegramId ?? $context->telegramId();
        $full = $this->guards->fullAdmin($context->tenant, $id)->allowed;

        return $context->isReseller()
            ? $full
            : $full && $this->guards->owner($context->tenant, $id, 'settings')->allowed;
    }

    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $configured = NotificationChannels::all($context->tenant);
        $kb = InlineKeyboardMarkup::make();
        foreach (NotificationChannels::STREAMS as $stream => $meta) {
            // A row that only ever answers «شما دسترسی ندارید» is not a row.
            if (! $this->managesQuietly($context, $stream)) {
                continue;
            }
            $c = $configured[$stream] ?? null;
            $mark = $c ? '🟢' : '⚪️';
            $kb->addRow(InlineKeyboardButton::make(
                $mark.' '.$meta['label'].($c ? ' · '.mb_substr($c['title'] ?: 'کانال', 0, 20) : ''),
                callback_data: "ncstream:{$stream}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🧵 گروه با تاپیک (همه در یک گروه)', callback_data: 'admin:notifyforum'));
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:config'));

        $context->bot->editMessageText(
            text: "📡 مقصد اعلان‌ها\n━━━━━━━━━━━━━━\n"
                ."به‌جای ارسال جداگانه به هر ادمین، هر دسته اعلان را به یک کانال بفرستید.\n\n"
                ."🟢 = تنظیم‌شده · ⚪️ = فعلاً به پیوی ادمین‌ها ارسال می‌شود\n"
                ."ℹ️ اگر کانالی تنظیم نشود یا ارسال به آن ناموفق باشد، اعلان به پیوی ادمین‌ها می‌رود.\n\n"
                .'🧵 می‌توانید به‌جای چند کانال، یک «گروه با تاپیک» بسازید و هر دسته را در تاپیک خودش بگذارید.',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** One stream: its current channel, or the instructions to connect one. */
    public function stream(BotContext $context, string $stream): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! $this->mayManage($context, $stream)) {
            return;
        }
        if (! NotificationChannels::isStream($stream)) {
            $context->bot->answerCallbackQuery(text: 'دسته نامعتبر است.', show_alert: true);

            return;
        }

        $meta = NotificationChannels::STREAMS[$stream];
        $c = NotificationChannels::for($context->tenant, $stream);
        $kb = InlineKeyboardMarkup::make();

        if ($c) {
            $topic = $c['thread_id']
                ? '🧵 تاپیک: '.($c['topic_name'] ?: '#'.$c['thread_id'])."\n"
                : ($c['is_forum'] ? "🧵 تاپیک: — (در تاپیک عمومی گروه ارسال می‌شود)\n" : '');
            $text = "{$meta['label']}\n━━━━━━━━━━━━━━\n"
                .'📡 کانال: '.($c['title'] ?: '—')."\n"
                .'🆔 شناسه: <code>'.$c['chat_id']."</code>\n"
                .$topic
                ."\n{$meta['hint']}";

            if ($stream === 'orders') {
                $text .= "\n\n👥 تأیید توسط ادمین‌های کانال: ".($c['staff_review'] ? 'فعال' : 'غیرفعال')
                    ."\nبا فعال‌کردن آن، هرکسی که در این کانال ادمین است می‌تواند رسیدها را تأیید یا رد کند "
                    .'— بدون آنکه به بقیهٔ بخش‌های مدیریت ربات دسترسی پیدا کند.';
                $kb->addRow(InlineKeyboardButton::make(
                    $c['staff_review'] ? '👥 تأیید توسط ادمین‌های کانال: 🟢' : '👥 تأیید توسط ادمین‌های کانال: 🔴',
                    callback_data: "ncstaff:{$stream}",
                    style: $c['staff_review'] ? Ui::CONFIRM : Ui::DESTRUCTIVE,
                ));
            }

            if ($c['is_forum']) {
                $kb->addRow(InlineKeyboardButton::make(
                    $c['thread_id'] ? '🧵 تغییر تاپیک' : '🧵 ساخت تاپیک اختصاصی',
                    callback_data: "nctopic:{$stream}",
                ));
                if ($c['thread_id']) {
                    $kb->addRow(InlineKeyboardButton::make('↩️ ارسال در تاپیک عمومی', callback_data: "nctopicoff:{$stream}"));
                }
            }

            $kb->addRow(InlineKeyboardButton::make('🔄 تغییر کانال', callback_data: "ncarm:{$stream}"))
                ->addRow(InlineKeyboardButton::make('🧪 ارسال پیام آزمایشی', callback_data: "nctest:{$stream}"))
                // A disconnect, not a deletion: nothing is destroyed and re-connecting is one tap,
                // so it needs neither a 🗑 nor a confirmation screen. «حذف کانال» would also read
                // as though the bot deletes the Telegram channel itself.
                ->addRow(InlineKeyboardButton::make('🔌 قطع اتصال کانال', callback_data: "ncdel:{$stream}"));
        } else {
            $text = "{$meta['label']}\n━━━━━━━━━━━━━━\n"
                ."{$meta['hint']}\n\n"
                .(NotificationChannels::ownerOnly($stream)
                    ? '⚪️ هنوز کانالی تنظیم نشده؛ بکاپ‌ها فقط به پیوی مالک و ادمین‌های کامل ارسال می‌شوند.'
                    : '⚪️ هنوز کانالی تنظیم نشده؛ این اعلان‌ها به پیوی ادمین‌ها ارسال می‌شوند.');
            $kb->addRow(InlineKeyboardButton::make('➕ اتصال کانال', callback_data: "ncarm:{$stream}"));
        }

        // Where a receipt goes is a property of THIS stream, and it has an answer with or without a
        // channel connected — so the control is on both halves of the screen.
        if ($stream === 'orders') {
            $mode = ReceiptReview::mode($context->tenant);
            $text .= "\n\n📍 مقصد رسیدها: ".ReceiptReview::MODES[$mode];
            $kb->addRow(InlineKeyboardButton::make('📍 مقصد رسیدها: '.ReceiptReview::MODES[$mode], callback_data: 'ncrcpt'));
        }

        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:notifychannels'));
        $context->bot->editMessageText(text: $text, reply_markup: $kb, parse_mode: 'HTML');
        $context->bot->answerCallbackQuery();
    }

    /**
     * «📍 مقصد رسیدها» — channel, DMs, both, or chosen admins; and, for the last, which admins.
     *
     * Only admins holding `finance` are listed, because they are the only ones a receipt is ever sent
     * to (ReceiptReview::reviewers): ticking a support admin would be a promise the delivery breaks.
     */
    public function receiptDestination(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $tenant = $context->tenant;
        $mode = ReceiptReview::mode($tenant);
        $channel = NotificationChannels::for($tenant, 'orders');
        $kb = InlineKeyboardMarkup::make();
        foreach (ReceiptReview::MODES as $key => $label) {
            $kb->addRow(InlineKeyboardButton::make(
                ($key === $mode ? '🔘 ' : '⚪️ ').$label,
                callback_data: "ncrcptmode:{$key}",
                style: $key === $mode ? Ui::CONFIRM : null,
            ));
        }

        $lines = [
            'رسیدهای کارت‌به‌کارت برای تأیید به کجا فرستاده شوند.',
            '',
            '• 📡 فقط گروه/کانال — در کانال «سفارش‌ها»؛ اگر کانالی وصل نباشد یا ارسال به آن نشود، به پیوی ادمین‌های مالی می‌رود تا رسیدی گم نشود.',
            '• 👤 فقط پیوی — به پیوی همهٔ ادمین‌هایی که دسترسی «مالی» دارند.',
            '• 📡👤 هر دو — هم کانال، هم پیوی.',
            '• ✅ ادمین‌های انتخاب‌شده — فقط پیوی کسانی که از فهرست زیر تیک بزنید.',
            '',
            'فقط ادمین‌های دارای دسترسی «💰 مالی و پرداخت‌ها» رسید می‌گیرند و می‌توانند تأیید کنند. با تأیید یا رد از یکی از نسخه‌ها، بقیهٔ نسخه‌ها هم به‌روز می‌شوند.',
        ];
        if (! $channel && in_array($mode, ['channel', 'both'], true)) {
            $lines[] = '';
            $lines[] = '⚠️ هنوز کانالی برای «سفارش‌ها» وصل نشده؛ فعلاً رسیدها به پیوی ادمین‌های مالی می‌رود.';
        }

        if ($mode === 'chosen') {
            $chosen = ReceiptReview::chosen($tenant);
            $reviewers = ReceiptReview::reviewers($tenant);
            $names = BotUser::where('tenant_id', $tenant->id)->whereIn('telegram_id', $reviewers)->pluck('first_name', 'telegram_id');
            foreach ($reviewers as $id) {
                $on = in_array($id, $chosen, true);
                $name = trim((string) ($names[$id] ?? ''));
                $kb->addRow(InlineKeyboardButton::make(
                    ($on ? '🟢 ' : '🔴 ').($name !== '' ? mb_substr($name, 0, 20)." ({$id})" : (string) $id),
                    callback_data: "ncrcptadm:{$id}",
                    style: $on ? Ui::CONFIRM : Ui::DESTRUCTIVE,
                ));
            }
            $lines[] = '';
            $lines[] = match (true) {
                // reviewers() falls back to every admin when nobody holds finance — say so.
                array_filter($reviewers, fn (int $id): bool => $this->guards->hasScope($tenant, $id, ReceiptReview::SCOPE)) === [] => '⚠️ هیچ ادمینی دسترسی «مالی» ندارد؛ فعلاً همهٔ ادمین‌ها رسید می‌گیرند و می‌توانند تأیید کنند. از «🛡 ادمین‌ها» به یکی دسترسی مالی بدهید.',
                array_intersect($chosen, $reviewers) === [] => '⚠️ هنوز کسی انتخاب نشده؛ تا انتخاب نکنید، رسید به همهٔ ادمین‌های مالی می‌رود.',
                default => '🟢 رسید می‌گیرد · 🔴 نمی‌گیرد — روی هر ادمین بزنید تا عوض شود.',
            };
        }

        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'ncstream:orders'));
        $context->bot->editMessageText(text: Ui::screen('📍 مقصد رسیدها', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function setReceiptMode(BotContext $context, string $mode): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! isset(ReceiptReview::MODES[$mode])) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است. صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        ReceiptReview::setMode($context->tenant, $mode);
        AuditLog::record($context->tenant->id, 'receipt_review.mode', $context->telegramId(), $context->tenant, ['mode' => $mode]);
        $this->receiptDestination($context);
    }

    public function toggleReceiptAdmin(BotContext $context, int $telegramId): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! in_array($telegramId, ReceiptReview::reviewers($context->tenant), true)) {
            $context->bot->answerCallbackQuery(text: 'این ادمین دسترسی مالی ندارد یا دیگر ادمین نیست.', show_alert: true);

            return;
        }
        ReceiptReview::toggleChosen($context->tenant, $telegramId);
        $this->receiptDestination($context);
    }

    /**
     * Arm capture for a stream: the NEXT channel this bot is promoted in gets bound to it.
     * Stored on the admin's own row so two admins can set up two channels at once.
     */
    public function arm(BotContext $context, string $stream): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! $this->mayManage($context, $stream)) {
            return;
        }
        if (! NotificationChannels::isStream($stream)) {
            $context->bot->answerCallbackQuery(text: 'دسته نامعتبر است.', show_alert: true);

            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'nc_arm' => ['stream' => $stream, 'at' => now()->toIso8601String()],
        ])]);

        // Re-use an ALREADY connected channel in one tap. Without this, pointing a second stream
        // at the same channel would mean demoting and re-promoting the bot — `my_chat_member`
        // only fires when the status actually changes, so a bot that is already an admin
        // produces no update to capture.
        $kb = InlineKeyboardMarkup::make();
        $seen = [];
        foreach (NotificationChannels::all($context->tenant) as $other => $config) {
            // One button per distinct CHANNEL, not per stream — two streams already sharing a
            // channel should not offer it twice.
            if ($other === $stream || in_array($config['chat_id'], $seen, true)) {
                continue;
            }
            $seen[] = $config['chat_id'];
            $kb->addRow(InlineKeyboardButton::make(
                '📡 همان کانال «'.mb_substr($config['title'] ?: 'کانال', 0, 22).'»',
                callback_data: "ncuse:{$stream}:{$other}",
            ));
        }
        $reuse = $seen !== [];
        $kb->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "ncstream:{$stream}"));

        $context->bot->editMessageText(
            text: '📡 اتصال کانال برای «'.NotificationChannels::label($stream)."»\n━━━━━━━━━━━━━━\n"
                .($reuse ? "می‌توانید همان کانالی که قبلاً وصل کرده‌اید را انتخاب کنید 👇\nیا یک کانال تازه وصل کنید:\n\n" : '')
                ."۱) یک کانال (یا گروه) بسازید یا کانال موجود را باز کنید\n"
                ."۲) این ربات را به آن اضافه کنید\n"
                ."۳) ربات را <b>ادمین</b> کنید و اجازهٔ «ارسال پیام» را بدهید\n\n"
                ."به‌محض ادمین‌شدن، کانال به‌صورت خودکار شناسایی و همین‌جا تأیید می‌شود — نیازی به وارد کردن شناسه نیست.\n\n"
                .'✳️ <b>اگر ربات از قبل ادمین است</b>، تلگرام تغییری اعلام نمی‌کند؛ در این حالت کافی است '
                ."همین حالا داخل همان گروه (یا داخل تاپیک موردنظر) یک پیام بفرستید تا شناسایی شود.\n\n"
                .'⏳ این حالت تا ۱۵ دقیقه فعال است.',
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** Point `$stream` at the channel another stream already uses — several streams may share one. */
    public function reuse(BotContext $context, string $stream, string $source): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! $this->mayManage($context, $stream)) {
            return;
        }
        $from = NotificationChannels::for($context->tenant, $source);
        if (! NotificationChannels::isStream($stream) || ! $from) {
            $context->bot->answerCallbackQuery(text: 'کانال مبدأ یافت نشد.', show_alert: true);

            return;
        }

        NotificationChannels::put($context->tenant, $stream, [
            'chat_id' => $from['chat_id'],
            'title' => $from['title'],
            // The chat is reused, the TOPIC is not: two streams sharing one forum group is the whole
            // point of topics, and copying the source's thread would put both in the same one.
            'thread_id' => null,
            'topic_name' => null,
            'is_forum' => $from['is_forum'],
            'staff_review' => (bool) (NotificationChannels::for($context->tenant, $stream)['staff_review'] ?? false),
        ]);
        $this->disarm($context->user());
        AuditLog::record($context->tenant->id, 'notify_channel.connected', (int) $context->bot->userId(), $context->tenant, [
            'stream' => $stream, 'chat_id' => $from['chat_id'], 'reused_from' => $source,
        ]);

        $context->bot->answerCallbackQuery(text: 'کانال تنظیم شد ✅');
        $this->stream($context, $stream);
    }

    /**
     * The bot's own membership changed somewhere. If an admin armed a stream in the last 15
     * minutes and the bot just became an administrator that can post, bind the chat to it.
     */
    public function capture(BotContext $context): void
    {
        // Nutgram's chatMember() already resolves `chat_member` ?? `my_chat_member`; only the
        // latter arrives by default, which is exactly the "bot's own status changed" case.
        $update = $context->bot->chatMember();
        if (! $update instanceof ChatMemberUpdated) {
            return;
        }

        $status = (string) ($update->new_chat_member->status->value ?? $update->new_chat_member->status);

        if (! in_array($status, ['administrator', 'creator'], true)) {
            // Lost access somewhere. If that chat was carrying a stream, say so: delivery silently
            // degrades to admin DMs and would otherwise stay that way indefinitely.
            $this->warnIfLost($context->tenant, (int) $update->chat->id, (string) ($update->chat->title ?? ''));

            return;
        }

        // Only the admin who armed a stream may bind a channel — being added to a random chat
        // must never silently redirect a shop's notifications.
        $actor = BotUser::where('tenant_id', $context->tenant->id)->where('telegram_id', (int) $update->from->id)->first();
        $arm = $actor?->meta['nc_arm'] ?? null;
        if (! is_array($arm) || ! NotificationChannels::isStream((string) ($arm['stream'] ?? ''))) {
            return;
        }
        if (! $this->guards->isAdmin($context->tenant, (int) $update->from->id)) {
            return;
        }
        // `now()->diffInMinutes($past)` is NEGATIVE in Carbon 3, so a `> 15` test never fired and
        // the arm never expired — an admin who armed a stream and forgot would have the next
        // channel they promote the bot in, weeks later, silently bound to it. Compare against an
        // absolute cut-off instead, the same way every other staleness check here does.
        try {
            if (Carbon::parse($arm['at'] ?? 'now')->lt(now()->subMinutes(15))) {
                $this->disarm($actor);

                return;
            }
        } catch (Throwable) {
            return;
        }

        $stream = (string) $arm['stream'];
        // The arm was written by somebody who could; whether they still can is asked again now — an
        // admin narrowed in the fifteen minutes between arming and promoting the bot must not land
        // the owner-only stream in a chat of theirs.
        if (! $this->managesQuietly($context, $stream, (int) $update->from->id)) {
            $this->disarm($actor);

            return;
        }
        $canPost = $update->new_chat_member->can_post_messages ?? null;
        $chatId = (int) $update->chat->id;
        $title = (string) ($update->chat->title ?? '');

        // Channels expose can_post_messages; groups/supergroups don't (any admin may post there).
        if ($canPost === false) {
            $this->disarm($actor);
            BotHandlers::tellUserFrom($context->bot, $actor, "❌ ربات در «{$title}» ادمین شد اما اجازهٔ «ارسال پیام» ندارد.\n"
                .'لطفاً این دسترسی را بدهید و دوباره تلاش کنید.');

            return;
        }

        NotificationChannels::put($context->tenant, $stream, [
            'chat_id' => $chatId,
            'title' => $title,
            'thread_id' => null,
            'topic_name' => null,
            // Whether this chat has topics decides which controls the stream screen can offer, and
            // the membership update is the one place Telegram volunteers it — asking getChat later
            // is a round trip for something already in hand.
            'is_forum' => (bool) ($update->chat->is_forum ?? false),
            'staff_review' => (bool) (NotificationChannels::for($context->tenant, $stream)['staff_review'] ?? false),
        ]);
        $this->disarm($actor);
        AuditLog::record($context->tenant->id, 'notify_channel.connected', (int) $update->from->id, $context->tenant, [
            'stream' => $stream, 'chat_id' => $chatId,
        ]);

        $label = NotificationChannels::label($stream);
        // Confirm in BOTH places: in the channel so it is obvious the wiring works, and to the
        // admin who armed it, who is probably not looking at the channel right now.
        try {
            $context->bot->sendMessage(text: "✅ این کانال برای «{$label}» تنظیم شد.", chat_id: $chatId);
        } catch (Throwable $e) {
            report($e);
        }
        BotHandlers::tellUserFrom(
            $context->bot,
            $actor,
            "✅ کانال «{$title}» برای «{$label}» تنظیم شد.",
            InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('📡 مقصد اعلان‌ها', callback_data: 'admin:notifychannels'),
            ),
        );
    }

    /**
     * The bot lost admin rights in a chat. If any stream points at it, DM the admins — the
     * config is deliberately kept, so simply re-promoting the bot restores delivery without
     * anyone re-connecting anything.
     *
     * Takes a Tenant rather than a BotContext, because nothing here is drawn to anybody's screen.
     *
     * It is fired by onMyChatMember — a channel losing the bot, with no message and no chat to reply
     * into — and it reports by DM to the admins. Threading a BotContext through would be inventing a
     * conversation that does not exist.
     */
    public function warnIfLost(Tenant $tenant, int $chatId, string $title): void
    {
        $affected = [];
        $backups = false;
        foreach (NotificationChannels::all($tenant) as $stream => $config) {
            if ($config['chat_id'] !== $chatId) {
                continue;
            }
            if ($stream === 'backups') {
                $backups = true;
            } else {
                $affected[] = NotificationChannels::label($stream);
            }
        }
        if ($affected === [] && ! $backups) {
            return;
        }

        $where = $title !== '' ? "«{$title}»" : (string) $chatId;
        $text = "⚠️ دسترسی ربات در کانال {$where} قطع شد\n━━━━━━━━━━━━━━\n";
        if ($affected !== []) {
            $text .= 'اعلان‌های زیر فعلاً به پیوی ادمین‌ها ارسال می‌شوند:'."\n• ".implode("\n• ", $affected)."\n\n";
        }
        // The backup is the one stream with no quiet fallback: a file of every customer is not
        // redirected to anybody's private chat on its own. The schedule stops here, now — not at its
        // next hour, after building the whole export only to be refused — and the owner is told what
        // switches it back on.
        if ($backups) {
            $wasOn = ExportSchedule::forTenant($tenant)['enabled'];
            if ($wasOn) {
                ExportSchedule::switchOff($tenant);
            }
            $text .= '💾 بکاپ اطلاعات: '.($wasOn
                ? 'بکاپ خودکار خاموش شد. پس از وصل‌کردن دوبارهٔ کانال، آن را از «📦 خروجی کامل اطلاعات» روشن کنید.'
                : 'این کانال مقصد بکاپ بود؛ پیش از روشن‌کردن بکاپ خودکار، آن را دوباره وصل کنید.')."\n\n";
        }
        $text .= 'برای وصل‌شدن دوباره، کافی است ربات را دوباره در همان کانال ادمین کنید.';

        // Deliberately NOT AdminNotifier::send with a stream — that stream is the broken one.
        AdminNotifier::send($tenant, $text, InlineKeyboardMarkup::make()->addRow(
            NoticeAction::button('📡 مقصد اعلان‌ها', 'admin:notifychannels'),
        ));
    }

    private function disarm(?BotUser $admin): void
    {
        if (! $admin) {
            return;
        }
        $meta = $admin->meta ?? [];
        unset($meta['nc_arm'], $meta['nc_topic']);
        $admin->update(['meta' => $meta]);
    }

    /**
     * The armed admin posted in a group — that group is the one they meant.
     *
     * The second way to bind a chat, and the one that rescues the first. Promotion capture can only
     * work in the window between arming a stream and making the bot an administrator, because
     * `my_chat_member` fires on a CHANGE of status: a bot that is already an admin produces no update
     * at all, so an admin who built their group first — which is what everybody does — could arm the
     * stream as often as they liked and nothing would ever happen. Their only route was to demote the
     * bot and promote it again, which nothing on screen told them.
     *
     * Posting in the chat has none of that history-dependence. It also carries the topic for free:
     * a message sent inside a forum topic names its own thread, so choosing the group and choosing
     * the topic are one action instead of two.
     *
     * Returns false when this message is not an answer to an armed stream, so the caller can carry on
     * treating it as an ordinary message.
     */
    public function captureFromMessage(BotContext $context, BotUser $admin, int $chatId, ?int $threadId, string $title, bool $isForum, ?string $topicName): bool
    {
        $arm = $admin->meta['nc_arm'] ?? null;
        if (! is_array($arm) || ! NotificationChannels::isStream((string) ($arm['stream'] ?? ''))) {
            return false;
        }
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return false;
        }

        try {
            if (Carbon::parse($arm['at'] ?? 'now')->lt(now()->subMinutes(15))) {
                $this->disarm($admin);

                return false;
            }
        } catch (Throwable) {
            return false;
        }

        $stream = (string) $arm['stream'];
        if (! $this->managesQuietly($context, $stream, (int) $admin->telegram_id)) {
            $this->disarm($admin);   // see capture()

            return false;
        }
        NotificationChannels::put($context->tenant, $stream, [
            'chat_id' => $chatId,
            'title' => $title,
            'thread_id' => $threadId,
            'topic_name' => $threadId ? $topicName : null,
            'is_forum' => $isForum,
            'staff_review' => (bool) (NotificationChannels::for($context->tenant, $stream)['staff_review'] ?? false),
        ]);
        $this->disarm($admin);
        AuditLog::record($context->tenant->id, 'notify_channel.connected', (int) $admin->telegram_id, $context->tenant, [
            'stream' => $stream, 'chat_id' => $chatId, 'thread_id' => $threadId, 'via' => 'message',
        ]);

        $label = NotificationChannels::label($stream);
        try {
            $context->bot->sendMessage(
                text: '✅ این '.($threadId ? 'تاپیک' : 'گروه')." برای «{$label}» تنظیم شد.",
                chat_id: $chatId,
                message_thread_id: $threadId,
            );
        } catch (Throwable $e) {
            report($e);
        }
        BotHandlers::tellUserFrom(
            $context->bot,
            $admin,
            "✅ «{$title}» برای «{$label}» تنظیم شد.",
            InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('📡 مقصد اعلان‌ها', callback_data: 'admin:notifychannels'),
            ),
        );

        return true;
    }

    // ── Topics inside a forum group ─────────────────────────────────────────────────────────

    /**
     * The «one group, five topics» screen.
     *
     * A bot cannot create a Telegram group — only a person can, and only from their own client — so
     * this cannot be a one-tap setup however much it would like to be. What it CAN do is everything
     * after that: once the group exists, has Topics switched on, and the bot is an administrator
     * with «Manage Topics», the bot creates the five topics itself and binds each stream to its own.
     * That is the part that is five fiddly manual steps and the part people get wrong.
     */
    public function forumSetup(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $forum = NotificationChannels::forum($context->tenant);
        $kb = InlineKeyboardMarkup::make();

        if ($forum) {
            $bound = [];
            foreach (NotificationChannels::all($context->tenant) as $stream => $config) {
                if ($config['chat_id'] === $forum['chat_id'] && $this->managesQuietly($context, $stream)) {
                    $bound[] = '• '.NotificationChannels::label($stream).' → '
                        .($config['thread_id'] ? ($config['topic_name'] ?: '#'.$config['thread_id']) : 'تاپیک عمومی');
                }
            }

            $text = "🧵 گروه با تاپیک\n━━━━━━━━━━━━━━\n"
                .'👥 گروه: '.($forum['title'] ?: '—')."\n\n"
                .($bound ? implode("\n", $bound)."\n\n" : '')
                .'با دکمهٔ زیر، برای هر دسته یک تاپیک ساخته و همان دسته به آن وصل می‌شود.';
            $kb->addRow(InlineKeyboardButton::make('🪄 ساخت تاپیک برای همهٔ دسته‌ها', callback_data: 'ncforumbuild', style: Ui::CONFIRM));
        } else {
            $text = "🧵 گروه با تاپیک\n━━━━━━━━━━━━━━\n"
                ."به‌جای پنج کانال جدا، یک گروه بسازید و هر دسته را در تاپیک خودش بگذارید:\n\n"
                ."۱) در تلگرام یک <b>گروه</b> بسازید و آن را به <b>سوپرگروه</b> ارتقا دهید\n"
                ."۲) از تنظیمات گروه، <b>Topics</b> را روشن کنید\n"
                ."۳) این ربات را به گروه اضافه و <b>ادمین</b> کنید — با دسترسی «مدیریت تاپیک‌ها»\n"
                ."۴) از همین صفحه، یکی از دسته‌ها را به گروه وصل کنید\n\n"
                .'پس از آن، دکمهٔ «ساخت تاپیک برای همهٔ دسته‌ها» اینجا ظاهر می‌شود.';
        }

        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:notifychannels'));
        $context->bot->editMessageText(text: $text, reply_markup: $kb, parse_mode: 'HTML');
        $context->bot->answerCallbackQuery();
    }

    /**
     * Create one topic per stream in the shop's forum group and bind each stream to its own.
     *
     * Streams already sitting in a topic are left alone: this is «finish setting this up», not
     * «start again», and re-running it after adding a stream should not move the four that were
     * already where the shop wanted them.
     */
    public function forumBuild(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $forum = NotificationChannels::forum($context->tenant);
        if (! $forum) {
            $context->bot->answerCallbackQuery(text: 'هنوز گروهی با تاپیک وصل نشده است.', show_alert: true);

            return;
        }

        $made = 0;
        $failed = 0;

        foreach (NotificationChannels::all($context->tenant) as $stream => $config) {
            // The owner-only streams are the owner's to move, even into a topic of the same group.
            if ($config['chat_id'] !== $forum['chat_id'] || $config['thread_id'] || ! $this->managesQuietly($context, $stream)) {
                continue;
            }

            $name = mb_substr(NotificationChannels::label($stream), 0, 128);
            try {
                $topic = $context->bot->createForumTopic(chat_id: $forum['chat_id'], name: $name);
            } catch (Throwable $e) {
                report($e);
                $failed++;

                continue;
            }

            if (! $topic?->message_thread_id) {
                $failed++;

                continue;
            }

            NotificationChannels::setTopic($context->tenant, $stream, (int) $topic->message_thread_id, $name);
            $made++;
        }

        AuditLog::record($context->tenant->id, 'notify_channel.topics_created', (int) $context->bot->userId(), $context->tenant, [
            'chat_id' => $forum['chat_id'], 'created' => $made, 'failed' => $failed,
        ]);

        $context->bot->answerCallbackQuery(
            text: match (true) {
                $made > 0 && $failed === 0 => "{$made} تاپیک ساخته شد ✅",
                $made > 0 => "{$made} تاپیک ساخته شد، {$failed} مورد ناموفق.",
                $failed > 0 => 'ساخت تاپیک ناموفق بود — دسترسی «مدیریت تاپیک‌ها» را به ربات بدهید.',
                default => 'همهٔ دسته‌ها از قبل تاپیک دارند.',
            },
            show_alert: true,
        );
        $this->forumSetup($context);
    }

    /**
     * Bind ONE stream to a topic: make a new one, or wait for the admin to post in an existing one.
     *
     * Both are offered because the Bot API can create a topic but cannot list them. There is no
     * getForumTopics, so «choose from your topics» is not a screen anybody can draw — the only way
     * to learn an existing topic's id is to see a message arrive in it, which is what the capture
     * below is. Making a fresh one is the shortcut for the common case.
     */
    public function topicMenu(BotContext $context, string $stream): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! $this->mayManage($context, $stream)) {
            return;
        }
        $c = NotificationChannels::for($context->tenant, $stream);
        if (! $c || ! $c['is_forum']) {
            $context->bot->answerCallbackQuery(text: 'این کانال گروهِ دارای تاپیک نیست.', show_alert: true);

            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'nc_topic' => ['stream' => $stream, 'chat_id' => $c['chat_id'], 'at' => now()->toIso8601String()],
        ])]);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🪄 ساخت تاپیک تازه', callback_data: "nctopicnew:{$stream}", style: Ui::CONFIRM))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "ncstream:{$stream}"));

        $context->bot->editMessageText(
            text: '🧵 تاپیک برای «'.NotificationChannels::label($stream)."»\n━━━━━━━━━━━━━━\n"
                .'گروه: '.($c['title'] ?: '—')."\n\n"
                ."<b>راه اول</b> — با دکمهٔ زیر یک تاپیک تازه به نام همین دسته ساخته می‌شود.\n\n"
                .'<b>راه دوم</b> — اگر تاپیک را خودتان ساخته‌اید، همین حالا داخل آن تاپیک یک پیام بفرستید؛ '
                ."ربات آن را می‌شناسد و همین دسته را به آن وصل می‌کند.\n\n"
                .'⏳ حالت انتظار تا ۱۵ دقیقه فعال است.',
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** Make a topic named after the stream and bind it. */
    public function topicCreate(BotContext $context, string $stream): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! $this->mayManage($context, $stream)) {
            return;
        }
        $c = NotificationChannels::for($context->tenant, $stream);
        if (! $c || ! $c['is_forum']) {
            $context->bot->answerCallbackQuery(text: 'این کانال گروهِ دارای تاپیک نیست.', show_alert: true);

            return;
        }

        $name = mb_substr(NotificationChannels::label($stream), 0, 128);
        try {
            $topic = $context->bot->createForumTopic(chat_id: $c['chat_id'], name: $name);
        } catch (Throwable $e) {
            report($e);
            $context->bot->answerCallbackQuery(text: 'ساخت تاپیک ناموفق بود — دسترسی «مدیریت تاپیک‌ها» را به ربات بدهید.', show_alert: true);

            return;
        }

        if (! $topic?->message_thread_id) {
            $context->bot->answerCallbackQuery(text: 'ساخت تاپیک ناموفق بود.', show_alert: true);

            return;
        }

        // The write can decline — the stream's channel may have been disconnected while this screen
        // was open — and the topic then exists in Telegram bound to nothing. Saying «وصل شد» over
        // that is how a shop discovers its alerts are going nowhere, weeks later.
        if (! NotificationChannels::setTopic($context->tenant, $stream, (int) $topic->message_thread_id, $name)) {
            $context->bot->answerCallbackQuery(
                text: 'تاپیک ساخته شد ولی وصل نشد: کانال این بخش دیگر تنظیم نیست. اول کانال را وصل کنید.',
                show_alert: true,
            );
            $this->stream($context, $stream);

            return;
        }
        $this->disarm($context->user());
        AuditLog::record($context->tenant->id, 'notify_channel.topic_set', (int) $context->bot->userId(), $context->tenant, [
            'stream' => $stream, 'thread_id' => $topic->message_thread_id, 'created' => true,
        ]);

        $context->bot->answerCallbackQuery(text: 'تاپیک ساخته و وصل شد ✅');
        $this->stream($context, $stream);
    }

    /**
     * An armed admin posted inside a topic — that topic is the one they meant.
     *
     * Called from the registration middleware rather than a handler, for the same reason the
     * mass-forward capture is: the message arrives in a GROUP, and every other path that sees a
     * group message would try to read it as an answer to something.
     */
    public function captureTopic(BotContext $context, BotUser $admin, int $chatId, ?int $threadId, ?string $topicName): void
    {
        $arm = $admin->meta['nc_topic'] ?? null;
        if (! is_array($arm) || (int) ($arm['chat_id'] ?? 0) !== $chatId) {
            return;
        }
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        try {
            if (Carbon::parse($arm['at'] ?? 'now')->lt(now()->subMinutes(15))) {
                $this->disarm($admin);

                return;
            }
        } catch (Throwable) {
            return;
        }

        $stream = (string) ($arm['stream'] ?? '');
        if (! NotificationChannels::isStream($stream) || ! $threadId) {
            return;
        }

        // Same as topicCreate(): a stream whose channel was disconnected in the meantime has nothing
        // to attach a topic to, and the admin must not be told it worked.
        if (! NotificationChannels::setTopic($context->tenant, $stream, $threadId, $topicName)) {
            $this->disarm($admin);
            BotHandlers::tellUserFrom(
                $context->bot,
                $admin,
                '⚠️ این تاپیک وصل نشد: کانال این بخش دیگر تنظیم نیست. از «📡 مقصد اعلان‌ها» اول کانال را وصل کنید.',
            );

            return;
        }
        $this->disarm($admin);
        AuditLog::record($context->tenant->id, 'notify_channel.topic_set', (int) $admin->telegram_id, $context->tenant, [
            'stream' => $stream, 'thread_id' => $threadId, 'created' => false,
        ]);

        $label = NotificationChannels::label($stream);
        try {
            $context->bot->sendMessage(text: "✅ این تاپیک برای «{$label}» تنظیم شد.", chat_id: $chatId, message_thread_id: $threadId);
        } catch (Throwable $e) {
            report($e);
        }
        BotHandlers::tellUserFrom(
            $context->bot,
            $admin,
            "✅ تاپیک انتخاب‌شده برای «{$label}» ثبت شد.",
            InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('📡 مقصد اعلان‌ها', callback_data: 'admin:notifychannels'),
            ),
        );
    }

    /** Send this stream to the group's general area again, rather than a topic. */
    public function topicClear(BotContext $context, string $stream): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! $this->mayManage($context, $stream)) {
            return;
        }
        if (! NotificationChannels::setTopic($context->tenant, $stream, null)) {
            $context->bot->answerCallbackQuery(text: 'کانالی تنظیم نشده است.', show_alert: true);

            return;
        }
        $context->bot->answerCallbackQuery(text: 'از این پس در تاپیک عمومی ارسال می‌شود.');
        $this->stream($context, $stream);
    }

    public function test(BotContext $context, string $stream): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! $this->mayManage($context, $stream)) {
            return;
        }
        $c = NotificationChannels::for($context->tenant, $stream);
        if (! $c) {
            $context->bot->answerCallbackQuery(text: 'کانالی تنظیم نشده است.', show_alert: true);

            return;
        }

        try {
            $context->bot->sendMessage(
                text: '🧪 پیام آزمایشی — «'.NotificationChannels::label($stream).'» به‌درستی به این کانال متصل است.',
                chat_id: $c['chat_id'],
                message_thread_id: $c['thread_id'],
            );
            $context->bot->answerCallbackQuery(text: 'ارسال شد ✅', show_alert: true);
        } catch (Throwable $e) {
            report($e);
            $context->bot->answerCallbackQuery(
                text: 'ارسال ناموفق بود. مطمئن شوید ربات هنوز در کانال ادمین است.',
                show_alert: true,
            );
        }
    }

    public function toggleStaff(BotContext $context, string $stream): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! $this->mayManage($context, $stream)) {
            return;
        }
        $on = NotificationChannels::toggleStaffReview($context->tenant, $stream);
        AuditLog::record($context->tenant->id, 'notify_channel.staff_review', (int) $context->bot->userId(), $context->tenant, [
            'stream' => $stream, 'enabled' => $on,
        ]);
        $context->bot->answerCallbackQuery(text: $on ? 'ادمین‌های کانال می‌توانند تأیید کنند ✅' : 'فقط ادمین‌های ربات ✅');
        $this->stream($context, $stream);
    }

    public function delete(BotContext $context, string $stream): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! $this->mayManage($context, $stream)) {
            return;
        }
        NotificationChannels::forget($context->tenant, $stream);
        AuditLog::record($context->tenant->id, 'notify_channel.removed', (int) $context->bot->userId(), $context->tenant, ['stream' => $stream]);
        $context->bot->answerCallbackQuery(text: 'حذف شد؛ از این پس به پیوی ادمین‌ها ارسال می‌شود.');
        $this->stream($context, $stream);
    }
}
