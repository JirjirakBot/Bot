<?php

namespace App\Panels;

use App\Models\Panel;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Contracts\SetsResetStrategy;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\ConfigFile;
use App\Panels\Data\PanelHealth;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Support\PanelUrlValidator;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

abstract class AbstractPanelAdapter implements PanelAdapter, SetsResetStrategy
{
    /** Most panels have one admin and no graded permissions: nothing to report. */
    public function permissionGaps(): array
    {
        return [];
    }

    public function __construct(protected Panel $panel) {}

    protected function client(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->panel->base_url, '/'))
            ->timeout(15)
            ->connectTimeout(8)
            // 3x-ui panels are commonly deployed with self-signed certs on custom ports;
            // honour the panel's verify_tls flag for BOTH adapters (default: verify on).
            ->withOptions(self::transportOptions($this->panel) + ['allow_redirects' => self::redirectPolicy()])
            ->acceptJson();
    }

    /**
     * Redirects are followed (a panel behind http→https or a base path legitimately answers one), but a
     * hop may not land somewhere a panel address typed by a tenant could not have pointed: the address
     * was vetted when it was saved, and a public host that answers `302 → http://169.254.169.254/` or
     * `→ http://redis:6379/` would otherwise walk the server straight past that check. Only enforced
     * where the install blocks private hosts (PANELS_BLOCK_PRIVATE_HOSTS) — the same switch as the save-time gate.
     *
     * @return array<string,mixed>
     */
    public static function redirectPolicy(): array
    {
        return [
            'max' => 5,
            'strict' => false,
            'referer' => false,
            'protocols' => ['http', 'https'],
            'on_redirect' => static function ($request, $response, $uri): void {
                if ((bool) config('services.panels.block_private_hosts', false)
                    && PanelUrlValidator::validate((string) $uri, null, true) !== null) {
                    throw new RuntimeException('Panel redirected to a disallowed host.');
                }
            },
        ];
    }

    /**
     * The key-exchange groups offered in the TLS handshake: the classic ones only.
     *
     * OpenSSL 3.5 (the app image) adds a post-quantum X25519MLKEM768 key share by default, which
     * makes the ClientHello ~1.8 KB — two TCP segments instead of one. Somewhere on the path to some
     * Iranian-hosted panels a middlebox lets that handshake finish and then silently drops the
     * connection, about one in four times: a panel «went offline» with «cURL error 28
     * … 0 bytes received» while the same request from the host (OpenSSL 3.0) and from other bots on
     * older stacks never failed. Measured with a fresh handshake each time: default 15/20,
     * these groups 20/20. No panel needs the PQ group; every TLS server accepts these.
     */
    public const TLS_CURVES = 'X25519:prime256v1:secp384r1';

    /**
     * Guzzle options for any request to a panel — its own API, or a subscription URL it serves.
     *
     * `meta['proxy']` («🌐 پروکسی» on the panel's advanced screen) routes them all through the
     * panel's own proxy, for a panel this server cannot reach directly. Validated where it is typed
     * (ProxyUrlValidator).
     *
     * @return array<string, mixed>
     */
    public static function transportOptions(Panel $panel): array
    {
        $options = ['verify' => (bool) ($panel->meta['verify_tls'] ?? true)];
        if (defined('CURLOPT_SSL_EC_CURVES')) {
            $options['curl'] = [CURLOPT_SSL_EC_CURVES => self::TLS_CURVES];
        }
        if (($proxy = (string) ($panel->meta['proxy'] ?? '')) !== '') {
            $options['proxy'] = $proxy;
        }

        return $options;
    }

    /** Generic reachability probe; adapters may override to add version detection. */
    /**
     * No periodic refill by default — a panel family that has one overrides this and maps the key in
     * its createAccount(). See PanelAdapter::supportedResetStrategies().
     *
     * @return list<string>
     */
    public function supportedResetStrategies(): array
    {
        return [];
    }

    /**
     * The spec's cycle translated to this panel's own value, or null when there is none to send.
     *
     * @param  array<string,string>  $map  ResetStrategy key => the panel's value for it
     */
    protected function resetValue(AccountSpec $spec, array $map): ?string
    {
        $key = $spec->resetStrategy;

        return $key !== null && in_array($key, $this->supportedResetStrategies(), true) ? ($map[$key] ?? null) : null;
    }

    /**
     * Change an existing account's cycle — a no-op on a panel family that has none to change.
     * See SetsResetStrategy; the families listing cycles in supportedResetStrategies() override it.
     */
    public function setResetStrategy(string $externalId, ?string $strategy): void {}

    /**
     * The cycle as this panel spells it for an update, or null when the panel cannot run it.
     *
     * @param  array<string,string>  $map  ResetStrategy key => the panel's value for it
     */
    protected function resetUpdateValue(?string $strategy, array $map, string $none): ?string
    {
        if ($strategy === null) {
            return $none;
        }

        return in_array($strategy, $this->supportedResetStrategies(), true) ? ($map[$strategy] ?? null) : null;
    }

    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $ok = $this->client()->get('/')->status() < 500;

            return new PanelHealth(
                reachable: $ok,
                latencyMs: (int) (microtime(true) * 1000) - $start,
            );
        } catch (Throwable $e) {
            return new PanelHealth(reachable: false, error: $e->getMessage());
        }
    }

    /**
     * Marzban/PasarGuard return a RELATIVE subscription path (e.g. "/sub/<token>") unless the
     * panel has an absolute prefix configured. Make it absolute against the panel's base URL so
     * it can be delivered to the client as-is (otherwise the caller falls back to a bot-hosted
     * link that doesn't carry the panel's own subscription behaviour).
     */
    protected function absoluteSubUrl(?string $sub): ?string
    {
        if ($sub === null || $sub === '') {
            return null;
        }
        if (str_starts_with($sub, 'http')) {
            return $sub;
        }

        return rtrim((string) $this->panel->base_url, '/').'/'.ltrim($sub, '/');
    }

    /**
     * Default bulk read: one getAccount() per id.
     *
     * This is the behaviour every adapter had before getAccounts() existed, kept as the fallback so
     * a panel with no bulk endpoint still reconciles correctly — just at the old cost. Adapters that
     * can answer the whole page in one request (see ThreeXuiAdapter) override it.
     *
     * One id failing must not lose the rest of the page: an account can be deleted on the panel
     * between our read and this call, and that is a fact to record, not a reason to abandon 499
     * other customers' usage figures.
     *
     * @param  list<string>  $externalIds
     * @return array<string, AccountResult>
     */
    public function getAccounts(array $externalIds): array
    {
        $out = [];
        $this->unreadable = [];

        $externalIds = array_values($externalIds);
        $deadline = now()->addSeconds(static::PER_ACCOUNT_BUDGET_SECONDS);

        foreach ($externalIds as $i => $id) {
            // One at a time is the slow path, and nothing else bounded it: the sync job checks its
            // own budget only BETWEEN pages, so a page of 500 accounts on a panel answering in five
            // seconds apiece ran for forty minutes — past the job's timeout (three runs in a row killed at 900 s). Whoever is left when the budget is spent is
            // unreadable, not missing, and heads the next run.
            if (now()->gte($deadline)) {
                array_push($this->unreadable, ...array_slice($externalIds, $i));

                break;
            }

            try {
                $out[$id] = $this->readForBulk($id);
            } catch (Throwable $e) {
                // A 404 on a user read is an ANSWER — the account is not on the panel — and leaving
                // it out of the result is the right way to say so. Everything else (a 5xx, a dead
                // token answering 401, a permission answering 403, a proxy timing out, a fork
                // returning something unparseable, a path the install does not route) is no answer
                // at all, and used to be indistinguishable from the 404: both were reported to the
                // log and then simply absent. So the sweep counted them alike, and three passes of a
                // routing fault told the shop a customer's service had vanished from a panel it was
                // sitting in. See PanelRequestFailed and PanelAdapter::unreadable().
                if ($e instanceof PanelRequestFailed && $e->isNotFound()) {
                    // …and an answer is not an error. This line used to be reported anyway, and the
                    // sweep re-asks about every deleted account on EVERY pass — for ever, because
                    // «gone from the panel» is a stable state, not a transient one. Measured on one
                    // production server: 15,312 of these in 22 hours, 98% of everything in the log,
                    // ~348 accounts re-asked every half hour. That is what grew laravel.log to
                    // 472MB and what buried the six real errors sitting underneath it.
                    //
                    // The absence is already MODELLED and already reported to the seller, once:
                    // SyncPanelAccountsJob::markMissing() counts strikes and sends «👻 سرویسی از
                    // روی پنل ناپدید شده» on the pass that crosses the threshold. Logging it again
                    // every thirty minutes adds no fact anybody acts on.
                    continue;
                }

                report($e);
                $this->unreadable[] = $id;

                // A host that refused the connection, or never answered, will not answer for the
                // next id either. Asking anyway cost one request AND one log entry per account:
                // one PasarGuard server down gave hundreds of «cURL error 7» per run every
                // fifteen minutes (a huge log), and a dead 3x-ui did the same hundreds of times
                // in one minute. When the host times out instead of refusing, the same loop is 500
                // connect timeouts back to back — longer than the job's own timeout, which is the
                // «SyncPanelAccountsJob has been attempted too many times» in the same log.
                //
                // The rest of the page is unreadable, not missing: nobody is counted as vanished
                // from a panel that could not be asked, and the next run asks again.
                if (self::unreachable($e)) {
                    array_push($this->unreadable, ...array_slice($externalIds, $i + 1));

                    break;
                }
            }
        }

        return $out;
    }

    /**
     * One account as the default bulk read asks for it. Same as getAccount() unless an adapter has parts of the
     * answer that cost extra requests and no bulk caller (the sync) uses — it then leaves them out here.
     */
    protected function readForBulk(string $id): AccountResult
    {
        return $this->getAccount($id);
    }

    /**
     * How long one bulk read may spend asking for accounts one at a time.
     *
     * Inside the sync job's 900-second timeout with room for the page's writes and notices, and
     * above the job's own 480-second run budget — so a panel that is merely slow (a second an
     * account, five hundred accounts) is never cut short by this, only one that would have run the
     * job into its timeout.
     */
    protected const PER_ACCOUNT_BUDGET_SECONDS = 600;

    /**
     * A response body for an error message: what a panel said, or a note that it was a web page.
     *
     * A panel behind a CDN answers an outage with the CDN's error page, and that page — a few
     * kilobytes of markup — went into the exception message whole, once per account asked: hundreds
     * of copies of one ArvanCloud page in a single day's log. The page's title is
     * kept, because it is sometimes the only place the status is spelled out («429 Too Many
     * Requests») and ProvisionErrorText reads it.
     */
    protected static function briefBody(string $body): string
    {
        $body = trim($body);
        if (preg_match('/^\s*<(!doctype|html|head|body)\b/i', $body) === 1) {
            $title = preg_match('/<title[^>]*>\s*([^<]{1,120})/i', $body, $m) === 1 ? trim($m[1]) : '';

            return 'HTML error page'.($title !== '' ? " <title>{$title}</title>" : '');
        }

        return mb_strlen($body) > 500 ? mb_substr($body, 0, 500).'…' : $body;
    }

    /**
     * Did this failure happen before the panel said anything about the account that was asked for?
     *
     * A refused connection, a DNS failure, a connect or read timeout, a TLS handshake that never
     * finished — every one is about the HOST, so it holds for every request to it for the next few
     * seconds. So is a gateway's 502/503/504 in front of a panel that is down, and so is a refused
     * login. Any other HTTP status is the panel answering, and is about one request.
     */
    public static function unreachable(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof ConnectionException) {
                return true;
            }
            // A gateway speaking for a panel that is down, or a login the panel refused: neither is
            // about the one account that was asked for. See PanelRequestFailed::isHostWide().
            if ($cause instanceof PanelRequestFailed && $cause->isHostWide()) {
                return true;
            }
            // Wrapped in something of our own, the cURL code is still in the message.
            if (preg_match('/cURL error (6|7|28|35|52|56):/', $cause->getMessage())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Could the request have reached the panel and been carried out, with only the answer lost?
     *
     * A read timeout («Operation timed out»), an empty reply or a reset mid-answer (cURL 52/56), and a
     * gateway that gave up WAITING for the panel (504, Cloudflare 524) all leave that open. A refused
     * connection, a DNS failure, a connect timeout and a 502/521/522 did not get a request through.
     */
    public static function mayHaveLanded(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PanelRequestFailed && ! $cause->login && in_array($cause->status, [504, 524], true)) {
                return true;
            }
            $message = $cause->getMessage();
            if (preg_match('/cURL error (52|56):/', $message) === 1) {
                return true;
            }
            if (preg_match('/cURL error 28:/', $message) === 1 && stripos($message, 'Connection timed out') === false
                && stripos($message, 'Resolving timed out') === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ids whose read failed on the last getAccounts(). See the contract for why this is not the
     * same question as «which ids were missing».
     *
     * @var list<string>
     */
    protected array $unreadable = [];

    /** @return list<string> */
    public function unreadable(): array
    {
        return array_values(array_unique($this->unreadable));
    }

    /**
     * Note an id this adapter could not read, for an override that does its own bulk fetch.
     *
     * @param  list<string>  $ids
     */
    protected function markUnreadable(array $ids): void
    {
        foreach ($ids as $id) {
            $this->unreadable[] = (string) $id;
        }
    }

    /** Start a fresh bulk read. An override must call this, or last pass's failures linger. */
    protected function resetUnreadable(): void
    {
        $this->unreadable = [];
    }

    /**
     * Change the concurrent-connection (device/IP) limit for an existing account.
     * Default is a best-effort no-op that just re-reads the account — panels without a
     * per-user IP cap (Marzban, PasarGuard) inherit this; 3x-ui overrides it with a real update.
     */
    public function setIpLimit(string $externalId, int $ipLimit): AccountResult
    {
        return $this->getAccount($externalId);
    }

    /**
     * Default: this panel sells nothing that needs a downloadable profile.
     *
     * True for every URI-only panel in the fleet — the x-ui forks, Marzban, Marzneshin, S-UI,
     * Rebecca and Hiddify all deliver `vless://`-shaped configs and nothing else. Two override it:
     * vpn-ui, which sells OpenVPN, WireGuard, AmneziaWG, GRE and SSH, and PasarGuard, whose `wg` core
     * sells WireGuard — served there as a ZIP of `.conf` files.
     *
     * @return list<ConfigFile>
     */
    public function configFiles(string $externalId): array
    {
        return [];
    }

    /**
     * Default: the panel cannot report per-account connected IPs. Marzban, PasarGuard and the
     * alireza0 x-ui fork all inherit this null — the last of those enforces `limitIp` but exposes
     * no clientIps endpoint to read the current count from. Only 3x-ui overrides it.
     */
    public function getOnlineIpCount(string $externalId): ?int
    {
        return null;
    }

    /**
     * Earliest instant that can be a real account expiry (2001-09-09). Anything at or below this
     * is a duration, a zero, or a mis-parse — never a date a VPN account actually expires on.
     */
    private const EXPIRY_FLOOR = 1_000_000_000;

    /**
     * Normalise a panel's "expires at" field into a datetime, or null for "never / unknown".
     *
     * Panels disagree about the type of this field, and a plain `(int)` cast silently produced a
     * date in 1970 for two of the shapes:
     *
     *  • unix seconds — Marzban / PasarGuard classic (`expire: 1785091200`)
     *  • unix millis  — 3x-ui (`expiryTime`), passed with $unit='ms'
     *  • ISO-8601     — newer PasarGuard / Marzban builds (`expire: "2026-07-28T02:25:00Z"`).
     *    `(int) "2026-07-28T02:25:00Z"` is 2026 — a POSITIVE number, so a `> 0` guard waves it
     *    through — and 2026 seconds after the epoch is 1970-01-01. That is how a fresh 5-hour
     *    trial was announced to admins as «📅 انقضا: ۱۳۴۸/۱۰/۱۱», and, because it is a past date,
     *    was then treated as already-expired by the sync/grace/cleanup crons.
     *  • 0 / null / negative — "never" (3x-ui also uses a negative value for start-on-first-use).
     *
     * The floor check is what makes the whole class of mistake impossible: any value that resolves
     * into 1970 — a mis-cast year, or a DURATION mistaken for a timestamp — is rejected as
     * unusable, and every caller already falls back to the expiry it computed itself.
     *
     * @param  'ms'|'s'  $unit  unit of a NUMERIC value
     */
    protected function parseExpiry(mixed $value, string $unit = 's'): ?CarbonImmutable
    {
        if ($value === null || $value === '' || is_bool($value)) {
            return null;
        }

        if (is_numeric($value)) {
            $seconds = $unit === 'ms' ? (int) ((float) $value / 1000) : (int) $value;

            return $seconds > self::EXPIRY_FLOOR
                ? CarbonImmutable::createFromTimestamp($seconds)->setTimezone(config('app.timezone'))
                : null;
        }

        if (! is_string($value)) {
            return null;
        }

        $parsed = $this->parsePanelTime($value);

        // an unrecognised shape must never become a bogus date
        return $parsed !== null && $parsed->getTimestamp() > self::EXPIRY_FLOOR ? $parsed : null;
    }

    /**
     * A datetime string a panel sent, read the way the panel meant it, in the app's zone.
     *
     * The Python panels — Marzban, Marzneshin, Rebecca — serialise NAIVE UTC: «2026-09-29T08:12:45»,
     * no «Z», no offset. A bare `CarbonImmutable::parse()` reads a zone-less string in the APP's zone
     * (Asia/Tehran), which put every such stamp 3.5 hours in the past. For `online_at` that meant a
     * client connected seconds ago never fell inside the two-minute window, so dozens of
     * active Marzban accounts (most of them carrying traffic) had not one `last_connect_at` in a week;
     * for an expiry it meant the date was 3.5 hours early.
     *
     * The UTC argument applies ONLY to zone-less input: a string that states its zone («Z»,
     * «+03:30», as PasarGuard sends) is read as written. The result is moved into the app's zone
     * because Eloquent stores a Carbon's wall-clock unconverted — a UTC Carbon lands in a column
     * that is read back as Tehran time, 3.5 hours off again.
     *
     * Null for anything empty or unparseable: a garbled stamp is not a date and not a connection.
     */
    protected function parsePanelTime(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, 'UTC')->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Did a panel's «last seen» stamp fall at or after the cutoff? False for null/garbage.
     *
     * One place for the online check every `online_at` adapter makes, so the next one cannot
     * reintroduce the zone-less misread by writing its own `parse()->gte()`.
     */
    protected function seenSince(mixed $stamp, \DateTimeInterface $cutoff): bool
    {
        $at = $this->parsePanelTime($stamp);

        return $at !== null && $at->greaterThanOrEqualTo($cutoff);
    }

    protected function todo(string $method): never
    {
        throw new RuntimeException(sprintf(
            '%s::%s() is scaffolded but not yet implemented against the live panel API.',
            static::class,
            $method,
        ));
    }

    /** The longest username a generated name may reach — matches ServiceUsername::MAX_LENGTH. */
    protected const MAX_USERNAME = 32;

    /** Three names, then stop: past that the panel is not colliding, it is broken. */
    private const NAME_ATTEMPTS = 3;

    /** Random-tailed names tried after the suffixed ones, before giving up. See nameAlternates(). */
    private const RANDOM_ATTEMPTS = 2;

    /**
     * Create an account, treating «that name is taken» as something to resolve rather than fail on.
     *
     * ── Why every adapter needs this, not just the one that reported it ─────────────────────
     *
     * Each adapter opens createAccount() the same way: ask whether the name is free, then POST it.
     * Those are two round trips, and everything that can happen in between does —
     *
     *  • Two jobs for one order run at once (a double tap, or a retry overlapping the original) and
     *    BOTH read «free» before either writes.
     *  • The read fails for a reason that is not «absent»: a 5xx, a timeout, an expired token. Every
     *    tryGetAccount() in this codebase swallows Throwable and answers null, which is
     *    indistinguishable from «not there».
     *  • The name exists in a state the read does not surface — a disabled or soft-removed user.
     *
     * The POST then conflicts and the order — already PAID — fails permanently. A shop reported this
     * as «PasarGuard createAccount failed (HTTP 409): User already exists», several times a day, but
     * nothing about it is specific to PasarGuard: the pre-check-then-POST shape is identical in all
     * eight adapters, so the race is too. Only the wording of the conflict differs.
     *
     * ── Reading it back is not the same as it being ours ───────────────────────────────────
     *
     * This used to resolve a conflict by reading the name back and returning whatever came out, on
     * the reasoning «the pre-check said the name was free moments ago, so nothing else can have
     * claimed it». That reasoning is wrong, and the way it is wrong sells a customer their own old
     * service.
     *
     * The pre-check is `ServiceUsername::forOrder()`, and it asks the BOT'S OWN `accounts` table
     * whether a name is free — it has never asked the panel. So the two statements «free in our
     * database» and «free on the panel» are different, and they come apart routinely:
     *
     *  • Every delete path (`ServiceScreen::delete`, `bot:purge`, `bot:cleanup-trials`) deletes the
     *    panel account BEST-EFFORT and the local row unconditionally. A panel that was unreachable
     *    for that one call keeps the client while the bot forgets it ever existed.
     *  • The panel is shared — with a partner's bot, or with the seller's previous one.
     *
     * And under `name_id` with «⏭ رد کردن (نام خودکار)» the generated name is a pure function of the
     * BUYER (their handle, then their Telegram id) — byte-identical on every purchase they ever
     * make. So the customer buys again, the database says the name is free, the panel says it is
     * taken, and the read-back handed them the forgotten account: last month's traffic, last month's
     * expiry, and a fresh invoice. Reported as «سرویس قبلی‌شو بهش تحویل می‌داد».
     *
     * So the resolution now asks the caller, which is the only party that knows:
     *
     *  1. Read the name back and put it to `$claim`. An account THIS order already created is
     *     adopted — that is a retry, or the second of two jobs racing for one order, finding its own
     *     work, which is what this method was built for.
     *  2. Anything else is somebody's service, and stepping over it is the whole point: take the next
     *     free name — `name_2`, `name_3`. Callers record `$result->externalId`, so the account row
     *     follows the name that actually got created.
     *  3. No claim given at all (a probe, a manual build, a test) means «cannot prove it», and that
     *     is treated as not ours. One account too many is a row on a panel; the other mistake is a
     *     paying customer handed a stranger's config.
     *
     * Only then does it throw, because by that point the panel is genuinely refusing to create
     * anything and a paid order should fail loudly rather than attach to a stranger's user.
     *
     * @param  callable(string): AccountResult  $create  create under this name and read it back; throws on failure
     * @param  callable(string): ?AccountResult  $read  read a name back, null when it is not there
     * @param  (callable(string, AccountResult): bool)|null  $claim  is that read-back account this caller's own?
     */
    protected function createUnderFreeName(
        string $label,
        callable $create,
        callable $read,
        ?callable $claim = null,
    ): AccountResult {
        foreach ($this->nameAlternates($label) as $name) {
            try {
                return $create($name);
            } catch (Throwable $e) {
                // Anything that is not a name collision — a bad inbound, a dead panel, a rejected
                // token — must surface as itself. Retrying under another name would only bury it.
                if (! self::isNameConflict($e)) {
                    throw $e;
                }

                $existing = $read($name);

                if ($existing !== null && $claim !== null && $claim($name, $existing)) {
                    return $existing;
                }

                // Either the name cannot be read back at all, or it can and it is not ours. Both
                // mean the same thing here: this name is unusable, try the next one.
            }
        }

        throw new RuntimeException(
            "createAccount failed: «{$label}» and its alternates are all taken by accounts that are not this order's."
        );
    }

    /**
     * Does this failure mean «that name is already taken»?
     *
     * Two shapes, because the panels disagree. Marzban, Marzneshin, Rebecca, Hiddify and PasarGuard
     * answer HTTP 409; the x-ui family (3x-ui, x-ui alireza, S-UI) answers HTTP 200 with
     * `success: false` and says so only in the message. Both arrive here as the adapter's own
     * RuntimeException, whose text carries the status and the panel's own words.
     *
     * The «not exist» guard is what keeps this from swallowing its own opposite: «inbound does not
     * exist» contains «exist», and treating that as a name collision would retry a misconfigured
     * panel three times under three names and report the wrong cause.
     */
    private static function isNameConflict(Throwable $e): bool
    {
        $message = mb_strtolower($e->getMessage());

        if (str_contains($message, 'not exist') || str_contains($message, "n't exist") || str_contains($message, 'no such')) {
            return false;
        }

        return str_contains($message, 'http 409')
            || str_contains($message, 'already exist')
            || str_contains($message, 'duplicate');
    }

    /**
     * Narrow a fan-out to the locations the SELLER sells on, not every inbound the panel has.
     *
     * «📡 اتصال کاربر به همه لوکیشن‌ها» reads as «all my locations» and meant «every inbound this
     * panel happens to expose». Those are different sets, and the gap is the seller's own
     * configuration: a shop with seven inbounds and «فروش» switched off on four of them ticked the
     * flag and got all seven on every sale — the four they had deliberately closed included. Turning
     * a location off changed nothing, because `sale_enabled` lives in this bot's database and the
     * adapters were reading the panel's raw inbound list.
     *
     * So the caller passes the refs it actually sells on (`meta.inbound_refs`) and the fan-out is
     * intersected with them, in the panel's own discovery order. A caller that passes none — a
     * probe, a manual build, a test with no locations behind it — gets the discovered set unchanged,
     * because «I did not say» must not read as «none of them».
     *
     * @param  list<int|string>  $discovered  refs the panel reported, in its own order
     * @return list<int|string>
     */
    protected function sellableRefs(AccountSpec $spec, array $discovered): array
    {
        $allowed = array_values(array_filter(array_map(
            fn ($r) => trim((string) $r),
            (array) ($spec->meta['inbound_refs'] ?? []),
        ), fn (string $r) => $r !== ''));

        // A PINNED account — a free test, an emergency config — never widens. Both fallbacks below
        // («no list» and «nothing matched» → the panel's whole set) are the right answer for a paid
        // sale that must not die, and the wrong one for a giveaway: they are exactly «every inbound»,
        // the whole catalogue handed out free. A pinned fan-out gets its explicit list or nothing,
        // and each adapter's own pin guard then refuses (or falls back to the single pinned ref).
        $pinned = (bool) ($spec->meta['pin_location'] ?? false);

        if ($allowed === []) {
            return $pinned ? [] : array_values($discovered);
        }

        $keep = array_values(array_filter(
            $discovered,
            fn ($ref) => in_array(trim((string) $ref), $allowed, true),
        ));

        if ($pinned) {
            return $keep;
        }

        // An intersection of nothing would silently create a config-less account. The seller's list
        // and the panel's reality disagreeing is a misconfiguration to surface, not to act on — so
        // fall back to what the panel offered and let the existing guards speak.
        if ($keep !== []) {
            return $keep;
        }

        // «📌 لوکیشن ثابت» / «👤 مثل کاربر الگو»: the seller named these exact locations. None of them
        // on the panel any more (deleted, not yet synced) must not hand every location — VIP groups
        // included — to the buyer: the service goes on the order's own location, and it is reported.
        if (($spec->meta['strict_refs'] ?? false) && $spec->locationRef !== null) {
            $own = array_values(array_filter($discovered, fn ($ref) => trim((string) $ref) === trim((string) $spec->locationRef)));
            if ($own !== []) {
                report(new RuntimeException(sprintf(
                    'panel #%d: none of the locations the seller fixed for this panel (%s) exist on it any more; the service was built on the order\'s own location %s instead — re-sync the panel and check «📌 لوکیشن ثابت» / «👤 کاربر الگو».',
                    $this->panel->id, implode(', ', array_slice($allowed, 0, 20)), (string) $spec->locationRef,
                )));

                return $own;
            }
        }

        // …and SAY so. The fallback is right and it was also completely silent: a shop whose plan
        // ticks name inbounds the panel no longer has quietly starts handing out every inbound the
        // panel does have, on every sale, with nothing anywhere reporting the widening. This is the
        // one place that knows both halves — our list and the panel's — so it is the only place the
        // mismatch can be named. Reported (not thrown): the account still has to be built, because
        // the customer has already paid.
        report(new RuntimeException(sprintf(
            'panel #%d: none of the %d location ids the shop sells on (%s) exist on the panel, which '
            .'offers [%s]. The account was attached to the panel\'s own set instead — re-sync this '
            .'panel and check the plan\'s locations.',
            $this->panel->id,
            count($allowed),
            implode(', ', array_slice($allowed, 0, 20)),
            implode(', ', array_map('strval', array_slice(array_values($discovered), 0, 20))),
        )));

        return array_values($discovered);
    }

    /**
     * The pre-check's answer to «a client already holds this name — may we hand it over?».
     *
     * Every adapter opens createAccount() by reading the name back and returning what it finds, so
     * that a retried job reuses its own work instead of 409-ing an order somebody has already paid
     * for. The reuse is right; returning it UNCONDITIONALLY is not, and it is the same mistake
     * createUnderFreeName() used to make one round trip later: «a client with this name exists» is
     * not «this order's client exists».
     *
     * The name a shop on `name_id` generates is a pure function of the BUYER, so it comes back
     * identical on every purchase they make — and it can already be on the panel because a failed
     * delete left the client behind (all three delete paths remove the local row regardless) or
     * because the panel is shared. The buyer then paid for a new service and was handed their old
     * one. Only the caller can tell the difference, so only the caller is asked; see
     * ProvisioningService::claimFor() for the two proofs it uses.
     *
     * Returns the account to adopt, or null — and null means «carry on and create», which lands in
     * createUnderFreeName() and takes the next free name.
     */
    protected function adoptable(AccountSpec $spec, string $name, ?AccountResult $existing): ?AccountResult
    {
        if ($existing === null) {
            return null;
        }

        $claim = $spec->claim;

        return ($claim !== null && $claim($name, $existing)) ? $existing : null;
    }

    /**
     * The names to try, in order: «ali_123», «ali_123_2», «ali_123_3».
     *
     * Shared with the one adapter that cannot use createUnderFreeName() — S-UI allows duplicate
     * names outright, so it has no conflict to catch and has to look before it writes. Both paths
     * step through the same sequence, so «the next free name» means one thing in this codebase.
     *
     * @return iterable<int, string>
     */
    protected function nameAlternates(string $label): iterable
    {
        for ($attempt = 1; $attempt <= self::NAME_ATTEMPTS; $attempt++) {
            yield $attempt === 1 ? $label : $this->suffixedName($label, $attempt);
        }

        // The last resort, and the reason a paid order no longer fails here.
        //
        // «mohamadrezat_1286914951» and its alternates are all taken — on a panel where this shop's
        // database has never recorded a single one of them. `ServiceUsername` asks the `accounts`
        // table «is this name free on that panel», gets yes, and hands over the base name; the panel
        // then refuses all three because it is holding accounts the bot did not create. Services
        // built before the panel was added, an import that never landed, another shop sharing the
        // node — the bot cannot see any of them and cannot count them, so no fixed number of
        // suffixes is enough. A customer with four services on one node hit this and lost a paid
        // order, and raising the ceiling only moves the wall.
        //
        // So the sequence ends the way `ServiceUsername::uniqueFrom()` ends: a random tail, which
        // collides with nothing whoever owns it. It is NOT an adoption — nothing of anybody's is
        // handed over, a genuinely new account is created under a name nobody was using — so it
        // gives up none of the safety the suffixed attempts exist to protect.
        for ($extra = 0; $extra < self::RANDOM_ATTEMPTS; $extra++) {
            yield $this->randomName($label);
        }
    }

    /**
     * «ali_123» → «ali_123_k4m9z», kept inside the panel's username limit.
     *
     * Random rather than derived from the order: a derived tail is deterministic, so a retry of a
     * failed order would propose the very name that just collided. Five lowercase characters is
     * ~60 million, against a panel holding a handful of names for one customer.
     */
    protected function randomName(string $label): string
    {
        $suffix = '_'.Str::lower(Str::random(5));

        return self::trimmedBase($label, $suffix).$suffix;
    }

    /**
     * «ali_123» → «ali_123_2», kept inside the panel's username limit.
     *
     * The suffix is appended to a TRIMMED base rather than to the full name, so a label already at
     * the limit does not produce a name the panel silently truncates back into the collision this is
     * trying to escape.
     */
    protected function suffixedName(string $label, int $n): string
    {
        $suffix = '_'.$n;

        return self::trimmedBase($label, $suffix).$suffix;
    }

    /** Cut to fit, and never left ending in a separator: PasarGuard refuses «ali__2» (two in a row). */
    private static function trimmedBase(string $label, string $suffix): string
    {
        return rtrim(mb_substr($label, 0, self::MAX_USERNAME - mb_strlen($suffix)), '_-.@');
    }
}
