<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Support\AdminNav;
use App\Support\BotMenuButton;
use App\Support\MainMenuLayout;
use App\Support\MenuLabels;
use App\Support\MenuShortcuts;
use App\Support\MiniApp;
use App\Support\Num;
use App\Support\PremiumEmoji;
use App\Support\ReplyMenu;
use App\Support\Switches;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\WebApp\WebAppInfo;

/**
 * Arranging the customer's main menu — which buttons, in what order, how wide, how loud.
 *
 * The only screen in the admin area that edits what CUSTOMERS see rather than what the shop does, and
 * the reason it exists is that the right menu differs by shop: one selling a single plan wants «buy»
 * enormous and alone, one with a support desk wants tickets above the fold.
 *
 * Every action is a nudge — move, widen, restyle, hide — with the menu redrawn after each. No form,
 * no save button. A layout editor where the result appears two screens later is one where people
 * stop after the first change, and «reset» exists because they will eventually want out.
 */
class MainMenuScreen extends BotScreen
{
    public function index(BotContext $context, bool $answer = true): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $layout = MainMenuLayout::forTenant($context->tenant);
        // Built-ins plus this shop's own, so a custom button reads as its label here too rather than
        // as «c_1» — which is what a raw BUTTONS lookup would have drawn.
        $labels = MainMenuLayout::buttonsFor($context->tenant);
        $kb = InlineKeyboardMarkup::make();
        foreach ($layout['rows'] as $row) {
            $buttons = array_map(
                fn (string $id): InlineKeyboardButton => InlineKeyboardButton::make(
                    (MainMenuLayout::isVisible($layout, $id) ? '🟢 ' : '🔴 ').($labels[$id] ?? $id),
                    callback_data: "mlbtn:{$id}",
                    style: MainMenuLayout::isVisible($layout, $id) ? MainMenuLayout::style($layout, $id) : 'danger',
                ),
                $row,
            );
            $kb->addRow(...$buttons);
        }
        // Two switches for one setting, and at most one of them is ever green. Not one button cycling
        // three states: a cycle makes some change take two taps — turning the full menu OFF would
        // pass through the compact bar first, pushing a keyboard to the seller that they never asked
        // for on the way to having none. Each switch here is exactly one tap to where it says.
        $mode = ReplyMenu::mode($context->tenant);
        $kb->addRow(InlineKeyboardButton::make(
            ($mode === ReplyMenu::MODE_FULL ? '🟢' : '🔴').' منوی دکمه‌ای پایین صفحه',
            callback_data: 'mlreply',
            style: $mode === ReplyMenu::MODE_FULL ? Ui::CONFIRM : null,
        ));
        $kb->addRow(InlineKeyboardButton::make(
            ($mode === ReplyMenu::MODE_COMPACT ? '🟢' : '🔴').' فقط «منوی اصلی» و «شروع مجدد» پایین صفحه',
            callback_data: 'mlreplycompact',
            style: $mode === ReplyMenu::MODE_COMPACT ? Ui::CONFIRM : null,
        ));
        // How «سرویس‌های من» lays out the customer's services: two to a row (green) or one (red).
        $kb->addRow(Switches::button($context->tenant, MyServicesScreen::TWO_PER_ROW, 'دکمه‌های «سرویس‌های من» دوتایی'));
        // The same layout, arranged by dragging, on a phone. A `web_app` button rather than a link:
        // Telegram opens it inside the chat with a signed initData, which is the mini-app's whole
        // authentication — a plain URL would open a page that cannot know who tapped it.
        //
        // It is offered even when the mini-app is switched OFF for customers (MiniApp::adminUrl does
        // not consult that switch), because arranging the customer menu is exactly what a shop with
        // no customer web app still needs to do.
        if ($editor = MiniApp::adminUrl($context->tenant)) {
            $kb->addRow(InlineKeyboardButton::make(
                '📐 چیدمان با کشیدن و رها کردن',
                web_app: new WebAppInfo($editor),
                style: Ui::CONFIRM,
            ));
        }
        // Naming and arranging are separate screens for the same reason: this one is a preview you
        // nudge, and typing a label into it would mean a keyboard that is half editor, half form.
        $kb->addRow(InlineKeyboardButton::make('🔤 نام دکمه‌ها', callback_data: 'admin:menunames'));
        // The shop's own buttons live behind their own screen: making one is three questions, and
        // arranging it is this screen — two different jobs that used to be one impossible one.
        $kb->addRow(InlineKeyboardButton::make('🧩 دکمه‌های دلخواه', callback_data: 'admin:custombtns'));
        $kb->addRow(InlineKeyboardButton::make('🔗 لینک‌های میان‌بر', callback_data: 'mlshortcuts'));
        $kb->addRow(InlineKeyboardButton::make('♻️ بازنشانی همه تنظیمات دکمه‌ها', callback_data: 'mlresetask', style: Ui::DESTRUCTIVE));
        $kb->addRow(AdminNav::botSettingsBack($context->tenant));

        $context->bot->editMessageText(
            text: "📐 چیدمان منوی کاربر\n━━━━━━━━━━━━━━\n"
                ."🟢 دکمه روشن است و 🔴 دکمه خاموش است. روی هر دکمه بزنید تا وضعیت، جایگاه، ردیف یا رنگ آن را تغییر دهید.\n\n"
                ."دکمه «مدیریت ربات» سیستمی است و برای جلوگیری از قطع دسترسی ادمین خاموش نمی‌شود.\n\n"
                ."🤝 «درخواست نمایندگی» فقط پیشنهاد عضویت به مشتری است؛ خاموش‌کردن آن پذیرش درخواست جدید را می‌بندد و دسترسی نماینده‌های فعلی را نمی‌گیرد.\n\n"
                .'⌨️ «منوی دکمه‌ای پایین صفحه» همین چیدمان را به‌شکل دکمه‌های ثابت زیر کادر پیام هم نشان می‌دهد. '
                .'«فقط منوی اصلی و شروع مجدد» به‌جایش فقط همین دو دکمه را می‌گذارد تا کاربر از هر صفحه‌ای با یک لمس '
                .'به اول برگردد و صفحهٔ چت شلوغ نشود. یکی از این دو روشن می‌ماند، نه هر دو. '
                ."در هر دو حالت کاربر دیگر لازم نیست /start بزند.\n\n"
                .(MiniApp::adminUrl($context->tenant)
                    ? '📐 برای جابه‌جایی راحت‌تر، «چیدمان با کشیدن و رها کردن» را بزنید؛ همان دکمه‌ها را روی گوشی '
                        .'با انگشت جابه‌جا می‌کنید (این صفحه حتی وقتی مینی‌اپ برای مشتریان خاموش است هم باز می‌شود).'
                    : '📐 برای چیدمان با کشیدن و رها کردن، ابتدا آدرس عمومی HTTPS ربات را تنظیم کنید.'),
            reply_markup: $kb,
        );
        if ($answer) {
            $context->bot->answerCallbackQuery();
        }
    }

    /**
     * «🔗 لینک‌های میان‌بر» — a `t.me/<bot>?start=menu_<id>` link for every button of the menu.
     *
     * For a channel bio, a pinned post, a story, an ad: one link that opens «🧾 سوابق خرید» or the
     * shop's own «کانال ما» directly instead of the front door. Each link is in <code> so a tap copies
     * it. The list is the menu itself, so its «add» is the menu's own: a new custom button appears
     * here with its link the moment it is made.
     */
    public function shortcuts(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $tenant = $context->tenant;
        $layout = MainMenuLayout::forTenant($tenant);
        $labels = MainMenuLayout::buttonsFor($tenant);
        $lines = [];
        foreach (MenuShortcuts::ids($tenant) as $id) {
            $link = MenuShortcuts::link($tenant, $id);
            if ($link === null) {
                continue;
            }
            $flag = MainMenuLayout::isVisible($layout, $id) ? '🟢' : '🔴';
            // A switched-on button can still be unreachable for a customer: a trial the shop does not
            // offer, a lottery not running, a mini app with no public address. Said here, because the
            // link would otherwise look broken to the seller who tested it.
            $note = MainMenuLayout::isVisible($layout, $id) && ! MenuShortcuts::reachable($tenant, null, $id)
                ? ' <i>(فعلاً در دسترس مشتری نیست)</i>'
                : '';
            // The label may hold a premium-emoji tag; this message is HTML, so everything but the
            // tag is escaped by hand.
            $lines[] = $flag.' '.PremiumEmoji::escapeAround((string) ($labels[$id] ?? $id)).$note
                ."\n<code>".PremiumEmoji::escape($link).'</code>';
        }

        $body = $lines === []
            ? '⚠️ نام کاربری ربات ثبت نشده است؛ بدون آن لینک ساخته نمی‌شود.'
            : implode("\n\n", $lines);

        $context->bot->editMessageText(
            text: "🔗 لینک‌های میان‌بر\n━━━━━━━━━━━━━━\n"
                ."هر لینک، مشتری را مستقیم به همان دکمهٔ منو می‌برد؛ برای بیو کانال، پست سنجاق‌شده یا تبلیغ. روی لینک بزنید تا کپی شود.\n"
                ."🔴 یعنی دکمه خاموش است و لینکش مشتری را به منوی اصلی می‌برد.\n\n"
                .$body,
            parse_mode: 'HTML',
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('➕ افزودن دکمهٔ دلخواه', callback_data: 'cbtnadd'))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menulayout')),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Show the same menu as fixed buttons under the message box, or stop showing it.
     *
     * A switch and nothing more: WHICH buttons and in what order is the layout above, and having a
     * second arrangement for the bottom menu would mean a seller keeping two menus in agreement by
     * hand. Existing customers are given (or relieved of) the keyboard the next time they open the
     * menu; see ReplyMenu for why it is not pushed to everybody at once.
     */
    public function toggleReplyMenu(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        // The full menu's own switch, exactly as it always behaved: on is the full menu, off is none.
        // From the compact bar it goes to the full menu — the seller tapped the full menu's switch.
        $mode = ReplyMenu::mode($context->tenant) === ReplyMenu::MODE_FULL
            ? ReplyMenu::MODE_OFF
            : ReplyMenu::MODE_FULL;
        $this->applyReplyMode($context, $mode);
    }

    /** «فقط منوی اصلی و شروع مجدد» — the compact bar's own switch. Off from compact; compact from anything else. */
    public function toggleCompactReplyMenu(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $mode = ReplyMenu::compact($context->tenant) ? ReplyMenu::MODE_OFF : ReplyMenu::MODE_COMPACT;
        $this->applyReplyMode($context, $mode);
    }

    private function applyReplyMode(BotContext $context, string $mode): void
    {
        ReplyMenu::setMode($context->tenant, $mode);
        AuditLog::record($context->tenant->id, 'menu.reply_keyboard_changed', (int) $context->bot->userId(), $context->tenant, [
            'enabled' => $mode !== ReplyMenu::MODE_OFF, 'mode' => $mode,
        ]);

        // Applied to the person who just flipped it, immediately. This screen is not the main menu,
        // so the keyboard used to arrive — or leave — only on their next `/start`: they tapped «off»,
        // watched the row of buttons stay exactly where it was, and reported a switch that does
        // nothing. Everyone else gets the change the next time they open the menu.
        app(HomeScreen::class)->syncReplyMenu($context);

        $context->bot->answerCallbackQuery(text: match ($mode) {
            ReplyMenu::MODE_FULL => 'منوی پایین: کامل ✅',
            ReplyMenu::MODE_COMPACT => 'منوی پایین: فقط منوی اصلی و شروع مجدد ✅',
            default => 'منوی پایین خاموش شد',
        });
        $this->index($context, answer: false);
    }

    public function button(BotContext $context, string $id, bool $answer = true): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! MainMenuLayout::allows($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است و دیگر کار نمی‌کند. از منو، صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }

        $layout = MainMenuLayout::forTenant($context->tenant);
        [$rowIndex, $columnIndex] = MainMenuLayout::position($layout, $id);
        $ownRow = count($layout['rows'][$rowIndex] ?? []) === 1;
        $styleKey = MainMenuLayout::styleKey($layout, $id);
        $styleLabel = MainMenuLayout::STYLE_LABELS[$styleKey];
        $visible = MainMenuLayout::isVisible($layout, $id);
        $custom = MainMenuLayout::isCustom($id);
        // buttonsFor(), not MenuLabels: it is the one lookup that also knows the shop's own buttons,
        // and a bare MenuLabels::label() falls back to the raw id — so this heading read «c_1».
        $title = MainMenuLayout::buttonsFor($context->tenant)[$id] ?? $id;

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                $visible ? '🟢 روشن — برای خاموش‌کردن بزنید' : '🔴 خاموش — برای روشن‌کردن بزنید',
                callback_data: "mltoggle:{$id}",
                style: $visible ? Ui::CONFIRM : Ui::DESTRUCTIVE,
            ))
            ->addRow(
                InlineKeyboardButton::make('⬆️ جایگاه قبلی', callback_data: "mlmove:{$id}:previous"),
                InlineKeyboardButton::make('⬇️ جایگاه بعدی', callback_data: "mlmove:{$id}:next"),
            )
            ->addRow(InlineKeyboardButton::make(
                $ownRow ? '↔️ قرار دادن کنار ردیف مجاور' : '↩️ انتقال به ردیف جدا',
                callback_data: "mlrow:{$id}",
            ))
            // The name, next to everything else about this button. The screen already let a seller
            // decide whether a customer sees it, where and in what colour — the one thing it did not
            // let them change was what it says.
            //
            // A shop's OWN button is renamed where it was made: its label is the button itself, not
            // an override of a shipped name, and MenuLabels refuses to store one for a `c_*` id. So
            // the row points at that button's own editor instead of at a wizard that would accept the
            // name and drop it.
            ->addRow($custom
                ? InlineKeyboardButton::make('✏️ ویرایش دکمه دلخواه', callback_data: "cbtnedit:{$id}")
                : InlineKeyboardButton::make('✏️ تغییر نام دکمه', callback_data: "mlname:{$id}"));

        foreach (array_chunk(MainMenuLayout::STYLE_LABELS, 2, true) as $styles) {
            $styleButtons = [];
            foreach ($styles as $key => $label) {
                $styleButtons[] = InlineKeyboardButton::make(
                    ($key === $styleKey ? '✓ ' : '').$label,
                    callback_data: "mlstyle:{$id}:{$key}",
                    style: $key === 'default' ? null : $key,
                );
            }
            $kb->addRow(...$styleButtons);
        }

        // The shelf's OTHER door: whether «خرید سرویس» keeps listing it too. Only meaningful while this
        // shortcut shows — with it off the shelf stays in «خرید سرویس» whatever this says
        // (MainMenuLayout::storeInBuy), and the line under the screen says so.
        // The mini-app itself is a separate decision from its menu button (which ships off, the chat's
        // own menu button already opens the app): this is the switch that gives customers the app.
        if ($id === 'miniapp') {
            $open = ! MiniApp::closed($context->tenant);
            $kb->addRow(Switches::flag($open, 'مینی‌اپ برای مشتری‌ها', 'mlapp'));
        }
        if ($id === 'store') {
            // The products themselves are not set here, and a seller who came looking for «can my
            // customer buy it?» on this screen needs the door to where that IS set.
            $kb->addRow(InlineKeyboardButton::make('🛍 سرویس‌های آماده', callback_data: 'admin:manual'));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menulayout'));

        // A button that is «روشن» here and still invisible to every customer reads as a broken
        // switch, so say why: the reseller programme is a tier feature, and on a plan without it a
        // request could be filed but never approved.
        $note = match (true) {
            $id === 'miniapp' => "\n🚀 این دکمه فقط یک میان‌بر است؛ دکمهٔ منوی کنار کادر پیام ربات هم مینی‌اپ را باز می‌کند. با «مینی‌اپ برای مشتری‌ها» کل مینی‌اپ را برای مشتری‌ها باز یا بسته می‌کنید.\n",
            // The shortcut is the one button that hides itself for want of stock, and the one a seller
            // will wonder about first: «I turned it on and it is not there».
            $id === 'store' => "\n🛍 این دکمه مشتری را مستقیم به محصولات سرویس‌های آماده می‌برد. فقط وقتی دیده می‌شود که دست‌کم یک محصول قابل‌فروش داشته باشید و فروش روشن باشد.\n"
                ."ℹ️ اینجا فقط خودِ دکمهٔ منو تنظیم می‌شود. محصولات، موجودی و نحوهٔ تحویل‌شان در «🛍 سرویس‌های آماده» (پایین همین صفحه) است؛ نمایش آن‌ها داخل «خرید سرویس» هم از «⚙️ تنظیمات» همان‌جا.\n"
                .(Switches::enabled($context->tenant, MainMenuLayout::STORE_IN_BUY)
                    ? "🛒 همین محصولات داخل «خرید سرویس» هم نمایش داده می‌شوند.\n"
                    : ($visible
                        ? "🛒 داخل «خرید سرویس» نمایش داده نمی‌شوند؛ فقط از همین دکمه.\n"
                        : "🛒 چون این دکمه خاموش است، محصولات فعلاً داخل «خرید سرویس» نمایش داده می‌شوند تا از دسترس خارج نشوند.\n")),
            // What a custom button DOES is not visible from here, and it is the thing a seller most
            // often opened this screen to check.
            $custom => "\n🧩 این یکی از دکمه‌های دلخواه خودتان است؛ متن و کارکردش را از «ویرایش دکمه دلخواه» عوض کنید.\n",
            default => '',
        };

        $context->bot->editMessageText(
            text: "✏️ تنظیم دکمه\n━━━━━━━━━━━━━━\n"
                // This shop's name for it, stripped of any premium-emoji markup — the raw tag would
                // print as angle brackets in a message this screen sends as plain text.
                .PremiumEmoji::strip($title)
                .(! $custom && MenuLabels::isRenamed($context->tenant, $id) ? ' (نام سفارشی)' : '')."\n"
                .'🔌 وضعیت: '.($visible ? 'روشن' : 'خاموش')."\n"
                .'📍 ردیف '.Num::persian(((int) $rowIndex) + 1).'، جایگاه '.Num::persian(((int) $columnIndex) + 1)."\n"
                ."🎨 رنگ فعلی: {$styleLabel}\n"
                .(($link = MenuShortcuts::link($context->tenant, $id)) !== null ? "🔗 لینک میان‌بر: {$link}\n" : '')
                .$note."\n"
                .'«جایگاه قبلی/بعدی» ترتیب را عوض می‌کند و گزینه ردیف، دکمه را جدا یا کنار دکمه‌های مجاور قرار می‌دهد.',
            reply_markup: $kb,
        );
        if ($answer) {
            $context->bot->answerCallbackQuery();
        }
    }

    public function move(BotContext $context, string $id, string $direction): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! MainMenuLayout::allows($context->tenant, $id) || ! in_array($direction, ['previous', 'next'], true)) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است و دیگر کار نمی‌کند. از منو، صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }

        $layout = MainMenuLayout::forTenant($context->tenant);
        $updated = MainMenuLayout::move($layout, $id, $direction);
        if ($updated === $layout) {
            $context->bot->answerCallbackQuery(text: $direction === 'previous' ? 'این دکمه در ابتدای منو است.' : 'این دکمه در انتهای منو است.', show_alert: true);

            return;
        }

        MainMenuLayout::save($context->tenant, $updated);
        AuditLog::record($context->tenant->id, 'menu.button.moved', (int) $context->bot->userId(), $context->tenant, ['button' => $id, 'direction' => $direction]);
        $context->bot->answerCallbackQuery(text: 'جایگاه تغییر کرد ✅');
        $this->button($context, $id, answer: false);
    }

    public function toggleRow(BotContext $context, string $id): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! MainMenuLayout::allows($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است و دیگر کار نمی‌کند. از منو، صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }

        $layout = MainMenuLayout::forTenant($context->tenant);
        $updated = MainMenuLayout::toggleOwnRow($layout, $id);
        if ($updated === $layout) {
            $context->bot->answerCallbackQuery(text: 'ردیف مجاور ظرفیت ندارد.', show_alert: true);

            return;
        }

        MainMenuLayout::save($context->tenant, $updated);
        AuditLog::record($context->tenant->id, 'menu.button.row_changed', (int) $context->bot->userId(), $context->tenant, ['button' => $id]);
        $context->bot->answerCallbackQuery(text: 'ردیف دکمه تغییر کرد ✅');
        $this->button($context, $id, answer: false);
    }

    public function setStyle(BotContext $context, string $id, string $style): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! MainMenuLayout::allows($context->tenant, $id) || ! isset(MainMenuLayout::STYLE_LABELS[$style])) {
            $context->bot->answerCallbackQuery(text: 'رنگ نامعتبر است.', show_alert: true);

            return;
        }

        $layout = MainMenuLayout::forTenant($context->tenant);
        $updated = MainMenuLayout::withStyle($layout, $id, $style);
        MainMenuLayout::save($context->tenant, $updated);
        AuditLog::record($context->tenant->id, 'menu.button.style_changed', (int) $context->bot->userId(), $context->tenant, ['button' => $id, 'style' => $style]);
        $context->bot->answerCallbackQuery(text: 'رنگ دکمه ذخیره شد ✅');
        $this->button($context, $id, answer: false);
    }

    public function toggleVisible(BotContext $context, string $id): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! MainMenuLayout::allows($context->tenant, $id)) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است و دیگر کار نمی‌کند. از منو، صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }

        $visible = $this->flipVisibility($context, $id);
        $context->bot->answerCallbackQuery(text: $visible ? 'دکمه روشن شد ✅' : 'دکمه خاموش شد ✅');
        $this->button($context, $id, answer: false);
    }

    /**
     * Show or hide one menu button, with everything that has to happen alongside — and nothing drawn.
     *
     * Separate from toggleVisible() so «🎛 مدیریت قابلیت‌ها» flips the SAME state this screen does:
     * «🚀 مینی‌اپ» and «🤝 درخواست نمایندگی» are features whose on/off is their menu button, and a
     * second copy of these lines would be how one of them forgets the bot's own menu button again.
     * The caller has already checked the admin and that `$id` is one of this shop's buttons.
     */
    public function flipVisibility(BotContext $context, string $id): bool
    {
        $layout = MainMenuLayout::toggleVisible(MainMenuLayout::forTenant($context->tenant), $id);
        MainMenuLayout::save($context->tenant, $layout);
        $visible = MainMenuLayout::isVisible($layout, $id);
        AuditLog::record($context->tenant->id, 'menu.button.visibility_changed', (int) $context->bot->userId(), $context->tenant, ['button' => $id, 'visible' => $visible]);

        // «مینی‌اپ» is the one button that also lives OUTSIDE the menu — as the bot's menu button beside
        // the message box — and that copy is what every customer sees whether or not they open the
        // menu. Switching the button off has to take it down too, or the shop has opted out of a page
        // its own bot still advertises.
        if ($id === 'miniapp') {
            // Showing the button is a statement that the shop offers the app.
            if ($visible && MiniApp::closed($context->tenant)) {
                MiniApp::setClosed($context->tenant, false);
            }
            BotMenuButton::applyFor($context->tenant->fresh() ?? $context->tenant);
        }

        return $visible;
    }

    /** «مینی‌اپ برای مشتری‌ها» — opens or closes the app itself, apart from its menu button. */
    public function toggleApp(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        $close = ! MiniApp::closed($context->tenant);
        MiniApp::setClosed($context->tenant, $close);
        AuditLog::record($context->tenant->id, 'menu.miniapp.switched', (int) $context->bot->userId(), $context->tenant, ['open' => ! $close]);
        BotMenuButton::applyFor($context->tenant->fresh() ?? $context->tenant);
        $context->bot->answerCallbackQuery(text: $close ? 'مینی‌اپ برای مشتری‌ها بسته شد ✅' : 'مینی‌اپ برای مشتری‌ها باز شد ✅');
        $this->button($context, 'miniapp', answer: false);
    }

    public function confirmReset(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ بله، بازنشانی شود', callback_data: 'mlresetok', style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menulayout'));
        $context->bot->editMessageText(
            text: "♻️ بازنشانی منوی کاربر\n━━━━━━━━━━━━━━\nوضعیت روشن/خاموش، ترتیب، ردیف‌بندی و رنگ همه دکمه‌ها به حالت پیش‌فرض برگردد؟",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function reset(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        MainMenuLayout::save($context->tenant, MainMenuLayout::defaults());
        AuditLog::record($context->tenant->id, 'menu.layout.reset', (int) $context->bot->userId(), $context->tenant);
        $context->bot->answerCallbackQuery(text: 'همه تنظیمات دکمه‌ها بازنشانی شد ✅');
        $this->index($context, answer: false);
    }
}
