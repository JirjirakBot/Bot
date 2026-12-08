<?php

namespace App\Jobs;

use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\BroadcastControl;
use App\Support\BroadcastDelivery;
use App\Support\BroadcastReach;
use App\Support\BroadcastVariables;
use App\Support\Segment;
use App\Support\TelegramSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Sends a broadcast to a list of chats.
 *
 * The root dispatch starts a CHAIN of small chunk-jobs: each chunk sends to its hundred recipients,
 * then pages the next hundred and dispatches the chunk that sends to them. No single worker is held
 * for the whole batch, a failed chunk retries only its own slice, and the admin gets one completion
 * summary when the last chunk lands.
 *
 * ── Why a chain and not a fan-out ───────────────────────────────────────────────────────────
 *
 * This used to queue every chunk at once and serialise them with a per-tenant WithoutOverlapping
 * mutex. On a sub-bot with a very large customer list that is a thousand jobs, 999 of which are released
 * back to the queue every five seconds for an hour: Redis churn, a Horizon dashboard full of
 * «released», and attempts spent on nothing. A chain has exactly one job per running broadcast in
 * the queue at any moment, and each page is read only when it is about to be sent.
 *
 * ── What still holds ────────────────────────────────────────────────────────────────────────
 *
 *   • one chunk per TENANT at a time — two broadcasts from one shop still take turns, under a lock
 *     taken inside handle() and released BEFORE the successor is dispatched (so the sync driver,
 *     which runs the successor inline, does not deadlock against its own predecessor);
 *   • TelegramSender's per-bot rate gate for every message;
 *   • crash-resume: every recipient is CLAIMED with one atomic Cache::add before the send, so a
 *     chunk retried after its worker died re-sends to nobody; a chunk's tallies are applied once
 *     (`tally:{seq}`); the dispatched count moves once per chunk (`next:{seq}`); and a successor
 *     dispatched twice by a retried predecessor is pruned by the `owner:{seq}` token it carries.
 *
 * A chunk queued by the previous release (no `seq`) still runs, as the standalone chunk it was.
 */
class BroadcastMessageJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private const CHUNK = 100;

    /** How long every per-batch key lives. */
    private const TTL_HOURS = 6;

    /** A chunk that finds its shop busy with another broadcast comes back after this many seconds. */
    private const CONTENDED_DELAY = 10;

    /** The tallies a batch keeps, and the keys the summary cleans up after itself. */
    private const COUNTERS = ['sent', 'failed', 'blocked', 'total', 'done', 'dispatched', 'stopped'];

    /**
     * Set to 0 (unlimited) on chunk jobs in the constructor, because a chunk that finds its tenant
     * busy is RELEASED, and a release consumes an attempt. With tries = 3 a busy tenant's chunks would
     * be discarded after three deferrals — silently dropping recipients from a broadcast.
     * retryUntil() is the real bound, and maxExceptions caps genuine failures.
     */
    public int $tries = 3;

    /** Only three real errors, however many times the tenant lock defers the chunk. */
    public int $maxExceptions = 3;

    public int $backoff = 30;

    /**
     * A chunk that has to sit out several Telegram 429 back-offs can run for minutes, so it needs
     * more than the default worker timeout — a chunk killed mid-send leaves its claimed-but-unsent
     * recipient unreached.
     */
    public int $timeout = 1800;

    // ── chain state ─────────────────────────────────────────────────────────────────────────
    //
    // Plain properties with defaults, NOT constructor-promoted: a job serialised by the previous
    // release is unserialised without calling the constructor, and a promoted property missing from
    // its payload would come back uninitialised and throw on first read. Declared here, an old chunk
    // reads seq 0 and runs as the standalone chunk it was dispatched as.

    /** This chunk's place in its batch, from 1. 0 is a pre-chain chunk that stands alone. */
    public int $seq = 0;

    /** Segment mode: the last `bot_users.id` this chunk's page reached; the next page starts after it. */
    public ?int $cursor = null;

    /** @var list<int> List mode: the recipients still to come after this chunk. */
    public array $pendingIds = [];

    /** Which dispatch of this `seq` is the live one — see owner:{seq}. */
    public ?string $chainToken = null;

    /** A root the previous broadcast's chain handed the shop's turn to — see takeTurn(). */
    public bool $handedTurn = false;

    /**
     * The admin's handle on this broadcast — «⛔️ توقف ارسال» and «🗑 حذف از چت گیرنده‌ها» name it
     * (BroadcastControl). Null for the broadcasts nobody started from the composer: a raffle's
     * announcement, a maintenance notice, a campaign.
     */
    public ?string $ref = null;

    public function withRef(?string $ref): self
    {
        $this->ref = $ref;

        return $this;
    }

    /**
     * How long the shop's turn is held without a sign of life. Every link refreshes it; a chain that
     * vanished without finishing frees the shop after this, and the next root to arrive starts the
     * oldest waiting one first.
     */
    private const TURN_MINUTES = 60;

    /** How long a turn handed to a waiting root stays reserved for it. */
    private const HANDOFF_MINUTES = 10;

    /**
     * Deferrals are cheap but not free: a chunk that cannot get through in six hours is abandoned.
     *
     * Null for the ROOT. Laravel ignores `$tries` altogether for a job whose payload carries a
     * retryUntil, so returning a deadline here for the root too silently turned its bounded attempts
     * into «as many as maxExceptions and six hours allow» — which is how the root's budget was never
     * what the constructor set.
     */
    public function retryUntil(): ?\DateTimeInterface
    {
        return $this->batchId === null ? null : now()->addHours(self::TTL_HOURS);
    }

    /**
     * No queue middleware. The per-tenant serialisation WithoutOverlapping used to provide is a lock
     * inside handle(), because a chunk must let go of it BEFORE dispatching its successor — middleware
     * releases only after handle() returns, and on the sync driver the successor runs inside it.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [];
    }

    /** @param int[] $telegramIds */
    public function __construct(
        public int $tenantId,
        public array $telegramIds,
        public string $message,
        public ?int $adminChatId = null,
        public ?string $batchId = null,   // set on chunk-jobs; null on the root dispatch
        public int $totalRecipients = 0,
        // When set, each recipient gets a COPY of this message (mass forward) instead of $message.
        public ?int $copyFromChatId = null,
        public ?int $copyMessageId = null,
        // Pin the delivered message in each recipient's chat.
        public bool $pin = false,
        // Composed broadcast with a file (Telegram file_id) → a photo, video, GIF or video message
        // with its caption; which one is $mediaType.
        public ?string $photo = null,
        // Hide link previews on a text broadcast.
        public bool $noPreview = false,
        // A recipient SEGMENT ('all'|'active'|'noactive'|'expired'|'reseller') resolved by the
        // root job. Preferred over $telegramIds for anything shop-sized: materialising every
        // recipient at the call site put 100 000 rows through a Telegram webhook and then through
        // the Redis job payload, which is slow enough to time the webhook out — and a timed-out
        // callback is RETRIED by Telegram, sending the whole broadcast twice.
        public ?string $segment = null,
        // A value every recipient has to transcribe — a campaign discount code. Rendered as a
        // one-tap copy button on each message; a code people must retype is a code they don't use.
        public ?string $copyText = null,
        // How to read $message. Set when the broadcast was captured from an admin's own message and
        // kept its formatting — bold, links, premium emoji — which travel as HTML, not as words.
        public ?string $parseMode = null,
        // A real forward, keeping the «Forwarded from» header, rather than a copy that arrives as
        // though the bot wrote it. The two are not stylistic variants: a forward reproduces the
        // original message exactly, whoever wrote it and whatever premium emoji it carries, which a
        // copy can only do for content the bot is itself allowed to send.
        public bool $forward = false,
        // «دکمه‌های زیر پیام» — inline buttons under the message, so the announcement and the action
        // it asks for are the same tap. Carried as the stored array rather than built buttons
        // because a job payload is JSON and a Nutgram type is not.
        //
        // Two shapes arrive here and both must deliver: the LIST of buttons the composer now stores
        // (each with an optional `same_row`), and the single-button array of everything older — a
        // job already queued when the list shipped, a row scheduled before it, the raffle's one
        // «🎟 شرکت در قرعه‌کشی». The property keeps its name for the same reason: a job serialised
        // by the previous release is unserialised by name, and a renamed property would come back
        // uninitialised. BroadcastButton::keyboardRows() reads either shape.
        public ?array $button = null,
        // What the file in $photo is: 'video', 'animation' (GIF) or 'video_note'; null is a photo.
        // Last, and defaulted, for the same reason $button keeps its name — a job serialised by the
        // previous release comes back with this uninitialised otherwise, and it was a photo.
        public ?string $mediaType = null,
    ) {
        // A fan-out to thousands of chats belongs behind the customer-facing work, never in
        // front of it.
        $this->onQueue('bulk');

        // Chunk jobs may be deferred by the tenant lock, whose releases would otherwise eat the
        // attempt budget and throw recipients away, so they retry until retryUntil() instead.
        //
        // The ROOT gets exactly one attempt — and now really does: retryUntil() is null for it, where
        // a deadline made Laravel ignore this bound. fanOut() mints a fresh batch id and starts the
        // chain from the first page, with no memory of an earlier attempt — so a root retried after it
        // had already started a chain would start a second one and report two summaries. A root that
        // fails visibly is much cheaper than one that duplicates, and failed() makes sure it is
        // visible rather than silent — unless the chain it started is running (the `bcast-root:` mark
        // fanOut() leaves), in which case the admin's summary is still on its way.
        $this->tries = $batchId !== null ? 0 : 1;
    }

    /**
     * A terminal failure, for either half.
     *
     * A dead CHUNK must still report in and must still hand on. The summary fires when
     * `done == dispatched` on a sealed batch, so a chunk that never tallies suppresses the summary for
     * the whole broadcast — and in a chain, a chunk that never dispatches its successor silently drops
     * every recipient after it.
     */
    public function failed(Throwable $e): void
    {
        if ($this->batchId === null) {
            // A root that DID start its chain and was then lost before the queue heard back — a
            // worker killed on deploy — is handed out again and failed for its spent attempt. Its
            // chain is running and will report; «آغاز نشد» here would send the admin to start it twice.
            if (($uuid = $this->job?->uuid()) && Cache::has("bcast-root:{$uuid}")) {
                return;
            }

            // The root never got the chain started. Say so, rather than leaving the admin waiting
            // for a summary that can no longer arrive.
            $tenant = Tenant::find($this->tenantId);
            if ($tenant && $this->adminChatId) {
                TelegramSender::toTenantChat($tenant, $this->adminChatId, fn ($bot) => $bot->sendMessage(
                    text: "⚠️ ارسال همگانی آغاز نشد.\n━━━━━━━━━━━━━━\n"
                        ."به‌دلیل خطای فنی، این ارسال کامل نشد و برای جلوگیری از ارسال تکراری دوباره تلاش نمی‌شود.\n"
                        .'لطفاً دوباره اقدام کنید.',
                    chat_id: $this->adminChatId,
                ));
            }

            return;
        }

        if ($this->seq === 0) {
            self::bump("bcast:{$this->batchId}:failed", count($this->telegramIds));
            self::bump("bcast:{$this->batchId}:done");
            $this->maybeReportCompletion($this->batchId);

            return;
        }

        if ($this->finished()) {
            return;   // a stray link dying after the summary changes nothing
        }

        // Whoever this chunk DID reach before it died keeps their outcome; everyone else is failed.
        $outcomes = ['sent' => [], 'failed' => 0, 'blocked' => []];
        foreach ($this->telegramIds as $id) {
            $prior = Cache::get($this->gotKey((int) $id));
            $this->count($outcomes, $prior === null ? 'failed' : (string) $prior, (int) $id);
        }
        $this->tally($outcomes);
        $this->handOn(Tenant::find($this->tenantId));
    }

    /**
     * A caption cut to Telegram's 1024. Cut as HTML it could end inside a tag («<b»), leave a tag
     * open or split an entity («&am»), and Telegram refuses the whole send for that recipient — so an
     * HTML caption is cut as its text: the formatting goes, the message still arrives.
     */
    public static function clipCaption(string $caption, bool $html): string
    {
        if (! $html) {
            return mb_substr($caption, 0, 1023).'…';
        }
        $plain = strip_tags($caption);
        if (mb_strlen($plain) > 1023) {
            $plain = preg_replace('/&[#a-zA-Z0-9]*$/u', '', mb_substr($plain, 0, 1023)).'…';
        }

        return $plain;
    }

    public function handle(): void
    {
        $tenant = Tenant::find($this->tenantId);
        // A shop suspended mid-broadcast (or whose parent seller was) stops sending at the next
        // chunk — through abandonChunk(), so the batch still checks in and its summary still closes.
        if (! $tenant?->bot_token || ! $tenant->isOperational()) {
            $this->abandonChunk($tenant);

            return;
        }

        // Root dispatch: start the chain and hand off.
        if ($this->batchId === null) {
            $this->fanOut($tenant);

            return;
        }

        // A second dispatch of this link — its predecessor was retried after dispatching it once.
        // The live one carries the token owner:{seq} names; this one stands down without a trace.
        if ($this->seq > 0 && $this->chainToken !== null) {
            $owner = Cache::get("bcast:{$this->batchId}:owner:{$this->seq}");
            if ($owner !== null && $owner !== $this->chainToken) {
                return;
            }
        }

        // A stray link of a broadcast whose summary has already gone: the batch is over, its
        // counters are cleaned up, and anything it did now would only recreate them.
        if ($this->seq > 0 && $this->finished()) {
            return;
        }

        // The tenant's cached bot, not a fresh one: TelegramSender holds a per-process instance so
        // sibling chunk-jobs on the same worker reuse its connection pool instead of handshaking
        // again for every chunk.
        $bot = TelegramSender::bot($tenant);
        if (! $bot) {
            $this->abandonChunk($tenant);

            return;
        }

        // One chunk per tenant at a time. Telegram's budget is per bot, so a second worker on the
        // same shop buys nothing — it would only sit inside TelegramSender::gate() holding a worker
        // another shop's broadcast could have used. The lock expires on its own, so a killed worker
        // cannot wedge the shop's broadcasts for longer than one chunk's timeout.
        $lock = Cache::lock('bcast-send:'.$this->tenantId, $this->timeout);
        if (! $lock->get()) {
            $this->release(self::CONTENDED_DELAY);

            return;
        }

        try {
            $this->sendChunk($bot);
        } finally {
            $lock->release();
        }

        $this->handOn($tenant, mayRetry: true);
    }

    /** A chunk that cannot send must still check in, or the completion summary hangs forever. */
    private function abandonChunk(?Tenant $tenant): void
    {
        if ($this->batchId === null) {
            return;
        }

        if ($this->seq === 0) {
            self::bump("bcast:{$this->batchId}:failed", count($this->telegramIds));
            self::bump("bcast:{$this->batchId}:done");
            $this->maybeReportCompletion($this->batchId);

            return;
        }

        $this->tally(['sent' => [], 'failed' => count($this->telegramIds), 'blocked' => []]);
        $this->handOn($tenant);
    }

    private function fanOut(Tenant $tenant): void
    {
        $ttl = now()->addHours(self::TTL_HOURS);

        // A root whose earlier attempt already started the chain: that chain is running, and a second
        // one would reach everybody again under a fresh batch id no claim of the first can stop.
        // `tries = 1` already keeps a second attempt from reaching here; this mark is what failed()
        // reads to stay quiet, and what keeps the root safe if its attempts are ever raised. Keyed on
        // the queue job's uuid, which survives releases and retries; a root called outside a worker
        // (no job) has nothing to be retried by.
        $startedKey = ($uuid = $this->job?->uuid()) ? "bcast-root:{$uuid}" : null;
        if ($startedKey !== null && Cache::has($startedKey)) {
            return;
        }

        $batchId = (string) Str::uuid();

        // Stopped before it ever reached the front: say so now, rather than «⏳ در صف» first and the
        // stop an hour later. A root the previous chain handed the turn to goes on to takeTurn(), which
        // gives it the turn it must pass on (the stopped path below).
        if (! $this->handedTurn && BroadcastControl::stopped($this->tenantId, $this->ref)) {
            if ($startedKey !== null) {
                Cache::put($startedKey, $batchId, $ttl);
            }
            $this->tellStoppedBeforeStart($tenant);

            return;
        }

        // One broadcast per shop at a time, in the order they were sent. A second one used to start
        // its chain at once and lose the per-send lock to the first chain's every link, 10 s at a
        // time, until its chunks ran out of retryUntil() and were counted as failed. Now it waits
        // OUTSIDE the queue, and the first chain starts it when it finishes (passTurn()).
        if (! $this->takeTurn($batchId)) {
            if ($startedKey !== null) {
                Cache::put($startedKey, 'queued', $ttl);   // failed() must not report «آغاز نشد»
            }
            $this->tellQueued($tenant);

            return;
        }

        // Stopped while it waited its turn behind another broadcast: nothing was sent, so there is
        // nothing to report but that — and the turn goes straight on to whatever waits behind it.
        if (BroadcastControl::stopped($this->tenantId, $this->ref)) {
            if ($startedKey !== null) {
                Cache::put($startedKey, $batchId, $ttl);
            }
            $this->passTurn($batchId);
            $this->tellStoppedBeforeStart($tenant);

            return;
        }

        try {
            $this->startChain($tenant, $batchId, $startedKey);
        } catch (Throwable $e) {
            // The chain never started: the shop's turn must not stay held by nothing.
            $this->passTurn($batchId);

            throw $e;
        }
    }

    private function startChain(Tenant $tenant, string $batchId, ?string $startedKey): void
    {
        $ttl = now()->addHours(self::TTL_HOURS);

        foreach (self::COUNTERS as $counter) {
            Cache::put("bcast:$batchId:$counter", 0, $ttl);
        }

        // No COUNT query up front: the total is the sum of what the chunks actually sent to.
        if ($this->segment !== null) {
            $page = self::page($tenant, $this->segment, 0);
            $first = $page['ids'] === [] ? null : [$page['ids'], $page['cursor'], []];
        } else {
            $requested = array_values(array_unique(array_map('intval', $this->telegramIds)));
            $ids = $requested;
            $first = $ids === [] ? null : [array_slice($ids, 0, self::CHUNK), null, array_slice($ids, self::CHUNK)];
        }

        if ($first === null) {
            // Nobody to send to. Still a finished broadcast, and the admin still hears so.
            Cache::put("bcast:$batchId:sealed", true, $ttl);
            $this->maybeReportCompletion($batchId);
            if ($startedKey !== null) {
                Cache::put($startedKey, $batchId, $ttl);
            }

            return;
        }

        [$ids, $cursor, $pending] = $first;
        $this->dispatchLink($batchId, 1, $ids, $cursor, $pending);
        if ($startedKey !== null) {
            Cache::put($startedKey, $batchId, $ttl);
        }
    }

    /**
     * The next page of a segment after `$after`: its reachable chat ids and where it ended.
     *
     * Reads on past a page whose rows have no chat id, so a successor is never dispatched with
     * nobody in it; stops at the end of the segment.
     *
     * @return array{ids: list<int>, cursor: int}
     */
    private static function page(Tenant $tenant, string $segment, int $after): array
    {
        $ids = [];
        $cursor = $after;

        do {
            $rows = Segment::reachable($tenant, $segment)
                ->where('bot_users.id', '>', $cursor)
                ->orderBy('bot_users.id')
                ->limit(self::CHUNK)
                ->get(['bot_users.id', 'bot_users.telegram_id']);

            foreach ($rows as $row) {
                $cursor = (int) $row->id;
                if ($row->telegram_id) {
                    $ids[] = (int) $row->telegram_id;
                }
            }
        } while ($ids === [] && $rows->count() === self::CHUNK);

        return ['ids' => $ids, 'cursor' => $cursor];
    }

    /**
     * Queue link `$seq` of the chain.
     *
     * `dispatched` moves once per link however many times this is reached (`next:{seq-1}`), and the
     * token written to owner:{seq} makes the newest dispatch the live one — so a predecessor retried
     * after it had already dispatched cannot fork the chain into two that both walk to the end.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $pending
     */
    private function dispatchLink(string $batchId, int $seq, array $ids, ?int $cursor, array $pending): void
    {
        $ttl = now()->addHours(self::TTL_HOURS);

        if (Cache::add("bcast:$batchId:next:".($seq - 1), 1, $ttl)) {
            self::bump("bcast:$batchId:dispatched");
        }

        $token = Str::random(20);
        Cache::put("bcast:$batchId:owner:$seq", $token, $ttl);

        $link = new self(
            $this->tenantId, $ids, $this->message, $this->adminChatId, $batchId, 0,
            $this->copyFromChatId, $this->copyMessageId, $this->pin, $this->photo, $this->noPreview,
            $this->segment, $this->copyText, $this->parseMode, $this->forward, $this->button, $this->mediaType ?? null,
        );
        $link->seq = $seq;
        $link->cursor = $cursor;
        $link->pendingIds = $pending;
        $link->chainToken = $token;
        $link->ref = $this->ref;

        // A sign of life on the shop's turn, so a long broadcast keeps it for as long as it runs.
        $turn = self::turnKey($this->tenantId);
        if (Cache::get($turn) === $batchId) {
            Cache::put($turn, $batchId, now()->addMinutes(self::TURN_MINUTES));
        }

        dispatch($link);
    }

    /**
     * After a chunk: dispatch the one after it, or — when there is none — seal the batch.
     *
     * Paging happens HERE, after the send, so each page is read at the moment it is about to be sent
     * rather than all of them at the start.
     *
     * A page that cannot be read is RETHROWN when `$mayRetry` — from handle(), where the queue retries
     * this chunk: the retry skips the send (it has tallied) and reads the page again. Sealing there
     * instead turned one database blip into a broadcast silently cut short, with a summary whose
     * smaller total nobody would read as «the rest never went». Only a chunk that has spent its
     * retries (failed(), abandonChunk()) ends the chain on an unreadable page, so the admin still gets
     * a summary rather than waiting for one that can no longer arrive.
     */
    private function handOn(?Tenant $tenant, bool $mayRetry = false): void
    {
        if ($this->seq === 0 || $this->finished()) {
            // A pre-chain chunk: its root queued every chunk and sealed the batch itself. Or a stray
            // link of a batch already reported: nothing after it may be dispatched.
            return;
        }

        $next = null;
        // «⛔️ توقف ارسال»: the chain ends here — no next page is read, and the batch is sealed so
        // the summary (saying it was stopped) goes out as soon as this chunk has checked in.
        $halted = BroadcastControl::stopped($this->tenantId, $this->ref);
        try {
            if ($halted) {
                // Nothing after this chunk — and whether anybody WAS after it decides whether the
                // summary may say «بقیه دریافت نکردند»: a stop that landed after the last page had
                // gone stopped nobody.
                $more = $this->pendingIds !== []
                    || ($this->cursor !== null && $tenant && $this->segment !== null
                        && self::page($tenant, $this->segment, $this->cursor)['ids'] !== []);
                if ($more) {
                    Cache::put("bcast:{$this->batchId}:cut", true, now()->addHours(self::TTL_HOURS));
                }
            } elseif ($this->cursor !== null) {
                if ($tenant && $this->segment !== null) {
                    $page = self::page($tenant, $this->segment, $this->cursor);
                    if ($page['ids'] !== []) {
                        $next = [$page['ids'], $page['cursor'], []];
                    }
                }
            } elseif ($this->pendingIds !== []) {
                $next = [array_slice($this->pendingIds, 0, self::CHUNK), null, array_slice($this->pendingIds, self::CHUNK)];
            }
        } catch (Throwable $e) {
            if ($mayRetry) {
                throw $e;
            }
            report($e);
        }

        if ($next !== null) {
            [$ids, $cursor, $pending] = $next;
            $this->dispatchLink((string) $this->batchId, $this->seq + 1, $ids, $cursor, $pending);
        } else {
            Cache::put("bcast:{$this->batchId}:sealed", true, now()->addHours(self::TTL_HOURS));
        }

        $this->maybeReportCompletion((string) $this->batchId);
    }

    /**
     * Send the admin's completion summary exactly once, when the batch is sealed and every chunk
     * has reported in. The Cache::add lock is what makes "exactly once" hold across workers.
     */
    private function maybeReportCompletion(string $batchId, ?int $dispatched = null, ?int $total = null): void
    {
        // Not gated on an admin to tell any more: a broadcast nobody reports on (a raffle's
        // announcement, a maintenance notice) must still finish — clean up and pass the shop's turn
        // to whatever broadcast is waiting behind it.
        if (! Cache::get("bcast:$batchId:sealed")) {
            return;
        }

        $dispatched ??= (int) Cache::get("bcast:$batchId:dispatched", 0);
        if ((int) Cache::get("bcast:$batchId:done", 0) < $dispatched) {
            return; // chunks still running
        }
        if (! Cache::add("bcast:$batchId:reported", true, now()->addHours(self::TTL_HOURS))) {
            return; // someone else already sent it
        }

        $sent = (int) Cache::get("bcast:$batchId:sent", 0);
        $failed = (int) Cache::get("bcast:$batchId:failed", 0);
        $blocked = (int) Cache::get("bcast:$batchId:blocked", 0);
        // A chained batch counts its audience as it goes; a pre-chain one was told its total.
        $counted = Cache::get("bcast:$batchId:total");
        $total ??= $counted !== null ? (int) $counted : $this->totalRecipients;

        $tenant = Tenant::find($this->tenantId);
        // «متوقف شد» only when somebody really went without it: unreached recipients in a chunk, or
        // pages the chain never read. A stop tapped after the last send stopped nobody.
        $halted = (int) Cache::get("bcast:$batchId:stopped", 0) > 0 || Cache::has("bcast:$batchId:cut");
        // Taking it back is offered under the summary, while Telegram still allows it (48 hours).
        $kb = $this->ref !== null && $sent > 0 && BroadcastControl::hasDeliveries($this->tenantId, $this->ref)
            ? InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🗑 حذف از چت گیرنده‌ها', callback_data: "bcdel:{$this->ref}"))
            : null;
        if ($tenant && $this->adminChatId) {
            TelegramSender::toTenantChat($tenant, $this->adminChatId, fn ($bot) => $bot->sendMessage(
                text: ($halted
                    ? "⛔️ ارسال همگانی متوقف شد.\n━━━━━━━━━━━━━━\n"
                        ."📨 پیش از توقف ارسال شد: {$sent}\n"
                        .'بقیهٔ گیرندگان این پیام را دریافت نکردند.'
                    : "✅ ارسال همگانی به پایان رسید.\n━━━━━━━━━━━━━━\n"
                        ."📨 ارسال موفق: {$sent}\n"
                        ."👥 کل گیرندگان: {$total}")
                    // The line that turns «ارسال نمیشه» into something a seller can act on. It is
                    // said only when it happened, so a healthy broadcast keeps its two-line report.
                    .($blocked > 0 ? "\n⛔️ ربات را بلاک کرده‌اند: {$blocked}\n"
                        .'این افراد تا زمانی که خودشان ربات را باز نکنند هیچ پیامی دریافت نمی‌کنند.' : '')
                    .($failed > 0 ? "\n⚠️ ناموفق (خطای موقت): {$failed}" : '')
                    .($kb !== null ? "\n\n🗑 تا ۴۸ ساعت می‌توانید این پیام را از چت گیرنده‌ها حذف کنید." : ''),
                chat_id: $this->adminChatId,
                reply_markup: $kb,
            ));
        }

        BroadcastControl::finish($this->tenantId, $this->ref);
        foreach ([...self::COUNTERS, 'pending', 'sealed', 'cut'] as $k) {
            Cache::forget("bcast:$batchId:$k");
        }

        $this->passTurn($batchId);
    }

    // ── the shop's turn ─────────────────────────────────────────────────────────────────────

    private static function turnKey(int $tenantId): string
    {
        return "bcast-turn:{$tenantId}";
    }

    private static function waitingKey(int $tenantId): string
    {
        return "bcast-waiting:{$tenantId}";
    }

    /**
     * Claim the shop's turn for `$batchId`, or join the line behind the broadcast that holds it.
     *
     * The turn is a cache key naming the running batch (or `handoff`, reserved for the waiting root a
     * finishing chain just started). A root that finds it free while others are still waiting — a
     * holder that vanished without finishing — does not jump the line: it takes its place at the end
     * and starts the oldest one instead.
     */
    private function takeTurn(string $batchId): bool
    {
        $start = null;
        $took = Cache::lock('bcast-turn-lock:'.$this->tenantId, 10)->block(5, function () use ($batchId, &$start): bool {
            $turn = self::turnKey($this->tenantId);
            $holder = Cache::get($turn);
            $waiting = Cache::get(self::waitingKey($this->tenantId), []);

            $free = $holder === null || ($holder === 'handoff' && $this->handedTurn);
            if ($free && ($this->handedTurn || $waiting === [])) {
                Cache::put($turn, $batchId, now()->addMinutes(self::TURN_MINUTES));

                return true;
            }

            $waiting[] = serialize($this->waitingCopy());
            if ($free) {
                // Nobody is running, but older broadcasts are waiting: the oldest goes first.
                $start = self::restoreWaiting((string) array_shift($waiting));
                Cache::put($turn, 'handoff', now()->addMinutes(self::HANDOFF_MINUTES));
            }
            Cache::put(self::waitingKey($this->tenantId), $waiting, now()->addDay());

            return false;
        });

        if ($start instanceof self) {
            $start->handedTurn = true;
            dispatch($start);
        }

        return $took;
    }

    /**
     * The batch is over: free the shop, or hand it straight to the broadcast that waited longest.
     * Dispatched after the lock is let go — on the sync driver it runs inline and takes the lock itself.
     */
    private function passTurn(string $batchId): void
    {
        $next = Cache::lock('bcast-turn-lock:'.$this->tenantId, 10)->block(5, function () use ($batchId) {
            $turn = self::turnKey($this->tenantId);
            if (Cache::get($turn) !== $batchId) {
                return null;   // not ours: a pre-chain batch, or a turn that already expired
            }

            $waiting = Cache::get(self::waitingKey($this->tenantId), []);
            if ($waiting === []) {
                Cache::forget($turn);

                return null;
            }

            $next = self::restoreWaiting((string) array_shift($waiting));
            Cache::put(self::waitingKey($this->tenantId), $waiting, now()->addDay());
            Cache::put($turn, 'handoff', now()->addMinutes(self::HANDOFF_MINUTES));

            return $next;
        });

        if ($next instanceof self) {
            $next->handedTurn = true;
            dispatch($next);
        }
    }

    /**
     * A waiting root read back from the cache. Only this class may be rebuilt: the entry lives in Redis,
     * and an unrestricted unserialize() of anything Redis hands back is object injection for whoever can
     * write there. A job holds only scalars and arrays, so nothing else is ever legitimately in it.
     */
    public static function restoreWaiting(string $payload): ?self
    {
        $job = @unserialize($payload, ['allowed_classes' => [self::class]]);

        return $job instanceof self ? $job : null;
    }

    /** This root as it was dispatched, without the queue job it is running in. */
    private function waitingCopy(): self
    {
        $copy = (new self(
            $this->tenantId, $this->telegramIds, $this->message, $this->adminChatId, null, $this->totalRecipients,
            $this->copyFromChatId, $this->copyMessageId, $this->pin, $this->photo, $this->noPreview,
            $this->segment, $this->copyText, $this->parseMode, $this->forward, $this->button, $this->mediaType ?? null,
        ))->withRef($this->ref);

        return $copy;
    }

    private function tellStoppedBeforeStart(Tenant $tenant): void
    {
        BroadcastControl::finish($this->tenantId, $this->ref);
        if (! $this->adminChatId) {
            return;
        }
        TelegramSender::toTenantChat($tenant, $this->adminChatId, fn ($bot) => $bot->sendMessage(
            text: "⛔️ ارسال همگانی پیش از شروع متوقف شد.\n━━━━━━━━━━━━━━\nاین پیام برای هیچ‌کس ارسال نشد.",
            chat_id: $this->adminChatId,
        ));
    }

    /** «در صف» — the admin pressed «ارسال» and deserves to know why nothing has arrived yet. */
    private function tellQueued(Tenant $tenant): void
    {
        if (! $this->adminChatId) {
            return;
        }

        TelegramSender::toTenantChat($tenant, $this->adminChatId, fn ($bot) => $bot->sendMessage(
            text: "⏳ در صف، پس از پیام قبلی ارسال می‌شود.\n━━━━━━━━━━━━━━\n"
                .'پیام همگانی قبلی این فروشگاه هنوز در حال ارسال است. این پیام به‌محض پایان آن خودکار ارسال می‌شود و گزارشش جداگانه می‌آید.',
            chat_id: $this->adminChatId,
        ));
    }

    /**
     * Cache::increment with a TTL. INCRBY on a missing Redis key creates it with none — a counter the
     * summary had already cleaned up would come back for ever — so the key is added (with the batch
     * TTL) first; an existing key keeps the TTL it was put with.
     */
    private static function bump(string $key, int $by = 1): void
    {
        Cache::add($key, 0, now()->addHours(self::TTL_HOURS));
        Cache::increment($key, $by);
    }

    /** Has this batch's summary been sent? After that the batch is over, and nothing may touch it. */
    private function finished(): bool
    {
        return $this->batchId !== null && Cache::has("bcast:{$this->batchId}:reported");
    }

    private function gotKey(int $telegramId): string
    {
        return "bcast:{$this->batchId}:got:{$telegramId}";
    }

    /**
     * File one recipient's outcome. `1` is how the previous release marked a delivery.
     *
     * @param  array{sent: list<int>, failed: int, blocked: list<int>}  $outcomes
     */
    private function count(array &$outcomes, string $outcome, int $telegramId): void
    {
        match ($outcome) {
            'sent', '1' => $outcomes['sent'][] = $telegramId,
            'blocked' => $outcomes['blocked'][] = $telegramId,
            default => $outcomes['failed']++,
        };
    }

    /**
     * Apply one chunk's outcomes to the batch — once per chunk, whichever run of it gets here first.
     *
     * @param  array{sent: list<int>, failed: int, blocked: list<int>}  $outcomes
     */
    private function tally(array $outcomes): void
    {
        $batch = (string) $this->batchId;
        if ($this->finished()) {
            return;   // the summary has gone; a late tally would only recreate its counters
        }
        if ($this->seq > 0 && ! Cache::add("bcast:$batch:tally:{$this->seq}", 1, now()->addHours(self::TTL_HOURS))) {
            return;   // a run of this chunk that died after tallying — counting it again would lie
        }

        $sent = count($outcomes['sent']);
        if ($sent > 0) {
            self::bump("bcast:$batch:sent", $sent);
            // Collected, not written per recipient: one UPDATE per chunk of a hundred. See
            // SaleSource — an order placed soon after this stamp is what finally gives a broadcast
            // a revenue figure.
            BotUser::where('tenant_id', $this->tenantId)
                ->whereIn('telegram_id', $outcomes['sent'])
                ->update(['last_broadcast_at' => now()]);
        }
        if ($outcomes['failed'] > 0) {
            self::bump("bcast:$batch:failed", $outcomes['failed']);
        }
        if (($outcomes['stopped'] ?? 0) > 0) {
            self::bump("bcast:$batch:stopped", $outcomes['stopped']);
        }
        if ($outcomes['blocked'] !== []) {
            self::bump("bcast:$batch:blocked", count($outcomes['blocked']));
            // Remembered on the customer, so the NEXT broadcast can say how many of its audience
            // are unreachable before it is sent rather than after. Cleared the moment they come
            // back — see BroadcastReach.
            BroadcastReach::unreachable($this->tenantId, $outcomes['blocked']);
        }
        if ($this->seq > 0) {
            self::bump("bcast:$batch:total", count($this->telegramIds));
        }
        self::bump("bcast:$batch:done");
    }

    private function sendChunk(Nutgram $bot): void
    {
        // A run of this chunk that already tallied died before it handed on: there is nothing left
        // to send, only the successor to dispatch.
        if ($this->seq > 0 && Cache::has("bcast:{$this->batchId}:tally:{$this->seq}")) {
            return;
        }

        $outcomes = ['sent' => [], 'failed' => 0, 'blocked' => []];
        $ttl = now()->addHours(self::TTL_HOURS);

        // What a recipient gets, described once — the same object the admin's preview and «ارسال
        // آزمایشی» hand their own chat id to, so the message that was approved is the message that
        // ships. Built once per chunk, not once per recipient.
        $delivery = new BroadcastDelivery(
            message: $this->message,
            parseMode: $this->parseMode,
            photo: $this->photo,
            noPreview: $this->noPreview,
            button: $this->button,
            copyText: $this->copyText,
            copyFromChatId: $this->copyFromChatId,
            copyMessageId: $this->copyMessageId,
            forward: $this->forward,
            mediaType: $this->mediaType ?? null,
        );
        // {name}, {wallet}…: this chunk's recipients, loaded once, only when the message uses them.
        $people = [];
        $personalise = null;
        $tenant = $delivery->personalised() ? Tenant::find($this->tenantId) : null;
        if ($tenant !== null) {
            $people = BotUser::where('tenant_id', $this->tenantId)->whereIn('telegram_id', $this->telegramIds)->get()->keyBy('telegram_id');
            $html = strtoupper((string) $this->parseMode) === 'HTML';
            $caption = $this->photo !== null;
            $personalise = fn (int $id) => function (string $text) use ($people, $id, $tenant, $html, $caption) {
                $out = BroadcastVariables::fill($text, $people[$id] ?? null, $tenant, $html);

                // A long name must not push a caption past Telegram's 1024 and fail the send.
                return $caption && mb_strlen($out) > 1024 ? self::clipCaption($out, $html) : $out;
            };
        }
        // Every worker on this tenant shares one throughput budget, so the fleet converges on
        // Telegram's real ceiling (~30/s) instead of each chunk-job crawling at its own fixed
        // sleep — and a 429 pauses the whole tenant rather than silently eating the recipient.
        $bucket = (string) $this->tenantId;
        // chat id => the message id it received, for «🗑 حذف از چت گیرنده‌ها».
        $delivered = [];
        $n = 0;
        $stopping = false;

        // A segment audience never contains them (Segment::reachable), but a chunk handed explicit ids
        // — a raffle's entrants, an old scheduled draft — can. Filed as blocked without an API call:
        // the refusal is already known, and the rate budget is for people who can be reached.
        $knownBlocked = BotUser::where('tenant_id', $this->tenantId)
            ->whereIn('telegram_id', $this->telegramIds)
            ->whereNotNull('blocked_bot_at')
            ->pluck('telegram_id')
            ->map(fn ($v) => (int) $v)
            ->flip();

        foreach ($this->telegramIds as $id) {
            $id = (int) $id;

            if ($knownBlocked->has($id) && Cache::add($this->gotKey($id), 'blocked', $ttl)) {
                $outcomes['blocked'][] = $id;

                continue;
            }

            // «⛔️ توقف ارسال» reaches a chunk mid-way, not only between chunks: a hundred sends at
            // Telegram's pace is several seconds, and «stop» has to mean the next few, not the next
            // hundred. Whoever this chunk had not reached yet is counted as stopped and NOT claimed;
            // whoever an earlier run of it reached keeps that outcome below.
            if (! $stopping && $n++ % BroadcastControl::STOP_CHECK_EVERY === 0) {
                $stopping = BroadcastControl::stopped($this->tenantId, $this->ref);
            }
            if ($stopping && ! Cache::has($this->gotKey($id))) {
                $outcomes['stopped'] = ($outcomes['stopped'] ?? 0) + 1;

                continue;
            }

            // The claim, in ONE atomic round trip: whoever adds the key sends. It used to be a has()
            // and, after the send, a put() — two trips per recipient, and a window between them in
            // which a chunk killed mid-send re-sent on retry to the one person it had just reached.
            // A chunk retried after dying finds its earlier recipients claimed and files them under
            // the outcome that run recorded.
            if (! Cache::add($this->gotKey($id), 'sent', $ttl)) {
                $this->count($outcomes, (string) Cache::get($this->gotKey($id), 'sent'), $id);

                continue;
            }

            [$outcome, $m, $why] = TelegramSender::send($bucket, fn () => $delivery->to($bot, $id, $personalise ? $personalise($id) : null));
            // A revoked TOKEN refuses every recipient alike and says nothing about any of them. Filed
            // as blocked, the whole audience was stamped «blocked the bot» (BroadcastReach) — and once
            // the owner pasted a new token, every later broadcast's audience was empty.
            if ($outcome === 'skipped' && $why === TelegramSender::GONE_BOT) {
                $outcome = 'failed';
            }

            if ($outcome === 'sent') {
                $outcomes['sent'][] = $id;
                if ($m?->message_id) {
                    $delivered[$id] = (int) $m->message_id;
                    // Written as it goes, not only at the end: a chunk killed mid-send would
                    // otherwise lose the ids of everyone it had reached, and its retry (finding them
                    // claimed) cannot learn them again — their messages would survive a «🗑 حذف».
                    if (count($delivered) >= 20) {
                        BroadcastControl::record($this->tenantId, $this->ref, $this->seq, $delivered);
                        $delivered = [];
                    }
                }
                if ($this->pin && $m?->message_id) {
                    try {
                        $bot->pinChatMessage(chat_id: $id, message_id: (int) $m->message_id, disable_notification: true);
                    } catch (Throwable) {
                        // can't pin in this chat — deliver anyway
                    }
                }
            } elseif ($outcome === 'failed') {
                // Not "blocked the bot" — we genuinely could not deliver. Counted separately so
                // the admin sees it instead of a silently short «ارسال موفق» figure. Recorded on the
                // claim so a retried chunk files it the same way.
                Cache::put($this->gotKey($id), 'failed', $ttl);
                $outcomes['failed']++;
            } else {
                // 'skipped': this chat will never receive anything.
                Cache::put($this->gotKey($id), 'blocked', $ttl);
                $outcomes['blocked'][] = $id;
            }
        }

        BroadcastControl::record($this->tenantId, $this->ref, $this->seq, $delivered);
        $this->tally($outcomes);

        if ($this->seq === 0) {
            $this->maybeReportCompletion((string) $this->batchId);
        }
    }
}
