<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Filament\Resources\Panels\Pages\EditPanel;
use App\Jobs\DeletePanelJob;
use App\Jobs\NotifyServicesRemovedJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\LinkTrace;
use App\Support\MoneyInFlight;
use App\Support\TelegramSender;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «⚠️ حذف بدون انتقال سرویس‌ها», after review: the things the first version got wrong.
 *
 *  · a reseller's own bot kept a panel made from the retired seat — unlinked, unlocked, re-enabled
 *    with one tap — and was told about it from inside the delete's transaction, notice switch or not;
 *  · the whole thing ran inside the admin's webhook, as one transaction, under a 30-second limit;
 *  · a person with hundreds of services got one message longer than Telegram takes;
 *  · the money-in-flight warning missed a reseller's receipt, an expired service's renewal and every
 *    seat order, and the ordinary delete never warned at all;
 *  · a helper limited to «پنل‌ها» could wipe hundreds of customers' services;
 *  · and the trail left behind did not name a console operator, nor reach a reseller's customer.
 *
 * Every update here runs the way the webhook runs it: preflight, inside the shop's TenantContext.
 */
class PanelForceDeleteReviewTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private const HELPER = 901;

    private const BUYER = 7003;

    private int $shops = 0;

    /** @var list<array{0: int|null, 1: Nutgram}> every bot TelegramSender built, with its tenant */
    private array $built = [];

    protected function setUp(): void
    {
        parent::setUp();
        // This delete never calls the panel: a stray request fails here.
        Http::preventStrayRequests();
        $this->built = [];
        BotFactory::fakeUsing(function (string $token, ?Tenant $for = null) {
            $bot = Nutgram::fake();
            $this->built[] = [$for?->id, $bot];

            return $bot;
        });
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "rshop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:R{$n}", 'bot_username' => "rshopbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::OWNER]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);

        return $tenant;
    }

    private function panel(Tenant $tenant, string $type = 'marzban'): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => 'Dead server',
            'base_url' => 'https://dead'.$tenant->id.'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
    }

    private function node(Panel $panel): Location
    {
        return Location::create([
            'tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id, 'name' => 'DE-1',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
    }

    private function customer(Tenant $tenant, int $telegramId): BotUser
    {
        return BotUser::acrossTenants()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'telegram_id' => $telegramId],
            ['first_name' => 'C'],
        );
    }

    /** A service on `$node`, sold by `$seller` (the shop or a reseller's bot) to `$owner`. */
    private function service(Location $node, BotUser $owner, string $status = 'active', ?Tenant $seller = null, ?string $label = null): Account
    {
        $tenantId = $seller?->id ?? $owner->tenant_id;
        $order = Order::create([
            'tenant_id' => $tenantId, 'bot_user_id' => $owner->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $n = Account::acrossTenants()->count() + 1;
        $token = 'Tok'.$owner->telegram_id.'x'.$n.'abcdefXYZ';

        return Account::create([
            'tenant_id' => $tenantId, 'bot_user_id' => $owner->id, 'order_id' => $order->id,
            'panel_id' => $node->panel_id, 'location_id' => $node->id,
            'external_id' => 'ext'.$owner->telegram_id.'x'.$n, 'sub_token' => $token,
            'subscription_url' => 'https://sub.dead.test/sub/'.$token,
            'status' => $status, 'used_traffic_bytes' => 0, 'expires_at' => now()->addMonth(),
            'meta' => ['label' => $label ?? 'svc'.$owner->telegram_id.'x'.$n],
        ]);
    }

    private function resellerBot(Tenant $shop): Tenant
    {
        return Tenant::create([
            'slug' => 'rsub'.$shop->id, 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $shop->id, 'currency' => 'IRT',
            'bot_token' => '2:RSUB'.$shop->id, 'bot_username' => 'rsubbot'.$shop->id,
            'branding' => ['name' => 'Sub', 'admin_ids' => [7777]],
        ]);
    }

        /** The reseller's own «🤖 ربات فروش», with a panel made from their seat. */
    private function seatBot(Tenant $shop, BotUser $buyer): Tenant
    {
        return Tenant::create([
            'slug' => 'seatbot'.$buyer->id, 'name' => 'Ali Store', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '3:SEAT'.$buyer->id, 'bot_username' => 'seatbot'.$buyer->id,
            'parent_tenant_id' => $shop->id,
            'branding' => ['name' => 'Ali Store', 'admin_ids' => [(int) $buyer->telegram_id], 'owner_admin_id' => (int) $buyer->telegram_id],
            'switches' => ['bot' => true, 'sales' => true],
        ]);
    }

    // ── harness ─────────────────────────────────────────────────────────

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => (string) random_int(1, 99999), 'chat_instance' => '1', 'data' => $data,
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
            'message_id' => 2, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $tenant = $tenant->fresh();
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $update = $hydrator->hydrate(array_merge(['update_id' => random_int(1000, 999999)], $payload), Update::class);
        TenantContext::for($tenant, fn () => $bot->processUpdate($update));

        return self::raw($bot);
    }

    private static function raw(Nutgram $bot): string
    {
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    /** Everything sent through TelegramSender by one tenant's bot (job summaries, owner notes, notices). */
    private function outbox(Tenant $tenant): string
    {
        $out = '';
        foreach ($this->built as [$tenantId, $bot]) {
            if ($tenantId === $tenant->id) {
                $out .= self::raw($bot);
            }
        }

        return $out;
    }

    /** @return array<int, string> chat id => text, for one bot's queued notices */
    private function noticesFor(Tenant $tenant): array
    {
        $out = [];
        foreach (Queue::pushed(NotifyServicesRemovedJob::class) as $job) {
            if ($job->tenantId === $tenant->id) {
                $out += $job->notices;
            }
        }

        return $out;
    }

                    // ── 2 + 7: a queued job, once ───────────────────────────────────────

    public function test_the_tap_queues_the_delete_instead_of_doing_it_inside_the_webhook(): void
    {
        Queue::fake();
        $shop = $this->shop();
        $panel = $this->panel($shop);
        $this->service($this->node($panel), $this->customer($shop, 5001));

        $body = $this->tap($shop, "paneldelfx:{$panel->id}:all:0");

        $this->assertNotNull(Panel::find($panel->id), 'nothing destroyed inside the tap');
        $this->assertStringContainsString('در حال حذف', $body);
        Queue::assertPushed(DeletePanelJob::class, fn (DeletePanelJob $job) => $job->panelId === $panel->id
            && $job->mode === 'all' && $job->notify === false && $job->actor === self::OWNER && $job->queue === 'default');
    }

    public function test_a_second_tap_queues_nothing_more(): void
    {
        Queue::fake();
        $shop = $this->shop();
        $panel = $this->panel($shop);
        $this->service($this->node($panel), $this->customer($shop, 5001));

        $this->tap($shop, "paneldelfx:{$panel->id}:panel:1");
        $this->tap($shop, "paneldelfx:{$panel->id}:panel:1");

        Queue::assertPushed(DeletePanelJob::class, 1);
    }

    public function test_the_job_sends_the_admin_the_summary_when_it_is_done(): void
    {
        Queue::fake([NotifyServicesRemovedJob::class]);
        $shop = $this->shop();
        $panel = $this->panel($shop);
        $node = $this->node($panel);
        $this->service($node, $this->customer($shop, 5001));
        $this->service($node, $this->customer($shop, 5002), 'expired');

        $this->tap($shop, "paneldelfx:{$panel->id}:panel:1");

        $this->assertNull(Panel::find($panel->id));
        $sent = $this->outbox($shop);
        $this->assertStringContainsString('پنل حذف شد', $sent);
        $this->assertStringContainsString((string) self::OWNER, $sent, 'to the admin who asked');
        $log = AuditLog::where('action', 'panel.deleted')->firstOrFail();
        $this->assertSame(1, (int) $log->changes['live']);
        $this->assertSame(2, (int) $log->changes['accounts']);
    }

    public function test_running_the_job_twice_leaves_one_trail_and_tells_everyone_once(): void
    {
        Queue::fake([NotifyServicesRemovedJob::class]);
        $shop = $this->shop();
        $panel = $this->panel($shop);
        $node = $this->node($panel);
        $this->service($node, $this->customer($shop, 5001));
        $this->service($node, $this->customer($shop, 5002));

        (new DeletePanelJob($panel->id, 'panel', true, self::OWNER))->handle();
        (new DeletePanelJob($panel->id, 'panel', true, self::OWNER))->handle();

        $this->assertNull(Panel::find($panel->id));
        $this->assertSame(2, AuditLog::where('action', 'service.deleted')->count());
        $this->assertSame(1, AuditLog::where('action', 'panel.deleted')->count());
        Queue::assertPushed(NotifyServicesRemovedJob::class, 1);
    }

    public function test_a_run_that_dies_half_way_resumes_without_losing_or_repeating_anyone(): void
    {
        // The accounts went in a committed step; the last step (seats, panel) then failed. The retry
        // must finish the panel, write no second trail, and still tell the people the first run took.
        Queue::fake([NotifyServicesRemovedJob::class]);
        $shop = $this->shop();
        $panel = $this->panel($shop);
        $this->service($this->node($panel), $this->customer($shop, 5001));
        $kill = true;
        Panel::deleting(function () use (&$kill): void {
            if ($kill) {
                throw new \RuntimeException('worker killed');
            }
        });

        try {
            (new DeletePanelJob($panel->id, 'panel', true, self::OWNER))->handle();
            $this->fail('the first run should have died');
        } catch (\RuntimeException) {
        }
        $this->assertNotNull(Panel::find($panel->id), 'the last step rolled back');
        $this->assertSame(0, Account::acrossTenants()->count(), 'the committed step stayed');
        Queue::assertNotPushed(NotifyServicesRemovedJob::class);

        $kill = false;
        (new DeletePanelJob($panel->id, 'panel', true, self::OWNER))->handle();

        $this->assertNull(Panel::find($panel->id));
        $this->assertSame(1, AuditLog::where('action', 'service.deleted')->count());
        $this->assertArrayHasKey(5001, $this->noticesFor($shop), 'told, though the run that took it died');
        $this->assertSame(1, (int) AuditLog::where('action', 'panel.deleted')->firstOrFail()->changes['live']);
    }

    // ── 4: the notice fits ──────────────────────────────────────────────

    public function test_a_notice_for_hundreds_of_services_stays_within_telegrams_limit(): void
    {
        Queue::fake([NotifyServicesRemovedJob::class]);
        $shop = $this->shop();
        $panel = $this->panel($shop);
        $node = $this->node($panel);
        $api = $this->customer($shop, 5001);
        for ($i = 0; $i < 150; $i++) {
            $this->service($node, $api, label: str_repeat('سرویس‌خیلی‌طولانی', 4).$i);
        }

        $this->tap($shop, "paneldelfx:{$panel->id}:panel:1");

        $text = $this->noticesFor($shop)[5001] ?? '';
        $this->assertNotSame('', $text);
        $this->assertLessThanOrEqual(4096, intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2), 'Telegram counts UTF-16 units');
        $this->assertStringContainsString('سرویس دیگر', $text, 'the rest are counted, not listed');
    }

    // ── 5 + 13: the money still on its way ──────────────────────────────

    public function test_a_resellers_customers_receipt_awaiting_review_is_counted_from_the_shop(): void
    {
        // Inside the shop's context Payment's TenantScope hid the sub-bot's payment from whereHas.
        $shop = $this->shop();
        $sub = $this->resellerBot($shop);
        $panel = $this->panel($shop);
        $account = $this->service($this->node($panel), $this->customer($sub, 6001), seller: $sub);
        $renewal = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $account->bot_user_id, 'type' => 'renew',
            'status' => 'pending', 'amount' => 45000, 'currency' => 'IRT', 'meta' => ['account_id' => $account->id],
        ]);
        Payment::create([
            'tenant_id' => $sub->id, 'order_id' => $renewal->id, 'rail' => 'card', 'amount' => 45000,
            'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'AgACAgQAAxkBAAIB',
        ]);

        $body = $this->tap($shop, "paneldelf:{$panel->id}:1");

        $this->assertStringContainsString('برای 1 سرویس، سفارش پرداخت‌شده', $body);
    }

    public function test_an_expired_service_with_money_in_flight_is_counted_too(): void
    {
        // It cascades away exactly like a live one.
        $shop = $this->shop();
        $panel = $this->panel($shop);
        $node = $this->node($panel);
        $this->service($node, $this->customer($shop, 5001));
        $lapsed = $this->service($node, $this->customer($shop, 5002), 'expired');
        Order::create([
            'tenant_id' => $shop->id, 'bot_user_id' => $lapsed->bot_user_id, 'type' => 'renew',
            'status' => 'paid', 'amount' => 45000, 'currency' => 'IRT', 'meta' => ['account_id' => $lapsed->id],
        ]);

        $body = $this->tap($shop, "paneldelf:{$panel->id}:1");

        $this->assertStringContainsString('برای 1 سرویس، سفارش پرداخت‌شده', $body);
    }

        public function test_the_ordinary_delete_warns_about_money_in_flight_too(): void
    {
        $shop = $this->shop();
        $panel = $this->panel($shop);
        $lapsed = $this->service($this->node($panel), $this->customer($shop, 5001), 'expired');
        Order::create([
            'tenant_id' => $shop->id, 'bot_user_id' => $lapsed->bot_user_id, 'type' => 'renew',
            'status' => 'paid', 'amount' => 45000, 'currency' => 'IRT', 'meta' => ['account_id' => $lapsed->id],
        ]);

        $body = $this->tap($shop, "paneldelask:{$panel->id}");

        $this->assertStringContainsString("paneldel:{$panel->id}", $body, 'still the ordinary confirmation');
        $this->assertStringContainsString('برای 1 سرویس، سفارش پرداخت‌شده', $body);
    }

    // ── 6: who may ──────────────────────────────────────────────────────

    public function test_a_helper_limited_to_panels_cannot_delete_without_moving(): void
    {
        Queue::fake([NotifyServicesRemovedJob::class]);
        $shop = $this->shop([
            'admin_ids' => [self::OWNER, self::HELPER],
            'admin_scopes' => [(string) self::HELPER => ['panels']],
        ]);
        $panel = $this->panel($shop);
        $this->service($this->node($panel), $this->customer($shop, 5001));

        $warning = $this->tap($shop, "paneldelask:{$panel->id}", self::HELPER);
        $screen = $this->tap($shop, "paneldelf:{$panel->id}:1", self::HELPER);
        $this->tap($shop, "paneldelfx:{$panel->id}:panel:1", self::HELPER);

        $this->assertStringNotContainsString("paneldelf:{$panel->id}", $warning, 'not offered to them');
        $this->assertStringNotContainsString('paneldelfx:', $screen);
        $this->assertNotNull(Panel::find($panel->id));
        $this->assertSame(1, Account::acrossTenants()->count());

        $this->tap($shop, "paneldelfx:{$panel->id}:panel:1");
        $this->assertNull(Panel::find($panel->id), 'the owner still can');
    }

    // ── 8: through the bot the person uses ──────────────────────────────

    public function test_a_customer_of_another_bot_is_told_through_that_bot(): void
    {
        // Older API orders: the account sits under the shop, its owner under the reseller's bot.
        Queue::fake([NotifyServicesRemovedJob::class]);
        $shop = $this->shop();
        $sub = $this->resellerBot($shop);
        $panel = $this->panel($shop);
        $this->service($this->node($panel), $this->customer($sub, 6001), seller: $shop);

        $this->tap($shop, "paneldelfx:{$panel->id}:panel:1");

        $this->assertSame([6001], array_keys($this->noticesFor($sub)));
        $this->assertSame([], $this->noticesFor($shop));
    }

    // ── 10: the console names its operator ──────────────────────────────

    public function test_the_console_records_the_operator_on_every_service_row(): void
    {
        Queue::fake([NotifyServicesRemovedJob::class]);
        $shop = $this->shop();
        $panel = $this->panel($shop);
        $account = $this->service($this->node($panel), $this->customer($shop, 5001));
        $operator = User::create(['name' => 'Op', 'email' => 'op@example.com', 'password' => 'password']);

        $this->actingAs($operator);
        Filament::setCurrentPanel('admin');
        Livewire::test(EditPanel::class, ['record' => $panel->id])
            ->mountAction('delete')
            ->callMountedAction(['scope' => 'panel', 'notify' => false])
            ->assertHasNoActionErrors();

        $this->assertNull(Panel::find($panel->id));
        $row = AuditLog::where('action', 'service.deleted')->where('subject_id', $account->id)->firstOrFail();
        $this->assertSame('platform:panel', $row->changes['by']);
        $this->assertSame($operator->id, (int) $row->changes['user_id']);
        $this->assertNotSame('platform:panel', LinkTrace::deletedBy('platform:panel'), 'and the search names it in words');
        $this->assertSame($operator->id, (int) AuditLog::where('action', 'panel.deleted')->firstOrFail()->changes['user_id']);
    }

    // ── 11 + 12: the dead-link search ───────────────────────────────────

    public function test_the_dead_link_search_names_the_admin_who_deleted_the_panel(): void
    {
        Queue::fake([NotifyServicesRemovedJob::class]);
        $shop = $this->shop();
        $panel = $this->panel($shop);
        $account = $this->service($this->node($panel), $this->customer($shop, 5001));
        $this->tap($shop, "paneldelfx:{$panel->id}:panel:0");

        $this->tap($shop, 'ausearch');
        $answer = $this->type($shop, (string) $account->subscription_url);

        $this->assertStringContainsString('حذف پنل', $answer);
        $this->assertStringContainsString('آیدی '.self::OWNER, $answer);
    }

    public function test_the_shop_traces_a_resellers_customers_dead_link(): void
    {
        Queue::fake([NotifyServicesRemovedJob::class]);
        $shop = $this->shop();
        $sub = $this->resellerBot($shop);
        $panel = $this->panel($shop);
        $account = $this->service($this->node($panel), $this->customer($sub, 6001), seller: $sub);
        $this->tap($shop, "paneldelfx:{$panel->id}:panel:0");

        $this->tap($shop, 'ausearch');
        $answer = $this->type($shop, (string) $account->subscription_url);

        $this->assertStringContainsString('حذف شده', $answer);
        $this->assertStringNotContainsString('مال هیچ‌کدام', $answer);
        $this->assertStringContainsString('@rsubbot'.$shop->id, $answer, 'and says whose bot sold it');
        $this->assertStringNotContainsString('auser:', $answer, 'without opening the reseller’s customer as the shop’s');
    }

    public function test_a_resellers_customers_own_delete_stays_the_resellers_business(): void
    {
        // Only the shop's own panel delete reaches into a reseller's bot (LinkTrace::PANEL_DELETES).
        $shop = $this->shop();
        $sub = $this->resellerBot($shop);
        $panel = $this->panel($shop);
        $account = $this->service($this->node($panel), $this->customer($sub, 6001), seller: $sub);
        MoneyInFlight::recordDeletion($account, 'customer', 6001, 'deleted by the customer');
        $account->delete();

        $this->tap($shop, 'ausearch');
        $answer = $this->type($shop, (string) $account->subscription_url);

        $this->assertStringNotContainsString('حذف شده', $answer);
        $this->assertStringContainsString('مال هیچ‌کدام', $answer);
    }

    // ── 14: like with like ──────────────────────────────────────────────

    public function test_the_reseller_count_beside_the_live_count_is_live_only(): void
    {
        $shop = $this->shop();
        $sub = $this->resellerBot($shop);
        $panel = $this->panel($shop);
        $node = $this->node($panel);
        $this->service($node, $this->customer($sub, 6001), seller: $sub);
        $this->service($node, $this->customer($sub, 6002), 'expired', seller: $sub);
        $this->service($node, $this->customer($sub, 6003), 'expired', seller: $sub);

        $body = $this->tap($shop, "paneldelf:{$panel->id}:1");

        $this->assertStringContainsString('سرویس‌های مشتریان نماینده‌ها: 1 مورد', $body);
    }
}
