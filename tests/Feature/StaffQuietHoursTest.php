<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\AdminNotifier;
use App\Support\StaffQuietHours;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🌙 ساعات سکوت» — the lever that stops a seller muting the channel.
 *
 * Staff alerts all arrive the same way: one message per event, at the moment it happens. That is
 * right for a customer waiting to be served and wrong for «موجودی کم شد», and because they share one
 * channel the seller's only lever was to mute it — which switches off the urgent ones too. After
 * that the notification system is decoration.
 *
 * Two properties carry the whole design:
 *
 *   • orders and tickets are NEVER held, whatever the hour — a person is waiting on the other end
 *   • nothing is buffered, because the backlog is on the admin root either way («📌 امروز»), and a
 *     summary line cannot carry the button that makes an alert worth sending
 */
class StaffQuietHoursTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 5501;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private int $shops = 0;

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "quiet{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:Q{$n}", 'bot_username' => "qbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::OWNER): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── the window itself ───────────────────────────────────────────────

    /**
     * The ordinary setting wraps midnight, and a naive range test makes it empty.
     *
     * 23 → 9 is what somebody actually enters, and `from <= h && h < to` is false for every hour of
     * it. The same rule applies to every quiet-hours window.
     */
    public function test_a_window_that_crosses_midnight_is_not_empty(): void
    {
        $this->assertTrue(StaffQuietHours::inWindow(2, 23, 9));
        $this->assertTrue(StaffQuietHours::inWindow(23, 23, 9));
        $this->assertFalse(StaffQuietHours::inWindow(9, 23, 9), 'the end hour is outside — 9 is when work starts');
        $this->assertFalse(StaffQuietHours::inWindow(14, 23, 9));
    }

    public function test_an_ordinary_daytime_window_works_too(): void
    {
        $this->assertTrue(StaffQuietHours::inWindow(14, 13, 16));
        $this->assertFalse(StaffQuietHours::inWindow(17, 13, 16));
    }

    public function test_a_zero_width_window_is_off_rather_than_always(): void
    {
        $this->assertFalse(StaffQuietHours::inWindow(5, 9, 9));
    }

    // ── what is held, and what never is ────────────────────────────────

    public function test_a_routine_alert_is_not_sent_inside_the_window(): void
    {
        $tenant = $this->shop();
        StaffQuietHours::save($tenant, ['enabled' => true, 'from' => 23, 'to' => 9]);
        Carbon::setTestNow(Carbon::now()->setTime(3, 0));

        $reached = AdminNotifier::send($tenant->fresh(), 'موجودی پلن کم شد', stream: 'ops');

        $this->assertSame(0, $reached);
        $this->assertSame('', $this->sent());
    }

    public function test_the_same_alert_goes_out_once_the_window_ends(): void
    {
        $tenant = $this->shop();
        StaffQuietHours::save($tenant, ['enabled' => true, 'from' => 23, 'to' => 9]);
        Carbon::setTestNow(Carbon::now()->setTime(10, 0));

        AdminNotifier::send($tenant->fresh(), 'موجودی پلن کم شد', stream: 'ops');

        $this->assertStringContainsString('موجودی پلن کم شد', $this->sent());
    }

    /** A person is waiting on the other end of both of these. */
    public function test_an_order_is_never_held(): void
    {
        $tenant = $this->shop();
        StaffQuietHours::save($tenant, ['enabled' => true, 'from' => 0, 'to' => 23]);
        Carbon::setTestNow(Carbon::now()->setTime(3, 0));

        AdminNotifier::send($tenant->fresh(), 'سفارش تازه', stream: 'orders');

        $this->assertStringContainsString('سفارش تازه', $this->sent());
    }

    public function test_a_ticket_is_never_held(): void
    {
        $tenant = $this->shop();
        StaffQuietHours::save($tenant, ['enabled' => true, 'from' => 0, 'to' => 23]);
        Carbon::setTestNow(Carbon::now()->setTime(3, 0));

        AdminNotifier::send($tenant->fresh(), 'تیکت تازه', stream: 'tickets');

        $this->assertStringContainsString('تیکت تازه', $this->sent());
    }

    /** A null stream is a DM addressed to a specific person, never a routine broadcast. */
    public function test_a_direct_message_is_never_held(): void
    {
        $tenant = $this->shop();
        StaffQuietHours::save($tenant, ['enabled' => true, 'from' => 0, 'to' => 23]);
        Carbon::setTestNow(Carbon::now()->setTime(3, 0));

        AdminNotifier::send($tenant->fresh(), 'پیام مستقیم');

        $this->assertStringContainsString('پیام مستقیم', $this->sent());
    }

    public function test_nothing_is_held_while_the_feature_is_off(): void
    {
        $tenant = $this->shop();
        Carbon::setTestNow(Carbon::now()->setTime(3, 0));

        AdminNotifier::send($tenant, 'هشدار روزمره', stream: 'ops');

        $this->assertStringContainsString('هشدار روزمره', $this->sent());
    }

    public function test_one_shops_quiet_hours_do_not_silence_another(): void
    {
        $quiet = $this->shop();
        $loud = $this->shop();
        StaffQuietHours::save($quiet, ['enabled' => true, 'from' => 0, 'to' => 23]);
        Carbon::setTestNow(Carbon::now()->setTime(3, 0));

        AdminNotifier::send($quiet->fresh(), 'ساکت', stream: 'ops');
        AdminNotifier::send($loud->fresh(), 'بلند', stream: 'ops');

        $sent = $this->sent();
        $this->assertStringNotContainsString('ساکت', $sent);
        $this->assertStringContainsString('بلند', $sent);
    }

    // ── the screen ──────────────────────────────────────────────────────

    public function test_the_screen_states_the_window_and_what_it_never_silences(): void
    {
        $tenant = $this->shop();
        StaffQuietHours::save($tenant, ['enabled' => true, 'from' => 23, 'to' => 9]);

        $body = $this->tap($tenant->fresh(), 'admin:quiethours');

        $this->assertStringContainsString('۲۳ تا ۹', $body);
        $this->assertStringContainsString('سفارش و تیکت همیشه فرستاده می‌شوند', $body);
        $this->assertStringContainsString('📌 امروز', $body, 'and where the held alerts turn up instead');
    }

    public function test_the_switch_flips_from_that_screen(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'quiettoggle');
        $this->assertTrue(StaffQuietHours::forTenant($tenant->fresh())['enabled']);

        $this->tap($tenant->fresh(), 'quiettoggle');
        $this->assertFalse(StaffQuietHours::forTenant($tenant->fresh())['enabled']);
    }

    public function test_each_edge_of_the_window_is_set_on_its_own(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'quietset:from');
        $this->type($tenant, '22');
        $this->assertSame(22, StaffQuietHours::forTenant($tenant->fresh())['from']);

        $this->tap($tenant->fresh(), 'quietset:to');
        $this->type($tenant->fresh(), '8');
        $this->assertSame(8, StaffQuietHours::forTenant($tenant->fresh())['to']);
    }

    public function test_an_hour_outside_the_clock_is_asked_for_again(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'quietset:from');
        $body = $this->type($tenant, '30');

        $this->assertStringContainsString('بین ۰ و ۲۳', $body);
        $this->assertSame(23, StaffQuietHours::forTenant($tenant->fresh())['from'], 'the default is untouched');
    }

    public function test_something_that_is_not_a_number_is_asked_for_again(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'quietset:from');
        $body = $this->type($tenant, 'نصفه‌شب');

        $this->assertStringContainsString('عددی بین', $body);
    }

    public function test_an_unknown_edge_writes_nothing(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'quietset:sideways');

        $this->assertFalse(StaffQuietHours::forTenant($tenant->fresh())['enabled']);
    }

    public function test_a_customer_can_neither_open_nor_change_it(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'admin:quiethours', from: 9999);
        $this->assertStringNotContainsString('ساعات سکوت', $body);

        $this->tap($tenant, 'quiettoggle', from: 9999);
        $this->assertFalse(StaffQuietHours::forTenant($tenant->fresh())['enabled']);
    }

    public function test_the_thresholds_screen_leads_to_it(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('admin:quiethours', $this->tap($tenant, 'admin:notifythresholds'));
    }

    private function sent(): string
    {
        $out = '';
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── only ops is held ───────────────────────────────────────────────

    /**
     * A digest runs ONCE, on a schedule. Holding it would not delay it but delete it — a shop whose
     * window covered 08:00 would simply never receive its morning report.
     */
    public function test_a_report_is_never_held(): void
    {
        $tenant = $this->shop();
        StaffQuietHours::save($tenant, ['enabled' => true, 'from' => 0, 'to' => 23]);
        Carbon::setTestNow(Carbon::now()->setTime(8, 0));

        AdminNotifier::send($tenant->fresh(), 'گزارش روزانه', stream: 'reports');

        $this->assertStringContainsString('گزارش روزانه', $this->sent());
    }

    /** Money that just arrived. Nobody has ever asked to be told about a sale later. */
    public function test_a_sale_is_never_held(): void
    {
        $tenant = $this->shop();
        StaffQuietHours::save($tenant, ['enabled' => true, 'from' => 0, 'to' => 23]);
        Carbon::setTestNow(Carbon::now()->setTime(3, 0));

        AdminNotifier::send($tenant->fresh(), 'فروش تازه', stream: 'sales');

        $this->assertStringContainsString('فروش تازه', $this->sent());
    }

    /** A stream nobody has classified is loud by default — it has to be put on the held list on purpose. */
    public function test_an_unknown_stream_is_not_held(): void
    {
        $tenant = $this->shop();
        StaffQuietHours::save($tenant, ['enabled' => true, 'from' => 0, 'to' => 23]);
        Carbon::setTestNow(Carbon::now()->setTime(3, 0));

        $this->assertFalse(StaffQuietHours::holds($tenant->fresh(), 'something_new'));
        $this->assertTrue(StaffQuietHours::holds($tenant->fresh(), 'ops'));
    }
}
