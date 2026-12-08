<?php

namespace App\Services\Migration;

use App\Support\JsonDump;
use Generator;

/**
 * WizSky — one JSON document: `user_profiles`, `user_services`, `transactions`, `plans`, `panels`.
 *
 * The only source here that is not a mysqldump, and the only one whose backup KEEPS its panels: the
 * `panels` block survives with names and addresses, so the mapping screen can say «Location Germany
 * 🇩🇪» where WizWiz can only say «سرور ۳», and a panel of the seller's own on the same host is
 * mapped before they are asked (see `hosts` in summary()). A service can still sit on a panel the
 * shop has since deleted from WizSky — 638 of 2 406 in the backup this was built against — and those
 * keep their number plus the host their subscription links point at, which is usually enough for the
 * seller to recognise the machine.
 *
 * ── A service records no expiry and no size of its own ──────────────────────────────────────
 *
 * `user_services` has a purchase DATE and a plan id, nothing else about time or traffic; the panel
 * is WizSky's source of truth and it never copies the numbers back. So, as with Mirza, the expiry
 * arrives null and `bot:sync-accounts` reads the real one off the panel. `purchase_date + plan.days`
 * would be a confident wrong date on every service renewed or topped up since.
 *
 * Tests are the exception and are dated: a test is issued once, for a day, and never renewed, so its
 * `initial_specs` ARE its whole life. Left undated, six hundred long-dead tests would arrive as live
 * services in «سرویس‌های من» until the sync reached them.
 *
 * The volume comes from the plan, or from `initial_specs` for the tests and custom builds that have
 * no plan. A plan the shop has since deleted leaves the service with no known volume, which is the
 * panel's to fill in — not the plan's NAME to be parsed for a number.
 *
 * `connections` is not a device limit. «۶۰ گیگ بدون محدودیت کاربر» is stored with `connections: 1`,
 * the same 1 every single-user plan has, so 1 carries no information and is not imported; above 1 it
 * is what the plan sold («دو کاربر») and becomes `ip_limit`.
 *
 * ── One `transactions` table is both the payments and the wallet ────────────────────────────
 *
 * Every event lands in `transactions` with a type, and `status` means different things in different
 * eras of the bot. Read against the data, and cross-checked against the services each one produced:
 *
 *  - The status column was unused before the receipt flow was rewritten (≈ May 2026): a wallet
 *    purchase, an admin credit and an old-style «خرید پلن «X» با فیش» all say `pending` though they
 *    happened. 29% of those old receipt purchases still have a live service behind them — against 3%
 *    of the receipts that were never approved — so `pending` there means done.
 *  - The new receipt flow writes «در انتظار تایید فیش …» with an `authority` when a receipt is sent,
 *    and turns the same row `completed` on approval — rewriting the text to «خرید موفق …» for a
 *    purchase, leaving it as it was for a renewal or an upgrade. One still `pending` with that text
 *    was never approved: `expired`, not revenue.
 *  - Free rows (`is_exempt`, amount 0 — tests, «خرید رایگان (معاف)») are not money and are not
 *    imported as payments at all.
 *
 * Which rows move the wallet was worked out the same way and checked by replaying them against every
 * customer's balance: exact for 3 528 of 4 366, and short by a sign-up bonus WizSky never logs (۵٬۰۰۰
 * تومان) for 818 more. That is why the running balance is computed BACKWARDS from the balance on the
 * profile rather than forwards from zero — see walletMovements().
 *
 * A purchase row does not name the service it bought, so it is matched to one: exactly, by the
 * username a custom build asked for, or else same customer, same day (±1), same plan. A matched
 * payment attaches to that service's order instead of minting a second order beside it, which would
 * count one sale twice in every revenue figure. Renewals and upgrades are deliberately NOT attached:
 * the service's order carries the purchase price, and folding a renewal into it would drop the
 * renewal from revenue — so each keeps an order of its own.
 */
class WizSkySource extends MigrationSource
{
    /** One day, for the ±1 day a purchase row may sit from its service's `purchase_date`. */
    private const DAY = 86400;

    /** @var array<string,array{name:?string,volume_gb:?float,days:?int,price:?int,connections:?int}>|null */
    private ?array $plans = null;

    /** @var list<array<string,mixed>>|null */
    private ?array $services = null;

    /** @var list<array<string,mixed>>|null */
    private ?array $transactions = null;

    /** @var array<string,string>|null payment ref => the service ref it bought */
    private ?array $purchaseLinks = null;

    /** @var array<string,int> service ref => what its matched purchase paid */
    private array $paidFor = [];

    public static function label(): string
    {
        return 'ویزاسکای';
    }

    public function matches(): bool
    {
        // Only ever a JSON document, and one with WizSky's two defining blocks — `user_profiles` and
        // `user_services`, both keyed by Telegram id. A stray JSON with a `users` list is somebody else's.
        return $this->dump instanceof JsonDump
            && $this->dump->hasSection('user_profiles')
            && $this->dump->hasSection('user_services');
    }

    public function summary(): array
    {
        $plans = $this->plans();
        $panels = $this->panels();

        $servers = [];
        $products = [];
        $hosts = [];
        $prices = [];
        $services = 0;

        foreach ($this->serviceRows() as $row) {
            $services++;

            $server = $this->text($row['panel_id'] ?? null);
            if ($server !== null) {
                $servers[$server] ??= ['label' => '', 'services' => 0];
                $servers[$server]['services']++;

                $host = $this->host($this->subUrl($row['sub_url'] ?? null));
                if ($host !== null) {
                    $hosts[$server][$host] = ($hosts[$server][$host] ?? 0) + 1;
                }
            }

            // A test has no plan to renew on, and a custom build has no plan id at all — neither is a
            // product the seller could map to one of theirs.
            $plan = $this->text($row['plan_id'] ?? null);
            if ($plan === null || ! empty($row['is_test'])) {
                continue;
            }
            $known = $plans[$plan] ?? null;
            $products[$plan] ??= [
                // A plan deleted from WizSky since is still named on the services that were sold as it.
                'label' => (string) ($known['name'] ?? $this->text($row['plan_name'] ?? null) ?? ('پلن '.$plan)),
                'services' => 0,
                'volume_gb' => $known['volume_gb'] ?? null,
                'days' => $known['days'] ?? null,
                'price' => $known['price'] ?? null,
            ];
            $products[$plan]['services']++;

            if ($known === null && ($price = (int) ($row['price_at_purchase'] ?? 0)) > 0) {
                $prices[$plan][$price] = ($prices[$plan][$price] ?? 0) + 1;
            }
        }

        // A plan nothing remembers still has the price it was sold at on its services — the most
        // common one, which is a fair «قیمت در ربات قبلی» for the seller choosing its twin here.
        foreach ($prices as $plan => $seen) {
            arsort($seen);
            $products[$plan]['price'] = (int) array_key_first($seen);
        }

        foreach ($servers as $id => $server) {
            $seen = $hosts[$id] ?? [];
            arsort($seen);
            $panel = $panels[$id] ?? null;
            $topHost = array_key_first($seen);

            $servers[$id]['label'] = $panel !== null
                ? (string) ($panel['name'] ?? ('سرور '.$id))
                // Gone from WizSky's own list, so the only names left are its number and where its
                // links point — which is what the seller will recognise.
                : 'سرور '.$id.' (حذف‌شده)'.($topHost !== null ? ' · '.$topHost : '');

            // Every host this server is known by — its panel address and the subscription hosts its
            // links use — for the screen to find a panel of the seller's own on the same machine.
            $servers[$id]['hosts'] = array_values(array_unique(array_filter([
                $panel['host'] ?? null,
                ...array_keys($seen),
            ])));
        }

        uasort($servers, fn ($a, $b) => $b['services'] <=> $a['services']);
        uasort($products, fn ($a, $b) => $b['services'] <=> $a['services']);

        $wallet = 0;
        foreach ($this->walletMovements() as $_) {
            $wallet++;
        }
        $payments = 0;
        foreach ($this->payments() as $_) {
            $payments++;
        }
        $customers = 0;
        foreach ($this->customers() as $_) {
            $customers++;
        }

        return [
            'counts' => [
                'customers' => $customers,
                'wallet' => $wallet,
                'services' => $services,
                'payments' => $payments,
            ],
            'servers' => $servers,
            'plans' => $products,
        ];
    }

    public function customers(): Generator
    {
        $trials = $this->trialsByUser();
        $agents = $this->resellers();
        $seen = [];

        foreach ($this->dump->rows('user_profiles') as $row) {
            $telegramId = (int) ($row['telegram_id'] ?? 0);
            if ($telegramId > 0 && isset($seen[$telegramId])) {
                continue;
            }
            $seen[$telegramId] = true;

            $referrer = (int) ($row['referrer_id'] ?? 0);
            $banUntil = $this->moment($row['ban_expiry_timestamp'] ?? null);
            $uses = max(0, (int) ($row['test_account_uses'] ?? 0));

            yield [
                'ref' => (string) $telegramId,
                'telegram_id' => $telegramId,
                // WizSky keeps no name or handle on the profile; the bot learns both the first time
                // the customer writes to it.
                'name' => null,
                'username' => null,
                'phone' => $this->text($row['phone_number'] ?? null),
                'wallet' => max(0, (int) ($row['balance'] ?? 0)),
                'joined_at' => $this->moment($row['created_at'] ?? null),
                'referred_by' => $referrer > 0 && $referrer !== $telegramId ? $referrer : null,
                'is_agent' => isset($agents[$telegramId])
                    || in_array(strtolower((string) ($row['reseller_status'] ?? '')), ['approved', 'active', 'accepted'], true),
                // A ban that has already run out is not one.
                'banned' => ! empty($row['is_banned']) && ($banUntil === null || $banUntil > time()),
                'trials' => $this->trialLog($trials[$telegramId] ?? [], $uses),
            ] + (array_key_exists('referral_first_purchase_completed', $row)
                // WizSky's own record of whether this customer has made their first purchase — the
                // exact question the referral settlement asks, and truer than inferring it from a
                // service (a free «معاف» purchase leaves one behind too).
                ? ['bought' => (bool) $row['referral_first_purchase_completed']]
                : []);
        }

        // Somebody with a service or a transaction and no profile. Not seen in a real backup, but a
        // service whose owner is not imported is skipped without a word — so they are created bare
        // rather than lost along with everything they bought.
        foreach ([...$this->serviceRows(), ...$this->dump->rows('transactions')] as $row) {
            $telegramId = (int) ($row['user_telegram_id'] ?? 0);
            if ($telegramId <= 0 || isset($seen[$telegramId])) {
                continue;
            }
            $seen[$telegramId] = true;

            yield [
                'ref' => (string) $telegramId,
                'telegram_id' => $telegramId,
                'name' => null,
                'username' => null,
                'phone' => null,
                'wallet' => 0,
                'joined_at' => null,
                'referred_by' => null,
                'is_agent' => false,
                'banned' => false,
                'trials' => $this->trialLog($trials[$telegramId] ?? [], 0),
            ];
        }
    }

    /**
     * The wallet ledger — the transactions that moved a balance — with each row's balance after it.
     *
     * The balance after is anchored at the END, on the balance the profile holds, and walked back:
     * WizSky leaves some credits unlogged (a sign-up bonus, an admin's direct edit), and replaying
     * forwards from zero would put a wrong figure on every row. Anchored at the end, the recent rows —
     * the ones anybody actually asks about — are exact, and the gap sits before the oldest.
     */
    public function walletMovements(): Generator
    {
        $balances = [];
        foreach ($this->dump->rows('user_profiles') as $row) {
            $balances[(int) ($row['telegram_id'] ?? 0)] ??= max(0, (int) ($row['balance'] ?? 0));
        }

        $moves = [];
        foreach ($this->transactions() as $row) {
            $move = $this->walletMove($row);
            if ($move !== null) {
                $moves[] = $move;
            }
        }

        // What each customer's later rows add up to, walked newest first.
        $later = [];
        for ($i = count($moves) - 1; $i >= 0; $i--) {
            $user = $moves[$i]['telegram_id'];
            // Never below zero: WizSky has no debt, so a negative figure only means an unlogged
            // debit sits between here and the end — and «۰» is the nearest true statement.
            $moves[$i]['balance_after'] = max(0, ($balances[$user] ?? 0) - ($later[$user] ?? 0));
            $later[$user] = ($later[$user] ?? 0) + $moves[$i]['amount'];
        }

        yield from $moves;
    }

    /**
     * The services, each carrying what was actually PAID for it — not its list price.
     *
     * WizSky's money record is `transactions`, and every sale there becomes an order: attached to the
     * service it bought when purchaseLinks() can pair them, its own order when it cannot. So a
     * service's order carries its matched payment's amount, and one with no match carries none —
     * otherwise every pairing that failed would count the same sale twice, once as the service and
     * once as the payment's own order. Checked on the real backup: list prices put the imported sales
     * ~۷۰ میلیون above the ledger; this makes them the ledger's figure exactly. The list price is kept
     * in meta.
     */
    public function services(): Generator
    {
        $plans = $this->plans();
        $this->purchaseLinks();

        foreach ($this->serviceRows() as $row) {
            $isTest = ! empty($row['is_test']);
            $planKey = $this->text($row['plan_id'] ?? null);
            $plan = $planKey !== null ? ($plans[$planKey] ?? null) : null;
            $specs = is_array($row['initial_specs'] ?? null) ? $row['initial_specs'] : [];

            $createdAt = $this->moment($row['purchase_date'] ?? null);
            $connections = (int) ($plan['connections'] ?? $specs['connections'] ?? 0);
            $expiresAt = $isTest ? $this->testExpiry($createdAt, $specs) : null;

            yield [
                'ref' => (string) ($row['id'] ?? ''),
                'telegram_id' => (int) ($row['user_telegram_id'] ?? 0),
                'server' => (string) ($this->text($row['panel_id'] ?? null) ?? ''),
                'plan' => $isTest ? null : $planKey,
                // The account's username ON the panel — the column is called `openvpn_username` for
                // history's sake and holds the Marzban/PasarGuard username for every panel type.
                'remark' => (string) ($row['openvpn_username'] ?? ''),
                'volume_gb' => $plan['volume_gb'] ?? $this->specVolume($specs),
                'ip_limit' => $connections > 1 ? $connections : null,
                'expires_at' => $expiresAt,
                'created_at' => $createdAt,
                'amount' => $this->paidFor[(string) ($row['id'] ?? '')] ?? 0,
                'configs' => null,
                'sub_url' => $this->subUrl($row['sub_url'] ?? null),
                // Switched off, expired or out of traffic on the panel, as far as WizSky last saw.
                // Which of the three is the sync's to say; «expired» is the one a customer can renew
                // out of, and the nearest to most of them.
                'status' => match (true) {
                    // A test that has already run out is not a service the customer has: a day-long
                    // test from months ago would sit in «سرویس‌های من» as clutter, and the trial
                    // cleanup would then «ask how the test went» about it. The trial itself still
                    // counts — it arrives with the customer (see customers()).
                    $isTest && $expiresAt !== null && $expiresAt < time() => 'none',
                    ($row['is_active_in_panel'] ?? true) === false => 'expired',
                    // `panel_status` is the panel's own word as WizSky last read it, and it used to be
                    // kept in meta and nothing else — so a service WizSky had seen expired, drained or
                    // switched off still arrived «active» with no end date, which reads as unlimited.
                    default => self::panelState($this->text($row['panel_status'] ?? null)),
                },
                'trial' => $isTest,
                'extra' => array_filter([
                    'plan' => $planKey,
                    'plan_name' => $this->text($row['plan_name'] ?? null),
                    'price' => max(0, (int) ($row['price_at_purchase'] ?? 0)) ?: null,
                    'panel_status' => $this->text($row['panel_status'] ?? null),
                    'test' => $isTest ?: null,
                    'admin_created' => ! empty($row['is_admin_created']) ?: null,
                ], fn ($v) => $v !== null),
            ];
        }
    }

    public function payments(): Generator
    {
        $links = $this->purchaseLinks();

        foreach ($this->transactions() as $row) {
            $payment = $this->payment($row);
            if ($payment === null) {
                continue;
            }

            $payment['service_ref'] = $links[$payment['ref']] ?? $payment['service_ref'];

            yield $payment;
        }
    }

    // ── reading one transaction ─────────────────────────────────────────────────────────────

    /**
     * A transaction as a wallet movement, or null when it did not touch the balance.
     *
     * @return array{ref:string,telegram_id:int,amount:int,description:?string,at:?int,type:string}|null
     */
    private function walletMove(array $row): ?array
    {
        $type = (string) ($row['transaction_type'] ?? '');
        $description = (string) ($row['description'] ?? '');
        $amount = max(0, (int) ($row['amount'] ?? 0));

        // Declined, free, or a receipt nobody approved: nothing moved.
        if ($amount === 0 || ($row['status'] ?? '') === 'failed' || $this->awaitingReceipt($row)) {
            return null;
        }

        [$delta, $kind] = match (true) {
            // An approved card receipt carries an `authority` (c_…); without one it is the admin
            // crediting the wallet by hand, or a lottery prize — money in the wallet, not money taken.
            $type === 'credit' => [$amount, $this->text($row['authority'] ?? null) !== null ? 'topup' : 'adjustment'],
            in_array($type, ['referral_commission', 'referral_reward'], true) => [$amount, 'commission'],
            $type === 'manual_crypto' => str_contains($description, 'flow=w') ? [$amount, 'topup'] : [0, ''],
            $type === 'purchase_wallet', $type === 'digital_purchase_wallet', $type === 'reseller_package_renew' => [-$amount, 'purchase'],
            $type === 'renewal', $type === 'reseller_package_purchase' => str_contains($description, 'کیف پول') ? [-$amount, 'purchase'] : [0, ''],
            // An upgrade paid by receipt is «در انتظار …» (ruled out above) until approved and then
            // `completed` with an authority; one with neither was taken from the wallet.
            $type === 'extension' => $this->text($row['authority'] ?? null) === null ? [-$amount, 'purchase'] : [0, ''],
            default => [0, ''],
        };

        if ($delta === 0) {
            return null;
        }

        return [
            'ref' => (string) ($row['id'] ?? ''),
            'telegram_id' => (int) ($row['user_telegram_id'] ?? 0),
            'amount' => $delta,
            'description' => $this->text($description),
            'at' => $this->moment($row['created_at'] ?? null),
            'type' => $kind,
        ];
    }

    /**
     * A transaction as a payment, or null when no money changed hands.
     *
     * `service_ref` is only set here for the rows that NAME their service (a receipt renewal or
     * upgrade); purchases are matched separately, in purchaseLinks().
     */
    private function payment(array $row): ?array
    {
        $type = (string) ($row['transaction_type'] ?? '');
        $description = (string) ($row['description'] ?? '');
        $state = (string) ($row['status'] ?? '');
        $amount = max(0, (int) ($row['amount'] ?? 0));
        $authority = $this->text($row['authority'] ?? null);
        $data = is_array($row['gift_code_data'] ?? null) ? $row['gift_code_data'] : [];
        $viaWallet = str_contains($description, 'کیف پول');

        // Free is not money: tests, exempt purchases, a zero-cost renewal.
        if ($amount === 0) {
            return null;
        }

        $spec = match ($type) {
            'purchase', 'reseller_plan_purchase', 'reseller_ready_plan_purchase' => ['card', 'new', false],
            'purchase_wallet', 'digital_purchase_wallet' => ['wallet', 'new', false],
            'digital_purchase_receipt' => ['card', 'new', false],
            'renewal' => [$viaWallet ? 'wallet' : 'card', 'renew', false],
            'extension' => [$authority !== null ? 'card' : 'wallet', 'topup', false],
            'reseller_package_purchase' => [$viaWallet ? 'wallet' : 'card', 'new', false],
            'reseller_package_renew' => ['wallet', 'renew', false],
            'reseller_package_receipt' => ['card', 'new', false],
            // Only a receipt-approved credit is money the shop took; an admin's own credit and a
            // lottery prize are the shop giving, and live in the wallet ledger alone.
            'credit' => $authority !== null ? ['card', 'topup', true] : null,
            'manual_crypto' => ['crypto', str_contains($description, 'flow=w') ? 'topup' : 'new', str_contains($description, 'flow=w')],
            default => null,   // referral rewards, tests — not payments
        };
        if ($spec === null) {
            return null;
        }
        [$rail, $kind, $walletLoad] = $spec;

        $status = match (true) {
            $state === 'failed' => 'failed',
            // Sent, and never approved before the export.
            $this->awaitingReceipt($row) => 'expired',
            // `completed` in the new flow; `pending` everywhere the status column was not yet used —
            // see the class docblock.
            default => 'confirmed',
        };

        // A receipt renewal or upgrade names the service it was for.
        $named = (int) ($data['service_id'] ?? $data['upgrade_info']['service_id'] ?? 0);

        return [
            'ref' => (string) ($row['id'] ?? ''),
            'telegram_id' => (int) ($row['user_telegram_id'] ?? 0),
            // Not attached: see the class docblock. Kept in `extra` so nothing is lost.
            'service_ref' => null,
            'amount' => $amount,
            'at' => $this->moment($row['created_at'] ?? null),
            'status' => $status,
            'rail' => $rail,
            'kind' => $kind,
            'wallet_load' => $walletLoad,
            'extra' => array_filter([
                'type' => $type ?: null,
                'state' => $state ?: null,
                'authority' => $authority,
                'description' => $this->text($description),
                'service' => $named > 0 ? (string) $named : null,
                'plan' => isset($data['plan_id']) ? (string) $data['plan_id'] : null,
            ], fn ($v) => $v !== null),
        ];
    }

    /**
     * A receipt sent and not approved when the backup was taken: «در انتظار تایید فیش …», still pending.
     *
     * Both halves, because WizSky rewrites the description on approval only for a PURCHASE («خرید
     * موفق …»). An approved receipt renewal or upgrade keeps «در انتظار تایید فیش تمدید سرویس» and
     * turns `completed` — 48 of them in the real backup, every one a renewal the shop was paid for.
     */
    private function awaitingReceipt(array $row): bool
    {
        return ($row['status'] ?? '') !== 'completed'
            && str_starts_with(trim((string) ($row['description'] ?? '')), 'در انتظار');
    }

    // ── matching purchases to services ──────────────────────────────────────────────────────

    /**
     * payment ref => service ref, for each confirmed purchase that produced a service still in the file.
     *
     * One-to-one, and in passes from the surest evidence to the weakest, so a weak guess can never
     * take a service a sure match needed:
     *
     *  1. the username a custom build asked for — that IS the service;
     *  2. same plan, same day (±1 — the purchase row is UTC, the service's date is not);
     *  3. same plan, any day, nearest first — a renewal onto another plan moves `purchase_date` and
     *     `plan_id` with it, so the original purchase can sit weeks earlier;
     *  4. same price, bought no later than the service, nearest first.
     *
     * Whatever is still unpaired afterwards is honest: a payment for a service since deleted mints its
     * own order (that money was taken), and a service with no payment carries no amount — see
     * services().
     *
     * @return array<string,string>
     */
    private function purchaseLinks(): array
    {
        if ($this->purchaseLinks !== null) {
            return $this->purchaseLinks;
        }

        $services = [];
        foreach ($this->serviceRows() as $service) {
            if (! empty($service['is_test'])) {
                continue;
            }
            $services[(int) ($service['user_telegram_id'] ?? 0)][] = [
                'ref' => (string) ($service['id'] ?? ''),
                'day' => $this->moment($service['purchase_date'] ?? null),
                'plan' => $this->text($service['plan_id'] ?? null),
                'name' => $this->text($service['plan_name'] ?? null),
                'remark' => $this->text($service['openvpn_username'] ?? null),
                'price' => max(0, (int) ($service['price_at_purchase'] ?? 0)),
            ];
        }

        $purchases = [];
        foreach ($this->transactions() as $row) {
            $payment = $this->payment($row);
            if ($payment === null || $payment['kind'] !== 'new' || $payment['status'] !== 'confirmed') {
                continue;
            }

            $data = is_array($row['gift_code_data'] ?? null) ? $row['gift_code_data'] : [];
            $plan = $data['plan_id'] ?? $data['purchase_plan_id'] ?? null;
            $purchases[] = [
                'ref' => $payment['ref'],
                'user' => $payment['telegram_id'],
                'custom' => $this->text($data['custom_plan']['username'] ?? $data['custom_username'] ?? null),
                'plan' => $plan !== null ? (string) $plan : null,
                'name' => $this->boughtName((string) ($row['description'] ?? '')),
                'amount' => $payment['amount'],
                // The day it was paid, on the same midnight-based scale as `purchase_date`.
                'day' => $payment['at'] !== null ? strtotime(date('Y-m-d', $payment['at'])) : null,
            ];
        }

        $samePlan = fn (array $p, array $s) => ($p['plan'] !== null && $p['plan'] === $s['plan'])
            || ($p['name'] !== null && ($p['name'] === $s['name'] || $p['name'] === $s['remark']));
        $gap = fn (array $p, array $s) => ($p['day'] === null || $s['day'] === null) ? PHP_INT_MAX : abs($s['day'] - $p['day']);

        $passes = [
            fn (array $p, array $s) => $p['custom'] !== null && $p['custom'] === $s['remark'],
            fn (array $p, array $s) => $samePlan($p, $s) && $gap($p, $s) <= self::DAY,
            fn (array $p, array $s) => $samePlan($p, $s),
            fn (array $p, array $s) => $p['amount'] === $s['price'] && $p['day'] !== null && $s['day'] !== null
                && $p['day'] <= $s['day'] + self::DAY,
        ];

        $claimed = [];
        $links = [];

        foreach ($passes as $fits) {
            foreach ($purchases as $purchase) {
                if (isset($links[$purchase['ref']])) {
                    continue;
                }

                $best = null;
                foreach ($services[$purchase['user']] ?? [] as $service) {
                    if (isset($claimed[$service['ref']]) || ! $fits($purchase, $service)) {
                        continue;
                    }
                    if ($best === null || $gap($purchase, $service) < $gap($purchase, $best)) {
                        $best = $service;
                    }
                }

                if ($best !== null) {
                    $claimed[$best['ref']] = $purchase['amount'];
                    $links[$purchase['ref']] = $best['ref'];
                }
            }
        }

        $this->paidFor = $claimed;

        return $this->purchaseLinks = $links;
    }

    /**
     * A Marzban/PasarGuard status, as WizSky copied it, in ShopImport's vocabulary.
     *
     * The not-live words map to themselves. The deleted ones become `none` — an account removed from
     * the panel is not a service, exactly as Mirza's remove* states are not. Anything else (`active`,
     * `on_hold`, a word not seen) says nothing against the service being live and is left to expiry.
     */
    private static function panelState(?string $status): ?string
    {
        return match (strtolower(trim((string) $status))) {
            'expired' => 'expired',
            'limited' => 'limited',
            'disabled' => 'disabled',
            'deleted', 'removed', 'not_found' => 'none',
            default => null,
        };
    }

    /** The plan named in «خرید موفق پلن «X» با فیش» or «… پلن: X». */
    private function boughtName(string $description): ?string
    {
        if (preg_match('/«([^»]+)»/u', $description, $m)) {
            return trim($m[1]);
        }
        if (preg_match('/پلن:\s*(.+)$/u', $description, $m)) {
            return trim($m[1]);
        }

        return null;
    }

    // ── the file's other blocks ─────────────────────────────────────────────────────────────

    /** @return list<array<string,mixed>> every service, flattened out of its owner's list */
    private function serviceRows(): array
    {
        if ($this->services !== null) {
            return $this->services;
        }

        $this->services = [];
        foreach ($this->dump->rows('user_services') as $list) {
            // Keyed by owner, each value a list of that owner's services. A value that is itself one
            // service (an object, not a list) is taken as one.
            foreach (array_is_list($list) ? $list : [$list] as $service) {
                if (is_array($service)) {
                    $this->services[] = $service;
                }
            }
        }

        return $this->services;
    }

    /** @return list<array<string,mixed>> the transactions, oldest first */
    private function transactions(): array
    {
        if ($this->transactions !== null) {
            return $this->transactions;
        }

        $rows = iterator_to_array($this->dump->rows('transactions'), false);
        usort($rows, fn ($a, $b) => (int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0));

        return $this->transactions = $rows;
    }

    /** @return array<string,array{name:?string,volume_gb:?float,days:?int,price:?int,connections:?int}> */
    private function plans(): array
    {
        if ($this->plans !== null) {
            return $this->plans;
        }

        $this->plans = [];
        foreach (['plans', 'reseller_plans'] as $table) {
            foreach ($this->dump->rows($table) as $row) {
                $id = $this->text($row['id'] ?? null);
                // `plans` first: a reseller plan sharing an id with a shop plan is not the one the
                // shop's services name.
                if ($id === null || isset($this->plans[$id])) {
                    continue;
                }

                $days = (int) ($row['days'] ?? 0);
                $this->plans[$id] = [
                    'name' => $this->text($row['name'] ?? null),
                    'volume_gb' => $this->gigabytes($row['data'] ?? null, $row['data_unit'] ?? null),
                    'days' => $days > 0 ? $days : null,
                    'price' => max(0, (int) ($row['price'] ?? 0)) ?: null,
                    'connections' => ((int) ($row['connections'] ?? 0)) ?: null,
                ];
            }
        }

        // A plan deleted from WizSky since is gone from `plans` — but a receipt renewal onto it kept a
        // full copy of it (`renewal_details`), size and price included. Recovered here, so a service
        // sold as it still arrives with its real volume and the mapping screen can show what it was.
        foreach ($this->transactions() as $row) {
            $this->recoverPlans($row['gift_code_data'] ?? null);
        }

        return $this->plans;
    }

    /** Every embedded plan snapshot in a transaction's payload, for the ids `plans` no longer has. */
    private function recoverPlans(mixed $node, int $depth = 0): void
    {
        if (! is_array($node) || $depth > 4) {
            return;
        }

        if (isset($node['id'], $node['name'], $node['data'], $node['days'], $node['price'])
            && ! isset($this->plans[(string) $node['id']])) {
            $days = (int) $node['days'];
            $this->plans[(string) $node['id']] = [
                'name' => $this->text($node['name']),
                'volume_gb' => $this->gigabytes($node['data'], $node['data_unit'] ?? null),
                'days' => $days > 0 ? $days : null,
                'price' => max(0, (int) $node['price']) ?: null,
                'connections' => ((int) ($node['connections'] ?? 0)) ?: null,
            ];
        }

        foreach ($node as $child) {
            $this->recoverPlans($child, $depth + 1);
        }
    }

    /** @return array<string,array{name:?string,host:?string}> */
    private function panels(): array
    {
        $panels = [];
        foreach ($this->dump->rows('panels') as $row) {
            $id = $this->text($row['id'] ?? null);
            if ($id === null) {
                continue;
            }
            $panels[$id] = [
                'name' => $this->text($row['friendly_name'] ?? null),
                'host' => $this->host((string) ($row['ip'] ?? '')),
            ];
        }

        return $panels;
    }

    /**
     * Telegram ids WizSky lists as resellers — an object keyed by the id, or a list of rows naming it.
     *
     * @return array<int,true>
     */
    private function resellers(): array
    {
        $section = $this->dump instanceof JsonDump ? $this->dump->section('resellers') : null;
        if (! is_array($section)) {
            return [];
        }

        $out = [];
        foreach ($section as $key => $row) {
            $id = is_array($row) ? (int) ($row['telegram_id'] ?? $row['user_id'] ?? 0) : 0;
            $id = $id > 0 ? $id : (int) $key;
            if ($id > 0) {
                $out[$id] = true;
            }
        }

        return $out;
    }

    /** @return array<int,list<?int>> the day each customer took each test, from the test services */
    private function trialsByUser(): array
    {
        $out = [];
        foreach ($this->serviceRows() as $service) {
            if (! empty($service['is_test'])) {
                $out[(int) ($service['user_telegram_id'] ?? 0)][] = $this->moment($service['purchase_date'] ?? null);
            }
        }

        return $out;
    }

    /**
     * The trials to stamp on a customer: one per test service they still have, dated, topped up with
     * undated ones to the count on their profile — the tests whose service has since been deleted.
     *
     * @param  list<?int>  $dated
     * @return list<?int>
     */
    private function trialLog(array $dated, int $uses): array
    {
        sort($dated);

        return array_merge(array_fill(0, max(0, $uses - count($dated)), null), $dated);
    }

    // ── value helpers ───────────────────────────────────────────────────────────────────────

    private function gigabytes(mixed $value, mixed $unit): ?float
    {
        $gb = $this->volume($value);
        if ($gb === null) {
            return null;
        }

        return match (strtoupper(trim((string) $unit))) {
            'MB' => round($gb / 1024, 4),
            'TB' => $gb * 1024,
            default => $gb,
        };
    }

    private function specVolume(array $specs): ?float
    {
        return $this->gigabytes($specs['data'] ?? null, $specs['data_unit'] ?? 'GB');
    }

    /** A test's end: its purchase day plus its length, in hours when WizSky says so. */
    private function testExpiry(?int $createdAt, array $specs): ?int
    {
        $length = (int) ($specs['days'] ?? 0);
        if ($createdAt === null || $length <= 0) {
            return null;
        }

        $unit = strtolower((string) ($specs['expiry_unit'] ?? ''));

        // Counted from the END of the purchase day: `purchase_date` has no time, and a test taken at
        // 23:00 must not read as having expired before it was issued.
        return $createdAt + self::DAY + $length * (str_starts_with($unit, 'hour') ? 3600 : self::DAY);
    }

    /**
     * The subscription link, repaired.
     *
     * Some panels' links were stored with the panel's own address glued in front —
     * `https://panel.x:2096https://sub.x:2096/sub/…` — and handed to a customer that is a link that
     * opens nothing. The real one is the last URL in the string.
     */
    private function subUrl(mixed $value): ?string
    {
        $url = $this->text($value);
        if ($url === null) {
            return null;
        }

        $last = max((int) strrpos($url, 'https://'), (int) strrpos($url, 'http://'));

        return $last > 0 ? substr($url, $last) : $url;
    }

    private function host(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $host = parse_url(str_contains($value, '://') ? $value : 'https://'.$value, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }
}
