<?php

namespace App\Services\Migration;

use Generator;

/**
 * Mirza — `user`, `invoice`, `Payment_report`, `marzban_panel`, and every fork that kept them.
 *
 * Mirzabot is forked more than any other bot sellers move from, and «first claim wins» in
 * SourceDetector means every fork without a class of its own arrives HERE. So this class reads the
 * whole Mirzabot dialect — including the parts that were first met in Foxima and written into
 * FoximaSource as if they were the fork's own. They were not: a plain Mirzabot-derived backup
 * (thousands of customers, no Foxima markers) carried every one of them, and read the old,
 * narrower way it imported trials as 50 GB services that never expire, renewals as wallet
 * top-ups, admin clawbacks as money received, and every purchase paid to a rotated card as a
 * top-up attached to nothing.
 *
 * ── The panels have names ───────────────────────────────────────────────────────────────────
 *
 * Mirza keys a service to `invoice.Service_location`, which is the panel's own NAME. So the mapping
 * screen can say «🔥 اشتراک تک کاربره» instead of «server 3». The name is the key rather than the
 * panel id because it is what the invoices actually carry.
 *
 * ── There are no expiry dates, and none are invented — except the trial's ───────────────────
 *
 * `invoice` records a DURATION (`Service_time`) and no expiry instant. Deriving `time_sell +
 * Service_time` would put a confident wrong date on every service a renewal has since moved, so
 * expiry comes across as null and `bot:sync-accounts` fills it from the panel. The duration is kept
 * in meta so nothing is lost.
 *
 * The trial is the one exception, because the bot writes it itself: `name_product` is the literal
 * «سرویس تست», the volume is the panel's `val_usertest` in MEGABYTES and the duration `+N hours`.
 * The unit is known, it is never renewed, and the alternative is worse than a date: a dead 24-hour
 * trial with no expiry stays listed as live for good, because the panel that would correct it
 * deleted the account long ago. `send_on_hold` is exempt — its clock starts on first connect.
 *
 * ── What a payment was for is written in `id_invoice` ───────────────────────────────────────
 *
 * `getconfigafterpay|<account>` bought a service, `getextenduser|<account>%<code>` renewed one, and
 * `0|0` loaded the wallet. Newer builds that rotate the shop's cards prefix the card the customer was
 * told to pay: `card:6219…|getconfigafterpay|<account>`. A renewal is its own `renew` order — neither
 * a top-up nor part of the original purchase. `low balance by admin` is an admin taking credit BACK,
 * and arrives as `refunded` rather than as money received.
 *
 * ── What it deliberately leaves behind ──────────────────────────────────────────────────────
 *
 * `service_other` (add-on volume/time) would double-count: most paid rows are the same event as a
 * `getextenduser` payment, with no key pairing them. `wallet_ledger`, where a fork has one, starts
 * months into the shop's life and would replay to a balance that disagrees with `user.Balance` — the
 * balance arrives with the customer instead, as it always has.
 */
class MirzaSource extends MigrationSource
{
    /**
     * The trial's name, written by the bot rather than chosen by the seller — index.php sets
     * `$info_product['name_product'] = "سرویس تست"` on the invoice it inserts.
     */
    protected const TRIAL = 'سرویس تست';

    /** …and the product code newer builds stamp on the same invoice. */
    protected const TRIAL_CODE = 'usertest';

    /**
     * Invoice states that never became an account — `Unsuccessful` is the panel refusing to build it.
     * A trial that never got built was not the customer's test: Mirzabot leaves `limit_usertest`
     * where it was, and so does this.
     */
    protected const NEVER_BUILT = ['unsuccessful', 'unpaid'];

    /** @var array<string,string>|null slug => the emoji it stands for */
    private ?array $emoji = null;

    public static function label(): string
    {
        return 'میرزا';
    }

    public function matches(): bool
    {
        // `invoice` + `user` is the pair every Mirza install has. `Payment_report` is included as a
        // third witness because `user` is a common enough table name to appear in other people's
        // backups, and two of three keeps a shop that has never taken a payment importable.
        $seen = 0;
        foreach (['invoice', 'user', 'Payment_report'] as $table) {
            if ($this->dump->hasTable($table)) {
                $seen++;
            }
        }

        return $seen >= 2;
    }

    public function summary(): array
    {
        $counts = $this->dump->counts(['user', 'Payment_report']);
        $products = $this->products();

        $servers = [];
        $plans = [];
        $counts['services'] = 0;

        foreach ($this->dump->rows('invoice') as $row) {
            $counts['services']++;

            $location = $this->text($row['Service_location'] ?? null);
            if ($location !== null) {
                $servers[$location] ??= ['label' => $this->display($location), 'services' => 0];
                $servers[$location]['services']++;
            }

            $product = $this->text($row['name_product'] ?? null);
            if ($product === null) {
                continue;
            }

            // The `product` table, where the backup kept it, gives the seller's OWN catalogue
            // figures rather than whatever the first matching invoice happened to say. Products
            // deleted since still appear (their invoices are still there), sized from the invoice,
            // which is the only record left of them.
            $plans[$product] ??= $products[$product] ?? [
                'label' => $this->display($product),
                'services' => 0,
                'volume_gb' => $this->sizeOf($row),
                'days' => $this->daysOf($row),
                'price' => max(0, (int) ($row['price_product'] ?? 0)) ?: null,
            ];
            $plans[$product]['services']++;
        }

        $counts['customers'] = $counts['user'];
        // A balance and no ledger the importer can trust — see the class docblock.
        $counts['wallet'] = 0;
        $counts['payments'] = $counts['Payment_report'];

        uasort($servers, fn ($a, $b) => $b['services'] <=> $a['services']);
        uasort($plans, fn ($a, $b) => $b['services'] <=> $a['services']);

        return ['counts' => $counts, 'servers' => $servers, 'plans' => $plans];
    }

    public function customers(): Generator
    {
        $trials = $this->trialsByUser();
        $allowance = $this->trialAllowance();

        foreach ($this->dump->rows('user') as $row) {
            // Mirza writes the literal string «none» into a name it never collected, and «0» into an
            // empty referrer. Both would otherwise arrive as a customer called none.
            //
            // `number` gets the same placeholder, and in real backups that is nearly every row.
            // Left alone it lands as a PHONE NUMBER of «none» on the whole customer list.
            $name = $this->placeholder($row['namecustom'] ?? null);
            $referrer = (int) ($row['affiliates'] ?? 0);
            $id = (int) ($row['id'] ?? 0);
            $taken = $trials[$id] ?? [];

            // `user.limit_usertest` is the tests the customer has LEFT. At zero or below with no trial
            // invoice to show for it, the invoice is gone but the test was taken — 75 customers in the
            // backup this was checked against, each of whom would otherwise walk in to a fresh free
            // test. Undated, because the date went with the invoice. Only when the shop's own
            // allowance is above zero: a shop with tests switched off starts every customer at zero,
            // and reading that as «used» would deny them a test the seller may turn on here.
            if ($taken === [] && $allowance > 0 && is_numeric($row['limit_usertest'] ?? null) && (int) $row['limit_usertest'] <= 0) {
                $taken = [null];
            }

            yield [
                'ref' => (string) ($row['id'] ?? ''),
                'telegram_id' => $id,
                'name' => $name,
                'username' => $this->placeholder($row['username'] ?? null),
                'phone' => $this->placeholder($row['number'] ?? null),
                'wallet' => max(0, (int) ($row['Balance'] ?? 0)),
                'joined_at' => $this->moment($row['register'] ?? null),
                'referred_by' => $referrer > 0 ? $referrer : null,
                'is_agent' => $this->isAgent($row['agent'] ?? null),
                // The free tests they already took there, so moving shops is not a fresh free test.
                'trials' => $taken,
            ];
        }
    }

    /** The shop's per-customer test allowance (`setting.limit_usertest_all`), or 0 when the dump has none. */
    protected function trialAllowance(): int
    {
        foreach ($this->dump->rows('setting') as $row) {
            return max(0, (int) ($row['limit_usertest_all'] ?? 0));
        }

        return 0;
    }

    /**
     * `f` is an ordinary customer. Agents are `n` / `n2` (the two agent tiers) in Mirzabot, `t` in
     * older builds — reading only `t` missed every real agent.
     *
     * Named rather than «anything but f»: the same column also turns up as `0`, `none` or blank on
     * rows a fork wrote, and each of those read as an agent would add a customer to the count the
     * seller is told to set up by hand as a reseller.
     */
    protected function isAgent(mixed $value): bool
    {
        return preg_match('/^(n\d*|t)$/', strtolower(trim((string) $value))) === 1;
    }

    /** A trimmed value, with Mirza's own «none» placeholder read as the nothing it stands for. */
    protected function placeholder(mixed $value): ?string
    {
        $text = $this->text($value);

        return $text !== null && strtolower($text) === 'none' ? null : $text;
    }

    /** Mirza has no ledger the importer can trust — the balance arrives with the customer. */
    public function walletMovements(): Generator
    {
        yield from [];
    }

    public function services(): Generator
    {
        foreach ($this->dump->rows('invoice') as $row) {
            $status = strtolower(trim((string) ($row['Status'] ?? '')));
            $product = $this->text($row['name_product'] ?? null);

            yield [
                'ref' => (string) ($row['id_invoice'] ?? ''),
                'telegram_id' => (int) ($row['id_user'] ?? 0),
                'server' => (string) ($this->text($row['Service_location'] ?? null) ?? ''),
                'plan' => $product,
                // `invoice.username` is the account's name ON the panel, not a Telegram handle.
                'remark' => (string) ($row['username'] ?? ''),
                'volume_gb' => $this->sizeOf($row),
                // Mirza records no device limit on the invoice; the mapped plan's own limit applies.
                'ip_limit' => null,
                'expires_at' => $this->expiryOf($row, $status),
                'created_at' => $this->moment($row['time_sell'] ?? null),
                'amount' => max(0, (int) ($row['price_product'] ?? 0)),
                'configs' => null,
                'sub_url' => $this->subscriptionUrl($row['user_info'] ?? null),
                'trial' => $this->isTrial($row),
                'status' => match ($status) {
                    // On the panel and usable. `send_on_hold` has not started counting down yet and
                    // `sendedwarn` has only been warned about; both are accounts a customer can use.
                    'active', 'send_on_hold', 'sendedwarn' => 'active',
                    // On the panel, out of time or out of volume — renewable, not absent.
                    'end_of_time' => 'expired',
                    'end_of_volume' => 'limited',
                    // Cut off by the seller.
                    'disabled' => 'disabled',
                    // Everything else is an account that is not there: `disabledn` (the panel said
                    // «User not found»), `removetime` / `removebyadmin` / `removebyuser` (deleted),
                    // `unpaid` and `unsuccessful` (never built). Importing any of them hands the
                    // customer a config that cannot work and cannot be renewed.
                    default => 'none',
                },
                'extra' => array_filter([
                    'product' => $product,
                    'service_time' => $this->text($row['Service_time'] ?? null),
                    'status' => $this->text($row['Status'] ?? null),
                    'note' => $this->text($row['note'] ?? null),
                    // Which panel the config was actually cut from, where a fork records it.
                    'source_panel' => $this->text($row['source_panel_code'] ?? null),
                    'sub_bot' => $this->text($row['bottype'] ?? null),
                ], fn ($v) => $v !== null),
            ];
        }
    }

    public function payments(): Generator
    {
        foreach ($this->dump->rows('Payment_report') as $row) {
            $method = strtolower((string) ($row['Payment_Method'] ?? ''));
            $state = strtolower(trim((string) ($row['payment_Status'] ?? '')));
            [$intent, $account, $card] = $this->purpose($row);

            $byAdmin = str_contains($method, 'admin');
            // «low balance by admin» — the admin took credit off, and the row looks exactly like the
            // one where they put credit on: positive price, «paid».
            $clawback = $byAdmin && str_contains($method, 'low balance');
            $bought = $intent === 'getconfigafterpay';
            $renewed = $intent === 'getextenduser';

            yield [
                'ref' => (string) ($row['id'] ?? ''),
                'telegram_id' => (int) ($row['id_user'] ?? 0),
                // Attached by the account name the purchase named, which is the imported remark.
                // A RENEWAL deliberately does not attach: its money is its own order, because the
                // order the service already has was paid for by the original purchase.
                'service_ref' => $bought && $account !== '' ? $account : null,
                'amount' => max(0, (int) ($row['price'] ?? 0)),
                'at' => $this->moment($row['time'] ?? null),
                'status' => match (true) {
                    $clawback => 'refunded',
                    $state === 'paid' => 'confirmed',
                    // A card transfer whose window closed. `payments.status` has the same word.
                    $state === 'expire' => 'expired',
                    in_array($state, ['declined', 'canceled', 'reject'], true) => 'failed',
                    // Never resolved before the export — and never will be now. `pending` would leave
                    // it a live payment in this bot: counted among «در انتظار», and the one a customer's
                    // next receipt upload in the mini app attaches itself to.
                    default => 'expired',
                },
                'rail' => match (true) {
                    // Not a rail at all: an operator moved the balance by hand. Recorded as a wallet
                    // movement so it is not counted as card revenue the shop never took.
                    $byAdmin => 'wallet',
                    $this->text($row['crypto_currency'] ?? null) !== null => 'crypto',
                    str_contains($method, 'cart') => 'card',
                    default => 'gateway',
                },
                'kind' => match (true) {
                    $bought => 'new',
                    $renewed => 'renew',
                    default => 'topup',
                },
                // Money that landed in the wallet rather than buying anything, which is what keeps
                // it out of the shop's sales. A renewal bought something, so it is not one.
                'wallet_load' => ! $bought && ! $renewed,
                'extra' => array_filter([
                    'method' => $this->text($row['Payment_Method'] ?? null),
                    'state' => $this->text($row['payment_Status'] ?? null),
                    'order' => $this->text($row['id_order'] ?? null),
                    'intent' => $intent !== '' ? $intent : null,
                    // The account a renewal renewed, or the purchase a wallet charge was raised for.
                    // Not a link (see `service_ref`), but the only thing that says WHICH service the
                    // money was for.
                    'account' => ! $bought && $account !== '' ? $account : null,
                    // The shop card the customer was told to transfer to, on builds that rotate them.
                    'to_card' => $card,
                    'via' => $this->text($row['source'] ?? null),
                    'bonus' => $this->text($row['charge_bonus'] ?? null),
                    'crypto' => $this->text($row['crypto_currency'] ?? null),
                    'network' => $this->text($row['crypto_network'] ?? null),
                    'tx' => $this->text($row['crypto_tx_hash'] ?? null),
                    'sub_bot' => $this->text($row['bottype'] ?? null),
                ], fn ($v) => $v !== null),
            ];
        }
    }

    // ── the dialect's own conventions ───────────────────────────────────────────────────────

    /**
     * What a payment was for, what it named, and the card it was paid to.
     *
     * `getconfigafterpay|7893858910_16e4` on a purchase, `getextenduser|7868095_barannzf%4f28` on a
     * renewal, `0|0` or empty on a plain top-up — and on card-rotating builds the same behind a
     * `card:<number>|` prefix. Read without stripping it, the intent was `card:6219…` and every
     * purchase paid that way became a wallet top-up attached to no service. The renewal's `%…` is
     * the code of the order that renewed it (its `service_other.id_order`), not a key to anything on
     * this side.
     *
     * The prefix is stripped however often it is there and whether or not anything follows it — a
     * second prefix left on read as an intent of `card:…` again. The first one is the card kept.
     *
     * The fourth shape is `<account>|<product code>`, with no intent word: the buy flow sending a
     * customer short of credit to charge their wallet first. The money lands in the wallet and the
     * purchase is paid out of it — e.g. a 1 000 000 charge behind a 99 000 service — so
     * it stays a top-up, with the account it was raised for kept as a note rather than read as an
     * intent nothing recognises.
     *
     * @param  array<string,?string>  $row
     * @return array{0:string, 1:string, 2:?string}
     */
    protected function purpose(array $row): array
    {
        $raw = trim((string) ($row['id_invoice'] ?? ''));
        $card = null;

        while (preg_match('/^card:([^|]*)(?:\|(.*))?$/is', $raw, $m)) {
            $card ??= $this->text($m[1]);
            $raw = trim($m[2] ?? '');
        }

        $parts = explode('|', $raw);
        $head = trim($parts[0]);
        $tail = trim($parts[1] ?? '');

        // Every intent the bot writes is a `get…` word; anything else in front is not one.
        if (preg_match('/^get[a-z_]+$/i', $head)) {
            if (($at = strpos($tail, '%')) !== false) {
                $tail = substr($tail, 0, $at);
            }

            return [strtolower($head), trim($tail), $card];
        }

        $charge = ! in_array($head, ['', '0'], true) && ! in_array($tail, ['', '0'], true);

        return ['', $charge ? $head : '', $card];
    }

    /**
     * Did the bot write this invoice as its free test?
     *
     * Compared with the spacing and the letters folded, because the literal is a translation string
     * forks edit: a ZWNJ for the space, or the Arabic ي / ك a keyboard puts in, and the same 50 MB
     * trial was a 50 GB service with no end again. Only the whole phrase counts — a seller's own
     * product called «تست» is a product, sold for money, and sized in gigabytes.
     *
     * @param  array<string,?string>  $row
     */
    protected function isTrial(array $row): bool
    {
        $fold = fn (string $text): string => preg_replace(
            '/[\s\x{00A0}\x{200B}-\x{200F}\x{FEFF}]+/u', '', str_replace(['ي', 'ى', 'ك'], ['ی', 'ی', 'ک'], $text)
        ) ?? $text;

        return $fold((string) ($row['name_product'] ?? '')) === $fold(self::TRIAL)
            || strtolower((string) $this->text($row['code_product'] ?? null)) === self::TRIAL_CODE;
    }

    /**
     * The free tests each customer took, as the times they took them — off the trial invoices.
     *
     * Every trial invoice that was built counts, whatever became of it since: a test that was taken
     * and has been deleted from the panel was still the customer's free test. One the panel refused
     * to build was not — see NEVER_BUILT.
     *
     * @return array<int, list<?int>>
     */
    protected function trialsByUser(): array
    {
        $out = [];

        foreach ($this->dump->rows('invoice') as $row) {
            if (! $this->isTrial($row)
                || in_array(strtolower(trim((string) ($row['Status'] ?? ''))), self::NEVER_BUILT, true)) {
                continue;
            }
            $id = (int) ($row['id_user'] ?? 0);
            if ($id > 0) {
                $out[$id][] = $this->moment($row['time_sell'] ?? null);
            }
        }

        return $out;
    }

    /**
     * How big the service is — and the trial is the exception that makes this a method.
     *
     * `invoice.Volume` is gigabytes for everything the seller put in their catalogue, and megabytes
     * for the trial the bot writes itself. Read as GB, a 50 MB trial becomes a 50 GB service.
     *
     * @param  array<string,?string>  $row
     */
    protected function sizeOf(array $row): ?float
    {
        $raw = $row['Volume'] ?? null;

        if (! $this->isTrial($row)) {
            return $this->volume($raw);
        }

        $mb = (float) $raw;

        // Three decimals because that is what `accounts.data_limit_gb` holds; 0 stays «unlimited».
        return $mb > 0 ? round($mb / 1024, 3) : null;
    }

    /**
     * The duration in days, for the mapping screen — trials excepted, because theirs is in hours.
     *
     * @param  array<string,?string>  $row
     */
    protected function daysOf(array $row): ?int
    {
        if ($this->isTrial($row)) {
            return null;
        }

        $days = (int) ($row['Service_time'] ?? 0);

        return $days > 0 ? $days : null;
    }

    /**
     * When it runs out — derived for trials only, and null for everything else. See the docblock.
     *
     * @param  array<string,?string>  $row
     */
    protected function expiryOf(array $row, string $status): ?int
    {
        // An on-hold account has not started counting down — its clock starts when the customer
        // first connects, so `time_sell` is not the beginning of anything yet.
        if (! $this->isTrial($row) || $status === 'send_on_hold') {
            return null;
        }

        $hours = (float) ($row['Service_time'] ?? 0);
        $sold = $this->moment($row['time_sell'] ?? null);

        // Clamped like every other moment: a trial configured for «99999999 hours» is a date past
        // 2038, and MySQL in strict mode refuses the whole row over it.
        return ($hours > 0 && $sold !== null)
            ? (int) min($sold + $hours * 3600, self::LATEST_MOMENT)
            : null;
    }

    /**
     * The subscription link, out of the column Mirza caches panel answers in.
     *
     * `invoice.user_info` is overwritten with `json_encode($panelData)` every time the customer opens
     * their service, and on some panels it holds the bare link instead. Both shapes are read; a
     * blob with no link in it yields nothing rather than a guess.
     */
    protected function subscriptionUrl(mixed $value): ?string
    {
        $text = $this->text($value);
        if ($text === null) {
            return null;
        }

        if (str_starts_with($text, 'http://') || str_starts_with($text, 'https://')) {
            return filter_var($text, FILTER_VALIDATE_URL) === false ? null : $text;
        }

        $decoded = json_decode($text, true);
        $link = is_array($decoded) ? ($decoded['subscription_url'] ?? null) : null;

        return is_string($link) && filter_var($link, FILTER_VALIDATE_URL) !== false ? $link : null;
    }

    /**
     * The seller's catalogue, keyed by the name the invoices carry.
     *
     * Keyed by NAME and not by `code_product` because most invoices record only the name. Two
     * products sharing a name across two panels therefore collapse into one row on the mapping
     * screen: the seller maps that name once. Rows with no name are skipped — a real dump carries
     * half-created products that are all NULL.
     *
     * @return array<string,array{label:string,services:int,volume_gb:?float,days:?int,price:?int}>
     */
    protected function products(): array
    {
        $products = [];

        foreach ($this->dump->rows('product') as $row) {
            $name = $this->text($row['name_product'] ?? null);
            if ($name === null || isset($products[$name])) {
                continue;
            }

            $days = (int) ($row['Service_time'] ?? 0);

            $products[$name] = [
                'label' => $this->display($name),
                'services' => 0,
                'volume_gb' => $this->volume($row['Volume_constraint'] ?? null),
                'days' => $days > 0 ? $days : null,
                'price' => max(0, (int) ($row['price_product'] ?? 0)) ?: null,
            ];
        }

        return $products;
    }

    /**
     * A panel or product name as the seller sees it, for the mapping screen only.
     *
     * Builds with custom emoji write a `{emoji:gaming}` token into the name and render it from
     * `bot_custom_emoji`. On the mapping screen the raw token reads as a bug, so it becomes the
     * emoji's plain fallback — or nothing, for a slug the table does not have. The KEY stays the raw
     * name: it is what the invoices carry and what the mapping is matched on.
     */
    protected function display(string $name): string
    {
        if (! str_contains($name, '{emoji:')) {
            return $name;
        }

        if ($this->emoji === null) {
            $this->emoji = [];
            foreach ($this->dump->rows('bot_custom_emoji') as $row) {
                $slug = strtolower((string) $this->text($row['emoji_slug'] ?? null));
                $utf8 = (string) $this->text($row['emoji_utf8'] ?? null);
                if ($slug !== '') {
                    // A fallback that is only a variation selector or a joiner — one real backup has
                    // `kharid` as a bare U+FE0F — renders as nothing, and is read as nothing.
                    $this->emoji[$slug] = preg_replace('/[\s\x{200D}\x{FE0E}\x{FE0F}]/u', '', $utf8) === '' ? '' : $utf8;
                }
            }
        }

        $out = preg_replace_callback('/\{emoji:([^}]*)\}/iu', fn ($m) => $this->emoji[strtolower(trim($m[1]))] ?? '', $name);
        $out = trim((string) preg_replace('/\s{2,}/u', ' ', (string) $out));

        // A name that was nothing but tokens nobody can render keeps its raw text: a blank row on the
        // mapping screen is worse than an odd one.
        return $out !== '' ? $out : $name;
    }
}
