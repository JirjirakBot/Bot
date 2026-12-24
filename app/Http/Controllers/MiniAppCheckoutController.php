<?php

namespace App\Http\Controllers;

use App\Bot\Kernel\BotContext;
use App\Bot\Screens\BuyScreen;
use App\Bot\Screens\DiscountEntryScreen;
use App\Bot\Screens\InvoiceScreen;
use App\Bot\Screens\ServiceMigrationScreen;
use App\Bot\Screens\ServiceTopUpScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Support\LocationChange;
use App\Support\MiniApp;
use App\Support\MiniAppInvoice;
use App\Support\MoneyInFlight;
use App\Support\OrderPricing;
use App\Support\PaymentKeyboard;
use App\Support\ServiceTargets;
use App\Support\Switches;
use App\Support\TelegramSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The mini app's order-based checkout (v2): an invoice the customer can look at before paying it.
 *
 * buy() in MiniAppController is «tap → charged»: the order is minted and debited in one request, so
 * there is no moment at which a discount code can be typed, the price can be shown to have moved,
 * or a short wallet can be topped up and the same purchase finished. The bot has had that moment
 * since the beginning — a pending order, drawn as an invoice — and every rule about money hangs
 * off it. These endpoints give the mini app the same invoice:
 *
 *   open  → the pending order for one plan on one server, with whatever offer the customer carries
 *   code  → a discount code onto it, or off it
 *   pay   → charged to the wallet, once, at the price the customer was shown
 *   order → where one order stands (the status page polls this)
 *   orders→ the customer's order history
 *
 * Nothing here is a new money path. The order is OrderService::createNew, the code is
 * DiscountEntryScreen's one rule set, the debit is OrderService::settleFromWallet (the row lock the
 * hybrid settlement uses) and delivery is OrderService::markPaid — the calls the bot makes, in the
 * order the bot makes them.
 */
class MiniAppCheckoutController extends MiniAppController
{
    /** How long an untouched invoice for the same plan and server is handed back instead of a new one. */
    private const REUSE_MINUTES = 30;

    private const PER_PAGE = 20;

    /** The invoice for one plan on one server: reused while fresh, otherwise minted. */
    public function open(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        if (! $tenant->switch('sales', true)) {
            return response()->json(['error' => 'فروش موقتاً بسته است.'], 403);
        }
        // The number is asked before the invoice exists, as the bot does (BuyScreen::sellingOpen);
        // the rules and channels are shown INSIDE the sheet, so they come back as `gate` below and
        // are enforced where money moves — pay().
        if ($refusal = $this->inviteRefusal($tenant, $user) ?? $this->phoneRefusal($tenant, $user, 'buy')) {
            return $refusal;
        }
        $target = $this->sellableTarget($tenant, $user, (int) $request->input('plan'), (int) $request->input('panel'));
        if (is_string($target)) {
            return response()->json(['error' => $target, 'code' => 'gone'], 422);
        }
        [$plan, $location] = $target;

        if ($block = app(OrderService::class)->resellerSaleBlock($tenant, $plan, 'new', location: $location)) {
            return response()->json(['error' => $block], 403);
        }

        // One invoice per plan and server while the customer is deciding: the sheet is opened,
        // closed and opened again, and each of those must not leave another pending order behind.
        $lock = Cache::lock('miniapp:checkout:'.$user->id, 10);
        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
        }

        try {
            $order = Order::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)
                ->where('type', 'new')->where('status', 'pending')->where('plan_id', $plan->id)
                ->where('meta->checkout', MiniAppInvoice::VIA)
                ->where('meta->checkout_kind', MiniAppInvoice::PLAN)
                ->where('meta->location_id', $location->id)
                ->where('created_at', '>=', now()->subMinutes(self::REUSE_MINUTES))
                ->whereDoesntHave('payments')
                ->latest('id')->first();

            if ($order) {
                // An invoice drawn before the seller moved the price, or re-scoped its code, comes
                // back at today's figure — the customer is about to be shown it.
                OrderPricing::followCatalogue($order);
                OrderPricing::dropOutOfScopeDiscount($order->refresh());
            } else {
                $order = app(OrderService::class)->createNew($user, $plan, $location);
                MiniAppInvoice::stamp($order, MiniAppInvoice::PLAN);
                // Before the amount is on screen: a discount applied afterwards is a number the
                // customer watched change (BuyScreen::checkout).
                app(DiscountEntryScreen::class)->spendPendingOffer($tenant, $user, $order);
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

    /** A discount code onto the open invoice; an empty code takes the current one off. */
    public function code(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (! $order = $this->openOrder($tenant, $user, self::scalar($request, 'order'))) {
            return response()->json(['error' => 'این فاکتور دیگر باز نیست.', 'code' => 'closed'], 404);
        }

        $typed = trim(self::text($request, 'code'));
        if (mb_strlen($typed) > 64) {
            return response()->json(['error' => 'کد تخفیف نامعتبر است یا منقضی شده است.'], 422);
        }

        // Serialised with pay(): a code that lands between the price check and the debit would
        // charge a figure the customer was not shown.
        $lock = Cache::lock('miniapp:pay:'.$user->id.':'.$order->id, 15);
        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
        }

        try {
            $refusal = $typed === ''
                ? app(DiscountEntryScreen::class)->removeFrom($order)
                : app(DiscountEntryScreen::class)->applyTyped($tenant, $user, $order, $typed);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'خطا در ثبت کد تخفیف.'], 500);
        } finally {
            $lock->release();
        }

        $fresh = $order->fresh() ?? $order;

        return $refusal === null
            ? response()->json(['ok' => true, 'order' => MiniAppInvoice::view($fresh, $user)])
            : response()->json(['error' => $refusal, 'order' => MiniAppInvoice::view($fresh, $user)], 422);
    }

    /**
     * Charge the open invoice to the wallet and hand it to delivery — once.
     *
     * `expect` is the total the customer was looking at when they tapped. A figure that no longer
     * matches is answered with the new invoice (409) and no debit: the bot redraws the invoice and
     * asks for the tap again (BuyScreen::discountStillCovers), and so does the sheet.
     */
    public function pay(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        $orderId = self::scalar($request, 'order');
        // The doors are the order KIND's own, as the bot asks them (BuyScreen::phoneSectionOf): a
        // renewal asks the rules only — an existing customer who left the channel can still renew
        // (InvoiceScreen::renewable) — and is not behind the invite-only door.
        $kind = $this->ownOrder($tenant, $user, $orderId);
        // «فروش سرویس» closes new sales; renewals have their own switch, asked where the invoice is opened.
        if ($kind?->type !== 'renew' && ! $tenant->switch('sales', true)) {
            return response()->json(['error' => 'فروش موقتاً بسته است.'], 403);
        }
        $refusal = $kind?->type === 'renew'
            ? $this->gateRefusal($tenant, $user, rulesOnly: true, section: 'renew')
            : ($this->inviteRefusal($tenant, $user) ?? $this->gateRefusal($tenant, $user, section: $this->sectionOf($kind)));
        if ($refusal) {
            return $refusal;
        }
        $order = $this->openOrder($tenant, $user, $orderId);
        if (! $order) {
            // The second of two taps, or a retry after a response that never arrived: the order is
            // paid, which is what was asked for.
            $done = $this->ownOrder($tenant, $user, $orderId);

            return $done && in_array($done->status, Order::PAID_STATES, true)
                ? response()->json(['ok' => true, 'already' => true, 'order' => MiniAppInvoice::view($done, $user), 'wallet' => (int) $user->fresh()->wallet_balance])
                : response()->json(['error' => 'این فاکتور دیگر باز نیست.', 'code' => 'closed'], 404);
        }

        $lock = Cache::lock('miniapp:pay:'.$user->id.':'.$order->id, 15);
        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
        }

        try {
            if ($gone = $this->noLongerSellable($tenant, $user, $order)) {
                return response()->json(['error' => $gone, 'code' => 'gone'], 422);
            }
            if (($block = app(OrderService::class)->resellerSaleBlockForOrder($tenant, $order)) !== null) {
                return response()->json(['error' => $block], 403);
            }
            // The wallet is a rail like any other: a shop that switched it off, or withheld it from
            // this customer, has done so for the mini app too (BuyScreen::pay).
            // A free invoice needs no rail: the bot completes it whichever rails the shop keeps.
            $payInBot = (int) $order->amount > 0 && Switches::enabled($tenant, MiniApp::PAY_IN_BOT);
            if ((int) $order->amount > 0 && ! $payInBot
                && (! Switches::enabled($tenant, 'payment_wallet') || ! PaymentKeyboard::allowsRailFor($tenant, $user, 'wallet'))) {
                return response()->json(['error' => 'پرداخت از کیف پول برای این سفارش در دسترس نیست.'], 403);
            }
            // A receipt or a TXID for this same order is with a reviewer: taking the wallet now pays
            // the order twice and strands the transfer.
            if ($order->payments()->awaitingReview()->exists()) {
                return response()->json(['error' => 'رسید پرداخت شما برای این سفارش در حال بررسی است؛ لطفاً منتظر نتیجهٔ بررسی بمانید.', 'code' => 'review'], 422);
            }

            // The two re-asks the bot makes at the moment money moves: today's price, and whether
            // the code still covers this order. Either one changing the total stops the charge.
            if (OrderPricing::followCatalogue($order)) {
                return response()->json(['error' => 'قیمت این پلن تغییر کرده است.', 'code' => 'price_changed', 'order' => MiniAppInvoice::view($order->refresh(), $user)], 409);
            }
            if (OrderPricing::dropOutOfScopeDiscount($order)) {
                return response()->json(['error' => 'کد تخفیف دیگر برای این سفارش معتبر نبود و برداشته شد.', 'code' => 'discount_dropped', 'order' => MiniAppInvoice::view($order->refresh(), $user)], 409);
            }
            $order->refresh();

            $expect = $request->input('expect');
            if (is_numeric($expect) && (int) $expect !== (int) $order->amount) {
                return response()->json(['error' => 'مبلغ این فاکتور تغییر کرده است.', 'code' => 'price_changed', 'order' => MiniAppInvoice::view($order, $user)], 409);
            }

            if ($payInBot) {
                // The invoice goes into the customer's chat from here: a Telegram client (Android) can open the bot from its mini app without the start
                // payload, and the customer then met only the shop's greeting. The deep link stays as
                // the fallback for a customer the bot cannot write to yet.
                if ($this->pushInvoice($tenant, $user, $order)) {
                    return response()->json(['ok' => true, 'handoff' => true, 'sent' => true, 'payload' => null, 'botLink' => MiniApp::botLink($tenant, null)]);
                }
                $payload = MiniAppInvoice::paymentPayload($order);

                return response()->json(['ok' => true, 'handoff' => true, 'sent' => false, 'payload' => $payload, 'botLink' => MiniApp::botLink($tenant, $payload)]);
            }

            if ((int) $order->amount <= 0) {
                $claim = app(OrderService::class)->claimFree($order);
                if (is_string($claim)) {
                    return response()->json(['error' => $claim], 422);
                }
                if ($claim === false) {
                    return $this->afterMiss($tenant, $user, $order);
                }
            } elseif (! app(OrderService::class)->settleFromWallet($order)) {
                return $this->afterMiss($tenant, $user, $order);
            }

            // Past the debit. markPaid is idempotent and alerts the shop from inside itself, so a
            // failure in its tail is reported and the customer is still told the truth: paid, and
            // being prepared (the view reads «paid» off the confirmed payment).
            try {
                app(OrderService::class)->markPaid($order->fresh() ?? $order);
            } catch (Throwable $e) {
                report($e);
            }
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'خطا در پرداخت سفارش.'], 500);
        } finally {
            $lock->release();
        }

        return response()->json([
            'ok' => true,
            'order' => MiniAppInvoice::view($order->fresh() ?? $order, $user),
            'wallet' => (int) $user->fresh()->wallet_balance,
        ]);
    }

    /** Where one of the customer's orders stands. Read-only; the status page polls it. */
    public function order(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (! $order = $this->ownOrder($tenant, $user, self::scalar($request, 'id'))) {
            return response()->json(['error' => 'سفارش یافت نشد.'], 404);
        }

        return response()->json(['order' => MiniAppInvoice::view($order, $user), 'wallet' => (int) $user->wallet_balance]);
    }

    /** The customer's orders, newest first, a page at a time. */
    public function orders(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $page = max(0, (int) $request->input('page'));
        $query = Order::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id);
        $total = (clone $query)->count();

        $rows = $query->with('plan')->latest('id')
            ->offset($page * self::PER_PAGE)->limit(self::PER_PAGE)->get()
            ->map(fn (Order $o) => MiniAppInvoice::summary($o))->all();

        return response()->json([
            'orders' => $rows,
            'more' => ($page + 1) * self::PER_PAGE < $total,
            'total' => $total,
        ]);
    }

    /**
     * A pending invoice a mini-app endpoint minted for this customer, or null.
     *
     * The marker is the fence: an invoice the bot drew has its own keyboard, its own rails and its
     * own «back» — and a top-up is paid INTO the wallet, never out of it.
     */
    private function openOrder(Tenant $tenant, BotUser $user, int|string|null $id): ?Order
    {
        if ($id === null) {
            return null;
        }

        $order = Order::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)
            ->where('status', 'pending')->find($id);

        return $order && MiniAppInvoice::minted($order) && ! ($order->meta['wallet_topup'] ?? false) ? $order : null;
    }

    private function ownOrder(Tenant $tenant, BotUser $user, int|string|null $id): ?Order
    {
        return $id === null
            ? null
            : Order::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->find($id);
    }

    /**
     * Why an invoice that was sellable when it was drawn must not be charged now, or null.
     *
     * The questions BuyScreen::pay asks of every order before any rail is offered, in its order: a
     * side of the shop that has closed, a supplier quote that has lapsed, the service an add-on was
     * for deleted, the plan deleted, the server closed. A plan invoice minted by open() is then
     * asked the catalogue's own question again — still sellable to THIS buyer, on THIS server.
     */
    private function noLongerSellable(Tenant $tenant, BotUser $user, Order $order): ?string
    {
        // An invoice minted yesterday is charged today: the questions its entry point asked then are
        // asked again now, with the bot's own sentences.
        if ($again = $this->staleServiceRefusal($tenant, $user, $order)) {
            return $again;
        }
        if (MoneyInFlight::targetGone($order)) {
            return 'سرویسی که این فاکتور برای آن صادر شده بود حذف شده است؛ چیزی از حساب شما کم نشده.';
        }
        $buy = app(BuyScreen::class);
        if ($buy->planGone($order)) {
            return 'این پلن دیگر فروخته نمی‌شود؛ چیزی از حساب شما کم نشده.';
        }
        if ($buy->nothingToBuildOn($order)) {
            return 'فروش روی این سرور فعلاً بسته است؛ چیزی از حساب شما کم نشده.';
        }

        if (($order->meta['checkout_kind'] ?? null) !== MiniAppInvoice::PLAN) {
            return null;
        }

        $location = Location::find((int) ($order->meta['location_id'] ?? 0));
        if (! $order->plan || ! $location) {
            return 'این پلن دیگر فروخته نمی‌شود؛ چیزی از حساب شما کم نشده.';
        }

        $target = $this->sellableTarget($tenant, $user, (int) $order->plan_id, (int) $location->panel_id);
        if (is_string($target)) {
            return $target;
        }

        return ServiceTargets::forPlan($order->plan, $tenant, $user)->where('locations.id', $location->id)->exists()
            ? null
            : 'فروش روی این سرور فعلاً بسته است؛ چیزی از حساب شما کم نشده.';
    }

    /** The «📱 احراز شماره» section an invoice belongs to (BuyScreen::phoneSectionOf). */
    private function sectionOf(?Order $order): string
    {
        return match (true) {
            $order === null => 'buy',
            $order->type === 'renew' => 'renew',
            (bool) $order->plan?->is_manual => 'store',
            default => 'buy',
        };
    }

    /**
     * A renewal or a location move invoice, asked the entry point's refusals again before it is paid:
     * a renewal already queued or reserved, the shop's window, a server that cannot extend; a move
     * that has since reached its cap. Nothing has been debited when this answers.
     */
    private function staleServiceRefusal(Tenant $tenant, BotUser $user, Order $order): ?string
    {
        if (! in_array($order->type, ['renew', 'migrate'], true)) {
            $why = ServiceTopUpScreen::invoiceRefusal($order);

            return $why === null ? null : $why.' چیزی از حساب شما کم نشده.';
        }
        $account = Account::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)
            ->find((int) ($order->meta['account_id'] ?? 0));
        if (! $account) {
            return null; // MoneyInFlight::targetGone speaks for a deleted service
        }

        $why = $order->type === 'renew'
            ? (app(InvoiceScreen::class)->planMovedRefusal($account, $order)
                ?? app(InvoiceScreen::class)->renewRefusal($tenant, $account, $order->plan)
                ?? app(InvoiceScreen::class)->otherPlanRefusal($tenant, $user, $account, $order->plan))
            : app(ServiceMigrationScreen::class)->capRefusal(LocationChange::policyFor($tenant), $account);

        return $why === null ? null : $why.' چیزی از حساب شما کم نشده.';
    }

    /**
     * The pay-in-bot invoice, sent into the customer's chat by the server.
     *
     * Only for a customer the bot's own `/start app_pay_` route would serve: the shop's gates are
     * through (rules, channels, invite) — otherwise the deep link carries them to the bot, which asks.
     * False when the bot cannot write to them (never started it, blocked it) or Telegram refuses;
     * the caller then hands off with the start payload as before.
     */
    private function pushInvoice(Tenant $tenant, BotUser $user, Order $order): bool
    {
        if ($order->type !== 'renew' && $this->gate($tenant, $user) !== null) {
            return false;
        }
        $bot = TelegramSender::bot($tenant);
        if ($bot === null || (int) $user->telegram_id <= 0) {
            return false;
        }
        // A double tap on the sheet's button: one invoice in the chat, not two.
        if (! Cache::add("miniapp:invoice-push:{$order->id}", 1, 15)) {
            return true;
        }

        try {
            app(BuyScreen::class)->sendInvoice(new BotContext($bot, $tenant), $order, $user);
        } catch (Throwable $e) {
            Cache::forget("miniapp:invoice-push:{$order->id}");
            report($e);

            return false;
        }

        return true;
    }

    /** pay() did not debit: say which of the three reasons it was. */
    private function afterMiss(Tenant $tenant, BotUser $user, Order $order): JsonResponse
    {
        $fresh = $order->fresh() ?? $order;
        $buyer = $user->fresh() ?? $user;

        if ($fresh->status !== 'pending' || $fresh->payments()->where('status', 'confirmed')->exists()) {
            return response()->json(['ok' => true, 'already' => true, 'order' => MiniAppInvoice::view($fresh, $buyer), 'wallet' => (int) $buyer->wallet_balance]);
        }

        $spendable = (int) $buyer->wallet_balance;
        if ($spendable < (int) $fresh->amount) {
            return response()->json([
                'error' => 'insufficient', 'code' => 'insufficient',
                'price' => (int) $fresh->amount, 'wallet' => $spendable, 'short' => (int) $fresh->amount - $spendable,
                'order' => MiniAppInvoice::view($fresh, $buyer),
            ], 422);
        }

        return response()->json(['error' => 'خطا در پرداخت سفارش.'], 500);
    }
}
