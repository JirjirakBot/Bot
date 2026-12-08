<?php

namespace App\Services;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;
use App\Support\AdminNotifier;
use App\Support\NoticeAction;
use App\Support\OfferCode;
use App\Support\ServiceKeyboard;
use App\Support\TelegramSender;
use App\Support\Ui;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Charging a wallet for the gigabytes a service actually moved.
 *
 * The other half of the metered plan (see the `add_metered_billing` migration for the data model).
 * Settlement runs inside the panel sync, because that is the one moment fresh usage is in hand and
 * asking the panel again just to bill would double the request cost of the whole feature.
 *
 * ── Nothing here rounds in the shop's favour, and nothing rounds in the customer's ──────────
 *
 * A gigabyte at 5,000 Toman makes one byte worth 0.0000047 Toman, and the wallet is whole Toman. So
 * a pass bills the largest whole number of Toman the unbilled bytes are worth, and then advances the
 * mark by exactly the bytes THAT MONEY BOUGHT — not by everything used. The remainder stays unbilled
 * and is picked up next pass. Advancing the mark to `used` would give away up to a Toman's worth of
 * traffic per sync, which at 48 syncs a day is a real leak; billing the rounded-up figure would
 * charge for bytes nobody moved.
 *
 * ── Suspension is a debt, not a forgiveness ─────────────────────────────────────────────────
 *
 * A customer can still outrun their balance a little — usage is reported after the fact. When the
 * wallet cannot cover the bill, whatever it CAN cover is taken, the account is disabled on the
 * panel, and the mark is left behind `used`. That shortfall is settled out of the next top-up. The
 * alternative — writing the mark forward on suspension — makes «spend to zero, then keep going
 * until the next sync» a way to get traffic for nothing.
 *
 * ── The panel holds the ceiling, not the cron ───────────────────────────────────────────────
 *
 * «A little» is doing real work in that paragraph, and it used to be doing far too much. Billing
 * rides bot:sync-accounts, which runs every thirty minutes; a metered account carried no cap on the
 * panel at all, so the only thing that ever stopped a customer at zero was the next sync noticing.
 * Thirty minutes at line rate is not an overrun, it is a free plan — and the bigger it gets the
 * less likely the debt behind it is ever paid.
 *
 * So the panel is told the ceiling: `billed + whatever the wallet can still buy`, enforced by the
 * panel itself, in real time. The meter's job is then to RAISE that ceiling after a top-up rather
 * than to race a download. Note what the formula does while a customer is simply using their
 * service: the billed mark climbs by exactly the bytes the falling balance stops covering, so the
 * ceiling does not move, and no panel write happens. It moves on a top-up, and on a rate change.
 */
class MeteredBilling
{
    public const BYTES_PER_GB = 1073741824;

    /** Clamps that keep the integer arithmetic below inside 64 bits, whatever a seller types. */
    private const MAX_RATE = 100_000_000;

    /** How thin a balance has to get before the customer is told — two gigabytes' worth. */
    private const WARN_GB = 2;

    /**
     * The smallest ceiling that still MEANS something to a panel.
     *
     * Every x-ui-lineage panel reads a data limit of zero as «unlimited», and Marzban's is the same
     * sentinel. So a customer whose allowance is honestly zero would be handed the one number that
     * means the exact opposite of zero — the inversion that turns this safeguard into the leak it
     * was written to close. A megabyte is small enough to give nothing away and large enough to
     * survive the trip through `setDataLimit`'s float-gigabytes as a non-zero value.
     */
    private const MIN_CEILING_BYTES = 1048576;

    public function __construct(
        private readonly WalletService $wallet,
        private readonly PanelAdapterFactory $panels,
    ) {}

    public static function isMetered(?Plan $plan): bool
    {
        return $plan !== null && $plan->billing === 'metered';
    }

    /** The plan behind a service, when that service is sold by the gigabyte. */
    public static function planFor(Account $account): ?Plan
    {
        $plan = $account->order?->plan;

        return self::isMetered($plan) ? $plan : null;
    }

    /**
     * What `$bytes` of traffic costs, and how many of those bytes the resulting whole Toman buy.
     *
     * Pure and integer-only. The division is done before the multiplication so neither term can
     * leave 64 bits: a petabyte at the maximum rate is 1e14, not 1e23.
     *
     * @return array{cost:int, bytes:int}
     */
    public static function due(int $bytes, int $ratePerGb): array
    {
        $rate = self::clampRate($ratePerGb);
        if ($bytes <= 0 || $rate <= 0) {
            return ['cost' => 0, 'bytes' => 0];
        }

        $cost = intdiv($bytes, self::BYTES_PER_GB) * $rate
            + intdiv(($bytes % self::BYTES_PER_GB) * $rate, self::BYTES_PER_GB);

        if ($cost <= 0) {
            return ['cost' => 0, 'bytes' => 0];
        }

        return ['cost' => $cost, 'bytes' => min($bytes, self::bytesFor($cost, $rate))];
    }

    /** The inverse: how much traffic `$toman` buys at this rate. */
    public static function bytesFor(int $toman, int $ratePerGb): int
    {
        $rate = self::clampRate($ratePerGb);
        if ($toman <= 0 || $rate <= 0) {
            return 0;
        }

        return intdiv($toman, $rate) * self::BYTES_PER_GB
            + intdiv(($toman % $rate) * self::BYTES_PER_GB, $rate);
    }

    /**
     * The shop's price for one gigabyte on this service.
     *
     * The plan's own rate, else the shop's `price_per_gb` — the same number «سرویس دلخواه» is priced
     * from, so a seller who has set one already has a working metered plan the moment they flip the
     * switch. Resolved against the SOURCE tenant, since a reseller sells the owner's catalogue.
     *
     * Deliberately NOT run through the group/reseller discount that `PricingService::quote()`
     * applies. A metered rate is displayed on the storefront button, on the invoice and on the
     * service screen, and a figure that differs per viewer is precisely the unexplained discount
     * this codebase has already been bitten by once.
     */
    public function rateFor(Account $account): int
    {
        return self::rateForPlan(self::planFor($account), $account->tenant);
    }

    /**
     * The same rate before an account exists, for pricing the opening ceiling at provisioning.
     *
     * Split out rather than duplicated because the two callers must agree exactly: a ceiling priced
     * at one rate and billed at another is either a customer stopped early or traffic given away.
     */
    public static function rateForPlan(?Plan $plan, ?Tenant $tenant): int
    {
        $own = (int) ($plan?->price_per_gb ?? 0);
        if ($own > 0) {
            return self::clampRate($own);
        }

        $source = $tenant ? OfferCode::source($tenant) : null;

        return self::clampRate((int) ($source?->branding['price_per_gb'] ?? 0));
    }

    /**
     * How far the panel may let this service run before the customer's money is gone.
     *
     * Bytes already billed are bytes already paid for, so the allowance sits on top of the mark
     * rather than on top of nothing — a customer who has paid for forty gigabytes and holds a
     * wallet worth five may use forty-five, not five.
     */
    public static function ceiling(Account $account, int $ratePerGb, int $balance): int
    {
        return self::ceilingFor((int) $account->metered_billed_bytes, $ratePerGb, $balance);
    }

    /** The same sum from raw numbers, for the moment before the account row exists. */
    public static function ceilingFor(int $billedBytes, int $ratePerGb, int $balance): int
    {
        return max(
            self::MIN_CEILING_BYTES,
            max(0, $billedBytes) + self::bytesFor(max(0, $balance), $ratePerGb),
        );
    }

    /**
     * Push the ceiling to the panel, but only when it has actually moved.
     *
     * The comparison is against one Toman's worth of bytes rather than a fixed number of megabytes
     * because that is precisely the size of the drift this is here to ignore: billing advances the
     * mark by the bytes the whole Toman bought and leaves a sub-Toman remainder unbilled, so a pass
     * that changes nothing real can still shift the arithmetic by a few hundred bytes. A fixed
     * threshold would have to be small enough for a cheap rate and would then swallow a genuine
     * top-up at an expensive one.
     *
     * A failure is reported and returned rather than retried: the ceiling already on the panel is
     * the OLD one, which is stricter than the one being sent in every case that matters, so the
     * cost of failing a settle is a customer who topped up waiting for the next pass — not an
     * overrun. resume() treats a false as «do not turn the service back on».
     */
    private function applyCeiling(Account $account, ?PanelAdapter $adapter, int $rate, int $balance): bool
    {
        if ($account->external_id === null || $account->metered_suspended) {
            return $account->external_id !== null;
        }

        $ceiling = self::ceiling($account, $rate, $balance);
        $applied = (int) ($account->metered_ceiling_bytes ?? 0);

        if ($applied > 0 && abs($ceiling - $applied) <= self::bytesFor(1, $rate)) {
            return true;
        }

        $panel = $adapter ?? $this->adapter($account);

        if ($panel === null) {
            return false;
        }

        try {
            $panel->setDataLimit($account->external_id, $ceiling / self::BYTES_PER_GB);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        $account->forceFill(['metered_ceiling_bytes' => $ceiling])->save();

        return true;
    }

    /**
     * Bill one account for whatever it has moved since the last pass.
     *
     * Called from the panel sync with the adapter already in hand, so a suspension costs no extra
     * connection. Silent for anything that is not a metered service.
     *
     * The wallet write and the billed-bytes mark commit together, against a locked account. They
     * used to be two statements: debit() has its own transaction, then a separate save of the mark.
     * A crash between them left the money taken and the mark behind, so the next pass billed the
     * same bytes again. The held sync can overlap the full-panel sync on the same row, which is
     * the same hole without needing a crash.
     */
    public function settle(Account $account, ?PanelAdapter $adapter = null): void
    {
        if (! self::planFor($account) || ! $account->tenant?->switch('cron_meter', true)) {
            return;
        }

        /** @var array{action: 'ceiling'|'suspend', balance: int}|null $next */
        $next = DB::transaction(function () use ($account): ?array {
            $locked = Account::whereKey($account->id)->lockForUpdate()->first();
            if (! $locked || ! self::planFor($locked)) {
                return null;
            }

            $user = BotUser::whereKey($locked->bot_user_id)->lockForUpdate()->first();
            if (! $user) {
                return null;
            }

            $used = (int) $locked->used_traffic_bytes;
            $billed = (int) $locked->metered_billed_bytes;
            $rate = $this->rateFor($locked);

            // An imported service's panel usage predates this bot. The first settle would otherwise
            // bill the whole history against a billed mark of zero.
            if ($locked->meta['metered_import_anchor'] ?? false) {
                $locked->forceFill(['metered_billed_bytes' => $used])->save();
                $locked->stampMeta(['metered_import_anchor' => false]);

                return ['action' => 'ceiling', 'balance' => (int) $user->wallet_balance];
            }

            if ($used < $billed) {
                $locked->forceFill(['metered_billed_bytes' => $used])->save();

                return ['action' => 'ceiling', 'balance' => (int) $user->wallet_balance];
            }

            $bill = self::due($used - $billed, $rate);

            if ($bill['cost'] <= 0) {
                return ['action' => 'ceiling', 'balance' => (int) $user->wallet_balance];
            }

            $balance = (int) $user->wallet_balance;
            $payable = min($bill['cost'], max(0, $balance));

            if ($payable > 0) {
                $bytes = min($used - $billed, self::bytesFor($payable, $rate));
                try {
                    $this->wallet->debit($user, $payable, 'metered', 'مصرف اینترنت — '.Ui::gb($bytes / self::BYTES_PER_GB).' گیگ', $locked, notify: false);
                } catch (Throwable $e) {
                    report($e);

                    // Nested debit is a savepoint; throwing would roll it back, but returning
                    // COMMITS the outer transaction with nothing saved — which is correct here
                    // because the debit itself rolled back on the exception.
                    return null;
                }

                $locked->forceFill([
                    'metered_billed_bytes' => $billed + $bytes,
                    'metered_spent' => (int) $locked->metered_spent + $payable,
                ])->save();
                $user->refresh();
            }

            $balanceAfter = (int) $user->wallet_balance;

            if ($payable < $bill['cost'] || $balanceAfter <= 0) {
                return ['action' => 'suspend', 'balance' => $balanceAfter];
            }

            return ['action' => 'ceiling', 'balance' => $balanceAfter];
        });

        $account->refresh();
        if ($next === null) {
            return;
        }

        // The panel sync eager-loads botUser BEFORE this debit. refresh() on the account
        // does not reload that relation, so reading wallet_balance off it would raise the
        // ceiling by the amount just taken — exactly the overrun the ceiling exists to stop.
        $user = BotUser::find($account->bot_user_id);
        if (! $user) {
            return;
        }
        $user->wallet_balance = $next['balance'];

        $rate = $this->rateFor($account);

        if ($next['action'] === 'suspend') {
            $this->suspend($account, $user, $adapter);

            return;
        }

        $this->applyCeiling($account, $adapter, $rate, $next['balance']);
        $this->maybeWarn($account, $user, $rate);
    }

    /**
     * Turn a suspended service back on, once the wallet can clear what is owed and keep going.
     *
     * «Can clear the debt» rather than «has any balance at all»: resuming on one Toman would put the
     * service back for the minutes until the next sync, take the top-up, and suspend it again — the
     * customer would experience their payment as having bought nothing.
     */
    public function resume(Account $account): bool
    {
        if (! $account->metered_suspended || ! self::planFor($account)) {
            return false;
        }

        $user = $account->botUser;
        $owed = self::due(max(0, (int) $account->used_traffic_bytes - (int) $account->metered_billed_bytes), $this->rateFor($account));

        if (! $user || (int) $user->wallet_balance <= $owed['cost']) {
            return false;
        }

        $panel = $this->adapter($account);
        if ($panel === null) {
            return false;
        }

        // Order matters. The panel stopped this service for reaching its ceiling, so re-enabling it
        // under the SAME ceiling hands the customer a service that stops again on its first packet
        // — and the bot has just told them their top-up worked. The allowance is raised first, with
        // metered_suspended cleared for the length of the call so applyCeiling does not read the
        // flag it is in the middle of lifting. If the ceiling cannot be written, the flag goes
        // back on: enabling under the old cap is the failure this ordering exists to prevent.
        $account->forceFill(['metered_suspended' => false])->save();
        if (! $this->applyCeiling($account, $panel, $this->rateFor($account), (int) $user->wallet_balance)) {
            $account->forceFill(['metered_suspended' => true])->save();

            return false;
        }

        try {
            $panel->setEnabled($account->external_id, true);
        } catch (Throwable $e) {
            report($e);
            $account->forceFill(['metered_suspended' => true])->save();

            return false;
        }

        $account->forceFill([
            'metered_suspended' => false,
            'status' => 'active',
            'meta' => array_merge($account->meta ?? [], ['metered_warned' => null]),
        ])->save();

        $this->tell($account, $user, "▶️ سرویس شما دوباره فعال شد\n"
            .Ui::RULE."\n"
            .'📦 سرویس: '.$account->displayName()."\n"
            .'👛 موجودی: '.Ui::toman((int) $user->wallet_balance));

        return true;
    }

    /** Stop the service at the panel and tell the customer why, once. */
    private function suspend(Account $account, BotUser $user, ?PanelAdapter $adapter): void
    {
        if ($account->metered_suspended) {
            return;
        }

        // Marked suspended ONLY if the panel actually stopped it.
        //
        // The first version reported the failure and marked the account suspended anyway, which is
        // the worst of both: `metered_suspended` + `disabled` is exactly the set the sync does not
        // pull, so a panel that was briefly unreachable left a service running on it, no longer
        // metered, with the customer told it had stopped — free traffic for as long as nobody
        // looked. Leaving it active costs one more attempt on the next pass and nothing else: the
        // wallet is already empty, so the debt keeps accruing on the mark and is settled from the
        // next top-up either way.
        $panel = $adapter ?? $this->adapter($account);

        try {
            if ($panel === null) {
                return;
            }
            $panel->setEnabled($account->external_id, false);
        } catch (Throwable $e) {
            report($e);

            return;
        }

        $account->forceFill(['metered_suspended' => true, 'status' => 'disabled'])->save();

        $this->tell($account, $user, "⏸ سرویس شما به دلیل اتمام موجودی متوقف شد\n"
            .Ui::RULE."\n"
            .'📦 سرویس: '.$account->displayName()."\n"
            .'👛 موجودی: '.Ui::toman((int) $user->wallet_balance)."\n\n"
            .'برای ادامه، کیف پول خود را شارژ کنید؛ سرویس تا چند دقیقه بعد خودکار وصل می‌شود.',
            ['👛 شارژ کیف پول' => 'menu:wallet']);

        // The operator's move here is to look at the customer — a regular who has simply run dry is
        // worth a message or a top-up, and both live on their file. Without a button the alert named
        // a Telegram id and left them to paste it into the search box.
        AdminNotifier::send($account->tenant, "⏸ توقف سرویس مصرفی\n"
            .Ui::RULE."\n"
            .'👤 مشتری: '.($user->telegram_id ?? '—')."\n"
            .'📦 سرویس: '.$account->displayName()."\n"
            .'👛 موجودی: '.Ui::toman((int) $user->wallet_balance),
            InlineKeyboardMarkup::make()->addRow(
                NoticeAction::button('👤 پروندهٔ مشتری', "auser:{$user->id}"),
                NoticeAction::button('📦 سرویس', "asvc:{$account->id}"),
            ),
            'sales');
    }

    /** One heads-up per descent: told once, and armed again only after a real top-up. */
    private function maybeWarn(Account $account, BotUser $user, int $rate): void
    {
        $floor = $rate * self::WARN_GB;
        $balance = (int) $user->wallet_balance;
        $warned = (bool) ($account->meta['metered_warned'] ?? false);

        if ($balance > $floor) {
            if ($warned) {
                $account->forceFill(['meta' => array_merge($account->meta ?? [], ['metered_warned' => null])])->save();
            }

            return;
        }

        if ($warned || $balance <= 0) {
            return;
        }

        $account->forceFill(['meta' => array_merge($account->meta ?? [], ['metered_warned' => true])])->save();

        $this->tell($account, $user, "⚠️ موجودی کیف پول شما رو به اتمام است\n"
            .Ui::RULE."\n"
            .'📦 سرویس: '.$account->displayName()."\n"
            .'👛 موجودی: '.Ui::toman($balance)."\n"
            .'📊 معادل حدود '.Ui::gb(self::bytesFor($balance, $rate) / self::BYTES_PER_GB)." گیگ\n\n"
            .'با تمام‌شدن موجودی، سرویس موقتاً متوقف می‌شود.',
            ['👛 شارژ کیف پول' => 'menu:wallet']);
    }

    /**
     * One message to the customer about one service, through the tenant's own bot.
     *
     * Rate-limited and per-tenant like every other notification the job layer sends — a shop with a
     * thousand metered services suspending at the end of a month must not be the thing that gets its
     * bot throttled by Telegram.
     *
     * @param  array<string, string>  $actions  label => callback_data
     */
    private function tell(Account $account, BotUser $user, string $text, array $actions = []): void
    {
        $chatId = (int) ($user->telegram_id ?? 0);
        if (! $account->tenant || $chatId === 0 || $user->is_banned) {
            return;
        }

        TelegramSender::toTenantChat($account->tenant, $chatId, fn ($bot) => $bot->sendMessage(
            text: $text,
            chat_id: $chatId,
            reply_markup: ServiceKeyboard::forAccount($account, $actions),
        ));
    }

    private function adapter(Account $account): ?PanelAdapter
    {
        if (! $account->panel) {
            return null;
        }

        try {
            return $this->panels->make($account->panel);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private static function clampRate(int $rate): int
    {
        return max(0, min(self::MAX_RATE, $rate));
    }
}
