<?php

namespace App\Panels\VpnUi;

use Illuminate\Support\Str;

/**
 * What vpn-ui's nineteen protocols need from a client entry, in one place.
 *
 * ── Why this is a class and not a `match` inside the adapter ────────────────────────────
 *
 * vpn-ui is the first panel in this fleet where «which field identifies an account» has more
 * than two answers. Every other adapter gets away with a two- or three-arm match written
 * inline (see AlirezaAdapter::credentialFor) because its panel sells vless, vmess, trojan,
 * shadowsocks and little else. Here there are FIVE identity fields across nineteen protocols,
 * and the panel's own source records what happened when that switch was copy-pasted instead
 * of shared — `clientIdentityKey` (web/service/inbound.go:2155):
 *
 *   «This switch used to be copy-pasted into five places plus twice more in the browser, and
 *    the copies drifted apart. The newer username+password protocols (openconnect, sstp,
 *    ikev2) were added to the browser's list and to AddInbound's but to none of the other
 *    three, so an edit was keyed on the password client-side while the backend looked the
 *    account up by id. Nothing ever matched.»
 *
 * The panel fixed that by having one function. Copying the switch into an adapter — and then
 * into a test, and into a config-rendering path — would be re-importing the same bug on our
 * side of the wire, so this is the single copy and everything asks it.
 *
 * ── The mapping is READ FROM the panel, not guessed ────────────────────────────────────
 *
 * IDENTITY_FIELD below mirrors `clientIdentityKey` arm for arm, and it is also the field the
 * panel reports back per membership as `AccountMembershipView.ClientId` — so the adapter
 * prefers the panel's own answer at runtime and uses this map only where it must act BEFORE
 * an account exists (i.e. minting credentials at create time). Where the two could disagree,
 * the panel wins.
 */
final class VpnUiProtocols
{
    /**
     * The settings-JSON field each protocol identifies an account by.
     *
     * Mirrors web/service/inbound.go clientIdentityKey(). `id` is the default arm there, and
     * it is deliberately overloaded: a uuid for vmess/vless/tuic, a login NAME for ssh, and a
     * copy of the email for wg-c/awg/gre/mtproto. IDENTITY_SOURCE below says which of those
     * three an `id` actually holds, because that difference decides what we must generate.
     *
     * @var array<string,string>
     */
    public const IDENTITY_FIELD = [
        // Username+password VPNs: the PASSWORD is the identity, not the username. The panel's
        // reason is worth keeping: the username is the field operators rename, and a key that
        // moves mid-edit cannot be matched against the one the modal opened with.
        'l2tp' => 'password',
        'pptp' => 'password',
        'openvpn' => 'password',
        'openconnect' => 'password',
        'sstp' => 'password',
        'ikev2' => 'password',
        // Password-credential Xray protocols.
        'trojan' => 'password',
        'anytls' => 'password',
        'naive' => 'password',
        // Shadowsocks is the one protocol keyed on the email itself.
        'shadowsocks' => 'email',
        // Hysteria's own credential field.
        'hysteria' => 'auth',
        'hysteria2' => 'auth',
        // The overloaded `id` arm.
        'vmess' => 'id',
        'vless' => 'id',
        'tuic' => 'id',
        'ssh' => 'id',
        'wg-c' => 'id',
        'awg' => 'id',
        'gre' => 'id',
        'mtproto' => 'id',
    ];

    /**
     * What the `id` field must CONTAIN for a protocol, for the protocols keyed on `id`.
     *
     * Three different things wear one key name, and posting the wrong one is not a degraded
     * account — it is a rejected write («empty client ID») or, for the email-identity four, a
     * request to `/updateClient/undefined`.
     *
     * @var array<string,string>
     */
    public const ID_HOLDS = [
        'vmess' => 'uuid',
        'vless' => 'uuid',
        'tuic' => 'uuid',
        'ssh' => 'login',    // a real login name, not the email
        'wg-c' => 'email',   // id must EQUAL the email; keys are minted server-side
        'awg' => 'email',
        'gre' => 'email',
        'mtproto' => 'email',
        // The seven login VPNs key on the password, but their `id` still carries the login
        // name — that is the value written into whitespace-delimited credential files and,
        // on openvpn, into a per-inbound client-config-dir FILENAME.
        'l2tp' => 'login',
        'pptp' => 'login',
        'openvpn' => 'login',
        'openconnect' => 'login',
        'sstp' => 'login',
        'ikev2' => 'login',
    ];

    /** Protocols whose `id` is a login name, and therefore held to the panel's username rules. */
    public const LOGIN_PROTOCOLS = [
        'l2tp', 'pptp', 'openvpn', 'openconnect', 'sstp', 'ikev2', 'ssh',
    ];

    /**
     * Protocols that hand the account a tunnel IP out of a panel-managed pool.
     *
     * Relevant to selling rather than to provisioning: a pool has a finite `capacity` (see
     * GET /:id/addressing), so an inbound of one of these can be FULL in a way a vless
     * inbound never is, and the create then fails on admission rather than on anything the
     * bot did wrong.
     */
    public const POOL_PROTOCOLS = [
        'l2tp', 'pptp', 'openvpn', 'openconnect', 'sstp', 'ikev2', 'wg-c', 'awg', 'gre',
    ];

    /**
     * Protocols the panel refuses to serve one account on TWICE.
     *
     * `AccountService.ValidateMembershipSet` rejects a membership set naming two inbounds of
     * the same protocol when that protocol is one of these, and the whole request fails — so
     * a fan-out across «all locations» that happens to include two l2tp inbounds does not
     * create a partial account, it creates nothing.
     *
     * The cause is the bare NAS-Identifier: these three run through one shared daemon per
     * protocol which reports `l2tp` rather than `l2tp-3`, so the in-binary RADIUS server has
     * nothing to resolve the inbound by and matches first-wins on the lowest id. openvpn,
     * openconnect and sstp send `<proto>-<inboundId>` and are unaffected.
     */
    public const ONE_INBOUND_ONLY = ['l2tp', 'pptp', 'ikev2'];

    /** Everything the panel can serve an account on. */
    public static function all(): array
    {
        return array_keys(self::IDENTITY_FIELD);
    }

    public static function normalise(?string $protocol): string
    {
        return strtolower(trim((string) $protocol));
    }

    /** The settings field this protocol's clients are addressed by; `id` for anything unknown. */
    public static function identityField(?string $protocol): string
    {
        return self::IDENTITY_FIELD[self::normalise($protocol)] ?? 'id';
    }

    /** Is this a protocol whose accounts draw a tunnel address from a panel-managed pool? */
    public static function usesAddressPool(?string $protocol): bool
    {
        return in_array(self::normalise($protocol), self::POOL_PROTOCOLS, true);
    }

    /** May an account hold more than one membership of this protocol? */
    public static function allowsMultipleInbounds(?string $protocol): bool
    {
        return ! in_array(self::normalise($protocol), self::ONE_INBOUND_ONLY, true);
    }

    /**
     * The value a protocol's `id` field must carry for THIS account.
     *
     * Returns null where the protocol does not key on `id` and carries no login name either
     * (trojan, anytls, naive, shadowsocks, hysteria) — there the credential lives in
     * `password` or `auth` and an `id` is simply not part of the entry.
     */
    public static function idFor(?string $protocol, string $email, string $uuid, string $login): ?string
    {
        return match (self::ID_HOLDS[self::normalise($protocol)] ?? null) {
            'uuid' => $uuid,
            'email' => $email,
            'login' => $login,
            default => null,
        };
    }

    /**
     * A login name the panel will accept, derived from the account label.
     *
     * The panel rejects a VPN username containing whitespace, a control character, `>`, `/`,
     * `\`, or the literal `.` / `..`, because the credential files are whitespace-delimited
     * and on openvpn the value becomes a filename under the per-inbound client-config-dir.
     * Our labels («ali_123») already satisfy that, so this is a guard rather than a
     * transformation — but it is the guard that keeps a seller's odd `name_id` template from
     * failing every login-protocol sale with a message about a path separator.
     */
    public static function loginName(string $label): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_\-@]/', '_', $label) ?? '';
        $safe = trim($safe, '_');

        // `.` and `..` are rejected outright, and an empty name is «empty client ID».
        return ($safe === '' || $safe === '.' || $safe === '..') ? 'u'.Str::random(10) : $safe;
    }

    /**
     * A password of the shape EVERY protocol in a membership set will accept.
     *
     * Shadowsocks is the constraint and the only one: a 2022-blake3 cipher takes a base64 key
     * of an exact byte width (16 for aes-128, 32 for the rest) and xray refuses to start on
     * anything else — a wrong-width key does not weaken one account, it takes the whole
     * inbound down. The panel makes the same observation from the other side and draws the
     * conclusion this method implements: «Every other protocol takes any string, so the
     * strict shape satisfies all of them at once.»
     *
     * So when any member inbound is a 2022 shadowsocks, the strict key is generated and used
     * for all of them; otherwise a plain alphanumeric secret, which stays readable in a
     * credential file and carries no `/` or `+` for an operator to mis-copy.
     *
     * @param  list<string>  $methods  the `method` of every shadowsocks inbound in the set
     */
    public static function password(array $methods): string
    {
        foreach ($methods as $method) {
            $method = strtolower((string) $method);
            if (str_contains($method, '2022')) {
                return base64_encode(random_bytes(str_contains($method, 'aes-128') ? 16 : 32));
            }
        }

        return Str::random(32);
    }
}
