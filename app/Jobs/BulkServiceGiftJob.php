<?php

namespace App\Jobs;

use App\Models\Account;
use App\Models\Order;
use App\Models\Tenant;
use App\Support\AdminNotifier;
use App\Support\FixedTerms;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

/**
 * Marketing: gift extra volume or extra time to every live service at once — across the whole
 * shop or just one server (هدیه گروهی سرویس).
 *
 * Each service gets its own zero-cost, already-paid top-up order, so the gift rides the exact
 * same tested add-traffic / add-time path as a paid upgrade (panel push included) instead of a
 * second, parallel implementation. The customer DM comes from ProvisionAccountJob; the admin
 * gets ONE summary from here rather than N zero-amount sale alerts.
 */
class BulkServiceGiftJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    /** Large shops + the per-account panel call can run for minutes; don't get SIGKILLed mid-run. */
    public int $timeout = 3600;

    public const KINDS = ['gb', 'days'];

    public function __construct(
        public int $tenantId,
        /** 'all' or a panel id */
        public string $scope,
        /** 'gb' | 'days' */
        public string $kind,
        public int $amount,
        public ?int $adminChatId = null,
        public string $batchId = '',
    ) {
        // Stable across a retry / queue re-reservation, so a resumed run skips the services it
        // already gifted instead of handing out the bonus twice.
        $this->batchId = $batchId !== '' ? $batchId : (string) Str::uuid();
        $this->onQueue('bulk');
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('bulk-gift:'.$this->tenantId))->dontRelease()->expireAfter(3600)];
    }

    /**
     * Live services a bulk gift can actually be applied to. Shared by the admin preview and the
     * run itself so the number the seller confirms is the number that gets gifted.
     *
     * Excluded: pool-sold configs (no panel to extend), services on a down panel (the push would
     * fail), banned customers, and trials/emergency configs — those are deliberately short-lived
     * freebies, and gifting them a month would quietly turn them into free services.
     */
    public static function targets(Tenant $tenant, string $scope): Builder
    {
        return Account::query()
            ->where('accounts.tenant_id', $tenant->id)
            ->whereIn('accounts.status', ['active', 'limited'])
            ->whereNotNull('accounts.panel_id')
            ->when($scope !== 'all', fn ($q) => $q->where('accounts.panel_id', (int) $scope))
            ->whereHas('panel', fn ($q) => $q->where('status', 'active'))
            ->whereHas('botUser', fn ($q) => $q->where('is_banned', false))
            ->where(fn ($q) => $q->whereNull('accounts.meta->trial')->orWhere('accounts.meta->trial', false))
            ->where(fn ($q) => $q->whereNull('accounts.meta->emergency')->orWhere('accounts.meta->emergency', false));
    }

    public function handle(): void
    {
        $tenant = Tenant::find($this->tenantId);
        if (! $tenant || $this->amount <= 0 || ! in_array($this->kind, self::KINDS, true)) {
            return;
        }

        $metaKey = $this->kind === 'gb' ? 'add_gb' : 'add_days';
        $granted = 0;

        // Resume-safety used to cost one JSON query PER ACCOUNT — and `meta->…` cannot use an
        // index, so each one scanned the tenant's whole orders table. On a shop with 10 000 live
        // services that is 10 000 full scans; the campaign spent longer deciding what it had
        // already done than doing it. The batch id is unique per run, so the same answer comes
        // from ONE scan up front (empty on a fresh run) held as a set.
        $alreadyGifted = $this->giftedAccountIds();

        self::targets($tenant, $this->scope)
            ->orderBy('accounts.id')
            ->chunkById(200, function ($accounts) use ($tenant, $metaKey, $alreadyGifted, &$granted) {
                $jobs = [];

                foreach ($accounts as $account) {
                    try {
                        if (isset($alreadyGifted[$account->id])) {
                            continue;
                        }
                        // Free days cannot go on a group/profile service: the panel's plan sets its length.
                        if ($this->kind === 'days' && FixedTerms::partialTimeBlocked($account)) {
                            continue;
                        }

                        $order = Order::create([
                            'tenant_id' => $tenant->id,
                            'bot_user_id' => $account->bot_user_id,
                            'plan_id' => null,
                            'type' => 'topup',
                            'status' => 'paid',
                            'amount' => 0,
                            'currency' => $tenant->currency ?? 'IRT',
                            'meta' => [
                                'account_id' => $account->id,
                                $metaKey => $this->amount,
                                'bulk_gift' => true,
                                'bulk_gift_batch' => $this->batchId,
                            ],
                        ]);
                        // Onto `bulk`: a 10 000-service campaign must not sit in front of the
                        // customer who paid thirty seconds ago.
                        $jobs[] = (new ProvisionAccountJob($order->id))->onQueue('bulk');
                        $granted++;
                    } catch (Throwable $e) {
                        report($e); // one bad service must not abort the whole campaign
                    }
                }

                // One bulk push per chunk instead of a round-trip to the queue per service.
                if ($jobs !== []) {
                    Queue::bulk($jobs, '', 'bulk');
                }
            }, 'accounts.id', 'id');

        $this->reportToAdmin($tenant, $granted);
    }

    /**
     * Account ids this batch already gifted, as a lookup set. Only a resumed run finds anything;
     * a fresh run pays for a single query.
     *
     * @return array<int, true>
     */
    private function giftedAccountIds(): array
    {
        $ids = [];

        Order::where('tenant_id', $this->tenantId)
            ->where('meta->bulk_gift_batch', $this->batchId)
            ->orderBy('id')
            ->chunk(1000, function ($orders) use (&$ids) {
                foreach ($orders as $order) {
                    if ($accountId = (int) ($order->meta['account_id'] ?? 0)) {
                        $ids[$accountId] = true;
                    }
                }
            });

        return $ids;
    }

    private function reportToAdmin(Tenant $tenant, int $granted): void
    {
        $unit = $this->kind === 'gb' ? 'گیگابایت' : 'روز';
        $where = $this->scope === 'all'
            ? 'همه پنل‌ها'
            : ('پنل «'.(optional($tenant->panels()->find((int) $this->scope))->name ?? $this->scope).'»');

        $text = "🎁 هدیه گروهی انجام شد\n━━━━━━━━━━━━━━\n"
            ."🎯 دامنه: {$where}\n"
            ."📦 هدیه: {$this->amount} {$unit} برای هر سرویس\n"
            ."✅ تعداد سرویس‌های هدیه‌گرفته: {$granted}";

        if ($this->adminChatId) {
            AdminNotifier::sendTo($tenant, (int) $this->adminChatId, $text);

            return;
        }
        AdminNotifier::send($tenant, $text, stream: 'reports', scope: 'marketing');
    }
}
