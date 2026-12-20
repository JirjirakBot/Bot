<?php

namespace App\Models;

use App\Support\OfferCode;
use App\Support\OrderKind;
use App\Support\ResellerDiscountCodes;
use App\Support\Switches;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class DiscountCode extends Model
{
    protected $guarded = [];

    /**
     * The order types a code can be fenced to (`applies_to`), and what each is called on its card.
     * Null — absent from this map — is «همه سفارش‌ها».
     *
     * `topup` is «افزایش حجم / زمان / کاربر» on an existing service: the three ServiceTopUpScreen
     * orders. They share `type = 'topup'` with a WALLET top-up, which is never discountable at all
     * (see closedFor()), so «topup» here only ever means the service add-ons.
     */
    /** «🎟 ورود کد تخفیف»: off closes the code box for every customer; ON when absent. */
    public const ENTRY_SWITCH = 'discount_codes';

    public const ORDER_SCOPES = [
        'new' => 'فقط خرید جدید',
        'renew' => 'فقط تمدید',
        'topup' => 'فقط افزایش حجم/زمان/کاربر',
        // One add-on at a time — «۲۰٪ فقط روی حجم اضافه». Told apart by what the top-up order carries
        // (`add_gb` / `add_days` / `add_users`, ServiceTopUpScreen); `topup` above is all three.
        'topup_gb' => 'فقط افزایش حجم',
        'topup_days' => 'فقط افزایش زمان',
        'topup_users' => 'فقط افزایش کاربر',
    ];

    /** The order meta key each single add-on scope reads. */
    private const TOPUP_KEYS = [
        'topup_gb' => 'add_gb',
        'topup_days' => 'add_days',
        'topup_users' => 'add_users',
    ];

    /**
     * The sides of the shop a code can be fenced to (`product_kind`) — OrderKind's. Null is «همه بخش‌ها».
     */
    public const PRODUCT_KINDS = OrderKind::LABELS;

    /**
     * Who made a code the bot minted on its own (`auto_source`), as the seller reads it. Null — the shop
     * typed it — is not in here. Keyed by what OfferCode stamps; see OfferCode::SOURCES.
     */
    public const AUTO_SOURCES = [
        'lottery' => '🎡 گردونه شانس',
        'raffle' => '🎟 قرعه‌کشی',
        'referral' => '🫂 هدیه دعوت',
        'quick' => '⚡️ کد سریع ادمین',
        'channel' => '📢 برگشت به کانال',
        'auto' => '🤖 سایر',
    ];

    protected $casts = [
        'archived_at' => 'datetime',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'announced_at' => 'datetime',
        'is_active' => 'bool',
        'first_purchase_only' => 'bool',
        'panel_ids' => 'array',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Rows that hold their name: every code that is not archived. An archived code gives its name up
     * (unique(tenant_id, live_code)), so a new code may take it; a clash check looks only here.
     */
    public function scopeHoldingName(Builder $q): Builder
    {
        return $q->whereNull('archived_at');
    }

    /**
     * Live rows before archived ones. A name can now belong to one live code and any number of
     * archived ones, so a lookup by name that takes ->first() must not land on the old row.
     */
    public function scopeLiveFirst(Builder $q): Builder
    {
        return $q->orderByRaw('archived_at is not null');
    }

    /** Codes the shop typed itself: not the bot's, not archived. */
    public function scopeMadeByShop(Builder $q): Builder
    {
        return $q->whereNull('auto_source')->whereNull('archived_at');
    }

    /** Codes the bot minted on its own, not archived. */
    public function scopeMadeByBot(Builder $q): Builder
    {
        return $q->whereNotNull('auto_source')->whereNull('archived_at');
    }

    /** Can a customer use it now, as far as the code itself says: switched on, started, not expired, not used up. */
    public function scopeUsable(Builder $q): Builder
    {
        return $q->where('is_active', true)
            ->where(fn (Builder $w) => $w->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where(fn (Builder $w) => $w->whereNull('max_uses')->orWhereColumn('used_count', '<', 'max_uses'));
    }

    /** Switched on but past its date or its uses: «منقضی». */
    public function scopeSpent(Builder $q): Builder
    {
        return $q->where('is_active', true)
            ->where(fn (Builder $w) => $w->where('expires_at', '<=', now())
                ->orWhere(fn (Builder $x) => $x->whereNotNull('max_uses')->whereColumn('used_count', '>=', 'max_uses')));
    }

    /** Has this code ever been spent on an order? Then its usage history is what per-customer limits count. */
    public function wasUsed(): bool
    {
        return (int) $this->used_count > 0
            || DB::table('discount_code_redemptions')->where('discount_code_id', $this->id)->exists();
    }

    /**
     * Is this code usable on that plan? A code with no plan scope is usable on all of them.
     *
     * `plan_id` is deliberately NOT a foreign key any more (see the 2026_09_28_210001 migration): it
     * used to be `nullOnDelete`, so deleting a plan quietly rewrote «فقط برای پلن X» into «همه
     * محصولات» — the one scope a seller had fenced in became the widest one there is. Now the id
     * stays behind, points at nothing, and so matches nothing: a code scoped to a deleted plan
     * refuses every order, whichever path deleted the plan.
     */
    public function allowsPlan(?int $planId): bool
    {
        return ! $this->plan_id || (int) $planId === (int) $this->plan_id;
    }

    /** Scoped to a plan that no longer exists — a code that can never apply to anything again. */
    public function planIsGone(): bool
    {
        return $this->plan_id !== null && ! Plan::whereKey($this->plan_id)->exists();
    }

    /**
     * Switch off every live code scoped to one of these plans, which are about to be deleted.
     *
     * The dangling `plan_id` alone already keeps such a code from matching anything; switching it
     * off as well is for the seller, who otherwise sees a «🟢 فعال» code in their list that no
     * customer can ever use. Called from Plan's `deleting` hook and — because a query-builder
     * delete fires no model events — by every mass delete of plans (PanelTeardown).
     *
     * @param  iterable<int>  $planIds
     * @return int how many codes were switched off
     */
    public static function retireForDeletedPlans(iterable $planIds): int
    {
        $ids = collect($planIds)->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
        if ($ids === []) {
            return 0;
        }

        return self::whereIn('plan_id', $ids)->where('is_active', true)->update(['is_active' => false]);
    }

    /**
     * Why this code does not cover this order, or null when it does — the SCOPE rules only.
     *
     * Product, server, order type and customer group: the four fences a seller puts round a code —
     * and the one customer a personal code was made for (`owner_telegram_id`).
     * They were asked once, when the code was typed, and then trusted for the rest of the invoice's
     * life — so a code the seller re-scoped, a customer moved to another group, or a plan deleted
     * under an open invoice kept its discount all the way to the charge. One definition, asked both
     * when the code is applied (DiscountEntryScreen) and again when the money moves (OrderPricing).
     *
     * Ahead of those four, the code-independent gates of chargeGatesRefusal(): a wallet top-up, and the
     * reseller switches. A reseller whose codes the seller switches off after one was applied loses
     * it at the charge, exactly like a customer moved out of a code's group.
     *
     * Validity (active, window, caps, minimum) is NOT in here: those have their own, deliberately
     * different, rules about what happens to a code already on an invoice.
     */
    public function scopeRefusal(Order $order, ?BotUser $user = null): ?string
    {
        $user ??= $order->botUser;
        // The gates that close codes for this order whatever the code is — a wallet top-up, a reseller
        // the seller switched codes off for. Asked here too, so the charge-time re-ask covers them.
        if ($closed = self::chargeGatesRefusal($order->tenant, $order, $user)) {
            return $closed;
        }
        // Scope: one customer. A personal code (a wheel prize) names the person it was made for, by
        // Telegram id — the same person in the seller's bot and in a reseller's. Anybody else typing
        // it is refused, a second account of the winner's included; an order with no buyer to ask
        // about fails closed.
        if ($this->owner_telegram_id !== null && (int) $user?->telegram_id !== (int) $this->owner_telegram_id) {
            return 'این کد تخفیف برای کاربر دیگری صادر شده است.';
        }
        // «🧑‍💼 پنل نمایندگی»: no plan and no server of its own (Order::panelId() is null), so a code
        // scoped to a server read it as a pool product «with no server to have chosen» and let it
        // through — a code meant for one server's VPN plans took money off a panel login.
        if (is_array($order->meta['panel_seat'] ?? null) && ($this->plan_id || $this->panelScope() !== [] || $this->product_kind)) {
            return 'این کد تخفیف برای پنل نمایندگی معتبر نیست.';
        }
        // Scope: one side of the shop. An order whose side cannot be told is refused by a fenced code
        // — the same fail-closed rule as the plan scope below.
        if ($this->product_kind && self::kindOf($order) !== $this->product_kind) {
            return match ($this->product_kind) {
                'vpn' => 'این کد تخفیف فقط روی سرویس‌های VPN قابل استفاده است.',
                'product' => 'این کد تخفیف فقط روی محصولات سرویس‌های آماده قابل استفاده است.',
                default => 'این کد تخفیف برای این سفارش معتبر نیست.',
            };
        }
        // Scope: specific product only. A service top-up has no plan of its own; it is read as the
        // plan of the service it tops up (see planIdOf), so «فقط پلن X» covers extra volume on an X.
        if (! $this->allowsPlan(self::planIdOf($order))) {
            return 'این کد تخفیف برای محصول انتخاب‌شده معتبر نیست.';
        }
        // Scope: only on certain servers — «یه پنل کامل با همه محصولاتش». Checked against the panel
        // the order is actually for, so it covers every plan on that panel without naming any of them.
        if (! $this->allowsOrder($order)) {
            // A ready product has no server to have been chosen, so it does not get the refusal that
            // says one was — that sentence sends the customer looking for a server picker that the
            // product flow never showed them.
            return $order->plan?->is_manual
                ? 'این کد تخفیف فقط روی سرویس‌های اینترنت قابل استفاده است.'
                : 'این کد تخفیف برای سرور انتخاب‌شده معتبر نیست.';
        }
        // Scope: order type (e.g. renewal-only / purchase-only).
        if ($this->applies_to === 'renew' && $order->type !== 'renew') {
            return 'این کد فقط برای تمدید سرویس قابل استفاده است.';
        }
        if ($this->applies_to === 'new' && $order->type !== 'new') {
            return 'این کد فقط برای خرید سرویس جدید قابل استفاده است.';
        }
        if ($this->applies_to === 'topup' && $order->type !== 'topup') {
            return 'این کد فقط برای افزایش حجم، زمان یا کاربر سرویس قابل استفاده است.';
        }
        if (isset(self::TOPUP_KEYS[(string) $this->applies_to])
            && ($order->type !== 'topup' || (float) ($order->meta[self::TOPUP_KEYS[$this->applies_to]] ?? 0) <= 0)) {
            return match ($this->applies_to) {
                'topup_gb' => 'این کد فقط برای خرید حجم اضافه قابل استفاده است.',
                'topup_days' => 'این کد فقط برای خرید زمان اضافه قابل استفاده است.',
                default => 'این کد فقط برای خرید کاربر اضافه قابل استفاده است.',
            };
        }
        // Scope: specific customer group.
        if ($this->group_id && (int) $user?->group_id !== (int) $this->group_id) {
            return 'این کد تخفیف برای گروه کاربری شما معتبر نیست.';
        }

        return null;
    }

    /**
     * Why no code at all may go on this order, or null when codes may — the gates that do not depend
     * on WHICH code was typed.
     *
     * Asked by the payment keyboard (to draw «🎟 کد تخفیف» or not), by the entry screen before it
     * looks a code up, and — through scopeRefusal() — again when the invoice is charged.
     *
     *  · A wallet top-up (`meta.wallet_topup`: the wallet charge, the hybrid shortfall, a reseller's
     *    credit charge) moves money INTO a balance; a code on it would mint balance out of nothing.
     *    The keyboard never drew the button there, but `discount:{id}` could still be typed against
     *    one from a crafted callback or a step armed before — so it is refused here, not just hidden.
     *  · The reseller switches: ResellerDiscountCodes.
     */
    public static function closedFor(?Tenant $tenant, Order $order, ?BotUser $user): ?string
    {
        // The shop-wide switch, read from the shop whose codes these are: inside a reseller's own bot
        // the parent's codes are what a customer would type, so the parent decides.
        // It closes only TYPED entry: scopeRefusal() asks chargeGatesRefusal() instead, so a code already
        // on an invoice and the codes the bot itself hands out (wheel prizes, referral) still work.
        if ($tenant && ! Switches::enabled(OfferCode::source($tenant), self::ENTRY_SWITCH)) {
            return 'ورود کد تخفیف در این فروشگاه فعال نیست.';
        }

        return self::chargeGatesRefusal($tenant, $order, $user);
    }

    /**
     * The code-independent gates that hold at the charge as well as at entry — everything in
     * closedFor() except the shop-wide entry switch.
     */
    public static function chargeGatesRefusal(?Tenant $tenant, Order $order, ?BotUser $user): ?string
    {
        if ($order->meta['wallet_topup'] ?? false) {
            return 'کد تخفیف روی شارژ کیف پول اعمال نمی‌شود.';
        }

        return ResellerDiscountCodes::refusal($tenant, $user, $order);
    }

    /**
     * The plan a code's product scope is checked against.
     *
     * The order's own plan when it has one. A service top-up («افزایش حجم / زمان / کاربر») has
     * `plan_id = null`, which used to mean every plan-bound code refused every top-up — a seller
     * could not run «۲۰٪ حجم اضافه برای پلن طلایی». It is now read as the plan the topped-up service
     * was sold on (the service's own sale order, the same «plan of this service» Replacements uses),
     * so a code bound to plan X covers top-ups of X services and still refuses everybody else's.
     * A service whose plan cannot be told (an imported config with no sale order) stays null, and a
     * plan-bound code keeps refusing it — the fence fails closed.
     */
    public static function planIdOf(Order $order): ?int
    {
        if ($order->plan_id !== null) {
            return (int) $order->plan_id;
        }
        if ($order->type !== 'topup' || ($order->meta['wallet_topup'] ?? false)) {
            return null;
        }
        $accountId = (int) ($order->meta['account_id'] ?? 0);
        $planId = $accountId > 0 ? Account::find($accountId)?->order?->plan_id : null;

        return $planId !== null ? (int) $planId : null;
    }

    /** Which side of the shop an order sells from — see OrderKind. */
    public static function kindOf(Order $order): ?string
    {
        return OrderKind::of($order);
    }

    /**
     * The servers this code is limited to. Empty means every one of them.
     *
     * Normalised on the way out rather than trusted: the column is JSON, so a hand-edited row or an
     * older release can leave a string, a null in the list, or duplicates in it — and a stray `0`
     * would match nothing while looking like a real restriction on the screen.
     *
     * @return list<int>
     */
    public function panelScope(): array
    {
        $ids = [];
        foreach (is_array($this->panel_ids) ? $this->panel_ids : [] as $id) {
            $id = (int) $id;
            if ($id > 0 && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** Is this code usable on that server? A code with no panel scope is usable on all of them. */
    public function allowsPanel(?int $panelId): bool
    {
        $scope = $this->panelScope();

        // An order whose panel cannot be determined is not refused by a scoped code: that would
        // break a wallet top-up, which has no server at all, on every shop that scopes a code.
        return $scope === [] || $panelId === null || in_array($panelId, $scope, true);
    }

    /**
     * Does this order fall inside the code's server scope?
     *
     * `allowsPanel()` above answers «is this panel in the list», and its null case is deliberately
     * permissive — a wallet top-up has no server and must not be refused by a code scoped to one.
     * That reasoning is right for an order that is not a service purchase at all, and wrong for one
     * that IS a purchase and simply has no server: a pool-sold product.
     *
     * So «یه پنل کامل با همه محصولاتش» quietly covered every ready product in the shop as well. No
     * money was lost, but the seller was giving a discount they had deliberately fenced off, on
     * goods they never meant to include — and nothing on any screen said so.
     *
     * The rule: a scoped code applies to an order sold on one of those panels. An order selling
     * something that lives on NO panel is not one of them. An order selling nothing (a top-up) is
     * not in the scope's subject matter at all, so the scope does not speak to it.
     */
    public function allowsOrder(Order $order): bool
    {
        if ($this->panelScope() === []) {
            return true;
        }

        $panelId = $order->panelId();
        if ($panelId !== null) {
            return $this->allowsPanel($panelId);
        }

        // A sale of a plan that is delivered from a pool: it has no server, and a server-scoped code
        // does not reach it.
        return ! ($order->plan?->is_manual ?? false);
    }
}
