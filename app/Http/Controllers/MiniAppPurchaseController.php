<?php

namespace App\Http\Controllers;

use App\Bot\Screens\CustomServiceScreen;
use App\Bot\Screens\InvoiceScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Support\BuyGate;
use App\Support\CustomServiceLimits;
use App\Support\CustomServiceName;
use App\Support\FixedTerms;
use App\Support\MiniAppInvoice;
use App\Support\Num;
use App\Support\OrderPricing;
use App\Support\PremiumEmoji;
use App\Support\Ui;
use App\Support\UserCount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The mini app's other ways of buying: a renewal as an invoice and a custom-built service.
 *
 * MiniAppCheckoutController is the catalogue plan's invoice and the one place an invoice is paid. This
 * controller never charges anything: every write here mints a pending order exactly the way the bot
 * screen mints it (renewOpen, customOrder), and the customer then pays it with `checkoutPay`. The
 * rules — what a renewal refuses, what a custom build may be — are the bot screens' methods; this
 * class only authenticates, scopes to the buyer, locks, and words the answer.
 */
class MiniAppPurchaseController extends MiniAppController
{
    /** How long an untouched invoice for the same thing is handed back instead of a new one. */
    private const REUSE_MINUTES = 30;

    private const BUSY = 'درخواست قبلی شما در حال انجام است.';

    // ── renewal ─────────────────────────────────────────────────────────

    /**
     * The renewal invoice for one of the customer's services.
     *
     * Every refusal the bot and `renew()` make BEFORE money, then the pending `renew` order minted the
     * bot's way (InvoiceScreen::mintRenewal — the quote, so a supplier-priced or group-priced renewal
     * costs the same here). A service with no plan behind it is asked which plan to renew on, as the bot
     * does: the answer comes back as `code: choose_plan` with the list, and the call is repeated with `plan`.
     *
     * The bot spends no held offer on a renewal (only a new sale does), so neither does this.
     */
    public function renewOpen(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        if (! $tenant->switch('renew', true)) {
            return response()->json(['error' => 'تمدید سرویس در حال حاضر غیرفعال است.'], 403);
        }
        if ($refusal = $this->gateRefusal($tenant, $user, rulesOnly: true, section: 'renew')) {
            return $refusal;
        }

        $account = Account::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->find(self::scalar($request, 'id'));
        if (! $account) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }

        $invoice = app(InvoiceScreen::class);
        if ($refusal = $invoice->renewRefusal($tenant, $account)) {
            return response()->json(['error' => $refusal, 'code' => 'refused'], 422);
        }

        $plan = $account->currentPlan();
        $alternatives = [];
        if ($plan) {
            $current = $plan;
            $location = ($id = (int) ($account->order?->meta['location_id'] ?? 0)) > 0 ? Location::find($id) : null;
            // «🔁 تمدید با پلن دیگر»: the same choices the bot offers (InvoiceScreen::renewChoicesFor),
            // and a `plan` that is not one of them is refused rather than quietly renewed on the old one.
            $choices = $invoice->renewChoicesFor($tenant, $user, $account, $current);
            if (($asked = self::scalar($request, 'plan')) !== null && (int) $asked !== (int) $current->id) {
                $plan = $choices->firstWhere('id', (int) $asked);
                if (! $plan) {
                    return response()->json(['error' => 'این پلن برای این سرویس در دسترس نیست.', 'code' => 'refused'], 422);
                }
                $location = $invoice->renewLocation($account, $plan);
            }
            if ($choices->count() > 1) {
                $pricing = app(PricingService::class);
                $alternatives = $choices->map(fn (Plan $p) => [
                    'id' => (int) $p->id,
                    'name' => PremiumEmoji::strip((string) $p->name),
                    'price' => (int) $pricing->quote(
                        $p,
                        $p->id === $current->id ? $location : $invoice->renewLocation($account, $p),
                        $user->activeReseller(),
                        $user,
                    )['amount'],
                    'current' => $p->id === $current->id,
                    'selected' => $p->id === $plan->id,
                ])->values()->all();
            }
        } else {
            // A service the shop never sold on one of its plans: asked WHICH plan, out of the shop's
            // own on that service's server (InvoiceScreen::askRenewPlan).
            $plans = $invoice->renewPlansFor($tenant, $user, $account);
            if ($plans->isEmpty()) {
                return response()->json(['error' => 'برای این سرویس فعلاً پلن قابل تمدیدی روی همین سرور تعریف نشده است. لطفاً با پشتیبانی در تماس باشید.', 'code' => 'no_plan'], 422);
            }
            $plan = ($asked = self::scalar($request, 'plan')) === null ? null : $plans->firstWhere('id', (int) $asked);
            if (! $plan) {
                $pricing = app(PricingService::class);

                return response()->json([
                    'error' => $asked === null
                        ? 'این سرویس پیش از این و بیرون از ربات ساخته شده، پس پلنی به آن وصل نیست. یک بار انتخاب کنید با کدام پلن تمدید شود.'
                        : 'این پلن برای این سرویس در دسترس نیست.',
                    'code' => 'choose_plan',
                    'plans' => $plans->map(fn (Plan $p) => [
                        'id' => (int) $p->id,
                        'name' => PremiumEmoji::strip((string) $p->name),
                        'price' => (int) $pricing->quote($p, $invoice->renewLocation($account, $p), $user->activeReseller(), $user)['amount'],
                    ])->values()->all(),
                ], 422);
            }
            $location = $invoice->renewLocation($account, $plan);
        }
        // A seller's MikroTik profile renews only at its own length — asked of the plan being sold.
        if (($mismatch = FixedTerms::renewalRefusal($account, $plan)) !== null) {
            return response()->json(['error' => $mismatch, 'code' => 'refused'], 422);
        }

        // The point-of-sale guard of a lapsed or over-limit reseller, asked before the invoice exists
        // as renew() asks it (and again at pay, by checkoutPay).
        if ($block = app(OrderService::class)->resellerSaleBlock($tenant, $plan, 'renew', location: $location)) {
            return response()->json(['error' => $block], 403);
        }

        $lock = Cache::lock('miniapp:renewopen:'.$user->id.':'.$account->id, 10);
        if (! $lock->get()) {
            return response()->json(['error' => self::BUSY], 429);
        }

        try {
            // One open renewal per service while the customer is deciding: the sheet is opened and
            // closed and opened again, and each of those must not leave another pending order behind.
            $order = Order::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)
                ->where('type', 'renew')->where('status', 'pending')->where('plan_id', $plan->id)
                ->where('meta->checkout', MiniAppInvoice::VIA)
                ->where('meta->account_id', (int) $account->id)
                ->where('created_at', '>=', now()->subMinutes(self::REUSE_MINUTES))
                ->whereDoesntHave('payments')
                ->latest('id')->first();
            // Made before the service changed plan, it is refused at pay: a fresh invoice is made instead.
            if ($order && $invoice->planMovedRefusal($account, $order) !== null) {
                $order = null;
            }

            if ($order) {
                // Today's price, and the code (if one was typed) re-scoped — the customer is about to see it.
                OrderPricing::followCatalogue($order);
                OrderPricing::dropOutOfScopeDiscount($order->refresh());
            } else {
                $order = $invoice->mintRenewal($tenant, $user, $account, $plan, $location);
                MiniAppInvoice::stamp($order, 'renew', 'تمدید '.PremiumEmoji::strip(Ui::accountName($account)));
            }
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'خطا در ساخت فاکتور.'], 500);
        } finally {
            $lock->release();
        }

        return response()->json([
            'ok' => true,
            'order' => MiniAppInvoice::view($order->refresh(), $user),
            'service' => ['id' => (int) $account->id, 'name' => PremiumEmoji::strip(Ui::accountName($account))],
            'gate' => $this->rulesGate($tenant, $user),
            // Empty unless «🔁 تمدید با پلن دیگر» gives this service somewhere else to go.
            'alternatives' => $alternatives,
        ]);
    }

    // ── custom service ──────────────────────────────────────────────────

    /**
     * What the custom builder offers this customer: whether it is on at all, what it is called, the
     * shop's range for volume, days and users, and the servers a build may land on.
     *
     * A server that counts users says so per location (`usersAsked`) because the bot asks that fifth
     * answer only there.
     */
    public function customLimits(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $name = CustomServiceName::of($tenant);
        if (! $tenant->switch('sales', true) || ! BuyGate::admitted($tenant, $user) || ! CustomServiceScreen::availableTo($tenant, $user)) {
            return response()->json(['offered' => false, 'name' => $name]);
        }

        $screen = app(CustomServiceScreen::class);
        $limits = $screen->limitsFor($tenant, $user);
        $range = UserCount::range($tenant);
        $locations = $screen->targetsFor($tenant, $user)->get();
        $labels = Ui::locationLabels($locations);

        return response()->json([
            'offered' => true,
            'name' => $name,
            'button' => PremiumEmoji::strip(CustomServiceName::button($tenant)),
            'volume' => [
                'min' => CustomServiceLimits::smallestCapped($limits),
                'max' => (float) $limits['max_gb'],
                'step' => 0.01,
                'unlimited' => CustomServiceLimits::acceptsGb($limits, 0),
                'label' => CustomServiceLimits::gbRange($limits),
            ],
            'days' => [
                'min' => (int) $limits['min_days'],
                'max' => (int) $limits['max_days'],
                'step' => 1,
                'label' => CustomServiceLimits::daysRange($limits),
            ],
            'users' => [
                'min' => $range['min'],
                'max' => $range['max'],
                'step' => 1,
                'included' => $range['base'],
                'perUser' => UserCount::perUser($tenant),
            ],
            'locations' => $locations->map(fn (Location $l) => [
                'id' => (int) $l->id,
                'name' => PremiumEmoji::strip((string) $l->name),
                'label' => PremiumEmoji::strip($labels[$l->id] ?? (string) $l->name),
                'server' => PremiumEmoji::strip((string) $l->panel?->name),
                'usersAsked' => UserCount::customStep($tenant, $l->panel),
            ])->values()->all(),
            // The wizard always asks for a name (with «🎲 نام تصادفی» as the way out); an empty one is
            // replaced by a random one, as the bot does.
            'nameAsked' => true,
            'nameMax' => CustomServiceName::MAX,
        ]);
    }

    /** What a build would cost — the bot's own range refusals, nothing created. */
    public function customQuote(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $built = $this->customBuild($request, $tenant, $user);
        if ($built instanceof JsonResponse) {
            return $built;
        }

        return response()->json(['ok' => true] + $this->quoteView($built));
    }

    /**
     * Mint the pending order for a custom build, with the bot's meta, and stamp it `custom`.
     *
     * The same inputs as customQuote plus an optional name. The price in the invoice is the price the
     * bot would quote now; the customer pays it with checkoutPay like any other invoice.
     */
    public function customOrder(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        if ($refusal = $this->phoneRefusal($tenant, $user, 'buy')) {
            return $refusal;
        }

        $built = $this->customBuild($request, $tenant, $user);
        if ($built instanceof JsonResponse) {
            return $built;
        }

        $screen = app(CustomServiceScreen::class);
        $name = mb_substr(trim(self::text($request, 'name')), 0, CustomServiceName::MAX);

        $lock = Cache::lock('miniapp:customorder:'.$user->id, 10);
        if (! $lock->get()) {
            return response()->json(['error' => self::BUSY], 429);
        }

        try {
            // A double tap, or the sheet reopened with the same answers: the invoice already drawn.
            $order = Order::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)
                ->where('status', 'pending')->where('meta->checkout', MiniAppInvoice::VIA)
                ->where('meta->checkout_kind', 'custom')
                ->where('created_at', '>=', now()->subMinutes(self::REUSE_MINUTES))
                ->whereDoesntHave('payments')
                ->latest('id')->limit(5)->get()
                ->first(fn (Order $o) => (float) ($o->meta['custom_gb'] ?? -1) === (float) $built['gb']
                    && (int) ($o->meta['custom_days'] ?? 0) === $built['days']
                    && (int) ($o->meta['location_id'] ?? 0) === (int) $built['location']->id
                    && (int) $o->amount === (int) $built['price']
                    && ($o->meta['ip_limit'] ?? null) === $built['users']
                    && ($name === '' || ($o->meta['custom_name'] ?? null) === $name));

            if ($order === null) {
                $order = $screen->createOrder($tenant, $user, $built, $name !== '' ? $name : $screen->randomConfigName());
                MiniAppInvoice::stamp($order, 'custom', $this->customTitle($tenant, $built));
            }
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'خطا در ساخت فاکتور.'], 500);
        } finally {
            $lock->release();
        }

        return response()->json([
            'ok' => true,
            'order' => MiniAppInvoice::view($order->refresh(), $user),
            'gate' => $this->gate($tenant, $user),
        ]);
    }

    /**
     * The answers of a custom build, checked — or the refusal to send back.
     *
     * @return array{gb: float, days: int, location: Location, users: ?int, extraUsers: int, price: int}|JsonResponse
     */
    private function customBuild(Request $request, Tenant $tenant, BotUser $user): array|JsonResponse
    {
        $name = CustomServiceName::of($tenant);
        if (! $tenant->switch('sales', true)) {
            return response()->json(['error' => 'فروش موقتاً بسته است.'], 403);
        }
        if (! BuyGate::admitted($tenant, $user)) {
            return response()->json(['error' => BuyGate::REFUSAL], 403);
        }
        if (! CustomServiceScreen::availableTo($tenant, $user)) {
            return response()->json(['error' => "{$name} فعال نیست.", 'offered' => false], 403);
        }

        $screen = app(CustomServiceScreen::class);
        $gb = $screen->volumeFrom($tenant, $user, self::text($request, 'volume'));
        if (is_string($gb)) {
            return response()->json(['error' => $gb, 'code' => 'volume'], 422);
        }
        $days = $screen->daysFrom($tenant, $user, self::text($request, 'days'));
        if (is_string($days)) {
            return response()->json(['error' => $days, 'code' => 'days'], 422);
        }

        $users = trim(Num::normalize(self::text($request, 'users')));
        $quote = $screen->quoteFor($tenant, $user, [
            'gb' => $gb,
            'days' => $days,
            'location' => (int) Num::normalize(self::text($request, 'location')),
            'users' => $users === '' ? 0 : (int) $users,
        ]);
        if (isset($quote['error'])) {
            return response()->json(['error' => $quote['error'], 'code' => $quote['code']], 422);
        }

        return $quote;
    }

    /**
     * @param  array{gb: float, days: int, location: Location, users: ?int, extraUsers: int, price: int}  $built
     * @return array<string, mixed>
     */
    private function quoteView(array $built): array
    {
        return [
            'price' => $built['price'],
            'volume' => $built['gb'],
            'unlimited' => $built['gb'] == 0.0,
            'days' => $built['days'],
            'users' => $built['users'],
            'extraUsers' => $built['extraUsers'],
            'location' => ['id' => (int) $built['location']->id, 'name' => PremiumEmoji::strip((string) $built['location']->name)],
        ];
    }

    /** @param  array{gb: float, days: int, location: Location, users: ?int, extraUsers: int, price: int}  $built */
    private function customTitle(Tenant $tenant, array $built): string
    {
        return CustomServiceName::of($tenant).' — '
            .($built['gb'] > 0 ? Num::persian(Ui::gb($built['gb'])).' گیگ' : 'نامحدود')
            .'، '.Num::persian((string) $built['days']).' روز';
    }
}
