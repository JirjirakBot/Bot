<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\NotificationSettings;
use App\Support\Num;
use App\Support\Ui;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🗄 آرشیو» — clearing the ticket queue without deleting anything, one ticket or many at once.
 *
 * Closing is an answer to the customer (they are told); archiving is housekeeping on the shop's side
 * only, so nobody is messaged. The thread stays readable under the «🗄 آرشیو» tab, and the customer's
 * next message brings the ticket back to the queue by itself (Ticket::post).
 */
class TicketArchiveScreen extends BotScreen
{
    /** Which tickets a bulk archive takes, narrowest first. */
    private const KINDS = [
        'ans' => '💬 پاسخ‌داده‌شده‌ها',
        'd7' => '📅 بی‌حرکت بیش از ۷ روز',
        'd30' => '📅 بی‌حرکت بیش از ۳۰ روز',
        'all' => '🗄 همهٔ تیکت‌های صف',
    ];

    /** One ticket: archive it, or bring it back. */
    public function set(BotContext $context, int $ticketId, bool $archive): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $ticket = Ticket::where('tenant_id', $context->tenant->id)->find($ticketId);
        if (! $ticket) {
            $context->bot->answerCallbackQuery(text: 'این تیکت پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $ticket->archive($archive);
        $context->bot->answerCallbackQuery(text: $archive
            ? 'آرشیو شد 🗄 اگر مشتری دوباره پیام بدهد، به صف برمی‌گردد.'
            : 'به صف برگشت ✅');

        $archive
            ? app(TicketAdminScreen::class)->index($context)
            : app(TicketAdminScreen::class)->view($context, $ticketId);
    }

    /** «🧹 آرشیو گروهی» — each choice with how many tickets it takes. */
    public function menu(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        $kb = InlineKeyboardMarkup::make();
        $any = false;
        foreach (self::KINDS as $kind => $label) {
            $count = $this->tickets($context->tenant, $kind, now())->count();
            if ($count > 0) {
                $any = true;
                $kb->addRow(InlineKeyboardButton::make($label.' ('.Num::persian((string) $count).')', callback_data: "tarchask:{$kind}"));
            }
        }
        // The rule that keeps the queue clear by itself. Shown to whoever may change it.
        if ($this->guards->owner($context->tenant, $context->telegramId(), 'settings')->allowed) {
            $days = NotificationSettings::forTenant($context->tenant)['ticket_autoarchive_days'];
            $kb->addRow(InlineKeyboardButton::make(
                '⏱ آرشیو خودکار: '.($days > 0 ? 'بعد از '.Num::persian((string) $days).' روز' : 'خاموش'),
                callback_data: 'nfset:ticket_autoarchive_days',
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 تیکت‌ها', callback_data: 'admin:tickets'));

        $context->bot->editMessageText(text: Ui::screen('🧹 آرشیو گروهی تیکت‌ها',
            $any ? 'کدام تیکت‌ها از صف برداشته شوند؟' : 'صف خالی است؛ تیکتی برای آرشیو نیست.',
            '',
            'ℹ️ چیزی حذف نمی‌شود و به مشتری هم پیامی نمی‌رود. تیکت‌ها در «🗄 آرشیو» می‌مانند و اگر مشتری دوباره پیام بدهد، تیکتش خودکار به صف برمی‌گردد.',
        ), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function confirm(BotContext $context, string $kind): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        if (! isset(self::KINDS[$kind])) {
            $context->bot->answerCallbackQuery();

            return;
        }
        // The moment this was counted travels with the button: a ticket whose customer writes between
        // the question and the «yes» was not part of the question, and must stay in the queue.
        $asOf = now();
        $count = $this->tickets($context->tenant, $kind, $asOf)->count();
        if ($count === 0) {
            $context->bot->answerCallbackQuery(text: 'تیکتی برای آرشیو نیست.');
            $this->menu($context);

            return;
        }
        $waiting = $this->tickets($context->tenant, $kind, $asOf)->where('status', 'open')->count();

        $context->bot->editMessageText(text: Ui::screen('🧹 آرشیو گروهی تیکت‌ها',
            self::KINDS[$kind].': '.Num::persian((string) $count).' تیکت آرشیو شود؟',
            ...($waiting > 0 ? ['', '⚠️ '.Num::persian((string) $waiting).' تای آن‌ها هنوز منتظر پاسخ شماست و دیگر یادآوری هم نمی‌شود.'] : []),
        ), reply_markup: InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('✅ بله، آرشیو کن', callback_data: "tarchgo:{$kind}:{$asOf->getTimestamp()}", style: Ui::DESTRUCTIVE),
            InlineKeyboardButton::make('❌ انصراف', callback_data: 'tarchmenu'),
        ));
        $context->bot->answerCallbackQuery();
    }

    public function run(BotContext $context, string $kind, int $asOf): void
    {
        if (! $this->requireAdmin($context, 'tickets')) {
            return;
        }
        if (! isset(self::KINDS[$kind])) {
            $context->bot->answerCallbackQuery();

            return;
        }
        // Never later than now, whatever the callback carries.
        $moment = Carbon::createFromTimestamp(max(0, min($asOf, now()->getTimestamp())), config('app.timezone'));
        $archived = $this->tickets($context->tenant, $kind, $moment)->update(['archived_at' => now()]);
        if ($archived > 0) {
            AuditLog::record($context->tenant->id, 'ticket.bulk_archived', (int) $context->bot->userId(), null, ['kind' => $kind, 'count' => $archived]);
        }
        $context->bot->answerCallbackQuery(text: Num::persian((string) $archived).' تیکت آرشیو شد 🗄');
        app(TicketAdminScreen::class)->index($context);
    }

    /** @return Builder<Ticket> the queue's tickets of this kind, as the queue stood at `$asOf` */
    private function tickets(Tenant $tenant, string $kind, Carbon $asOf): Builder
    {
        $queue = TicketAdminScreen::queue($tenant, 'all', 0)
            ->where(fn ($q) => $q->whereNull('last_message_at')->orWhere('last_message_at', '<=', $asOf));

        return match ($kind) {
            'ans' => $queue->where('status', 'pending'),
            'd7' => $queue->where('last_message_at', '<', $asOf->copy()->subDays(7)),
            'd30' => $queue->where('last_message_at', '<', $asOf->copy()->subDays(30)),
            default => $queue,
        };
    }
}
