<?php

namespace App\Bot\Screens;

use App\Accounting\RailSurcharge;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Payments\Data\InvoiceData;
use App\Payments\Exceptions\InvoiceRefused;
use App\Payments\PaymentManager;
use App\Payments\Providers\AbanGatewayProvider;
use App\Payments\Providers\CubeCryptoProvider;
use App\Payments\Providers\CubePayProvider;
use App\Payments\Providers\HooshPayProvider;
use App\Payments\Providers\IranPayProvider;
use App\Payments\Providers\TonPaysProvider;
use App\Payments\Providers\VarizaProvider;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Services\Provisioning\LocationSelector;
use App\Support\BotText;
use App\Support\BuyGate;
use App\Support\CardInvoiceMessage;
use App\Support\CategoryLabel;
use App\Support\CopyButton;
use App\Support\CustomGateways;
use App\Support\CustomServiceName;
use App\Support\DurationTabs;
use App\Support\FixedTerms;
use App\Support\GatewayHealth;
use App\Support\InvoiceView;
use App\Support\Journey;
use App\Support\MainMenuLayout;
use App\Support\MenuLabels;
use App\Support\MiniAppInvoice;
use App\Support\MoneyInFlight;
use App\Support\OfferCode;
use App\Support\OfflineCrypto;
use App\Support\OnboardingGate;
use App\Support\OrderPricing;
use App\Support\OrderPromise;
use App\Support\PanelDisplay;
use App\Support\PanelFirstPurchase;
use App\Support\PaymentKeyboard;
use App\Support\PaymentMessages;
use App\Support\PhoneGate;
use App\Support\PlanLabel;
use App\Support\PlanStock;
use App\Support\ProductShelf;
use App\Support\RailLimits;
use App\Support\ResellerCatalog;
use App\Support\ResellerCredit;
use App\Support\ServiceTargets;
use App\Support\ServiceUsername;
use App\Support\Stars;
use App\Support\Switches;
use App\Support\Ui;
use App\Support\UsernameStyle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use SergiX44\Nutgram\Telegram\Types\Payment\LabeledPrice;
use Throwable;

/**
 * The customer's path from «buy» to an invoice — the only screen in the bot that makes money.
 *
 * Two routes to the same place, because two kinds of shop exist. A catalogue shop shows categories,
 * then plans, then locations. A multi-panel shop shows panels first, because on those the server is
 * what the customer is actually choosing and everything else follows from it. Both converge on
 * confirm(), so there is one place where an order is created and one place to get that right.
 *
 * ── Every gate is checked on the ACTION, not only on the display ────────────────────────────
 *
 * A disabled plan, a panel taken out of service, a location no longer sold, a reseller over their
 * credit limit — each of these hides the button AND refuses the callback. They have to: callback data
 * is a string in a message that stays on the customer's phone forever, so a plan withdrawn today is
 * still one tap away in a chat from last month. Checking only on the way in is how a shop sells a
 * plan it stopped offering, which is a defect this codebase has had more than once.
 *
 * The shop's own terms of entry — channel membership, a phone number — sit at the top rather than at
 * the payment step, so a customer is turned away before choosing rather than after.
 */
class BuyScreen extends BotScreen
{
    /**
     * Set on the customer while they are in the product shelf through the main-menu shortcut rather
     * than through «خرید سرویس» — what productRootBack() reads. See store().
     */
    public const STORE_ENTRY = 'store_entry';

    /**
     * May this person start or continue choosing something to buy, right now?
     *
     * Called at the top of EVERY step, not only at the entry — «دکمه های پایین غیر فعال کردم ولی
     * اینا موندن» is the same defect one screen along. `menu:buy` refused while «فروش» was off and
     * `buyp:` / `buypc:` / `buypp:` did not, so any older message in a customer's chat — or the
     * bottom keyboard they were already holding — walked straight past the closed shop and
     * `confirmFromPanel` created a real pending order. A shop that has switched selling off was
     * still selling.
     *
     * Cheap checks only: the switch, invite-only and the phone requirement are a column read and two
     * local ones. `recheckMembership()` calls Telegram, so it stays on the two entry points rather
     * than being added to every tap of a category list.
     *
     * `$tap` is where a customer stopped by the rules is taken once they accept them — the door they
     * were walking through, so «🛍 سرویس‌های آماده» does not resume into «خرید سرویس».
     */
    private function sellingOpen(BotContext $context, string $tap = 'menu:buy', string $section = 'buy'): bool
    {
        if (! $context->tenant->switch('sales', true)) {
            $context->bot->answerCallbackQuery(text: 'فروش موقتاً غیرفعال است.', show_alert: true);

            return false;
        }

        // Invite-only, checked on the ACTION: an old «خرید سرویس» button in a stranger's chat must
        // not open a storefront the shop has since closed to them.
        return BuyGate::invited($context->bot, $context->tenant, $context->user())
            && OnboardingGate::rulesAccepted($context->bot, $context->tenant, $context->user(), ['tap' => $tap])
            && BuyGate::sharedPhone($context->bot, $context->tenant, $context->user(), $section);
    }

    /** The «📱 احراز شماره» section an invoice belongs to: its top-up, renewal, product or service. */
    private function phoneSectionOf(Order $order): string
    {
        return match (true) {
            (bool) ($order->meta['wallet_topup'] ?? false) => 'topup',
            $order->type === 'renew' => 'renew',
            default => $order->plan_id ? $this->phoneSection((int) $order->plan_id) : 'buy',
        };
    }

    /** Which «📱 احراز شماره» section a plan's purchase belongs to: a product is the store's, the rest is a service. */
    private function phoneSection(int $planId): string
    {
        return Plan::whereKey($planId)->value('is_manual') ? 'store' : 'buy';
    }

    /**
     * «رد شدن خودکار گزینهٔ تکی» — a menu with ONE row and nothing else on it asks the customer nothing,
     * so the buy flow goes straight to the next step. A shop switch, ON by default; every skipped
     * screen has its «بازگشت» step over it too (rootBack / categoriesBack / plansBack), or the back
     * button would draw the skipped screen, which would skip forward again — a loop.
     */
    public const AUTO_SKIP_SWITCH = 'buy_auto_skip';

    /** What a tap on a plan that sold out since its message was drawn is answered with. */
    private const SOLD_OUT = '⛔️ این محصول فعلاً ناموجود است.';

    private function autoSkip(BotContext $context): bool
    {
        return Switches::enabled($context->tenant, self::AUTO_SKIP_SWITCH);
    }

    /** The one server the buy root skips to, when its menu is a menu of one with no extra button. */
    private function rootSkipTarget(BotContext $context, Collection $panels, bool $showStore, bool $custom): ?Panel
    {
        return ($this->autoSkip($context) && $panels->count() === 1 && ! $showStore && ! $custom)
            ? $panels->first()
            : null;
    }

    /** rootSkipTarget() for a caller that has not drawn the root (the back buttons below it). */
    private function rootSkipped(BotContext $context, BotUser $user): bool
    {
        if (! $this->autoSkip($context)) {
            return false;
        }
        $panels = $this->sellablePanels($context, $user);
        if ($panels->count() !== 1) {
            return false;
        }
        $showStore = MainMenuLayout::storeInBuy($context->tenant) && $this->sellableProducts($context, $user)->isNotEmpty();

        return $this->rootSkipTarget($context, $panels, $showStore, CustomServiceScreen::availableTo($context->tenant, $user)) !== null;
    }

    /** «🔙 بازگشت» from the categories of a server: the buy root, or — when that was skipped — home. */
    private function rootBack(BotContext $context, BotUser $user): string
    {
        return $this->rootSkipped($context, $user) ? 'menu:main' : 'menu:buy';
    }

    /** The one category of a server's list that is skipped to, or null when the list is drawn. */
    private function categorySkipTarget(BotContext $context, BotUser $user, int $panelId): ?Category
    {
        if (! $this->autoSkip($context)) {
            return null;
        }
        $categories = $this->sellableCategories($context, $user, $panelId);

        return $categories->count() === 1 ? $categories->first() : null;
    }

    /** «🔙 بازگشت» from a server's plan list: its categories, or — when those were skipped — over them. */
    private function categoriesBack(BotContext $context, BotUser $user, int $panelId): string
    {
        return $this->categorySkipTarget($context, $user, $panelId) !== null
            ? $this->rootBack($context, $user)
            : "buyp:{$panelId}";
    }

    /**
     * Audience / visibility / hidden-panel scope for the buyer (shared by the buy flow).
     *
     * `$forPurchase` false leaves out «🎯 ویژهٔ خرید اول» (PanelFirstPurchase): that rule narrows a
     * newcomer's PURCHASE only, never the free-test or server-status list.
     */
    public function scope(BotContext $context, BotUser $user, bool $forPurchase = true): array
    {
        return $this->scopeFor($context->tenant, $user, $forPurchase);
    }

    /**
     * scope() without a Telegram update: the same three answers for the mini app's free-value flows
     * (trial), so a server or plan hidden from this buyer is hidden there too.
     */
    public function scopeFor(Tenant $tenant, BotUser $user, bool $forPurchase = true): array
    {
        // TRADING, not merely `status = active`: an N2 whose term ran out keeps that status, and was
        // still shown the reseller-only shelf at the retail prices pricing gave them (isTrading()).
        $isReseller = $user->activeReseller() !== null;

        return [
            $isReseller ? ['all', 'reseller'] : ['all', 'customer'],   // panel audiences
            $isReseller ? ['public', 'reseller_only'] : ['public'],    // plan visibilities
            // A reseller's hidden panels, and the panels hidden from this buyer's group.
            $forPurchase
                ? array_values(array_unique([...ServiceTargets::hiddenPanels($tenant, $user), ...PanelFirstPurchase::hiddenFor($tenant, $user)]))
                : ServiceTargets::hiddenPanels($tenant, $user),
        ];
    }

    /**
     * The servers this buyer may be shown — the query behind buy step 1.
     *
     * Public and separate from panels() because the buy menu now has TWO renderings: the inline
     * keyboard, and the bottom keyboard when the shop uses one. They ask this, so they cannot come
     * to different answers about which servers a customer is allowed to see — a bottom button
     * offering a panel the inline list hides would be a hole in the audience rules, not a cosmetic
     * difference.
     *
     * @return Collection<int, Panel>
     */
    public function sellablePanels(BotContext $context, BotUser $user): Collection
    {
        [$allowed, $vis, $hidden] = $this->scope($context, $user);

        return $this->source($context)->panels()
            ->where('status', 'active')
            // «نمایش در فروشگاه» off: the panel keeps serving what is already on it and stops being
            // sold from. Not applied to the free-test list, which has its own switch.
            ->shopVisible()
            // And the same for a panel whose bought traffic package is spent. Applied to the panel
            // LIST as well as to the locations behind it: filtering only the locations would leave
            // the server on the menu and refuse every plan inside it.
            ->withinSaleQuota()
            ->whereIn('audience', $allowed)
            ->when($hidden, fn ($q) => $q->whereNotIn('id', $hidden))
            ->whereHas('locations', fn ($l) => $l->where('sale_enabled', true)
                ->whereHas('plans', fn ($p) => $p->where('is_active', true)->whereIn('visibility', $vis)
                    ->whereNotIn('plans.id', ResellerCatalog::hiddenPlans($context->tenant) ?: [0])))
            // The owner's arrangement (PanelOrder), ties by id so it is the same list every time.
            ->orderBy('sort_order')->orderBy('id')->get()
            ->values()
            // A reseller's own order of servers, in their sub-bot (ResellerCatalog).
            ->pipe(fn ($panels) => ResellerCatalog::ordered($context->tenant, 'panel', $panels));
    }

    /**
     * One server, but only if this buyer may see it — active, in the shop, and in their audience.
     *
     * The predicate a customer-facing panel id has to pass, in one place: callback data lives in a
     * message on the customer's phone forever, so `buyp:7` from last month is still one tap away
     * after the seller took panel 7 out of the shop.
     */
    public function visiblePanel(BotContext $context, BotUser $user, int $panelId): ?Panel
    {
        [$allowed, , $hidden] = $this->scope($context, $user);

        $panel = $this->source($context)->panels()
            ->where('status', 'active')->shopVisible()->withinSaleQuota()->whereIn('audience', $allowed)->whereKey($panelId)->first();

        return ($panel && ! in_array($panel->id, $hidden, true)) ? $panel : null;
    }

    /**
     * The categories that have something to sell on this server — the query behind buy step 2.
     *
     * Empty when the panel is not one this buyer may see, so a caller cannot accidentally list the
     * categories of a hidden server by passing its id.
     *
     * @return Collection<int, Category>
     */
    public function sellableCategories(BotContext $context, BotUser $user, int $panelId): Collection
    {
        [, $vis] = $this->scope($context, $user);

        $panel = $this->visiblePanel($context, $user, $panelId);
        if (! $panel) {
            return collect();
        }

        $catIds = $this->source($context)->plans()
            ->where('is_active', true)->whereIn('visibility', $vis)
            ->whereNotIn('id', ResellerCatalog::hiddenPlans($context->tenant) ?: [0])
            ->whereHas('locations', fn ($l) => $l->where('sale_enabled', true)->where('panel_id', $panel->id))
            ->pluck('category_id')->unique()->filter()->all();

        return $this->source($context)->categories()
            // The id tie-break makes the order a fact. With every category at 0 — which is every
            // category until a seller reorders one — `sort_order` alone left the order to the
            // database; now it is creation order, the same order the admin list has always shown.
            ->where('is_visible', true)->whereIn('id', $catIds ?: [0])->orderBy('sort_order')->orderBy('id')->get();
    }

    /**
     * The plans in one category on one server — the query behind buy step 3.
     *
     * @return Collection<int, Plan>
     */
    public function sellablePlans(BotContext $context, BotUser $user, int $panelId, int $catId): Collection
    {
        [, $vis] = $this->scope($context, $user);

        // Through visiblePanel(), like sellableCategories() one step earlier — a bare whereKey()
        // here skipped «نمایش در فروشگاه», the sale quota, the panel's audience and the panels an
        // owner hides from one reseller. So a `buypc:7:3` still sitting in a chat from last month
        // listed the whole catalogue of a server the seller had withdrawn, priced, and only
        // confirmFromPanel() said no — which reads as a broken shop rather than a closed one.
        $panel = $this->visiblePanel($context, $user, $panelId);
        $category = $this->source($context)->categories()->whereKey($catId)->first();
        if (! $panel || ! $category) {
            return collect();
        }

        $plans = $category->plans()
            ->where('is_active', true)->whereIn('visibility', $vis)
            // …minus what a reseller chose not to sell in their own bot (ResellerCatalog).
            ->whereNotIn('id', ResellerCatalog::hiddenPlans($context->tenant) ?: [0])
            ->whereHas('locations', fn ($l) => $l->where('sale_enabled', true)->where('panel_id', $panel->id))
            // The id tie-break is what makes «the order» a fact. Without it every plan sat at
            // sort_order 0 and the storefront's order came out of whatever MySQL returned — which is
            // insertion order in practice, and not the order the admin screen showed.
            ->orderBy('sort_order')->orderBy('id')->get();

        return PlanStock::listable(ResellerCatalog::ordered($context->tenant, 'plan', $plans), $context->tenant);
    }

    /**
     * The ready products this buyer may be shown — every one of them, or one category's worth.
     *
     * Public and separate for the reason sellablePanels() is: the product branch now has two
     * renderings too, and a bottom button offering a product the inline list hides would be a hole
     * in the visibility rules rather than a cosmetic difference. It was written as three separate
     * queries — in products(), productsOf() and manual() — and they had already drifted: one of
     * them filtered the category by `is_visible` and the other two did not.
     *
     * A null category means «the whole shop», which is what the flat list asks for.
     *
     *
     * @return Collection<int, Plan>
     */
    public function sellableProducts(BotContext $context, BotUser $user, ?int $categoryId = null): Collection
    {
        return $this->productsFor($context->tenant, $user, $categoryId);
    }

    /**
     * sellableProducts() for a caller with a shop and a person but no update to answer — the mini
     * app's shelf. One query, one filter, one order: a second spelling of «what may this buyer be
     * shown» is how a door comes to offer a product the other has hidden.
     *
     * @return Collection<int, Plan>
     */
    public function productsFor(Tenant $tenant, BotUser $user, ?int $categoryId = null): Collection
    {
        $sellable = $this->productFilterFor($tenant, $user);

        return PlanStock::listable(OfferCode::source($tenant)->plans()
            ->where($sellable)
            ->when($categoryId !== null, fn ($q) => $q->where('category_id', $categoryId))
            ->orderBy('sort_order')->orderBy('id')->get(), $tenant);
    }

    /**
     * One product, if this buyer may be shown it — the shelf's own rule applied to a single id.
     *
     * For the actions behind the shelf: an id in a request is not a product anybody was ever offered,
     * and «does it exist» is a different question from «may THIS customer buy it». Sold-out products
     * are found (the caller says «ناموجود», which is more useful than «not found»).
     */
    public function findProduct(Tenant $tenant, BotUser $user, int $planId): ?Plan
    {
        return OfferCode::source($tenant)->plans()->where($this->productFilterFor($tenant, $user))->find($planId);
    }

    /**
     * Would «🛍 سرویس‌های آماده» open onto something for this person right now?
     *
     * The main-menu shortcut is drawn only when this says yes, so a customer is never handed a door
     * to an empty room — the rule «خرید سرویس» already follows when it decides whether to list the
     * product root at all (panels()). Selling switched off counts as empty: the tap would only be
     * told «فروش موقتاً غیرفعال است», and the menu has no business offering that.
     */
    /**
     * Would an ordinary customer find this product on the shelf? The shelf's own rule, for one plan —
     * what PlanSellability asks before it calls a product «on sale».
     */
    public function productOnSale(Tenant $tenant, Plan $plan): bool
    {
        return OfferCode::source($tenant)->plans()->where($this->productFilterFor($tenant, null))->whereKey($plan->id)->exists();
    }

    public function storeOffered(Tenant $tenant, ?BotUser $user): bool
    {
        return $tenant->switch('sales', true)
            && OfferCode::source($tenant)->plans()->where($this->productFilterFor($tenant, $user))->exists();
    }

    /**
     * Where «🔙 بازگشت» leaves the product branch for: the door the customer came in by.
     *
     * The shelf has two doors now — «خرید سرویس» and the main-menu shortcut — and the same screens
     * behind both. Sending a shortcut customer back into the VPN purchase screen they never opened
     * would be the «برگشت کار نمی‌کند» report again, one level up. The door is remembered on the
     * customer rather than carried in callback data, because the product tree is several screens
     * deep (root → group → group → list) and every `buypcat:` in it would otherwise need a twin.
     * panels() forgets it, so walking in through «خرید سرویس» restores the old way back.
     */
    /**
     * Where «🔙» from a product's invoice or order form leads: the category the product sits in.
     *
     * Both used to go to the top of the product shelf, so a customer who walked «تلگرام › استارز» to
     * a package and backed out of its invoice had to walk the whole way in again. A product with no
     * visible category falls back to the shelf itself.
     */
    public function productShelfBack(BotContext $context, Plan $plan): string
    {
        $category = $plan->category_id
            ? $context->source()->categories()->whereKey($plan->category_id)->where('is_visible', true)->first()
            : null;

        return $category ? "buypcat:{$category->id}" : 'buyproducts';
    }

    /**
     * The door the customer came in by — see productShelfBack() for the shelf a product sits on.
     */
    public function productRootBack(BotContext $context): string
    {
        return ($context->user()->meta[self::STORE_ENTRY] ?? false) ? 'menu:main' : 'menu:buy';
    }

    /**
     * «🛍 سرویس‌های آماده» on the main menu — the product shelf, without the VPN screen in front of it.
     *
     * An ENTRY point, so it asks what panels() asks of a customer walking in (membership included,
     * which calls Telegram and is therefore not repeated on every step) and then draws exactly the
     * screen `buyproducts` draws. The shortcut being on is not a way round anything: the global
     * sales gate, the hidden-button guard and every step's own sellingOpen() still stand in front.
     */
    public function store(BotContext $context): void
    {
        // Resumed HERE once a customer stopped by the rules or a required channel is through — the
        // door they used, not «خرید سرویس».
        if (! $this->sellingOpen($context, 'menu:store', 'store') || ! $this->recheckMembership($context, 'menu:store')) {
            return;
        }

        $user = $context->user();
        // As at the buy root: a half-finished wizard is abandoned, so a leftover `awaiting` cannot
        // swallow the customer's next message. And the door is remembered (productRootBack()).
        $meta = $user->meta ?? [];
        $meta['awaiting'] = null;
        unset($meta['custom_wizard']);
        $meta[self::STORE_ENTRY] = true;
        $user->update(['meta' => $meta]);
        Journey::mark($context->tenant, $user, Journey::BUY_ENTRY);

        // A shortcut tapped from an older menu, after the last product was withdrawn: say so
        // on a screen with a way home, rather than an alert over a menu that still shows the button.
        if (! $this->storeOffered($context->tenant, $user)) {
            $context->bot->editMessageText(text: 'در حال حاضر محصولی برای فروش موجود نیست.', reply_markup: $this->backTo('menu:main', '🏠 منوی اصلی'));
            $context->bot->answerCallbackQuery();

            return;
        }

        $this->products($context);
    }

    /**
     * The product groups at one level of the tree — the top when `$parentId` is null, otherwise the
     * groups sitting inside that one.
     *
     * A group is listed when there is something to buy UNDER it, which is not the same as «it has
     * products»: «اپلیکیشن‌ها» holds no plan of its own and exists entirely to hold «نت‌فلیکس». Listing
     * it only when it has plans would hide every group a seller actually builds; listing it always
     * would hand the customer empty shelves.
     *
     * `is_visible` is applied here and nowhere else in the branch, deliberately: a hidden category
     * is one the seller does not want browsed, not one whose products are withdrawn. So it drops out
     * of the menu while its products stay buyable by a link somebody already has — the same rule the
     * VPN tree follows.
     *
     * @return Collection<int, Category>
     */
    public function sellableProductCategories(BotContext $context, BotUser $user, ?int $parentId = null): Collection
    {
        return $this->productCategoriesFor($context->tenant, $user, $parentId);
    }

    /**
     * sellableProductCategories() without an update — see productsFor().
     *
     * @return Collection<int, Category>
     */
    public function productCategoriesFor(Tenant $tenant, BotUser $user, ?int $parentId = null): Collection
    {
        $sellable = $this->productFilterFor($tenant, $user);

        return OfferCode::source($tenant)->categories()
            ->where('is_visible', true)
            ->where('parent_id', $parentId)
            ->where(fn ($q) => $q
                ->whereHas('plans', $sellable)
                // …or a child that has one. Bounded at a single level, which is the depth the admin
                // enforces, so this is one EXISTS and not a recursive walk.
                ->orWhereHas('children', fn ($c) => $c->where('is_visible', true)->whereHas('plans', $sellable)))
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    /**
     * The one definition of «a product this buyer may be sold», as a constraint other queries embed.
     *
     * Written once because it is now asked in three shapes — the products of a category, whether a
     * group has any, whether a group's children have any — and three spellings of one rule is how
     * the bottom menu came to offer a shelf the inline list had hidden.
     *
     * @return \Closure(Builder): mixed
     */
    private function productFilter(BotContext $context, BotUser $user): \Closure
    {
        return $this->productFilterFor($context->tenant, $user);
    }

    /**
     * productFilter() for a caller with a shop and a person but no update to answer — the main menu
     * deciding whether to draw «🛍 سرویس‌های آماده», and the `menu_store` deep link asking the same.
     * A null person is an ordinary customer: the visibility a stranger would get.
     *
     * @return \Closure(Builder): mixed
     */
    private function productFilterFor(Tenant $tenant, ?BotUser $user): \Closure
    {
        // The same split scope() makes, read without a context: only the plan visibilities matter
        // to a product, which has no server and so no panel audience.
        $vis = $user?->activeReseller() !== null ? ['public', 'reseller_only'] : ['public'];
        $hiddenByReseller = ResellerCatalog::hiddenPlans($tenant);

        return fn ($q) => $q->where('is_active', true)->where('is_manual', true)
            ->whereIn('visibility', $vis)
            ->whereNotIn('plans.id', $hiddenByReseller ?: [0]);
    }

    /** Buy step 1 — pick a server/panel (only those with sellable plans). */
    public function panels(BotContext $context): void
    {
        if (! $this->sellingOpen($context) || ! $this->recheckMembership($context)) {
            return;
        }

        $user = $context->user();
        // Returning to the buy root abandons any half-finished wizard (e.g. custom-service),
        // so a leftover `awaiting` can't hijack the user's next message.
        // …and the customer is now inside «خرید سرویس», so the product shelf's «بازگشت» comes back
        // here again rather than to the main menu (productRootBack()).
        if (($user->meta['awaiting'] ?? null) !== null || isset($user->meta['custom_wizard']) || isset($user->meta[self::STORE_ENTRY])) {
            $meta = $user->meta ?? [];
            $meta['awaiting'] = null;
            unset($meta['custom_wizard'], $meta[self::STORE_ENTRY]);
            $user->update(['meta' => $meta]);
        }
        Journey::mark($context->tenant, $user, Journey::BUY_ENTRY);

        $panels = $this->sellablePanels($context, $user);
        $hasManual = $this->sellableProducts($context, $user)->isNotEmpty();
        // On a shop that put the shelf behind the main-menu shortcut only (MainMenuLayout::storeInBuy).
        $showStore = $hasManual && MainMenuLayout::storeInBuy($context->tenant);
        $custom = CustomServiceScreen::availableTo($context->tenant, $context->user());

        // One server and nothing else on this screen: straight to its categories (and on from there).
        if ($only = $this->rootSkipTarget($context, $panels, $showStore, $custom)) {
            $this->categoriesOf($context, (int) $only->id);

            return;
        }

        $kb = new InlineKeyboardMarkup;
        foreach ($panels as $panel) {
            // The seller's own colour and emoji for this server, where they set one (PanelDisplay).
            $kb->addRow(new InlineKeyboardButton(PanelDisplay::label($panel, 60), callback_data: "buyp:{$panel->id}", style: PanelDisplay::style($panel, $context->tenant)));
        }
        // Ready products get their own root, with their own categories under it — not a flat list
        // bolted on beside the servers. The category the seller picked when they created the product
        // was a setting the customer never saw, because categories only ever appeared UNDER a server
        // and a product has none.
        if ($showStore) {
            $kb->addRow(new InlineKeyboardButton(MenuLabels::label($context->tenant, 'store'), callback_data: 'buyproducts'));
        }
        if ($custom) {
            // With one server on the menu its own colour for the button applies (CustomServiceName::style).
            $kb->addRow(new InlineKeyboardButton(CustomServiceName::button($context->tenant), callback_data: 'custom:start', style: CustomServiceName::style($context->tenant, $panels->count() === 1 ? $panels->first() : null)));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'menu:main'));

        if ($panels->isEmpty() && ! $showStore && ! $custom) {
            // Nothing here — but the products may simply live behind the main-menu shortcut now.
            // Saying «nothing for sale» to a customer of a shop full of products would be false.
            if ($hasManual) {
                $context->bot->editMessageText(
                    text: 'محصولات این فروشگاه در «'.MainMenuLayout::buttonsFor($context->tenant)['store'].'» است.',
                    reply_markup: new InlineKeyboardMarkup()
                        ->addRow(new InlineKeyboardButton(MainMenuLayout::buttonsFor($context->tenant)['store'], callback_data: 'menu:store', style: Ui::PRIMARY))
                        ->addRow(new InlineKeyboardButton('🏠 منوی اصلی', callback_data: 'menu:main')),
                );
                $context->bot->answerCallbackQuery();

                return;
            }
            $context->bot->editMessageText(text: 'در حال حاضر سرویسی برای فروش موجود نیست.', reply_markup: $this->backTo('menu:main', '🏠 منوی اصلی'));
            $context->bot->answerCallbackQuery();

            return;
        }

        $context->bot->editMessageText(text: BotText::get($context->tenant, 'buy_intro'), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** Buy step 2 — categories that have a plan on the chosen panel. */
    public function categoriesOf(BotContext $context, int $panelId): void
    {
        if (! $this->sellingOpen($context)) {
            return;
        }

        $user = $context->user();
        $panel = $this->visiblePanel($context, $user, $panelId);

        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'سرور نامعتبر است.', show_alert: true);

            return;
        }

        $categories = $this->sellableCategories($context, $user, $panelId);

        if ($categories->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'برای این سرور دسته‌ای موجود نیست.', show_alert: true);

            return;
        }

        // A server with one category: no question to ask — on to its plans.
        if ($this->autoSkip($context) && $categories->count() === 1) {
            $this->plansOf($context, (int) $panel->id, (int) $categories->first()->id);

            return;
        }

        $kb = new InlineKeyboardMarkup;
        foreach ($categories as $c) {
            $kb->addRow(new InlineKeyboardButton(CategoryLabel::button($c), callback_data: "buypc:{$panel->id}:{$c->id}", style: CategoryLabel::style($c)));
        }
        $this->addCustomRowAt($kb, $context, $user, $panel);
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: $this->rootBack($context, $user)));
        $context->bot->editMessageText(text: "🖥 {$panel->name}\n📂 یک دسته را انتخاب کنید:", reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * «🛠 سرویس دلخواه» on a server's own pages — its category list and its plan list.
     *
     * It used to sit only at the root and on a plan's location page, so a customer who had picked a
     * server and found no plan the right size had to back out to find it. The wizard is started at
     * one of THIS server's locations (custom:loc), and only where offeredAmong() — the same query
     * the tap re-asks — says the build is on for it, so a button is never drawn for a tap that refuses.
     */
    private function addCustomRowAt(InlineKeyboardMarkup $kb, BotContext $context, BotUser $user, Panel $panel): void
    {
        $locationIds = Location::where('panel_id', $panel->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $offered = app(CustomServiceScreen::class)->offeredAmong($context, $user, $locationIds);
        if ($offered === []) {
            return;
        }
        $kb->addRow(new InlineKeyboardButton(
            CustomServiceName::button($context->tenant),
            callback_data: 'custom:loc:'.$offered[0],
            style: CustomServiceName::style($context->tenant, $panel),
        ));
    }

    /** Buy step 3 — plans in the chosen category on the chosen panel. */
    public function plansOf(BotContext $context, int $panelId, int $catId, ?int $days = null): void
    {
        if (! $this->sellingOpen($context)) {
            return;
        }

        $user = $context->user();
        // The same gate the list one step up applies, so the refusal names the real reason instead
        // of arriving as an empty plan list.
        $panel = $this->visiblePanel($context, $user, $panelId);
        $category = $this->source($context)->categories()->whereKey($catId)->first();
        if (! $panel || ! $category) {
            $context->bot->answerCallbackQuery(text: 'این دسته یا سرور در دسترس نیست؛ ممکن است حذف یا از فروشگاه برداشته شده باشد.', show_alert: true);

            return;
        }
        Journey::mark($context->tenant, $user, Journey::PLANS, (int) $category->id);

        $plans = $this->sellablePlans($context, $user, $panelId, $catId);

        if ($plans->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'پلنی موجود نیست.', show_alert: true);

            return;
        }

        [$plans, $tabs] = $this->durationTabs($plans, $days, fn (int $d): string => "buyptab:{$panel->id}:{$category->id}:{$d}");

        $kb = new InlineKeyboardMarkup;
        foreach ($tabs as $row) {
            $kb->addRow(...$row);
        }
        // A member of a group with its own price for a plan — or a reseller on a «💲 سطح قیمت» — sees
        // THAT price on the button.
        $special = app(PricingService::class)->shelfPrices($user, $plans, $panelId);
        $anySoldOut = false;
        $notes = [];
        foreach ($plans as $p) {
            // A sold-out plan is LISTED, not hidden. Hiding it loses the one thing it is still good
            // for — a customer who saw the plan yesterday would think it had been deleted. It is
            // marked «⛔️» instead of opening an invoice. See Support\PlanStock.
            if (PlanStock::soldOut($p)) {
                // A shop may take sold-out products off the menu altogether (PlanStock::SOLDOUT_SWITCH).
                if (! PlanStock::soldOutListed($context->tenant)) {
                    continue;
                }
                $anySoldOut = true;
                $kb->addRow(new InlineKeyboardButton(
                    '⛔️ '.PlanLabel::button($p, PricingService::shelfPrice($special, $p), hold: true),
                    callback_data: "buypp:{$panel->id}:{$p->id}",
                ));

                continue;
            }

            $notes[] = PlanStock::note($p, $context->tenant);
            $kb->addRow(new InlineKeyboardButton(
                PlanStock::mark($p, $context->tenant).PlanLabel::button($p, PricingService::shelfPrice($special, $p), hold: true),
                callback_data: "buypp:{$panel->id}:{$p->id}",
                // The seller's colour for this plan, if any (ButtonColor); sold-out rows above stay plain.
                style: PlanLabel::style($p),
            ));
        }
        $this->addCustomRowAt($kb, $context, $user, $panel);
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: $this->categoriesBack($context, $user, (int) $panel->id)));
        // A lone ⏳ on a plan row would read as «expiring soon» — the opposite of what it means. The
        // legend only appears when there is something on this screen to explain.
        $legend = $plans->contains(fn ($p) => (bool) $p->start_on_first_use)
            ? "\n\n⏳ = زمان این پلن از اولین اتصال شما شروع می‌شود، نه از لحظهٔ خرید."
            : '';
        if ($anySoldOut) {
            $legend .= "\n\n⛔️ = فعلاً موجود نیست.";
        }
        $legend .= self::stockNotes($notes);
        // The seller's «📝 توضیح پلن‌ها» for this server — what is true of every plan on it.
        $note = $panel->shelfNote();
        $context->bot->editMessageText(text: "🖥 {$panel->name} — 📦 پلن‌های «{$category->name}»:".CategoryLabel::introBlock($category).($note !== null ? "\n📝 {$note}" : '').$legend, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** Buy step 4 — confirm; the location is the chosen panel's sellable location for this plan. */
    public function confirmFromPanel(BotContext $context, int $panelId, int $planId): void
    {
        if (! $this->sellingOpen($context)) {
            return;
        }

        $user = $context->user();
        [$allowed, $vis, $hidden] = $this->scope($context, $user);

        $plan = $this->source($context)->plans()->whereKey($planId)
            ->where('is_active', true)->whereIn('visibility', $vis)->first();
        if (! $plan || ResellerCatalog::isHidden($context->tenant, (int) $plan->id)) {
            $context->bot->answerCallbackQuery(text: 'پلن نامعتبر است.', show_alert: true);

            return;
        }
        // Ordered by the admin's own priority, not by whatever the join happens to return.
        //
        // This picks the location the order is STAMPED with (`meta.location_id`), and
        // LocationSelector then puts that one at the head of its candidate list — ahead of the
        // list it had just sorted by sort_order. So an unordered `first()` here quietly overrode
        // the very priority the admin set on the locations screen: a plan with three inbounds on
        // one panel sold from whichever row MySQL returned first, and the admin's ordering only
        // decided the FAILOVER order behind it.
        $location = $plan->locations()
            ->where('sale_enabled', true)
            ->where('panel_id', $panelId)
            ->when($hidden, fn ($q) => $q->whereNotIn('panel_id', $hidden))
            ->whereHas('panel', fn ($q) => $q->where('status', 'active')->shopVisible()->withinSaleQuota()->whereIn('audience', $allowed))
            ->orderBy('locations.sort_order')
            ->orderBy('locations.id')
            ->first();
        if (! $location) {
            $context->bot->answerCallbackQuery(text: 'این پلن روی این سرور در دسترس نیست.', show_alert: true);

            return;
        }

        // Checked on the ACTION as well as in the list, for the reason stated at the top of this
        // class: the plan list is a message that stays on a phone, so a plan that sold out an hour
        // ago is still one tap from an invoice. Without this, `stock` remained what it had always
        // been — a number that decremented, alerted, and stopped nothing.
        if (PlanStock::soldOut($plan)) {
            $context->bot->answerCallbackQuery(text: self::SOLD_OUT, show_alert: true);

            return;
        }

        $order = app(OrderService::class)->createNew($user, $plan, $location);
        // Back to the plan list of this panel+category (the parent screen), not the panel root — and
        // to the TAB the plan was on. `buypc:` reopens a tabbed list on its shortest duration, so a
        // customer who backed out of a 90-day invoice landed among the 30-day plans and had to find
        // their tab again. With one duration the tab is ignored and this is the old list exactly.
        $this->checkout($context, $order, "buyptab:{$panelId}:{$plan->category_id}:".DurationTabs::key($plan));
    }

    /**
     * One list of ready products, wherever it was reached from.
     *
     * Shared by the flat list and the per-category one so the two cannot disagree about what a
     * sold-out product does — which is show «⛔️», not open an invoice.
     *
     * @param  Collection<int, Plan>  $plans
     */
    private function drawProductList(BotContext $context, $plans, string $title, string $back): void
    {
        $kb = new InlineKeyboardMarkup;
        // A shop may take sold-out products off the menu altogether (PlanStock::SOLDOUT_SWITCH).
        $plans = PlanStock::listable($plans, $context->tenant)->values();
        $shelf = ProductShelf::of($plans, app(PricingService::class)->shelfPrices($context->user(), $plans), $context->tenant);
        $anySoldOut = false;
        $notes = [];
        foreach ($plans as $p) {
            // A ready product's «stock» is its pool — the same «ناموجود» to a customer,
            // not a buy button.
            if (PlanStock::soldOut($p)) {
                $anySoldOut = true;
                $kb->addRow(new InlineKeyboardButton($shelf->labels[$p->id], callback_data: "buyprod:{$p->id}"));

                continue;
            }
            $notes[] = PlanStock::note($p, $context->tenant, $shelf->numbers[$p->id] ?? '');
            $kb->addRow(new InlineKeyboardButton($shelf->labels[$p->id], callback_data: "buyprod:{$p->id}", style: PlanLabel::style($p)));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: $back));
        if ($shelf->text !== '') {
            $title .= "\n\n".$shelf->text;
        }

        $legend = $anySoldOut
            ? "\n\n⛔️ = فعلاً موجود نیست."
            : '';

        $legend .= self::stockNotes($notes);
        $context->bot->editMessageText(text: $title.$legend, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * «🛍 محصولات آماده» — the categories a shop sells products in.
     *
     * One level, then the products: there is no server to choose, so the tree is shorter than the
     * VPN one by exactly the step that does not apply. A shop with products in only one category
     * skips even this and goes straight to the list, because a menu of one is a tap that asks
     * nothing.
     */
    public function products(BotContext $context): void
    {
        if (! $this->sellingOpen($context, 'menu:buy', 'store')) {
            return;
        }

        $groups = $this->sellableProductCategories($context, $context->user());

        // A menu of one is a tap that asks nothing, so it is skipped — into that group when there is
        // one, and to the flat list when a shop has organised nothing at all.
        if ($groups->count() === 1) {
            $this->productsOf($context, (int) $groups->first()->id);

            return;
        }
        if ($groups->isEmpty()) {
            $this->manual($context);

            return;
        }

        $kb = new InlineKeyboardMarkup;
        foreach ($groups as $c) {
            $kb->addRow(new InlineKeyboardButton(CategoryLabel::button($c), callback_data: "buypcat:{$c->id}", style: CategoryLabel::style($c)));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: $this->productRootBack($context)));

        $context->bot->editMessageText(
            text: MenuLabels::label($context->tenant, 'store')."\n📂 یک دسته را انتخاب کنید:",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Inside one group: the groups under it, or — when it holds none — its products.
     *
     * One screen for both levels rather than two, because to the customer they are the same move.
     * «اپلیکیشن‌ها» opens onto «نت‌فلیکس» and «نت‌فلیکس» opens onto «فمیلی ۱۸ ماهه», and which of the two
     * happened is a fact about the seller's catalogue, not about the tap.
     *
     * A group that holds BOTH — children and products of its own — shows both, children first. That
     * is a shape a seller reaches by adding a brand to a category that already had loose products in
     * it, and losing half of what they stocked is not an acceptable answer to it.
     */
    public function productsOf(BotContext $context, int $catId): void
    {
        if (! $this->sellingOpen($context, 'menu:buy', 'store')) {
            return;
        }

        $category = $this->source($context)->categories()->whereKey($catId)->first();
        if (! $category) {
            $context->bot->answerCallbackQuery(text: 'این دسته پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        Journey::mark($context->tenant, $context->user(), Journey::PLANS, (int) $category->id);

        $user = $context->user();
        $children = $this->sellableProductCategories($context, $user, (int) $category->id);
        $plans = $this->sellableProducts($context, $user, (int) $category->id);

        if ($children->isEmpty() && $plans->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'محصولی موجود نیست.', show_alert: true);

            return;
        }

        // Back to the level the customer actually came THROUGH, which is not always the level above.
        //
        // `products()` skips a menu of one — a shop with a single product category opens that
        // category directly — so on such a shop `buyproducts` is not a screen anybody can see: it
        // collapses again and redraws this one. Pointing back at it made «بازگشت» a button that
        // returns you to where you already are, which is how it was reported: «برگشت کار نمی‌کند».
        $back = match (true) {
            $category->parent_id !== null => "buypcat:{$category->parent_id}",
            $this->sellableProductCategories($context, $user)->count() === 1 => $this->productRootBack($context),
            default => 'buyproducts',
        };
        $title = trim(($category->icon ?? '').' '.$category->name);

        if ($children->isEmpty()) {
            // The seller's «📄 متن بالای محصولات», read before anything is chosen — a product with an
            // order form shows its own description only after the form, too late to decide on.
            $this->drawProductList($context, $plans, "🛍 {$title}:".CategoryLabel::introBlock($category), $back);

            return;
        }

        $kb = new InlineKeyboardMarkup;
        foreach ($children as $child) {
            $kb->addRow(new InlineKeyboardButton(
                CategoryLabel::button($child),
                callback_data: "buypcat:{$child->id}",
                style: CategoryLabel::style($child),
            ));
        }
        $shelf = ProductShelf::of($plans, app(PricingService::class)->shelfPrices($user, $plans), $context->tenant);
        foreach ($plans as $plan) {
            // The same marks every other list wears (sold-out ones are already filtered when hidden).
            $kb->addRow(PlanStock::soldOut($plan)
                ? new InlineKeyboardButton($shelf->labels[$plan->id], callback_data: "buyprod:{$plan->id}")
                : new InlineKeyboardButton($shelf->labels[$plan->id], callback_data: "buyprod:{$plan->id}", style: PlanLabel::style($plan)));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: $back));

        $context->bot->editMessageText(
            text: "🛍 {$title}".(CategoryLabel::intro($category) === '' ? "\n" : CategoryLabel::introBlock($category)."\n\n").($shelf->text === '' ? '' : $shelf->text."\n\n").'📂 یک مورد را انتخاب کنید:',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** Manual (config-pool) products — no server; buy straight from the pool. */
    public function manual(BotContext $context): void
    {
        if (! $this->sellingOpen($context, 'menu:buy', 'store')) {
            return;
        }

        $plans = $this->sellableProducts($context, $context->user());
        if ($plans->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'سرویسی موجود نیست.', show_alert: true);

            return;
        }
        $this->drawProductList($context, $plans, MenuLabels::label($context->tenant, 'store').':', $this->productRootBack($context));
    }

    /**
     * The duration tabs above a plan list, and the plans of the open tab — see Support\DurationTabs,
     * which ReplyNav asks too, so the bottom keyboard and this one cannot disagree about a tab.
     *
     * @param  callable(int):string  $callback  the callback data for the tab of a given duration
     * @return array{0: Collection, 1: list<list<InlineKeyboardButton>>} the plans to draw, and the tab rows
     */
    private function durationTabs(Collection $plans, ?int $days, callable $callback): array
    {
        [$plans, $durations, $selected] = DurationTabs::split($plans, $days);

        $buttons = array_map(fn (int $d): InlineKeyboardButton => new InlineKeyboardButton(
            DurationTabs::label($d, $d === $selected),
            callback_data: $callback($d),
        ), $durations);

        return [$plans, array_chunk($buttons, DurationTabs::PER_ROW)];
    }

    /**
     * «🛍 سرویس‌های آماده» — one ready product, straight to its invoice.
     *
     * A ready product has no server and no location step: it is drawn from a pool, so the shelf's tap
     * goes here and from here to ManualSaleScreen::buy(). (It used to share `plan:{id}` with the
     * category-first catalogue route, which is gone — the only way to buy a service is server →
     * category → plan, and the only plans this callback may open are the shelf's.)
     *
     * Every gate is asked again on the tap, for the reason this class states at the top: a forged or
     * week-old `buyprod:{id}` must not reach a hidden, switched-off, sold-out or reseller-only product.
     */
    /**
     * The ready product `$planId`, if THIS customer may be sold it right now — product()'s own checks
     * without drawing anything, for the doors that reach the invoice by another route (the order
     * form's `sf…:{planId}` taps). Callback data is attacker-controlled: a plan id arriving there
     * has been offered to nobody, so a closed shop, a server plan, a reseller-only plan or one the
     * seller hid is refused exactly as `buyprod:` refuses it.
     */
    public function productFor(BotContext $context, int $planId): ?Plan
    {
        if (! $context->tenant->switch('sales', true)) {
            return null;
        }

        [, $vis] = $this->scope($context, $context->user());
        $plan = $this->source($context)->plans()->whereKey($planId)
            ->where('is_active', true)->whereIn('visibility', $vis)->first();

        return $plan && $plan->is_manual && ! ResellerCatalog::isHidden($context->tenant, (int) $plan->id) ? $plan : null;
    }

    /**
     * The gates a customer passes on the way into the store — invite-only, the rules, the phone — for
     * a tap that did not come through the shelf. See productFor().
     */
    public function storeAdmitted(BotContext $context, int $planId): bool
    {
        return $this->sellingOpen($context, 'buyproducts', $this->phoneSection($planId));
    }

    public function product(BotContext $context, int $planId): void
    {
        if (! $this->sellingOpen($context, 'menu:buy', $this->phoneSection($planId))) {
            return;
        }

        [, $vis] = $this->scope($context, $context->user());
        $plan = $this->source($context)->plans()->whereKey($planId)
            ->where('is_active', true)->whereIn('visibility', $vis)->first();

        if (! $plan || ! $plan->is_manual || ResellerCatalog::isHidden($context->tenant, (int) $plan->id)) {
            $context->bot->answerCallbackQuery(text: 'این محصول پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if (PlanStock::soldOut($plan)) {
            $context->bot->answerCallbackQuery(text: self::SOLD_OUT, show_alert: true);

            return;
        }

        app(ManualSaleScreen::class)->buy($context, $plan);
    }

    /**
     * A button from the category-first catalogue route that no longer exists — `cat:`, `cattab:`,
     * `plan:` or `loc:`, still sitting in a chat from before it was removed.
     *
     * Answered, not ignored: the customer is told the button is old and lands on «🛒 خرید سرویس», the
     * one route that sells a service now (server → category → plan). The single exception is a READY
     * product tapped on an old shelf (`plan:{id}`), which still opens its invoice.
     */
    public function legacyTap(BotContext $context, ?int $planId = null): void
    {
        if ($planId !== null) {
            $plan = $this->source($context)->plans()->whereKey($planId)->where('is_manual', true)->first();
            if ($plan !== null) {
                $this->product($context, (int) $plan->id);

                return;
            }
        }

        $context->bot->answerCallbackQuery(text: 'این دکمه قدیمی است؛ سرویس را از «🛒 خرید سرویس» دوباره انتخاب کنید.', show_alert: true);
        $this->panels($context);
    }

    /**
     * «🪙 ارز دیجیتال» / «🏦 درگاه آنلاین» on an invoice — swap the keyboard of the SAME message for the
     * group's own buttons (`$group`), or back to the full list (`main`).
     *
     * Only the keyboard changes: the invoice text above it is the customer's order and stays put. The
     * order must be this customer's and still pending — a tap on an old invoice is answered, not drawn.
     */
    public function paymentGroup(BotContext $context, int $orderId, string $group): void
    {
        $order = $this->pendingOrder($context, $context->user(), $orderId);
        if (! $order || ($group !== 'main' && ! isset(PaymentKeyboard::GROUPS[$group]))) {
            $context->bot->answerCallbackQuery(text: 'این فاکتور دیگر در دسترس نیست.', show_alert: true);

            return;
        }

        $context->bot->editMessageReplyMarkup(
            reply_markup: PaymentKeyboard::forOrder($context->tenant, $order->id, (string) ($order->meta['payment_back'] ?? 'menu:buy'), $group === 'main' ? null : $group),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The last step before the invoice: what should this subscription be CALLED?
     *
     * Both confirm paths land here, because both create an order and both then need the same
     * question asked once. A shop that would rather not ask (`service_name` off) goes straight to the
     * invoice, and so does a purchase that already carries a name — «سرویس دلخواه» collects one of
     * its own as step 3 of its wizard.
     *
     * The name is stamped on the ORDER rather than on the account, because the account does not exist
     * yet: the panel username is built from it at provisioning time, which is the whole point — a
     * service the customer named `ali` arrives on the panel as `ali_6788755` instead of `u42o1337`.
     */
    private function checkout(BotContext $context, Order $order, string $back): void
    {
        // Before anything is drawn, because both branches below render the invoice and a discount
        // applied after the amount is on screen is a number the customer watched change.
        app(DiscountEntryScreen::class)->spendPendingOffer($context->tenant, $context->user(), $order);

        if ($this->asksServiceName($context, $order)) {
            $this->promptName($context, $order, $back);

            return;
        }

        $context->bot->editMessageText(
            text: InvoiceView::text($order),
            reply_markup: PaymentKeyboard::forOrder($context->tenant, $order->id, $back),
            parse_mode: 'HTML',   // the invoice emphasises the amount
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Does this shop ask the buyer to name this particular order?
     *
     * Two gates, and the second is not a duplicate of the first. The switch is «do we ask»; the STYLE
     * is «could we use the answer» — a shop whose usernames are `vpn_6788755` or a bare token has
     * nowhere to put a typed name, and asking for one anyway would collect it, show it back, and then
     * provision something else entirely.
     */
    private function asksServiceName(BotContext $context, Order $order): bool
    {
        return $context->tenant->switch('service_name', true)
            && UsernameStyle::asksName($context->tenant)
            && ($order->meta['custom_name'] ?? null) === null;
    }

    /**
     * Ask for the name, in place, with the two shortcuts that keep it from being a toll gate.
     *
     * «همان نام قبلی» is offered because a returning customer has already answered this once and
     * typing it again is friction for nothing; «رد کردن» exists because a name must never be the
     * thing that stops somebody buying — skipping it provisions from their Telegram handle instead.
     *
     * `payment_back` is stamped here rather than left to PaymentKeyboard: the invoice has not been
     * drawn yet, and both shortcuts — and a cancel, which lands on `orderback:` — need to know which
     * screen this purchase came from.
     */
    private function promptName(BotContext $context, Order $order, string $back): void
    {
        $user = $context->user();
        $order->update(['meta' => array_merge($order->meta ?? [], ['payment_back' => $back])]);
        $this->wizard->arm($user, "buysvcname:{$order->id}");

        $context->bot->editMessageText(
            text: $this->namePrompt($context, $user),
            reply_markup: $this->nameKeyboard($order, $user),
        );
        $context->bot->answerCallbackQuery();
    }

    /** «⏭ رد کردن» / «♻️ همان نام قبلی» — no typing, straight on to the invoice. */
    public function serviceNameShortcut(BotContext $context, int $orderId, string $mode): void
    {
        $user = $context->user();
        $order = $this->pendingOrder($context, $user, $orderId);

        if (! $order) {
            $context->bot->answerCallbackQuery(text: 'سفارش نامعتبر است.', show_alert: true);

            return;
        }

        $name = $mode === 'last' ? ServiceUsername::slug($user->meta['service_name'] ?? null) : null;
        if ($name !== null) {
            $order->update(['meta' => array_merge($order->meta ?? [], ['custom_name' => $name])]);
        }

        // The step is done either way — a leftover `awaiting` would send the customer's next message
        // («سلام», a support question) into this wizard. Only `awaiting` is cleared: wizard->clear()
        // would also drop `awaiting_payment`, which belongs to a receipt the customer may be part-way
        // through uploading for a DIFFERENT order.
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => null])]);
        $order->refresh();

        $context->bot->editMessageText(
            text: InvoiceView::text($order),
            reply_markup: PaymentKeyboard::forOrder($context->tenant, $order->id, (string) ($order->meta['payment_back'] ?? 'menu:buy')),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The typed answer. Rejected rather than transliterated when nothing latin survives.
     *
     * A name typed in Persian cannot become a panel username — Marzban and PasarGuard accept
     * `[a-zA-Z0-9_]` only — and quietly substituting something else would show the customer a service
     * called `sub_6788755` after they had just named it. So the step says what it needs and asks
     * again; «رد کردن» is still on the keyboard for anyone who does not want to play.
     */
    public function saveServiceName(BotContext $context, BotUser $user, string $payload, string $text): void
    {
        $order = $this->pendingOrder($context, $user, (int) $payload);

        if (! $order) {
            $context->bot->sendMessage(text: 'سفارش نامعتبر است.', reply_markup: $this->backTo('menu:buy'));

            return;
        }

        $name = ServiceUsername::slug($text);

        if ($name === null) {
            $this->wizard->arm($user, "buysvcname:{$order->id}");
            $context->bot->sendMessage(
                text: "❌ این نام قابل استفاده نیست.\nنام را با حروف انگلیسی یا عدد بفرستید (حداقل ۲ نویسه)؛ مثلاً ali",
                reply_markup: $this->nameKeyboard($order, $user),
            );

            return;
        }

        $order->update(['meta' => array_merge($order->meta ?? [], ['custom_name' => $name])]);
        // Remembered on the CUSTOMER, so their next purchase can offer it as one tap. `awaiting` is
        // dropped on its own rather than through wizard->clear(), which would also discard an
        // `awaiting_payment` belonging to another order's receipt.
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => null, 'service_name' => $name])]);
        $order->refresh();

        $context->bot->sendMessage(
            text: '✅ نام اشتراک شما: '.ServiceUsername::preview($context->tenant, $user, $name)."\n\n".InvoiceView::text($order),
            reply_markup: PaymentKeyboard::forOrder($context->tenant, $order->id, (string) ($order->meta['payment_back'] ?? 'menu:buy')),
            parse_mode: 'HTML',
        );
    }

    private function namePrompt(BotContext $context, BotUser $user): string
    {
        // Shop-editable («📝 متن‌های ربات»); the default keeps the wording and puts a blank line either
        // side of the example, on a line of its own.
        return BotText::get($context->tenant, 'service_name_prompt', [
            'example' => ServiceUsername::preview($context->tenant, $user, 'ali'),
        ]);
    }

    private function nameKeyboard(Order $order, BotUser $user): InlineKeyboardMarkup
    {
        $kb = new InlineKeyboardMarkup;
        $last = ServiceUsername::slug($user->meta['service_name'] ?? null);

        if ($last !== null) {
            $kb->addRow(new InlineKeyboardButton("♻️ همان «{$last}»", callback_data: "svcnm:{$order->id}:last"));
        }
        $kb->addRow(new InlineKeyboardButton('⏭ رد کردن (نام خودکار)', callback_data: "svcnm:{$order->id}:skip"));
        $kb->addRow(new InlineKeyboardButton('❌ لغو', callback_data: 'cancel'));

        return $kb;
    }

    /** This customer's own unpaid order, or null — an id in callback data is never taken on trust. */
    private function pendingOrder(BotContext $context, BotUser $user, int $orderId): ?Order
    {
        return Order::where('tenant_id', $context->tenant->id)
            ->where('bot_user_id', $user->id)
            ->whereKey($orderId)
            ->where('status', 'pending')
            ->first();
    }

    /**
     * False — with the corrected invoice redrawn — when the order's discount code no longer covers it.
     *
     * A code applied to one plan must not ride along to a charge it was never scoped to: the seller
     * re-scoped it, deleted the plan, or moved the customer to another group since it was typed. The
     * code comes off, its reservation goes back, and the customer sees the real total before paying
     * rather than finding out afterwards that the price they were shown was not the price.
     */
    private function discountStillCovers(BotContext $context, Order $order): bool
    {
        // The same re-ask for the plan's PRICE: an invoice drawn before the seller changed it is
        // re-quoted and redrawn rather than charged at a figure the shop no longer sells at — and the
        // customer sees the new total before any money moves (OrderPricing::followCatalogue).
        if (OrderPricing::followCatalogue($order)) {
            $context->bot->editMessageText(
                text: "⚠️ قیمت این پلن از زمان صدور فاکتور تغییر کرده و مبلغ به‌روز شد.\n\n".InvoiceView::text($order),
                reply_markup: PaymentKeyboard::forOrder($context->tenant, $order->id, (string) ($order->meta['payment_back'] ?? 'menu:buy')),
                parse_mode: 'HTML',
            );
            $context->bot->answerCallbackQuery(text: 'قیمت این پلن تغییر کرده است؛ مبلغ جدید را ببینید و دوباره پرداخت را بزنید.', show_alert: true);

            return false;
        }

        if (! OrderPricing::dropOutOfScopeDiscount($order)) {
            return true;
        }

        $order->refresh();
        $context->bot->editMessageText(
            text: "⚠️ کد تخفیف این فاکتور دیگر برای این محصول معتبر نیست و برداشته شد.\n\n".InvoiceView::text($order),
            reply_markup: PaymentKeyboard::forOrder($context->tenant, $order->id, (string) ($order->meta['payment_back'] ?? 'menu:buy')),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery(text: 'کد تخفیف روی این سفارش معتبر نبود و برداشته شد؛ مبلغ جدید را ببینید.', show_alert: true);

        return false;
    }

    /** Proactive "you will be charged X, Y remaining" step before a wallet payment. */
    public function confirmWallet(BotContext $context, int $orderId): void
    {
        $user = $context->user();
        $order = Order::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)
            ->whereKey($orderId)->where('status', 'pending')->first();

        if (! $order) {
            $context->bot->answerCallbackQuery(text: 'سفارش نامعتبر است.', show_alert: true);

            return;
        }
        if (! $this->discountStillCovers($context, $order)) {
            return;
        }

        $balance = (int) ($user)->wallet_balance;
        $amount = (int) $order->amount;
        $back = (string) ($order->meta['payment_back'] ?? 'menu:main');

        if ($balance < $amount) {
            $this->walletShortfall($context, $order, $balance);

            return;
        }

        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('✅ تأیید و پرداخت', callback_data: "pay:{$orderId}:wallet", style: Ui::CONFIRM))
            ->addRow(new InlineKeyboardButton('❌ انصراف', callback_data: $back));
        $context->bot->editMessageText(
            // «موجودی پس از پرداخت» used to be prefixed with ✅, which means "confirmed" on every
            // button and in every success message in this bot. Spending it on a balance line taught
            // the customer to read it as decoration. A neutral bullet keeps the tick meaningful.
            text: Ui::screen(
                '👛 پرداخت از کیف پول',
                Ui::field('💰', 'مبلغ سفارش', '<b>'.Ui::toman($amount).'</b>'),
                Ui::field('👛', 'موجودی فعلی', Ui::toman($balance)),
                Ui::field('▫️', 'موجودی پس از پرداخت', Ui::toman($balance - $amount)),
                '',
                '👇 برای تکمیل خرید، آن را تأیید کنید:',
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * «موجودی کافی نیست» — and the two ways out of it.
     *
     * Until now there was one: top the wallet up (by any amount, in a separate flow) and come back.
     * A customer with 40 000 in the wallet looking at a 100 000 invoice had to work out that they
     * needed 60 000, go to the top-up screen, type it, pay it, navigate back to the order and pay
     * again — five steps, of which two are arithmetic.
     *
     * «پرداخت ترکیبی» is the same thing with the arithmetic and the navigation removed: the shortfall
     * is computed here, charged on any rail the shop offers, and the order settles from the wallet on
     * its own the moment that payment is confirmed. Both halves of it already existed; what was
     * missing was the sentence connecting them.
     *
     * Drawn from both routes into this dead end so they cannot drift apart.
     *
     * @param  int|null  $gateway  which custom gateway, for the `customgw` rail. A shop may have
     *                             several, and the choice is recorded on the payment rather than
     *                             looked up again later — see CustomGatewayProvider.
     */
    /** Is «🧩 پرداخت ترکیبی» on for this shop, and is there a rail this buyer can pay the difference on? */
    private function hybridOpen(BotContext $context, Order $order): bool
    {
        return Switches::enabled($context->tenant, PaymentKeyboard::HYBRID_SWITCH)
            && PaymentKeyboard::hybridAvailable($context->tenant, $order->botUser, $order);
    }

    private function walletShortfall(BotContext $context, Order $order, int $balance): void
    {
        $amount = (int) $order->amount;
        $short = max(0, $amount - $balance);
        $back = (string) ($order->meta['payment_back'] ?? 'menu:main');

        $kb = new InlineKeyboardMarkup;

        // Offered only when the wallet actually holds something. With an empty wallet «ترکیبی» is an
        // ordinary payment wearing a confusing name, and the plain top-up is the honest button.
        $hybridOffered = $balance > 0 && $short > 0 && $this->hybridOpen($context, $order);
        if ($hybridOffered) {
            $kb->addRow(new InlineKeyboardButton(
                '🧩 پرداخت ترکیبی · '.Ui::toman($short).' باقیمانده',
                callback_data: "hybrid:{$order->id}",
                style: Ui::PRIMARY,
            ));
        }

        $kb->addRow(new InlineKeyboardButton(
            '💳 شارژ کیف پول',
            callback_data: 'wallet:topup',
            style: $hybridOffered ? null : Ui::PRIMARY,
        ))
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: $back));

        $lines = [
            Ui::field('🧾', 'مبلغ سفارش', Ui::toman($amount)),
            Ui::field('👛', 'موجودی شما', Ui::toman($balance)),
            Ui::field('➖', 'کسری', '<b>'.Ui::toman($short).'</b>'),
            '',
        ];
        $lines[] = $hybridOffered
            ? '🧩 «پرداخت ترکیبی»: '.Ui::toman($balance).' از کیف پول شما برداشته می‌شود و فقط '
                .Ui::toman($short).' را با روش دلخواه (کارت‌به‌کارت، درگاه، …) می‌پردازید. سرویس بعد از تأیید همان مبلغ، خودکار فعال می‌شود.'
            : '👇 برای ادامه، کیف پول خود را شارژ کنید:';

        $context->bot->editMessageText(
            text: Ui::screen('👛 موجودی کافی نیست', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * «🧩 پرداخت ترکیبی» — charge the shortfall on any rail, then settle the order from the wallet.
     *
     * Modelled as a top-up for exactly the missing amount rather than as a part-paid order, and that
     * choice is the whole design. A partly-paid order would mean every rail, every receipt caption,
     * every gateway amount and the accounting ledger all having to ask «how much of this is still
     * owed» — one concept threaded through the entire money path. A top-up asks nothing new of any of
     * them: money arrives in the wallet the way it always does, and the order is then paid from the
     * wallet the way it always is. What is new is one line of meta pointing at the order to settle.
     *
     * The discount is already inside `$order->amount` — the coupon is applied on the invoice, before
     * this screen — so a hybrid payment is discounted by construction. Nothing here re-prices.
     */
    public function hybrid(BotContext $context, int $orderId): void
    {
        $user = $context->user();
        $order = Order::where('tenant_id', $context->tenant->id)
            ->where('bot_user_id', $user->id)
            ->whereKey($orderId)
            ->where('status', 'pending')
            ->first();

        if (! $order) {
            $context->bot->answerCallbackQuery(text: 'سفارش نامعتبر است.', show_alert: true);

            return;
        }

        if (! $context->tenant->switch('payment_wallet', true)) {
            $context->bot->answerCallbackQuery(text: 'پرداخت از کیف پول غیرفعال است.', show_alert: true);

            return;
        }
        // The shop's own «🧩 پرداخت ترکیبی» setting: on at all, and with a rail left to pay the
        // difference on. An old button outlives the switch, so this is asked on the tap too.
        if (! $this->hybridOpen($context, $order)) {
            $context->bot->answerCallbackQuery(text: 'پرداخت ترکیبی در این فروشگاه فعال نیست؛ کیف پول را شارژ کنید.', show_alert: true);

            return;
        }
        if (! $this->discountStillCovers($context, $order)) {
            return;
        }

        $balance = (int) ($user)->wallet_balance;
        $amount = (int) $order->amount;
        $short = $amount - $balance;

        // The balance may have moved since the button was drawn — another purchase, a top-up that
        // landed, a cashback. Whichever way, the ordinary wallet path is now the right one.
        if ($short <= 0) {
            $this->confirmWallet($context, $orderId);

            return;
        }
        if ($balance <= 0) {
            $this->walletShortfall($context, $order, $balance);

            return;
        }

        // One top-up per order, reused rather than re-created: a customer who taps the button twice
        // must not end up with two pending demands for the same money.
        $topup = $this->hybridTopUp($context, $order, $short);

        $context->bot->editMessageText(
            text: Ui::screen('🧩 پرداخت ترکیبی',
                Ui::field('🧾', 'مبلغ سفارش', Ui::toman($amount)),
                Ui::field('👛', 'از کیف پول', Ui::toman($balance)),
                Ui::field('💳', 'پرداخت شما', '<b>'.Ui::toman($short).'</b>'),
                '',
                'روش پرداخت این '.Ui::toman($short).' را انتخاب کنید.',
                'به‌محض تأیید آن، مبلغ کیف پول هم برداشته و سرویس خودکار فعال می‌شود.',
            ),
            reply_markup: PaymentKeyboard::forOrder($context->tenant, $topup->id, "hybrid:{$order->id}"),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The pending top-up that covers one order's shortfall — the same one on every tap.
     *
     * Re-amounted rather than replaced when the shortfall has changed (a coupon applied in between,
     * a partial top-up), because the customer may already be looking at its rails.
     */
    private function hybridTopUp(BotContext $context, Order $order, int $short): Order
    {
        return $this->hybridTopUpFor($context->tenant, $order, $short);
    }

    /** hybridTopUp() without the chat — the mini app's split payment raises the same top-up. */
    public function hybridTopUpFor(Tenant $tenant, Order $order, int $short): Order
    {
        $existing = ($id = (int) ($order->meta['hybrid_topup_order'] ?? 0)) > 0
            ? Order::where('tenant_id', $tenant->id)->whereKey($id)->where('status', 'pending')->first()
            : null;

        if ($existing) {
            if ((int) $existing->amount !== $short) {
                $existing->update(['amount' => $short]);

                // The invoices raised against the OLD shortfall are now wrong, and a card invoice is
                // wrong in the way that costs money: it carries an `expected_amount` the customer was
                // told to transfer, which the deposit matcher still recognises. A buyer who applied a
                // coupon after opening the card screen would pay the old figure, have it matched and
                // approved, and be credited it — leaving the order short by the difference with
                // nothing anywhere saying why. Retiring them means the next tap draws a fresh one.
                // …but never one a human is already looking at. A receipt or a TXID on the row is money
                // the customer says they sent; marking it failed strands it — the reviewer's approval
                // finds nothing pending, and a TXID stays locked to a dead row for ever.
                $existing->payments()->where('status', 'pending')->whereNull('txid')->whereNull('receipt_path')->update([
                    'status' => 'failed',
                    'expected_amount' => null,
                ]);
            }

            return $existing;
        }

        $topup = Order::create([
            'tenant_id' => $tenant->id,
            'bot_user_id' => $order->bot_user_id,
            'plan_id' => null,
            'type' => 'topup',
            'status' => 'pending',
            'amount' => $short,
            'currency' => $order->currency ?? ($tenant->currency ?? 'IRT'),
            // `then_pay_order` is the whole mechanism: OrderService credits the wallet exactly as it
            // does for any top-up, then reads this and settles the order it names.
            'meta' => ['wallet_topup' => true, 'hybrid' => true, 'then_pay_order' => $order->id],
        ]);

        $order->update(['meta' => array_merge($order->meta ?? [], ['hybrid_topup_order' => $topup->id])]);

        return $topup;
    }

    public function pay(BotContext $context, int $orderId, string $rail, ?int $gateway = null): void
    {
        $user = $context->user();

        $order = Order::where('tenant_id', $context->tenant->id)
            ->where('bot_user_id', $user->id)
            ->whereKey($orderId)
            ->first();

        if (! $order || $order->status !== 'pending') {
            $context->bot->answerCallbackQuery(text: 'سفارش نامعتبر است.', show_alert: true);

            return;
        }

        // The rules and the forced-join channels, once more at the moment money moves. The gate is
        // asked on the way INTO the shop (index/panels), but an invoice is reachable without passing
        // there: an old plan button after the rules were bumped,
        // an invoice left in the chat from before the shop switched the channel check to «before
        // purchase». Accepting returns the customer to this same invoice.
        if (! OnboardingGate::passes($context->bot, $context->tenant, $user, OnboardingGate::BUY, ['tap' => "orderback:{$order->id}"])) {
            return;
        }

        // «📱 احراز شماره» for the section this invoice belongs to — asked here as well as at the door,
        // because an invoice outlives the rule (the shop switched the section on after it was drawn).
        if (! PhoneGate::passes($context->bot, $context->tenant, $user, $this->phoneSectionOf($order))) {
            return;
        }

        // In a reseller's bot, block the sale if the reseller can't cover its cost or has lapsed.
        if (($block = app(OrderService::class)->resellerSaleBlockForOrder($context->tenant, $order)) !== null) {
            $context->bot->answerCallbackQuery(text: $block, show_alert: true);

            return;
        }

        // A wallet priced from a stopped market feed is off the invoice; the shop hears about it (throttled), not only the customer.
        if ($rail === OfflineCrypto::RAIL) {
            OfflineCrypto::alertStale($context->tenant);
        }

        if (! Switches::enabled($context->tenant, 'payment_'.$rail)) {
            $context->bot->answerCallbackQuery(text: 'این روش پرداخت غیرفعال است.', show_alert: true);

            return;
        }

        // The discount's product/server/group scope, re-asked here for the same reason as the quote
        // above: this is the last moment before money moves. See OrderPricing::dropOutOfScopeDiscount.
        if (! $this->discountStillCovers($context, $order)) {
            return;
        }

        // A renewal / add-on for a service deleted since the invoice was drawn — by an admin, or by
        // the purge of long-expired services, which are exactly the ones being renewed. The job can
        // only fail «account not found»; the reviewer of a card receipt is warned (MoneyInFlight), but
        // by then the customer has paid, and the wallet rail took the money with no warning at all.
        if (MoneyInFlight::targetGone($order)) {
            $context->bot->editMessageText(
                text: Ui::screen('⚠️ این سرویس دیگر وجود ندارد',
                    'سرویسی که این فاکتور برای آن صادر شده بود حذف شده است.',
                    '',
                    'چیزی از حساب شما کم نشده؛ برای سرویس تازه از «🛒 خرید سرویس» اقدام کنید یا با پشتیبانی در تماس باشید.',
                ),
                reply_markup: new InlineKeyboardMarkup()
                    ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'menu:services'))
                    ->addRow(new InlineKeyboardButton('🆘 پشتیبانی', callback_data: 'menu:support')),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        // Extra volume, days or users on a server switched off since the invoice was drawn.
        if (($why = ServiceTopUpScreen::invoiceRefusal($order)) !== null) {
            $context->bot->editMessageText(
                text: Ui::screen('⚠️ این خرید الان ممکن نیست', $why, '', 'چیزی از حساب شما کم نشده.'),
                reply_markup: new InlineKeyboardMarkup()
                    ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'menu:services'))
                    ->addRow(new InlineKeyboardButton('🎫 پشتیبانی', callback_data: 'menu:support')),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        // A renewal drawn on a plan that no longer fits the service — made «بدون انقضا» while the service
        // lapsed, or on a server that only adds time — is charged for a renewal that applies nothing.
        // Asked of the invoice's OWN plan, as the mini app's checkout asks it (InvoiceScreen::renewRefusal).
        if ($order->type === 'renew' && $order->plan
            && ($renewed = Account::where('tenant_id', $context->tenant->id)->find((int) ($order->meta['account_id'] ?? 0)))
            && ($why = app(InvoiceScreen::class)->planMovedRefusal($renewed, $order)
                ?? InvoiceScreen::panelRenewRefusal($renewed)
                ?? FixedTerms::renewalRefusal($renewed, $order->plan)
                ?? app(InvoiceScreen::class)->otherPlanRefusal($context->tenant, $context->user(), $renewed, $order->plan)) !== null) {
            $context->bot->editMessageText(
                text: Ui::screen('⚠️ این تمدید الان ممکن نیست', $why, '', 'چیزی از حساب شما کم نشده.'),
                reply_markup: new InlineKeyboardMarkup()
                    ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'menu:services'))
                    ->addRow(new InlineKeyboardButton('🎫 پشتیبانی', callback_data: 'menu:support')),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        // The plan this invoice was drawn for has been deleted since (`orders.plan_id` is nulled on
        // delete). Provisioning builds a plan-less order only for a trial, a custom service or an
        // emergency config — anything else fails «has no plan» after the money is taken.
        if ($this->planGone($order)) {
            $context->bot->editMessageText(
                text: Ui::screen('⚠️ این پلن دیگر فروخته نمی‌شود',
                    'پلنی که این فاکتور برای آن صادر شده بود از فروشگاه حذف شده است.',
                    '',
                    'چیزی از حساب شما کم نشده؛ لطفاً پلن دیگری انتخاب کنید.',
                ),
                reply_markup: new InlineKeyboardMarkup()
                    ->addRow(new InlineKeyboardButton('🛒 خرید سرویس', callback_data: 'menu:buy', style: Ui::PRIMARY))
                    ->addRow(new InlineKeyboardButton('🏠 منوی اصلی', callback_data: 'menu:main')),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        // The server this invoice was drawn for, re-asked the way provisioning will ask it. Every
        // picker refuses a closed location, a disabled panel and a spent sale quota, and so does
        // LocationSelector — this was the one step between them that did not, so an invoice from an
        // hour ago took the money and the order then failed «no location to provision on».
        if ($this->nothingToBuildOn($order)) {
            $context->bot->editMessageText(
                text: Ui::screen('⚠️ این سرور دیگر در دسترس نیست',
                    'فروش روی سروری که برای این فاکتور انتخاب کرده بودید فعلاً بسته است.',
                    '',
                    'چیزی از حساب شما کم نشده؛ لطفاً سرور یا پلن دیگری انتخاب کنید.',
                ),
                reply_markup: new InlineKeyboardMarkup()
                    ->addRow(new InlineKeyboardButton('🔄 انتخاب دوباره', callback_data: 'menu:buy', style: Ui::PRIMARY))
                    ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'menu:buy')),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        // Nothing left to pay — a 100% code, or a fixed one at least the price. No rail can take a
        // zero: a bank gateway or a crypto processor refuses the amount, Stars has no zero invoice,
        // and card-to-card would ask for a receipt of nothing. Whichever rail was tapped (a stale
        // one included, since no money moves), the order is completed here, before the per-rail
        // checks below that only matter when money does.
        $order->refresh();
        if ((int) $order->amount <= 0 && ! ($order->meta['wallet_topup'] ?? false)) {
            $this->completeFree($context, $order);

            return;
        }

        // A wallet load (and a reseller credit top-up, which is one) is money coming IN: the instant
        // rails spend money already held. `pay:{id}:wallet` on one would turn wallet money 1:1 into
        // reseller credit, `rcredit` nets to zero with two spurious ledger rows and an alert. The
        // keyboard never draws them for a top-up (PaymentKeyboard); a forged button still reaches here.
        if (($order->meta['wallet_topup'] ?? false) && in_array($rail, ['wallet', 'rcredit'], true)) {
            $context->bot->answerCallbackQuery(text: 'شارژ را نمی‌توان از کیف پول یا اعتبار نمایندگی پرداخت کرد.', show_alert: true);

            return;
        }

        // The two PER-PERSON gates, asked on the action and not only on the display: the buyer's
        // hide list («پنهان‌کردن درگاه‌ها»), and the «after N payments / after N days» thresholds on
        // the online rails. Only the shop-wide switch above was re-checked here, so an admin who hid
        // the gateways from a suspicious customer hid nothing the customer could not still tap from
        // an invoice already sitting in their chat for a still-pending order. Same predicate the
        // keyboard draws with, and the same one the mini app applies.
        if (! PaymentKeyboard::allowsRailFor($context->tenant, $user, $rail)) {
            $context->bot->answerCallbackQuery(text: 'این روش پرداخت برای شما در دسترس نیست.', show_alert: true);

            return;
        }

        // A «پرداخت ترکیبی» top-up may be paid only on the rails the shop allowed for the difference —
        // asked on the action, because the button may predate the setting.
        if (($order->meta['hybrid'] ?? false)
            && (! Switches::enabled($context->tenant, PaymentKeyboard::HYBRID_SWITCH)
                || ! PaymentKeyboard::hybridAllows($context->tenant, $order, $rail))) {
            $context->bot->answerCallbackQuery(text: 'این روش برای پرداخت ترکیبی فعال نیست؛ روش دیگری را انتخاب کنید.', show_alert: true);

            return;
        }

        // Credentials, not just the switch: a stale `pay:{id}:nowpay` on last week's invoice must
        // not throw after the seller cleared the key. Same predicate the keyboard draws with.
        if (! PaymentKeyboard::railReady($context->tenant, $rail, $gateway, $context->user())) {
            $context->bot->answerCallbackQuery(
                text: GatewayHealth::hides($context->tenant, $rail)
                    ? 'این درگاه موقتاً در دسترس نیست. لطفاً روش دیگری را انتخاب کنید.'
                    : 'این روش پرداخت پیکربندی نشده است.',
                show_alert: true,
            );

            return;
        }

        // «💎 ارز دیجیتال (واریز دستی)»: which wallet (coin + network) first — the amount and the address depend on it.
        // The choice comes back as `payoc:{id}:{wallet}` and lands here again with the wallet in `$gateway`.
        if ($rail === OfflineCrypto::RAIL) {
            // One wallet to choose from is no choice: straight to its invoice, a tap fewer than Mirza's extra screen.
            if ($gateway === null && count($only = OfflineCrypto::readyWallets($context->tenant)) === 1) {
                $gateway = $only[0]['id'];
            }
            if ($gateway === null) {
                app(OfflineCryptoScreen::class)->pickWallet($context, $order);

                return;
            }
            if (! OfflineCrypto::ready($context->tenant, $gateway)) {
                $context->bot->answerCallbackQuery(text: 'این کیف پول الان در دسترس نیست. گزینهٔ دیگری را انتخاب کنید.', show_alert: true);

                return;
            }
            $chosen = OfflineCrypto::find($context->tenant, $gateway);
            if ($chosen !== null && OfflineCrypto::tooSmall((int) $order->amount, OfflineCrypto::rateFor($chosen), $chosen['coin'])) {
                $context->bot->answerCallbackQuery(text: 'این مبلغ برای پرداخت با این ارز خیلی کم است. ارز یا روش دیگری را انتخاب کنید.', show_alert: true);

                return;
            }
        }

        // An invoice from before the seller kept the cards for other sections still has the button.
        if ($rail === 'card' && ! PaymentKeyboard::cardReady($context->tenant, $order)) {
            $context->bot->answerCallbackQuery(text: 'کارت‌به‌کارت برای این خرید فعال نیست. لطفاً روش دیگری را انتخاب کنید.', show_alert: true);

            return;
        }

        // HooshPay refuses an invoice under its floor. Said here — BEFORE any payment row exists — so the
        // buyer gets the reason and the order is not left holding an orphan pending payment.
        $floor = ['hooshpay' => [HooshPayProvider::MIN_AMOUNT, 'هوش‌پی'], 'tonpays' => [TonPaysProvider::MIN_AMOUNT, 'تون‌پی'], 'variza' => [VarizaProvider::MIN_AMOUNT, 'واریزا'], 'cubepay' => [CubePayProvider::MIN_AMOUNT, 'کیوب‌پی'], 'iranpay' => [IranPayProvider::MIN_AMOUNT, 'ایران‌پی'], 'abangateway' => [AbanGatewayProvider::MIN_AMOUNT, 'آبان‌گیت‌وی'], 'cubecrypto' => [CubeCryptoProvider::MIN_AMOUNT, 'کیوب‌پی (ارز دیجیتال)']][$rail] ?? null;
        if ($floor !== null && (int) $order->amount < $floor[0]) {
            $context->bot->answerCallbackQuery(
                text: 'حداقل مبلغ پرداخت با درگاه '.$floor[1].' '.number_format($floor[0]).' تومان است. لطفاً روش دیگری را انتخاب کنید.',
                show_alert: true,
            );

            return;
        }

        // «📏 حداقل و حداکثر مبلغ» — the shop's own range for this rail (for this customer's group), asked
        // here as well as on the keyboard: an invoice from before the limit was set still has the button.
        // Before any payment row exists, for the reason the floor above is.
        if (($why = RailLimits::refusal($context->tenant, $user, $rail, (int) $order->amount)) !== null) {
            $context->bot->answerCallbackQuery(text: $why, show_alert: true);

            return;
        }

        // The gateway id arrives in callback data, which lives in a message on somebody's phone
        // forever — so it is re-checked against the shop's CURRENT list rather than trusted. A
        // gateway the seller has since deleted or switched off must not still take money, and an
        // id belonging to another shop must not resolve at all (find() is tenant-scoped).
        if ($rail === 'customgw') {
            $chosen = $gateway === null ? null : CustomGateways::find($context->tenant, $gateway);
            if ($chosen === null || ! ($chosen['enabled'] ?? true) || ($chosen['pay_url'] ?? '') === '') {
                $context->bot->answerCallbackQuery(text: 'این درگاه در دسترس نیست. لطفاً روش دیگری را انتخاب کنید.', show_alert: true);

                return;
            }
        }

        // Reseller-credit pre-check: allow spending down to the reseller's floor.
        if ($rail === 'rcredit') {
            $reseller = $user->reseller;
            if (! $reseller?->isTrading()) {
                $context->bot->answerCallbackQuery(text: 'اعتبار نمایندگی در دسترس نیست.', show_alert: true);

                return;
            }
            if (((int) $reseller->credit - (int) $order->amount) < $reseller->creditFloor()) {
                $spendable = (int) $reseller->credit - $reseller->creditFloor();
                $kb = new InlineKeyboardMarkup;
                // An advanced reseller at their ceiling is not sent away to ask: this very order can be
                // paid through the shop's gateway, by the same invoice flow every customer uses.
                if ($direct = ResellerCredit::directRail($context->tenant, $reseller)) {
                    $kb->addRow(new InlineKeyboardButton('💳 پرداخت مستقیم با درگاه', callback_data: "pay:{$order->id}:{$direct}", style: Ui::PRIMARY));
                }
                $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'menu:main'));
                $context->bot->editMessageText(
                    text: Ui::screen(
                        '🤝 اعتبار نمایندگی کافی نیست',
                        Ui::field('🧾', 'مبلغ سفارش', Ui::toman((int) $order->amount)),
                        Ui::field('💳', 'اعتبار فعلی', Ui::toman((int) $reseller->credit)),
                        Ui::field('▫️', 'قابل استفاده (با سقف بدهی)', '<b>'.Ui::toman($spendable).'</b>'),
                        '',
                        'برای افزایش اعتبار با فروشنده اصلی تماس بگیرید.',
                    ),
                    reply_markup: $kb,
                    parse_mode: 'HTML',
                );
                $context->bot->answerCallbackQuery();

                return;
            }
        }

        // Wallet pre-check: fail early with guidance instead of a raw exception + orphan payment.
        // The same screen confirmWallet() draws for the same condition — one dead end, one way out.
        if ($rail === 'wallet' && (int) ($user)->wallet_balance < (int) $order->amount) {
            $this->walletShortfall($context, $order, (int) ($user)->wallet_balance);

            return;
        }

        // Instant rails (wallet, reseller credit) debit immediately inside createInvoice.
        // A double-tap produces two distinct Telegram update_ids (so the webhook de-dup does
        // not catch it) → two concurrent workers would each debit. Serialize per-order under a
        // row lock and refuse a second attempt once this order already has a confirmed payment,
        // so the customer is never charged twice for one order.
        $invoice = null;
        $payment = null;
        $instant = in_array($rail, ['wallet', 'rcredit'], true);

        try {
            if ($instant) {
                $payment = DB::transaction(function () use ($order, $context, $rail) {
                    $locked = Order::whereKey($order->id)->lockForUpdate()->first();
                    if (! $locked || $locked->status !== 'pending'
                        || $locked->payments()->where('status', 'confirmed')->exists()) {
                        return null;
                    }
                    // A receipt (or a TXID) for this same order is with a reviewer. Taking the wallet
                    // now pays the order twice: the reviewer then approves a transfer that has nothing
                    // left to pay for, and the customer's card money is stranded. completeFree() refuses
                    // the same state for the same reason.
                    if ($locked->payments()->awaitingReview()->exists()) {
                        return false;
                    }
                    $payment = $locked->payments()->create([
                        'tenant_id' => $context->tenant->id,
                        'rail' => $rail,
                        'amount' => $locked->amount,
                        'currency' => $locked->currency,
                        'status' => 'pending',
                    ]);
                    // Debits the wallet / reseller credit and confirms the payment atomically.
                    app(PaymentManager::class)->forRail($rail)->createInvoice($payment);

                    return $payment;
                });

                if ($payment === false) {
                    $context->bot->answerCallbackQuery(text: 'رسید پرداخت شما برای این سفارش در حال بررسی است؛ لطفاً منتظر نتیجهٔ بررسی بمانید.', show_alert: true);

                    return;
                }
                if (! $payment) {
                    $context->bot->answerCallbackQuery(text: 'این سفارش قبلاً پرداخت شده یا در حال پردازش است.', show_alert: true);

                    return;
                }
            } else {
                // The amount the rail is asked for: the order's (after every discount) plus the
                // customer's share of the gateway fee, if the shop passes one on — RailSurcharge is
                // the one place that figure is computed, and the payment carries both halves.
                $payment = $order->payments()->create(RailSurcharge::payableFor($order, $rail) + [
                    'tenant_id' => $context->tenant->id,
                    'rail' => $rail,
                    'currency' => $order->currency,
                    'status' => 'pending',
                    // Written BEFORE createInvoice, because that is the call that reads it to build
                    // the pay URL. It also has to outlive the shop's configuration: the customer may
                    // take an hour at their bank, and the gateway they were sent to is the one that
                    // has to be asked whether they paid.
                    'payload' => match ($rail) {
                        'customgw' => ['gw' => $gateway],
                        OfflineCrypto::RAIL => ['oc_wallet' => $gateway],
                        default => null,
                    },
                ]);

                // Tie the next uploaded receipt to THIS payment (not a "latest pending" guess).
                //
                // …and put down any step still armed from earlier. The customer has just been told to
                // send a photo of the receipt, and a photo is claimed by an armed step before the
                // receipt queue sees it: an owner testing their own shop with «✍️ پاسخ» still armed on a
                // ticket sent their card receipt to that ticket's customer.
                if ($rail === 'card') {
                    $meta = array_merge($user->meta ?? [], ['awaiting_payment' => $payment->id]);
                    unset($meta['awaiting'], $meta['awaiting_at']);
                    $user->update(['meta' => $meta]);
                }

                $invoice = app(PaymentManager::class)->forRail($rail)->createInvoice($payment);
            }
        } catch (InvoiceRefused $e) {
            // The provider will not take this amount at all, so «try later» would only send the
            // customer back to the same refusal. The payment row was never offered to anybody.
            $payment?->update(['status' => 'failed']);
            $context->bot->answerCallbackQuery(text: $e->customerMessage(), show_alert: true);

            return;
        } catch (Throwable $e) {
            report($e);
            $context->bot->answerCallbackQuery(text: 'خطا در ایجاد پرداخت. لطفاً بعداً دوباره تلاش کنید.', show_alert: true);

            return;
        }

        $invoiceShown = false;
        $sent = null;
        // An invoice the shop will want deleted must land on a message Telegram will still let the
        // bot delete when the time comes — see PaymentMessages::tooOldToDelete().
        $freshMessage = PaymentMessages::tooOldToDelete($context->tenant, $context->bot->callbackQuery()?->message?->date);
        $draw = fn (string $text, InlineKeyboardMarkup $kb, ?string $parseMode = null) => $freshMessage
            ? $context->bot->sendMessage(text: $text, reply_markup: $kb, parse_mode: $parseMode)
            : $context->bot->editMessageText(text: $text, reply_markup: $kb, parse_mode: $parseMode);
        if ($payment->fresh()->status === 'confirmed') {
            app(OrderService::class)->markPaid($order->fresh());
            // What this payment actually bought. The old `match` here had no branch for a wallet
            // top-up, so its `default` promised «سرویس شما فعال و لینک اشتراک ارسال می‌شود» for a
            // شارژ کیف پول — the same sentence the receipt path was corrected for, on the other
            // path, held back only by PaymentKeyboard happening to hide the instant rails on a
            // top-up. See Support\OrderPromise for why the list lives in one place now.
            $done = '✅ پرداخت انجام شد! '.OrderPromise::afterPayment($order->fresh() ?? $order);
            // Where they want to go next is their new service, so that is the blue one.
            $kb = new InlineKeyboardMarkup()
                ->addRow(self::afterPaymentButton($order))
                ->addRow(new InlineKeyboardButton('🏠 منوی اصلی', callback_data: 'menu:main'));
            $context->bot->editMessageText(text: Ui::screen('✅ پرداخت انجام شد', '', $done), reply_markup: $kb);
        } elseif ($rail === 'stars') {
            $this->sendStarsInvoice($context, $order, $payment, $invoice);
        } elseif ($rail === OfflineCrypto::RAIL && $invoice !== null) {
            // A wallet the shop owns, paid by hand: the exact amount and the address on copy buttons, and the proof
            // (hash and/or screenshot) asked for as the next message — re-armable from the invoice's own button.
            app(OfflineCryptoScreen::class)->armProof($user, $payment);
            $invoiceShown = true;
            $sent = $draw((string) $invoice->instructions, OfflineCryptoScreen::invoiceKeyboard($invoice, $payment), 'HTML');
            // So approval (or a rejection) can turn this invoice into «paid» / «not accepted» instead of leaving it asking for a hash.
            CardInvoiceMessage::remember($user, $payment, $freshMessage
                ? PaymentMessages::idOf($sent)
                : ($context->bot->callbackQuery()?->message?->message_id ?? PaymentMessages::idOf($sent)));
            // The seller's own guide (how to buy the coin, how to send it) rides with the invoice.
            app(OfflineCryptoScreen::class)->sendHelp($context);
        } elseif ($rail === 'abangateway' && $invoice !== null && $invoice->instructions !== null && $invoice->copyValue !== null) {
            // AbanGateway's own card-to-card invoice drawn in the bot (card, holder, the exact figure, minutes left), each
            // value on a copy button and the pay page one tap away. The payment is confirmed by the gateway, not by a receipt.
            $kb = new InlineKeyboardMarkup;
            CopyButton::addTo($kb, CopyButton::for((string) $invoice->copyLabel, (string) $invoice->copyValue));
            foreach ($invoice->copies as $label => $value) {
                CopyButton::addTo($kb, CopyButton::for((string) $label, (string) $value));
            }
            $kb->addRow(new InlineKeyboardButton('🔗 صفحهٔ پرداخت', url: (string) $invoice->payUrl, style: Ui::PRIMARY));
            $kb->addRow(new InlineKeyboardButton('✅ پرداخت کردم، بررسی کن', callback_data: "paychk:{$payment->id}"));
            $kb->addRow(new InlineKeyboardButton('🔙 انتخاب روش دیگر', callback_data: "orderback:{$order->id}"),
                new InlineKeyboardButton('❌ انصراف', callback_data: 'cancel'));
            $invoiceShown = true;
            $sent = $draw((string) $invoice->instructions, $kb, 'HTML');
        } elseif ($invoice?->payUrl) {
            // This screen exists solely to be tapped through to the bank, and the link looked exactly
            // like «بازگشت». It also said nothing about the amount, so the customer arrived at the
            // gateway without a figure to check it against.
            $kb = new InlineKeyboardMarkup()
                ->addRow(new InlineKeyboardButton('🔗 پرداخت آنلاین', url: $invoice->payUrl, style: Ui::PRIMARY));
            // A second way to the same checkout, when the gateway gave one.
            foreach ($invoice->links as $label => $url) {
                $kb->addRow(new InlineKeyboardButton((string) $label, url: (string) $url));
            }
            $kb->addRow(new InlineKeyboardButton('✅ پرداخت کردم، بررسی کن', callback_data: "paychk:{$payment->id}"));
            $kb->addRow(new InlineKeyboardButton('🔙 انتخاب روش دیگر', callback_data: "orderback:{$order->id}"),
                new InlineKeyboardButton('🏠 منوی اصلی', callback_data: 'menu:main'));
            $invoiceShown = true;
            $sent = $draw(
                Ui::screen(
                    '🏦 پرداخت آنلاین',
                    // What the bank will actually ask for — with «کارمزد درگاه» on its own line
                    // when the customer pays one, so the figure at the bank is never a surprise.
                    ...RailSurcharge::invoiceLines($payment->fresh() ?? $payment),
                    ...$invoice->notes,
                    ...[Ui::field('🏷', 'کد پیگیری', '<code>'.e((string) $order->tracking_number).'</code>'),
                        '',
                        $rail === 'tonpays'
                            ? '👇 با دکمه زیر وارد ربات تون‌پی در تلگرام شوید و پرداخت را همان‌جا تکمیل کنید. پس از پرداخت، به همین ربات برگردید؛ وضعیت سفارش خودکار به‌روز می‌شود.'
                            : '👇 با دکمه زیر به درگاه بانک بروید. پس از پرداخت، به‌صورت خودکار به ربات برمی‌گردید.'],
                ),
                $kb,
                'HTML',
            );
        } else {
            // Card-to-card: show instructions + receipt hint + a way out.
            // The card number goes on a copy button first — it is the value the customer must
            // transcribe exactly, and mistyping it is the most common way a card payment fails.
            $kb = new InlineKeyboardMarkup;
            CopyButton::addTo($kb, CopyButton::for($invoice->copyLabel ?? '📋 کپی', $invoice->copyValue));
            // An invoice may have more than one value that must be transcribed exactly — an exact
            // payable amount AND the card it goes to. Each gets its own button; a customer who has
            // to hand-type either of them is a customer whose payment lands unmatchable.
            foreach ($invoice->copies as $label => $value) {
                CopyButton::addTo($kb, CopyButton::for((string) $label, (string) $value));
            }
            $kb->addRow(new InlineKeyboardButton('❌ انصراف', callback_data: 'cancel'));
            $invoiceShown = true;
            $text = ($invoice->instructions ?? 'در انتظار پرداخت...')."\n\n".BotText::get($context->tenant, 'card_receipt_hint');
            if ($context->tenant->switch('card_protect', false)) {
                // «🛡 جلوگیری از اسکرین‌شات و فوروارد»: Telegram protects a message only when it is SENT
                // — an edit cannot add it — so the invoice goes out as a message of its own.
                $sent = $context->bot->sendMessage(text: $text, reply_markup: $kb, protect_content: true);
                $freshMessage = true;
            } else {
                $sent = $draw($text, $kb);
            }
            // So approval can turn this invoice into «paid» instead of leaving it asking for a receipt.
            CardInvoiceMessage::remember($user, $payment, $freshMessage
                ? PaymentMessages::idOf($sent)
                : ($context->bot->callbackQuery()?->message?->message_id ?? PaymentMessages::idOf($sent)));
        }

        // The invoice screen — card number, or a live pay link — is the message a shop may want
        // gone from the customer's chat later («🧹 حذف خودکار پیام‌های پرداخت»). Edited in place, so
        // its id is the tapped message's; the edit's own answer is the fallback. A fresh message is
        // its own id.
        if ($invoiceShown) {
            PaymentMessages::remember(
                $context->tenant,
                $context->bot->chatId() ?? $user->telegram_id,
                $freshMessage
                    ? PaymentMessages::idOf($sent)
                    : ($context->bot->callbackQuery()?->message?->message_id ?? PaymentMessages::idOf($sent)),
                $payment,
            );
        }

        $context->bot->answerCallbackQuery();
    }

    /**
     * True when this order is a plan bought on a server the customer picked, and no server on its
     * plan can build it any more — the exact question ProvisioningService::provision() asks, with
     * the same shop and buyer, so failover onto another sellable server of the plan still sells.
     *
     * Only the location-picked catalogue purchase: a top-up, an add-on to an existing service, a
     * gift (built when it is claimed), a pool-sold or human-fulfilled product are
     * all built some other way, or not from a location at all.
     */
    /**
     * A new-service invoice whose plan was deleted after it was drawn — and so one provisioning
     * cannot build. Mirrors ProvisioningService::provision: only a trial, a custom service or an
     * emergency config is built without a plan; wallet top-ups are not provisioned by plan at all.
     */
    public function planGone(Order $order): bool
    {
        $meta = $order->meta ?? [];
        if ($order->type !== 'new' || $order->plan_id !== null
            || ($meta['wallet_topup'] ?? false) || ($meta['trial'] ?? false)
            || ($meta['custom'] ?? false) || ($meta['emergency'] ?? false)) {
            return false;
        }

        // …and only an order that was drawn FOR a plan: every catalogue sale carries `location_id`
        // (OrderService::createNew), every product and virtual-service sale `manual`. An order with
        // neither never had a plan to lose, and is not this guard's to refuse.
        return array_key_exists('location_id', $meta) || ($meta['manual'] ?? false);
    }

    public function nothingToBuildOn(Order $order): bool
    {
        $meta = $order->meta ?? [];
        if ($order->type !== 'new' || (int) ($meta['location_id'] ?? 0) <= 0
            || ($meta['wallet_topup'] ?? false) || ($meta['trial'] ?? false)
            || ($meta['add_gb'] ?? false) || ($meta['add_days'] ?? false) || ($meta['add_users'] ?? false)) {
            return false;
        }

        $plan = $order->plan;
        if (! $plan || $plan->is_manual) {
            return false;
        }

        return app(LocationSelector::class)->candidates(
            $plan,
            Location::find((int) $meta['location_id']),
            $order->tenant,
            $order->botUser,
        )->isEmpty();
    }

    /**
     * Settle a pending order that costs nothing, the way the wallet rail settles a zero: under the
     * order's lock, then OrderService::markPaid (whose pending → paid CAS makes a double tap one
     * delivery). No payment row — nothing was paid, and a 0-amount Payment on a rail is exactly the
     * record the rails refuse to create. Open invoices on the order are retired so a card transfer
     * matched later cannot pay for it again; a receipt already filed waits for its review instead,
     * as it does for «✅ دریافت رایگان (معاف)».
     */
    private function completeFree(BotContext $context, Order $order): void
    {
        $claim = app(OrderService::class)->claimFree($order);

        if ($claim !== true) {
            $context->bot->answerCallbackQuery(
                text: is_string($claim) ? $claim : 'این سفارش قبلاً پرداخت شده یا در حال پردازش است.',
                show_alert: true,
            );

            return;
        }

        try {
            app(OrderService::class)->markPaid($order->fresh() ?? $order);
        } catch (Throwable $e) {
            report($e);
            $context->bot->answerCallbackQuery(text: 'خطا در ثبت سفارش. لطفاً بعداً دوباره تلاش کنید.', show_alert: true);

            return;
        }

        $kb = new InlineKeyboardMarkup()
            ->addRow(self::afterPaymentButton($order))
            ->addRow(new InlineKeyboardButton('🏠 منوی اصلی', callback_data: 'menu:main'));
        $context->bot->editMessageText(
            text: Ui::screen('✅ سفارش رایگان ثبت شد', '', '🎁 مبلغی برای پرداخت نماند. '.OrderPromise::afterPayment($order->fresh() ?? $order)),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Post the Telegram Stars invoice — a message with a Pay button, not a link to anywhere.
     *
     * It has to be a new message: an invoice cannot be edited into an existing one, and it carries
     * Telegram's own payment keyboard rather than ours. The screen the customer tapped from is left
     * saying what is happening and offering the way back, because the invoice appears underneath it
     * and «what was that» is otherwise a fair question.
     *
     * Nothing is confirmed here. Telegram will ask for approval in a pre_checkout_query and report
     * the payment in a successful_payment; see BotHandlers, which is where those two land.
     */
    private function sendStarsInvoice(BotContext $context, Order $order, Payment $payment, ?InvoiceData $invoice): void
    {
        $stars = (int) ($invoice->raw['stars'] ?? 0);
        $payload = (string) ($invoice->raw['payload'] ?? '');

        if ($stars < 1 || $payload === '') {
            $payment->update(['status' => 'failed']);
            $context->bot->answerCallbackQuery(text: 'پرداخت با استارز در حال حاضر در دسترس نیست.', show_alert: true);

            return;
        }

        $title = mb_substr(trim((string) ($order->plan?->name ?? 'خرید سرویس')), 0, 32);
        // Telegram shows this under the title on the payment sheet, so the seller's own sentence
        // about the plan earns its place here more than anywhere else.
        $about = $order->plan ? PlanLabel::description($order->plan, 120) : '';
        $description = mb_substr(trim($about !== '' ? $about : 'سفارش '.$order->tracking_number), 0, 255);

        try {
            $sentInvoice = $context->bot->sendInvoice(
                title: $title !== '' ? $title : 'خرید سرویس',
                description: $description !== '' ? $description : 'پرداخت سفارش',
                payload: $payload,
                // Empty provider token and XTR are exactly what marks an invoice as Stars; there is
                // no merchant account behind it, which is the point of the rail.
                provider_token: '',
                currency: Stars::CURRENCY,
                prices: [new LabeledPrice(label: mb_substr($title !== '' ? $title : 'سفارش', 0, 32), amount: $stars)],
                chat_id: (int) $context->user()->telegram_id,
            );
        } catch (Throwable $e) {
            report($e);
            $payment->update(['status' => 'failed']);
            $context->bot->answerCallbackQuery(text: 'ارسال فاکتور استارز ناموفق بود. روش دیگری را انتخاب کنید.', show_alert: true);

            return;
        }
        PaymentMessages::remember($context->tenant, (int) $context->user()->telegram_id, PaymentMessages::idOf($sentInvoice), $payment, 'stars');

        $context->bot->editMessageText(
            text: Ui::screen(
                '⭐ پرداخت با استارز تلگرام',
                Ui::field('🧾', 'مبلغ سفارش', Ui::toman((int) $order->amount)),
                Ui::field('⭐', 'معادل', '<b>'.Stars::label($stars).'</b>'),
                '',
                'فاکتور پرداخت در همین گفتگو ارسال شد؛ روی دکمهٔ «Pay» آن بزنید.',
                'پس از پرداخت، سرویس شما به‌صورت خودکار فعال می‌شود.',
            ),
            reply_markup: new InlineKeyboardMarkup()->addRow(
                new InlineKeyboardButton('🏠 منوی اصلی', callback_data: 'menu:main'),
            ),
            parse_mode: 'HTML',
        );
    }

    /** The «🔥 فقط N عدد» lines that used to crowd the buttons, under the screen's title instead. */
    private static function stockNotes(array $notes): string
    {
        $notes = array_values(array_filter($notes));

        return $notes === [] ? '' : "\n\n".implode("\n", $notes);
    }

    /**
     * The onboarding gate before buying — the rules and the required channels, public or private, on
     * one screen. Returns true if the user may proceed.
     */
    public function recheckMembership(BotContext $context, string $tap = 'menu:buy'): bool
    {
        return OnboardingGate::passes($context->bot, $context->tenant, $context->user(), OnboardingGate::BUY, ['tap' => $tap]);
    }

    /**
     * Where a paid order's buyer goes next: their services.
     */
    private static function afterPaymentButton(Order $order): InlineKeyboardButton
    {
        return new InlineKeyboardButton('📦 سرویس‌های من', callback_data: 'menu:services', style: Ui::PRIMARY);
    }

    /**
     * «ادامه پرداخت» — the invoice's payment methods again, from the `orderback:` button every
     * payment-failure and cancel path ends on. Priced at today's catalogue, not the frozen invoice.
     */
    public function resumePayment(BotContext $context, int $orderId): void
    {
        $user = $context->user();
        $order = Order::where('tenant_id', $context->tenant->id)->where('bot_user_id', $user->id)
            ->whereKey($orderId)->where('status', 'pending')->with('plan')->first();
        if (! $order) {
            $context->bot->answerCallbackQuery(text: 'این سفارش دیگر قابل پرداخت نیست.', show_alert: true);

            return;
        }

        $repriced = OrderPricing::followCatalogue($order);

        $context->bot->editMessageText(
            text: "🧾 ادامه پرداخت سفارش #{$order->id}\n━━━━━━━━━━━━━━\n"
                .'پلن: '.($order->plan?->name ?? 'سفارش خرید')."\n"
                .'مبلغ: '.number_format((int) $order->amount)." تومان\n"
                .($repriced ? "⚠️ قیمت این پلن تغییر کرده و مبلغ به‌روز شد.\n" : '')
                ."\nروش پرداخت را انتخاب کنید:",
            reply_markup: PaymentKeyboard::forOrder($context->tenant, $order->id, 'menu:buy'),
        );
        $context->bot->answerCallbackQuery();
    }

    /** The invoice of an order the mini app minted, sent into the chat so it can be paid in the bot. */
    public function sendInvoice(BotContext $context, Order $order, ?BotUser $buyer = null): void
    {
        $order->loadMissing('plan');
        $repriced = OrderPricing::followCatalogue($order);
        $amount = (int) $order->amount;
        $wallet = (int) ($buyer ?? $context->user())->wallet_balance;
        $short = max(0, $amount - $wallet);

        $context->bot->sendMessage(
            chat_id: $buyer?->telegram_id,
            text: "🧾 فاکتور #{$order->id}\n━━━━━━━━━━━━━━\n"
                .'محصول: '.MiniAppInvoice::title($order)."\n"
                .'مبلغ: '.number_format($amount)." تومان\n"
                .'موجودی کیف پول: '.number_format($wallet)." تومان\n"
                .($short > 0 ? 'کسری: '.number_format($short)." تومان\n" : '')
                .($repriced ? "⚠️ قیمت تغییر کرده و مبلغ به‌روز شد.\n" : '')
                ."\nروش پرداخت را انتخاب کنید:",
            reply_markup: PaymentKeyboard::forOrder($context->tenant, $order->id, 'menu:main'),
        );
    }
}
