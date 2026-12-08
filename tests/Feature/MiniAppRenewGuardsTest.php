<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\WalletService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * The mini app's «تمدید» has to refuse what the bot's «تمدید» refuses.
 *
 * The bot asks four questions before it sells a renewal (InvoiceScreen::renewable). The mini app
 * asked one of them — «is there a panel behind it» — and charged the wallet for the other three:
 *
 *   · a server the seller marked «🔴 امکان تمدید» (Panel::allowsRenew — an upstream that counts its
 *     licence in users and has locked the box), where the renewal takes the money and fails;
 *   · a service the panel has lost (Account::hasVanished), where there is no account to extend;
 *   · the shop's «آستانه تمدید» — renew only within N days of expiry — which the app ignored.
 *
 * Every one is a wallet debit on a sale the bot, on the same shop, refuses before money moves.
 */
class MiniAppRenewGuardsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:RENEW_GUARDS';

    private Tenant $tenant;

    private BotUser $user;

    private Panel $panel;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'rg', 'name' => 'RG', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'rgbot', 'branding' => ['admin_ids' => [999]],
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);

        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242]);
        app(WalletService::class)->credit($this->user, 100000, 'topup', 'seed');

        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);
        $this->account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'order_id' => $order->id,
            'panel_id' => $this->panel->id, 'external_id' => 'u1', 'status' => 'active', 'expires_at' => now()->addDays(20),
        ]);
    }

    private function initData(): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => 4242, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    private function renew()
    {
        return $this->postJson("/app/{$this->tenant->slug}/api/renew", ['initData' => $this->initData(), 'id' => $this->account->id]);
    }

    private function assertNothingCharged(): void
    {
        $this->assertSame(100000, (int) $this->user->fresh()->wallet_balance);
        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    public function test_a_server_closed_to_renewals_is_refused_before_the_wallet_is_charged(): void
    {
        $this->panel->update(['meta' => ['no_renew' => true]]);

        $this->renew()->assertStatus(422);

        $this->assertNothingCharged();
    }

    public function test_a_service_the_panel_has_lost_is_refused_before_the_wallet_is_charged(): void
    {
        $this->account->update(['missing_strikes' => Account::VANISHED_STRIKES]);

        $this->renew()->assertStatus(422);

        $this->assertNothingCharged();
    }

    public function test_the_shops_renewal_window_holds_in_the_mini_app(): void
    {
        $this->tenant->update(['branding' => ['admin_ids' => [999], 'renew_threshold_days' => 7]]);

        $this->renew()->assertStatus(422);
        $this->assertNothingCharged();

        // Inside the window it sells as before.
        $this->account->update(['expires_at' => now()->addDays(5)]);
        $this->renew()->assertOk();
        $this->assertSame(1, Order::where('type', 'renew')->count());
    }

            /**
     * «⛔️ اتمام موجودی» promises the seller that selling stops (PlanStock). The bot honours it on the
     * list and on the action; the mini app asked neither, so a plan at zero stayed in its catalogue
     * and its «خرید» charged the wallet for an item the shop no longer had.
     */
    public function test_a_sold_out_plan_is_neither_listed_nor_sold_in_the_mini_app(): void
    {
        $plan = Plan::firstOrFail();
        $plan->update(['stock' => 0]);

        $catalog = $this->postJson("/app/{$this->tenant->slug}/api/catalog", ['initData' => $this->initData()])->assertOk();
        // Listed only the way the bot lists it: as «ناموجود» (for «خبرم کن») where the shop shows
        // sold-out plans, absent where it does not — never as something to buy.
        $row = collect($catalog->json('panels'))->flatMap(fn ($p) => $p['categories'])->flatMap(fn ($c) => $c['plans'])->firstWhere('id', $plan->id);
        $this->assertTrue($row === null || $row['soldOut'] === true, 'a sold-out plan is offered as buyable');

        $this->postJson("/app/{$this->tenant->slug}/api/buy", ['initData' => $this->initData(), 'plan' => $plan->id, 'panel' => $this->panel->id])
            ->assertStatus(422);
        $this->assertSame(100000, (int) $this->user->fresh()->wallet_balance);
        $this->assertSame(0, Order::where('type', 'new')->where('status', '!=', 'paid')->count());

        // Restocked, it sells again.
        $plan->update(['stock' => 3]);
        $this->postJson("/app/{$this->tenant->slug}/api/buy", ['initData' => $this->initData(), 'plan' => $plan->id, 'panel' => $this->panel->id])
            ->assertOk();
    }

    /**
     * «سقف تعویض لینک در ماه» (max_revokes_month) — the bot counts every rotation against it and
     * refuses past the cap. The mini app neither asked nor stamped, so the cap could be walked round
     * from the web, and the web's rotations did not count against the bot's either.
     */
    public function test_the_monthly_link_rotation_cap_holds_in_the_mini_app(): void
    {
        $this->tenant->update(['branding' => ['admin_ids' => [999], 'max_revokes_month' => 1]]);
        $revoke = fn () => $this->postJson("/app/{$this->tenant->slug}/api/service", ['initData' => $this->initData(), 'id' => $this->account->id, 'op' => 'revoke']);

        $revoke()->assertOk();
        $this->assertCount(1, $this->account->fresh()->meta['revokes'] ?? []);

        $revoke()->assertStatus(422);
        $this->assertCount(1, $this->account->fresh()->meta['revokes'] ?? []);
    }

    /**
     * A service with a refund request waiting is not the customer's to delete — the bot refuses it on
     * both taps, because deleting detaches the account and the unused share can then no longer be
     * measured (ServiceScreen::awaitingRefund). The mini app's delete went straight through.
     */
    public function test_a_service_with_a_pending_refund_cannot_be_deleted_from_the_mini_app(): void
    {
        RefundRequest::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'account_id' => $this->account->id,
            'order_id' => $this->account->order_id, 'status' => 'pending', 'reason' => 'x',
        ]);

        $this->postJson("/app/{$this->tenant->slug}/api/service", ['initData' => $this->initData(), 'id' => $this->account->id, 'op' => 'delete'])
            ->assertStatus(409);

        $this->assertNotNull(Account::find($this->account->id));
    }
}
