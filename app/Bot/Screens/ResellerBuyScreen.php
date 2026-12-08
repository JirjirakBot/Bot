<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Reseller;
use App\Services\PricingService;
use App\Services\ResellerPurchaseService;
use App\Support\CategoryLabel;
use App\Support\Exemptions;
use App\Support\Pager;
use App\Support\PlanLabel;
use App\Support\ResellerCredit;
use App\Support\ResellerProgram;
use App\Support\Ui;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * A reseller buying from their parent at reseller prices.
 *
 * Deliberately not the customer buy screen with a discount applied. A reseller is purchasing STOCK:
 * they pay from their credit line rather than a payment rail, the price is their tier's, and the
 * result is a config they will hand to their own customer. Sharing the customer flow would mean every
 * gate on it — channel membership, phone number, first-purchase discounts — applying to a wholesale
 * transaction where none of them make sense.
 */
class ResellerBuyScreen extends BotScreen
{
    /** The exempt reseller's open choice screen — «{plan}:{location}» — see claimChoice(). */
    private const CHOICE = 'rbuy_choice';

    /**
     * The location list last drawn — the plan's id — which a charging location tap spends. See
     * claimChoice(): the ordinary reseller is charged on that tap, with no screen in between.
     */
    private const PICK = 'rbuy_pick';

    /** Plans per page of a category — one button each, so this stays well under Telegram's 100. */
    public const PLANS_PER_PAGE = 20;

    /**
     * A category's plans, PAGED: one button a plan, and a shop with a hundred products in one
     * category passed Telegram's hundred-button cap — the whole screen was refused, so the reseller
     * with the biggest catalogue could buy nothing from it.
     */
    public function plans(BotContext $context, int $catId, int $page = 0): void
    {
        if (! $this->requireAdmin($context)) {
            return;
        }
        $reseller = app(ResellerSelfScreen::class)->ownerOf($context);
        $category = $this->source($context)->categories()->whereKey($catId)->first();
        if (! $reseller || ! $category) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        // Resellers see public + reseller-only products, at their (discounted) cost.
        $all = $this->stockable($category->plans());
        $total = (clone $all)->count();
        if ($total === 0) {
            $context->bot->answerCallbackQuery(text: 'پلنی موجود نیست.', show_alert: true);

            return;
        }
        $page = Pager::clamp($page, $total, self::PLANS_PER_PAGE);
        $plans = (clone $all)->orderBy('sort_order')->orderBy('id')
            ->offset(Pager::offset($page, self::PLANS_PER_PAGE))->limit(self::PLANS_PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($plans as $p) {
            $cost = app(PricingService::class)->planPrice($p, null, $reseller);
            $kb->addRow(InlineKeyboardButton::make(PlanLabel::button($p, (int) $cost, wholesale: true), callback_data: "rbuyplan:{$p->id}", style: PlanLabel::style($p)));
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "rbuycatpg:{$category->id}:{$pg}", self::PLANS_PER_PAGE);
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rbuy'));
        $label = $total > self::PLANS_PER_PAGE ? "\n📄 ".Pager::label($total, $page, self::PLANS_PER_PAGE) : '';
        $context->bot->editMessageText(text: "🛒 پلن‌های «{$category->name}» (قیمت = هزینه شما):".$label, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function locations(BotContext $context, int $planId): void
    {
        if (! $this->requireAdmin($context)) {
            return;
        }
        $reseller = app(ResellerSelfScreen::class)->ownerOf($context);
        $plan = $this->source($context)->plans()->whereKey($planId)->with('locations.panel')->first();
        if (! $reseller || ! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $locations = $this->sellableLocations($reseller, $plan);
        if ($locations->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'لوکیشنی موجود نیست.', show_alert: true);

            return;
        }
        // Same duplicate-name problem as the customer buy flow, same fix — see Ui::locationLabels.
        $labels = Ui::locationLabels($locations);

        // The list a charging tap answers — see claimChoice(). Drawn again, it is open again.
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], [self::PICK => (string) $plan->id])]);

        $kb = InlineKeyboardMarkup::make();
        foreach ($locations as $l) {
            $kb->addRow(InlineKeyboardButton::make($labels[$l->id], callback_data: "rbuyloc:{$plan->id}:{$l->id}"));
        }
        // Back to the page this plan is on, not the category's first.
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "rbuycatpg:{$plan->category_id}:{$this->pageOf($plan)}"));
        $context->bot->editMessageText(text: '🧩 لوکیشن را انتخاب کنید:', reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function index(BotContext $context): void
    {
        // Re-verify the CALLER is an admin — callback_data is untrusted, and every other
        // privileged handler self-guards. Without this, a demoted co-admin (whose old panel
        // buttons still sit in their chat) could tap through and drain the reseller's credit.
        if (! $this->requireAdmin($context)) {
            return;
        }
        $reseller = app(ResellerSelfScreen::class)->ownerOf($context);
        if (! $reseller?->isTrading()) {
            $context->bot->answerCallbackQuery(text: 'نمایندگی شما فعال نیست.', show_alert: true);

            return;
        }
        $cats = $this->source($context)->categories()->where('is_visible', true)->orderBy('sort_order')->get();
        if ($cats->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'دسته‌بندی موجود نیست.', show_alert: true);

            return;
        }
        $kb = InlineKeyboardMarkup::make();
        foreach ($cats as $c) {
            $kb->addRow(InlineKeyboardButton::make(trim(($c->icon ?? '').' '.$c->name), callback_data: "rbuycat:{$c->id}", style: CategoryLabel::style($c)));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rgrp:sales'));
        $context->bot->editMessageText(text: "🛒 خرید سرویس از اعتبار\n💳 اعتبار: ".number_format($reseller->credit)." تومان\n\nدسته را انتخاب کنید:", reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * A location tapped. An ordinary reseller buys on the spot, as always; one the parent shop has
     * exempted from paying («معافیت از پرداخت خرید») is asked first — from credit, or free — because
     * an exemption is an option, never a replacement for paying.
     */
    public function buy(BotContext $context, int $planId, int $locId): void
    {
        if (! ($picked = $this->picked($context, $planId, $locId))) {
            return;
        }
        [$reseller, $plan, $location] = $picked;

        if (Exemptions::allows($context->tenant, $context->user(), Exemptions::PURCHASE) === null) {
            $this->charge($context, $reseller, $plan, $location, self::PICK, (string) $plan->id);

            return;
        }

        // The choice this screen offers, remembered: one choice buys one service, whichever of the
        // two buttons answers it. See claimChoice().
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], [self::CHOICE => "{$plan->id}:{$location->id}"])]);

        $cost = app(ResellerPurchaseService::class)->priceFor($reseller, $plan, $location);
        $context->bot->editMessageText(
            text: Ui::screen('🛒 '.Ui::label((string) $plan->name, 40),
                Ui::field('💰', 'هزینه شما', Ui::toman($cost)),
                Ui::field('💳', 'اعتبار', Ui::toman((int) $reseller->credit)),
                '',
                '🆓 فروشندهٔ اصلی شما را از پرداخت خرید معاف کرده است؛ می‌توانید رایگان دریافت کنید یا از اعتبار بپردازید.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ دریافت رایگان (معاف)', callback_data: "rbuyfree:{$plan->id}:{$location->id}", style: Ui::CONFIRM))
                ->addRow(InlineKeyboardButton::make('🤝 پرداخت از اعتبار نمایندگی', callback_data: "rbuypay:{$plan->id}:{$location->id}"))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "rbuyplan:{$plan->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    /** «🤝 پرداخت از اعتبار» on the exempt reseller's choice screen. */
    public function payFromCredit(BotContext $context, int $planId, int $locId): void
    {
        if (! ($picked = $this->picked($context, $planId, $locId))) {
            return;
        }
        [$reseller, $plan, $location] = $picked;
        $this->charge($context, $reseller, $plan, $location, self::CHOICE, "{$plan->id}:{$location->id}");
    }

    /**
     * «✅ دریافت رایگان (معاف)» — the exemption asked again on the tap, not taken from the screen.
     */
    public function takeFree(BotContext $context, int $planId, int $locId): void
    {
        if (! ($picked = $this->picked($context, $planId, $locId))) {
            return;
        }
        [$reseller, $plan, $location] = $picked;

        if (Exemptions::allows($context->tenant, $context->user(), Exemptions::PURCHASE) === null) {
            $context->bot->answerCallbackQuery(text: 'معافیت شما برای خرید فعال نیست؛ از اعتبار نمایندگی بپردازید.', show_alert: true);

            return;
        }
        if (! $this->claimChoice($context, self::CHOICE, "{$plan->id}:{$location->id}")) {
            return;
        }

        try {
            $order = app(ResellerPurchaseService::class)->buyExempt($reseller, $context->tenant, $context->user(), $plan, $location);
        } catch (Throwable $e) {
            report($e);
            $context->bot->answerCallbackQuery(text: 'ثبت سفارش ممکن نشد؛ لطفاً دوباره تلاش کنید.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('✅ دریافت رایگان ثبت شد',
                Ui::field('🆓', 'قیمت', Ui::toman((int) ($order->meta['exempt']['list_price'] ?? 0)).' — از اعتبار شما چیزی کم نشد'),
                Ui::field('🏷', 'کد پیگیری', (string) $order->tracking_number),
                '',
                'کانفیگ به‌زودی همین‌جا ارسال می‌شود.',
            ),
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rgrp:sales')),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The reseller, plan and location a buy tap names — each re-read, since callback data is not trusted.
     *
     * @return array{0:Reseller,1:Plan,2:Location}|null
     */
    private function picked(BotContext $context, int $planId, int $locId): ?array
    {
        // Re-verify the caller is an admin before spending the reseller's credit (see rbuyCategories).
        if (! $this->requireAdmin($context)) {
            return null;
        }
        $reseller = app(ResellerSelfScreen::class)->ownerOf($context);
        if (! $reseller?->isTrading()) {
            $context->bot->answerCallbackQuery(text: 'نمایندگی شما فعال نیست.', show_alert: true);

            return null;
        }
        // The same filters the lists applied, asked again: the ids arrive in callback data, and a
        // crafted «rbuyfree» must not reach a plan the shop switched off or hid, or a server that is
        // disabled, full, hidden from this reseller or not one of the plan's own — least of all
        // when nothing is charged for it.
        $plan = $this->stockable($this->source($context)->plans())->whereKey($planId)->with('locations.panel')->first();
        $location = $plan ? $this->sellableLocations($reseller, $plan)->firstWhere('id', $locId) : null;
        if (! $plan || ! $location) {
            $context->bot->answerCallbackQuery(text: 'انتخاب نامعتبر.', show_alert: true);

            return null;
        }

        return [$reseller, $plan, $location];
    }

    /**
     * The products a reseller may buy as stock: active, VPN (not a digital product), public or
     * reseller-only — for the category list and for the tap alike.
     */
    private function stockable(HasMany|Builder $plans): HasMany|Builder
    {
        return $plans->where('is_active', true)->where('is_manual', false)
            ->whereIn('visibility', ['public', 'reseller_only']);
    }

    /** @return Collection<int, Location> the plan's servers this reseller may be sold stock on */
    private function sellableLocations(Reseller $reseller, Plan $plan): Collection
    {
        $hidden = ResellerProgram::effectiveHiddenPanels($reseller);

        return $plan->locations->where('sale_enabled', true)
            ->filter(fn ($l) => in_array($l->panel?->audience ?? 'all', ['all', 'reseller'], true)
                && ($l->panel?->status ?? '') === 'active'
                && (bool) $l->panel?->sellsInShop()
                && (bool) $l->panel?->hasSaleCapacity()
                && ! in_array($l->panel_id, $hidden, true))
            ->values();
    }

    /** The page of its category's plan list $plan is drawn on. */
    private function pageOf(Plan $plan): int
    {
        $before = $this->stockable(Plan::query()->where('category_id', $plan->category_id))
            ->where(fn ($q) => $q->where('sort_order', '<', $plan->sort_order)
                ->orWhere(fn ($q) => $q->where('sort_order', $plan->sort_order)->where('id', '<', $plan->id)))
            ->count();

        return intdiv($before, self::PLANS_PER_PAGE);
    }

    /**
     * Spend one purchase of the screen a buy tap came from — false (and the tap answered) when it
     * was already spent.
     *
     * A buy tap names a plan and a server, and nothing else: the same two ids on a doubled tap, or
     * on the older copy of the screen still above in the chat, bought a second service — charged
     * again from credit on the ordinary reseller's location list (`rbuyloc`), or free again on the
     * exempt reseller's «✅ دریافت رایگان». So each screen that can end in a purchase leaves what it
     * offered on the admin's row — the location list its plan (`meta.rbuy_pick`), the exempt choice
     * screen its plan and server (`meta.rbuy_choice`) — and the purchase takes it under the row lock:
     * the second tap of one screen finds nothing to take. Taken only at the moment of buying: a
     * refusal before that (too little credit, the exemption since removed) leaves the screen usable.
     */
    private function claimChoice(BotContext $context, string $key, string $want): bool
    {
        $claimed = DB::transaction(function () use ($context, $key, $want): ?array {
            $locked = BotUser::whereKey($context->user()->id)->lockForUpdate()->first();
            if (! $locked || (string) ($locked->meta[$key] ?? '') !== $want) {
                return null;
            }
            $meta = $locked->meta;
            unset($meta[$key]);
            $locked->update(['meta' => $meta]);

            return $meta;
        });

        if ($claimed === null) {
            $context->bot->answerCallbackQuery(
                text: 'این انتخاب قبلاً ثبت شده یا صفحه قدیمی است؛ برای خرید دوباره، پلن و لوکیشن را از نو انتخاب کنید.',
                show_alert: true,
            );

            return false;
        }

        // The update's own copy of the row, too — a later write of it this update must not put the
        // spent choice back.
        $context->user()->forceFill(['meta' => $claimed])->syncOriginalAttribute('meta');

        return true;
    }

    /** Charge the credit line for one service — once per screen: see claimChoice() for $key / $want. */
    private function charge(BotContext $context, Reseller $reseller, Plan $plan, Location $location, string $key, string $want): void
    {
        $purchases = app(ResellerPurchaseService::class);
        $cost = $purchases->priceFor($reseller, $plan, $location);
        if ($purchases->spendable($reseller) < $cost) {
            // Not only an alert: the way to fix it, one tap away — the reseller's own panel in the
            // shop's bot, where «💳 شارژ اعتبار» pays for more credit (ResellerSelfScreen::creditMenu).
            // The list stays where it is — refused, not spent — so the alert first, and the way out as
            // a message of its own beside it.
            $context->bot->answerCallbackQuery(text: 'اعتبار کافی نیست. قابل استفاده: '.number_format($purchases->spendable($reseller)).' ت', show_alert: true);
            $url = ResellerCredit::topUpUrl($context->tenant);
            // An advanced reseller at their ceiling can also pay for exactly this purchase through the
            // shop's gateway: the link opens the shop's invoice for this plan and server.
            $direct = ResellerCredit::directPayUrl($context->tenant, $plan, $location, $reseller);
            if ($url || $direct) {
                $kb = InlineKeyboardMarkup::make();
                if ($direct) {
                    $kb->addRow(InlineKeyboardButton::make('💳 پرداخت مستقیم با درگاه', url: $direct, style: Ui::PRIMARY));
                }
                if ($url) {
                    $kb->addRow(InlineKeyboardButton::make('💳 شارژ اعتبار', url: $url, style: $direct ? null : Ui::PRIMARY));
                }
                $context->bot->sendMessage(
                    text: Ui::screen(
                        '💳 اعتبار کافی نیست',
                        Ui::field('🧾', 'هزینهٔ این سرویس', number_format($cost).' تومان'),
                        Ui::field('💰', 'قابل استفاده', number_format($purchases->spendable($reseller)).' تومان'),
                        '',
                        $direct
                            ? 'همین سرویس را می‌توانید مستقیم با درگاه بپردازید، یا اعتبارتان را شارژ کنید؛ ربات فروشگاه اصلی باز می‌شود.'
                            : 'برای شارژ اعتبار دکمهٔ زیر را بزنید؛ ربات فروشگاه اصلی باز می‌شود.',
                    ),
                    reply_markup: $kb,
                );
            }

            return;
        }
        if (! $this->claimChoice($context, $key, $want)) {
            return;
        }

        // The debit + order + ledger entry + provisioning all live in ResellerPurchaseService, so
        // this tap and the reseller API take exactly the same path through the credit line — there
        // is no second implementation of "spend a reseller's credit" to drift out of step.
        $admin = $context->user();
        try {
            $purchases->buy($reseller, $context->tenant, $admin, $plan, $location);
        } catch (Throwable $e) {
            // The service re-checks the floor inside its lock, so a race that slipped past the
            // check above lands here rather than overspending. Anything else is a fault, not a
            // shortfall, and is not reported to the reseller as one.
            $why = $e instanceof RuntimeException ? $e->getMessage() : null;
            if (! in_array($why, ['insufficient_credit', 'reseller_inactive'], true)) {
                report($e);
            }
            $context->bot->answerCallbackQuery(
                text: match ($why) {
                    'insufficient_credit' => 'اعتبار کافی نیست.',
                    'reseller_inactive' => 'نمایندگی شما فعال نیست.',
                    default => 'ثبت سفارش ممکن نشد؛ لطفاً دوباره تلاش کنید.',
                },
                show_alert: true,
            );

            return;
        }

        $context->bot->editMessageText(
            text: '✅ سفارش ثبت شد و '.number_format($cost)." تومان از اعتبار شما کسر شد.\nکانفیگ به‌زودی همین‌جا ارسال می‌شود.\n💳 اعتبار باقی‌مانده: ".number_format($reseller->fresh()->credit).' تومان',
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rgrp:sales')),
        );
        $context->bot->answerCallbackQuery();
    }
}
