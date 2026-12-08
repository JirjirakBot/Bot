<?php

namespace App\Support;

use App\Bot\BotFactory;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use Throwable;

/**
 * Bulk delivery to Telegram, at the fastest rate Telegram actually permits.
 *
 * Telegram caps bulk sending at ~30 messages/second per bot; there is no way to beat that, so
 * 10 000 recipients can never take less than ~6 minutes. What IS in our control is (a) actually
 * reaching that ceiling instead of a fraction of it, and (b) not throwing recipients away when
 * we brush against it.
 *
 * Two things this fixes over a per-worker `usleep()`:
 *
 *  1. The pace is GLOBAL, not per worker. A fixed sleep in each chunk-job means one worker crawls
 *     at 20/s while ten workers collectively fire 200/s — under the limit when the queue is quiet,
 *     far over it when it is busy. The gate is a shared per-second counter, so N workers converge
 *     on the same total throughput and the fleet can be scaled without re-tuning anything.
 *
 *  2. A 429 is a "come back in N seconds", not a dead recipient. Swallowing it as a blocked user
 *     silently dropped real customers from a broadcast — and the admin's completion summary
 *     counted them as simply not sent, with nothing to explain why.
 */
final class TelegramSender
{
    /** Messages/second to aim for, fleet-wide, per bucket. Telegram's bulk ceiling is ~30. */
    public static function rate(): int
    {
        return max(1, (int) config('services.telegram.broadcast_rate', 28));
    }

    /**
     * One bot instance per tenant (`t<id>`) or per token (`tok:<hash>`), per process.
     *
     * Every key is a STRING. A tenant's bot used to be stored under its bare integer id, and the
     * eviction below used array_shift(), which renumbers integer keys from zero: once a long-lived
     * worker had held sixteen shops, `$bots[12]` was whichever bot had slid into the thirteenth slot.
     * One shop's broadcasts, receipts and admin alerts then went out through ANOTHER shop's token —
     * mostly refused («chat not found», which marked its customers unreachable), and where one of
     * them had started that other bot too, delivered under the wrong shop's name.
     *
     * @var array<string, Nutgram>
     */
    private static array $bots = [];

    /**
     * What each cached tenant bot was built from — see settingsStamp().
     *
     * @var array<string, string>
     */
    private static array $stamps = [];

    /**
     * How many tenant bots to hold at once. A Nutgram instance carries a Guzzle client and its
     * connection pool, and this cache is STATIC — under Octane (and in a long-lived queue worker)
     * the process survives between requests/jobs, so an unbounded map would pin one client per
     * tenant forever and grow with the install. A fan-out only ever works one tenant at a time,
     * so a small cache captures all of the benefit.
     */
    private const BOT_CACHE_SIZE = 16;

    /**
     * A tenant's bot, built once per process. Every fan-out loop used to call
     * BotFactory::make() per recipient, constructing a fresh Nutgram — and with it a fresh Guzzle
     * client and connection pool — thousands of times per run.
     *
     * …and built AGAIN when the shop has changed since. The outgoing normalizers (premium emoji,
     * Latin digits) read the shop's settings off the Tenant the bot was built with, and a queue
     * worker lives for days: a seller who turned premium emoji on, or added the emoji a button uses
     * to the library, saw it in the menu — drawn by the webhook from a fresh row — while every
     * broadcast kept the plain glyph until the next deploy restarted horizon. Rebuilding is cheap;
     * the connection pool is BotFactory's and is shared.
     */
    public static function bot(Tenant $tenant): ?Nutgram
    {
        // A reseller bot its reseller deleted has no voice left here: its webhook is gone and its
        // token is free to be added by another shop — the panel sync, reminders and delivery
        // notices would otherwise go on writing to its old customers through a bot that may now be
        // somebody else's, with buttons nothing here will answer. Reviving the bot brings it back.
        if (! $tenant->bot_token || $tenant->isRemoved()) {
            return null;
        }

        $key = 't'.$tenant->id;
        $stamp = self::settingsStamp($tenant);

        if (isset(self::$bots[$key]) && (self::$stamps[$key] ?? null) === $stamp) {
            return self::$bots[$key];
        }

        try {
            $bot = BotFactory::make($tenant->bot_token, $tenant);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        // A rebuilt bot goes to the back of the line, not into its old slot.
        unset(self::$bots[$key], self::$stamps[$key]);
        self::evictOldest();
        self::$stamps[$key] = $stamp;

        return self::$bots[$key] = $bot;
    }

    /**
     * Everything a cached bot's normalizers read from its shop, as one comparable value: the token
     * (a rotated one must not stay pinned) and the two settings maps the emoji and digit rules live
     * in. Not `updated_at` — it has whole-second precision, and «turn on, then add an emoji» in one
     * second would compare equal.
     */
    private static function settingsStamp(Tenant $tenant): string
    {
        return hash('xxh128', (string) json_encode([$tenant->bot_token, $tenant->branding, $tenant->switches]));
    }

    /** Make room for one more bot: drop the oldest, by key, never renumbering the rest. */
    private static function evictOldest(): void
    {
        if (count(self::$bots) >= self::BOT_CACHE_SIZE) {
            $oldest = array_key_first(self::$bots);
            unset(self::$bots[$oldest], self::$stamps[$oldest]);
        }
    }

    /** Drop cached bots (tests, and long-lived workers that must not pin a rotated token). */
    public static function flushBots(): void
    {
        self::$bots = [];
        self::$stamps = [];
    }

    /**
     * The whole fan-out pattern in one call: the tenant's cached bot, the shared rate budget, and
     * 429 back-off. Returns the outcome so a caller can decide whether to stamp "reminded".
     *
     * @param  callable(Nutgram):mixed  $send
     * @return 'sent'|'skipped'|'failed'
     */
    public static function toTenantChat(Tenant $tenant, int|string $chatId, callable $send): string
    {
        $bot = self::bot($tenant);
        if (! $bot || ! $chatId) {
            return 'skipped';
        }

        [$outcome, , $why] = self::send((string) $tenant->id, fn () => $send($bot));

        // Remembered on the customer, so the next broadcast, nudge or greeting skips them instead
        // of paying Telegram for the same refusal again (BroadcastReach). Only when the RECIPIENT is
        // gone — a revoked bot token is also «permanent», and it says nothing about anybody.
        if ($outcome === 'skipped' && $why === self::GONE_RECIPIENT) {
            BroadcastReach::unreachable((int) $tenant->id, [(int) $chatId]);
        }

        return $outcome;
    }

    /**
     * The same fan-out contract for a bot that belongs to no tenant.
     *
     * The operator's own alert bot — the one the database backup is delivered through — has a token
     * and a chat id and no Tenant row anywhere. Every caller that needed it therefore reached for
     * BotFactory directly, which is precisely what the rate gate exists to stop: the guard in
     * BulkThroughputTest sweeps Commands, Jobs and Support for `BotFactory::make(` and this is the
     * sanctioned home for the call.
     *
     * Gated on the TOKEN, because Telegram's budget is per bot and that is the only identity a
     * tokenless sender has. Cached in the same bounded map as the tenant bots, under a hash rather
     * than the token itself so a cache dump can never spill a credential.
     *
     * @param  callable(Nutgram):mixed  $send
     * @return 'sent'|'skipped'|'failed'
     */
    public static function toBotChat(?string $token, int|string|null $chatId, callable $send): string
    {
        if (! $token || ! $chatId) {
            return 'skipped';
        }

        $key = 'tok:'.substr(hash('sha256', $token), 0, 16);

        if (! isset(self::$bots[$key])) {
            try {
                $bot = BotFactory::make($token);
            } catch (Throwable $e) {
                report($e);

                return 'skipped';
            }

            self::evictOldest();
            self::$bots[$key] = $bot;
        }

        return self::send($key, fn () => $send(self::$bots[$key]))[0];
    }

    /** How many times to honour a 429 for the same recipient before giving up on them. */
    private const MAX_RETRIES = 3;

    /** Never sleep longer than this for one retry_after, so a job can't be parked for minutes. */
    private const MAX_RETRY_AFTER = 30;

    /**
     * How long ONE send may spend waiting — rate gate plus 429 back-off combined — before it
     * gives up and reports 'failed'.
     *
     * This is split by execution context because the cost of waiting is not the same in both:
     *
     *  - A queue worker SHOULD wait. Parking a broadcast job for half a minute costs throughput
     *    and nothing else, and waiting is how the fleet honours Telegram's ceiling.
     *
     *  - A web request MUST NOT. Octane serves every request from a small fixed worker pool
     *    (`--workers` in docker-compose.tls.yml), and a request that sleeps holds one of those
     *    workers for the whole sleep. Under a saturated bucket a handful of concurrent webhook
     *    updates parked here starve the pool, and then the bot stops answering /start for EVERY
     *    tenant while every container still reports healthy and the queues sit empty. That
     *    outage was caused purely by waiting politely inside a request: sends died on the 30s
     *    request limit at the usleep below, taking a worker with them each time.
     *
     * Giving up after a couple of seconds loses one message. Holding the worker loses the bot.
     */
    private const WAIT_BUDGET_CONSOLE = 45.0;

    private const WAIT_BUDGET_REQUEST = 2.0;

    /**
     * Seconds this process may block for one send, given where it is running.
     *
     * Context is decided by the SAPI: a queue worker and the scheduler are CLI, while an Octane
     * request is not (FrankenPHP has its own SAPI), so `runningInConsole()` separates exactly the
     * two cases that matter. The config override exists so this can be tuned on a box without a
     * deploy, and so a test can pin a budget instead of pretending to be a web request.
     */
    private static function waitBudget(): float
    {
        $configured = config('services.telegram.wait_budget');

        if ($configured !== null && $configured !== '') {
            return max(0.0, (float) $configured);
        }

        return app()->runningInConsole() ? self::WAIT_BUDGET_CONSOLE : self::WAIT_BUDGET_REQUEST;
    }

    /**
     * Wait until this worker may send one more message in $bucket (usually the tenant id).
     * Shared through the cache, so every worker draws from the same per-second budget.
     *
     * Returns false if the wait budget ran out before a slot came free — the caller must then
     * NOT send, because the budget is what keeps us under Telegram's ceiling.
     *
     * @param  float|null  $deadline  absolute microtime() by which we must stop waiting; one
     *                                deadline is shared across all retries of a single send.
     */
    public static function gate(string $bucket, ?float $deadline = null): bool
    {
        $rate = self::rate();
        $deadline ??= microtime(true) + self::waitBudget();

        do {
            $second = (int) floor(microtime(true));
            $key = "tgrate:{$bucket}:{$second}";

            // add() first so the counter always carries a TTL and expires with its second.
            Cache::add($key, 0, 3);
            if ((int) Cache::increment($key) <= $rate) {
                return true;
            }

            // This second is spent — sleep just past its edge and re-check, but never past the
            // deadline: overshooting it is exactly how a request used to hold a worker for 30s.
            $remaining = 1 - (microtime(true) - $second);
            $sleep = min($remaining, $deadline - microtime(true));

            if ($sleep <= 0) {
                return false;
            }

            usleep((int) max(1000, $sleep * 1_000_000));
        } while (microtime(true) < $deadline);

        return false;
    }

    /**
     * Send one message through the gate, honouring 429 back-off.
     *
     * @param  callable():mixed  $send  the actual API call
     * @return array{0:'sent'|'skipped'|'failed', 1:mixed, 2:?string} outcome, the API result on
     *                                                                success, and for a skip WHY
     *                                                                (GONE_RECIPIENT or GONE_BOT)
     *
     * `skipped` = permanently undeliverable (blocked the bot, deactivated, bad chat id) — the
     * recipient is gone and retrying is pointless. `failed` = we could not deliver despite
     * retrying; worth reporting to the admin rather than quietly folding into the same bucket.
     */
    public static function send(string $bucket, callable $send): array
    {
        // One budget for the whole send, not per attempt: three retries that each waited the
        // full budget would multiply exactly the stall this deadline exists to prevent.
        $deadline = microtime(true) + self::waitBudget();

        for ($attempt = 0; $attempt <= self::MAX_RETRIES; $attempt++) {
            if (! self::gate($bucket, $deadline)) {
                return ['failed', null, null];
            }

            try {
                return ['sent', $send(), null];
            } catch (TelegramException $e) {
                if ($gone = self::permanence($e)) {
                    return ['skipped', null, $gone];
                }
                if ($e->getCode() !== 429) {
                    // Not delivered, and not an ERROR either when it is the recipient's own setting
                    // that refused this KIND of message — see declinedByRecipient().
                    if (! self::declinedByRecipient($e)) {
                        report($e);
                    }

                    return ['failed', null, null];
                }
                // 429: Telegram tells us exactly how long to wait. Burn the rest of the budget
                // for those seconds so sibling workers back off with us.
                $wait = min(self::MAX_RETRY_AFTER, max(1, (int) $e->getParameter('retry_after', 1)));
                self::burn($bucket, $wait);

                // Burn first, THEN decide whether to wait it out. The burn is what makes the
                // whole fleet back off and must happen even when we personally give up here —
                // a request cannot park for a 30s retry_after just to retry once.
                if (microtime(true) + $wait > $deadline) {
                    return ['failed', null, null];
                }

                sleep($wait);
            } catch (Throwable $e) {
                report($e);

                return ['failed', null, null];
            }
        }

        return ['failed', null, null];
    }

    /** The recipient is gone: they blocked the bot, closed the account, or the chat id is wrong. */
    public const GONE_RECIPIENT = 'recipient';

    /** The BOT is gone: its token was revoked, so nothing about the recipient can be concluded. */
    public const GONE_BOT = 'bot';

    /**
     * For a send made in a webhook request rather than through send(): is this the customer having
     * blocked the bot (or gone) — an outcome, not a fault worth an ERROR line?
     */
    public static function recipientGone(Throwable $e): bool
    {
        return $e instanceof TelegramException && self::permanence($e) === self::GONE_RECIPIENT;
    }

    /**
     * Errors that mean "this recipient will never receive anything": they blocked the bot, closed
     * the account, or the chat id is wrong — or this bot's own token is dead. Null for everything
     * else, which is treated as transient.
     *
     * The two permanent kinds are told apart because only one of them is a fact about the person:
     * a shop whose owner deleted the bot must not have every customer stamped «blocked».
     */
    private static function permanence(TelegramException $e): ?string
    {
        // 401 = this BOT's token is revoked, which is as permanent as an error gets: every send
        // for that shop will fail identically until a human pastes a new token. Treated as
        // transient it was reported per message — 156 log lines a day from the handful of active
        // shops whose owner deleted their bot — and each one bought a retry that could not work.
        //
        // Nothing is hidden by this: a dead token is surfaced where it can be acted on, by the
        // per-tenant getWebhookInfo check the deploy runs («unreachable: Unauthorized»), not by an
        // exception logged once per undeliverable message.
        if ($e->getCode() === 401) {
            return self::GONE_BOT;
        }

        if (! in_array($e->getCode(), [400, 403], true)) {
            return null;
        }

        $m = strtolower($e->getMessage());

        foreach (['bot was blocked', 'user is deactivated', 'chat not found', 'bot was kicked',
            'peer_id_invalid', 'user_is_blocked', 'have no rights', 'chat_write_forbidden',
            // The «customer» is another bot. Telegram refuses bot-to-bot unless that bot opted in,
            // and it never will mid-broadcast — so this is as permanent as a block, and was logged
            // as an ERROR on every broadcast that reached one .
            "can't send messages to the bot", 'user_bot_to_bot_disabled',
            // Somebody who is in the shop's list and has never opened the bot — or deleted the chat
            // with it. Nothing reaches them until they press Start, which is also what clears the
            // mark (BroadcastReach). An ERROR on each broadcast that met one .
            "can't initiate conversation"] as $needle) {
            if (str_contains($m, $needle)) {
                return self::GONE_RECIPIENT;
            }
        }

        return null;
    }

    /**
     * Did the recipient's own privacy setting refuse this KIND of message, and nothing more?
     *
     * A Premium user may allow voice and video messages from nobody; Telegram then answers a voice
     * broadcast with «VOICE_MESSAGES_FORBIDDEN». That is not an error in anything — and it is not a
     * block either: a text reaches the same person a minute later, so they must NOT be filed with
     * the people who blocked the bot (BroadcastReach would drop them from every later broadcast).
     * The send counts as not delivered, which is what it is, and nothing is logged: one voice broadcast wrote an ERROR with a full stack trace for each such recipient.
     */
    public static function declinedByRecipient(Throwable $e): bool
    {
        return $e instanceof TelegramException
            && in_array($e->getCode(), [400, 403], true)
            && str_contains(strtolower($e->getMessage()), 'voice_messages_forbidden');
    }

    /** Mark the next $seconds of budget as fully spent, so every worker on this bucket waits too. */
    private static function burn(string $bucket, int $seconds): void
    {
        $now = (int) floor(microtime(true));
        $rate = self::rate();

        for ($i = 0; $i <= $seconds; $i++) {
            $key = "tgrate:{$bucket}:".($now + $i);
            Cache::put($key, $rate + 1, $seconds + 3);
        }
    }
}
