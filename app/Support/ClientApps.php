<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Tenant;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;

/**
 * One-tap install — hands the subscription link straight to a VPN client, instead of asking the
 * customer to copy a URI and then find the «add subscription» screen inside an app they installed
 * five minutes ago.
 *
 * That copy-paste step is where non-technical buyers give up, and it is the single most common
 * reason a paid order turns into a support ticket: the config was delivered correctly, the customer
 * simply could not get it into the client.
 *
 * Why each button points at OUR https endpoint rather than carrying `v2box://…` directly:
 * Telegram only accepts http, https and tg in an inline button's `url` and rejects the entire
 * message with BUTTON_URL_INVALID for anything else — so a scheme URL there does not degrade, it
 * takes the whole config delivery down with it. The endpoint (see InstallRedirectController) is
 * also the only place a fallback can live for the customer who does not have the app yet.
 */
final class ClientApps
{
    /**
     * key => [label, platforms, scheme template]
     *
     * Template placeholders:
     *   {enc}  — the subscription URL, url-encoded (for `?url=` style schemes)
     *   {url}  — the subscription URL, raw (for path-style schemes that append it)
     *   {b64}  — the subscription URL, base64 (Shadowrocket's `sub://` form)
     *   {name} — the service's display name, url-encoded
     *
     * @var array<string,array{0:string,1:string,2:string}>
     */
    public const APPS = [
        'v2rayng' => ['v2rayNG', 'اندروید', 'v2rayng://install-sub?url={enc}'],
        'v2box' => ['V2Box', 'اندروید و آیفون', 'v2box://install-sub?url={enc}&name={name}'],
        // The `#name` fragment is how current Streisand builds label the imported profile; the
        // fragment never reaches the URL it fetches, so an older build simply ignores it.
        'streisand' => ['Streisand', 'آیفون', 'streisand://import/{url}#{name}'],
        'hiddify' => ['Hiddify', 'همه پلتفرم‌ها', 'hiddify://import/{url}'],
        // `add/` takes the subscription URL raw on the path, the way Streisand and Hiddify do —
        // Happ's other schemes (`crypto`, `routing/onadd`) carry payloads this bot does not mint.
        'happ' => ['Happ', 'همه پلتفرم‌ها', 'happ://add/{url}'],
        'shadowrocket' => ['Shadowrocket', 'آیفون', 'sub://{b64}'],
        'clash' => ['Clash Meta', 'اندروید و ویندوز', 'clash://install-config?url={enc}'],
        'singbox' => ['sing-box', 'همه پلتفرم‌ها', 'sing-box://import-remote-profile?url={enc}'],
        'nekobox' => ['NekoBox', 'اندروید', 'sn://subscription?url={enc}'],
        'karing' => ['Karing', 'همه پلتفرم‌ها', 'karing://install-config?url={enc}'],
        // FoXray's import route lives under its own host, `yiguo.dev`, with the profile name as the
        // fragment. Encoded rather than raw: a sub URL carrying its own `?a=1&b=2` would otherwise
        // split into FoXray's parameters.
        'foxray' => ['FoXray', 'آیفون و مک', 'foxray://yiguo.dev/sub/add/?url={enc}#{name}'],
    ];

    /*
     * Not here, and why:
     *  • v2rayN (Windows) registers no URL scheme for importing a subscription — it is added by hand
     *    under «Subscription group» or pasted from the clipboard, so the install page's «کپی لینک»
     *    is the whole hand-off for it.
     *  • Single-config import for a service with no http subscription: every scheme above takes a
     *    URL the app FETCHES (`install-sub?url=`, `import-remote-profile?url=`). Handing one a
     *    `vless://` would need a public URL serving that one config, which this bot does not mint —
     *    and minting one would publish a credential at an address of its own. Those services get the
     *    config itself, as a QR and tap-to-copy text, which every one of these apps scans or pastes.
     */

    /**
     * Shown when a seller has never touched the setting.
     *
     * Deliberately four, not nine: this is a row of buttons under every config the shop ever
     * delivers, and a customer scanning nine app names they don't recognise is worse off than one
     * seeing the two that match their phone. Covers Android, iOS and the cross-platform client.
     */
    public const DEFAULTS = ['v2rayng', 'v2box', 'streisand', 'hiddify'];

    /**
     * Where each app runs, in HelpEntries::PLATFORMS keys — what the connection guide filters on.
     * Kept to what each app's own store page or docs state; an app is left off a platform rather
     * than guessed onto it.
     *
     * @var array<string,list<string>>
     */
    public const PLATFORMS = [
        'v2rayng' => ['android'],
        'v2box' => ['android', 'ios'],
        'streisand' => ['ios'],
        'hiddify' => ['android', 'ios', 'windows', 'macos', 'linux'],
        'happ' => ['android', 'ios', 'windows', 'macos', 'linux'],
        'shadowrocket' => ['ios'],
        'clash' => ['android', 'windows'],
        'singbox' => ['android', 'ios', 'macos'],
        'nekobox' => ['android'],
        'karing' => ['android', 'ios', 'windows', 'macos', 'linux'],
        'foxray' => ['ios', 'macos'],
    ];

    /**
     * Apps whose import scheme was checked against the app's OWN source or documentation
     * (2026-12-05): v2rayNG's manifest and UrlSchemeViewModel (`install-sub?url=`, decoded),
     * Hiddify's URL-scheme page (`import/<url>`, asks before adding), sing-box's client spec
     * (`import-remote-profile?url=`) and NekoBox's manifest (`sn://subscription`). The rest are taken
     * from secondary listings: still offered where the seller enabled them, but never recommended
     * first by the connection guide while a verified one fits the device.
     */
    public const VERIFIED = ['v2rayng', 'hiddify', 'singbox', 'nekobox'];

    /** The guide's preference per device: verified first, then the most common for that device. */
    public const PRIORITY = [
        'android' => ['v2rayng', 'hiddify', 'nekobox', 'singbox', 'v2box', 'happ', 'karing', 'clash'],
        'ios' => ['hiddify', 'singbox', 'streisand', 'v2box', 'happ', 'shadowrocket', 'foxray', 'karing'],
        'windows' => ['hiddify', 'happ', 'karing', 'clash'],
        'macos' => ['hiddify', 'singbox', 'foxray', 'happ', 'karing'],
        'linux' => ['hiddify', 'happ', 'karing'],
    ];

    /** Which store link fits which device: a link to the App Store is no use on Android. */
    private const STORE_PLATFORMS = [
        'v2rayng' => ['android'], 'v2box' => ['ios'], 'streisand' => ['ios'], 'shadowrocket' => ['ios'],
        'clash' => ['android'], 'nekobox' => ['android'], 'foxray' => ['ios', 'macos'],
        // hiddify, happ, singbox, karing: their store link is the project's own page, for every device.
    ];

    /**
     * The shop's enabled apps that run on this device, best first.
     *
     * @return list<string>
     */
    public static function forPlatform(Tenant $tenant, string $platform): array
    {
        $enabled = self::enabled($tenant);

        return array_values(array_filter(self::PRIORITY[$platform] ?? [], fn (string $key) => in_array($key, $enabled, true)));
    }

    /** The store/download page for this app on this device, or null when the known one does not fit. */
    public static function storeFor(string $key, string $platform): ?string
    {
        $fits = self::STORE_PLATFORMS[$key] ?? null;

        return isset(self::STORES[$key]) && ($fits === null || in_array($platform, $fits, true)) ? self::STORES[$key] : null;
    }

    /** Store links, for the customer who taps an app they do not have installed. */
    public const STORES = [
        'v2rayng' => 'https://play.google.com/store/apps/details?id=com.v2ray.ang',
        'v2box' => 'https://apps.apple.com/app/v2box-v2ray-client/id6446814690',
        'streisand' => 'https://apps.apple.com/app/streisand/id6450534064',
        'hiddify' => 'https://hiddify.com/app/',
        'happ' => 'https://www.happ.su/',
        'shadowrocket' => 'https://apps.apple.com/app/shadowrocket/id932747118',
        'clash' => 'https://github.com/MetaCubeX/ClashMetaForAndroid/releases',
        'singbox' => 'https://sing-box.sagernet.org/clients/',
        'nekobox' => 'https://github.com/MatsuriDayo/NekoBoxForAndroid/releases',
        'karing' => 'https://karing.app/',
        'foxray' => 'https://apps.apple.com/app/foxray/id6448898396',
    ];

    /** The app keys this tenant shows, in registry order, ignoring anything no longer in APPS. */
    public static function enabled(Tenant $tenant): array
    {
        $stored = $tenant->branding['install_apps'] ?? null;

        // A seller who turns every app OFF means it — an empty array is a real choice and must not
        // silently fall back to the defaults. Only an absent key is «never configured».
        $keys = is_array($stored) ? $stored : self::DEFAULTS;
        // Strings only: a nested array in there (a bad import, a hand-edited row) made
        // array_intersect() raise «Array to string conversion» — which Laravel turns into an
        // exception — on EVERY delivery and every mini-app load of the shop.
        $keys = array_filter($keys, 'is_string');

        return array_values(array_intersect(array_keys(self::APPS), $keys));
    }

    public static function isEnabled(Tenant $tenant, string $key): bool
    {
        return in_array($key, self::enabled($tenant), true);
    }

    /** The app-scheme URL to hand off to, or null for an unknown app / unusable link. */
    public static function target(string $key, string $subUrl, string $name = ''): ?string
    {
        if (! isset(self::APPS[$key]) || ! str_starts_with($subUrl, 'http')) {
            return null;
        }

        return str_replace(
            ['{enc}', '{url}', '{b64}', '{name}'],
            [
                rawurlencode($subUrl),
                $subUrl,
                // Padding stripped: `=` is legal in a URI but Shadowrocket is the only consumer of
                // this form and reads the unpadded variant everyone else emits too.
                rtrim(base64_encode($subUrl), '='),
                rawurlencode($name !== '' ? $name : 'VPN'),
            ],
            self::APPS[$key][2],
        );
    }

    /**
     * The install buttons for one account's subscription link, or [] when they cannot be offered.
     *
     * Returns nothing (rather than throwing or half-working) in the three cases where the link
     * would be dead on arrival: no public https host configured for this deployment, no
     * subscription URL from the panel, or no `sub_token` on the account — an account provisioned
     * before the token was minted has nothing to key the endpoint on.
     *
     * @return list<InlineKeyboardButton>
     */
    public static function buttons(Account $account): array
    {
        return array_map(
            fn (array $link) => InlineKeyboardButton::make("📲 {$link['label']} ({$link['platforms']})", url: $link['url']),
            self::links($account),
        );
    }

    /**
     * The same hand-offs as data — for the mini app's subscription sheet, which draws its own buttons.
     *
     * The URLs are the https install page, not the app schemes, for the reason the class comment
     * gives and one more: the page is where the store fallback lives, and the mini app opens it with
     * Telegram's openLink, which hands an https URL to the phone's browser and refuses anything else.
     *
     * @return list<array{key:string, label:string, platforms:string, url:string}>
     */
    public static function links(Account $account): array
    {
        $tenant = $account->tenant;
        $token = (string) ($account->sub_token ?? '');
        $sub = (string) ($account->subscription_url ?? '');

        if (! $tenant || $token === '' || ! str_starts_with($sub, 'http') || PublicUrl::base() === '') {
            return [];
        }

        $links = [];
        foreach (self::enabled($tenant) as $key) {
            [$label, $platforms] = self::APPS[$key];
            $links[] = ['key' => $key, 'label' => $label, 'platforms' => $platforms, 'url' => PublicUrl::installLink($key, $token)];
        }

        return $links;
    }
}
