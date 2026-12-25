<?php

namespace App\Panels\Sui;

use App\Panels\AbstractPanelAdapter;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\LocationInfo;
use App\Panels\Data\PanelHealth;
use App\Panels\Exceptions\PanelRequestFailed;
use DateTimeInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * S-UI (alireza0/s-ui) — the sing-box panel from the author of the x-ui fork.
 *
 * Shares the x-ui family's `{success, msg, obj}` envelope and cookie login, and almost nothing else.
 * The differences that shaped this adapter, all established against a live panel:
 *
 *  1. **One write endpoint for everything.** `POST /app/api/save` with `object` (clients/inbounds),
 *     `action` (new/edit/del) and `data`. There is no per-resource REST surface.
 *  2. **`links` is required on a client** and is typed `[]map[string]string`. Omitting it fails with
 *     «unexpected end of JSON input», and sending `{}` fails differently — an empty ARRAY is the only
 *     accepted value on create.
 *  3. **Clients are keyed by a numeric id, not by name, and names are NOT unique** — the panel
 *     happily holds two clients called the same thing. Every edit therefore needs a name→id lookup
 *     first, and this adapter treats the FIRST match as the account (see clientByName).
 *  4. **`expiry` is unix SECONDS** and `volume` is bytes, both with 0 meaning «no limit». This class
 *     wrote milliseconds until 2026-12, which the panel's own check (`expiry < time.Now().Unix()`)
 *     reads as a date fifty thousand years away: no service it sold ever ended there. Such a row is
 *     still read correctly, and put right by the next write — see expirySeconds().
 *  5. **Usage is `up + down`.** `totalUp`/`totalDown` are lifetime counters that survive a reset, so
 *     reading those instead would make a reset look like it did nothing.
 *  6. **The subscription link is `subURI + name`** — no per-client token — so it changes if the
 *     client is renamed, and rotating a credential means rotating the uuid inside `config`.
 */
class SuiAdapter extends AbstractPanelAdapter
{
    private const GB = 1073741824;

    /** Cached client list for this instance, so one operation does not re-read it repeatedly. */
    private ?array $clients = null;

    private ?string $subUri = null;

    protected function api(): PendingRequest
    {
        $cookie = $this->sessionCookie();

        return $this->client()->withHeaders(array_merge($this->sameOrigin(), [
            'Cookie' => $cookie,
            'X-Requested-With' => 'XMLHttpRequest',
        ]))
            // A 401 is a session the panel has ended — a restart, a password change — and it is refused
            // before anything is done, so one more try with a fresh login is safe even for a write.
            ->retry(2, 0, function (Throwable $e, PendingRequest $request): bool {
                if (! $e instanceof RequestException || $e->response->status() !== 401) {
                    return false;
                }
                Cache::forget($this->panel->authCacheKey('session'));
                $request->replaceHeaders(['Cookie' => $this->sessionCookie()]);

                return true;
            }, throw: false);
    }

    /**
     * `Origin` and `Referer`, pointed at the panel's own address.
     *
     * S-UI added a CSRF guard in its 2026-09 build: a POST to /app/api/login whose Origin (or
     * Referer) is not the panel's own host is refused with a bare `403` and an empty body — no
     * message, nothing in the response to say what was wrong. Every S-UI shop stopped being able to
     * log in the moment its panel was updated, and the bot could only report «Invalid login», which
     * sends a seller to check credentials that were never the problem.
     *
     * Derived from `base_url`, so it is right for whatever address the seller actually gave, and
     * sent on every request rather than only on the login: the same guard can be extended to other
     * write endpoints upstream without this needing to be found again. An older S-UI ignores both
     * headers, so this is safe in both directions.
     *
     * @return array<string,string>
     */
    private function sameOrigin(): array
    {
        $base = rtrim((string) $this->panel->base_url, '/');
        $parts = parse_url($base);

        if (! is_array($parts) || empty($parts['host'])) {
            return [];
        }

        $origin = ($parts['scheme'] ?? 'http').'://'.$parts['host']
            .(isset($parts['port']) ? ':'.$parts['port'] : '');

        return ['Origin' => $origin, 'Referer' => $origin.'/app/'];
    }

    /**
     * The `s-ui` session cookie, cached for 30 minutes like the x-ui adapter's.
     *
     * Cached under the panel's own key so a credential edit drops it — Panel::booted() forgets both
     * auth kinds when base_url/username/password change, which is what stops the bot presenting a
     * dead session for half an hour after a correct fix.
     */
    private function sessionCookie(): string
    {
        return Cache::remember(
            $this->panel->authCacheKey('session'),
            now()->addMinutes(30),
            fn () => $this->login(),
        );
    }

    private function login(): string
    {
        $res = $this->client()
            ->withHeaders(array_merge($this->sameOrigin(), ['X-Requested-With' => 'XMLHttpRequest']))
            ->asForm()
            ->post('/app/api/login', [
                'user' => (string) $this->panel->username,
                'pass' => (string) $this->panel->password,
            ]);

        // A 403 with an empty body is the CSRF guard, not a bad password — see sameOrigin(). Named
        // here because «Invalid login» on a correct credential is the most expensive wrong answer
        // this adapter can give: the seller rotates a password that was never at fault.
        if ($res->status() === 403) {
            throw new RuntimeException(sprintf(
                'S-UI refused the login for panel #%d as cross-origin (HTTP 403). The panel address '
                .'the bot has (%s) must be the one the panel itself is served on.',
                $this->panel->id,
                rtrim((string) $this->panel->base_url, '/'),
            ));
        }

        // Wrong credentials come back as HTTP 200 with success:false, so the status proves nothing.
        if (! $res->successful() || $res->json('success') !== true) {
            throw new RuntimeException(sprintf(
                'S-UI auth failed for panel #%d: %s',
                $this->panel->id,
                trim((string) $res->json('msg')) ?: $res->body(),
            ));
        }

        foreach ($res->cookies()?->toArray() ?? [] as $cookie) {
            if (($cookie['Name'] ?? '') === 's-ui') {
                return 's-ui='.$cookie['Value'];
            }
        }

        throw new RuntimeException("S-UI auth for panel #{$this->panel->id} returned no session cookie.");
    }

    public function supportsDelayedStart(): bool
    {
        // The client model carries a `delayStart` flag — the clock starts on first connection.
        return true;
    }

    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            // Authenticated on purpose: `/app/` answers 307 to the login page whatever the
            // credentials are, so an unauthenticated probe would call a panel we cannot use healthy.
            $res = $this->api()->get('/app/api/status');

            $ok = $res->successful() && $res->json('success') === true;

            return new PanelHealth(
                reachable: $ok,
                latencyMs: (int) (microtime(true) * 1000) - $start,
                error: $ok ? null : (trim((string) $res->json('msg')) ?: 'HTTP '.$res->status()),
            );
        } catch (Throwable $e) {
            return new PanelHealth(reachable: false, error: $e->getMessage());
        }
    }

    /** Each sing-box inbound is a location; its `type` is the protocol a client credential must match. */
    public function listLocations(): array
    {
        $obj = $this->ok($this->api()->get('/app/api/inbounds'), 'listLocations');
        $inbounds = is_array($obj) ? ($obj['inbounds'] ?? []) : [];
        $out = [];

        foreach (is_array($inbounds) ? $inbounds : [] as $inbound) {
            $id = $inbound['id'] ?? null;
            if ($id === null) {
                continue;
            }

            $out[] = new LocationInfo(
                ref: (string) $id,
                name: (string) ($inbound['tag'] ?? $id),
                protocol: strtolower((string) ($inbound['type'] ?? '')),
                enabled: true,
                // tls_id 0 means no TLS profile attached.
                security: ((int) ($inbound['tls_id'] ?? 0)) > 0 ? 'tls' : 'none',
                raw: $inbound,
            );
        }

        return $out;
    }

    public function createAccount(AccountSpec $spec): AccountResult
    {
        $inboundId = (int) $spec->locationRef;
        if ($inboundId <= 0) {
            throw new RuntimeException(
                "S-UI createAccount: panel #{$this->panel->id} was given no inbound to attach [{$spec->label}] to."
            );
        }

        // This panel allows two clients to share a name, so it has to look before it writes or a
        // retried job adds a second one. But «a client with this name exists» is not «this order's
        // client exists»: a name this bot generates can already be on the panel because a failed
        // delete left one behind, or because the panel is shared — and under `name_id` the name a
        // returning buyer generates is byte-identical every time. Handing that back delivers them
        // their own previous service against a fresh invoice. See createUnderFreeName().
        //
        // So an existing client is adopted only when the caller can claim it, and stepped over
        // otherwise — the same sequence of alternates every other adapter uses.
        $name = null;
        foreach ($this->nameAlternates($spec->label) as $candidate) {
            $existing = $this->clientByName($candidate);

            if ($existing === null) {
                $name = $candidate;
                break;
            }

            $found = $this->toResult($existing);
            if ($spec->claim !== null && ($spec->claim)($candidate, $found)) {
                return $found;
            }
        }

        if ($name === null) {
            throw new RuntimeException(
                "S-UI createAccount: «{$spec->label}» and its alternates are all taken by clients that are not this order's."
            );
        }

        $this->save('clients', 'new', [
            'name' => $name,
            'enable' => true,
            'inbounds' => [$inboundId],
            'config' => $this->credentials($name),
            // Required, and required to be an ARRAY — see the class docblock.
            'links' => [],
            'volume' => $spec->dataLimitGb ? (int) round($spec->dataLimitGb * self::GB) : 0,
            'expiry' => ! $spec->isHeld() && $spec->expiresAt ? $spec->expiresAt->getTimestamp() : 0,
            // On the first traffic the panel writes `expiry = now + resetDays * 86400`. Without the
            // days that is «now», and the customer was cut off a minute after connecting.
            'delayStart' => $spec->isHeld(),
            'autoReset' => false,
            'resetDays' => $spec->isHeld() ? (int) $spec->holdDays : 0,
            'up' => 0,
            'down' => 0,
            // S-UI's own description column: who this is and how they bought it.
            'desc' => (string) ($spec->note ?? ''),
            'group' => '',
        ]);

        $this->clients = null;

        return $this->getAccount($name);
    }

    /**
     * The credential block: one entry per protocol, as the panel's own form writes it.
     *
     * An inbound takes its users from the entry named after its protocol, and skips a client that has
     * none — so a client carries them all, and still works when the seller adds an inbound to it. The
     * shapes are sing-box's: vless/vmess a uuid, tuic both, the proxies a `username`, hysteria v1
     * `auth_str`. A 2022 shadowsocks cipher takes a base64 key of the cipher's length, with aes-128
     * under its own entry (`shadowsocks16`); the classic ciphers take any string, this one included.
     *
     * @return array<string, array<string, string>>
     */
    private function credentials(string $name, string $flow = ''): array
    {
        $uuid = (string) Str::uuid();
        $password = Str::random(16);
        $key = base64_encode(random_bytes(32));

        $byPassword = ['name' => $name, 'password' => $password];
        $byUsername = ['username' => $name, 'password' => $password];

        return [
            'vless' => ['name' => $name, 'uuid' => $uuid, 'flow' => $flow],
            'vmess' => ['name' => $name, 'uuid' => $uuid],
            'tuic' => ['name' => $name, 'uuid' => $uuid, 'password' => $password],
            'trojan' => $byPassword,
            'anytls' => $byPassword,
            'hysteria2' => $byPassword,
            'hysteria' => ['name' => $name, 'auth_str' => $password],
            'shadowtls' => ['name' => $name, 'password' => $key],
            'shadowsocks' => ['name' => $name, 'password' => $key],
            'shadowsocks16' => ['name' => $name, 'password' => base64_encode(random_bytes(16))],
            'naive' => $byUsername,
            'mixed' => $byUsername,
            'socks' => $byUsername,
            'http' => $byUsername,
        ];
    }

    /** Seconds, whatever the row holds: milliseconds are what this class used to write. */
    private static function expirySeconds(mixed $value): int
    {
        $value = is_numeric($value) ? (int) $value : 0;

        return $value > 100_000_000_000 ? intdiv($value, 1000) : max(0, $value);
    }

    public function getAccount(string $externalId): AccountResult
    {
        return $this->toResult($this->requireClient($externalId));
    }

    /**
     * Bulk read in ONE request — the whole client list comes back from a single call.
     *
     * @param  list<string>  $externalIds
     * @return array<string, AccountResult>
     */
    public function getAccounts(array $externalIds): array
    {
        if ($externalIds === []) {
            return [];
        }

        $this->resetUnreadable();
        $wanted = array_fill_keys($externalIds, true);
        $out = [];
        $undated = [];

        try {
            foreach ($this->allClients() as $client) {
                $name = $client['name'] ?? null;
                // First match wins, consistent with clientByName(): a duplicate name must not
                // overwrite the account already mapped for it.
                if ($name !== null && isset($wanted[$name]) && ! isset($out[$name])) {
                    $out[$name] = $this->toResult($client);
                    // No end date: unlimited, or waiting for its first connection. The list does not
                    // say which, and read as «unlimited» a held service lost its hold in the shop.
                    if (! array_key_exists('delayStart', $client) && self::expirySeconds($client['expiry'] ?? 0) === 0) {
                        $undated[(int) ($client['id'] ?? 0)] = $name;
                    }
                }
            }
            foreach (array_chunk(array_keys($undated), 100) as $ids) {
                foreach ($this->fullClients($ids) as $client) {
                    if (($undated[(int) ($client['id'] ?? 0)] ?? null) === ($client['name'] ?? null)) {
                        $out[$client['name']] = $this->toResult($client);
                    }
                }
            }
        } catch (Throwable $e) {
            report($e);

            // «A failed page costs freshness, never the sync pass» was the intent, and returning an
            // empty array did the opposite: to every caller an empty result is indistinguishable
            // from «the panel knows none of these accounts», so a failed read reported EVERY service
            // on this panel as absent — and three of those in a row is the vanished-service alert,
            // sent about services sitting untouched in the panel. Marked unreadable instead, which
            // is what the caller has to consult before concluding anything is gone.
            $this->markUnreadable($externalIds);

            return [];
        }

        return $out;
    }

    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        $client = $this->requireClient($externalId);

        // Still waiting for its first connection: the days it will get are what is extended. A date
        // written here would be overwritten by the panel at that first connection.
        if (self::isHeld($client)) {
            $days = (int) ceil(($newExpiry->getTimestamp() - now()->getTimestamp()) / 86400);

            return $this->edit($externalId, ['resetDays' => max($days, (int) ($client['resetDays'] ?? 0), 1)], 'extend');
        }

        return $this->edit($externalId, ['expiry' => $newExpiry->getTimestamp()], 'extend');
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        $client = $this->requireClient($externalId);
        $volume = (int) ($client['volume'] ?? 0);

        // 0 is unlimited; adding to it would impose a cap the customer did not have.
        if ($volume <= 0) {
            return $this->toResult($client);
        }

        return $this->edit($externalId, ['volume' => $volume + ($extraGb * self::GB)], 'addTraffic');
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        return $this->edit($externalId, [
            'volume' => ($dataLimitGb !== null && $dataLimitGb > 0) ? (int) round($dataLimitGb * self::GB) : 0,
        ], 'setDataLimit');
    }

    /**
     * Zero the usage counters.
     *
     * `up`/`down` are the live pair the quota is measured against; `totalUp`/`totalDown` are lifetime
     * figures the panel keeps across resets and are deliberately left alone.
     */
    public function resetTraffic(string $externalId): AccountResult
    {
        return $this->edit($externalId, ['up' => 0, 'down' => 0], 'resetTraffic');
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        return $this->edit($externalId, ['enable' => $enabled], 'setEnabled');
    }

    /** S-UI has no per-account device cap — a deliberate no-op, and it must not throw. */
    public function setIpLimit(string $externalId, int $ipLimit): AccountResult
    {
        return $this->getAccount($externalId);
    }

    /**
     * Rotate the credential inside `config`.
     *
     * The subscription URL is derived from the client's NAME, so it cannot be rotated — what has to
     * change is the uuid/password the configs carry, which is what actually stops a leaked config
     * from working.
     */
    public function revokeSubscription(string $externalId): AccountResult
    {
        $client = $this->requireClient($externalId);

        return $this->edit($externalId, [
            'config' => $this->credentials($externalId, (string) ($client['config']['vless']['flow'] ?? '')),
        ], 'revokeSubscription');
    }

    public function deleteAccount(string $externalId): void
    {
        $client = $this->clientByName($externalId);

        // Already gone is the desired end state.
        if ($client === null) {
            return;
        }

        // `del` takes the bare numeric id as `data`, not a JSON object.
        $this->save('clients', 'del', (int) $client['id']);
        $this->clients = null;
    }

    /**
     * Names the panel reports as connected recently.
     *
     * `onlineAt` is a unix SECOND stamp (0 = never). Two minutes matches how markOnline() consumes
     * this — it stamps last_connect_at, so a slightly generous window costs nothing while a mean one
     * drops connections between sync passes.
     *
     * @return string[]
     */
    public function listOnline(): array
    {
        $cutoff = now()->subMinutes(2)->getTimestamp();
        $out = [];

        try {
            foreach ($this->allClients() as $client) {
                $onlineAt = (int) ($client['onlineAt'] ?? 0);
                if ($onlineAt > 0 && $onlineAt >= $cutoff && ! empty($client['name'])) {
                    $out[] = (string) $client['name'];
                }
            }
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        return $out;
    }

    /** S-UI does not report per-account connected IPs; null means «cannot tell», never zero. */
    public function getOnlineIpCount(string $externalId): ?int
    {
        return null;
    }

    // ── internals ───────────────────────────────────────────────────────

    /** @return list<array<string,mixed>> */
    private function allClients(): array
    {
        if ($this->clients !== null) {
            return $this->clients;
        }

        $obj = $this->ok($this->api()->get('/app/api/clients'), 'listClients');
        $clients = is_array($obj) ? ($obj['clients'] ?? []) : [];

        return $this->clients = array_values(array_filter(
            is_array($clients) ? $clients : [],
            'is_array',
        ));
    }

    /**
     * The first client with this name, or null.
     *
     * «First» is a decision, not an accident: the panel permits duplicate names, so something has to
     * pick, and picking consistently everywhere (here and in getAccounts) is what keeps a read and a
     * subsequent write addressing the same row.
     */
    private function clientByName(string $name): ?array
    {
        foreach ($this->allClients() as $client) {
            if (($client['name'] ?? null) === $name) {
                return $client;
            }
        }

        return null;
    }

    /**
     * Whole rows by id — `?id=1,2`. The list leaves out `config`, `links`, `delayStart`, `autoReset`,
     * `resetDays` and `nextReset`; a write that omits any of them saves it as zero.
     *
     * `config` and `links` are also kept as the panel sent them, under `raw`: decoded to PHP arrays an
     * empty `{}` would go back as `[]`.
     *
     * @param  list<int>  $ids
     * @return list<array<string,mixed>>
     */
    private function fullClients(array $ids): array
    {
        $res = $this->api()->get('/app/api/clients', ['id' => implode(',', $ids)]);
        $rows = $this->ok($res, 'getClients')['clients'] ?? [];
        $objects = $res->object()->obj->clients ?? [];

        $out = [];
        foreach (is_array($rows) ? $rows : [] as $i => $row) {
            // An older panel may answer with its whole list; only what was asked for is kept.
            if (is_array($row) && in_array((int) ($row['id'] ?? 0), $ids, true)) {
                $out[] = $row + ['raw' => ['config' => $objects[$i]->config ?? null, 'links' => $objects[$i]->links ?? null]];
            }
        }

        return $out;
    }

    private function requireClient(string $name): array
    {
        $client = $this->clientByName($name);
        if ($client !== null) {
            $client = ($this->fullClients([(int) $client['id']])[0] ?? []) + $client;
        }

        if ($client === null) {
            throw new RuntimeException("S-UI: client [{$name}] not found on panel #{$this->panel->id}.");
        }

        return $client;
    }

    /**
     * Apply a change — read-modify-write, because `edit` replaces the whole client.
     *
     * Sending only the changed keys silently blanks everything else (volume back to unlimited, the
     * credential regenerated, the inbound detached), so the panel's own full row is always the base.
     */
    private function edit(string $externalId, array $changes, string $op): AccountResult
    {
        $client = $this->requireClient($externalId);

        $payload = [
            'id' => (int) $client['id'],
            'name' => (string) $client['name'],
            'enable' => (bool) ($client['enable'] ?? true),
            'inbounds' => array_values(array_map('intval', (array) ($client['inbounds'] ?? []))),
            // Only a panel too old to hand out the full row leaves the credential to be recovered.
            'config' => $changes['config'] ?? $client['raw']['config'] ?? $this->existingCredential($client),
            // The panel rebuilds its own links and keeps the external ones a seller added.
            'links' => $client['raw']['links'] ?? [],
            'volume' => (int) ($client['volume'] ?? 0),
            'expiry' => self::expirySeconds($client['expiry'] ?? 0),
            'up' => (int) ($client['up'] ?? 0),
            'down' => (int) ($client['down'] ?? 0),
            'desc' => (string) ($client['desc'] ?? ''),
            'group' => (string) ($client['group'] ?? ''),
            'remark' => (string) ($client['remark'] ?? ''),
            'delayStart' => (bool) ($client['delayStart'] ?? false),
            'autoReset' => (bool) ($client['autoReset'] ?? false),
            'resetDays' => (int) ($client['resetDays'] ?? 0),
            'nextReset' => (int) ($client['nextReset'] ?? 0),
        ];

        $this->save('clients', 'edit', array_merge($payload, $changes));
        $this->clients = null;

        return $this->getAccount($externalId);
    }

    /**
     * The client's current credential, recovered from the panel's subscription output — for a panel
     * too old to return `config` by id. `config` is required on edit, and a fresh one would break the
     * configs already on the customer's devices, so a secret that cannot be recovered refuses the edit.
     */
    private function existingCredential(array $client): array
    {
        $name = (string) ($client['name'] ?? '');
        $secret = $this->secretFromSubscription($name);
        if ($secret === null) {
            throw new RuntimeException("S-UI: the credential of [{$name}] could not be read on panel #{$this->panel->id}, so the edit was not sent.");
        }

        return array_map(fn (array $user) => array_replace(
            $user,
            array_fill_keys(array_intersect(['uuid', 'password', 'auth_str'], array_keys($user)), $secret),
        ), $this->credentials($name));
    }

    /**
     * Pull the uuid/password out of the base64 subscription body.
     *
     * The subscription service listens on its own port (subURI), separately from the panel API, and
     * needs no authentication — so this is a plain GET rather than an api() call.
     */
    private function secretFromSubscription(string $name): ?string
    {
        $base = $this->subUri();
        if ($base === '' || $name === '') {
            return null;
        }

        try {
            $res = Http::timeout(10)
                ->withOptions(self::transportOptions($this->panel))
                ->get(rtrim($base, '/').'/'.$name);

            if (! $res->successful()) {
                return null;
            }

            $body = trim($res->body());
            // The body is base64 of newline-separated config URIs; a panel with plain output is
            // handled by falling through to the raw body.
            $decoded = base64_decode($body, true);
            $text = ($decoded !== false && $decoded !== '') ? $decoded : $body;

            // vless:// and trojan:// carry the secret as the userinfo before the @.
            if (preg_match('#(?:vless|trojan|tuic|hysteria2?)://([^@\s]+)@#i', $text, $m) === 1) {
                return rawurldecode($m[1]);
            }

            // vmess:// is base64 JSON with the uuid under `id`.
            if (preg_match('#vmess://([A-Za-z0-9+/=]+)#', $text, $m) === 1) {
                $json = json_decode((string) base64_decode($m[1], true), true);
                if (is_array($json) && ! empty($json['id'])) {
                    return (string) $json['id'];
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return null;
    }

    /** The single write endpoint. `$data` is JSON-encoded unless it is already a scalar id. */
    private function save(string $object, string $action, mixed $data): mixed
    {
        return $this->ok($this->api()->asForm()->post('/app/api/save', [
            'object' => $object,
            'action' => $action,
            'data' => is_scalar($data) ? (string) $data : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]), $object.'.'.$action);
    }

    /** The panel's own subscription base, e.g. «http://host:2096/sub/». */
    private function subUri(): string
    {
        if ($this->subUri !== null) {
            return $this->subUri;
        }

        try {
            $obj = $this->ok($this->api()->get('/app/api/load'), 'subUri');
            $uri = is_array($obj) ? (string) ($obj['subURI'] ?? '') : '';
        } catch (Throwable) {
            $uri = '';
        }

        return $this->subUri = $uri;
    }

    private function toResult(array $c): AccountResult
    {
        $volume = (int) ($c['volume'] ?? 0);
        $name = (string) ($c['name'] ?? '');
        $held = self::isHeld($c);
        $base = $this->subUri();

        return new AccountResult(
            externalId: $name,
            // Derived from the NAME — there is no per-client subscription token on this panel.
            subscriptionUrl: $base !== '' && $name !== '' ? rtrim($base, '/').'/'.$name : null,
            // Per-config URIs live behind the subscription service, so a read carries none and
            // ConfigDelivery falls back to the subscription link.
            configs: [],
            // The live pair, NOT totalUp/totalDown — those survive a reset and would make
            // resetTraffic() look like it did nothing.
            usedTrafficBytes: (int) ($c['up'] ?? 0) + (int) ($c['down'] ?? 0),
            dataLimitGb: $volume > 0 ? round($volume / self::GB, 3) : null,
            expiresAt: $held ? null : $this->parseExpiry(self::expirySeconds($c['expiry'] ?? 0)),
            status: $this->statusFor($c),
            notStarted: $held,
            holdDays: $held && (int) ($c['resetDays'] ?? 0) > 0 ? (int) $c['resetDays'] : null,
            raw: array_diff_key($c, ['raw' => true]),
        );
    }

    /** Waiting for its first traffic. With `autoReset` the days are a volume cycle, not a length. */
    private static function isHeld(array $c): bool
    {
        return (bool) ($c['delayStart'] ?? false)
            && ! ($c['autoReset'] ?? false)
            && self::expirySeconds($c['expiry'] ?? 0) === 0;
    }

    private function statusFor(array $c): string
    {
        if (($c['enable'] ?? true) === false) {
            return 'disabled';
        }
        if (self::isHeld($c)) {
            return 'on_hold';
        }

        $volume = (int) ($c['volume'] ?? 0);
        $used = (int) ($c['up'] ?? 0) + (int) ($c['down'] ?? 0);
        if ($volume > 0 && $used >= $volume) {
            return 'limited';
        }

        $expiry = self::expirySeconds($c['expiry'] ?? 0);
        if ($expiry > 0 && $expiry < now()->getTimestamp()) {
            return 'expired';
        }

        return 'active';
    }

    private function ok(Response $res, string $op): mixed
    {
        if (! $res->successful() || $res->json('success') !== true) {
            throw new PanelRequestFailed(sprintf(
                'S-UI %s failed (HTTP %d): %s',
                $op,
                $res->status(),
                trim((string) $res->json('msg')) ?: $res->body(),
            ), $res->status());
        }

        return $res->json('obj');
    }
}
