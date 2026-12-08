<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Panel;
use App\Panels\PanelAdapterFactory;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use App\Support\DeviceMode;
use App\Support\NextPlanRenewal;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Two per-panel policies that live under «⚙️ تنظیمات پیشرفتهٔ پنل»:
 *
 *  • «📱 محدودیت دستگاه» (3x-ui) — IP / HWID / both, see App\Support\DeviceMode;
 *  • «🗓 تمدید رزروی» (PasarGuard) — queue a mid-period renewal as the user's next plan, see
 *    App\Support\NextPlanRenewal.
 *
 * Both are pick-one lists (no typed input), so there is no wizard; every screen is a button list
 * with a back row and nothing to cancel.
 */
final class PanelPolicyScreen extends BotScreen
{
    private function panel(BotContext $context, int $id): ?Panel
    {
        $p = $context->tenant->panels()->find($id);
        if (! $p) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $p;
    }

    /** The panel's version, read live; '' when unreachable. A screen must not fail on it. */
    private function version(Panel $p): string
    {
        try {
            $adapter = app(PanelAdapterFactory::class)->make($p);

            return $adapter instanceof ThreeXuiAdapter ? $adapter->serverVersion() : '';
        } catch (Throwable $e) {
            report($e);

            return '';
        }
    }

    public function deviceModes(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $this->panel($context, $id);
        if (! $p) {
            return;
        }
        if (! DeviceMode::supported($p)) {
            $context->bot->answerCallbackQuery(text: 'این تنظیم فقط برای پنل 3x-ui است.', show_alert: true);

            return;
        }

        $current = DeviceMode::of($p);
        $kb = InlineKeyboardMarkup::make();
        $lines = ["📱 محدودیت دستگاه پنل «{$p->name}»", '━━━━━━━━━━━━━━'];
        foreach (DeviceMode::MODES as $mode => $label) {
            $kb->addRow(InlineKeyboardButton::make(
                ($mode === $current ? '✅ ' : '⬜️ ').$label,
                callback_data: "paneldevset:{$p->id}:{$mode}",
            ));
            $lines[] = ($mode === $current ? '✅ ' : '• ').$label.' — '.DeviceMode::help($mode);
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "apaneladv:{$p->id}"));

        $lines[] = '';
        $lines[] = 'عدد «حداکثر کاربر/دستگاه» پلن همان یک عدد است؛ این تنظیم فقط می‌گوید پنل آن را چطور بشمارد. '
            .'روی سرویس‌های ساخته‌شده از این به بعد (و وقتی «خرید کاربر اضافه» عدد را عوض کند) اثر می‌کند؛ سرویس‌های فعلی دست نمی‌خورند.';
        $lines[] = 'متن‌هایی که به مشتری نشان داده می‌شود هم با حالت «دستگاه (HWID)» عوض می‌شود.';
        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function setDeviceMode(BotContext $context, int $id, string $mode): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $this->panel($context, $id);
        if (! $p) {
            return;
        }
        if (! isset(DeviceMode::MODES[$mode]) || ! DeviceMode::supported($p)) {
            $context->bot->answerCallbackQuery(text: 'این گزینه شناخته نشد؛ یکی از موارد روی صفحه را بزنید.', show_alert: true);

            return;
        }

        // A panel that is KNOWN to be older cannot take limitHwid; an unreachable one is refused too,
        // since «device cap on» that quietly does nothing is the failure this setting must not have.
        if (DeviceMode::usesHwid($mode)) {
            $version = $this->version($p);
            if (! DeviceMode::versionCarriesHwid($version)) {
                $context->bot->answerCallbackQuery(
                    text: $version === ''
                        ? 'نسخهٔ پنل خوانده نشد؛ مطمئن شوید پنل در دسترس است و دوباره بزنید. محدودیت HWID به 3x-ui '.DeviceMode::HWID_SINCE.' یا بالاتر نیاز دارد.'
                        : "نسخهٔ این پنل {$version} است؛ محدودیت HWID به 3x-ui ".DeviceMode::HWID_SINCE.' یا بالاتر نیاز دارد.',
                    show_alert: true,
                );

                return;
            }
        }

        $before = DeviceMode::of($p);
        DeviceMode::save($p, $mode);
        AuditLog::record($context->tenant->id, 'panel.device_mode', $context->telegramId(), $p, ['from' => $before, 'to' => $mode]);
        $context->bot->answerCallbackQuery(text: 'محدودیت دستگاه: '.DeviceMode::label($mode).' ✅');
        $this->deviceModes($context, $id);
    }

    private function reservedAccount(BotContext $context, int $id): ?Account
    {
        $a = Account::where('tenant_id', $context->tenant->id)->find($id);
        if (! $a || NextPlanRenewal::reserved($a) === null) {
            $context->bot->answerCallbackQuery(text: 'این سرویس تمدید رزروشده‌ای ندارد.', show_alert: true);

            return null;
        }

        return $a;
    }

    /** «🗓 لغو تمدید رزروی» — two taps, because the customer paid for it and the money is the seller's to settle. */
    public function cancelReservationAsk(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $a = $this->reservedAccount($context, $id);
        if (! $a) {
            return;
        }
        $r = NextPlanRenewal::reserved($a);
        $context->bot->editMessageText(
            text: "🗓 لغو تمدید رزروی «{$a->displayName()}»\n━━━━━━━━━━━━━━\n"
                .'رزرو شده: '.($r['plan_name'] ?? 'پلن').' — '.NextPlanRenewal::describe($r)."\n\n"
                ."«پلن بعدی» از پنل پاسارگارد برداشته می‌شود و تمدید دیگر شروع نمی‌شود.\n"
                .'پولی که مشتری داده برنمی‌گردد؛ اگر لازم است از سفارشش «بازپرداخت» بزنید (آن کار خودش رزرو را هم لغو می‌کند).',
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، لغو کن', callback_data: "asvcnpok:{$a->id}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "asvc:{$a->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function cancelReservation(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $a = $this->reservedAccount($context, $id);
        if (! $a) {
            return;
        }
        $note = NextPlanRenewal::cancel($a);
        AuditLog::record($context->tenant->id, 'service.next_plan_cancelled', $context->telegramId(), $a, ['panel_cleared' => $note === null]);
        $context->bot->answerCallbackQuery(text: $note ?? 'تمدید رزروی لغو شد ✅', show_alert: $note !== null);
        $context->bot->editMessageText(
            text: '🗓 تمدید رزروی لغو شد.'.($note ? "\n⚠️ ".$note : ''),
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "asvc:{$a->id}")),
        );
    }

    public function nextPlan(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $this->panel($context, $id);
        if (! $p) {
            return;
        }
        if (! NextPlanRenewal::supported($p)) {
            $context->bot->answerCallbackQuery(text: 'این تنظیم فقط برای پنل PasarGuard است.', show_alert: true);

            return;
        }

        $current = NextPlanRenewal::of($p);
        $kb = InlineKeyboardMarkup::make();
        $lines = ["🗓 تمدید رزروی پنل «{$p->name}»", '━━━━━━━━━━━━━━'];
        foreach (NextPlanRenewal::MODES as $mode => $label) {
            $kb->addRow(InlineKeyboardButton::make(
                ($mode === $current ? '✅ ' : '⬜️ ').$label,
                callback_data: "panelnextset:{$p->id}:{$mode}",
            ));
            $lines[] = ($mode === $current ? '✅ ' : '• ').$label.' — '.NextPlanRenewal::help($mode);
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "apaneladv:{$p->id}"));

        $lines[] = '';
        $lines[] = NextPlanRenewal::NOTE;
        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function setNextPlan(BotContext $context, int $id, string $mode): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $p = $this->panel($context, $id);
        if (! $p) {
            return;
        }
        if (! NextPlanRenewal::save($p, $mode)) {
            $context->bot->answerCallbackQuery(text: 'این گزینه شناخته نشد؛ یکی از موارد روی صفحه را بزنید.', show_alert: true);

            return;
        }

        AuditLog::record($context->tenant->id, 'panel.next_plan_mode', $context->telegramId(), $p, ['to' => $mode]);
        $context->bot->answerCallbackQuery(text: 'تمدید رزروی: '.NextPlanRenewal::label($mode).' ✅');
        $this->nextPlan($context, $id);
    }
}
