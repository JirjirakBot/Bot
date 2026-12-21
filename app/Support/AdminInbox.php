<?php

namespace App\Support;

use App\Bot\Kernel\Guards;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\Tenant;
use App\Models\Ticket;
use Illuminate\Support\Facades\Cache;

/**
 * What needs an operator today, counted once.
 *
 * The admin root was a menu: seven hubs, a blurb each, and one number (waiting receipts). Everything
 * else that needs a person — a ticket nobody has answered, a refund request sitting in a queue, a
 * server that stopped responding — was reachable only by walking into the hub that holds it, and was
 * announced only by a push notification. Push is the wrong medium for a backlog: it is read once,
 * arrives among forty other messages, and a channel somebody muted is a backlog nobody can see.
 *
 * So the same facts are counted here and shown in two places that cost nothing to look at: a «امروز»
 * block on the admin root, and a badge on the hub that holds each one. Nothing new is recorded and
 * nothing is notified — this only reads what the shop already knows.
 *
 * ── Why one class rather than a count beside each screen ────────────────────────────────────
 *
 * The root block and the hub badges must agree. «🎫 تیکت بی‌پاسخ: ۳» over a hub badge reading «(۵)»
 * is worse than neither, because the operator now has to work out which one is lying. One definition
 * per fact, read by both.
 *
 * Every count is scoped to the tenant and cheap — an indexed COUNT each, on a screen opened a few
 * times an hour, not a report.
 */
final class AdminInbox
{
    /**
     * @return array{receipts:int, tickets:int, refunds:int, panels:int}
     */
    public static function counts(Tenant $tenant): array
    {
        return [
            'receipts' => self::receipts($tenant),
            'tickets' => self::tickets($tenant),
            'refunds' => self::refunds($tenant),
            'panels' => self::panels($tenant),
        ];
    }

    /** Card payments whose receipt has been uploaded and not yet decided. */
    public static function receipts(Tenant $tenant): int
    {
        return Payment::where('tenant_id', $tenant->id)
            ->whereIn('rail', Payment::REVIEWED_RAILS)
            ->awaitingReview()
            ->count();
    }

    /**
     * Tickets waiting on US.
     *
     * `open` is written by Ticket::post() when the CUSTOMER wrote last, so it is already «the shop
     * owes an answer» — a `pending` ticket is one the desk has replied to and is not a backlog item.
     * The same definition TicketAdminScreen's ⏰ uses, for the reason this class exists.
     */
    public static function tickets(Tenant $tenant): int
    {
        return Ticket::where('tenant_id', $tenant->id)->where('status', 'open')->notArchived()->count();
    }

    /** Money the customer has asked for back and nobody has decided. */
    public static function refunds(Tenant $tenant): int
    {
        return RefundRequest::where('tenant_id', $tenant->id)->pending()->count();
    }

    /**
     * Servers the shop believes are down.
     *
     * Counted from the panel's own status rather than from the health probe's timestamp: `status` is
     * what every sale path already reads to decide whether to sell, so this is the same «is it up?»
     * the shop is acting on, not a second opinion about it.
     */
    public static function panels(Tenant $tenant): int
    {
        return Panel::where('tenant_id', $tenant->id)->where('status', '!=', 'active')->count();
    }

    /**
     * The scope that may act on each counted item — the admin root's «📌 امروز» block and the mini
     * app's staff home read the same table, so an admin is never told about a backlog in one place
     * that the other hides from them.
     */
    public const COUNT_SCOPES = [
        'tickets' => 'tickets',
        'receipts' => 'finance',
        'refunds' => 'finance',
        'panels' => 'panels',
    ];

    /**
     * The counts this admin may see: every item, minus the ones whose scope they do not hold.
     *
     * @param  array<string,int>|null  $counts  already-counted figures, so a caller that needs them
     *                                          for something else too does not count twice
     * @return array<string,int>
     */
    public static function visibleCounts(Tenant $tenant, int $telegramId, Guards $guards, ?array $counts = null): array
    {
        $visible = [];
        foreach ($counts ?? self::counts($tenant) as $key => $count) {
            if ($guards->hasScope($tenant, $telegramId, self::COUNT_SCOPES[$key])) {
                $visible[$key] = $count;
            }
        }

        return $visible;
    }

    /**
     * The scope that may act on each hub's badge. A number is a call to act: shown to an admin who
     * cannot open the queue behind it — down servers to a marketing admin, refunds to a stats-only
     * one — it is noise that teaches them to ignore the badges that are theirs.
     */
    public const BADGE_SCOPES = [
        'admin:people' => 'tickets',
        'admin:money' => 'finance',
        'admin:vpn' => 'panels',
    ];

    /**
     * The badge for one hub — the sum of what that hub's screens are holding, or ''.
     *
     * Only the hubs that can hold a backlog get one. A badge on «⚙️ تنظیمات» would be a number that
     * never moves, and a row that always reads «(۰)» teaches an operator to stop reading the numbers.
     *
     * @param  array{receipts:int, tickets:int, refunds:int, panels:int}  $counts
     */
    public static function badge(string $hub, array $counts): string
    {
        // Receipts keep their own row on the root, so «💳 پرداخت و مالی» counts only the refunds.
        $n = match ($hub) {
            'admin:people' => $counts['tickets'],
            'admin:money' => $counts['refunds'],
            'admin:vpn' => $counts['panels'],
            default => 0,
        };

        return $n > 0 ? ' ('.Num::persian((string) $n).')' : '';
    }
}
