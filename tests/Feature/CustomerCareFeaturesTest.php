<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Panels\PanelAdapterFactory;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The six things a customer was left to find out the hard way.
 *
 * Each is the same shape of gap: the bot knew something the customer needed and did not say it, and
 * the silence turned into a ticket or a lost service.
 *
 *   🔄 سقف تعویض لینک       rotating was unlimited, so a leaked link was rotated daily instead of
 *                            replaced — and each rotation is a write to the panel and a re-install
 *                            on every device
 *   🔁 کفایت موجودی          «تمدید خودکار روشن شد» on a wallet that cannot pay for the renewal is a
 *                            promise the cron then breaks, a month later, silently
 *   ⏸ یادآور توقف           pausing does not stop the expiry clock, and nothing said so
 *   🕗 آخرین بررسی           «هر چند دقیقه بررسی می‌شود» cannot answer «is this 🟢 newer than my
 *                            problem?»
 *   🗂 تیکت‌های بسته          a closed thread was unreachable, so its answer was re-asked
 *   🆘 (۱)                   a support reply arrives once, into a chat full of other messages
 */
class CustomerCareFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 4501;

    /** One shared fake, so a command's DMs accumulate where the test can read them. */
    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$failRevoke = false;
        FakePanelAdapter::$failSetEnabled = false;
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        FakePanelAdapter::$failRevoke = false;
        FakePanelAdapter::$failSetEnabled = false;
        parent::tearDown();
    }

    /** Everything the shared fake was asked to send. */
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

    private int $shops = 0;

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "care{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:CARE{$n}", 'bot_username' => "carebot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [1]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);

        return $tenant;
    }

    private function user(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    private function panel(Tenant $tenant): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'DE',
            'base_url' => 'http://p'.random_int(1, 999999).'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
    }

    /** A live service, optionally sold on a real plan so a renewal can be priced. */
    private function service(Tenant $tenant, array $attrs = [], ?int $planPrice = null): Account
    {
        $panel = $this->panel($tenant);
        $customer = $this->user($tenant);

        $plan = null;
        $location = null;
        if ($planPrice !== null) {
            $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);
            $plan = Plan::create([
                'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '۳۰ گیگ',
                'data_limit_gb' => 30, 'duration_days' => 30, 'price_retail' => $planPrice,
                'is_active' => true, 'is_manual' => false, 'visibility' => 'public',
            ]);
            $location = Location::create([
                'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1',
                'external_ref' => '1', 'sale_enabled' => true,
            ]);
        }

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan?->id,
            'type' => 'new', 'status' => 'active', 'amount' => $planPrice ?? 100000, 'currency' => 'IRT',
            'meta' => $location ? ['location_id' => $location->id] : [],
        ]);

        return Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'location_id' => $location?->id,
            'external_id' => 'ali_1', 'sub_token' => 'tok'.$order->id,
            'subscription_url' => 'https://sub.test/old', 'configs' => ['vless://old@host:443'],
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 30,
            'expires_at' => now()->addMonth(),
        ], $attrs));
    }

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
            ],
        ]]);
    }

    private function start(Tenant $tenant): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
            'text' => '/start',
            'entities' => [['offset' => 0, 'length' => 6, 'type' => 'bot_command']],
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

    // ── 🔄 how often a link may be rotated ──────────────────────────────

    public function test_a_shop_with_no_cap_says_nothing_about_one(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $body = $this->tap($tenant, "svcrevoke:{$account->id}");

        $this->assertStringNotContainsString('تعویض باقی‌مانده', $body, 'zero is «no cap», and a cap nobody set is not mentioned');
    }

    public function test_the_confirmation_states_what_is_left_before_the_tap_not_after(): void
    {
        $tenant = $this->shop(['max_revokes_month' => 3]);
        $account = $this->service($tenant);

        $this->tap($tenant, "svcrevokeok:{$account->id}");
        $body = $this->tap($tenant, "svcrevoke:{$account->id}");

        $this->assertStringContainsString('تعویض باقی‌مانده در ۳۰ روز گذشته: ۲ از ۳', $body);
    }

    public function test_spending_the_budget_closes_the_button_with_the_reason(): void
    {
        $tenant = $this->shop(['max_revokes_month' => 2]);
        $account = $this->service($tenant);

        $this->tap($tenant, "svcrevokeok:{$account->id}");
        $this->tap($tenant, "svcrevokeok:{$account->id}");
        $body = $this->tap($tenant, "svcrevoke:{$account->id}");

        $this->assertStringContainsString('به سقف ۲ باری رسیده‌اید', $body);
        $this->assertStringContainsString('پشتیبانی', $body, 'a leaked link still has to have somewhere to go');
    }

    /** The refusal is on the ACTION too — the confirm screen sits on the phone. */
    public function test_a_stale_confirmation_cannot_spend_a_budget_that_is_gone(): void
    {
        $tenant = $this->shop(['max_revokes_month' => 1]);
        $account = $this->service($tenant);

        $this->tap($tenant, "svcrevokeok:{$account->id}");
        $first = $account->fresh()->subscription_url;

        FakePanelAdapter::$revokeSubscriptionUrl = 'https://sub.test/second-rotation';
        $body = $this->tap($tenant, "svcrevokeok:{$account->id}");
        FakePanelAdapter::$revokeSubscriptionUrl = null;

        $this->assertSame($first, $account->fresh()->subscription_url, 'the second rotation never reached the panel');
        $this->assertStringContainsString('به سقف', $body);
    }

    public function test_a_failed_rotation_does_not_cost_the_customer_a_turn(): void
    {
        $tenant = $this->shop(['max_revokes_month' => 1]);
        $account = $this->service($tenant);
        FakePanelAdapter::$failRevoke = true;

        $this->tap($tenant, "svcrevokeok:{$account->id}");
        FakePanelAdapter::$failRevoke = false;

        $body = $this->tap($tenant, "svcrevoke:{$account->id}");
        $this->assertStringContainsString('۱ از ۱', $body, 'nothing was rotated, so nothing was spent');
    }

    public function test_rotations_older_than_thirty_days_do_not_count(): void
    {
        $tenant = $this->shop(['max_revokes_month' => 2]);
        $account = $this->service($tenant, ['meta' => ['revokes' => [
            now()->subDays(40)->toDateTimeString(),
            now()->subDays(31)->toDateTimeString(),
        ]]]);

        $body = $this->tap($tenant, "svcrevoke:{$account->id}");

        $this->assertStringContainsString('۲ از ۲', $body, 'the window is rolling, not a lifetime total');
    }

    public function test_the_cap_is_per_service_not_per_customer(): void
    {
        $tenant = $this->shop(['max_revokes_month' => 1]);
        $first = $this->service($tenant);
        $second = $this->service($tenant, ['external_id' => 'ali_2']);

        $this->tap($tenant, "svcrevokeok:{$first->id}");
        $this->tap($tenant, "svcrevokeok:{$second->id}");

        $this->assertSame(['vless://rotated@host:443'], $second->fresh()->configs, 'a second service has its own budget');
    }

    // ── 🔁 can the wallet actually pay for the renewal ──────────────────

    public function test_turning_auto_renew_on_says_whether_the_balance_covers_it(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, planPrice: 120000);
        app(WalletService::class)->credit($this->user($tenant), 200000, 'topup');

        $body = $this->tap($tenant, "svcauto:{$account->id}");

        $this->assertStringContainsString('هزینهٔ تمدید: 120,000 تومان', $body);
        $this->assertStringContainsString('موجودی شما کافی است', $body);
    }

    public function test_a_wallet_that_cannot_cover_it_is_warned_at_the_moment_of_the_promise(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, planPrice: 120000);
        app(WalletService::class)->credit($this->user($tenant), 30000, 'topup');

        $body = $this->tap($tenant, "svcauto:{$account->id}");

        $this->assertStringContainsString('تمدید خودکار انجام نمی‌شود', $body);
        $this->assertStringContainsString('30,000', $body, 'and what they actually have');
        $this->assertTrue((bool) $account->fresh()->meta['auto_renew'], 'the switch still goes on — it is their call');
    }

    /** The alert is read once; the promise lasts a month, so the card carries it too. */
    public function test_the_service_card_keeps_saying_whether_the_arrangement_still_works(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, ['meta' => ['auto_renew' => true]], planPrice: 120000);
        app(WalletService::class)->credit($this->user($tenant), 5000, 'topup');

        $body = $this->tap($tenant, "svc:{$account->id}");

        $this->assertStringContainsString('🔁 تمدید خودکار: 120,000 تومان از کیف پول', $body);
        $this->assertStringContainsString('موجودی کافی نیست', $body);
    }

    public function test_a_card_with_auto_renew_off_carries_no_such_line(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, planPrice: 120000);

        $this->assertStringNotContainsString('از کیف پول ·', $this->tap($tenant, "svc:{$account->id}"));
    }

    public function test_a_service_with_no_plan_behind_it_promises_no_figure(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, ['meta' => ['auto_renew' => true]]);

        $body = $this->tap($tenant, "svc:{$account->id}");

        $this->assertStringContainsString('تمدید خودکار: روشن', $body);
        $this->assertStringNotContainsString('موجودی کافی', $body, 'nothing to compare against, so nothing is claimed');
    }

    // ── ⏸ the pause that does not stop the clock ────────────────────────

    public function test_pausing_stamps_when_it_started_and_resuming_clears_it(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $this->tap($tenant, "svcstatus:{$account->id}");
        $this->assertNotNull($account->fresh()->meta['paused_at'] ?? null);

        $this->tap($tenant, "svcstatus:{$account->id}");
        $this->assertNull($account->fresh()->meta['paused_at'] ?? null);
    }

    public function test_the_reminder_waits_three_days_and_then_fires_once(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, [
            'status' => 'disabled',
            'meta' => ['paused_at' => now()->subHours(20)->toDateTimeString()],
        ]);

        $this->artisan('bot:paused-reminder')->assertSuccessful();
        $this->assertNull($account->fresh()->meta['paused_reminded_at'] ?? null, 'a day-old pause is somebody still deciding');

        $account->update(['meta' => ['paused_at' => now()->subDays(4)->toDateTimeString()]]);
        $this->artisan('bot:paused-reminder')->assertSuccessful();
        $first = $account->fresh()->meta['paused_reminded_at'] ?? null;
        $this->assertNotNull($first);

        $sent = $this->sent();
        $this->assertStringContainsString('هنوز متوقف است', $sent);
        $this->assertStringContainsString('تاریخ انقضا را جلو نمی‌اندازد', $sent, 'the one fact the pause button never mentioned');
        $this->assertStringContainsString("svcstatus:{$account->id}", $sent, 'and the way to undo it');

        $this->artisan('bot:paused-reminder')->assertSuccessful();
        $this->assertSame($first, $account->fresh()->meta['paused_reminded_at'], 'a reminder that repeats is one people mute');
    }

    public function test_resuming_re_arms_the_reminder_for_the_next_pause(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, [
            'status' => 'disabled',
            'meta' => ['paused_at' => now()->subDays(4)->toDateTimeString()],
        ]);
        $this->artisan('bot:paused-reminder')->assertSuccessful();
        $this->assertNotNull($account->fresh()->meta['paused_reminded_at'] ?? null);

        $this->tap($tenant, "svcstatus:{$account->id}");   // resume
        $this->tap($tenant, "svcstatus:{$account->id}");   // pause again

        $this->assertNull($account->fresh()->meta['paused_reminded_at'] ?? null);
    }

    public function test_a_service_that_already_expired_is_not_told_its_expiry_is_still_running(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, [
            'status' => 'disabled',
            'expires_at' => now()->subDay(),
            'meta' => ['paused_at' => now()->subDays(10)->toDateTimeString()],
        ]);

        $this->artisan('bot:paused-reminder')->assertSuccessful();

        // Stamped so it is never revisited, but nothing was sent: the harm this warns about is done.
        $this->assertNotNull($account->fresh()->meta['paused_reminded_at'] ?? null);
    }

    public function test_a_live_service_is_never_reminded(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, ['meta' => ['paused_at' => now()->subDays(9)->toDateTimeString()]]);

        $this->artisan('bot:paused-reminder')->assertSuccessful();

        $this->assertNull($account->fresh()->meta['paused_reminded_at'] ?? null);
    }

    /** A suspended shop must not DM its customers — the row's own status stays «disabled». */
    public function test_a_suspended_shop_sends_nothing(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, [
            'status' => 'disabled',
            'meta' => ['paused_at' => now()->subDays(5)->toDateTimeString()],
        ]);
        $tenant->update(['status' => 'suspended']);

        $this->artisan('bot:paused-reminder')->assertSuccessful();

        $this->assertNull($account->fresh()->meta['paused_reminded_at'] ?? null);
    }

    // ── 🕗 when the status page was last right ──────────────────────────

    public function test_the_status_page_says_when_it_last_checked(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $panel->update(['last_health_at' => now()->subMinutes(4)]);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'آلمان',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);

        $body = $this->tap($tenant, 'menu:serverstatus');

        $this->assertStringContainsString('آخرین بررسی', $body);
        $this->assertStringNotContainsString('هر چند دقیقه', $body, 'a promise is not an answer');
    }

    public function test_a_stale_probe_is_allowed_to_look_stale(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $panel->update(['last_health_at' => now()->subHours(9)]);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'آلمان',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);

        $body = $this->tap($tenant, 'menu:serverstatus');

        $this->assertStringContainsString('ممکن است به‌روز نباشد', $body);
    }

    public function test_a_shop_that_never_monitors_says_so_rather_than_implying_a_check(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'آلمان',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);

        $body = $this->tap($tenant, 'menu:serverstatus');

        $this->assertStringContainsString('پایش خودکار سرورها برای این فروشگاه فعال نیست', $body);
    }

    // ── 🗂 the answers the shop already gave ────────────────────────────

    private function ticket(Tenant $tenant, string $subject, string $status = 'open'): Ticket
    {
        $ticket = Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->user($tenant)->id,
            'subject' => $subject, 'status' => 'open', 'last_message_at' => now(),
        ]);
        $ticket->post('user', $subject);
        $ticket->update(['status' => $status]);

        return $ticket->fresh();
    }

    public function test_the_archive_button_appears_only_once_there_is_an_archive(): void
    {
        $tenant = $this->shop();
        $this->assertStringNotContainsString('utclosed', $this->tap($tenant, 'menu:support'));

        $this->ticket($tenant, 'چطور وصل شوم', 'closed');
        $this->assertStringContainsString('utclosed', $this->tap($tenant, 'menu:support'));
    }

    public function test_a_closed_thread_is_readable_again_and_stays_out_of_the_open_list(): void
    {
        $tenant = $this->shop();
        $closed = $this->ticket($tenant, 'چطور روی ویندوز وصل شوم', 'closed');

        $home = $this->tap($tenant, 'menu:support');
        $this->assertStringNotContainsString('چطور روی ویندوز', $home, 'the queue is what is still happening');

        $archive = $this->tap($tenant, 'utclosed:0');
        $this->assertStringContainsString('چطور روی ویندوز', $archive);
        $this->assertStringContainsString("uticket:{$closed->id}", $archive);
    }

    public function test_the_archive_pages_like_every_other_list(): void
    {
        $tenant = $this->shop();
        for ($i = 1; $i <= 10; $i++) {
            // Distinct activity times: the list is ordered by them, and ten rows stamped in the
            // same second have no order for a second page to be the far end of.
            $this->ticket($tenant, sprintf('closed-%02d', $i), 'closed')
                ->update(['last_message_at' => now()->subMinutes(60 - $i)]);
        }

        $second = $this->tap($tenant, 'utclosed:1');

        $this->assertStringContainsString('closed-01', $second);
        $this->assertStringContainsString('صفحه ۲ از ۲', $second);
    }

    public function test_the_archive_goes_when_the_shop_closes_its_queue(): void
    {
        $tenant = $this->shop();
        $this->ticket($tenant, 'قدیمی', 'closed');
        $tenant->update(['switches' => ['support_tickets' => false]]);

        $body = $this->tap($tenant->fresh(), 'utclosed:0');

        $this->assertStringContainsString('غیرفعال', $body);
        $this->assertStringNotContainsString('قدیمی', $body);
    }

    // ── 🆘 (۱) — you were answered ──────────────────────────────────────

    public function test_the_support_button_counts_tickets_with_an_unread_reply(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant, 'اینترنتم قطع است');
        $ticket->post('admin', 'بررسی کردیم');

        $this->assertStringContainsString('🆘 پشتیبانی (۱)', $this->start($tenant));
    }

    public function test_opening_the_thread_clears_the_badge(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant, 'اینترنتم قطع است');
        $ticket->post('admin', 'بررسی کردیم');

        $this->tap($tenant, "uticket:{$ticket->id}");

        $this->assertStringContainsString('🆘 پشتیبانی', $this->start($tenant));
        $this->assertStringNotContainsString('🆘 پشتیبانی (', $this->start($tenant));
    }

    public function test_the_customers_own_messages_never_badge_their_own_button(): void
    {
        $tenant = $this->shop();
        $this->ticket($tenant, 'سلام');

        $this->assertStringNotContainsString('🆘 پشتیبانی (', $this->start($tenant));
    }

    public function test_one_ticket_answered_three_times_counts_as_one(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant, 'سلام');
        $ticket->post('admin', 'یک');
        $ticket->post('admin', 'دو');
        $ticket->post('admin', 'سه');

        $this->assertStringContainsString('🆘 پشتیبانی (۱)', $this->start($tenant));
    }

    public function test_a_shop_with_no_ticket_queue_shows_no_badge(): void
    {
        $tenant = $this->shop();
        $ticket = $this->ticket($tenant, 'سلام');
        $ticket->post('admin', 'پاسخ');
        $tenant->update(['switches' => ['support_tickets' => false]]);

        $this->assertStringNotContainsString('🆘 پشتیبانی (', $this->start($tenant->fresh()));
    }

    public function test_after_the_link_is_changed_the_customer_can_go_back_to_the_service(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $body = $this->tap($tenant, "svcrevokeok:{$account->id}");

        $this->assertStringContainsString("svclink:{$account->id}", $body);
        $this->assertStringContainsString('"svc:'.$account->id.'"', $body, 'not a dead end with one button');
    }
}
