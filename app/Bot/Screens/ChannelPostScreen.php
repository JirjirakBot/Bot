<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Bot\Screens\Concerns\EditsDraftButtons;
use App\Jobs\ChannelPostJob;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\ScheduledBroadcast;
use App\Support\AdminNav;
use App\Support\BroadcastButton;
use App\Support\BroadcastDelivery;
use App\Support\Jalali;
use App\Support\MessageHtml;
use App\Support\Num;
use App\Support\Pager;
use App\Support\PostChannels;
use App\Support\PremiumEmoji;
use App\Support\Ui;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\MessageOriginChannel;
use SergiX44\Nutgram\Telegram\Types\Message\MessageOriginChat;
use Throwable;

/**
 * «📮 پست در کانال» — a post with a picture, a button and a publish time, aimed at the shop's channels.
 *
 * The other half of «پیام همگانی». A broadcast reaches the people already inside the bot; a channel
 * post reaches the followers, gets forwarded to people who have never heard of the shop, and stays
 * on the channel to be read next week. Sellers were doing this by hand — writing the post in the
 * channel, then a separate broadcast telling customers to go and look at it.
 *
 * ── The same composer, a different audience ─────────────────────────────────────────────────
 *
 * Composing, previewing, the button picker, the link-preview switch and scheduling are the broadcast
 * screen's, deliberately: the draft has the same shape (text or photo+caption, formatting, rows of
 * buttons — the list editor itself is the shared EditsDraftButtons), and BroadcastDelivery is what actually sends both. What is genuinely different is the
 * audience — a hand-picked set of CHANNELS rather than a customer segment — and one detail that
 * follows from it: a menu button becomes a `t.me/<bot>?start=menu_…` deep link, because a
 * `callback_data` button tapped by a channel follower the bot has never met does nothing at all.
 *
 * ── Why a post is confirmed per channel ────────────────────────────────────────────────────
 *
 * A broadcast reports «۴۹۸۰۰ از ۵۰۰۰۰» and that is the right shape for fifty thousand private chats.
 * Three channels is not that: «۲ از ۳» without saying WHICH one refused leaves a campaign half
 * published and nobody knowing where. ChannelPostJob names every target and why it failed.
 */
class ChannelPostScreen extends BotScreen
{
    // «🔘 دکمه‌های زیر پست» — the button list and its ➕ wizard, shared with the broadcast composer.
    use EditsDraftButtons;

    /** How long an armed «connect a channel» stays live, in minutes. */
    private const ARM_TTL = 15;

    /** Rows on «🗓 پست‌های زمان‌بندی‌شده» — a shop with more queued than this has a different problem. */
    /** Scheduled posts per page of «🗓 پست‌های زمان‌بندی‌شده». */
    private const SCHEDULE_PER_PAGE = 10;

    protected function buttonDraftKey(): string
    {
        return 'pending_post';
    }

    protected function buttonPrefix(): string
    {
        return 'cp';
    }

    protected function buttonNoun(): string
    {
        return 'پست';
    }

    protected function buttonIntro(): string
    {
        return 'دکمه‌های منوی فروشگاه به‌صورت لینک ربات زیر پست قرار می‌گیرند: هر عضو کانال با زدن آن، ربات را باز می‌کند و مستقیم به همان بخش می‌رود.';
    }

    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        $admin = $context->user();
        $targets = PostChannels::targets($context->tenant);
        $selected = $this->selected($admin, $targets);
        $draft = $admin->meta['pending_post'] ?? null;

        $kb = InlineKeyboardMarkup::make();
        foreach ($targets as $t) {
            $on = in_array($t['key'], $selected, true);
            $kb->addRow(InlineKeyboardButton::make(
                ($on ? '✅ ' : '⬜️ ').mb_substr($t['title'], 0, 40),
                callback_data: 'cptg:'.$t['key'],
            ));
        }

        if ($targets !== []) {
            $kb->addRow(
                InlineKeyboardButton::make('✅ انتخاب همه', callback_data: 'cpall'),
                InlineKeyboardButton::make('⬜️ لغو انتخاب', callback_data: 'cpnone'),
            );
        }

        $kb->addRow(InlineKeyboardButton::make('➕ افزودن کانال', callback_data: 'cpadd'));
        if (($queued = $this->pendingSchedules($context)->count()) > 0) {
            $kb->addRow(InlineKeyboardButton::make('🗓 پست‌های زمان‌بندی‌شده ('.Num::persian((string) $queued).')', callback_data: 'cpschlist'));
        }
        if (PostChannels::saved($context->tenant) !== []) {
            $kb->addRow(InlineKeyboardButton::make('📡 مدیریت کانال‌های وصل‌شده', callback_data: 'cpmanage'));
        }
        if ($selected !== []) {
            $kb->addRow(InlineKeyboardButton::make(
                $draft ? '👁 بازگشت به پیش‌نمایش پست' : '✍️ نوشتن پست',
                callback_data: $draft ? 'cppreview' : 'cpwrite',
                style: Ui::PRIMARY,
            ));
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:growth'));

        $context->bot->editMessageText(
            text: "📮 پست در کانال\n".Ui::RULE."\n"
                .($targets === []
                    ? "هنوز هیچ کانالی وصل نشده است.\nبا «➕ افزودن کانال» ربات را در کانال خود ادمین کنید تا بتوانید از همین‌جا در آن پست بگذارید."
                    : "کانال‌هایی که این پست در آن‌ها منتشر شود را انتخاب کنید:\n\n"
                        .'📡 انتخاب‌شده: '.count($selected).' از '.count($targets)
                        .($draft ? "\n📝 یک پست نیمه‌کاره در انتظار ارسال دارید." : '')),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Select or deselect one channel. */
    public function toggle(BotContext $context, string $key): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $targets = PostChannels::targets($context->tenant);
        if (! isset($targets[$key])) {
            $context->bot->answerCallbackQuery(text: 'این کانال دیگر در دسترس نیست.', show_alert: true);
            $this->index($context);

            return;
        }

        $selected = $this->selected($admin, $targets);
        $selected = in_array($key, $selected, true)
            ? array_values(array_filter($selected, fn (string $k) => $k !== $key))
            : [...$selected, $key];

        $this->store($admin, $selected);
        $context->bot->answerCallbackQuery();
        $this->index($context);
    }

    /** All of them, or none — a shop with six channels should not tap six times. */
    public function toggleAll(BotContext $context, bool $on): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $this->store($admin, $on ? array_keys(PostChannels::targets($context->tenant)) : []);
        $context->bot->answerCallbackQuery();
        $this->index($context);
    }

    /**
     * «➕ افزودن کانال» — connect one, without ever asking for an id.
     *
     * A chat id typed by hand is one digit away from publishing a shop's campaign in a stranger's
     * channel, and a @username stops working the moment the channel is made private. So the id comes
     * from a real update: either a message forwarded FROM the channel, or a message posted IN it.
     *
     * `$raffleId` when the channel is being added from a raffle's «📢 انتشار در کانال»: the step then
     * carries the raffle (`cpcapture:{id}`), so ❌ returns to that raffle's channel list and the
     * connected channel is offered for the raffle's post rather than ticked for a post nobody is writing.
     */
    public function askChannel(BotContext $context, ?int $raffleId = null): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'awaiting' => self::captureStep($raffleId !== null ? (string) $raffleId : ''),
            'cp_arm' => now()->toIso8601String(),
        ])]);

        $context->bot->editMessageText(
            text: "➕ افزودن کانال\n".Ui::RULE."\n"
                ."۱) این ربات را به کانال خود اضافه کنید\n"
                ."۲) ربات را <b>ادمین</b> کنید و اجازهٔ «ارسال پیام» را بدهید\n"
                ."۳) یک پیام از آن کانال را همین‌جا <b>فوروارد</b> کنید\n\n"
                ."ℹ️ اگر گروه است، می‌توانید به‌جای فوروارد، داخل همان گروه یک پیام بفرستید.\n\n"
                .'⏳ این حالت تا '.self::ARM_TTL.' دقیقه فعال است.',
            reply_markup: $this->cancelRow(false),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * A message forwarded from the channel the admin wants to post in.
     *
     * Only the forward ORIGIN is read, never the message: it is the one field Telegram fills in from
     * its own records rather than from anything the admin typed.
     */
    public function captureForward(BotContext $context, BotUser $admin, string $payload, $msg): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        // A channel forward carries `chat`, a group forward carries `sender_chat`, and a forward from
        // a PERSON carries neither — the last is the common slip («I forwarded the post to you» from
        // their own saved messages) and it must not be read as a channel.
        $origin = $msg?->forward_origin ?? null;
        $chat = match (true) {
            $origin instanceof MessageOriginChannel => $origin->chat,
            $origin instanceof MessageOriginChat => $origin->sender_chat,
            default => null,
        };

        if (! $chat?->id) {
            $this->wizard->arm($admin, self::captureStep($payload));
            $context->bot->sendMessage(
                text: "❌ این پیام از یک کانال فوروارد نشده بود.\n"
                    .'یک پیام از خود کانال را فوروارد کنید، یا داخل کانال یک پیام بفرستید:',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }

        $this->connect($context, $admin, (int) $chat->id, (string) ($chat->title ?? ''), $payload);
    }

    /** The armed step: `cpcapture`, or `cpcapture:{raffle id}` when a raffle asked for the channel. */
    private static function captureStep(string $payload): string
    {
        return ctype_digit($payload) ? 'cpcapture:'.$payload : 'cpcapture';
    }

    /**
     * A message posted INSIDE the channel while «افزودن کانال» was armed.
     *
     * The other capture path, and the one that works when the bot is ALREADY an admin — Telegram
     * announces a promotion but says nothing about a bot that was promoted last year, which is most
     * of them by the time a seller comes looking for this screen. Returns false when it was not
     * armed, so the middleware can let the message go where it was going.
     */
    public function captureFromMessage(BotContext $context, BotUser $admin, int $chatId, string $title): bool
    {
        $armed = $admin->meta['cp_arm'] ?? null;
        $step = (string) ($admin->meta['awaiting'] ?? '');
        if (! is_string($armed) || ($step !== 'cpcapture' && ! str_starts_with($step, 'cpcapture:'))) {
            return false;
        }
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return false;
        }
        try {
            // `lt(now()->subMinutes())` rather than a diff: Carbon 3 returns a NEGATIVE diff for a
            // past date, so the obvious `> 15` test never fires and an arm never expires.
            if (Carbon::parse($armed)->lt(now()->subMinutes(self::ARM_TTL))) {
                $this->disarm($admin);

                return false;
            }
        } catch (Throwable) {
            return false;
        }

        $this->connect($context, $admin, $chatId, $title, (string) substr($step, strlen('cpcapture:')));

        return true;
    }

    /** Verify the bot can actually post there, then save it. */
    private function connect(BotContext $context, BotUser $admin, int $chatId, string $title, string $payload = ''): void
    {
        if (($error = $this->postingError($context, $chatId)) !== null) {
            $this->wizard->arm($admin, self::captureStep($payload));
            $context->bot->sendMessage(text: $error, reply_markup: $this->stepKeyboard($admin));

            return;
        }

        $title = $title !== '' ? $title : 'کانال '.$chatId;
        $isNew = PostChannels::add($context->tenant, $chatId, $title);
        $this->disarm($admin);

        // Added from a raffle: offer it for the raffle's post — the reason the admin came here. In the
        // admin's own chat: when the capture was a message posted IN a group, that group is the
        // current chat, and the offer is not for its members.
        if (ctype_digit($payload)) {
            AuditLog::record($context->tenant->id, 'post_channel.connected', (int) $admin->telegram_id, $context->tenant, [
                'chat_id' => $chatId, 'title' => $title, 'raffle_id' => (int) $payload,
            ]);
            $context->bot->sendMessage(
                text: ($isNew ? "✅ کانال «{$title}» وصل شد." : "✅ کانال «{$title}» از قبل وصل بود.")
                    ."\nپست قرعه‌کشی در همین کانال منتشر شود؟",
                chat_id: (int) $admin->telegram_id,
                reply_markup: InlineKeyboardMarkup::make()
                    ->addRow(InlineKeyboardButton::make('📢 انتشار در همین کانال', callback_data: "arafchpick:{$payload}:c_{$chatId}", style: Ui::PRIMARY))
                    ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "arafch:{$payload}")),
            );

            return;
        }

        // Connected AND selected. A channel added on purpose, in the middle of writing a post, is a
        // channel the admin means to post in — leaving it unticked is a step that exists only to be
        // forgotten.
        $selected = $this->selected($admin->fresh() ?? $admin, PostChannels::targets($context->tenant));
        $this->store($admin->fresh() ?? $admin, [...$selected, 'c_'.$chatId]);

        AuditLog::record($context->tenant->id, 'post_channel.connected', (int) $admin->telegram_id, $context->tenant, [
            'chat_id' => $chatId, 'title' => $title,
        ]);

        $context->bot->sendMessage(
            text: ($isNew ? "✅ کانال «{$title}» وصل شد" : "✅ کانال «{$title}» از قبل وصل بود").' و برای این پست انتخاب شد.',
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('📮 پست در کانال', callback_data: 'admin:chanpost'),
            ),
        );
    }

    /**
     * Why this chat cannot be posted in, or null when it can. Also asked by the raffle's channel post
     * right before it publishes — a channel connected months ago may have demoted the bot since.
     */
    public function postingError(BotContext $context, int|string $chatId): ?string
    {
        try {
            $member = $context->bot->getChatMember(chat_id: $chatId, user_id: (int) $context->bot->getMe()->id);
        } catch (Throwable $e) {
            report($e);

            return "❌ ربات به این کانال دسترسی ندارد.\nابتدا ربات را به کانال اضافه و ادمین کنید، سپس دوباره تلاش کنید:";
        }

        $status = (string) ($member->status->value ?? $member->status);
        if (! in_array($status, ['administrator', 'creator'], true)) {
            return "❌ ربات در این کانال ادمین نیست.\nربات را ادمین کنید و اجازهٔ «ارسال پیام» را بدهید، سپس دوباره تلاش کنید:";
        }
        // Channels expose can_post_messages; groups do not (any admin may post there), so only an
        // explicit false is a refusal.
        if (($member->can_post_messages ?? null) === false) {
            return "❌ ربات در این کانال اجازهٔ «ارسال پیام» ندارد.\nاین دسترسی را بدهید و دوباره تلاش کنید:";
        }

        return null;
    }

    /** The channels connected here, each with a delete. */
    public function manage(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $kb = InlineKeyboardMarkup::make();
        foreach (PostChannels::saved($context->tenant) as $c) {
            $kb->addRow(InlineKeyboardButton::make(
                '🗑 '.mb_substr($c['title'] !== '' ? $c['title'] : 'کانال '.$c['chat_id'], 0, 40),
                callback_data: 'cpdelask:'.$c['chat_id'],
                style: Ui::DESTRUCTIVE,
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('➕ افزودن کانال', callback_data: 'cpadd'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:chanpost'));

        $context->bot->editMessageText(
            text: "🗑 حذف کانال\n".Ui::RULE."\n"
                ."با حذف یک کانال از این فهرست، فقط امکان «پست گذاشتن» در آن برداشته می‌شود؛ ربات از کانال حذف نمی‌شود.\n\n"
                .'کانال‌های عضویت اجباری و مقصد اعلان‌ها از بخش خودشان مدیریت می‌شوند.',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Ask first.
     *
     * A mis-tap here does not merely hide a row: the channel has to be connected again, and the only
     * way to do that is to go back to Telegram and forward a message out of it.
     */
    public function confirmDelete(BotContext $context, int $chatId): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $title = null;
        foreach (PostChannels::saved($context->tenant) as $c) {
            if ($c['chat_id'] === $chatId) {
                $title = $c['title'] !== '' ? $c['title'] : 'کانال '.$chatId;
            }
        }
        if ($title === null) {
            $context->bot->answerCallbackQuery(text: 'این کانال پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
            $this->manage($context);

            return;
        }

        $context->bot->editMessageText(
            text: "⚠️ حذف کانال «{$title}»
".Ui::RULE.'
'
                .'بعد از حذف، دیگر نمی‌توانید از این ربات در آن کانال پست بگذارید و برای وصل‌کردن دوباره باید یک پیام از آن کانال را فوروارد کنید.

'
                .'مطمئنید؟',
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: 'cpdel:'.$chatId, style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'cpmanage')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $chatId): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        PostChannels::forget($context->tenant, $chatId);

        $admin = $context->user();
        $this->store($admin, array_values(array_filter(
            $this->selected($admin, PostChannels::targets($context->tenant)),
            fn (string $k) => $k !== 'c_'.$chatId,
        )));

        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $this->manage($context);
    }

    /** «✍️ نوشتن پست» — one message, text or a photo with a caption. */
    public function askPost(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        if ($this->selected($admin, PostChannels::targets($context->tenant)) === []) {
            $context->bot->answerCallbackQuery(text: 'اول حداقل یک کانال انتخاب کنید.', show_alert: true);

            return;
        }

        $this->wizard->arm($admin, 'chanpost');
        $context->bot->editMessageText(
            text: "✍️ متن پست را بفرستید\n".Ui::RULE."\n"
                ."می‌توانید یک متن بفرستید، یا یک «عکس همراه با کپشن».\n"
                .'قالب‌بندی (بولد، لینک و…) همان‌طور که می‌نویسید منتشر می‌شود.'
                .$this->channelEmojiHint($context),
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    /** The post itself was sent → store the draft and show it exactly as followers will see it. */
    public function compose(BotContext $context, BotUser $admin, string $message, ?string $photo = null): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        if (trim($message) === '' && ! $photo) {
            $context->bot->sendMessage(text: 'پست خالی بود. یک متن یا یک عکس (با کپشن) بفرستید.');

            return;
        }

        // Keep what the admin actually wrote — bold, links, the premium emoji they picked — the same
        // way the broadcast composer does. Telegram hands a bot plain text plus a list of entities;
        // storing only the text publishes a post that lost its formatting on the way out.
        $sent = $context->bot->message();
        $parseMode = null;
        if (MessageHtml::needsHtml($sent) && ($html = MessageHtml::of($sent)) !== '') {
            $message = $html;
            $parseMode = 'HTML';
        }

        $draft = $admin->meta['pending_post'] ?? [];
        // «✍️ نوشتن دوباره» with words only keeps the picture already on the post, as the buttons,
        // pin and link switch are kept. Dropping it made
        // the seller attach it again, if they noticed at all. A new photo replaces it.
        $photo ??= $draft['photo'] ?? null;
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'awaiting' => null,
            'pending_post' => [
                'targets' => $this->selected($admin, PostChannels::targets($context->tenant)),
                'message' => $message,
                'photo' => $photo,
                'parse_mode' => $parseMode,
                'no_preview' => (bool) ($draft['no_preview'] ?? false),
                'pin' => (bool) ($draft['pin'] ?? false),
                'button' => $draft['button'] ?? null,
                'buttons_by_admin' => (bool) ($draft['buttons_by_admin'] ?? false),
            ],
        ])]);

        $this->warnCaption($context, $admin->fresh()?->meta['pending_post'] ?? []);
        $this->preview($context, $admin->fresh() ?? $admin, edit: false);
    }

    /**
     * «🖼 افزودن عکس» — a picture for a post that is already written.
     *
     * Separate from writing it, because the two arrive separately: a seller writes the words, reads
     * the preview, and then wants a banner on it — and a model-written post has no picture at all.
     * Re-composing to attach one would mean typing the post again.
     */
    public function askPhoto(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        if (empty($admin->meta['pending_post'])) {
            $context->bot->answerCallbackQuery(text: 'اول پست را بنویسید.', show_alert: true);

            return;
        }

        $this->wizard->arm($admin, 'cpphoto');
        $context->bot->editMessageText(
            text: '🖼 عکس پست را بفرستید
'.Ui::RULE.'
'
                .'همین‌جا یک عکس بفرستید تا بالای متن پست قرار بگیرد.

'
                .'ℹ️ با عکس، طول متن پست حداکثر ۱۰۲۴ کاراکتر است — اگر متن بلندتر باشد تلگرام ارسال نمی‌کند.',
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    /** The photo arrived (grabbed by the middleware, since `onPhoto` belongs to card receipts). */
    public function savePhoto(BotContext $context, BotUser $admin, string $fileId): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $p = $admin->meta['pending_post'] ?? null;
        if (! $p) {
            $context->bot->sendMessage(text: 'پستی برای افزودن عکس نیست.', reply_markup: $this->backTo('admin:chanpost'));

            return;
        }

        $p['photo'] = $fileId;
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null, 'pending_post' => $p])]);

        // Said before the preview rather than after Telegram refuses it: the caption limit is the one
        // way adding a picture can break a post that was fine a moment ago.
        $this->warnCaption($context, $p);

        $this->preview($context, $admin->fresh() ?? $admin, edit: false);
    }

    /**
     * Words where a picture was asked for. The step stays armed and says what it wants; before this
     * the text fell through to the generic fallback («/start را بزنید») and the step was gone.
     */
    public function photoExpected(BotContext $context, BotUser $admin, string $_text): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        if (empty($admin->meta['pending_post'])) {
            $context->bot->sendMessage(text: 'پستی برای افزودن عکس نیست.', reply_markup: $this->backTo('admin:chanpost'));

            return;
        }

        $this->wizard->arm($admin, 'cpphoto');
        $context->bot->sendMessage(
            text: "🖼 این مرحله منتظر یک «عکس» است.\n"
                .'برای برگشتن به پیش‌نمایش «❌ لغو» را بزنید؛ متن پست را آنجا با «✍️ نوشتن دوباره» عوض کنید.',
            reply_markup: $this->stepKeyboard($admin),
        );
    }

    public function clearPhoto(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $p = $admin->meta['pending_post'] ?? null;
        if (! $p || empty($p['photo'])) {
            $context->bot->answerCallbackQuery(text: 'این پست عکس ندارد.', show_alert: true);

            return;
        }
        // A photo-only post has nothing left without it. Removing it here left an empty draft that
        // previewed as nothing, published as nothing, and was still reported «✅» for every channel.
        if (trim((string) ($p['message'] ?? '')) === '') {
            $context->bot->answerCallbackQuery(
                text: 'این پست فقط همین عکس را دارد. اگر پست را نمی‌خواهید «❌ لغو» را بزنید، یا اول با «✍️ نوشتن دوباره» متن بنویسید.',
                show_alert: true,
            );

            return;
        }
        $p['photo'] = null;
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['pending_post' => $p])]);
        $context->bot->answerCallbackQuery(text: 'عکس حذف شد');
        $this->preview($context, $admin->fresh() ?? $admin, edit: false);
    }

    /**
     * The post as a channel will carry it, then the controls.
     *
     * BroadcastDelivery::to() with the admin's own chat id — the very call ChannelPostJob makes per
     * channel, deep-linked button included. So the preview cannot drift from the post, and a caption
     * Telegram would refuse fails here rather than in three channels at once.
     */
    public function preview(BotContext $context, BotUser $admin, bool $edit, bool $test = false): void
    {
        $p = $admin->meta['pending_post'] ?? null;
        if (! $p) {
            $context->bot->sendMessage(text: 'پستی برای ارسال نیست.', reply_markup: $this->backTo('admin:chanpost'));

            return;
        }

        $targets = PostChannels::resolve($context->tenant, $p['targets'] ?? []);
        $count = count($targets);
        $noPreview = (bool) ($p['no_preview'] ?? false);
        $pin = (bool) ($p['pin'] ?? false);
        $hasPhoto = ! empty($p['photo']);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make("✅ انتشار در {$count} کانال", callback_data: 'cpsend', style: Ui::CONFIRM),
                InlineKeyboardButton::make('❌ لغو', callback_data: 'cpcancel', style: Ui::DESTRUCTIVE),
            )
            // A toggle rather than a second «send + pin» button, because a post can also be
            // SCHEDULED: a choice that lives on the send button is a choice a scheduled post cannot
            // carry, and «انتشار + سنجاق» would have quietly become a plain post an hour later.
            ->addRow(InlineKeyboardButton::make(
                $pin ? '📌 سنجاق در کانال: روشن' : '📌 سنجاق در کانال: خاموش',
                callback_data: 'cppin',
            ))
            ->addRow(InlineKeyboardButton::make(
                '🔘 دکمه‌های زیر پست: '.BroadcastButton::summary($p['button'] ?? null),
                callback_data: 'cpbutton',
            ))
            ->addRow(InlineKeyboardButton::make(
                $noPreview ? '🔗 پیش‌نمایش لینک: خاموش' : '🔗 پیش‌نمایش لینک: روشن',
                callback_data: 'cplink',
            ))
            ->addRow($hasPhoto
                ? InlineKeyboardButton::make('🖼 تغییر عکس', callback_data: 'cpphoto')
                : InlineKeyboardButton::make('🖼 افزودن عکس', callback_data: 'cpphoto'))
            ->addRow(InlineKeyboardButton::make('🧪 ارسال آزمایشی (فقط برای خودم)', callback_data: 'cptest'))
            ->addRow(InlineKeyboardButton::make('🕒 زمان‌بندی انتشار', callback_data: 'cpsched'))
            ->addRow(InlineKeyboardButton::make('📡 تغییر کانال‌ها', callback_data: 'admin:chanpost'))
            ->addRow(InlineKeyboardButton::make('✍️ نوشتن دوباره', callback_data: 'cpwrite'));

        if ($hasPhoto) {
            $kb->addRow(InlineKeyboardButton::make('🚫 حذف عکس', callback_data: 'cpnophoto'));
        }

        $names = implode("\n", array_map(fn (array $t) => '• '.mb_substr($t['title'], 0, 40), $targets));
        $text = ($test ? "🧪 این یک ارسال آزمایشی بود — فقط به خودتان رسید.\n" : '')
            .'👁 پیش‌نمایش بالا 👆'."\n".Ui::RULE."\n"
            .($count === 0
                ? '⚠️ هیچ کانالی انتخاب نشده است.'
                : "📡 انتشار در {$count} کانال:\n{$names}")
            .($hasPhoto ? "\n🖼 دارای عکس" : '')
            ."\n".'🔘 دکمه‌های زیر پست: '.BroadcastButton::summary($p['button'] ?? null)
            ."\n".'🔗 پیش‌نمایش لینک: '.($noPreview ? 'خاموش' : 'روشن')
            ."\n".'📌 سنجاق در کانال: '.($pin ? 'روشن' : 'خاموش')
            .$this->premiumNote($context, $p);

        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);

            return;
        }

        try {
            $this->delivery($context, $p)->to($context->bot, (int) $admin->telegram_id);
        } catch (Throwable $e) {
            report($e);
            $context->bot->sendMessage(
                text: "⚠️ پیش‌نمایش پست ارسال نشد؛ ممکن است متن یا قالب‌بندی آن برای تلگرام قابل ارسال نباشد.\n"
                    .'اگر پست بالا را نمی‌بینید، منتشر نکنید — متن را دوباره بفرستید.',
            );
        }

        $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }

    public function reopenPreview(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $context->bot->answerCallbackQuery();
        $this->preview($context, $context->user(), edit: false);
    }

    /** «🧪 ارسال آزمایشی» — the post, published to the admin's own chat and nowhere else. */
    public function testSend(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        if (empty($admin->meta['pending_post'])) {
            $context->bot->answerCallbackQuery(text: 'پستی برای ارسال آزمایشی نیست.', show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'پست آزمایشی برای خودتان ارسال شد 🧪');
        $this->preview($context, $admin, edit: false, test: true);
    }

    public function toggleLinkPreview(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $p = $admin->meta['pending_post'] ?? null;
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'پستی برای ارسال نیست.', show_alert: true);

            return;
        }
        $p['no_preview'] = ! ($p['no_preview'] ?? false);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['pending_post' => $p])]);
        $context->bot->answerCallbackQuery(text: $p['no_preview'] ? 'پیش‌نمایش لینک خاموش شد' : 'پیش‌نمایش لینک روشن شد');
        $this->preview($context, $admin->fresh() ?? $admin, edit: true);
    }

    public function togglePin(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $p = $admin->meta['pending_post'] ?? null;
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'پستی برای ارسال نیست.', show_alert: true);

            return;
        }
        $p['pin'] = ! ($p['pin'] ?? false);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['pending_post' => $p])]);
        $context->bot->answerCallbackQuery(text: $p['pin'] ? 'پست سنجاق می‌شود' : 'پست سنجاق نمی‌شود');
        $this->preview($context, $admin->fresh() ?? $admin, edit: true);
    }

    // ── publishing ──────────────────────────────────────────────────────

    public function send(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();

        // The draft is CLAIMED under the row lock, not read from the copy this update loaded. Two
        // taps on «✅ انتشار» that arrive together both found the draft in their own copy and both
        // dispatched — the campaign twice in every channel, which no follower forgets. The second
        // now finds the draft already spent.
        [$p, $targets] = DB::transaction(function () use ($admin, $context): array {
            $locked = BotUser::whereKey($admin->id)->lockForUpdate()->first();
            $p = $locked?->meta['pending_post'] ?? null;
            if (! $p) {
                return [null, []];
            }
            $targets = PostChannels::resolve($context->tenant, $p['targets'] ?? []);
            if ($targets !== [] && ! $this->delivery($context, $p)->isEmpty()) {
                $locked->update(['meta' => array_merge($locked->meta ?? [], ['pending_post' => null])]);
            }

            return [$p, $targets];
        });
        $admin->refresh();

        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'پستی برای ارسال نیست.', show_alert: true);

            return;
        }
        if ($targets === []) {
            $context->bot->answerCallbackQuery(text: 'هیچ کانال معتبری انتخاب نشده است.', show_alert: true);

            return;
        }
        if ($this->delivery($context, $p)->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'این پست نه متن دارد نه عکس. با «✍️ نوشتن دوباره» آن را بنویسید.', show_alert: true);

            return;
        }

        $pin = (bool) ($p['pin'] ?? false);
        $hasPhoto = ! empty($p['photo']);
        try {
            ChannelPostJob::dispatch(
                $context->tenant->id,
                $targets,
                (string) ($p['message'] ?? ''),
                $p['parse_mode'] ?? null,
                $p['photo'] ?? null,
                (bool) ($p['no_preview'] ?? false),
                BroadcastButton::forStorage($p['button'] ?? null),
                $pin,
                (int) $admin->telegram_id,
            );
        } catch (Throwable $e) {
            // The queue would not take it (Redis down). The draft was claimed above; it goes back —
            // a composed post, with its photo, buttons and channels, is the one thing here that a
            // retry cannot re-make.
            report($e);
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['pending_post' => $p])]);
            $context->bot->answerCallbackQuery(text: 'انتشار شروع نشد؛ پیش‌نویس حفظ شد. چند لحظهٔ دیگر دوباره «✅ انتشار» را بزنید.', show_alert: true);

            return;
        }
        AuditLog::record($context->tenant->id, 'channel_post.sent', (int) $admin->telegram_id, $context->tenant, [
            'channels' => count($targets), 'pin' => $pin,
        ]);

        $context->bot->answerCallbackQuery(text: 'در حال انتشار...');
        $context->bot->editMessageText(
            text: '📮 انتشار پست در '.count($targets).' کانال آغاز شد'.($pin ? ' (با سنجاق)' : '').'؛ نتیجهٔ هر کانال جداگانه اعلام می‌شود.',
            reply_markup: AdminNav::toRoot(),
        );
    }

    public function discard(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['pending_post' => null])]);
        $context->bot->answerCallbackQuery(text: 'لغو شد.');
        $context->bot->editMessageText(text: '❌ انتشار پست لغو شد.', reply_markup: AdminNav::toRoot());
    }

    // ── scheduling ──────────────────────────────────────────────────────

    public function scheduleMenu(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if (empty($context->user()->meta['pending_post'])) {
            $context->bot->answerCallbackQuery(text: 'پستی برای زمان‌بندی نیست.', show_alert: true);

            return;
        }
        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('۱ ساعت دیگر', callback_data: 'cpschedgo:1'),
                InlineKeyboardButton::make('۶ ساعت دیگر', callback_data: 'cpschedgo:6'),
            )
            ->addRow(
                InlineKeyboardButton::make('۱۲ ساعت دیگر', callback_data: 'cpschedgo:12'),
                InlineKeyboardButton::make('۲۴ ساعت دیگر', callback_data: 'cpschedgo:24'),
            )
            ->addRow(InlineKeyboardButton::make('⏱ زمان دلخواه (ساعت)', callback_data: 'cpschedcustom'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'cppreview'));
        $context->bot->editMessageText(text: '🕒 پست چه زمانی منتشر شود؟', reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function scheduleIn(BotContext $context, int $hours): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $this->schedule($context, $context->user(), $hours);
    }

    public function askCustomDelay(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        $this->wizard->arm($admin, 'cpschedhours');
        $context->bot->editMessageText(text: 'چند ساعت دیگر منتشر شود؟ یک عدد بین ۱ تا ۷۲۰ بفرستید:', reply_markup: $this->stepKeyboard($admin));
        $context->bot->answerCallbackQuery();
    }

    public function saveDelay(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'marketing')) {
            return;
        }
        // Whole hours as typed — «1.5» was fifteen hours and «۲ روز» two.
        $hours = Num::whole($input) ?? 0;
        if ($hours < 1 || $hours > 720) {
            $this->wizard->arm($admin, 'cpschedhours');
            $context->bot->sendMessage(text: '❌ عدد نامعتبر است. یک عدد بین ۱ تا ۷۲۰ ساعت بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        $this->schedule($context, $admin, $hours);
    }

    /**
     * Hold the post until its hour, as a row rather than a delayed job.
     *
     * Same table as a scheduled broadcast, with the channel keys in `channels` — the cron reads that
     * column to know which of the two it is holding. KEYS, not resolved ids, so a post scheduled for
     * tomorrow follows the channel list as it stands tomorrow: a channel disconnected tonight is not
     * posted to by an id nobody can see any more.
     */
    private function schedule(BotContext $context, BotUser $admin, int $hours): void
    {
        $p = $admin->meta['pending_post'] ?? null;
        if (! $p) {
            $context->bot->sendMessage(text: 'پستی برای زمان‌بندی نیست.', reply_markup: $this->backTo('admin:chanpost'));

            return;
        }
        // Only keys that still name a channel: a force-join or notification channel removed on its own
        // screen leaves its key in the draft, and «📡 کانال‌ها: ۲» for a post that can reach one —
        // or none, discovered by the cron hours later — is what the confirmation used to say.
        $live = PostChannels::targets($context->tenant);
        $keys = array_values(array_filter((array) ($p['targets'] ?? []), fn ($k) => is_string($k) && isset($live[$k])));
        if ($keys === []) {
            $context->bot->sendMessage(text: 'هیچ کانال معتبری انتخاب نشده است.', reply_markup: $this->backTo('admin:chanpost'));

            return;
        }
        if ($this->delivery($context, $p)->isEmpty()) {
            $context->bot->sendMessage(text: 'این پست نه متن دارد نه عکس. با «✍️ نوشتن دوباره» آن را بنویسید.', reply_markup: $this->backTo('cppreview'));

            return;
        }
        // Claimed under the admin row's lock: a double-tapped «۱ ساعت دیگر» wrote one row per tap
        // and the channels got the post twice.
        $claimed = DB::transaction(function () use ($admin): bool {
            $locked = BotUser::whereKey($admin->id)->lockForUpdate()->first();
            if (empty($locked?->meta['pending_post'])) {
                return false;
            }
            $locked->update(['meta' => array_merge($locked->meta ?? [], ['pending_post' => null])]);

            return true;
        });
        if (! $claimed) {
            $context->bot->sendMessage(text: 'پستی برای زمان‌بندی نیست.', reply_markup: $this->backTo('admin:chanpost'));

            return;
        }
        $hours = max(1, min(720, $hours));
        $at = now()->addHours($hours);

        try {
            ScheduledBroadcast::create([
                'tenant_id' => $context->tenant->id,
                'segment' => 'channels',
                'channels' => $keys,
                'message' => (string) ($p['message'] ?? ''),
                'parse_mode' => $p['parse_mode'] ?? null,
                'photo' => $p['photo'] ?? null,
                'no_preview' => (bool) ($p['no_preview'] ?? false),
                'pin' => (bool) ($p['pin'] ?? false),
                'button' => BroadcastButton::forStorage($p['button'] ?? null),
                'send_at' => $at,
                'admin_chat_id' => (int) $admin->telegram_id,
            ]);
        } catch (Throwable $e) {
            report($e);
            // Not saved: the draft goes back where it was.
            $fresh = $admin->fresh() ?? $admin;
            $fresh->update(['meta' => array_merge($fresh->meta ?? [], ['pending_post' => $p])]);
            $context->bot->sendMessage(text: '❌ زمان‌بندی ذخیره نشد. اگر این قابلیت تازه اضافه شده، لطفاً مایگریشن دیتابیس (php artisan migrate) را اجرا کنید.');

            return;
        }

        AuditLog::record($context->tenant->id, 'channel_post.scheduled', (int) $admin->telegram_id, $context->tenant, [
            'channels' => count($keys), 'hours' => $hours,
        ]);

        // The moment, not the delay: «۶ ساعت دیگر» read tomorrow says nothing, and a seller planning a
        // campaign thinks in clock times. The list is one tap away, because a wrong time has to be
        // undoable — without it a mistyped «۷۲» went out three days later with nothing to stop it.
        $context->bot->sendMessage(
            text: '🕒 پست زمان‌بندی شد'."\n".Ui::RULE."\n"
                .'🗓 زمان انتشار: '.Jalali::dateTime($at)."\n"
                .'📡 کانال‌ها: '.Num::persian((string) count($keys)),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🗓 پست‌های زمان‌بندی‌شده', callback_data: 'cpschlist'))
                ->addRow(InlineKeyboardButton::make('📮 پست در کانال', callback_data: 'admin:chanpost')),
        );
    }

    // ── scheduled posts: list, view, cancel ─────────────────────────────

    /**
     * «🗓 پست‌های زمان‌بندی‌شده» — every post waiting for its hour, each one viewable and cancellable.
     *
     * A schedule used to be write-only: once set, nothing in the bot could show it or stop it, so a
     * wrong hour, a typo in a price or a campaign that was called off still went out on time.
     * ScheduledBroadcast has no tenant scope, so every read here names the shop explicitly.
     */
    public function scheduledList(BotContext $context, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }

        // Paged, so the twenty-first post is as reachable — and as cancellable — as the first. The
        // index button counts them all; a list that stopped short of that count hid the rest.
        $total = $this->pendingSchedules($context)->count();
        $page = Pager::clamp($page, $total, self::SCHEDULE_PER_PAGE);
        $rows = $this->pendingSchedules($context)
            ->orderBy('send_at')->orderBy('id')
            ->skip(Pager::offset($page, self::SCHEDULE_PER_PAGE))->take(self::SCHEDULE_PER_PAGE)
            ->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($rows as $row) {
            $kb->addRow(
                InlineKeyboardButton::make('🕒 '.Jalali::dateTime($row->send_at).' · '.self::excerpt($row->message, 22, $row->parse_mode), callback_data: "cpschview:{$row->id}"),
                InlineKeyboardButton::make('🗑', callback_data: "cpschcxask:{$row->id}", style: Ui::DESTRUCTIVE),
            );
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "cpschpg:{$pg}", self::SCHEDULE_PER_PAGE);
        $kb->addRow(InlineKeyboardButton::make('✍️ نوشتن پست تازه', callback_data: 'cpwrite'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:chanpost'));

        $pageLine = Pager::label($total, $page, self::SCHEDULE_PER_PAGE);
        $context->bot->editMessageText(
            text: '🗓 پست‌های زمان‌بندی‌شده'."\n".Ui::RULE."\n"
                .($rows->isEmpty()
                    ? 'هیچ پستی در صف انتشار نیست.'
                    : 'برای دیدن جزئیات روی هر پست بزنید و برای لغو روی 🗑.')
                .($pageLine !== '' ? "\n".$pageLine : ''),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * «✏️ ویرایش» — a waiting post goes back to the composer.
     *
     * A row cannot be edited in place: its hour, its text and its channels are three different
     * wizards away from each other. What it CAN do is become the draft again — the exact post,
     * photo, buttons and channel keys — so a wrong hour or a typo is a few taps, not a recomposition
     * from nothing. Only onto an empty composer: a draft in progress is not overwritten by a tap in
     * a list.
     */
    public function unschedule(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $admin = $context->user();
        if (! empty($admin->meta['pending_post'])) {
            $context->bot->answerCallbackQuery(text: 'یک پیش‌نویس در دست دارید؛ اول آن را منتشر یا لغو کنید، بعد این پست را برگردانید.', show_alert: true);

            return;
        }

        $row = $this->pendingSchedules($context)->find($id);
        // Taken off the queue by the clause the cancel uses, so a post the cron claimed a moment ago
        // is not both going out and back on the desk.
        if (! $row || $this->pendingSchedules($context)->whereKey($id)->delete() === 0) {
            $context->bot->answerCallbackQuery(text: 'این پست منتشر شده یا زمان‌بندی‌اش لغو شده است.', show_alert: true);
            $this->scheduledList($context);

            return;
        }

        $keys = array_values(array_filter((array) $row->channels, 'is_string'));
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'pending_post' => [
                'targets' => $keys,
                'message' => (string) $row->message,
                'photo' => $row->photo,
                'parse_mode' => $row->parse_mode,
                'no_preview' => (bool) $row->no_preview,
                'pin' => (bool) $row->pin,
                'button' => BroadcastButton::forDraft($row->button),
                'buttons_by_admin' => $row->button !== null,
            ],
            // The picker's own selection follows, so «کانال‌ها» shows the same ticks the post carries.
            'post_targets' => $keys,
        ])]);
        AuditLog::record($context->tenant->id, 'channel_post.unscheduled', $context->telegramId(), $context->tenant, [
            'schedule_id' => $id, 'send_at' => $row->send_at?->toIso8601String(),
        ]);

        $context->bot->answerCallbackQuery(text: 'به پیش‌نویس برگشت ✏️');
        // A fresh preview, post included. Editing the list message into «👁 پیش‌نمایش بالا 👆» asked
        // the admin to approve a post that was nowhere above it.
        $this->preview($context, $admin->fresh() ?? $admin, edit: false);
    }

    public function scheduledView(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $row = $this->pendingSchedules($context)->find($id);
        if (! $row) {
            $context->bot->answerCallbackQuery(text: 'این پست منتشر شده یا زمان‌بندی‌اش لغو شده است.', show_alert: true);
            $this->scheduledList($context);

            return;
        }

        $targets = PostChannels::resolve($context->tenant, (array) $row->channels);
        $names = $targets === []
            ? '⚠️ هیچ‌یک از کانال‌های این پست دیگر وصل نیست؛ اگر همین بماند منتشر نمی‌شود.'
            : implode("\n", array_map(fn (array $t) => '• '.mb_substr((string) $t['title'], 0, 40), $targets));

        $context->bot->editMessageText(
            text: '🕒 پست زمان‌بندی‌شده'."\n".Ui::RULE."\n"
                .'🗓 زمان انتشار: '.Jalali::dateTime($row->send_at)."\n"
                .'📡 کانال‌ها:'."\n".$names."\n"
                .($row->photo ? "🖼 دارای عکس\n" : '')
                .'📌 سنجاق: '.($row->pin ? 'روشن' : 'خاموش')."\n\n"
                .'📝 '.self::excerpt($row->message, 300, $row->parse_mode),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('👁 پیش‌نمایش برای خودم', callback_data: "cpschpv:{$row->id}"))
                ->addRow(InlineKeyboardButton::make('✏️ ویرایش (برگرداندن به پیش‌نویس)', callback_data: "cpschedit:{$row->id}"))
                ->addRow(InlineKeyboardButton::make('🗑 لغو این زمان‌بندی', callback_data: "cpschcxask:{$row->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'cpschlist')),
        );
        $context->bot->answerCallbackQuery();
    }

    /** The scheduled post exactly as the channels will get it, sent to the admin's own chat only. */
    public function scheduledPreview(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $row = $this->pendingSchedules($context)->find($id);
        if (! $row) {
            $context->bot->answerCallbackQuery(text: 'این پست منتشر شده یا زمان‌بندی‌اش لغو شده است.', show_alert: true);

            return;
        }

        try {
            (new BroadcastDelivery(
                message: (string) $row->message,
                parseMode: $row->parse_mode,
                photo: $row->photo,
                noPreview: (bool) $row->no_preview,
                button: $row->button,
                deepLinkBot: $context->tenant->bot_username,
                channel: true,
            ))->to($context->bot, $context->telegramId());
            $context->bot->answerCallbackQuery(text: 'پیش‌نمایش برای خودتان ارسال شد 👁');
        } catch (Throwable $e) {
            report($e);
            $context->bot->answerCallbackQuery(text: 'پیش‌نمایش ارسال نشد؛ ممکن است این پست برای تلگرام قابل ارسال نباشد.', show_alert: true);
        }
    }

    /** Ask first — a cancelled schedule cannot be brought back, only written again. */
    public function confirmCancelSchedule(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $row = $this->pendingSchedules($context)->find($id);
        if (! $row) {
            $context->bot->answerCallbackQuery(text: 'این پست منتشر شده یا زمان‌بندی‌اش لغو شده است.', show_alert: true);
            $this->scheduledList($context);

            return;
        }

        $context->bot->editMessageText(
            text: '⚠️ لغو زمان‌بندی'."\n".Ui::RULE."\n"
                .'پستی که برای '.Jalali::dateTime($row->send_at).' زمان‌بندی شده منتشر نمی‌شود.'."\n\n"
                .'📝 '.self::excerpt($row->message, 120, $row->parse_mode)."\n\n"
                .'مطمئنید؟',
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، لغو کن', callback_data: "cpschcx:{$row->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ نه، بماند', callback_data: "cpschview:{$row->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Cancel, atomically against the cron: the delete names `sent_at IS NULL`, so a post the cron
     * claimed a moment ago is reported as published rather than «cancelled» while it goes out.
     */
    public function cancelSchedule(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        $deleted = $this->pendingSchedules($context)->whereKey($id)->delete();
        if ($deleted === 0) {
            $context->bot->answerCallbackQuery(text: 'این پست منتشر شده یا قبلاً لغو شده است.', show_alert: true);
            $this->scheduledList($context);

            return;
        }

        AuditLog::record($context->tenant->id, 'channel_post.schedule_cancelled', $context->telegramId(), $context->tenant, ['schedule_id' => $id]);
        $context->bot->answerCallbackQuery(text: 'زمان‌بندی لغو شد 🗑');
        $this->scheduledList($context);
    }

    /** This shop's channel posts still waiting for their hour. */
    private function pendingSchedules(BotContext $context): Builder
    {
        return ScheduledBroadcast::query()
            ->where('tenant_id', $context->tenant->id)
            ->where('segment', 'channels')
            ->whereNull('sent_at');
    }

    /**
     * A one-line taste of a post for a list or a confirm: whitespace folded, and — for a post that
     * IS HTML — its tags parsed away. A plain post keeps every character: «قیمت <۵۰ هزار» is text,
     * and strip_tags would have ended it at the «<».
     */
    public static function excerpt(?string $message, int $max, ?string $parseMode = null): string
    {
        $text = (string) $message;
        if ($parseMode === 'HTML') {
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '') {
            return '(بدون متن)';
        }

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max).'…' : $text;
    }

    /**
     * The one line the composer prompt owes a shop that cannot put premium emoji in a channel.
     *
     * It used to promise «ایموجی پریمیوم همان‌طور که می‌نویسید منتشر می‌شود», and for every
     * owner-Premium bot that was false: Telegram shows custom emoji in a channel only for a bot with
     * a Fragment username. See PremiumEmoji::inChannels().
     */
    private function channelEmojiHint(BotContext $context): string
    {
        $tenant = $context->tenant;

        return PremiumEmoji::enabled($tenant) && PremiumEmoji::inChannels($tenant)
            ? "\n✨ ایموجی پریمیوم هم در کانال نمایش داده می‌شود."
            : "\nℹ️ ایموجی پریمیوم در کانال به‌شکل ایموجی عادی منتشر می‌شود (قانون تلگرام؛ جزئیات در پیش‌نمایش).";
    }

    /**
     * Beside the preview: why the premium emoji the admin wrote show up plain, before they publish.
     *
     * The preview itself is already sent the way the channel will get it (BroadcastDelivery with
     * `channel`), so it shows plain emoji too — this says why, and what would change it, instead of
     * leaving the seller to conclude the bot ate them.
     */
    private function premiumNote(BotContext $context, array $p): string
    {
        $labels = array_map(
            fn (array $b): string => (string) ($b['label'] ?? ''),
            BroadcastButton::normalizeList($p['button'] ?? null),
        );
        if (! PremiumEmoji::degradesInChannel($context->tenant, (string) ($p['message'] ?? ''), $labels)) {
            return '';
        }

        return "\n\nℹ️ ایموجی‌های پریمیوم این پست (در متن و روی دکمه‌ها) در کانال به‌شکل ایموجی عادی نمایش داده می‌شوند. "
            .'تلگرام در کانال فقط به ربات‌هایی که یوزرنیم Fragment خریده‌اند اجازهٔ ایموجی پریمیوم می‌دهد؛ '
            .'پریمیوم بودن حساب مالک ربات برای کانال کافی نیست. '
            .'اگر ربات شما یوزرنیم Fragment دارد، از «تنظیمات ← ✨ ایموجی پریمیوم» '
            .(PremiumEmoji::enabled($context->tenant) ? '' : '«نمایش واقعی ایموجی پریمیوم» و ')
            .'«ایموجی پریمیوم در پست کانال» را روشن کنید.';
    }

    // ── draft state ─────────────────────────────────────────────────────

    /** The post as BroadcastDelivery sees it — the same object ChannelPostJob sends. */
    private function delivery(BotContext $context, array $p, bool $channel = true): BroadcastDelivery
    {
        return BroadcastDelivery::fromPending($p, $context->tenant->bot_username, channel: $channel);
    }

    /**
     * The channels currently ticked, minus any that have gone away.
     *
     * @param  array<string, array<string, mixed>>  $targets
     * @return list<string>
     */
    private function selected(BotUser $admin, array $targets): array
    {
        $raw = $admin->meta['post_targets'] ?? [];
        $keys = [];

        foreach (is_array($raw) ? $raw : [] as $key) {
            if (is_string($key) && isset($targets[$key]) && ! in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /** @param  list<string>  $keys */
    private function store(BotUser $admin, array $keys): void
    {
        $keys = array_values(array_unique(array_filter($keys, 'is_string')));
        $meta = array_merge($admin->meta ?? [], ['post_targets' => $keys]);

        // A draft already composed keeps its own audience in step: the picker is reachable from the
        // preview, and a post published to channels the admin de-selected afterwards is the one
        // mistake this screen must not make.
        if (! empty($meta['pending_post'])) {
            $meta['pending_post']['targets'] = $keys;
        }

        $admin->update(['meta' => $meta]);
    }

    /**
     * The post's length as Telegram counts a caption: the TEXT, with formatting tags parsed away.
     * Counting the raw HTML warned «بلندتر از ۱۰۲۴» about a bold-heavy post well inside the limit.
     *
     * @param  array<string, mixed>  $p
     */
    /** The one way a photo breaks a post that was fine: Telegram refuses captions over 1024. */
    private function warnCaption(BotContext $context, array $p): void
    {
        if (! empty($p['photo']) && self::captionLength($p) > 1024) {
            $context->bot->sendMessage(
                text: "⚠️ متن پست بلندتر از ۱۰۲۴ کاراکتر است و تلگرام آن را همراه عکس نمی‌فرستد.\n"
                    .'یا متن را کوتاه‌تر بنویسید، یا عکس را حذف کنید.',
            );
        }
    }

    private static function captionLength(array $p): int
    {
        $message = (string) ($p['message'] ?? '');

        return ($p['parse_mode'] ?? null) === 'HTML'
            ? mb_strlen(html_entity_decode(strip_tags($message), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
            : mb_strlen($message);
    }

    private function disarm(BotUser $admin): void
    {
        $meta = $admin->meta ?? [];
        unset($meta['cp_arm']);
        $meta['awaiting'] = null;
        $admin->update(['meta' => $meta]);
    }
}
