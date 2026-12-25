<?php

namespace App\Bot;

use App\Bot\Kernel\BackTrail;
use App\Bot\Kernel\EditFallback;
use App\Bot\Kernel\PrivateOnlyButtons;
use App\Bot\Kernel\PromptReply;
use App\Bot\Kernel\ReplyMirror;
use App\Bot\Kernel\SyntheticTap;
use App\Bot\Kernel\TypedShortcut;
use App\Models\Tenant;
use App\Support\ChatScope;
use App\Support\LatinDigits;
use App\Support\PremiumEmoji;
use App\Support\RequestBudget;
use App\Support\SecretScrubber;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use SergiX44\Nutgram\Configuration;
use SergiX44\Nutgram\Nutgram;
use Throwable;

/**
 * Builds a Nutgram instance, routing outbound API calls through an optional proxy
 * (needed when the host can't reach api.telegram.org directly, e.g. from Iran).
 */
class BotFactory
{
    /**
     * One Guzzle handler stack for the whole process, shared by every Nutgram this factory builds.
     *
     * Each Nutgram constructs its own Guzzle client, and a fresh client means a fresh curl handle
     * pool — so a new TCP connection and TLS handshake to api.telegram.org (or the proxy) for every
     * webhook update. That handshake dominated the cost of replying to a customer, and under
     * Octane, where the process survives between requests, it was pure waste.
     *
     * The connection pool lives inside the handler, so sharing the handler is what makes the
     * connection persist across instances. It is shared across TENANTS too, which is correct: the
     * bot token travels in the request path, not the connection, so every tenant is talking to the
     * same host.
     *
     * Safe as a static because PHP execution is serialised per worker under both FrankenPHP worker
     * mode and FPM — no two requests touch this pool at the same instant.
     */
    private static ?HandlerStack $handler = null;

    /** Seconds a call made inside a web request may spend connecting, where the caller set none. */
    private const WEB_CONNECT_TIMEOUT = 8.0;

    /**
     * Test seam: when set, make() delegates to this builder instead of constructing a real
     * Nutgram. Tests use it to inject Nutgram::fake() so scheduled commands never hit the
     * network. Null in production.
     *
     * Handed the tenant as well as the token, so a test can build the bot the way make() does —
     * with the outgoing normalizers reading that shop's settings.
     *
     * @var (\Closure(string, ?Tenant): Nutgram)|null
     */
    private static ?\Closure $factory = null;

    /** Override how instances are built (tests only); pass null to restore the real builder. */
    public static function fakeUsing(?\Closure $factory): void
    {
        self::$factory = $factory;
    }

    /** Drop the shared connection pool (tests, and a worker that must not reuse a stale socket). */
    public static function flushConnections(): void
    {
        self::$handler = null;
    }

    /**
     * The Guzzle stack every bot sends through: Guzzle's defaults plus the token scrubber.
     *
     * Every Telegram URL carries the bot token in its path, and a transport error quotes the URL it
     * failed on — «Operation timed out … for https://api.telegram.org/bot<id>:<secret>/sendMessage», or
     * a 404 on `…/file/bot<token>/…`. Nutgram redacts a ConnectException only, so every other failure
     * reached report(), orders.meta and the admin's chat with the token in it. Unshifted, so it is the
     * OUTERMOST layer (Guzzle calls the first entry first) and sees every error the stack produces,
     * including the 4xx that http_errors raises — pushed, it would sit inside that and miss it.
     *
     * The exception is scrubbed IN PLACE — same class, code, request and response — because callers
     * catch by class, and Nutgram turns a 400/429 into a TelegramException from the response it finds
     * on the exception. Only the text changes.
     *
     * The second layer is the innermost one and holds a call made inside a web request to the time
     * that request has left (RequestBudget): its timeout is cut to the remainder, and with nothing
     * left the call is refused as a connection failure — the same exception a dead Telegram gives,
     * which every caller already handles — instead of running the request into PHP's own limit.
     *
     * @param  callable|null  $handler  the transport underneath; tests pass a mock, production the default
     *
     * @internal public for the tests
     */
    public static function handlerStack(?callable $handler = null): HandlerStack
    {
        $stack = HandlerStack::create($handler);
        $stack->push(static fn (callable $handler): callable => static function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $remaining = RequestBudget::remaining();
            if ($remaining === null) {
                return $handler($request, $options);
            }
            if ($remaining < RequestBudget::MIN_CALL) {
                return Create::rejectionFor(new ConnectException(
                    'Telegram call not started: the web request has no time left for it', $request,
                ));
            }

            $timeout = (float) ($options['timeout'] ?? 0);
            $options['timeout'] = $timeout > 0 ? min($timeout, $remaining) : $remaining;
            $connect = (float) ($options['connect_timeout'] ?? 0);
            $options['connect_timeout'] = min($connect > 0 ? $connect : self::WEB_CONNECT_TIMEOUT, $options['timeout']);

            return $handler($request, $options);
        }, 'request_budget');
        $stack->unshift(static fn (callable $handler): callable => static function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            try {
                $promise = $handler($request, $options);
            } catch (Throwable $e) {
                throw SecretScrubber::throwable($e);
            }

            return $promise->then(null, static fn (mixed $reason) => Create::rejectionFor(
                $reason instanceof Throwable ? SecretScrubber::throwable($reason) : $reason,
            ));
        }, 'scrub_bot_token');

        return $stack;
    }

    /**
     * @param  Tenant|null  $tenant  the shop this bot speaks for, when the caller knows it.
     *
     * Optional only because a few callers genuinely have a bare token and nothing else — disarming
     * a webhook for a token being replaced, or the provisioner checking a token before any tenant
     * exists to own it. Everything that IS speaking for a shop should pass it: it is what lets the
     * outgoing normalizer know whether this shop may send premium emoji, and the token cannot be
     * used to find out, because tenants.bot_token is encrypted and therefore unsearchable.
     */
    public static function make(string $token, ?Tenant $tenant = null): Nutgram
    {
        if (self::$factory !== null) {
            return (self::$factory)($token, $tenant);
        }

        $proxy = config('services.telegram.proxy');

        $clientOptions = ['handler' => self::$handler ??= self::handlerStack()];
        if ($proxy) {
            $clientOptions['proxy'] = $proxy;
        }

        // Nutgram defaults to a FIVE second client timeout, which is far too tight for this
        // deployment. Reaching api.telegram.org from Iran is slow and intermittent even with a
        // proxy, and a receipt photo is a multipart upload of a few hundred kilobytes — so the
        // default was cutting off mid-upload and the caller's `report($e)` swallowed it. That is
        // how a customer's payment receipt could be stored and then never shown to anyone.
        $bot = new Nutgram($token, new Configuration(
            clientTimeout: max(5, (int) config('services.telegram.timeout', 30)),
            clientOptions: $clientOptions,
        ));

        // Premium (custom) emoji, for every send this process makes.
        //
        // Hung here rather than at the ~630 call sites because the rule is not «this screen supports
        // premium emoji» but «the Telegram API does, in these fields and not those». A screen that
        // knows about it is a screen that can forget, and the ones that forget are the ones that
        // print `<tg-emoji …>` at a customer. See PremiumEmoji for what the normalizer decides.
        //
        // The second normalizer keeps a topic id inside the chat it came from. Nutgram fills the
        // omitted parameters of every send from the CURRENT update, so a handler that names a
        // different `chat_id` still inherited the thread id of the chat the admin was standing in —
        // and Telegram refused the send with «message thread not found», which the bot then reported
        // to the seller as «the customer has blocked us». See ChatScope.
        //
        // ONE registration, deliberately: beforeApiRequest ASSIGNS its slot rather than appending, so
        // a second call would silently replace the first and take the emoji normalizer out of the
        // send path entirely. All of them run here, in order.
        self::normalizeOutgoing($bot, $tenant);

        return $bot;
    }

    /**
     * Hang this application's outgoing-request normalizers on a bot.
     *
     * Public and separate from make() so a bot built any other way gets the same treatment — the test
     * suite drives Nutgram::fake() through BotHandlers directly, and a rule enforced only inside
     * make() is a rule no test can see. Every normalizer shares the single beforeApiRequest slot.
     */
    public static function normalizeOutgoing(Nutgram $bot, ?Tenant $tenant = null): void
    {
        $bot->beforeApiRequest(function (Nutgram $bot, array $request, string $endpoint) use ($tenant): array {
            $request = PremiumEmoji::normalizeRequest($request, $endpoint, $tenant);
            // After the emoji, so a tag's fallback glyph and the text around it are final — and
            // before EditFallback, so a re-sent edit carries the same digits as the original.
            $request = LatinDigits::normalizeRequest($request, $tenant);
            $request = ChatScope::normalizeRequest($request, $bot);

            // Third: while a bottom-menu tap is being served, an inline button the bottom keyboard is
            // already carrying is not drawn again. A no-op at every other moment — see ReplyMirror.
            $request = ReplyMirror::normalizeRequest($request);

            // A mini-app button in a group makes Telegram refuse the whole message. See PrivateOnlyButtons.
            $request = PrivateOnlyButtons::normalizeRequest($request, $bot);

            // A step prompt that says «-» clears its field gets a button that sends the «-». Before
            // PromptReply, so the reply field it opens is set on the keyboard that goes out. See TypedShortcut.
            $request = TypedShortcut::normalizeRequest($request, $endpoint, $bot, $tenant);

            // A wizard question sent as a new message opens the reply field by itself. Sends only:
            // Telegram refuses to change `force_reply` on an edit. See PromptReply.
            $request = PromptReply::normalizeRequest($request, $endpoint);

            // Looks, never changes: while a notification button's screen is being drawn, this is
            // what notices a screen that answered with nothing but an alert — which the sentinel
            // callback id cannot deliver — so the tap can put that sentence in the anchor instead
            // of leaving a «⏳ …» that never becomes anything. See SyntheticTap.
            $request = SyntheticTap::watch($request, $endpoint);

            // «🔙» back along the path the chat really took, when the screen was opened from somewhere
            // its own back does not go. After the mirror (so it sees the buttons that are really
            // drawn) and before EditFallback (so a re-sent edit carries the same buttons). See BackTrail.
            $request = BackTrail::normalizeRequest($request, $endpoint, $bot, $tenant);

            // Last, so what it keeps is what actually went out: the payload of an `editMessageText`,
            // ready to be re-sent as a new message if Telegram refuses to edit a message that has
            // been sitting in somebody's chat for more than two days. See EditFallback.
            return EditFallback::remember($request, $endpoint);
        });

        // …and the handler that uses it. Registered beside the normalizer because the two are one
        // mechanism: remembering the request is useless without the recovery, and the recovery has
        // nothing to send without the request.
        EditFallback::install($bot);

        // The id of a message just sent, so the trail knows which message its next tap comes from.
        // ONE registration, like the normalizer above: the slot is assigned, not appended.
        $bot->afterApiRequest(fn (Nutgram $bot, mixed $json): mixed => BackTrail::afterResponse($json));
    }
}
