<?php

namespace App\Support;

use App\Models\Tenant;
use App\Services\ExchangeRate;
use Illuminate\Support\Facades\Cache;

/**
 * «💎 ارز دیجیتال (واریز دستی)» — rail `offlinecrypto`: the customer sends coins to one of the shop's OWN wallet addresses
 * and submits proof (a transaction hash and/or a screenshot); an admin approves it by hand, through the same queue as a
 * card-to-card receipt. No chain is read and no external service is involved.
 *
 * Stored in `payment_config['offlinecrypto']`:
 *
 *   wallets   list of {id, coin, network, address, memo, label, rate, active}. Ids are immutable, so a button on an old
 *             message can never act on the wallet that slid into a deleted one's position.
 *   next_id   the id the next wallet gets
 *
 * `rate` is Toman per ONE coin typed by the seller; 0 means «follow the market», which exists only for USDT/USDC (the
 * the bot's tether market) and TON. Any other coin needs the seller's own rate — there is no market behind it, and an
 * invoice priced by a number the bot made up is worse than no invoice.
 */
final class OfflineCrypto
{
    public const RAIL = 'offlinecrypto';

    /**
     * Coins the wizard offers as buttons: symbol => [name, decimals shown/charged, market source, default networks].
     *
     * @var array<string, array{0:string, 1:int, 2:?string, 3:list<string>}>
     */
    public const COINS = [
        'USDT' => ['تتر (USDT)', 2, 'usd', ['TRC20', 'BEP20', 'ERC20', 'TON', 'Polygon', 'Solana']],
        'USDC' => ['USDC', 2, 'usd', ['ERC20', 'BEP20', 'Polygon', 'Solana']],
        'TON' => ['تون‌کوین (TON)', 3, 'ton', ['TON']],
        'TRX' => ['ترون (TRX)', 2, null, ['TRC20']],
        'BTC' => ['بیت‌کوین (BTC)', 6, null, ['Bitcoin']],
        'ETH' => ['اتریوم (ETH)', 5, null, ['ERC20', 'Arbitrum']],
        'BNB' => ['بایننس کوین (BNB)', 4, null, ['BEP20']],
        'LTC' => ['لایت‌کوین (LTC)', 4, null, ['Litecoin']],
    ];

    /** Decimals for a coin the seller typed in by hand. */
    public const OTHER_DECIMALS = 6;

    /** @return list<array{id:int, coin:string, network:string, address:string, memo:string, label:string, rate:int, active:bool}> */
    public static function all(Tenant $tenant): array
    {
        $wallets = $tenant->payment_config[self::RAIL]['wallets'] ?? [];
        $out = [];

        foreach (is_array($wallets) ? $wallets : [] as $w) {
            if (! is_array($w) || (int) ($w['id'] ?? 0) <= 0 || trim((string) ($w['address'] ?? '')) === '' || trim((string) ($w['coin'] ?? '')) === '') {
                continue;
            }
            $out[] = [
                'id' => (int) $w['id'],
                'coin' => mb_strtoupper(trim((string) $w['coin'])),
                'network' => trim((string) ($w['network'] ?? '')),
                'address' => trim((string) $w['address']),
                'memo' => trim((string) ($w['memo'] ?? '')),
                'label' => trim((string) ($w['label'] ?? '')),
                'rate' => max(0, (int) ($w['rate'] ?? 0)),
                'active' => (bool) ($w['active'] ?? true),
            ];
        }

        return $out;
    }

    /** @return array{id:int, coin:string, network:string, address:string, memo:string, label:string, rate:int, active:bool}|null */
    public static function find(Tenant $tenant, int $id): ?array
    {
        foreach (self::all($tenant) as $w) {
            if ($w['id'] === $id) {
                return $w;
            }
        }

        return null;
    }

    /** @param  array<string,mixed>  $fields  coin, network, address, memo, label, rate */
    public static function add(Tenant $tenant, array $fields): int
    {
        $wallets = self::all($tenant);
        $section = $tenant->payment_config[self::RAIL] ?? [];
        $id = max((int) ($section['next_id'] ?? 1), ($wallets === [] ? 0 : max(array_column($wallets, 'id'))) + 1);

        $wallets[] = [
            'id' => $id,
            'coin' => mb_strtoupper(mb_substr(trim((string) $fields['coin']), 0, 12)),
            'network' => mb_substr(trim((string) ($fields['network'] ?? '')), 0, 30),
            'address' => mb_substr(trim((string) $fields['address']), 0, 200),
            'memo' => mb_substr(trim((string) ($fields['memo'] ?? '')), 0, 80),
            'label' => mb_substr(trim((string) ($fields['label'] ?? '')), 0, 40),
            'rate' => max(0, (int) ($fields['rate'] ?? 0)),
            'active' => true,
        ];
        self::save($tenant, $wallets, $id + 1);

        return $id;
    }

    /** @param  array<string,mixed>  $changes  any of network, address, memo, label, rate, active */
    public static function update(Tenant $tenant, int $id, array $changes): bool
    {
        $wallets = self::all($tenant);
        $found = false;
        foreach ($wallets as &$w) {
            if ($w['id'] !== $id) {
                continue;
            }
            $found = true;
            foreach (['network' => 30, 'address' => 200, 'memo' => 80, 'label' => 40] as $key => $max) {
                if (array_key_exists($key, $changes)) {
                    $w[$key] = mb_substr(trim((string) $changes[$key]), 0, $max);
                }
            }
            if (array_key_exists('rate', $changes)) {
                $w['rate'] = max(0, (int) $changes['rate']);
            }
            if (array_key_exists('active', $changes)) {
                $w['active'] = (bool) $changes['active'];
            }
        }
        unset($w);

        if ($found) {
            self::save($tenant, $wallets);
        }

        return $found;
    }

    public static function remove(Tenant $tenant, int $id): bool
    {
        $wallets = self::all($tenant);
        $kept = array_values(array_filter($wallets, fn (array $w) => $w['id'] !== $id));
        if (count($kept) === count($wallets)) {
            return false;
        }
        self::save($tenant, $kept);

        return true;
    }

    /** @param  list<array<string,mixed>>  $wallets */
    private static function save(Tenant $tenant, array $wallets, ?int $nextId = null): void
    {
        $pc = $tenant->payment_config ?? [];
        $section = $pc[self::RAIL] ?? [];
        $section['wallets'] = array_values($wallets);
        if ($nextId !== null) {
            $section['next_id'] = $nextId;
        }
        $pc[self::RAIL] = $section;
        $tenant->update(['payment_config' => $pc]);
    }

    public static function has(Tenant $tenant, string $address, string $network): bool
    {
        foreach (self::all($tenant) as $w) {
            if ($w['address'] === $address && mb_strtolower($w['network']) === mb_strtolower($network)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mirza's «amount too small» guard: a price that comes to under ten of the coin's smallest units cannot be asked for
     * honestly (rounding alone would change it by more than a tenth), so the customer is sent to another coin or rail.
     */
    public static function tooSmall(int $toman, int $rate, string $coin): bool
    {
        if ($toman <= 0 || $rate <= 0) {
            return true;
        }
        $d = min(8, self::decimals($coin));

        return intdiv($toman * (10 ** $d), $rate) < 10;
    }

    /**
     * The seller's help message, shown with every invoice of this rail (Mirza's «راهنمای پرداخت»): text, or a photo/video
     * with a caption. Null when none is set.
     *
     * @return array{type:string, text:string, file_id:string, caption:string}|null
     */
    public static function help(Tenant $tenant): ?array
    {
        $h = $tenant->payment_config[self::RAIL]['help'] ?? null;
        if (! is_array($h) || ! in_array($h['type'] ?? '', ['text', 'photo', 'video'], true)) {
            return null;
        }
        $help = ['type' => (string) $h['type'], 'text' => (string) ($h['text'] ?? ''), 'file_id' => (string) ($h['file_id'] ?? ''), 'caption' => (string) ($h['caption'] ?? '')];

        return $help['type'] === 'text' ? ($help['text'] !== '' ? $help : null) : ($help['file_id'] !== '' ? $help : null);
    }

    /** @param  array{type:string, text?:string, file_id?:string, caption?:string}|null  $help  null clears it */
    public static function setHelp(Tenant $tenant, ?array $help): void
    {
        $pc = $tenant->payment_config ?? [];
        $section = $pc[self::RAIL] ?? [];
        if ($help === null) {
            unset($section['help']);
        } else {
            $section['help'] = [
                'type' => $help['type'],
                'text' => mb_substr((string) ($help['text'] ?? ''), 0, 3500),
                'file_id' => (string) ($help['file_id'] ?? ''),
                'caption' => mb_substr((string) ($help['caption'] ?? ''), 0, 1000),
            ];
        }
        $pc[self::RAIL] = $section;
        $tenant->update(['payment_config' => $pc]);
    }

    /** Does the bot price this coin (USDT/USDC off the tether market, TON off the TON market)? */
    public static function hasMarket(string $coin): bool
    {
        return (self::COINS[$coin][2] ?? null) !== null;
    }

    public static function decimals(string $coin): int
    {
        return self::COINS[$coin][1] ?? self::OTHER_DECIMALS;
    }

    public static function coinName(string $coin): string
    {
        return self::COINS[$coin][0] ?? $coin;
    }

    /**
     * How old the market price a wallet follows may be. The feed refreshes every five minutes (routes/console.php) and
     * ExchangeRate itself calls 15 «stale»; six refreshes' worth is a feed that has plainly stopped, and pricing a customer's
     * transfer from it would underpay the shop by however far the coin has moved since.
     */
    public const MARKET_MAX_AGE_MINUTES = 30;

    /** Toman per one coin for this wallet: its own rate, else the market where there is one (and fresh), else 0. */
    public static function rateFor(array $wallet): int
    {
        if ($wallet['rate'] > 0) {
            return $wallet['rate'];
        }
        if (self::marketStale($wallet)) {
            return 0;
        }

        return match (self::COINS[$wallet['coin']][2] ?? null) {
            'usd' => (int) (app(ExchangeRate::class)->market() ?? 0),
            'ton' => (int) (app(ExchangeRate::class)->ton() ?? 0),
            default => 0,
        };
    }

    /** Is this wallet priced from a market feed that has stopped refreshing? A typed rate (or no market at all) never is. */
    public static function marketStale(array $wallet): bool
    {
        if ($wallet['rate'] > 0 || ! self::hasMarket($wallet['coin'])) {
            return false;
        }
        $rates = app(ExchangeRate::class);
        $at = self::COINS[$wallet['coin']][2] === 'ton' ? $rates->tonFetchedAt() : $rates->fetchedAt();

        return $at === null || $at->lt(now()->subMinutes(self::MARKET_MAX_AGE_MINUTES));
    }

    public static function staleAlertKey(Tenant $tenant): string
    {
        return 'offlinecrypto:stale_alert:'.$tenant->id;
    }

    /**
     * Tell the shop, at most once every six hours, that wallets following the market are off the invoice because the rate
     * feed is stale. True when this call sent it.
     */
    public static function alertStale(Tenant $tenant): bool
    {
        $stale = array_filter(self::all($tenant), fn (array $w) => $w['active'] && self::marketStale($w));
        if ($stale === [] || ! Cache::add(self::staleAlertKey($tenant), true, now()->addHours(6))) {
            return false;
        }
        try {
            AdminNotifier::send($tenant, "⚠️ نرخ بازار قدیمی است\n━━━━━━━━━━━━━━\n"
                .'کیف پول‌های «ارز دیجیتال (واریز دستی)» که با نرخ بازار قیمت می‌خورند ('.implode('، ', array_map(fn ($w) => self::title($w), $stale)).") موقتاً به مشتری نشان داده نمی‌شوند، چون نرخ بازار بیش از نیم ساعت است به‌روز نشده.\n"
                .'کیف پول‌هایی که نرخ دستی دارند تحت تأثیر نیستند. با ثبت نرخ دستی برای هر کیف پول می‌توانید از بازار مستقل شوید.', stream: 'orders', scope: 'finance');
        } catch (\Throwable $e) {
            report($e);
        }

        return true;
    }

    /**
     * The coin amount for a Toman price, as a decimal string, rounded UP at the coin's decimals — a customer is never
     * asked for less than the price. Integer arithmetic only, so there is no float rounding to argue about.
     */
    public static function amount(int $toman, int $rate, string $coin): string
    {
        if ($toman <= 0 || $rate <= 0) {
            return '0';
        }
        $d = min(8, self::decimals($coin));
        $units = intdiv($toman * (10 ** $d) + $rate - 1, $rate);
        $units = max(1, $units);

        $whole = intdiv($units, 10 ** $d);
        $frac = str_pad((string) ($units % (10 ** $d)), $d, '0', STR_PAD_LEFT);
        $frac = rtrim($frac, '0');

        return $frac === '' ? (string) $whole : $whole.'.'.$frac;
    }

    /** A wallet a customer can be shown: switched on, and with a rate to price an invoice by. */
    public static function ready(Tenant $tenant, int $id): bool
    {
        $w = self::find($tenant, $id);

        return $w !== null && $w['active'] && self::rateFor($w) > 0;
    }

    /** @return list<array{id:int, coin:string, network:string, address:string, memo:string, label:string, rate:int, active:bool}> */
    public static function readyWallets(Tenant $tenant): array
    {
        return array_values(array_filter(self::all($tenant), fn (array $w) => $w['active'] && self::rateFor($w) > 0));
    }

    /** «USDT · TRC20» (+ the seller's own label), for a button or a list row. */
    public static function title(array $wallet): string
    {
        $t = $wallet['coin'].($wallet['network'] !== '' ? ' · '.$wallet['network'] : '');

        return $wallet['label'] !== '' ? $t.' — '.$wallet['label'] : $t;
    }

    /**
     * Is this a plausible address for the network? Strict where the bot has a validator (TRON, EVM, TON, Bitcoin), a
     * sanity check otherwise — a wrong address is the one mistake here that loses a customer's money, but a network the
     * bot has never heard of cannot be judged.
     */
    public static function validAddress(string $address, string $network): bool
    {
        if (preg_match('/\s/u', $address) === 1 || mb_strlen($address) < 10 || mb_strlen($address) > 200) {
            return false;
        }

        // The network is typed freely, so its everyday spellings count too: «Tron», «TRC-20» and «BSC» skipped the check.
        return match ((string) preg_replace('/[^a-z0-9]+/', '', mb_strtolower($network))) {
            'trc20', 'tron', 'trx', 'trontrc20' => TronAddress::valid($address),
            'bep20', 'bsc', 'bnb', 'bscbep20', 'bnbsmartchain', 'erc20', 'eth', 'ethereum', 'ethereumerc20', 'polygon', 'matic', 'arbitrum', 'arbitrumone' => EvmAddress::valid($address),
            'ton' => TonAddress::valid($address),
            'bitcoin', 'btc' => BtcAddress::valid($address),
            default => true,
        };
    }

    /**
     * A transaction hash or explorer link the customer typed, normalised — or null when it is not plausible.
     *
     * Chains disagree on the shape (64 hex, 0x + 64 hex, base58 on Solana, base64 on TON), so this only demands a single
     * token of 20–100 letters, digits and `-_=+/`; a link is reduced to its last path segment. Prose is refused.
     */
    public static function parseTxid(string $text): ?string
    {
        $text = trim(Num::normalize($text));
        if (preg_match('~^https?://\S+$~i', $text) === 1) {
            // The id is the last segment — after the path, or after a `#/…` fragment (Tronscan's way).
            $text = trim((string) basename(rtrim((string) preg_replace('~\?.*$~', '', $text), '/')));
        }

        // The same transfer, however it was typed: a 64-hex hash (Tron, EVM, Bitcoin, …) is one id with or without «0x»
        // and in any letter case — so a hash cannot be filed twice by changing
        // its spelling. Base58/base64 ids (Solana, TON) are case-sensitive and
        // stay as typed.
        if (preg_match('/^(?:0x)?([0-9a-f]{64})$/i', $text, $m) === 1) {
            return strtolower($m[1]);
        }

        // payments.txid is a varchar(100): anything longer would be a database error, not a refusal.
        return preg_match('/^[A-Za-z0-9\-_=+\/]{20,100}$/', $text) === 1 ? $text : null;
    }
}
