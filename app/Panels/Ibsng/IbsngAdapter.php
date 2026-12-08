<?php

namespace App\Panels\Ibsng;

use App\Panels\AbstractPanelAdapter;
use App\Panels\Data\AccountResult;
use App\Panels\Data\AccountSpec;
use App\Panels\Data\PanelHealth;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\Exceptions\UnsupportedPanelOperation;
use App\Support\LoginCredential;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use DOMDocument;
use DOMNode;
use DOMXPath;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * IBSng — an ISP billing system with a RADIUS back end, driven through its ADMIN WEB PAGES.
 *
 * ── Where this comes from ──────────────────────────────────────────────────────────────────────
 *
 * IBSng's own JSON/XML-RPC handler API (port 1237) is poorly documented, and the Mirza bot — the reference
 * the owner asked this adapter to match — drives the panel the way a browser does: one logged-in session
 * (cookie), form posts to the admin pages. The URLs, form-field names and page labels below are facts about
 * that web UI, learned from that flow; the code is this repo's own. NOT VERIFIED AGAINST A LIVE IBSng:
 * tests/Feature/IbsngPanelTest.php drives a simulator shaped from those pages.
 *
 *   login      POST /IBSng/admin/              username, password  → «admin_index» in the answer (a redirect's
 *                                                                  Location header carries it)
 *   lookup     GET  /IBSng/admin/user/user_info.php?normal_username_multi=<name>
 *                                              → «does not exists», or the user's info page (user id in the
 *                                                `change_credit.php?user_id=N` link, group in the
 *                                                `group_info.php?group_name=G` link, labelled rows for
 *                                                Status, Nearest Expiration Date, Traffic Limit)
 *   password   POST /IBSng/admin/plugins/edit.php   user_id, edit_user=1, attr_edit_checkbox_2=normal_username
 *                                              → the edit form, whose `password` input holds the password
 *   create     POST /IBSng/admin/user/add_new_users.php   (add=1, count=1, credit, owner_name, group_name,
 *                                                edit__normal_username=1) → a redirect naming `user_id=N`;
 *              then POST /IBSng/admin/plugins/edit.php?edit_user=1&user_id=N&… with the username/password form
 *                                              → «user_info.php?user_id_multi» on success, «exist» if taken
 *   delete     POST /IBSng/admin/user/del_user.php   user_id, delete=1, delete_comment, delete_connection_logs,
 *                                                delete_audit_logs → «Successfully»
 *
 * ── The model, and what it cannot do ───────────────────────────────────────────────────────────
 *
 *  1. **A location is an IBSng GROUP**, and the group IS the plan: its traffic limit and its (relative or
 *     absolute) expiration are what the user inherits. The order's own volume and length are not sent — the
 *     seller prepares one group per plan. There is no page the bot can read to LIST groups, so locations are
 *     added by hand (the manual-location wizard asks for the group's exact name).
 *  2. **A read reports what the group gave**: the traffic limit and usage, and the nearest expiration date
 *     (absent until the group's relative expiry has started — then the bot keeps its own computed date).
 *  3. **Nothing about a running account can be changed from here.** Extend, extra volume, a new cap, a usage
 *     reset, disable/enable and a new password are all NOT part of the pages this adapter drives, so they throw
 *     UnsupportedPanelOperation — and the type is in PanelType::FIXED_PLAN, which keeps renewals, extra GB/days
 *     and custom builds from being offered on it at all.
 *  4. No delayed start, no refill cycle, no online list, no IP report, no files.
 *
 * The customer receives a USERNAME and PASSWORD (LoginCredential), as on every IBSng shop.
 */
class IbsngAdapter extends AbstractPanelAdapter
{
    private const GB = 1073741824;

    /** What a group name may be; it ends up in a form field and a URL. */
    private const GROUP = '/^[\p{L}\p{N}_. -]{1,64}$/u';

    private const NAME_UNSAFE = '/[^A-Za-z0-9_.-]/';

    /** Would IBSng's form fields and our URLs carry this as a group name? The location wizard asks it up front. */
    public static function validGroup(string $group): bool
    {
        return preg_match(self::GROUP, trim($group)) === 1;
    }

    private ?CookieJar $jar = null;

    private bool $loggedIn = false;

    protected function web(): PendingRequest
    {
        $this->jar ??= new CookieJar;

        return $this->client()
            ->withOptions(['cookies' => $this->jar])
            ->withoutRedirecting()
            ->withHeaders(['Accept' => 'text/html,*/*'])
            ->asForm();
    }

    public function supportsDelayedStart(): bool
    {
        return false;
    }

    // ── session ─────────────────────────────────────────────────────────

    /** Log in once per adapter instance; the cookie rides every later request. */
    private function login(): void
    {
        if ($this->loggedIn) {
            return;
        }

        $res = $this->web()->post('/IBSng/admin/', [
            'username' => (string) $this->panel->username,
            'password' => (string) ($this->panel->password ?? ''),
        ]);

        if ($res->serverError() || $res->status() === 404) {
            throw new PanelRequestFailed('IBSng login failed (HTTP '.$res->status().'): '.self::briefBody($res->body()), $res->status(), true);
        }
        if (! str_contains(self::output($res), 'admin_index')) {
            throw new PanelRequestFailed("IBSng login refused for panel #{$this->panel->id}: wrong username or password.", $res->status(), true);
        }

        $this->loggedIn = true;
    }

    /** The headers and body together — an answer's redirect target is as much «the page» as its markup. */
    private static function output(Response $res): string
    {
        return (string) ($res->header('Location') ?? '')."\n".$res->body();
    }

    /** @param array<string,mixed> $form */
    private function post(string $path, array $form = [], string $op = 'request'): Response
    {
        $this->login();
        $res = $this->web()->post($path, $form);
        if ($res->serverError()) {
            throw new PanelRequestFailed("IBSng {$op} failed (HTTP {$res->status()}): ".self::briefBody($res->body()), $res->status());
        }

        return $res;
    }

    private function fetch(string $path, string $op): Response
    {
        $this->login();
        $res = $this->web()->get($path);
        if ($res->serverError()) {
            throw new PanelRequestFailed("IBSng {$op} failed (HTTP {$res->status()}): ".self::briefBody($res->body()), $res->status());
        }

        return $res;
    }

    public function health(): PanelHealth
    {
        $start = (int) (microtime(true) * 1000);

        try {
            $this->login();

            return new PanelHealth(reachable: true, latencyMs: (int) (microtime(true) * 1000) - $start);
        } catch (Throwable $e) {
            return new PanelHealth(reachable: false, error: $e->getMessage());
        }
    }

    /** No page lists the groups in a form the bot can rely on: the seller names them. */
    public function listLocations(): array
    {
        $this->login();

        return [];
    }

    // ── accounts ────────────────────────────────────────────────────────

    public function createAccount(AccountSpec $spec): AccountResult
    {
        $group = trim((string) $spec->locationRef);
        if (preg_match(self::GROUP, $group) !== 1) {
            throw new RuntimeException("IBSng createAccount: panel #{$this->panel->id} was given no group to put [{$spec->label}] in — add the group as a location first.");
        }
        $label = $this->safeUsername($spec->label);

        if ($existing = $this->adoptable($spec, $label, $this->tryFind($label))) {
            return $existing;
        }

        return $this->createUnderFreeName(
            $label,
            function (string $name) use ($group) {
                $password = Str::lower(Str::random(10));
                $this->addUser($name, $password, $group);

                return LoginCredential::ensure($this->getAccount($name), $name, $password);
            },
            fn (string $name) => $this->tryFind($name),
            $spec->claim,
        );
    }

    public function getAccount(string $externalId): AccountResult
    {
        $found = $this->lookup($externalId);
        if ($found === null) {
            throw new PanelRequestFailed("IBSng getAccount: no user «{$externalId}» on panel #{$this->panel->id}.", 404);
        }

        return $this->toResult($externalId, $found, $this->passwordOf($found['uid']));
    }

    public function deleteAccount(string $externalId): void
    {
        $found = $this->lookup($externalId);
        if ($found === null) {
            return; // already gone is the desired end state
        }
        $this->deleteById($found['uid']);
    }

    public function listOnline(): array
    {
        return [];
    }

    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        throw $this->unsupported('extend an account', 'Change its group or expiry in IBSng itself.');
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        throw $this->unsupported('add volume', 'Volume comes from the account\'s group.');
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        throw $this->unsupported('set a volume cap', 'Volume comes from the account\'s group.');
    }

    public function resetTraffic(string $externalId): AccountResult
    {
        throw $this->unsupported('reset usage', 'Reset it in IBSng itself.');
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        throw $this->unsupported('lock or unlock an account', 'Lock it in IBSng itself.');
    }

    public function revokeSubscription(string $externalId): AccountResult
    {
        throw $this->unsupported('change the password', 'Change it in IBSng itself.');
    }

    private function unsupported(string $what, string $hint): UnsupportedPanelOperation
    {
        return UnsupportedPanelOperation::for('IBSng', $what, $hint);
    }

    // ── the web pages ───────────────────────────────────────────────────

    /**
     * Find a user by name. null = IBSng says it does not exist; anything that is neither that nor a user page
     * (a login form after the session lapsed, a proxy's own page) is an error, never «absent».
     *
     * @return array{uid:string,html:string}|null
     */
    private function lookup(string $username): ?array
    {
        $res = $this->fetch('/IBSng/admin/user/user_info.php?normal_username_multi='.rawurlencode($username), 'lookup');
        $html = $res->body();

        if (stripos($html, 'does not exists') !== false) {
            return null;
        }
        if (preg_match('/change_credit\.php\?user_id=(\d+)/', $html, $m) !== 1) {
            // The session may simply have expired: log in again, once.
            $this->loggedIn = false;
            $res = $this->fetch('/IBSng/admin/user/user_info.php?normal_username_multi='.rawurlencode($username), 'lookup');
            $html = $res->body();
            if (stripos($html, 'does not exists') !== false) {
                return null;
            }
            if (preg_match('/change_credit\.php\?user_id=(\d+)/', $html, $m) !== 1) {
                // A 404 here is a wrong site path, not «this user is absent» (that is the page's own wording): status 0.
                throw new PanelRequestFailed("IBSng lookup: panel #{$this->panel->id} answered something that is not a user page (HTTP {$res->status()}).", $res->status() === 404 ? 0 : $res->status());
            }
        }

        return ['uid' => $m[1], 'html' => $html];
    }

    private function tryFind(string $name): ?AccountResult
    {
        try {
            return $this->getAccount($name);
        } catch (Throwable) {
            return null;
        }
    }

    private function passwordOf(string $uid): string
    {
        $res = $this->post('/IBSng/admin/plugins/edit.php', ['user_id' => $uid, 'edit_user' => 1, 'attr_edit_checkbox_2' => 'normal_username'], 'password');
        $dom = self::dom($res->body());
        $input = (new DOMXPath($dom))->query("//input[@name='password']")->item(0);

        return $input instanceof \DOMElement ? trim($input->getAttribute('value')) : '';
    }

    private function addUser(string $name, string $password, string $group): void
    {
        $owner = (string) $this->panel->username;

        // 1. an empty user in the group — IBSng answers with a redirect naming its id.
        $created = $this->post('/IBSng/admin/user/add_new_users.php', [
            'submit_form' => 1, 'add' => 1, 'count' => 1, 'credit' => 1,
            'owner_name' => $owner, 'group_name' => $group, 'edit__normal_username' => 1,
        ], 'createAccount');
        if (preg_match('/user_id=(\d+)/', self::output($created), $m) !== 1) {
            throw new PanelRequestFailed('IBSng createAccount: the panel did not say which user it made'
                .(stripos($created->body(), 'group') !== false ? ' (is «'.$group.'» a real group?)' : '').'.', $created->status());
        }
        $uid = $m[1];

        // 2. give it its name and password.
        try {
            $query = http_build_query([
                'edit_user' => 1, 'user_id' => $uid, 'submit_form' => 1, 'add' => 1, 'count' => 1, 'credit' => 1,
                'owner_name' => $owner, 'group_name' => $group, 'edit__normal_username' => 'normal_username',
            ]);
            $saved = $this->post('/IBSng/admin/plugins/edit.php?'.$query, [
                'target' => 'user', 'target_id' => $uid, 'update' => 1, 'edit_tpl_cs' => 'normal_username',
                'attr_update_method_0' => 'normalAttrs', 'has_normal_username' => 't', 'current_normal_username' => '',
                'normal_username' => $name, 'password' => $password, 'normal_save_user_add' => 't', 'credit' => 1,
            ], 'createAccount');
            $out = self::output($saved);

            if (stripos($out, 'exist') !== false) {
                throw new RuntimeException("IBSng createAccount: username «{$name}» already exists");
            }
            if (! str_contains($out, 'user_info.php?user_id_multi')) {
                throw new PanelRequestFailed('IBSng createAccount: the panel did not confirm the new user.', $saved->status());
            }
        } catch (Throwable $e) {
            // The empty user from step 1 would otherwise stay behind, nameless.
            try {
                $this->deleteById($uid);
            } catch (Throwable) {
            }
            throw $e;
        }
    }

    private function deleteById(string $uid): void
    {
        $res = $this->post('/IBSng/admin/user/del_user.php', [
            'user_id' => $uid, 'delete' => 1, 'delete_comment' => '',
            'delete_connection_logs' => 'on', 'delete_audit_logs' => 'on',
        ], 'deleteAccount');

        if (! str_contains(self::output($res), 'Successfully')) {
            throw new PanelRequestFailed('IBSng deleteAccount: the panel did not confirm the deletion.', $res->status());
        }
    }

    // ── reading the user page ───────────────────────────────────────────

    /** @param array{uid:string,html:string} $found */
    private function toResult(string $name, array $found, string $password): AccountResult
    {
        $dom = self::dom($found['html']);
        $xp = new DOMXPath($dom);

        $traffic = self::rowCells($xp, 'Traffic Limit');
        $limitBytes = self::bytes($traffic[0] ?? '');
        $used = self::bytes($traffic[1] ?? '');
        $locked = stripos(implode(' ', self::rowCells($xp, 'Lock')), 'yes') !== false;
        $expiry = self::date(self::rowCells($xp, 'Nearest Expiration Date')[0] ?? '');
        $online = strtolower(self::rowCells($xp, 'Status')[0] ?? '') === 'online';
        $group = preg_match('/group_info\.php\?group_name=([^"&\']+)/', $found['html'], $g) === 1 ? urldecode($g[1]) : null;

        $status = 'active';
        if ($locked) {
            $status = 'disabled';
        } elseif ($expiry !== null && $expiry->isPast()) {
            $status = 'expired';
        } elseif ($limitBytes > 0 && $used >= $limitBytes) {
            $status = 'limited';
        }

        return new AccountResult(
            externalId: $name,
            subscriptionUrl: null,
            // The edit page held no password (a lapsed session, a changed page): no credential, never a blank one.
            configs: $password !== '' ? [LoginCredential::make($name, $password)] : [],
            usedTrafficBytes: $used,
            dataLimitGb: $limitBytes > 0 ? round($limitBytes / self::GB, 3) : null,
            expiresAt: $expiry,
            status: $status,
            locationRefs: $group !== null ? [$group] : null,
            raw: ['uid' => $found['uid'], 'group' => $group, 'online' => $online],
        );
    }

    private static function dom(string $html): DOMDocument
    {
        $dom = new DOMDocument;
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $dom;
    }

    /**
     * The values on the row whose label cell starts with $label: every OTHER cell's text, in order.
     *
     * @return list<string>
     */
    private static function rowCells(DOMXPath $xp, string $label): array
    {
        foreach ($xp->query('//tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $td) {
                if ($td instanceof DOMNode && in_array(strtolower($td->nodeName), ['td', 'th'], true)) {
                    $cells[] = trim((string) preg_replace('/\s+/u', ' ', $td->textContent));
                }
            }
            $cells = array_values(array_filter($cells, fn ($c) => $c !== ''));
            if ($cells !== [] && stripos(rtrim($cells[0], ' :'), $label) === 0) {
                return array_slice($cells, 1);
            }
        }

        return [];
    }

    /** «5.00 GB», «500 MB», «1.5 T»; no number («Unlimited», «---») is 0. */
    private static function bytes(string $text): int
    {
        if (preg_match('/([0-9][0-9,]*\.?[0-9]*)\s*([KMGT])?/i', $text, $m) !== 1) {
            return 0;
        }
        $n = (float) str_replace(',', '', $m[1]);
        $pow = ['' => 3, 'K' => 1, 'M' => 2, 'G' => 3, 'T' => 4][strtoupper($m[2] ?? '')] ?? 3;

        return (int) round($n * (1024 ** $pow));
    }

    private static function date(string $text): ?CarbonImmutable
    {
        $text = trim($text);
        if ($text === '' || str_starts_with($text, '--')) {
            return null;
        }
        try {
            $date = CarbonImmutable::parse(str_replace('/', '-', $text), config('app.timezone'));
        } catch (Throwable) {
            return null;
        }

        // A panel set to the Jalali calendar prints 14xx years: not a date we can read, so none.
        return $date->year >= 2000 && $date->year <= 2100 ? $date : null;
    }

    private function safeUsername(string $label): string
    {
        $name = preg_replace(self::NAME_UNSAFE, '_', $label) ?? $label;

        return str_pad(mb_substr(trim($name, '_.-'), 0, self::MAX_USERNAME), 3, '_');
    }
}
