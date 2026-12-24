<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\CustomerNotice;
use App\Support\NotificationSettings;
use App\Support\ResellerApplications;
use App\Support\SweepScope;
use App\Support\TelegramSender;
use Illuminate\Console\Command;
use Throwable;

/**
 * Closing tickets nobody is going to pick up again — for the shops that ask for it.
 *
 * On a busy shop: one held over a hundred open tickets, every one older than a month; another
 * had never answered most of its tickets. A queue that long stops being read, and the tickets that matter hide
 * in it. The setting («بستن خودکار تیکت‌های بی‌حرکت», `ticket_autoclose_days`) is OFF by default and
 * means «N days with no activity».
 *
 * ── The rule, and why it is this narrow ────────────────────────────────────────────────────
 *
 * Status carries who spoke last (Ticket::post): `pending` = support replied and the customer has not
 * written back; `open` = the customer's message is the last one, and they are WAITING.
 *
 *  1. `pending`, idle for N days → closed. The shop answered; the customer went silent. This is the
 *     case auto-close exists for, and closing it loses nothing — a new message re-opens it.
 *  2. `open` AND never answered by the shop, idle for max(3×N, 30) days → closed, with a message
 *     that says so honestly. These are the backlog nobody will ever read; but a customer is
 *     waiting on them, so they get a much longer fuse than a ticket the shop has already handled.
 *  3. `open` where the shop HAS replied before (the customer wrote back and is waiting) is never
 *     closed: that is a live conversation the shop dropped, which is for a person to answer.
 *
 * Also left alone: a ticket that is somebody's pending reseller application, and a closed one.
 * Internal notes do not count as a reply and do not move `last_message_at`.
 *
 * Each close posts a short Persian note into the thread (so the mini-app shows why), sends it to the
 * customer's chat, stamps `meta.auto_closed_at`, and writes a `ticket.auto_closed` audit row.
 * The sweep reads only shops that have the setting on and are operational (SweepScope), so a
 * suspended shop's tickets are untouched.
 */
class CloseIdleTicketsCommand extends Command
{
    /** An unanswered ticket is closed only after at least this many days, whatever the shop's setting. */
    public const UNANSWERED_MIN_DAYS = 30;

    protected $signature = 'bot:ticket-autoclose {--limit=500 : Max tickets to close per run}';

    protected $description = 'Close tickets that have been idle for the shop\'s configured number of days';

    public function handle(): int
    {
        /** @var array<int,int> $days tenant id => idle days */
        $days = [];
        $shops = SweepScope::tenantIds(function (Tenant $tenant) use (&$days) {
            $d = NotificationSettings::forTenant($tenant)['ticket_autoclose_days'];
            if ($d > 0) {
                $days[(int) $tenant->id] = $d;
            }

            return $d > 0;
        });

        $budget = (int) $this->option('limit');
        $closed = 0;
        foreach ($shops as $tenantId) {
            if (! isset($days[$tenantId]) || $budget <= 0) {
                continue;
            }
            $n = $days[$tenantId];

            $tickets = Ticket::with(['tenant', 'botUser'])
                ->where('tenant_id', $tenantId)
                ->where(function ($q) use ($n) {
                    $q->where(fn ($p) => $p->where('status', 'pending')
                        ->where('last_message_at', '<', now()->subDays($n)))
                        ->orWhere(fn ($o) => $o->where('status', 'open')
                            ->where('last_message_at', '<', now()->subDays(max(3 * $n, self::UNANSWERED_MIN_DAYS)))
                            ->whereDoesntHave('messages', fn ($m) => $m->where('sender', 'admin')->where('is_internal', false)));
                })
                ->orderBy('id')
                ->limit($budget)
                ->get();

            foreach ($tickets as $ticket) {
                if (ResellerApplications::ofTicket($ticket)?->isPending()) {
                    continue;
                }
                if ($this->close($ticket)) {
                    $closed++;
                    $budget--;
                }
            }
        }

        $this->info("idle tickets closed: {$closed}");

        return self::SUCCESS;
    }

    private function close(Ticket $ticket): bool
    {
        $wasUnanswered = $ticket->status === 'open';
        $idleDays = (int) $ticket->last_message_at->diffInDays(now());

        // Claimed atomically: a customer or admin who wrote since the read has moved the ticket on,
        // and the sweep must not close what it did not see.
        $claimed = Ticket::where('id', $ticket->id)
            ->where('status', $ticket->status)
            ->where('last_message_at', $ticket->last_message_at)
            ->update(['status' => 'closed', 'meta' => json_encode(array_merge($ticket->meta ?? [], ['auto_closed_at' => now()->toIso8601String()]))]);
        if ($claimed === 0) {
            return false;
        }

        $text = $wasUnanswered
            ? "🔒 تیکت #{$ticket->id} پس از مدت طولانی بسته شد. اگر هنوز مشکل دارید، لطفاً تیکت جدیدی بسازید؛ بابت تأخیر پوزش می‌خواهیم."
            : "🔒 تیکت #{$ticket->id} چون مدتی است پیامی از شما نرسیده بسته شد. اگر هنوز به کمک نیاز دارید، تیکت جدیدی بسازید.";

        // Written straight into the thread rather than through post(): post() would re-open the
        // ticket and move its activity time.
        // Read on arrival: the customer is told in their chat already, and an unread «support replied»
        // badge on a ticket that has just been closed would only send them back to read this line.
        $ticket->messages()->create(['sender' => 'admin', 'body' => $text, 'read_at' => now()]);

        AuditLog::record($ticket->tenant_id, 'ticket.auto_closed', null, $ticket, [
            'idle_days' => $idleDays, 'unanswered' => $wasUnanswered,
        ]);

        // Archiving promised the shop that the customer hears nothing: the note stays in the thread.
        $tenant = $ticket->archived_at === null ? $ticket->tenant : null;
        if ($tenant?->bot_token && $ticket->botUser?->telegram_id) {
            try {
                TelegramSender::toTenantChat($tenant, (int) $ticket->botUser->telegram_id, fn ($bot) => CustomerNotice::tell($bot, $ticket->botUser, $text));
            } catch (Throwable $e) {
                report($e);
            }
        }

        return true;
    }
}
