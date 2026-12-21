<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\BotText;
use App\Support\Num;
use App\Support\Ui;
use App\Support\WelcomePhoto;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Every sentence the bot says, editable by the shop that says it.
 *
 * A white-label bot whose wording cannot be changed is somebody else's bot with your logo on it. The
 * screens here let a seller rewrite the welcome, the invoice, the expiry warning — anything a
 * customer reads — without touching the code that sends it.
 *
 * ── An override, never a replacement ────────────────────────────────────────────────────────
 *
 * Each text has a DEFAULT that stays in the codebase and an optional override stored on the tenant.
 * The list marks which is which and «reset» removes the override rather than writing the default back
 * into it, which is what lets a shipped wording improve for every shop that never customised it —
 * and lets a seller who made a mess get out of it without knowing what the original said.
 */
class BotTextScreen extends BotScreen
{
    /** @return array{0:string,1:string}|null [label, default] for a scoped text key. */
    private function meta(string $scope, string $key): ?array
    {
        $reg = $scope === 'mini' ? BotText::MINIAPP : BotText::BOT;

        return $reg[$key] ?? null;
    }

    public function current(BotContext $context, string $scope, string $key): string
    {
        $bucket = $scope === 'mini' ? 'miniapp_texts' : 'texts';
        $over = $context->tenant->branding[$bucket][$key] ?? null;
        if (is_string($over) && $over !== '') {
            return $over;
        }
        if ($scope === 'bot' && $key === 'welcome' && trim((string) ($context->tenant->branding['welcome_text'] ?? '')) !== '') {
            return (string) $context->tenant->branding['welcome_text'];
        }

        return $this->meta($scope, $key)[1] ?? '';
    }

    /** Delegates: BotText owns where an override is stored, including the legacy welcome key. */
    public function isOverridden(BotContext $context, string $scope, string $key): bool
    {
        return BotText::isOverridden($context->tenant, $key, $scope);
    }

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $kb = InlineKeyboardMarkup::make();
        foreach (BotText::BOT as $key => [$label]) {
            $mark = $this->isOverridden($context, 'bot', $key) ? '✏️ ' : '';
            $kb->addRow(InlineKeyboardButton::make("{$mark}🤖 ".BotText::title($label), callback_data: "txtedit:bot:{$key}"));
        }
        foreach (BotText::MINIAPP as $key => [$label]) {
            $mark = $this->isOverridden($context, 'mini', $key) ? '✏️ ' : '';
            $kb->addRow(InlineKeyboardButton::make("{$mark}📱 ".BotText::title($label), callback_data: "txtedit:mini:{$key}"));
        }
        // The picture the welcome is sent under. Beside the texts because it IS the welcome: the
        // caption is the «متن خوش‌آمد» row above, and a seller looking for one looks here for both.
        $kb->addRow(InlineKeyboardButton::make(
            (WelcomePhoto::of($context->tenant) !== null ? '✏️ ' : '').'🖼 عکس خوش‌آمد منوی اصلی',
            callback_data: 'welcomeimg',
        ));
        // The words on the BUTTONS, beside the words in the messages. A seller changing what their
        // shop says looks for both in one place — and only one of the two used to be here.
        $kb->addRow(InlineKeyboardButton::make('🔤 نام دکمه‌های منوی مشتری', callback_data: 'admin:menunames'));
        $kb->addRow(InlineKeyboardButton::make('✨ ایموجی پریمیوم', callback_data: 'admin:emoji'));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:config'));

        $context->bot->editMessageText(
            text: "📝 متن‌های ربات و مینی‌اپ\n━━━━━━━━━━━━━━\n"
                ."هر متن را برای ویرایش انتخاب کنید («✏️» یعنی سفارشی‌شده).\n\n"
                ."🔤 نام دکمه‌هایی که مشتری در منو می‌بیند را هم می‌توانید از «نام دکمه‌های منوی مشتری» عوض کنید.\n\n"
                .'✨ ایموجی پریمیوم را کافی است همان‌جا داخل متن بفرستید؛ همان که می‌نویسید ذخیره می‌شود. '
                .'(اگر ایموجی را با نام کوتاه در «ایموجی پریمیوم» ثبت کرده‌اید، «:نام:» هم کار می‌کند.)',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function detail(BotContext $context, string $scope, string $key): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $meta = $this->meta($scope, $key);
        if (! $meta) {
            $context->bot->answerCallbackQuery(text: 'این متن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $over = $this->isOverridden($context, $scope, $key);
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✏️ ویرایش', callback_data: "txtset:{$scope}:{$key}"));
        if ($over) {
            $kb->addRow(InlineKeyboardButton::make('♻️ بازگردانی به پیش‌فرض', callback_data: "txtdef:{$scope}:{$key}"));
        }
        if ($scope === 'bot' && $key === 'welcome') {
            $kb->addRow(InlineKeyboardButton::make(
                WelcomePhoto::of($context->tenant) !== null ? '🖼 عکس خوش‌آمد (تنظیم‌شده)' : '🖼 افزودن عکس به خوش‌آمد',
                callback_data: 'welcomeimg',
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:texts'));

        $context->bot->editMessageText(
            text: '📝 '.BotText::title($meta[0])."\n━━━━━━━━━━━━━━\n"
                .(($hint = BotText::hint($meta[0])) !== null ? "🧩 {$hint}\n\n" : '')
                .'مقدار فعلی '.($over ? '(سفارشی)' : '(پیش‌فرض)').":\n\n".$this->current($context, $scope, $key),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function askValue(BotContext $context, string $scope, string $key): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $meta = $this->meta($scope, $key);
        if (! $meta) {
            $context->bot->answerCallbackQuery(text: 'این متن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['awaiting' => "txtset:{$scope}:{$key}"])]);
        // The way back to the default is a button, not a «-» to be typed: a seller does not guess
        // that a dash means «reset», and typing one by accident used to be the only other way.
        $kb = InlineKeyboardMarkup::make();
        if ($this->isOverridden($context, $scope, $key)) {
            $kb->addRow(InlineKeyboardButton::make('♻️ بازگردانی به پیش‌فرض', callback_data: "txtdef:{$scope}:{$key}"));
        }
        $kb->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'));
        $hint = BotText::hint($meta[0]);
        $context->bot->editMessageText(
            text: '✏️ «'.BotText::title($meta[0])."»\nمتن جدید را بفرستید."
                .($hint !== null ? "\n\n🧩 {$hint}" : ''),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveValue(BotContext $context, BotUser $admin, string $payload, string $text): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        [$scope, $key] = array_pad(explode(':', $payload, 2), 2, null);
        if (! $scope || ! $key || ! $this->meta($scope, $key)) {
            return;
        }
        // Blank is not an override, it is a broken text. BotText::isOverridden() TRIMS before it
        // decides, while BotText::get() does not — so a value of «   » made the list and the detail
        // screen both report «(پیش‌فرض)» and drop the ♻️ button, while every send of that text went
        // out empty. Refused where it is typed; «-» is the way to reset.
        if (trim($text) === '') {
            $this->reask($context, $admin, "txtset:{$scope}:{$key}", '❌ متن خالی است. متن جدید را بفرستید:');

            return;
        }

        $bucket = $scope === 'mini' ? 'miniapp_texts' : 'texts';
        $branding = $context->tenant->branding ?? [];
        $texts = $branding[$bucket] ?? [];
        if (trim($text) === '-') {
            unset($texts[$key]);
            // Also clear the legacy welcome_text so a reset truly restores the default.
            if ($scope === 'bot' && $key === 'welcome') {
                $branding['welcome_text'] = '';
            }
        } else {
            $texts[$key] = $text; // raw — may contain newlines / <tg-emoji> tags
        }
        $branding[$bucket] = $texts;
        $context->tenant->update(['branding' => $branding]);
        $context->tenant->refresh();

        // Read back and shown, not merely acknowledged. «✅ ذخیره شد» is an assertion the seller has
        // to take on trust — and the one thing they most want to check is exactly what this used to
        // hide: whether the premium emoji they typed survived. No parse_mode, so the outgoing
        // normalizer escapes the seller's own wording and renders only the emoji tags in it.
        $saved = $this->current($context, $scope, $key);

        $context->bot->sendMessage(
            text: "✅ ذخیره شد.\n".Ui::RULE."\n".$saved,
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✏️ ویرایش دوباره', callback_data: "txtset:{$scope}:{$key}"))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:texts')),
        );
    }

    public function reset(BotContext $context, string $scope, string $key): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        if (! $this->meta($scope, $key)) {
            $context->bot->answerCallbackQuery(text: 'این متن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        // Reachable from the edit prompt too, where a text step is armed: a reset ends it, or the
        // next thing the admin types would be saved as the text they just reset.
        $admin = $context->user();
        if (($admin->meta['awaiting'] ?? null) === "txtset:{$scope}:{$key}") {
            $this->wizard->disarm($admin);
        }
        $bucket = $scope === 'mini' ? 'miniapp_texts' : 'texts';
        $branding = $context->tenant->branding ?? [];
        unset($branding[$bucket][$key]);
        if ($scope === 'bot' && $key === 'welcome') {
            $branding['welcome_text'] = '';
        }
        $context->tenant->update(['branding' => $branding]);
        $context->tenant->refresh();
        $context->bot->answerCallbackQuery(text: 'به پیش‌فرض بازگشت ✅');
        $this->detail($context, $scope, $key);
    }

    // ── The welcome's picture ───────────────────────────────────────────────────────────────

    /**
     * «🖼 عکس خوش‌آمد» — set, replace, preview or remove the photo the main menu is sent under.
     *
     * Its own screen rather than a text step, for the reason ReferralAdminScreen::banner() gives: a
     * photo that nothing is waiting for is a card-to-card receipt as far as the bot is concerned, so
     * the upload is armed here and caught by the middleware before the receipt queue sees it.
     */
    public function welcomePhoto(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $photo = WelcomePhoto::of($context->tenant);
        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            $photo !== null ? '🖼 تغییر عکس' : '🖼 افزودن عکس',
            callback_data: 'welcomeimgset',
            style: Ui::PRIMARY,
        ));
        if ($photo !== null) {
            $kb->addRow(
                InlineKeyboardButton::make('👁 پیش‌نمایش', callback_data: 'welcomeimgview'),
                InlineKeyboardButton::make('🗑 حذف عکس', callback_data: 'welcomeimgclear', style: Ui::DESTRUCTIVE),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('📝 ویرایش متن خوش‌آمد', callback_data: 'txtedit:bot:welcome'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:texts'));

        $context->bot->editMessageText(
            text: Ui::screen('🖼 عکس خوش‌آمد منوی اصلی',
                'با /start و «منوی اصلی»، منو زیر این عکس ارسال می‌شود و متن خوش‌آمد توضیح عکس است.',
                '',
                Ui::field('🖼', 'عکس', $photo !== null ? '✅ دارد' : '— (ندارد؛ منو فقط متنی است)'),
                '',
                'ℹ️ اگر متن خوش‌آمد از '.Num::persian((string) WelcomePhoto::CAPTION_LIMIT).' نویسه بلندتر باشد، '
                    .'عکس جدا ارسال می‌شود و متن با دکمه‌ها در پیام بعدی می‌آید.',
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** Ask for the picture. Answered by a PHOTO, which BotHandlers' middleware catches. */
    public function askWelcomePhoto(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $this->wizard->arm($context->user(), 'welcomeimg');
        $context->bot->editMessageText(
            text: "🖼 عکس خوش‌آمد\n".Ui::RULE."\n"
                ."عکس را همین‌جا بفرستید (به‌صورت عکس، نه فایل).\n"
                .'اگر عکسی از قبل تنظیم شده باشد، با این عکس جایگزین می‌شود.',
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The step wants a photo and got words. Said, and left armed — a sentence is not a picture, and
     * treating it as «cancel» would lose the admin's place for the sake of a slip.
     */
    public function welcomePhotoText(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, 'settings')) {
            return;
        }

        $this->reask($context, $admin, 'welcomeimg', '❌ این مرحله عکس می‌خواهد. عکس را بفرستید (نه متن و نه فایل)، یا «❌ لغو» را بزنید.');
    }

    /** The photo arrived. Kept as the file_id Telegram gave us — the largest size of the upload. */
    public function saveWelcomePhoto(BotContext $context, BotUser $admin, string $fileId): void
    {
        if (! $this->answeredByOwner($context, $admin, 'settings')) {
            return;
        }

        $this->wizard->disarm($admin);
        WelcomePhoto::put($context->tenant, $fileId);

        $context->bot->sendMessage(
            text: '✅ عکس خوش‌آمد ذخیره شد. از این پس منوی اصلی زیر این عکس نمایش داده می‌شود.',
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('👁 پیش‌نمایش', callback_data: 'welcomeimgview'))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'welcomeimg')),
        );
    }

    /**
     * The welcome exactly as a customer receives it — the photo and the caption, as a new message.
     *
     * Without the customer's menu under it: those are buttons the admin would tap by mistake, and
     * what they came to check is the picture and the words.
     */
    public function previewWelcomePhoto(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $photo = WelcomePhoto::of($context->tenant);
        if ($photo === null) {
            $context->bot->answerCallbackQuery(text: 'عکسی تنظیم نشده است.', show_alert: true);

            return;
        }

        $user = $context->user();
        $name = trim((string) $user->first_name) ?: 'کاربر';
        $text = BotText::get($context->tenant, 'welcome', [
            'name' => $context->tenant->brandName(),
            'user' => $name,
            'username' => trim((string) $user->username) !== '' ? '@'.$user->username : $name,
        ]);
        $back = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'welcomeimg'));

        try {
            if (WelcomePhoto::fitsCaption($text)) {
                $context->bot->sendPhoto(photo: $photo, caption: $text, reply_markup: $back);
            } else {
                $context->bot->sendPhoto(photo: $photo);
                $context->bot->sendMessage(text: $text, reply_markup: $back);
            }
        } catch (Throwable $e) {
            // A file_id Telegram no longer knows. Said here, where the admin can replace it, rather
            // than found by a customer — the menu itself falls back to text on its own.
            report($e);
            $context->bot->answerCallbackQuery(text: 'ارسال این عکس ممکن نشد؛ لطفاً عکس را دوباره بفرستید.', show_alert: true);

            return;
        }
        $context->bot->answerCallbackQuery();
    }

    public function deleteWelcomePhoto(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        WelcomePhoto::put($context->tenant, null);
        $context->tenant->refresh();
        $context->bot->answerCallbackQuery(text: 'عکس خوش‌آمد حذف شد 🗑');
        $this->welcomePhoto($context);
    }
}
