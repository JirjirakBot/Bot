<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\AdminNotifier;
use App\Support\NoticeAction;
use App\Support\NotificationSettings;
use App\Support\Num;
use App\Support\TelegramSender;
use App\Support\Ui;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Putting a ticket back in the pool when the person who took it has not come back.
 *
 * Assignment is advisory — anybody may still answer — but it is read as a claim, and a claim is why
 * nobody else picks the ticket up. So the failure mode is quiet and complete: an operator takes six
 * tickets before going to bed, the queue shows «👤» beside all six, every other admin reads that as
 * handled, and the customers wait until morning. The feature that was meant to stop two people
 * answering ends up with nobody answering.
 *
 * The rule is deliberately about the CUSTOMER, not about the operator's activity: a ticket is
 * released only while the customer is still waiting (`status = 'open'`) and has been waiting longer
 * than twice the shop's own promise. An assignment where the operator replied and the customer has
 * not written back is working, however old it is, and is left alone.
 *
 * ── Twice the SLA, not a new setting ────────────────────────────────────────────────────────
 *
 * `ticket_sla_hours` is already the shop's answer to «how long may somebody wait» — the ops alert
 * fires on it and the queue now marks it. Releasing at 2× that is a second breach, stated in the
 * shop's own units: a seller who promises 2 hours gets their tickets back after 4, and one who
 * promises a day is not nagged at hour three. A separate knob would be a second number to keep in
 * agreement with the first.
 */
class ReleaseStaleTicketsCommand extends Command
{
    protected $signature = 'bot:ticket-release {--limit=200 : Max assignments to review per run}';

    protected $description = 'Release ticket assignments that have gone stale, so the queue stops hiding them';

    public function handle(): int
    {
        $tickets = Ticket::with(['tenant', 'botUser'])
            // A suspended shop's tickets keep their own status; releasing them would DM the staff of
            // a shop that has been switched off.
            ->forActiveTenant()
            ->whereNotNull('assigned_to')
            ->where('status', 'open')
            ->notArchived()
            ->orderBy('id')
            ->limit((int) $this->option('limit'))
            ->get();

        $released = 0;
        foreach ($tickets as $ticket) {
            $tenant = $ticket->tenant;
            if (! $tenant?->bot_token || ! $tenant->switch('bot', true)) {
                continue;
            }

            $sla = NotificationSettings::forTenant($tenant)['ticket_sla_hours'];
            $deadline = now()->subHours($sla * 2);

            // Waiting since the customer's last message, and held since the assignment. Both have to
            // be old: a ticket assigned an hour ago that the customer has been waiting on for a day
            // is somebody who just picked it up, and taking it off them would undo the fix.
            $waitingSince = $ticket->last_message_at;
            $heldSince = $this->assignedAt($ticket);

            if (! $waitingSince || $waitingSince->gt($deadline)) {
                continue;
            }
            if ($heldSince && $heldSince->gt($deadline)) {
                continue;
            }

            $previous = (int) $ticket->assigned_to;
            $ticket->update([
                'assigned_to' => null,
                'meta' => array_merge($ticket->meta ?? [], ['assigned_at' => null]),
            ]);

            AuditLog::record($tenant->id, 'ticket.released', null, $ticket, [
                'was' => $previous, 'waiting_hours' => (int) $waitingSince->diffInHours(now()),
            ]);
            $released++;

            $hours = Num::persian((string) (int) $waitingSince->diffInHours(now()));
            $subject = Ui::label((string) $ticket->subject, 40);

            // Told to the person who had it, so it does not look like the ticket vanished…
            $this->tell($tenant, $previous, Ui::screen(
                '🔓 تیکت واگذارشده آزاد شد',
                Ui::field('🏷', 'تیکت', '#'.$ticket->id),
                Ui::field('📌', 'موضوع', $subject),
                Ui::field('⏰', 'انتظار مشتری', $hours.' ساعت'),
                '',
                'چون هنوز بی‌پاسخ مانده بود، از شما برداشته شد تا بقیه هم ببینندش. اگر خودتان جواب می‌دهید، دوباره برش دارید.',
            ));

            // …and to the desk, because the point of releasing it is that somebody else takes it.
            AdminNotifier::send($tenant, Ui::screen(
                '🔓 تیکت بی‌پاسخ به صف برگشت',
                Ui::field('🏷', 'تیکت', '#'.$ticket->id),
                Ui::field('👤', 'مشتری', (string) ($ticket->botUser?->first_name ?? '—')),
                Ui::field('⏰', 'انتظار', $hours.' ساعت'),
            ), InlineKeyboardMarkup::make()->addRow(
                // The point of releasing it is that somebody else picks it up — so the message that
                // says so opens it. Without this the desk was told a ticket was waiting and had to
                // go and find it by number.
                NoticeAction::button('🎫 مشاهده تیکت', "aticket:{$ticket->id}"),
            ), 'tickets');
        }

        $this->info("ticket assignments released: {$released}");

        return self::SUCCESS;
    }

    private function assignedAt(Ticket $ticket): ?Carbon
    {
        $raw = $ticket->meta['assigned_at'] ?? null;
        if (! is_string($raw) || $raw === '') {
            // Assigned before this stamp existed. Treated as «long ago», which is the honest reading:
            // whatever it was, it is older than anything this sweep can measure.
            return null;
        }

        try {
            return Carbon::parse($raw);
        } catch (Throwable) {
            return null;
        }
    }

    private function tell(Tenant $tenant, int $telegramId, string $text): void
    {
        if ($telegramId <= 0) {
            return;
        }

        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $telegramId)->first();
        if (! $admin || $admin->is_banned) {
            return;
        }

        try {
            TelegramSender::toTenantChat($tenant, $telegramId, fn ($bot) => $bot->sendMessage(
                text: $text,
                chat_id: $telegramId,
            ));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
