<?php

namespace App\Support;

use App\Bot\BotFactory;
use App\Models\Tenant;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Command\MenuButtonCommands;
use SergiX44\Nutgram\Telegram\Types\Command\MenuButtonWebApp;
use SergiX44\Nutgram\Telegram\Types\WebApp\WebAppInfo;
use Throwable;

/**
 * The blue button beside the message box — pointed at THIS shop's mini-app, by this shop's bot.
 *
 * Telegram keeps one default menu button per bot, and until now nothing in this application ever set
 * it. So it was whatever had been typed into BotFather, which when one install runs several shops from
 * one codebase means the URL of whichever shop was configured there last: a customer of one seller
 * tapped «Bot» and opened another seller's storefront. Nothing in the bot could explain that, because
 * nothing in the bot had said it.
 *
 * Set at webhook-arming time, which is the moment a bot becomes THIS tenant's bot — the same call that
 * decides which shop its updates belong to, so the two cannot disagree.
 *
 * A shop with no public HTTPS base, or no slug, has no mini-app to open; those get the ordinary
 * commands button rather than being left pointing at someone else's. That is the whole reason this
 * writes in both directions instead of only when there is a URL.
 */
final class BotMenuButton
{
    /**
     * What the button says — short, and in Latin script on purpose.
     *
     * Telegram does not draw this button above the composer, it draws it INSIDE the composer row, to
     * the left of the field the customer types in. Whatever is in here therefore shares one line with
     * the message field, and a right-to-left label shares it badly: the button's text is laid out
     * from the right, the field's own hint from the left, and on Android and Desktop the two ran into
     * each other so the label appeared to be sitting on top of the typing box. «مینی‌اپ» also carries
     * a zero-width non-joiner, which is width the client accounts for and the reader cannot see.
     *
     * A three-letter Latin word is laid out left-to-right like the rest of the composer, needs no
     * bidi resolution against its neighbour, and is read the same by every customer of every shop.
     * Kept this short for a second reason too: Telegram truncates hard at the width of the field.
     */
    public const LABEL = 'App';

    /**
     * This tenant's mini-app URL, or null when it has none to advertise.
     *
     * Delegated to MiniApp, which is also what the page controller and its API ask — and that is the
     * whole correction here. This used to check only for a public HTTPS base, while the controller
     * 404s any shop that has switched «🚀 مینی‌اپ» off in its menu layout. A shop that had opted out
     * therefore got a «مینی‌اپ» button beside the message box, for every customer, opening a 404.
     */
    public static function url(Tenant $tenant): ?string
    {
        return MiniApp::url($tenant);
    }

    /**
     * Apply it for a tenant from anywhere, including inside a handler.
     *
     * A fresh bot, deliberately: `setChatMenuButton` fills `chat_id` from the current update, so
     * calling it while one is in flight sets the button for THAT chat and leaves every other customer
     * on the old one. A bot built for the token has no update behind it, so the write lands on the
     * bot's default — which is the thing being changed.
     */
    public static function applyFor(Tenant $tenant): bool
    {
        $token = trim((string) $tenant->bot_token);

        if ($token === '') {
            return false;
        }

        try {
            return self::apply(BotFactory::make($token, $tenant), $tenant);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Point this bot's menu button at this tenant's mini-app (or clear it back to commands).
     *
     * Must be called with NO update in flight — webhook arming, provisioning, the artisan command.
     * `setChatMenuButton` fills `chat_id` from the current update when it is omitted, and it is filled
     * with `??=`, so inside a handler there is no way to say «the bot's default»: it would set the
     * button for one chat and leave every other customer on the old one.
     *
     * Never throws: this is cosmetic next to what its callers are doing, and a bot that failed to get
     * a menu button still sells.
     */
    public static function apply(Nutgram $bot, Tenant $tenant): bool
    {
        try {
            $url = self::url($tenant);

            // `new`, not ::make(): these two types carry constructors rather than the static factory
            // most Nutgram types have, and ::make() on them is a fatal error at runtime.
            $bot->setChatMenuButton(menu_button: $url === null
                ? new MenuButtonCommands
                : new MenuButtonWebApp(text: self::LABEL, web_app: WebAppInfo::make(url: $url)));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
