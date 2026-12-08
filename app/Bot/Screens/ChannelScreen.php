<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Support\AdminNav;
use App\Support\Num;
use App\Support\RequiredChannels;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use Throwable;

/**
 * The channels a shop makes customers join before it will sell to them.
 *
 * A collection, so it is a list with an add button and a per-channel delete. Several is normal — a
 * main channel plus a backup, because Telegram takes channels down and a shop with one required
 * channel that vanished is a shop that has stopped selling and cannot see why.
 *
 * Two kinds, added two ways: a PUBLIC channel by its @username (one step), and a PRIVATE channel or
 * group — which has no username — by forwarding a post from it or typing its numeric id, then giving
 * the invite link customers join through (or letting the bot mint one; it is an admin there). And one
 * setting: whether membership is asked at /start or only at a purchase. See Support\RequiredChannels.
 *
 * ── Verification fails OPEN, and that is deliberate ─────────────────────────────────────────
 *
 * Membership is read with getChatMember, which needs the bot to be an admin of the channel. Losing
 * that is a common and innocent mistake on the seller's side, and treating «cannot verify» as «not a
 * member» would close the shop to everybody the moment it happened. So an unverifiable channel does
 * not block a sale — this screen is where that gets caught instead, which is why adding one probes
 * the channel and says plainly what is wrong.
 */
class ChannelScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $channels = $context->tenant->branding['channels'] ?? [];
        $privates = RequiredChannels::privates($context->tenant);
        $kb = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('➕ کانال عمومی', callback_data: 'chadd'),
            InlineKeyboardButton::make('➕ کانال/گروه خصوصی', callback_data: 'chaddpriv'),
        );
        foreach ($channels as $i => $ch) {
            // Read the same two shapes confirmDelete() reads. A hand-edited or imported blob can hold
            // `['username' => '@x']` rows, and interpolating one straight into the label printed
            // «🗑 Array» beside an «Array to string conversion» warning.
            $name = is_array($ch) ? (string) ($ch['username'] ?? '') : (string) $ch;
            $kb->addRow(InlineKeyboardButton::make('🗑 '.($name !== '' ? $name : 'کانال'), callback_data: "chdelask:{$i}"));
        }
        // A private chat has more than a name to it — the invite link can be replaced — so it opens a
        // card rather than going straight to delete.
        foreach ($privates as $i => $row) {
            $kb->addRow(
                InlineKeyboardButton::make('🔒 '.Ui::label($row['title'], 30), callback_data: "chpv:{$i}"),
                InlineKeyboardButton::make('🗑', callback_data: "chpdelask:{$i}"),
            );
        }

        $atStart = RequiredChannels::mode($context->tenant) === RequiredChannels::MODE_START;
        $kb->addRow(InlineKeyboardButton::make(
            '📍 زمان الزام: '.($atStart ? 'از همان شروع ربات' : 'پیش از خرید و تست'),
            callback_data: 'chgate',
        ));
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:config'));

        $body = (empty($channels) && $privates === []) ? 'هیچ کانالی تنظیم نشده.' : 'برای حذف روی 🗑 و برای کانال خصوصی روی نامش بزنید.';
        $context->bot->editMessageText(
            text: "🔗 کانال‌های اجباری\n━━━━━━━━━━━━━━\n{$body}\n\n"
                .'📍 '.($atStart
                    ? 'مشتری پیش از دیدن منوی اصلی باید عضو شود.'
                    : 'عضویت فقط هنگام خرید و تست رایگان بررسی می‌شود.')."\n"
                .'📜 اگر «قوانین ربات» هم فعال باشد، هر دو در یک صفحه با یک دکمهٔ «✅ بررسی و ادامه» نمایش داده می‌شوند.'
                ."\n\n⚠️ ربات باید در کانال یا گروه ادمین باشد.",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** «📍 زمان الزام» — at /start (before the bot is used at all), or only at a purchase and a test. */
    public function toggleMode(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        RequiredChannels::setMode($context->tenant, RequiredChannels::mode($context->tenant) === RequiredChannels::MODE_START
            ? RequiredChannels::MODE_BUY
            : RequiredChannels::MODE_START);
        $this->index($context);
    }

    // ── Private channels and groups ─────────────────────────────────────────────────────────

    /**
     * «➕ کانال/گروه خصوصی», step 1 of 2: which chat.
     *
     * A private chat has no @username to type, so the seller either FORWARDS a post from it (the
     * forward carries the channel's id) or sends the numeric id. The forward is caught in BotHandlers'
     * middleware: a forwarded photo would otherwise be filed as a payment receipt.
     */
    public function createPrivate(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['awaiting' => 'addprivch', 'chpriv_wizard' => []])]);
        $context->bot->editMessageText(
            text: "🔒 افزودن کانال/گروه خصوصی (۱ از ۲)\n".Ui::RULE."\n"
                ."یک پست از آن کانال را همین‌جا فوروارد کنید،\n"
                ."یا شناسهٔ عددی آن را بفرستید (مثلاً -1001234567890).\n\n"
                .'ℹ️ برای گروه، شناسهٔ عددی را بفرستید. ⚠️ ربات باید در آن کانال یا گروه ادمین باشد.',
            reply_markup: $this->stepKeyboard($u),
        );
        $context->bot->answerCallbackQuery();
    }

    /** Step 1, answered by typing the id (TextRouter `addprivch`). */
    public function savePrivateId(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'settings')) {
            return;
        }
        $id = RequiredChannels::chatId($text);
        if ($id === null) {
            $this->reask($context, $admin, 'addprivch', "❌ این شناسه معتبر نیست.\nیک پست از کانال را فوروارد کنید یا شناسهٔ عددی (مثل -1001234567890) را بفرستید:");

            return;
        }

        $this->acceptPrivateChat($context, $admin, $id, '');
    }

    /** Step 1, answered by forwarding a post (caught in BotHandlers' middleware). */
    public function capturePrivateForward(BotContext $context, BotUser $admin, Message $message): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'settings')) {
            return;
        }
        // A channel post forwards as MessageOriginChannel; an anonymous group admin's message as
        // MessageOriginChat. Both carry the chat. A member's message carries a person, not a chat.
        $origin = $message->forward_origin;
        $chat = $origin->chat ?? $origin->sender_chat ?? null;
        if ($chat === null || (int) ($chat->id ?? 0) === 0) {
            $this->reask($context, $admin, 'addprivch', "❌ این پیام از یک کانال نیامده است.\nیک پست از خود کانال فوروارد کنید، یا شناسهٔ عددی را بفرستید:");

            return;
        }

        $this->acceptPrivateChat($context, $admin, (int) $chat->id, (string) ($chat->title ?? ''));
    }

    /** Verify the bot can read membership there, then ask for the invite link (step 2 of 2). */
    private function acceptPrivateChat(BotContext $context, BotUser $admin, int $id, string $title): void
    {
        if (in_array($id, array_column(RequiredChannels::privates($context->tenant), 'id'), true)) {
            $this->wizard->clear($admin);
            $context->bot->sendMessage(text: 'این کانال قبلاً در فهرست است.', reply_markup: $this->backTo('admin:channels', '🔙 بازگشت'));

            return;
        }
        if ($error = $this->membershipError($context, $id)) {
            $this->reask($context, $admin, 'addprivch', $error);

            return;
        }
        if ($title === '') {
            try {
                $title = (string) ($context->bot->getChat($id)?->title ?? '');
            } catch (Throwable $e) {
                report($e);
            }
        }
        $title = Ui::label($title !== '' ? $title : 'کانال خصوصی', 60);

        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'awaiting' => 'addprivinv',
            'chpriv_wizard' => ['id' => $id, 'title' => $title],
        ])]);
        $context->bot->sendMessage(
            text: "🔒 {$title} (۲ از ۲)\n".Ui::RULE."\n"
                ."لینک دعوت را بفرستید (مثلاً https://t.me/+AbCdEf…)،\n"
                .'یا «🔗 ساخت خودکار» را بزنید تا ربات خودش یک لینک دعوت بسازد.',
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🔗 ساخت خودکار لینک دعوت', callback_data: 'chprivauto', style: Ui::PRIMARY))
                ->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel')),
        );
    }

    /** Step 2, answered by pasting the invite link (TextRouter `addprivinv`). */
    public function savePrivateInvite(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'settings')) {
            return;
        }
        $wizard = $admin->meta['chpriv_wizard'] ?? [];
        if ((int) ($wizard['id'] ?? 0) === 0) {
            $context->bot->sendMessage(text: 'این مرحله منقضی شده؛ از ابتدا شروع کنید.', reply_markup: $this->backTo('admin:channels', '🔙 بازگشت'));

            return;
        }
        $link = RequiredChannels::inviteLink($text);
        if ($link === null) {
            $this->reask($context, $admin, 'addprivinv', '❌ این لینک معتبر نیست. لینک دعوت t.me را بفرستید (یا «🔗 ساخت خودکار» را بزنید):');

            return;
        }

        $this->storePrivate($context, $admin, (int) $wizard['id'], (string) ($wizard['title'] ?? ''), $link);
    }

    /** Step 2, answered by «🔗 ساخت خودکار»: the bot mints an invite link — it is an admin there. */
    public function autoInvite(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $admin = $context->user();
        $wizard = $admin->meta['chpriv_wizard'] ?? [];
        if ((int) ($wizard['id'] ?? 0) === 0) {
            $context->bot->answerCallbackQuery(text: 'این مرحله منقضی شده؛ از ابتدا شروع کنید.', show_alert: true);

            return;
        }
        $link = $this->mintInvite($context, (int) $wizard['id']);
        if ($link === null) {
            return;
        }

        $context->bot->answerCallbackQuery();
        $this->storePrivate($context, $admin, (int) $wizard['id'], (string) ($wizard['title'] ?? ''), $link);
    }

    private function storePrivate(BotContext $context, BotUser $admin, int $id, string $title, string $link): void
    {
        $rows = RequiredChannels::privates($context->tenant);
        if (! in_array($id, array_column($rows, 'id'), true)) {
            $rows[] = ['id' => $id, 'title' => $title !== '' ? $title : 'کانال خصوصی', 'invite' => $link];
            RequiredChannels::putPrivates($context->tenant, $rows);
        }
        $this->wizard->clear($admin);

        $context->bot->sendMessage(
            text: "✅ «{$title}» به کانال‌های اجباری اضافه شد.",
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:channels')),
        );
    }

    /** One private chat's card: its id, its invite link, and the ways to change or remove it. */
    public function viewPrivate(BotContext $context, int $idx): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $row = RequiredChannels::privates($context->tenant)[$idx] ?? null;
        if ($row === null) {
            $context->bot->answerCallbackQuery(text: 'این کانال پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
            $this->index($context);

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('🔒 '.$row['title'],
                Ui::field('🆔', 'شناسه', (string) $row['id']),
                Ui::field('🔗', 'لینک دعوت', $row['invite'] !== '' ? $row['invite'] : '— (ندارد؛ مشتری دکمهٔ عضویت نمی‌بیند)'),
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make('✏️ لینک دعوت', callback_data: "chpinv:{$idx}"),
                    InlineKeyboardButton::make('🔗 لینک خودکار', callback_data: "chpauto:{$idx}"),
                )
                ->addRow(InlineKeyboardButton::make('🗑 حذف', callback_data: "chpdelask:{$idx}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:channels')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function askPrivateInvite(BotContext $context, int $idx): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $row = RequiredChannels::privates($context->tenant)[$idx] ?? null;
        if ($row === null) {
            $context->bot->answerCallbackQuery(text: 'این کانال پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        // The chat is remembered by id beside the position: the step stays armed for half an hour,
        // and a list that shrank in the meantime must not hand this link to the chat that moved up.
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => "chpinvset:{$idx}", 'chpinv_wizard' => ['id' => $row['id']]])]);
        $context->bot->editMessageText(text: '🔗 لینک دعوت جدید را بفرستید (مثلاً https://t.me/+AbCdEf…):', reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `chpinvset:{idx}` (KEYED_INT). */
    public function savePrivateInviteEdit(BotContext $context, BotUser $admin, int $idx, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, 'settings')) {
            return;
        }
        $rows = RequiredChannels::privates($context->tenant);
        $expected = (int) (($admin->meta['chpinv_wizard'] ?? [])['id'] ?? 0);
        if (! isset($rows[$idx]) || ($expected !== 0 && $rows[$idx]['id'] !== $expected)) {
            $this->wizard->clear($admin);
            $context->bot->sendMessage(text: 'این کانال پیدا نشد؛ ممکن است حذف شده باشد.', reply_markup: $this->backTo('admin:channels', '🔙 بازگشت'));

            return;
        }
        $link = RequiredChannels::inviteLink($text);
        if ($link === null) {
            $this->reask($context, $admin, "chpinvset:{$idx}", '❌ این لینک معتبر نیست. لینک دعوت t.me را بفرستید:');

            return;
        }
        $rows[$idx]['invite'] = $link;
        RequiredChannels::putPrivates($context->tenant, $rows);
        $this->wizard->clear($admin);

        $context->bot->sendMessage(text: '✅ لینک دعوت ذخیره شد.', reply_markup: $this->backTo("chpv:{$idx}", '🔙 بازگشت'));
    }

    public function autoPrivateInvite(BotContext $context, int $idx): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $rows = RequiredChannels::privates($context->tenant);
        if (! isset($rows[$idx])) {
            $context->bot->answerCallbackQuery(text: 'این کانال پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $link = $this->mintInvite($context, $rows[$idx]['id']);
        if ($link === null) {
            return;
        }
        $rows[$idx]['invite'] = $link;
        RequiredChannels::putPrivates($context->tenant, $rows);
        $context->bot->answerCallbackQuery(text: '✅ لینک دعوت تازه ساخته شد.');
        $this->viewPrivate($context, $idx);
    }

    /** A fresh invite link from Telegram, or null (said to the admin) when the bot may not make one. */
    private function mintInvite(BotContext $context, int $chatId): ?string
    {
        try {
            $link = (string) ($context->bot->createChatInviteLink(chat_id: $chatId, name: 'عضویت اجباری')?->invite_link ?? '');
        } catch (Throwable $e) {
            report($e);
            $link = '';
        }
        if ($link === '') {
            $context->bot->answerCallbackQuery(
                text: 'ساخت لینک ممکن نشد؛ ربات باید در آن کانال اجازهٔ «دعوت کاربران» داشته باشد. لینک را دستی بفرستید.',
                show_alert: true,
            );

            return null;
        }

        return $link;
    }

    public function confirmDeletePrivate(BotContext $context, int $idx): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $row = RequiredChannels::privates($context->tenant)[$idx] ?? null;
        if ($row === null) {
            $context->bot->answerCallbackQuery(text: 'این کانال پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
            $this->index($context);

            return;
        }

        $context->bot->editMessageText(
            text: "⚠️ حذف «{$row['title']}»\n\nبعد از حذف، عضویت در آن برای استفاده از ربات لازم نخواهد بود. مطمئنید؟",
            reply_markup: InlineKeyboardMarkup::make()
                // By id, not position: a list that shrank between the two taps must not remove a
                // different chat than the one named on this screen.
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "chpdel:{$row['id']}"))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:channels')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function deletePrivate(BotContext $context, int $chatId): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        RequiredChannels::putPrivates($context->tenant, array_values(array_filter(
            RequiredChannels::privates($context->tenant),
            fn (array $row): bool => $row['id'] !== $chatId,
        )));
        $context->tenant->refresh();
        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $this->index($context);
    }

    public function create(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $u = $context->user();
        $this->wizard->arm($u, 'addchannel');
        $context->bot->editMessageText(text: "🔗 افزودن کانال اجباری\n".Ui::RULE."\n"."آیدی کانال را با @ بفرستید (مثلاً @mychannel) — یا لینک کانال را بچسبانید.\n\n".'⚠️ ربات باید در آن کانال ادمین باشد، وگرنه عضویت مشتری‌ها قابل بررسی نیست.', reply_markup: $this->stepKeyboard($u));
        $context->bot->answerCallbackQuery();
    }

    public function save(BotContext $context, BotUser $admin, string $ch): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $ch = self::handle($ch);
        if ($ch === null) {
            $this->wizard->arm($admin, 'addchannel');
            $context->bot->sendMessage(
                text: "❌ این آیدی معتبر نیست.\nنام کانال را با @ بفرستید (مثلاً @mychannel) یا لینک کانال را بچسبانید:",
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }

        // Verify BEFORE saving. checkForceJoin() fails open (it cannot tell "user not a member"
        // from "bot cannot see this channel"), so an unverifiable channel does not gate anything
        // — the seller would see «✅ اضافه شد» and believe membership was being enforced when it
        // silently was not.
        if ($error = $this->membershipError($context, $ch)) {
            $this->wizard->arm($admin, 'addchannel');
            $context->bot->sendMessage(text: $error, reply_markup: $this->stepKeyboard($admin));

            return;
        }

        $branding = $context->tenant->branding ?? [];
        $channels = $branding['channels'] ?? [];
        if (! in_array($ch, $channels, true)) {
            $channels[] = $ch;
        }
        $branding['channels'] = array_values($channels);
        $context->tenant->update(['branding' => $branding]);
        $context->bot->sendMessage(text: "✅ کانال {$ch} اضافه شد.", reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:channels')));
    }

    /**
     * «@mychannel» out of whatever the seller actually sent.
     *
     * A seller adding a channel has it open in Telegram, so what they paste is a LINK —
     * `https://t.me/mychannel`, or `t.me/mychannel`. The old rule was `'@'.ltrim($value, '@')`, which
     * turned that into `@https://t.me/mychannel`, handed it to getChatMember, and reported back that
     * the bot was not a member of a channel whose name the seller had got right.
     *
     * Only a public username can be force-joined: a private invite (`t.me/+AbC…`, `/joinchat/…`)
     * carries an invite hash rather than a name, and getChatMember cannot read membership from one.
     * Those come back null so the seller is told, rather than being saved as a check that silently
     * passes everybody — see the note at the top of this class on why verification fails open.
     */
    private static function handle(string $value): ?string
    {
        $value = trim(Num::normalize($value));

        // Strip a link down to its username: t.me/mychannel, with or without a scheme. An invite —
        // `/+hash` or `/joinchat/hash` — is refused here rather than read as a name, or
        // «t.me/joinchat/xyz» would be stored as the channel «@joinchat».
        if (preg_match('#^(?:https?://)?(?:t\.me|telegram\.me)/#i', $value)) {
            if (! preg_match('#^(?:https?://)?(?:t\.me|telegram\.me)/(?:s/)?([^/?\s+]+)/?(?:\?|$)#i', $value, $m)
                || strcasecmp($m[1], 'joinchat') === 0) {
                return null;
            }
            $value = $m[1];
        }

        $handle = ltrim($value, '@');

        // Telegram's own rule for a public username: 5–32 of [A-Za-z0-9_], not starting with a digit.
        return preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/', $handle) === 1 ? '@'.$handle : null;
    }

    /**
     * Why this channel cannot be used for force-join, or null if it is usable.
     * The bot must be an administrator there — otherwise getChatMember() cannot report whether a
     * customer has joined, and the whole check degrades to "let everyone through".
     */
    private function membershipError(BotContext $context, int|string $channel): ?string
    {
        try {
            $member = $context->bot->getChatMember(chat_id: $channel, user_id: (int) $context->bot->getMe()->id);
        } catch (Throwable $e) {
            report($e);

            return "❌ کانال {$channel} پیدا نشد یا ربات عضو آن نیست.\n"
                .'ابتدا ربات را به کانال اضافه و ادمین کنید، سپس دوباره ارسال کنید:';
        }

        $status = (string) ($member->status->value ?? $member->status);
        if (! in_array($status, ['administrator', 'creator'], true)) {
            return "❌ ربات در کانال {$channel} ادمین نیست.\n"
                .'بدون دسترسی ادمین، عضویت کاربران قابل بررسی نیست. ربات را ادمین کنید و دوباره ارسال کنید:';
        }

        return null;
    }

    /**
     * Confirm before removing a force-join channel.
     *
     * Removing one silently changes who can use the shop at all, and nothing afterwards announces that
     * the requirement is gone — so a mis-tap here is a change nobody notices until it matters.
     */
    public function confirmDelete(BotContext $context, int $idx): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $channels = $context->tenant->branding['channels'] ?? [];
        if (! isset($channels[$idx])) {
            $context->bot->answerCallbackQuery(text: 'این کانال پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
            $this->index($context);

            return;
        }
        $name = is_array($channels[$idx]) ? ($channels[$idx]['username'] ?? '') : (string) $channels[$idx];

        $context->bot->editMessageText(
            text: "⚠️ حذف کانال «{$name}»\n\nبعد از حذف، عضویت در این کانال برای استفاده از ربات لازم نخواهد بود. مطمئنید؟",
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "chdel:{$idx}"))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:channels')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $idx): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $branding = $context->tenant->branding ?? [];
        $channels = $branding['channels'] ?? [];
        if (isset($channels[$idx])) {
            unset($channels[$idx]);
            $branding['channels'] = array_values($channels);
            $context->tenant->update(['branding' => $branding]);
            $context->tenant->refresh();
        }
        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $this->index($context);
    }
}
