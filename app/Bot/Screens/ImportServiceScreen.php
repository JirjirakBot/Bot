<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Contracts\FindsAccountsByCredential;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Data\AccountResult;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\BotText;
use App\Support\CodeGuesses;
use App\Support\OfferCode;
use App\Support\SubscriptionLinks;
use App\Support\Ui;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Adopting a service the customer already had, bought somewhere else.
 *
 * A shop switching to this bot has customers holding configs it never issued. Without this they stay
 * invisible — no expiry warning, no usage, no renewal — and the shop keeps two systems until the last
 * of them lapses.
 *
 * The customer pastes their config; the bot pulls the identifier out of it, finds the account on one
 * of the shop's own panels, and claims it for them. Only accounts on THIS shop's panels can be
 * adopted, which is the whole security boundary: without it, a pasted config would be a way to claim
 * a stranger's service by knowing its uuid.
 */
class ImportServiceScreen extends BotScreen
{
    /** Prompt the customer to paste a config/subscription they already own (not bought here). */
    public function askConfig(BotContext $context): void
    {
        if (! $context->tenant->switch('import_config', true)) {
            $context->bot->answerCallbackQuery(text: 'این قابلیت غیرفعال است.', show_alert: true);

            return;
        }
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => 'importcfg'])]);
        $importText = BotText::get($context->tenant, 'import_prompt');
        $context->bot->editMessageText(text: $importText, reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    public const BAD_INPUT = '❌ لینک معتبر نیست. «لینک اشتراک» سرویس (با https شروع می‌شود)، لینک کامل یکی از کانفیگ‌ها (vless / vmess / trojan / ss) یا UUID کانفیگ را از برنامهٔ خود کپی کنید و دوباره بفرستید. نام کاربری به‌تنهایی کافی نیست:';

    public const MISMATCH = '❌ این لینک با سرویس پیدا‌شده مطابقت ندارد. «لینک اشتراک» یا لینک کامل و جدید یکی از کانفیگ‌ها را از برنامهٔ خودتان کپی کنید و دوباره بفرستید:';

    public const NO_PROOF = '❌ این سرور امکان تأیید مالکیت سرویس را ندارد. لطفاً از «🆘 پشتیبانی» بخواهید سرویس را به حساب شما اضافه کنند.';

    public const NOT_FOUND = '❌ سرویسی با این لینک روی سرورهای ما پیدا نشد. اگر لینک کانفیگ یا UUID فرستاده‌اید، «لینک اشتراک» همان سرویس را بفرستید:';

    public const ALREADY_YOURS = 'این سرویس از قبل در حساب شما ثبت شده است.';

    public const NOT_ADDABLE = '❌ این سرویس قابل افزودن نیست.';

    public const ADDED = '✅ سرویس شما پیدا و به حسابتان افزوده شد. اکنون می‌توانید آن را تمدید و مدیریت کنید.';

    /** Adopt a config that lives on one of the tenant's own panels into the buyer's account. */
    public function save(BotContext $context, BotUser $user, string $input): void
    {
        if (! $context->tenant->switch('import_config', true)) {
            return;
        }

        $result = $this->adopt($context->tenant, $user, $input);

        match ($result['code']) {
            'invalid' => $this->retry($context, $user, self::BAD_INPUT),
            'notfound' => $this->retry($context, $user, self::NOT_FOUND),
            'mismatch' => $this->retry($context, $user, self::MISMATCH),
            'yours', 'taken', 'blocked', 'noproof' => $context->bot->sendMessage(text: $result['message'], reply_markup: $this->backTo('menu:services')),
            default => $context->bot->sendMessage(
                text: $result['message'],
                reply_markup: new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('📦 مشاهده سرویس', callback_data: "svc:{$result['account']->id}")),
            ),
        };
    }

    private function retry(BotContext $context, BotUser $user, string $text): void
    {
        $this->wizard->arm($user, 'importcfg');
        $context->bot->sendMessage(text: $text, reply_markup: $this->stepKeyboard($user));
    }

    /**
     * Find the pasted service on the shop's own panels and attach it to this customer — the whole
     * rule, without Telegram, so the bot and the mini app cannot disagree about who may take what.
     *
     * The switch is the caller's to check (the bot answers silently, the app with a 403). The
     * security boundary is here: only a service on THIS shop's panels, for this buyer's audience,
     * that nothing in the bot already tracks. A pasted config is no secret — it is forwarded, posted
     * and screenshotted — so without that last check knowing somebody's config string would be
     * enough to take their service.
     *
     * The tracked-service lookup runs across tenants: a reseller's sub-bot searches its PARENT's
     * panels, where the parent's own customers' services live under the parent's tenant id, and a
     * lookup scoped to the sub-bot would find none of them and hand a stranger's service over.
     *
     * @return array{code: 'invalid'|'blocked'|'notfound'|'mismatch'|'noproof'|'yours'|'taken'|'added', message: string, account: ?Account}
     */
    public function adopt(Tenant $tenant, BotUser $user, string $input): array
    {
        $input = trim($input);
        $subToken = $this->subscriptionToken($input);
        $identifier = $this->identifierIn($input);
        // The secrets the paste carries: a config's UUID / password, or a bare UUID on its own.
        $secrets = $subToken === null ? $this->secretsIn($input) : [];
        if ($subToken === null && $secrets === []) {
            return ['code' => 'invalid', 'message' => self::BAD_INPUT, 'account' => null];
        }

        // Every «not found» / «not yours» is a free probe of which usernames exist on the shop's
        // panels; see CodeGuesses.
        $source = OfferCode::source($tenant);
        if (CodeGuesses::blocked('import', $source, $user)) {
            return ['code' => 'blocked', 'message' => CodeGuesses::BLOCKED_TEXT, 'account' => null];
        }

        // Only search panels this buyer is allowed to be on.
        $isReseller = $user->activeReseller() !== null;
        $allowed = $isReseller ? ['all', 'reseller'] : ['all', 'customer'];
        $panels = OfferCode::source($tenant)->panels()
            ->where('status', 'active')
            ->get()
            ->filter(fn ($p) => in_array($p->audience ?? 'all', $allowed, true));

        // The bot's own subscription link («/sub/{token}» on this server) names a service the bot
        // already tracks: answer for it directly rather than asking every panel about a token none of
        // them issued.
        if ($subToken !== null && ($tracked = Account::acrossTenants()->where('sub_token', $subToken)->first()) !== null) {
            if ($tracked->bot_user_id === $user->id) {
                return ['code' => 'yours', 'message' => self::ALREADY_YOURS, 'account' => $tracked];
            }
            CodeGuesses::miss('import', $source, $user);

            return ['code' => 'taken', 'message' => self::NOT_ADDABLE, 'account' => null];
        }

        // Who to look for, and what the panel's own answer must match. A config link names its client
        // in the #fragment and carries the secret; a subscription link is resolved to those first.
        // A bare UUID names nobody: only a panel that can search by it (below) finds it.
        $candidates = match (true) {
            $subToken !== null => $this->subscriptionCandidates($input, $subToken),
            $identifier !== null => [['id' => $identifier, 'config' => $input, 'token' => null]],
            default => [],
        };

        foreach ($panels as $panel) {
            $adapter = app(PanelAdapterFactory::class)->make($panel);
            $found = $this->locate($adapter, $panel, $candidates, $subToken, $secrets);
            if ($found === null) {
                continue;
            }
            ['result' => $result, 'proof' => $proof, 'ids' => $ids] = $found;

            if ($proof === null) {
                return ['code' => 'noproof', 'message' => self::NO_PROOF, 'account' => null];
            }
            if ($proof === false) {
                CodeGuesses::miss('import', $source, $user);

                return ['code' => 'mismatch', 'message' => self::MISMATCH, 'account' => null];
            }

            // Never let someone hijack a config already tracked by the bot (e.g. a real purchase).
            // Every name the panel gave for this secret counts: 3x-ui lists one client per inbound,
            // and the bot may track the service under a sibling's name.
            $owned = Account::acrossTenants()->where('panel_id', $panel->id)
                ->whereIn('external_id', array_values(array_unique([$result->externalId, ...$ids])))->first();
            if ($owned) {
                if ($owned->bot_user_id === $user->id) {
                    return ['code' => 'yours', 'message' => self::ALREADY_YOURS, 'account' => $owned];
                }
                CodeGuesses::miss('import', $source, $user);

                return ['code' => 'taken', 'message' => self::NOT_ADDABLE, 'account' => null];
            }

            $subToken = Str::random(32);
            $subBase = rtrim((string) config('services.telegram.webhook_base_url'), '/');
            $botSub = $subBase ? "{$subBase}/sub/{$subToken}" : null;
            $subUrl = ($result->subscriptionUrl && str_starts_with($result->subscriptionUrl, 'http')) ? $result->subscriptionUrl : $botSub;

            // Every account in the bot belongs to an order — `accounts.order_id` is NOT NULL, because
            // an order is what renew, top-up and the stats read to know what an account IS. An
            // adopted config was never bought here, so it gets the shape the other system-minted
            // fulfilments use: zero-amount, already active, no plan behind it (and therefore not a
            // sale, so it stays out of revenue).
            //
            // Without one the INSERT failed outright — «Field 'order_id' doesn't have a default
            // value» — so «افزودن سرویس قبلی» threw on the last line of a successful panel probe and
            // the customer was told nothing at all. It had never worked.
            $order = Order::create([
                'tenant_id' => $tenant->id,
                'bot_user_id' => $user->id,
                'plan_id' => null,
                'reseller_id' => $user->activeReseller()?->id,
                'type' => 'new',
                'status' => 'active',
                'amount' => 0,
                'currency' => $tenant->currency ?? 'IRT',
                'meta' => ['imported' => true, 'panel_id' => $panel->id],
            ]);

            $account = Account::create([
                'order_id' => $order->id,
                'tenant_id' => $tenant->id,
                'bot_user_id' => $user->id,
                'panel_id' => $panel->id,
                // An adopted config was created outside the bot: we found the panel it lives on by
                // probing, but which node/inbound it belongs to is not something the panel tells
                // us, so it stays unattributed rather than guessing.
                'location_id' => null,
                'external_id' => $result->externalId,
                'sub_token' => $subToken,
                'subscription_url' => $subUrl,
                'configs' => $result->configs,
                'data_limit_gb' => $result->dataLimitGb,
                'used_traffic_bytes' => $result->usedTrafficBytes,
                'expires_at' => $result->expiresAt,
                'status' => $this->normalizeStatus($result->status),
                'last_sync_at' => now(),
                'meta' => ['imported' => true],
            ]);
            AuditLog::record($tenant->id, 'account.imported', (int) $user->telegram_id, $account, ['external_id' => $result->externalId]);

            return ['code' => 'added', 'message' => self::ADDED, 'account' => $account];
        }

        CodeGuesses::miss('import', $source, $user);

        return ['code' => 'notfound', 'message' => self::NOT_FOUND, 'account' => null];
    }

    /**
     * Find the pasted service on one panel and judge the proof. Null when this panel does not have it.
     *
     * A name proves nothing: it is guessable, and a pasted config is forwarded and screenshotted
     * too — but only the holder has the secret INSIDE it (client UUID / password), or the
     * subscription link's own token. What was pasted must match what the panel itself reports for
     * this account. The proof is judged before anything else about the account is said, so a stranger
     * learns nothing from the answer.
     *
     * The names read from the paste are tried first. When none is on this panel, a panel that can
     * search by secret is asked for the client holding it: the configs PasarGuard serves are named
     * after the server, the ones 3x-ui serves after the inbound, and a bare UUID names nobody. The
     * panel matching the secret exactly is itself the proof.
     *
     * @param  list<array{id: string, config: ?string, token: ?string}>  $candidates
     * @param  list<string>  $secrets
     * @return array{result: AccountResult, proof: ?bool, ids: list<string>}|null
     */
    private function locate(PanelAdapter $adapter, Panel $panel, array $candidates, ?string $subToken, array $secrets): ?array
    {
        foreach ($candidates as $candidate) {
            try {
                $result = $adapter->getAccount($candidate['id']);
            } catch (Throwable) {
                continue;   // not on this panel under this name
            }

            return [
                'result' => $result,
                'proof' => $candidate['token'] !== null
                    ? $this->provesToken($candidate['token'], $result)
                    : $this->proves((string) $candidate['config'], $result, $panel),
                'ids' => [],
            ];
        }

        if (! $adapter instanceof FindsAccountsByCredential) {
            return null;
        }

        try {
            if ($subToken !== null) {
                $ids = $adapter->accountsWithSubscriptionToken($subToken);
                if ($ids !== []) {
                    $result = $adapter->getAccount($ids[0]);

                    return ['result' => $result, 'proof' => $this->provesToken($subToken, $result), 'ids' => $ids];
                }

                return null;
            }

            foreach ($secrets as $secret) {
                $ids = $adapter->accountsWithCredential($secret);
                if ($ids !== []) {
                    return ['result' => $adapter->getAccount($ids[0]), 'proof' => true, 'ids' => $ids];
                }
            }
        } catch (Throwable) {
            // A panel that cannot be searched right now does not have it as far as this paste goes.
        }

        return null;
    }

    /**
     * The token of a pasted subscription link («لینک اشتراک»): the long random path segment every
     * panel puts its subscription behind (PasarGuard/Marzban `/sub/{token}`, 3x-ui `/sub/{subId}`,
     * a custom prefix or a format suffix around it). Null when the text is not such a link.
     *
     * Customers of PasarGuard shops hold this link, not a config: their configs' #fragment is the
     * server's name («🇦🇪 UAE 1»), never the username, so a config alone finds nothing there.
     */
    private function subscriptionToken(string $input): ?string
    {
        if (preg_match('#^https?://[^\s]+$#i', $input) !== 1) {
            return null;
        }

        return $this->tokenSegment((string) parse_url($input, PHP_URL_PATH));
    }

    /**
     * The LAST path segment that looks like a secret token (16+ URL-safe characters), or null.
     *
     * By place, not by length: a shop's own sub path (`/my-shop-subscription/{subId}`) can be longer
     * than the token behind it, and that part is the same for every customer. A format name after the
     * token («…/full-singbox.json») is not one.
     */
    private function tokenSegment(string $path): ?string
    {
        foreach (array_reverse(explode('/', $path)) as $segment) {
            if ($this->looksLikeToken($segment)
                && preg_match('/\.(json|txt|ya?ml)$|^(full-)?(sing-?box|clash|xray|outline|v2ray)/i', $segment) !== 1) {
                return $segment;
            }
        }

        return null;
    }

    private function looksLikeToken(string $segment): bool
    {
        return strlen($segment) >= 16 && preg_match('/^[A-Za-z0-9._=~-]+$/', $segment) === 1;
    }

    /**
     * The token in the address a PANEL reports for an account: its last segment, always. When that is
     * short, or is only the account's name, the address holds no secret and proves nothing — the part
     * before it belongs to every customer of the panel.
     */
    private function reportedToken(AccountResult $account): ?string
    {
        $segments = array_filter(explode('/', (string) parse_url((string) $account->subscriptionUrl, PHP_URL_PATH)), fn (string $s) => $s !== '');
        $last = (string) end($segments);

        return $this->looksLikeToken($last) && strcasecmp($last, $account->externalId) !== 0 ? $last : null;
    }

    /**
     * The names to look a subscription link up by. Marzban and older PasarGuard answer `{link}/info`
     * with the username; current PasarGuard leaves it out of /info but names the user in the
     * subscription's own `Content-Disposition` (filename="{username}"). The token is then the proof.
     * A panel with neither (3x-ui) serves the configs, whose #fragment is the client's email when the
     * panel names them so — each is tried as if it had been pasted, so the usual secret check applies;
     * when it names them after the inbound instead, locate() asks the panel for the token itself.
     * Every read is size-capped and refuses private addresses.
     *
     * @return list<array{id: string, config: ?string, token: ?string}>
     */
    private function subscriptionCandidates(string $link, string $token): array
    {
        $base = (string) strstr($link.'?', '?', true);
        $at = strrpos($base, $token);
        if ($at === false) {
            return [];
        }
        $base = substr($base, 0, $at + strlen($token));

        // The name the server gives goes first, but the configs are still read: a server that puts
        // something other than the username in its header must not cost the panels that name their
        // configs after the client the one way they are found.
        $out = [];
        $username = $this->userNamedBy($base);
        if ($username !== null) {
            $out[$username] = ['id' => $username, 'config' => null, 'token' => $token];
        }
        foreach (SubscriptionLinks::fetch($link, null, 8, peerCheck: true)['links'] as $config) {
            $id = $this->identifierIn((string) $config);
            if ($id !== null && $this->secretsIn((string) $config) !== [] && ! isset($out[$id])) {
                $out[$id] = ['id' => $id, 'config' => (string) $config, 'token' => null];
            }
            if (count($out) >= 3) {
                break;   // each name is one call per panel
            }
        }

        return array_values($out);
    }

    /**
     * Does the subscription link that was pasted belong to this account?
     *
     * Where the panel keeps one token per client (3x-ui's subId, Hiddify's UUID), the link it reports
     * carries the same token, and that equality is the proof.
     *
     * PasarGuard and Marzban sign a fresh token into every answer (the time is part of it), so the
     * token the panel reports never equals the one the customer holds, though both are valid; an
     * equality test refused every such link. There the pasted token is put on the panel's OWN
     * subscription address — taken from the panel's authenticated answer, never from the paste, so a
     * link on a server somebody else runs proves nothing — and the panel is asked whose it is.
     *
     * @return bool|null null when the panel reports no subscription link, or its server cannot say
     */
    private function provesToken(string $token, AccountResult $account): ?bool
    {
        $reported = (string) $account->subscriptionUrl;
        $own = $this->reportedToken($account);
        if ($own === null || ! str_starts_with($reported, 'http')) {
            return null;
        }
        if (hash_equals($own, $token)) {
            return true;
        }

        $base = (string) strstr($reported.'?', '?', true);
        $at = strrpos($base, $own);
        if ($at === false) {
            return null;
        }
        $trusted = substr($base, 0, $at).$token;

        $info = SubscriptionLinks::fetchRaw($trusted.'/info', null, 8, peerCheck: true);
        $sub = null;
        $name = $this->usernameIn($info['body']);
        if ($name === null) {
            $sub = SubscriptionLinks::fetchRaw($trusted, null, 8, peerCheck: true);
            $name = $this->fileNameIn($sub['content_disposition']);
        }
        if ($name !== null) {
            return hash_equals($account->externalId, $name);
        }

        // The panel's own server refused the token outright (4xx): it is nobody's there. A 5xx, a
        // timeout or a refused address only says the server cannot answer now — no proof either way,
        // and never a guess counted against the customer.
        if ($this->refused($info) && $sub !== null && $this->refused($sub)) {
            return false;
        }

        return null;
    }

    /** @param  array{error: ?string, status?: int}  $answer */
    private function refused(array $answer): bool
    {
        $status = $answer['status'] ?? 0;

        return $answer['error'] === SubscriptionLinks::ERR_HTTP && $status >= 400 && $status < 500;
    }

    /** The username a Marzban-lineage subscription server gives for `{base}/info` or in its own answer. */
    private function userNamedBy(string $base): ?string
    {
        $name = $this->usernameIn(SubscriptionLinks::fetchRaw($base.'/info', null, 8, peerCheck: true)['body']);

        return $name ?? $this->fileNameIn(SubscriptionLinks::fetchRaw($base, null, 8, peerCheck: true)['content_disposition']);
    }

    private function usernameIn(?string $body): ?string
    {
        $name = is_string($body) ? (json_decode($body, true)['username'] ?? null) : null;

        return is_string($name) && $name !== '' && mb_strlen($name) <= 64 ? $name : null;
    }

    /** `attachment; filename="{username}"` (or `filename*=UTF-8''…`) → the username; null otherwise. */
    private function fileNameIn(?string $disposition): ?string
    {
        if (! is_string($disposition) || preg_match("/filename\\*=(?:UTF-8'[^']*')?([^;]+)/i", $disposition, $m) !== 1
            && preg_match('/filename\\s*=\\s*"?([^";]+)"?/i', $disposition, $m) !== 1) {
            return null;
        }
        $name = trim(rawurldecode(trim($m[1])), "\" \t");

        return $name !== '' && mb_strlen($name) <= 64 ? $name : null;
    }

    private function normalizeStatus(?string $status): string
    {
        return ProvisioningService::normalizeStatus($status);
    }

    /**
     * The secrets a paste carries: a config link's client UUID / password, or a bare config UUID on
     * its own (what a customer copies from the app's «edit config» screen). Empty when it carries none.
     */
    private function secretsIn(string $input): array
    {
        $input = trim($input);
        $out = [];
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $input) === 1) {
            $out[] = strtolower($input);
        } elseif (str_starts_with($input, 'vmess://')) {
            $json = json_decode((string) base64_decode(substr($input, 8), true), true);
            if (is_array($json) && is_string($json['id'] ?? null)) {
                $out[] = $json['id'];
            }
        } elseif (preg_match('#^(?:vless|trojan|ss)://([^@/?\#]+)@#', $input, $m) === 1) {
            $user = rawurldecode($m[1]);
            $out[] = $user;
            $decoded = base64_decode($user, true);
            if (is_string($decoded) && str_contains($decoded, ':')) {
                $out[] = substr($decoded, strpos($decoded, ':') + 1);   // ss: method:password
            }
        }

        // Too short to be a secret (a guessable id) proves nothing.
        return array_values(array_filter($out, fn ($v) => is_string($v) && strlen($v) >= 8));
    }

    /**
     * Does the pasted link hold a secret the panel reports for this account?
     *
     * @return bool|null true = matches; false = does not; null = the panel's links carry no secret to compare
     */
    private function proves(string $input, AccountResult $account, ?Panel $panel = null): ?bool
    {
        // Older 3x-ui (no clients/links API) and a few other panels report only the subscription URL,
        // which carries a sub id, not the client's secret: read the configs from the subscription
        // itself (size-capped, peer-checked fetch). With neither, there is nothing to compare — that is
        // «noproof» (ask support), never a «mismatch» counted as a guess against a real owner.
        $configs = $account->configs;
        if ($configs === [] && (string) $account->subscriptionUrl !== '') {
            $configs = SubscriptionLinks::fetch((string) $account->subscriptionUrl, $panel, peerCheck: true)['links'];
        }
        if ($configs === []) {
            return null;
        }

        $hay = [];
        foreach ($configs as $c) {
            $c = (string) $c;
            $hay[] = $c;
            if (str_starts_with($c, 'vmess://')) {
                $hay[] = (string) base64_decode(substr($c, 8), true);
            }
        }
        $hay = trim(implode("\n", $hay));
        if ($hay === '') {
            return null;
        }

        foreach ($this->secretsIn($input) as $secret) {
            if (str_contains($hay, $secret)) {
                return true;
            }
        }

        return false;
    }

    /** Pull the panel-side identity (3x-ui email / PasarGuard username) out of a pasted config. */
    private function identifierIn(string $input): ?string
    {
        $input = trim($input);
        if ($input === '') {
            return null;
        }

        // vmess:// is base64-encoded JSON; the remark is `ps`.
        if (str_starts_with($input, 'vmess://')) {
            $decoded = json_decode((string) base64_decode(substr($input, 8), true), true);
            $id = is_array($decoded) ? ($decoded['ps'] ?? $decoded['email'] ?? null) : null;

            return is_string($id) && $id !== '' ? mb_substr($id, 0, 64) : null;
        }

        // vless/trojan/ss carry the identity in the #fragment (the 3x-ui client email).
        if (preg_match('#^(vless|trojan|ss)://#', $input) && str_contains($input, '#')) {
            $frag = rawurldecode(substr(strrchr($input, '#'), 1));

            return $frag !== '' ? mb_substr($frag, 0, 64) : null;
        }

        // A bare username is no longer accepted: it proves nothing (see proves()).

        return null;
    }
}
