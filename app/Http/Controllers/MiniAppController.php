<?php

namespace App\Http\Controllers;

use App\Accounting\RailSurcharge;
use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\Guards;
use App\Bot\Screens\BuyScreen;
use App\Bot\Screens\DiscountEntryScreen;
use App\Bot\Screens\LotteryScreen;
use App\Bot\Screens\ReferralRewardScreen;
use App\Bot\Screens\SupportScreen;
use App\Exceptions\InsufficientWalletBalanceException;
use App\Exceptions\WalletException;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\GiftCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Raffle;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\WalletTransaction;
use App\Panels\PanelAdapterFactory;
use App\Payments\PaymentManager;
use App\Payments\Providers\HooshPayProvider;
use App\Services\OrderService;
use App\Services\PaymentCashbackService;
use App\Services\PricingService;
use App\Services\WalletService;
use App\Support\AdminNotifier;
use App\Support\BankCards;
use App\Support\BotSubscription;
use App\Support\BotText;
use App\Support\ButtonColor;
use App\Support\BuyGate;
use App\Support\ClientApps;
use App\Support\ConfigDelivery;
use App\Support\ConnectAddress;
use App\Support\CustomGateways;
use App\Support\CustomMenuButtons;
use App\Support\FixedTerms;
use App\Support\GatewayHealth;
use App\Support\GiftClaim;
use App\Support\HelpEntries;
use App\Support\InfoBlocks;
use App\Support\Jalali;
use App\Support\Journey;
use App\Support\LinkTrace;
use App\Support\LoginCredential;
use App\Support\MainMenuLayout;
use App\Support\MiniApp;
use App\Support\MiniAppBackground;
use App\Support\MiniAppBiometric;
use App\Support\MiniAppInvoice;
use App\Support\MoneyInFlight;
use App\Support\NextPlanRenewal;
use App\Support\NoticeAction;
use App\Support\Num;
use App\Support\OnboardingGate;
use App\Support\OrderPricing;
use App\Support\PanelLeftovers;
use App\Support\PaymentKeyboard;
use App\Support\PhoneGate;
use App\Support\PlanStock;
use App\Support\PremiumEmoji;
use App\Support\QrService;
use App\Support\RailLimits;
use App\Support\ReceiptNotice;
use App\Support\ReceiptReuse;
use App\Support\ReferralGift;
use App\Support\ReferralRewards;
use App\Support\RefundRequests;
use App\Support\ResellerApplications;
use App\Support\ResellerCatalog;
use App\Support\ResellerPricing;
use App\Support\ServicePersonalNote;
use App\Support\ServiceTargets;
use App\Support\ShopRules;
use App\Support\StarSubscriptions;
use App\Support\SubscriptionLinks;
use App\Support\SupportContact;
use App\Support\Switches;
use App\Support\TelegramSender;
use App\Support\TelegramWebAppAuth;
use App\Support\TicketAttachments;
use App\Support\TopUpHandoff;
use App\Support\TransferLimits;
use App\Support\TransferRules;
use App\Support\TrustedCustomers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Telegram Mini-App (Web App). `page()` serves the shell; the rest are the data + action APIs,
 * each authenticated per-request by validating Telegram's signed `initData` against the tenant's
 * bot token (no sessions / no CSRF — the signature is the auth). Every action is scoped to the
 * authenticated user + tenant. Payments stay in the bot; the app does config management,
 * wallet transfer/gift, and catalog browsing.
 */
class MiniAppController
{
    public function page(Request $request, string $slug)
    {
        $tenant = Tenant::where('slug', $slug)->firstOrFail();
        // The same question the bot's menu button now asks, from the same place: a shop that switched
        // «مینی‌اپ» off in its menu layout is opted out, and nothing should advertise this page.
        //
        // The one exception is the admin's menu editor (`?tab=menu`). A seller who has turned the
        // mini-app OFF for customers is exactly the seller most likely to be rearranging the customer
        // menu, and gating the editor on the customer-facing switch made the feature unreachable for
        // them — a 404 with no explanation. The admin's ticket queue (`?tab=tickets`) is the same kind of
        // tool: support does not stop because customers were not given the web app. Nothing is trusted
        // from that query flag: it decides only whether an inert shell is rendered, and every endpoint
        // behind it re-checks who is asking.
        abort_unless($tenant->isOperational()
            && (MiniApp::offered($tenant) || in_array($request->query('tab'), ['menu', 'tickets'], true)), 404);

        // One fixed design system: the shop's colour
        // setting does not recolour it. `start` opens the menu editor for `?tab=menu`.
        $start = match ($request->query('tab')) {
            'menu' => 'menu',
            'tickets' => 'admin-tickets',
            default => null,
        };

        return view('miniapp', $this->shell($tenant, $slug) + ['start' => $start]);
    }

    /** @return array{amount: int}|null the customer's newest top-up whose receipt waits for the shop */
    private function pendingTopupReceipt(Tenant $tenant, BotUser $user): ?array
    {
        $payment = Payment::where('tenant_id', $tenant->id)->awaitingReview()
            ->whereHas('order', fn ($q) => $q->where('bot_user_id', $user->id)->where('type', 'topup')->where('status', 'pending'))
            ->with('order:id,amount')->latest('id')->first();

        return $payment?->order ? ['amount' => (int) $payment->order->amount] : null;
    }

    /** @return array<string, bool> the optional sections this customer can open */
    private function featureFlags(Tenant $tenant, BotUser $user): array
    {
        $reseller = $tenant->type === 'reseller' ? null : $user->reseller;

        return [
            'lottery' => (bool) (app(LotteryScreen::class)->status($tenant, $user)['enabled'] ?? false),
            'raffle' => Raffle::where('tenant_id', $tenant->id)->where('status', Raffle::OPEN)
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->exists(),
            'reseller' => ($reseller !== null && (int) $reseller->parent_tenant_id === (int) $tenant->id) || ResellerApplications::open($tenant),
            // The wallet's «انتقال» button; WalletService::transfer refuses on its own as well.
            'transfer' => TransferLimits::enabled($tenant),
        ];
    }

    /** @return array<string, mixed> what the shell is rendered with */
    private function shell(Tenant $tenant, string $slug): array
    {
        return [
            'brand' => $tenant->brandName(),
            'slug' => $slug,
            'texts' => BotText::miniappTexts($tenant),
            // The bot's @username, for the way back when the page opens without Telegram's signed
            // data. Filtered to Telegram's own username alphabet: it is drawn into an href.
            'botUsername' => preg_replace('/[^A-Za-z0-9_]/', '', (string) $tenant->bot_username),
            // «🖼 عکس پس‌زمینه»: this shop's OWN picture (a reseller's bot keeps its own, never the parent's).
            'background' => MiniAppBackground::url($tenant),
            // «رد شدن خودکار گزینهٔ تکی در خرید» — the same shop switch the bot's buy flow reads.
            'autoSkip' => Switches::enabled($tenant, BuyScreen::AUTO_SKIP_SWITCH),
        ];
    }

    // ── auth ────────────────────────────────────────────────────────────
    /** @return array{0:Tenant,1:BotUser}|null */
    protected function auth(Request $request, string $slug): ?array
    {
        $auth = $this->resolve($request, $slug);

        if ($auth && MiniApp::offered($auth[0]) && PhoneGate::lockedFor($auth[0], $auth[1])) {
            // «📱 احراز شماره» → کل ربات: every customer call is refused the same way (see deny()), so
            // the app draws one «share your number in the bot» screen whichever call it made first.
            $this->phoneLocked = $auth[0];
            self::markBlocked($auth[1]);

            return null;
        }

        // Customer endpoints answer nothing for a shop that opted out of the mini-app.
        return ($auth && MiniApp::offered($auth[0])) ? $auth : null;
    }

    /** Set by auth() when the whole-bot phone lock refused this call. */
    private ?Tenant $phoneLocked = null;

    private static function markBlocked(BotUser $user): void
    {
        PhoneGate::markBlockedUser($user);
    }

    /**
     * Who is calling, without asking whether the shop offers the app to customers.
     *
     * The `offered()` check belongs to the CUSTOMER endpoints — see auth(). The admin endpoints must
     * not inherit it: the menu editor exists to arrange a menu, and a shop with the mini-app switched
     * off still has a menu.
     *
     * @return array{0:Tenant,1:BotUser}|null
     */
    protected function resolve(Request $request, string $slug): ?array
    {
        $tenant = Tenant::where('slug', $slug)->first();
        // A shop that is not running answers nothing here either. The webhook already refuses every
        // update for it (WebhookController), but the app is reached by URL, not through the bot: a
        // suspended shop — or a reseller bot its parent admin switched off, its reseller paused or
        // deleted, all of which set this status — kept selling, topping up and showing its card
        // number to anybody who still had the page open. isOperational, not isActive: a reseller bot
        // whose PARENT seller is suspended still says `active` on its own row (see the webhook).
        if (! $tenant || ! $tenant->bot_token || ! $tenant->isOperational()) {
            return null;
        }
        $data = TelegramWebAppAuth::validate(self::text($request, 'initData'), (string) $tenant->bot_token);
        if (! $data || empty($data['user']['id'])) {
            return null;
        }
        $user = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', (int) $data['user']['id'])->first();
        if (! $user || $user->is_banned) {
            return null;
        }

        return [$tenant, $user];
    }

    /** The catalog source: a reseller sub-bot inherits its parent seller's catalog. */
    protected function source(Tenant $tenant): Tenant
    {
        return $tenant->type === 'reseller' && $tenant->parent_tenant_id
            ? (Tenant::find($tenant->parent_tenant_id) ?? $tenant)
            : $tenant;
    }

    /**
     * A request field as text — '' for anything that is not a scalar.
     *
     * The body is the client's to shape: `body[]=…` or a JSON object where a string belongs made
     * `(string)` raise «Array to string conversion», which Laravel turns into a 500 — on `initData`,
     * that was every endpoint, before the signature was even checked.
     */
    protected static function text(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_scalar($value) ? (string) $value : '';
    }

    /** A request id for find() — null for a list, which find() would answer with a Collection. */
    protected static function scalar(Request $request, string $key): int|string|null
    {
        $value = $request->input($key);

        return is_int($value) || is_string($value) ? $value : null;
    }

    // ── data ────────────────────────────────────────────────────────────
    public function me(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $src = $this->source($tenant);
        $b = $src->branding ?? [];

        // First page only. A customer with dozens of configs used to have the list silently cut at
        // fifty; the client now asks for further pages through /api/services and /api/transactions.
        [$services, $servicesMore, $servicesTotal] = $this->servicePage($user, 0);
        [$txns, $txnsMore, $txnsTotal] = $this->transactionPage($user, 0);

        $handle = ltrim(trim((string) $tenant->bot_username), '@');
        $referral = $handle !== '' && MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant), 'invite')
            ? [
                'link' => "https://t.me/{$handle}?start={$user->telegram_id}",
                'count' => $tenant->botUsers()->where('referrer_id', $user->id)->count(),
                'reward' => ReferralRewardScreen::rewardForCustomer($tenant),
            ]
            : null;

        return response()->json([
            'name' => trim((string) ($user->first_name ?? '')) ?: 'کاربر',
            'brand' => $src->brandName(),
            'botUsername' => $tenant->bot_username,
            'wallet' => (int) $user->wallet_balance,
            'phone' => $user->phone,
            'joined' => Jalali::date($user->created_at, '—'),
            'ordersCount' => Order::where('bot_user_id', $user->id)->count(),
            'services' => $services,
            'servicesMore' => $servicesMore,
            'servicesTotal' => $servicesTotal,
            // `services` is only their first page, so the page itself cannot count «سرویس فعال».
            'servicesActive' => $this->ownServices($user)->where('status', 'active')
                ->where('missing_strikes', '<', Account::VANISHED_STRIKES)
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count(),
            'transactions' => $txns,
            'txnsMore' => $txnsMore,
            'txnsTotal' => $txnsTotal,
            'referral' => $referral,
            // The mini app is a web page: a custom-emoji tag in an app's name falls back to its glyph.
            'apps' => array_values(array_map(
                fn ($a) => array_merge($a, [
                    'name' => PremiumEmoji::strip((string) ($a['name'] ?? '')),
                    // The platform the shop filed it under (HelpEntries' own reading), for the apps page.
                    'platform' => HelpEntries::platformOf((array) $a),
                    'platformLabel' => HelpEntries::platformLabel(HelpEntries::platformOf((array) $a)),
                ]),
                array_filter($b['apps'] ?? [], fn ($a) => ! empty($a['url'])),
            )),
            // «شناسهٔ عددی من» on the account page — the customer's own Telegram id.
            'uid' => (string) $user->telegram_id,
            // «➕ افزودن سرویس قبلی»: shown only where the shop has it on (ImportServiceScreen).
            'importOn' => $tenant->switch('import_config', true),
            // «پیام مستقیم به پشتیبانی» is the shop's own switch (SupportContact), not just a filled-in name.
            'support' => SupportContact::offered($tenant) ? ($b['support'] ?? null) : null,
            // A card receipt the shop has not judged yet, so the wallet can say it is being looked at.
            'pendingReceipt' => $this->pendingTopupReceipt($tenant, $user),
            'trialOn' => $tenant->switch('trial', true),
            // Whether to draw the admin tab at all. The flag only decides the UI — every admin
            // endpoint re-checks it, because a client that lies about this is the obvious attack.
            'isAdmin' => app(Guards::class)->isAdmin($tenant, (int) $user->telegram_id),
            // The menu editor needs the bot's «settings» scope, not just admin — a helper limited to
            // tickets sees no editor entry (adminAuth refuses it anyway).
            'canEditMenu' => app(Guards::class)->admin($tenant, (int) $user->telegram_id, 'settings')->allowed,
            // A reseller's bot also lets its admin arrange the servers (order and colour) — see menuPanels().
            'canEditPanels' => ResellerPricing::appliesTo($tenant) && app(Guards::class)->admin($tenant, (int) $user->telegram_id, 'settings')->allowed,
            'canManageTickets' => app(Guards::class)->admin($tenant, (int) $user->telegram_id, 'tickets')->allowed,
            // Which of the account page's feature rows lead somewhere (the same tests their pages make),
            // so a shop that has a feature off shows no row for it rather than a «غیرفعال» page.
            'features' => $this->featureFlags($tenant, $user),
            // Unread support replies, for the badge on the tab that leads to them. Answered HERE
            // rather than by the tickets endpoint because the tickets endpoint only runs once
            // somebody opens the tickets list — and the badge exists to be the reason they do.
            'unread' => self::unreadFor($user),
            // The onboarding gate (rules still to accept, channels still to join), or null. The app
            // shows it before a purchase; buy/renew refuse on their own if a client skips it.
            'gate' => $this->gate($tenant, $user, cached: true),
        ]);
    }

    /**
     * What this customer still owes the shop before buying — the bot's own gate, for the web.
     *
     * The same Support\OnboardingGate the bot draws, at the purchase stage: the mini app is a counter
     * like any other, and a customer who has not accepted the rules must not be able to walk round
     * them by opening the app instead of the bot. Admins, as in the bot, are never stopped.
     *
     * @return array{rules: array{text: string, version: int}|null, channels: list<array{title: string, url: ?string}>}|null
     */
    protected function gate(Tenant $tenant, BotUser $user, bool $cached = false): ?array
    {
        if (app(Guards::class)->isAdmin($tenant, (int) $user->telegram_id)) {
            return null;
        }

        return OnboardingGate::payload(OnboardingGate::pending(TelegramSender::bot($tenant), $tenant, $user, OnboardingGate::BUY, $cached));
    }

    /** «📱 احراز شماره»: the refusal for an action whose section needs a number this customer has not shared, or null. */
    protected function phoneRefusal(Tenant $tenant, BotUser $user, string $section)
    {
        if (! PhoneGate::owedFor($tenant, $user, $section)) {
            return null;
        }
        PhoneGate::markBlockedUser($user);
        $payload = PhoneGate::miniAppPayload($tenant);

        return response()->json(['error' => $payload['message'], 'code' => 'phone', 'phone' => $payload], 403);
    }

    /**
     * buy/renew refuse with the gate itself, so the app can show it and retry.
     *
     * `$rulesOnly` for a renewal: the rules are asked of it as in the bot (InvoiceScreen::renewable),
     * the channels are not — a renewal never waited for them, and an existing customer who has left a
     * channel must still be able to keep the service they are paying for.
     */
    protected function gateRefusal(Tenant $tenant, BotUser $user, bool $rulesOnly = false, ?string $section = 'buy')
    {
        // The «📱 احراز شماره» section for this action (null: one the bot never asked a number for).
        if ($section !== null && ($refusal = $this->phoneRefusal($tenant, $user, $section))) {
            return $refusal;
        }

        $gate = $rulesOnly ? $this->rulesGate($tenant, $user) : $this->gate($tenant, $user);

        return $gate === null ? null : response()->json(['error' => 'پیش از خرید، شرایط فروشگاه (قوانین یا عضویت در کانال) را انجام دهید.', 'code' => 'gate', 'gate' => $gate], 403);
    }

    /** The customer is turned away at the door an invite-only shop keeps, or null. */
    protected function inviteRefusal(Tenant $tenant, BotUser $user): ?JsonResponse
    {
        return BuyGate::admitted($tenant, $user)
            ? null
            : response()->json(['error' => BuyGate::REFUSAL, 'code' => 'invite_only'], 403);
    }

    /** The gate with only the rules in it (never a Telegram call), or null. */
    protected function rulesGate(Tenant $tenant, BotUser $user): ?array
    {
        if (app(Guards::class)->isAdmin($tenant, (int) $user->telegram_id) || ! ShopRules::pending($tenant, $user)) {
            return null;
        }
        $config = ShopRules::config($tenant);

        return OnboardingGate::payload(['rules' => ['text' => $config['text'], 'version' => $config['version']], 'channels' => []]);
    }

    /**
     * «✅ پذیرش و ادامه» in the app: accept the rules version that was SHOWN, then report what is left.
     *
     * The version comes from the client because acceptance means «I read this text»: a version that no
     * longer matches is refused rather than recorded, and the app shows the new wording.
     */
    public function rules(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if (ShopRules::pending($tenant, $user)) {
            if ((int) $request->input('version') !== ShopRules::version($tenant)) {
                return response()->json(['error' => 'قوانین به‌روز شده است؛ لطفاً متن جدید را بخوانید.', 'gate' => $this->gate($tenant, $user)], 409);
            }
            ShopRules::accept($user, ShopRules::version($tenant), $tenant);
        }

        $user = $user->fresh() ?? $user;
        $gate = $this->gate($tenant, $user);

        // Through the gate here rather than in the bot: an invite's rewards still owed are paid now.
        if ($gate === null && ($bot = TelegramSender::bot($tenant))) {
            ReferralRewards::settle(new BotContext($bot, $tenant), $user);
        }

        return response()->json(['ok' => true, 'gate' => $gate]);
    }

    // ── admin: the customer menu's own layout ───────────────────────────

    /**
     * The shop's main-menu layout, for the drag-and-drop editor.
     *
     * Admin-only, and the check is here rather than in middleware because the mini-app's auth is a
     * signed initData rather than a session — there is no guard to hang a policy off. `isAdmin` in
     * the `me` payload is a hint for drawing the tab; THIS is the boundary.
     */
    public function menu(Request $request, string $slug)
    {
        if (! $auth = $this->adminAuth($request, $slug)) {
            return $this->denyAdmin($request, $slug);
        }
        [$tenant] = $auth;

        return response()->json($this->menuPayload($tenant));
    }

    /**
     * Save a reordered layout.
     *
     * The body is a client-supplied nesting of ids, so nothing here trusts its shape:
     * MainMenuLayout::normalize() (called inside save) drops unknown ids, removes duplicates and
     * appends any button the payload forgot — which is also what keeps a stale editor from deleting a
     * button the shop gained since the page was loaded.
     *
     * Rows are capped at three buttons because Telegram's inline keyboard is unreadable beyond that
     * on a phone, and the editor is the only place a shop could produce a wider one.
     */
    public function menuSave(Request $request, string $slug)
    {
        if (! $auth = $this->adminAuth($request, $slug)) {
            return $this->denyAdmin($request, $slug);
        }
        [$tenant] = $auth;

        $rows = [];
        foreach ((array) $request->input('rows', []) as $row) {
            $clean = array_values(array_filter(
                array_map(fn ($id) => is_string($id) ? $id : null, is_array($row) ? $row : []),
            ));
            if (count($clean) > MainMenuLayout::PER_ROW) {
                // Refused, not trimmed: a silently dropped third button would vanish from the menu.
                return response()->json(['error' => 'هر ردیف منو حداکثر دو دکمه دارد.', 'code' => 'row_too_long'], 422);
            }
            if ($clean !== []) {
                $rows[] = $clean;
            }
        }

        $styles = [];
        foreach ((array) $request->input('styles', []) as $id => $style) {
            if (is_string($id) && is_string($style)) {
                $styles[$id] = $style;
            }
        }

        $hidden = array_values(array_filter(
            array_map(fn ($id) => is_string($id) ? $id : null, (array) $request->input('hidden', [])),
        ));

        // An empty rows payload would be normalized back into the full default layout, which is a
        // reset the admin did not ask for — refuse it as the malformed request it is.
        if ($rows === []) {
            return response()->json(['error' => 'empty_layout'], 422);
        }

        MainMenuLayout::save($tenant, ['rows' => $rows, 'styles' => $styles, 'hidden' => $hidden]);
        AuditLog::record($tenant->id, 'menu.layout_saved', (int) $auth[1]->telegram_id, $tenant, [
            'rows' => count($rows), 'hidden' => count($hidden), 'via' => 'miniapp',
        ]);

        return response()->json($this->menuPayload($tenant->fresh()));
    }

    /**
     * A reseller's servers, in the order and colour their customers see them — for the app's panel editor.
     *
     * Admin-only like the menu, and only for a reseller's own bot: in a shop's bot the order and colour
     * are the owner's, set on each server (PanelDisplay), and are not this editor's to touch.
     */
    public function menuPanels(Request $request, string $slug)
    {
        if (! $auth = $this->adminAuth($request, $slug)) {
            return $this->denyAdmin($request, $slug);
        }
        [$tenant] = $auth;
        if (! ResellerPricing::appliesTo($tenant)) {
            return response()->json(['error' => 'forbidden'], 403);
        }

        return response()->json($this->panelsPayload($tenant));
    }

    /**
     * Save the reseller's arrangement of servers: the order, and a colour per server.
     *
     * The body names server ids and styles, and nothing in it is trusted: an id that is not one of the
     * servers this bot sells is dropped, a style that is not one of Telegram's three (or «none») is
     * ignored, and a server the body forgot keeps whatever it had. It can only reorder and recolour —
     * never add a server the shop does not sell here (ResellerCatalog::sellablePanels).
     */
    public function menuPanelsSave(Request $request, string $slug)
    {
        if (! $auth = $this->adminAuth($request, $slug)) {
            return $this->denyAdmin($request, $slug);
        }
        [$tenant, $user] = $auth;
        if (! ResellerPricing::appliesTo($tenant)) {
            return response()->json(['error' => 'forbidden'], 403);
        }

        $known = ResellerCatalog::sellablePanels($tenant)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $order = array_values(array_filter((array) $request->input('order', []), fn ($id) => is_int($id) || (is_string($id) && ctype_digit($id))));
        ResellerCatalog::setOrder($tenant, 'panel', array_map('intval', $order), $known);

        foreach ((array) $request->input('styles', []) as $id => $style) {
            if (! is_numeric($id) || ! in_array((int) $id, $known, true)) {
                continue;
            }
            // `default` hands the server back to the shop's own colour.
            ResellerCatalog::setPanelStyle($tenant, (int) $id, match (true) {
                $style === 'default' => null,
                is_string($style) => $style,
                default => null,
            });
        }

        AuditLog::record($tenant->id, 'menu.panels_saved', (int) $user->telegram_id, $tenant, ['servers' => count($known), 'via' => 'miniapp']);

        return response()->json($this->panelsPayload($tenant->fresh()));
    }

    /** @return array{panels: list<array{id:int,name:string,style:string}>, styleLabels: array<string,string>} */
    private function panelsPayload(Tenant $tenant): array
    {
        return [
            'panels' => ResellerCatalog::sellablePanels($tenant)->map(fn (Panel $panel): array => [
                'id' => (int) $panel->id,
                'name' => PremiumEmoji::strip((string) $panel->name),
                // `default` = not chosen, so the shop's colour shows; `none` = chosen: no colour.
                'style' => ResellerCatalog::panelStyle($tenant, (int) $panel->id) ?? 'default',
            ])->values()->all(),
            'styleLabels' => ButtonColor::COLORS,
        ];
    }

    /** The editor's whole state in one object, so a save can answer with the truth it just stored. */
    private function menuPayload(Tenant $tenant): array
    {
        $layout = MainMenuLayout::forTenant($tenant);

        return [
            'rows' => $layout['rows'],
            'styles' => $layout['styles'],
            'hidden' => $layout['hidden'],
            // Built-ins plus the shop's own custom buttons — the editor drags both. Stripped of
            // `<tg-emoji …>` markup: this is a web page, where that tag is not an emoji but four
            // words of text, and a renamed button would print its own markup in the drag editor.
            'labels' => array_map(
                fn (string $label): string => PremiumEmoji::strip($label),
                MainMenuLayout::buttonsFor($tenant),
            ),
            'styleLabels' => MainMenuLayout::STYLE_LABELS,
            // «بازگشت به پیش‌فرض»: the layout a new shop starts with, saved back through menuSave.
            'defaults' => MainMenuLayout::normalize(MainMenuLayout::defaults(), CustomMenuButtons::ids($tenant)),
            'perRow' => MainMenuLayout::PER_ROW,
            'brand' => $tenant->brandName(),
            // False when the shop has switched the mini-app off for customers: the client then runs
            // the editor on its own, with no customer tabs to switch to.
            'offered' => MiniApp::offered($tenant),
        ];
    }

    /** auth(), plus «and this person administers this shop». */
    private function adminAuth(Request $request, string $slug): ?array
    {
        if (! $auth = $this->resolve($request, $slug)) {
            return null;
        }
        [$tenant, $user] = $auth;

        // The bot's menu editor asks for the `settings` scope; an admin limited to e.g. tickets is no editor.
        return app(Guards::class)->admin($tenant, (int) $user->telegram_id, 'settings')->allowed ? [$tenant, $user] : null;
    }

    /** 403, not the customer-facing deny page: this is a permission answer, not a broken session. */
    private function denyAdmin(Request $request, string $slug)
    {
        return response()->json(['error' => 'forbidden'], 403);
    }

    /** Rows per page for the app's own lists. Matches the bot's Pager so the two feel the same. */
    private const PER_PAGE = 20;

    /**
     * Where a service's Telegram Stars subscription stands, for the row on its page: `active`, `resume`
     * (cancelled here, paid month still running), `offer`, or null when there is nothing to show.
     * The same order of checks as the bot's service card, so the two never disagree.
     */
    private static function starSubState(Account $account): ?string
    {
        if (StarSubscriptions::active($account)) {
            return 'active';
        }
        $sub = StarSubscriptions::of($account);
        if (($sub['state'] ?? null) === StarSubscriptions::CANCELED && ($sub['canceled_by'] ?? null) === 'bot'
            && isset($sub['until']) && Carbon::parse($sub['until'])->isFuture()) {
            return 'resume';
        }

        return $account->tenant !== null && StarSubscriptions::offered($account->tenant, $account) ? 'offer' : null;
    }

    /**
     * A digital purchase (a gift card, an account, a store product's delivery) is held in an Account
     * too, with no panel behind it. It is not a service: drawn as one it showed a 0 GB ring and a
     * «تمدید» that can only refuse. It lives in the store's «سفارش‌ها» instead.
     *
     * @return Builder<Account>
     */
    private function ownServices(BotUser $user): Builder
    {
        return Account::where('bot_user_id', $user->id)
            ->where(fn ($q) => $q->whereNotNull('panel_id')->orWhereDoesntHave('order.plan', fn ($p) => $p->where('is_manual', true)));
    }

    /**
     * One page of the customer's services, in the exact shape the client renders.
     *
     * Shared by `me` (the bootstrap) and `services` (load-more) so the two can never drift into
     * disagreeing about a field.
     *
     * @return array{0:Collection,1:bool,2:int} rows, hasMore, total
     */
    private function servicePage(BotUser $user, int $page): array
    {
        $page = max(0, $page);
        $total = $this->ownServices($user)->count();

        $rows = $this->ownServices($user)->with('order.plan', 'tenant', 'panel', 'botUser')->latest('id')
            ->offset($page * self::PER_PAGE)->limit(self::PER_PAGE)->get()
            ->map(fn (Account $a) => [
                'id' => $a->id,
                'label' => trim((string) ($a->meta['label'] ?? '')) ?: $a->external_id,
                // Where it runs: the location it was sold on, else its server — for the server picture,
                // the health banner and «از … به …» on a move.
                'server' => PremiumEmoji::strip((string) ((($lid = (int) ($a->order?->meta['location_id'] ?? 0)) > 0 ? Location::find($lid)?->name : null)
                    ?? $a->panel?->name ?? '')) ?: null,
                // «📝 یادداشت»: the customer's own note on this service.
                'note' => ServicePersonalNote::plain($a),
                // When the panel last reported this service (SyncPanelAccountsJob) — «آخرین به‌روزرسانی».
                'syncedAt' => $a->last_sync_at?->toIso8601String(),
                'syncedAtJ' => Jalali::dateTime($a->last_sync_at, ''),
                'status' => $a->status,
                'expires' => $a->expires_at?->format('Y-m-d'),   // raw (JS computes days-left)
                'expiresJ' => Jalali::date($a->expires_at, ''),   // Jalali label for display
                // Time left as the customer reads it — «۲۰ روز», «۵ ساعت», «کمتر از یک ساعت». The page
                // counted whole calendar days off `expires`, so an hourly plan or a trial ending tonight
                // said «۰ روز» (or «۱ روز») with hours still on the clock. A page cached from before this
                // ignores the field and keeps its old count.
                'left' => ($a->expires_at && $a->expires_at->isFuture()) ? TransferRules::timeLeft($a->expires_at) : null,
                // A service sold as «start after first use» has no end date until the customer first
                // connects. Without this the card showed a bare «—», which reads as missing data on
                // something they just bought rather than as the feature they chose.
                'held' => (bool) ($a->starts_on_first_use && ! $a->expires_at),
                'holdDays' => $a->starts_on_first_use ? (int) ($a->hold_days ?? 0) : null,
                'usedGb' => round($a->used_traffic_bytes / 1073741824, 2),
                // A service sold as «نامحدود (مصرف منصفانه)» never shows its real cap, nor a percentage of it.
                'limitGb' => $a->data_limit_gb && ! $a->isFairUse() ? (float) $a->data_limit_gb : null,
                'fairUse' => $a->isFairUse(),
                'devices' => (int) ($a->ip_limit ?? 0),
                'sub' => BotSubscription::deliveredUrl($a),
                'configs' => LoginCredential::texts(array_values($a->configs ?? []), ConnectAddress::forAccount($a)),
                // One-tap install, the same hand-offs the bot attaches to the subscription message and
                // filtered by the same `branding.install_apps` selection — https install-page URLs,
                // never app schemes (ClientApps::links). Empty with no http sub link to hand off.
                'apps' => ClientApps::links($a),
                // «دریافت کانفیگ‌ها از لینک اشتراک» — offered where the service stores no configs of
                // its own (Sui, Marzneshin, a sublink-only shop) but has a subscription to read them
                // from, and the shop has not switched the list off. See sublinks().
                // available(), not «starts with http»: an adopted service's bot-hosted placeholder is
                // http too and serves nothing.
                'subLinks' => SubscriptionLinks::available($a)
                    && $a->tenant !== null && Switches::enabled($a->tenant, SubscriptionLinks::SWITCH),
                'autoRenew' => (bool) ($a->meta['auto_renew'] ?? false),
                // «⭐ اشتراک ماهانه»: the same three states the bot's service card draws a button for
                // (ServiceScreen) — running, taken back here while the paid month still runs, or offered.
                'starSub' => self::starSubState($a),
                'hasPanel' => $a->panel_id !== null,
                // «🗓 تمدید رزرو شده» (PasarGuard next_plan): what waits behind the running period. While it
                // is set the renew endpoint refuses (NextPlanRenewal::REFUSAL), so the page explains it
                // and says so instead of letting the customer find out from an error.
                'nextPlan' => ($r = NextPlanRenewal::reserved($a)) === null ? null : [
                    'name' => PremiumEmoji::strip((string) ($r['plan_name'] ?? 'پلن')),
                    'text' => NextPlanRenewal::describe($r),
                    'note' => NextPlanRenewal::REFUSAL,
                ],
                // The panel has stopped knowing this account, so every figure on the card is frozen
                // by construction — usage, quota and expiry all come from the panel. The bot's own
                // service screen has said so since v1.32 (ServiceScreen, Ui::accountDot); the mini
                // app kept drawing a healthy «فعال» service that had read 0 GB for weeks.
                'vanished' => $a->hasVanished(),
                // Stamped by SyncPanelAccountsJob; null on panels with no online list.
                'lastConnect' => $a->last_connect_at?->toIso8601String(),
                'lastConnectJ' => Jalali::dateTime($a->last_connect_at, ''),
            ]);

        return [$rows, ($page + 1) * self::PER_PAGE < $total, $total];
    }

    /** @return array{0:Collection,1:bool,2:int} rows, hasMore, total */
    private function transactionPage(BotUser $user, int $page): array
    {
        $page = max(0, $page);
        $total = WalletTransaction::where('bot_user_id', $user->id)->count();

        $rows = WalletTransaction::where('bot_user_id', $user->id)->latest('id')
            ->offset($page * self::PER_PAGE)->limit(self::PER_PAGE)->get()
            ->map(fn ($t) => [
                'amount' => (int) $t->amount,
                'type' => $t->type,
                'desc' => $t->description,
                'date' => Jalali::dateTime($t->created_at, ''),
            ]);

        return [$rows, ($page + 1) * self::PER_PAGE < $total, $total];
    }

    /** Load-more for the services list. */
    public function services(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [, $user] = $auth;
        [$rows, $more, $total] = $this->servicePage($user, (int) $request->input('page', 0));

        return response()->json(['services' => $rows, 'hasMore' => $more, 'total' => $total]);
    }

    /** Load-more for the wallet history. */
    public function transactions(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [, $user] = $auth;
        [$rows, $more, $total] = $this->transactionPage($user, (int) $request->input('page', 0));

        return response()->json(['transactions' => $rows, 'hasMore' => $more, 'total' => $total]);
    }

    /** Browse catalog: servers → categories → plans (prices for this buyer's audience). */
    public function catalog(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        if (! $tenant->switch('sales', true)) {
            return response()->json(['error' => 'فروش موقتاً بسته است.'], 403);
        }
        // The mini app's catalogue is the entry and the plan list in one call.
        Journey::mark($tenant, $user, Journey::BUY_ENTRY);
        Journey::mark($tenant, $user, Journey::PLANS);
        $src = $this->source($tenant);

        $isReseller = $user->activeReseller() !== null;   // trading — see BuyScreen::scope()
        $vis = $isReseller ? ['public', 'reseller_only'] : ['public'];
        // The shop's own eligibility rule, not a fourth hand-written copy of it. This one was
        // missing `shopVisible()` entirely, so the mini app's catalogue kept selling from panels
        // whose «🏪 نمایش در فروشگاه» the seller had switched off — the bot honoured the switch and
        // the mini app did not, on the same shop, at the same moment.
        $sellableIds = ServiceTargets::query($tenant, $user)->pluck('locations.id');

        // A reseller's own choices in their sub-bot: products they do not sell, and the order of
        // servers and products (ResellerCatalog) — the same as the bot's buy menu.
        $hiddenPlans = ResellerCatalog::hiddenPlans($tenant) ?: [0];
        $panels = $src->panels()->where('status', 'active')
            ->whereHas('locations', fn ($l) => $l->whereIn('locations.id', $sellableIds)
                ->whereHas('plans', fn ($p) => $p->where('is_active', true)->whereIn('visibility', $vis)->whereNotIn('plans.id', $hiddenPlans)))
            // The owner's arrangement (PanelOrder) — the same order the bot's buy menu draws.
            ->orderBy('sort_order')->orderBy('id')->get()
            ->pipe(fn ($rows) => ResellerCatalog::ordered($tenant, 'panel', $rows));

        $out = [];
        foreach ($panels as $panel) {
            $plans = Plan::where('is_active', true)->whereIn('visibility', $vis)->whereNotIn('id', $hiddenPlans)
                ->whereHas('locations', fn ($l) => $l->whereIn('locations.id', $sellableIds)->where('panel_id', $panel->id))
                // The info blocks ride along eagerly — one query per relation for the page, not two
                // per plan (InfoBlocks::payload is read for every plan and every category below).
                ->with(['category.infoBlocks', 'locations', 'infoBlocks'])->orderBy('sort_order')->orderBy('id')->get()
                ->pipe(fn ($rows) => ResellerCatalog::ordered($tenant, 'plan', $rows));

            $cats = [];
            foreach ($plans as $p) {
                // «⛔️ اتمام موجودی»: listed as «ناموجود» when the shop shows
                // sold-out plans («نمایش ناموجودها», PlanStock::listable — the bot's rule), dropped
                // otherwise. buy() and checkoutOpen() refuse the sale either way.
                $soldOut = PlanStock::soldOut($p);
                if ($soldOut && ! PlanStock::soldOutListed($tenant)) {
                    continue;
                }
                $cid = $p->category_id ?: 0;
                // Price WITH the panel's location so the displayed price equals what /api/buy charges.
                $loc = $p->locations->first(fn ($l) => (int) $l->panel_id === (int) $panel->id
                    && $sellableIds->contains($l->id));
                $cats[$cid] ??= [
                    // strip(): a category name may carry a `<tg-emoji …>` tag for the bot, which the
                    // page would print raw — the same treatment as panel names and menu labels.
                    'name' => PremiumEmoji::strip((string) ($p->category?->name ?? '—')),
                    'plans' => [],
                    // «❓ سؤال متداول / 💡 نکته / …» on the category — glyphs, not tags; escaped by the page.
                    'blocks' => InfoBlocks::payload($p->category?->infoBlocks ?? []),
                ];
                $cats[$cid]['plans'][] = [
                    'id' => $p->id,
                    'name' => PremiumEmoji::strip((string) $p->name),
                    'gb' => $p->data_limit_gb && ! $p->isFairUse() ? (float) $p->data_limit_gb : null,
                    'fairUse' => $p->isFairUse(),
                    'days' => (int) $p->duration_days,
                    'duration' => $p->durationLabel(),
                    // Simultaneous connections, for the plan's «۳۰ روز اعتبار · یک کاربر» line; 0 = unlimited/unknown.
                    'users' => (int) ($p->ip_limit ?? 0),
                    'price' => app(PricingService::class)->planPrice($p, $loc, $user->activeReseller(), $user),
                    'panel' => (int) $panel->id,
                    'blocks' => InfoBlocks::payload($p->infoBlocks),
                    'soldOut' => $soldOut,
                ];
            }
            if ($cats === []) {
                continue;
            }
            // strip(), like the menu labels above: a panel name may now carry a `<tg-emoji …>`
            // tag, and a web view has no entities to render it with — it would print the markup.
            $out[] = [
                'id' => $panel->id,
                'name' => PremiumEmoji::strip((string) $panel->name),
                'categories' => array_values($cats),
            ];
        }

        return response()->json(['panels' => $out, 'autoSkip' => Switches::enabled($tenant, BuyScreen::AUTO_SKIP_SWITCH)]);
    }

    /**
     * Every config link inside a service's subscription, read now (and cached a few minutes).
     *
     * The mini-app twin of the bot's «🔗 همهٔ لینک‌های ساب». The account is resolved against the
     * caller exactly as qr() does, and the URL fetched is that account's own — the request names an
     * id, never a URL. A panel that is slow, down or answering Clash YAML is an `error` line for the
     * sheet to show, with a 200, because it is an answer about the subscription rather than a failure
     * of this endpoint.
     */
    public function sublinks(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        // A scalar id only: find() given an ARRAY answers a Collection, which is truthy and not an
        // Account — `id[]=1` turned this endpoint into a 500.
        $id = $request->input('id');
        $account = is_scalar($id)
            ? Account::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->find($id)
            : null;
        if (! $account) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }
        if (! Switches::enabled($tenant, SubscriptionLinks::SWITCH)) {
            return response()->json(['error' => 'این قابلیت غیرفعال است.'], 403);
        }

        $result = SubscriptionLinks::forAccount($account);

        return response()->json([
            'links' => array_map(
                fn (string $link, int $i) => ['link' => $link, 'label' => ConfigDelivery::label($link, $i)],
                $result['links'],
                array_keys($result['links']),
            ),
            'message' => $result['links'] === [] ? SubscriptionLinks::message($result['error']) : null,
        ]);
    }

    /** QR PNG (data URI) for a service's subscription link (or first config). */
    public function qr(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        // A scalar id only — `id[]=…` made find() answer a Collection and the next line a 500.
        $id = $request->input('id');
        $account = is_scalar($id) ? Account::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->find($id) : null;
        if (! $account) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }
        $data = BotSubscription::deliveredUrl($account) ?: (LoginCredential::links((array) ($account->configs ?? []))[0] ?? null);
        if (! $data) {
            return response()->json(['error' => 'برای این سرویس لینکی برای نمایش وجود ندارد.'], 404);
        }

        return response()->json(['qr' => 'data:image/png;base64,'.base64_encode(QrService::png($data, 360))]);
    }

    /** The wallet is a rail like any other: switched off, or withheld from this customer, it is off here too. */
    private function walletRefusal(Tenant $tenant, BotUser $user): ?JsonResponse
    {
        return Switches::enabled($tenant, 'payment_wallet') && PaymentKeyboard::allowsRailFor($tenant, $user, 'wallet')
            ? null
            : response()->json(['error' => 'پرداخت از کیف پول در این فروشگاه برای شما در دسترس نیست.'], 403);
    }

    /** Renew a service in-app FROM WALLET (mirrors AutoRenewCommand's atomic charge). */
    public function renew(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        if (! $tenant->switch('renew', true)) {
            return response()->json(['error' => 'تمدید موقتاً غیرفعال است.'], 403);
        }
        if ($refusal = $this->legacyPaymentRefusal($tenant)) {
            return $refusal;
        }
        if ($refusal = $this->gateRefusal($tenant, $user, rulesOnly: true, section: 'renew')) {
            return $refusal;
        }
        if ($refusal = $this->walletRefusal($tenant, $user)) {
            return $refusal;
        }
        $account = Account::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->find(self::scalar($request, 'id'));
        if (! $account) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }
        // A pool-sold (manual) config belongs to no panel, so there is nothing to extend — charging
        // the wallet here would only produce a failed order the seller has to refund by hand.
        if ($account->panel_id === null) {
            return response()->json(['error' => 'این سرویس از انبار محصولات آماده ارائه شده و قابل تمدید خودکار نیست. با پشتیبانی در تماس باشید.'], 422);
        }
        if (NextPlanRenewal::reserved($account) !== null) {
            return response()->json(['error' => NextPlanRenewal::REFUSAL], 422);
        }
        // The rest of the bot's renewal guards (InvoiceScreen::renewable), each of which this endpoint
        // used to charge the wallet straight past: a server the seller closed to renewals, a service
        // the panel has lost, and the shop's «آستانه تمدید» window.
        if ($account->panel && ! $account->panel->renewable()) {
            return response()->json(['error' => 'تمدید روی این سرور در دسترس نیست. برای ادامهٔ سرویس، یک سرویس جدید تهیه کنید یا با پشتیبانی در تماس باشید.'], 422);
        }
        if ($account->hasVanished()) {
            return response()->json(['error' => 'این سرویس روی سرور پیدا نمی‌شود، پس تمدید مشکلی را حل نمی‌کند. از داخل ربات «🔧 عیب‌یابی سرویس» را بزنید.'], 422);
        }
        $window = (int) ($this->source($tenant)->branding['renew_threshold_days'] ?? 0);
        if ($window > 0 && $account->expires_at && $account->expires_at->isFuture()
            && now()->diffInDays($account->expires_at, false) > $window) {
            return response()->json(['error' => "تمدید فقط از {$window} روز مانده به انقضا امکان‌پذیر است."], 422);
        }
        // A renewal already paid and not yet applied: a second one charges again for the same period.
        if ($pending = $account->pendingRenewal()) {
            return response()->json(['error' => "تمدید قبلی این سرویس (کد {$pending->tracking_number}) هنوز اعمال نشده و تا آن موقع تمدید دوباره ممکن نیست. اگر ناموفق مانده، از داخل ربات «🔄 تلاش مجدد» را بزنید یا با پشتیبانی تماس بگیرید."], 422);
        }
        $plan = $account->currentPlan();
        if (! $plan) {
            return response()->json(['error' => 'این سرویس از داخل ربات قابل تمدید است.'], 422);
        }
        // A «بدون انقضا» plan on a service it cannot renew (a lapsed date, a time-only panel): the
        // renewal would move nothing, so the wallet is not charged for it — as at every other checkout.
        if (($why = FixedTerms::renewalRefusal($account, $plan)) !== null) {
            return response()->json(['error' => $why], 422);
        }

        // Same point-of-sale guard the bot's payment screen applies: a lapsed reseller, or one
        // whose credit can't cover the plan's cost, must not be able to sell through the web app
        // either — otherwise the shop runs up debt until the after-the-fact suspend catches it.
        $location = ($account->order?->meta['location_id'] ?? null) ? Location::find($account->order->meta['location_id']) : null;

        if ($block = app(OrderService::class)->resellerSaleBlock($tenant, $plan, 'renew', location: $location)) {
            return response()->json(['error' => $block], 403);
        }

        $price = app(PricingService::class)->planPrice($plan, $location, $user->activeReseller(), $user);

        // What this renewal may spend: the whole wallet for VPN, the paid part for a digital product.
        if ((int) ($user)->wallet_balance < $price) {
            return response()->json(['error' => 'insufficient', 'price' => $price, 'wallet' => (int) ($user)->wallet_balance], 422);
        }

        // ONE renewal per double-tap, and the lock is the whole guard.
        //
        // The bot's instant-wallet rail serialises on the ORDER row and refuses a second confirmed
        // payment against it. Nothing here could do that: every request mints a brand-new order, so
        // two taps a few hundred milliseconds apart — a slow network and an impatient thumb — were
        // two different orders, two wallet debits and two renewals, with nothing anywhere for the
        // second to collide with. The wallet's own row lock stops the balance going negative and
        // that is all it stops.
        $lock = Cache::lock('miniapp:renew:'.$user->id.':'.$account->id, 15);

        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
        }

        $hold = false;
        try {
            // Order + debit + payment must commit together (nested debit = savepoint).
            $order = DB::transaction(function () use ($tenant, $user, $plan, $price, $account, $location) {
                $order = Order::create([
                    'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
                    'type' => 'renew', 'status' => 'pending', 'amount' => $price,
                    'currency' => $tenant->currency ?? 'IRT', 'meta' => [
                        'account_id' => $account->id,
                        'via' => 'miniapp',
                        'location_id' => $location?->id,
                    ],
                ]);
                // The mini-app already returns the new balance; a Telegram «کسر شد» on the same tap
                // is the duplicate the bot checkout also used to send.
                app(WalletService::class)->debit($user, $price, 'purchase', 'Renew '.$order->tracking_number, $order, notify: false);
                Payment::create(['order_id' => $order->id, 'tenant_id' => $tenant->id, 'rail' => 'wallet',
                    'amount' => $price, 'currency' => $tenant->currency ?? 'IRT', 'status' => 'confirmed', 'confirmed_at' => now()]);

                return $order;
            });
            app(OrderService::class)->markPaid($order); // dispatches renew provisioning
            $hold = true;
        } catch (InsufficientWalletBalanceException) {
            // The balance (or, for a digital product, its paid part) moved after the check above: the
            // customer's «not enough», with the figure they can act on — the transaction rolled the order back.
            return response()->json(['error' => 'insufficient', 'price' => $price, 'wallet' => (int) ($user->fresh() ?? $user)->wallet_balance], 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'خطا در تمدید سرویس.'], 500);
        } finally {
            // Success keeps the lock until TTL so a second tap a moment later is still one renew.
            // Failure releases immediately so a genuine retry is not locked out for 15 seconds.
            if (! $hold) {
                $lock->release();
            }
        }

        return response()->json(['ok' => true, 'price' => $price, 'wallet' => (int) $user->fresh()->wallet_balance]);
    }

    /**
     * The plan and the server a NEW sale would be built on, for this buyer — or why there is none.
     *
     * One definition for every mini-app surface that can complete a sale (buy() and the order-based
     * checkout): the same question asked twice is how one of the two ends up selling what the other
     * refuses.
     *
     * @return array{0: Plan, 1: Location}|string the pair, or the refusal to show the customer
     */
    protected function sellableTarget(Tenant $tenant, BotUser $user, int $planId, int $panelId): array|string
    {
        $isReseller = $user->activeReseller() !== null;   // trading — see BuyScreen::scope()
        $vis = $isReseller ? ['public', 'reseller_only'] : ['public'];

        // Plan must be sellable to THIS buyer on an allowed, visible, active panel of the source tenant.
        $plan = Plan::where('is_active', true)->whereIn('visibility', $vis)
            ->whereHas('locations', fn ($l) => $l->whereIn(
                'locations.id',
                ServiceTargets::query($tenant, $user)
                    ->when($panelId, fn ($q) => $q->where('panel_id', $panelId))
                    ->pluck('locations.id'),
            ))
            ->find($planId);
        if (! $plan || ResellerCatalog::isHidden($tenant, (int) $plan->id)) {
            return 'این پلن در دسترس نیست.';
        }
        // On the action as well as the list, as BuyScreen::confirm does: a catalogue the webview
        // cached before the plan ran out still has its «خرید» button.
        if (PlanStock::soldOut($plan)) {
            return 'موجودی این پلن به پایان رسیده است.';
        }

        // The LOCATION had a looser predicate than the plan above it — `sale_enabled` plus an active
        // panel of the source tenant, and nothing about audience, the shop switch or a reseller's
        // hidden panels. So a plan that qualified through one allowed location could be built on a
        // different, disallowed one: the buy picked by `sort_order` across every location of the
        // plan, and a reseller-only or shop-hidden server sitting earlier in that order won.
        //
        // ServiceTargets::forPlan asks the same question for both, through the plan's own relation
        // — which is also what makes the pairing unforgeable. Ordering is the resolver's, so the
        // admin's `sort_order` still decides, as it does in the bot.
        $location = ServiceTargets::forPlan($plan, $tenant, $user)
            ->when($panelId, fn ($q) => $q->where('panel_id', $panelId))
            ->first();
        if (! $location) {
            return 'این پلن در دسترس نیست.';
        }

        return [$plan, $location];
    }

    /** Buy a plan in-app FROM WALLET (panel-first): create order, charge wallet, provision. */
    public function buy(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        if (! $tenant->switch('sales', true)) {
            return response()->json(['error' => 'فروش موقتاً بسته است.'], 403);
        }
        if ($refusal = $this->legacyPaymentRefusal($tenant)) {
            return $refusal;
        }
        // The invite-only door, checked on the action (BuyScreen::sellingOpen).
        if ($refusal = $this->inviteRefusal($tenant, $user) ?? $this->gateRefusal($tenant, $user)) {
            return $refusal;
        }
        $src = $this->source($tenant);

        $target = $this->sellableTarget($tenant, $user, (int) $request->input('plan'), (int) $request->input('panel'));
        if (is_string($target)) {
            return response()->json(['error' => $target], 422);
        }
        [$plan, $location] = $target;

        // See renew(): the reseller credit guard applies to every surface that can complete a sale.
        if ($block = app(OrderService::class)->resellerSaleBlock($tenant, $plan, 'new', location: $location)) {
            return response()->json(['error' => $block], 403);
        }

        $price = app(PricingService::class)->planPrice($plan, $location, $user->activeReseller(), $user);
        // Asked once the price is known: a free plan takes nothing from the wallet, so a closed wallet does not close it.
        if ($price > 0 && ($refusal = $this->walletRefusal($tenant, $user))) {
            return $refusal;
        }
        // A customer carrying an offer is priced BELOW this, so the catalogue figure is the wrong
        // thing to refuse them on: the discount is exactly what would have let them afford it. The
        // real check is the wallet debit inside the transaction, which cannot be fooled; this one
        // is only here to give a clean «insufficient» to somebody who obviously cannot pay.
        $holdsOffer = ReferralGift::pocket($user) !== null;

        if (! $holdsOffer && (int) ($user)->wallet_balance < $price) {
            return response()->json(['error' => 'insufficient', 'price' => $price, 'wallet' => (int) ($user)->wallet_balance], 422);
        }

        // Same guard as renew(), same reason: a double-tapped buy is two orders, two debits and two
        // services, and the second has nothing to collide with.
        $lock = Cache::lock('miniapp:buy:'.$user->id.':'.$plan->id, 15);

        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
        }

        try {
            $order = DB::transaction(function () use ($user, $plan, $location, $tenant) {
                $order = app(OrderService::class)->createNew($user, $plan, $location); // pending; correct price + location meta

                // The same step the bot's checkout runs — the welcome code a referral link gave
                // this customer. Without it the mini-app was
                // the one counter in the shop where a code the customer was promised did nothing,
                // and the price they were charged depended on which screen they bought from.
                app(DiscountEntryScreen::class)->spendPendingOffer($tenant, $user, $order);
                $order->refresh();

                $payment = $order->payments()->create([
                    'tenant_id' => $tenant->id, 'rail' => 'wallet',
                    'amount' => $order->amount, 'currency' => $order->currency, 'status' => 'pending',
                ]);
                app(PaymentManager::class)->forRail('wallet')->createInvoice($payment); // debits wallet + confirms atomically

                return $order->fresh();
            });
            if (! $order->payments()->where('status', 'confirmed')->exists()) {
                // Which it is matters to the customer: «not enough money» is something they can act
                // on, «خطا در پرداخت» is not. Reachable now that a buyer holding an offer skips the
                // pre-check above.
                return (int) ($user->fresh())->wallet_balance < (int) $order->amount
                    ? response()->json(['error' => 'insufficient', 'price' => (int) $order->amount, 'wallet' => (int) ($user->fresh())->wallet_balance], 422)
                    : response()->json(['error' => 'خطا در پرداخت.'], 500);
            }
            app(OrderService::class)->markPaid($order); // dispatches provisioning
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'خطا در خرید سرویس.'], 500);
        } finally {
            $lock->release();
        }

        // The price actually charged, not the catalogue one the check above used.
        // The order's id rides along for the «سفارش ثبت شد» screen, which names the order it confirms.
        return response()->json(['ok' => true, 'order' => (int) $order->id, 'price' => (int) $order->amount, 'wallet' => (int) $user->fresh()->wallet_balance]);
    }

    /**
     * The rails a wallet top-up of this amount can be taken on INSIDE the webview, for this customer:
     * the online ones in the order the shop arranged its invoice, and whether card-to-card is open.
     * Shared by `topup` (which takes the first, or the one the customer picked) and `topupRails` (the
     * picker), so the list a customer is shown is exactly what `topup` will accept.
     *
     * @return array{online: list<string>, card: bool, custom: ?array, limitWhy: ?string}
     */
    private function topupRailOptions(Tenant $tenant, BotUser $user, int $amount, ?Order $hybridFor): array
    {
        $config = $tenant->payment_config ?? [];
        // BOTH gates the bot applies, not just the purchase count: `gateway_after_days` exists to keep
        // freshly created throwaway accounts off the online rails, and a rule enforced on one surface
        // only is not a rule — the mini app would hand the same user the pay URL the bot withheld.
        // Kept in step with BotHandlers::paymentKeyboard().
        $paidCount = Payment::whereHas('order', fn ($q) => $q->where('bot_user_id', $user->id))->where('status', 'confirmed')->count();
        $memberDays = $user->created_at ? $user->created_at->diffInDays(now()) : 0;
        $allowed = $paidCount >= (int) ($tenant->branding['gateway_after_n'] ?? 0)
            && $memberDays >= (int) ($tenant->branding['gateway_after_days'] ?? 0);

        // A per-user hide list set by an admin has to hold here too — and so does «فقط کاربران قابل
        // اعتماد», which a shop can put on its personal gateways (see TrustedCustomers).
        $hidden = $user->meta['hidden_rails'] ?? [];
        // «📏 حداقل و حداکثر مبلغ»: the shop's range for this rail and this customer's group. The first
        // refusal is remembered, so a customer for whom EVERY rail is out of range is told why instead
        // of being sent to the bot with nothing said.
        $limitWhy = null;
        $show = function (string $rail) use ($allowed, $hidden, $tenant, $user, $amount, &$limitWhy): bool {
            if (! $allowed || in_array($rail, $hidden, true) || ! TrustedCustomers::allows($tenant, $user, $rail)) {
                return false;
            }
            if (($why = RailLimits::refusal($tenant, $user, $rail, $amount)) !== null) {
                $limitWhy ??= $why;

                return false;
            }

            return true;
        };

        $gw = $config['gateway']['merchant_id'] ?? $config['gateway']['zarinpal_merchant_id'] ?? '';
        // A shop may have several custom gateways. The webview opens ONE pay URL, so it gets the
        // first the seller arranged — the same one at the top of the bot's invoice.
        $custom = CustomGateways::enabled($tenant)[0] ?? null;

        // Which online rails this shop could actually take the money on.
        $usable = [
            'gateway' => $gw !== '' && $tenant->switch('payment_gateway', true),
            'customgw' => $custom !== null && $tenant->switch('payment_customgw', true),
            // Asked of the same railReady() the bot asks: «any key of Cryptomus is filled» offered it to a shop that had
            // only typed a Tether rate, and every top-up ended in an error with card-to-card never offered.
            'crypto' => PaymentKeyboard::railReady($tenant, 'crypto', buyer: $user) && $tenant->switch('payment_crypto', true),
            'nowpay' => PaymentKeyboard::railReady($tenant, 'nowpay', buyer: $user) && $tenant->switch('payment_nowpay', true),
            'plisio' => PaymentKeyboard::railReady($tenant, 'plisio', buyer: $user) && $tenant->switch('payment_plisio', true),
            // HooshPay's pay page is an https checkout the webview can open. TonPays hands out a
            // Telegram link, which is not a page, so it is not offered here.
            // …and not under HooshPay's floor: the invoice would be refused after the row exists.
            'hooshpay' => PaymentKeyboard::railReady($tenant, 'hooshpay', buyer: $user) && Switches::enabled($tenant, 'payment_hooshpay')
                && $amount >= HooshPayProvider::MIN_AMOUNT,
        ];

        // A provider this server cannot reach is not offered (GatewayHealth keeps a shop's last rail).
        foreach ($usable as $name => $on) {
            if ($on && GatewayHealth::hides($tenant, $name, $user)) {
                $usable[$name] = false;
            }
        }

        // …and WHICH ONE, in the order the shop arranged its invoice. This used to be a fixed
        // match() that always reached for the gateway first, so «ترتیب روش‌های پرداخت» — a setting
        // whose whole point is that the first rail is a commercial decision — was silently ignored
        // on this surface. The two gates above go to some trouble to keep the mini app in step with
        // the bot; the choice of rail has to be in step too, or a shop that deliberately leads with
        // crypto still hands its webview customers the bank.
        $online = [];
        foreach (PaymentKeyboard::railOrder($tenant) as $candidate) {
            if ($hybridFor && ! PaymentKeyboard::hybridAllows($tenant, new Order(['meta' => ['hybrid' => true]]), $candidate)) {
                continue;
            }
            if (($usable[$candidate] ?? false) && $show($candidate)) {
                $online[] = $candidate;
            }
        }

        // Card-to-card completes in-app too (the card, then a receipt upload). An ACTIVE card — one the
        // seller has not paused. Read through BankCards, which also carries the legacy single-card
        // migration, so the webview and the bot agree on what is offered. The same per-person gates the
        // bot's invoice asks: the hide list and, when the shop keeps card-to-card for trusted
        // customers, trust. Without this the webview handed out the card number the bot had just withheld.
        // …and a card kept for what this money is for: the open invoice, or the wallet itself.
        $hasCard = ($hybridFor
            ? BankCards::forOrder($tenant, $hybridFor)
            : BankCards::forBuyer($tenant, $user)) !== [];
        $cardOffered = $tenant->switch('payment_card', true) && $hasCard && PaymentKeyboard::allowsRailFor($tenant, $user, 'card');
        $cardLimit = $cardOffered ? RailLimits::refusal($tenant, $user, 'card', $amount) : null;
        if ($cardLimit !== null) {
            $limitWhy ??= $cardLimit;
        }
        $cardHybridOk = ! $hybridFor || PaymentKeyboard::hybridAllows($tenant, new Order(['meta' => ['hybrid' => true]]), 'card');

        return ['online' => $online, 'card' => $cardOffered && $cardLimit === null && $cardHybridOk, 'custom' => $custom, 'limitWhy' => $limitWhy];
    }

    /**
     * «روش پرداخت»: every rail this customer may top up this amount with, in the order the shop
     * arranged its invoice — the ones the webview completes (`inApp`), and the bot-only ones
     * (TonPays, Variza, CubePay, Stars), which `topup` hands to the bot's invoice.
     * Nothing is created here.
     */
    public function topupRails(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $amount = (int) Num::intOrNull(self::text($request, 'amount'));
        if ($amount < 10000 || $amount > 50000000) {
            return response()->json(['error' => 'مبلغ نامعتبر است (حداقل ۱۰٬۰۰۰ تومان).'], 422);
        }
        // With «پرداخت در ربات» on, every rail is picked in the bot: the app has nothing to list.
        if (Switches::enabled($tenant, MiniApp::PAY_IN_BOT)) {
            return response()->json(['ok' => true, 'payInBot' => true, 'amount' => $amount, 'rails' => []]);
        }

        $options = $this->topupRailOptions($tenant, $user, $amount, null);
        $inApp = [...$options['online'], ...($options['card'] ? ['card'] : [])];
        $bot = $tenant->bot_username ? TopUpHandoff::botRailsFor($tenant, $user, $amount) : [];
        $rails = [];
        foreach (PaymentKeyboard::railOrder($tenant) as $rail) {
            if (in_array($rail, $inApp, true) || in_array($rail, $bot, true)) {
                $rails[] = [
                    'rail' => $rail,
                    'label' => $rail === 'customgw' && $options['custom'] !== null ? CustomGateways::label($options['custom']) : (PaymentKeyboard::RAIL_LABELS[$rail] ?? $rail),
                    'inApp' => in_array($rail, $inApp, true),
                ];
            }
        }

        $error = null;
        if ($rails === []) {
            $range = TopUpHandoff::rangeText($tenant, $user);
            $error = $options['limitWhy'] !== null
                ? ($range !== null ? 'این مبلغ با هیچ‌کدام از روش‌های پرداخت فروشگاه مجاز نیست. مبلغ مجاز شارژ: '.$range.'.' : $options['limitWhy'])
                : null;
        }

        return response()->json(['ok' => true, 'payInBot' => false, 'amount' => $amount, 'rails' => $rails, 'error' => $error]);
    }

    /** A rail's name in a sentence — its label without the leading emoji. */
    private static function railLabel(string $rail): string
    {
        return trim((string) preg_replace('/^\S+\s+/u', '', PaymentKeyboard::RAIL_LABELS[$rail] ?? $rail));
    }

    /** Wallet top-up: if an online rail is configured, return its pay URL to open in-app; else the client opens the bot (card/receipt). */
    public function topup(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        if ($refusal = $this->phoneRefusal($tenant, $user, 'topup')) {
            return $refusal;
        }

        // normalize() first: a Persian keyboard types «۵۰۰۰۰», and a byte-wise \D deletes those digits whole.
        // «پرداخت ترکیبی»: with `order`, this top-up exists only to cover one open invoice's shortfall,
        // and the invoice is paid from the wallet the moment it is credited (OrderService::settleHybrid).
        $hybridFor = null;
        if (self::scalar($request, 'order') !== null) {
            $hybridFor = $this->hybridInvoice($tenant, $user, self::scalar($request, 'order'));
            if ($hybridFor instanceof JsonResponse) {
                return $hybridFor;
            }
            $amount = max(0, (int) $hybridFor->amount - (int) ($user)->wallet_balance);
        } else {
            $amount = (int) Num::intOrNull(self::text($request, 'amount'));
            if ($amount < 10000 || $amount > 50000000) {
                return response()->json(['error' => 'مبلغ نامعتبر است (حداقل ۱۰٬۰۰۰ تومان).'], 422);
            }
        }

        if (Switches::enabled($tenant, MiniApp::PAY_IN_BOT)) {
            $payload = $hybridFor ? MiniAppInvoice::paymentPayload($hybridFor) : TopUpHandoff::payload($amount);

            return response()->json([
                'handoff' => true, 'botLink' => MiniApp::botLink($tenant, $payload), 'payload' => $payload, 'amount' => $amount,
                'message' => 'روش پرداخت را داخل ربات انتخاب کنید.',
            ]);
        }

        // Only online rails and card-to-card complete inside a webview; the rest need the bot.
        $options = $this->topupRailOptions($tenant, $user, $amount, $hybridFor);
        $custom = $options['custom'];
        $limitWhy = $options['limitWhy'];
        // «روش پرداخت»: the rail the customer picked from `topupRails`, or none — then the first the
        // shop arranged, as before. A bot-only rail is handed to the bot's invoice for this amount.
        $chosen = self::text($request, 'rail') ?: null;
        if ($chosen !== null) {
            if (in_array($chosen, TopUpHandoff::BOT_ONLY, true) && ! $hybridFor
                && in_array($chosen, TopUpHandoff::botRailsFor($tenant, $user, $amount), true)
                && ($link = TopUpHandoff::link($tenant, $amount)) !== null) {
                return response()->json([
                    'handoff' => true, 'botLink' => $link, 'payload' => TopUpHandoff::payload($amount), 'amount' => $amount, 'rail' => $chosen,
                    'message' => 'پرداخت با '.self::railLabel($chosen).' داخل ربات انجام می‌شود.',
                ]);
            }
            if (! in_array($chosen, $options['online'], true) && ! ($chosen === 'card' && $options['card'])) {
                return response()->json(['error' => 'این روش پرداخت برای این مبلغ در دسترس نیست؛ روش دیگری انتخاب کن.', 'code' => 'rail'], 422);
            }
        }
        $rail = $chosen === null ? ($options['online'][0] ?? null) : (in_array($chosen, $options['online'], true) ? $chosen : null);
        // 1) Online rail → return a pay URL the webview can open directly.
        if ($rail) {
            try {
                $order = $hybridFor ? app(BuyScreen::class)->hybridTopUpFor($tenant, $hybridFor, $amount) : $this->newTopupOrder($tenant, $user, $amount);
                // Base + the customer's share of the gateway fee (RailSurcharge — the one place that
                // total is computed). The wallet is credited the base; see OrderService.
                $payment = $order->payments()->create(RailSurcharge::payableFor($order, $rail) + [
                    'tenant_id' => $tenant->id, 'rail' => $rail, 'currency' => $order->currency, 'status' => 'pending',
                    // Which gateway took it, for the same reason the bot records it: the shop's list
                    // may change while the customer is still on their bank's page.
                    'payload' => $rail === 'customgw' ? ['gw' => $custom['id']] : null,
                ]);
                $invoice = app(PaymentManager::class)->forRail($rail)->createInvoice($payment);
            } catch (\Throwable $e) {
                report($e);

                return response()->json(['redirect' => true]);
            }

            return ($invoice->payUrl ?? null)
                ? response()->json([
                    'ok' => true, 'payUrl' => $invoice->payUrl, 'amount' => $amount,
                    'fee' => (int) ($payment->surcharge_amount ?? 0), 'total' => (int) $payment->amount,
                    // What the gateway's own page will ask for (HooshPay's fee_mode buyer/split adds to it).
                    'payable' => (int) ($invoice->raw['payable_amount'] ?? 0),
                    'cashback' => app(PaymentCashbackService::class)->preview($tenant, $rail, $amount, ($hybridFor ? PaymentCashbackService::PURCHASE : PaymentCashbackService::TOPUP))['amount'] ?? 0,
                ] + $this->hybridPayload($hybridFor, $user, $order))
                : response()->json(['redirect' => true]);
        }

        // 2) Card-to-card → complete IN-APP: show the card, then accept a receipt upload (/api/receipt).
        if ($options['card'] && ($chosen === null || $chosen === 'card')) {
            try {
                $order = $hybridFor ? app(BuyScreen::class)->hybridTopUpFor($tenant, $hybridFor, $amount) : $this->newTopupOrder($tenant, $user, $amount);
                $payment = $order->payments()->create([
                    'tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => $amount, 'currency' => $order->currency, 'status' => 'pending',
                ]);
                $invoice = app(PaymentManager::class)->forRail('card')->createInvoice($payment);
            } catch (\Throwable $e) {
                report($e);

                return response()->json(['redirect' => true]);
            }

            // What the bank must receive — the invoice's figure, not the one typed. With «مبلغ دقیق»
            // on, the invoice carries a unique offset (250,347 for a 250,000 top-up), and a sheet that
            // headlined the round figure sent customers to pay exactly the amount nobody could match.
            // In Rial as well, for the same reason the bot's copy button is: the bank app asks for
            // Rial, and a Toman figure pasted there pays a tenth.
            $payable = (int) $invoice->amount;

            return response()->json([
                'ok' => true, 'card' => true, 'paymentId' => $payment->id,
                // The shop's own card-to-card wording — the same BotText the bot's invoice uses —
                // with the Telegram-only emoji markup reduced to glyphs a browser can show.
                'amount' => $payable,
                'exact' => $payable !== (int) $amount,
                'amountRial' => $order->currency === 'IRT' ? $payable * 10 : null,
                'instructions' => PremiumEmoji::strip(PremiumEmoji::expand((string) $invoice->instructions, PremiumEmoji::library($tenant))),
                // Handed over as a value rather than fished out of the text: a seller's rewording can
                // move or drop the number, and the copy button must not go with it.
                'cardNumber' => (string) ($payment->fresh()?->payload['card_number'] ?? ''),
                'cashback' => app(PaymentCashbackService::class)->preview($tenant, 'card', $amount, ($hybridFor ? PaymentCashbackService::PURCHASE : PaymentCashbackService::TOPUP))['amount'] ?? 0,
            ] + $this->hybridPayload($hybridFor, $user, $order));
        }

        // A split payment the app cannot take in-app is NOT handed to the bot as a plain top-up: that
        // credit would sit in the wallet with nothing pointing it at the invoice. Say so; the app then
        // offers the plain top-up of the whole amount, or the bot.
        if ($hybridFor) {
            return response()->json([
                'error' => 'پرداخت ترکیبی این فاکتور از داخل مینی‌اپ ممکن نیست؛ کیف پول را شارژ کنید و سپس پرداخت را بزنید.',
                'code' => 'hybrid_unavailable', 'short' => $amount,
                'order' => MiniAppInvoice::view($hybridFor, $user),
            ], 422);
        }

        // 3a) Everything the shop offers is out of range for this amount → say so (nothing was created).
        if ($limitWhy !== null) {
            // …unless a rail only the BOT serves (TonPays, Variza, CubePay, Stars) takes
            // this amount: then the customer is handed to the bot's invoice for it, not to a dead end.
            $link = TopUpHandoff::botRailsFor($tenant, $user, $amount) !== [] ? TopUpHandoff::link($tenant, $amount) : null;
            if ($link !== null) {
                return response()->json([
                    'handoff' => true, 'botLink' => $link, 'payload' => TopUpHandoff::payload($amount), 'amount' => $amount,
                    'message' => 'این مبلغ را از داخل ربات پرداخت کنید.',
                ]);
            }

            // Nothing anywhere takes it: say what WOULD be taken, across every rail.
            $range = TopUpHandoff::rangeText($tenant, $user);

            return response()->json(['error' => $range !== null ? 'این مبلغ با هیچ‌کدام از روش‌های پرداخت فروشگاه مجاز نیست. مبلغ مجاز شارژ: '.$range.'.' : $limitWhy], 422);
        }

        // 3) Nothing usable → let the client open the bot, on the invoice for this amount.
        return response()->json(['redirect' => true, 'payload' => TopUpHandoff::payload($amount)]);
    }

    private function legacyPaymentRefusal(Tenant $tenant): ?JsonResponse
    {
        if (! Switches::enabled($tenant, MiniApp::PAY_IN_BOT)) {
            return null;
        }

        return response()->json([
            'error' => 'پرداخت این فروشگاه در ربات انجام می‌شود. مینی‌اپ را دوباره باز کنید و ادامه دهید.',
            'code' => 'payment_in_bot',
        ], 409);
    }

    /**
     * The open mini-app invoice a split payment would cover — or the refusal, as the bot's
     * BuyScreen::hybrid() refuses: the shop's split-payment switch and rail list, the wallet rail, a
     * price or a code that moved (the shortfall must be computed on today's total), and a wallet that
     * already covers it or holds nothing (then it is a plain payment or a plain top-up, not a split).
     */
    private function hybridInvoice(Tenant $tenant, BotUser $user, int|string $id): Order|JsonResponse
    {
        $order = Order::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->where('status', 'pending')->find($id);
        if (! $order || ! MiniAppInvoice::minted($order) || ($order->meta['wallet_topup'] ?? false)) {
            return response()->json(['error' => 'این فاکتور دیگر باز نیست.', 'code' => 'closed'], 404);
        }
        if (! Switches::enabled($tenant, 'payment_wallet')
            || ! Switches::enabled($tenant, PaymentKeyboard::HYBRID_SWITCH)
            || ! PaymentKeyboard::hybridAvailable($tenant, $user, $order)) {
            return response()->json(['error' => 'پرداخت ترکیبی در این فروشگاه فعال نیست؛ کیف پول را شارژ کنید و دوباره پرداخت را بزنید.', 'code' => 'hybrid_off'], 403);
        }
        if (OrderPricing::followCatalogue($order) || OrderPricing::dropOutOfScopeDiscount($order)) {
            return response()->json(['error' => 'مبلغ این فاکتور تغییر کرده است.', 'code' => 'price_changed', 'order' => MiniAppInvoice::view($order->refresh(), $user)], 409);
        }
        $balance = (int) ($user)->wallet_balance;
        if ($balance >= (int) $order->amount) {
            return response()->json(['error' => 'موجودی کیف پول برای این فاکتور کافی است.', 'code' => 'covered', 'order' => MiniAppInvoice::view($order, $user)], 409);
        }
        if ($balance <= 0) {
            return response()->json(['error' => 'کیف پول خالی است؛ مبلغ کامل فاکتور را شارژ کنید.', 'code' => 'empty_wallet', 'order' => MiniAppInvoice::view($order, $user)], 409);
        }

        return $order;
    }

    /** @return array<string, mixed> what a split-payment answer adds: the invoice it will pay, and its top-up */
    private function hybridPayload(?Order $invoice, BotUser $user, Order $topup): array
    {
        return $invoice === null ? [] : [
            'hybrid' => true,
            'topup' => (int) $topup->id,
            'order' => MiniAppInvoice::view($invoice->refresh(), $user),
        ];
    }

    private function newTopupOrder(Tenant $tenant, BotUser $user, int $amount): Order
    {
        return Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => null,
            'type' => 'topup', 'status' => 'pending', 'amount' => $amount,
            'currency' => $tenant->currency ?? 'IRT', 'meta' => ['wallet_topup' => true, 'via' => 'miniapp'],
        ]);
    }

    /** Mini-app card receipt upload: attach to the pending card payment and notify admins for approval. */
    public function receipt(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $payment = Payment::where('tenant_id', $tenant->id)->where('rail', 'card')->where('status', 'pending')
            ->whereHas('order', fn ($q) => $q->where('bot_user_id', $user->id))
            ->find((int) $request->input('payment'));
        if (! $payment) {
            return response()->json(['error' => 'پرداختی برای این رسید یافت نشد.'], 404);
        }

        // The rule the bot's receipt path asks too: a card rail the shop has since kept for trusted
        // customers (or hidden from this person) takes no new receipt. See acceptsReceiptFor().
        if (! PaymentKeyboard::acceptsReceiptFor($tenant, $user, $payment)) {
            return response()->json(['error' => PaymentKeyboard::receiptRefusal($tenant, $user, $payment)], 403);
        }

        $request->validate(['receipt' => 'required|image|max:8192']); // ≤ 8 MB
        $file = $request->file('receipt');

        $hash = hash('sha256', $tenant->id.':'.hash_file('sha256', $file->getRealPath()));
        $holder = ReceiptReuse::holder($tenant->id, $hash, $payment->id);

        // The customer's own receipt again — the bot's receipt path explains why this is not fraud.
        if ($holder && (int) $holder->order?->bot_user_id === (int) $user->id
            && ($holder->status === 'pending' || $holder->confirmed_at?->gt(now()->subMinutes(ReceiptReuse::LATE_MINUTES)))) {
            return response()->json($holder->status === 'confirmed'
                ? ['ok' => true, 'already' => 'paid', 'message' => 'این رسید مال پرداختی است که قبلاً تأیید شده؛ برای همین خرید دوباره پول نفرست.']
                : ['ok' => true, 'already' => 'filed', 'message' => 'این رسید قبلاً برای سفارش دیگری فرستاده شده و منتظر بررسی است؛ نیازی به فرستادن دوباره نیست.']);
        }

        if ($holder && $holder->status === 'confirmed') {
            ReceiptNotice::sendDuplicate($tenant, $payment, $user, $file->getRealPath(), true);

            return response()->json(['error' => 'این رسید قبلاً استفاده شده است.'], 422);
        }

        $path = $file->store("receipts/{$tenant->id}");
        $payment->update([
            'receipt_path' => $path,
            'receipt_hash' => $hash,
            'payload' => array_merge($payment->payload ?? [], ['receipt_via' => 'miniapp', 'receipt_at' => now()->toIso8601String()]),
        ]);

        Journey::event('payment.submitted', [
            'tenant_id' => (int) $payment->tenant_id, 'payment_id' => (int) $payment->id,
            'order_id' => (int) $payment->order_id, 'rail' => (string) $payment->rail,
            'expected_amount' => (int) ($payment->expected_amount ?? $payment->amount), 'via' => 'miniapp',
        ]);

        ReceiptNotice::send($tenant, $payment->fresh(), Storage::path($path), $user);

        return response()->json(['ok' => true]);
    }

    /** Config-management actions on the user's OWN service (no payment): rename/revoke/autorenew/delete. */
    public function service(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        $account = Account::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->with('panel')->find(self::scalar($request, 'id'));
        if (! $account) {
            return response()->json(['error' => 'سرویس یافت نشد.'], 404);
        }
        $op = self::text($request, 'op');

        try {
            switch ($op) {
                case 'rename':
                    $account->update(['meta' => array_merge($account->meta ?? [], ['label' => mb_substr(trim(self::text($request, 'value')), 0, 40)])]);
                    break;

                case 'autorenew':
                    $on = ! (bool) ($account->meta['auto_renew'] ?? false);
                    // Switching it ON asks what the bot's toggle asks (ServiceScreen::switchAutoRenewOn):
                    // one renewal path at a time, and a service the cron could actually renew. Off is
                    // always allowed.
                    if ($on && StarSubscriptions::active($account)) {
                        return response()->json(['error' => 'این سرویس با اشتراک ماهانه استارز تمدید می‌شود؛ برای تمدید از کیف پول، اول آن اشتراک را لغو کنید.'], 422);
                    }
                    if ($on && FixedTerms::neverAutoRenews($account)) {
                        return response()->json(['error' => FixedTerms::NO_AUTO_RENEW_TIMELESS], 422);
                    }
                    if ($on && ($account->panel === null || ! $account->panel->renewable() || FixedTerms::renewalRefusal($account) !== null)) {
                        return response()->json(['error' => 'تمدید این سرویس فعلاً ممکن نیست، برای همین تمدید خودکار هم برایش روشن نمی‌شود.'], 422);
                    }
                    if ($on && (! Switches::enabled($tenant, 'payment_wallet') || ! PaymentKeyboard::allowsRailFor($tenant, $user, 'wallet'))) {
                        return response()->json(['error' => 'پرداخت از کیف پول در حال حاضر برای شما فعال نیست، برای همین تمدید خودکار روشن نمی‌شود.'], 422);
                    }
                    $account->update(['meta' => array_merge($account->meta ?? [], ['auto_renew' => $on])]);

                    return response()->json(['ok' => true, 'autoRenew' => $on]);

                case 'revoke':
                    if (! $account->panel) {
                        return response()->json(['error' => 'این سرویس روی پنل نیست و لینکش قابل تعویض نیست.'], 422);
                    }
                    if (! $account->panel->controlsRunningAccounts()) {
                        return response()->json(['error' => 'روی این نوع سرویس، تعویض رمز از اینجا ممکن نیست. از پشتیبانی بخواهید.'], 422);
                    }
                    // The shop's «سقف تعویض لینک در ماه», counted from the same `meta.revokes` stamps
                    // the bot's rotation leaves (ServiceScreen::revokeBudget) — so the cap cannot be
                    // walked round from the web, and a rotation here counts against the bot's too.
                    $cap = max(0, (int) ($this->source($tenant)->branding['max_revokes_month'] ?? 0));
                    $stamps = array_values(array_filter(
                        is_array($account->meta['revokes'] ?? null) ? $account->meta['revokes'] : [],
                        function ($stamp): bool {
                            try {
                                return is_string($stamp) && Carbon::parse($stamp)->gt(now()->subDays(30));
                            } catch (\Throwable) {
                                return false;
                            }
                        },
                    ));
                    if ($cap > 0 && count($stamps) >= $cap) {
                        return response()->json(['error' => 'شما در ۳۰ روز گذشته به سقف '.Num::persian((string) $cap).' بار تعویض لینک این سرویس رسیده‌اید. اگر لینکتان لو رفته، به پشتیبانی بگویید.'], 422);
                    }
                    $r = app(PanelAdapterFactory::class)->make($account->panel)->revokeSubscription($account->external_id);
                    $url = ($r->subscriptionUrl && str_starts_with($r->subscriptionUrl, 'http'))
                        ? $r->subscriptionUrl : $account->subscription_url;
                    $account->update([
                        // Stamped only once the rotation happened: a failed one costs no turn. The
                        // replaced link is kept so it can still be traced — see LinkTrace.
                        'meta' => LinkTrace::rememberReplaced(
                            array_merge($account->meta ?? [], ['revokes' => [...$stamps, now()->toDateTimeString()]]),
                            $account->subscription_url,
                            $url,
                        ),
                        // A Hiddify rotation renames the account (its uuid is the credential), so the
                        // new external id has to be stored with the new link.
                        'external_id' => $r->externalId ?: $account->external_id,
                        'subscription_url' => $url,
                        'configs' => $r->configs ?: $account->configs,
                    ]);
                    break;

                case 'delete':
                    // A refund request waiting on this service: deleting it detaches the account, and
                    // the unused share can no longer be measured — see ServiceScreen::awaitingRefund.
                    if (RefundRequests::existing($account)?->isPending()) {
                        return response()->json([
                            'error' => 'برای این سرویس درخواست بازگشت وجه ثبت شده و در انتظار بررسی است؛ تا تعیین نتیجه قابل حذف نیست.',
                        ], 409);
                    }
                    // An order holding money for this service (a renewal receipt waiting, a paid
                    // top-up being built) looks it up by id when it runs — see MoneyInFlight.
                    if ($inFlight = MoneyInFlight::orderFor($account)) {
                        return response()->json([
                            'error' => MoneyInFlight::shortRefusal($inFlight),
                            'inFlight' => true,
                        ], 409);
                    }
                    if ($account->panel) {
                        try {
                            // Only what the bot built there — see Account::builtByBot().
                            $account->deleteOnPanel();
                        } catch (\Throwable $e) {
                            report($e);
                            PanelLeftovers::remember($account, 'customer:miniapp', $e);
                        }
                    }
                    MoneyInFlight::recordDeletion($account, 'customer:miniapp', (int) $user->telegram_id, 'customer deleted it from the mini app');
                    $account->delete();

                    return response()->json(['ok' => true, 'deleted' => true]);

                default:
                    return response()->json(['error' => 'درخواست نامعتبر است.'], 400);
            }
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'انجام این عملیات ممکن نشد. بعداً دوباره تلاش کنید.'], 500);
        }

        return response()->json(['ok' => true, 'service' => [
            'id' => $account->id, 'sub' => BotSubscription::deliveredUrl($account),
            'configs' => LoginCredential::texts(array_values($account->configs ?? []), ConnectAddress::forAccount($account)),
        ]]);
    }

    /** Wallet ops that move existing balance only (no external payment): gift redeem, transfer. */
    public function wallet(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        $op = self::text($request, 'op');

        if ($op === 'gift') {
            return $this->redeemGift($tenant, $user, trim(self::text($request, 'code')));
        }
        if ($op === 'transfer') {
            // Optional biometric confirmation (Support\MiniAppBiometric): refused BEFORE anything moves.
            if ($refusal = MiniAppBiometric::refusal($tenant, $user, $request)) {
                return response()->json($refusal, 403);
            }

            return $this->transfer($tenant, $user, self::text($request, 'to'), (int) preg_replace('/\D+/', '', Num::normalize(self::text($request, 'amount'))));
        }

        return response()->json(['error' => 'درخواست نامعتبر است.'], 400);
    }

    private function redeemGift(Tenant $tenant, BotUser $user, string $code)
    {
        $src = $this->source($tenant);
        // The bot's limit on wrong codes, shared: one count per person, whichever door they knock on.
        if (GiftClaim::guessingBlocked($src, $user)) {
            return response()->json(['error' => GiftClaim::BLOCKED_TEXT], 429);
        }
        $gift = GiftClaim::find($src, $code);
        if (! $gift) {
            GiftClaim::recordMiss($src, $user);

            return response()->json(['error' => 'کد هدیه نامعتبر یا منقضی است.'], 422);
        }

        // The claim itself is GiftClaim's — this used to be a hand-copied twin of the bot's
        // transaction, under a comment claiming the two were the same, and the family-wide
        // one-per-person rule would have had to be remembered twice.
        // The credit rides inside the claim: credited after it, a credit that threw spent the use.
        $credited = 0;
        try {
            $result = GiftClaim::claim($gift, $user, $src, function (GiftCode $locked) use ($user, $code, &$credited): void {
                $credited = (int) $locked->amount;
                app(WalletService::class)->credit($user, $credited, 'topup', "Gift {$code}");
            });
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'ثبت این کد هدیه الان ممکن نشد و کد شما مصرف نشد. کمی بعد دوباره امتحان کنید.'], 503);
        }

        if ($result === GiftClaim::FULL) {
            return response()->json(['error' => 'ظرفیت این کد تکمیل شده است.'], 422);
        }
        if ($result === GiftClaim::USED) {
            return response()->json(['error' => 'قبلاً از این کد استفاده کرده‌اید.'], 422);
        }

        return response()->json(['ok' => true, 'amount' => $credited, 'wallet' => (int) $user->fresh()->wallet_balance]);
    }

    private function transfer(Tenant $tenant, BotUser $from, $toTelegramId, int $amount)
    {
        $toId = (int) preg_replace('/\D+/', '', Num::normalize((string) $toTelegramId));
        if ($amount <= 0 || $toId <= 0) {
            return response()->json(['error' => 'مبلغ یا شناسه نامعتبر است.'], 422);
        }
        $to = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $toId)->first();
        if (! $to) {
            return response()->json(['error' => 'کاربر مقصد یافت نشد (باید ربات را استارت کرده باشد).'], 422);
        }
        // Same guard as renew()/buy(): the wallet's row lock stops an overdraft and nothing else, so
        // two taps of a PARTIAL transfer were two transfers. One transfer per customer at a time,
        // and the same transfer repeated within a few seconds is the second tap, not a new request.
        $lock = Cache::lock('miniapp:transfer:'.$from->id, 15);

        if (! $lock->get()) {
            return response()->json(['error' => 'درخواست قبلی شما در حال انجام است.'], 429);
        }

        $recent = 'miniapp:transfer:recent:'.$from->id.':'.$to->id.':'.$amount;
        try {
            if (Cache::has($recent)) {
                return response()->json(['error' => 'این انتقال لحظاتی پیش انجام شد. برای تکرار آن چند ثانیه صبر کنید.'], 429);
            }
            if ((int) $from->fresh()->wallet_balance < $amount) {
                return response()->json(['error' => 'موجودی کافی نیست.'], 422);
            }

            app(WalletService::class)->transfer($from, $to, $amount);
            Cache::put($recent, true, 15);
        } catch (InsufficientWalletBalanceException) {
            return response()->json(['error' => 'موجودی کافی نیست.'], 422);
        } catch (WalletException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'انتقال انجام نشد. لطفاً کمی بعد دوباره تلاش کنید.'], 500);
        } finally {
            $lock->release();
        }

        return response()->json(['ok' => true, 'wallet' => (int) $from->fresh()->wallet_balance]);
    }

    protected function deny(Request $request, string $slug)
    {
        // Distinguish "no bot user yet" from a bad signature for a friendlier client message.
        if ($this->phoneLocked !== null) {
            $payload = PhoneGate::miniAppPayload($this->phoneLocked);

            return response()->json(['error' => $payload['message'], 'code' => 'phone', 'phone' => $payload], 403);
        }
        $tenant = Tenant::where('slug', $slug)->first();
        // …and a shop that is switched off from both: «/start را بزنید» sends the customer to a bot
        // that will not answer. See resolve().
        if ($tenant && ! $tenant->isOperational()) {
            return response()->json(['error' => 'این فروشگاه در حال حاضر فعال نیست.', 'code' => 'inactive'], 403);
        }
        if ($tenant && $tenant->bot_token) {
            $d = TelegramWebAppAuth::validate(self::text($request, 'initData'), (string) $tenant->bot_token);
            if ($d && ! empty($d['user']['id'])) {
                return response()->json(['error' => 'no_user'], 404);
            }
        }

        return response()->json(['error' => 'auth_failed'], 401);
    }

    // ── tickets (support) ─────────────────────────────────────────────────

    /** The five the reaction picker draws (the «ReactionPicker» design). A stored reaction outside them still shows. */
    protected const REACTIONS = ['👍', '🙏', '💚', '🎉', '😕'];

    /** The user's tickets with unread (admin) counts. */
    public function tickets(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $page = max(0, (int) $request->input('page', 0));
        $total = Ticket::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->count();
        $tickets = Ticket::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)
            ->withCount(['messages as unread' => fn ($q) => $q->forCustomer()->where('sender', 'admin')->whereNull('read_at')])
            ->latest('last_message_at')
            ->offset($page * self::PER_PAGE)->limit(self::PER_PAGE)->get();

        return response()->json([
            'uid' => (string) $user->telegram_id,
            // Non-null when the shop has switched tickets off: the app shows this instead of «تیکت جدید».
            'closedReason' => SupportScreen::ticketsOffReason($tenant),
            'hasMore' => ($page + 1) * self::PER_PAGE < $total,
            'total' => $total,
            'tickets' => $tickets->map(fn ($t) => [
                'id' => $t->id,
                'subject' => (string) $t->subject,
                'status' => $t->status,
                'unread' => (int) $t->unread,
                'date' => Jalali::dateTime($t->last_message_at),
            ]),
        ]);
    }

    /** One ticket's full thread; marks the admin's messages read (double-tick). */
    public function ticket(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        $ticket = Ticket::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->find(self::scalar($request, 'id'));
        if (! $ticket) {
            return response()->json(['error' => 'تیکت یافت نشد.'], 404);
        }
        $ticket->markReadBy('user');

        return response()->json([
            // Opening a thread is what clears its replies, so the remaining total goes back with the
            // thread — otherwise the tab keeps a badge for messages the customer is reading.
            'unread' => self::unreadFor($user),
            'id' => $ticket->id,
            'subject' => (string) $ticket->subject,
            'status' => $ticket->status,
            'uid' => (string) $user->telegram_id,
            // Reading stays open when tickets are switched off; writing does not. See ticketsOff().
            'closedReason' => SupportScreen::ticketsOffReason($tenant),
            'reactions' => self::REACTIONS,
            // forCustomer(): the staff's internal notes are never part of what the customer is sent.
            'messages' => $this->threadPayload($tenant, $user, $ticket, $ticket->messages()->forCustomer()->get()),
            'typing' => $ticket->staffIsTyping(),
            // The poll cursor: see ticketPoll().
            'since' => now()->timestamp - 1,
        ]);
    }

    /** At most this many new messages per poll; a thread that far behind reloads instead. */
    private const POLL_BATCH = 100;

    /**
     * «Anything new?» — polled every few seconds while a thread is open and the app is on screen.
     *
     * Two cheap reads, both on (ticket_id, …) indexes: messages after the newest one the app has
     * (`after_id`), and messages that CHANGED since the last poll (`since`, the cursor the previous
     * answer handed out) — a read tick, a reaction, an edit. Nothing is ever re-sent in full, so the
     * cost of an open thread does not grow with its length.
     *
     * The cursor steps back a second because `updated_at` has one-second resolution: an edit in the
     * same second as the previous poll would otherwise fall between the two. The overlap only means a
     * changed message is sent twice, and the app replaces it by id.
     *
     * Seeing a reply here IS reading it — the customer is looking at the thread — so admin messages
     * that arrive are marked read, which is what turns the operator's tick double.
     */
    public function ticketPoll(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        $ticket = Ticket::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->find(self::scalar($request, 'id'));
        if (! $ticket) {
            return response()->json(['error' => 'تیکت یافت نشد.'], 404);
        }

        $afterId = max(0, (int) $request->input('after_id'));
        $since = max(0, (int) $request->input('since'));
        $cursor = now()->timestamp - 1;

        $fresh = TicketMessage::where('ticket_id', $ticket->id)->forCustomer()
            ->where('id', '>', $afterId)->orderBy('id')->limit(self::POLL_BATCH)->get();

        if ($fresh->contains(fn ($m) => $m->sender === 'admin' && $m->read_at === null)) {
            $ticket->markReadBy('user');
            $fresh = $fresh->map(fn ($m) => $m->sender === 'admin' ? $m->fresh() : $m);
        }

        // Carbon::createFromTimestamp() is UTC and the column holds wall-clock time in the app's
        // zone, so the cursor is moved into that zone before it is compared.
        $changed = $since > 0 && $afterId > 0
            ? TicketMessage::where('ticket_id', $ticket->id)->forCustomer()
                ->where('id', '<=', $afterId)
                ->where('updated_at', '>=', Carbon::createFromTimestamp($since)->setTimezone(config('app.timezone')))
                // Newest first: past a batch (an admin reading 100+ messages at once) the cursor moves on
                // regardless, and the bubbles on screen are the newest ones. The app re-sorts by id.
                ->latest('id')->limit(self::POLL_BATCH)->get()->reverse()->values()
            : collect();

        return response()->json([
            'status' => $ticket->status,
            'messages' => $this->threadPayload($tenant, $user, $ticket, $fresh),
            'changed' => $this->threadPayload($tenant, $user, $ticket, $changed),
            'typing' => $ticket->staffIsTyping(),
            'unread' => self::unreadFor($user),
            'since' => $cursor,
        ]);
    }

    /**
     * A run of thread messages as the mini-app draws them.
     *
     * @param  Collection<int, TicketMessage>  $messages
     */
    private function threadPayload(Tenant $tenant, BotUser $user, Ticket $ticket, Collection $messages): array
    {
        $lastReply = self::lastReplyId($ticket);

        return $messages->map(fn ($m) => $this->messagePayload($tenant, $user, $m, $ticket, $lastReply))->values()->all();
    }

    /** One thread message as the mini-app draws it. */
    private function messagePayload(Tenant $tenant, BotUser $user, TicketMessage $m, Ticket $ticket, int $lastReplyId): array
    {
        return [
            'id' => $m->id,
            'sender' => $m->sender,
            'body' => $m->body,
            'reaction' => $m->reaction,
            'staffReaction' => $m->staff_reaction,
            'read' => (bool) $m->read_at,
            'date' => Jalali::dateTime($m->created_at),
            // A photo or file — as a signed link to our own proxy, never Telegram's URL. See ticketFile().
            'att' => TicketAttachments::payload($tenant, $user, $m),
            'edited' => $m->edited_at !== null,
            // Decided here, not in the app: the rule is TicketMessage::customerMayEdit, and ticketEdit
            // asks it again anyway.
            'editable' => $m->customerMayEdit($ticket, $lastReplyId),
        ];
    }

    /** The newest reply the customer can see — what their own messages are editable until. */
    private static function lastReplyId(Ticket $ticket): int
    {
        return (int) TicketMessage::where('ticket_id', $ticket->id)->forCustomer()->where('sender', 'admin')->max('id');
    }

    /**
     * Admin replies this customer has not read yet, across all their tickets.
     *
     * One definition, used by the boot payload and by the thread view — the two moments the count
     * can change — because a badge that is computed two ways is a badge that disagrees with itself.
     */
    private static function unreadFor(BotUser $user): int
    {
        return TicketMessage::whereIn('ticket_id', Ticket::where('bot_user_id', $user->id)->select('id'))
            ->forCustomer()
            ->where('sender', 'admin')
            ->whereNull('read_at')
            ->count();
    }

    /** Open a new ticket from the mini-app — text, a photo/file, or both. */
    public function ticketCreate(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        if ($off = $this->ticketsOff($tenant)) {
            return $off;
        }
        $body = trim(self::text($request, 'body'));
        $file = $request->file('file');
        if ($refused = $this->uploadRefusal($request, $tenant, $user)) {
            return $refused;
        }
        if ($body === '' && ! $file) {
            return response()->json(['error' => 'متن پیام خالی است.'], 422);
        }
        $ticket = Ticket::create([
            'tenant_id' => $tenant->id,
            'bot_user_id' => $user->id,
            'subject' => mb_substr($body !== '' ? $body : '📎 '.(string) $file->getClientOriginalName(), 0, 120),
            'status' => 'open',
            'last_message_at' => now(),
        ]);
        $this->postFromCustomer($tenant, $ticket, $user, $body, $file);

        return response()->json(['ok' => true, 'id' => $ticket->id]);
    }

    /** Reply on an existing ticket — text, a photo/file, or both. */
    public function ticketReply(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        if ($off = $this->ticketsOff($tenant)) {
            return $off;
        }
        $ticket = Ticket::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->find(self::scalar($request, 'id'));
        if (! $ticket) {
            return response()->json(['error' => 'تیکت یافت نشد.'], 404);
        }
        if ($ticket->status === 'closed') {
            return response()->json(['error' => 'این تیکت بسته است.'], 422);
        }
        $body = trim(self::text($request, 'body'));
        $file = $request->file('file');
        if ($refused = $this->uploadRefusal($request, $tenant, $user)) {
            return $refused;
        }
        if ($body === '' && ! $file) {
            return response()->json(['error' => 'متن پیام خالی است.'], 422);
        }
        $message = $this->postFromCustomer($tenant, $ticket, $user, $body, $file);

        return response()->json(['ok' => true, 'message' => $this->messagePayload($tenant, $user, $message, $ticket->fresh(), self::lastReplyId($ticket))]);
    }

    /**
     * Correct one of the customer's own messages.
     *
     * The rule is TicketMessage::customerMayEdit — own, recent, open ticket, not yet answered — and it
     * is asked HERE whatever the app drew, because a thread left open for an hour still shows ✏️ on
     * a message support has since replied to. The shop is told, with the new text: the alert they
     * already read carries the old one, and an edit nobody hears about is a question answered wrong.
     */
    public function ticketEdit(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        if ($off = $this->ticketsOff($tenant)) {
            return $off;
        }
        $message = TicketMessage::forCustomer()->whereKey((int) $request->input('message'))
            ->whereHas('ticket', fn ($q) => $q->where('tenant_id', $tenant->id)->where('bot_user_id', $user->id))
            ->with('ticket')
            ->first();
        if (! $message) {
            return response()->json(['error' => 'پیام یافت نشد.'], 404);
        }
        $ticket = $message->ticket;
        if (! $message->customerMayEdit($ticket, self::lastReplyId($ticket))) {
            return response()->json(['error' => 'این پیام دیگر قابل ویرایش نیست — پس از پاسخ پشتیبانی یا گذشت '.TicketMessage::CUSTOMER_EDIT_HOURS.' ساعت، پیام تازه بفرستید.'], 422);
        }
        $body = mb_substr(trim(self::text($request, 'body')), 0, 2000);
        if ($body === '' && ! $message->hasAttachment()) {
            return response()->json(['error' => 'متن پیام خالی است.'], 422);
        }

        if ($body !== $message->body) {
            $before = $message->body;
            $message->update(['body' => $body, 'edited_at' => now()]);
            AuditLog::record($tenant->id, 'ticket.message_edited', (int) $user->telegram_id, $ticket, [
                'message_id' => $message->id, 'before' => $before, 'after' => $body,
            ]);
            AdminNotifier::send(
                $tenant,
                "✏️ ویرایش پیام در تیکت #{$ticket->id} (مینی‌اپ)\nکاربر: ".($user->first_name ?? '-')." ({$user->telegram_id})\n━━━━━━━━━━━━━━\n{$body}",
                $this->ticketAlertKeyboard($ticket),
                'tickets',
            );
        }

        return response()->json(['ok' => true, 'message' => $this->messagePayload($tenant, $user, $message->fresh(), $ticket, self::lastReplyId($ticket))]);
    }

    /**
     * Refuse a ticket WRITE when the shop has switched tickets off — the same refusal the bot gives.
     *
     * Asked on the endpoint and not only in the app, for the bot's reason: a mini-app left open (or
     * cached by the webview for days) still posts, and a ticket filed into a queue nobody reads is
     * worse than a refusal, because the customer believes they have been heard. Checked before the
     * upload is judged, so a refused request spends none of the upload budget. Reading is untouched.
     */
    private function ticketsOff(Tenant $tenant)
    {
        $reason = SupportScreen::ticketsOffReason($tenant);

        return $reason === null ? null : response()->json(['error' => $reason, 'code' => 'tickets_off'], 403);
    }

    /**
     * Refuse an attachment before anything is written: a wrong type, too big, or over the budget.
     *
     * Checked BEFORE the ticket is created, so a refused upload never leaves an empty ticket behind.
     * The budget sits on top of the write tier's per-minute limit because a file is not a message:
     * thirty 10 MB uploads a minute is a disk and a Telegram upload queue, not a conversation.
     */
    private function uploadRefusal(Request $request, Tenant $tenant, BotUser $user)
    {
        if (! $request->hasFile('file') && ! $request->exists('file')) {
            return null;
        }
        // `file[]=…` arrives as a list, not a file — refused like any other broken upload.
        $file = $request->file('file');
        if ($reason = TicketAttachments::refusal($file instanceof UploadedFile ? $file : null)) {
            return response()->json(['error' => $reason], 422);
        }
        if (TicketAttachments::throttled($tenant, $user)) {
            return response()->json(['error' => 'فایل‌های زیادی فرستاده‌اید؛ چند دقیقهٔ دیگر دوباره تلاش کنید.'], 429);
        }

        return null;
    }

    /**
     * Write the customer's message and tell the shop.
     *
     * With a file, the file IS the alert: it goes to the support stream as a photo/document carrying
     * the message as its caption, so the operator sees what was sent without opening anything. When
     * no staff chat took it (quiet hours, a refused channel), the plain text alert goes out as before
     * with a note that a file is waiting in the ticket.
     */
    private function postFromCustomer(Tenant $tenant, Ticket $ticket, BotUser $user, string $body, $file): TicketMessage
    {
        // Ticket::post keeps 2000 characters; the alert says the same, not the unclipped text — the
        // app's textarea has no limit, and past Telegram's 4096 the alert is refused by the channel
        // and every admin DM alike, leaving a ticket nobody was told about.
        $body = mb_substr($body, 0, 2000);
        $attachment = [];
        $delivered = false;
        if ($file) {
            [$attachment, $delivered] = TicketAttachments::fromCustomer(
                $tenant,
                $user,
                $file,
                $this->ticketAlert($ticket, $user, $body),
                $this->ticketAlertKeyboard($ticket),
            );
        }
        $message = $ticket->post('user', $body, $attachment);

        if (! $delivered) {
            $note = $file ? "\n📎 پیوست: ".($attachment['attachment_name'] ?? 'فایل').' (در «📎 پیوست‌ها»ی تیکت)' : '';
            $this->pingAdmins($tenant, $ticket, $user, trim($body.$note));
        }

        return $message;
    }

    /**
     * An attachment, streamed through us.
     *
     * The mini-app cannot be handed Telegram's file URL — the bot token is in its path — so it gets
     * a signed link here instead (TicketAttachments::url). The signature proves this link was minted
     * for THIS customer by an authenticated call; ownership is still re-checked against the ticket,
     * so a link cannot outlive a ban, a shop switching the app off, or the message becoming someone
     * else's. GET, so an <img> can load it and the webview can cache it for the link's lifetime.
     */
    public function ticketFile(Request $request, string $slug, string $message)
    {
        if (! $request->hasValidSignature(false)) {
            return response()->json(['error' => 'لینک نامعتبر یا منقضی است.'], 403);
        }
        $tenant = Tenant::where('slug', $slug)->first();
        if (! $tenant || ! $tenant->isOperational() || ! MiniApp::offered($tenant)) {
            return response()->json(['error' => 'یافت نشد.'], 404);
        }
        $user = BotUser::where('tenant_id', $tenant->id)->find((int) $request->query('u'));
        if (! $user || $user->is_banned) {
            return response()->json(['error' => 'دسترسی ندارید.'], 403);
        }
        $row = TicketMessage::forCustomer()->whereKey((int) $message)
            ->whereHas('ticket', fn ($q) => $q->where('tenant_id', $tenant->id)->where('bot_user_id', $user->id))
            ->first();
        if (! $row || ! $row->hasAttachment()) {
            return response()->json(['error' => 'فایل یافت نشد.'], 404);
        }
        $blob = TicketAttachments::read($tenant, $row);
        if (! $blob) {
            return response()->json(['error' => 'دریافت فایل ممکن نشد.'], 502);
        }
        [$bytes, $mime] = $blob;

        // Only types a browser renders harmlessly are named as themselves; anything an admin sent
        // that is not one of those is served as bytes to download, never as a page on our origin.
        $safe = [
            'image/jpeg' => 'image/jpeg', 'image/png' => 'image/png', 'image/webp' => 'image/webp',
            'image/gif' => 'image/gif', 'application/pdf' => 'application/pdf', 'text/plain' => 'text/plain; charset=utf-8',
            // Voice notes, audio and video from the bot, so the thread's player can play them in place.
            // Media elements cannot run script, and nosniff keeps them from being read as anything else.
            'audio/ogg' => 'audio/ogg', 'audio/mpeg' => 'audio/mpeg', 'audio/mp4' => 'audio/mp4',
            'audio/x-m4a' => 'audio/mp4', 'audio/wav' => 'audio/wav', 'video/mp4' => 'video/mp4',
            'video/quicktime' => 'video/quicktime',
            // The other names phones and Telegram give the same media. The thread draws a player for
            // any audio/video it is told about (TicketMessage::playableAs), so a type missing here is a
            // player the proxy then answers with a download.
            'audio/x-wav' => 'audio/wav', 'audio/wave' => 'audio/wav', 'audio/vnd.wave' => 'audio/wav',
            'audio/opus' => 'audio/ogg', 'audio/mp3' => 'audio/mpeg', 'audio/m4a' => 'audio/mp4',
            'audio/aac' => 'audio/aac', 'audio/flac' => 'audio/flac', 'audio/webm' => 'audio/webm',
            'video/webm' => 'video/webm',
        ];
        $type = $safe[strtolower($mime)] ?? 'application/octet-stream';
        $inline = str_starts_with($type, 'image/') || str_starts_with($type, 'audio/') || str_starts_with($type, 'video/');

        $headers = [
            'Content-Type' => $type,
            'Content-Disposition' => ($inline ? 'inline' : 'attachment')."; filename*=UTF-8''".rawurlencode((string) ($row->attachment_name ?: 'file')),
            'Cache-Control' => 'private, max-age=21600, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; sandbox",
            'Referrer-Policy' => 'no-referrer',
            'Accept-Ranges' => 'bytes',
        ];

        // Safari will not play a voice note or a video from a server that ignores Range: it asks for
        // the first two bytes, and a 200 with the whole file reads to it as «not streamable». The bytes
        // are already in memory, so a single range is a substring.
        $header = (string) $request->header('Range', '');
        if (self::unsatisfiableRange($header, strlen($bytes))) {
            // Past the end: RFC 9110 answers 416 with the real length, so a player that asked from a
            // stale offset learns the size instead of being handed the whole file as if it had asked.
            return response('', 416, $headers + ['Content-Range' => 'bytes */'.strlen($bytes)]);
        }
        $range = self::byteRange($header, strlen($bytes));
        if ($range !== null) {
            [$start, $end] = $range;

            return response(substr($bytes, $start, $end - $start + 1), 206, $headers + [
                'Content-Range' => "bytes {$start}-{$end}/".strlen($bytes),
            ]);
        }

        return response($bytes, 200, $headers);
    }

    /**
     * One `bytes=a-b` range, clamped to the file — or null for no header, a multi-range or nonsense
     * (which are then answered with the whole file, as RFC 9110 allows).
     *
     * @return array{0: int, 1: int}|null [first byte, last byte], inclusive
     */
    public static function byteRange(string $header, int $length): ?array
    {
        $m = self::rangeSpec($header);
        if ($length <= 0 || $m === null) {
            return null;
        }
        if ($m[1] === '') {
            // «bytes=-500»: the last 500 bytes.
            $start = max(0, $length - (int) $m[2]);
            $end = $length - 1;
        } else {
            $start = (int) $m[1];
            $end = $m[2] === '' ? $length - 1 : min((int) $m[2], $length - 1);
        }

        return $start <= $end && $start < $length ? [$start, $end] : null;
    }

    /**
     * A well-formed single range that no byte of the file satisfies — `bytes=10-` on a 10-byte file,
     * or the empty suffix `bytes=-0` — which is a 416, not a reason to send the whole file.
     */
    public static function unsatisfiableRange(string $header, int $length): bool
    {
        $m = self::rangeSpec($header);
        if ($m === null) {
            return false;
        }
        if ($m[1] === '') {
            return (int) $m[2] === 0 || $length <= 0;
        }
        // «bytes=5-2» is no range at all (ignored, the whole file), not an unsatisfiable one.
        if ($m[2] !== '' && (int) $m[2] < (int) $m[1]) {
            return false;
        }

        return (int) $m[1] >= $length;
    }

    /**
     * `bytes=a-b` split into its two halves (either may be empty, not both) — null for anything else,
     * a multi-range included. The unit is case-insensitive (RFC 9110 §14.1).
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private static function rangeSpec(string $header): ?array
    {
        if (preg_match('/^bytes=(\d*)-(\d*)$/i', trim($header), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return null;
        }

        return $m;
    }

    /** React to a message in one of the user's tickets. */
    public function ticketReact(Request $request, string $slug)
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;
        $emoji = self::text($request, 'emoji');
        if ($emoji !== '' && ! in_array($emoji, self::REACTIONS, true)) {
            return response()->json(['error' => 'این واکنش پشتیبانی نمی‌شود.'], 422);
        }
        $message = TicketMessage::forCustomer()->where('id', $request->input('message'))
            ->whereHas('ticket', fn ($q) => $q->where('tenant_id', $tenant->id)->where('bot_user_id', $user->id))
            ->first();
        if (! $message) {
            return response()->json(['error' => 'پیام یافت نشد.'], 404);
        }
        $message->update(['reaction' => $emoji !== '' ? $emoji : null]);

        return response()->json(['ok' => true, 'reaction' => $message->reaction]);
    }

    /**
     * Tell the shop a mini-app ticket arrived.
     *
     * Two things were wrong with doing this by hand here. The loop bypassed stream routing, so a shop
     * with a support channel still got DMs — and it built its own bot instance, sidestepping the shared
     * per-second send budget that stops one tenant's burst from rate-limiting everything else.
     *
     * Worse, the try/catch wrapped the WHOLE loop: one admin who had blocked the bot threw on the first
     * send and every admin after them was never notified at all. A ticket that reaches nobody is
     * indistinguishable from a customer who never wrote.
     */
    private function pingAdmins(Tenant $tenant, Ticket $ticket, BotUser $user, string $body): void
    {
        AdminNotifier::send($tenant, $this->ticketAlert($ticket, $user, $body), $this->ticketAlertKeyboard($ticket), 'tickets');
    }

    /** The alert's text — also the caption when the message arrives as a photo or file. */
    private function ticketAlert(Ticket $ticket, BotUser $user, string $body): string
    {
        return "🎫 تیکت #{$ticket->id} (مینی‌اپ)\nکاربر: ".($user->first_name ?? '-')." ({$user->telegram_id})\n━━━━━━━━━━━━━━\n{$body}";
    }

    private function ticketAlertKeyboard(Ticket $ticket): InlineKeyboardMarkup
    {
        // NoticeAction: the ticket screen draws with editMessageText, and this notification is the
        // only place the customer's message body is written down.
        return new InlineKeyboardMarkup()
            ->addRow(NoticeAction::button('💬 مشاهده و پاسخ', "aticket:{$ticket->id}"));
    }
}
