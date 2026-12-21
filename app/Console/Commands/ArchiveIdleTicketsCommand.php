<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\NotificationSettings;
use App\Support\SweepScope;
use Illuminate\Console\Command;

/**
 * «🗄 آرشیو خودکار» — tickets the shop has answered leave the queue once they have gone quiet.
 *
 * The silent sibling of bot:ticket-autoclose: the ticket is not closed, the customer is not messaged,
 * and their next message brings it back (Ticket::post). OFF by default (`ticket_autoarchive_days`).
 *
 * Only `pending` — the shop spoke last. An `open` ticket is a customer still waiting, and a rule that
 * hid those would clear the queue by losing people. A ticket somebody took back out of the archive is
 * left alone until the conversation moves again, or the rule would undo them every night.
 */
class ArchiveIdleTicketsCommand extends Command
{
    protected $signature = 'bot:ticket-autoarchive';

    protected $description = 'Archive answered tickets that have been quiet for the shop\'s configured number of days';

    public function handle(): int
    {
        /** @var array<int,int> $days tenant id => idle days */
        $days = [];
        SweepScope::tenantIds(function (Tenant $tenant) use (&$days): bool {
            $d = NotificationSettings::forTenant($tenant)['ticket_autoarchive_days'];
            if ($d > 0) {
                $days[(int) $tenant->id] = $d;
            }

            return $d > 0;
        });

        $total = 0;
        foreach ($days as $tenantId => $n) {
            // One statement, so a customer writing at this moment either lands before it (the ticket is
            // `open` and not matched) or after it (their message clears the archive).
            $archived = Ticket::where('tenant_id', $tenantId)
                ->where('status', 'pending')
                ->notArchived()
                ->where('last_message_at', '<', now()->subDays($n))
                ->whereNull('meta->unarchived_at')
                ->update(['archived_at' => now()]);
            if ($archived > 0) {
                AuditLog::record($tenantId, 'ticket.auto_archived', null, null, ['idle_days' => $n, 'count' => $archived]);
                $total += $archived;
            }
        }

        $this->info("idle tickets archived: {$total}");

        return self::SUCCESS;
    }
}
