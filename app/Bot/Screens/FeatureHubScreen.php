<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Bot\Kernel\FeatureSwitchboard;
use App\Models\AuditLog;
use App\Support\AdminNav;
use App\Support\LotteryWheel;
use App\Support\MainMenuLayout;
use App\Support\Num;
use App\Support\PaymentRails;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🎛 مدیریت قابلیت‌ها» — every on/off the shop has, on one paged screen.
 *
 * One row per feature: the coloured half is the switch (one tap flips it), the ⚙️ beside it opens the
 * screen the feature lives on. The same arrangement as «💳 پرداخت‌ها», for the same reason — a colour
 * that means «state» everywhere, and a gear that means «configure» everywhere.
 *
 * What is drawn and what a tap may flip both come from Kernel\FeatureSwitchboard; this screen only
 * pages it, filters it to the admin's scopes, and routes each flip to the code the feature's own
 * screen uses. It stores nothing of its own.
 */
class FeatureHubScreen extends BotScreen
{
    public function index(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $pages = FeatureSwitchboard::pages($this->visible($context));
        if ($pages === []) {
            $context->bot->answerCallbackQuery(text: 'دسترسی این بخش به شما داده نشده است.', show_alert: true);

            return;
        }
        $page = max(0, min($page, count($pages) - 1));
        $current = $pages[$page];
        $tenant = $context->tenant;

        $kb = InlineKeyboardMarkup::make();
        foreach ($current['rows'] as $entry) {
            $settings = $this->settingsButton($context, $entry);
            $state = FeatureSwitchboard::state($tenant, $entry);

            if ($state === null) {
                // A feature with no single switch: the whole row is the way to its screen.
                if ($settings !== null) {
                    $kb->addRow(InlineKeyboardButton::make($entry['label'].' ⚙️', callback_data: $entry['settings']));
                }

                continue;
            }

            // A payment rail that is on but has nothing to pay into is marked the way «💳 پرداخت‌ها»
            // marks it — ⚠️ rather than 🟢 — because green there would say the shop takes money.
            $unready = $entry['kind'] === 'switch' && str_starts_with($entry['key'], 'payment_') && $state
                && ! PaymentRails::configured($tenant, substr($entry['key'], strlen('payment_')));

            $toggle = InlineKeyboardButton::make(
                ($state ? ($unready ? '⚠️ ' : '🟢 ') : '🔴 ').$entry['label'],
                callback_data: "fhtg:{$entry['id']}:{$page}",
                style: $state ? ($unready ? null : Ui::CONFIRM) : Ui::DESTRUCTIVE,
            );
            $settings === null ? $kb->addRow($toggle) : $kb->addRow($toggle, $settings);
        }

        $nav = [];
        if ($page > 0) {
            $nav[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: 'fhpg:'.($page - 1));
        }
        $nav[] = InlineKeyboardButton::make(Num::persian((string) ($page + 1)).' از '.Num::persian((string) count($pages)), callback_data: 'fhpg:'.$page);
        if ($page < count($pages) - 1) {
            $nav[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: 'fhpg:'.($page + 1));
        }
        $kb->addRow(...$nav);

        // The tutorials a customer reads are managed from here as well as from «مشتریان و پشتیبانی»:
        // turning features on is when a seller thinks about explaining them.
        if ($this->guards->hasScope($tenant, $context->telegramId(), 'tickets')) {
            $kb->addRow(InlineKeyboardButton::make('📚 آموزش‌ها و راهنمای مشتری', callback_data: 'admin:help'));
        }
        $kb->addRow(AdminNav::sectionBack($tenant, 'admin:config'));

        $groupTitle = FeatureSwitchboard::GROUPS[$current['group']];
        if ($current['parts'] > 1) {
            $groupTitle .= ' ('.Num::persian((string) $current['part']).'/'.Num::persian((string) $current['parts']).')';
        }

        $index = [];
        foreach (array_unique(array_column($pages, 'group')) as $group) {
            $index[] = ($group === $current['group'] ? '▸ ' : '• ').FeatureSwitchboard::GROUPS[$group];
        }

        $context->bot->editMessageText(
            text: Ui::screen('🎛 مدیریت قابلیت‌ها', ...[
                'همهٔ قابلیت‌های فروشگاه در یک صفحه.',
                '🟢 روشن · 🔴 خاموش · ⚠️ روشن ولی تنظیم نشده',
                'روی هر مورد بزنید تا روشن/خاموش شود؛ ⚙️ کنارش تنظیمات همان قابلیت را باز می‌کند.',
                '',
                ...$index,
                '',
                '📑 '.$groupTitle,
            ]),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** One tap on a row: flip it through the feature's own code, then redraw the same page. */
    public function toggle(BotContext $context, string $id, int $page): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $entry = FeatureSwitchboard::find($id);
        if ($entry === null || FeatureSwitchboard::state($context->tenant, $entry) === null || ! FeatureSwitchboard::offeredIn($context->tenant, $entry)) {
            $context->bot->answerCallbackQuery(text: 'این قابلیت از یک پیام قدیمی است. صفحه را دوباره باز کنید.', show_alert: true);

            return;
        }
        // The scope the feature's own screen asks for — this page must not be a way around it.
        if (! $this->requireAdmin($context, $this->scope($entry))) {
            return;
        }

        $tenant = $context->tenant;
        $on = ! FeatureSwitchboard::state($tenant, $entry);
        // Switching on is refused here for the same reason its own screen refuses it.
        if ($entry['kind'] === 'enabler' && $on && ($why = $entry['class']::cannotEnable($tenant)) !== null) {
            $context->bot->answerCallbackQuery(text: $why, show_alert: true);

            return;
        }

        match ($entry['kind']) {
            'switch' => app(SettingsScreen::class)->applyToggle($context, $entry['key']),
            'menu' => app(MainMenuScreen::class)->flipVisibility($context, $entry['button']),
            'setting' => $entry['class']::save($tenant, [$entry['field'] => $on]),
            'enabler' => $entry['class']::setEnabled($tenant, $on),
            'lottery' => LotteryWheel::setEnabled($tenant, $on),
        };

        // `switch` and `menu` write their own audit line through the code they share with their
        // screens; the others are written here, where they are flipped.
        if (in_array($entry['kind'], ['setting', 'lottery', 'enabler'], true)) {
            AuditLog::record($tenant->id, 'feature.toggled', $context->telegramId(), $tenant, ['feature' => $id, 'enabled' => $on]);
        }

        $context->tenant->refresh();
        $context->bot->answerCallbackQuery(text: ($on ? '🟢 روشن شد: ' : '🔴 خاموش شد: ').$entry['label']);
        $this->index($context, $page);
    }

    /**
     * The rows this admin may flip, in table order.
     *
     * @return list<array<string,mixed>>
     */
    private function visible(BotContext $context): array
    {
        return array_values(array_filter(
            FeatureSwitchboard::entries(),
            function (array $entry) use ($context): bool {
                // A menu button a reseller bot does not have (the reseller programme is the parent's).
                if ($entry['kind'] === 'menu' && ! MainMenuLayout::allows($context->tenant, $entry['button'])) {
                    return false;
                }
                // A product the shop does not sell (🏪 نوع فروشگاه): its switches are not on the board.
                if (! FeatureSwitchboard::offeredIn($context->tenant, $entry)) {
                    return false;
                }

                return $this->guards->hasScope($context->tenant, $context->telegramId(), $this->scope($entry));
            },
        ));
    }

    /** A switch's scope is SettingsScreen's, read rather than restated. */
    private function scope(array $entry): string
    {
        return $entry['kind'] === 'switch'
            ? app(SettingsScreen::class)->scopeFor($entry['key'])
            : $entry['scope'];
    }

    /** The ⚙️ beside a row, when it has a screen and this admin may open it. */
    private function settingsButton(BotContext $context, array $entry): ?InlineKeyboardButton
    {
        $target = $entry['settings'] ?? null;
        if ($target === null) {
            return null;
        }
        $scope = $entry['settings_scope'] ?? $this->scope($entry);
        if (! $this->guards->hasScope($context->tenant, $context->telegramId(), $scope)) {
            return null;
        }

        return InlineKeyboardButton::make('⚙️', callback_data: $target);
    }
}
