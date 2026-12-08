<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Console\Commands\AutoRenewCommand;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\WalletService;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Auto-renew for a service whose VOLUME ran out with days still on the clock.
 *
 * The command only looked at services inside their last day, so a customer who opted in and spent
 * their quota early sat offline until the expiry window opened: opted-in services sat «limited»
 * for weeks while the command renewed almost none of them.
 */
class AutoRenewWhenOutOfVolumeTest extends TestCase
{
    use RefreshDatabase;

    private ?Nutgram $sender = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        Queue::fake();   // the renewal is charged and dispatched; landing it is not under test
        $this->sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sender);
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    public function test_an_opted_in_service_out_of_volume_is_told_then_renewed_an_hour_later(): void
    {
        ['user' => $user] = $this->world();

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $this->assertSame(0, Order::where('type', 'renew')->count(), 'charged with no notice');
        $this->assertStringContainsString('حجم سرویس', $this->sent(), 'the notice does not say why it renews early');

        $this->travel(AutoRenewCommand::EARLY_NOTICE_MINUTES + 5)->minutes();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(1, Order::where('type', 'renew')->count(), 'still offline, still not renewed');
        $this->assertSame(400000, (int) $user->fresh()->wallet_balance);
    }

    public function test_the_early_notice_is_short_because_the_customer_is_already_offline(): void
    {
        $this->world();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->travel(AutoRenewCommand::EARLY_NOTICE_MINUTES - 10)->minutes();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(0, Order::where('type', 'renew')->count(), 'the customer had no time to react');
    }

    public function test_a_service_with_volume_left_still_waits_for_its_last_day(): void
    {
        $this->world(['status' => 'active']);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $this->travel(2)->hours();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(0, Order::where('type', 'renew')->count());
        $this->assertStringNotContainsString('تمدید خودکار', $this->sent());
    }

    public function test_a_service_out_of_volume_without_auto_renew_is_left_alone(): void
    {
        $this->world(['meta' => []]);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $this->travel(2)->hours();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    public function test_the_shops_earliest_renewal_day_is_obeyed(): void
    {
        ['tenant' => $tenant] = $this->world();
        $tenant->update(['branding' => array_merge($tenant->branding, ['renew_threshold_days' => 3])]);   // 10 days left

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $this->travel(2)->hours();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(0, Order::where('type', 'renew')->count(), 'renewed earlier than the shop allows');
    }

    public function test_a_short_wallet_is_told_the_volume_ran_out_and_is_not_charged(): void
    {
        ['user' => $user] = $this->world(wallet: 30000);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(0, Order::where('type', 'renew')->count());
        $this->assertSame(30000, (int) $user->fresh()->wallet_balance);
        $sent = $this->sent();
        $this->assertStringContainsString('موجودی کافی نیست', $sent);
        $this->assertStringContainsString('حجم این سرویس تمام شده', $sent);
    }

    public function test_one_charge_for_the_period_however_many_runs_follow(): void
    {
        ['user' => $user] = $this->world();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $this->travel(AutoRenewCommand::EARLY_NOTICE_MINUTES + 5)->minutes();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        // The renewal has not landed (queue faked): the service is still «limited» with the same expiry.
        foreach (range(1, 3) as $i) {
            $this->travel(1)->hours();
            $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        }

        $this->assertSame(1, Order::where('type', 'renew')->count());
        $this->assertSame(400000, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_short_wallet_hears_the_shortfall_not_a_promise_to_renew(): void
    {
        // An ordinary service in its last day, volume left: the balance is asked before the heads-up.
        $this->world(['status' => 'active', 'expires_at' => now()->addHours(20)], wallet: 30000);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $sent = $this->sent();
        $this->assertStringContainsString('موجودی کافی نیست', $sent);
        $this->assertStringNotContainsString('به‌زودی به‌صورت خودکار تمدید می‌شود', $sent, 'promised a renewal the wallet cannot pay for');
    }

    public function test_a_time_only_panel_is_never_renewed_early_because_it_gives_no_volume_back(): void
    {
        ['account' => $account] = $this->world();
        $account->panel->update(['meta' => ['renew_mode' => 'time']]);

        foreach (range(1, 4) as $i) {
            $this->artisan(AutoRenewCommand::class)->assertSuccessful();
            $this->travel(2)->hours();
        }

        $this->assertSame(0, Order::where('type', 'renew')->count(), 'renewing restores nothing in «فقط زمان»: the loop that empties the wallet');
    }

    public function test_an_add_volume_panel_is_renewed_early(): void
    {
        ['account' => $account] = $this->world();
        $account->panel->update(['meta' => ['renew_mode' => 'add']]);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $this->travel(AutoRenewCommand::EARLY_NOTICE_MINUTES + 5)->minutes();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(1, Order::where('type', 'renew')->count());
        $this->assertStringNotContainsString('جای روزهای باقی‌مانده', $this->sent(), '«افزودن» keeps the days left');
    }

    public function test_a_reset_mode_notice_says_the_days_left_are_replaced(): void
    {
        $this->world();   // default mode: «حجم و زمان»

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertStringContainsString('جای روزهای باقی‌مانده را می‌گیرد', $this->sent());
    }

    public function test_a_shop_threshold_that_holds_the_renewal_back_says_so_once(): void
    {
        ['tenant' => $tenant] = $this->world();
        $tenant->update(['branding' => array_merge($tenant->branding, ['renew_threshold_days' => 3])]);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $this->travel(2)->hours();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $sent = $this->sent();
        $this->assertSame(1, substr_count($sent, 'روز مانده به پایان قبول می‌کند'), 'silence, or the same notice every hour');
        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    public function test_an_early_notice_does_not_mute_the_final_day_one(): void
    {
        ['account' => $account] = $this->world(wallet: 30000);
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();   // early shortfall, volume gone

        // The customer bought volume instead; the service is back in use, and its last day arrives.
        $account->forceFill(['status' => 'active', 'expires_at' => $account->expires_at])->save();
        $this->travelTo($account->expires_at->copy()->subHours(20));
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(2, substr_count($this->sent(), 'موجودی کافی نیست'), 'the final-day shortfall was muted by the early one');
    }

    public function test_early_renewals_are_spaced_out(): void
    {
        ['account' => $account] = $this->world();
        $account->stampMeta(['auto_renew_at' => now()->subDay()->toIso8601String()]);

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $this->travel(2)->hours();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(0, Order::where('type', 'renew')->count(), 'renewed early again a day after the last one');
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array{tenant:Tenant,user:BotUser,account:Account} An opted-in 30-day service, out of volume with ten days left. */
    private function world(array $accountAttrs = [], int $wallet = 500000): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:TEST_TOKEN', 'bot_username' => 'shopbot',
            'branding' => ['admin_ids' => [999]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '50GB',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);

        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242]);
        app(WalletService::class)->credit($user, $wallet, 'topup', 'seed');

        $bought = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);
        $account = Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $bought->id, 'external_id' => 'acc-1', 'status' => 'limited',
            'expires_at' => now()->addDays(10), 'data_limit_gb' => 50, 'used_traffic_bytes' => 50 * 1073741824,
            'meta' => ['auto_renew' => true, 'label' => 'سرویس من'],
        ], $accountAttrs));

        return ['tenant' => $tenant, 'user' => $user->fresh(), 'account' => $account];
    }

    private function sent(): string
    {
        $out = '';
        foreach ($this->sender->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return (string) preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', fn ($m) => mb_convert_encoding(pack('H*', $m[1]), 'UTF-8', 'UTF-16BE'), $out);
    }
}
