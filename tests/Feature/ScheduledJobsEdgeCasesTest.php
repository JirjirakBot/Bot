<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\BroadcastMessageJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\MaintenanceSettings;
use App\Support\TelegramSender;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Edge cases of the scheduled notification sweeps, found in an audit of the crons.
 *
 *  - bot:maintenance-notify: the notice is stamped BEFORE it is queued, and handed back when queueing fails.
 *  - bot:emergency-configs: an «unavailable» answer hands the offer back.
 */
class ScheduledJobsEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Nutgram $fake;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Emergency provisioning runs inline on the sync queue; it must not reach a real panel.
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        TelegramSender::flushBots();
        config(['services.telegram.broadcast_rate' => 100_000]);
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
                Mockery::close();
        parent::tearDown();
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function shop(array $attrs = []): Tenant
    {
        $i = ++$this->n;

        return Tenant::create(array_merge([
            'slug' => 'sj'.$i.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:SJ{$i}", 'bot_username' => "sjbot{$i}",
            'branding' => ['name' => 'Shop'],
        ], $attrs));
    }

    private function customer(Tenant $tenant, ?int $telegramId = null, bool $blocked = false, array $attrs = []): BotUser
    {
        $user = BotUser::create(array_merge([
            'tenant_id' => $tenant->id, 'telegram_id' => $telegramId ?? (50_000 + ++$this->n), 'first_name' => 'C',
        ], $attrs));
        if ($blocked) {
            $user->forceFill(['blocked_bot_at' => now()->subDay()])->save();
        }

        return $user->fresh();
    }

    private function panel(Tenant $tenant): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P'.++$this->n,
            'base_url' => 'http://sj'.$this->n.'.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    private function account(Tenant $tenant, Panel $panel, BotUser $user, array $attrs = [], int $paid = 1000, ?Plan $plan = null): Account
    {
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan?->id, 'type' => 'new',
            'status' => 'active', 'amount' => $paid, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'sj-'.uniqid(), 'data_limit_gb' => 50, 'used_traffic_bytes' => 0, 'status' => 'active',
        ], $attrs));
    }

    private function handler(): MockHandler
    {
        $handler = (new ReflectionProperty($this->fake::class, 'mockHandler'))->getValue($this->fake);
        assert($handler instanceof MockHandler);

        return $handler;
    }

    /** Queue one Telegram answer: 200 sent, 403 blocked, 500 transient. */
    private function answer(int $status): void
    {
        $this->handler()->append(new Response($status, [], json_encode(match ($status) {
            200 => ['ok' => true, 'result' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => 1, 'type' => 'private']]],
            403 => ['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'],
            default => ['ok' => false, 'error_code' => $status, 'description' => 'Internal Server Error'],
        })));
    }

    private function answerMany(int $status, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->answer($status);
        }
    }

    /** @return list<int> chat ids a sendMessage went to, in order */
    private function sentTo(): array
    {
        $out = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $out[] = (int) ((TelegramRequests::decode($r['request']) ?: [])['chat_id'] ?? 0);
        }

        return $out;
    }

    // ── 1. campaign repeats ─────────────────────────────────────────────

    // ── 2. referral contest ─────────────────────────────────────────────

    // ── 3. maintenance notice ───────────────────────────────────────────

    private function maintenance(Tenant $tenant, array $window): void
    {
        MaintenanceSettings::save($tenant, array_merge([
            'active' => true, 'starts_at' => now()->subMinute()->toDateTimeString(),
            'ends_at' => now()->addHour()->toDateTimeString(), 'message' => 'تعمیرات شبانه',
        ], $window));
    }

    public function test_the_maintenance_notice_goes_to_everyone_and_is_stamped(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->maintenance($tenant, []);

        $this->artisan('bot:maintenance-notify')->assertSuccessful();

        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => $job->segment === 'all');
        $this->assertTrue(MaintenanceSettings::forTenant($tenant->fresh())['announced_start']);
    }

    public function test_the_end_notice_is_broadcast_too(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->maintenance($tenant, [
            'starts_at' => now()->subHours(3)->toDateTimeString(), 'ends_at' => now()->subMinute()->toDateTimeString(),
            'announced_start' => true,
        ]);

        $this->artisan('bot:maintenance-notify')->assertSuccessful();

        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => true);
        $this->assertTrue(MaintenanceSettings::forTenant($tenant->fresh())['announced_end']);
    }

    /**
     * Stamped before queueing — a save that failed after the dispatch repeated the notice to the whole
     * base every five minutes — and handed back when the dispatch itself fails, so the notice is not
     * lost: the next run announces it.
     */
    public function test_the_start_stamp_is_written_before_the_dispatch_and_handed_back_if_it_fails(): void
    {
        $tenant = $this->shop();
        $this->maintenance($tenant, []);
        $seen = $this->dispatchBlowsUp($tenant, 'announced_start');

        $this->artisan('bot:maintenance-notify')->assertSuccessful();

        $this->assertTrue($seen->value, 'stamped before the queue was touched');
        $this->assertFalse(MaintenanceSettings::forTenant($tenant->fresh())['announced_start'] ?? true, 'handed back');

        // The queue is back: the next run announces it.
        $queued = 0;
        $bus = Mockery::mock(Dispatcher::class);
        $bus->shouldReceive('dispatch')->andReturnUsing(function ($job) use (&$queued) {
            $queued += $job instanceof BroadcastMessageJob ? 1 : 0;

            return null;
        });
        $this->app->instance(Dispatcher::class, $bus);
        $this->artisan('bot:maintenance-notify')->assertSuccessful();
        $this->assertSame(1, $queued);
        $this->assertTrue(MaintenanceSettings::forTenant($tenant->fresh())['announced_start']);
    }

    public function test_the_end_stamp_is_written_before_the_dispatch_and_handed_back_if_it_fails(): void
    {
        $tenant = $this->shop();
        $this->maintenance($tenant, [
            'starts_at' => now()->subHours(3)->toDateTimeString(), 'ends_at' => now()->subMinute()->toDateTimeString(),
            'announced_start' => true,
        ]);
        $seen = $this->dispatchBlowsUp($tenant, 'announced_end');

        $this->artisan('bot:maintenance-notify')->assertSuccessful();

        $this->assertTrue($seen->value, 'stamped before the queue was touched');
        $after = MaintenanceSettings::forTenant($tenant->fresh());
        $this->assertFalse($after['announced_end'] ?? true, 'handed back');
        $this->assertTrue($after['active'], 'still active, so the next run reconsiders it');
    }

    public function test_one_shop_whose_dispatch_fails_does_not_leave_the_next_shop_unannounced(): void
    {
        $first = $this->shop();
        $second = $this->shop();
        $this->maintenance($first, []);
        $this->maintenance($second, []);

        // The queue refuses the first shop's broadcast and takes the second one's.
        $queued = [];
        $refused = false;
        $bus = Mockery::mock(Dispatcher::class);
        $bus->shouldReceive('dispatch')->andReturnUsing(function ($job) use (&$queued, &$refused) {
            if (! $refused) {
                $refused = true;

                throw new RuntimeException('queue is down');
            }
            $queued[] = $job->tenantId;

            return null;
        });
        $this->app->instance(Dispatcher::class, $bus);

        $this->artisan('bot:maintenance-notify')->assertSuccessful();

        $this->assertSame([$second->id], $queued);
        $this->assertTrue(MaintenanceSettings::forTenant($second->fresh())['announced_start'] ?? false);
    }

    /** The queue refuses every dispatch; what `$key` read at that moment is kept in the returned box. */
    private function dispatchBlowsUp(Tenant $tenant, string $key): object
    {
        $seen = (object) ['value' => null];
        $bus = Mockery::mock(Dispatcher::class);
        $bus->shouldReceive('dispatch')->andReturnUsing(function () use ($tenant, $key, $seen) {
            $seen->value = (bool) (MaintenanceSettings::forTenant($tenant->fresh())[$key] ?? false);

            throw new RuntimeException('queue is down');
        });
        $this->app->instance(Dispatcher::class, $bus);

        return $seen;
    }

    }
