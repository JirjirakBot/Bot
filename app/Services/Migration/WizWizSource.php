<?php

namespace App\Services\Migration;

use Generator;

/**
 * WizWiz VIP — `users`, `orders_list`, `pays`, `wallet_history`, `server_plans`.
 *
 * Services are keyed to a numeric `server_id` pointing at a `servers` table that every shared backup
 * has stripped of its rows (the 10 MB dump this was built against contains none), so the seller is
 * asked which panel each id was and the screen has nothing to show but the number and a count. That
 * is a limitation of the export, not of the mapping — Mirza's dump names its panels and the same
 * screen shows the names.
 *
 * ── The size of a service is not on the service ─────────────────────────────────────────────
 *
 * `orders_list` HAS `volume` and `days` columns and they are `0` on every row — all 337 of them in
 * the shop this was found on. WizWiz writes the quota to the panel from the PRODUCT and never copies
 * it back onto the order, so reading `volume` imported every service as «نامحدود»: right for none of
 * them, and permanent for the ones the panel sync can never find to correct.
 *
 * The product is `orders_list.fileid` → `server_plans`, and it carries the volume, the duration, the
 * price and — the one thing nothing else in the system knows — `limitip`, the device limit. Without
 * it every migrated service arrived with `ip_limit` null, which is what «👥 کاربر اضافه» is gated on,
 * so no migrated customer could buy one and no sharing alert had a baseline to compare against.
 *
 * `server_plans` also gives the plan-mapping screen something to ask about, which is what turns a
 * migrated service into one this bot can renew on its own.
 */
class WizWizSource extends MigrationSource
{
    public static function label(): string
    {
        return 'ویزویز';
    }

    public function matches(): bool
    {
        // Two of the three core tables carrying rows. `orders_list` alone is not specific enough to
        // stake a claim on somebody else's backup, and requiring all three would refuse a shop that
        // has customers and services but has never taken an online payment.
        $seen = 0;
        foreach (['users', 'orders_list', 'pays'] as $table) {
            if ($this->dump->hasTable($table)) {
                $seen++;
            }
        }

        return $seen >= 2;
    }

    public function summary(): array
    {
        $counts = $this->dump->counts(['users', 'wallet_history', 'pays']);
        $products = $this->products();

        // The services pass does triple duty: the count, the server histogram and the product
        // histogram off one read. A 20 MB dump is not something to walk three times.
        $servers = [];
        $plans = [];
        $counts['services'] = 0;
        foreach ($this->dump->rows('orders_list') as $row) {
            $counts['services']++;

            $server = $this->text($row['server_id'] ?? null);
            if ($server !== null) {
                $servers[$server] ??= ['label' => 'سرور '.$server, 'services' => 0];
                $servers[$server]['services']++;
            }

            // Only products that services actually sit on. `server_plans` keeps every product the
            // shop ever sold, including the ones retired years ago, and a mapping screen listing
            // eighty-nine of them to place three hundred services is a screen nobody finishes.
            $file = $this->text($row['fileid'] ?? null);
            if ($file === null) {
                continue;
            }
            $plans[$file] ??= [
                'label' => (string) ($products[$file]['title'] ?? ('پلن '.$file)),
                'services' => 0,
                'volume_gb' => $products[$file]['volume_gb'] ?? null,
                'days' => $products[$file]['days'] ?? null,
                'price' => $products[$file]['price'] ?? null,
            ];
            $plans[$file]['services']++;
        }

        $counts['customers'] = $counts['users'];
        $counts['wallet'] = $counts['wallet_history'];
        $counts['payments'] = $counts['pays'];

        uasort($servers, fn ($a, $b) => $b['services'] <=> $a['services']);
        uasort($plans, fn ($a, $b) => $b['services'] <=> $a['services']);

        return ['counts' => $counts, 'servers' => $servers, 'plans' => $plans];
    }

    public function customers(): Generator
    {
        foreach ($this->dump->rows('users') as $row) {
            yield [
                'ref' => (string) ($row['id'] ?? ''),
                'telegram_id' => (int) ($row['userid'] ?? 0),
                'name' => $this->text($row['name'] ?? null),
                'username' => $this->text($row['username'] ?? null),
                'phone' => $this->text($row['phone'] ?? null),
                'wallet' => max(0, (int) ($row['wallet'] ?? 0)),
                'joined_at' => $this->moment($row['date'] ?? null),
                'referred_by' => (int) ($row['refered_by'] ?? 0) ?: null,
                'is_agent' => (int) ($row['is_agent'] ?? 0) > 0,
            ];
        }
    }

    public function walletMovements(): Generator
    {
        foreach ($this->dump->rows('wallet_history') as $row) {
            // Two columns rather than a signed amount, and no running total anywhere — the position
            // is replayed by ShopImport.
            $in = (int) ($row['amount_in'] ?? 0);
            $out = (int) ($row['amount_out'] ?? 0);

            yield [
                'ref' => (string) ($row['id'] ?? ''),
                'telegram_id' => (int) ($row['user_id'] ?? 0),
                'amount' => $in - $out,
                'description' => $this->text($row['description'] ?? null),
                'at' => $this->moment($row['date'] ?? null),
            ];
        }
    }

    public function services(): Generator
    {
        $products = $this->products();

        foreach ($this->dump->rows('orders_list') as $row) {
            $file = $this->text($row['fileid'] ?? null);
            $product = $file !== null ? ($products[$file] ?? null) : null;

            yield [
                'ref' => (string) ($row['id'] ?? ''),
                'telegram_id' => (int) ($row['userid'] ?? 0),
                'server' => (string) ($row['server_id'] ?? ''),
                'plan' => $file,
                // The remark IS the identity on an x-ui-family panel — it is what the adapter looks
                // the account up by, so a service imported with the wrong one is visible and untouchable.
                'remark' => (string) ($row['remark'] ?? ''),
                // The order's own column first, because a shop whose build DOES fill it in is
                // describing that one service; the product only speaks for all of them.
                'volume_gb' => $this->volume($row['volume'] ?? null) ?? $product['volume_gb'] ?? null,
                // Nothing else in the system knows this: 3x-ui's `limitIp` is never read back by the
                // panel sync, so a device limit not imported here is a device limit gone for good.
                'ip_limit' => $product['ip_limit'] ?? null,
                'expires_at' => $this->moment($row['expire_date'] ?? null),
                'created_at' => $this->moment($row['date'] ?? null),
                'amount' => max(0, (int) ($row['amount'] ?? 0)),
                'configs' => $this->configs($row['link'] ?? null),
                // `status` is 1 on every row in every dump seen — WizWiz never writes another value,
                // so it says nothing and expiry decides. `update_section` is the column that does
                // carry a state: it is the last thing the bot DID to the service, and «قطع دسترسی»
                // means it was switched off. Importing that as active would show a customer a
                // working service and hand them a config the panel refuses.
                'status' => str_contains((string) ($row['update_section'] ?? ''), 'قطع دسترسی') ? 'disabled' : null,
                'extra' => array_filter([
                    'uuid' => $this->text($row['uuid'] ?? null),
                    'protocol' => $this->text($row['protocol'] ?? null),
                    'inbound_id' => (int) ($row['inbound_id'] ?? 0) ?: null,
                    'plan' => $file,
                    'plan_title' => $product['title'] ?? null,
                    'plan_days' => $product['days'] ?? null,
                ], fn ($v) => $v !== null),
            ];
        }
    }

    public function payments(): Generator
    {
        foreach ($this->dump->rows('pays') as $row) {
            $state = strtolower((string) ($row['state'] ?? ''));
            $type = strtoupper((string) ($row['type'] ?? ''));

            yield [
                'ref' => (string) ($row['id'] ?? ''),
                'telegram_id' => (int) ($row['user_id'] ?? 0),
                // Its service, when it bought one — so the payment lands on that order rather than
                // minting a duplicate beside it.
                'service_ref' => ((int) ($row['order_id'] ?? 0)) > 0 ? (string) $row['order_id'] : null,
                'amount' => max(0, (int) ($row['price'] ?? 0)),
                'at' => $this->moment($row['request_date'] ?? null),
                'status' => match ($state) {
                    'approved', 'paid', 'paid_with_wallet' => 'confirmed',
                    'declined', 'canceled' => 'failed',
                    // pending, sent, have_sent — never resolved before the export, and never will be
                    // now. `pending` would leave a live payment in this bot, which a customer's next
                    // receipt upload in the mini app attaches itself to.
                    default => 'expired',
                },
                'rail' => match (true) {
                    $state === 'paid_with_wallet' => 'wallet',
                    $this->text($row['digital_gate'] ?? null) !== null => 'crypto',
                    (float) ($row['tron_price'] ?? 0) > 0 => 'crypto',
                    default => 'card',
                },
                'kind' => match (true) {
                    str_contains($type, 'INCREASE_WALLET') => 'topup',
                    str_contains($type, 'RENEW') => 'renew',
                    str_contains($type, 'INCREASE') => 'topup',
                    default => 'new',
                },
                'wallet_load' => str_contains($type, 'INCREASE_WALLET'),
                'extra' => array_filter([
                    'type' => $type ?: null,
                    'state' => $this->text($row['state'] ?? null),
                    'gate' => $this->text($row['digital_gate'] ?? null),
                    'discount' => $this->text($row['discount_code'] ?? null),
                ], fn ($v) => $v !== null),
            ];
        }
    }

    /**
     * `server_plans` keyed by id — the shop's products, read once and held.
     *
     * Both summary() and services() need it, and a dump is a file being streamed: re-reading the
     * table per service would be one full scan of a 20 MB file for every one of several thousand
     * rows. Empty — never null — for an export that stripped the table, so both callers degrade to
     * exactly what they did before it was consulted.
     *
     * @return array<string,array{title:string,volume_gb:?float,days:?int,price:?int,ip_limit:?int}>
     */
    private function products(): array
    {
        if ($this->products !== null) {
            return $this->products;
        }

        $this->products = [];

        if (! $this->dump->hasTable('server_plans')) {
            return $this->products;
        }

        foreach ($this->dump->rows('server_plans') as $row) {
            $id = $this->text($row['id'] ?? null);
            if ($id === null) {
                continue;
            }

            $days = (int) (float) ($row['days'] ?? 0);
            // 0 is WizWiz's «unlimited», which the shared volume() helper already reads as no cap.
            // limitip 0 means the same for devices, and `null` is how the rest of the bot spells it.
            $ipLimit = (int) ($row['limitip'] ?? 0);

            $this->products[$id] = [
                'title' => (string) ($this->text($row['title'] ?? null) ?? ('پلن '.$id)),
                'volume_gb' => $this->volume($row['volume'] ?? null),
                'days' => $days > 0 ? $days : null,
                'price' => max(0, (int) ($row['price'] ?? 0)) ?: null,
                'ip_limit' => $ipLimit > 0 ? $ipLimit : null,
            ];
        }

        return $this->products;
    }

    /** @var array<string,array{title:string,volume_gb:?float,days:?int,price:?int,ip_limit:?int}>|null */
    private ?array $products = null;

    /** The config links WizWiz stored as a JSON array, or nothing if it is unreadable. */
    private function configs(?string $link): ?array
    {
        $decoded = json_decode((string) $link, true);

        return is_array($decoded) && $decoded !== []
            ? array_values(array_filter($decoded, 'is_string'))
            : null;
    }
}
