<?php

namespace App\Support;

use App\Models\Account;

/**
 * «🔗 اشتراک از طریق ربات» — the subscription link served by the bot itself instead of the panel.
 *
 * A panel's own link carries whatever headers that panel decides to send, and a VPN client reads its
 * usage bar, expiry and refresh rhythm from them (`subscription-userinfo`, `profile-update-interval`,
 * `profile-title`). Serving the link from here lets every panel type show the same, correct usage
 * bar — taken from the account row the bot keeps current — and lets a shop move a service between
 * panels without its customers' links changing.
 *
 * The URL is `/sub/{sub_token}` on the public base; the token is the same unguessable credential the
 * install hand-off uses, so no other account's data can be reached with it. The stored
 * `accounts.subscription_url` is never rewritten: it stays the panel's own link (SubscriptionLinks
 * fetches it, and turning the switch off must give every customer their original link back at once).
 * Only what is HANDED OUT changes, through deliveredUrl().
 *
 * OFF by default (Switches::OFF_BY_DEFAULT): it makes the bot a runtime dependency of every client
 * refresh, so a shop opts in knowing that.
 */
final class BotSubscription
{
    public const SWITCH = 'bot_subscription';

    /** Hours a client waits between refreshes (`profile-update-interval`). */
    public const UPDATE_INTERVAL_HOURS = 2;

    /**
     * The link to hand a customer: the bot-hosted one when the shop turned it on and it can work for
     * this account, otherwise the panel's own — never a link that could only answer 404.
     *
     * "Can work" = a public base URL, a token, and a real panel sub link to relay. An account whose
     * stored link is already bot-hosted (adopted without a panel link) has nothing to relay.
     */
    public static function deliveredUrl(Account $account): ?string
    {
        $own = $account->subscription_url;
        $tenant = $account->tenant;

        if (! $tenant || ! Switches::enabled($tenant, self::SWITCH) || ! self::canServe($account)) {
            return $own;
        }

        return self::urlFor((string) $account->sub_token);
    }

    public static function urlFor(string $token): string
    {
        return PublicUrl::base().'/sub/'.$token;
    }

    /** Is there a panel link to relay, a token to key it on, and a public host to serve it from? */
    public static function canServe(Account $account): bool
    {
        $token = (string) ($account->sub_token ?? '');
        $url = trim((string) $account->subscription_url);

        return $token !== '' && PublicUrl::base() !== ''
            && str_starts_with($url, 'http')
            && SubscriptionLinks::hostAllowed((string) parse_url($url, PHP_URL_HOST), $account->panel);
    }

    /**
     * The headers a client reads, from the account row.
     *
     * `upload` is 0 because the bot stores a single used-traffic figure, not the split; clients sum
     * the two. `total=0` is how clients spell «no cap» and an unset expiry is simply left out, so an
     * account waiting for its first connection shows no end date instead of a wrong one.
     *
     * @return array<string, string>
     */
    public static function headers(Account $account): array
    {
        $total = $account->data_limit_gb ? (int) round((float) $account->data_limit_gb * 1073741824) : 0;
        $info = 'upload=0; download='.max(0, (int) $account->used_traffic_bytes).'; total='.$total;
        if ($account->expires_at) {
            $info .= '; expire='.$account->expires_at->getTimestamp();
        }

        $title = trim(($account->tenant?->brandName() ?? '').' '.$account->displayName());

        return [
            'subscription-userinfo' => $info,
            'profile-update-interval' => (string) self::UPDATE_INTERVAL_HOURS,
            'profile-title' => 'base64:'.base64_encode($title !== '' ? $title : 'VPN'),
        ];
    }
}
