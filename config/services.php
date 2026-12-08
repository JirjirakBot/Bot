<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'telegram' => [
        // Outbound proxy for reaching api.telegram.org (e.g. http://host:port or socks5://host:port).
        'proxy' => env('TELEGRAM_PROXY'),
        // Public base URL Telegram calls back to (e.g. your tunnel or reverse-proxy URL).
        'webhook_base_url' => env('TELEGRAM_WEBHOOK_BASE_URL', env('APP_URL')),
        // Fleet-wide bulk-send pace, messages/second per tenant (Telegram's ceiling is ~30).
        // Shared by every queue worker via the cache, so scaling workers does not cause 429s.
        'broadcast_rate' => (int) env('TELEGRAM_BROADCAST_RATE', 28),
        // The prize wheel's turning reel (LotterySpinRevealJob). Off only in the test suite, whose
        // taps read a spin's result straight off the tap; each shop has its own switch on top.
        'lottery_animation' => (bool) env('LOTTERY_ANIMATION', true),
        // Seconds a signed Mini-App initData stays valid. It is the credential for the whole
        // mini-app API and cannot be revoked, so this window bounds what a leaked one is worth.
        'miniapp_max_age' => (int) env('TELEGRAM_MINIAPP_MAX_AGE', 10800),
        // HTTP timeout for Telegram API calls. Nutgram's own default is 5s, which is not enough
        // here: the route to api.telegram.org is slow and intermittent, and uploading a receipt
        // photo is a multipart request of a few hundred KB. Too low and uploads are cut off
        // mid-flight; the callers that matter now retry on the queue rather than losing the work.
        'timeout' => (int) env('TELEGRAM_TIMEOUT', 30),
        // Seconds a WEB request may run before PHP kills it. Null reads PHP's own
        // `max_execution_time` (30 under FrankenPHP; 0 — no limit — in a queue worker). Telegram
        // calls made inside a request are held to what is left of this, so a hanging Telegram ends
        // in an exception the webhook can answer 200 to instead of a fatal. See RequestBudget.
        'request_limit' => env('TELEGRAM_REQUEST_LIMIT'),
        // Seconds one send may spend WAITING on the rate gate and 429 back-off before it gives
        // up. Null means "decide from context": generous in a queue worker, ~2s inside a web
        // request, because a sleeping request holds an Octane worker and starves the pool.
        // Set it only to tune or to reproduce a stall in a test — see TelegramSender::waitBudget().
        'wait_budget' => env('TELEGRAM_WAIT_BUDGET'),
    ],

    /*
    | Crypto rails. Each value is a FALLBACK for a tenant that has not set its own in
    | payment_config; the per-tenant value always wins.
    |
    | These belong in config, not in an env() call at the point of use. The production entrypoint
    | runs `php artisan config:cache`, after which env() returns null outside config files — so the
    | FX fallback resolved to 0.0, `max($rate, 1)` turned that into a rate of ONE, and a tenant who
    | enabled crypto without setting a rate had a 500,000-Toman order invoiced as 500,000 USDT.
    | It behaved correctly in development, where the config is not cached, and only broke in
    | production.
    */
    // NO merchant_id / api_key here, deliberately — the same rule Plisio shipped with, applied to
    // the two rails that predate it. A server-wide crypto key is a way for a shop that configured
    // nothing to take its customers' money into the SERVER OPERATOR'S account: the checkout
    // succeeds, the customer is happy, and the seller finds out at settlement. Every shop enters its
    // own key in «تنظیمات پرداخت» and a shop without one is not offered the rail.
    'cryptomus' => [
        'usdt_irt_rate' => (float) env('USDT_IRT_RATE', 90000),
    ],

    'nowpayments' => [
        'usd_irt_rate' => (float) env('USD_IRT_RATE', 60000),
    ],

    /*
    | Plisio. NO api_key here, deliberately — every shop enters its own in the bot.
    |
    | The two rails above keep a server-wide fallback for historical reasons, and it is a trap on an
    | install that hosts other people's reseller bots: a seller who switches the rail on without pasting a
    | key takes their customers' money into the SERVER OPERATOR's account, with a successful
    | checkout and nobody any the wiser. CryptoRailScreen exists largely to shout about that. Plisio
    | is new enough to have no single-tenant installs to keep working, so it simply cannot happen —
    | no key on the tenant means no invoice, which is the failure a seller can see and fix.
    |
    | Only the FX floor lives here: the last resort for converting Toman to USD when a shop has set
    | no rate AND the market scrape has never run. Not a credential, and the same figure the other
    | rails fall back to.
    */
    'plisio' => [
        'usd_irt_rate' => (float) env('USD_IRT_RATE', 60000),
    ],

    /*
    | Nobitex's public market data — the TON price in rials (TonMarket). No key: the endpoint is
    | public. Configurable only because Nobitex has moved its API host before (api → apiv2).
    */
    'nobitex' => [
        'base' => env('NOBITEX_API_BASE', 'https://apiv2.nobitex.ir'),
    ],

    /*
    | Wallex and Bitpin — with Nobitex, the three tether books the dollar rate is read from
    | (TetherMarket). Public endpoints, no key; configurable for the same reason Nobitex is.
    */
    'wallex' => [
        'base' => env('WALLEX_API_BASE', 'https://api.wallex.ir'),
    ],
    'bitpin' => [
        'base' => env('BITPIN_API_BASE', 'https://api.bitpin.ir'),
    ],

    'panels' => [
        // SSRF protection: block panel URLs that resolve to private/loopback/link-local
        // IPs. Keep FALSE for self-hosted setups whose panels live on the internal network
        // (e.g. http://3x-ui:2053); set TRUE when untrusted resellers can add panels.
        'block_private_hosts' => (bool) env('PANELS_BLOCK_PRIVATE_HOSTS', false),
        // Refuse a panel address whose host does not resolve, at the moment it is typed. Off only
        // for a box whose own resolver cannot be trusted (PanelUrlValidator).
        'resolve_hosts' => (bool) env('PANELS_RESOLVE_HOSTS', true),
    ],

];
