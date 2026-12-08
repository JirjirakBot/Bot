<?php

namespace App\Models;

use App\Bot\Kernel\Guards;
use App\Models\Concerns\BelongsToTenant;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Str;

/**
 * A person who runs one shop, as a web-console login.
 *
 * The counterpart of Reseller for the `/store` panel: same idea, different subject. Credentials are
 * minted in the BOT, because the bot already knows who is asking — a shop owner tapping «🌐 پنل وب»
 * has been authenticated by Telegram, so there is no address to verify and no email to send.
 *
 * ── Authority is not stored here ────────────────────────────────────────────────────────────
 *
 * The row is a credential, not a permission. Whether this person may still open the console is asked
 * of the SHOP every time they load a page — the same `branding.admin_ids` the bot asks — so taking
 * somebody off the admin team locks them out of the web panel at once, with nothing to remember to
 * revoke. A credential whose authority is a copy of the real one is a credential that outlives it.
 */
class TenantAdmin extends Authenticatable implements FilamentUser, HasName
{
    /**
     * Scoped like the customer data it sits beside.
     *
     * Inside a bot request the tenant is bound, so a forgotten clause cannot read another shop's
     * credential row — and the login itself is unaffected, because a `/store` request binds no tenant
     * and an unbound context deliberately does not filter (see TenantIsolationTest). The panel's own
     * isolation does not depend on this; it is the second lock on the same door.
     */
    use BelongsToTenant;

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = [
        'password' => 'hashed',
        'password_set_at' => 'datetime',
        'last_login_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Still allowed in?
     *
     * Three questions, and the third is the one that matters: the shop must still call this person an
     * admin. The other two keep a suspended shop's console shut, which is the same answer its bot
     * gives.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        $tenant = $this->tenant;

        if (! $tenant || $tenant->status !== 'active') {
            return false;
        }

        return app(Guards::class)->isAdmin($tenant, (int) $this->telegram_id);
    }

    public function getFilamentName(): string
    {
        $name = trim((string) $this->name);

        return $name !== '' ? $name : (string) $this->username;
    }

    /**
     * Issue or re-issue this person's console login, returning the plaintext password ONCE.
     *
     * Rotating rather than refusing is deliberate: somebody asking for their credentials a second
     * time has lost them, and the alternative — «you already have one» — leaves them with a console
     * they cannot open. The old password stops working the moment this returns.
     *
     * @return array{0: self, 1: string} the row, and the password nobody can read again
     */
    public static function issueFor(Tenant $tenant, int $telegramId, ?string $name = null): array
    {
        // acrossTenants(), because the tenant is an ARGUMENT here and not the ambient one. Called
        // from a bot request the global scope would add the current shop to the clause, find nothing
        // for any other shop, and create a duplicate row that the unique index then refuses.
        $admin = self::acrossTenants()
            ->where('tenant_id', $tenant->id)
            ->where('telegram_id', $telegramId)
            ->first()
            ?? self::make(['tenant_id' => $tenant->id, 'telegram_id' => $telegramId]);

        // Generated, never typed. A password a shop owner chooses on a phone keyboard is a password
        // somebody else can guess, and there is no reason for them to choose one: it is copied from
        // the chat into a browser once and then remembered by the browser.
        $password = self::freshPassword();

        $admin->fill([
            'username' => $admin->username ?: self::mintUsername($tenant),
            'password' => $password,
            'name' => $name !== null && trim($name) !== '' ? trim($name) : $admin->name,
            'password_set_at' => now(),
        ])->save();

        return [$admin, $password];
    }

    /**
     * A password that survives being read off a phone screen and typed into a laptop.
     *
     * No `l`, `1`, `O` or `0`: the whole point of this string is that somebody transcribes it, and
     * the characters that cost them a second attempt are the ones that look like each other. Twelve
     * of the remaining alphabet is ~62 bits, which is far past anything a login form will be brute
     * forced with.
     */
    public static function freshPassword(): string
    {
        $alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $out = '';

        for ($i = 0; $i < 12; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }

    /**
     * The shop's slug, or the next free variation of it.
     *
     * Readable on purpose — this is dictated down a phone as often as it is copied — and unique
     * across the install because it is what the login form asks for. A second admin of the same shop
     * gets `shop-2`, so the name still says which shop they belong to.
     */
    public static function mintUsername(Tenant $tenant): string
    {
        $base = Str::slug((string) ($tenant->slug ?: $tenant->bot_username ?: 'shop')) ?: 'shop';
        $base = Str::limit($base, 40, '');

        // acrossTenants(), because `username` is unique across the whole install — it is what the login
        // form asks for. Checked inside a bot request the tenant scope would only look at this shop's
        // own rows, happily mint a name another shop already holds, and hit the unique index.
        if (! self::acrossTenants()->where('username', $base)->exists()) {
            return $base;
        }

        for ($n = 2; $n < 100; $n++) {
            if (! self::acrossTenants()->where('username', "{$base}-{$n}")->exists()) {
                return "{$base}-{$n}";
            }
        }

        return $base.'-'.Str::lower(Str::random(6));
    }
}
