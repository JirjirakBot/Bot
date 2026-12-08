<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\CustomMenuButtons;
use App\Support\Num;
use App\Support\PremiumEmoji;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «دکمه‌های دلخواه» — the buttons a shop invents for its own main menu.
 *
 * The eleven built-in buttons each open a screen this bot knows how to draw. These do not: a shop
 * wants «کانال ما» pointing at its channel, or «قوانین» printing a paragraph it wrote, and neither
 * has anything to do with selling. Before this, the only menu a seller could arrange was the one the
 * bot shipped with.
 *
 * A list with a ➕ and a per-item 🗑, and a step-by-step wizard behind the ➕ — three questions, each
 * cancelable, never «label|kind|value» on one line. Placement is not asked at all: a new button lands
 * at the end of the menu and is then dragged wherever the seller wants it, in the layout editor that
 * already exists for exactly that.
 */
class CustomButtonScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $buttons = CustomMenuButtons::of($context->tenant);
        $kb = InlineKeyboardMarkup::make();

        foreach ($buttons as $id => $b) {
            $kb->addRow(
                InlineKeyboardButton::make(
                    ($b['kind'] === 'url' ? '🔗 ' : '💬 ').$b['label'],
                    callback_data: "cbtnedit:{$id}",
                ),
                InlineKeyboardButton::make('🗑', callback_data: "cbtndelask:{$id}", style: Ui::DESTRUCTIVE),
            );
        }

        if (! CustomMenuButtons::full($context->tenant)) {
            $kb->addRow(InlineKeyboardButton::make('➕ افزودن دکمه دلخواه', callback_data: 'cbtnadd', style: Ui::PRIMARY));
        }
        // One row, not two: this screen used to offer «🎨 جای دکمه‌ها در منو» and «🔙 چیدمان منوی
        // کاربر» one above the other, both pointing at the same screen under two different names.
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menulayout'));

        $lines = [
            'دکمه‌هایی که خودتان می‌سازید، در منوی مشتری کنار بقیهٔ دکمه‌ها نمایش داده می‌شوند.',
            '',
            '🔗 <b>لینک</b>: با زدنش لینک شما باز می‌شود (کانال، سایت، آموزش).',
            '💬 <b>متن</b>: با زدنش متنی که نوشته‌اید برای مشتری فرستاده می‌شود (قوانین، راهنما).',
            '',
            Ui::field('🔢', 'ساخته‌شده', Num::persian((string) count($buttons)).' از '.Num::persian((string) CustomMenuButtons::MAX)),
        ];

        if ($buttons === []) {
            $lines[] = '';
            $lines[] = 'هنوز دکمه‌ای نساخته‌اید.';
        } else {
            $lines[] = '';
            $lines[] = 'جای هر دکمه، رنگ و روشن/خاموش بودنش را از «چیدمان منوی کاربر» تعیین کنید — '
                .'دکمه‌های دلخواه هم مثل بقیه جابه‌جا می‌شوند.';
        }

        $context->bot->editMessageText(
            text: Ui::screen('🧩 دکمه‌های دلخواه منو', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    // ── adding one: label → kind → value ────────────────────────────────

    public function create(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (CustomMenuButtons::full($context->tenant)) {
            $context->bot->answerCallbackQuery(
                text: 'بیش از '.CustomMenuButtons::MAX.' دکمه دلخواه نمی‌شود ساخت.',
                show_alert: true,
            );

            return;
        }

        $this->ask(
            $context,
            $context->user(),
            'cbtnlabel',
            Ui::screen(
                '🧩 افزودن دکمه دلخواه',
                'متن روی دکمه را بفرستید — همان چیزی که مشتری می‌بیند.',
                '',
                'مثلاً: 📣 کانال ما · 📜 قوانین · 🌐 سایت',
            ),
            step: 1,
            total: 3,
            edit: true,
            parseMode: 'HTML',
        );
    }

    public function saveLabel(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $label = CustomMenuButtons::cleanLabel($text);
        if ($label === null) {
            $this->reask($context, $admin, 'cbtnlabel', '❌ متن دکمه خالی است. یک عبارت کوتاه بفرستید:');

            return;
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], ['cbtn_wizard' => ['label' => $label]])]);

        $kb = InlineKeyboardMarkup::make();
        foreach (CustomMenuButtons::KINDS as $kind => $title) {
            $kb->addRow(InlineKeyboardButton::make($title, callback_data: "cbtnkind:{$kind}"));
        }
        $kb->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'));

        $context->bot->sendMessage(
            text: Ui::screen(
                '🧩 افزودن دکمه دلخواه (۲ از ۳)',
                Ui::field('🔤', 'متن دکمه', PremiumEmoji::escapeAround($label)),
                '',
                'با زدن این دکمه چه اتفاقی بیفتد؟',
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
    }

    public function pickKind(BotContext $context, string $kind): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! isset(CustomMenuButtons::KINDS[$kind])) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $admin = $context->user();
        $wizard = $admin->meta['cbtn_wizard'] ?? [];
        if (empty($wizard['label'])) {
            $context->bot->answerCallbackQuery(text: 'مرحله ناقص است؛ از ابتدا شروع کنید.', show_alert: true);
            $this->index($context);

            return;
        }

        $wizard['kind'] = $kind;
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['cbtn_wizard' => $wizard])]);

        $this->ask(
            $context,
            $admin->fresh() ?? $admin,
            'cbtnvalue',
            $kind === 'url'
                ? Ui::screen(
                    '🧩 افزودن دکمه دلخواه',
                    'آدرس کامل لینک را بفرستید.',
                    '',
                    'مثلاً: <code>https://t.me/mychannel</code>',
                    '',
                    'ℹ️ فقط http و https پذیرفته می‌شود.',
                )
                : Ui::screen(
                    '🧩 افزودن دکمه دلخواه',
                    'متنی که با زدن این دکمه برای مشتری فرستاده شود را بنویسید.',
                    '',
                    'می‌توانید چند خط بنویسید.',
                ),
            step: 3,
            total: 3,
            edit: true,
            parseMode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveValue(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $wizard = $admin->meta['cbtn_wizard'] ?? [];
        $label = (string) ($wizard['label'] ?? '');
        $kind = (string) ($wizard['kind'] ?? '');

        if ($label === '' || ! isset(CustomMenuButtons::KINDS[$kind])) {
            $context->bot->sendMessage(
                text: 'اطلاعات این دکمه کامل نیست، پس ذخیره نشد. از «➕ افزودن دکمه دلخواه» دوباره شروع کنید.',
                reply_markup: $this->backTo('admin:custombtns', '🧩 دکمه‌های دلخواه'),
            );

            return;
        }

        $value = $this->cleanValue($context, $admin, $kind, $text, 'cbtnvalue');
        if ($value === null) {
            return;
        }

        $id = CustomMenuButtons::add($context->tenant, $label, $kind, $value);

        $meta = $admin->meta ?? [];
        unset($meta['cbtn_wizard']);
        $admin->update(['meta' => $meta]);

        AuditLog::record($context->tenant->id, 'menu.custom_button_added', (int) $admin->telegram_id, $context->tenant, [
            'id' => $id, 'kind' => $kind, 'label' => $label,
        ]);

        $context->bot->sendMessage(
            text: Ui::screen(
                '✅ دکمه ساخته شد',
                Ui::field('🔤', 'متن دکمه', PremiumEmoji::escapeAround($label)),
                Ui::field('⚙️', 'نوع', CustomMenuButtons::KINDS[$kind]),
                '',
                'این دکمه به <b>آخر</b> منوی مشتری اضافه شد. برای جابه‌جایی و رنگ، «چیدمان منوی کاربر» را باز کنید.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('📐 چیدمان منوی کاربر', callback_data: 'admin:menulayout'))
                ->addRow(InlineKeyboardButton::make('🧩 دکمه‌های دلخواه', callback_data: 'admin:custombtns')),
            parse_mode: 'HTML',
        );
    }

    // ── editing one ─────────────────────────────────────────────────────

    public function edit(BotContext $context, string $id): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $button = CustomMenuButtons::find($context->tenant, $id);
        if (! $button) {
            $context->bot->answerCallbackQuery(text: 'این دکمه پیدا نشد.', show_alert: true);
            $this->index($context);

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen(
                '🧩 '.PremiumEmoji::escapeAround($button['label']),
                Ui::field('⚙️', 'نوع', CustomMenuButtons::KINDS[$button['kind']]),
                // A URL is shown as code — it is a string to be copied, and it can never hold emoji
                // markup. A MESSAGE is shown as the customer will receive it.
                //
                // «انصافا ربات منو باید لایف تایم کنی» — this line used to be `e(mb_substr(…))` for
                // both, and `e()` escapes the `<` of a `<tg-emoji …>` tag. The seller had typed the
                // premium emoji into their button's message, so what came back at them was
                // `<tg-emoji emoji-id="5260452209562776385">✅</tg-emoji>` printed out, once per line.
                // Escaping happens before the outgoing normalizer can render or strip anything, so it
                // is the one transform that turns a working tag into visible markup.
                $button['kind'] === 'url'
                    ? Ui::field('🔗', 'لینک', '<code>'.e(mb_substr($button['value'], 0, 300)).'</code>')
                    : Ui::field('💬', 'متن', PremiumEmoji::escapeAround(PremiumEmoji::truncate($button['value'], 300))),
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make('✏️ متن دکمه', callback_data: "cbtnfield:label:{$id}"),
                    InlineKeyboardButton::make($button['kind'] === 'url' ? '✏️ لینک' : '✏️ متن پیام', callback_data: "cbtnfield:value:{$id}"),
                )
                ->addRow(InlineKeyboardButton::make('🗑 حذف دکمه', callback_data: "cbtndelask:{$id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:custombtns')),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** «cbtnfield:label:c_1» — one field of one button. */
    public function askField(BotContext $context, string $field, string $id): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $button = CustomMenuButtons::find($context->tenant, $id);
        if (! $button || ! in_array($field, ['label', 'value'], true)) {
            $context->bot->answerCallbackQuery(text: 'این دکمه پیدا نشد.', show_alert: true);

            return;
        }

        $prompt = $field === 'label'
            ? 'متن جدید دکمه را بفرستید:'
            : ($button['kind'] === 'url' ? 'آدرس جدید (با http یا https) را بفرستید:' : 'متن جدیدی که برای مشتری فرستاده شود را بنویسید:');

        $this->ask($context, $context->user(), "cbtnset:{$field}:{$id}", Ui::screen('✏️ ویرایش دکمه', $prompt), edit: true);
    }

    /** The typed answer for one field. `$payload` is «label:c_1» / «value:c_1». */
    public function saveField(BotContext $context, BotUser $admin, string $payload, string $text): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        [$field, $id] = array_pad(explode(':', $payload, 2), 2, '');
        $button = CustomMenuButtons::find($context->tenant, $id);

        if (! $button || ! in_array($field, ['label', 'value'], true)) {
            $context->bot->sendMessage(text: 'این دکمه پیدا نشد.', reply_markup: $this->backTo('admin:custombtns', '🧩 دکمه‌های دلخواه'));

            return;
        }

        if ($field === 'label') {
            $label = CustomMenuButtons::cleanLabel($text);
            if ($label === null) {
                $this->reask($context, $admin, "cbtnset:label:{$id}", '❌ متن دکمه خالی است. دوباره بفرستید:');

                return;
            }
            CustomMenuButtons::update($context->tenant, $id, 'label', $label);
        } else {
            $value = $this->cleanValue($context, $admin, $button['kind'], $text, "cbtnset:value:{$id}");
            if ($value === null) {
                return;
            }
            CustomMenuButtons::update($context->tenant, $id, 'value', $value);
        }

        $context->bot->sendMessage(
            text: '✅ ذخیره شد.',
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🧩 دکمه‌های دلخواه', callback_data: 'admin:custombtns'),
            ),
        );
    }

    // ── deleting one ────────────────────────────────────────────────────

    public function confirmDelete(BotContext $context, string $id): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $button = CustomMenuButtons::find($context->tenant, $id);
        if (! $button) {
            $context->bot->answerCallbackQuery(text: 'این دکمه قبلاً حذف شده است.', show_alert: true);
            $this->index($context);

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen(
                '🗑 حذف دکمه',
                Ui::field('🔤', 'متن دکمه', PremiumEmoji::escapeAround($button['label'])),
                '',
                'این دکمه از منوی همهٔ مشتریان برداشته می‌شود.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "cbtndel:{$id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:custombtns')),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, string $id): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        CustomMenuButtons::remove($context->tenant, $id);
        AuditLog::record($context->tenant->id, 'menu.custom_button_deleted', (int) $context->bot->userId(), $context->tenant, ['id' => $id]);

        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $this->index($context);
    }

    /**
     * A value checked against its kind, or null after re-asking.
     *
     * The URL rule is the one worth being strict about: Telegram accepts `tg://` addresses, which
     * drive the customer's own app rather than opening a page, and a shop's menu is not the place for
     * one. See CustomMenuButtons::cleanUrl.
     */
    private function cleanValue(BotContext $context, BotUser $admin, string $kind, string $text, string $state): ?string
    {
        if ($kind === 'url') {
            $url = CustomMenuButtons::cleanUrl($text);
            if ($url === null) {
                $this->reask($context, $admin, $state, "❌ این آدرس معتبر نیست.\nبا http یا https بفرستید؛ مثلاً https://t.me/mychannel");

                return null;
            }

            return $url;
        }

        $value = trim($text);
        if ($value === '') {
            $this->reask($context, $admin, $state, '❌ متن خالی است. چیزی بنویسید:');

            return null;
        }

        // cleanText(), not mb_substr(): a tag is ~50 characters of markup standing for one glyph, so
        // a cut inside one stores half a tag. The rule lives beside the label's, in the class that
        // owns the storage — see CustomMenuButtons::cleanText().
        return CustomMenuButtons::cleanText($value);
    }
}
