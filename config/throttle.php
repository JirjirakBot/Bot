<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Request budgets for the public endpoints
    |--------------------------------------------------------------------------
    |
    | Every limit here is keyed on an IDENTITY wherever one exists, not on the client IP — because
    | on this bot an IP is almost never one user:
    |
    |  • Mini-app traffic comes from customers' devices, and this shop's customers are largely
    |    behind carrier-grade NAT, so hundreds of unrelated people share one address. An IP bucket
    |    would have them evicting each other, ACROSS tenants.
    |  • Payment callbacks all arrive from a handful of provider IPs (NowPayments, the
    |    shetabit gateways), so every tenant's callbacks share one address by construction.
    |  • The bot webhook is the same story — all of Telegram behind a few IPs — which is why it is
    |    deliberately not throttled at all; a shared bucket there would let one busy shop stall
    |    every other tenant's bot.
    |
    | So each limiter below leads with a per-user / per-payment key, and only falls back to the IP
    | when there is no identity to key on. A generous per-IP backstop still sits behind the
    | mini-app limits so a single host cannot hammer them without limit; raise `miniapp_ip_ceiling`
    | if a large share of a tenant's customers egress through one NAT.
    |
    */

    // Mini-app reads (catalog, services, transactions) — chatty as the user navigates.
    'miniapp_read' => (int) env('THROTTLE_MINIAPP_READ', 120),

    // Mini-app writes — money, orders, uploads, tickets. No human does these at speed.
    'miniapp_write' => (int) env('THROTTLE_MINIAPP_WRITE', 30),

    // Per-IP backstop across ALL mini-app endpoints, for a host rotating fake identities.
    // Sized for a shared NAT, not for one person.
    'miniapp_ip_ceiling' => (int) env('THROTTLE_MINIAPP_IP', 900),

    // Payment callbacks, keyed per PAYMENT — the right granularity for replay, and it keeps one
    // tenant's callback volume off every other tenant's budget.
    'payment_callback' => (int) env('THROTTLE_PAYMENT_CALLBACK', 20),

    // One-tap install hand-off, keyed on the account's sub_token. One customer setting up a few
    // apps across two devices, not a sweep of the token space.
    // One address sweeping many payment ids (callbacks come from a few fixed provider addresses).
    'payment_callback_ip' => (int) env('THROTTLE_PAYMENT_CALLBACK_IP', 600),

    // One address rotating tokens against the reseller API.
    'reseller_api_ip' => (int) env('THROTTLE_RESELLER_API_IP', 1200),

    'install_link' => (int) env('THROTTLE_INSTALL_LINK', 30),
    'bot_sub' => (int) env('THROTTLE_BOT_SUB', 30),
    // Per address, and high on purpose: mobile carriers put thousands of customers behind one IP.
    'bot_sub_ip' => (int) env('THROTTLE_BOT_SUB_IP', 600),

    // WGPanel's event webhook, per panel (a threshold sweep can deliver a burst for one shop).
    'wgpanel_webhook' => (int) env('THROTTLE_WGPANEL_WEBHOOK', 1200),

    // Reseller commerce API, keyed on the panel token. Generous enough for a storefront serving
    // real traffic, bounded so the token is never a free guessing oracle.
    'reseller_api' => (int) env('THROTTLE_RESELLER_API', 300),

];
