<?php

namespace App\Http\Controllers\Bot;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\RunningMode\PreparedUpdate;
use App\Bot\TenantResolver;
use App\Support\TenantContext;
use App\Support\UpstreamOutage;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use SergiX44\Hydrator\Hydrator;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Throwable;

/**
 * Single entry point for every tenant bot (seller + reseller). Telegram calls
 * POST /bot/webhook/{secret}; we resolve the tenant, verify, and dispatch to a
 * per-request Nutgram instance built from that tenant's token.
 */
class WebhookController
{
    public function __construct(private readonly TenantResolver $resolver) {}

    public function __invoke(Request $request, string $secret): Response
    {
        $tenant = $this->resolver->byWebhookSecret($secret);

        abort_if($tenant === null, 404);
        // The shop's own standing: suspended or removed, it is down and says so.
        abort_unless($tenant->isActive() && ! $tenant->isRemoved(), 403, 'Tenant not active');

        // Verify the secret token Telegram echoes back (set during setWebhook) — before anything below
        // answers anybody in this bot's name.
        abort_unless(
            hash_equals((string) $tenant->webhook_secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')),
            403,
            'Invalid webhook secret',
        );

        // isOperational, not isActive: a reseller bot whose PARENT shop is suspended or removed
        // is down too — it sells the parent's servers — though its own row still says `active`. It is
        // answered 200, not 403: a refused update stays queued at Telegram and is retried for a day, and
        // the people writing deserve a word (UpstreamOutage) rather than silence.
        if (! $tenant->isOperational()) {
            $down = UpstreamOutage::downAncestor($tenant);
            abort_if($down === null, 403, 'Tenant not active');
            $update = json_decode($request->getContent(), true);
            if (is_array($update)) {
                UpstreamOutage::answer($tenant, $down, $update);
            }

            return response()->noContent();
        }

        $bot = BotFactory::make($tenant->bot_token, $tenant);
        BotHandlers::register($bot, $tenant);

        // Feed the update from the Laravel request. Nutgram's Webhook mode reads
        // php://input, which Octane/FrankenPHP has already consumed → it blocks.
        // Hydrating from the cached request body and calling processUpdate avoids that.
        $content = $request->getContent();

        if ($content === '') {
            return response()->noContent();
        }

        // Everything below runs INSIDE this tenant's context, which is what makes the global
        // TenantScope narrow customer data to this shop — so a handler that forgets its
        // `where('tenant_id', …)` returns nothing instead of another shop's rows. The callback form
        // restores the previous value in a finally, so a tenant can never outlive its own request
        // and be picked up by the next one in the same Octane worker.
        return TenantContext::for($tenant, function () use ($bot, $tenant, $content) {
            try {
                $raw = json_decode($content, true, flags: JSON_THROW_ON_ERROR);

                /** @var Update $update */
                $update = $bot->getContainer()
                    ->get(Hydrator::class)
                    ->hydrate(Update::class, self::withReachableTap($raw));

                // Replay/duplicate protection: process each update_id at most once.
                // Cache::add is atomic set-if-absent — a re-delivered or forged replay
                // of the same update finds the key present and is acknowledged, not processed.
                // The claim is short and only becomes the hour-long mark once the run is over: a
                // request killed mid-run (a deploy) must let Telegram's redelivery through, or a
                // Stars `successful_payment` is spent with nothing built. A minute: Octane ends any
                // request at 30 seconds, so no live run outlasts it, and a deploy's blink is about one.
                $updateId = $update->update_id ?? null;
                $key = "tg:update:{$tenant->id}:{$updateId}";
                if ($updateId !== null && ! Cache::add($key, true, now()->addMinute())) {
                    return response()->noContent();
                }

                // run(), not processUpdate(): run() calls preflight(), which is what attaches the
                // global middleware registered in BotHandlers::register() to the handlers. Calling
                // processUpdate() directly skipped that step, so the ban gate, the bot master
                // switch, flood control and the stale-button checks were all inert — silently, since
                // a middleware that never runs looks exactly like one whose condition is never met.
                // PreparedUpdate feeds run() the update we already hydrated, so php://input — which
                // Octane has consumed — is still never touched.
                $bot->setRunningMode(new PreparedUpdate($update));
                $bot->run();
            } catch (Throwable $e) {
                report($e); // log, but always 200 so Telegram doesn't retry forever
            }

            if (isset($key, $updateId)) {
                Cache::put($key, true, now()->addHour());
            }

            return response()->noContent();
        });
    }

    /**
     * A tapped message Telegram will no longer show us, kept as an ordinary message.
     *
     * `date: 0` is how Telegram marks one. Nutgram 5 hydrates it as InaccessibleMessage, and then
     * `$bot->messageId()` is null: every screen that edits the message it was tapped on would send an
     * edit with no message_id, and a button on an old message would answer nothing. The chat and the
     * message id are still in the update, which is all an edit needs. 1 still reads as «too old».
     */
    private static function withReachableTap(mixed $raw): mixed
    {
        if (is_array($raw) && ($raw['callback_query']['message']['date'] ?? null) === 0) {
            $raw['callback_query']['message']['date'] = 1;
        }

        return $raw;
    }
}
