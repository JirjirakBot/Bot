<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\XuiLikeAdapter;
use Tests\TestCase;

/**
 * «افزایش حجم» retried after the panel already added the gigabytes.
 *
 * addTraffic() is the one RELATIVE write on the purchase path — every other one (extend, setDataLimit,
 * setIpLimit) is told an absolute value computed from the local row, so running it twice lands on the
 * same figure. The volume add is followed by a second panel call (ReEnable's setEnabled, on exactly
 * the x-ui client that switched itself off because its volume ran out — the customer this product is
 * sold to). When that second call times out the job fails, the queue retries, and every retry asked
 * the panel for another 20 GB: three tries, 60 GB on a 20 GB purchase, with the shop's package
 * charged for one.
 */
class ProvisionAddTrafficRetryTest extends TestCase
{
    use RefreshDatabase;

    private Account $account;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        XuiLikeAdapter::$enabled = [];
        XuiLikeAdapter::$calls = [];
        XuiLikeAdapter::$failEnable = false;
        $this->app->instance(PanelAdapterFactory::class, new class extends PanelAdapterFactory
        {
            public function make(Panel $panel): PanelAdapter
            {
                return new XuiLikeAdapter($panel);
            }
        });
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        TelegramSender::flushBots();

        $tenant = Tenant::create([
            'slug' => 'addgb', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:ADDGB', 'bot_username' => 'addgbbot',
            'branding' => ['admin_ids' => [999]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 555, 'wallet_balance' => 0]);
        $sold = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 90000,
        ]);
        $this->account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'location_id' => $location->id, 'order_id' => $sold->id, 'external_id' => 'acc-addgb',
            'data_limit_gb' => 100.0, 'used_traffic_bytes' => 100 * 1073741824,
            'status' => 'limited', 'expires_at' => now()->addDays(10),
        ]);
        // x-ui switched the client off when the 100 GB ran out.
        XuiLikeAdapter::$enabled['acc-addgb'] = false;

        $this->order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'paid', 'amount' => 20000,
            'meta' => ['account_id' => $this->account->id, 'add_gb' => 20],
        ]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function runJob(): void
    {
        (new ProvisionAccountJob($this->order->id))->handle(app(ProvisioningService::class));
    }

    public function test_a_retry_after_the_volume_landed_does_not_add_it_again(): void
    {
        // Attempt one: the 20 GB lands, then switching the client back on times out.
        XuiLikeAdapter::$failEnable = true;
        try {
            $this->runJob();
            $this->fail('the first attempt should have failed on the switch');
        } catch (RuntimeException) {
        }
        $this->assertSame('failed', $this->order->fresh()->status);

        // The queue's retry, with the panel answering again.
        XuiLikeAdapter::$failEnable = false;
        $this->runJob();

        $adds = array_values(array_filter(XuiLikeAdapter::$calls, fn ($c) => $c === 'addTraffic'));
        $this->assertCount(1, $adds, 'the panel was asked for the purchased volume more than once');
        $this->assertSame('active', $this->order->fresh()->status);
        $this->assertEqualsWithDelta(120.0, (float) $this->account->fresh()->data_limit_gb, 0.001);
        $this->assertTrue(XuiLikeAdapter::$enabled['acc-addgb'], 'the retry still switches the client on');
    }

    /**
     * Volume on a service whose TIME has run out (a referral reward, a bulk gift, an invoice paid
     * after the date passed) does not bring it back — the panel refuses it on the date — so the row
     * must not be written «active» on the strength of the gigabytes.
     */
    public function test_volume_on_a_service_past_its_end_date_leaves_it_expired(): void
    {
        $this->account->update(['expires_at' => now()->subDay()]);

        $this->runJob();

        $this->assertSame('active', $this->order->fresh()->status);
        $this->assertEqualsWithDelta(120.0, (float) $this->account->fresh()->data_limit_gb, 0.001);
        $this->assertSame('expired', $this->account->fresh()->status);
    }

    public function test_a_second_add_volume_order_on_the_same_service_still_adds(): void
    {
        $this->runJob();

        $again = Order::create([
            'tenant_id' => $this->order->tenant_id, 'bot_user_id' => $this->order->bot_user_id, 'type' => 'new',
            'status' => 'paid', 'amount' => 20000,
            'meta' => ['account_id' => $this->account->id, 'add_gb' => 20],
        ]);
        (new ProvisionAccountJob($again->id))->handle(app(ProvisioningService::class));

        $adds = array_values(array_filter(XuiLikeAdapter::$calls, fn ($c) => $c === 'addTraffic'));
        $this->assertCount(2, $adds, 'each paid order adds its own volume');
        $this->assertEqualsWithDelta(140.0, (float) $this->account->fresh()->data_limit_gb, 0.001);
    }
}
