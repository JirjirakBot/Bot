<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\PricingService;
use App\Support\BuyGate;
use App\Support\FixedTerms;
use App\Support\InboundMode;
use App\Support\InvoiceView;
use App\Support\NextPlanRenewal;
use App\Support\OfferCode;
use App\Support\OnboardingGate;
use App\Support\PanelBacked;
use App\Support\PaymentKeyboard;
use App\Support\PlanLabel;
use App\Support\RenewMode;
use App\Support\ServiceView;
use App\Support\Switches;
use App\Support\Ui;
use Illuminate\Support\Collection;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The screen where a customer decides to part with money.
 *
 * An invoice and the rails it can be paid on, reached from a fresh purchase, a renewal, or a top-up.
 * It gets the same care as every other screen — a title, a rule, an emoji per field so the eye finds
 * the amount — rather than the bare `label: value` list it used to be, because this is the one screen
 * where confusion costs a sale.
 *
 * ── The back button remembers where the invoice came from ───────────────────────────────────
 *
 * Wallet confirmation and discount entry are separate screens, so «back» from either has to return to
 * the invoice's real parent rather than the main menu. PaymentKeyboard stores that parent on the
 * order, which is why a customer who opens a discount box and changes their mind lands back on their
 * invoice instead of at the top of the shop.
 */
class InvoiceScreen extends BotScreen
{
    /**
     * «🔁 تمدید با پلن دیگر» — a customer renews on another plan of the SAME category (bought 10 GB,
     * renews with 20 GB). Off unless the seller turns it on: a renewal that changes the product is a
     * pricing decision, and a shop that has always sold «renew = the same plan again» keeps it.
     */
    public const OTHER_PLAN_SWITCH = 'renew_other_plan';

    /**
     * The renewal a customer taps on their own service.
     *
     * A renewal runs the PLAN the service was sold on — that is where the days, the volume and the
     * price come from. Most services have one. A whole class of them does not, and on a shop that
     * has just moved in, that class is most of the shop: everything «انتقال از ربات قبلی» imported
     * and every config a customer adopted with «افزودن سرویس قبلی» arrived with no plan behind it,
     * because neither the other bot's export nor a panel probe says which of THIS shop's plans the
     * thing was sold on. There was nothing to guess from and nothing was guessed.
     *
     * All of them answered «پلن این سرویس یافت نشد» and stopped there — a live, paid-for service the
     * customer could see, could not renew, and had no way forward from; the seller's own migration
     * turning every renewal in their shop into a support ticket. So a service with no plan is asked
     * WHICH plan to renew on, out of the plans this shop sells on that service's own server, and the
     * answer sticks to the service the first time a renewal actually completes.
     */
    public function renew(BotContext $context, int $accountId): void
    {
        $account = $this->renewable($context, $accountId);
        if (! $account) {
            return;
        }

        // The plan the service is on NOW — a move onto another server's plan is renewed at that
        // plan's price and volume, not the one it was first sold on (Account::currentPlan).
        $plan = $account->currentPlan();
        if (! $plan) {
            $this->askRenewPlan($context, $account);

            return;
        }

        // The location the service was SOLD on, which is what its price was built from — so a
        // renewal quotes off the same one, location surcharge included.
        $this->renewInvoice($context, $account, $plan, Location::find($account->order?->meta['location_id'] ?? 0));
    }

    /** Step 2 for a service that has no plan: renew it on the one the customer just picked. */
    public function renewOn(BotContext $context, int $accountId, int $planId): void
    {
        $account = $this->renewable($context, $accountId);
        if (! $account) {
            return;
        }

        // Re-resolved from the SAME query the buttons were built from, never a bare Plan::find():
        // callback data lives in a message on the customer's phone for as long as the chat does, so
        // a plan since switched off, hidden, or unhooked from this server must not still be sellable
        // through the button that is sitting there.
        // A service that has a plan renews on it — or, with «🔁 تمدید با پلن دیگر» on, on one of the
        // same-category plans offered beside it. Before this a crafted `svcrenewp` could renew any
        // service on any plan of its server: that list was built for plan-LESS services only.
        $current = $account->currentPlan();
        $plan = $current
            ? $this->renewChoicesFor($context->tenant, $context->user(), $account, $current)->firstWhere('id', $planId)
            : $this->renewPlans($context, $account)->firstWhere('id', $planId);
        // A seller's MikroTik profile renews as one whole profile — asked of the plan actually picked.
        if ($plan && FixedTerms::renewalRefusal($account, $plan) !== null) {
            $plan = null;
        }
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن برای این سرویس در دسترس نیست.', show_alert: true);

            return;
        }

        $this->renewInvoice($context, $account, $plan, $this->renewQuoteLocation($account, $plan, $current));
    }

    /**
     * Which location quotes a renewal: the service's own plan keeps the location its price was built
     * from, exactly as «تمدید» quotes it; any other plan is priced off its location on this server.
     */
    private function renewQuoteLocation(Account $account, Plan $plan, ?Plan $current): ?Location
    {
        return $current && $plan->id === $current->id
            ? Location::find($account->order?->meta['location_id'] ?? 0)
            : $this->renewLocation($account, $plan);
    }

    /** «🔁 تمدید با پلن دیگر»: the same-category plans this service may be renewed on, each priced. */
    public function renewOther(BotContext $context, int $accountId): void
    {
        $account = $this->renewable($context, $accountId);
        if (! $account) {
            return;
        }
        $current = $account->currentPlan();
        $choices = $current ? $this->renewChoicesFor($context->tenant, $context->user(), $account, $current) : collect();
        if ($choices->count() < 2) {
            $context->bot->answerCallbackQuery(text: 'پلن دیگری برای تمدید این سرویس در دسترس نیست.', show_alert: true);

            return;
        }

        $user = $context->user();
        $reseller = $user->activeReseller();
        $pricing = app(PricingService::class);
        $kb = new InlineKeyboardMarkup;
        foreach ($choices as $plan) {
            $amount = (int) $pricing->quote($plan, $this->renewQuoteLocation($account, $plan, $current), $reseller, $user)['amount'];
            $kb->addRow(new InlineKeyboardButton(
                ($plan->id === $current->id ? '✅ ' : '').PlanLabel::button($plan, $amount),
                callback_data: "svcrenewp:{$account->id}:{$plan->id}",
            ));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "svcrenew:{$account->id}"));

        $context->bot->editMessageText(
            text: '🔁 تمدید سرویس '.Ui::accountName($account).' با پلن دیگر'."\n"
                .Ui::RULE."\n"
                ."پلن فعلی: {$current->name} ✅\n"
                .'با هر پلنی تمدید کنید، از این به بعد همان پلن سرویس شما می‌شود:',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** On a renewal order drawn on a plan other than the service's own — asked again when it is paid. */
    public const OTHER_PLAN_MARK = 'renew_other_plan';

    /**
     * Why a renewal invoice drawn on another plan («🔁 تمدید با پلن دیگر») can no longer be paid.
     *
     * The choices are filtered when the invoice is made; the seller may edit the plan (its volume, its
     * category, its sale) or switch the option off before the customer pays. Paid as drawn, it took
     * the money for a renewal the service cannot become. Null for the service's own plan.
     */
    public function otherPlanRefusal(Tenant $tenant, BotUser $user, Account $account, ?Plan $plan): ?string
    {
        $current = $account->currentPlan();
        if (! $plan || ! $current || $current->id === $plan->id
            || $this->renewChoicesFor($tenant, $user, $account, $current)->contains('id', $plan->id)) {
            return null;
        }

        return 'پلنی که این تمدید با آن صادر شده، دیگر برای تمدید این سرویس در دسترس نیست.';
    }

    /** On a renewal order minted here: the plan the service was on when the invoice was made. */
    public const FROM_PLAN_MARK = 'renew_from_plan';

    /** …and the completed renewal or move it was on (0: none yet, the sale's plan). */
    public const FROM_ORDER_MARK = 'renew_from_order';

    /**
     * Why a renewal invoice can no longer be paid: the service changed plan after it was made.
     *
     * Two invoices can be open at once — the service's own plan, then «🔁 تمدید با پلن دیگر». Paid in
     * that order, the older one wrote its cap back while the service still read the newer plan: both
     * paid, the smaller cap kept. Only an invoice that recorded its starting point is asked — a Stars
     * subscription or an admin renewal is drawn on its own plan by design.
     *
     * Asked of the renewal or move APPLIED since, not of currentPlan(): a plan the seller deletes leaves
     * its renewal without a plan, and currentPlan() then reads the sale's plan again — refusing a valid
     * invoice, and letting an older one through.
     */
    public function planMovedRefusal(Account $account, Order $order): ?string
    {
        $meta = (array) $order->meta;
        if (! isset($meta[self::FROM_PLAN_MARK]) || ! array_key_exists(self::FROM_ORDER_MARK, $meta)) {
            return null;
        }
        $refusal = 'پلن این سرویس بعد از صادر شدن این فاکتور عوض شده است؛ برای تمدید، فاکتور تازه بگیرید.';
        $mine = $order->plan_id === null ? null : (int) $order->plan_id;
        $from = (int) $meta[self::FROM_PLAN_MARK];

        // 1. currentPlan() reads the newest applied order by id: one newer than this invoice, on
        //    another plan, would go on being read over the cap this one writes.
        $read = Order::acrossTenants()->whereIn('type', ['renew', 'migrate'])->where('status', 'active')
            ->where('meta->account_id', (int) $account->id)->whereNotNull('plan_id')->latest('id')->first();
        if ($mine !== null && $read && $read->id > $order->id && (int) $read->plan_id !== $mine) {
            return $refusal;
        }

        // 2. The plan the service is on now, by the order last applied — kept when its plan was deleted.
        $latest = $account->currentPlanOrder();
        if ((int) $latest?->id === (int) $meta[self::FROM_ORDER_MARK]) {
            return null; // nothing applied since
        }
        $now = $latest ? $latest->plan_id : $account->order?->plan_id;
        if ($now !== null) {
            // Still on the plan it started from, or this renewal keeps the plan it is on now.
            return (int) $now === $from || (int) $now === $mine ? null : $refusal;
        }

        // Its plan was deleted since — the starting plan only if that one is gone too.
        return Plan::query()->whereKey($from)->exists() ? $refusal : null;
    }

    /**
     * The plans a service that HAS a plan may be renewed on: its own, plus — with «🔁 تمدید با پلن
     * دیگر» on — the other plans of the same category that can become this very service.
     *
     * «Can become» is the whole filter. A renewal extends the account that is already there, so an
     * alternative must be sold on the same server (renewPlansFor), must be the same kind of product,
     * and must renew the same way: a capped plan's renewal writes the new cap, but an unlimited plan
     * writes none — so 10 GB → «نامحدود» would take the money and leave the 10 GB cap, and the other
     * way round would sell 20 GB and leave the service unlimited. The same holds for «بدون انقضا»
     * against a dated plan, and for a hand-delivered (manual) plan against a panel-built one.
     *
     * @return Collection<int, Plan> the current plan first, then the alternatives in catalogue order
     */
    public function renewChoicesFor(Tenant $tenant, BotUser $user, Account $account, Plan $current): Collection
    {
        $own = collect([$current]);
        if (! Switches::enabled($tenant, self::OTHER_PLAN_SWITCH)
            || $current->category_id === null) {
            return $own;
        }

        // A renewal writes only what the panel's renewal mode writes: never the user limit, no cap on
        // «فقط زمان», no date on «فقط حجم». A plan that differs in something the renewal will not
        // apply would be charged at its own price and leave the service as it was.
        $mode = RenewMode::forAccount($account);
        $users = fn (Plan $plan): int => max(0, (int) $plan->ip_limit);

        $alternatives = $this->renewPlansFor($tenant, $user, $account)
            ->filter(fn (Plan $plan): bool => $plan->id !== $current->id
                && $users($plan) === $users($current)
                && (RenewMode::resetsVolume($mode) || RenewMode::addsVolume($mode)
                    || (float) $plan->data_limit_gb === (float) $current->data_limit_gb)
                && (RenewMode::movesExpiry($mode) || $plan->durationHours() === $current->durationHours())
                && (int) $plan->category_id === (int) $current->category_id
                && (string) $plan->kind === (string) $current->kind
                && (bool) $plan->is_manual === (bool) $current->is_manual
                && $plan->hasExpiry() === $current->hasExpiry()
                && ((float) $plan->data_limit_gb > 0) === ((float) $current->data_limit_gb > 0)
                && FixedTerms::renewalRefusal($account, $plan) === null
                && self::sameLocations($account, $current, $plan));

        return $own->concat($alternatives)->values();
    }

    /**
     * Would this service be where `$plan` is sold? A renewal does not move a paid service, so a plan
     * sold on other locations of the same server would be charged and never delivered.
     */
    private static function sameLocations(Account $account, Plan $current, Plan $plan): bool
    {
        $mode = InboundMode::of($account->panel);
        if ($mode === InboundMode::ONE) {
            $on = fn (Plan $p): bool => $p->locations()->where('locations.id', (int) $account->location_id)->exists();

            return ! $account->location_id || ! $on($current) || $on($plan);
        }
        if ($mode !== InboundMode::PLAN) {
            return true; // the server decides, not the plan
        }
        $refs = fn (Plan $p): array => InboundMode::refsFor($mode, (int) $account->panel_id, $p);

        return array_diff($refs($current), $refs($plan)) === [] && array_diff($refs($plan), $refs($current)) === [];
    }

    /**
     * Which plan should this plan-less service be renewed on — the shop's own plans on its server.
     *
     * Restricted to that one panel on purpose: a renewal extends the account that is already there,
     * so a plan sold only on another server would take the money and describe a service this one
     * cannot become. The price on each row is the price the renewal will actually be invoiced at,
     * not the plan's list price, because the whole screen exists to be tapped once.
     */
    private function askRenewPlan(BotContext $context, Account $account): void
    {
        $plans = $this->renewPlans($context, $account);

        if ($plans->isEmpty()) {
            $context->bot->answerCallbackQuery(
                text: 'برای این سرویس فعلاً پلن قابل تمدیدی روی همین سرور تعریف نشده است. لطفاً با پشتیبانی در تماس باشید.',
                show_alert: true,
            );

            return;
        }

        $user = $context->user();
        $reseller = $user->activeReseller();
        $pricing = app(PricingService::class);

        $kb = new InlineKeyboardMarkup;
        foreach ($plans as $plan) {
            $amount = (int) $pricing->quote($plan, $this->renewLocation($account, $plan), $reseller, $user)['amount'];
            $kb->addRow(new InlineKeyboardButton(
                PlanLabel::button($plan, $amount),
                callback_data: "svcrenewp:{$account->id}:{$plan->id}",
            ));
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "svc:{$account->id}"));

        $context->bot->editMessageText(
            text: '🔄 تمدید سرویس '.Ui::accountName($account)."\n"
                .Ui::RULE."\n"
                ."این سرویس پیش از این و بیرون از ربات ساخته شده، پس پلنی به آن وصل نیست.\n"
                .'یک بار انتخاب کنید با کدام پلن تمدید شود — از تمدید بعدی به بعد همین پلن به‌کار می‌رود:',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The plans this shop currently sells on one service's server.
     *
     * @return Collection<int, Plan>
     */
    private function renewPlans(BotContext $context, Account $account): Collection
    {
        return $this->renewPlansFor($context->tenant, $context->user(), $account);
    }

    /**
     * renewPlans() without a Telegram update — the mini app's «which plan» list for a plan-less
     * service asks the very query the bot's buttons were built from.
     *
     * @return Collection<int, Plan>
     */
    public function renewPlansFor(Tenant $tenant, BotUser $user, Account $account): Collection
    {
        [, $visibilities] = app(BuyScreen::class)->scopeFor($tenant, $user);

        return OfferCode::source($tenant)->plans()
            ->where('is_active', true)
            ->whereIn('visibility', $visibilities)
            // A metered plan has no renewal to sell: its cap is the wallet, and its time is bought
            // with «زمان اضافه». Offering one here would invoice a fixed price for neither.
            ->where('billing', '!=', 'metered')
            ->whereHas('locations', fn ($l) => $l->where('sale_enabled', true)->where('panel_id', $account->panel_id))
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    /**
     * Which location prices a renewal on a plan the customer picked.
     *
     * The service's own inbound when the chosen plan is sold there, so the surcharge the customer
     * has been paying carries over; otherwise the plan's own location on that server. Never a
     * location the plan is not sold on — a migrated service names an inbound the newly-chosen plan
     * may have nothing to do with, and quoting off that one would bill another product's surcharge.
     */
    public function renewLocation(Account $account, Plan $plan): ?Location
    {
        $known = (int) ($account->order?->meta['location_id'] ?? 0) ?: (int) ($account->location_id ?? 0);

        $mine = $known > 0
            ? $plan->locations()->where('locations.id', $known)->where('locations.panel_id', $account->panel_id)->first()
            : null;

        return $mine ?: $plan->locations()
            ->where('sale_enabled', true)->where('panel_id', $account->panel_id)
            ->orderBy('locations.sort_order')->orderBy('locations.id')->first();
    }

    /**
     * Why the service's server takes no renewal, or null: switched off, «🔄 امکان تمدید» off, or the
     * panel refusing writes (Panel::renewable()). A service with no panel has nothing to ask here.
     *
     * Its own method because the bot's pay step asks it too. An invoice drawn before the seller closed
     * the server is still payable from the chat, and that step asked the plan's questions only, so
     * an old renewal invoice on a switched-off server was charged and written to the panel.
     */
    public static function panelRenewRefusal(Account $account): ?string
    {
        return $account->panel && ! $account->panel->renewable()
            ? 'تمدید روی این سرور در دسترس نیست. برای ادامهٔ سرویس، یک سرویس جدید تهیه کنید یا با پشتیبانی در تماس باشید.'
            : null;
    }

    /**
     * Why this service may not be renewed right now, or null — the guards that need no Telegram.
     *
     * The second half of renewable(), carried out of it so the mini app's renewal invoice asks the
     * same questions in the same order and answers with the same sentences: a server that cannot extend, a pool-sold or vanished service, a renewal
     * already reserved or waiting to be applied, and the shop's «آستانه تمدید» window. The
     * rules, the phone and the shop's switch stay with the caller — they speak to a person in a chat.
     *
     * `$plan` is the plan an invoice was drawn on, when it is not the service's own.
     */
    public function renewRefusal(Tenant $tenant, Account $account, ?Plan $plan = null): ?string
    {
        // A server whose licence is counted in USERS cannot extend one: the seller's upstream has
        // locked it, so a renewal takes the money and then fails on the panel — «قفل کرده طرف که
        // ازش خریدم، نه یوزر پاک میتونم کنم نه تمدید». Refused here rather than at the panel,
        // which is after the customer has paid. See Panel::allowsRenew().
        if (($closed = self::panelRenewRefusal($account)) !== null) {
            return $closed;
        }
        // A seller's own MikroTik profile renews as one whole profile: a plan of another length is refused.
        // Asked of the plan the renewal will apply — an invoice passes its own.
        if (($mismatch = FixedTerms::renewalRefusal($account, $plan)) !== null) {
            return $mismatch;
        }

        // A pool-sold (manual) config lives on no panel, so there is nothing to extend — renewing
        // it would take the money and then fail in the queue. Say so instead of selling it.
        if (! PanelBacked::check($account)) {
            return PanelBacked::NOTICE;
        }

        // A service the panel has lost is not a service that ran out, and renewing it extends
        // nothing — the panel-side write has no account to land on and the order fails in the queue
        // AFTER the money was taken. Only ever true on the sync's own evidence — three consecutive
        // passes that could not find it — so a panel having one bad minute never blocks a renewal.
        if ($account->hasVanished()) {
            return 'این سرویس روی سرور پیدا نمی‌شود، پس تمدید مشکلی را حل نمی‌کند. با پشتیبانی در تماس باشید تا آن را بازسازی یا منتقل کنند.';
        }

        // A renewal already queued as the user's next plan: a second one would charge for a period the
        // customer is still waiting to start. «🗓 تمدید رزروی» — see NextPlanRenewal.
        if (NextPlanRenewal::reserved($account) !== null) {
            return NextPlanRenewal::REFUSAL;
        }

        // A renewal already paid and not yet applied: a second one charges again for the same period.
        if ($pending = $account->pendingRenewal()) {
            return "تمدید قبلی این سرویس (کد {$pending->tracking_number}) هنوز اعمال نشده و تا آن موقع تمدید دوباره ممکن نیست. اگر ناموفق مانده، «🔄 تلاش مجدد» زیر پیام خطا را بزنید یا با پشتیبانی تماس بگیرید.";
        }

        // Renewal window (آستانه مجاز تمدید): if configured, block renewing too early.
        $window = (int) (OfferCode::source($tenant)->branding['renew_threshold_days'] ?? 0);
        if ($window > 0 && $account->expires_at && $account->expires_at->isFuture()
            && now()->diffInDays($account->expires_at, false) > $window) {
            return "تمدید فقط از {$window} روز مانده به انقضا امکان‌پذیر است.";
        }

        return null;
    }

    /**
     * The service a renewal may be sold for, or null having already told the customer why not.
     *
     * Every guard the sale has to pass, in one place. Both renewal entry points — «تمدید» and the
     * plan chooser behind it — are reached from callback data that outlives the screen that drew it,
     * so the second asks the same questions itself instead of trusting that the first was just here.
     */
    private function renewable(BotContext $context, int $accountId): ?Account
    {
        if (! $context->tenant->switch('renew', true)) {
            $context->bot->answerCallbackQuery(text: 'تمدید سرویس در حال حاضر غیرفعال است.', show_alert: true);

            return null;
        }

        $account = $this->account($context, $accountId);
        if (! $account) {
            return null;
        }

        // A renewal is a purchase: the shop's rules are accepted before it, as they are in the mini
        // app's renew and at every step of a new sale (OnboardingGate::rulesAccepted).
        if (! OnboardingGate::rulesAccepted($context->bot, $context->tenant, $context->user(), ['tap' => "svcrenew:{$account->id}"])) {
            return null;
        }

        // «📱 احراز شماره» → تمدید: asked here, on the action, so an old «تمدید» button cannot skip it.
        if (! BuyGate::sharedPhone($context->bot, $context->tenant, $context->user(), 'renew')) {
            return null;
        }

        if ($refusal = $this->renewRefusal($context->tenant, $account)) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return null;
        }

        return $account;
    }

    /** The renewal invoice itself: quote the plan, mint the pending order, show the rails. */
    private function renewInvoice(BotContext $context, Account $account, Plan $plan, ?Location $location): void
    {
        $order = $this->mintRenewal($context->tenant, $context->user(), $account, $plan, $location);
        $price = (int) $order->amount;

        // What is left before renewing, so the customer sees what they keep and what they pay for.
        $text = '🔄 تمدید سرویس '.Ui::accountName($account)."\n".ServiceView::remainingLine($account)."\nپلن: {$plan->name}\nمبلغ: ".number_format($price)." تومان\n\nروش پرداخت را انتخاب کنید:";
        $keyboard = PaymentKeyboard::forOrder($context->tenant, $order->id, 'menu:services');
        // «🔁 تمدید با پلن دیگر» under a service that has a plan and somewhere else to go.
        $current = $account->currentPlan();
        if ($current && $this->renewChoicesFor($context->tenant, $context->user(), $account, $current)->count() > 1) {
            $keyboard->addRow(new InlineKeyboardButton('🔁 تمدید با پلن دیگر', callback_data: "svcrenewalt:{$account->id}"));
        }
        $context->bot->editMessageText(text: $text, reply_markup: $keyboard);
        $context->bot->answerCallbackQuery();
    }

    /**
     * The pending renewal order for one service on one plan, quoted for this buyer.
     *
     * The bot's own way of minting it: the quote (buyer's group, reseller rate, location surcharge)
     * and the quote itself on the order so the invoice can show it.
     * The mini app's renewal invoice calls this too, so the two cannot disagree about what a renewal costs.
     */
    public function mintRenewal(Tenant $tenant, BotUser $user, Account $account, Plan $plan, ?Location $location): Order
    {
        $quote = app(PricingService::class)->quote($plan, $location, $user->activeReseller(), $user);
        $current = $account->currentPlan();

        return Order::create([
            'tenant_id' => $tenant->id,
            'bot_user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => 'renew',
            'status' => 'pending',
            'amount' => $quote['amount'],
            'currency' => $tenant->currency ?? 'IRT',
            'meta' => ['account_id' => $account->id, 'location_id' => $location?->id]
                + ($current && $current->id !== $plan->id ? [self::OTHER_PLAN_MARK => true] : [])
                + ($current ? [self::FROM_PLAN_MARK => $current->id, self::FROM_ORDER_MARK => (int) $account->currentPlanOrder()?->id] : [])
                + ($quote['source'] ? ['quote' => $quote] : []),
        ]);
    }

    /** Re-render a pending order's invoice + payment rails in place (after a gift/family change). */
    public function show(BotContext $context, Order $order): void
    {
        $back = (string) ($order->meta['payment_back'] ?? 'menu:buy');
        $context->bot->editMessageText(
            text: InvoiceView::text($order),
            reply_markup: PaymentKeyboard::forOrder($context->tenant, $order->id, $back),
            parse_mode: 'HTML',   // the invoice emphasises the amount
        );
        $context->bot->answerCallbackQuery();
    }

    public function keyboard(BotContext $context, int $orderId, string $back): InlineKeyboardMarkup
    {
        return PaymentKeyboard::forOrder($context->tenant, $orderId, $back);
    }
}
