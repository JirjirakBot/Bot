<?php

namespace App\Jobs;

use App\Models\Account;
use App\Models\Panel;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;
use App\Services\MeteredBilling;
use App\Services\Provisioning\ProvisioningService;
use App\Support\AdminNotifier;
use App\Support\Jalali;
use App\Support\NextPlanRenewal;
use App\Support\NoticeAction;
use App\Support\NoticeLedger;
use App\Support\ServiceKeyboard;
use App\Support\ServiceWayForward;
use App\Support\TelegramSender;
use App\Support\TrafficAlerts;
use App\Support\Ui;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Pulls fresh traffic/status for one panel's accounts.
 *
 * Split out of bot:sync-accounts so panels sync IN PARALLEL. The command used to walk a single
 * global list of 200 accounts every 30 minutes, one panel API call after another in one process:
 * a shop with 10 000 services needed 50 runs — 25 hours — for one full pass, so usage figures and
 * the 80/95/100% quota warnings ran a day behind exactly the tenants that most needed them.
 * One job per panel means the wall-clock is the slowest single panel, not the sum of all of them.
 */
class SyncPanelAccountsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Two, and only for the run that was cut off from OUTSIDE.
     *
     * A worker that dies under a job — a deploy that stops the container mid-run, the kernel, PHP's
     * memory limit — leaves it reserved in Redis, and Redis hands it out again once `retry_after`
     * has passed. With one try that second delivery was refused as «has been attempted too many
     * times», 65 minutes after the fact and with nothing in it about why: a handful of those in a week,
     * every one exactly 3,900 seconds after it was queued. The pass itself is
     * idempotent and due every ten minutes anyway, so the second delivery simply runs it — and says
     * so in the log, where an interruption belongs. A job that dies twice still fails loudly.
     *
     * What one try was FOR is kept by the two lines below: an exception still fails the job on the
     * spot (`maxExceptions`), and so does running past the timeout (`failOnTimeout`).
     */
    public int $tries = 2;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout = 900;

    /**
     * How long one run keeps paging. Well inside the ten-minute schedule, so a slow panel's run has
     * ended before the next one is due instead of queueing behind it — the next is dropped, not
     * queued, while this one holds the panel's lock. A panel that needs longer continues from where
     * it stopped, oldest first.
     */
    private const BUDGET_SECONDS = 480;

    /** How long after expiry a service is still swept — long enough for a late renewal in the panel. */
    private const EXPIRED_WINDOW_DAYS = 30;

    /**
     * @param  bool  $heldOnly  Look only at accounts waiting for their first connection.
     */
    public function __construct(public int $panelId, public int $limit = 500, public bool $heldOnly = false)
    {
        // Its own queue and workers, not `bulk`: a large broadcast there held every sync behind it.
        // The held sweep is the exception: small, every two minutes, and somebody is waiting to be told
        // their service started — behind a ten-minute full pass on `sync` it would lose exactly the
        // minutes it exists to save.
        $this->onQueue($heldOnly ? 'default' : 'sync');
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        // Two overlapping passes over the same panel would just re-ask it the same questions.
        //
        // The held sweep gets its own key on purpose. It is small and time-sensitive — somebody is
        // waiting to be told their service started — so making it queue behind a ten-minute full
        // page of the same panel would give back exactly the delay it exists to remove. Both passes
        // only read the panel and write what it says, so an overlap is harmless.
        $key = $this->heldOnly ? 'sync-panel-held:' : 'sync-panel:';

        return [(new WithoutOverlapping($key.$this->panelId))->dontRelease()->expireAfter(900)];
    }

    public function handle(PanelAdapterFactory $factory): void
    {
        // Also guarded here, not only in the dispatching sweeps: a job queued before the shop was
        // suspended is still on the queue afterwards, and the panel of a suspended shop is usually
        // a server whose DNS record is already gone — so running it burns a connect timeout per
        // request and ends by notifying through a bot token the owner revoked. Same rule as
        // CheckPanelHealthJob.
        $panel = Panel::with('tenant')->find($this->panelId);
        if (! $panel || $panel->status !== 'active' || $panel->tenant?->status !== 'active') {
            return;
        }
        if ($this->attempts() > 1) {
            Log::warning('Panel sync is running again after an interrupted run', [
                'panel_id' => $panel->id, 'tenant_id' => $panel->tenant_id, 'attempt' => $this->attempts(),
            ]);
        }
        try {
            $adapter = $factory->make($panel);
        } catch (Throwable $e) {
            report($e);

            return;
        }

        // Oldest-synced first, so every account is reached in turn rather than the same
        // head of the list being refreshed forever.
        //
        // A plain ORDER BY last_sync_at already puts never-synced accounts first: both MySQL and
        // sqlite sort NULLs before all other values in ascending order. The old
        // `orderByRaw('last_sync_at IS NULL DESC')` was therefore redundant — and, being an
        // expression, it forced a filesort of every account on the panel that the
        // (panel_id, last_sync_at) index now serves in order, letting the LIMIT stop early.
        // `order.plan` is eager-loaded for the metered meter, which asks every account whether its
        // plan bills by the gigabyte. Without it that is TWO lazy queries per account — up to a
        // thousand extra round-trips on a 500-account page, on the busiest job in the app.
        $due = fn (array $seen) => Account::with(['tenant', 'botUser', 'order.plan'])
            ->where('panel_id', $panel->id)
            // Not only the live ones. A service the panel switched off, or one that ran out, can come
            // back WITHOUT the bot: the seller adds volume or extends it in the panel's own UI. Left
            // out of the sweep, it read «غیرفعال» or «منقضی» in the bot for ever while the customer
            // was connected. Expired ones are swept for a month — older than that is history.
            ->where(fn ($q) => $q->whereIn('status', ['active', 'limited', 'disabled'])
                ->orWhere(fn ($q) => $q->where('status', 'expired')
                    ->where('expires_at', '>', now()->subDays(self::EXPIRED_WINDOW_DAYS))))
            // A held account is the one case where the app is waiting on a specific event rather than
            // refreshing figures, so it is swept on its own much shorter cycle. Served by
            // accounts_held_expires_idx; held accounts are a small minority of any panel.
            ->when($this->heldOnly, fn ($q) => $q->where('starts_on_first_use', true))
            // Never the same account twice in one run. An account the panel no longer has keeps its
            // old last_sync_at, so without this it would head every page of the run and collect a
            // «missing» strike per page — three pages, and a blip reads as a vanished service.
            ->when($seen !== [], fn ($q) => $q->whereNotIn('id', $seen));
        // Accounts the panel is currently answering for come first; the ones it has lately NOT known
        // (missing_strikes > 0) queue behind them. An account the panel does not have never gets a
        // fresh last_sync_at, so by that order alone it led every page of every run for ever: a
        // migration that imported 531 services the panel never had filled the first page on each
        // pass, and on a panel too slow to finish inside the budget the live customers behind them
        // were the ones left unread. Two queries rather than one ORDER BY missing_strikes, so each
        // still walks the (panel_id, last_sync_at) index in order and stops at the LIMIT.
        $page = function (array $seen) use ($due) {
            $rows = $due($seen)->where('missing_strikes', 0)->orderBy('last_sync_at')->limit($this->limit)->get();

            return $rows->count() >= $this->limit ? $rows : $rows->concat(
                $due($seen)->where('missing_strikes', '>', 0)->orderBy('last_sync_at')
                    ->limit($this->limit - $rows->count())->get(),
            );
        };

        // Who is online is one answer for the whole panel, not one per page.
        $onlineIds = $this->onlineIds($adapter);

        // The WHOLE panel each run, a page at a time — not one page per run.
        //
        // «کاربرم حجم تمام کرده ولی توی ربات براش زده دو گیگ داره … حتی از سرور هم حذف شده بود اما
        // توی ربات زده بود فعال». One 500-account page per half hour meant a panel with 3 500
        // services took seven runs — three and a half hours — for one pass: usage that far behind,
        // and a deleted service needing three passes, over ten hours, to be noticed as gone. Now a
        // run keeps paging until every account has been asked about, inside a time budget that ends
        // well before the next run is due; a panel too slow for the budget continues from where it
        // stopped, oldest first, exactly as before.
        $seen = [];
        $this->runAsked = 0;
        $this->runDescribed = 0;
        $this->deferredMisses = [];
        $this->neverConfirmed = [];
        $deadline = microtime(true) + self::BUDGET_SECONDS;
        // And never more pages than the panel has accounts for: the run is bounded by its own size,
        // not only by the clock, so no fault in the paging can keep it asking the panel for ten minutes.
        $pagesLeft = (int) ceil($due([])->count() / max(1, $this->limit));

        do {
            $accounts = $page($seen);
            if ($accounts->isEmpty()) {
                break;
            }
            array_push($seen, ...$accounts->modelKeys());

            $read = $this->syncPage($panel, $adapter, $accounts, $onlineIds);
            if (! $read) {
                break;   // the panel refused the bulk read; the next run tries again
            }
        } while (--$pagesLeft > 0 && $accounts->count() >= $this->limit && microtime(true) < $deadline);

        $this->settleDeferredMisses($panel);
        $this->reportNeverConfirmed($panel);
    }

    /** Accounts this run asked the panel about, and how many of them its bulk reads described. */
    private int $runAsked = 0;

    private int $runDescribed = 0;

    /**
     * Absences on pages that described nobody, held until the run can say whether the panel was
     * answering at all. See syncPage().
     *
     * @var list<Account>
     */
    private array $deferredMisses = [];

    /**
     * Decide, once per RUN, whether a page of absences was the panel answering or the panel failing.
     *
     * The run is the unit that can tell. A page the panel described none of is either a panel that
     * is not answering (a dead token, a proxy in the way, a list that comes back empty) or a page of
     * accounts the panel genuinely does not have — and the only thing that separates the two is
     * whether the panel described anybody ELSE in the same run. It used to be decided per page, so a
     * panel reading 287 accounts fine on page two could never convict the 500 on page one: on
     * production 531 migrated services the panel had never held stayed «active» for ever, their page
     * «described none» on every pass.
     *
     * So: if the run described anyone, every held absence counts, under the usual three-strike rule.
     * If it described nobody and asked about more than MASS_MISS_FLOOR accounts, that is a fault and
     * nobody is accused. A run that small is genuinely ambiguous — one deleted service looks exactly
     * like a failed read — and is left to the strike rule, as before.
     */
    private function settleDeferredMisses(Panel $panel): void
    {
        if ($this->deferredMisses === []) {
            return;
        }

        if ($this->runDescribed === 0 && $this->runAsked > self::MASS_MISS_FLOOR) {
            report(new RuntimeException(sprintf(
                'panel #%d described none of %d accounts this run; skipping vanished-account detection.',
                $panel->id,
                $this->runAsked,
            )));
        } else {
            foreach ($this->deferredMisses as $account) {
                $this->markMissing($account);
            }
        }

        $this->deferredMisses = [];
    }

    /**
     * One page: read it from the panel in bulk, then write what the panel said about each account.
     *
     * @param  Collection<int, Account>  $accounts
     * @param  list<string>  $onlineIds
     * @return bool false when the bulk read failed and the run should stop
     */
    private function syncPage(Panel $panel, PanelAdapter $adapter, Collection $accounts, array $onlineIds): bool
    {
        // One bulk read for the whole page instead of getAccount() per account. On 3x-ui that
        // collapses two HTTP round-trips per account into a single request for all of them, which
        // is what decides how far behind a big panel's usage figures run.
        //
        // Guarded, because collapsing the reads also collapsed the blast radius of a failure: the
        // old per-account loop lost one account when a call threw, whereas one throw here loses the
        // whole page — and with tries = 1 that page then waits for the next run.
        try {
            $results = $adapter->getAccounts(
                $accounts->pluck('external_id')->filter()->values()->all(),
            );
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        // A read that described nothing is either the panel not answering — a dead token, a proxy in
        // the way, a fork whose shape we do not understand — or a page of accounts it genuinely does
        // not have. Counting misses on the first would mark every customer on the panel as vanished
        // from one bad response; refusing to count them on the second is how 531 services that were
        // never on the panel stayed «active» for ever. Which one it is, the RUN decides: once the
        // panel has described anybody in this run it is answering, and its silence about this page
        // is an answer too. Until then the absences are held — see settleDeferredMisses().
        $this->runAsked += $accounts->count();
        $this->runDescribed += count($results);
        $holdMisses = $results === [] && $this->runDescribed === 0;

        // Ids the adapter could not READ, which is a different fact from ids it read and did not
        // find. They used to be the same fact — a read that threw was reported to the log and then
        // simply left out of the result, and «left out of the result» is exactly what a deleted
        // account looks like. So a mis-routed path, a proxy 502 or a timeout was counted as an
        // absence, and three of those in a row told the shop a customer's service had vanished from
        // the panel while the seller was looking straight at it. See PanelAdapter::unreadable().
        $unreadable = [];
        try {
            $unreadable = array_fill_keys($adapter->unreadable(), true);
        } catch (Throwable $e) {
            report($e);   // an adapter that cannot answer is treated as «nothing failed», as before
        }
        if ($unreadable !== []) {
            report(new RuntimeException(sprintf(
                'panel #%d could not be asked about %d of %d accounts; they are not counted as missing.',
                $panel->id,
                count($unreadable),
                $accounts->count(),
            )));
        }

        foreach ($accounts as $account) {
            $r = $results[$account->external_id] ?? null;
            if ($r === null) {
                // The panel does not know this account. Counted rather than concluded — see the
                // `track_vanished_accounts` migration for why one pass is never enough.
                //
                // Unless we never got an answer about it: an absence we could not verify is not
                // evidence of anything, and the strike count is deliberately left ALONE rather than
                // reset — a panel flapping between refusing the read and answering «gone» should
                // still reach the alert eventually, just never on the strength of the refusals.
                // Only a service that is supposed to be LIVE is accused of vanishing. An expired or
                // disabled one gone from the panel is usually the cleanup cron doing its job, and
                // «👻 سرویسی ناپدید شده» about it would be the seller told about their own tidy-up.
                if (! isset($unreadable[$account->external_id])
                    && in_array($account->status, ['active', 'limited'], true)) {
                    if ($holdMisses) {
                        $this->deferredMisses[] = $account;
                    } else {
                        $this->markMissing($account);
                    }
                }

                continue;
            }

            // Seen. Any earlier absence was transient, so the count goes back to zero rather than
            // decaying — «three passes in a row» has to mean in a row.
            if ((int) $account->missing_strikes > 0) {
                $account->forceFill(['missing_strikes' => 0, 'missing_since' => null])->save();
            }

            // What the account was BEFORE this pass. The follow-ups below — usage warnings, metered
            // billing, sharing detection — were only ever run for live services, and a disabled or
            // expired one now being swept must not start receiving «۱۰۰٪ حجم مصرف شد».
            $wasLive = in_array($account->status, ['active', 'limited'], true);

            // Captured before the update overwrites them — the usage delta between two passes is
            // what the traffic-velocity signal is measured from.
            $previousBytes = $account->used_traffic_bytes === null ? null : (int) $account->used_traffic_bytes;
            // Set while this pass holds the «started» claim but has not yet written what it means.
            $claimedStart = false;

            try {
                $panelSub = ($r->subscriptionUrl && str_starts_with($r->subscriptionUrl, 'http'))
                    ? $r->subscriptionUrl : $account->subscription_url;
                // A held account's clock starts the moment the customer first connects, and only the
                // panel witnesses that. This sweep is where the app finds out: the panel stops
                // reporting «not started» and hands over a real expiry, so that is what flips the
                // flag and fills in the date.
                //
                // The flag has to be written on every pass rather than only when it changes: a
                // `?? $account->expires_at` fallback would otherwise keep a stale expiry alive on an
                // account the panel has since put back on hold.
                $started = ! $r->notStarted && $account->starts_on_first_use && $r->expiresAt !== null;
                // …and «started» is claimed in the database, not read off this pass's copy. The held
                // sweep (every two minutes) and the full one (a page of hundreds, minutes long) can both
                // hold this account with the flag still set; whichever flips it first tells the
                // customer, and the other one finds nothing to flip.
                if ($started) {
                    $started = $claimedStart = Account::whereKey($account->id)->where('starts_on_first_use', true)
                        ->update(['starts_on_first_use' => false]) === 1;
                }

                // A metered account's panel limit is the wallet ceiling MeteredBilling writes, not a
                // quota the customer bought. Reading it back into data_limit_gb would put a
                // pay-as-you-go service in front of every usage bar and «۸۰٪ حجم مصرف شد» notice in
                // the product, counting down a plan that does not exist.
                $metered = MeteredBilling::isMetered($account->order?->plan);

                // Pushed FORWARD on the panel — the seller extended the customer in the panel's own UI,
                // or another bot sharing the panel renewed it. The bot's own renewals clear the
                // expiry reminders already sent (ProvisioningService); this one has to as well, or the
                // customer who got «۳ روز / ۱ روز مانده» last month is told nothing at all before the
                // new date — every offset already reads as «sent». An hour of slack, so a panel that
                // reports the same moment a little differently is not mistaken for an extension.
                $previousExpiry = $account->expires_at;
                $newExpiry = $r->notStarted ? null : ($r->expiresAt ?? $previousExpiry);
                $extended = $previousExpiry !== null && $newExpiry !== null
                    && $newExpiry->gt($previousExpiry->copy()->addHour());

                $account->update([
                    'used_traffic_bytes' => $r->usedTrafficBytes,
                    'data_limit_gb' => $metered ? null : ($r->dataLimitGb ?? $account->data_limit_gb),
                    'expires_at' => $r->notStarted ? null : ($r->expiresAt ?? $account->expires_at),
                    'starts_on_first_use' => $r->notStarted,
                    'hold_days' => $r->holdDays ?? $account->hold_days,
                    // The cap the PANEL is enforcing, when it says. The bot is not the only writer:
                    // a seller who raises a customer's connection limit in the panel's own UI left
                    // this column behind, and everything that reads it then spoke about a number
                    // nobody enforces — the doctor's «سقف اتصال هم‌زمان این سرویس N است», the
                    // sharing threshold computed from a stale base, and «خرید کاربر اضافه» adding
                    // its extras on top of it. Null is «this panel cannot tell us» and keeps what
                    // we sold, which is the only safe answer on the families that have no such
                    // field at all.
                    'ip_limit' => $r->ipLimit ?? $account->ip_limit,
                    'status' => self::statusFrom($r->status, (string) $account->status, $r->expiresAt, $r->notStarted),
                    'subscription_url' => $panelSub,
                    // A bulk read carries no per-config URIs (they need a separate per-account
                    // request), and a reconciliation pass has no reason to re-fetch links that
                    // have not changed — so keep what we already hold.
                    'configs' => $r->configs ?: $account->configs,
                    'last_sync_at' => now(),
                ] + self::confirmedImport($account));
                $claimedStart = false;
                // Never synced before = no reading to measure from: an imported service arrives with
                // a zero total and its whole lifetime on the panel, which is not today's traffic.
                // Not on the short held-only sweep: it runs beside the full pass under its own lock, and
                // a full-pass page loaded before it would book the same first traffic a second time
                // from its stale reading. The cost of skipping it is the few megabytes a held service
                // uses in the minutes before the full pass next reads it — an under-count, which is
                // the safe direction for a cost.
                // «🗓 تمدید رزروی»: has the panel switched to the reserved plan (or lost it)? A period that
                // turned over is a date that jumped or a meter that fell back.
                NextPlanRenewal::reconcile($account, $r, $extended, (int) $previousBytes);
                if ($extended && ! empty($account->meta['reminders_sent'] ?? [])) {
                    $account->stampMeta(['reminders_sent' => [], 'expiry_reminded' => false]);
                }
                if ($started) {
                    $this->notifyStarted($account);
                }
                // Billed here rather than on a schedule of its own: this is the one moment fresh
                // usage is in hand, and asking the panel again just to charge for it would double
                // the request cost of the whole feature. No-ops for every non-metered service.
                if ($wasLive) {
                    app(MeteredBilling::class)->settle($account, $adapter);
                    $this->maybeAlertTraffic($account);
                }
            } catch (Throwable $e) {
                // The claim went in and the write that goes with it did not: hand it back, or the next
                // pass finds the flag already off and the customer is never told their clock started.
                if ($claimedStart) {
                    Account::whereKey($account->id)->update(['starts_on_first_use' => true]);
                }
                report($e);
            }
        }

        // Stamp last_connect_at for clients the panel currently reports as online.
        $this->markOnline($accounts, $onlineIds);

        return true;
    }

    /**
     * The status the bot should hold, from what the panel says.
     *
     * An EXPIRED service is the exception, and it comes back only on the panel's own evidence that it
     * was renewed there: live, and with an expiry in the future.
     *
     *   · x-ui switches an expired client off, so it reads `disabled` — and «غیرفعال» in the bot means
     *     the CUSTOMER paused it, with a «فعال کن» that would switch an expired service back on.
     *   · a panel can still say `active` for a client past its date until its own job runs; taking
     *     that word would flip the service to «فعال» here and bot:sync-accounts back to «منقضی» on
     *     its next run, over and over.
     *   · a panel that reports no expiry at all has not told us it was renewed.
     */
    private static function statusFrom(?string $panelStatus, string $current, ?\DateTimeInterface $expiresAt, bool $notStarted): string
    {
        $next = ProvisioningService::normalizeStatus($panelStatus, $current);

        if ($current !== 'expired') {
            return $next;
        }

        $renewedThere = in_array($next, ['active', 'limited'], true)
            && ($notStarted || ($expiresAt !== null && $expiresAt > now()));

        return $renewedThere ? $next : 'expired';
    }

    /**
     * Tell the customer their held service has started, and when it now runs out.
     *
     * This is the one moment in a «شروع پس از اولین استفاده» service the customer cannot work out for
     * themselves: they bought a service with no end date, and the clock started on a connection they
     * may not have thought of as the beginning. Announcing it once, with the date, is what turns the
     * feature from confusing into generous. It fires once by construction — the flag it depends on is
     * cleared in the same update that triggers it.
     */
    private function notifyStarted(Account $account): void
    {
        $tenant = $account->tenant;
        $chatId = $account->botUser?->telegram_id;
        // The panel's shop is trading — that is what let this job run — but the service may belong to
        // one of its reseller bots, and a suspended one keeps a working token. See maybeAlertTraffic().
        if (! $tenant || ! $chatId || ! $tenant->switch('cron_expiry', true) || ! $tenant->isOperational()) {
            return;
        }

        $svc = $account->displayName();
        $until = Jalali::date($account->expires_at);

        TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
            text: "▶️ سرویس «{$svc}» با اولین اتصال شما فعال شد.\n📅 تاریخ پایان: {$until}",
            chat_id: (int) $chatId,
            reply_markup: ServiceKeyboard::forAccount($account),
        ));
    }

    /**
     * Warn the customer as usage crosses 80% / 95% / 100% of the cap, plus a "less than
     * 1 GB left" heads-up. Gated per-tenant by the `cron_traffic` switch.
     */
    private function maybeAlertTraffic(Account $account): void
    {
        $limitGb = (float) $account->data_limit_gb;
        if ($limitGb <= 0) {
            return; // unlimited — nothing to warn about
        }
        if (! $account->tenant?->switch('cron_traffic', true)) {
            return;
        }
        // «🗓 تمدید رزروی»: when the volume runs out the panel itself starts the reserved plan, so
        // «۸۰٪ / ۱۰۰٪ مصرف شد، تمدید کنید» would be wrong and, at 100%, alarming. Not stamped: when the
        // reservation is consumed reconcile() re-arms every threshold.
        if (NextPlanRenewal::reserved($account) !== null) {
            return;
        }

        $usedGb = $account->used_traffic_bytes / 1073741824;
        $remainingGb = $limitGb - $usedGb;
        $pct = TrafficAlerts::percent($limitGb, (int) $account->used_traffic_bytes);

        $fairUse = $account->isFairUse();
        // The same reading a recharge re-arms the ledger from (TrafficAlerts::rearmed), so what a
        // renewal records as already behind the new cap is exactly what this would have sent.
        $due = TrafficAlerts::crossed($limitGb, (int) $account->used_traffic_bytes, $fairUse);
        $crossed = array_values(array_filter($due, 'is_int'));
        $low = in_array('low1g', $due, true) ? ['low1g'] : [];
        // Which of those the customer has NOT been told yet, against the stamps as they are right now.
        $freshFor = fn (array $sent) => $fairUse
            ? (($pct >= 95 && ! in_array(95, $sent, true) && ! in_array(100, $sent, true)) ? $crossed : [])
            : array_diff([...$crossed, ...$low], $sent);

        // A first look at the copy in hand (cheap — nearly every pass ends here)…
        if (empty($freshFor($account->meta['traffic_alerts'] ?? []))) {
            return;
        }

        $tenant = $account->tenant;
        $chatId = $account->botUser?->telegram_id;
        // This job is gated on the PANEL's shop, and a panel carries the customers of that shop's
        // reseller bots too. One the seller suspended still has a working token, so its customers were
        // warned under a closed shop's name, with buttons into a bot that refuses every tap. Asked
        // here, after the cheap «anything new?» test, and not stamped: reopened, they are still told.
        if (! $tenant?->bot_token || ! $chatId || ! $tenant->isOperational()) {
            return;
        }

        // …and the decision that counts, inside the ledger: the WGPanel webhook sends these same
        // warnings, so the stamps are re-read under the account's lock before anything goes out.
        // Each threshold fires once, so it may only be recorded when the warning really went out —
        // otherwise a customer sails past 80/95/100% having never been told.
        NoticeLedger::run($account, 'traffic_alerts', function (array $sent) use ($freshFor, $account, $tenant, $chatId, $fairUse, $pct, $remainingGb, $crossed, $low) {
            $fresh = $freshFor($sent);
            if (empty($fresh)) {
                return null;
            }

            $svc = $account->displayName();
            if ($fairUse) {
                $msg = $pct >= 100
                    ? ServiceWayForward::exhaustedText($account, fairUse: true)
                    : "⚠️ مصرف سرویس «{$svc}» به سقف مصرف منصفانه نزدیک شده است.";
            } elseif (in_array('low1g', $fresh, true) && $pct < 100) {
                $mb = (int) round($remainingGb * 1024);
                $msg = "⚠️ کمتر از ۱ گیگ از حجم سرویس «{$svc}» باقی مانده (حدود {$mb} مگابایت).";
            } else {
                $due = max($crossed ?: [0]);
                $msg = $due >= 100
                    ? ServiceWayForward::exhaustedText($account)
                    : "⚠️ شما {$due}% از حجم سرویس «{$svc}» را مصرف کرده‌اید.";
            }

            return [
                'send' => fn () => TelegramSender::toTenantChat($tenant, $chatId, fn ($bot) => $bot->sendMessage(
                    text: $msg,
                    chat_id: (int) $chatId,
                    // The ways out of a full quota this server really offers — and a new service when
                    // it offers none, never two buttons that both answer «not available here».
                    reply_markup: ServiceKeyboard::forAccount($account, ServiceWayForward::options($account, $fairUse)),
                )),
                'record' => [...$crossed, ...$low],
            ];
        });
    }

    /**
     * The panel's currently-online client identifiers, as a set keyed by external_id.
     *
     * Best-effort by design: a panel that cannot answer, or throws, yields an empty set, and every
     * caller treats that as «nobody known to be online» rather than an error worth failing a whole
     * sync pass over.
     *
     * @return array<string,true>
     */
    private function onlineIds($adapter): array
    {
        try {
            $online = $adapter->listOnline();
        } catch (Throwable $e) {
            return [];
        }

        // Normalize entries to a set of identifier strings.
        $ids = [];
        foreach ($online as $entry) {
            if (is_string($entry)) {
                $ids[$entry] = true;
            } elseif (is_array($entry)) {
                foreach (['email', 'username', 'user', 'name'] as $k) {
                    if (! empty($entry[$k]) && is_string($entry[$k])) {
                        $ids[$entry[$k]] = true;
                    }
                }
            }
        }

        return $ids;
    }

    /**
     * Above this many accounts in a run that described nobody, the empty reads are read as a fault
     * rather than as that many deletions. See settleDeferredMisses() for why it is a floor and not a
     * rule.
     */
    private const MASS_MISS_FLOOR = 5;

    /**
     * Count one absence, and tell the shop when it stops looking like a blip.
     *
     * The alert fires on the pass that CROSSES the threshold and not after, so a service that stays
     * gone does not re-notify every half hour — the strike count keeps climbing and the equality
     * check only matches once.
     */
    private function markMissing(Account $account): void
    {
        if (trim((string) $account->external_id) === '') {
            return;   // nothing to look up, so absence proves nothing
        }

        $strikes = (int) $account->missing_strikes + 1;

        $account->forceFill([
            'missing_strikes' => $strikes,
            'missing_since' => $account->missing_since ?? now(),
        ])->save();

        if ($strikes !== Account::VANISHED_STRIKES) {
            return;
        }

        // An import the panel has never once confirmed did not vanish — it was never there. Those are
        // told in ONE notice per run rather than one each: a migration that brought over 531 of them
        // would otherwise send the seller 531 alerts in a single pass.
        // Never synced counts too: the imports that predate the mark (ShekafNet's 531) carry no
        // `unverified_import`, but a last_sync_at that was never set says the same thing.
        if (! empty($account->meta['unverified_import']) || $account->last_sync_at === null) {
            $this->neverConfirmed[] = $account;

            return;
        }

        $tenant = $account->tenant;
        if (! $tenant) {
            return;
        }

        AdminNotifier::send($tenant, Ui::screen(
            '👻 سرویسی از روی پنل ناپدید شده',
            Ui::field('📦', 'سرویس', $account->displayName()),
            Ui::field('🖥', 'سرور', (string) ($account->panel?->name ?? '—')),
            Ui::field('👤', 'مشتری', (string) ($account->botUser?->telegram_id ?? '—')),
            '',
            'پنل دیگر این اکانت را نمی‌شناسد. تا زمانی که برنگردد، تمدید خودکار برای آن انجام نمی‌شود',
            'تا مبلغی بابت سرویسی که وجود ندارد از مشتری کسر نشود.',
        ), InlineKeyboardMarkup::make()->addRow(
            NoticeAction::button('📦 سرویس', "asvc:{$account->id}"),
            NoticeAction::button('🖥 سرور', 'apanel:'.(int) $account->panel_id),
        ), 'ops');
    }

    /**
     * Imports that crossed the vanished threshold this run without the panel ever having confirmed
     * them. See markMissing().
     *
     * @var list<Account>
     */
    private array $neverConfirmed = [];

    /** One notice for every import this run concluded the panel never held. */
    private function reportNeverConfirmed(Panel $panel): void
    {
        $accounts = $this->neverConfirmed;
        $this->neverConfirmed = [];
        if ($accounts === [] || ! $panel->tenant) {
            return;
        }

        $sample = array_map(fn (Account $a) => '• '.$a->displayName(), array_slice($accounts, 0, 10));

        AdminNotifier::send($panel->tenant, Ui::screen(
            '👻 سرویس‌های منتقل‌شده روی پنل پیدا نشدند',
            Ui::field('🖥', 'سرور', (string) $panel->name),
            Ui::field('📦', 'تعداد', (string) count($accounts)),
            '',
            'این سرویس‌ها از ربات قبلی منتقل شده‌اند، اما پنل هیچ‌وقت آن‌ها را نشناخته است.',
            'تمدید خودکار برایشان انجام نمی‌شود تا مبلغی بابت سرویسی که وجود ندارد از مشتری کسر نشود.',
            '',
            ...$sample,
            ...(count($accounts) > 10 ? ['… و '.(count($accounts) - 10).' سرویس دیگر'] : []),
        ), InlineKeyboardMarkup::make()->addRow(
            NoticeAction::button('📦 نمونه', 'asvc:'.$accounts[0]->id),
            NoticeAction::button('🖥 سرور', 'apanel:'.(int) $panel->id),
        ), 'ops');
    }

    /**
     * The panel has now read this account, so an import's «not yet confirmed» mark comes off.
     *
     * @return array<string, mixed> extra columns for the sync's update
     */
    private static function confirmedImport(Account $account): array
    {
        $meta = $account->meta ?? [];
        if (! array_key_exists('unverified_import', $meta)) {
            return [];
        }
        unset($meta['unverified_import']);

        return ['meta' => $meta];
    }

    /**
     * Mark accounts online now (last_connect_at = now) using the panel's online list.
     * The list yields client identifiers (emails/usernames) that match our external_id.
     *
     * @param  array<string,true>  $ids  from onlineIds()
     */
    private function markOnline($group, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        // One UPDATE for the whole page rather than one per online account: on a busy panel that
        // was up to `limit` separate round-trips tacked onto the end of every sync pass.
        $online = [];
        foreach ($group as $account) {
            if (isset($ids[$account->external_id])) {
                $online[] = $account->id;
            }
        }

        if ($online !== []) {
            Account::whereIn('id', $online)->update(['last_connect_at' => now()]);
        }
    }
}
