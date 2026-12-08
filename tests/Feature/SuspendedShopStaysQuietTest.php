<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\BroadcastMessageJob;
use App\Jobs\ChannelPostJob;
use App\Jobs\SendExpiryRemindersJob;
use App\Jobs\SendUpstreamOutageNoticeJob;
use App\Jobs\SyncPanelNodesJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Services\PanelNodeSyncService;
use App\Support\SweepScope;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Work queued before a shop was suspended still runs after it — so every job that messages
 * customers or calls panels re-asks, in handle(), whether the shop is still trading.
 *
 * And «the shop» includes its PARENT: a reseller sub-bot sells the parent seller's servers, and a
 * seller's suspension is not written onto the sub-bot's own row. Tenant::isOperational() asks both.
 */
class SuspendedShopStaysQuietTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7501;

    private const CUSTOMER = 7502;

    private Nutgram $fake;

    protected function setUp(): void
    {
        parent::setUp();
        TelegramSender::flushBots();
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    // ── the helper ──────────────────────────────────────────────────────────────────────────

    public function test_a_sub_bot_is_down_when_its_parent_is(): void
    {
        $parent = $this->shop('opar', 'active');
        $sub = $this->subBot($parent, 'osub');
        $this->assertTrue($sub->isOperational());

        $parent->update(['status' => 'suspended']);

        $this->assertTrue($sub->fresh()->isActive(), 'the sub-bot row itself still says active');
        $this->assertFalse($sub->fresh()->isOperational(), 'but it is not trading');
        $this->assertFalse($parent->fresh()->isOperational());
    }

    public function test_the_sweep_scope_drops_a_suspended_sellers_sub_bot_rows(): void
    {
        $parent = $this->shop('spar', 'suspended');
        $sub = $this->subBot($parent, 'ssub');
        $live = $this->shop('slive', 'active');
        $this->customer($sub);
        $this->customer($live);

        $ids = BotUser::acrossTenants()->forActiveTenant()->pluck('tenant_id')->unique()->values()->all();

        $this->assertSame([$live->id], $ids);
    }

    public function test_the_sweep_shop_list_drops_a_suspended_sellers_sub_bot(): void
    {
        $parent = $this->shop('qpar', 'suspended');
        $sub = $this->subBot($parent, 'qsub');
        $live = $this->shop('qlive', 'active');
        $liveSub = $this->subBot($live, 'qlsub');

        $ids = SweepScope::tenantIds(fn () => true);

        $this->assertSame([$live->id, $liveSub->id], $ids);
        $this->assertNotContains($sub->id, $ids);
    }

    // ── 7. the webhook ──────────────────────────────────────────────────────────────────────

    /**
     * Down like a suspended bot — nothing it is sent is processed — but answered 200 with an «unavailable for
     * now» for whoever wrote, instead of a 403 Telegram queues and retries (UpstreamOutage).
     */
    public function test_a_suspended_sellers_sub_bot_does_nothing_with_its_webhook_but_say_it_is_unavailable(): void
    {
        Queue::fake();
        $parent = $this->shop('wpar', 'suspended');
        $sub = $this->subBot($parent, 'wsub');

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $sub->webhook_secret])
            ->postJson("/bot/webhook/{$sub->webhook_secret}", [
                'update_id' => 1,
                'message' => [
                    'message_id' => 1, 'date' => time(), 'text' => '/start',
                    'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                    'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
                ],
            ])
            ->assertNoContent();

        $this->assertSame(0, BotUser::acrossTenants()->where('tenant_id', $sub->id)->count(), 'the update was not processed');
        Queue::assertPushed(SendUpstreamOutageNoticeJob::class, fn ($j) => $j->tenantId === $sub->id && $j->chatId === self::CUSTOMER);
    }

    // ── 6. the jobs ─────────────────────────────────────────────────────────────────────────

    /** The control: the same fixtures DO reach the customer while the shop trades. */
    public function test_a_trading_shop_still_reminds_broadcasts_and_posts(): void
    {
        $tenant = $this->shop('xlive', 'active');
        $this->expiringService($tenant);

        $this->assertSame(1, (new SendExpiryRemindersJob($tenant->id))->handle());
        (new BroadcastMessageJob($tenant->id, [self::CUSTOMER], 'سلام', null, 'batch-live', totalRecipients: 1))->handle();
        (new ChannelPostJob($tenant->id, [['id' => -1001234, 'title' => 'کانال']], 'پست'))->handle();

        $this->assertGreaterThanOrEqual(2, $this->sends(self::CUSTOMER));
        $this->assertSame(1, $this->sends(-1001234));
    }

    public function test_expiry_reminders_do_not_go_out_for_a_suspended_shop(): void
    {
        $tenant = $this->shop('xdead', 'suspended');
        $this->expiringService($tenant);

        $this->assertSame(0, (new SendExpiryRemindersJob($tenant->id))->handle());
        $this->assertSame(0, $this->sends());
    }

    public function test_expiry_reminders_do_not_go_out_for_a_suspended_sellers_sub_bot(): void
    {
        $parent = $this->shop('xpar', 'suspended');
        $sub = $this->subBot($parent, 'xsub');
        $this->expiringService($sub);

        $this->assertSame(0, (new SendExpiryRemindersJob($sub->id))->handle());
        $this->assertSame(0, $this->sends());
    }

    public function test_a_broadcast_chunk_stops_for_a_suspended_shop_and_still_checks_in(): void
    {
        $tenant = $this->shop('bdead', 'suspended');
        $this->customer($tenant);

        (new BroadcastMessageJob($tenant->id, [self::CUSTOMER], 'سلام', null, 'batch-dead', totalRecipients: 1))->handle();

        $this->assertSame(0, $this->sends(self::CUSTOMER), 'nobody hears from a suspended shop');
        $this->assertSame(1, (int) Cache::get('bcast:batch-dead:failed', 0), 'the chunk is counted, so the summary closes');
    }

    public function test_a_channel_post_does_not_go_out_for_a_suspended_shop(): void
    {
        $tenant = $this->shop('cdead', 'suspended');

        (new ChannelPostJob($tenant->id, [['id' => -1001234, 'title' => 'کانال']], 'پست'))->handle();

        $this->assertSame(0, $this->sends());
    }

    public function test_a_queued_node_sync_skips_a_suspended_shops_panel(): void
    {
        $panel = $this->panel($this->shop('ndead', 'suspended'));
        $this->mock(PanelNodeSyncService::class, fn ($m) => $m->shouldNotReceive('sync'));

        app()->call([new SyncPanelNodesJob($panel->id), 'handle']);
        app()->call([new SyncPanelNodesJob($panel->id, self::ADMIN), 'handle']);
    }

    public function test_a_queued_scheduled_node_sync_skips_a_panel_disabled_since(): void
    {
        $panel = $this->panel($this->shop('ndis', 'active'), 'disabled');
        $this->mock(PanelNodeSyncService::class, fn ($m) => $m->shouldNotReceive('sync'));

        app()->call([new SyncPanelNodesJob($panel->id), 'handle']);
    }

    /** The admin asked, and is waiting for the answer: a disabled panel's own sync still runs. */
    public function test_an_admins_own_node_sync_still_runs_on_a_disabled_panel(): void
    {
        $panel = $this->panel($this->shop('nadm', 'active'), 'disabled');
        $this->mock(PanelNodeSyncService::class, fn ($m) => $m->shouldReceive('sync')->once()->andReturn([]));

        app()->call([new SyncPanelNodesJob($panel->id, self::ADMIN), 'handle']);
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────

    private function shop(string $slug, string $status): Tenant
    {
        $tenant = Tenant::create([
            'slug' => $slug, 'name' => $slug, 'type' => 'seller', 'status' => $status,
            'currency' => 'IRT', 'bot_token' => '1:'.$slug, 'bot_username' => $slug.'bot',
            'webhook_secret' => $slug.'-secret',
            'branding' => ['name' => $slug, 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Owner']);

        return $tenant;
    }

    private function subBot(Tenant $parent, string $slug): Tenant
    {
        return Tenant::create([
            'slug' => $slug, 'name' => $slug, 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $parent->id, 'currency' => 'IRT', 'bot_token' => '2:'.$slug,
            'bot_username' => $slug.'bot', 'webhook_secret' => $slug.'-secret', 'branding' => ['name' => $slug],
        ]);
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);
    }

    private function panel(Tenant $tenant, string $status = 'active'): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'https://p.test', 'username' => 'u', 'password' => 'p',
            'status' => $status, 'audience' => 'all',
        ]);
    }

    private function expiringService(Tenant $tenant): void
    {
        $user = $this->customer($tenant);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1, 'currency' => 'IRT',
        ]);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
            'panel_id' => $this->panel($tenant)->id, 'external_id' => $tenant->slug.'_1',
            'status' => 'active', 'expires_at' => now()->addDay(),
        ]);
    }

    private function sends(?int $chatId = null): int
    {
        $n = 0;
        foreach ($this->fake->getRequestHistory() as $call) {
            if (! isset($call['request'])) {
                continue;
            }
            $uri = (string) $call['request']->getUri();
            if (! preg_match('/(sendMessage|sendPhoto|copyMessage)$/', $uri)) {
                continue;
            }
            $body = TelegramRequests::decode($call['request']) ?? [];
            if ($chatId === null || (int) ($body['chat_id'] ?? 0) === $chatId) {
                $n++;
            }
        }

        return $n;
    }
}
