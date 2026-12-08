<?php

namespace App\Providers;

use App\Models\Tenant;
use App\Models\TenantAdmin;
use App\Support\PlatformHealth;
use App\Support\TelegramWebAppAuth;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registerRateLimiters();
        $this->stampShopConsoleLogins();
        $this->answerHealthChecksHonestly();
    }

    /**
     * Make `/up` mean «this container can serve a request», not «PHP started».
     *
     * Laravel's health endpoint returns 200 for a booted framework, and the container probe in
     * front of it only opened a TCP socket. Both were true throughout a past outage: the
     * disk filled, Redis refused every write with MISCONF, every Telegram update 500'd — and the
     * app container reported «healthy» for the whole thirty-one minutes, because the port really
     * was open and PHP really had booted. Nothing that was being measured was wrong.
     *
     * Redis is the right and only thing to check here, because on this installation it is not a
     * cache: cache, session AND queue all live in it, so a Redis that cannot be written to is an
     * application that cannot serve anybody. MySQL is deliberately NOT checked — a health probe
     * that opens a database connection every fifteen seconds, on every container, is a load the
     * probe itself would have to be sized for, and the bot degrades far more gracefully without
     * MySQL than without Redis.
     *
     * `DiagnosingHealth` is the framework's own hook for exactly this, so the endpoint keeps its
     * route, its 200/500 contract and its exclusion from the bot's middleware.
     */
    private function answerHealthChecksHonestly(): void
    {
        Event::listen(function (DiagnosingHealth $event): void {
            if ($reason = PlatformHealth::redis()) {
                throw new RuntimeException('redis is not writable: '.$reason);
            }
        });
    }

    /**
     * Record when a shop admin last opened their web panel.
     *
     * The bot's «🌐 پنل وب فروشگاه» screen reports it, and without this it would report «هنوز وارد
     * نشده‌اید» forever — which is worse than saying nothing, because it is the line a seller would
     * read to check whether the credentials they were handed actually work.
     */
    private function stampShopConsoleLogins(): void
    {
        Event::listen(function (Login $event): void {
            if ($event->user instanceof TenantAdmin) {
                $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
            }
        });
    }

    /**
     * Request budgets for the public endpoints, keyed on identity rather than IP.
     *
     * On this bot an IP is almost never one user. Mini-app customers sit behind carrier-grade
     * NAT in their hundreds; payment callbacks all originate from a handful of provider addresses.
     * A per-IP bucket would therefore have unrelated customers — and unrelated TENANTS — evicting
     * one another, turning a security control into an outage. Each limiter below leads with a key
     * that identifies the actual actor, and falls back to the IP only when there is none.
     *
     * See config/throttle.php for the numbers and the reasoning behind each.
     */
    private function registerRateLimiters(): void
    {
        RateLimiter::for('miniapp-read', fn (Request $request) => [
            Limit::perMinute((int) config('throttle.miniapp_read'))->by($this->miniappKey($request)),
            $this->miniappIpCeiling($request),
        ]);

        RateLimiter::for('miniapp-write', fn (Request $request) => [
            Limit::perMinute((int) config('throttle.miniapp_write'))->by($this->miniappKey($request)),
            $this->miniappIpCeiling($request),
        ]);

        // Ticket attachments are plain GETs (an <img> cannot carry initData), so they are keyed on
        // the customer the signed link was minted for — not on the IP, for the CGNAT reason above.
        RateLimiter::for('miniapp-file', fn (Request $request) => [
            Limit::perMinute((int) config('throttle.miniapp_read'))
                ->by($this->miniappFileKey($request)),
            $this->miniappIpCeiling($request),
        ]);

        // Per PAYMENT, not per caller: the providers all call from the same few addresses, so an IP
        // bucket would mean a busy tenant's crypto traffic throttling another tenant's checkout.
        // Keying on the payment is also the natural granularity for replay of a single callback.
        // Per PAYMENT *and caller*. The payment id is sequential and public, so a bucket on the id alone let
        // anybody spend a victim payment's budget and make the provider's genuine IPN answer 429. With the
        // caller in the key an attacker only drains their own bucket; the provider (fixed addresses) keeps
        // its own. A generous per-IP ceiling bounds one host sweeping many ids.
        RateLimiter::for('payment-callback', fn (Request $request) => [
            Limit::perMinute((int) config('throttle.payment_callback'))
                ->by('pay:'.$request->route('payment').':'.$request->ip()),
            Limit::perMinute((int) config('throttle.payment_callback_ip'))->by('pay-ip:'.$request->ip()),
        ]);

        // Variza posts to one address per shop, so the payment is only known from the body. The bucket is the shop
        // AND the caller: this runs before the signature check, so a bucket on the shop alone let anyone post
        // garbage and spend the budget real deliveries (retried at most five times) depend on.
        RateLimiter::for('variza-webhook', fn (Request $request) => Limit::perMinute(
            (int) config('throttle.payment_callback') * 5
        )->by('variza:'.$request->route('tenant').':'.$request->ip()));

        // One-tap install: keyed on the token, which is the account. The link lives in a chat
        // message the customer keeps, so the same token is legitimately opened again on a second
        // phone or after reinstalling an app — but a caller sweeping the token space should be
        // paying per attempt rather than per address.
        RateLimiter::for('install-link', fn (Request $request) => Limit::perMinute(
            (int) config('throttle.install_link')
        )->by('inst:'.$request->route('token')));

        // The bot-hosted subscription: keyed on the token (the account), like the install link, and
        // with a second bucket per address so one caller cannot spread a sweep across tokens.
        RateLimiter::for('bot-sub', fn (Request $request) => [
            Limit::perMinute((int) config('throttle.bot_sub'))->by('botsub:'.$request->route('token')),
            Limit::perMinute((int) config('throttle.bot_sub_ip'))->by('botsubip:'.$request->ip()),
        ]);

        // WGPanel's event webhook, per panel: a sweep can deliver a burst of events for one shop.
        RateLimiter::for('wgpanel-webhook', fn (Request $request) => Limit::perMinute(
            (int) config('throttle.wgpanel_webhook')
        )->by('wgwh:'.$request->route('panel')));

        // Reseller API: the token IS the identity, and one reseller's storefront traffic must not
        // throttle another's just because they share a hosting provider's egress address. Falls
        // back to the IP only when no token was presented at all, so unauthenticated probing is
        // still bounded.
        // Plus a per-IP ceiling: the token bucket alone gave every made-up token a fresh budget, so rotating
        // random tokens could hammer the token lookup without limit.
        RateLimiter::for('reseller-api', fn (Request $request) => [
            Limit::perMinute((int) config('throttle.reseller_api'))
                ->by('rapi:'.($request->bearerToken() ?: $request->header('X-Reseller-Token') ?: $request->ip())),
            Limit::perMinute((int) config('throttle.reseller_api_ip'))->by('rapi-ip:'.$request->ip()),
        ]);
    }

    /**
     * Identify a mini-app caller as "this Telegram user, in this tenant" — VERIFIED identity only.
     *
     * The initData signature is checked here against the shop's own bot token. An unverified id
     * would let anybody forge requests «as» a victim and spend the victim's bucket; a request that
     * does not verify is keyed on the IP instead (and the IP ceiling below backs that up).
     */
    private function miniappKey(Request $request): string
    {
        $slug = (string) $request->route('slug');

        // Unsigned client input: a list where a string belongs falls back to the IP key, not a 500.
        $initData = $request->input('initData');
        $token = is_string($initData) && $initData !== ''
            ? (string) Tenant::where('slug', $slug)->value('bot_token')
            : '';
        $data = $token !== '' ? TelegramWebAppAuth::validate($initData, $token) : null;
        $id = is_array($data) && is_scalar($data['user']['id'] ?? null) ? $data['user']['id'] : null;

        return $id ? "mini:{$slug}:{$id}" : "mini-anon:{$slug}:".$request->ip();
    }

    /** Ticket-file links: keyed on the customer the link was minted for only when the signature holds. */
    private function miniappFileKey(Request $request): string
    {
        $slug = (string) $request->route('slug');

        return $request->hasValidSignature(false) && $request->query('u')
            ? 'mini-file:'.$slug.':'.(int) $request->query('u')
            : 'mini-file-anon:'.$slug.':'.$request->ip();
    }

    /** Backstop for one host rotating fake identities. Sized for a shared NAT, not for one person. */
    private function miniappIpCeiling(Request $request): Limit
    {
        return Limit::perMinute((int) config('throttle.miniapp_ip_ceiling'))->by('mini-ip:'.$request->ip());
    }
}
