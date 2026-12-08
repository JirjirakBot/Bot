<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Support\BotSubscription;
use App\Support\SubscriptionLinks;
use App\Support\Switches;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * The bot-hosted subscription: the panel's own subscription body, relayed unchanged, with the usage
 * headers a VPN client draws its bar from (see BotSubscription).
 *
 * The token in the path is the only credential and it selects exactly one account, so no other
 * account's data is reachable; the tenant is read off that account, never off the request.
 *
 * Every failure is a bare status with a fixed one-line body. Panel hosts, ports, upstream status
 * codes and exception text stay in the server — a customer's client app (or anyone who found the
 * link) learns nothing about the infrastructure behind it. The panel is fetched through
 * SubscriptionLinks::fetchRaw, the same size-capped, redirect-checked, peer-checked fetcher the
 * customer-facing link list uses.
 */
class BotSubscriptionController extends Controller
{
    /** Seconds a relayed body is reused, so a client refreshing in a burst costs the panel one request. */
    private const CACHE_SECONDS = 60;

    public function __invoke(Request $request, string $token): Response
    {
        $account = Account::query()
            ->whereNotNull('sub_token')
            ->where('sub_token', $token)
            ->with(['tenant', 'panel', 'order.plan'])
            ->first();

        // Off for the shop (or no shop, or nothing to relay) reads as «no such link», the same as an
        // unknown token — the difference is not for a caller to learn.
        if ($account === null || $account->tenant === null
            || ! Switches::enabled($account->tenant, BotSubscription::SWITCH)
            || ! BotSubscription::canServe($account)) {
            return $this->plain('Not found', 404);
        }

        $url = trim((string) $account->subscription_url);
        $key = 'botsub:'.$account->id.':'.sha1($url);
        $upstream = Cache::get($key);
        if (! is_array($upstream)) {
            $upstream = SubscriptionLinks::fetchRaw($url, $account->panel, 8, peerCheck: true);
            if ($upstream['body'] !== null && $this->looksLikeAWebPage($upstream)) {
                // A panel answering 200 with its login page is a failure, not a subscription.
                $upstream = ['body' => null, 'error' => SubscriptionLinks::ERR_UNREADABLE, 'content_type' => null, 'content_disposition' => null];
            }
            if ($upstream['body'] !== null) {
                Cache::put($key, $upstream, self::CACHE_SECONDS);
            }
        }

        if ($upstream['body'] === null) {
            return $this->plain('Subscription temporarily unavailable', 502)->header('Retry-After', '60');
        }

        $response = response($upstream['body'], 200)
            ->header('Content-Type', $this->safeContentType($upstream['content_type']))
            ->header('Cache-Control', 'no-store')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('Content-Security-Policy', "sandbox; default-src 'none'");
        if ($upstream['content_disposition']) {
            $response->header('Content-Disposition', $upstream['content_disposition']);
        }
        foreach (BotSubscription::headers($account) as $name => $value) {
            $response->header($name, $value);
        }

        return $response;
    }

    /** @param  array{content_type: ?string, body: ?string}  $upstream */
    private function looksLikeAWebPage(array $upstream): bool
    {
        return str_contains(strtolower((string) $upstream['content_type']), 'text/html')
            || preg_match('/^\s*<(?:!doctype|html)/i', (string) $upstream['body']) === 1;
    }

    /** Only subscription-ish types pass through; anything else (notably text/html) is forced to text/plain. */
    private function safeContentType(?string $type): string
    {
        $base = strtolower(trim(explode(';', (string) $type)[0]));

        return in_array($base, ['text/plain', 'application/octet-stream', 'application/json', 'text/yaml'], true)
            ? (string) $type
            : 'text/plain; charset=utf-8';
    }

    private function plain(string $text, int $status): Response
    {
        return response($text, $status)->header('Content-Type', 'text/plain; charset=utf-8')->header('Cache-Control', 'no-store');
    }
}
