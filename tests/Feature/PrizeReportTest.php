<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\BroadcastMessageJob;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Raffle;
use App\Models\RaffleEntry;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\PrizeReport;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A service the shop GIVES away leaves a report, and a raffle's draw is reported wherever it came from.
 *
 * Both used to go nowhere a shop with notification channels would look: a giveaway service skipped
 * the sales alert (rightly — it is not a sale) and so left no trace at all, and the scheduler's draw
 * DM'd each admin while a tapped draw said nothing.
 */
class PrizeReportTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7701;

    private const REPORTS_CHAT = -100500;

    private const OPS_CHAT = -100600;

    private Tenant $tenant;

    private Nutgram $sender;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'prz', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PRZ', 'bot_username' => 'przbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'notify_channels' => [
                'reports' => ['chat_id' => self::REPORTS_CHAT, 'title' => 'Reports'],
                'ops' => ['chat_id' => self::OPS_CHAT, 'title' => 'Ops'],
            ]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        $this->sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sender);
        TelegramSender::flushBots();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    public function test_a_won_wheel_config_is_reported_on_the_reports_stream_not_as_a_sale(): void
    {
        $order = $this->prizeOrder(['wheel_prize' => true]);

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $this->assertSame('active', $order->fresh()->status);
        $report = $this->sentTo(self::REPORTS_CHAT);
        $this->assertStringContainsString('جایزهٔ سرویس ساخته شد', $report);
        $this->assertStringContainsString('گردونه شانس', $report, 'the source');
        $this->assertStringContainsString('۵۰ گیگ', $report, 'the plan');
        $this->assertStringContainsString('Winner', $report, 'the customer');
        $this->assertStringContainsString((string) $order->fresh()->account->external_id, $report, 'the service username');
        $this->assertStringNotContainsString('خرید جدید', $this->allSent(), 'and never as a zero-toman sale');
    }

    public function test_a_raffle_plan_prize_is_reported_with_its_raffle_and_rank(): void
    {
        $raffle = Raffle::create([
            'tenant_id' => $this->tenant->id, 'title' => 'جشنواره پاییز', 'status' => Raffle::DRAWN,
            'prizes' => [['rank' => 2, 'kind' => 'plan', 'plan_id' => 1]], 'conditions' => [],
        ]);
        $order = $this->prizeOrder(['raffle_id' => $raffle->id, 'raffle_rank' => 2]);

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $report = $this->sentTo(self::REPORTS_CHAT);
        $this->assertStringContainsString('جشنواره پاییز', $report);
        $this->assertStringContainsString('نفر دوم', $report);
        $this->assertStringNotContainsString('خرید جدید', $this->allSent());
    }

    public function test_an_ordinary_sale_is_not_a_prize(): void
    {
        $this->assertNull(PrizeReport::source(new Order(['meta' => ['trial' => true]])));
        $this->assertSame(PrizeReport::WHEEL, PrizeReport::source(new Order(['meta' => ['wheel_prize' => true]])));
        $this->assertSame(PrizeReport::RAFFLE, PrizeReport::source(new Order(['meta' => ['raffle_id' => 4]])));
    }

    public function test_without_a_reports_channel_the_admins_are_dmd(): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['notify_channels' => []])]);
        $order = $this->prizeOrder(['wheel_prize' => true]);

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $this->assertStringContainsString('جایزهٔ سرویس ساخته شد', $this->sentTo(self::ADMIN));
    }

    public function test_an_automatic_draw_is_reported_on_the_reports_stream(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['ends_at' => now()->subMinute()]);

        $this->artisan('bot:raffles-due')->assertExitCode(0);

        $this->assertSame(Raffle::DRAWN, $raffle->fresh()->status);
        $report = $this->sentTo(self::REPORTS_CHAT);
        $this->assertStringContainsString('خودکار انجام شد', $report);
        $this->assertStringContainsString('Entrant', $report, 'with the winner');
        $this->assertSame('', $this->sentTo(self::ADMIN), 'not DM\'d as well');
    }

    public function test_a_draw_that_cannot_happen_is_an_ops_notice(): void
    {
        $raffle = $this->raffle(['ends_at' => now()->subMinute(), 'prizes' => [['rank' => 1, 'kind' => 'plan', 'plan_id' => 999999]]]);

        $this->artisan('bot:raffles-due')->assertExitCode(0);

        $this->assertSame(Raffle::CLOSED, $raffle->fresh()->status);
        $this->assertStringContainsString('انجام نشد', $this->sentTo(self::OPS_CHAT));
    }

    public function test_a_manual_draw_leaves_the_same_report_with_who_drew_it(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle();

        $this->tap("arafdrawok:{$raffle->id}");

        $this->assertSame(Raffle::DRAWN, $raffle->fresh()->status);
        $report = $this->sentTo(self::REPORTS_CHAT);
        $this->assertStringContainsString('انجام شد', $report);
        $this->assertStringNotContainsString('خودکار', $report);
        $this->assertStringContainsString('Admin', $report, 'who drew it');
    }

    public function test_a_double_tapped_draw_and_the_scheduler_behind_it_report_once(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['ends_at' => now()->subMinute()]);

        $this->tap("arafdrawok:{$raffle->id}");
        $this->tap("arafdrawok:{$raffle->id}");
        $this->artisan('bot:raffles-due')->assertExitCode(0);

        $this->assertSame(1, substr_count($this->sentTo(self::REPORTS_CHAT), '🎲 قرعه‌کشی'));
    }

    public function test_an_undrawable_raffle_warns_ops_once_not_every_minute(): void
    {
        $this->raffle(['ends_at' => now()->subMinute(), 'prizes' => [['rank' => 1, 'kind' => 'plan', 'plan_id' => 999999]]]);

        $this->artisan('bot:raffles-due')->assertExitCode(0);
        $this->artisan('bot:raffles-due')->assertExitCode(0);

        $this->assertSame(1, substr_count($this->sentTo(self::OPS_CHAT), 'انجام نشد'));
    }

    public function test_a_prize_report_escapes_what_the_customer_and_the_admin_typed(): void
    {
        $raffle = Raffle::create([
            'tenant_id' => $this->tenant->id, 'title' => 'A<b> & Co', 'status' => Raffle::DRAWN,
            'prizes' => [['rank' => 1, 'kind' => 'plan', 'plan_id' => 1]], 'conditions' => [],
        ]);
        $order = $this->prizeOrder(['raffle_id' => $raffle->id, 'raffle_rank' => 1]);
        $order->botUser->update(['first_name' => '<script>', 'username' => 'a_b']);

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $report = $this->sentTo(self::REPORTS_CHAT);
        $this->assertStringContainsString('A&lt;b&gt; &amp; Co', $report);
        $this->assertStringContainsString('&lt;script&gt;', $report);
        $this->assertStringNotContainsString('<script>', $report, 'a raw tag would make Telegram refuse the whole report');
    }

    // ── harness ─────────────────────────────────────────────────────────

    private function prizeOrder(array $meta): Order
    {
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => '۵۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 100000,
            'is_active' => true, 'visibility' => 'public',
        ]);
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $plan->locations()->attach($location->id);
        $winner = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 8811, 'first_name' => 'Winner', 'username' => 'winr']);

        return Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $winner->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT', 'meta' => $meta,
        ]);
    }

    private function raffle(array $attrs = []): Raffle
    {
        $raffle = Raffle::create(array_merge([
            'tenant_id' => $this->tenant->id, 'title' => 'قرعه ماه', 'status' => Raffle::OPEN,
            'prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000]], 'conditions' => [],
        ], $attrs));
        $user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 9901, 'first_name' => 'Entrant']);
        RaffleEntry::create(['raffle_id' => $raffle->id, 'bot_user_id' => $user->id]);

        return $raffle;
    }

    /** Everything the shop's bot sent to one chat, decoded. */
    private function sentTo(int $chatId): string
    {
        $out = '';
        foreach ($this->sender->getRequestHistory() as $r) {
            $body = TelegramRequests::decode($r['request'] ?? null) ?: [];
            if ((int) ($body['chat_id'] ?? 0) === $chatId) {
                $out .= ($body['text'] ?? '')."\n";
            }
        }

        return $out;
    }

    private function allSent(): string
    {
        $out = '';
        foreach ($this->sender->getRequestHistory() as $r) {
            $body = TelegramRequests::decode($r['request'] ?? null) ?: [];
            $out .= ($body['text'] ?? '')."\n";
        }

        return $out;
    }

    private function tap(string $data): void
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 999999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                    'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));
    }
}
