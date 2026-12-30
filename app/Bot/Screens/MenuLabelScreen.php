<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\MainMenuLayout;
use App\Support\MenuLabels;
use App\Support\PremiumEmoji;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🔤 نام دکمه‌های منو» — what the shop's own buttons are called.
 *
 * The wording of every SENTENCE the bot says has been editable for a while (BotTextScreen). The
 * wording on the buttons was not: eleven labels compiled into the application, identical in every
 * shop using it, in a bot sold as white-label. So this sits beside the texts — a seller looking for
 * «متن دکمه» looks where they changed the other words — and lists the same buttons the layout editor
 * arranges, each openable for a new name.
 *
 * ── Reset removes, it does not overwrite ────────────────────────────────────────────────────
 *
 * «-» deletes the override rather than writing today's default into it, exactly like the bot texts:
 * a shipped label that improves later then reaches every shop that never renamed that button, and a
 * seller who made a mess of one has a way out without knowing what the original said.
 *
 * ── Premium emoji: typed, not looked up ────────────────────────────────────────────────────
 *
 * Sending «🛍 فروشگاه» with a premium 🛍 stores that emoji, because TextRouter re-attaches the
 * `custom_emoji` entity Telegram sends beside the text (MessageHtml::withPremiumEmoji). No library
 * entry to create first, no `:name:` shortcode to remember, and nothing for the seller to find a
 * substitute for — which is the whole complaint this answers. On the button it lands as Telegram's
 * per-button icon; see PremiumEmoji for why a label cannot carry the markup itself.
 */
class MenuLabelScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }

        $kb = new InlineKeyboardMarkup;
        $renamed = 0;

        foreach (MainMenuLayout::BUTTONS as $id => $default) {
            $own = MenuLabels::isRenamed($context->tenant, $id);
            $renamed += $own ? 1 : 0;
            $label = MenuLabels::label($context->tenant, $id);
            // The label is shown as the READER sees it: a stored `<tg-emoji …>` tag would otherwise be
            // printed as markup on this very button.
            $row = [new InlineKeyboardButton(
                ($own ? '✏️ ' : '').PremiumEmoji::strip($label),
                callback_data: "mlname:{$id}",
            )];
            if ($own) {
                $row[] = new InlineKeyboardButton('♻️', callback_data: "mlnamedef:{$id}");
            }
            $kb->addRow(...$row);
        }

        $kb->addRow(new InlineKeyboardButton('🧩 دکمه‌های دلخواه', callback_data: 'admin:custombtns'));
        $kb->addRow(new InlineKeyboardButton('📐 چیدمان منوی کاربر', callback_data: 'admin:menulayout'));
        // «متن‌های ربات» is the shop owner's; in a reseller's bot the way back is the layout above.
        if ($context->tenant->type !== 'reseller') {
            $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:texts'));
        }

        $context->bot->editMessageText(
            text: Ui::screen(
                '🔤 نام دکمه‌های منو',
                'روی هر دکمه بزنید و نامی که مشتری می‌بیند را عوض کنید.',
                '',
                Ui::field('✏️', 'تغییرداده‌شده', (string) $renamed.' از '.count(MainMenuLayout::BUTTONS)),
                '',
                '♻️ نام را به حالت پیش‌فرض برمی‌گرداند.',
                '',
                'ℹ️ روشن/خاموش بودن، ترتیب و رنگ دکمه‌ها در «چیدمان منوی کاربر» است — اینجا فقط نام.',
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** Ask for one button's new name. Reachable from here and from the layout editor's button screen. */
    public function askName(BotContext $context, string $id): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! isset(MainMenuLayout::BUTTONS[$id])) {
            $context->bot->answerCallbackQuery(text: 'این دکمه از یک پیام قدیمی است و دیگر کار نمی‌کند. صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }

        $current = MenuLabels::label($context->tenant, $id);
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => "mlabel:{$id}"])]);

        $context->bot->editMessageText(
            text: Ui::screen(
                '✏️ نام دکمه',
                Ui::field('🔤', 'نام فعلی', e(PremiumEmoji::strip($current))),
                Ui::field('📦', 'پیش‌فرض', e(PremiumEmoji::strip(MainMenuLayout::BUTTONS[$id]))),
                '',
                'نام جدید را بفرستید — همان چیزی که مشتری روی دکمه می‌بیند.',
                '',
                '✨ می‌توانید ایموجی پریمیوم را مستقیم داخل متن بفرستید.',
                '♻️ برای بازگشت به نام پیش‌فرض «-» بفرستید.',
            ),
            reply_markup: $this->cancelRow(false),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function save(BotContext $context, BotUser $admin, string $payload, string $text): void
    {
        if (! $this->guards->hasScope($context->tenant, (int) $admin->telegram_id, 'settings')) {
            return;
        }
        if (! isset(MainMenuLayout::BUTTONS[$payload])) {
            return;
        }

        if (trim($text) === '-') {
            $this->apply($context, $admin, $payload, null);

            return;
        }

        $label = MenuLabels::clean($text);
        if ($label === null) {
            $this->reask($context, $admin, "mlabel:{$payload}", '❌ نام دکمه خالی است. یک عبارت کوتاه بفرستید:');

            return;
        }

        $this->apply($context, $admin, $payload, $label);
    }

    public function reset(BotContext $context, string $id): void
    {
        if (! $this->requireAdmin($context, 'settings')) {
            return;
        }
        if (! isset(MainMenuLayout::BUTTONS[$id])) {
            $context->bot->answerCallbackQuery(text: 'این دکمه پیدا نشد.', show_alert: true);

            return;
        }

        MenuLabels::set($context->tenant, $id, null);
        AuditLog::record($context->tenant->id, 'menu.button.renamed', (int) $context->bot->userId(), $context->tenant, ['button' => $id, 'label' => null]);
        $context->bot->answerCallbackQuery(text: 'به نام پیش‌فرض بازگشت ✅');
        $this->index($context);
    }

    /**
     * Store the new name and say what happened — including the part a seller cannot see.
     *
     * The bottom keyboard is REBUILT from this label, so an existing customer is holding a keyboard
     * with the old wording on it until their next visit; ReplyMenu's fingerprint covers that, and
     * saying so is better than a seller wondering why their own phone still shows the old name.
     */
    private function apply(BotContext $context, BotUser $admin, string $id, ?string $label): void
    {
        MenuLabels::set($context->tenant, $id, $label);
        AuditLog::record($context->tenant->id, 'menu.button.renamed', (int) $admin->telegram_id, $context->tenant, ['button' => $id, 'label' => $label]);

        $now = MenuLabels::label($context->tenant, $id);

        // Say the part the seller cannot see. The preview below renders the label as TEXT, where a
        // premium emoji sits exactly where they typed it — but a BUTTON has no entities, so the
        // emoji travels in the button's icon field and Telegram draws that before the label. An
        // emoji typed at the end therefore comes out at the front, and on a client that cannot draw
        // a button icon it does not come out at all. Reported as «این دکمه ها نیستن»: from the
        // seller's side the emoji simply vanished, with nothing anywhere saying why.
        $hint = PremiumEmoji::iconWouldMove($context->tenant, $now)
            ? "\n\n⚠️ اموجی پریمیوم روی دکمه، همیشه \u{200f}«اول» نام دکمه کشیده می‌شود — حتی اگر آن را آخر بنویسید، "
                .'و روی بعضی کلاینت‌ها اصلاً نمایش داده نمی‌شود. اگر می‌خواهید دقیقاً همان‌جا که نوشتید بماند، '
                .'از «حفظ جای اموجی» در تنظیمات اموجی پریمیوم استفاده کنید (اموجی به شکل ساده‌اش نمایش داده می‌شود).'
            : '';

        $context->bot->sendMessage(
            text: Ui::screen(
                $label === null ? '♻️ نام پیش‌فرض برگشت' : '✅ نام دکمه ذخیره شد',
                // escapeAround, not e(): the tag has to survive so the seller sees the PREMIUM emoji
                // they just typed rather than its plain stand-in — while an «&» in their own wording
                // still cannot break the parse of a message this screen sends as HTML.
                Ui::field('🔤', 'نام دکمه', PremiumEmoji::escapeAround($now)),
                '',
                'مشتری‌ها این نام را در منوی اصلی می‌بینند. اگر «منوی دکمه‌ای پایین صفحه» روشن است، '
                    .'کیبورد پایین هم به‌روز می‌شود (برای هر مشتری، اولین بار که منو را باز کند).'
                    .$hint,
            ),
            reply_markup: new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('🔤 نام دکمه‌ها', callback_data: 'admin:menunames'))
                ->addRow(new InlineKeyboardButton('📐 چیدمان منوی کاربر', callback_data: 'admin:menulayout')),
            parse_mode: 'HTML',
        );
    }
}
