<?php

namespace App\Jobs;

use App\Models\Account;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Panels\Data\PanelHealth;
use App\Panels\PanelAdapterFactory;
use App\Support\AdminNotifier;
use App\Support\MigrationTargets;
use App\Support\NoticeAction;
use App\Support\ServiceTargets;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Health-check ONE panel and react to a down↔up transition.
 *
 * Split out of bot:monitor-panels so panels are probed in parallel. Probing them serially in the
 * scheduler meant the run cost the SUM of every panel's timeout: an unreachable panel burns the
 * full 8-second connect timeout, so a fleet with forty of them down held the cron tier for five
 * minutes — inside a command scheduled every five — and everything else due in that tick waited
 * behind it. The irony was that the worse the outage, the longer the monitor took to report it.
 *
 * One job per panel makes the wall-clock the slowest single panel instead.
 */
class CheckPanelHealthJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    /**
     * How many probes in a row must fail before the panel is called down.
     *
     * One was too few, and the cost of that was not a wrong label — a panel with `status =
     * unreachable` is filtered out of the buy screen, so a single failed probe closes the shop until
     * a later tick reopens it. Sellers reported exactly that: «پنل سالمه ولی این باعث میشه قطع بشه»,
     * once or twice a day, with a `cURL error 7 … after 39 ms` behind it — a refusal that fast is a
     * momentary blip (a firewall hiccup, a restart, a rate limiter), not a dead host.
     *
     * Two consecutive failures is ten minutes of a genuinely unreachable panel before the shop
     * closes, and it costs a real outage one extra tick of delay before the alert. That trade is
     * lopsided in the right direction: reporting an outage five minutes late is cheap, and closing a
     * working shop for five minutes is not.
     */
    private const FAILURES_BEFORE_DOWN = 2;

    /** Comfortably past one probe's connect+read timeout, well under the `default` supervisor's. */
    public int $timeout = 60;

    /**
     * @param  bool  $onDemand  an admin asked for this reading, rather than the five-minute tick
     */
    public function __construct(public int $panelId, public bool $onDemand = false)
    {
        // Ops work, not a customer fan-out: it must not queue behind a campaign on `bulk`.
        $this->onQueue('default');
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        // A panel whose probe is still running must not be probed again by the next tick.
        return [(new WithoutOverlapping('panel-health:'.$this->panelId))->dontRelease()->expireAfter(120)];
    }

    public function handle(PanelAdapterFactory $factory): void
    {
        $panel = Panel::with('tenant')->find($this->panelId);
        if (! $panel || $panel->status === 'disabled' || $panel->tenant?->status !== 'active') {
            return;
        }

        // A shop that has switched «📡 مانیتورینگ پنل» off wants to be left alone, and until now the
        // switch only silenced the ALERT — the probe still ran every five minutes and still wrote
        // `unreachable`, which is what closes the shop. So the one control offered for this did not
        // control it, and a seller who turned it off watched the same thing keep happening.
        //
        // It silences the TICK, though, not the admin. «🔌 تست اتصال» answers from the last reading
        // and, when there is none fresh enough, dispatches this job and asks them to look again —
        // so with the switch off the button said «⏳ در حال بررسی اتصال…» forever, every panel sat
        // on 🟡 «وضعیت نامشخص», and the seller had no way left to find out whether a panel was up.
        // Reported as «test connection on all panels not works!! and i see all yellow».
        if (! $this->onDemand && ! $panel->tenant?->switch('cron_monitor', true)) {
            return;
        }

        $prev = $panel->status; // 'active' | 'unreachable'

        try {
            $health = $factory->make($panel)->health();
        } catch (Throwable $e) {
            $health = new PanelHealth(reachable: false, error: $e->getMessage());
        }

        // A failure streak, not a verdict per probe — see FAILURES_BEFORE_DOWN. A panel already
        // called down stays down until something answers, which is why `$prev` is the fallback
        // rather than 'active'.
        $fails = $health->reachable ? 0 : (int) ($panel->health['fails'] ?? 0) + 1;
        $newStatus = match (true) {
            $health->reachable => 'active',
            $fails >= self::FAILURES_BEFORE_DOWN => 'unreachable',
            default => $prev,
        };

        // Written only onto a panel that is still the one this probe started with: an admin who
        // switched it off — or PanelTeardown taking it out of sale to delete it — while the probe
        // ran (up to a minute on a slow panel) must not find it «🟢 active» again a moment later.
        $written = Panel::whereKey($panel->id)->where('status', '!=', 'disabled')->update([
            'status' => $newStatus,
            // A cURL message cut mid-character is invalid UTF-8: json_encode() would return false and
            // MySQL refuse the row. Substituted, it is still the error the admin reads.
            'health' => json_encode([
                'reachable' => $health->reachable,
                'version' => $health->version,
                'latencyMs' => $health->latencyMs,
                'error' => $health->error,
                'fails' => $fails,
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            'last_health_at' => now(),
            'updated_at' => now(),
        ]);
        if ($written === 0) {
            return;
        }
        $panel->refresh();

        // Alert only on a real transition (down or recovered). The `cron_monitor` switch was checked
        // at the top — with it off this job returned before probing at all.
        if ($prev !== $newStatus) {
            if ($newStatus === 'unreachable') {
                $this->notifyAdmins($panel, "🔴 پنل «{$panel->name}» از دسترس خارج شد!\nخطا: ".($health->error ?: 'اتصال برقرار نشد'));
            } elseif ($prev === 'unreachable') {
                $this->notifyAdmins($panel, "🟢 پنل «{$panel->name}» دوباره در دسترس است.");
            }
            // Proactive outage report to affected CUSTOMERS (opt-in; off by default).
            if ($panel->tenant?->switch('notify_outage', false)) {
                if ($newStatus === 'unreachable') {
                    $this->notifyPanelUsers($panel, "⚠️ سرور «{$panel->name}» دچار اختلال شده و تیم فنی در حال پیگیری است. بابت این وقفه عذرخواهی می‌کنیم 🙏");
                } elseif ($prev === 'unreachable') {
                    $this->notifyPanelUsers($panel, "🟢 سرور «{$panel->name}» دوباره در دسترس است؛ سرویس شما فعال است. ممنون از صبوری‌تان.");
                }
            }
        }

        // Auto-relocation (opt-in): move active accounts off a panel that is down onto a healthy
        // alternative, reusing the tested migrate path — on EVERY check while it stays down, a batch
        // at a time. It ran only on the active→unreachable transition, fifty accounts, once: on a
        // 3 500-service panel the other 3 450 stayed on a dead server for the whole outage.
        if ($newStatus === 'unreachable' && in_array($prev, ['active', 'unreachable'], true)
            && $panel->tenant?->switch('cron_autorelocate', false)) {
            $this->relocate($panel, starting: $prev === 'active');
        }
    }

    /**
     * Relocate the active accounts on a down panel, each to a healthy server WORTH THE SAME — or tell
     * the admins it has none. Each relocation is a synthesized (free) migrate order run through
     * ProvisionAccountJob, so it uses the exact same provisioning/teardown path as a manual location
     * change. Capped per run to avoid a stampede; an account handled once (moved or skipped) is not
     * looked at again during this outage, so the next check takes the next batch. The admins are told
     * when it starts and when it is done, not per batch.
     *
     * It used to send every service to the first sale-enabled location of the first healthy panel,
     * under the plan it was SOLD on: an unlimited service landed on a 10 GB tunnel still unlimited, a
     * cheap one on the premium server for nothing, past the audience, the panel's quota and the
     * seller's own route rules — and each such move counted against the customer's own change limit.
     * Now the destination is chosen from the very list the customer would be offered
     * (MigrationTargets), narrowed to what a move nobody paid for or agreed to may do: no price gap,
     * no change of volume kind (`cap_gb`), no route coefficient that takes volume or time away.
     */
    private function relocate(Panel $panel, bool $starting): void
    {
        $anyHealthy = Location::where('tenant_id', $panel->tenant_id)
            ->where('sale_enabled', true)
            ->where('panel_id', '!=', $panel->id)
            ->whereHas('panel', fn ($q) => $q->where('status', 'active'))
            ->exists();

        if (! $anyHealthy) {
            $this->notifyAdmins($panel, "⚠️ پنل «{$panel->name}» قطع است اما هیچ پنل سالمی برای انتقال خودکار موجود نیست.");

            return;
        }

        // A new outage looks at every service again: one that had no equivalent server last time
        // may have one now.
        if ($starting) {
            Account::where('panel_id', $panel->id)->whereNotNull('meta->auto_relocate_skipped_at')->get()
                ->each(fn (Account $account) => $account->stampMeta(['auto_relocate_skipped_at' => null]));
        }

        $pending = fn () => Account::where('panel_id', $panel->id)
            ->where('status', 'active')
            ->whereNull('meta->auto_relocated_at')
            ->whereNull('meta->auto_relocate_skipped_at');
        $remaining = $pending()->count();
        if ($remaining === 0) {
            return;
        }

        $accounts = $pending()->with(['order.plan', 'botUser', 'tenant'])->orderBy('id')->limit(self::RELOCATE_BATCH)->get();

        $moved = 0;
        foreach ($accounts as $account) {
            $target = $this->equivalentTarget($account, $panel);
            if ($target === null) {
                $account->stampMeta(['auto_relocate_skipped_at' => now()->toIso8601String()]);

                continue;
            }

            // Mark first so a re-run (or an overlapping check) doesn't relocate the same account twice.
            $account->stampMeta(['auto_relocated_at' => now()->toIso8601String()]);

            $volumeRatio = (float) $target['volume_ratio'];
            $timeRatio = (float) $target['time_ratio'];
            $order = Order::create([
                'tenant_id' => $account->tenant_id,
                'bot_user_id' => $account->bot_user_id,
                // The plan the node is offered under, as for a customer's own move: migrate() reads
                // the inbounds off it, and the service renews on it afterwards (Account::currentPlan).
                'plan_id' => $target['plan']?->id ?? $account->currentPlan()?->id,
                'type' => 'migrate',
                'status' => 'paid',
                'amount' => 0,
                'currency' => $panel->tenant?->currency ?? 'IRT',
                'meta' => array_filter([
                    'account_id' => $account->id,
                    'location_id' => $target['location']->id,
                    'migrate' => true,
                    'auto_relocate' => true,
                    'volume_ratio' => abs($volumeRatio - 1.0) > 0.0001 ? $volumeRatio : null,
                    'time_ratio' => abs($timeRatio - 1.0) > 0.0001 ? $timeRatio : null,
                    'transfer_rule' => ($target['ruled'] ?? false) ? true : null,
                ], fn ($v) => $v !== null),
            ]);
            // A mass relocation is a fan-out: it must not queue in front of a paying customer.
            ProvisionAccountJob::dispatch($order->id)->onQueue('bulk');
            $moved++;
        }

        if ($starting) {
            $this->notifyAdmins($panel, "🔄 انتقال خودکار شروع شد: {$remaining} سرویس فعال از پنل قطع‌شده «{$panel->name}» به سرورهای سالمِ هم‌ارز منتقل می‌شود (هم‌قیمت یا ارزان‌تر، با همان نوع حجم)."
                .($remaining > $accounts->count() ? '
هر ۵ دقیقه '.self::RELOCATE_BATCH.' سرویس، تا وقتی پنل قطع است.' : ''));
        }
        if ($remaining - $accounts->count() === 0) {
            $skipped = Account::where('panel_id', $panel->id)->where('status', 'active')
                ->whereNotNull('meta->auto_relocate_skipped_at')->count();
            $this->notifyAdmins($panel, "✅ انتقال خودکار سرویس‌های پنل «{$panel->name}» تمام شد."
                .($skipped > 0 ? "
⚠️ {$skipped} سرویس سرور سالمِ هم‌ارزی نداشت و روی همین پنل ماند؛ دستی منتقلشان کنید یا مشتری خودش از «تغییر لوکیشن» جابه‌جا شود." : ''));
        }
    }

    /**
     * Where `$account` may be moved without anybody paying or agreeing to anything, or null.
     *
     * The customer's own list (MigrationTargets), off this panel, narrowed to moves worth the same:
     * no price gap — a free upgrade is not an outage's to give; no `cap_gb` — an unlimited service is
     * not turned into a 10 GB one behind the customer's back; no route coefficient below one. The
     * dearest of what is left is the closest to what they have, and a node with no route rule is
     * preferred to one with.
     *
     * A service with no plan (imported, adopted) has nothing to price or compare: it goes, as
     * before, to the first healthy node it may move to.
     *
     * @return array{location: Location, plan: ?Plan, volume_ratio: float, time_ratio: float, ruled?: bool}|null
     */
    private function equivalentTarget(Account $account, Panel $down): ?array
    {
        $tenant = $account->tenant;
        if (! $tenant) {
            return null;
        }

        if (! $account->currentPlan()) {
            $location = ServiceTargets::query($tenant, $account->botUser, ServiceTargets::MOVE, (int) $down->id)
                ->where('locations.panel_id', '!=', $down->id)
                ->first();

            return $location ? ['location' => $location, 'plan' => null, 'volume_ratio' => 1.0, 'time_ratio' => 1.0] : null;
        }

        return MigrationTargets::forAccount($account, $tenant, $account->botUser)
            ->filter(fn (array $t) => (int) $t['gap'] === 0
                && $t['cap_gb'] === null
                && (int) $t['location']->panel_id !== (int) $down->id
                && (float) $t['volume_ratio'] >= 1.0
                && (float) $t['time_ratio'] >= 1.0)
            ->sortBy([
                fn (array $a, array $b) => (int) $a['ruled'] <=> (int) $b['ruled'],
                fn (array $a, array $b) => $b['price'] <=> $a['price'],
            ])
            ->first();
    }

    /** Accounts moved per health check while a panel stays down — every five minutes. */
    private const RELOCATE_BATCH = 200;

    /**
     * Tell every (non-banned) customer with a live service on this panel, once.
     *
     * A panel outage notice is the single biggest unplanned fan-out in the system, and the one most
     * likely to fire while the queue is already busy — so it goes onto the `bulk` queue as a
     * segment, exactly like an admin-initiated broadcast. Sent inline it held this job for the whole
     * fan-out: at Telegram's ~28/s ceiling a 5 000-customer panel is three minutes.
     */
    private function notifyPanelUsers(Panel $panel, string $text): void
    {
        $tenant = $panel->tenant;
        if (! $tenant?->bot_token) {
            return;
        }

        // The job pages the segment itself, so no recipient list is materialised here.
        BroadcastMessageJob::dispatch($tenant->id, [], $text, segment: "panel:{$panel->id}");
    }

    private function notifyAdmins(Panel $panel, string $text): void
    {
        if (! $panel->tenant?->bot_token) {
            return;
        }

        // Straight to the server the alert is about. «سرور از دسترس خارج شد» with no button is a
        // message an operator reads on a phone and then has to go and find the panel by name.
        AdminNotifier::send($panel->tenant, $text, InlineKeyboardMarkup::make()->addRow(
            NoticeAction::button('🖥 مشاهده سرور', "apanel:{$panel->id}"),
        ), 'ops');
    }
}
