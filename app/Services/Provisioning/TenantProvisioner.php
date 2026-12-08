<?php

namespace App\Services\Provisioning;

use App\Bot\BotFactory;
use App\Jobs\ArmTenantBotJob;
use App\Models\Tenant;
use App\Support\BotMenuButton;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Command\BotCommand;
use Throwable;

/**
 * Keeps a tenant's bot connected to this server: arms and disarms its Telegram webhook. Used by the
 * shop-settings page, the first-install shop creation and the retry job.
 */
class TenantProvisioner
{
    /** Did Telegram fail to ANSWER — a timeout, a dropped connection, a 5xx, a 429 — rather than say no? */
    private static function unanswered(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof ConnectException
                || $cause instanceof ConnectionException
                || ($cause instanceof TelegramException && ($cause->getCode() >= 500 || $cause->getCode() === 429))
                || preg_match('/cURL error \d+:/', $cause->getMessage()) === 1
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Point an EXISTING tenant's bot at this server, filling in whatever the caller left blank.
     *
     * Every way a bot gets connected ends here, so a token that is saved is also a bot that Telegram
     * has been told to deliver to — `bot:set-webhook` is only the manual retry.
     *
     * Also fills the two fields the panel lets you omit:
     *  - `webhook_secret`, which the panel treats as optional. Blank means the webhook URL has no
     *    path segment to resolve, so every update 404s.
     *  - `bot_username`, which nothing in the panel asks for but the payment callback needs to send a
     *    buyer back to the shop (`https://t.me/{bot_username}`) — blank there and a customer who has
     *    just paid gets a bare status page instead of the bot.
     * Telegram is asked for the username anyway to validate the token, so both come for free.
     *
     * Never throws: the tenant row is already saved by the time a Filament page calls this, so a bad
     * token has to surface as a message, not a 500 that hides the record that was just created.
     *
     * `unanswered` separates the two failures that look alike from here and are opposites to the
     * person reading them: Telegram said no (a dead token — nothing will change until a human sends
     * another) and Telegram said nothing (try again in a minute; the token is fine).
     *
     * @return array{ok: bool, username: string|null, error: string|null, unanswered: bool}
     */
    public function armTenantBot(Tenant $tenant): array
    {
        $token = trim((string) $tenant->bot_token);

        if ($token === '') {
            return ['ok' => false, 'username' => null, 'error' => 'no_token', 'unanswered' => false];
        }

        if (self::publicBaseUrl() === '') {
            return ['ok' => false, 'username' => null, 'error' => 'no_base_url', 'unanswered' => false];
        }

        try {
            $bot = BotFactory::make($token);
            $me = $bot->getMe();
        } catch (Throwable $e) {
            report($e);

            return ['ok' => false, 'username' => null, 'error' => $e->getMessage(), 'unanswered' => self::unanswered($e)];
        }

        $changes = [];
        if (trim((string) $tenant->webhook_secret) === '') {
            $changes['webhook_secret'] = Str::random(40);
        }
        if (($me->username ?? '') !== '' && $tenant->bot_username !== $me->username) {
            $changes['bot_username'] = $me->username;
        }
        if ($changes) {
            $tenant->forceFill($changes)->save();
        }

        $secret = (string) $tenant->webhook_secret;

        $failure = null;
        if (! $this->applyWebhook($bot, $secret, $tenant, $failure)) {
            return [
                'ok' => false, 'username' => $me->username ?? null, 'error' => 'set_webhook_failed',
                'unanswered' => $failure !== null && self::unanswered($failure),
            ];
        }

        // A freshly minted secret may already have a negative lookup cached against it (the resolver
        // remembers misses for five minutes too), which would 404 the bot's first updates.
        $this->forgetSecretCache($secret);

        return ['ok' => true, 'username' => $me->username ?? null, 'error' => null, 'unanswered' => false];
    }

    /**
     * Arm the bot now, and if Telegram does not answer, keep asking after the caller has gone.
     *
     * Every path that reconnects a bot ends here: a token change, a reactivation, a renewal, the
     * «اتصال مجدد وبهوک» buttons. Without the second half each of them had the same hole — one
     * unanswered call left a shop with a stored token and no webhook, looking fine in every list
     * and answering nobody, until a person noticed and asked again.
     *
     * Only silence is retried. A token Telegram REFUSES will be refused in five minutes too.
     *
     * @return array{ok: bool, username: string|null, error: string|null, unanswered: bool, queued: bool}
     */
    public function armOrFinishLater(Tenant $tenant): array
    {
        $armed = $this->armTenantBot($tenant);
        $queued = false;

        if (! $armed['ok'] && $armed['unanswered']) {
            ArmTenantBotJob::dispatch((int) $tenant->id, ArmTenantBotJob::fingerprint((string) $tenant->bot_token))
                ->delay(now()->addSeconds(60));
            $queued = true;
        }

        return [...$armed, 'queued' => $queued];
    }

    /**
     * Stop Telegram delivering to a bot this server no longer owns — the token was replaced on an
     * existing tenant. Without it the old bot keeps its webhook pointed at the same secret and goes
     * on answering that shop's customers in the new bot's place.
     */
    public function disarmBot(string $token): void
    {
        if (trim($token) === '') {
            return;
        }

        try {
            BotFactory::make($token)->deleteWebhook();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** The public host Telegram must reach us on; '' when nothing is configured. */
    public static function publicBaseUrl(): string
    {
        return rtrim((string) config('services.telegram.webhook_base_url'), '/');
    }

    /** @param-out Throwable|null $failure what Telegram (or the wire) answered with, when it failed */
    private function applyWebhook(Nutgram $bot, string $secret, ?Tenant $tenant = null, ?Throwable &$failure = null): bool
    {
        try {
            $base = self::publicBaseUrl();
            if ($base === '' || $secret === '') {
                return false;
            }
            $bot->setWebhook($base.'/bot/webhook/'.$secret, secret_token: $secret);
            $bot->setMyCommands([BotCommand::make(command: 'start', description: 'شروع')]);
            // …and this shop's own mini-app on the bot's menu button, so the blue button beside the
            // message box cannot open a different seller's storefront. See BotMenuButton.
            if ($tenant) {
                BotMenuButton::apply($bot, $tenant);
            }

            return true;
        } catch (Throwable $e) {
            report($e);
            $failure = $e;

            return false;
        }
    }

    private function forgetSecretCache(string $secret): void
    {
        if ($secret !== '') {
            Cache::forget('tenant:whsec:'.\App\Models\Tenant::webhookLookup($secret));
        }
    }
}
