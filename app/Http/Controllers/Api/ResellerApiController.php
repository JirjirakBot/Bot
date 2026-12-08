<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\ResellerPurchaseService;
use App\Support\ConnectAddress;
use App\Support\LinkTrace;
use App\Support\LoginCredential;
use App\Support\MoneyInFlight;
use App\Support\OfferCode;
use App\Support\PanelLeftovers;
use App\Support\ResellerProgram;
use App\Support\ServiceTargets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * The reseller commerce API — a reseller fronting the owner's catalog from their own website or app.
 *
 * This is the channel neither competitor serves: their APIs exist so the bot can talk to a panel,
 * not so a reseller can build a storefront. A reseller here reads the catalog at their own prices,
 * buys against their credit line, and fetches the connection details to hand to their customer,
 * without touching Telegram.
 *
 * Two things are deliberately NOT reimplemented:
 *
 *  • Spending credit goes through ResellerPurchaseService, the same path the bot's «خرید از اعتبار»
 *    tap takes — including the FOR UPDATE re-check of the credit floor.
 *  • The catalog is resolved through OfferCode::source(), so a reseller sees their parent seller's
 *    plans and locations, exactly as their sub-bot does.
 *
 * Provisioning is asynchronous (ProvisionAccountJob), so a create returns 202 with the order and no
 * config. The caller either polls the order or — better — registers a webhook and is told.
 */
class ResellerApiController extends Controller
{
    public function __construct(
        private readonly ResellerPurchaseService $purchases,
        private readonly PanelAdapterFactory $panels,
    ) {}

    // ── identity & credit ───────────────────────────────────────────────

    public function me(Request $request): JsonResponse
    {
        $reseller = $this->reseller($request);

        return response()->json([
            'id' => (int) $reseller->id,
            'brand' => $reseller->getFilamentName(),
            'tier' => (string) $reseller->tier,
            'status' => (string) $reseller->status,
            'credit' => (int) $reseller->credit,
            // What they can actually spend right now — credit down to the floor, which is 0 for a
            // normal reseller and −ceiling for an advanced one. This is the number that decides
            // whether a purchase will go through, so it is the one to show in their UI.
            'spendable' => $this->purchases->spendable($reseller),
            'credit_floor' => $reseller->creditFloor(),
            'expires_at' => $reseller->expires_at?->toIso8601String(),
            'currency' => (string) ($this->tenant($request)->currency ?? 'IRT'),
            'webhook_url' => $reseller->webhook_url,
        ]);
    }

    public function transactions(Request $request): JsonResponse
    {
        $reseller = $this->reseller($request);

        $rows = ResellerTransaction::where('reseller_id', $reseller->id)
            ->latest('id')
            ->limit($this->perPage($request))
            ->get();

        return response()->json(['data' => $rows->map(fn (ResellerTransaction $t) => [
            'id' => (int) $t->id,
            'amount' => (int) $t->amount,
            'type' => (string) $t->type,
            'balance_after' => (int) $t->balance_after,
            'description' => $t->description,
            'created_at' => $t->created_at?->toIso8601String(),
        ])->all()]);
    }

    // ── catalog ─────────────────────────────────────────────────────────

    public function catalog(Request $request): JsonResponse
    {
        $reseller = $this->reseller($request);
        $source = OfferCode::source($this->tenant($request));
        $hidden = ResellerProgram::effectiveHiddenPanels($reseller);

        $plans = Plan::where('tenant_id', $source->id)
            ->where('is_active', true)
            ->whereIn('visibility', ['public', 'reseller_only'])
            ->with(['category', 'locations.panel'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $data = [];
        foreach ($plans as $plan) {
            $locations = $plan->locations
                // The shop's one eligibility rule (ServiceTargets::allows), rather than a copy of
                // it that had drifted: this one never asked `sellsInShop()`, so a panel the seller
                // had taken out of the shop stayed in the reseller API's catalogue and could still
                // be bought through it. «A panel the owner hid from this reseller» is the `$hidden`
                // list, and it is passed straight through.
                ->filter(fn (Location $l) => ServiceTargets::allows($l, ['all', 'reseller'], array_map('intval', $hidden)))
                ->map(fn (Location $l) => [
                    'id' => (int) $l->id,
                    'name' => (string) $l->name,
                    'flag' => $l->flag,
                    // Priced per location: the surcharge is part of the price, so a caller that
                    // showed one figure per plan would quote the wrong number.
                    'price' => $this->purchases->priceFor($reseller, $plan, $l),
                ])
                ->values()
                ->all();

            if ($locations === []) {
                continue; // nothing sellable on this plan for this reseller
            }

            $data[] = [
                'id' => (int) $plan->id,
                'name' => (string) $plan->name,
                'category' => $plan->category?->name,
                'duration_days' => (int) $plan->duration_days,
                // Extra hours on top of the days (0–23); the whole length is days × 24 + this.
                'duration_hours' => (int) ($plan->duration_hours ?? 0),
                'data_limit_gb' => (float) $plan->data_limit_gb,
                // The reseller sees the real cap; their customers are told «نامحدود (مصرف منصفانه)».
                'fair_use' => $plan->isFairUse(),
                'ip_limit' => $plan->ip_limit !== null ? (int) $plan->ip_limit : null,
                'locations' => $locations,
            ];
        }

        return response()->json(['data' => $data]);
    }

    // ── services ────────────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $reseller = $this->reseller($request);

        $accounts = Account::whereHas('order', fn ($q) => $q->where('reseller_id', $reseller->id))
            ->with('order.plan')
            ->latest('id')
            ->limit($this->perPage($request))
            ->get();

        return response()->json([
            'data' => $accounts->map(fn (Account $a) => $this->summary($a))->all(),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $account = $this->findAccount($request, $id);
        if (! $account) {
            return response()->json(['error' => 'not_found'], 404);
        }

        // The full record, including what the customer needs to connect. This is the endpoint a
        // reseller's storefront calls to deliver the service it just sold.
        return response()->json($this->summary($account) + [
            'subscription_url' => $account->subscription_url,
            'configs' => LoginCredential::links(array_values(array_filter($account->configs ?? []))),
            'credentials' => LoginCredential::payload((array) ($account->configs ?? []), ConnectAddress::forAccount($account)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $reseller = $this->reseller($request);
        $tenant = $this->tenant($request);

        $data = $request->validate([
            'plan_id' => ['required', 'integer'],
            'location_id' => ['required', 'integer'],
            'label' => ['nullable', 'string', 'max:64'],
        ]);

        $source = OfferCode::source($tenant);
        // The catalogue's own visibility rule: a «🙈 مخفی» plan was buyable here by id alone.
        $plan = Plan::where('tenant_id', $source->id)->where('is_active', true)
            ->whereIn('visibility', ['public', 'reseller_only'])->find($data['plan_id']);
        $location = Location::where('tenant_id', $source->id)->with('panel')->find($data['location_id']);

        if (! $plan || ! $location) {
            return response()->json(['error' => 'invalid_selection'], 422);
        }

        // The location must belong to the plan — otherwise a caller could pair a cheap plan with a
        // location the owner never priced for it and pay the wrong amount.
        if (! $plan->locations()->where('locations.id', $location->id)->exists()) {
            return response()->json(['error' => 'location_not_on_plan'], 422);
        }

        // …and it must be a location this reseller may actually be sold, which this never asked.
        //
        // `index()` filters the catalogue; `store()` took the id on trust, and the two are not the
        // same check — an API caller does not have to read the catalogue first. So every limit the
        // owner had set was enforced only against a well-behaved client: a location with «فروش»
        // off, one whose inbound has gone from the panel, a disabled or shop-hidden server, a
        // retail-only panel, and a panel the owner had specifically hidden from THIS reseller were
        // all buyable by id. Same predicate as index(), so the two can no longer disagree.
        // The hidden list comes off the AUTHENTICATED reseller, exactly as catalog() reads it — a
        // reseller may hold an API key without running a sub-bot, in which case there is no
        // reseller tenant to look the limit up from.
        $hidden = ResellerProgram::effectiveHiddenPanels($reseller);
        if (! ServiceTargets::allows($location, ['all', 'reseller'], $hidden)) {
            return response()->json(['error' => 'location_not_available'], 422);
        }

        $buyer = $this->buyerIn($reseller, $tenant);
        if (! $buyer) {
            return response()->json(['error' => 'reseller_has_no_account'], 409);
        }

        $meta = [];
        if (! empty($data['label'])) {
            $meta['label'] = $data['label'];
        }

        try {
            $order = $this->purchases->buy($reseller, $tenant, $buyer, $plan, $location, $meta);
        } catch (RuntimeException $e) {
            return $this->purchaseError($e);
        }

        // 202, not 201: the service does not exist yet. Provisioning is a queued job that has to
        // talk to a panel, so the honest answer is "accepted" plus how to find out.
        return response()->json([
            'order_id' => (int) $order->id,
            'tracking_number' => $order->tracking_number,
            'amount' => (int) $order->amount,
            'status' => 'provisioning',
            'credit_after' => (int) $reseller->fresh()->credit,
            'poll' => route('reseller.api.orders.show', ['id' => $order->id]),
        ], 202);
    }

    /** Where a caller without a webhook finds out whether provisioning finished. */
    public function order(Request $request, int $id): JsonResponse
    {
        $reseller = $this->reseller($request);

        $order = Order::where('reseller_id', $reseller->id)->find($id);
        if (! $order) {
            return response()->json(['error' => 'not_found'], 404);
        }

        $account = Account::where('order_id', $order->id)->with('order.plan')->first();

        return response()->json([
            'order_id' => (int) $order->id,
            'tracking_number' => $order->tracking_number,
            'status' => $account ? 'provisioned' : (string) $order->status,
            'amount' => (int) $order->amount,
            'service' => $account ? $this->summary($account) + [
                'subscription_url' => $account->subscription_url,
                'configs' => LoginCredential::links(array_values(array_filter($account->configs ?? []))),
                'credentials' => LoginCredential::payload((array) ($account->configs ?? []), ConnectAddress::forAccount($account)),
            ] : null,
        ]);
    }

    public function renew(Request $request, int $id): JsonResponse
    {
        $reseller = $this->reseller($request);
        $account = $this->findAccount($request, $id);
        if (! $account) {
            return response()->json(['error' => 'not_found'], 404);
        }

        try {
            $order = $this->purchases->renew($reseller, $account);
        } catch (RuntimeException $e) {
            return $this->purchaseError($e);
        }

        return response()->json([
            'order_id' => (int) $order->id,
            'amount' => (int) $order->amount,
            'status' => 'provisioning',
            'credit_after' => (int) $reseller->fresh()->credit,
            'poll' => route('reseller.api.orders.show', ['id' => $order->id]),
        ], 202);
    }

    /** Rotate the credential so a leaked link stops working. */
    public function revoke(Request $request, int $id): JsonResponse
    {
        $account = $this->findAccount($request, $id);
        if (! $account) {
            return response()->json(['error' => 'not_found'], 404);
        }
        if (! $account->panel || ! $account->panel->controlsRunningAccounts()) {
            return response()->json(['error' => 'not_supported'], 422);
        }

        try {
            $result = $this->panels->make($account->panel)->revokeSubscription((string) $account->external_id);
            // Same write the bot's «تعویض لینک» performs: the panel sub URL rotates with the new
            // credential, so take the new one and keep the old only if the panel reports nothing
            // usable. The replaced link is kept so it can still be traced — see LinkTrace.
            $url = ($result->subscriptionUrl && str_starts_with($result->subscriptionUrl, 'http'))
                ? $result->subscriptionUrl : $account->subscription_url;
            $past = LinkTrace::rememberReplaced($account->meta ?? [], $account->subscription_url, $url)['past_links'] ?? null;
            $replaced = $past !== null && $past !== ($account->meta['past_links'] ?? null);
            $account->update([
                // And on a uuid-identity panel (Hiddify) the account is RENAMED by the rotation, so
                // the new external id travels with the new URL.
                'external_id' => $result->externalId ?: $account->external_id,
                'subscription_url' => $url,
                'configs' => $result->configs,
                'last_sync_at' => now(),
            ]);
            // Stamped as one key, not written back as the whole meta read before the panel call: the
            // sync job stamps its alerts on this row meanwhile, and a full write erased them.
            if ($replaced) {
                $account->stampMeta(['past_links' => $past]);
            }
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'panel_error'], 502);
        }

        $fresh = $account->fresh();

        return response()->json([
            'subscription_url' => $fresh->subscription_url,
            'configs' => LoginCredential::links(array_values(array_filter($fresh->configs ?? []))),
            'credentials' => LoginCredential::payload((array) ($fresh->configs ?? []), ConnectAddress::forAccount($fresh)),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $account = $this->findAccount($request, $id);
        if (! $account) {
            return response()->json(['error' => 'not_found'], 404);
        }

        // A renewal or top-up already paid for (or awaiting its receipt) looks this service up by id
        // when it runs; deleting it first makes that order fail «account not found». See MoneyInFlight.
        if ($inFlight = MoneyInFlight::orderFor($account)) {
            return response()->json([
                'error' => 'order_in_flight',
                'message' => 'An order for this service is still being paid or provisioned; it cannot be deleted until that order completes or is refunded.',
                'order' => $inFlight->tracking_number,
                'order_status' => $inFlight->status,
            ], 409);
        }

        // Deleting from the panel is best-effort; the local row goes either way, because a service
        // the reseller has deleted must not keep appearing in their list.
        if ($account->panel_id && $account->panel) {
            try {
                // Only what the bot built there — see Account::builtByBot().
                $account->deleteOnPanel();
            } catch (Throwable $e) {
                report($e);
                PanelLeftovers::remember($account, 'reseller:api', $e);
            }
        }
        MoneyInFlight::recordDeletion($account, 'reseller:api', null, 'deleted through the reseller API', [
            'reseller_id' => $this->reseller($request)->id,
        ]);
        $account->delete();

        return response()->json(['deleted' => true]);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function reseller(Request $request): Reseller
    {
        return $request->attributes->get('reseller');
    }

    private function tenant(Request $request): Tenant
    {
        return $request->attributes->get('reseller_tenant');
    }

    private function perPage(Request $request): int
    {
        return max(1, min(200, (int) $request->integer('limit', 50)));
    }

    /**
     * The BotUser an API purchase is provisioned to — in the ACTING tenant, not the parent.
     *
     * `Reseller::botUser` points at their person on the PARENT seller's tenant, because that is
     * where they signed up. Using it directly writes an order on the sub-tenant whose bot_user_id
     * belongs to a different tenant, and every later read of `$account->botUser` then resolves to
     * null under the tenant scope — which is how a renewal through this API failed with
     * «no_buyer» while the identical purchase through the bot worked. The bot resolves the user in
     * the tenant it is running as; this does the same.
     *
     * Created on demand, because a reseller who sells only through their website may never have
     * opened their own sub-bot and so has no BotUser in it yet.
     */
    private function buyerIn(Reseller $reseller, Tenant $tenant): ?BotUser
    {
        $telegramId = $reseller->botUser?->telegram_id;
        if (! $telegramId) {
            return null;
        }

        if ((int) $reseller->botUser->tenant_id === (int) $tenant->id) {
            return $reseller->botUser;
        }

        return BotUser::firstOrCreate(
            ['tenant_id' => $tenant->id, 'telegram_id' => $telegramId],
            ['first_name' => $reseller->botUser->first_name, 'username' => $reseller->botUser->username],
        );
    }

    /**
     * A service this reseller actually sold.
     *
     * Scoped through the ORDER's reseller_id rather than the tenant, because that is what ownership
     * means here: the tenant scope alone would let one reseller read another's services when both
     * resell for the same seller and neither runs a sub-bot.
     */
    private function findAccount(Request $request, int $id): ?Account
    {
        return Account::whereHas('order', fn ($q) => $q->where('reseller_id', $this->reseller($request)->id))
            ->with(['order.plan', 'panel'])
            ->find($id);
    }

    private function summary(Account $account): array
    {
        return [
            'id' => (int) $account->id,
            'name' => $account->displayName(),
            'status' => (string) $account->status,
            'plan' => $account->order?->plan?->name,
            'data_limit_gb' => $account->data_limit_gb !== null ? (float) $account->data_limit_gb : null,
            'used_gb' => round(((int) $account->used_traffic_bytes) / 1073741824, 3),
            'ip_limit' => $account->ip_limit !== null ? (int) $account->ip_limit : null,
            'expires_at' => $account->expires_at?->toIso8601String(),
            'last_connect_at' => $account->last_connect_at?->toIso8601String(),
            'created_at' => $account->created_at?->toIso8601String(),
        ];
    }

    /** Map the service's thrown reasons onto statuses a client can branch on. */
    private function purchaseError(RuntimeException $e): JsonResponse
    {
        $reason = $e->getMessage();
        $status = match ($reason) {
            'insufficient_credit' => 402,   // Payment Required — the literal case
            'reseller_inactive' => 403,
            'not_renewable', 'no_buyer' => 422,
            default => 500,
        };

        if ($status === 500) {
            report($e);

            return response()->json(['error' => 'internal_error'], 500);
        }

        return response()->json(['error' => $reason], $status);
    }
}
