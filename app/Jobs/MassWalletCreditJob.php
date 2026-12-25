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
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Raises or lowers the wallet of every user in a segment — «➕ افزایش / ➖ کاهش گروهی کیف پول».
 *
 * A positive `$amount` adds it to each customer; a negative one takes it, and takes it the gentle
 * way: a wallet holding less than the amount loses only what it holds, an empty one is skipped, and
 * nobody ever goes below zero (WalletService::takeUpTo). A reseller's wallet is their working float
 * for their own customers' orders, so a decrease never touches one, and banned customers are never in
 * a segment at all.
 *
 * Fans out like BroadcastMessageJob, and for the same reason. As ONE job walking the whole segment
 * with an inline notify per user, throughput was Telegram's ~28/s: about 100 000 users an hour. Any
 * segment larger than that ran past `timeout` and was SIGKILLed mid-run — and with `tries = 1` it
 * was never resumed, so the batch-marker idempotency built specifically to make a resume safe could
 * never actually be reached. A big shop's mass credit simply half-completed, silently.
 *
 * The root dispatch pages the segment and hands each page to a chunk-job, so a killed chunk retries
 * only its own slice, and the admin still gets exactly one completion summary.
 *
 * ── Each customer exactly once ───────────────────────────────────────────────────────────────
 *
 * A credit leaves `Mass credit #{batch}` in its ledger description; a decrease leaves the batch id in
 * the row's meta (the customer's history must not show it as text). A resumed chunk looks for that
 * marker and skips whoever already has it.
 */
class MassWalletCreditJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private const CHUNK = 200;

    /** What a customer reads next to a decrease in their wallet history. */
    public const DEBIT_DESCRIPTION = 'کاهش همگانی موجودی توسط پشتیبانی';

    /** Overridden to 0 on chunk-jobs (see the constructor) so mutex deferrals cannot discard them. */
    public int $tries = 1;

    /** Only three real errors, however many times the per-tenant mutex defers a chunk. */
    public int $maxExceptions = 3;

    /** A chunk that has to sit out Telegram back-offs can run for minutes. */
    public int $timeout = 1800;

    /**
     * @param  int  $amount  positive adds to every wallet, negative takes up to that much from each
     * @param  int[]|null  $userIds  set on chunk-jobs; null on the root dispatch
     * @param  bool  $notify  tell each customer whose wallet changed (the admin's choice on the confirmation)
     */
    public function __construct(
        public int $tenantId,
        public string $segment,
        public int $amount,
        public ?int $adminChatId = null,
        public string $batchId = '',
        public ?array $userIds = null,
        public bool $notify = true,
    ) {
        // Stable across retries / queue retry_after re-reservation, so a resumed run skips
        // users already handled on the interrupted run instead of crediting them twice.
        $this->batchId = $batchId !== '' ? $batchId : (string) Str::uuid();
        $this->onQueue('bulk');

        if ($userIds !== null) {
            // Deferrals from the mutex consume attempts; unlimited tries plus retryUntil() is what
            // keeps a deferred chunk from being thrown away with its users untouched.
            $this->tries = 0;
        }
    }

    /** A chunk that cannot get through in six hours is abandoned rather than retried forever. */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(6);
    }

    /**
     * A terminal failure, for either half of the fan-out.
     *
     * A dead CHUNK must still report in: the admin's summary fires on `done == dispatched`, so a
     * chunk that never increments `done` suppresses the report for the whole run and leaves the
     * admin unable to tell a finished run from a stalled one.
     *
     * A dead ROOT means the segment was only partly queued. It is not retried — fanOut() re-pages
     * from the start and the batch marker only makes the CHANGES idempotent, not the dispatch — so
     * the admin is told instead. Anyone already handled keeps their new balance; re-running the same
     * batch id is the safe way to finish the job.
     */
    public function failed(Throwable $e): void
    {
        if ($this->userIds !== null) {
            // Whoever of this page was not reached is part of the summary: it used to say «انجام شد» over a page that died.
            $reached = $this->handled(WalletTransaction::whereIn('bot_user_id', $this->userIds))->count();
            Cache::increment("mcredit:{$this->batchId}:failed", max(0, count($this->userIds) - $reached));
            Cache::increment("mcredit:{$this->batchId}:done");
            $tenant = Tenant::find($this->tenantId);
            if ($tenant) {
                $this->maybeReportCompletion($tenant);
            }

            return;
        }

        BulkWalletRun::finish($this->tenantId, $this->batchId);
        $tenant = Tenant::find($this->tenantId);
        if ($tenant && $this->adminChatId) {
            TelegramSender::toTenantChat($tenant, $this->adminChatId, fn ($bot) => $bot->sendMessage(
                text: "⚠️ عملیات همگانی کیف پول ناتمام ماند.\n━━━━━━━━━━━━━━\n"
                    ."به‌دلیل خطای فنی، همهٔ کاربران این گروه پردازش نشدند.\n"
                    .'«ادامه» فقط سراغ بقیه می‌رود؛ کسی دو بار حساب نمی‌شود.',
                chat_id: $this->adminChatId,
                reply_markup: $this->continueButton(),
            ));
        }
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        if ($this->userIds === null) {
            // Root: belt-and-braces against a retry_after re-reservation paging the same segment
            // twice, which would double-dispatch every chunk.
            return [(new WithoutOverlapping('mass-credit:'.$this->tenantId.':'.$this->segment))
                ->dontRelease()
                ->expireAfter(3600)];
        }

        // Chunks: one per tenant at a time. The notifies share the tenant's single ~28/s Telegram
        // budget, so extra workers on the same tenant only block inside the gate — and while they
        // block, every OTHER tenant's bulk work waits behind them.
        return [(new WithoutOverlapping('mass-credit-send:'.$this->tenantId))
            ->releaseAfter(8)
            ->expireAfter(1800)];
    }

    public function handle(WalletService $wallet): void
    {
        $tenant = Tenant::find($this->tenantId);
        if (! $tenant || $this->amount === 0) {
            return;
        }

        // A shop suspended since the tap: nothing more is changed. A chunk still reports in — counted as
        // done — so the run closes and its hold on the shop (BulkWalletRun) is let go.
        if ($tenant->status !== 'active') {
            if ($this->userIds !== null) {
                Cache::increment("mcredit:{$this->batchId}:done");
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

        $this->creditChunk($tenant, $wallet);
    }

    /** Page the segment and hand each page to a chunk-job; memory is one page, never the segment. */
    private function fanOut(Tenant $tenant): void
    {
        $ttl = now()->addHours(6);
        if (! Cache::has("mcredit:{$this->batchId}:dispatched")) {
            foreach (self::COUNTERS as $k) {
                Cache::put("mcredit:{$this->batchId}:$k", 0, $ttl);
            }
        }

        $this->audience($tenant)
            ->select(['id'])
            ->orderBy('id')
            ->chunkById(self::CHUNK, function ($users) {
                $ids = $users->pluck('id')->map(fn ($i) => (int) $i)->values()->all();
                if ($ids === []) {
                    return;
                }
                Cache::increment("mcredit:{$this->batchId}:dispatched");
                self::dispatch(
                    $this->tenantId, $this->segment, $this->amount,
                    $this->adminChatId, $this->batchId, $ids, $this->notify,
                );
            });

        // Chunks run WHILE we are still paging, so completion cannot be a countdown seeded before
        // the total is known: the root seals the batch once every chunk is queued, and whoever sees
        // sealed && done == dispatched last sends the summary — including the root itself, in case
        // the final chunk finished before the seal landed.
        Cache::put("mcredit:{$this->batchId}:sealed", true, $ttl);
        $this->maybeReportCompletion($tenant);
    }

    /**
     * The ledger rows this batch has already written, among the given ones.
     *
     * @param  Builder<WalletTransaction>  $rows
     * @return Builder<WalletTransaction>
     */
    private function handled(Builder $rows): Builder
    {
        return $this->amount < 0
            ? $rows->where('meta->mass_wallet', $this->batchId)
            : $rows->where('description', 'Mass credit #'.$this->batchId);
    }

    /** Change one page of users and tell each of them (when asked to), then report the page in. */
    private function creditChunk(Tenant $tenant, WalletService $wallet): void
    {
        $bot = $this->notify && $tenant->switch('bot', true) ? TelegramSender::bot($tenant) : null;
        $bucket = (string) $this->tenantId;
        $debit = $this->amount < 0;

        // A decrease re-asks who is eligible for this page — a customer banned, a wallet emptied, a
        // reseller appointed since the confirmation. A credit keeps its plain page.
        $users = $debit
            ? $this->audience($tenant)->whereIn('bot_users.id', $this->userIds)->get()
            : BotUser::where('tenant_id', $this->tenantId)->whereIn('id', $this->userIds)->get();

        // One resume-check for the whole chunk instead of one SELECT per user: the cost no longer
        // grows with the size of the ledger.
        $alreadyDone = $this->handled(WalletTransaction::whereIn('bot_user_id', $users->pluck('id')))
            ->pluck('bot_user_id')
            ->flip();

        $changed = 0;
        $short = 0;
        $capped = 0;
        $taken = 0;
        $notified = 0;
        $failed = 0;

        foreach ($users as $u) {
            if ($alreadyDone->has($u->id)) {
                continue; // already applied to this user on an earlier run of this batch
            }

            try {
                if ($debit) {
                    $txn = $wallet->takeUpTo($u, abs($this->amount), self::DEBIT_DESCRIPTION, ['mass_wallet' => $this->batchId]);
                    if ($txn === null) {
                        $short++; // emptied in the meantime: nothing to take

                        continue;
                    }
                    if (abs((int) $txn->amount) < abs($this->amount)) {
                        $capped++;
                    }
                    $taken += abs((int) $txn->amount);
                } else {
                    $txn = $wallet->credit($u, $this->amount, 'adjustment', 'Mass credit #'.$this->batchId);
                }
                $changed++;
            } catch (WalletPromisedException) {
                $short++; // a hybrid payment is counting on this balance: left alone, like the bulk zero does

                continue;
            } catch (Throwable $e) {
                report($e);
                $failed++;

                continue;
            }

            // Changed either way — it is their money — but a customer who blocked the bot is not
            // sent the notice: it cannot arrive, and the refused call spends the shared budget.
            if ($bot && $u->telegram_id && $u->blocked_bot_at === null) {
                $balance = number_format((int) $txn->balance_after);
                $applied = number_format(abs((int) $txn->amount));
                $text = $debit
                    ? "ℹ️ موجودی کیف پول شما اصلاح شد.\n➖ مبلغ کسرشده: {$applied} تومان\n👛 موجودی جدید: {$balance} تومان"
                    : "🎁 کیف پول شما شارژ شد.\n➕ مبلغ افزوده‌شده: {$applied} تومان\n👛 موجودی جدید: {$balance} تومان";
                // Shares the tenant's global send budget with broadcasts, and survives a 429
                // instead of dropping the notice for a customer whose balance really did change.
                [$outcome] = TelegramSender::send($bucket, fn () => $bot->sendMessage(text: $text, chat_id: (int) $u->telegram_id));
                if ($outcome === 'sent') {
                    $notified++;
                }
            }
        }

        foreach (['credited' => $changed, 'short' => $short, 'capped' => $capped, 'taken' => $taken, 'notified' => $notified, 'failed' => $failed] as $k => $n) {
            if ($n > 0) {
                Cache::increment("mcredit:{$this->batchId}:$k", $n);
            }
        }
        Cache::increment("mcredit:{$this->batchId}:done");

        $this->maybeReportCompletion($tenant);
    }

    /**
     * Send the admin's summary exactly once, when the batch is sealed and every chunk has reported
     * in. The Cache::add lock is what makes "exactly once" hold across workers.
     */
    private function maybeReportCompletion(Tenant $tenant): void
    {
        if (! Cache::get("mcredit:{$this->batchId}:sealed")) {
            return;
        }

        $dispatched = (int) Cache::get("mcredit:{$this->batchId}:dispatched", 0);
        if ((int) Cache::get("mcredit:{$this->batchId}:done", 0) < $dispatched) {
            return; // chunks still running
        }
        if (! Cache::add("mcredit:{$this->batchId}:reported", true, now()->addHours(6))) {
            return; // someone else already sent it
        }
        BulkWalletRun::finish($this->tenantId, $this->batchId);

        if (! $this->adminChatId) {
            $this->forgetBatch();

            return;
        }

        $count = (int) Cache::get("mcredit:{$this->batchId}:credited", 0);
        $short = (int) Cache::get("mcredit:{$this->batchId}:short", 0);
        $capped = (int) Cache::get("mcredit:{$this->batchId}:capped", 0);
        $taken = (int) Cache::get("mcredit:{$this->batchId}:taken", 0);
        $notified = (int) Cache::get("mcredit:{$this->batchId}:notified", 0);

        // Some wallets were not reached. «انجام شد» hid that, and a second run from scratch would change everybody else twice:
        // the batch id is kept, so «ادامه» goes only to those left.
        $failed = (int) Cache::get("mcredit:{$this->batchId}:failed", 0);
        [$mark, $end] = $failed > 0 ? ['⚠️', 'ناقص ماند'] : ['✅', 'انجام شد'];

        if ($this->amount > 0) {
            $text = "{$mark} افزایش گروهی کیف پول {$end}\n━━━━━━━━━━━━━━\n👥 تعداد کاربران: ".number_format($count)
                ."\n💰 مبلغ افزوده‌شده برای هر کاربر: ".number_format($this->amount).' تومان';
        } else {
            $text = "{$mark} کاهش گروهی کیف پول {$end}\n━━━━━━━━━━━━━━\n👥 کیف پول‌های کم‌شده: ".number_format($count)
                ."\n💰 جمع کسرشده: ".number_format($taken).' تومان'
                .($capped > 0 ? "\n✂️ کمتر از مبلغ کامل کسر شد (موجودی کمتر بود): ".number_format($capped).' نفر' : '')
                .($short > 0 ? "\n⏭ کسر نشد (کیف پول خالی یا وسط پرداخت ترکیبی): ".number_format($short).' نفر' : '');
        }
        $text .= match (true) {
            ! $this->notify => "\n🔕 به کاربران پیامی داده نشد.",
            $count === 0 => '',
            default => "\n📨 پیام به ".number_format($notified).' نفر از '.number_format($count).' نفر رسید.',
        };

        if ($failed > 0) {
            $text .= "\n❗️ به‌خاطر خطای فنی انجام نشد: ".number_format($failed)." نفر\n\n«ادامه» فقط سراغ همین‌ها می‌رود؛ کسی دو بار حساب نمی‌شود.";
        }

        TelegramSender::toTenantChat($tenant, $this->adminChatId, fn ($bot) => $bot->sendMessage(
            text: $text,
            chat_id: $this->adminChatId,
            reply_markup: $failed > 0 ? $this->continueButton() : null,
        ));

        $this->forgetBatch(resumable: $failed > 0);
    }

    /** `$resumable`: some wallets were not reached, so «ادامه» may run the same batch again. */
    private function forgetBatch(bool $resumable = false): void
    {
        foreach (self::COUNTERS as $k) {
            Cache::forget("mcredit:{$this->batchId}:$k");
        }
        Cache::forget("mcredit:{$this->batchId}:sealed");
        if ($resumable) {
            Cache::forget("mcredit:{$this->batchId}:reported"); // the second round reports as well
        }
    }

    private const COUNTERS = ['credited', 'short', 'capped', 'taken', 'notified', 'failed', 'done', 'dispatched'];

    /**
     * Who a decrease reaches: the segment's members holding a balance, never a reseller (their wallet
     * is their working float for their own customers' orders; the user card does one if it is really
     * meant) and — by the segment itself — never a banned customer.
     *
     * The confirmation counts this and every chunk re-asks it for its own page.
     *
     * @return Builder<BotUser>
     */
    public static function decreaseTargets(Tenant $tenant, string $segment): Builder
    {
        return Segment::users($tenant, $segment)
            ->where('bot_users.wallet_balance', '>', 0)
            ->whereDoesntHave('reseller');
    }

    /**
     * What a decrease of `$amount` would do, for the confirmation: how many customers lose all of it,
     * how many only what they hold, how many are skipped, and the total taken.
     *
     * @return array{members: int, full: int, partial: int, skipped: int, total: int}
     */
    public static function decreaseFigures(Tenant $tenant, string $segment, int $amount): array
    {
        $amount = abs($amount);
        $members = Segment::users($tenant, $segment)->whereDoesntHave('reseller')->count();

        $row = self::decreaseTargets($tenant, $segment)
            ->toBase()
            ->selectRaw(
                'coalesce(sum(case when bot_users.wallet_balance >= ? then 1 else 0 end), 0) as n_full, '
                .'coalesce(sum(case when bot_users.wallet_balance < ? then 1 else 0 end), 0) as n_partial, '
                .'coalesce(sum(case when bot_users.wallet_balance >= ? then ? else bot_users.wallet_balance end), 0) as taken',
                [$amount, $amount, $amount, $amount],
            )
            ->first();

        $full = (int) ($row->n_full ?? 0);
        $partial = (int) ($row->n_partial ?? 0);

        return [
            'members' => $members,
            'full' => $full,
            'partial' => $partial,
            'skipped' => max(0, $members - $full - $partial),
            'total' => (int) ($row->taken ?? 0),
        ];
    }

    /** @return Builder<BotUser> */
    private function audience(Tenant $tenant): Builder
    {
        return $this->amount < 0
            ? self::decreaseTargets($tenant, $this->segment)
            : Segment::users($tenant, $this->segment);
    }

    /**
     * «🔁 ادامه برای بقیه». The button carries the batch itself: found by group and amount, a run continued after its
     * six hours, or a second gift of the same amount, got the wrong one, and everybody was credited twice or almost
     * nobody at all. The ledger marker is the batch id, so continuing it can never count a customer twice.
     */
    private function continueButton(): InlineKeyboardMarkup
    {
        Cache::put(self::leftKey($this->tenantId, $this->batchId), ['segment' => $this->segment, 'amount' => $this->amount, 'notify' => $this->notify], now()->addDay());

        return new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('🔁 ادامه برای بقیه', callback_data: "mccont:{$this->batchId}"));
    }

    private static function leftKey(int $tenantId, string $batchId): string
    {
        return "mcredit:left:{$tenantId}:{$batchId}";
    }

    /** @return array{segment: string, amount: int, notify: bool}|null what an unfinished run still has to do; null when it has nothing left */
    public static function unfinished(int $tenantId, string $batchId): ?array
    {
        $left = Cache::get(self::leftKey($tenantId, $batchId));

        return is_array($left) ? $left : null;
    }

    public static function continued(int $tenantId, string $batchId): void
    {
        Cache::forget(self::leftKey($tenantId, $batchId));
    }
}
