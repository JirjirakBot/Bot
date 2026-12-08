<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A free test nobody has connected to, half an hour in, is helped to connect while it still runs.
 *
 * notify-inactive waited three days; tests last two hours. In production almost no test was
 * ever nudged, and on one live shop about half the test-takers never used a megabyte.
 */
class TrialConnectNudgeTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 950;

    private ?Nutgram $sender = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sender);
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    public function test_an_unconnected_test_half_an_hour_in_is_helped_once(): void
    {
        $tenant = $this->shop();
        $trial = $this->trial($tenant);

        $this->artisan('bot:trial-connect-nudge')->assertSuccessful();
        $this->artisan('bot:trial-connect-nudge')->assertSuccessful();

        $sent = $this->sent();
        $this->assertSame(1, substr_count($sent, 'هنوز به سرویس تست'), 'nudged twice, or not at all');
        $this->assertStringContainsString('تست من', $sent, 'the service by its name, not the panel username');
        $this->assertStringContainsString("svclink:{$trial->id}", $sent);
        $this->assertStringContainsString('دقیقه از آن مانده', $sent, 'how long the test still runs');
        $this->assertTrue((bool) $trial->fresh()->meta['inactive_notified']);
    }

    public function test_a_test_that_is_in_use_is_left_alone(): void
    {
        $tenant = $this->shop();
        $this->trial($tenant, ['used_traffic_bytes' => 20 * 1048576]);
        $this->trial($tenant, ['last_connect_at' => now()->subMinutes(5)]);

        $this->artisan('bot:trial-connect-nudge')->assertSuccessful();

        $this->assertStringNotContainsString('هنوز به سرویس تست', $this->sent());
    }

    public function test_too_early_too_late_or_almost_over_is_not_nudged(): void
    {
        $tenant = $this->shop();
        $this->trial($tenant, ['created_at' => now()->subMinutes(10), 'last_sync_at' => now()]);
        $this->trial($tenant, ['created_at' => now()->subHours(30), 'last_sync_at' => now(), 'expires_at' => now()->addHour()]);
        $this->trial($tenant, ['expires_at' => now()->addMinutes(5)]);

        $this->artisan('bot:trial-connect-nudge')->assertSuccessful();

        $this->assertStringNotContainsString('هنوز به سرویس تست', $this->sent());
    }

    public function test_a_sync_from_before_the_window_is_not_evidence_and_is_asked_again_later(): void
    {
        $tenant = $this->shop();
        $trial = $this->trial($tenant, ['created_at' => now()->subMinutes(40), 'last_sync_at' => now()->subMinutes(35)]);

        $this->artisan('bot:trial-connect-nudge')->assertSuccessful();

        $this->assertStringNotContainsString('هنوز به سرویس تست', $this->sent());
        $this->assertEmpty($trial->fresh()->meta['inactive_notified'] ?? null, 'stamped without being told — never asked again');
    }

    public function test_a_paid_service_is_not_a_test(): void
    {
        $tenant = $this->shop();
        $this->trial($tenant, ['meta' => ['label' => 'پولی']]);

        $this->artisan('bot:trial-connect-nudge')->assertSuccessful();

        $this->assertStringNotContainsString('هنوز به سرویس تست', $this->sent());
    }

    public function test_the_shops_switch_turns_it_off(): void
    {
        $tenant = $this->shop(['cron_inactive' => false]);
        $this->trial($tenant);

        $this->artisan('bot:trial-connect-nudge')->assertSuccessful();

        $this->assertStringNotContainsString('هنوز به سرویس تست', $this->sent());
    }

    public function test_a_panel_that_cannot_report_connections_is_not_guessed_at(): void
    {
        $tenant = $this->shop();
        $this->trial($tenant, panelType: 'unknown-panel');

        $this->artisan('bot:trial-connect-nudge')->assertSuccessful();

        $this->assertStringNotContainsString('هنوز به سرویس تست', $this->sent());
    }

    public function test_the_buttons_follow_what_the_shop_offers(): void
    {
        $tenant = $this->shop(['service_doctor' => false], ['apps' => [['name' => 'v2rayNG', 'url' => 'https://example.test/app']]]);
        $trial = $this->trial($tenant);

        $this->artisan('bot:trial-connect-nudge')->assertSuccessful();

        $sent = $this->sent();
        $this->assertStringContainsString('menu:help', $sent, 'the shop\'s own app links are not offered');
    }

    public function test_the_paid_nudge_names_the_service_and_offers_the_link(): void
    {
        $tenant = $this->shop();
        $paid = $this->trial($tenant, [
            'meta' => ['label' => 'سرویس پولی من'],
            'created_at' => now()->subDays(4), 'last_sync_at' => now(), 'expires_at' => now()->addDays(26),
        ]);

        $this->artisan('bot:notify-inactive')->assertSuccessful();

        $sent = $this->sent();
        $this->assertStringContainsString('سرویس پولی من', $sent);
        $this->assertStringNotContainsString($paid->external_id, $sent, 'the panel\'s internal username again');
        $this->assertStringContainsString("svclink:{$paid->id}", $sent);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function shop(array $switches = [], array $branding = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'tr'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:TRIAL', 'bot_username' => 'trialbot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [1]], $branding),
            'switches' => $switches,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    /** A two-hour test made 40 minutes ago, synced since, with no connection — override to vary it. */
    private function trial(Tenant $tenant, array $over = [], string $panelType = '3x-ui'): Account
    {
        $panel = Panel::firstOrCreate(['tenant_id' => $tenant->id, 'type' => $panelType], [
            'name' => 'P', 'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $user = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first();
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'active', 'amount' => 0]);

        $account = Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'tst_'.uniqid(), 'status' => 'active',
            'expires_at' => now()->addMinutes(80), 'used_traffic_bytes' => 0, 'data_limit_gb' => 1,
            'meta' => ['trial' => true, 'label' => 'تست من'],
        ], array_diff_key($over, array_flip(['created_at', 'last_sync_at']))));
        // Timestamps the model would otherwise set to now.
        $account->forceFill([
            'created_at' => $over['created_at'] ?? now()->subMinutes(40),
            'last_sync_at' => array_key_exists('last_sync_at', $over) ? $over['last_sync_at'] : now()->subMinutes(2),
        ])->save();

        return $account->fresh();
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
