<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * The custom payment gateways a shop points its customers at — reading them, ordering them, and
 * repairing the old shape.
 *
 * A shop used to have exactly ONE custom gateway, stored flat as `payment_config.customgw.pay_url`
 * and friends. It now has a list, for the reason BankCards became one: a seller with two processors
 * (a Rial one and a foreign one, or a spare for when the first goes down) could hold only the one,
 * and swapping meant retyping a secret. The rail is still a single rail — `payments.rail` stays
 * `customgw` and the callback URL stays `/payments/callback/customgw/{payment}`, so every payment
 * taken before this existed still verifies. WHICH gateway took it is recorded on the payment itself
 * (`payload.gw`), because a shop that deletes a gateway must not thereby lose the ability to verify
 * the payments it already took.
 *
 * ── Why the id is stored on the row and not derived from position ───────────────────────────
 *
 * BankCards addresses a card by its array index, which is fine for a screen but not for a payment:
 * a pending invoice holds a reference for as long as the customer takes to pay, and deleting the
 * gateway ABOVE it would silently re-point that invoice at a different processor's secret. Each
 * gateway carries an immutable `id` instead; order is the array order, and the two are independent.
 *
 * Not a screen method: the checkout keyboard, the provider that verifies a payment and the mini-app
 * all need the list, and none of them has a BotContext to ask through.
 */
final class CustomGateways
{
    /**
     * A ceiling on «unlimited». The list is drawn as inline buttons on the invoice, and a shop that
     * pastes in two hundred gateways ships a checkout Telegram refuses to render at all.
     */
    public const MAX = 30;

    /** Button colours a seller may pick, and what each is called. Keys are Telegram button styles. */
    public const COLORS = [
        '' => '⚪️ بدون رنگ',
        Ui::PRIMARY => '🔵 آبی',
        Ui::CONFIRM => '🟢 سبز',
        Ui::DESTRUCTIVE => '🔴 قرمز',
    ];

    /** How the verify request may be sent. */
    /**
     * The verify call is a JSON POST, and only that.
     *
     * GET was offered until it was noticed that it carried the gateway's shared `secret` in the
     * query string — into the seller's access log, every proxy on the way, and the Referer of
     * anything their verify page loads. Rows that still say `GET` are read back as POST by
     * normalize(), so an existing gateway is migrated by being used.
     */
    public const METHODS = ['POST'];

    /** Field names the shop cannot use for an extra parameter — they carry the payment's own facts. */
    public const RESERVED_FIELDS = ['payment', 'order', 'amount', 'secret'];

    /**
     * Every gateway this shop has, in display order, with the legacy single gateway folded in.
     *
     * The legacy keys are CONSUMED, not merely copied — the same bug BankCards documents applies
     * here and costs more: leave `customgw.pay_url` in place and deleting the last gateway puts it
     * straight back on the next render, so the shop keeps taking money through a processor its
     * owner believes they disconnected.
     *
     * @return list<array<string,mixed>>
     */
    public static function all(Tenant $tenant): array
    {
        $pc = $tenant->payment_config ?? [];
        $raw = $pc['customgw'] ?? [];

        if (! is_array($raw)) {
            return [];
        }

        $list = array_values(array_filter(
            is_array($raw['gateways'] ?? null) ? $raw['gateways'] : [],
            'is_array',
        ));

        // A pre-list shop: one gateway spelled out flat. Folded in when ANY of its values was set —
        // not just the pay URL, because a shop that cleared its pay URL while keeping the secret
        // still has a gateway, and the payments already in flight through it still need verifying.
        // A wholly empty stub (a shop that opened the screen and typed nothing) is skipped, since
        // materialising that would put a broken button on every invoice it draws.
        $legacy = array_filter(
            array_intersect_key($raw, array_flip(['name', 'pay_url', 'verify_url', 'secret'])),
            fn ($v) => is_scalar($v) && (string) $v !== '',
        );
        $hadLegacy = array_intersect_key($raw, array_flip(['name', 'pay_url', 'verify_url', 'secret'])) !== [];
        if ($list === [] && $legacy !== []) {
            $list = [self::normalize($legacy + ['id' => 1, 'enabled' => true])];
        }

        if ($hadLegacy) {
            $pc['customgw'] = ['gateways' => $list, 'next_id' => self::nextId($list)];
            $tenant->update(['payment_config' => $pc]);
            $tenant->refresh();
        }

        return array_map(self::normalize(...), $list);
    }

    /**
     * The gateways a customer may actually be offered — switched on, and pointing somewhere.
     *
     * A gateway with no pay URL is not a disabled gateway, it is a half-finished one, and offering
     * it produces a button that opens nothing. Both conditions are checked HERE rather than at the
     * keyboard, so the mini-app and the bot can never disagree about what is on offer.
     *
     * @return list<array<string,mixed>>
     */
    public static function enabled(Tenant $tenant): array
    {
        return array_values(array_filter(
            self::all($tenant),
            fn (array $g) => ($g['enabled'] ?? true) && ($g['pay_url'] ?? '') !== '',
        ));
    }

    /**
     * Can a payment through this gateway ever be confirmed? By asking the seller's server (`verify_url`), or by the
     * token only the holder of `secret` can sign. With neither, only a person can: «⚠️ پرداخت‌های معطل».
     *
     * @param  array<string,mixed>  $gateway
     */
    public static function confirmable(array $gateway): bool
    {
        return trim((string) ($gateway['verify_url'] ?? '')) !== '' || trim((string) ($gateway['secret'] ?? '')) !== '';
    }

    /** One gateway by its immutable id, or null once the shop has deleted it. */
    public static function find(Tenant $tenant, int $id): ?array
    {
        foreach (self::all($tenant) as $gateway) {
            if ((int) $gateway['id'] === $id) {
                return $gateway;
            }
        }

        return null;
    }

    /**
     * Add a gateway, returning the id it was given — or null when the shop is at the ceiling.
     *
     * The id comes from a stored counter rather than `count() + 1`, so deleting the second of three
     * gateways and adding another cannot mint an id that a pending payment is already holding.
     */
    public static function add(Tenant $tenant, array $gateway): ?int
    {
        $list = self::all($tenant);
        if (count($list) >= self::MAX) {
            return null;
        }

        $pc = $tenant->payment_config ?? [];
        $id = max(self::nextId($list), (int) ($pc['customgw']['next_id'] ?? 1));

        $list[] = self::normalize($gateway + ['id' => $id, 'enabled' => true]);
        self::save($tenant, $list, $id + 1);

        return $id;
    }

    /** Change one field on one gateway. A no-op for an id the shop no longer has. */
    public static function put(Tenant $tenant, int $id, string $field, mixed $value): void
    {
        $list = self::all($tenant);
        foreach ($list as $i => $gateway) {
            if ((int) $gateway['id'] === $id) {
                $list[$i][$field] = $value;
                self::save($tenant, $list);

                return;
            }
        }
    }

    public static function forget(Tenant $tenant, int $id): void
    {
        self::save($tenant, array_values(array_filter(
            self::all($tenant),
            fn (array $g) => (int) $g['id'] !== $id,
        )));
    }

    /**
     * Move a gateway one place up or down the invoice.
     *
     * «ترتیب نمایش درگاه». The shop's global rail order (RailOrderScreen) decides where the custom
     * gateways sit relative to the wallet and the card; this decides their order among themselves,
     * which is the only thing that global list cannot express now that there is more than one.
     */
    public static function move(Tenant $tenant, int $id, string $direction): void
    {
        $list = self::all($tenant);
        $at = null;
        foreach ($list as $i => $gateway) {
            if ((int) $gateway['id'] === $id) {
                $at = $i;
                break;
            }
        }

        $to = $at === null ? null : $at + ($direction === 'up' ? -1 : 1);
        if ($at === null || $to === null || $to < 0 || $to >= count($list)) {
            return;
        }

        [$list[$at], $list[$to]] = [$list[$to], $list[$at]];
        self::save($tenant, $list);
    }

    /** @param  list<array<string,mixed>>  $list */
    public static function save(Tenant $tenant, array $list, ?int $nextId = null): void
    {
        $list = array_values(array_map(self::normalize(...), $list));

        $pc = $tenant->payment_config ?? [];
        $pc['customgw'] = [
            'gateways' => $list,
            'next_id' => $nextId ?? max(self::nextId($list), (int) ($pc['customgw']['next_id'] ?? 1)),
        ];

        $tenant->update(['payment_config' => $pc]);
        $tenant->refresh();
    }

    /** What a gateway's button says — its own emoji and name, never an empty label. */
    public static function label(array $gateway): string
    {
        $emoji = trim((string) ($gateway['emoji'] ?? '')) ?: '🏧';
        $name = trim((string) ($gateway['name'] ?? '')) ?: 'درگاه اختصاصی';

        return "{$emoji} {$name}";
    }

    /** The Telegram button style a seller chose, or null for the default (unstyled) button. */
    public static function style(array $gateway): ?string
    {
        $color = (string) ($gateway['color'] ?? '');

        return isset(self::COLORS[$color]) && $color !== '' ? $color : null;
    }

    /**
     * Fill in every key a gateway is expected to have, and coerce the ones read back from JSON.
     *
     * Called on both read and write. `payment_config` is a free-form JSON column that the Filament
     * key/value grid can also write, so a half-shaped row is not a hypothetical: a gateway whose
     * `extra` arrived as a string must not reach `array_merge` in the provider.
     */
    private static function normalize(array $g): array
    {
        $method = strtoupper(trim((string) ($g['method'] ?? 'POST')));
        // Read into a local FIRST. `isset(COLORS[$g['color'] ?? ''])` is true for a gateway with no
        // colour at all — '' is a real key here — and the ternary then reached for the key that was
        // not there. A notice-to-exception handler turns that into a 500 on the payment callback.
        $color = (string) ($g['color'] ?? '');

        return [
            'id' => (int) ($g['id'] ?? 0),
            'name' => trim((string) ($g['name'] ?? '')),
            'emoji' => trim((string) ($g['emoji'] ?? '')),
            'color' => array_key_exists($color, self::COLORS) ? $color : '',
            'pay_url' => trim((string) ($g['pay_url'] ?? '')),
            'verify_url' => trim((string) ($g['verify_url'] ?? '')),
            'secret' => (string) ($g['secret'] ?? ''),
            'method' => in_array($method, self::METHODS, true) ? $method : 'POST',
            'extra' => self::pairs($g['extra'] ?? []),
            'headers' => self::pairs($g['headers'] ?? []),
            'proxy' => trim((string) ($g['proxy'] ?? '')),
            'enabled' => (bool) ($g['enabled'] ?? true),
        ];
    }

    /** A string=>string map, whatever shape the column held. */
    private static function pairs(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $key => $value) {
            if (is_string($key) && $key !== '' && (is_string($value) || is_numeric($value))) {
                $out[$key] = (string) $value;
            }
        }

        return $out;
    }

    /** @param  list<array<string,mixed>>  $list */
    private static function nextId(array $list): int
    {
        $ids = array_map(fn (array $g) => (int) ($g['id'] ?? 0), $list);

        return ($ids ? max($ids) : 0) + 1;
    }
}
