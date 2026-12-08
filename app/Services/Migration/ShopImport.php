<?php

namespace App\Services\Migration;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Models\WalletTransaction;
use App\Support\TrialPolicy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Moving another bot's shop into this one: its customers, their wallets, their live services and the
 * money that paid for them.
 *
 * A seller switching bots has the same problem every time, and it is not a technical one: their
 * customers already hold working configs, already have credit in a wallet, and will not re-register
 * anywhere. Without this the shop runs two bots until the last service lapses — which for annual
 * plans is a year — and every renewal in between happens in the old one.
 *
 * WHICH bot the data came from is not this class's business. A MigrationSource translates WizWiz's or
 * Mirza's schema into four generators of plain records; everything below is the half that writes, and
 * it is written once because creating a customer, replaying a wallet and attaching a service to a
 * panel obeys the same rules about idempotency and tenancy whatever produced the file.
 *
 * ── What it will not do, and why that is the safe half ──────────────────────────────────────
 *
 * It creates nothing on a panel and deletes nothing anywhere. Every service it imports already
 * exists on a server the seller owns; this only teaches THIS bot that it is there, so it can be
 * renewed, topped up and shown in «سرویس‌های من». If the import is wrong, the customers are exactly
 * as they were and the fix is to delete the rows and run it again.
 *
 * It is also idempotent by construction. Every record it writes is stamped with the source and the
 * id it came from, and a second run of the same file updates those rows instead of duplicating them —
 * which matters because the realistic migration is not one clean run. It is a rehearsal on a Tuesday,
 * a fuller export on Thursday, and a final one on the night of the switch.
 *
 * ── Why the seller has to map the servers ───────────────────────────────────────────────────
 *
 * A service names the machine it lives on in the other bot's terms — a numeric `server_id` for
 * WizWiz, a panel name for Mirza — and only the seller knows which of their panels here that is.
 * Guessing would attach thousands of services to the wrong panel, where every renewal then fails
 * against an account that is not there. A service whose server is unmapped is skipped and counted,
 * never guessed at.
 *
 * ── …and why they map the plans as well ─────────────────────────────────────────────────────
 *
 * The same argument, one step further in. A renewal in this bot IS a plan — it is where the days,
 * the volume and the price come from — and the other bot names its own product, not one of these.
 * Left unmapped, every migrated service arrived with `orders.plan_id` null and could not be renewed
 * at all: «پلن این سرویس یافت نشد» on a live service the customer had just paid for, and the same
 * hole under «تمدید خودکار» and the admin's own renew button.
 *
 * So the plan map is offered beside the server map and is OPTIONAL: a service whose product was not
 * mapped still imports (it is a real service on a real panel — refusing it would be worse), and the
 * customer is asked which plan to renew on the first time they try. A mapped one never has to ask.
 */
final class ShopImport
{
    /** Rows written per transaction. Small enough to keep a lock short, large enough to be quick. */
    private const CHUNK = 500;

    /** `wallet_transactions.type` — a source may name one of these; anything else is read off the sign. */
    private const WALLET_TYPES = ['topup', 'purchase', 'refund', 'commission', 'adjustment', 'cashback'];

    /** `accounts.ip_limit` is an unsigned smallint; `data_limit_gb` a decimal(12,3). */
    private const MAX_IP_LIMIT = 65535;

    private const MAX_GB = 999999999;


    /** telegram id => bot_users.id, for everything that hangs off a customer. */
    private array $users = [];

    /** source service ref => orders.id, for attaching payments to what they bought. */
    private array $orders = [];

    /**
     * «bot_users.id|panel remark» => orders.id, for Mirza payments that name the account not the invoice.
     *
     * Keyed by the customer as well as the remark: a remark is unique on ONE panel, and two panels —
     * or a WizWiz payment whose numeric order id happens to equal somebody's remark — would otherwise
     * hang one customer's payment on another customer's service.
     */
    private array $ordersByRemark = [];

    /** bot_users.id => true, for the customers who had already bought something in the old bot. */
    private array $bought = [];

    /**
     * bot_users.id => the source's own word on it, when it keeps one (WizSky's «first purchase made»).
     * Where present it decides the referral settlement instead of the inference from $bought.
     */
    private array $boughtSaid = [];

    /** orders.id => bot_users.id, so a payment only ever attaches to its OWN customer's service order. */
    private array $orderOwner = [];

    /** plan id => is it metered, asked once per plan rather than once per service. */
    private array $metered = [];

    /** The first row that could not be written, for the admin's report. */
    public ?string $firstError = null;

    /** @var array<string,int> */
    private array $counts = [
        'users' => 0, 'users_skipped' => 0,
        'wallet' => 0, 'wallet_adjusted' => 0, 'wallet_unverified' => 0,
        'services' => 0, 'services_unmapped' => 0, 'services_skipped' => 0, 'services_undelivered' => 0,
        'services_unplanned' => 0, 'services_noid' => 0, 'services_removed' => 0,
        'payments' => 0, 'payment_orders' => 0,
        'agents' => 0,
        'rows_failed' => 0,
    ];

    /**
     * @param  string  $source  a short key stamped on every row — `wizwiz`, `mirza`
     * @param  array<string,array{panel_id?:int,location_id?:?int,skip?:bool}>  $serverMap  their server => a panel here
     *                                                                                      (or a deliberate skip)
     * @param  array<string,array{plan_id:int}>  $planMap  their product => a plan here (optional)
     */
    public function __construct(
        private readonly Tenant $tenant,
        private readonly MigrationSource $from,
        private readonly string $source,
        private readonly array $serverMap,
        private readonly array $planMap = [],
    ) {}

    /** @return array<string,int> what was written, for the admin's report */
    public function run(): array
    {
        $this->importCustomers();
        $this->linkReferrers();
        $this->importWallet();
        $this->importServices();
        $this->importPayments();
        $this->settleReferrals();

        return $this->counts;
    }

    // ── customers ───────────────────────────────────────────────────────────────────────────

    /**
     * Their customers → bot_users, keyed on the Telegram id.
     *
     * The Telegram id is the join between the two systems and the reason this works at all: the same
     * person arriving in the new bot is recognised by it, so their wallet and services are already
     * waiting rather than being claimed by some code they have to be sent.
     *
     * ── The wallet is MOVED, once, and then kept in step ────────────────────────────────────
     *
     * The balance in the file is what the customer had in the old bot at export time. It used to be
     * written only onto a customer created by the import, which lost it in two ordinary cases: a
     * customer who pressed /start in the new bot before the migration ran got nothing, and the
     * Thursday export — the one taken after two more days of top-ups and spending in the old bot —
     * changed nobody's balance, because by then every customer «already existed».
     *
     * So what was moved is stamped on the customer (`meta[source].wallet`), and each run moves the
     * DIFFERENCE: the whole balance the first time, then only what changed in the old bot between
     * exports. Never the whole balance twice, and never a rewind of what was spent HERE — the
     * difference is between two readings of the old bot, not between the file and this wallet.
     */
    private function importCustomers(): void
    {
        $defaultGroup = UserGroup::where('tenant_id', $this->tenant->id)->where('is_default', true)->value('id');
        $label = SourceDetector::label($this->source);

        $this->eachChunk($this->from->customers(), function (array $batch) use ($defaultGroup, $label): void {
            foreach ($batch as $row) {
                $telegramId = (int) $row['telegram_id'];

                // Both bots store the id as a varchar and both have rows where it is blank or a
                // leftover marker. A bot_user with no telegram id is a row nothing can ever message.
                if ($telegramId <= 0) {
                    $this->counts['users_skipped']++;

                    continue;
                }

                // The same person on two rows — every one of these bots allows it. The first row
                // wins, so the second's wallet is not read as a change to the first's.
                if (isset($this->users[$telegramId])) {
                    continue;
                }

                $this->attempt(function () use ($row, $telegramId, $defaultGroup, $label): void {
                    $user = BotUser::firstOrNew([
                        'tenant_id' => $this->tenant->id,
                        'telegram_id' => $telegramId,
                    ]);
                    $isNew = ! $user->exists;

                    $user->username = $row['username'] ?? $user->username;
                    $user->first_name = $row['name'] ?? $user->first_name;
                    $user->phone = $row['phone'] ?? $user->phone;

                    $wallet = max(0, (int) $row['wallet']);
                    $mine = $this->stampOf($user);
                    $before = (int) $user->wallet_balance;

                    if ($isNew) {
                        $user->wallet_balance = $wallet;

                        // A customer the seller banned there stays banned here — but only on the
                        // first pass, like the wallet: one unbanned here since must not be re-banned.
                        if (! empty($row['banned'])) {
                            $user->forceFill(['is_banned' => true]);
                        }
                    } else {
                        // What the last run moved. A customer the import has never touched had
                        // nothing moved; one imported before the stamp existed had exactly the file's
                        // balance moved, by the rule then in force, and is not credited a second time.
                        $moved = $mine === null ? 0 : (int) ($mine['wallet'] ?? $wallet);
                        $user->wallet_balance = max(0, $before + ($wallet - $moved));

                        // That older release moved the balance only onto customers it CREATED, so a
                        // customer who had pressed /start first got nothing — and nothing recorded
                        // which of the two a stamped customer was. Where the balance here disagrees
                        // with the file, the seller is told to look rather than guessed for.
                        if ($mine !== null && ! isset($mine['wallet']) && $before !== $wallet) {
                            $this->counts['wallet_unverified']++;
                        }
                    }

                    // The free tests they already took, so the move is not a second free test for
                    // every customer the old bot had already given one. Only onto a customer with no
                    // trial history here: a re-run must not stamp the same tests twice, and a customer
                    // who has taken one in THIS bot since already carries the truer record.
                    $trials = $row['trials'] ?? [];
                    if (is_array($trials) && $trials !== [] && TrialPolicy::own($user) === []) {
                        $user->meta = array_merge($user->meta ?? [], [
                            'trials' => array_slice(array_map(fn ($at) => [
                                'panel_id' => null,
                                'at' => $at !== null ? $this->at((int) $at)->toIso8601String() : null,
                            ], array_values($trials)), -TrialPolicy::MAX_CAP),
                            'trial_used' => true,
                        ]);
                    }
                    $user->group_id ??= $defaultGroup;

                    // The agent flag is kept rather than acted on. Promoting one to a reseller here
                    // would hand them a credit line, a debt ceiling and a sub-bot that nobody has
                    // configured — a commercial relationship this importer is in no position to
                    // invent. They are counted so the seller knows how many to set up by hand.
                    if ($row['is_agent']) {
                        $this->counts['agents']++;
                    }

                    $user->meta = array_merge($user->meta ?? [], [$this->source => array_filter([
                        'id' => $row['ref'],
                        'referred_by' => $row['referred_by'],
                        'is_agent' => $row['is_agent'] ?: null,
                        'wallet' => $wallet,
                    ], fn ($v) => $v !== null && $v !== '')]);

                    // Their real join date, so «📅 عضویت» and every «new customers today» figure stay
                    // true after the move instead of showing the whole shop arriving on one day.
                    if ($row['joined_at'] !== null) {
                        $user->created_at = $this->at($row['joined_at']);
                    }

                    $user->save();

                    // A balance that moved on an EXISTING customer gets a ledger row saying why —
                    // «where did this ۲۰۰٬۰۰۰ come from» deserves an answer in «📜 تاریخچه».
                    $delta = (int) $user->wallet_balance - $before;
                    if (! $isNew && $delta !== 0) {
                        DB::table('wallet_transactions')->insert([
                            'bot_user_id' => $user->id,
                            'tenant_id' => $this->tenant->id,
                            'amount' => $delta,
                            'type' => 'adjustment',
                            'balance_after' => (int) $user->wallet_balance,
                            'description' => $mine === null
                                ? 'انتقال موجودی کیف پول از '.$label
                                : 'به‌روزرسانی موجودی از پشتیبان جدید '.$label,
                            'meta' => json_encode([$this->source => ['wallet_move' => true]]),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $this->counts['wallet_adjusted']++;
                    }

                    if (isset($row['bought'])) {
                        $this->boughtSaid[(int) $user->id] = (bool) $row['bought'];
                    }

                    // Keyed by telegram id, so the count is PEOPLE — a figure the seller cannot
                    // reconcile with their user list is worse than none.
                    $this->users[$telegramId] = (int) $user->id;
                    $this->counts['users'] = count($this->users);
                });
            }
        });
    }

    /** This source's stamp on a customer — under its own key or a key it was once imported under. */
    private function stampOf(BotUser $user): ?array
    {
        foreach ([$this->source, ...$this->from->wasKnownAs()] as $key) {
            if (is_array($user->meta[$key] ?? null)) {
                return $user->meta[$key];
            }
        }

        return null;
    }

    /**
     * Second pass, because a referrer is usually imported after the person they referred.
     *
     * Resolved from the stamp left on each user rather than by re-reading the file: the map is
     * already in memory, and a referrer who was never imported simply stays unlinked instead of
     * pointing at nothing.
     */
    private function linkReferrers(): void
    {
        BotUser::where('tenant_id', $this->tenant->id)
            ->whereNull('referrer_id')
            ->chunkById(self::CHUNK, function ($users): void {
                foreach ($users as $user) {
                    $referrer = (int) ($user->meta[$this->source]['referred_by'] ?? 0);
                    $id = $referrer > 0 ? ($this->users[$referrer] ?? null) : null;

                    if ($id !== null && $id !== (int) $user->id) {
                        $user->forceFill(['referrer_id' => $id])->save();
                    }
                }
            });
    }

    /**
     * A referred customer who already bought in the old bot has already earned their referrer's reward.
     *
     * This bot pays a referrer once, on the referred customer's first `new` order, and remembers it
     * with `meta.referral_rewarded`. A migrated customer arrives without that flag — so their first
     * purchase HERE, however many they made there, paid the referrer a second time for a customer the
     * old bot had already rewarded them for. Across a shop that is a commission on every returning
     * referred customer, for nothing.
     *
     * Only customers who actually bought: one who was referred and never purchased has earned nobody
     * anything yet, and still pays out the first time they do. A source that records it (WizSky's
     * «first purchase made») is taken at its word; otherwise it is inferred from a paid service or a
     * confirmed purchase — which a free exempt service can fool, so the source's word wins.
     */
    private function settleReferrals(): void
    {
        $settled = array_keys(array_filter($this->boughtSaid + $this->bought));

        foreach (array_chunk($settled, self::CHUNK) as $ids) {
            BotUser::whereIn('id', $ids)
                ->whereNotNull('referrer_id')
                ->get()
                ->each(function (BotUser $user): void {
                    if (! ($user->meta['referral_rewarded'] ?? false)) {
                        $user->forceFill(['meta' => array_merge($user->meta ?? [], ['referral_rewarded' => true])])->save();
                    }
                });
        }
    }

    // ── the wallet ledger ───────────────────────────────────────────────────────────────────

    /**
     * Their wallet history → wallet_transactions.
     *
     * The balance itself came across with the customer; this is the story behind it, which is what an
     * operator needs the first time somebody asks «where did my ۲۰۰٬۰۰۰ go». A source whose bot keeps
     * no ledger yields nothing here and the balance still arrives.
     *
     * The running balance is REPLAYED, because neither bot records one — and it is replayed across
     * rows that were already imported too, so a second run of a longer export continues the total
     * instead of restarting it from zero and stamping new rows with a position that never existed.
     */
    private function importWallet(): void
    {
        if ($this->users === []) {
            return;
        }

        $running = [];
        $already = $this->stampedSet(WalletTransaction::where('tenant_id', $this->tenant->id), 'id');

        $this->eachChunk($this->from->walletMovements(), function (array $batch) use (&$running, $already): void {
            $rows = [];

            foreach ($batch as $row) {
                $botUserId = $this->users[(int) $row['telegram_id']] ?? null;
                if ($botUserId === null) {
                    continue;
                }

                $delta = (int) $row['amount'];
                $running[$botUserId] = ($running[$botUserId] ?? 0) + $delta;

                if (isset($already[$row['ref']])) {
                    continue;
                }

                // A source that knows the balance after each row better than a replay from zero —
                // WizSky, whose ledger misses the credits it never logged — says so, and is believed.
                $balanceAfter = isset($row['balance_after']) ? (int) $row['balance_after'] : $running[$botUserId];
                $type = in_array($row['type'] ?? null, self::WALLET_TYPES, true)
                    ? $row['type']
                    : ($delta >= 0 ? 'topup' : 'purchase');

                $rows[] = [
                    'bot_user_id' => $botUserId,
                    'tenant_id' => $this->tenant->id,
                    'amount' => $delta,
                    // Only the enum's own values are allowed here.
                    'type' => $type,
                    'balance_after' => $balanceAfter,
                    // The column is 255 wide, and MySQL in strict mode refuses the whole batch over
                    // one long admin note rather than trimming it.
                    'description' => $row['description'] !== null ? mb_substr((string) $row['description'], 0, 250) : null,
                    'meta' => json_encode([$this->source => ['id' => $row['ref']]]),
                    'created_at' => $row['at'] !== null ? $this->at($row['at']) : now(),
                    'updated_at' => now(),
                ];
            }

            if ($rows === []) {
                return;
            }

            // Straight to the query builder: these are historical rows with no model behaviour to
            // run, and twenty-five thousand Eloquent saves is a migration that looks hung. They carry
            // no tracking number for the same reason — nothing displays one for a ledger row.
            //
            // One insert for the batch, and row by row only if that fails — so one bad row costs
            // itself, not the five hundred beside it.
            if ($this->attempt(fn () => DB::table('wallet_transactions')->insert($rows), countFailure: false)) {
                $this->counts['wallet'] += count($rows);

                return;
            }
            foreach ($rows as $one) {
                if ($this->attempt(fn () => DB::table('wallet_transactions')->insert($one))) {
                    $this->counts['wallet']++;
                }
            }
        });
    }

    // ── the services ────────────────────────────────────────────────────────────────────────

    /**
     * Their services → an Order and the Account it delivered.
     *
     * Both, because `accounts.order_id` is NOT NULL and because the order is what «سوابق خرید» and
     * every revenue figure read. The account is what makes the service renewable, which is the whole
     * point of the migration.
     */
    private function importServices(): void
    {
        $existing = $this->stamped(Order::where('tenant_id', $this->tenant->id), 'service');

        $this->eachChunk($this->from->services(), function (array $batch) use ($existing): void {
            foreach ($batch as $row) {
                $botUserId = $this->users[(int) $row['telegram_id']] ?? null;
                if ($botUserId === null) {
                    continue;
                }

                // An invoice that was never paid never became a service. Importing one would put a
                // config in «سرویس‌های من» that has never existed on any panel.
                if (($row['status'] ?? null) === 'none') {
                    $this->counts['services_undelivered']++;

                    continue;
                }

                $target = $this->serverMap[$row['server']] ?? null;
                if (! isset($target['panel_id'])) {
                    // Its server was never mapped to a panel here — or the seller chose to leave it
                    // behind, which is a different sentence in the report. Counted, never guessed.
                    $this->counts[($target['skip'] ?? false) ? 'services_skipped' : 'services_unmapped']++;

                    continue;
                }

                $remark = trim((string) $row['remark']);
                if ($remark === '') {
                    $this->counts['services_noid']++;

                    continue;
                }

                // What the rest of the run learns from this service — its order for the payments, the
                // customer's purchase for the referral settlement — is kept only once its savepoint has
                // COMMITTED. Recorded inside it, a service whose account then failed left the maps
                // pointing at a rolled-back order: its payment failed its foreign key on MySQL, or on a
                // reused id attached to somebody else's order, and the sale vanished from revenue.
                $learned = null;
                $ok = $this->attempt(function () use ($row, $botUserId, $target, $remark, $existing, &$learned): void {
                    $learned = $this->importService($row, $botUserId, $target, $remark, $existing);
                });
                if ($ok && $learned !== null) {
                    $this->learn($learned);
                }
            }
        });

        // A payment is matched against every service order this source has EVER imported, not only
        // the ones in this file. The second run is the normal one, and the service a payment bought
        // may be on a server skipped this time, or gone from the newer export — without these it
        // minted a duplicate order beside the one run 1 made, and the sale counted twice.
        $this->orders += $existing;

        foreach (array_chunk(array_values(array_unique($existing)), self::CHUNK) as $ids) {
            foreach (Order::whereIn('id', $ids)->pluck('bot_user_id', 'id') as $id => $owner) {
                $this->orderOwner[(int) $id] ??= (int) $owner;
            }

            Account::where('tenant_id', $this->tenant->id)
                ->whereIn('order_id', $ids)
                ->get(['order_id', 'bot_user_id', 'external_id'])
                ->each(function (Account $account): void {
                    $this->ordersByRemark[$account->bot_user_id.'|'.$account->external_id] ??= (int) $account->order_id;
                });
        }
    }

    /**
     * One service: its order, then its account. Runs inside its own savepoint, and returns what the
     * run should remember about it once that savepoint commits — see learn().
     *
     * @return array{ref:string,order:int,user:int,remark:string,trial:bool,unplanned:bool}
     */
    private function importService(array $row, int $botUserId, array $target, string $remark, array $existing): array
    {
        $ref = (string) $row['ref'];
        $createdAt = $row['created_at'] !== null ? $this->at($row['created_at']) : now();
        $expiresAt = $row['expires_at'] !== null ? $this->at($row['expires_at']) : null;
        $isTrial = ! empty($row['trial']);

        // Which of THIS shop's plans the other bot's product became. Optional, and counted when absent:
        // a service still imports without one, it just cannot renew until the customer picks a plan for
        // it once. A test never had a plan to renew on, so it is not «unplanned».
        $planId = (int) ($this->planMap[(string) ($row['plan'] ?? '')]['plan_id'] ?? 0) ?: null;

        $order = Order::find($existing[$ref] ?? 0) ?? new Order;
        $isNewOrder = ! $order->exists;

        $order->forceFill([
            'tenant_id' => $this->tenant->id,
            'bot_user_id' => $botUserId,
            // Never cleared by a re-run: a service that has since been renewed here learned its plan
            // from that renewal, and a second import of a file with no plan map must not take it away.
            'plan_id' => $planId ?? $order->plan_id,
            'amount' => max(0, (int) $row['amount']),
            'currency' => $this->tenant->currency ?? 'IRT',
            // Imported history is not taxed at today's rate.
            'vat_percent' => $order->vat_percent ?? 0,
            // A free test stays one: no referral commission, cashback or sales figure may ever treat
            // it as a purchase. And every one is `imported` — bookkeeping for an account the shop
            // already had, which is what keeps a migrated test or a service with no payment behind it
            // out of «🎁 تحویل رایگان» on the day it was first sold in the other bot.
            'meta' => array_merge($order->meta ?? [], [$this->source => ['service' => $ref], 'imported' => true])
                + ($isTrial ? ['trial' => true] : []),
            'created_at' => $createdAt,
        ]);
        // The state is the first run's to set. An order refunded here since is not revenue again
        // because the Thursday export still lists the service.
        if ($isNewOrder) {
            $order->forceFill(['type' => 'new', 'status' => 'active']);
        }
        $order->save();

        $learned = [
            'ref' => $ref, 'order' => (int) $order->id, 'user' => $botUserId, 'remark' => $remark,
            'trial' => $isTrial, 'unplanned' => $planId === null && ! $isTrial,
        ];

        $account = Account::where('order_id', $order->id)->first();

        // The order was imported before and its account is gone — deleted here, by the seller or by
        // the purge of long-expired services. A re-run does not resurrect it.
        if ($account === null && ! $isNewOrder) {
            $this->counts['services_removed']++;

            return $learned;
        }

        $account ??= Account::where('tenant_id', $this->tenant->id)
            ->where('panel_id', $target['panel_id'])
            ->where('external_id', $remark)
            ->first()
            ?? new Account;

        // What the FILE is the authority on — what the account is called there, who owns it, and which
        // product it was sold as. Written on every run.
        $fields = [
            'tenant_id' => $this->tenant->id,
            'bot_user_id' => $botUserId,
            'order_id' => $order->id,
            // The remark IS the identity on the panel — it is what the adapter looks the account up
            // by, so an import that got this wrong would produce a service the bot can see and can
            // never touch.
            'external_id' => $remark,
            // The device limit, which is the one field no panel sync ever reads back — a 3x-ui
            // `limitIp` not imported here is «👥 کاربر اضافه» permanently unavailable. Fill-if-unknown
            // rather than overwrite: a customer who has since PAID to raise their limit must not have
            // it taken back by a re-run.
            'ip_limit' => $account->ip_limit ?? ($row['ip_limit'] !== null ? min(self::MAX_IP_LIMIT, max(1, (int) $row['ip_limit'])) : null),
            // Fill-if-empty, like the device limit: the panel is the authority once it has been read,
            // but until then a subscription link out of the file is the only way an imported service
            // can hand the customer anything at all — and on a panel this bot cannot reach (a shop
            // selling from a stock of pre-made links) it stays the only one there will ever be.
            'subscription_url' => $account->subscription_url ?: ($row['sub_url'] ?? null),
            // A test is marked on the ACCOUNT as well as the order, as the bot's own tests are: the
            // emergency lifeline and the expiry sweeps all ask the account, and would otherwise
            // treat a migrated test as a lapsed paid service.
            'meta' => array_merge($account->meta ?? [], [
                $this->source => ['service' => $ref] + ($row['extra'] ?? []),
            ] + ($planId && $this->isMetered($planId) ? ['metered_import_anchor' => true] : [])
              + ($isTrial ? ['trial' => true] : [])),
            'created_at' => $createdAt,
        ];

        // What the PANEL is the authority on. The file is a snapshot of the other bot at export time,
        // so these are only ever the STARTING values: the moment bot:sync-accounts has read the real
        // account, the panel is right and the file is history. Writing them on every run is what
        // re-zeroed the meter of every live service on the second pass — and would also hand back the
        // «حجم اضافه» a customer bought after the move and re-expire a service the seller had already
        // extended.
        //
        // Where it lives belongs here too. Until the panel has answered for the account, a re-run with
        // a corrected server map moves it — that is how a wrong first mapping is fixed; once it has, a
        // service the seller has since moved to another panel or location stays where they put it.
        // And the configs: a re-run of a file that has none (Mirza, Foxima) must not wipe the links
        // the sync wrote.
        //
        // Which matters because a re-run is the NORMAL way this is used: a rehearsal on a Tuesday, a
        // fuller export on Thursday, and a final one on the night of the switch — and now also «run it
        // again with the plan map filled in».
        if ($account->last_sync_at === null) {
            $status = $this->status($row, $expiresAt);

            $fields += [
                'panel_id' => $target['panel_id'],
                'location_id' => $target['location_id'] ?? null,
                'configs' => $row['configs'] ?? $account->configs,
                'status' => $status,
                // An account that is over with no date to say when is given one — today — for one
                // reason: the sync sweeps an expired account only while its expiry is within the last
                // month, so an undated one was never read again and a service renewed on the panel
                // after the export read «منقضی» in the bot forever. The first sync writes the real date.
                'expires_at' => $expiresAt ?? ($status === 'expired' ? now() : null),
                'data_limit_gb' => $row['volume_gb'] !== null ? min(self::MAX_GB, (float) $row['volume_gb']) : null,
                // No usage figure exists in either export, so a fresh row starts at «not known yet» —
                // and an existing one keeps what it has rather than being told it has used nothing,
                // whatever put the figure there.
                'used_traffic_bytes' => $account->exists ? $account->used_traffic_bytes : 0,
            ];

            // …and that invented «today» must not read as a service that has JUST lapsed. The emergency
            // lifeline (expired within two days) would cut a free config on the panel for every such
            // customer — for services that ran out at
            // some unknown point in the old bot. It is marked as already done — the same mark that
            // sweep leaves on any account it has handled.
            if ($expiresAt === null && $status === 'expired') {
                $fields['meta'] += ['emergency_offered' => true];
            }

            // A LIVE service with no known end date is the other bot's claim, not a fact: Mirza and
            // WizSky record no expiry at all, so every one of their services arrives like this, and
            // it reads as «active, unlimited» until the panel is asked. Most of them are exactly that
            // claim confirmed a few minutes later. Some are services no panel has — 531 on one shop,
            // «active» for good — so the claim is marked rather than trusted silently.
            // SyncPanelAccountsJob clears the mark on the first read that finds the account, and
            // reports the ones it never finds as imports the panel never held.
            if ($status === 'active' && $fields['expires_at'] === null) {
                $fields['meta']['unverified_import'] = true;
            }
        }

        $account->forceFill($fields)->save();

        $this->counts['services']++;

        return $learned;
    }

    /**
     * What the run keeps from a service whose savepoint committed.
     *
     * @param  array{ref:string,order:int,user:int,remark:string,trial:bool,unplanned:bool}  $learned
     */
    private function learn(array $learned): void
    {
        $this->orders[$learned['ref']] = $learned['order'];
        $this->ordersByRemark[$learned['user'].'|'.$learned['remark']] = $learned['order'];
        $this->orderOwner[$learned['order']] = $learned['user'];
        if (! $learned['trial']) {
            $this->bought[$learned['user']] = true;
        }
        if ($learned['unplanned']) {
            $this->counts['services_unplanned']++;
        }
    }

    /**
     * A unix time as a moment in the APP's time zone.
     *
     * `Carbon::createFromTimestamp()` answers in UTC, and Eloquent stores a date's wall-clock text
     * without converting it — so a UTC Carbon written to a column read back as Asia/Tehran landed
     * three and a half hours early. Every imported expiry was that much early: the sync's auto-expire
     * switched a migrated service to «منقضی» hours before the panel did, and every join date and
     * purchase date was off by the same amount.
     */
    private function at(int $timestamp): Carbon
    {
        return Carbon::createFromTimestamp($timestamp)->setTimezone(config('app.timezone'));
    }

    private function isMetered(int $planId): bool
    {
        return $this->metered[$planId] ??= Plan::whereKey($planId)->value('billing') === 'metered';
    }

    // ── the money ───────────────────────────────────────────────────────────────────────────

    /**
     * Their payments, and an order for the ones that were not a service purchase.
     *
     * A wallet top-up and a renewal are money the shop took and may have no service row, so without
     * an order of their own they would vanish from every revenue figure the new bot shows. A payment
     * that names the service it bought attaches to THAT order instead of a duplicate beside it.
     *
     * Only a PURCHASE attaches. The service's order already carries what the purchase paid; folding a
     * renewal or an extra-volume payment into it as well dropped that money from revenue altogether —
     * so those keep an order of their own whatever service they name.
     */
    private function importPayments(): void
    {
        $existing = $this->stamped(Payment::where('tenant_id', $this->tenant->id), 'payment', 'payload');
        // The orders this pass MINTS are stamped too, and looked up here. Without it a re-import
        // deduped the payments correctly and created a second order behind each one — the shop's
        // revenue doubling on a run that reported nothing new.
        $minted = $this->stamped(Order::where('tenant_id', $this->tenant->id), 'payment');

        $this->eachChunk($this->from->payments(), function (array $batch) use ($existing, $minted): void {
            foreach ($batch as $row) {
                $botUserId = $this->users[(int) $row['telegram_id']] ?? null;
                if ($botUserId === null) {
                    continue;
                }

                // A confirmed purchase is evidence the customer bought — kept only if it committed.
                if ($this->attempt(fn () => $this->importPayment($row, $botUserId, $existing, $minted))
                    && ($row['status'] ?? '') === 'confirmed' && ($row['kind'] ?? '') === 'new') {
                    $this->bought[$botUserId] = true;
                }
            }
        });
    }

    /** One payment. Runs inside its own savepoint. */
    private function importPayment(array $row, int $botUserId, array $existing, array $minted): void
    {
        $ref = (string) $row['ref'];
        $amount = max(0, (int) $row['amount']);
        $paidAt = $row['at'] !== null ? $this->at($row['at']) : now();
        $status = (string) $row['status'];
        $serviceRef = (string) ($row['kind'] ?? '') === 'new' ? $row['service_ref'] : null;

        // By the service's own ref first — but only if that service is THIS customer's. A Mirza
        // payment names its service by remark, and a remark that happens to equal another customer's
        // invoice ref would otherwise hang one customer's money on somebody else's order.
        $byRef = $serviceRef !== null ? ($this->orders[$serviceRef] ?? null) : null;
        if ($byRef !== null && ($this->orderOwner[$byRef] ?? null) !== $botUserId) {
            $byRef = null;
        }
        $serviceOrder = $byRef ?? ($serviceRef !== null ? ($this->ordersByRemark[$botUserId.'|'.$serviceRef] ?? null) : null);
        $orderId = $serviceOrder ?? $minted[$ref] ?? null;

        if ($orderId === null) {
            // Its own order, so the money is visible.
            //
            // `active`, never `paid` — and the difference is not cosmetic. `paid` means «the money
            // arrived and the service has not been built yet», which is precisely what
            // bot:recover-orders hunts for: it swept these historical rows, dispatched them to
            // provisioning and alerted the seller «⚠️ خطا در ساخت سرویس» for a purchase somebody made
            // in another bot two years ago. A migration must never push an order toward creating
            // anything on a panel, and `active` is the terminal state that says so. Both count
            // identically as revenue (Order::PAID_STATES).
            //
            // Anything not confirmed becomes `canceled` rather than `pending` for the same class of
            // reason: a `pending` order is a live invoice to the rest of the bot, and bot:purge
            // deletes those after three days — quietly destroying the payment history the seller
            // migrated in order to keep.
            $order = Order::create([
                'tenant_id' => $this->tenant->id,
                'bot_user_id' => $botUserId,
                'type' => in_array($row['kind'] ?? null, ['new', 'renew', 'topup'], true) ? $row['kind'] : 'topup',
                'status' => $status === 'confirmed' ? 'active' : 'canceled',
                'amount' => $amount,
                'currency' => $this->tenant->currency ?? 'IRT',
                'vat_percent' => 0,
                'meta' => [$this->source => ['payment' => $ref] + ($row['extra'] ?? []), 'imported' => true]
                    + (! empty($row['wallet_load']) ? ['wallet_topup' => true] : []),
                'created_at' => $paidAt,
            ]);
            $orderId = (int) $order->id;
            $this->counts['payment_orders']++;
        } elseif ($serviceOrder === null) {
            $this->reread($orderId, $row, $status);
        }

        $payment = Payment::find($existing[$ref] ?? 0) ?? new Payment;
        $payment->forceFill([
            'order_id' => $orderId,
            'tenant_id' => $this->tenant->id,
            'rail' => (string) $row['rail'],
            'amount' => $amount,
            'currency' => $this->tenant->currency ?? 'IRT',
            'status' => $status,
            'confirmed_at' => $status === 'confirmed' ? $paidAt : null,
            'payload' => array_merge($payment->payload ?? [], [
                $this->source => ['payment' => $ref] + ($row['extra'] ?? []),
            ]),
            'created_at' => $paidAt,
        ])->save();

        // A payment an earlier run could not place minted an order of its own. It has now found the
        // service it bought, so that stand-in goes — left behind it is a second active order for the
        // same money, and the sale counts twice.
        $standIn = $minted[$ref] ?? null;
        if ($serviceOrder !== null && $standIn !== null && $standIn !== $serviceOrder
            && ! Payment::where('order_id', $standIn)->exists()) {
            Order::whereKey($standIn)->where('tenant_id', $this->tenant->id)->delete();
        }

        $this->counts['payments']++;
    }

    /**
     * A payment's own order from an earlier run, brought up to what this run reads it as.
     *
     * What the payment WAS — a purchase, a renewal, a wallet charge — is the source's reading, and
     * the reading improves: an older release took every Mirzabot renewal for a wallet top-up and every
     * admin clawback for money received. Left as the first run wrote it, the re-run after the fix
     * updated the payment and kept the old order, so the renewal stayed out of sales as a top-up and
     * the clawback stayed an active order. The same holds for an export taken while a transfer was
     * still `waiting` and the next one, where it is `paid`: the money arrived, and its order said
     * canceled for good.
     *
     * Only the classification moves. The stamp stays the one the order was found by — a legacy key
     * is not joined by a second — and the status follows only between the two values the import
     * itself writes: an order the seller has since refunded or otherwise handled here is theirs, and
     * is not revived by a file.
     */
    private function reread(int $orderId, array $row, string $status): void
    {
        $order = Order::where('tenant_id', $this->tenant->id)->find($orderId);
        if ($order === null) {
            return;
        }

        $meta = $order->meta ?? [];
        unset($meta['wallet_topup']);

        $order->forceFill([
            'type' => in_array($row['kind'] ?? null, ['new', 'renew', 'topup'], true) ? $row['kind'] : 'topup',
            'meta' => $meta + (! empty($row['wallet_load']) ? ['wallet_topup' => true] : []),
        ]);
        if (in_array($order->status, ['active', 'canceled'], true)) {
            $order->status = $status === 'confirmed' ? 'active' : 'canceled';
        }
        $order->save();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────

    /**
     * What state an imported service is in — the source's own word, or its expiry.
     *
     * A source may name any state `accounts.status` has, because some bots know things no expiry
     * date can express: Foxima writes `end_of_volume` on an account that is up against its quota
     * with weeks of time left, and `end_of_time` on one whose clock ran out. Both are live rows on
     * the panel, and both would read as «active» if only the date were consulted.
     *
     * @param  array{status?:?string}  $row
     */
    private function status(array $row, ?Carbon $expiresAt): string
    {
        $said = (string) ($row['status'] ?? '');
        if (in_array($said, ['disabled', 'expired', 'limited'], true)) {
            return $said;
        }

        // No expiry known (Mirza records none) means «not known to be over» — the next panel sync
        // fills the date in and the status follows. Calling it expired on no evidence would hide a
        // live service from the customer who owns it.
        return $expiresAt !== null && $expiresAt->isPast() ? 'expired' : 'active';
    }

    /**
     * Run one row's writes in a savepoint of their own.
     *
     * One bad row — a value MySQL's strict mode refuses, a date past 2038, a remark somebody else's
     * unique index already holds — used to throw out of the chunk, abort the job, and leave the shop
     * half-migrated with the file already deleted: customers in, services partial, payments never
     * reached, and the same row waiting to fail the next attempt. Now it costs itself: rolled back,
     * counted, reported with its reason, and the other twenty thousand go in.
     */
    private function attempt(callable $write, bool $countFailure = true): bool
    {
        try {
            DB::transaction($write);

            return true;
        } catch (\Throwable $e) {
            if ($countFailure) {
                $this->counts['rows_failed']++;
                $this->firstError ??= mb_substr($e->getMessage(), 0, 200);
                report($e);
            }

            return false;
        }
    }

    /**
     * Existing rows keyed by the source id stamped on them — the whole of the idempotency.
     *
     * Read once into memory rather than queried per row: a JSON-path lookup for every one of
     * seventeen thousand payments is seventeen thousand queries, on a migration where the seller is
     * watching a progress message.
     *
     * @return array<string,int> source ref => local id
     */
    private function stamped($query, string $key, string $column = 'meta'): array
    {
        $map = [];
        // A row imported before this bot could tell the source apart from the one it was forked
        // from carries the OLDER key, and a lookup that only asks for the new one does not find it —
        // so the «second run» that is the normal way a migration is used would mint a duplicate of
        // every customer, order and payment instead of updating them. See MigrationSource::wasKnownAs.
        $keys = [$this->source, ...$this->from->wasKnownAs()];

        $query->select('id', $column)->chunkById(1000, function ($rows) use (&$map, $key, $column, $keys): void {
            foreach ($rows as $row) {
                foreach ($keys as $source) {
                    $ref = (string) ($row->{$column}[$source][$key] ?? '');
                    if ($ref !== '') {
                        // First writer wins: the current key's own stamp is asked for first, so a
                        // row that carries both resolves to it rather than to the legacy one.
                        $map[$ref] ??= (int) $row->id;
                    }
                }
            }
        });

        return $map;
    }

    /**
     * The source ids already imported, as a set — for rows that are never updated, only skipped.
     *
     * @return array<string,true>
     */
    private function stampedSet($query, string $key, string $column = 'meta'): array
    {
        return array_map(fn () => true, $this->stamped($query, $key, $column));
    }

    /** Feed a generator through a callback in transactional batches. */
    private function eachChunk(iterable $rows, callable $handle): void
    {
        $batch = [];

        foreach ($rows as $row) {
            $batch[] = $row;

            if (count($batch) >= self::CHUNK) {
                DB::transaction(fn () => $handle($batch));
                $batch = [];
            }
        }

        if ($batch !== []) {
            DB::transaction(fn () => $handle($batch));
        }
    }
}
