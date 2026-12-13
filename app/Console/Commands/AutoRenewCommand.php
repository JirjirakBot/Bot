<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Services\WalletService;
use App\Support\FixedTerms;
use App\Support\Jalali;
use App\Support\JsonFlag;
use App\Support\NextPlanRenewal;
use App\Support\Num;
use App\Support\OfferCode;
use App\Support\PaymentKeyboard;
use App\Support\RenewMode;
use App\Support\Switches;
use App\Support\TelegramSender;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Auto-renews services that opted in (account.meta.auto_renew), paying from the
 * customer's wallet, as they approach expiry. Insufficient balance
 * triggers a one-time top-up nudge instead of a charge.
 */
class AutoRenewCommand extends Command
{
    protected $signature = 'bot:auto-renew {--limit=100}';

    protected $description = 'Renew opted-in services from the customer wallet before expiry';

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));

        // Every candidate is walked, and the cap is on RENEWALS, not on candidates.
        //
        // It used to collect the first `limit` opted-in accounts fleet-wide, by id, and then work out
        // which could be charged. The ones that could not — a wallet short of the price, a shop not
        // renewing, a service still waiting on its last renewal — are still due tomorrow and still
        // have low ids, so once there were a hundred of them every hourly run fetched the same
        // hundred and renewed nobody: a customer with a higher id and a full wallet watched their
        // service lapse. The cheap exclusions are SQL now (the JSON opt-in included — JsonFlag is
        // what that has needed all along), and the loop runs until it has renewed `limit`.
        //
        // `limited` too: a service whose volume ran out is exactly the one waiting on its renewal.
        $due = Account::with(['order.plan', 'botUser', 'tenant', 'panel'])
            ->forActiveTenant()
            ->whereIn('status', ['active', 'limited'])
            ->whereNotNull('expires_at')
            // Due: inside the last day — or out of volume with time still on the clock. A customer who
            // turned auto-renew on was cut off by an empty quota for days before the expiry window
            // ever opened (dozens of opted-in services sat «limited», and in 90 days the
            // command renewed almost none); see ranOutEarly().
            ->where(fn ($q) => $q->whereBetween('expires_at', [now(), now()->addDay()])
                ->orWhere(fn ($l) => $l->where('status', 'limited')->where('expires_at', '>', now())))
            ->whereNotNull('panel_id')
            ->where(fn ($q) => JsonFlag::isTrue($q, 'meta->auto_renew'))
            ->where(fn ($q) => $q->whereNull('missing_strikes')->orWhere('missing_strikes', '<', Account::VANISHED_STRIKES))
            ->lazyById(200);

        $renewed = 0;
        $failed = 0;

        foreach ($due as $account) {
            if ($renewed >= $limit) {
                break;   // this run's share; the rest are still due next hour
            }
            $plan = $account->currentPlan();
            $user = $account->botUser;
            $tenant = $account->tenant;

            if (! $user || ! $tenant) {
                continue;
            }

            // A service with no plan behind it — migrated in, or adopted with «افزودن سرویس قبلی» —
            // has nothing to renew ON until the customer picks a plan once by hand (renew() then
            // writes it onto the service). It used to be skipped here without a word, while the
            // toggle had told the customer «روشن» and to keep their wallet topped up: a full wallet,
            // and a service that lapsed. Told once per period instead, with what to do.
            if (! $plan) {
                if ($account->panel_id !== null && ! $account->hasVanished()) {
                    $this->tellPlanless($tenant, $user, $account);
                }

                continue;
            }

            // A pool-sold (manual) config has no panel to extend. Renewing it would debit the
            // customer's wallet every cycle for a provisioning job that can only ever fail.
            if ($account->panel_id === null) {
                continue;
            }

            // …and neither does a service the panel has stopped knowing about. Same reasoning, same
            // outcome: the wallet is debited every cycle for a provisioning job that cannot succeed.
            // This is the one automatic consequence of the vanished-account detection, because it is
            // the one that costs the customer money while nobody is looking.
            if ($account->hasVanished()) {
                continue;
            }

            // Stamp set means the wallet debit already committed. If markPaid then threw, the
            // order is still pending — finish that, do not ask the wallet again (they may have
            // spent what was left). A paid order here means fulfilment already started.
            $lastAt = $account->meta['auto_renew_at'] ?? null;
            if ($lastAt && Carbon::parse($lastAt)->isAfter(now()->subHours(6))) {
                try {
                    $order = $this->pendingAutoRenew($tenant, $user, $account);
                    if ($order) {
                        app(OrderService::class)->markPaid($order);
                        $this->notify($tenant, $user, "🔁 سرویس شما خودکار تمدید شد\n━━━━━━━━━━━━━━\n"
                            .'📦 سرویس: '.$account->displayName()."\n"
                            .'💰 مبلغ: '.number_format((int) $order->amount)." تومان از کیف پول\n"
                            .'👛 موجودی جدید: '.number_format((int) $user->fresh()->wallet_balance)." تومان\n\n"
                            .'برای خاموش‌کردن تمدید خودکار، از «📦 سرویس‌های من» اقدام کنید.');
                        $renewed++;
                    }
                } catch (Throwable $e) {
                    report($e);
                    $failed++;
                }

                continue;
            }

            // Already charged for THIS expiry. The six-hour stamp above is not a period: the charge
            // lands up to a day before expiry, so a renewal that had not moved the date six hours on —
            // the panel down and the job failed, a backed-up queue, a «فقط حجم» panel that never moves
            // it — was charged again, up to four times before expiry, each one a paid order an admin's
            // «🔄 تلاش مجدد» would turn into another renewal. See chargedThisPeriod().
            if ($this->chargedThisPeriod($account)) {
                continue;
            }

            // A renewal is already queued as the user's next plan (PasarGuard): it starts by itself when
            // this period ends, so charging again here would pay twice for the same period.
            if (NextPlanRenewal::reserved($account) !== null) {
                continue;
            }

            // Not due yet for a SHORT plan. The query's window is one day, and a «۱۲ ساعته» or one-day
            // plan is inside it from the minute it is bought — so the next hourly run charged the
            // customer again, and in a reset mode («حجم و زمان») the new period started from now()
            // and threw away almost everything they had just paid for. A plan is renewed only in the
            // last half of its own length, capped at the day every longer plan has always had.
            $early = self::ranOutEarly($account, $plan);
            if ($account->expires_at->gt(now()->addMinutes(self::dueWindowMinutes($plan))) && ! $early) {
                continue;
            }
            // Renewing early is still renewing early: a shop that allows it only from N days before
            // the end (آستانهٔ مجاز تمدید) is obeyed here exactly as on the renew button.
            if ($early && ! self::insideRenewWindow($account)) {
                // Said once per period rather than left in silence: the customer opted in, is offline,
                // and would otherwise read the switch's «روشن» as broken.
                $for = $account->expires_at->toIso8601String();
                if (($account->meta['auto_renew_early_held_for'] ?? null) !== $for) {
                    $window = (int) (OfferCode::source($tenant)->branding['renew_threshold_days'] ?? 0);
                    $this->notify($tenant, $user, "🔔 تمدید خودکار\n━━━━━━━━━━━━━━\n"
                        ."حجم سرویس «{$account->displayName()}» تمام شده.\n"
                        .'این فروشگاه تمدید را از '.Num::persian((string) $window).' روز مانده به پایان قبول می‌کند؛ تمدید خودکار همان موقع انجام می‌شود.'."\n\n"
                        .'برای وصل شدن زودتر، از «📦 سرویس‌های من» حجم اضافه بخرید.');
                    $account->stampMeta(['auto_renew_early_held_for' => $for]);
                }

                continue;
            }

            // …nor while a renewal the customer bought by hand is still on its way (or failed and waits
            // on a retry): charging again here paid twice for one period. Said once per such renewal —
            // skipped in silence, a stuck one let the service lapse with auto-renew still «روشن».
            if ($pending = $account->pendingRenewal()) {
                if (($account->meta['auto_renew_pending_for'] ?? null) !== (int) $pending->id) {
                    $this->notify($tenant, $user, "⚠️ تمدید خودکار انجام نشد\n━━━━━━━━━━━━━━\n"
                        .'📦 سرویس: '.$account->displayName()."\n"
                        ."تمدید قبلی این سرویس (کد {$pending->tracking_number}) هنوز اعمال نشده و تا آن موقع تمدید دوباره ممکن نیست. مبلغی از کیف پول شما کسر نشده است.\n\n"
                        .'اگر ناموفق مانده، «🔄 تلاش مجدد» زیر پیام خطا را بزنید یا با پشتیبانی تماس بگیرید.');
                    $account->stampMeta(['auto_renew_pending_for' => (int) $pending->id]);
                }

                continue;
            }

            // The SAME point-of-sale gate the bot's payment screen and the mini-app apply, because
            // this is a surface that completes a sale without going near either of them. Inside a
            // reseller's white-label bot a renewal draws down the reseller's prepaid credit at
            // markPaid(), so an hourly cron that never asked could run a lapsed or exhausted shop
            // past its floor — and the only thing that noticed was chargeResellerCredit's
            // after-the-fact suspend, once the debt had been run up.
            //
            // Refusing is not silent: the customer opted in to automatic renewal and is entitled to
            // know it did not happen, and the reseller is told by the same negative-credit alert
            // that covers every other way they can run out.
            $location = ($account->order?->meta['location_id'] ?? null)
                ? Location::find($account->order->meta['location_id'])
                : null;

            // Price exactly like the manual renew path: apply the reseller discount and the
            // per-location surcharge. Raw price_retail overcharged resellers and skipped the
            // location premium the customer originally paid.
            $price = app(PricingService::class)->planPrice($plan, $location, $user->activeReseller(), $user);

            // A plan the seller made «بدون انقضا» after auto-renew was switched on: the toggle refuses one
            // (FixedTerms::neverAutoRenews), and a renewal on it moves no date — charged now, the service
            // would still lapse when this date comes. Told once, like the refusal below, and not charged —
            // under its own flag, so neither message mutes the other.
            if (! $plan->hasExpiry()) {
                if (! ($account->meta['auto_renew_timeless_told'] ?? false)) {
                    $this->notify($tenant, $user, "⚠️ تمدید خودکار انجام نشد\n━━━━━━━━━━━━━━\n"
                        .'📦 سرویس: '.$account->displayName()."\n"
                        ."پلن این سرویس «بدون انقضا» شده و تمدید خودکار برایش انجام نمی‌شود. مبلغی از کیف پول شما کسر نشده است.\n\n"
                        .'برای ادامه، از «📦 سرویس‌های من» دستی تمدید کنید یا با پشتیبانی تماس بگیرید.');
                    $account->stampMeta(['auto_renew_timeless_told' => true]);
                }
                $failed++;

                continue;
            }

            // A server the seller closed to renewals («🔄 امکان تمدید» off — a per-user licence the
            // upstream locked, Panel::allowsRenew()) or a shop/buyer whose wallet rail is off is the
            // same refusal: never charge the wallet while manual wallet checkout refuses it.
            if (app(OrderService::class)->resellerSaleBlock($tenant, $plan, 'renew', location: $location) !== null
                || ! $tenant->switch('renew', true)
                || ($account->panel && ! $account->panel->renewable())
                || FixedTerms::renewalRefusal($account, $plan) !== null
                || ($price > 0 && (! Switches::enabled($tenant, 'payment_wallet') || ! PaymentKeyboard::allowsRailFor($tenant, $user, 'wallet')))) {
                if (! ($account->meta['auto_renew_blocked'] ?? false)) {
                    $this->notify($tenant, $user, "⚠️ تمدید خودکار انجام نشد\n━━━━━━━━━━━━━━\n"
                        .'📦 سرویس: '.$account->displayName()."\n"
                        ."فروشگاه در حال حاضر امکان تمدید ندارد. مبلغی از کیف پول شما کسر نشده است.\n\n"
                        .'لطفاً کمی بعد از «📦 سرویس‌های من» دستی تمدید کنید یا با پشتیبانی تماس بگیرید.');
                    $account->stampMeta(['auto_renew_blocked' => true]);
                }
                $failed++;

                continue;
            }

            // The wallet as it is NOW, not as it was when the batch was loaded. `with('botUser')` hands
            // every service of one customer the same BotUser, and the debit below happens on a locked
            // copy of it — so after their first service renewed, the second still «had» the money:
            // it passed this check, the locked re-check refused it, and the run moved on without a
            // word. No «موجودی کافی نیست», no warning stamp, and the service lapsed in silence.
            $freshPayer = BotUser::find($user->id);
            $wallet = $freshPayer ? (int) $freshPayer->wallet_balance : 0;

            // The balance is asked BEFORE the heads-up. The heads-up came first, so a customer whose
            // wallet could not cover the price was told «به‌زودی خودکار تمدید می‌شود» with a balance
            // below it on the same screen, and heard «موجودی کافی نیست» only an hour later.
            if ($wallet < $price) {
                // The early shortfall has its own stamp, keyed to the expiry: an early warning must not
                // mute the final-day one for a customer who meanwhile bought volume and came back.
                $warned = $early
                    ? ($account->meta['auto_renew_early_warned_for'] ?? null) === $account->expires_at->toIso8601String()
                    : (bool) ($account->meta['auto_renew_warned'] ?? false);
                if (! $warned) {
                    // The customer's own name for the service, the exact shortfall, and the one
                    // action that fixes it. This used to name the PANEL username — «ali_6788755»,
                    // a string no customer has ever seen — and quoted neither the price nor how
                    // far short they were, so the message asked them to «شارژ کنید» without
                    // saying by how much.
                    $short = $price - $wallet;
                    $this->notify($tenant, $user, "⚠️ تمدید خودکار انجام نشد — موجودی کافی نیست\n━━━━━━━━━━━━━━\n"
                        .'📦 سرویس: '.$account->displayName()."\n"
                        .'📅 پایان: '.Jalali::date($account->expires_at)."\n"
                        .'💰 مبلغ تمدید: '.number_format($price)." تومان\n"
                        .'👛 موجودی شما: '.number_format($wallet)." تومان\n"
                        .'🔻 کسری: '.number_format($short)." تومان\n\n"
                        .($early
                            ? 'حجم این سرویس تمام شده. کیف پول را شارژ کنید تا خودکار تمدید و دوباره وصل شود.'
                            : 'کیف پول را شارژ کنید تا سرویس پیش از پایان، خودکار تمدید شود.'));
                    $account->stampMeta($early
                        ? ['auto_renew_early_warned_for' => $account->expires_at->toIso8601String()]
                        : ['auto_renew_warned' => true]);
                }
                $failed++;

                continue;
            }

            // Heads-up BEFORE the money moves. The only warning this ever sent was for an
            // INSUFFICIENT balance — a customer who had the funds got no notice at all and first
            // heard about it as "we took 200,000 T from your wallet", which is exactly the shape
            // of a dispute. Fires once per billing period (cleared by renew()/addTime() along with
            // the other per-period stamps) and only inside the notice window, so the customer
            // still has time to top up, cancel auto-renew, or simply expect the charge.
            if ($this->shouldPreNotify($account, $plan, $early)) {
                $this->notify($tenant, $user, "🔔 یادآوری تمدید خودکار\n━━━━━━━━━━━━━━\n"
                    .($early
                        ? "حجم سرویس «{$account->displayName()}» تمام شده؛ حدود یک ساعت دیگر به‌صورت خودکار تمدید می‌شود.\n"
                            // A reset mode starts the new period now: the days still on the clock go.
                            .(RenewMode::movesExpiry($mode = RenewMode::forAccount($account)) && ! RenewMode::keepsRemainder($mode)
                                ? "دورهٔ جدید از همان لحظه شروع می‌شود و جای روزهای باقی‌مانده را می‌گیرد.\n"
                                : '')
                        : "سرویس «{$account->displayName()}» به‌زودی به‌صورت خودکار تمدید می‌شود.\n")
                    .'💰 مبلغ: '.number_format($price)." تومان از کیف پول\n"
                    .'👛 موجودی فعلی: '.number_format($wallet)." تومان\n\n"
                    .'اگر نمی‌خواهید تمدید شود، از «📦 سرویس‌های من» تمدید خودکار را خاموش کنید.');
                $account->stampMeta($early
                    ? [
                        'auto_renew_early_notified_for' => $account->expires_at->toIso8601String(),
                        'auto_renew_early_notified_at' => now()->toIso8601String(),
                    ]
                    : [
                        'auto_renew_notified_for' => $account->expires_at->toIso8601String(),
                        'auto_renew_notified_at' => now()->toIso8601String(),
                    ]);

                continue; // charge on a later run, once they have had the chance to react
            }

            // …and «a later run» means after a real chance to react. It was simply the next hourly run:
            // a notice that said «به‌زودی» and a debit sixty minutes later, while the customer slept.
            // Asked after the balance, so a wallet that cannot cover it hears «کسری» at once rather
            // than six hours before expiry.
            if ($this->stillInNoticePeriod($account, $plan, $early)) {
                continue;
            }

            try {
                // Order + wallet debit + payment + the idempotency stamp must all commit
                // together, against a LOCKED account. Two overlapping hourly runs — the schedule's
                // withoutOverlapping is per-machine cache, not a row lock — both used to pass the
                // `auto_renew_at` read, both debit, both stamp. The loser now waits, sees the stamp,
                // and leaves.
                $order = DB::transaction(function () use ($tenant, $user, $plan, $price, $account) {
                    $locked = Account::whereKey($account->id)->lockForUpdate()->first();
                    if (! $locked
                        || ! in_array($locked->status, ['active', 'limited'], true)
                        || ! ($locked->meta['auto_renew'] ?? false)
                        || $locked->panel_id === null
                        || $locked->hasVanished()) {
                        return null;
                    }

                    $lastAt = $locked->meta['auto_renew_at'] ?? null;
                    if ($lastAt && Carbon::parse($lastAt)->isAfter(now()->subHours(6))) {
                        // Another run already debited. Finishing a leftover pending order is the
                        // outer path above — returning it here would double-notify the customer.
                        return null;
                    }
                    if ($this->chargedThisPeriod($locked)) {
                        return null;
                    }

                    $payer = BotUser::whereKey($user->id)->lockForUpdate()->first();
                    if (! $payer || (int) $payer->wallet_balance < $price) {
                        return null;
                    }
                    if ($price > 0 && (! Switches::enabled($tenant, 'payment_wallet') || ! PaymentKeyboard::allowsRailFor($tenant, $payer, 'wallet'))) {
                        return null;
                    }

                    $order = Order::create([
                        'tenant_id' => $tenant->id,
                        'bot_user_id' => $payer->id,
                        'plan_id' => $plan->id,
                        'type' => 'renew',
                        'status' => 'pending',
                        'amount' => $price,
                        'currency' => $tenant->currency ?? 'IRT',
                        'meta' => [
                            'account_id' => $locked->id,
                            'auto' => true,
                            'location_id' => $account->order?->meta['location_id'] ?? $account->location_id,
                        ],
                    ]);

                    // The success message below already names the service, the amount and the
                    // new balance. A second «از کیف پول کسر شد» on the same hour is the same
                    // double-tell WalletProvider and the mini-app already suppress.
                    app(WalletService::class)->debit($payer, $price, 'purchase', 'Auto-renew '.$order->tracking_number, $order, notify: false);

                    Payment::create([
                        'order_id' => $order->id, 'tenant_id' => $tenant->id, 'rail' => 'wallet',
                        'amount' => $price, 'currency' => $tenant->currency ?? 'IRT',
                        'status' => 'confirmed', 'confirmed_at' => now(),
                    ]);

                    // Both «we already told them» flags are cleared by a successful renewal, so the
                    // next period's warnings are heard afresh rather than muted for ever by one
                    // month in which the wallet ran short or the shop was out of credit.
                    $locked->stampMeta([
                        'auto_renew_at' => now()->toIso8601String(),
                        'auto_renew_for' => $locked->expires_at->toIso8601String(),
                        'auto_renew_warned' => false,
                        'auto_renew_blocked' => false,
                        'auto_renew_timeless_told' => false,
                    ]);

                    return $order;
                });

                if (! $order) {
                    continue;
                }

                app(OrderService::class)->markPaid($order); // dispatches the renew provisioning

                // Same again for the success message: the service the customer recognises, what it
                // cost, and what is left — the three things they would otherwise open the bot to
                // check after seeing money leave their wallet.
                $this->notify($tenant, $user, "🔁 سرویس شما خودکار تمدید شد\n━━━━━━━━━━━━━━\n"
                    .'📦 سرویس: '.$account->displayName()."\n"
                    .'💰 مبلغ: '.number_format($price)." تومان از کیف پول\n"
                    .'👛 موجودی جدید: '.number_format((int) $user->fresh()->wallet_balance)." تومان\n\n"
                    .'برای خاموش‌کردن تمدید خودکار، از «📦 سرویس‌های من» اقدام کنید.');
                $renewed++;
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        $this->info("Auto-renew: renewed {$renewed}, failed {$failed}.");

        return self::SUCCESS;
    }

    /**
     * Wallet debit committed, markPaid did not: the leftover pending auto-renew for this account.
     *
     * ── Why the two meta tests are in SQL now ───────────────────────────────────────────────
     *
     * This used to `->get()` every pending renewal the customer had ever left behind and filter in
     * PHP. Pending orders are never purged: this shop holds 3,039 of them, 198 of them renewals, the
     * oldest from 2023, and one customer alone accounts for 274. That is the whole set loaded into
     * memory, once per eligible account, once an hour.
     *
     * Both predicates are indexable JSON probes, so they belong in the WHERE — and with them there
     * the answer is at most one row, which is what `first()` was always trying to express.
     *
     * The outer caller only reaches here when `auto_renew_at` is under six hours old, so the row
     * this finds is the one the debit that stamped it created. The ordering stays newest-first for
     * the case where an older abandoned attempt for the SAME account is still sitting pending.
     */
    private function pendingAutoRenew(Tenant $tenant, BotUser $user, Account $account): ?Order
    {
        return Order::where('tenant_id', $tenant->id)
            ->where('bot_user_id', $user->id)
            ->where('type', 'renew')
            ->where('status', 'pending')
            ->where('meta->auto', true)
            ->where('meta->account_id', (int) $account->id)
            ->latest('id')
            ->first();
    }

    /** «Renew once by hand» for a plan-less service, once per expiry (the stamp self-clears like the notice's). */
    private function tellPlanless(Tenant $tenant, BotUser $user, Account $account): void
    {
        $period = $account->expires_at->toIso8601String();
        if (($account->meta['auto_renew_planless_for'] ?? null) === $period) {
            return;
        }

        $this->notify($tenant, $user, "⚠️ تمدید خودکار انجام نشد\n━━━━━━━━━━━━━━\n"
            .'📦 سرویس: '.$account->displayName()."\n"
            .'📅 پایان: '.Jalali::date($account->expires_at)."\n"
            ."هنوز پلنی برای تمدید به این سرویس وصل نیست. مبلغی از کیف پول شما کسر نشده است.\n\n"
            .'یک بار از «📦 سرویس‌های من» ← «🔄 تمدید» پلن آن را انتخاب و تمدید کنید؛ از دورهٔ بعد خودکار تمدید می‌شود.');
        $account->stampMeta(['auto_renew_planless_for' => $period]);
    }

    /**
     * Has the expiry this service is now due on already been charged for?
     *
     * `auto_renew_for` names the expiry a charge paid for, so it self-clears exactly like the notice
     * stamp: a renewal that lands moves `expires_at` and the next period is free to be charged. Until
     * then the period stays charged — unless the order that charged it was given back, in which case
     * the customer has their money and the service is still due.
     */
    private function chargedThisPeriod(Account $account): bool
    {
        $for = $account->meta['auto_renew_for'] ?? null;
        if (! $for || ! $account->expires_at || $for !== $account->expires_at->toIso8601String()) {
            return false;
        }

        $last = Order::where('tenant_id', $account->tenant_id)
            ->where('type', 'renew')
            ->where('meta->auto', true)
            ->where('meta->account_id', (int) $account->id)
            ->latest('id')
            ->value('status');

        return $last !== null && ! in_array($last, ['refunded', 'void', 'canceled'], true);
    }

    /**
     * Hours before expiry at which we stop warning and just renew. Inside this window there is no
     * longer time for the customer to act, and delaying another run would risk the service lapsing
     * — which is the one thing auto-renew exists to prevent.
     */
    private const NOTICE_HOURS = 6;

    /**
     * Should this run send the pre-charge notice instead of charging?
     *
     * The stamp records WHICH expiry it warned about rather than when it was sent, so it
     * self-clears: once the renewal moves expires_at, the value no longer matches and the next
     * billing period gets its own notice. No extra cleanup in renew()/addTime() to forget.
     */
    /** How long a customer whose volume ran out waits between the notice and the charge: they are already cut off. */
    public const EARLY_NOTICE_MINUTES = 60;

    /** At most one early renewal per this many days — a guard against any renewal that leaves the quota spent. */
    public const EARLY_COOLDOWN_DAYS = 3;

    /**
     * Out of volume before the due window — the one case auto-renew existed for and never reached.
     *
     * A service is «limited» when its quota is spent; the customer is offline from that moment, and
     * the expiry window (a day, or half a short plan) may be days away. Opting in to auto-renew is
     * asking not to be left like that.
     */
    private static function ranOutEarly(Account $account, Plan $plan): bool
    {
        // Only where a renewal gives the volume back. «📅 فقط زمان» moves the date and leaves the quota
        // spent, so the service went straight back to «limited» with a new expiry — a new period to
        // the per-period guard — and was charged again six hours later, until the wallet was empty.
        $mode = RenewMode::forAccount($account);

        // And never twice in a row inside EARLY_COOLDOWN_DAYS: if a renewal ever leaves a service still
        // over its cap (usage past cap + plan volume in «افزودن»), this is the stop, not the wallet.
        $last = $account->meta['auto_renew_at'] ?? null;
        if ($last && Carbon::parse($last)->gt(now()->subDays(self::EARLY_COOLDOWN_DAYS))) {
            return false;
        }

        return $account->status === 'limited'
            && (RenewMode::resetsVolume($mode) || RenewMode::addsVolume($mode))
            && $account->expires_at !== null
            && $account->expires_at->gt(now()->addMinutes(self::dueWindowMinutes($plan)));
    }

    /** The shop's «آستانهٔ مجاز تمدید» — renewing no earlier than N days before the end — as InvoiceScreen applies it. */
    private static function insideRenewWindow(Account $account): bool
    {
        $window = (int) (OfferCode::source($account->tenant)->branding['renew_threshold_days'] ?? 0);

        return $window <= 0 || now()->diffInDays($account->expires_at, false) <= $window;
    }

    private function shouldPreNotify(Account $account, Plan $plan, bool $early = false): bool
    {
        if ($early) {
            return ($account->meta['auto_renew_early_notified_for'] ?? null) !== $account->expires_at->toIso8601String();
        }
        $noticeMinutes = self::noticeMinutes($plan);
        if (! $account->expires_at || $account->expires_at->lte(now()->addMinutes($noticeMinutes))) {
            return false;
        }

        return ($account->meta['auto_renew_notified_for'] ?? null) !== $account->expires_at->toIso8601String();
    }

    /**
     * Is the customer still inside the time the notice gave them? As long as the notice itself, counted
     * from when it was sent — and never past the start of the notice window, where waiting any longer
     * would risk the lapse auto-renew exists to prevent. A stamp from before `notified_at` existed
     * waits for nothing, as it did then.
     */
    private function stillInNoticePeriod(Account $account, Plan $plan, bool $early = false): bool
    {
        // The early run-out has its own notice and its own stamps (see shouldPreNotify), so a final-day
        // heads-up is never taken as already given by an early one weeks before, nor the reverse.
        $prefix = $early ? 'auto_renew_early_notified' : 'auto_renew_notified';
        $at = $account->meta[$prefix.'_at'] ?? null;
        if (! $at || ($account->meta[$prefix.'_for'] ?? null) !== $account->expires_at->toIso8601String()) {
            return false;
        }
        $minutes = $early ? self::EARLY_NOTICE_MINUTES : self::noticeMinutes($plan);

        return Carbon::parse($at)->isAfter(now()->subMinutes($minutes))
            && $account->expires_at->gt(now()->addMinutes($minutes));
    }

    /**
     * The notice window shrinks with the due window, so a short plan still gets its heads-up before
     * the charge instead of being charged on the first run that looks at it.
     */
    private static function noticeMinutes(Plan $plan): int
    {
        return min(self::NOTICE_HOURS * 60, intdiv(self::dueWindowMinutes($plan), 2));
    }

    /**
     * How close to expiry a service of `$plan` must be before it is renewed: a day, or half the plan's
     * own length when that is shorter (a twelve-hour plan: its last six hours).
     */
    private static function dueWindowMinutes(Plan $plan): int
    {
        $day = 24 * 60;

        return $plan->hasExpiry() ? max(1, min($day, intdiv($plan->durationHours() * 60, 2))) : $day;
    }

    private function notify(Tenant $tenant, BotUser $user, string $text): void
    {
        if (! $user->telegram_id) {
            return;
        }

        // Shared bot + fleet-wide send budget + 429 back-off: telling a customer their service
        // renewed is not something to silently drop because the queue happened to be busy.
        TelegramSender::toTenantChat($tenant, $user->telegram_id, fn ($bot) => $bot->sendMessage(
            text: $text,
            chat_id: (int) $user->telegram_id,
        ));
    }
}
