<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Panels\WgPanel\WgPanelAdapter;
use App\Services\Provisioning\ProvisioningService;
use App\Support\ConfigDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;
use Throwable;

/**
 * The bot's whole purchase path against the LIVE «WGPanel جیرجیرک»: a paid order, ProvisioningService,
 * the panel, the customer's delivery, a renewal, and the account deleted again.
 *
 * Skipped unless asked for — it creates a real account on a real panel. The panel and a key made on
 * it (API Keys, all five permissions) are given for this one run, the way a shop gives them to the
 * add-panel wizard; nothing is read from or written to .env:
 *   WGPANEL_LIVE_URL=https://wg.example.com WGPANEL_LIVE_KEY_ID=wgk_… WGPANEL_LIVE_KEY_SECRET=… \
 *     php artisan test tests/Feature/WgPanelLiveTest.php
 * The database is still sqlite :memory: (phpunit.xml forces it); only the panel is real. Telegram is
 * the fake every test gets.
 */
class WgPanelLiveTest extends TestCase
{
    use RefreshDatabase;

    private ?string $created = null;

    private ?Panel $panel = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (! getenv('WGPANEL_LIVE_URL') || ! getenv('WGPANEL_LIVE_KEY_ID') || ! getenv('WGPANEL_LIVE_KEY_SECRET')) {
            $this->markTestSkipped('Live WGPanel check: set WGPANEL_LIVE_URL, WGPANEL_LIVE_KEY_ID and WGPANEL_LIVE_KEY_SECRET.');
        }
    }

    protected function tearDown(): void
    {
        if ($this->created !== null && $this->panel !== null) {
            try {
                app(PanelAdapterFactory::class)->make($this->panel)->deleteAccount($this->created);
            } catch (Throwable) {
                // reported by the assertion that failed first
            }
        }

        parent::tearDown();
    }

    public function test_the_bot_sells_renews_and_delivers_a_live_wireguard_account(): void
    {
        $tenant = Tenant::create([
            'slug' => 'wglive', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:WGLIVE', 'bot_username' => 'wglivebot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900], 'delivery_mode' => 'configs'],
        ]);
        // As a seller's wizard stores it: key id as the username, secret as the password.
        $this->panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'wgpanel', 'name' => 'WG live',
            'base_url' => rtrim((string) getenv('WGPANEL_LIVE_URL'), '/'),
            'username' => (string) getenv('WGPANEL_LIVE_KEY_ID'), 'password' => (string) getenv('WGPANEL_LIVE_KEY_SECRET'),
            'status' => 'active', 'audience' => 'all',
        ]);
        $adapter = app(PanelAdapterFactory::class)->make($this->panel);
        $this->assertTrue($adapter->health()->reachable, (string) $adapter->health()->error);

        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $this->panel->id, 'name' => 'WireGuard',
            'external_ref' => WgPanelAdapter::DEFAULT_LOCATION, 'protocol' => 'wireguard',
            'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'WG 1GB',
            'duration_days' => 1, 'data_limit_gb' => 1, 'protocols' => ['wireguard'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);
        // Far outside real Telegram ids, so the external_ref can never be a real customer's.
        $tg = 990_000_000_000 + random_int(1, 999_999);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $tg, 'first_name' => 'Live']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);

        // ── buy ──
        $account = app(ProvisioningService::class)->provision($order);
        $this->created = $account->external_id;

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $account->external_id);
        $this->assertSame('active', $account->status);
        $this->assertEqualsWithDelta(1.0, (float) $account->data_limit_gb, 0.001);
        $remote = $adapter->getAccount($account->external_id);
        $this->assertSame("tg:{$tg}:{$order->id}", $remote->raw['external_ref']);
        $this->assertEqualsWithDelta(now()->addDay()->getTimestamp(), $remote->expiresAt->getTimestamp(), 300);

        // ── deliver ──
        $conf = $adapter->configFiles($account->external_id)[0] ?? null;
        $this->assertNotNull($conf, 'the panel served a .conf');
        $this->assertMatchesRegularExpression('/^\s*Endpoint\s*=\s*\S+/m', $conf->contents);

        $bot = Nutgram::fake();
        $this->assertTrue(ConfigDelivery::send($bot, $tg, $account->fresh()));
        $sent = '';
        foreach ($bot->getRequestHistory() as $req) {
            if (isset($req['request'])) {
                $sent .= TelegramRequests::raw($req['request']);
            }
        }
        $this->assertStringContainsString('filename="'.$conf->filename.'"', $sent);
        $this->assertStringContainsString('filename="wireguard-qr.png"', $sent);

        // ── renew ──
        $renew = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);
        $renewed = app(ProvisioningService::class)->renew($renew);
        $this->assertSame('active', $renewed->status);
        $this->assertEqualsWithDelta(1.0, (float) $renewed->data_limit_gb, 0.001);
        $this->assertEqualsWithDelta(now()->addDay()->getTimestamp(), $adapter->getAccount($account->external_id)->expiresAt->getTimestamp(), 300);

        // ── switch off, on, delete ──
        $this->assertSame('disabled', $adapter->setEnabled($account->external_id, false)->status);
        $this->assertSame('active', $adapter->setEnabled($account->external_id, true)->status);
        $adapter->deleteAccount($account->external_id);
        $this->created = null;
        $this->assertSame([], $adapter->getAccounts([$account->external_id]));
        $this->assertSame([], $adapter->unreadable());

        $this->assertInstanceOf(Account::class, $account);
    }
}
