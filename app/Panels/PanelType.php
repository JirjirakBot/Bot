<?php

namespace App\Panels;

/**
 * The panel types this bot supports, named once.
 *
 * There were FOUR hand-maintained lists of these: the add-panel picker's buttons, the price-tier
 * picker's buttons, PANEL_TYPES for validation, and PANEL_TYPES_WITH_LOGIN. PanelConformanceTest exists
 * because they drift, and its docblock records what drifting cost: `marzneshin` was added to the
 * factory, to the validation list and to the setup hints, every test passed — and no seller could
 * select it, because the picker was a hardcoded row of buttons nobody remembered to extend.
 *
 * A test that greps for the literal `'paneltype:marzneshin'` catches that, but only ever after the fact.
 * Deriving both pickers from this list is what makes the gap impossible: adding an adapter here gives
 * it a button in every chooser at once.
 *
 * PanelAdapterFactory stays the authority on what can actually be BUILT, and a conformance test asserts
 * these keys match its match arms exactly — so this list cannot claim a type the factory cannot make,
 * nor miss one it can.
 */
final class PanelType
{
    /**
     * value => the label a seller sees. Order is the order the buttons are drawn, two per row.
     *
     * @var array<string,string>
     */
    public const LABELS = [
        '3x-ui' => '3x-ui (سنایی)',
        'alireza' => 'x-ui (علیرضا)',
        'marzban' => 'مرزبان',
        'pasarguard' => 'PasarGuard',
        'marzneshin' => 'مرزنشین',
        's-ui' => 'S-UI',
        'rebecca' => 'Rebecca (ربکا)',
        'hiddify' => 'هیدیفای',
        'vpn-ui' => 'VPN-UI (چندپروتکلی)',
        'wgdashboard' => 'WGDashboard (وایرگارد)',
        'wgpanel' => 'WGPanel جیرجیرک',
        'nexora' => 'Nexora (نکسورا)',
        'remnawave' => 'Remnawave (رم‌ناوه)',
        'mikrotik' => 'MikroTik (یوزرمنیجر)',
        'ibsng' => 'IBSng (آی‌بی‌اس‌ان‌جی)',
        'wgmate' => 'WG-Mate (وایرگارد)',
        'ovira' => 'Ovira (اویرا)',
    ];

    /**
     * Types whose ONLY credential is an API token — the add-panel wizard asks for it instead of a
     * username and password, and the panel card shows it instead of a login.
     *
     * @var list<string>
     */
    public const TOKEN_ONLY = ['3x-ui', 'wgdashboard', 'nexora', 'remnawave', 'wgmate', 'ovira'];

    /**
     * Types whose credentials are a username and password rather than an API token.
     *
     * 3x-ui is the exception: it issues a long-lived token, so its wizard is a step shorter.
     *
     * @var list<string>
     */
    public const WITH_LOGIN = ['alireza', 'pasarguard', 'marzban', 'marzneshin', 's-ui', 'rebecca', 'vpn-ui', 'wgpanel', 'mikrotik', 'ibsng'];

    /**
     * Login-shaped types whose «username» and «password» are an API key's id and secret — WGPanel
     * signs every request with them (WgPanelAdapter), so the two wizard steps ask for those instead.
     *
     * @var list<string>
     */
    public const KEY_PAIR = ['wgpanel'];

    public static function keyPair(string $type): bool
    {
        return in_array($type, self::KEY_PAIR, true);
    }

    /**
     * Types whose credentials may be an API token INSTEAD of a username and password.
     *
     * Distinct from «3x-ui, which only has a token»: a PasarGuard operator may hold either, and the
     * two are not interchangeable in what they can do — an API key (`pg_key_…`, sent as `X-Api-Key`;
     * see PasarGuardAdapter::authenticated) can be scoped and revoked on its own, an admin login is
     * the older route. (`hmd_s_` SERVICE tokens are Heimdall's, the 3x-ui fork, not PasarGuard's.) The adapter has always preferred `panels.token` when
     * one is set (see PasarGuardAdapter::token); until now the add-panel wizard had no way to set
     * one, so a seller with only a key could not add their panel at all.
     *
     * @var list<string>
     */
    public const TOKEN_ALTERNATIVE = ['pasarguard'];

    /**
     * Types whose accounts take their volume and length from a plan prepared ON the panel (an IBSng group),
     * not from the order — the adapter can create, read and delete, and nothing the panel's web pages the bot
     * drives lets it change a running account. Renewals, extra volume/days and custom builds are therefore
     * never offered on them (Panel::renewable(), sellsExtraGb(), sellsExtraDays(), sellsCustom()).
     *
     * @var list<string>
     */
    public const FIXED_PLAN = ['ibsng'];

    public static function fixedPlan(string $type): bool
    {
        return in_array($type, self::FIXED_PLAN, true);
    }

    /** May this type authenticate with an API token at all? */
    public static function acceptsToken(string $type): bool
    {
        return self::tokenOnly($type) || in_array($type, self::TOKEN_ALTERNATIVE, true);
    }

    /** Is an API token this type's only way in? */
    public static function tokenOnly(string $type): bool
    {
        return in_array($type, self::TOKEN_ONLY, true);
    }

    /** Does this type offer a CHOICE between a token and a login? */
    public static function tokenOrLogin(string $type): bool
    {
        return in_array($type, self::TOKEN_ALTERNATIVE, true);
    }

    /**
     * How many steps the add-panel wizard runs for a type — the number the progress line counts to.
     *
     * Three shapes, and the third is why this is a method rather than `$type === '3x-ui' ? 4 : 5`
     * written out at each of the three places that used to ask. Hiddify needs no credential step at
     * all: its admin link carries the host, the secret proxy path and the API key in one string, so
     * asking for them separately would be asking a seller to take their own URL apart.
     */
    public static function wizardSteps(string $type): int
    {
        return match ($type) {
            'hiddify' => 3,     // name → admin link
            '3x-ui', 'wgdashboard', 'nexora', 'remnawave', 'wgmate', 'ovira' => 4,       // name → url → token
            default => 5,       // name → url → username → password
        };
    }

    /**
     * Types whose duration is a whole number of DAYS and cannot express hours.
     *
     * Hiddify stores `package_days` counted from a date, so a five-hour trial or a twelve-hour
     * emergency config is rounded up to one day by the adapter — the panel's limitation, not the
     * adapter's. It matters outside the adapter because the shop QUOTES the duration before the
     * account exists: a test screen offering «۵ ساعت» on a server that will hand out a day is
     * telling the customer something the panel is about to contradict.
     */
    public static function wholeDaysOnly(string $type): bool
    {
        return $type === 'hiddify';
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys(self::LABELS);
    }

    public static function label(string $type): string
    {
        return self::LABELS[$type] ?? $type;
    }

    public static function supported(string $type): bool
    {
        return isset(self::LABELS[$type]);
    }

    public static function needsLogin(string $type): bool
    {
        return in_array($type, self::WITH_LOGIN, true);
    }
}
