<?php

namespace App\Jobs;

use App\Exceptions\WalletPromisedException;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use App\Support\BulkWalletRun;
use App\Support\Segment;
use App\Support\TelegramSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Zeroes the wallet of every user in a segment — «🗑 صفر کردن همگانی کیف پول» (MassZeroScreen).
 *
 * The one-customer button (UserAdminScreen::zeroWallet) for a whole audience, run the way
 * MassWalletCreditJob runs a mass credit: the root pages the targets and hands each page to a
 * chunk-job, so a killed chunk retries only its own slice, and the admin gets one summary.
 *
 * Each wallet goes through WalletService::zero(): one `adjustment` row for whatever it holds at that
 * moment, under the row lock, and never a balance a hybrid payment is counting on. The batch id rides
 * in the row's meta — not its description, which the customer reads in the mini app's history — so a
 * resumed chunk skips the customers it has already done, and does NOT take a top-up that landed after
 * their zero, which a second plain zero would.
 *
 * `$scope` is the admin's choice on the confirmation: `all` (everyone holding a balance) or `gift`
 * (only wallets the ledger shows the shop filled — see targets()).
 */
class MassWalletZeroJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private const CHUNK = 200;

    /** How many held customers the summary names — enough to act on, short enough to read. */
    private const HELD_NAMED = 20;

    public const SCOPES = ['all', 'gift'];

    /** The customer-visible ledger description; the batch id is in the row's meta. */
    public const DESCRIPTION = 'صفر کردن همگانی موجودی توسط پشتیبانی';

    /** Overridden to 0 on chunk-jobs (see the constructor) so mutex deferrals cannot discard them. */
    public int $tries = 1;

    public int $maxExceptions = 3;

    public int $timeout = 1800;

    /**
     * @param  int[]|null  $userIds  set on chunk-jobs; null on the root dispatch
     */
    public function __construct(
        public int $tenantId,
        public string $segment,
        public string $scope,
        public bool $notify,
        public ?int $adminChatId = null,
        public string $batchId = '',
        public ?array $userIds = null,
    ) {
        $this->batchId = $batchId !== '' ? $batchId : (string) Str::uuid();
        $this->onQueue('bulk');

        if ($userIds !== null) {
            $this->tries = 0;
        }
    }

    /**
     * Who a run zeroes: the segment's members holding a balance, never a reseller, and — for `gift` —
     * only those whose whole balance the ledger shows the shop gave.
     *
     * A reseller's wallet is their working float for their own customers' orders, not a gift; the
     * user card zeroes one if that is really meant.
     *
     * «Shows the shop gave» is a whitelist, because the unsafe mistake is the one that takes paid money
     * as a gift: every credit in the ledger must be one of giftCredit()'s kinds, AND the ledger must add
     * up to the balance. The second half is for a shop that moved here from another bot: ShopImport
     * writes a new customer's moved balance straight onto the row with no ledger entry, so a wallet the
     * ledger does not explain holds money from before this bot's records, whatever it was. A credit
     * kind nobody listed — a new feature's, a hand-made row — reads as not-a-gift and is spared.
     *
     * The confirmation counts this and every chunk re-asks it for its own page, so a customer who
     * topped up between the tap and their turn is not emptied of money a `gift` run promised to leave.
     *
     * @return Builder<BotUser>
     */
    public static function targets(Tenant $tenant, string $segment, string $scope): Builder
    {
        $q = Segment::users($tenant, $segment)
            ->where('wallet_balance', '>', 0)
            ->whereDoesntHave('reseller');

        if ($scope === 'gift') {
            $q->whereDoesntHave('walletTransactions', fn ($t) => $t
                ->where('amount', '>', 0)
                ->whereNot(fn ($g) => self::giftCredit($g)));
            self::ledgerExplainsBalance($q);
        }

        return $q;
    }

    /**
     * Keep only wallets whose ledger adds up to the balance. ShopImport writes a moved-in balance
     * straight onto the row with no ledger entry, so a wallet the ledger does not explain holds money
     * from before this bot's records, whatever it was.
     *
     * @param  Builder<BotUser>  $q
     * @return Builder<BotUser>
     */
    public static function ledgerExplainsBalance(Builder $q): Builder
    {
        $users = $q->getModel()->getTable();
        $ledger = (new WalletTransaction)->getTable();

        return $q->whereRaw("{$users}.wallet_balance = (select coalesce(sum({$ledger}.amount), 0) from {$ledger} where {$ledger}.bot_user_id = {$users}.id)");
    }

    /**
     * The credits that are the shop's own hand-outs: a mass credit, the join and signup gifts, a
     * lottery or raffle win, a referral reward, cashback.
     *
     * Not on it, and so spared by a `gift` run: a top-up, a refund (`refund`, or «عودت سفارش» as an
     * adjustment), a late payment, money another customer transferred in, a removed reseller's
     * credit, an affiliate's commission payout, a gift code (it may have been sold), a balance moved
     * in from another bot, and an admin's single «💰 تنظیم اعتبار» — which is as often a payment taken
     * outside the bot as a gift.
     *
     * Every arm that reads the description also asks it to be present: a NULL description makes
     * `LIKE` unknown, and NOT(unknown) is unknown too — which would have let a row nobody can read
     * count as a gift.
     */
    private static function giftCredit(Builder $g): Builder
    {
        return $g->where('type', 'cashback')
            ->orWhere(fn ($w) => $w->where('type', 'commission')->whereNotNull('description')
                ->where('description', 'like', 'Referral%'))
            ->orWhere(fn ($w) => $w->where('type', 'adjustment')->whereNotNull('description')
                ->where(fn ($d) => $d->whereIn('description', ['Join gift', 'Lottery win'])
                    ->orWhere('description', 'like', 'Mass credit #%')
                    ->orWhere('description', 'like', 'Raffle prize:%')))
            ->orWhere(fn ($w) => $w->where('type', 'topup')->where('description', 'Signup gift'));
    }

    /**
     * How many wallets a run would zero, and how much they hold — one query, for the confirmations.
     *
     * @return array{0: int, 1: int}
     */
    public static function figures(Tenant $tenant, string $segment, string $scope): array
    {
        $row = self::targets($tenant, $segment, $scope)
            ->toBase()
            ->selectRaw('count(*) as users, coalesce(sum(wallet_balance), 0) as total')
            ->first();

        return [(int) ($row->users ?? 0), (int) ($row->total ?? 0)];
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(6);
    }

    /** As MassWalletCreditJob::failed(): a dead chunk still reports in, a dead root tells the admin. */
    public function failed(Throwable $e): void
    {
        $tenant = Tenant::find($this->tenantId);

        if ($this->userIds !== null) {
            Cache::increment($this->key('done'));
            Cache::increment($this->key('failed'), count($this->userIds));
            if ($tenant) {
                $this->maybeReportCompletion($tenant);
            }

            return;
        }

        BulkWalletRun::finish($this->tenantId, $this->batchId);
        if ($tenant && $this->adminChatId) {
            TelegramSender::toTenantChat($tenant, $this->adminChatId, fn ($bot) => $bot->sendMessage(
                text: "⚠️ صفر کردن همگانی کیف پول ناتمام ماند.\n━━━━━━━━━━━━━━\n"
                    ."به‌دلیل خطای فنی، همهٔ کاربران این گروه پردازش نشدند.\n"
                    .'کیف پول‌هایی که صفر شده‌اند همان‌طور می‌مانند؛ برای بقیه، عملیات را دوباره اجرا کنید.',
                chat_id: $this->adminChatId,
            ));
        }
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        if ($this->userIds === null) {
            return [(new WithoutOverlapping('mass-zero:'.$this->tenantId.':'.$this->segment))
                ->dontRelease()
                ->expireAfter(3600)];
        }

        // The same per-shop lock as a mass credit's chunks, so their notices share the shop's one
        // Telegram budget. That a credit and a zero never overlap at all is BulkWalletRun's job.
        return [(new WithoutOverlapping('mass-credit-send:'.$this->tenantId))
            ->releaseAfter(8)
            ->expireAfter(1800)];
    }

    public function handle(WalletService $wallet): void
    {
        $tenant = Tenant::find($this->tenantId);
        if (! $tenant || ! in_array($this->scope, self::SCOPES, true)) {
            return;
        }
        // A shop suspended since the tap: nothing more is zeroed. A chunk still reports in — counted as
        // done — so the run closes and its hold on the shop (BulkWalletRun) is let go.
        if ($tenant->status !== 'active') {
            if ($this->userIds !== null) {
                Cache::increment($this->key('done'));
                $this->maybeReportCompletion($tenant);
            } else {
                BulkWalletRun::finish($this->tenantId, $this->batchId);
            }

            return;
        }

        if ($this->userIds === null) {
            $this->fanOut($tenant);

            return;
        }

        $this->zeroChunk($tenant, $wallet);
    }

    private function fanOut(Tenant $tenant): void
    {
        $ttl = now()->addHours(6);
        if (! Cache::has($this->key('dispatched'))) {
            foreach (['zeroed', 'total', 'held', 'failed', 'notified', 'done', 'dispatched'] as $k) {
                Cache::put($this->key($k), 0, $ttl);
            }
            Cache::put($this->key('held_ids'), [], $ttl);
        }

        self::targets($tenant, $this->segment, $this->scope)
            ->select(['id'])
            ->orderBy('id')
            ->chunkById(self::CHUNK, function ($users) {
                $ids = $users->pluck('id')->map(fn ($i) => (int) $i)->values()->all();
                if ($ids === []) {
                    return;
                }
                Cache::increment($this->key('dispatched'));
                self::dispatch(
                    $this->tenantId, $this->segment, $this->scope, $this->notify,
                    $this->adminChatId, $this->batchId, $ids,
                );
            });

        Cache::put($this->key('sealed'), true, $ttl);
        $this->maybeReportCompletion($tenant);
    }

    private function zeroChunk(Tenant $tenant, WalletService $wallet): void
    {
        // The same gate a single notice passes (WalletService::send): a bot switched off says nothing.
        $bot = $this->notify && $tenant->switch('bot', true) ? TelegramSender::bot($tenant) : null;
        $bucket = (string) $this->tenantId;

        // Re-asked for this page: who still belongs to the segment and the scope, and still holds
        // something. Paged at the root minutes ago is not the same as true now.
        $users = self::targets($tenant, $this->segment, $this->scope)->whereIn('id', $this->userIds)->get();

        $alreadyDone = WalletTransaction::whereIn('bot_user_id', $users->pluck('id'))
            ->where('meta->mass_zero', $this->batchId)
            ->pluck('bot_user_id')
            ->flip();

        $zeroed = 0;
        $total = 0;
        $failed = 0;
        $notified = 0;
        $held = [];

        foreach ($users as $u) {
            if ($alreadyDone->has($u->id)) {
                continue;
            }

            try {
                $txn = $wallet->zero($u, self::DESCRIPTION, meta: ['mass_zero' => $this->batchId]);
            } catch (WalletPromisedException) {
                // A hybrid payment is counting on this balance. Named in the summary, so the admin can
                // settle that payment and zero this one from the user card.
                $held[] = (int) $u->telegram_id;

                continue;
            } catch (Throwable $e) {
                report($e);
                $failed++;

                continue;
            }
            if ($txn === null) {
                continue; // spent in the meantime: nothing left to take
            }

            $taken = abs((int) $txn->amount);
            $zeroed++;
            $total += $taken;

            if ($bot && $u->telegram_id && $u->blocked_bot_at === null) {
                $text = "ℹ️ موجودی کیف پول شما صفر شد.\n➖ مبلغ کسرشده: ".number_format($taken)." تومان\n👛 موجودی جدید: 0 تومان";
                [$outcome] = TelegramSender::send($bucket, fn () => $bot->sendMessage(text: $text, chat_id: (int) $u->telegram_id));
                if ($outcome === 'sent') {
                    $notified++;
                }
            }
        }

        foreach (['zeroed' => $zeroed, 'total' => $total, 'failed' => $failed, 'notified' => $notified, 'held' => count($held)] as $k => $n) {
            if ($n > 0) {
                Cache::increment($this->key($k), $n);
            }
        }
        if ($held !== []) {
            // Chunks of one shop run one at a time (the lock in middleware()), so this read-and-write
            // is not raced by a sibling.
            $named = (array) Cache::get($this->key('held_ids'), []);
            Cache::put($this->key('held_ids'), array_slice([...$named, ...$held], 0, self::HELD_NAMED), now()->addHours(6));
        }
        Cache::increment($this->key('done'));

        $this->maybeReportCompletion($tenant);
    }

    /** The admin's summary, exactly once, when the batch is sealed and every chunk has reported in. */
    private function maybeReportCompletion(Tenant $tenant): void
    {
        if (! Cache::get($this->key('sealed'))) {
            return;
        }

        $dispatched = (int) Cache::get($this->key('dispatched'), 0);
        if ((int) Cache::get($this->key('done'), 0) < $dispatched) {
            return;
        }
        if (! Cache::add($this->key('reported'), true, now()->addHours(6))) {
            return;
        }
        BulkWalletRun::finish($this->tenantId, $this->batchId);

        $count = fn (string $k) => (int) Cache::get($this->key($k), 0);
        $zeroed = $count('zeroed');
        $held = $count('held');
        $failed = $count('failed');
        $heldIds = (array) Cache::get($this->key('held_ids'), []);

        if ($this->adminChatId) {
            $notice = match (true) {
                ! $this->notify => '🔕 به کاربران پیامی داده نشد.',
                $zeroed === 0 => '',
                default => '📨 پیام صفر شدن به '.number_format($count('notified')).' نفر از '.number_format($zeroed).' نفر رسید.',
            };
            TelegramSender::toTenantChat($tenant, $this->adminChatId, fn ($bot) => $bot->sendMessage(
                text: "✅ صفر کردن همگانی کیف پول انجام شد\n━━━━━━━━━━━━━━\n"
                    .'👥 کیف پول‌های صفرشده: '.number_format($zeroed)."\n"
                    .'💰 جمع کسرشده: '.number_format($count('total')).' تومان'
                    .($held > 0
                        ? "\n⏳ صفر نشد (وسط پرداخت ترکیبی): ".number_format($held).' کاربر — '
                            .implode('، ', $heldIds).($held > count($heldIds) ? ' و …' : '')
                            ."\n   بعد از روشن شدن تکلیف آن پرداخت، از کارت همان کاربر صفرش کنید."
                        : '')
                    .($failed > 0 ? "\n⚠️ صفر نشد (خطای فنی): ".number_format($failed).' کاربر؛ عملیات را دوباره اجرا کنید.' : '')
                    .($notice !== '' ? "\n".$notice : ''),
                chat_id: $this->adminChatId,
            ));
        }

        foreach (['zeroed', 'total', 'held', 'failed', 'notified', 'done', 'dispatched', 'sealed', 'held_ids'] as $k) {
            Cache::forget($this->key($k));
        }
    }

    private function key(string $name): string
    {
        return "mzero:{$this->batchId}:{$name}";
    }
}
