<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\BroadcastMessageJob;
use App\Jobs\SendExpiryRemindersJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\ScheduledBroadcast;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A sweep must reach every shop that wants it, however many rows the others leave lying around.
 *
 * The shape these crons shared: «the first N rows by id» in a window, then skip in PHP the rows of
 * shops with the feature off — and never stamp them. They were the first N again tomorrow, so once
 * the shops without the feature had N rows in the window the sweep did nothing for the shops with
 * it. Features ship off, so that was most shops, and the ones starved had the higher ids.
 *
 * Each test builds exactly that: `limit` rows from a shop with the feature off, created first, and
 * one row from a shop with it on — and asserts the one is reached.
 */
class CronFairnessTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Nutgram $bot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->bot);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** @return array{0: Tenant, 1: Panel} */
    private function shop(array $branding = []): array
    {
        $i = ++$this->n;
        $tenant = Tenant::create([
            'slug' => 'fair'.$i.Str::random(3), 'name' => 'S', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:F{$i}", 'branding' => array_merge(['admin_ids' => [900]], $branding),
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => "http://f{$i}.test",
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);

        return [$tenant, $panel];
    }

    private function account(Tenant $tenant, Panel $panel, array $attrs = [], int $paid = 1000): Account
    {
        $i = ++$this->n;
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 50000 + $i, 'first_name' => 'C']);
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'active', 'amount' => $paid, 'currency' => 'IRT']);

        return Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => "acc{$i}", 'data_limit_gb' => 10, 'status' => 'active',
        ], $attrs));
    }

    public function test_grace_reaches_the_shop_that_grants_it(): void
    {
        [$off, $offPanel] = $this->shop();   // grace ships at zero days
        foreach (range(1, 3) as $_) {
            $this->account($off, $offPanel, ['expires_at' => now()->subHours(3)]);
        }
        [$on, $onPanel] = $this->shop(['grace_days' => 2]);
        $wanted = $this->account($on, $onPanel, ['expires_at' => now()->subHours(3)]);

        $this->artisan('bot:apply-grace', ['--limit' => 3])->assertSuccessful();

        $this->assertTrue((bool) ($wanted->fresh()->meta['grace_granted'] ?? false));
    }

        public function test_the_usage_digest_reaches_the_shop_that_sends_it_and_only_early_in_the_month(): void
    {
        [$off, $offPanel] = $this->shop();   // ships off
        foreach (range(1, 3) as $_) {
            $this->account($off, $offPanel, ['expires_at' => now()->addDays(10)]);
        }
        [$on, $onPanel] = $this->shop();
        $on->update(['switches' => ['notify_usage_digest' => true]]);
        $wanted = $this->account($on, $onPanel, ['expires_at' => now()->addDays(10)]);

        $this->travelTo(now()->startOfMonth()->addDays(9)->setTime(10, 0));
        $this->artisan('bot:usage-digest', ['--limit' => 3])->assertSuccessful();
        $this->assertNull($wanted->fresh()->usage_digest_month, 'not mid-month');

        $this->travelTo(now()->startOfMonth()->addMonth()->setTime(10, 0));
        $this->artisan('bot:usage-digest', ['--limit' => 3])->assertSuccessful();
        $this->assertSame(now()->format('Y-m'), $wanted->fresh()->usage_digest_month);
    }

    public function test_the_never_connected_nudge_reaches_the_shop_that_sends_it(): void
    {
        // Already nudged, on a panel that cannot report connections, or in a shop with the nudge off:
        // each skipped in PHP and never stamped, they were the first N every day.
        [$off, $offPanel] = $this->shop();
        $off->update(['switches' => ['cron_inactive' => false]]);
        foreach (range(1, 2) as $_) {
            $this->account($off, $offPanel, ['created_at' => now()->subDays(5)]);
        }
        [$on, $onPanel] = $this->shop();
        $this->account($on, $onPanel, ['created_at' => now()->subDays(5), 'meta' => ['inactive_notified' => true]]);
        $wanted = $this->account($on, $onPanel, ['created_at' => now()->subDays(5)]);

        $this->artisan('bot:notify-inactive', ['--limit' => 3])->assertSuccessful();

        $this->assertTrue((bool) ($wanted->fresh()->meta['inactive_notified'] ?? false));
    }

    public function test_a_service_bought_long_ago_is_not_told_it_has_not_connected_yet(): void
    {
        [$on, $onPanel] = $this->shop();
        $old = $this->account($on, $onPanel, ['created_at' => now()->subDays(45)]);

        $this->artisan('bot:notify-inactive')->assertSuccessful();

        $this->assertFalse((bool) ($old->fresh()->meta['inactive_notified'] ?? false));
    }

    public function test_already_alerted_tickets_do_not_hide_a_new_one_from_the_sla_alert(): void
    {
        // Twenty alerted-but-unanswered tickets were the whole page, and nothing new was reported.
        [$shop] = $this->shop();
        $customer = BotUser::create(['tenant_id' => $shop->id, 'telegram_id' => 51999, 'first_name' => 'C']);
        foreach (range(1, 20) as $_) {
            Ticket::create([
                'tenant_id' => $shop->id, 'bot_user_id' => $customer->id, 'status' => 'open',
                'last_message_at' => now()->subDays(3), 'meta' => ['sla_alerted_at' => now()->subDays(2)->toIso8601String()],
            ]);
        }
        $new = Ticket::create([
            'tenant_id' => $shop->id, 'bot_user_id' => $customer->id, 'status' => 'open', 'last_message_at' => now()->subDays(2),
        ]);

        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $this->assertNotNull($new->fresh()->meta['sla_alerted_at'] ?? null);
    }

    public function test_an_offline_shops_scheduled_messages_do_not_hold_everyone_elses(): void
    {
        [$off] = $this->shop();
        $off->update(['switches' => ['bot' => false]]);
        foreach (range(1, 100) as $_) {
            ScheduledBroadcast::create(['tenant_id' => $off->id, 'message' => 'x', 'send_at' => now()->subHours(2), 'segment' => 'all']);
        }
        [$on] = $this->shop();
        $wanted = ScheduledBroadcast::create(['tenant_id' => $on->id, 'message' => 'hello', 'send_at' => now()->subMinute(), 'segment' => 'all']);

        $this->artisan('bot:scheduled-broadcasts')->assertSuccessful();

        $this->assertNotNull($wanted->fresh()->sent_at);
        Queue::assertPushed(BroadcastMessageJob::class, fn ($job) => $job->message === 'hello');
    }

    public function test_a_scheduled_message_long_past_its_time_is_not_sent_late(): void
    {
        // A shop suspended through its «this weekend only» comes back a week later.
        [$on] = $this->shop();
        $stale = ScheduledBroadcast::create([
            'tenant_id' => $on->id, 'message' => 'weekend sale', 'send_at' => now()->subDays(5), 'segment' => 'all', 'admin_chat_id' => 900,
        ]);

        $this->artisan('bot:scheduled-broadcasts')->assertSuccessful();

        Queue::assertNotPushed(BroadcastMessageJob::class);
        $this->assertNotNull($stale->fresh()->sent_at, 'claimed, so it is not reconsidered');
        $this->assertStringContainsString('ارسال نشد', $this->sent());
    }

    public function test_the_meter_does_not_spend_its_run_on_empty_wallets(): void
    {
        [$on, $onPanel] = $this->shop();
        foreach (range(1, 3) as $_) {
            $a = $this->account($on, $onPanel);
            $a->forceFill(['metered_suspended' => true])->save();
        }
        $funded = $this->account($on, $onPanel);
        $funded->forceFill(['metered_suspended' => true])->save();
        $funded->botUser->forceFill(['wallet_balance' => 50000])->save();

        $this->artisan('bot:meter', ['--limit' => 3])
            ->expectsOutputToContain('Considered 1 suspended metered services')
            ->assertSuccessful();
    }

    public function test_purge_reaches_the_shop_that_wants_it_and_leaves_a_suspended_one_alone(): void
    {
        [$off, $offPanel] = $this->shop();
        $off->update(['switches' => ['cron_purge' => false]]);
        foreach (range(1, 3) as $_) {
            $this->account($off, $offPanel, ['status' => 'expired', 'expires_at' => now()->subDays(40)]);
        }
        [$gone, $gonePanel] = $this->shop();
        $gone->update(['status' => 'suspended']);
        $kept = $this->account($gone, $gonePanel, ['status' => 'expired', 'expires_at' => now()->subDays(40)]);
        [$on, $onPanel] = $this->shop();
        $wanted = $this->account($on, $onPanel, ['status' => 'expired', 'expires_at' => now()->subDays(40)]);

        $this->artisan('bot:purge', ['--limit' => 3])->assertSuccessful();

        $this->assertNull($wanted->fresh(), 'purged');
        $this->assertNotNull($kept->fresh(), 'a suspended shop is not purged against a panel that is probably gone');
    }

    public function test_a_service_whose_volume_ran_out_is_still_reminded_of_its_expiry(): void
    {
        [$on, $onPanel] = $this->shop();
        $limited = $this->account($on, $onPanel, ['status' => 'limited', 'expires_at' => now()->addDays(2)]);

        // The command only picks the shops; the job sends. Both are asked.
        $this->artisan('bot:expiry-reminders')->assertSuccessful();
        Queue::assertPushed(SendExpiryRemindersJob::class, fn ($job) => $job->tenantId === $on->id);
        (new SendExpiryRemindersJob($on->id))->handle();

        $this->assertNotEmpty($limited->fresh()->meta['reminders_sent'] ?? []);
    }

    /** Everything the fake bot sent, decoded. */
    private function sent(): string
    {
        $out = '';
        foreach ($this->bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= json_encode(TelegramRequests::decode($r['request']), JSON_UNESCAPED_UNICODE);
            }
        }

        return $out;
    }

    public function test_emergency_configs_reach_the_shop_that_sends_them(): void
    {
        [$off, $offPanel] = $this->shop();   // the feature ships off
        foreach (range(1, 3) as $_) {
            $this->account($off, $offPanel, ['status' => 'expired', 'expires_at' => now()->subHours(3)]);
        }
        [$on, $onPanel] = $this->shop(['emergency' => ['enabled' => true, 'auto_on_expiry' => true, 'panel_id' => null]]);
        $wanted = $this->account($on, $onPanel, ['status' => 'expired', 'expires_at' => now()->subHours(3)]);

        $this->artisan('bot:emergency-configs', ['--limit' => 3])->assertSuccessful();

        // Reached: claimed for an offer. There is no emergency server in this world, so the claim is
        // handed back (false) for the next run — but a shop never reached has no claim at all.
        $this->assertArrayHasKey('emergency_offered', $wanted->fresh()->meta ?? []);
    }
}
