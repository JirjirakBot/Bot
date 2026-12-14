<?php

namespace App\Models;

use App\Casts\CompressedConfigs;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\StampsMeta;
use App\Panels\PanelAdapterFactory;
use App\Services\Migration\SourceDetector;
use App\Support\MoneyInFlight;
use App\Support\PanelLeftovers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Throwable;

class Account extends Model
{
    use BelongsToTenant, StampsMeta;

    protected $guarded = [];

    /**
     * Services with NO live «🗓 تمدید رزروی» (PasarGuard `next_plan`, `meta.next_plan`). The panel
     * switches such a service to its new period when the current one ends, so every expiry-shaped
     * sender and sweep (reminders, grace, purge, the local auto-expire) leaves the others
     * alone. The key is removed — never set to null — when a reservation is consumed or cancelled.
     */
    public function scopeWithoutReservation(Builder $query): Builder
    {
        return $query->whereNull('accounts.meta->next_plan');
    }

    protected $casts = [
        // Gzipped into `configs_gz`; still a plain array of links to every caller. It is the
        // largest column in the database and compresses ~89% — see the cast and the migration.
        'configs' => CompressedConfigs::class,
        'location_refs' => 'array',
        'meta' => 'array',
        'data_limit_gb' => 'float',
        'starts_on_first_use' => 'bool',
        'hold_days' => 'int',
        'expires_at' => 'datetime',
        'last_sync_at' => 'datetime',
        'missing_since' => 'datetime',
        'last_connect_at' => 'datetime',
        'trial_nudged_at' => 'datetime',
    ];

    /**
     * Customer-facing service name — their own label if they renamed it, else the panel id.
     * Lives here (not just in the bot layer) because jobs notify about a specific service too,
     * and a customer with several configs cannot act on "your service" without knowing which.
     *
     * ── A product is named for what was BOUGHT, because it has no panel id worth reading ────
     *
     * `external_id` is the handle the panel knows a service by, and for a service there is no panel
     * it is `manual-{id}` — a row number. So a customer who bought «فمیلی ۱۸ ماهه» opened
     * «سرویس‌های من» to «manual-5» and «manual-2» and could not tell which was which, or what
     * either of them was. The plan's name is the only string in the system that says what they
     * actually paid for.
     *
     * Only when there is no panel: a VPN account's `external_id` IS meaningful (it is what the
     * seller searches for on the panel), and replacing it with the plan name would make four
     * services on four nodes read identically.
     */
    public function displayName(): string
    {
        $label = trim((string) ($this->meta['label'] ?? ''));
        if ($label !== '') {
            return $label;
        }

        if ($this->panel_id === null) {
            $product = trim((string) ($this->order?->plan?->name ?? ''));
            if ($product !== '') {
                return $product;
            }
        }

        return (string) $this->external_id;
    }

    /**
     * Has the panel stopped knowing about this service?
     *
     * One definition, because three places act on it — the renewal that must not charge for it, the
     * diagnosis the customer is shown, and the sweep that reports it. «Absent for three consecutive
     * passes», which the sync job counts; see the `track_vanished_accounts` migration for why a
     * single absence is never enough to conclude anything.
     */
    /**
     * Sources an account can arrive from without the bot ever having created it on the panel.
     *
     * The migrator stamps the shop it came from — every key in SourceDetector::SOURCES, read from
     * there rather than copied here: this list was once a copy, and a source added to the detector
     * but not to the copy (WizSky) had every service it migrated treated as BUILT, so the purge
     * deleted them from the seller's own panel fourteen days after they lapsed. «➕ افزودن سرویس
     * قبلی» stamps `imported`. Both describe an account that existed on the seller's panel first and
     * was merely ADOPTED into the bot's bookkeeping.
     */
    private const ADOPTED_MARKERS = ['imported'];

    /** @return list<string> */
    public static function adoptedMarkers(): array
    {
        return [...self::ADOPTED_MARKERS, ...array_keys(SourceDetector::SOURCES)];
    }

    /**
     * Did the bot build this account on the panel, or only adopt it?
     *
     * The distinction decides one thing, and it is the only thing it decides: whether the bot may
     * delete it FROM THE PANEL.
     *
     * A seller reported making a subscription by hand in their own panel and finding it gone after
     * it expired — «من نمیخوام از پنل حذف بشه». They were right to object. The bot's housekeeping
     * (bot:purge, bot:cleanup-trials) deletes a long-expired account from the panel as well as from
     * its own tables, and it was asking «is this row expired?» rather than «did I put this there?».
     * A migrated shop is the same shape at a thousand times the scale: every service carried over
     * from WizWiz or Mirza lives on the seller's panel and was never created here, and fourteen days
     * after one lapses the bot would remove it from a panel it does not own.
     *
     * Unknown counts as BUILT, deliberately: the marker is only ever written by the two paths that
     * adopt, so an account with none is one the bot provisioned — and every account that predates
     * this method is exactly that. The rule narrows what the bot may delete; it never widens it.
     */
    public function builtByBot(): bool
    {
        $meta = $this->meta ?? [];

        foreach (self::adoptedMarkers() as $marker) {
            if (! empty($meta[$marker])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Remove this account from its panel — unless the bot did not put it there.
     *
     * One place, because every caller that deletes a service has to ask the same question and there
     * are eight of them: the customer's own «🗑 حذف سرویس», the admin's, «حذف + بازگشت وجه», the
     * mini-app, the reseller API, the trial cleanup, the purge sweep and the second half of a
     * location change. A rule spelled out at eight call sites is a rule that will differ at one.
     *
     * Returns whether the panel was actually touched, so a screen can tell the operator «the row is
     * gone, the panel account was left alone» instead of implying it removed something it did not.
     */
    public function deleteOnPanel(): bool
    {
        if (! $this->panel || ! $this->builtByBot()) {
            return false;
        }

        app(PanelAdapterFactory::class)
            ->make($this->panel)
            ->deleteAccount((string) $this->external_id);

        return true;
    }

    /** How many failed panel deletes a sweep waits through before letting the row go anyway… */
    public const PANEL_DELETE_ATTEMPTS = 3;

    /** …and for how long at least: the trial cleanup runs every fifteen minutes, so three tries is under an hour of outage. */
    public const PANEL_DELETE_GRACE_HOURS = 24;

    /**
     * For an automatic sweep (purge, trial cleanup): remove this service from its panel, and say
     * whether the bot's own row may go now.
     *
     * The row used to go whatever the panel said. A panel that was down, timing out or answering 5xx
     * kept the client — and, with the row gone, nothing would ever ask it again: a config still on
     * the server, still counted against the panel's own quota, with no owner record anywhere. Now a
     * refusal keeps the row for the next run, counted; once it has been refused PANEL_DELETE_ATTEMPTS
     * times over at least PANEL_DELETE_GRACE_HOURS it goes as before (reported every time), so a panel
     * that is gone for good cannot pin it for ever.
     */
    public function removeForSweep(string $source = 'sweep'): bool
    {
        try {
            $this->deleteOnPanel();

            return true;
        } catch (Throwable $e) {
            $attempts = (int) ($this->meta['panel_delete_attempts'] ?? 0) + 1;
            $since = $this->meta['panel_delete_failing_since'] ?? null;
            $givingUp = $attempts >= self::PANEL_DELETE_ATTEMPTS && $since
                && Carbon::parse($since)->lte(now()->subHours(self::PANEL_DELETE_GRACE_HOURS));

            // Reported when it starts failing and when the row is let go — not on each of the ~96
            // retries in between. A trial cleanup every fifteen minutes against a panel admin without
            // `users.delete` was hundreds of identical ERRORs a day, the same
            // two or three accounts each time, burying everything else in the log.
            if ($attempts === 1 || $givingUp) {
                report($e);
            }
            if ($givingUp) {
                // The row goes; the user on the panel is written down, so the seller hears of it
                // and «🧹 مانده روی پنل» can still get it off — see PanelLeftovers.
                PanelLeftovers::remember($this, $source, $e);

                return true;
            }
            // stampMeta, not a whole-column write: this copy was read before a panel call that can
            // take a minute, and every stamp written meanwhile would be put back.
            $this->stampMeta(array_filter([
                'panel_delete_attempts' => $attempts,
                'panel_delete_failing_since' => $since ? null : now()->toIso8601String(),
            ]));

            return false;
        }
    }

    public function hasVanished(): bool
    {
        return (int) $this->missing_strikes >= self::VANISHED_STRIKES;
    }

    /** Kept beside hasVanished() so the threshold and its meaning cannot drift apart. */
    public const VANISHED_STRIKES = 3;

    /**
     * A renewal of this service that is queued, being built, or failed in the last day (waiting on
     * «🔄 تلاش مجدد» or a refund) — or null. Every renewal entry point refuses a second one on top:
     * it charged again for a period a reset mode then started from the same «now». Bounded like
     * MoneyInFlight, so a stuck one escalated to a person does not lock the service out for ever.
     */
    public function pendingRenewal(): ?Order
    {
        return Order::where('tenant_id', $this->tenant_id)
            ->where('type', 'renew')
            ->where('meta->account_id', (int) $this->id)
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereIn('status', ['paid', 'provisioning'])
                ->where('updated_at', '>', now()->subDays(MoneyInFlight::OPEN_WINDOW_DAYS)))
                ->orWhere(fn ($q) => $q->where('status', 'failed')->where('updated_at', '>', now()->subDay())))
            ->latest('id')
            ->first();
    }

    /**
     * Is there a panel behind this service?
     *
     * A pool-sold config is handed out from a pre-loaded list and belongs to no panel, so there is
     * nothing to renew, extend or top up — every flow that pushes a change upstream has to ask this
     * first, or it takes money for an instruction nobody receives.
     */
    public function isPanelBacked(): bool
    {
        return $this->panel_id !== null;
    }

    /**
     * Why the SHOP stopped this service — 'metered' or 'refunded' — or null when it did not.
     *
     * `status = disabled` is also what the owner's own «⏸» leaves, and the card's «▶️ فعال‌سازی»
     * and «🧩 تغییر لوکیشن» both read it as «theirs to undo». Neither is: a metered service woken
     * with `metered_suspended` still set is exactly the set the meter skips (free traffic until the
     * next top-up), and a refund that kept the service disabled has already put the money back.
     * The refund case is read off the row's state, so a service renewed since (paid, active again)
     * is not held by a refund it has outlived.
     */
    public function shopHold(): ?string
    {
        if ($this->metered_suspended) {
            return 'metered';
        }

        $order = $this->order;
        if ($this->status === 'disabled' && $order !== null
            && ($order->status === 'refunded' || ($order->meta['refunded'] ?? false) || isset($order->meta['built_after_refund']))) {
            // …unless the owner paused it AFTER the refund: the service came back since (renewed, or
            // an admin switched it on) and this «disabled» is their own «⏸». The order stays
            // `refunded` for ever, so without this they could never resume a service they paid for.
            $refundedAt = $order->refunded_at
                ?? (isset($order->meta['built_after_refund']['at']) ? Carbon::parse($order->meta['built_after_refund']['at']) : null);
            $pausedAt = $this->meta['paused_at'] ?? null;
            if ($refundedAt !== null && is_string($pausedAt) && $pausedAt !== '' && Carbon::parse($pausedAt)->gt($refundedAt)) {
                return null;
            }

            return 'refunded';
        }

        return null;
    }

    /** The data cap as a customer reads it: «50 گیگ», «0.5 گیگ», or «نامحدود». */
    public function volumeLabel(): string
    {
        $gb = (float) ($this->data_limit_gb ?? 0);
        if ($gb <= 0) {
            return 'نامحدود';
        }

        return (rtrim(rtrim(number_format($gb, 3, '.', ''), '0'), '.') ?: '0').' گیگ';
    }

    /** Was this service sold as «♾ نامحدود منصفانه»? The panel still holds the real cap. */
    public function isFairUse(): bool
    {
        // The snapshot stamped when the service was sold or last renewed: deleting the plan or
        // flipping its switch later must not rewrite what this customer was sold. Only a service
        // that predates the stamp falls back to the live plan.
        $meta = $this->meta ?? [];
        if (array_key_exists('fair_use', $meta)) {
            return (bool) $meta['fair_use'];
        }

        return (bool) ($this->order?->plan?->isFairUse());
    }

    /** The cap beside a usage figure — «50 GB» or «نامحدود» — saying «(مصرف منصفانه)» for a fair-use plan. */
    public function usageCapLabel(): string
    {
        if ($this->isFairUse()) {
            return 'نامحدود (مصرف منصفانه)';
        }

        return $this->data_limit_gb ? $this->data_limit_gb.' GB' : 'نامحدود';
    }

    /** volumeLabel() as the CUSTOMER reads it: a fair-use plan says «نامحدود (مصرف منصفانه)». */
    public function customerVolumeLabel(): string
    {
        return $this->isFairUse() ? 'نامحدود (مصرف منصفانه)' : $this->volumeLabel();
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * The plan this service is on NOW: the latest completed renewal's or move's, else the one it was
     * bought on — the rule PanelServiceSync::currentPlans() reads for a whole panel.
     *
     * `order` stays the SALE and is never rewritten: reports and reviews count it by plan. But a move
     * lands the service under the plan its new node is sold on, and a renewal priced from the sale's
     * plan kept charging the old price on the new server — «اگر نامحدود رو کرده ۱۰ گیگ، برای تمدید
     * باید قیمت فعلی ۱۰ گیگ رو بگیره». Everything that sells this service again reads here.
     */
    public function currentPlan(): ?Plan
    {
        // Stored when a renewal or move was applied (recordAppliedPlan); NULL until then — the sale's
        // plan, which never changes. A plan deleted since keeps its id here and reads as no plan: the
        // service then asks which plan to renew on, rather than falling back to an older plan's price
        // and cap.
        if ($this->plan_id !== null) {
            return Plan::find((int) $this->plan_id);
        }

        return $this->inferredPlan();
    }

    /**
     * The order-history answer: the latest completed renewal's or move's plan by id, else the sale's.
     * Read for a service with nothing recorded — never renewed onto a plan, or built before `plan_id`.
     */
    public function inferredPlan(): ?Plan
    {
        $latest = Order::acrossTenants()
            ->whereIn('type', ['renew', 'migrate'])
            ->where('status', 'active')
            ->whereNotNull('plan_id')
            ->where('meta->account_id', (int) $this->id)
            ->with('plan')
            ->latest('id')
            ->first();

        return $latest?->plan ?? $this->order?->plan;
    }

    /**
     * A renewal or move just became `active`: the service is on its plan from now on.
     *
     * Called where the order turns active — the Order model's own save, and the two compare-and-set
     * writes that bypass it (ProvisionAccountJob::transition, SupplierRenewalService). Applied order,
     * not order id, decides: the invoice paid last is the one whose cap the panel holds.
     */
    public static function recordAppliedPlan(Order $order): void
    {
        $accountId = (int) ($order->meta['account_id'] ?? 0);
        if ($order->plan_id === null || $accountId <= 0 || ! in_array($order->type, ['renew', 'migrate'], true)) {
            return;
        }

        // A query write: the service's `updated_at` and its saving hooks are not this change's to move.
        self::withoutGlobalScopes()->whereKey($accountId)->toBase()->update(['plan_id' => (int) $order->plan_id]);
    }

    /**
     * A renewal or move that was applied is no longer `active` (refunded): if it is what put the
     * service on its plan, the service goes back to the plan its remaining orders say it was on.
     */
    public static function recordWithdrawnPlan(Order $order): void
    {
        $accountId = (int) ($order->meta['account_id'] ?? 0);
        if ($order->plan_id === null || $accountId <= 0 || ! in_array($order->type, ['renew', 'migrate'], true)) {
            return;
        }

        $account = self::withoutGlobalScopes()->find($accountId);
        if (! $account || (int) $account->plan_id !== (int) $order->plan_id) {
            return;
        }

        // Conditional on the plan still being this order's: the check above read without a lock, and a
        // renewal applied meanwhile has already moved the service on — its plan must not be undone.
        self::withoutGlobalScopes()->whereKey($accountId)->where('plan_id', (int) $order->plan_id)
            ->toBase()->update(['plan_id' => $account->inferredPlan()?->id]);
    }

    /** The completed renewal or move currentPlan() starts from — kept even when its plan was deleted since. */
    public function currentPlanOrder(): ?Order
    {
        return Order::acrossTenants()
            ->whereIn('type', ['renew', 'migrate'])
            ->where('status', 'active')
            ->where('meta->account_id', (int) $this->id)
            ->latest('id')
            ->first();
    }

    /**
     * The node this service actually landed on.
     *
     * `location_id` has been written at provisioning since the beginning and read by nothing, which
     * is why four services could look identical to their owner: the one fact that tells them apart
     * had no way to reach a screen.
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Every location this service is really on, named — «🇩🇪 Germany»، «Data».
     *
     * Reads `location_refs` (the panel's own inbound ids, recorded at creation) back against the
     * catalogue, which is what makes the answer survive the two things that used to break it: a plan
     * whose ticks were edited after the sale, and a location row that has since been deleted. A ref
     * with no row left is shown as the raw panel id rather than dropped — «the inbound our records
     * name and your panel no longer lists» is the answer, and hiding it would make a two-location
     * service look like a one-location service.
     *
     * Falls back to the single `location` for a service sold before refs were recorded, and to an
     * empty list for a pool-sold config that lives on no panel at all.
     *
     * @return list<string>
     */
    public function locationNames(): array
    {
        $refs = array_values(array_filter(array_map(
            fn ($r) => trim((string) $r),
            (array) ($this->location_refs ?? []),
        ), fn (string $r) => $r !== ''));

        if ($refs === []) {
            $only = $this->location;

            return $only ? [trim(($only->flag ? $only->flag.' ' : '').$only->name)] : [];
        }

        $named = Location::where('panel_id', $this->panel_id)
            ->whereIn('external_ref', $refs)
            ->get()
            ->keyBy(fn (Location $l) => (string) $l->external_ref);

        return array_map(function (string $ref) use ($named): string {
            $row = $named->get($ref);

            return $row
                ? trim(($row->flag ? $row->flag.' ' : '').$row->name)
                : $ref.' (در پنل نیست)';
        }, $refs);
    }

    public function panel(): BelongsTo
    {
        return $this->belongsTo(Panel::class);
    }

    public function botUser(): BelongsTo
    {
        return $this->belongsTo(BotUser::class);
    }
}
