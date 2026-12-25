<?php

namespace App\Models;

use App\Jobs\DeleteWgPanelWebhookJob;
use App\Models\Concerns\StampsMeta;
use App\Panels\PanelType;
use App\Support\ClientGroup;
use App\Support\JsonFlag;
use App\Support\PanelAdminLimits;
use App\Support\PanelOrder;
use App\Support\PanelQuota;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class Panel extends Model
{
    use StampsMeta;

    protected $guarded = [];

    protected $casts = [
        'password' => 'encrypted',
        'token' => 'encrypted',
        'health' => 'array',
        'meta' => 'array',
        'last_health_at' => 'datetime',
        // Nullable on purpose, and the cast preserves that: null means «follow the shop's price»,
        // which has to stay distinguishable from a real price of zero.
        'price_per_gb' => 'integer',
        'price_per_day' => 'integer',
        // The sellable-volume ceiling and its meter. Nullable ceiling means «no ceiling», which the
        // float cast has to preserve for the same reason the two prices above do.
        'sale_quota_gb' => 'float',
        'sold_gb' => 'float',
        // «📶 هزینهٔ هر گیگ مصرف» — Toman per GB of customer traffic; null is «not recorded». See PanelUsage.
        'cost_per_gb' => 'float',
    ];

    /**
     * Adapters that authenticate once and cache the result — a Marzban/PasarGuard JWT for 50
     * minutes, an x-ui (alireza0) session cookie for 30, and Hiddify's discovered client proxy path,
     * which changes exactly when the panel's settings do.
     */
    private const AUTH_CACHE_KINDS = ['jwt', 'session', 'hiddify'];

    /**
     * Drop a cached credential the moment the panel's own credentials move.
     *
     * Nothing did this, and the failure it produced looked like the admin's fix had broken the panel.
     * Move a Marzban panel to a new host and the bot keeps presenting the OLD host's JWT to the new
     * one for up to fifty minutes — a different install signs with a different secret, so every
     * provision fails 401 immediately after an edit that was completely correct. Change the admin
     * username and the bot keeps acting as the previous admin until the token happens to expire.
     *
     * It lives on the model rather than in the edit handler because a panel's credentials are
     * written from four places — the bot wizard, the bot's per-field edit, the Filament resource and
     * the API — and only one of them would ever have remembered to do it.
     */
    protected static function booted(): void
    {
        // A new server joins at the END of the shop's arrangement (Support\PanelOrder). Here rather
        // than in the bot wizard because panels are created from four places — the wizard, both
        // Filament consoles and the API — and born at 0 one of them would jump
        // in front of every server the owner had placed. An explicit position is kept as given.
        static::creating(function (Panel $panel): void {
            if ((int) $panel->sort_order === 0 && $panel->tenant_id) {
                $panel->sort_order = PanelOrder::nextFor((int) $panel->tenant_id);
            }
        });

        // A client group that follows the server's name has to remember the old one — see ClientGroup.
        static::updating(function (Panel $panel): void {
            ClientGroup::rememberRename($panel);
        });

        static::updated(function (Panel $panel): void {
            // base_url and username compare cleanly. The encrypted pair cannot be compared with
            // wasChanged() — a fresh ciphertext every save would report "changed" on every health
            // write — so they are compared through the cast, which decrypts both sides.
            $moved = $panel->wasChanged(['base_url', 'username'])
                || $panel->getOriginal('password') !== $panel->password
                || $panel->getOriginal('token') !== $panel->token;

            if ($moved) {
                $panel->forgetAuthCache();
            }
        });

        static::deleted(function (Panel $panel): void {
            $panel->forgetAuthCache();

            // The bot's webhook on a WGPanel goes with the panel. The row is gone by the time the job
            // runs, so it is handed what it needs to sign the call, and only once the delete has committed.
            if ($panel->type === 'wgpanel' && ($webhookId = $panel->meta['wg_webhook']['id'] ?? null)) {
                DeleteWgPanelWebhookJob::dispatch([
                    'base_url' => (string) $panel->base_url, 'username' => (string) $panel->username, 'password' => (string) $panel->password,
                    'webhook_id' => (string) $webhookId, 'meta' => (array) $panel->meta,
                ])->afterCommit();
            }
        });
    }

    /**
     * Where an adapter caches the credential it authenticated with.
     *
     * A panel that is only being tried (the add wizard probes it before saving) has no id, and the bare
     * id made one key for every such panel of every shop: the session one seller's probe had opened was
     * sent to the next seller's server. An unsaved panel is keyed by its own address and login instead.
     */
    public function authCacheKey(string $kind): string
    {
        $who = $this->id ?? 'try-'.hash('sha256', implode("\n", [
            (string) $this->type, (string) $this->base_url, (string) $this->username, (string) $this->password, (string) $this->token,
        ]));

        return "panel:{$who}:auth:{$kind}";
    }

    public function forgetAuthCache(): void
    {
        foreach (self::AUTH_CACHE_KINDS as $kind) {
            Cache::forget($this->authCacheKey($kind));
        }
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** Services the bot deleted while this panel kept them — PanelLeftovers. */
    public function leftovers(): HasMany
    {
        return $this->hasMany(PanelLeftover::class);
    }

    public function locations(): HasMany
    {
        return $this->hasMany(Location::class);
    }

    /** The x-ui family: 3x-ui (MHSanaei) and x-ui (alireza0) — separate forks, shared data model. */
    private const XUI_FAMILY = ['3x-ui', 'alireza'];

    /**
     * Panel types whose adapter can say who is connected — which is now all of them.
     *
     * It used to be XUI_FAMILY, and that had quietly fallen two panels behind the code: Rebecca,
     * Marzneshin, S-UI and Hiddify all read a per-user «last seen» out of their own user list and
     * had done for some time, so their customers' `last_connect_at` was being stamped correctly and
     * the one feature that reads it — the never-connected nudge — skipped them anyway. Marzban and
     * PasarGuard were the two that genuinely could not answer, and they can now.
     *
     * The list stays rather than the method becoming `return true`, because it is the seam: the next
     * adapter that cannot report online status needs somewhere to say so, and «not in this list» has
     * to keep meaning «do not tell this customer their service looks unused».
     */
    public const REPORTS_ONLINE = ['3x-ui', 'alireza', 'marzban', 'pasarguard', 'marzneshin', 'rebecca', 's-ui', 'hiddify', 'vpn-ui', 'wgdashboard', 'wgpanel', 'nexora', 'remnawave', 'mikrotik', 'ovira'];

    /**
     * Types that CANNOT say who is connected, on purpose and with a reason — the opt-out PanelCapabilityTest reads.
     *
     * IBSng's only per-user «online» signal is a Status cell on each user's info page; there is no page that lists
     * who is online, and one request per customer per sweep is not a price worth paying. WG-Mate's API has no
     * online list either. For these, a null `last_connect_at` means «unknown», so the never-connected nudge must
     * skip them (reportsOnlineStatus() is false).
     */
    public const NO_ONLINE_LIST = ['ibsng', 'wgmate'];

    public function isThreeXui(): bool
    {
        return $this->type === '3x-ui';
    }

    public function isAlireza(): bool
    {
        return $this->type === 'alireza';
    }

    /**
     * Whether this panel can tell us a client is currently connected.
     *
     * Only the x-ui family implements listOnline(); Marzban and PasarGuard return an empty list, so
     * `accounts.last_connect_at` is NEVER written for a service on one of them. Anything that
     * treats a null last_connect_at as "this customer has not used their service" is therefore
     * wrong for those panels — which is exactly how bot:notify-inactive came to tell every
     * Marzban and PasarGuard customer, including the busiest ones, that they had never connected.
     */
    public function reportsOnlineStatus(): bool
    {
        return in_array($this->type, self::REPORTS_ONLINE, true);
    }

    /**
     * The most a server's own custom-build price may be, per GB or per day (Toman).
     *
     * A typo of twenty nines used to be stored as PHP_INT_MAX, and gb × that is a float no `int`
     * can hold: the cast threw (or, warnings off, came out 0 — a free service) on every custom build
     * on the server. A billion per unit keeps the largest build (100 000 GB, 3 650 days) inside an
     * int with room to spare, and is far past any real price.
     */
    public const CUSTOM_PRICE_MAX = 1_000_000_000;

    /** The ceiling of the per-destination change-fee multiplier (locationChangeMultiplier()). */
    public const LOCATION_CHANGE_MULTIPLIER_MAX = 20.0;

    /**
     * Whether this panel enforces a per-account concurrent-connection (device) cap.
     *
     * The «👥 کاربر اضافه» upsell charges for raising it, so it may only be offered where the
     * panel actually applies it — on the others setIpLimit() is a documented no-op and the
     * customer would be paying for a number that changes only in our own database. Both x-ui forks
     * apply it (`limitIp` + their own ip-limit job), and Rebecca stores `ip_limit` on the user
     * itself — the only Marzban-lineage panel that does, which is why it is named here and its
     * siblings are not.
     *
     * vpn-ui enforces one in TWO places and its adapter writes both, which is why it qualifies:
     * `limitIp` (counted out of the Xray access log, so it reaches the Xray-native protocols)
     * and `userLimitOverride` (what the address-pool protocols actually clamp on, in radius.go,
     * openvpn.go, ssh.go and mtproto.go). Writing only the first — which is all an x-ui has —
     * would sell an unenforced number on eleven of its nineteen protocols.
     *
     * @var list<string>
     */
    // PasarGuard's is HWID — devices bound to the subscription, not concurrent connections; the
    // seller is told so wherever the setting is explained (DeviceLimit).
    private const IP_LIMIT_TYPES = ['3x-ui', 'alireza', 'rebecca', 'vpn-ui', 'pasarguard', 'nexora', 'ovira'];

    /**
     * Whether this panel enforces a per-account concurrent-connection (device) cap.
     */
    public function supportsIpLimit(): bool
    {
        return in_array($this->type, self::IP_LIMIT_TYPES, true);
    }

    /**
     * The list itself, so the COPY that describes this capability is derived from it.
     *
     * It was `XUI_FAMILY + 'rebecca'` inline here and, separately, the sentence «روی پنل‌های خانوادهٔ
     * x-ui و Rebecca اعمال می‌شود» typed out twice in the plan wizard. Three statements of one fact,
     * two of them prose — which is the shape every stale comment in this file started as. Add an
     * adapter that implements `setIpLimit()`, put its type here, and every screen that explains the
     * setting updates with it; leave the prose hand-written and the day PasarGuard grows a device cap
     * the bot will still be telling sellers it does not have one.
     *
     * @return list<string>
     */
    public static function ipLimitTypes(): array
    {
        return self::IP_LIMIT_TYPES;
    }

    /**
     * Is this panel offered in the shop at all?
     *
     * Separate from `status` and from the free-test list on purpose, because a seller has three
     * different reasons to take a panel out of one of them: `disabled` is «this server is not to be
     * touched», this flag is «stop SELLING from it — the accounts on it keep working», and the trial
     * list is «no FREE accounts here», which is the one a per-user licence forces. Folding any two
     * together is how hiding a panel from the catalogue also hid its test.
     */
    public function sellsInShop(): bool
    {
        return ! ($this->meta['shop_hidden'] ?? false);
    }

    /** The longest «📝 توضیح پلن‌ها» kept — a line or two under the plan list, not a page. */
    public const SHELF_NOTE_MAX = 200;

    /**
     * «📝 توضیح پلن‌ها» — a short line the customer reads above this server's plan list, for what
     * is true of every plan on it («همهٔ پلن‌ها بدون محدودیت کاربر»), so each plan's name can stay
     * just its volume. Null when the seller has not written one.
     */
    public function shelfNote(): ?string
    {
        $note = trim((string) ($this->meta['shelf_note'] ?? ''));

        return $note !== '' ? $note : null;
    }

    /**
     * Whether this server's services may be sold EXTRA VOLUME and EXTRA DAYS.
     *
     * Both default on, and they are per-panel for the same reason `price_per_gb` and `price_per_day`
     * are: the add-on and its price are one decision, and it is a decision about a server. A seller
     * who sold an unlimited product on one box found its holders buying cheap days instead of
     * renewing — «کاربر من داره به جای هزینه تمدید نامحدود، هزینه زمان اضافه رو میده و خیلی کم پاش
     * در میاد» — and had no way to withdraw the add-on without withdrawing the product, which their
     * existing customers were already on.
     *
     * Off is «stop SELLING this add-on here», like `sellsInShop()` beside it: the services already
     * running on the panel are untouched, and renewal stays on offer. Nothing else about the panel
     * changes, which is why these are two flags of their own rather than another meaning folded
     * into `shop_hidden`.
     */
    public function sellsExtraGb(): bool
    {
        return (bool) ($this->meta['sell_extra_gb'] ?? true) && ! PanelType::fixedPlan((string) $this->type);
    }

    public function sellsExtraDays(): bool
    {
        return (bool) ($this->meta['sell_extra_days'] ?? true) && ! PanelType::fixedPlan((string) $this->type);
    }

    /**
     * Is «سرویس دلخواه» built on this server? On by default, like the add-ons above.
     *
     * The custom build used to be shop-wide: switched on, it offered every sellable location. A
     * seller with one box sized for it and another that is not had no way to say so short of
     * hiding the second from the whole shop. Stored as a NEGATIVE (`custom_off`) so the query side
     * can use JsonFlag::isNotTrue() — see allowsRenew() for why an affirmative JSON flag is unsafe
     * on MySQL.
     *
     * Off is «stop BUILDING custom services here»: services already on the server are untouched,
     * and its plans keep selling.
     */
    public function sellsCustom(): bool
    {
        return ! (bool) ($this->meta['custom_off'] ?? false) && ! PanelType::fixedPlan((string) $this->type);
    }

    /** Panels the custom build may land on. */
    public function scopeSellsCustom(Builder $query): Builder
    {
        return JsonFlag::isNotTrue($query, 'meta->custom_off')->whereNotIn('type', PanelType::FIXED_PLAN);
    }

    /**
     * This server's own per-GB / per-day price for a custom build, or null to follow the tiers and
     * the shop. Kept apart from `price_per_gb` / `price_per_day`, which price EXTRA volume and days
     * on an existing service — a different product a seller often prices differently, and an
     * existing setting whose meaning must not change under them.
     */
    public function customPerGb(): ?int
    {
        $v = $this->meta['custom_per_gb'] ?? null;

        return is_numeric($v) ? min(self::CUSTOM_PRICE_MAX, max(0, (int) $v)) : null;
    }

    /**
     * What this server, as the DESTINATION of a «تغییر لوکیشن», does to the shop's flat change fee.
     *
     * One fee for every move treated a cheap box and an expensive one alike. 1 — the default, and what
     * an unset or unreadable value means — leaves the fee exactly as before. Bounded so a typo cannot
     * turn a fee into a number nobody meant; 0 makes moves onto this server free.
     */
    public function locationChangeMultiplier(): float
    {
        $v = $this->meta['location_change_multiplier'] ?? null;

        return is_numeric($v) ? min(self::LOCATION_CHANGE_MULTIPLIER_MAX, max(0.0, round((float) $v, 2))) : 1.0;
    }

    public function customPerDay(): ?int
    {
        $v = $this->meta['custom_per_day'] ?? null;

        return is_numeric($v) ? min(self::CUSTOM_PRICE_MAX, max(0, (int) $v)) : null;
    }

    /**
     * May a service on this server be RENEWED, and may another service be MOVED onto it?
     *
     * Both default on, and both exist for the same kind of server: one whose licence is counted in
     * USERS rather than traffic, bought from an upstream who locked it.
     *
     *   «قفل کرده طرف که ازش خریدم. نه یوزر پاک میتونم کنم نه تمدید. باید جدید بخرن، حجم نمیشه
     *    اضافه کرد» — the seller can neither delete a user nor extend one, so a renewal takes the
     *    money and then fails on the panel.
     *
     *   «نمیخوام تو بخش تغییر لوکیشن نمایش داده بشه، چون روش یوزر ساخته بشه ۱۵۰ گیگ سوخت میشه» —
     *    a move CREATES a user on the destination, and on a per-user licence that spends a slot
     *    worth 150 GB to relocate somebody who was already paid for.
     *
     * Neither is expressible with the flags already here. `shop_hidden` stops new SALES and leaves
     * both of these on; `sell_extra_gb` / `sell_extra_days` close the add-ons and say in as many
     * words that «renewal stays on offer». So these are two more flags rather than another meaning
     * folded into an existing one.
     *
     * Off does not touch the services already running on the panel: they keep working, keep syncing
     * and keep their configs. It withdraws exactly the one action the panel cannot honour.
     *
     * Stored as NEGATIVES (`no_renew`, `no_move_in`) so the query side can use
     * `JsonFlag::isNotTrue()`, exactly as `shop_hidden` does. That is not a style choice: the
     * comment on scopeShopVisible records what an affirmative flag cost on MySQL, where a JSON
     * path compared against an int makes `'true' = 0` true and every flagged panel match.
     */
    public function allowsRenew(): bool
    {
        return ! (bool) ($this->meta['no_renew'] ?? false);
    }

    /** May another service be moved ONTO this server? See allowsRenew(). */
    public function allowsMoveIn(): bool
    {
        return ! (bool) ($this->meta['no_move_in'] ?? false);
    }

    /**
     * May a service on this server move OFF it, onto another server? The mirror of allowsMoveIn(),
     * for the box a seller wants customers to stay on. A move between two inbounds of this same
     * server is not «leaving» and is not governed by it; an explicit route in «🔀 قوانین انتقال»
     * outranks it. See App\Support\TransferRules.
     */
    public function allowsMoveOut(): bool
    {
        return ! (bool) ($this->meta['no_move_out'] ?? false);
    }

    /** The routes leaving this server, as «🔀 قوانین انتقال» lists them. */
    public function transferRules(): HasMany
    {
        return $this->hasMany(PanelTransferRule::class, 'from_panel_id');
    }

    /** Panels a customer may be sold from. */
    public function scopeShopVisible(Builder $query): Builder
    {
        // «Not explicitly hidden», and it has to mean that on MySQL too.
        //
        // The previous three arms were `whereNull` OR `= false` OR `= 0`, and the last one was the
        // defect: an INT binding on a JSON path makes the MySQL grammar compare
        // `json_unquote(json_extract(...))` — the string 'true' — numerically against 0, and a
        // non-numeric string casts to zero, so `'true' = 0` is TRUE and every hidden panel matched.
        // The seller switched «نمایش در فروشگاه» off, watched the panel keep selling, and could only
        // hide it by changing `audience`, which is a real column and compares as written. sqlite
        // extracts an integer, where the same clause reads correctly — so no test could see it.
        //
        // JsonFlag keeps what that third arm was FOR (a flag an older release stored as 0/1/"1")
        // without the comparison that broke it.
        return JsonFlag::isNotTrue($query, 'meta->shop_hidden');
    }

    /**
     * Is there any of the panel's bought traffic package left to sell?
     *
     * A fourth reason to stop SELLING from a server, beside `status`, `meta['shop_hidden']` and the
     * trial list — and, like the shop flag, it stops sales without touching what is already running
     * on the box. See PanelQuota.
     */
    public function hasSaleCapacity(): bool
    {
        return ! PanelQuota::exhausted($this) && $this->acceptsWrites();
    }

    /**
     * Panels that still have room to sell: under their sellable-volume ceiling, and not refusing
     * every write because the admin's own upstream quota is spent (PanelAdminLimits).
     */
    public function scopeWithinSaleQuota(Builder $query): Builder
    {
        return JsonFlag::isNotTrue(PanelQuota::withinQuota($query), 'meta->writes_blocked');
    }

    /**
     * Will the panel take a write right now — by its last reading of the admin's limits?
     *
     * False while the admin is «limited» (PanelAdminLimits): every create, extend and add-on would be
     * refused after the customer paid. Re-read every fifteen minutes, so it opens again on its own.
     *
     * False too on a `disabled` panel, «this server is not to be touched» (see renewable()): extra volume,
     * days and users were still sold on one, and the panel was written to.
     */
    public function acceptsWrites(): bool
    {
        return $this->status !== 'disabled' && ! PanelAdminLimits::blocked($this);
    }

    /**
     * Can the bot change a RUNNING account on this panel — a new password, a lock, a new volume or date?
     * False on a fixed-plan type (IBSng): the adapter can only create, read and delete there, so every
     * button and endpoint that would end in UnsupportedPanelOperation is simply not offered.
     */
    public function controlsRunningAccounts(): bool
    {
        return ! PanelType::fixedPlan((string) $this->type);
    }

    /**
     * May a service on this panel be renewed right now? The panel is not switched off, the seller's
     * switch (allowsRenew), and the panel actually taking the write. Every point of sale asks this;
     * the settings screen asks allowsRenew() alone, because that is the switch it draws.
     *
     * A `disabled` panel is «this server is not to be touched» (see sellsInShop()), and it already
     * stops new sales. It did not stop renewals: a seller switched off «اشتراک نامحدود» to close the
     * product, and an hour later a customer renewed on it and the panel was written to anyway.
     */
    public function renewable(): bool
    {
        return $this->status !== 'disabled'
            && $this->allowsRenew() && $this->acceptsWrites() && ! PanelType::fixedPlan((string) $this->type);
    }

    /**
     * Whether one account can be attached to EVERY location on the panel at once.
     *
     * 3x-ui takes a set of inbound ids per client, Marzban a set of inbound tags, and PasarGuard a
     * set of group ids — all three adapters implement the fan-out. PasarGuard was missing from this
     * list while `PasarGuardAdapter::createAccount()` was already honouring the flag, so the
     * capability existed but its toggle was never drawn: the only way to set it was editing the
     * database by hand.
     *
     * The alireza0 fork is the real exception. It refuses a duplicate email panel-wide, so one
     * account cannot exist on a second inbound at all, and offering the toggle there would promise
     * coverage the panel then silently refuses.
     */
    public function supportsAllNodes(): bool
    {
        return in_array($this->type, ['3x-ui', 'marzban', 'pasarguard'], true);
    }

    public function isPasarGuard(): bool
    {
        return $this->type === 'pasarguard';
    }
}
