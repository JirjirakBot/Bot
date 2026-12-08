<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\RetryPanelLeftoversJob;
use App\Models\AuditLog;
use App\Models\Panel;
use App\Models\PanelLeftover;
use App\Support\Num;
use App\Support\PanelLeftovers;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «🧹 مانده روی پنل» — the services the bot deleted while the panel kept them (PanelLeftovers).
 *
 * A list the bot fills, not the seller: there is nothing to add by hand. Each row can be retried
 * (one panel request, answered on the spot) or dismissed (the seller removed it on the panel
 * themselves, or wants it kept); «🔁 تلاش دوباره برای همه» is queued and reports back.
 */
final class PanelLeftoverScreen extends BotScreen
{
    /** Rows drawn on one screen. The rest are counted, and retried with the others. */
    public const SHOWN = 15;

    public function index(BotContext $context, int $panelId, bool $answer = true): void
    {
        $panel = $this->panel($context, $panelId);
        if (! $panel) {
            return;
        }

        $total = PanelLeftovers::count($panel);
        $rows = $panel->leftovers()->latest('id')->limit(self::SHOWN)->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($rows as $row) {
            $kb->addRow(
                InlineKeyboardButton::make('🔁 '.Ui::clip((string) ($row->label ?: $row->external_id), 28), callback_data: "plor:{$row->id}"),
                InlineKeyboardButton::make('🗑', callback_data: "plofask:{$row->id}"),
            );
        }
        if ($total > 1) {
            $kb->addRow(InlineKeyboardButton::make('🔁 تلاش دوباره برای همه', callback_data: "plora:{$panel->id}", style: Ui::CONFIRM));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "apanel:{$panel->id}"));

        $lines = $total === 0
            ? ['✅ همهٔ سرویس‌هایی که ربات حذف کرده از روی این پنل هم پاک شده‌اند.']
            : [
                'این '.Num::persian((string) $total).' سرویس در ربات حذف شده‌اند ولی پنل نگهشان داشته؛ هنوز روی پنل هستند و از ظرفیتش کم می‌کنند.',
                '',
                PanelLeftovers::hint($rows->first()?->reason),
                '',
                '🔁 = دوباره از پنل بخواه حذفش کند · 🗑 = از این فهرست بردار (روی پنل دست نمی‌خورد)',
            ];
        if ($total > self::SHOWN) {
            $lines[] = '… و '.Num::persian((string) ($total - self::SHOWN)).' سرویس دیگر.';
        }

        $context->bot->editMessageText(text: Ui::screen('🧹 مانده روی پنل «'.$panel->name.'»', ...$lines), reply_markup: $kb);
        if ($answer) {
            $context->bot->answerCallbackQuery();
        }
    }

    public function retry(BotContext $context, int $id): void
    {
        $row = $this->row($context, $id);
        if (! $row) {
            return;
        }
        $panelId = (int) $row->panel_id;

        try {
            $done = PanelLeftovers::retry($row);
        } catch (Throwable $e) {
            report($e);
            $done = false;
        }

        $context->bot->answerCallbackQuery(
            text: $done ? '✅ از پنل حذف شد.' : '❌ پنل باز هم قبول نکرد.',
            show_alert: ! $done,
        );
        $this->index($context, $panelId, false);
    }

    public function retryAll(BotContext $context, int $panelId): void
    {
        $panel = $this->panel($context, $panelId);
        if (! $panel) {
            return;
        }
        RetryPanelLeftoversJob::dispatch($panel->id, $context->telegramId());
        $context->bot->answerCallbackQuery(text: '⏳ در حال تلاش… نتیجه همین‌جا فرستاده می‌شود.', show_alert: true);
    }

    /** Two taps: dismissing loses the only record that this user is still on the panel. */
    public function confirmDismiss(BotContext $context, int $id): void
    {
        $row = $this->row($context, $id);
        if (! $row) {
            return;
        }
        $context->bot->editMessageText(text: Ui::screen(
            '🗑 برداشتن از فهرست',
            '«'.($row->label ?: $row->external_id).'» از این فهرست برداشته شود؟',
            '',
            'روی پنل دست نمی‌خورد؛ فقط ربات دیگر برای حذفش تلاش نمی‌کند. وقتی خودتان آن را روی پنل پاک کرده‌اید یا می‌خواهید بماند، این را بزنید.',
        ), reply_markup: InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ بله، از فهرست بردار', callback_data: "plof:{$row->id}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "plo:{$row->panel_id}")));
        $context->bot->answerCallbackQuery();
    }

    public function dismiss(BotContext $context, int $id): void
    {
        $row = $this->row($context, $id);
        if (! $row) {
            return;
        }
        $panelId = (int) $row->panel_id;
        AuditLog::record($context->tenant->id, 'panel_leftover.dismissed', $context->telegramId(), $row->panel, [
            'external_id' => $row->external_id, 'label' => $row->label,
        ]);
        $row->delete();

        $context->bot->answerCallbackQuery(text: '🗑 از فهرست برداشته شد؛ روی پنل دست نخورد.');
        $this->index($context, $panelId, false);
    }

    private function panel(BotContext $context, int $panelId): ?Panel
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return null;
        }
        $panel = $context->tenant->panels()->find($panelId);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $panel;
    }

    /** A leftover of one of THIS shop's panels — never by id alone. */
    private function row(BotContext $context, int $id): ?PanelLeftover
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return null;
        }
        $row = PanelLeftover::acrossTenants()
            ->whereKey($id)
            ->whereIn('panel_id', $context->tenant->panels()->select('id'))
            ->first();
        if (! $row) {
            $context->bot->answerCallbackQuery(text: 'این مورد دیگر در فهرست نیست.', show_alert: true);
        }

        return $row;
    }
}
