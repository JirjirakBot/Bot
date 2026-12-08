<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\CheckPanelHealthJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Data\PanelHealth;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\TestCase;

/**
 * The monitor must not be the thing that takes the shop down.
 *
 * «این چک کردن پنل باعث میشه پنل روزی یکی دو بار از دسترس خارج بشه … پنل سالمه ولی این باعث میشه
 * قطع بشه.»
 *
 * They were right, and in two separate ways:
 *
 *  1. ONE failed probe wrote `status = unreachable`, and BuyScreen filters panels on `status =
 *     active` — so a single momentary refusal (the reported error was `cURL error 7 … after 39 ms`,
 *     which is a refusal, not a timeout) closed the shop until a later tick happened to reopen it.
 *  2. Turning «📡 مانیتورینگ پنل» off silenced the ALERT and nothing else. The probe kept running
 *     every five minutes and kept writing `unreachable`, so the one switch offered for this did not
 *     switch it off — which is why the seller reported it as unfixable.
 */
class PanelHealthMonitorTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 700;

    private function shop(array $switches = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => $switches,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        return $tenant;
    }

    private function panel(Tenant $tenant, array $attrs = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'DE',
            'base_url' => 'https://p.test:8000', 'username' => 'admin', 'password' => 'pw',
            'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    /** Tap an inline button as the admin, the way the seller does. */
    private function tap(Tenant $tenant, string $data): void
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => 1,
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

    /** Run one tick of the monitor against a panel that answers (or does not). */
    private function probe(Panel $panel, bool $reachable, string $error = 'cURL error 7'): void
    {
        $adapter = \Mockery::mock(PanelAdapter::class);
        $adapter->shouldReceive('health')->andReturn(
            new PanelHealth(reachable: $reachable, error: $reachable ? null : $error),
        );

        $factory = \Mockery::mock(PanelAdapterFactory::class);
        $factory->shouldReceive('make')->andReturn($adapter);

        (new CheckPanelHealthJob($panel->id))->handle($factory);
        $panel->refresh();
    }

    public function test_one_failed_probe_does_not_close_the_shop(): void
    {
        Queue::fake();
        $panel = $this->panel($this->shop());

        $this->probe($panel, reachable: false);

        $this->assertSame('active', $panel->status, 'a single blip must not make the panel unsellable');
        $this->assertSame(1, $panel->health['fails'], 'but it is remembered');
        $this->assertSame('cURL error 7', $panel->health['error'], 'and the reason is recorded either way');
    }

    public function test_two_failed_probes_in_a_row_do(): void
    {
        Queue::fake();
        $panel = $this->panel($this->shop());

        $this->probe($panel, reachable: false);
        $this->probe($panel, reachable: false);

        $this->assertSame('unreachable', $panel->status, 'ten minutes of silence is a real outage');
    }

    public function test_a_probe_that_answers_clears_the_streak(): void
    {
        Queue::fake();
        $panel = $this->panel($this->shop());

        $this->probe($panel, reachable: false);
        $this->probe($panel, reachable: true);
        $this->probe($panel, reachable: false);

        $this->assertSame('active', $panel->status, 'two failures an hour apart are not an outage');
        $this->assertSame(1, $panel->health['fails']);
    }

    public function test_a_panel_already_down_stays_down_until_something_answers(): void
    {
        Queue::fake();
        $panel = $this->panel($this->shop(), ['status' => 'unreachable', 'health' => ['fails' => 5]]);

        $this->probe($panel, reachable: false);
        $this->assertSame('unreachable', $panel->status);

        $this->probe($panel, reachable: true);
        $this->assertSame('active', $panel->status);
        $this->assertSame(0, $panel->health['fails']);
    }

    /**
     * With the switch off, the probe does not run at all.
     *
     * It used to gate only the notification, so a seller who turned monitoring off still had their
     * panel probed every five minutes and still had it marked unreachable — the exact behaviour they
     * had just asked to stop.
     */
    public function test_switching_the_monitor_off_stops_the_probe_not_just_the_alert(): void
    {
        Queue::fake();
        $panel = $this->panel($this->shop(['cron_monitor' => false]));

        $adapter = \Mockery::mock(PanelAdapter::class);
        $adapter->shouldNotReceive('health');
        $factory = \Mockery::mock(PanelAdapterFactory::class);
        $factory->shouldNotReceive('make');

        (new CheckPanelHealthJob($panel->id))->handle($factory);

        $this->assertSame('active', $panel->fresh()->status);
    }

    /**
     * Turning it off also lifts a verdict it already left behind.
     *
     * Otherwise «stop checking» would mean «leave that panel closed forever»: with the probe gone,
     * the only thing that ever writes `active` back is gone with it.
     */
    public function test_turning_the_monitor_off_releases_a_panel_it_had_marked_down(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['status' => 'unreachable']);

        $this->tap($tenant, 'admin:toggle:cron_monitor');

        $this->assertFalse($tenant->fresh()->switch('cron_monitor', true));
        $this->assertSame('active', $panel->fresh()->status, 'the shop reopens rather than staying shut');
    }

    public function test_auto_relocation_keeps_moving_accounts_while_the_panel_stays_down(): void
    {
        // It moved fifty, once, on the transition — a 3 500-service panel left 3 450 on a dead server.
        Queue::fake();
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        $tenant = $this->shop(['cron_autorelocate' => true]);
        $down = $this->panel($tenant);
        $healthy = $this->panel($tenant, ['name' => 'NL', 'base_url' => 'https://nl.test:8000']);
        Location::create(['tenant_id' => $tenant->id, 'panel_id' => $healthy->id, 'name' => 'NL-1', 'external_ref' => '1', 'sale_enabled' => true]);
        $user = BotUser::where('tenant_id', $tenant->id)->first();
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'active', 'amount' => 1000, 'currency' => 'IRT']);
        $rows = [];
        foreach (range(1, 201) as $i) {
            $rows[] = [
                'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $down->id, 'order_id' => $order->id,
                'external_id' => "u{$i}", 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        Account::insert($rows);
        $migrations = fn () => Order::where('type', 'migrate')->count();

        try {
            $this->probe($down, reachable: false);
            $this->probe($down, reachable: false);   // → unreachable: the first batch
            $this->assertSame('unreachable', $down->status);
            $this->assertSame(200, $migrations());

            $this->probe($down, reachable: false);   // still down: the rest
            $this->assertSame(201, $migrations());

            $this->probe($down, reachable: false);   // nothing left, nothing moved twice
            $this->assertSame(201, $migrations());
        } finally {
            BotFactory::fakeUsing(null);
        }
    }
}
