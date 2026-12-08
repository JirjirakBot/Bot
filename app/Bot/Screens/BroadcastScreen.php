<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Bot\Screens\Concerns\EditsDraftButtons;
use App\Jobs\BroadcastDeleteJob;
use App\Jobs\BroadcastMessageJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\ScheduledBroadcast;
use App\Support\AdminNav;
use App\Support\BroadcastButton;
use App\Support\BroadcastControl;
use App\Support\BroadcastDelivery;
use App\Support\BroadcastReach;
use App\Support\BroadcastVariables;
use App\Support\Jalali;
use App\Support\MessageHtml;
use App\Support\Num;
use App\Support\Pager;
use App\Support\Segment;
use App\Support\Ui;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Sending one message to everybody — the single most destructive button an admin has.
 *
 * A broadcast cannot be recalled. It reaches thousands of people at once, and the failure modes are
 * not «it did not send» but «it sent, to the wrong segment, with a typo, and now support is on fire».
 * Every deliberate awkwardness in this screen exists because of that.
 *
 * ── Compose, preview, THEN send ─────────────────────────────────────────────────────────────
 *
 * The message is composed into meta and rendered back exactly as recipients will see it, with the
 * segment and the headcount stated, before any button says «send». The admin approves what they can
 * see rather than what they believe they typed — the same reason the forward flow captures a real
 * message object and re-shows it rather than describing it.
 *
 * Scheduling is here rather than in a separate screen because a scheduled broadcast is the same
 * composed message with a time attached; splitting them would mean two ways to write a broadcast and
 * only one of them previewed.
 */
class BroadcastScreen extends BotScreen
{
    // «🔘 دکمه‌های زیر پیام» — the button list and its ➕ wizard, shared with the channel-post composer.
    use EditsDraftButtons;

    protected function buttonDraftKey(): string
    {
        return 'pending_broadcast';
    }

    protected function buttonPrefix(): string
    {
        return 'bc';
    }

    protected function buttonNoun(): string
    {
        return 'پیام';
    }

    protected function buttonIntro(): string
    {
        return 'این دکمه‌ها زیر پیام همگانی نمایش داده می‌شوند و کاربر با زدن هرکدام مستقیم به همان بخش می‌رود.';
    }

    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $waiting = $this->pendingSchedules($context)->count();
        $kb = $this->audienceKeyboard($context, repick: false)
            ->addRow(InlineKeyboardButton::make('↪️ فوروارد همگانی (به‌جای متن)', callback_data: 'admin:forward'))
            ->addRow(InlineKeyboardButton::make('📊 نظرسنجی', callback_data: 'admin:polls'))
            ->addRow(InlineKeyboardButton::make('🗓 پیام‌های زمان‌بندی‌شده'.($waiting > 0 ? ' ('.Num::persian((string) $waiting).')' : ''), callback_data: 'bcschlist'))
            ->addRow(AdminNav::sectionBack($context->tenant, 'admin:growth'));

        $context->bot->editMessageText(
            text: Ui::screen('📢 پیام همگانی',
                'مخاطبان پیام را انتخاب کنید:',
                '',
                'ℹ️ «🎯 هدف‌گیری دقیق‌تر» گروه‌های کوچک‌تر و مشخص‌تر را باز می‌کند — یک مخاطب ذخیره‌شده، '
                    .'خریداران یک پلن، یک گروه مشتری یا کاربران یک سرور.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The audience buttons, drawn once for both moments an admin chooses «who».
     *
     * Before composing (`bcseg:`) and again from the confirm panel of a message already written
     * (`bcaudseg:`, «👥 تغییر گیرندگان»). One keyboard rather than two copies, so an audience added
     * to the first can never be missing from the second. In repick mode the current audience is
     * ticked, so the admin can see what they are changing FROM.
     */
    private function audienceKeyboard(BotContext $context, bool $repick, ?string $current = null): InlineKeyboardMarkup
    {
        $prefix = $repick ? 'bcaudseg:' : 'bcseg:';
        $button = fn (string $label, string $seg) => InlineKeyboardButton::make(
            ($repick && $seg === $current ? '✔️ ' : '').$label,
            callback_data: $prefix.$seg,
        );

        return InlineKeyboardMarkup::make()
            ->addRow($button('📢 همه کاربران', 'all'))
            ->addRow($button('🔴 بدون سرویس فعال', 'noactive'), $button('🟢 دارای سرویس', 'active'))
            ->addRow(...array_values(array_filter([
                $button('⏳ منقضی‌شده', 'expired'),
                $button('↩️ خریداران قبلی', 'lapsed'),
                // Only where the shop HAS resellers to address — a sub-bot has none (Segment::availableIn).
                Segment::availableIn($context->tenant, 'reseller') ? $button('🤝 نمایندگان', 'reseller') : null,
            ])))
            // The audiences that name a row — a saved audience, a plan's buyers, a group, a server.
            // Segment resolves them all; AudienceScreen is the picker, one for every consumer.
            ->addRow(InlineKeyboardButton::make('🎯 هدف‌گیری دقیق‌تر', callback_data: $repick ? 'aud:bcaud' : 'aud:bc', style: Ui::PRIMARY));
    }

    /**
     * The audience is settled; now compose the message.
     *
     * Reached from the fixed buttons; the value comes from callback data, so it is checked rather than trusted. An unknown segment resolves to an
     * EMPTY audience in Segment::users (`0 = 1`, the safe direction), and a broadcast composed for
     * nobody is a failure the admin only discovers from the report.
     */
    public function pickSegment(BotContext $context, string $seg): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        // availableIn(), not isKnown(): a stale «🤝 نمایندگان» button in a sub-bot names an
        // audience that is empty there by construction.
        if (! Segment::availableIn($context->tenant, $seg)) {
            $context->bot->answerCallbackQuery(text: 'این گروه مخاطب معتبر نیست.', show_alert: true);

            return;
        }
        // Nobody in it: refused now, as «👥 تغییر گیرندگان» refuses it — not after a message has been
        // written for nobody and «✅ ارسال به ۰ نفر» sent it to no one.
        if (Segment::reachable($context->tenant, $seg)->count() === 0) {
            $context->bot->answerCallbackQuery(text: self::EMPTY_AUDIENCE, show_alert: true);

            return;
        }
        $user = $context->user();
        $this->wizard->arm($user, "broadcast:{$seg}");
        $context->bot->editMessageText(text: '✍️ پیام «'.Segment::label($seg, $context->tenant)."» را ارسال کنید:\nمی‌توانید یک متن بفرستید، یا یک «عکس»، «ویدیو» یا «گیف» همراه با کپشن — یا یک ویدیو مسیج (دایره‌ای).\n\n".BroadcastVariables::help()."\nمثال: «{name} عزیز، موجودی شما {wallet} تومان است.»", reply_markup: $this->stepKeyboard($user));
        $context->bot->answerCallbackQuery();
    }

    /** Mass forward: same audience picker as broadcast, but the admin then sends a message to copy. */
    public function forwardIndex(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('📢 همه کاربران', callback_data: 'fwdseg:all'))
            ->addRow(
                InlineKeyboardButton::make('🔴 بدون سرویس فعال', callback_data: 'fwdseg:noactive'),
                InlineKeyboardButton::make('🟢 دارای سرویس', callback_data: 'fwdseg:active'),
            )
            ->addRow(...array_values(array_filter([
                InlineKeyboardButton::make('⏳ منقضی‌شده', callback_data: 'fwdseg:expired'),
                InlineKeyboardButton::make('↩️ خریداران قبلی', callback_data: 'fwdseg:lapsed'),
                Segment::availableIn($context->tenant, 'reseller') ? InlineKeyboardButton::make('🤝 نمایندگان', callback_data: 'fwdseg:reseller') : null,
            ])))
            ->addRow(InlineKeyboardButton::make('🎯 هدف‌گیری دقیق‌تر', callback_data: 'aud:fwd', style: Ui::PRIMARY))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:broadcast'));
        $context->bot->editMessageText(text: "↪️ فوروارد همگانی\n━━━━━━━━━━━━━━\nمخاطبان را انتخاب کنید:", reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function pickForwardSegment(BotContext $context, string $seg): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        // availableIn(), not isKnown(): a stale «🤝 نمایندگان» button in a sub-bot names an
        // audience that is empty there by construction.
        if (! Segment::availableIn($context->tenant, $seg)) {
            $context->bot->answerCallbackQuery(text: 'این گروه مخاطب معتبر نیست.', show_alert: true);

            return;
        }
        if (Segment::reachable($context->tenant, $seg)->count() === 0) {
            $context->bot->answerCallbackQuery(text: self::EMPTY_AUDIENCE, show_alert: true);

            return;
        }
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => "fwdcapture:{$seg}"])]);
        $context->bot->editMessageText(
            text: 'پیامی که می‌خواهید همگانی شود را همین‌جا ارسال یا فوروارد کنید (متن، عکس، ویدیو، فایل و ...):',
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** The admin's message was captured (via middleware) → preview it and offer a confirm. */
    public function captureForward(BotContext $context, BotUser $admin, string $seg, $msg): void
    {
        // The section's own scope, asked of the sender: the capture step sits armed, and a scope
        // narrowed meanwhile must not still be able to put a message in front of every customer.
        if (! $this->answeredByAdmin($context, $admin, 'marketing')) {
            return;
        }
        if (! $msg || ! $msg->chat) {
            $context->bot->sendMessage(text: 'پیامی دریافت نشد. دوباره یک پیام برای فوروارد بفرستید یا از منو دوباره شروع کنید.');

            return;
        }
        // The draft itself is stored by forwardConfirm(), which every entry point goes through.
        $this->forwardConfirm($context, $admin, ['seg' => $seg, 'chat_id' => $msg->chat->id, 'message_id' => $msg->message_id]);
    }

    /**
     * «🧪 ارسال آزمایشی» for a mass forward, in the mode that is about to be used.
     *
     * Copy and forward are two different messages — one arrives as the bot's own words and can carry
     * a keyboard, the other carries «Forwarded from» and reproduces the original including premium
     * emoji the bot may not be allowed to send itself. Which of them a shop wants is decided by
     * looking at both, so both are testable rather than described.
     */
    public function testForward(BotContext $context, bool $keepSource = false): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $p = $admin->meta['pending_forward'] ?? null;
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'پیامی برای ارسال آزمایشی نیست.', show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'پیام آزمایشی برای خودتان ارسال شد 🧪');
        $failed = false;
        try {
            BroadcastDelivery::fromForward($p, $keepSource)->to($context->bot, (int) $admin->telegram_id);
        } catch (Throwable $e) {
            report($e);
            $failed = true;
        }

        $this->forwardConfirm($context, $admin, $p, test: $keepSource ? 'forward' : 'copy', failed: $failed);
    }

    /**
     * The confirm panel of a mass forward, drawn from the captured message.
     *
     * One method rather than one per entry point: the capture and each test send have to offer the
     * same three sends, and a keyboard duplicated per caller is a keyboard where one caller quietly
     * loses a button.
     */
    private function forwardConfirm(BotContext $context, BotUser $admin, array $p, ?string $test = null, bool $failed = false): void
    {
        $seg = (string) $p['seg'];
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'awaiting' => null,
            'pending_forward' => ['seg' => $seg, 'chat_id' => (int) $p['chat_id'], 'message_id' => (int) $p['message_id']],
        ])]);

        $count = Segment::reachable($context->tenant, $seg)->count();
        // As for a composed broadcast: «ارسال» quotes this figure instead of counting again.
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'pending_forward' => array_merge($admin->meta['pending_forward'] ?? [], ['count' => $count]),
        ])]);

        if ($test === null) {
            try {
                // Echo the exact message back as a preview of what recipients will receive.
                BroadcastDelivery::fromForward($p)->to($context->bot, (int) $admin->telegram_id);
            } catch (Throwable $e) {
                report($e);
                $failed = true;
            }
        }

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make("✅ ارسال به {$count} نفر", callback_data: 'fwdsend'))
            ->addRow(InlineKeyboardButton::make('📌 ارسال + سنجاق (پین)', callback_data: 'fwdsendpin'))
            // A real forward, kept as its own button because it is a different message: it carries
            // «Forwarded from», and it reproduces the original exactly — including premium emoji the
            // bot itself may not be permitted to send.
            ->addRow(InlineKeyboardButton::make('↪️ فوروارد با نام منبع', callback_data: 'fwdsendorig'))
            ->addRow(
                InlineKeyboardButton::make('🧪 آزمایشی (کپی)', callback_data: 'fwdtest'),
                InlineKeyboardButton::make('🧪 آزمایشی (فوروارد)', callback_data: 'fwdtestorig'),
            )
            ->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'bccancel'));

        $context->bot->sendMessage(
            text: match ($test) {
                'forward' => "🧪 فوروارد آزمایشی بالا 👆 — فقط به خودتان رسید.\n\n",
                'copy' => "🧪 کپی آزمایشی بالا 👆 — فقط به خودتان رسید.\n\n",
                default => '',
            }
            .($failed ? "⚠️ ارسال پیش‌نمایش ناموفق بود؛ اگر پیامی بالا نمی‌بینید ارسال نکنید.\n\n" : '')
            .'به «'.Segment::label($seg, $context->tenant)."» ({$count} نفر) ارسال شود؟\n\n"
            .'«ارسال» پیام را بدون نام منبع کپی می‌کند؛ «فوروارد با نام منبع» عیناً همان پیام را با برچسب فوروارد می‌فرستد.',
            reply_markup: $kb,
        );
    }

    public function sendForward(BotContext $context, bool $pin = false, bool $keepSource = false): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $p = $this->claimDraft($admin, 'pending_forward');
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'پیامی برای فوروارد نیست.', show_alert: true);

            return;
        }
        $count = (int) ($p['count'] ?? Segment::reachable($context->tenant, $p['seg'])->count());
        $ref = BroadcastControl::mint($context->tenant->id);
        dispatch((new BroadcastMessageJob($context->tenant->id, [], '', (int) $admin->telegram_id, null, 0, (int) $p['chat_id'], (int) $p['message_id'], $pin, null, false, $p['seg'], null, null, $keepSource))->withRef($ref));
        AuditLog::record($context->tenant->id, 'broadcast.forwarded', (int) $context->bot->userId(), $context->tenant, [
            'segment' => $p['seg'], 'recipients' => $count, 'pin' => $pin, 'keep_source' => $keepSource,
        ]);

        $context->bot->answerCallbackQuery(text: 'در حال ارسال...');
        $context->bot->editMessageText(
            text: '📤 '.($keepSource ? 'فوروارد' : 'ارسال').' به '.$count.' کاربر آغاز شد'.($pin ? ' (با سنجاق)' : '').'.',
            reply_markup: self::runningKeyboard($ref),
        );
    }

    /**
     * After the admin sends the broadcast content (text, or a photo / video / GIF with a caption, or a
     * video message) → store it and show a preview with a confirm button. $photo is a Telegram file_id
     * when present and $mediaType says what it is (BroadcastDelivery::MEDIA; null is a photo).
     */
    public function compose(BotContext $context, BotUser $admin, string $seg, string $message, ?string $photo = null, ?string $mediaType = null): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'marketing')) {
            return;
        }

        // A broadcast needs SOMETHING to send.
        if (trim($message) === '' && ! $photo) {
            $context->bot->sendMessage(text: 'پیام خالی بود. یک متن، یا یک عکس، ویدیو یا گیف (با کپشن) بفرستید.');

            return;
        }

        // Keep what the admin actually wrote, not merely what they typed.
        //
        // Telegram hands a bot plain text plus a list of entities; `$message` is the first half. An
        // admin who bolded a price, linked a channel or dropped in a premium emoji had all of it
        // silently discarded — a broadcast is the one message in the shop that is COMPOSED rather
        // than generated, and it was the only one that lost its formatting on the way out.
        $sent = $context->bot->message();
        $parseMode = null;
        if (MessageHtml::needsHtml($sent) && ($html = MessageHtml::of($sent)) !== '') {
            $message = $html;
            $parseMode = 'HTML';
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'pending_broadcast' => [
                'seg' => $seg, 'message' => $message, 'photo' => $photo,
                'media_type' => $photo ? BroadcastDelivery::mediaType($mediaType) : null,
                'no_preview' => false, 'parse_mode' => $parseMode, 'button' => null,
            ],
        ])]);

        $this->preview($context, $admin, edit: false);
    }

    /**
     * Render the broadcast preview + confirm keyboard from the admin's pending_broadcast.
     * When $edit is true the control message is edited in place (used by the link-preview toggle);
     * otherwise the photo (if any) is echoed and a fresh control message is sent.
     */
    public function preview(BotContext $context, BotUser $admin, bool $edit, bool $test = false): void
    {
        $p = $admin->meta['pending_broadcast'] ?? null;
        if (! $p) {
            $context->bot->sendMessage(text: 'پیامی برای ارسال نیست.', reply_markup: $this->backTo('admin:broadcast'));

            return;
        }

        $audience = Segment::reachable($context->tenant, $p['seg']);
        $count = $audience->count();
        // Kept on the draft so «ارسال» can quote the number the admin just confirmed, rather than
        // counting the whole audience a second time inside the webhook.
        if (($p['count'] ?? null) !== $count) {
            $p['count'] = $count;
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['pending_broadcast' => $p])]);
        }
        $noPreview = (bool) ($p['no_preview'] ?? false);
        $media = BroadcastDelivery::mediaLabel($p['photo'] ?? null, $p['media_type'] ?? null);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make("✅ ارسال به {$count} نفر", callback_data: 'bcsend'),
                InlineKeyboardButton::make('❌ لغو', callback_data: 'bccancel'),
            )
            ->addRow(InlineKeyboardButton::make('📌 ارسال + سنجاق (پین)', callback_data: 'bcsendpin'))
            ->addRow(InlineKeyboardButton::make(
                '🔘 دکمه‌های زیر پیام: '.BroadcastButton::summary($p['button'] ?? null),
                callback_data: 'bcbutton',
            ))
            ->addRow(InlineKeyboardButton::make(
                $noPreview ? '🔗 پیش‌نمایش لینک: خاموش' : '🔗 پیش‌نمایش لینک: روشن',
                callback_data: 'bclinkpreview',
            ))
            // The message again, to the admin alone, after every edit they have made to it. The
            // preview is drawn once at compose time and then the draft keeps changing underneath
            // it — a button added, link previews switched off — so «what will arrive» has to be
            // askable again rather than only shown once, before those choices existed.
            ->addRow(InlineKeyboardButton::make('🧪 ارسال آزمایشی (فقط برای خودم)', callback_data: 'bctest'))
            // «چه کسانی؟» — a headcount is a number to trust, and «۴۲ نفر» is not checkable. Asked
            // for by a seller who wanted the numeric ids so they could confirm the audience was
            // really who they meant before pressing send.
            ->addRow(InlineKeyboardButton::make('👁 این پیام به چه کسانی می‌رسد؟', callback_data: 'bcwho:0'))
            // Asked for by a seller who saw the headcount, wanted a different group, and had to
            // cancel and write the whole message — buttons, pin, link preview — over again. The
            // audience is one field of the draft like the others, so it is changeable like them.
            ->addRow(InlineKeyboardButton::make('👥 تغییر گیرندگان', callback_data: 'bcaud'))
            ->addRow(InlineKeyboardButton::make('🕒 زمان‌بندی ارسال', callback_data: 'bcsched'));

        // The control panel describes the send; the message itself is shown as a real message just
        // above it. Pasting the body into this text was a preview of the wrong thing the moment a
        // broadcast could carry formatting — HTML rendered as visible tags, and the admin approved
        // something that did not look like what would arrive.
        $text = ($test ? "🧪 این یک ارسال آزمایشی بود — فقط به خودتان رسید.\n" : '')
            .'👁 پیش‌نمایش بالا 👆 (مخاطب: '.Segment::label($p['seg'], $context->tenant)." — {$count} نفر)\n"
            .($media !== '' ? $media."\n" : '')
            .'🔘 دکمه‌های زیر پیام: '.BroadcastButton::summary($p['button'] ?? null)."\n"
            .'🔗 پیش‌نمایش لینک: '.($noPreview ? 'خاموش' : 'روشن')
            // Said BEFORE the send, not only in the summary afterwards: the headcount above already
            // leaves out everyone who blocked the bot, and this says how many that was.
            .BroadcastReach::note($context->tenant, $p['seg']);

        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);

            return;
        }

        // Exactly the call the job will make for each recipient, aimed at the admin — the same
        // BroadcastDelivery object, not a second implementation of it. A button the admin approves
        // without seeing is a button they have not approved: an announcement whose «خرید» leads
        // somewhere they did not intend is on thousands of phones before anybody notices.
        try {
            BroadcastDelivery::fromPending($p)->to($context->bot, (int) $admin->telegram_id,
                fn (string $text) => BroadcastVariables::fill($text, $admin, $context->tenant, strtoupper((string) ($p['parse_mode'] ?? '')) === 'HTML'));
        } catch (Throwable $e) {
            report($e);
            $context->bot->sendMessage(
                // A preview that silently failed to render is the one case where «تأیید» is being
                // asked about a message nobody has seen. Telegram refuses malformed HTML per
                // message, so this is also where a broken tag surfaces — before 50 000 copies of it.
                text: "⚠️ پیش‌نمایش پیام ارسال نشد؛ ممکن است متن یا قالب‌بندی آن برای تلگرام قابل ارسال نباشد.\n"
                    .'اگر پیام بالا را نمی‌بینید، ارسال نکنید — متن را دوباره بفرستید.',
            );
        }

        $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }

    /**
     * «🧪 ارسال آزمایشی» — the real send, with the admin as its only recipient.
     *
     * Not a rendering of the draft: BroadcastDelivery::to() is the same method the fan-out calls per
     * customer, so anything Telegram would refuse for a recipient is refused here, in front of the
     * person who can still fix it. The confirm panel is redrawn underneath so «ارسال» stays where
     * the admin's thumb already is.
     */
    public function testSend(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        if (empty($admin->meta['pending_broadcast'])) {
            $context->bot->answerCallbackQuery(text: 'پیامی برای ارسال آزمایشی نیست.', show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'پیام آزمایشی برای خودتان ارسال شد 🧪');
        $this->preview($context, $admin, edit: false, test: true);
    }

    /** Redraw the preview + confirm keyboard — the way back from the button picker. */
    public function reopenPreview(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $context->bot->answerCallbackQuery();
        $this->preview($context, $context->user(), edit: false);
    }

    /**
     * «👥 تغییر گیرندگان» — the audience picker again, for a message that is already written.
     *
     * The same buttons as the first pick (audienceKeyboard) but every answer comes back to this draft instead of
     * starting a new one: only `seg` changes, and the text, photo, buttons and link-preview choice
     * stay exactly as approved. Nothing is armed — the choice is all buttons — so ❌ لغو is simply a
     * way back to the confirm panel with the old audience untouched.
     */
    public function changeAudience(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $p = $context->user()->meta['pending_broadcast'] ?? null;
        if (! $p || ! isset($p['seg'])) {
            $context->bot->answerCallbackQuery(text: 'پیامی برای ارسال نیست.', show_alert: true);

            return;
        }

        $seg = (string) $p['seg'];
        $count = (int) ($p['count'] ?? Segment::reachable($context->tenant, $seg)->count());
        $kb = $this->audienceKeyboard($context, repick: true, current: $seg)
            ->addRow(InlineKeyboardButton::make('❌ لغو (بازگشت به پیش‌نمایش)', callback_data: 'bcaudback'));

        $context->bot->editMessageText(
            text: Ui::screen('👥 تغییر گیرندگان',
                Ui::field('🎯', 'گیرندگان فعلی', Segment::label($seg, $context->tenant).' — '.Num::persian((string) $count).' نفر'),
                '',
                'گروه جدید را انتخاب کنید. متن پیام، عکس یا ویدیو، دکمه‌ها و تنظیمات دیگر دست نمی‌خورند.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * A new audience for the composed draft, from the fixed buttons.
     *
     * Checked as pickSegment checks it — the value arrives from callback data —
     * and written under the same row lock claimDraft takes. Without the lock a repick racing a
     * «✅ ارسال» could read the draft, lose to the send, and write it back: a sent broadcast would
     * reappear as sendable a second time. The headcount is replaced by the NEW audience's, so the
     * confirm panel quotes who will receive it now rather than who would have before — and, being
     * the number the panel is about to count again, preview() has nothing to write back outside the
     * lock.
     *
     * An audience of nobody is refused here: the fixed buttons can name an empty list too («⏳ منقضی‌شده» in a young shop), and a
     * forged `bcaudseg:group:{id}` naming another shop's group resolves to nobody in this one. The
     * draft keeps its old audience rather than becoming «✅ ارسال به ۰ نفر».
     */
    public function repickSegment(BotContext $context, string $seg): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if (! Segment::availableIn($context->tenant, $seg)) {
            $context->bot->answerCallbackQuery(text: 'این گروه مخاطب معتبر نیست.', show_alert: true);

            return;
        }

        $count = Segment::reachable($context->tenant, $seg)->count();
        if ($count === 0) {
            $context->bot->answerCallbackQuery(text: self::EMPTY_AUDIENCE, show_alert: true);

            return;
        }

        $admin = $context->user();
        $updated = DB::transaction(function () use ($admin, $seg, $count) {
            $locked = BotUser::whereKey($admin->id)->lockForUpdate()->first();
            $draft = $locked?->meta['pending_broadcast'] ?? null;
            if (! is_array($draft) || $draft === []) {
                return false;
            }
            $draft['seg'] = $seg;
            $draft['count'] = $count;
            $locked->update(['meta' => array_merge($locked->meta ?? [], ['pending_broadcast' => $draft])]);

            return true;
        });

        if (! $updated) {
            // Sent, scheduled or cancelled from another tap in the meantime — there is nothing left
            // to re-address, and resurrecting it would be the double send claimDraft exists to stop.
            $context->bot->answerCallbackQuery(text: 'پیامی برای ارسال نیست.', show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'گیرندگان تغییر کرد ✅');
        $this->preview($context, $admin->fresh() ?? $admin, edit: true);
    }

    /** ❌ لغو inside «👥 تغییر گیرندگان»: the confirm panel again, audience unchanged. */
    public function closeAudience(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        if (empty($admin->meta['pending_broadcast'])) {
            $context->bot->answerCallbackQuery(text: 'پیامی برای ارسال نیست.', show_alert: true);

            return;
        }
        $context->bot->answerCallbackQuery();
        $this->preview($context, $admin, edit: true);
    }

    public function toggleLinkPreview(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $p = $admin->meta['pending_broadcast'] ?? null;
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'پیامی برای ارسال نیست.', show_alert: true);

            return;
        }
        $p['no_preview'] = ! ($p['no_preview'] ?? false);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['pending_broadcast' => $p])]);
        $context->bot->answerCallbackQuery(text: $p['no_preview'] ? 'پیش‌نمایش لینک خاموش شد' : 'پیش‌نمایش لینک روشن شد');
        $this->preview($context, $admin->fresh() ?? $admin, edit: true);
    }

    public function send(BotContext $context, bool $pin = false): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $admin = $context->user();
        $pending = $this->claimDraft($admin, 'pending_broadcast');
        if (! $pending) {
            $context->bot->answerCallbackQuery(text: 'پیامی برای ارسال نیست.', show_alert: true);

            return;
        }

        // Hand the job the SEGMENT, not the recipients. Plucking every telegram_id here ran a
        // shop-sized query inside a Telegram webhook and then shipped the whole list through the
        // Redis payload; a slow webhook is retried by Telegram, which sent the broadcast twice.
        // The headcount is the one the preview drew and the admin confirmed; only a draft from
        // before that was stored is counted again. The job counts what it actually sends.
        $count = (int) ($pending['count'] ?? Segment::reachable($context->tenant, $pending['seg'])->count());
        $ref = BroadcastControl::mint($context->tenant->id);
        dispatch((new BroadcastMessageJob($context->tenant->id, [], $pending['message'], (int) $admin->telegram_id, null, 0, null, null, $pin, $pending['photo'] ?? null, (bool) ($pending['no_preview'] ?? false), $pending['seg'], null, $pending['parse_mode'] ?? null, false, BroadcastButton::forStorage($pending['button'] ?? null), $pending['media_type'] ?? null))->withRef($ref));
        AuditLog::record($context->tenant->id, 'broadcast.sent', (int) $context->bot->userId(), $context->tenant, ['segment' => $pending['seg'], 'recipients' => $count, 'pin' => $pin]);

        $context->bot->answerCallbackQuery(text: 'در حال ارسال...');
        $context->bot->editMessageText(text: '📤 ارسال پیام به '.$count.' کاربر آغاز شد'.($pin ? ' (با سنجاق)' : '').'؛ پس از پایان اطلاع داده می‌شود.', reply_markup: self::runningKeyboard($ref));
    }

    // ── a broadcast already on its way ──────────────────────────────────

    /** Under «ارسال آغاز شد»: the way to stop it, above the way back. */
    private static function runningKeyboard(string $ref): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('⛔️ توقف ارسال', callback_data: "bcstop:{$ref}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu'));
    }

    /**
     * «⛔️ توقف ارسال» — whoever has not been reached yet will not be. One tap, no confirm: stopping
     * is the safe direction, and a confirm step is seconds more of messages going out. What has
     * already arrived stays (the summary offers to delete it).
     */
    public function stop(BotContext $context, string $ref): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $meta = BroadcastControl::find($context->tenant->id, $ref);
        if ($meta === null) {
            $context->bot->answerCallbackQuery(text: 'این ارسال پیدا نشد یا خیلی وقت پیش تمام شده است.', show_alert: true);

            return;
        }
        if (! empty($meta['finished'])) {
            $context->bot->answerCallbackQuery(text: 'این ارسال قبلاً تمام شده و گزارشش فرستاده شده است؛ چیزی برای توقف نمانده.', show_alert: true);

            return;
        }

        BroadcastControl::stop($context->tenant->id, $ref);
        AuditLog::record($context->tenant->id, 'broadcast.stopped', (int) $context->bot->userId(), $context->tenant, ['ref' => $ref]);
        $context->bot->answerCallbackQuery(text: '⛔️ توقف ثبت شد.');
        $context->bot->editMessageText(
            text: "⛔️ توقف ارسال ثبت شد.\n━━━━━━━━━━━━━━\n"
                ."ارسال تا چند ثانیهٔ دیگر متوقف می‌شود و گزارش پیام‌های رسیده جداگانه می‌آید.\n"
                .'پیام‌هایی که تا الان رسیده‌اند می‌مانند؛ از گزارش می‌توانید حذفشان کنید.',
            reply_markup: AdminNav::toRoot(),
        );
    }

    /** «🗑 حذف از چت گیرنده‌ها» — a confirm first: it cannot be undone. */
    public function askDelete(BotContext $context, string $ref): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if (! BroadcastControl::deletable($context->tenant->id, $ref)) {
            $context->bot->answerCallbackQuery(text: self::NOT_DELETABLE, show_alert: true);

            return;
        }

        $context->bot->sendMessage(
            text: "🗑 حذف پیام همگانی از چت گیرنده‌ها\n━━━━━━━━━━━━━━\n"
                ."این پیام از چت همهٔ کسانی که دریافتش کرده‌اند پاک می‌شود. این کار برگشت‌پذیر نیست.\n\n"
                .'ℹ️ تلگرام فقط پیام‌های کمتر از ۴۸ ساعت را پاک می‌کند.',
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "bcdelok:{$ref}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:menu')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, string $ref): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if (! BroadcastControl::deletable($context->tenant->id, $ref)) {
            $context->bot->answerCallbackQuery(text: self::NOT_DELETABLE, show_alert: true);

            return;
        }
        // Two admins, or one double tap: one run.
        if (! BroadcastControl::claimDelete($context->tenant->id, $ref)) {
            $context->bot->answerCallbackQuery(text: 'حذف این پیام قبلاً شروع شده است.', show_alert: true);

            return;
        }

        BroadcastDeleteJob::dispatch($context->tenant->id, $ref, (int) $context->bot->userId());
        AuditLog::record($context->tenant->id, 'broadcast.deleted', (int) $context->bot->userId(), $context->tenant, ['ref' => $ref]);
        $context->bot->answerCallbackQuery(text: '🗑 حذف آغاز شد.');
        $context->bot->editMessageText(
            text: "🗑 حذف پیام از چت گیرنده‌ها آغاز شد.\nپس از پایان، تعداد حذف‌شده‌ها گزارش می‌شود.",
            reply_markup: AdminNav::toRoot(),
        );
    }

    private const EMPTY_AUDIENCE = 'در این گروه هنوز کسی نیست، پس پیامی هم فرستاده نمی‌شود. گروه دیگری انتخاب کنید.';

    /** Scheduled broadcasts per page of «🗓 پیام‌های زمان‌بندی‌شده». */
    private const SCHEDULE_PER_PAGE = 8;

    private const NOT_DELETABLE = 'این پیام دیگر قابل حذف نیست: یا بیش از ۴۸ ساعت از ارسالش گذشته، یا قبلاً حذف شده است.';

    public function discard(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'pending_broadcast' => null,
            'pending_forward' => null,
        ])]);
        $context->bot->answerCallbackQuery(text: 'لغو شد.');
        $context->bot->editMessageText(text: '❌ ارسال پیام لغو شد.', reply_markup: AdminNav::toRoot());
    }

    /** Offer send-time presets (or a custom hour count) for the composed broadcast. */
    public function scheduleMenu(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if (empty($context->user()->meta['pending_broadcast'])) {
            $context->bot->answerCallbackQuery(text: 'پیامی برای زمان‌بندی نیست.', show_alert: true);

            return;
        }
        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('۱ ساعت دیگر', callback_data: 'bcschedgo:1'),
                InlineKeyboardButton::make('۶ ساعت دیگر', callback_data: 'bcschedgo:6'),
            )
            ->addRow(
                InlineKeyboardButton::make('۱۲ ساعت دیگر', callback_data: 'bcschedgo:12'),
                InlineKeyboardButton::make('۲۴ ساعت دیگر', callback_data: 'bcschedgo:24'),
            )
            ->addRow(InlineKeyboardButton::make('⏱ زمان دلخواه (ساعت)', callback_data: 'bcschedcustom'))
            ->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'bccancel'));
        $context->bot->editMessageText(text: '🕒 پیام چه زمانی ارسال شود؟', reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function scheduleIn(BotContext $context, int $hours): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $this->store($context, $context->user(), $hours);
    }

    public function askCustomDelay(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $this->wizard->arm($admin, 'schedhours');
        $context->bot->editMessageText(text: 'چند ساعت دیگر ارسال شود؟ یک عدد بین ۱ تا ۷۲۰ بفرستید:', reply_markup: $this->stepKeyboard($admin));
        $context->bot->answerCallbackQuery();
    }

    public function saveDelay(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'marketing')) {
            return;
        }
        // Whole hours as typed. Stripping every non-digit read «1.5» as fifteen hours and «۲ روز» as
        // two; refused instead, like every number the bot cannot read one way only.
        $hours = Num::whole($input) ?? 0;
        if ($hours < 1 || $hours > 720) {
            $this->wizard->arm($admin, 'schedhours');
            $context->bot->sendMessage(text: '❌ عدد نامعتبر است. یک عدد بین ۱ تا ۷۲۰ ساعت بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        $this->store($context, $admin, $hours);
    }

    /** Persist the composed broadcast to fire in $hours; the bot:scheduled-broadcasts cron delivers it. */
    public function store(BotContext $context, BotUser $admin, int $hours): void
    {
        // Claimed off the admin row first, like «✅ ارسال»: a double-tapped «۱ ساعت دیگر» — or a
        // schedule and a send tapped together — wrote one row per tap, and the cron sent each.
        $pending = $this->claimDraft($admin, 'pending_broadcast');
        if (! $pending) {
            if ($context->bot->isCallbackQuery()) {
                $context->bot->answerCallbackQuery(text: 'پیامی برای زمان‌بندی نیست.', show_alert: true);

                return;
            }
            $context->bot->sendMessage(text: 'پیامی برای زمان‌بندی نیست.', reply_markup: $this->backTo('admin:broadcast'));

            return;
        }
        $hours = max(1, min(720, $hours));

        try {
            ScheduledBroadcast::create([
                'tenant_id' => $context->tenant->id,
                'segment' => $pending['seg'],
                'message' => $pending['message'],
                'parse_mode' => $pending['parse_mode'] ?? null,
                'photo' => $pending['photo'] ?? null,
                'media_type' => ! empty($pending['photo']) ? BroadcastDelivery::mediaType($pending['media_type'] ?? null) : null,
                'no_preview' => (bool) ($pending['no_preview'] ?? false),
                'button' => BroadcastButton::forStorage($pending['button'] ?? null),
                'send_at' => now()->addHours($hours),
                'admin_chat_id' => (int) $admin->telegram_id,
            ]);
        } catch (Throwable $e) {
            // Most likely the scheduled_broadcasts table is missing (migrations not run).
            // Surface it instead of dying silently in the webhook.
            report($e);
            // Not saved, so the draft goes back where it was — the admin can try again or send it now.
            $fresh = $admin->fresh() ?? $admin;
            $fresh->update(['meta' => array_merge($fresh->meta ?? [], ['pending_broadcast' => $pending])]);
            $context->bot->sendMessage(text: '❌ زمان‌بندی ذخیره نشد. اگر این قابلیت تازه اضافه شده، لطفاً مایگریشن دیتابیس (php artisan migrate) را اجرا کنید.');

            return;
        }

        if ($context->bot->isCallbackQuery()) {
            $context->bot->answerCallbackQuery(text: 'زمان‌بندی شد 🕒');
        }
        AuditLog::record($context->tenant->id, 'broadcast.scheduled', (int) $admin->telegram_id, $context->tenant, ['segment' => $pending['seg'], 'hours' => $hours]);

        $context->bot->sendMessage(
            text: '🕒 پیام همگانی برای '.Num::persian((string) $hours).' ساعت دیگر ('.Jalali::dateTime(now()->addHours($hours)).') زمان‌بندی شد.',
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🗓 پیام‌های زمان‌بندی‌شده', callback_data: 'bcschlist'))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu')),
        );
    }

    // ── scheduled broadcasts: list, view, preview, edit, cancel ─────────

    /**
     * «🗓 پیام‌های زمان‌بندی‌شده» — every broadcast waiting for its hour.
     *
     * A schedule was write-only: once set, nothing in the bot showed it or could stop it, so a wrong
     * hour, a typo in a price or an offer called off still went out to everybody on time. The same
     * list the channel-post composer has had (ChannelPostScreen::scheduledList), for the rows that are
     * broadcasts rather than posts.
     */
    public function scheduledList(BotContext $context, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $total = $this->pendingSchedules($context)->count();
        $page = Pager::clamp($page, $total, self::SCHEDULE_PER_PAGE);
        $rows = $this->pendingSchedules($context)->orderBy('send_at')->orderBy('id')
            ->skip(Pager::offset($page, self::SCHEDULE_PER_PAGE))->take(self::SCHEDULE_PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($rows as $row) {
            $kb->addRow(
                InlineKeyboardButton::make('🕒 '.Jalali::dateTime($row->send_at).' · '.ChannelPostScreen::excerpt($row->message, 22, $row->parse_mode), callback_data: "bcschview:{$row->id}"),
                InlineKeyboardButton::make('🗑', callback_data: "bcschcxask:{$row->id}", style: Ui::DESTRUCTIVE),
            );
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "bcschpg:{$pg}", self::SCHEDULE_PER_PAGE);
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:broadcast'));

        $pageLine = Pager::label($total, $page, self::SCHEDULE_PER_PAGE);
        $context->bot->editMessageText(
            text: Ui::screen('🗓 پیام‌های زمان‌بندی‌شده',
                $rows->isEmpty() ? 'هیچ پیامی در صف ارسال نیست.' : 'برای دیدن جزئیات روی هر پیام بزنید و برای لغو روی 🗑.',
                ...($pageLine !== '' ? [$pageLine] : []),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function scheduledView(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $row = $this->pendingSchedules($context)->find($id);
        if (! $row) {
            $this->scheduleGone($context);

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('🕒 پیام زمان‌بندی‌شده',
                Ui::field('🗓', 'زمان ارسال', Jalali::dateTime($row->send_at)),
                Ui::field('🎯', 'گیرندگان', Segment::label((string) $row->segment, $context->tenant).' — '.Num::persian((string) Segment::reachable($context->tenant, (string) $row->segment)->count()).' نفر (همین حالا)'),
                Ui::field('🔘', 'دکمه‌ها', BroadcastButton::summary($row->button)),
                BroadcastDelivery::mediaLabel($row->photo, $row->media_type),
                '📝 '.ChannelPostScreen::excerpt($row->message, 300, $row->parse_mode),
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('👁 پیش‌نمایش برای خودم', callback_data: "bcschpv:{$row->id}"))
                ->addRow(InlineKeyboardButton::make('✏️ ویرایش (برگرداندن به پیش‌نویس)', callback_data: "bcschedit:{$row->id}"))
                ->addRow(InlineKeyboardButton::make('🗑 لغو این زمان‌بندی', callback_data: "bcschcxask:{$row->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'bcschlist')),
        );
        $context->bot->answerCallbackQuery();
    }

    /** The scheduled message exactly as a recipient will get it, to the admin's own chat. */
    public function scheduledPreview(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $row = $this->pendingSchedules($context)->find($id);
        if (! $row) {
            $this->scheduleGone($context);

            return;
        }

        $admin = $context->user();
        try {
            (new BroadcastDelivery(
                message: (string) $row->message,
                parseMode: $row->parse_mode,
                photo: $row->photo,
                noPreview: (bool) $row->no_preview,
                button: $row->button,
                mediaType: $row->media_type,
            ))->to($context->bot, (int) $admin->telegram_id,
                fn (string $text) => BroadcastVariables::fill($text, $admin, $context->tenant, strtoupper((string) $row->parse_mode) === 'HTML'));
            $context->bot->answerCallbackQuery(text: 'پیش‌نمایش برای خودتان ارسال شد 👁');
        } catch (Throwable $e) {
            report($e);
            $context->bot->answerCallbackQuery(text: 'پیش‌نمایش ارسال نشد؛ ممکن است این پیام برای تلگرام قابل ارسال نباشد.', show_alert: true);
        }
    }

    /**
     * «✏️ ویرایش» — the waiting broadcast becomes the draft again: text, photo, buttons, link preview
     * and audience, back on the confirm panel where every one of them can be changed and it can be
     * sent or scheduled anew. Only onto an empty composer — a draft in progress is not overwritten.
     */
    public function unschedule(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        if (! empty($admin->meta['pending_broadcast'])) {
            $context->bot->answerCallbackQuery(text: 'یک پیش‌نویس در دست دارید؛ اول آن را بفرستید یا لغو کنید، بعد این پیام را برگردانید.', show_alert: true);

            return;
        }

        $row = $this->pendingSchedules($context)->find($id);
        // Off the queue by the clause the cancel uses, so a row the cron claimed a moment ago is not
        // both going out and back on the desk. One transaction with the draft it becomes: a draft
        // write that failed after the delete lost the message entirely — off the queue, not on the desk.
        $moved = $row && DB::transaction(function () use ($context, $admin, $row, $id): bool {
            if ($this->pendingSchedules($context)->whereKey($id)->delete() === 0) {
                return false;
            }
            $now = BotUser::whereKey($admin->id)->lockForUpdate()->first() ?? $admin;
            $now->update(['meta' => array_merge($now->meta ?? [], [
                'pending_broadcast' => [
                    'seg' => (string) $row->segment,
                    'message' => (string) $row->message,
                    'photo' => $row->photo,
                    'media_type' => $row->media_type,
                    'no_preview' => (bool) $row->no_preview,
                    'parse_mode' => $row->parse_mode,
                    'button' => BroadcastButton::forDraft($row->button),
                ],
            ])]);

            return true;
        });
        if (! $moved) {
            $this->scheduleGone($context);

            return;
        }
        AuditLog::record($context->tenant->id, 'broadcast.unscheduled', $context->telegramId(), $context->tenant, [
            'schedule_id' => $id, 'send_at' => $row->send_at?->toIso8601String(),
        ]);

        $context->bot->answerCallbackQuery(text: 'به پیش‌نویس برگشت ✏️');
        $this->preview($context, $admin->fresh() ?? $admin, edit: false);
    }

    /** Ask first — a cancelled schedule cannot be brought back, only written again. */
    public function confirmCancelSchedule(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $row = $this->pendingSchedules($context)->find($id);
        if (! $row) {
            $this->scheduleGone($context);

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('⚠️ لغو زمان‌بندی',
                'پیامی که برای '.Jalali::dateTime($row->send_at).' زمان‌بندی شده ارسال نمی‌شود.',
                '',
                '📝 '.ChannelPostScreen::excerpt($row->message, 120, $row->parse_mode),
                '',
                'مطمئنید؟',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، لغو کن', callback_data: "bcschcx:{$row->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ نه، بماند', callback_data: "bcschview:{$row->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    /** Cancel, atomically against the cron: the delete names `sent_at IS NULL`. */
    public function cancelSchedule(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if ($this->pendingSchedules($context)->whereKey($id)->delete() === 0) {
            $this->scheduleGone($context);

            return;
        }

        AuditLog::record($context->tenant->id, 'broadcast.schedule_cancelled', $context->telegramId(), $context->tenant, ['schedule_id' => $id]);
        $context->bot->answerCallbackQuery(text: 'زمان‌بندی لغو شد 🗑');
        $this->scheduledList($context);
    }

    private function scheduleGone(BotContext $context): void
    {
        $context->bot->answerCallbackQuery(text: 'این پیام ارسال شده یا زمان‌بندی‌اش لغو شده است.', show_alert: true);
        $this->scheduledList($context);
    }

    /**
     * This shop's broadcasts still waiting for their hour. Channel posts share the table and are told
     * apart by naming channels (SendScheduledBroadcastsCommand reads the same column).
     */
    private function pendingSchedules(BotContext $context): Builder
    {
        return ScheduledBroadcast::query()
            ->where('tenant_id', $context->tenant->id)
            ->whereNull('sent_at')
            ->where(fn (Builder $q) => $q->whereNull('channels')->orWhereJsonLength('channels', 0))
            ->where(fn (Builder $q) => $q->whereNull('segment')->orWhere('segment', '!=', 'channels'));
    }

    /**
     * Take the draft off the admin row before dispatching, so a double-tapped confirm cannot
     * enqueue two root jobs.
     *
     * @return array<string, mixed>|null
     */
    private function claimDraft(BotUser $admin, string $key): ?array
    {
        return DB::transaction(function () use ($admin, $key) {
            $locked = BotUser::whereKey($admin->id)->lockForUpdate()->first();
            $draft = $locked?->meta[$key] ?? null;
            if (! is_array($draft) || $draft === []) {
                return null;
            }
            $locked->update(['meta' => array_merge($locked->meta ?? [], [$key => null])]);

            return $draft;
        });
    }

    /**
     * Who is actually in this audience — names and numeric Telegram ids, a page at a time.
     *
     * A count is an assertion. «مخاطب: خریداران پلن یک‌ماهه — ۴۲ نفر» is a number the seller has to
     * take on trust, and the one thing they want before sending to a group they have just defined is
     * to see that it is the group they meant. The numeric id is what makes a row checkable: it is
     * the same id «✉️ پیام مستقیم به کاربر» and the customer search take, so a seller can open any
     * one of them and look.
     *
     * Read from the pending broadcast rather than from the callback, so this cannot be pointed at an
     * audience the admin has not already composed a message for.
     */
    public function audience(BotContext $context, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $admin = $context->user();
        $pending = $admin->meta['pending_broadcast'] ?? null;
        if (! $pending || ! isset($pending['seg'])) {
            $context->bot->answerCallbackQuery(text: 'پیامی برای ارسال نیست.', show_alert: true);

            return;
        }

        $seg = (string) $pending['seg'];
        $base = Segment::reachable($context->tenant, $seg);
        $total = (clone $base)->count();
        $page = Pager::clamp($page, $total);

        $people = (clone $base)->orderBy('id')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)
            ->get(['id', 'telegram_id', 'first_name', 'username']);

        $lines = [
            Ui::field('🎯', 'گروه', Segment::label($seg, $context->tenant)),
            Ui::field('👥', 'تعداد', Num::persian((string) $total).' نفر'),
            '',
        ];

        foreach ($people as $u) {
            $name = trim((string) ($u->first_name ?? '')) ?: '—';
            $handle = trim((string) ($u->username ?? ''));
            // The id as a copyable code, because it is a value the seller takes somewhere else —
            // «جستجوی مشتری» or «پیام مستقیم» — rather than something to read.
            $lines[] = '• <code>'.$u->telegram_id.'</code> · '.e(Ui::label($name, 24))
                .($handle !== '' ? ' · @'.e($handle) : '');
        }

        if ($total === 0) {
            $lines[] = 'در این گروه کسی نیست.';
        }

        $kb = InlineKeyboardMarkup::make();
        Pager::addNav($kb, $total, $page, fn (int $pg) => "bcwho:{$pg}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'bcpreview'));

        $context->bot->editMessageText(
            text: Ui::screen('👁 مخاطبان این پیام', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }
}
