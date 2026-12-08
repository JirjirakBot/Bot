<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\SendExpiryRemindersJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;
use App\Panels\PanelAdapterFactory;

/**
 * Two quiet-down rules, one test per sender.
 *
 * 1. A PasarGuard service with a reserved renewal (`accounts.meta.next_plan`) is switched to its new
 *    period by the panel itself when this one ends: no expiry/volume noise, no grace, no
 *    local «expired» flip, never purged — and the same sender still works for a service without one.
 * 2. On a 3x-ui panel set to HWID-only, `accounts.ip_limit` is a DEVICE cap: the address count is not
 *    compared to it. `both` keeps the comparison.
 */
class ReservedRenewalQuietTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Tenant $tenant;

    private Nutgram $fakeBot;

        protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function reservation(): array
    {
        return ['next_plan' => ['order_id' => 1, 'plan' => '50GB', 'data_gb' => 50, 'seconds' => 2592000]];
    }

    private function account(array $attrs = [], bool $reserved = false, string $type = 'pasarguard', array $panelMeta = []): Account
    {
        $n = ++$this->n;
        $user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 800 + $n, 'first_name' => 'A', 'wallet_balance' => 0]);
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => $type, 'name' => "P{$n}",
            'base_url' => "http://p{$n}.test", 'token' => 't', 'status' => 'active', 'audience' => 'all', 'meta' => $panelMeta,
        ]);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create(array_merge([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => "svc{$n}", 'status' => 'active',
            'data_limit_gb' => 10, 'used_traffic_bytes' => 0, 'expires_at' => now()->addDays(20),
            'meta' => $reserved ? $this->reservation() : [],
        ], $attrs))->fresh();
    }

    private function texts(): array
    {
        $out = [];
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            if (is_array($body)) {
                $out[] = (string) ($body['text'] ?? '');
            }
        }

        return $out;
    }

    // ── 1. reserved renewal ─────────────────────────────────────────────

    public function test_expiry_reminders_skip_a_reserved_service_and_still_remind_a_plain_one(): void
    {
        $reserved = $this->account(['expires_at' => now()->addDay()], reserved: true);
        $plain = $this->account(['expires_at' => now()->addDay()]);

        SendExpiryRemindersJob::dispatchSync($this->tenant->id);

        $this->assertSame([], $reserved->fresh()->meta['reminders_sent'] ?? []);
        $this->assertNotEmpty($plain->fresh()->meta['reminders_sent'] ?? []);
        $this->assertCount(1, $this->texts());
    }

    public function test_the_reminder_command_does_not_dispatch_for_a_shop_with_only_reserved_services(): void
    {
        $this->account(['expires_at' => now()->addDay()], reserved: true);
        Bus::fake();

        $this->artisan('bot:expiry-reminders')->assertSuccessful();
        Bus::assertNotDispatched(SendExpiryRemindersJob::class);

        $this->account(['expires_at' => now()->addDay()]);
        $this->artisan('bot:expiry-reminders')->assertSuccessful();
        Bus::assertDispatched(SendExpiryRemindersJob::class);
    }

    public function test_traffic_alerts_skip_a_reserved_service_and_still_fire_for_a_plain_one(): void
    {
        $reserved = $this->account(['external_id' => 'res'], reserved: true, type: '3x-ui');
        $plain = $this->account(['external_id' => 'plain'], type: '3x-ui');
        // The fake reports a 10 GB cap: 9.6 GB is 96%.
        FakePanelAdapter::$usedBytes = ['res' => (int) (9.6 * 1073741824), 'plain' => (int) (9.6 * 1073741824)];
        FakePanelAdapter::$expiries = ['res' => now()->addDays(20), 'plain' => now()->addDays(20)];

        $this->artisan('bot:sync-accounts')->assertSuccessful();

        $this->assertEmpty($reserved->fresh()->meta['traffic_alerts'] ?? []);
        $this->assertNotEmpty($plain->fresh()->meta['traffic_alerts'] ?? []);
        $this->assertCount(1, $this->texts());
    }

    public function test_the_local_auto_expire_waits_for_the_panel_on_a_reserved_service(): void
    {
        $reserved = $this->account(['expires_at' => now()->subMinutes(5)], reserved: true);
        $plain = $this->account(['expires_at' => now()->subMinutes(5)]);
        $stale = $this->account(['expires_at' => now()->subDays(3)], reserved: true);

        // The sweep half only: no panel is polled, so no sync can rewrite the rows.
        $this->artisan('bot:sync-accounts', ['--panel' => 999999])->assertSuccessful();

        $this->assertSame('active', $reserved->fresh()->status, 'the panel switches it to the new period');
        $this->assertSame('expired', $plain->fresh()->status);
        $this->assertSame('expired', $stale->fresh()->status, 'a reservation the panel never consumed does not hold it forever');
    }

    public function test_purge_never_deletes_a_reserved_service(): void
    {
        $reserved = $this->account(['status' => 'expired', 'expires_at' => now()->subDays(30)], reserved: true);
        $plain = $this->account(['status' => 'expired', 'expires_at' => now()->subDays(30)]);
        Http::fake(fn () => Http::response([], 200));

        $this->artisan('bot:purge')->assertSuccessful();

        $this->assertNotNull(Account::find($reserved->id));
        $this->assertNull(Account::find($plain->id));
    }

    public function test_grace_never_extends_a_reserved_service(): void
    {
        $reserved = $this->account(['status' => 'expired', 'expires_at' => now()->subHours(3)], reserved: true, type: 'marzban');

        $this->artisan('bot:apply-grace')->assertSuccessful();

        $this->assertNotTrue($reserved->fresh()->meta['grace_granted'] ?? false);
    }

    public function test_grace_still_reaches_a_plain_expired_service(): void
    {
        $plain = $this->account(['status' => 'expired', 'expires_at' => now()->subHours(3)], type: 'marzban');

        $this->artisan('bot:apply-grace')->assertSuccessful();

        $this->assertTrue((bool) ($plain->fresh()->meta['grace_granted'] ?? false), 'the normal path is untouched');
    }

        // ── 2. HWID-only: no IP-vs-cap comparison ───────────────────────────

    private function climb(Account $a, int $passes = 4): void
    {
        FakePanelAdapter::$online = [$a->external_id];
        for ($i = 1; $i <= $passes; $i++) {
            FakePanelAdapter::$onlineIpCounts = [$a->external_id => 7 * $i];
            $this->artisan('bot:sync-accounts')->assertSuccessful();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [], 'grace_days' => 2, 'churn' => ['enabled' => true], 'sharing' => ['enabled' => true]],
            'switches' => ['notify_ip_limit' => true],
        ]);
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }
}
