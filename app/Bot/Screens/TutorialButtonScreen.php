<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\RequiredChannels;
use App\Support\Switches;
use App\Support\TelegramSender;
use App\Support\TutorialButton;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📚 دکمهٔ کانال آموزش» — the switch, the link and the label of the button that rides under every
 * delivered service (Support\TutorialButton). Reached from «🧰 امکانات و تحویل» and the ⚙️ of its row
 * on «🎛 مدیریت قابلیت‌ها».
 *
 * Setting it the first time is a two-step wizard — the link, then the label (one tap keeps the
 * default) — and turns the button on, since giving it a link is asking for it. Afterwards each field
 * is edited on its own, the link can be removed (two taps), and «👁 پیش‌نمایش» sends the admin a
 * sample of the message with the button under it. The shop's required channels are offered as
 * one-tap answers to «which link»: for most shops the tutorial channel is the one customers already
 * had to join.
 */
class TutorialButtonScreen extends BotScreen
{
    private const SCOPE = 'settings';

    private const BAG = 'tutbtn_wizard';

    public function index(BotContext $context): void
    {
        if (! $this->requireAdmin($context, self::SCOPE)) {
            return;
        }
        [$text, $kb] = $this->screen($context);
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    // ── the link ────────────────────────────────────────────────────────

    /** «➕ تنظیم لینک» (the wizard's first step) or «✏️ تغییر لینک» (the link alone). */
    public function askUrl(BotContext $context): void
    {
        if (! $this->requireAdmin($context, self::SCOPE)) {
            return;
        }
        $user = $context->user();
        $new = TutorialButton::url($context->tenant) === null;
        $meta = $user->meta ?? [];
        $meta[self::BAG] = ['new' => $new];
        $meta['step_trail'] = [];
        $user->update(['meta' => $meta]);

        $picks = [];
        foreach ($this->channels($context) as $i => $channel) {
            $picks[] = [InlineKeyboardButton::make('📢 '.Ui::label($channel['title'], 30), callback_data: "tutbtnpick:{$i}")];
        }

        $this->ask(
            $context,
            $user,
            'tutbtnurl',
            "🔗 لینک کانال آموزش\n"
                ."لینک کانالی را بفرستید که دکمه باز می‌کند. هر کدام از این شکل‌ها پذیرفته می‌شود:\n"
                ."• @channel\n• t.me/channel\n• لینک دعوت کانال خصوصی (t.me/+…)\n• لینک یک پست (t.me/channel/12)"
                .($picks !== [] ? "\n\nیا یکی از کانال‌های اجباری فروشگاه را انتخاب کنید 👇" : ''),
            $new ? 1 : 0,
            $new ? 2 : 0,
            edit: true,
            extraRows: $picks,
        );
    }

    /** TextRouter: 'tutbtnurl' => ANSWER. */
    public function saveUrl(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, self::SCOPE)) {
            return;
        }
        $url = TutorialButton::parse($text);
        if ($url === null) {
            $this->reask($context, $admin, 'tutbtnurl', '❌ این لینک تلگرام نیست. چیزی مثل @channel یا t.me/channel بفرستید:');

            return;
        }
        $this->acceptUrl($context, $admin, $url, edit: false);
    }

    /** One of the shop's required channels, tapped instead of typed. */
    public function pick(BotContext $context, int $index): void
    {
        if (! $this->requireAdmin($context, self::SCOPE)) {
            return;
        }
        $url = $this->channels($context)[$index]['url'] ?? null;
        $url = is_string($url) ? TutorialButton::parse($url) : null;
        if ($url === null) {
            $context->bot->answerCallbackQuery(text: 'این کانال دیگر در فهرست نیست یا لینک ندارد.', show_alert: true);

            return;
        }
        $this->acceptUrl($context, $context->user(), $url, edit: true);
    }

    // ── the label ───────────────────────────────────────────────────────

    /** «🏷 متن دکمه» — the label alone. */
    public function askLabel(BotContext $context): void
    {
        if (! $this->requireAdmin($context, self::SCOPE)) {
            return;
        }
        $user = $context->user();
        $meta = $user->meta ?? [];
        unset($meta[self::BAG]);
        $meta['step_trail'] = [];
        $user->update(['meta' => $meta]);

        $this->askLabelStep($context, $user, 0, 0, edit: true);
    }

    /** TextRouter: 'tutbtnlbl' => ANSWER. */
    public function saveLabel(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByAdmin($context, $admin, self::SCOPE)) {
            return;
        }
        $label = TutorialButton::cleanLabel($text);
        if ($label === null) {
            $this->reask($context, $admin, 'tutbtnlbl', '❌ متن خالی است. متن دکمه را بفرستید:');

            return;
        }
        $notice = $this->finish($context, $admin, $label);
        [$screen, $kb] = $this->screen($context);
        $context->bot->sendMessage(text: $notice."\n\n".$screen, reply_markup: $kb);
    }

    /** «✅ همان «📚 کانال آموزش»» — keep (or go back to) the default label. */
    public function keepDefaultLabel(BotContext $context): void
    {
        if (! $this->requireAdmin($context, self::SCOPE)) {
            return;
        }
        $notice = $this->finish($context, $context->user(), null);
        [$screen, $kb] = $this->screen($context);
        $context->bot->editMessageText(text: $notice."\n\n".$screen, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    // ── preview / remove ────────────────────────────────────────────────

    /** 👁 — a sample delivery message with the button, as the customer gets it. */
    public function preview(BotContext $context): void
    {
        if (! $this->requireAdmin($context, self::SCOPE)) {
            return;
        }
        $url = TutorialButton::url($context->tenant);
        if ($url === null) {
            $context->bot->answerCallbackQuery(text: 'اول لینک کانال را تنظیم کنید.', show_alert: true);

            return;
        }
        $context->bot->answerCallbackQuery();
        TelegramSender::send((string) $context->tenant->id, fn () => $context->bot->sendMessage(
            text: "🔗 لینک اشتراک (نمونه)\n\nhttps://example.com/sub/…\n\n"
                .(Switches::enabled($context->tenant, TutorialButton::SWITCH)
                    ? 'دکمهٔ زیر، زیر هر سرویسی که تحویل می‌شود دیده می‌شود.'
                    : '⚠️ دکمه الان خاموش است و برای مشتری نمایش داده نمی‌شود.'),
            chat_id: $context->telegramId(),
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make(TutorialButton::label($context->tenant), url: $url),
            ),
        ));
    }

    public function confirmRemove(BotContext $context): void
    {
        if (! $this->requireAdmin($context, self::SCOPE)) {
            return;
        }
        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف لینک کانال آموزش',
                'لینک و متن دکمه حذف شوند؟ از این پس زیر سرویس‌های تحویلی هیچ دکمهٔ آموزشی نمایش داده نمی‌شود.',
            ),
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('✅ بله، حذف شود', callback_data: 'tutbtndelok', style: Ui::DESTRUCTIVE),
                InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:tutbtn'),
            ),
        );
        $context->bot->answerCallbackQuery();
    }

    public function remove(BotContext $context): void
    {
        if (! $this->requireAdmin($context, self::SCOPE)) {
            return;
        }
        TutorialButton::save($context->tenant, ['url' => null, 'label' => null]);
        $context->tenant->refresh();
        AuditLog::record($context->tenant->id, 'tutorial_button.removed', $context->telegramId(), $context->tenant);

        $context->bot->answerCallbackQuery(text: '🗑 لینک حذف شد');
        [$text, $kb] = $this->screen($context);
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
    }

    // ── internals ───────────────────────────────────────────────────────

    /**
     * A valid link, typed or tapped: saved at once when it is an edit, or held for the label step
     * when this is the first setup.
     */
    private function acceptUrl(BotContext $context, BotUser $admin, string $url, bool $edit): void
    {
        $bag = $admin->meta[self::BAG] ?? null;

        if (is_array($bag) && ! empty($bag['new'])) {
            $meta = $admin->meta ?? [];
            $meta[self::BAG] = ['new' => true, 'url' => $url];
            $admin->update(['meta' => $meta]);
            $this->askLabelStep($context, $admin, 2, 2, $edit);

            return;
        }

        // A shop's FIRST link turns the button on, whichever way it arrived — through the two-step
        // setup, or a channel tapped after that setup was cancelled. Saved with the switch left off,
        // the screen said «خاموش» beside a link the seller had just given it.
        $first = TutorialButton::url($context->tenant) === null;
        TutorialButton::save($context->tenant, ['url' => $url]);
        $turnedOn = false;
        if ($first && ! Switches::enabled($context->tenant, TutorialButton::SWITCH)) {
            $context->tenant->update(['switches' => array_merge($context->tenant->switches ?? [], [TutorialButton::SWITCH => true])]);
            $turnedOn = true;
        }
        $context->tenant->refresh();
        AuditLog::record($context->tenant->id, 'tutorial_button.link', (int) $admin->telegram_id, $context->tenant, ['url' => $url, 'on' => $turnedOn ?: null]);
        $this->wizard->clear($admin);

        [$screen, $kb] = $this->screen($context);
        $text = '✅ لینک ذخیره شد'.($turnedOn ? ' و دکمه روشن شد' : '').".\n\n".$screen;
        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb);
            $context->bot->answerCallbackQuery();
        } else {
            $context->bot->sendMessage(text: $text, reply_markup: $kb);
        }
    }

    private function askLabelStep(BotContext $context, BotUser $user, int $step, int $total, bool $edit): void
    {
        $current = TutorialButton::label($context->tenant);

        $this->ask(
            $context,
            $user,
            'tutbtnlbl',
            "🏷 متن دکمه\n"
                .'متنی را بفرستید که روی دکمه نوشته شود (حداکثر '.TutorialButton::LABEL_MAX." نویسه).\n"
                .'الان: «'.$current.'»',
            $step,
            $total,
            edit: $edit,
            extraRows: [[InlineKeyboardButton::make('✅ همان «'.TutorialButton::DEFAULT_LABEL.'»', callback_data: 'tutbtnlblok')]],
        );
    }

    /**
     * Commit the label step. In the first setup that saves the link held in the bag too, and turns
     * the button on: giving it a link is asking for it. Returns the line to confirm with.
     */
    private function finish(BotContext $context, BotUser $admin, ?string $label): string
    {
        $bag = $admin->meta[self::BAG] ?? null;
        $heldUrl = is_array($bag) ? ($bag['url'] ?? null) : null;
        $this->wizard->clear($admin);

        if (is_string($heldUrl) && TutorialButton::parse($heldUrl) !== null) {
            TutorialButton::save($context->tenant, ['url' => $heldUrl, 'label' => $label]);
            $turnedOn = false;
            if (! Switches::enabled($context->tenant, TutorialButton::SWITCH)) {
                $context->tenant->update(['switches' => array_merge($context->tenant->switches ?? [], [TutorialButton::SWITCH => true])]);
                $turnedOn = true;
            }
            $context->tenant->refresh();
            AuditLog::record($context->tenant->id, 'tutorial_button.link', (int) $admin->telegram_id, $context->tenant, ['url' => $heldUrl, 'on' => true]);

            return '✅ دکمهٔ کانال آموزش ذخیره شد'.($turnedOn ? ' و روشن شد' : '').'.';
        }

        TutorialButton::save($context->tenant, ['label' => $label]);
        $context->tenant->refresh();

        return $label === null ? '↩️ متن دکمه به «'.TutorialButton::DEFAULT_LABEL.'» برگشت.' : '✅ متن دکمه ذخیره شد.';
    }

    /**
     * The shop's required channels that have a link a customer can open.
     *
     * @return array<int, array{title:string, url:string}>
     */
    private function channels(BotContext $context): array
    {
        $out = [];
        foreach (RequiredChannels::all($context->tenant) as $i => $channel) {
            if (is_string($channel['url']) && TutorialButton::parse($channel['url']) !== null) {
                $out[$i] = ['title' => (string) $channel['title'], 'url' => $channel['url']];
            }
        }

        return $out;
    }

    /** @return array{0:string, 1:InlineKeyboardMarkup} */
    private function screen(BotContext $context): array
    {
        $tenant = $context->tenant;
        $url = TutorialButton::url($tenant);
        $on = Switches::enabled($tenant, TutorialButton::SWITCH);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(Switches::button($tenant, TutorialButton::SWITCH, 'دکمهٔ کانال آموزش'));
        if ($url === null) {
            $kb->addRow(InlineKeyboardButton::make('➕ تنظیم لینک کانال آموزش', callback_data: 'tutbtnurl', style: Ui::CONFIRM));
        } else {
            $kb->addRow(InlineKeyboardButton::make('✏️ تغییر لینک', callback_data: 'tutbtnurl'));
            $kb->addRow(InlineKeyboardButton::make('🏷 متن دکمه: '.Ui::label(TutorialButton::label($tenant), 24), callback_data: 'tutbtnlbl'));
            $kb->addRow(InlineKeyboardButton::make('👁 پیش‌نمایش', callback_data: 'tutbtnprev'));
            $kb->addRow(InlineKeyboardButton::make('🗑 حذف لینک', callback_data: 'tutbtndelask', style: Ui::DESTRUCTIVE));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:features'));

        $lines = [
            'دکمه‌ای شیشه‌ای زیر پیام لینک و کانفیگ هر سرویس — خرید، تست، هدیه و «دریافت لینک» دوباره — که مستقیم کانال آموزش شما را باز می‌کند.',
            '',
            Ui::field('🔘', 'وضعیت', $on ? 'روشن' : 'خاموش'),
            Ui::field('🔗', 'لینک', $url === null ? 'تنظیم نشده' : preg_replace('#^https://#', '', $url)),
        ];
        if ($url !== null) {
            $lines[] = Ui::field('🏷', 'متن دکمه', TutorialButton::label($tenant));
        }
        if ($on && $url === null) {
            $lines[] = '';
            $lines[] = '⚠️ دکمه روشن است ولی لینکی ندارد؛ تا لینک تنظیم نشود چیزی زیر سرویس‌ها نمایش داده نمی‌شود.';
        }
        if ($tenant->type === 'reseller') {
            $lines[] = '';
            $lines[] = 'ℹ️ این تنظیم مخصوص ربات خود شماست؛ دکمهٔ فروشندهٔ اصلی در ربات شما نمایش داده نمی‌شود.';
        }

        return [Ui::screen('📚 دکمهٔ کانال آموزش', ...$lines), $kb];
    }
}
