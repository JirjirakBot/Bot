<?php

namespace App\Services\Provisioning;

use App\Bot\Screens\InvoiceScreen;
use App\Models\Account;
use App\Models\Location;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Panels\AbstractPanelAdapter;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Contracts\PlacesAccounts;
use App\Panels\Contracts\ReservesNextPlan;
use App\Panels\Contracts\SetsResetStrategy;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\Exceptions\UnsupportedPanelOperation;
use App\Panels\PanelAdapterFactory;
use App\Services\MeteredBilling;
use App\Services\RefundService;
use App\Support\AdminNotifier;
use App\Support\CycleCap;
use App\Support\FixedTerms;
use App\Support\InboundMode;
use App\Support\Journey;
use App\Support\LocationChange;
use App\Support\NextPlanRenewal;
use App\Support\NoticeAction;
use App\Support\NotificationSettings;
use App\Support\PanelFirstPurchase;
use App\Support\PanelLeftovers;
use App\Support\PanelQuota;
use App\Support\RenewMode;
use App\Support\ResetStrategy;
use App\Support\ServiceNote;
use App\Support\ServiceTargets;
use App\Support\ServiceUsername;
use App\Support\TrafficAlerts;
use App\Support\TransferRules;
use App\Support\TrialPolicy;
use App\Support\UserCount;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/** Turns a paid order into a live account on a panel. Idempotent per order. */
class ProvisioningService
{
    /**
     * Map a panel-reported status onto our accounts.status enum [active,limited,expired,disabled].
     * An UNRECOGNISED/blank status returns $fallback rather than 'active' — during a periodic
     * sync the caller passes the current status as fallback, so a transient/edge panel response
     * can't silently reactivate a limited/expired/disabled (cut-off) account.
     */
    public static function normalizeStatus(?string $status, string $fallback = 'active'): string
    {
        return match ($status) {
            // «شروع پس از اولین استفاده»: Marzban and PasarGuard park a held account in `on_hold`
            // until its first connection. It used to be folded in with `disabled`, which read the
            // state backwards — a held account is fully connectable, and that is the whole point of
            // it. Filed as disabled, the customer was shown a dead service for something they had
            // just paid for, and the sync re-applied that verdict on every pass.
            //
            // The "has it started?" question is answered by AccountResult::$notStarted and a null
            // expiry instead, which leaves all 114 status comparisons in the app reading correctly.
            'active', 'on_hold' => 'active',
            'limited' => 'limited',
            'expired' => 'expired',
            'disabled', 'inactive' => 'disabled',
            default => $fallback,
        };
    }

    /**
     * The volume an account still has left, as a cap for a freshly-provisioned replacement
     * (node change). null = unlimited. A fully-consumed capped account keeps a token 1 MB cap
     * rather than 0, because every panel reads 0 as «unlimited».
     */
    public static function remainingGb(Account $account): ?float
    {
        $limitGb = (float) ($account->data_limit_gb ?? 0);
        if ($limitGb <= 0) {
            return null; // unlimited stays unlimited
        }

        $usedGb = (int) $account->used_traffic_bytes / 1073741824;

        return max(0.001, round($limitGb - $usedGb, 3));
    }

    /**
     * Set by adjustVolume()/adjustDays() the moment the PANEL accepted the change, before the local
     * row is saved. A bulk run reads it after a failure to tell «the panel refused, nothing changed»
     * (safe to retry) from «the panel changed and the follow-up failed» (a retry would apply twice).
     */
    public bool $panelWritten = false;

    public function __construct(
        private readonly PanelAdapterFactory $factory,
        private readonly LocationSelector $selector,
    ) {}

    public function provision(Order $order): Account
    {
        $isTrial = (bool) ($order->meta['trial'] ?? false);
        $plan = $order->plan;

        // Manual sale: hand out a pre-loaded config from the plan's pool (no panel).
        if (! $isTrial && $plan?->is_manual) {
            return $this->provisionManual($order, $plan);
        }

        $isCustom = ! $isTrial && ! $plan && (bool) ($order->meta['custom'] ?? false);
        $isEmergency = ! $isTrial && (bool) ($order->meta['emergency'] ?? false);

        // Metered is a property of an ordinary plan purchase only — a trial, a custom build and an
        // emergency config each carry their own fixed volume and are never billed by the gigabyte.
        $isMetered = ! $isTrial && ! $isCustom && ! $isEmergency && MeteredBilling::isMetered($plan);
        $meteredRate = $isMetered ? MeteredBilling::rateForPlan($plan, $order->tenant) : 0;
        $walletBalance = (int) ($order->botUser?->wallet_balance ?? 0);

        $hours = 0; // extra sub-day duration (trials can be e.g. 5 hours)
        // A trial spread over several locations of its server: the explicit refs the ONE account is
        // attached to, or null for a single-location test. Never «every inbound» — see trialSpan().
        $trialSpan = null;
        if ($isTrial) {
            $trialLoc = Location::with('panel')->find($order->meta['location_id'] ?? 0);
            $trialSpan = self::trialSpan($order, $trialLoc);
            if ($trialSpan !== null) {
                $trialLoc = $trialSpan['locations']->first();
            }
            $candidates = $trialLoc ? collect([$trialLoc]) : collect();
            // ONE allowance for the whole test, however many locations it spans: the volume and the
            // time are the account's, and the account is one.
            $dataLimitGb = (float) ($order->meta['trial_gb'] ?? 1);   // fractional allowed (e.g. 0.1 GB)
            $days = (int) ($order->meta['trial_days'] ?? 0);
            $hours = (int) ($order->meta['trial_hours'] ?? 0);
            $protocols = $trialSpan !== null
                ? $trialSpan['protocols']
                : ($trialLoc && $trialLoc->protocol ? [$trialLoc->protocol] : ['vless']);
            $ipLimit = 1;
        } elseif ($isCustom) {
            // سرویس دلخواه — user-chosen volume + days on a specific location.
            $customLoc = Location::with('panel')->find($order->meta['location_id'] ?? 0);
            $candidates = $customLoc ? collect([$customLoc]) : collect();
            $dataLimitGb = (float) ($order->meta['custom_gb'] ?? 0);
            $days = (int) ($order->meta['custom_days'] ?? 30);
            $protocols = $customLoc && $customLoc->protocol ? [$customLoc->protocol] : ['vless'];
            // The «👥 تعداد کاربر» the customer chose in the wizard (UserCount), else no cap — which
            // is what every custom build got before the step existed.
            $ipLimit = UserCount::chosen($order);
        } elseif ($isEmergency) {
            // A tiny, short-lived account so an expired customer can reconnect and renew.
            $emgLoc = Location::with('panel')->find($order->meta['location_id'] ?? 0);
            $candidates = $emgLoc ? collect([$emgLoc]) : collect();
            $dataLimitGb = (float) ($order->meta['emergency_gb'] ?? 0.5);
            $days = 0;
            $hours = (int) ($order->meta['emergency_hours'] ?? 12);
            $protocols = $emgLoc && $emgLoc->protocol ? [$emgLoc->protocol] : ['vless'];
            $ipLimit = 1;
        } else {
            if (! $plan) {
                throw new RuntimeException("Order #{$order->id} has no plan to provision.");
            }
            $preferredId = $order->meta['location_id'] ?? null;
            $preferred = $preferredId ? Location::find($preferredId) : null;
            // The shop and the buyer, so the failover asks the SAME eligibility question the picker
            // asked — «نمایش در فروشگاه», `audience`, and a reseller's hidden panels included. Left
            // out, this loop was the one place that could still build on a server the seller had
            // taken out of the shop, and it only did so once the first attempt failed.
            // A service the SHOP hands out is not a sale, and «نمایش در فروشگاه» is a rule about
            // what a CUSTOMER may buy. A seller may keep a panel out of the catalogue and still
            // give services away on it — reported exactly that way — so a giveaway asks the
            // relaxed question for every node, not only for one the order happens to name.
            //
            // Decided HERE and not only where the order is created, because an order created
            // before this existed carries no node, and the seller's «🔄 تلاش مجدد» has to be able
            // to fix it. An order was retried three times after the first half of this fix
            // shipped and failed identically each time, because the relaxation lived at creation
            // time and the order predated it.
            //
            // Audience, capacity, a dead panel and a reseller's hidden list all still refuse.
            $shopIssued = (bool) ($order->meta['referral_config'] ?? false)
                || (bool) ($order->meta['bulk_gift'] ?? false)
                // A prize off the wheel or out of a raffle is the shop giving a service away too.
                || (bool) ($order->meta['wheel_prize'] ?? false)
                || ! empty($order->meta['raffle_id'])
                // …and one the owner hands a customer by hand (GiftedService).
                || (bool) ($order->meta['admin_gift'] ?? false);

            $candidates = $this->selector->candidates(
                $plan,
                $preferred,
                $order->tenant,
                $order->botUser,
                $shopIssued ? ServiceTargets::CHOSEN : ServiceTargets::SALE,
            );
            // A metered plan's cap is the customer's wallet — but the wallet is only consulted by
            // bot:sync-accounts, every thirty minutes, so a plan born with NO cap on the panel is a
            // plan nothing can stop for half an hour at a time. It is given the bytes the wallet can
            // buy right now instead, which the panel enforces itself and the meter raises on the
            // next top-up. This is a ceiling the bot CAN explain, which is what separates it from
            // the plan's own data_limit_gb: the customer is told their balance ran out.
            $dataLimitGb = $isMetered
                ? MeteredBilling::ceilingFor(0, $meteredRate, $walletBalance) / MeteredBilling::BYTES_PER_GB
                : $plan->data_limit_gb;
            // Extra volume carried on the order (`bonus_gb`) — delivered the same way the
            // referral free-days below have always been: as a number added to the plan's own limit.
            //
            // Only on a CAPPED plan. Adding to an unlimited one (null/0) would turn «نامحدود» into a
            // ceiling of twenty gigabytes, which is the opposite of what was paid for.
            $bonusGb = (float) ($order->meta['bonus_gb'] ?? 0);
            if (! $isMetered && $bonusGb > 0 && (float) ($dataLimitGb ?? 0) > 0) {
                $dataLimitGb = (float) $dataLimitGb + $bonusGb;
            }
            // Referral "free days" for the referred buyer ride along on the first purchase.
            $days = (int) $plan->duration_days + (((int) ($order->meta['bonus_days'] ?? 0) > 0 && ! FixedTerms::bonusDaysBlocked($order)) ? (int) $order->meta['bonus_days'] : 0);
            // …and the plan's own sub-day hours, which ride the same `$hours` a trial uses: a
            // «۱۲ ساعته» plan is zero days and twelve hours, and read as days alone it would be
            // built with no expiry at all.
            $giftDays = (bool) ($order->meta['admin_gift'] ?? false) && ! empty($order->meta['gift_days']);
            if ($giftDays) {
                // A service the owner gave with its own length (GiftedService): replaces the plan's.
                $days = (int) $order->meta['gift_days'];
            }
            if ((bool) ($order->meta['admin_gift'] ?? false) && ! empty($order->meta['gift_gb']) && ! $isMetered) {
                $dataLimitGb = (float) $order->meta['gift_gb'];
            }
            $hours = $giftDays ? 0 : (int) ($plan->duration_hours ?? 0);
            $protocols = $plan->protocols ?: ['vless'];
            // The count picked on the invoice (UserCount::planChoice) outranks the plan's own; it was
            // paid for on top of the plan price. Never BELOW what the plan gives today, though: the
            // seller may have raised the plan's count (or made it unlimited, 0/null) between the
            // invoice and the build, and a customer who paid extra for 3 must not be capped under
            // the 5 — or the «unlimited» — everybody else on that plan now gets for nothing.
            $chosen = UserCount::chosen($order);
            $ipLimit = ($chosen === null || (int) ($plan->ip_limit ?? 0) < 1)
                ? $plan->ip_limit
                : max($chosen, (int) $plan->ip_limit);
        }

        if ($candidates->isEmpty()) {
            throw new RuntimeException(
                "Order #{$order->id}: no location to provision on."
                .$this->whyNoLocation($order, $plan)
            );
        }

        // A free account — the test and the emergency config — is PINNED to its location.
        //
        // Reported by a seller: «برای یکی از سرویسام تعیین کردم که فقط گروه VIP رو تحویل بده، اما
        // تست رایگان هم VIP رو داد هم تونل‌شده؛ خریدش اوکی بود.» Both halves of that are this:
        // a purchase carries the plan's own location, so its inbound tag resolves and the account is
        // pinned; a trial carries whichever location the panel offered, and when that location has
        // no `external_ref` the Marzban and 3x-ui adapters fall back to «every inbound of these
        // protocols». The fallback is deliberate for a PLAN (a seller who left the inbound blank
        // means «wherever it fits»), and it is indefensible for a giveaway: it publishes every group
        // the shop sells, free, to anyone who taps «تست رایگان».
        //
        // So free accounts refuse to be built on an unpinnable location, here, before a panel user
        // exists — and the flag below makes the adapters refuse the fallback too.
        $isFreebie = $isTrial || $isEmergency;

        // A 0/negative duration means "unlimited" (consistent with provisionManual), not
        // "expires right now" — otherwise the account is born expired and the next sync kills it.
        $durationMinutes = $days * 1440 + $hours * 60;
        $expiresAt = $durationMinutes > 0 ? now()->addMinutes($durationMinutes) : null;

        // «شروع پس از اولین استفاده»: for a plan sold this way the duration is a HOLD window, not an
        // expiry. Only the panel sees the first connection, so the app hands over the duration and
        // holds no expiry of its own until the panel reports a real one.
        //
        // Restricted to ordinary plan purchases on purpose. A trial, a custom build and an emergency
        // config are all deliberately short-lived — a trial that only starts counting when the
        // customer feels like it is not a trial, and an emergency config exists to be used now.
        //
        // The hold is counted in whole days on every panel that supports it, so an hour-long plan
        // holds for its length rounded UP to a day: the customer gets at least what they paid for.
        $holdDays = (! $isTrial && ! $isCustom && ! $isEmergency && $plan?->start_on_first_use && $durationMinutes > 0)
            ? $days + ($hours > 0 ? 1 : 0)
            : null;
        $lastError = null;
        // Every attempt, in order, so a partial outcome can be read afterwards instead of guessed.
        //
        // The loop used to keep only `$lastError` and throw it, so a service built on the THIRD
        // candidate looked identical to one built on the first: the two panels that refused it, and
        // why, were gone. That is the whole of what «چرا روی این سرور ساخته شد؟» and «چند مقصد
        // ناموفق بود؟» need, and admins were reading panel logs to reconstruct it.
        $attempts = [];

        // A previous attempt got an account out of a panel and then failed to record it (see the
        // catch below). Go back to THAT node first, so the retry adopts the account it already made
        // — through `claim` — instead of the least-loaded pick building a twin somewhere else.
        // The same for a create whose answer was lost (see `ambiguous_build` below): back there first.
        $unrecorded = (int) ($order->meta['unrecorded_build']['location_id'] ?? $order->meta['ambiguous_build']['location_id'] ?? 0);
        if ($unrecorded > 0 && $candidates->contains('id', $unrecorded)) {
            $candidates = $candidates
                ->reject(fn (Location $l) => (int) $l->id === $unrecorded)
                ->prepend($candidates->firstWhere('id', $unrecorded))
                ->values();
        }

        // Try each healthy location; fall over to the next if provisioning fails.
        foreach ($candidates as $location) {
            $panel = $location->panel;
            if (! $panel) {
                continue;
            }
            $attemptStartedAt = microtime(true);
            // Set the moment a panel hands an account back. After that, a failure is OURS, not the
            // panel's, and failing over would leave a live account nobody references here.
            $built = null;

            try {
                // A giveaway on a location the panel cannot pin is refused here rather than built
                // unrestricted. Inside the fail-over loop, so a shop whose FIRST node is unpinnable
                // still gets its test on the next one instead of no test at all.
                if ($isFreebie && trim((string) $location->external_ref) === '') {
                    $lastError = new RuntimeException(
                        "Location «{$location->name}» on panel «{$panel->name}» has no inbound/group id, "
                        .'so a free account there would be attached to every location on the panel.'
                    );
                    $attempts[] = self::attempt($panel, $location, $lastError, $attemptStartedAt);

                    continue;
                }

                $adapter = $this->factory->make($panel);

                // Selling «starts on first use» and then starting the clock immediately would be
                // charging for days the customer never got. Fail over to the next location instead;
                // if none can hold, the order fails loudly into the existing refund path, which is
                // recoverable in a way a silently mistimed service is not. The catalog guard should
                // mean this never fires.
                if ($holdDays !== null && ! $adapter->supportsDelayedStart()) {
                    $lastError = new RuntimeException(
                        "Panel «{$panel->name}» cannot hold a service until first use."
                    );
                    $attempts[] = self::attempt($panel, $location, $lastError, $attemptStartedAt);

                    continue;
                }

                $pd = $location->protocol_defaults ?? [];
                // Resolved ONCE per attempt, from the one resolver, and then reused for the spec,
                // for what is stored on the account and for the admin's diagnosis. It used to be
                // recomputed inline inside the spec, so nothing else could see what had been asked
                // for — including the code that then had to explain the outcome.
                $mode = InboundMode::of($panel);
                // A trial's targets are its own locations, not the panel's sale mode: a test is
                // attached to exactly what the claim named, and «partial» means fewer than THAT.
                $targets = $isTrial
                    ? [
                        'refs' => $trialSpan['refs'] ?? array_values(array_filter([trim((string) $location->external_ref)])),
                        'dropped' => $trialSpan['dropped'] ?? [],
                        'widened' => false,
                    ]
                    // An emergency config is pinned to its one location: the panel's sale mode is not
                    // asked, so it is never stamped «fell back» for a choice it was never meant to use.
                    : ($isFreebie ? [
                        'refs' => array_values(array_filter([trim((string) $location->external_ref)])),
                        'dropped' => [], 'widened' => false, 'fellBack' => false,
                    ] : InboundMode::resolve(
                        $panel,
                        $plan,
                        // «👤 مثل کاربر الگو»: that user's locations as the panel has them NOW. Not read
                        // for a free test or an emergency config: those are pinned, the refs unused.
                        $mode === InboundMode::TEMPLATE && ! $isFreebie ? $this->templateRefs($adapter, $panel) : null,
                        // …and where the service goes if the seller's own choice resolves to nothing.
                        (string) $location->external_ref,
                    ));
                $this->reportFallback($panel, $mode, $targets);
                // «ali_6788755» — the buyer's own name for the service, then their Telegram id, or
                // whichever of the six shapes this shop chose (UsernameStyle). Named per panel and
                // inside the failover loop on purpose: the name has to be free on the panel this
                // attempt is actually provisioning onto, and a failover moves to another. Passing
                // this order's id excludes its own row, so a retry recomputes the same name instead
                // of stepping around the account the previous attempt already wrote.
                $spec = new AccountSpec(
                    label: ServiceUsername::forOrder(
                        $order->tenant,
                        $order,
                        $order->botUser,
                        $panel->id,
                        $order->id,
                    ),
                    protocols: $protocols,
                    dataLimitGb: $dataLimitGb,
                    expiresAt: $expiresAt,
                    locationRef: $location->external_ref,
                    ipLimit: $ipLimit,
                    security: $pd['security'] ?? null,
                    network: $pd['network'] ?? null,
                    flow: $pd['flow'] ?? null,
                    holdDays: $holdDays,
                    // Written into the panel's own note/comment field, so the row explains itself
                    // there: «115027650 | hakimham | buy | 100GB | TRK-…».
                    note: ServiceNote::forOrder($order),
                    meta: [
                        // «کاربر روی چه لوکیشن‌هایی ساخته شود» — never fanned out for an account
                        // nobody paid for. A trial spread across every inbound hands out the VIP
                        // group with the test.
                        //
                        // The one exception is a trial the seller spread over «📡 همهٔ لوکیشن‌های
                        // فعال»: it fans out to an EXPLICIT list of pinnable refs, and with
                        // `pin_location` still set the adapters narrow to exactly that list and never
                        // widen it (AbstractPanelAdapter::sellableRefs()).
                        'all_inbounds' => $trialSpan !== null || (! $isFreebie && InboundMode::fansOut($mode)),
                        // And the stronger half: an adapter that cannot pin this account to ONE
                        // inbound must fail rather than attach it to all of them. See below.
                        'pin_location' => $isFreebie,
                        // Which locations the fan-out may cover: the plan's own ticks under
                        // «📦 لوکیشن‌های همین پلن», every sellable location of the panel under
                        // «📡 همهٔ لوکیشن‌های این پنل». Either way only locations the seller has
                        // «فروش» switched ON for — see AbstractPanelAdapter::sellableRefs().
                        'inbound_refs' => $targets['refs'],
                        // The seller named these locations themselves: never widened to the whole panel
                        // when the panel no longer has them — see AbstractPanelAdapter::sellableRefs().
                        'strict_refs' => in_array($mode, [InboundMode::FIXED, InboundMode::TEMPLATE], true),
                    ],
                    // What to do if the panel says the name is already taken: adopt it only if it
                    // can be proved to be this order's. See claimFor().
                    claim: self::claimFor($order),
                    // «نوع ریست حجم» — the plan's cycle, for a plan purchase only: a trial, a custom
                    // build and an emergency config are one-off volumes with nothing to refill.
                    resetStrategy: (! $isTrial && ! $isCustom && ! $isEmergency) ? ResetStrategy::of($plan) : null,
                    // Per order, never per attempt: a retry has to send the same key for the panel
                    // to recognise its own earlier create (WGPanel's unique external_ref).
                    reference: self::panelReference($order),
                );

                $result = $built = $adapter->createAccount($spec);

                // The PANEL's own subscription link. A panel that reports nothing usable (a bare
                // path, an empty string, or a sub service that is switched off) leaves this null
                // and the customer is delivered their individual configs instead.
                $subToken = Account::where('order_id', $order->id)->value('sub_token')
                    ?: Str::random(32);
                $subUrl = self::panelSubUrl($result->subscriptionUrl);

                // Stamp trial (so cleanup can purge burnt trials); carry the buyer-chosen name
                // (custom plan) as the display label shown in "my services".
                $accountMeta = ['trial' => $isTrial];
                // The cycle the panel was just told to run, so a renewal onto another plan can tell
                // whether the panel needs re-telling (see renew()). Stamped only when there is one.
                if ($spec->resetStrategy !== null) {
                    $accountMeta['data_reset'] = $spec->resetStrategy;
                }
                if ($isEmergency) {
                    $accountMeta['emergency'] = true;
                }
                // Sold as «♾ نامحدود منصفانه»? Frozen here — see Account::isFairUse().
                $accountMeta['fair_use'] = $plan !== null && ! $isTrial && ! $isCustom && ! $isEmergency && $plan->isFairUse();
                if (! empty($order->meta['custom_name'])) {
                    $accountMeta['label'] = $order->meta['custom_name'];
                }

                $account = Account::updateOrCreate(
                    ['order_id' => $order->id],
                    [
                        'tenant_id' => $order->tenant_id,
                        'bot_user_id' => $order->bot_user_id,
                        'panel_id' => $panel->id,
                        // The node this account really landed on — the loop may have failed over
                        // past the preferred one, so this is the only place that knows.
                        'location_id' => $location->id,
                        'external_id' => $result->externalId,
                        'sub_token' => $subToken,
                        'subscription_url' => $subUrl,
                        'configs' => $result->configs,
                        // A metered service holds no quota of its own. The number sent to the panel
                        // is an allowance the wallet renews, and writing it here would put it in
                        // front of every «you have used 80% of your data» notice and every usage
                        // bar in the app — telling a pay-as-you-go customer they are running out of
                        // a plan they did not buy.
                        'data_limit_gb' => $isMetered ? null : ($result->dataLimitGb ?? $dataLimitGb),
                        'metered_ceiling_bytes' => $isMetered
                            ? MeteredBilling::ceilingFor(0, $meteredRate, $walletBalance)
                            : null,
                        'ip_limit' => $ipLimit,
                        'used_traffic_bytes' => $result->usedTrafficBytes,
                        // A held account has no expiry yet, and must not inherit the absolute one
                        // computed above — writing it would bill the customer from checkout for a
                        // service whose clock has not started, and would put it in front of the
                        // expiry reminder and grace crons.
                        'expires_at' => $result->notStarted ? null : ($result->expiresAt ?? $expiresAt),
                        'starts_on_first_use' => $result->notStarted,
                        'hold_days' => $result->holdDays ?? ($result->notStarted ? $holdDays : null),
                        'status' => self::normalizeStatus($result->status),
                        'last_sync_at' => now(),
                        // WHERE this service really is, in the panel's own ids. The panel's answer
                        // when it gives one (3x-ui echoes `inboundIds`, Marzban its `inbounds` map,
                        // PasarGuard `group_ids`); otherwise the set we asked for, which for a
                        // single-location build is the one node and is never a guess.
                        'location_refs' => self::builtRefs($result, $spec, $location),
                        'meta' => $accountMeta,
                    ],
                );

                // Decrement finite plan stock on a real sale and alert admins on low/out of stock.
                $this->decrementStock($order, $plan, $isTrial, $isCustom);

                // Meter the volume this panel just handed out against the traffic package the seller
                // bought on it. Trials and emergency configs are metered too — a free gigabyte costs
                // the seller exactly what a sold one does, and the test is the fastest way to spend a
                // package. A metered (pay-per-GB) service has no allocation to count here: what it is
                // given is a wallet ceiling the meter re-raises, and counting each raise would charge
                // the quota several times for the same gigabytes. Those are counted in addTraffic().
                // Only on the run that actually BUILT it, for the same reason decrementStock keeps
                // its `stock_decremented` marker one line up: `updateOrCreate` can re-run (a queue
                // retry, an admin re-provision), createAccount() adopts the account it already made
                // through `claim`, and a second pass hands out no new volume. Counting it again
                // would walk the meter past a ceiling the panel has not reached and shut a
                // still-sellable server out of the shop.
                //
                // Best-effort from here on: the account row exists, so the service is real, and a
                // meter that cannot be written is an alert — not a reason to fail a live order.
                if (! $isMetered && $account->wasRecentlyCreated) {
                    try {
                        PanelQuota::record($panel, (float) ($account->data_limit_gb ?? 0));
                    } catch (Throwable $e) {
                        report($e);
                    }
                }

                if (isset($order->meta['unrecorded_build'])) {
                    $this->settleUnrecorded($order, $account);
                }
                if (isset($order->meta['ambiguous_build'])) {
                    $this->settleAmbiguous($order, $account);
                }

                $attempts[] = self::attempt($panel, $location, null, $attemptStartedAt);
                $this->recordOutcome($order, $attempts, $account, $targets);

                return $account;
            } catch (Throwable $e) {
                $lastError = $e;
                $attempts[] = self::attempt($panel, $location, $e, $attemptStartedAt);

                if ($built !== null) {
                    // The panel built it; writing it down here failed (a deadlock, a dropped
                    // connection). Moving on to the next location used to leave this account live
                    // and unreferenced on panel A while a second one was built elsewhere — and it
                    // was never reported. So: say so, write down where it is, and let the queue
                    // retry come back here, where `claim` adopts it by this order's tracking note.
                    report($e);
                    try {
                        $order->stampMeta(['unrecorded_build' => [
                            'panel_id' => $panel->id,
                            'location_id' => $location->id,
                            'external_id' => $built->externalId,
                            'error' => mb_substr($e->getMessage(), 0, 300),
                            'at' => now()->toIso8601String(),
                        ]]);
                    } catch (Throwable $inner) {
                        report($inner);
                    }
                    $this->recordOutcome($order, $attempts, null, null);

                    throw $e;
                }

                // The create may have landed with only its answer lost (a read timeout, a gateway that
                // gave up waiting). Moving on would build a second account elsewhere and leave this one
                // live on the panel, paid for by nobody. So once per location: write down where, and let
                // the queue retry come back HERE first, where `claim` adopts the account if it exists
                // and builds it if it does not. Lost again on the retry, it falls over as before and the
                // shop is told an extra account may be left (settleAmbiguous).
                if (AbstractPanelAdapter::mayHaveLanded($e)
                    && (int) ($order->meta['ambiguous_build']['location_id'] ?? 0) !== (int) $location->id) {
                    try {
                        $order->stampMeta(['ambiguous_build' => [
                            'panel_id' => $panel->id,
                            'location_id' => $location->id,
                            'error' => mb_substr($e->getMessage(), 0, 300),
                            'at' => now()->toIso8601String(),
                        ]]);
                    } catch (Throwable $inner) {
                        report($inner);
                    }
                    $this->recordOutcome($order, $attempts, null, null);

                    throw $e;
                }

                continue;
            }
        }

        // Nothing was built. The attempts are stamped anyway — «tried three servers, here is what
        // each one said» is the only useful thing to show an admin about a paid order that failed,
        // and it was being thrown away with the loop.
        $this->recordOutcome($order, $attempts, null, null);

        throw $lastError ?? new RuntimeException("Order #{$order->id}: provisioning failed on all locations.");
    }

    /**
     * The locations a multi-location trial is attached to, re-checked now — or null for a test on one.
     *
     * The claim wrote `trial_location_ids`; this is where that list is made safe to hand a panel. It
     * is asked again here rather than trusted because an order can wait in the queue (or be retried
     * by an admin days later): a location the seller has since switched off for sale, emptied of its
     * inbound id, or lost from the panel is dropped, and the rest still get their test.
     *
     * Only locations of the trial's OWN panel, only pinnable ones, and only on a panel type whose
     * adapter can attach one account to an explicit set (TrialPolicy::SPANNING_TYPES). Anything less
     * than two usable locations is a single-location test, built exactly as before.
     *
     * @return array{locations:Collection<int,Location>, refs:list<string>, protocols:list<string>, dropped:list<string>}|null
     */
    private static function trialSpan(Order $order, ?Location $home): ?array
    {
        $ids = array_values(array_unique(array_map('intval', (array) ($order->meta['trial_location_ids'] ?? []))));
        if (! $home || ! $home->panel || count($ids) < 2 || ! TrialPolicy::spansLocations($home->panel)) {
            return null;
        }

        $asked = Location::with('panel')->where('panel_id', $home->panel_id)->whereIn('id', $ids)->get();
        $usable = TrialPolicy::eligible($asked);
        $dropped = $asked->reject(fn (Location $l) => $usable->contains('id', $l->id))
            ->map(fn (Location $l) => (string) $l->name)->values()->all();

        if ($usable->count() < 2) {
            return null;
        }

        $protocols = $usable->pluck('protocol')->filter()->map(fn ($p) => strtolower((string) $p))->unique()->values()->all();

        return [
            'locations' => $usable,
            'refs' => $usable->map(fn (Location $l) => trim((string) $l->external_ref))->unique()->values()->all(),
            'protocols' => $protocols !== [] ? $protocols : ['vless'],
            'dropped' => $dropped,
        ];
    }

    /**
     * One line of the provisioning log: which server, which node, and what it said.
     *
     * The message is the panel's own words, truncated — never the exception object and never a
     * stack trace, because this is stored on the order and read on a screen. Credentials never
     * appear in an adapter's exception message (each one reports the operation, the HTTP status and
     * the panel's `msg`), which is what makes it safe to keep.
     *
     * @return array{panel_id:int, panel:string, location_id:int, location:string, ref:?string, ok:bool, error:?string, at:string}
     */
    private static function attempt(Panel $panel, Location $location, ?Throwable $error, ?float $startedAt = null): array
    {
        return [
            'panel_id' => (int) $panel->id,
            'panel' => (string) $panel->name,
            'location_id' => (int) $location->id,
            'location' => (string) $location->name,
            'ref' => ($ref = trim((string) $location->external_ref)) !== '' ? $ref : null,
            'ok' => $error === null,
            'error' => $error ? mb_substr($error->getMessage(), 0, 500) : null,
            // How long this panel took to answer.
            //
            // «چرا ساخت کانفیگ طول کشید؟» had no answer anywhere: the record said which panels were
            // tried and what they said, and nothing about the only quantity that matters when a
            // customer is waiting. A dead candidate costs a full connect+read timeout — 23 seconds
            // on the shared client — before the loop moves on, so a service built on the third node
            // can take a minute with every attempt reporting «ok» in the end. This is what tells
            // the seller it was the SERVER and not the bot.
            'ms' => $startedAt !== null ? (int) round((microtime(true) - $startedAt) * 1000) : null,
            'at' => now()->toIso8601String(),
        ];
    }

    /**
     * What the panel says the account is attached to, or failing that what we asked for.
     *
     * Order matters. The panel's own answer is the truth — it is the only party that knows whether
     * the inbound ids it was handed all resolved — and a set that came back SHORTER than the one
     * requested is precisely the partial outcome the app could not see before. When the panel does
     * not echo the attachment (a fork, or a panel family with one inbound per account), the
     * requested set is used, and when that is empty the single node is, which is never a guess.
     *
     * @return list<string>
     */
    private static function builtRefs(AccountResult $result, AccountSpec $spec, Location $location): array
    {
        if ($result->locationRefs !== null && $result->locationRefs !== []) {
            return $result->locationRefs;
        }

        $asked = ($spec->meta['all_inbounds'] ?? false)
            ? array_values(array_filter(array_map(
                fn ($r) => trim((string) $r),
                (array) ($spec->meta['inbound_refs'] ?? []),
            ), fn (string $r) => $r !== ''))
            : [];

        if ($asked !== []) {
            return $asked;
        }

        $own = trim((string) ($spec->locationRef ?? $location->external_ref));

        return $own !== '' ? [$own] : [];
    }

    /**
     * «👤 مثل کاربر الگو» — the locations the template user is on right now, read from the panel.
     *
     * Every adapter already reports a user's locations as `locationRefs` (PasarGuard's `group_ids`,
     * 3x-ui's `inboundIds`, …), so this is one read on any panel that can fan out. Null when it cannot
     * be read — the user was deleted or renamed, the panel is slow — and InboundMode::resolve() then
     * builds on the order's own location; the reason is reported, never swallowed.
     *
     * @return list<string>|null
     */
    private function templateRefs(PanelAdapter $adapter, Panel $panel): ?array
    {
        $username = InboundMode::template($panel);
        if ($username === null) {
            return null;
        }

        try {
            $refs = $adapter->getAccount($username)->locationRefs;
        } catch (PanelRequestFailed $e) {
            // Only «no such user» falls back to the order's location. A timeout or a 5xx is the panel
            // being slow, not the template being gone: building a PAID service on one location for
            // it under-delivered silently — so it throws, and the attempt fails over or retries.
            if (! $e->isNotFound()) {
                throw $e;
            }
            report($e);

            return null;
        }

        return is_array($refs) ? array_values(array_map('strval', $refs)) : null;
    }

    /** The seller's own placement could not be used for this build — said once, where it happened. */
    private function reportFallback(Panel $panel, string $mode, array $targets): void
    {
        if (! ($targets['fellBack'] ?? false)) {
            return;
        }

        report(new RuntimeException(sprintf(
            'Panel #%d «%s» builds on «%s», which resolved to no location (%s); the service was built on the order\'s own location instead.',
            $panel->id,
            $panel->name,
            $mode,
            $mode === InboundMode::TEMPLATE
                ? 'template user «'.(InboundMode::template($panel) ?? '').'» could not be read or is on no location'
                : 'every picked location is gone from the panel',
        )));
    }

    /**
     * Stamp the order with what provisioning actually did.
     *
     * Kept on the ORDER rather than the account because a failed provision has no account, and the
     * failed case is the one somebody needs to read. `outcome` is the three-way answer the app owed
     * every screen that used to say «✅ ساخته شد» on the strength of not having thrown:
     *
     *   ok       — built, on every target that was asked for
     *   partial  — built, but on FEWER locations than intended: a candidate was refused before the
     *              one that worked, or the plan's ticks resolved to fewer refs than were ticked, or
     *              the panel came back attached to fewer inbounds than it was handed
     *   failed   — nothing was built
     *
     * Best-effort: a service that exists must never be reported as a failure because the note about
     * it could not be written.
     *
     * @param  list<array<string,mixed>>  $attempts
     * @param  array{refs:list<string>, dropped:list<string>, widened:bool, fellBack?:bool}|null  $targets
     */
    private function recordOutcome(Order $order, array $attempts, ?Account $account, ?array $targets): void
    {
        try {
            $failedBefore = count(array_filter($attempts, fn (array $a) => $a['ok'] === false));
            $short = $account !== null
                && $targets !== null
                && $targets['refs'] !== []
                && count((array) $account->location_refs) < count($targets['refs']);

            $outcome = match (true) {
                $account === null => 'failed',
                $failedBefore > 0 || $short || ($targets['dropped'] ?? []) !== [] || ($targets['widened'] ?? false)
                    || ($targets['fellBack'] ?? false) => 'partial',
                default => 'ok',
            };

            // Key-level: `$order` is the job's copy from before the panel call.
            $order->stampMeta([
                'provisioning' => [
                    'outcome' => $outcome,
                    'attempts' => array_slice($attempts, -10),
                    'requested_refs' => $targets['refs'] ?? [],
                    'built_refs' => $account ? array_values((array) $account->location_refs) : [],
                    // Ticked on the plan but not usable right now — sale off, or gone from the panel.
                    'skipped_locations' => $targets['dropped'] ?? [],
                    // The plan's ticks resolved to nothing on this panel, so the fan-out fell back
                    // to the panel's whole sellable set. A catalogue mismatch worth saying out loud.
                    'widened_to_panel' => (bool) ($targets['widened'] ?? false),
                    // «📌 لوکیشن ثابت» / «👤 کاربر الگو» resolved to nothing, so the service was built
                    // on the order's own location instead — see InboundMode::resolve().
                    'mode_fell_back' => (bool) ($targets['fellBack'] ?? false),
                    // The whole fail-over loop, so «۴ ثانیه» and «۵۱ ثانیه» are told apart without
                    // adding up the attempts by hand. Summed from the attempts rather than timed
                    // here: this method is called from several places and a timer started in one of
                    // them is not in scope in the others.
                    'total_ms' => array_sum(array_map(fn (array $a): int => (int) ($a['ms'] ?? 0), $attempts)),
                    'at' => now()->toIso8601String(),
                ],
            ]);

            Journey::event('provision.'.$outcome, [
                'tenant_id' => (int) $order->tenant_id,
                'order_id' => (int) $order->id,
                'account_id' => $account?->id,
                'type' => (string) $order->type,
                'attempts' => count($attempts),
                'seconds' => (int) round(array_sum(array_map(fn (array $a): int => (int) ($a['ms'] ?? 0), $attempts)) / 1000),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The retry finished what an earlier attempt left unrecorded. Normally it adopted that very
     * account (same panel), and the note is cleared. If the node had gone and the service was
     * built elsewhere, the first account is still live on its panel — kept on the order and told
     * to the shop, because only a person can remove it there.
     */
    private function settleUnrecorded(Order $order, Account $account): void
    {
        $left = (array) ($order->meta['unrecorded_build'] ?? []);

        try {
            if ((int) ($left['panel_id'] ?? 0) === (int) $account->panel_id) {
                $order->stampMeta(['unrecorded_build' => null]);

                return;
            }

            if ($order->tenant) {
                AdminNotifier::send($order->tenant, "⚠️ اکانت اضافه روی پنل\n━━━━━━━━━━━━━━\n"
                    .'سفارش '.$order->tracking_number.' در تلاش قبلی روی پنل #'.((int) ($left['panel_id'] ?? 0))
                    .' با نام «'.((string) ($left['external_id'] ?? '—')).'» ساخته شد ولی ثبت نشد، و این بار روی پنل دیگری ساخته شد.'
                    ."\nآن اکانت اول را دستی از پنل حذف کنید.", stream: 'ops');
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The order's create once lost its answer on one panel (`ambiguous_build`), and it was built after all.
     * On that same panel, `claim` adopted whatever the first create made: nothing left over. On another,
     * the first panel may still hold an account nobody references — the shop is told to look, since only
     * a person can tell whether it is there.
     */
    private function settleAmbiguous(Order $order, Account $account): void
    {
        $left = (array) ($order->meta['ambiguous_build'] ?? []);

        try {
            if ((int) ($left['panel_id'] ?? 0) !== (int) $account->panel_id && $order->tenant) {
                AdminNotifier::send($order->tenant, "⚠️ احتمال اکانت اضافه روی پنل\n━━━━━━━━━━━━━━\n"
                    .'ساخت سفارش '.$order->tracking_number.' روی پنل #'.((int) ($left['panel_id'] ?? 0))
                    .' بی‌جواب ماند (ممکن است ساخته شده باشد) و سرویس روی پنل دیگری ساخته شد.'
                    ."\nاگر اکانتی با شمارهٔ این سفارش در آن پنل هست، دستی حذفش کنید.", stream: 'ops');
            }
            $order->stampMeta(['ambiguous_build' => null]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Decrement a plan's finite stock once per real sale (not trial/custom/manual), under a row
     * lock, and alert the plan owner's admins when stock is low or exhausted. `stock === null`
     * means unlimited. Best-effort: a failure here must never break a completed provision.
     */
    private function decrementStock(Order $order, ?Plan $plan, bool $isTrial, bool $isCustom): void
    {
        if (! $plan || $isTrial || $isCustom || $plan->stock === null) {
            return;
        }
        if ($order->meta['stock_decremented'] ?? false) {
            return; // idempotent per order (updateOrCreate can re-run)
        }

        try {
            $remaining = DB::transaction(function () use ($plan, $order) {
                $locked = Plan::whereKey($plan->id)->lockForUpdate()->first();
                if (! $locked || $locked->stock === null) {
                    return null;
                }
                $new = max(0, (int) $locked->stock - 1);
                $locked->update(['stock' => $new]);
                $order->stampMeta(['stock_decremented' => true]);

                return $new;
            });

            if ($remaining === null) {
                return;
            }

            $tenant = $plan->tenant;
            if (! $tenant || ! $tenant->switch('notify_low_stock', true)) {
                return;
            }
            $threshold = NotificationSettings::forTenant($tenant)['low_stock_threshold'];

            // Somewhere to tap. The alert told an operator that stock had run out and then left
            // them to find the plan by hand — «📦 پلن‌ها» → the right category → the right row →
            // «📦 موجودی» — which is four screens between being told and being able to act, at the
            // one moment the shop is not selling.
            $kb = new InlineKeyboardMarkup()
                ->addRow(NoticeAction::button('📦 افزایش موجودی', "pset:stock:{$plan->id}"))
                ->addRow(NoticeAction::button('📋 صفحهٔ پلن', "aplan:{$plan->id}"));

            if ($remaining === 0) {
                AdminNotifier::send($tenant, "⛔️ اتمام موجودی\n━━━━━━━━━━━━━━\nموجودی پلن «{$plan->name}» به پایان رسید. برای ادامه فروش، موجودی را افزایش دهید.", $kb, stream: 'ops');
            } elseif ($remaining <= $threshold) {
                AdminNotifier::send($tenant, "📉 موجودی کم\n━━━━━━━━━━━━━━\nپلن «{$plan->name}» فقط {$remaining} عدد باقی مانده است.", $kb, stream: 'ops');
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A panel-reported subscription URL, or null when it is not something a client can fetch.
     *
     * Panels are inconsistent here: some return a bare path ("/sub/xxx"), some an empty string,
     * and some nothing at all when their subscription service is disabled. Only an absolute http
     * URL is usable, and the caller falls back to delivering individual configs otherwise.
     */
    private static function panelSubUrl(?string $url): ?string
    {
        return ($url && str_starts_with($url, 'http')) ? $url : null;
    }

    /**
     * The panel adapter for an existing account.
     *
     * A pool-sold (manual) config lives on NO panel — `panel_id` is null by construction — so
     * every panel-side operation on it (renew, add-time, add-volume, add-users) is impossible.
     * Guarded here instead of letting `PanelAdapterFactory::make(null)` raise a TypeError, so the
     * failure the customer sees, and the one stamped on `order.meta.error` for the admin, names
     * the real cause instead of «make(): Argument #1 must be of type Panel, null given».
     * The callers block this at the point of sale; this is the backstop for anything that slips
     * past (an old queued job, an admin retry, auto-renew on a service sold before that guard).
     */
    private function adapterFor(Account $account): PanelAdapter
    {
        if (! $account->panel) {
            throw new RuntimeException(
                "Account #{$account->id} is a pool-sold config with no panel; it cannot be renewed or extended.",
            );
        }

        return $this->factory->make($account->panel);
    }

    /** Add data to an existing account for a traffic top-up order. */
    public function addTraffic(Order $order): Account
    {
        $account = ($order->meta['account_id'] ?? null) ? Account::find($order->meta['account_id']) : null;

        if (! $account) {
            throw new RuntimeException("Top-up: account not found for order #{$order->id}.");
        }

        $gb = (int) ($order->meta['add_gb'] ?? 0);
        $wasUnlimited = (float) ($account->data_limit_gb ?? 0) <= 0;
        $adapter = $this->adapterFor($account);

        // The one RELATIVE write on this path — extend/setDataLimit/setIpLimit are all told an
        // absolute figure computed from the local row, so a retry lands on the same value. This one
        // is not: a retry after the add landed (ReEnable below timing out, the local update failing)
        // asked the panel for the gigabytes AGAIN, once per queue try and once per «🔄 تلاش مجدد».
        // So the add is stamped on the order the moment the panel accepts it, and a retry carries on
        // from there instead of repeating it.
        $applied = $order->meta['add_gb_applied'] ?? null;
        if (is_array($applied)) {
            $result = null;
            $appliedLimit = isset($applied['limit']) ? (float) $applied['limit'] : null;
        } else {
            // …and the add can land with the adapter still throwing (its read-back timed out), before
            // that stamp. So the absolute target is stamped first, and a retry SETS it instead of adding
            // — unless another add-on or renewal landed since, whose volume that cap would take back.
            $stamp = self::retryStamp($order, 'add_gb_applied', 'add_gb_target');
            // …nor a change with no order behind it — an admin's «تغییر حجم», a gift: a cap that is
            // neither where this add started nor where it aimed was moved by someone else since.
            if ($stamp !== null && isset($stamp['base'])
                && abs((float) $account->data_limit_gb - (float) $stamp['base']) > 0.0005
                && abs((float) $account->data_limit_gb - (float) $stamp['limit']) > 0.0005) {
                $stamp = null;
            }
            $target = $stamp !== null ? (float) $stamp['limit'] : null;
            if ($target !== null) {
                $result = $adapter->setDataLimit($account->external_id, $target);
            } else {
                if (! $wasUnlimited) {
                    $order->stampMeta(['add_gb_target' => [
                        'limit' => $target = (float) $account->data_limit_gb + $gb,
                        'base' => (float) $account->data_limit_gb,
                        'at' => now()->toIso8601String(),
                    ]]);
                }
                $result = $adapter->addTraffic($account->external_id, $gb);
            }
            $appliedLimit = $result->dataLimitGb ?? $target;
            $order->stampMeta(['add_gb_applied' => ['limit' => $appliedLimit, 'at' => now()->toIso8601String()]]);
        }
        // Extra volume is bought by exactly the customer whose volume ran out — which is the moment
        // x-ui switched their client off. See ReEnable.
        ReEnable::afterNewPeriod($adapter, $account, $result);

        // Every adapter deliberately leaves an unlimited account unlimited, and then reports back
        // dataLimitGb = null. Falling through to `0 + $gb` wrote a cap the panel does not have —
        // and sync never clears it (null keeps the local value), so the customer's unlimited
        // service started raising 80/95/100% "your volume ran out" alarms forever.
        $previousLimit = $wasUnlimited ? null : (float) $account->data_limit_gb;
        $newLimit = $wasUnlimited ? null : ($appliedLimit ?? ((float) $account->data_limit_gb + $gb));
        $account->update([
            'data_limit_gb' => $newLimit,
            // Not «active» on a service whose TIME has run out: more volume does not bring it back —
            // the panel still refuses it on the date — and «active» told the customer otherwise
            // until the next sync corrected it.
            'status' => ReEnable::heldOff($account) ? 'disabled'
                : ($account->expires_at !== null && $account->expires_at->isPast() ? 'expired' : 'active'),
            'last_sync_at' => now(),
            // Re-arm the 80/95/100% usage warnings now that the cap has grown — the ones still ahead
            // of the usage on the new cap, not the ones it is already past (TrafficAlerts).
            'meta' => array_merge($account->meta ?? [], ['traffic_alerts' => TrafficAlerts::rearmed($account, $newLimit, $previousLimit)]),
        ]);

        // Sold volume, on the panel that will carry it — but only when the panel really was asked
        // for more. Every adapter leaves an unlimited account unlimited and the cap above stays
        // null, so a top-up on one allocates nothing: charging the seller's package for it would
        // shut a server out of the shop over gigabytes that were never handed to anybody.
        if (! $wasUnlimited) {
            PanelQuota::record($account->panel, (float) $gb);
        }

        return $account;
    }

    /**
     * The smallest cap this service may be left on, and why it is not zero.
     *
     * Every adapter reads a data limit of zero (or null) as UNLIMITED. So an operator taking 50 GB
     * off a 50 GB service would not be limiting it to nothing — they would be handing out an
     * uncapped account, which is the opposite of what they pressed. The floor keeps a subtraction a
     * subtraction: 10 MB is a service that is over its limit, which is the honest outcome.
     */
    public const MIN_CAP_GB = 0.01;

    /**
     * An operator moving one service's volume by hand — «بشه به حجمش اضافه کرد و کم کرد».
     *
     * Absolute (`setDataLimit`), not relative (`addTraffic`): the panel is told the new ceiling, so
     * the same call raises and lowers it, and a fractional gigabyte survives — addTraffic takes whole
     * GB and would round a 0.5 GB adjustment away to nothing.
     *
     * Returns null when the service cannot take the change, so the caller can say why rather than
     * guess: a pool-sold config has no panel, and an unlimited service has no ceiling to move — one
     * given a cap here would start raising «your volume has run out» alarms on a service that was
     * sold without a limit.
     */
    /**
     * SET the cap, rather than move it — the operation an unlimited service needs.
     *
     * `adjustVolume()` below is a delta, and a delta is meaningless against «unlimited»: there is no
     * number to add fifty to. So «📊 تغییر حجم» refused every unlimited service outright, which a
     * seller read as «حجم نمیشه تغییر داد ولی زمانش میشه» — the time screen, which works from a real
     * date, had no such problem. What they wanted was to put a ceiling on a service sold without
     * one, and there was no way to say it.
     *
     * Null (or ≤ 0) means unlimited, which is the same sentence in the other direction: a capped
     * service can be opened up again. Both are one call to the panel; the bot stores what the panel
     * confirms, not what it asked for.
     */
    public function setVolume(Account $account, ?float $gb): ?Account
    {
        if (! $account->isPanelBacked()) {
            return null;
        }

        // 0 is every panel's word for «no limit», and the adapters take it as such.
        $target = ($gb === null || $gb <= 0) ? 0.0 : max(self::MIN_CAP_GB, round($gb, 3));
        $adapter = $this->adapterFor($account);
        $result = $adapter->setDataLimit($account->external_id, $target);
        if ($this->roomToUse($account, $target)) {
            ReEnable::afterNewPeriod($adapter, $account, $result);
        }

        $previous = (float) ($account->data_limit_gb ?? 0);
        $newLimit = $target > 0 ? ($result->dataLimitGb ?? $target) : null;
        $account->update([
            'data_limit_gb' => $newLimit,
            'last_sync_at' => now(),
            // Re-armed for the same reason a delta re-arms them: the ceiling moved, so this period's
            // 80/95/100% warnings have to be able to fire against the new one.
            'meta' => array_merge($account->meta ?? [], ['traffic_alerts' => TrafficAlerts::rearmed($account, $newLimit, $previous)]),
        ]);

        PanelQuota::record($account->panel, (float) ($account->data_limit_gb ?? 0) - $previous);

        return $account->fresh();
    }

    /**
     * Does a ceiling of `$targetGb` leave this service anything to use? Only then is switching it back
     * on worth doing: a cap still under what has been used is one the panel disables again on its next
     * pass, and an operator TAKING volume away is not asking for a dead service to be woken.
     */
    private function roomToUse(Account $account, float $targetGb): bool
    {
        return $targetGb <= 0 || $targetGb * MeteredBilling::BYTES_PER_GB > (int) ($account->used_traffic_bytes ?? 0);
    }

    public function adjustVolume(Account $account, float $deltaGb): ?Account
    {
        if (! $account->isPanelBacked() || (float) ($account->data_limit_gb ?? 0) <= 0) {
            return null;
        }

        $this->panelWritten = false;
        $target = max(self::MIN_CAP_GB, round((float) $account->data_limit_gb + $deltaGb, 3));
        $adapter = $this->adapterFor($account);
        $result = $adapter->setDataLimit($account->external_id, $target);
        $this->panelWritten = true;
        if ($this->roomToUse($account, $target)) {
            ReEnable::afterNewPeriod($adapter, $account, $result);
        }

        $previous = (float) $account->data_limit_gb;
        $newLimit = $result->dataLimitGb ?? $target;
        $account->update([
            'data_limit_gb' => $newLimit,
            'last_sync_at' => now(),
            // The ceiling moved, so this period's 80/95/100% warnings have to be re-armed: a service
            // already past 80% of the old cap would otherwise never warn again on the new one.
            'meta' => array_merge($account->meta ?? [], ['traffic_alerts' => TrafficAlerts::rearmed($account, (float) $newLimit, $previous)]),
        ]);

        // An operator's hand adjustment moves the panel's meter with it, in both directions — this
        // is the one path that can also GIVE volume back, and a shop correcting a mistake should not
        // be left carrying it against their quota forever.
        PanelQuota::record($account->panel, (float) $account->data_limit_gb - $previous);

        return $account;
    }

    /**
     * The same, for the clock. A negative delta can retire a service, and then it says «expired».
     *
     * Refused on a service with no expiry at all. That is either an unlimited-time account — giving
     * it a date would end a service that was sold never to end — or one waiting for its first use,
     * where writing an expiry would start a clock the customer has not started.
     */
    public function adjustDays(Account $account, int $deltaDays): ?Account
    {
        if (! $account->isPanelBacked() || ! $account->expires_at) {
            return null;
        }

        // Floored at now(): a panel handed a date in the past is a panel each adapter treats
        // differently, and «expired» is the whole of what the operator meant by it.
        $target = $account->expires_at->copy()->addDays($deltaDays);
        $target = $target->isPast() ? now() : $target;

        $this->panelWritten = false;
        $adapter = $this->adapterFor($account);
        $result = $adapter->extend($account->external_id, $target);
        $this->panelWritten = true;
        $expiry = $result->expiresAt ?? $target;
        // Days handed to an expired service are days it can be used on — which on x-ui means switched
        // back on, see ReEnable. Not for a pull-back that retires it — judged by what was asked for: a panel that
        // refuses a past date (Remnawave) is given the next minute, which is not a new period.
        $over = $target <= now() || $expiry <= now();
        if (! $over) {
            ReEnable::afterNewPeriod($adapter, $account, $result);
        }

        $account->update([
            'expires_at' => $expiry,
            'status' => $over ? 'expired' : (ReEnable::heldOff($account) ? 'disabled' : 'active'),
            'last_sync_at' => now(),
            // A service pushed forward should warn again on the way to the new date, and one pulled
            // back must not be reported as expiring twice.
            'meta' => array_merge($account->meta ?? [], ['reminders_sent' => [], 'expiry_reminded' => false]),
        ]);

        return $account;
    }

    /**
     * Manual sale: atomically claim an unsold config from the plan's pool and wrap it in a
     * panel-less Account. Idempotent per order (a replayed job returns the same account).
     */
    private function provisionManual(Order $order, Plan $plan): Account
    {
        if ($existing = Account::where('order_id', $order->id)->first()) {
            return $existing;
        }

        // An item already RESERVED for this order — a gift claims its pool item in the same
        // transaction as the use of the code, so two people redeeming the last
        // one cannot both be promised it. Hand over that item, not a second one.
        $reserved = ManualConfig::where('plan_id', $plan->id)
            ->where('order_id', $order->id)
            ->whereNotNull('sold_at')
            ->whereNull('replaced_at')
            ->orderBy('id')
            ->first();

        $account = $reserved
            ? $this->accountFromManualConfig($order, $plan, $reserved)
            : $this->claimManualConfig($order, $plan);
        $this->alertManualPool($plan);

        return $account;
    }

    private function claimManualConfig(Order $order, Plan $plan): Account
    {
        return DB::transaction(function () use ($order, $plan) {
            $config = $this->reserveManualConfig($order, $plan);

            if (! $config) {
                throw new RuntimeException("Manual sale: no config left in pool for plan #{$plan->id}.");
            }

            return $this->accountFromManualConfig($order, $plan, $config);
        });
    }

    /**
     * Take one pool item for `$order`, under a row lock — or null when the pool is empty.
     *
     * Call it inside a transaction. Sellable FOR THIS PLAN, not merely unsold: an item whose own date
     * has passed, or that dies before the plan's advertised duration is up, is stock the seller has
     * to fix — and handing either to a paying customer is the one thing this pool must never do.
     * Soonest-expiring first among the ones that qualify, so dated stock is spent before it lapses.
     */
    public function reserveManualConfig(Order $order, Plan $plan): ?ManualConfig
    {
        $config = ManualConfig::where('plan_id', $plan->id)
            ->sellable($plan)
            ->lockForUpdate()
            ->orderByRaw('CASE WHEN expires_on IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expires_on')
            ->orderBy('id')
            ->first();

        $config?->update(['sold_at' => now(), 'order_id' => $order->id]);

        return $config;
    }

    /**
     * The service row a handed-over item becomes — shared by the pool and by a hand delivery.
     *
     * Both write the same thing: a `manual_configs` row is the payload, and this is the `accounts`
     * row that makes it a service the customer owns. The pool CLAIMS its item and a queued order's
     * item is TYPED by the seller hours later, and that is the only difference between them — so
     * the product card, «📎 دریافت فایل», the resend button and the warranty flow work for both
     * without knowing which happened.
     *
     * `delivered_at` is stamped here rather than by either caller, because here is the moment the
     * customer actually has it. For a pool sale that is the same instant as `created_at`; for a
     * queued one it is hours later, and the warranty and expiry clocks both start from it.
     */
    public function accountFromManualConfig(Order $order, ?Plan $plan, ManualConfig $config): Account
    {
        return Account::create([
            'order_id' => $order->id,
            'tenant_id' => $order->tenant_id,
            'bot_user_id' => $order->bot_user_id,
            'panel_id' => null,
            'location_id' => null,   // nothing handed over by hand or from a pool lives on a node

            'external_id' => 'manual-'.$config->id,
            'sub_token' => Str::random(32),
            'subscription_url' => null,
            'configs' => [$config->config],
            'data_limit_gb' => $plan?->data_limit_gb,
            'used_traffic_bytes' => 0,
            // The item's OWN date when it has one. A config minted a month ago and dying on a
            // fixed day is not «thirty days from now», and selling it as though it were is how a
            // customer paid for a month and got three days.
            'expires_at' => $config->expires_on
                ? $config->expires_on->endOfDay()
                : $plan?->expiresFrom(now()),
            'status' => 'active',
            'last_sync_at' => now(),
            'delivered_at' => now(),
            // The item's attached file, if the seller stocked one, rides on the service: it is
            // what ConfigDelivery sends beside the payload, and what «📎 دریافت فایل» on the
            // card re-sends when the customer has lost it.
            'meta' => array_filter([
                'manual' => true,
                'file_id' => $config->file_id ?: null,
                'file_name' => $config->file_name ?: null,
            ]),
        ]);
    }

    /**
     * A manual (config-pool) plan is "in stock" only as long as unsold configs remain, but it has
     * no `stock` column so decrementStock() never covers it — the seller's first warning used to
     * be a customer paying for a service that could not be built. Warn on the same
     * notify_low_stock switch + low_stock_threshold as a normal plan. Best-effort.
     */
    private function alertManualPool(Plan $plan): void
    {
        try {
            $tenant = $plan->tenant;
            if (! $tenant || ! $tenant->switch('notify_low_stock', true)) {
                return;
            }

            $remaining = ManualConfig::where('plan_id', $plan->id)->sellable($plan)->count();
            $threshold = NotificationSettings::forTenant($tenant)['low_stock_threshold'];

            // The same two taps the plan-stock alert carries: straight to restocking, and to the
            // product. This is the alert the whole ready-product feature turns on — «خرید بعدی
            // ناموفق خواهد بود» with nowhere to tap was the operator being told about a fire and
            // left to find the building.
            $kb = new InlineKeyboardMarkup()
                ->addRow(NoticeAction::button('📥 افزودن گروهی', "manualbulk:{$plan->id}"))
                ->addRow(NoticeAction::button('🧾 صفحهٔ محصول', "manualp:{$plan->id}"));

            if ($remaining === 0) {
                AdminNotifier::send($tenant, "⛔️ اتمام موجودی\n━━━━━━━━━━━━━━\nانبار «{$plan->name}» خالی شد. تا افزودن مورد جدید، این محصول «ناموجود» نشان داده می‌شود.", $kb, stream: 'ops');
            } elseif ($remaining <= $threshold) {
                AdminNotifier::send($tenant, "📉 کانفیگ‌های آماده رو به اتمام\n━━━━━━━━━━━━━━\nمخزن پلن «{$plan->name}» فقط {$remaining} کانفیگ فروختنی دارد.", $kb, stream: 'ops');
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Move an account to a different node/panel: provision a fresh
     * account on the target, carry over the remaining time + data cap, then delete the
     * old one. The subscription link/configs are reissued.
     */
    public function migrate(Order $order): Account
    {
        // The same per-service lock as renew(). A move swaps the panel account a renewal writes to:
        // run side by side, the renewal extended the account the move was deleting, and two moves of
        // one service each built a panel account and only the last was kept — the other stayed live
        // on its panel with nobody's name on the row. A wait that runs out fails this try; the queue
        // retries (ProvisionAccountJob releases a LockTimeoutException back to `paid`).
        return Cache::lock('renew:'.(int) ($order->meta['account_id'] ?? 0), 120)
            ->block(30, fn (): Account => $this->migrateLocked($order));
    }

    private function migrateLocked(Order $order): Account
    {
        $account = ($order->meta['account_id'] ?? null) ? Account::find($order->meta['account_id']) : null;
        if (! $account) {
            throw new RuntimeException("Migrate: account not found for order #{$order->id}.");
        }

        $location = Location::with('panel')->find($order->meta['location_id'] ?? 0);
        if (! $location?->panel) {
            throw new RuntimeException("Migrate: target location/panel not found for order #{$order->id}.");
        }

        // A re-run of a move that already landed (a later write failed, «🔄 تلاش مجدد»): the row IS the
        // moved service now, and treating it as «the old one» deleted the customer's live account.
        if (isset($order->meta['moved']) && (int) $account->location_id === (int) $location->id
            && (int) $account->panel_id === (int) $location->panel_id) {
            return $account;
        }

        $plan = $order->plan ?? $account->order?->plan;
        $newPanel = $location->panel;
        $oldPanel = $account->panel;
        $oldExternalId = $account->external_id;

        // Read BEFORE the row is rewritten, because the message the customer gets afterwards is
        // about the difference and there is nowhere else to read it from: the account has already
        // become the new thing by then, and «۱۰ گیگ» is exactly the number they will look for.
        $wasGb = (float) ($account->data_limit_gb ?? 0);
        $usedGb = round(((int) $account->used_traffic_bytes) / 1073741824, 2);

        // Carry the account's current device limit (which may have been raised via "buy extra
        // user") rather than resetting to the plan default.
        $ipLimit = $account->ip_limit ?? $plan?->ip_limit;

        // Carry over the REMAINING volume, not the original cap. The fresh account on the target
        // panel starts at zero used traffic, so re-issuing the full cap would hand the customer a
        // brand-new quota on every node change — which is unlimited by default and usually free.
        // An unlimited account (cap 0/null) stays unlimited; a fully-consumed one keeps a token
        // cap so the panel still limits it instead of reading 0 as «unlimited».
        // (float) not (int): a fractional cap — 0.5 GB trials/emergency configs — must survive.
        //
        // …unless the shop moves people onto dearer nodes by SHRINKING the volume instead of billing
        // the difference (LocationChange::SHRINK). The ratio was worked out and agreed to when the
        // order was made — it is not recomputed here, because the price list may have moved since and
        // the customer is owed what the screen they tapped promised them.
        //
        // A route with its own coefficient («🔀 قوانین انتقال») stamps its ratio the same way, and it
        // may GROW the volume as well as shrink it — so this scales both ways. See TransferRules.
        //
        // An unlimited service moved under a CAPPED plan (MigrationTargets `cap_gb`) has no volume to
        // carry: it starts from that plan's volume, which the customer saw and confirmed.
        $carriedGb = self::remainingGb($account);
        $capGb = isset($order->meta['cap_gb']) && (float) $order->meta['cap_gb'] > 0 ? (float) $order->meta['cap_gb'] : null;
        $newLimitGb = TransferRules::scaleVolume($capGb ?? $carriedGb, (float) ($order->meta['volume_ratio'] ?? 1));

        // And the remaining TIME, by the route's time coefficient: 20 days left at ×0.75 arrive as
        // 15. Stamped on the order at tap time for the same reason as the volume ratio.
        $wasExpiresAt = $account->expires_at;
        $timeRatio = isset($order->meta['time_ratio']) ? (float) $order->meta['time_ratio'] : null;
        $expiresAt = TransferRules::scaleExpiry($wasExpiresAt, $timeRatio);

        // No expiry on the row means one of two things, and neither is «give it the plan's length
        // from now» — which is what this used to do: a «بدون انقضا» service was rebuilt with `now()`
        // as its end (born expired on the target), and a service still waiting for its first
        // connection («شروع پس از اولین استفاده») had its clock started by the move.
        //
        //   · held: the hold moves with it — the same days (scaled by a time coefficient), still
        //     waiting on the target; a target that cannot hold runs them from now instead;
        //   · otherwise: no expiry, as before the move.
        $newAdapter = $this->factory->make($newPanel);
        $wasHoldDays = TransferRules::heldDays($account, $plan);
        $heldDays = TransferRules::scaleHoldDays($wasHoldDays, $timeRatio);
        $holdOnTarget = $heldDays !== null && $newAdapter->supportsDelayedStart();
        if ($heldDays !== null) {
            // Ignored by a panel that is handed holdDays; the date a panel that cannot hold (or
            // starts it anyway) runs out on.
            $expiresAt = now()->addDays($heldDays);
        }

        $mode = InboundMode::of($newPanel);
        $targets = InboundMode::resolve(
            $newPanel,
            $plan,
            $mode === InboundMode::TEMPLATE ? $this->templateRefs($newAdapter, $newPanel) : null,
            (string) $location->external_ref,
        );
        $this->reportFallback($newPanel, $mode, $targets);

        $spec = new AccountSpec(
            // Keeps the customer's name on the moved service — «ali_6788755_o412» — while staying
            // stable across retries and distinct from the account being replaced. See forMigration().
            label: ServiceUsername::forMigration($account, $order),
            protocols: $plan?->protocols ?: ['vless'],
            dataLimitGb: $newLimitGb,
            expiresAt: $expiresAt,
            locationRef: $location->external_ref,
            ipLimit: $ipLimit,
            holdDays: $holdOnTarget ? $heldDays : null,
            note: ServiceNote::forOrder($order),
            meta: [
                'all_inbounds' => InboundMode::fansOut($mode),
                'inbound_refs' => $targets['refs'],
                'strict_refs' => in_array($mode, [InboundMode::FIXED, InboundMode::TEMPLATE], true),
            ],
            // A move's own retry finds the name it already created on the target — under the
            // MIGRATE order's number, which is not the account row's order_id, hence `$account`.
            claim: self::claimFor($order, $account),
            // The cycle moves with the service — the new panel has never heard of it. The one the
            // ACCOUNT runs, not the original plan's: a renewal onto another plan may have changed it.
            resetStrategy: ResetStrategy::ofAccount($account),
            reference: self::panelReference($order),
        );

        $result = $newAdapter->createAccount($spec);
        $stillHeld = $holdOnTarget && $result->notStarted;

        $subToken = $account->sub_token ?: Str::random(32);
        $subUrl = self::panelSubUrl($result->subscriptionUrl);

        // The leftover cap is for THIS cycle only. On a plan whose volume refills, the next reset has
        // to refill to the cycle's cap (the cap the service had before the move, route coefficient
        // applied), not to the leftover — see Support\CycleCap. Only on a target that runs the cycle.
        $cycle = ResetStrategy::ofAccount($account);
        $movedMeta = CycleCap::stamp(
            // A relocation off a dead server is the shop's, not the customer's: it does not spend
            // one of their «تغییر لوکیشن» moves.
            array_merge(($order->meta['auto_relocate'] ?? false) ? ($account->meta ?? []) : LocationChange::recordMove($account->meta ?? []),
                $capGb !== null ? ['fair_use' => false] : [], [
                    'traffic_alerts' => [],
                    // The target account is built enabled and the row is written `active` below, so a
                    // customer's pause does not survive the move. Left behind, the stamp made ReEnable
                    // treat the live service as held off — a later renewal left it disabled on the panel.
                    'paused_at' => null,
                    'paused_reminded_at' => null,
                ]),
            in_array($cycle, $newAdapter->supportedResetStrategies(), true) ? $cycle : null,
            $capGb !== null ? (float) $newLimitGb
                : ($wasGb > 0 ? TransferRules::scaleVolume($wasGb, (float) ($order->meta['volume_ratio'] ?? 1)) : 0.0),
            (float) ($result->dataLimitGb ?? $newLimitGb),
            now(),
        );

        $account->update([
            'panel_id' => $newPanel->id,
            'location_id' => $location->id,
            'external_id' => $result->externalId,
            'sub_token' => $subToken,
            'subscription_url' => $subUrl,
            'configs' => $result->configs,
            'ip_limit' => $ipLimit,
            // The move lands on a new set of inbounds, so the old set is no longer where this
            // service is. Left unwritten, a moved service kept naming the server it came FROM.
            'location_refs' => self::builtRefs($result, $spec, $location),
            // The new panel account really has consumed nothing; the used volume was carried over
            // by shrinking the cap above, so the local counter must agree with the panel.
            'data_limit_gb' => $result->dataLimitGb ?? $newLimitGb,
            'used_traffic_bytes' => 0,
            // Only a time coefficient moves an expiry; a held service keeps waiting (or, on a panel
            // that cannot hold, now runs out on the date it was built with).
            'expires_at' => $stillHeld ? null : ($heldDays !== null ? ($result->expiresAt ?? $expiresAt) : $expiresAt),
            ...($heldDays !== null ? [
                'starts_on_first_use' => $stillHeld,
                'hold_days' => $stillHeld ? ($result->holdDays ?? $heldDays) : null,
            ] : []),
            'status' => 'active',
            'last_sync_at' => now(),
            'meta' => $movedMeta,
        ]);

        // What the move DID, stamped on the order so the notification can say it plainly. A move
        // changes three things a customer will notice — the server, the cap (the remaining volume
        // becomes the new cap) and the used-traffic counter going back to zero — and none of them
        // are visible from the new row alone. Left unsaid, «۱۰ گیگ» turning into «۴ گیگ» reads as
        // the shop taking volume away rather than as the 6 GB they had already spent.
        $order->update(['meta' => array_merge($order->meta ?? [], ['moved' => [
            'from_panel' => (string) ($oldPanel?->name ?? ''),
            'to_panel' => (string) ($newPanel->name ?? ''),
            'was_gb' => $wasGb,
            'used_gb' => $usedGb,
            'now_gb' => $newLimitGb,
            'was_expires_at' => $wasExpiresAt?->toIso8601String(),
            'now_expires_at' => $wasExpiresAt !== null ? $expiresAt?->toIso8601String() : null,
            // A held service's length, before and after (a time coefficient scales it too).
            'was_hold_days' => $wasHoldDays,
            'now_hold_days' => $heldDays,
        ]])]);

        // Point the location at the new one so a future renew/migrate is correct. It must be
        // stamped on the ORIGINATING order (accounts carry no location column, so every caller —
        // serviceRenew, the mini-app renew, auto-renew, and the node picker — reads
        // `$account->order->meta['location_id']`). Writing it only onto the migrate order was a
        // no-op: that order was created with this very location_id. Left stale, a renewal was
        // priced with the OLD node's surcharge and the node picker offered the node the service
        // had just moved TO while hiding the one it came FROM.
        $origin = $account->order;
        if ($origin && (int) $origin->id !== (int) $order->id) {
            $origin->update(['meta' => array_merge($origin->meta ?? [], ['location_id' => $location->id])]);
        }
        $order->update(['meta' => array_merge($order->meta ?? [], ['location_id' => $location->id])]);

        // The service's remaining volume moves from one panel's traffic package to the other's, so
        // the two meters move with it. Crediting the source back is not generosity: those gigabytes
        // are about to stop existing on that panel, and leaving them counted there while also
        // counting them on the target would charge one service's volume to two packages — a shop
        // whose customers move around would hit both ceilings without having sold anything more.
        //
        // The source is credited what LEFT it (the remaining volume before any coefficient), the
        // target charged what ARRIVED: with a coefficient those differ, and crediting the scaled
        // figure would hand the source back gigabytes it never sold — or keep ones it no longer holds.
        if ($carriedGb !== null && $carriedGb > 0) {
            PanelQuota::record($oldPanel, -$carriedGb);
        }
        PanelQuota::record($newPanel, $newLimitGb);

        // Best-effort teardown of the old account on the old panel — but only if the bot built it.
        //
        // A move rebuilds the service on the target panel, so the bot owns the new one outright. The
        // old one it may not have created: an adopted or migrated account was on the seller's panel
        // before the bot knew about it, and «the customer moved servers» is not a reason to delete
        // something from a panel the bot never wrote to. See Account::builtByBot().
        // Never the account just built: a re-run whose row was already rewritten reads the new one as
        // «old», and the claim above adopted that very account.
        $same = (int) $oldPanel?->id === (int) $newPanel->id && $oldExternalId === $result->externalId;
        if ($oldPanel && $account->builtByBot() && ! $same) {
            try {
                $this->factory->make($oldPanel)->deleteAccount($oldExternalId);
            } catch (Throwable $e) {
                report($e);
                // Moving OUT of a panel that refuses writes leaves the old user there, on its quota.
                PanelLeftovers::rememberOn($oldPanel, (string) $oldExternalId, $account->displayName(), 'move', $e);
            }
        }

        return $account;
    }

    /** Add days to an existing account (خرید زمان اضافه) without a full renewal. */
    public function addTime(Order $order): Account
    {
        $account = ($order->meta['account_id'] ?? null) ? Account::find($order->meta['account_id']) : null;

        if (! $account) {
            throw new RuntimeException("Add-time: account not found for order #{$order->id}.");
        }

        $days = (int) ($order->meta['add_days'] ?? 0);
        // No date to add to. A service waiting for its first connection («شروع پس از اولین استفاده»)
        // has its whole length still to come, and counting from now() wrote now()+N over it: five
        // extra days — bought, a bulk «🎁 هدیه روز», a referral reward — and the thirty held ones
        // were gone. Its clock starts here (every panel moves an extended account onto a fixed
        // date), so the extension counts from where the held days reach today.
        $held = $account->starts_on_first_use && ! $account->expires_at;
        // …and a service sold never to end has nothing to extend: giving it now()+N would put an
        // end date on it. Left exactly as it is, the way renew() leaves a timeless plan's date.
        if (! $held && ! $account->expires_at) {
            return $account;
        }
        // A grace extension is a courtesy, not paid time — when the customer tops up, the new
        // period starts from now(), never from the grace-inflated expiry.
        $inGrace = (bool) ($account->meta['grace_granted'] ?? false);
        $base = (! $inGrace && $account->expires_at && $account->expires_at->isFuture()) ? $account->expires_at : now();
        if ($held) {
            $plan = $account->order?->plan;
            $base = (int) $account->hold_days > 0
                ? now()->addDays((int) $account->hold_days)
                : ($plan?->hasExpiry() ? $plan->addDurationTo(now()) : now());
        }
        // A retry after the panel took the days — or may have, its answer lost — aims at the same
        // date, never earlier than the service's own. See renew().
        $stamp = self::retryStamp($order, 'add_days_applied', 'add_days_target');
        $newExpiry = self::stampedExpiry($stamp, $account) ?? $base->copy()->addDays($days);
        if ($stamp === null) {
            $order->stampMeta(['add_days_target' => ['expires_at' => $newExpiry->toIso8601String(), 'at' => now()->toIso8601String()]]);
        }

        $adapter = $this->adapterFor($account);
        $result = $adapter->extend($account->external_id, $newExpiry);
        if (! isset($order->meta['add_days_applied'])) {
            $order->stampMeta(['add_days_applied' => ['expires_at' => $newExpiry->toIso8601String(), 'at' => now()->toIso8601String()]]);
        }
        // Bought days on an expired service — the client x-ui switched off. See ReEnable.
        ReEnable::afterNewPeriod($adapter, $account, $result);

        // A panel that can lengthen a hold (WGPanel from v3) keeps the service waiting for its first
        // connection and answers «not started»: the row says what the panel says, not a running date.
        $stillHeld = $held && $result->notStarted;

        $account->update([
            'expires_at' => $stillHeld ? null : ($result->expiresAt ?? $newExpiry),
            // Started now, by this write — not by a connection the sync would announce as one.
            'starts_on_first_use' => $stillHeld,
            'hold_days' => $stillHeld ? ($result->holdDays ?? $account->hold_days) : $account->hold_days,
            'status' => ReEnable::heldOff($account) ? 'disabled' : 'active',
            'last_sync_at' => now(),
            // Renewed period → remind afresh next cycle; clear any active grace window.
            'meta' => array_merge($account->meta ?? [], ['reminders_sent' => [], 'expiry_reminded' => false, 'grace_granted' => false, 'grace_until' => null]),
        ]);

        return $account;
    }

    /** Raise the concurrent-connection (device/IP) limit of an existing account (خرید کاربر اضافه). */
    public function addUsers(Order $order): Account
    {
        $account = ($order->meta['account_id'] ?? null) ? Account::find($order->meta['account_id']) : null;

        if (! $account) {
            throw new RuntimeException("Add-users: account not found for order #{$order->id}.");
        }

        $add = (int) ($order->meta['add_users'] ?? 0);
        // Current limit falls back to the plan default, then 1, so "extra" is always additive.
        $current = (int) ($account->ip_limit ?? $account->order?->plan?->ip_limit ?? 1);
        $newLimit = max(1, $current + $add);

        $result = $this->adapterFor($account)->setIpLimit($account->external_id, $newLimit);

        $account->update([
            'ip_limit' => $newLimit,
            'status' => self::normalizeStatus($result->status ?? 'active'),
            'last_sync_at' => now(),
        ]);

        return $account;
    }

    /**
     * Set a service's concurrent-user count outright — the admin's «👥 تعداد کاربر» on the service
     * card. Returns null for a service with no panel behind it (a pool-sold config), where there is
     * nothing to write to.
     */
    public function setIpLimit(Account $account, int $limit): ?Account
    {
        if (! $account->panel_id || ! $account->external_id) {
            return null;
        }
        $limit = max(1, $limit);
        $result = $this->adapterFor($account)->setIpLimit($account->external_id, $limit);

        $account->update([
            'ip_limit' => $limit,
            'status' => self::normalizeStatus($result->status ?? $account->status ?? 'active'),
            'last_sync_at' => now(),
        ]);

        return $account->fresh();
    }

    /**
     * The finite data cap the renewed period should run on: the renewal order's plan, falling back
     * to the plan the account was originally sold under. null = the plan is unlimited (or unknown),
     * in which case the caller leaves the existing cap untouched.
     */
    private function planCapGb(Order $order, Account $account): ?float
    {
        $gb = (float) (($order->plan ?? $account->order?->plan)?->data_limit_gb ?? 0);

        return $gb > 0 ? $gb : null;
    }

    /**
     * «Is this account, already on the panel under our name, one of THIS order's?»
     *
     * Handed to every adapter so a name collision can be resolved without adopting a service that
     * belongs to somebody else. Two proofs, either sufficient:
     *
     *  1. This order already has an account row under that name — a retry, or the second of two
     *     jobs racing for one order, finding the work the first one did. (`$own` covers the move
     *     case, where the row belongs to the original order rather than to the migrate order.)
     *  2. The panel's own copy carries THIS order's note. Every account the bot creates is stamped
     *     with `ServiceNote::forOrder`, whose last field is the order's tracking number, and no
     *     other order's note contains it — so this still recognises our work when the panel account
     *     was created and the crash came before the row was written. Matched against the whole raw
     *     payload on purpose: every panel keeps the note under its own key (`note`, `comment`,
     *     `desc`) and this has to know none of them.
     *
     * Everything else is somebody's live service — a client a failed delete left behind, a
     * partner's account on a shared panel, or the buyer's OWN previous service under a name that
     * regenerates identically — and the adapter takes the next free name instead of handing it over.
     */
    /** «tg:<telegram id>:<order id>» — the idempotency key a panel that takes one is given. */
    private static function panelReference(Order $order): string
    {
        return 'tg:'.(int) ($order->botUser?->telegram_id ?? 0).':'.$order->id;
    }

    private static function claimFor(Order $order, ?Account $own = null): callable
    {
        $tracking = trim((string) $order->tracking_number);

        return function (string $name, AccountResult $found) use ($order, $own, $tracking): bool {
            if ($own !== null && $own->external_id === $name) {
                return true;
            }

            if (Account::where('order_id', $order->id)->where('external_id', $name)->exists()) {
                return true;
            }

            return $tracking !== ''
                && str_contains((string) json_encode($found->raw, JSON_UNESCAPED_UNICODE), $tracking);
        };
    }

    /**
     * What a retry must reuse: `$applied`, stamped on the panel's first yes, else `$target`, stamped
     * before the write (its answer may have been lost) — but a target only while no other order of
     * the service landed since: it was computed under that one and would undo it. Null: start afresh.
     */
    private static function retryStamp(Order $order, string $applied, string $target): ?array
    {
        if (is_array($order->meta[$applied] ?? null)) {
            return $order->meta[$applied];
        }
        $stamp = $order->meta[$target] ?? null;
        if (! is_array($stamp)) {
            return null;
        }

        return self::landedSince($order, $stamp) ? null : $stamp;
    }

    /** Did another renewal or add-on of the same service reach the panel after this stamp? */
    private static function landedSince(Order $order, array $stamp): bool
    {
        $since = Carbon::parse((string) ($stamp['at'] ?? ''))->setTimezone(config('app.timezone'));

        return Order::where('tenant_id', $order->tenant_id)
            ->where('meta->account_id', (int) ($order->meta['account_id'] ?? 0))
            ->whereKeyNot($order->id)
            ->where('updated_at', '>=', $since)
            ->get()
            ->contains(fn (Order $other): bool => RefundService::applied($other));
    }

    /** A stamp's target date — never before the service's own: a retry must not take back a later renewal's days. */
    private static function stampedExpiry(?array $stamp, Account $account): ?Carbon
    {
        $at = $stamp['expires_at'] ?? null;
        if (! is_string($at)) {
            return null;
        }
        $date = Carbon::parse($at)->setTimezone(config('app.timezone'));

        return $account->expires_at?->gt($date) ? $account->expires_at->copy() : $date;
    }

    /**
     * Once the panel has taken any part of a renewal, the order says so: RefundService::applied() then
     * refuses to hand the money back over a period the service already has, and a retry reuses these.
     */
    private static function stampRenewApplied(Order $order, ?CarbonInterface $expiry, float $cap): void
    {
        if (! isset($order->meta['renew_applied'])) {
            $order->stampMeta(['renew_applied' => [
                'expires_at' => $expiry?->toIso8601String(),
                'cap' => $cap,
                'at' => now()->toIso8601String(),
            ]]);
        }
    }

    /** The start of a renewal refused because it would change nothing — FixedTerms' reason follows it. */
    public const RENEW_REFUSED = 'Renew refused: ';

    /** Extend an existing account for a renewal order. */
    public function renew(Order $order): Account
    {
        // Two renewals of one service (a manual one and auto-renew) must not interleave: both read the
        // same expiry and one paid period vanished. A wait that runs out fails this try; the queue retries.
        return Cache::lock('renew:'.(int) ($order->meta['account_id'] ?? 0), 120)
            ->block(30, fn (): Account => $this->renewLocked($order));
    }

    private function renewLocked(Order $order): Account
    {
        $account = ($order->meta['account_id'] ?? null) ? Account::find($order->meta['account_id']) : null;

        if (! $account) {
            throw new RuntimeException("Renew: account not found for order #{$order->id}.");
        }

        // A «بدون انقضا» plan the service cannot take (a lapsed date, a time-only panel), reached after
        // every checkout's own refusal: a card receipt approved, or a gateway settled, after the seller
        // edited the plan. Applied, it moves nothing and the order would read «active»; failing it
        // here puts the paid order in front of the seller for a refund instead. Not on a retry of a
        // renewal the panel already took part of (its target or its reserved next plan is stamped):
        // that one is finished, or the panel half holds a period nobody could refund.
        $started = isset($order->meta['renew_applied']) || isset($order->meta['renew_target']) || isset($order->meta['next_plan_reserved']);
        if (! $started && $order->plan && ! $order->plan->hasExpiry() && ($why = FixedTerms::renewalRefusal($account, $order->plan)) !== null) {
            throw new UnsupportedPanelOperation(self::RENEW_REFUSED.$why);
        }
        // An invoice made before the service changed plan (another renewal applied first) wrote its own
        // cap back under the newer plan. Failed, it reaches the refund. See InvoiceScreen::planMovedRefusal.
        if (! $started && ($why = app(InvoiceScreen::class)->planMovedRefusal($account, $order)) !== null) {
            throw new UnsupportedPanelOperation(self::RENEW_REFUSED.$why);
        }
        // «🔁 تمدید با پلن دیگر» settled after its plan stopped fitting the service (made «نامحدود»,
        // moved to another category) or after the shop switched the option off: the card receipt,
        // gateway or crypto payment landed after every pay-time check. Failed, it reaches the refund.
        if (! $started && ($order->meta[InvoiceScreen::OTHER_PLAN_MARK] ?? false) && $order->tenant && $order->botUser
            && ($why = app(InvoiceScreen::class)->otherPlanRefusal($order->tenant, $order->botUser, $account, $order->plan)) !== null) {
            throw new UnsupportedPanelOperation(self::RENEW_REFUSED.$why);
        }

        // Before anything is written: a failure here is retried on a renewal nothing was applied of.
        $this->homeFreebie($order, $account);

        // «🗓 تمدید رزروی»: a renewal of a service that is still running may be queued as the user's
        // next plan instead of applied now. Everything else — and every refusal — falls through to the
        // normal renewal below, so the paid period is never lost. See NextPlanRenewal.
        if ($this->reserveRenewal($order, $account)) {
            return $account->refresh();
        }

        // WHAT a renewal does is the panel's setting, not this method's opinion. Every shop that
        // predates the setting reads back as RenewMode::BOTH, which is exactly what this did before.
        $mode = RenewMode::forAccount($account);

        // Where the new period starts, and the difference between «۳۰ روز» and «۴۰ روز» on a service
        // with ten days left. Only «افزودن به اشتراک» builds on the current expiry; a reset mode
        // starts from now(), because a mode called «حجم و زمان» that carried the remainder forward
        // would be «افزودن» wearing another label — and the seller could not tell which they had.
        //
        // A grace extension is a courtesy, not paid time, so even ADD ignores a grace-inflated
        // expiry: topping up from inside the window must not sell the courtesy back to the customer.
        $inGrace = (bool) ($account->meta['grace_granted'] ?? false);
        $base = (RenewMode::keepsRemainder($mode) && ! $inGrace && $account->expires_at && $account->expires_at->isFuture())
            ? $account->expires_at
            : now();
        // «افزودن به اشتراک» on a service still waiting for its first connection: what it has left is
        // its whole held length, not nothing. Counted from now(), the days bought first were gone.
        if (RenewMode::keepsRemainder($mode) && $account->starts_on_first_use && ! $account->expires_at && (int) $account->hold_days > 0) {
            $base = now()->addDays((int) $account->hold_days);
        }
        // The plan's whole length — days and hours — from the one helper every expiry uses.
        $newExpiry = $order->plan ? $order->plan->addDurationTo($base) : $base->copy()->addDays(30);

        // A volume or days add-on carried on the RENEWAL order. provision() has always added these to a
        // new service; the referral free-days that share `bonus_days` are stamped on `new` orders only,
        // so on a renewal both fields are the add-on and nothing else.
        $bonusGb = max(0.0, (float) ($order->meta['bonus_gb'] ?? 0));
        $bonusDays = max(0, (int) ($order->meta['bonus_days'] ?? 0));
        if ($bonusDays > 0 && FixedTerms::partialTimeBlocked($account)) {
            $bonusDays = 0; // the renewal stays one whole period
        }
        if ($bonusDays > 0) {
            $newExpiry = $newExpiry->copy()->addDays($bonusDays);
        }

        // A retry after the panel took part of this renewal — or may have, its answer lost — aims at
        // the SAME figures: the sync copies the new date and cap into the row within minutes, and
        // recomputing from it renewed twice. Never backwards, though: a later renewal's days stay.
        $stamp = self::retryStamp($order, 'renew_applied', 'renew_target');
        $newExpiry = self::stampedExpiry($stamp, $account) ?? $newExpiry;
        $currentCap = (float) ($stamp['cap'] ?? $account->data_limit_gb ?? 0);
        if ($stamp === null) {
            $order->stampMeta(['renew_target' => ['expires_at' => $newExpiry->toIso8601String(), 'cap' => $currentCap, 'at' => now()->toIso8601String()]]);
        }

        $adapter = $this->adapterFor($account);

        // «فقط حجم»: the seller sells a quota on a panel whose accounts are not time-limited, so the
        // date is not ours to move. Skipping extend() entirely rather than re-writing the same value
        // keeps that promise even on a panel that would round or re-anchor an expiry it was handed.
        $result = null;
        // A plan with no expiry renews volume, never a date: adding «zero days» to the old end
        // would write that end back — or, on a service with none, set one at this very moment and
        // expire it. The service keeps the date it has (none, normally).
        $timeless = $order->plan !== null && ! $order->plan->hasExpiry();
        if (RenewMode::movesExpiry($mode) && ! $timeless) {
            $result = $adapter->extend($account->external_id, $newExpiry);
            self::stampRenewApplied($order, $newExpiry, $currentCap);
        } else {
            $newExpiry = $account->expires_at;
        }

        // A renewal starts a FRESH billing period, so a data-capped plan must get its quota
        // back. Without this, the panel still sees last period's usage (often ≥ the cap) and
        // instantly re-limits/disables the account — the customer pays to renew and gets a dead
        // service. Reset on the panel + locally and re-arm the usage alerts. (extend() is
        // idempotent, so if reset throws the job can safely retry without double-extending.)
        // (float), not (int): a sub-1 GB cap is real and common — migrate() carries the REMAINING
        // volume over, so a fully-consumed account lands on the 0.001 GB token cap. Truncating that
        // to 0 read as "unlimited", skipped the reset, and left the panel still seeing last
        // period's usage — the customer paid to renew and got an instantly-limited service.
        $capped = $currentCap > 0;
        $meta = array_merge($account->meta ?? [], ['reminders_sent' => [], 'expiry_reminded' => false, 'grace_granted' => false, 'grace_until' => null]);
        // The plan this renewal is sold on decides whether the service is «نامحدود منصفانه» from now
        // on: onto a fair-use plan it sets it, onto a normal one it clears it.
        if ($order->plan) {
            $meta['fair_use'] = $order->plan->isFairUse();
        }
        // A free test or emergency config the customer RENEWED is a paid service from here on. Left
        // flagged, bot:cleanup-trials deleted it as «burnt» the moment its paid volume ran out or it
        // lapsed — panel and all, with no chance to top up or renew. False rather than unset: the
        // sweep reads the account's flag before its order's, and the order still says «trial».
        foreach (self::freebieFlags($account) as $freebie) {
            $meta[$freebie] = false;
        }
        // «فقط زمان» and «افزودن به اشتراک» both leave the meter alone: on an unlimited-traffic
        // product the zeroing is a write that means nothing, and on an additive renewal it would
        // hand back volume the customer did not buy — the whole point of ADD is that the usage
        // stays where it is while the ceiling rises above it.
        $resetVolume = $capped && RenewMode::resetsVolume($mode);
        // The panel's latest word on the account, carried through the writes below so the check
        // for «still switched off» after them costs no extra read when a write already answered it.
        $state = $result;
        if ($resetVolume) {
            $state = $adapter->resetTraffic($account->external_id);
            self::stampRenewApplied($order, $newExpiry, $currentCap);
            $meta['traffic_alerts'] = [];
        }

        // Zeroing the usage is only half of "a fresh billing period": in a reset mode the CAP has to
        // come back too. A node change carries the REMAINING volume across (migrate() shrinks the
        // cap, down to a 0.001 GB token cap on an exhausted service), so without this a customer who
        // changed node mid-period paid a full renewal and got their leftovers — sometimes 1 MB.
        $planCap = $this->planCapGb($order, $account);
        // Which modes may write the ceiling at all. «فقط زمان» must not: restoring the plan's cap
        // there would take back the add-volume top-ups the customer bought mid-period, on a renewal
        // that was only ever about the date. ADD raises the ceiling instead of replacing it —
        // setDataLimit, not addTraffic, because the plan's volume is a float and a half-gigabyte plan
        // is a real product that addTraffic's whole-GB signature would round away.
        // Every branch is gated on `$capped`, so an unlimited service is never quietly given a cap.
        $touchesCap = RenewMode::resetsVolume($mode) || RenewMode::addsVolume($mode);
        $targetCap = RenewMode::addsVolume($mode) && $planCap !== null ? $currentCap + $planCap : $planCap;
        // The add-on's gigabytes sit on top of whatever this mode writes — the plan's cap on a reset,
        // current + plan on ADD — and on «فقط زمان», which writes no cap of its own, on top of the
        // current one: the customer paid for that volume whatever the panel's renewal mode says.
        // Still absolute (setDataLimit), and built from the account ROW, not from what the panel says
        // now: the job's retry — the panel took the ceiling, a later write failed, the row was never
        // updated — computes the same figure instead of stacking a second twenty gigabytes on
        // «فقط زمان»/«افزودن». (Run again AFTER the row is written it would stack, as ADD's own
        // volume and days always have; that is why the stuck-order sweeps hand a renewal to a person
        // instead of re-running it.) A pending cycle-cap restore keeps it too: CycleCap::target()
        // carries everything above the moved service's base. Never onto an uncapped service —
        // «نامحدود» must not become a ceiling.
        $bonusApplied = $capped && $bonusGb > 0;
        if ($bonusApplied) {
            $targetCap = ($touchesCap ? ($targetCap ?? $currentCap) : $currentCap) + $bonusGb;
        }
        $newCap = $account->data_limit_gb;
        // A retry never takes back a cap the row already holds — this renewal's own (synced), or a
        // later renewal's on top of it, which a stamped figure would.
        $skipCap = false;
        if ($stamp !== null && $targetCap !== null) {
            $row = (float) $account->data_limit_gb;
            if (RenewMode::resetsVolume($mode)) {
                $skipCap = $row >= $targetCap - 0.0005;
            } elseif (abs($row - $currentCap) > 0.0005) {
                // Additive, and the cap moved since this renewal began: its own write (synced), or a
                // later renewal / an admin's change. What is not already ours gets ours on top of it.
                $capSet = (bool) ($order->meta['renew_cap_set'] ?? false);
                $ours = abs($row - $targetCap) <= 0.0005 && ($capSet || ! self::landedSince($order, $stamp));
                if (! $ours && $capSet) {
                    $skipCap = true;   // ours landed before whatever moved it since
                } elseif (! $ours) {
                    $targetCap = $row + ($targetCap - $currentCap);
                }
            }
        }
        if ($capped && ($touchesCap || $bonusApplied) && $targetCap !== null && abs($targetCap - $currentCap) > 0.0005 && ! $skipCap) {
            $capResult = $state = $adapter->setDataLimit($account->external_id, $targetCap);
            self::stampRenewApplied($order, $newExpiry, $currentCap);
            $order->stampMeta(['renew_cap_set' => true]);
            $newCap = $capResult->dataLimitGb ?? $targetCap;
            // The ceiling moved, so the 80/95/100% warnings for this period have to be re-armed —
            // on an additive renewal nothing else clears them, and a service already past 80% of the
            // old cap would never warn again. Only the ones still ahead on the new cap, though: the
            // usage stayed, and a threshold it is already past was just paid for, not newly reached.
            // A reset mode zeroed the usage above, so nothing is behind the new cap yet.
            $meta['traffic_alerts'] = $resetVolume ? [] : TrafficAlerts::rearmed($account, (float) $newCap, (float) $currentCap);
        }
        // A renewal that sets the ceiling itself has already given back what a move took; the
        // pending cycle-cap restore would otherwise overwrite it with the old cycle's figure.
        if ($capped && $touchesCap) {
            $meta = CycleCap::forget($meta);
        }

        // «نوع ریست حجم»: a renewal on a DIFFERENT plan is a different product, and the panel keeps
        // the cycle the account was built with unless it is told. See carryResetStrategy().
        $meta = $this->carryResetStrategy($adapter, $account, $order, $meta);

        // A service still waiting for its first connection that the panel kept waiting (WGPanel from v3
        // lengthens the hold instead of starting the clock) has no date yet; writing $newExpiry would show
        // the customer a countdown that is not running.
        $stillHeld = $account->starts_on_first_use && ! $account->expires_at && ($result?->notStarted ?? false);

        // «فقط حجم» is the one mode that can leave a service in the past, and saying «active» about
        // it would be the bot telling the customer their expired service is fine.
        $finalExpiry = $stillHeld ? null : ($result?->expiresAt ?? $newExpiry);
        $status = $finalExpiry !== null && $finalExpiry <= now() ? 'expired' : 'active';

        // …and a period that is live has to be switched ON at the panel, which x-ui does not do by
        // itself — see ReEnable. Before the local update, so a failure here fails the renewal and the
        // job retries it (every write above is idempotent) instead of stamping «active» on a service
        // the panel is still refusing.
        if ($status === 'active') {
            ReEnable::afterNewPeriod($adapter, $account, $state);
        }
        // A service the customer paused stays paused through a renewal — and says so, rather than
        // being reported active while the panel has it off at their own request.
        if ($status === 'active' && ReEnable::heldOff($account)) {
            $status = 'disabled';
        }

        $account->update([
            'expires_at' => $finalExpiry,
            // Started by this renewal — not by a connection the next sync would announce as one. A
            // volume-only renewal touched no date, so the service waits on.
            'starts_on_first_use' => $result === null ? $account->starts_on_first_use : $stillHeld,
            'hold_days' => $stillHeld ? ($result->holdDays ?? $account->hold_days) : $account->hold_days,
            'data_limit_gb' => $newCap,
            'used_traffic_bytes' => $resetVolume ? 0 : $account->used_traffic_bytes,
            'status' => $status,
            'last_sync_at' => now(),
            'meta' => $meta,
        ]);

        // A renewal that gives the volume back — «حجم و زمان» resets the allowance, «افزودن» stacks
        // another one on top — has handed this panel's package out a second time, and the meter has
        // to see it. Read off `$touchesCap` rather than off whether setDataLimit was called: a reset
        // whose ceiling happens to be unchanged still zeroed the usage, which is a fresh allowance in
        // every sense that matters to the seller's upstream bill. «فقط زمان» grants nothing — except
        // an add-on bought on the invoice, which is volume handed out like any other.
        $granted = ($capped && $touchesCap && $planCap !== null ? (float) $planCap : 0.0)
            + ($bonusApplied ? $bonusGb : 0.0);
        if ($granted > 0) {
            PanelQuota::record($account->panel, $granted);
        }

        // A service that arrived here with no plan behind it — migrated in from another bot, or
        // adopted with «افزودن سرویس قبلی» — learns what it is the first time it is renewed, from
        // the plan the customer just paid on. Not at the moment they PICKED it: an abandoned invoice
        // must not rewrite what a live service is.
        //
        // Without this the whole rest of the bot keeps treating it as plan-less: the customer is
        // asked to choose again on every renewal, «تمدید خودکار» has nothing to renew on and stays
        // a switch that does nothing, and the admin's «🔁 تمدید سرویس» button never appears.
        if ($order->plan_id && ($sold = $account->order) && ! $sold->plan_id) {
            $sold->forceFill(['plan_id' => $order->plan_id])->save();
        }

        return $account;
    }

    /** On a renewal order: it put the service on other locations (homeFreebie). */
    public const PLACED_MARK = 'renew_placed';

    /**
     * Which free kind this service still is — a free test, an emergency config — or none once renewed.
     *
     * @return list<string>
     */
    private static function freebieFlags(Account $account): array
    {
        return array_values(array_filter(
            ['trial', 'emergency'],
            fn (string $flag) => (bool) ($account->meta[$flag] ?? $account->order?->meta[$flag] ?? false),
        ));
    }

    /**
     * A free test or emergency config renewed for the first time becomes the plan that was bought, so
     * it goes on the locations a new sale of that plan is built on.
     *
     * A freebie is pinned to what it was given, often one location outside the plan. A renewal only
     * extends the account that is there, so a customer who paid for «تانل ۵۰ گیگ» on top of an
     * emergency config kept that one CDN location for the whole paid period. Same account and same
     * subscription link; only what is behind the link changes.
     *
     * Left alone: a plan with nothing usable on this panel, and a location the bot does not know (the
     * seller put it there by hand).
     */
    private function homeFreebie(Order $order, Account $account): void
    {
        $plan = $order->plan;
        $panel = $account->panel;
        if (! $plan || ! $panel || self::freebieFlags($account) === []) {
            return;
        }
        $adapter = $this->adapterFor($account);
        $home = app(InvoiceScreen::class)->renewLocation($account, $plan);
        if (! $adapter instanceof PlacesAccounts || ! $home) {
            return;
        }

        $mode = InboundMode::of($panel);
        if (InboundMode::fansOut($mode)) {
            $targets = InboundMode::resolve(
                $panel,
                $plan,
                $mode === InboundMode::TEMPLATE ? $this->templateRefs($adapter, $panel) : null,
                (string) $home->external_ref,
            );
            $this->reportFallback($panel, $mode, $targets);
            $want = $targets['widened'] ? [] : $targets['refs'];
        } else {
            $want = array_values(array_filter([trim((string) $home->external_ref)], fn (string $ref) => $ref !== ''));
        }
        if ($want === []) {
            return;
        }

        $rows = Location::where('panel_id', $panel->id)->get(['id', 'external_ref', 'protocol'])
            ->keyBy(fn (Location $l) => trim((string) $l->external_ref));
        $known = $rows->map(fn (Location $l) => (int) $l->id)->all();
        $have = array_map('strval', $adapter->getAccount($account->external_id)->locationRefs ?? []);
        // A WireGuard location hands out keys the account was not built with, so a service that is not
        // WireGuard yet cannot simply be put there: it would be left with nothing that connects.
        $wireguard = fn (array $refs): bool => $rows->only($refs)
            ->contains(fn (Location $l) => str_contains(strtolower((string) $l->protocol), 'wireguard'));
        if ($wireguard($want) && ! $wireguard($have)) {
            Log::warning('A renewed free config was left where it is: its plan is sold on WireGuard.', [
                'account_id' => $account->id, 'order_id' => $order->id, 'panel_id' => $panel->id,
            ]);

            return;
        }

        $byHand = array_filter($have, fn (string $ref) => ! isset($known[$ref]));
        $refs = array_values(array_unique([...$want, ...$byHand]));

        $moved = array_diff($refs, $have) !== [] || array_diff($have, $refs) !== [];
        $result = $moved ? $adapter->placeAccount($account->external_id, $refs) : null;
        if ($moved) {
            // Read by the renewal notice: what the customer installed stops working until a refresh.
            $order->stampMeta([self::PLACED_MARK => true]);
        }

        $locationId = in_array(trim((string) $home->external_ref), $want, true) ? (int) $home->id : ($known[$want[0]] ?? (int) $home->id);
        $account->update([
            'location_id' => $locationId,
            'location_refs' => $refs,
            // Even when the panel answered none: the old ones no longer connect, the link does.
            ...($result !== null ? ['configs' => $result->configs] : []),
        ]);
        // The sale's order is where a renewal reads its price's location from — as after a move.
        $account->order?->stampMeta(['location_id' => $locationId]);
    }

    /**
     * Queue this renewal as the user's next plan. True = done (nothing more to apply); false = apply
     * it now. Never throws for a refusal — that is the fallback — and never leaves a half state: the
     * order is stamped the moment the panel confirms, so a retry finishes the bookkeeping instead of
     * renewing a second time.
     */
    private function reserveRenewal(Order $order, Account $account): bool
    {
        $stamp = $order->meta['next_plan_reserved'] ?? null;
        if (is_array($stamp)) {
            return $this->bookReservation($order, $account, $stamp);   // a retry after the panel took it
        }
        // A retry that already decided «apply now» stays decided, whatever the panel would say now.
        if (isset($order->meta['next_plan_fallback']) || ! NextPlanRenewal::wanted($order, $account)) {
            return false;
        }
        if (NextPlanRenewal::reserved($account) !== null) {
            $order->stampMeta(['next_plan_fallback' => 'already_reserved']);

            return false;
        }

        $adapter = $this->adapterFor($account);
        if (! $adapter instanceof ReservesNextPlan) {
            $order->stampMeta(['next_plan_fallback' => 'unsupported']);

            return false;
        }

        $plan = $order->plan;
        $gb = $this->planCapGb($order, $account);
        $bonusGb = max(0.0, (float) ($order->meta['bonus_gb'] ?? 0));
        $capped = (float) ($account->data_limit_gb ?? 0) > 0;
        $total = $gb !== null ? $gb + $bonusGb : null;
        $seconds = NextPlanRenewal::seconds($order);
        // Carrying the remainder only means something when both the old and the new plan have a cap:
        // PasarGuard computes «limit − used» of the OLD plan, which on an unlimited one is negative.
        $carry = NextPlanRenewal::of($account->panel) === NextPlanRenewal::CARRY && $capped && $total !== null;

        try {
            $adapter->reserveNextPlan((string) $account->external_id, $total, $seconds, $carry);
        } catch (Throwable $e) {
            report($e);
            // The panel may have kept it even though the answer was lost; an immediate renewal on top
            // of a stored next plan would hand the customer the period twice.
            try {
                $adapter->clearNextPlan((string) $account->external_id);
            } catch (Throwable $clearing) {
                report($clearing);
            }
            $order->stampMeta(['next_plan_fallback' => 'refused']);

            return false;
        }

        $record = [
            'order_id' => $order->id,
            'plan_id' => $plan->id,
            'plan_name' => (string) $plan->name,
            'gb' => $total,
            'seconds' => $seconds,
            'carry' => $carry,
            'fair_use' => $plan->isFairUse(),
            'at' => now()->toIso8601String(),
        ];
        $order->stampMeta(['next_plan_reserved' => $record]);

        return $this->bookReservation($order, $account, $record);
    }

    /** The local half of a reservation — idempotent, so a retried job can run it again. */
    private function bookReservation(Order $order, Account $account, array $record): bool
    {
        $already = (int) (NextPlanRenewal::reserved($account)['order_id'] ?? 0) === (int) $order->id;
        if (! $already) {
            // Paid from here on: left flagged, bot:cleanup-trials deleted it as a burnt test the moment
            // its free hours ended — before the reserved period, already paid, could be read back.
            $account->update(['meta' => array_merge(
                $account->meta ?? [],
                array_fill_keys(self::freebieFlags($account), false),
                ['next_plan' => $record],
            )]);
            // The volume is handed out at the sale, like any renewal's — the seller's meter counts it now.
            if ((float) ($record['gb'] ?? 0) > 0) {
                PanelQuota::record($account->panel, (float) $record['gb']);
            }
        }
        if ($order->plan_id && ($sold = $account->order) && ! $sold->plan_id) {
            $sold->forceFill(['plan_id' => $order->plan_id])->save();
        }

        return true;
    }

    /**
     * Point the panel at the cycle of the plan this renewal was sold on, when it differs.
     *
     * Every adapter's extend/top-up carries the panel's own cycle forward, which is right for a
     * renewal on the same plan and wrong for one on another: a customer on «۵۰ گیگ ماهانه» who
     * renews onto a plain one-month plan went on getting a free refill every month, and one who
     * renews the other way never got the refills the new plan promised. A cycle the panel cannot run
     * is written as «بدون ریست» rather than left at the old one.
     *
     * Best-effort: the renewal is paid and its period already written, so a panel refusing this
     * one field is reported for the operator and does not fail — and re-bill — the renewal.
     *
     * @param  array<string,mixed>  $meta  the account meta being written by renew()
     * @return array<string,mixed>
     */
    private function carryResetStrategy(PanelAdapter $adapter, Account $account, Order $order, array $meta): array
    {
        $plan = $order->plan;
        if (! $plan || $plan->is_manual || ! $adapter instanceof SetsResetStrategy) {
            return $meta;
        }

        $target = ResetStrategy::of($plan);
        if ($target !== null && ! in_array($target, $adapter->supportedResetStrategies(), true)) {
            $target = null;
        }
        if ($target === ResetStrategy::ofAccount($account)) {
            return $meta;
        }

        try {
            $adapter->setResetStrategy((string) $account->external_id, $target);
            if ($target === null) {
                unset($meta['data_reset']);
            } else {
                $meta['data_reset'] = $target;
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $meta;
    }

    /**
     * The refusals behind an empty candidate list, appended to the error the seller actually reads.
     *
     * Reported twice by the same shop as «the same error again», and it was not the same error
     * either time: «no location to provision on» is the single sentence every one of these produces
     * — a plan with no server attached, a server whose sale switch is off, a dead panel, a spent
     * licence quota, a reseller-only panel handed to a retail customer. Without the reason the
     * seller has nothing to change and the operator has to open the database to answer them.
     *
     * Best-effort by construction: this runs on a path that is already failing, so it must not be
     * able to fail it differently.
     */
    private function whyNoLocation(Order $order, ?Plan $plan): string
    {
        try {
            if (! $plan) {
                return '';
            }

            $locations = $plan->locations()->with('panel')->get();
            if ($locations->isEmpty()) {
                return " پلن «{$plan->name}» به هیچ سروری وصل نیست.";
            }

            $audiences = ServiceTargets::audiencesFor($order->botUser);
            $hidden = $order->tenant ? ServiceTargets::hiddenPanels($order->tenant, $order->botUser) : [];
            $firstPurchase = $order->tenant ? PanelFirstPurchase::hiddenFor($order->tenant, $order->botUser) : [];
            $hidden = array_values(array_unique([...$hidden, ...$firstPurchase]));
            $preferredId = (int) ($order->meta['location_id'] ?? 0);
            // The order's own node is exempt from the level list (see LocationSelector::candidates).
            $always = $order->tenant ? ServiceTargets::hiddenByReseller($order->tenant) : [];

            $reasons = $locations
                ->map(fn (Location $l) => (int) $l->id === $preferredId
                    ? ServiceTargets::refusalReason($l, $audiences, $always, ServiceTargets::CHOSEN)
                    : ServiceTargets::refusalReason($l, $audiences, $hidden, ServiceTargets::SALE, $firstPurchase))
                ->filter()
                ->values()
                ->all();

            return $reasons === [] ? '' : ' '.implode(' ', $reasons);
        } catch (Throwable) {
            return '';
        }
    }
}
