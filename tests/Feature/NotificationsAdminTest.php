<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\MaintenanceSettings;
use App\Support\NotificationChannels;
use App\Support\NotificationSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Setting up where alerts go, and the thresholds that decide when they fire.
 *
 * NotificationsTest and NotificationChannelTest already cover the delivery half thoroughly — fifty
 * tests on routing, streams, publishers and fallbacks — and not one of them drives a bot handler. So
 * the machinery is proven and the SCREENS THAT AIM IT are what sat at 5%: a seller who cannot point
 * the receipts stream at their channel has working delivery to nowhere.
 *
 * The thresholds matter for the same reason the retention ladders did. `low_stock_threshold` decides
 * when a shop hears its config pool is running dry, and `ticket_sla_hours` when a customer has been
 * waiting too long. Set wrong, the alert arrives after it was useful — or never.
 */
class NotificationsAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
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

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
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

    private function admin(): BotUser
    {
        return BotUser::where('telegram_id', self::ADMIN)->firstOrFail();
    }

    // ── thresholds: when an alert is worth sending ──────────────────────

    public function test_a_threshold_the_admin_sets_is_the_one_the_alerts_read(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'nfset:low_stock_threshold');
        $this->type($tenant, '25');

        $this->assertSame(25, NotificationSettings::forTenant($tenant->fresh())['low_stock_threshold']);
    }

    public function test_each_threshold_is_held_inside_its_own_range(): void
    {
        // The ranges are not decoration. A capacity threshold below 50 would alert on a half-empty
        // server every day until the seller stopped reading alerts at all, which is the failure that
        // matters — an alert nobody reads is worse than none.
        $tenant = $this->shop();

        $this->tap($tenant, 'nfset:capacity_threshold');
        $this->type($tenant, '10');
        $this->assertNotSame(10, NotificationSettings::forTenant($tenant->fresh())['capacity_threshold']);

        $this->type($tenant, '85');
        $this->assertSame(85, NotificationSettings::forTenant($tenant->fresh())['capacity_threshold']);
    }

    public function test_a_threshold_that_is_not_a_number_is_refused_and_the_step_stays_open(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'nfset:ticket_sla_hours');
        $this->type($tenant, 'شش ساعت');

        $this->assertSame('notifyset:ticket_sla_hours', $this->admin()->meta['awaiting']);
        $this->assertSame(6, NotificationSettings::forTenant($tenant->fresh())['ticket_sla_hours'], 'the default stands');
    }

    public function test_ticket_autoclose_is_set_in_days_zero_turns_it_off_and_one_or_two_is_refused(): void
    {
        $tenant = $this->shop();
        $this->assertSame(0, NotificationSettings::forTenant($tenant)['ticket_autoclose_days'], 'off by default');

        $this->tap($tenant, 'nfset:ticket_autoclose_days');
        $this->type($tenant, '2');
        $this->assertSame(0, NotificationSettings::forTenant($tenant->fresh())['ticket_autoclose_days']);
        $this->assertSame('notifyset:ticket_autoclose_days', $this->admin()->meta['awaiting']);

        $this->type($tenant, '14');
        $this->assertSame(14, NotificationSettings::forTenant($tenant->fresh())['ticket_autoclose_days']);

        $this->tap($tenant, 'nfset:ticket_autoclose_days');
        $this->type($tenant, '0');
        $this->assertSame(0, NotificationSettings::forTenant($tenant->fresh())['ticket_autoclose_days']);
    }

    public function test_an_unknown_threshold_from_a_stale_button_is_refused(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'nfset:something_invented');

        $this->assertStringContainsString('قدیمی', $body);
        $this->assertArrayNotHasKey('awaiting', $this->admin()->meta ?? []);
    }

    public function test_thresholds_are_per_shop(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();

        $this->tap($mine, 'nfset:low_stock_threshold');
        $this->type($mine, '25');

        $this->assertSame(25, NotificationSettings::forTenant($mine->fresh())['low_stock_threshold']);
        $this->assertSame(5, NotificationSettings::forTenant($theirs->fresh())['low_stock_threshold']);
    }

    // ── where alerts land ───────────────────────────────────────────────

    public function test_arming_a_stream_opens_a_window_for_the_channel_to_announce_itself(): void
    {
        // A channel is bound by adding the bot to it, not by typing an id — so the admin arms the
        // stream first and the my_chat_member update that follows is what carries the chat.
        $tenant = $this->shop();

        $this->tap($tenant, 'ncarm:orders');

        $this->assertSame('orders', $this->admin()->meta['nc_arm']['stream'] ?? null);
    }

    public function test_an_invented_stream_cannot_be_armed(): void
    {
        // The stream name comes from callback data and decides which alerts get published where.
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'ncarm:not_a_stream');

        $this->assertStringContainsString('نامعتبر', $body);
        $this->assertArrayNotHasKey('nc_arm', $this->admin()->meta ?? []);
    }

    public function test_a_second_stream_can_reuse_a_channel_that_is_already_connected(): void
    {
        // Without this an admin would have to demote and re-promote the bot: my_chat_member only
        // fires when the status actually CHANGES, so a bot that is already an admin of the channel
        // produces no update to capture, and the second stream could never be bound.
        $tenant = $this->shop();
        NotificationChannels::put($tenant, 'orders', ['chat_id' => -1001234, 'title' => 'کانال سفارش‌ها']);

        $this->tap($tenant->fresh(), 'ncuse:tickets:orders');

        $channels = NotificationChannels::all($tenant->fresh());
        $this->assertSame(-1001234, (int) ($channels['tickets']['chat_id'] ?? 0));
        $this->assertSame(-1001234, (int) ($channels['orders']['chat_id'] ?? 0), 'and the first keeps it');
    }

    public function test_removing_a_channel_returns_that_stream_to_admin_dms(): void
    {
        // The fallback is what stops a mis-click silencing a shop: with no channel, every admin is
        // messaged directly instead.
        $tenant = $this->shop();
        NotificationChannels::put($tenant, 'orders', ['chat_id' => -1001234, 'title' => 'کانال']);

        $this->tap($tenant->fresh(), 'ncdel:orders');

        $this->assertArrayNotHasKey('orders', NotificationChannels::all($tenant->fresh()));
    }

    public function test_a_stream_keeps_its_own_staff_review_flag(): void
    {
        $tenant = $this->shop();
        NotificationChannels::put($tenant, 'orders', ['chat_id' => -1001234, 'title' => 'کانال']);

        $this->tap($tenant->fresh(), 'ncstaff:orders');

        $this->assertTrue((bool) (NotificationChannels::all($tenant->fresh())['orders']['staff_review'] ?? false));
    }

    public function test_another_shops_channels_are_untouched(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        NotificationChannels::put($theirs, 'orders', ['chat_id' => -1009999, 'title' => 'مال آنها']);

        $this->tap($mine, 'ncdel:orders');

        $this->assertSame(-1009999, (int) (NotificationChannels::all($theirs->fresh())['orders']['chat_id'] ?? 0));
    }

    public function test_a_stranger_cannot_point_a_stream_anywhere(): void
    {
        $tenant = $this->shop();
        NotificationChannels::put($tenant, 'orders', ['chat_id' => -1001234, 'title' => 'کانال']);

        $this->tap($tenant->fresh(), 'ncdel:orders', from: 4242);
        $this->tap($tenant->fresh(), 'ncarm:orders', from: 4242);

        $this->assertSame(-1001234, (int) (NotificationChannels::all($tenant->fresh())['orders']['chat_id'] ?? 0));
    }

    // ── maintenance windows ─────────────────────────────────────────────

    public function test_a_maintenance_window_is_stored_with_both_ends_and_a_message(): void
    {
        // Customers are told the shop is down on purpose rather than left to think it broke.
        $tenant = $this->shop();
        $start = now()->addDay()->format('Y-m-d H:i');
        $end = now()->addDay()->addHours(2)->format('Y-m-d H:i');

        $this->tap($tenant, 'mtnew');
        $this->type($tenant, $start);
        $this->type($tenant, $end);
        $this->type($tenant, 'ارتقای سرورها');

        $settings = MaintenanceSettings::forTenant($tenant->fresh());
        $this->assertNotEmpty($settings['starts_at'] ?? null);
        $this->assertNotEmpty($settings['ends_at'] ?? null);
        $this->assertStringContainsString('ارتقای سرورها', (string) ($settings['message'] ?? ''));
    }

    public function test_an_end_before_the_start_is_refused(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'mtnew');
        $this->type($tenant, now()->addDays(2)->format('Y-m-d H:i'));
        $body = $this->type($tenant, now()->addDay()->format('Y-m-d H:i'));

        $this->assertStringContainsString('پایان', $body);
        $this->assertEmpty(MaintenanceSettings::forTenant($tenant->fresh())['starts_at'] ?? null);
    }

    public function test_a_date_in_the_wrong_shape_is_refused_rather_than_guessed(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'mtnew');
        $body = $this->type($tenant, 'فردا شب');

        $this->assertStringContainsString('نامعتبر', $body);
        $this->assertSame('mtstart', $this->admin()->meta['awaiting']);
    }

    public function test_a_window_can_be_cleared_again(): void
    {
        // The way out when maintenance finishes early, or was set by mistake.
        $tenant = $this->shop();
        $this->tap($tenant, 'mtnew');
        $this->type($tenant, now()->addDay()->format('Y-m-d H:i'));
        $this->type($tenant, now()->addDay()->addHours(2)->format('Y-m-d H:i'));
        $this->type($tenant, 'ارتقا');

        $this->tap($tenant->fresh(), 'mtclear');

        $this->assertEmpty(MaintenanceSettings::forTenant($tenant->fresh())['starts_at'] ?? null);
    }

    public function test_a_stranger_cannot_declare_maintenance(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'mtnew', from: 4242);
        $this->type($tenant, now()->addDay()->format('Y-m-d H:i'), from: 4242);

        $this->assertEmpty(MaintenanceSettings::forTenant($tenant->fresh())['starts_at'] ?? null);
    }
}
