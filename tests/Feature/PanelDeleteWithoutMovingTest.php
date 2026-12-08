<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Filament\Resources\Panels\Pages\EditPanel;
use App\Filament\Resources\Panels\Pages\ListPanels;
use App\Filament\Resources\Panels\PanelDeletion;
use App\Jobs\NotifyServicesRemovedJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Models\User;
use App\Support\LinkTrace;
use App\Support\TelegramSender;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «⚠️ حذف بدون انتقال سرویس‌ها» — deleting a panel that still has live services on it.
 *
 * The ordinary delete refuses while anything on the panel is live, and told the seller to move the
 * services first. That is the right default and the wrong only answer: a server that is gone cannot
 * have its services moved off it, so the panel stayed in the list for ever (14 live services, a
 * screen with nothing but «بازگشت» on it). The way past the refusal has to be deliberate — its whole
 * cost on a screen before anything happens — and complete: the audit trail every account delete
 * leaves, the reseller's customers who sit on the shop's panels under another bot, the seats, and the
 * customers who are owed a word about a service that vanished.
 */
class PanelDeleteWithoutMovingTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // The whole point of this delete is that it never calls the panel: a stray request fails here.
        Http::preventStrayRequests();
    }

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "fshop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:F{$n}", 'bot_username' => "fshopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function panel(Tenant $tenant): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'Dead server',
            'base_url' => 'http://dead'.$this->shops.'.test', 'username' => 'u', 'password' => 'p',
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

    /** A service sold by `$seller` (the shop, or a reseller's bot) on the shop's node. */
    private function service(Location $node, int $telegramId, string $status = 'active', ?Tenant $seller = null, array $user = []): Account
    {
        $tenantId = $seller?->id ?? $node->tenant_id;
        $customer = BotUser::create(array_merge(['tenant_id' => $tenantId, 'telegram_id' => $telegramId, 'first_name' => 'C'], $user));
        $order = Order::create([
            'tenant_id' => $tenantId, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $tenantId, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'panel_id' => $node->panel_id, 'location_id' => $node->id,
            'external_id' => 'ext'.$telegramId, 'sub_token' => 'tok'.$telegramId,
            'status' => $status, 'used_traffic_bytes' => 0, 'expires_at' => now()->addMonth(),
            'meta' => ['label' => 'svc'.$telegramId],
        ]);
    }

    private function resellerBot(Tenant $shop): Tenant
    {
        return Tenant::create([
            'slug' => 'fsub'.$shop->id, 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $shop->id, 'currency' => 'IRT',
            'bot_token' => '2:FSUB'.$shop->id, 'bot_username' => 'fsubbot'.$shop->id,
            'branding' => ['name' => 'Sub', 'admin_ids' => [7777]],
        ]);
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

    // ── the way in ──────────────────────────────────────────────────────

    public function test_the_refusal_now_offers_a_way_past_it(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->service($this->node($panel), 5001);

        $body = $this->tap($tenant, "paneldelask:{$panel->id}");

        $this->assertStringContainsString("paneldelf:{$panel->id}:1", $body, 'the delete-without-moving flow is offered');
        $this->assertStringNotContainsString("paneldel:{$panel->id}", $body, 'and still no plain «✅ بله»');
        $this->assertNotNull(Panel::find($panel->id));
    }

    public function test_the_screen_names_every_consequence_before_anything_happens(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $node = $this->node($panel);
        $this->service($node, 5001);
        $this->service($node, 5002);
        $this->service($node, 5003, status: 'expired');

        $body = $this->tap($tenant, "paneldelf:{$panel->id}:1");

        $this->assertNotNull(Panel::find($panel->id), 'the screen alone deletes nothing');
        $this->assertSame(3, Account::count());
        $this->assertStringContainsString('2 مورد، از 2 مشتری', $body, 'how many live services, and whose');
        $this->assertStringContainsString('سرویس‌های من', $body, 'they leave the customers’ list');
        $this->assertStringContainsString('روی خود سرور', $body, 'the users stay on the server');
        $this->assertStringContainsString('پولی به کسی برنمی‌گردد', $body, 'nothing is refunded');
        $this->assertStringContainsString("paneldelfx:{$panel->id}:panel:1", $body);
        $this->assertStringContainsString("paneldelf:{$panel->id}:0", $body, 'the notice can be switched off');
        $this->assertStringNotContainsString('🗑 +', $body, '✅ confirms; nothing here opens another flow');
    }

    public function test_the_notice_toggle_redraws_the_screen_with_it_off(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->service($this->node($panel), 5001);

        $body = $this->tap($tenant, "paneldelf:{$panel->id}:0");

        $this->assertStringContainsString('خاموش', $body);
        $this->assertStringContainsString("paneldelfx:{$panel->id}:panel:0", $body, 'the delete carries the choice');
        $this->assertStringContainsString("paneldelf:{$panel->id}:1", $body, 'and it can be switched back');
    }

    public function test_money_still_in_flight_is_named_on_the_screen(): void
    {
        // A paid renewal on its way to a service that is about to vanish fails «account not found»
        // the moment it runs — the seller has to settle it by hand, so they are told before.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $account = $this->service($this->node($panel), 5001);
        Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $account->bot_user_id, 'type' => 'renew',
            'status' => 'paid', 'amount' => 45000, 'currency' => 'IRT', 'meta' => ['account_id' => $account->id],
        ]);

        $body = $this->tap($tenant, "paneldelf:{$panel->id}:1");

        $this->assertStringContainsString('برای 1 سرویس، سفارش پرداخت‌شده', $body);
    }

    public function test_a_panel_with_nothing_live_left_falls_back_to_the_ordinary_delete(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->service($this->node($panel), 5001, status: 'expired');

        $body = $this->tap($tenant, "paneldelf:{$panel->id}:1");

        $this->assertStringContainsString("paneldel:{$panel->id}", $body, 'the ordinary confirmation, which fits now');
        $this->assertStringNotContainsString('paneldelfx:', $body);
    }

    // ── the delete ──────────────────────────────────────────────────────

    public function test_the_panel_goes_with_its_live_services_and_the_sales_stay(): void
    {
        Queue::fake([NotifyServicesRemovedJob::class]);
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $node = $this->node($panel);
        $this->service($node, 5001);
        $this->service($node, 5002, status: 'disabled');
        $this->service($node, 5003, status: 'expired');

        $this->tap($tenant, "paneldelfx:{$panel->id}:panel:1");

        $this->assertNull(Panel::find($panel->id));
        $this->assertSame(0, Account::acrossTenants()->count(), 'every service record on it went with it');
        $this->assertSame(3, Order::acrossTenants()->count(), '«فقط پنل» keeps the shop’s sales history');

        $log = AuditLog::where('action', 'panel.deleted')->firstOrFail();
        $this->assertTrue((bool) $log->changes['without_moving']);
        $this->assertSame(2, (int) $log->changes['live']);
        $this->assertSame(3, (int) $log->changes['accounts']);
    }

    public function test_every_live_service_leaves_the_same_audit_row_as_any_other_delete(): void
    {
        // The link is what a customer pastes when «it stopped working»; without the row it is
        // recorded nowhere once the service is gone (LinkTrace::deletion).
        Queue::fake([NotifyServicesRemovedJob::class]);
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $account = $this->service($this->node($panel), 5001);

        $this->tap($tenant, "paneldelfx:{$panel->id}:panel:1");

        $row = AuditLog::where('action', 'service.deleted')->where('subject_id', $account->id)->firstOrFail();
        $this->assertSame('admin:panel', $row->changes['by']);
        $this->assertSame(self::ADMIN, (int) $row->actor_id);
        $this->assertSame('tok5001', $row->changes['sub_token']);
        $this->assertSame('Dead server', $row->changes['panel']);

        // …and «🔍 جستجوی مشتری» finds it by the link, naming how it went.
        $traced = LinkTrace::deletion($tenant->id, 'tok5001');
        $this->assertSame($row->id, $traced?->id);
        $this->assertStringContainsString('حذف پنل', LinkTrace::deletedBy((string) $traced->changes['by']));
    }

    public function test_each_customer_is_told_once_naming_their_own_services(): void
    {
        Queue::fake([NotifyServicesRemovedJob::class]);
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $node = $this->node($panel);
        $first = $this->service($node, 5001);
        // A second live service of the same customer: one notice, both names.
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $first->bot_user_id, 'order_id' => $first->order_id,
            'panel_id' => $panel->id, 'location_id' => $node->id, 'external_id' => 'ext5001b', 'sub_token' => 'tok5001b',
            'status' => 'active', 'used_traffic_bytes' => 0, 'expires_at' => now()->addMonth(), 'meta' => ['label' => 'svc5001b'],
        ]);
        $this->service($node, 5002, status: 'expired');

        $this->tap($tenant, "paneldelfx:{$panel->id}:panel:1");

        Queue::assertPushed(NotifyServicesRemovedJob::class, fn (NotifyServicesRemovedJob $job) => $job->queue === 'bulk');
        $notices = $this->noticesFor($tenant);
        $this->assertSame([5001], array_keys($notices), 'the expired service’s owner lost nothing live');
        $this->assertStringContainsString('svc5001»', $notices[5001]);
        $this->assertStringContainsString('svc5001b', $notices[5001]);
    }

    public function test_a_resellers_customer_is_told_through_the_resellers_own_bot(): void
    {
        // Their account carries the reseller bot's tenant, and the shop admin's context would hide
        // it: counted, deleted and told through the bot they actually use.
        Queue::fake([NotifyServicesRemovedJob::class]);
        $tenant = $this->shop();
        $sub = $this->resellerBot($tenant);
        $panel = $this->panel($tenant);
        $this->service($this->node($panel), 6001, seller: $sub);

        $screen = $this->tap($tenant, "paneldelf:{$panel->id}:1");
        $this->assertStringContainsString('1 مورد، از 1 مشتری', $screen, 'the reseller’s customer is counted');
        $this->assertStringContainsString('به اعتبار نماینده‌ها هم', $screen, 'and the reseller gets nothing back either');

        $this->tap($tenant, "paneldelfx:{$panel->id}:panel:1");

        $this->assertNull(Panel::find($panel->id));
        $this->assertSame(0, Account::acrossTenants()->count());
        $this->assertSame([6001], array_keys($this->noticesFor($sub)));
        $this->assertSame([], $this->noticesFor($tenant), 'not through the shop’s bot, which they never opened');
    }

    public function test_with_the_notice_off_nobody_is_written_to(): void
    {
        Queue::fake([NotifyServicesRemovedJob::class]);
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->service($this->node($panel), 5001);

        $this->tap($tenant, "paneldelfx:{$panel->id}:panel:0");

        $this->assertNull(Panel::find($panel->id));
        Queue::assertNotPushed(NotifyServicesRemovedJob::class);
    }

    public function test_a_banned_customer_is_not_written_to(): void
    {
        Queue::fake([NotifyServicesRemovedJob::class]);
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $banned = $this->service($this->node($panel), 5001);
        $banned->botUser->forceFill(['is_banned' => true])->save();

        $this->tap($tenant, "paneldelfx:{$panel->id}:panel:1");

        $this->assertNull(Panel::find($panel->id));
        Queue::assertNotPushed(NotifyServicesRemovedJob::class);
    }

        public function test_plus_products_and_plus_orders_work_here_too(): void
    {
        Queue::fake([NotifyServicesRemovedJob::class]);
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->service($this->node($panel), 5001);

        $this->tap($tenant, "paneldelfx:{$panel->id}:all:1");

        $this->assertNull(Panel::find($panel->id));
        $this->assertSame(0, Order::acrossTenants()->count(), '«+ سفارش‌ها» takes the sales with it');
    }

    // ── who may ─────────────────────────────────────────────────────────

    public function test_another_shop_and_a_stranger_reach_none_of_it(): void
    {
        Queue::fake([NotifyServicesRemovedJob::class]);
        $mine = $this->shop();
        $theirs = $this->shop();
        $panel = $this->panel($theirs);
        $this->service($this->node($panel), 5001);

        $this->tap($mine, "paneldelfx:{$panel->id}:panel:1");
        $this->tap($theirs, "paneldelfx:{$panel->id}:panel:1", from: 4242);

        $this->assertNotNull(Panel::find($panel->id));
        $this->assertSame(1, Account::acrossTenants()->count());
    }

    public function test_an_unknown_scope_deletes_nothing(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->service($this->node($panel), 5001);

        $this->tap($tenant, "paneldelfx:{$panel->id}:everything:1");

        $this->assertNotNull(Panel::find($panel->id));
    }

    // ── the admin console: the same teardown, not a second door ──────

    public function test_the_console_delete_goes_through_the_same_teardown(): void
    {
        // Filament's stock DeleteAction cascaded every service away with no audit row and no word to
        // anyone. Now the console's delete is the bot's, with the same notice.
        Queue::fake([NotifyServicesRemovedJob::class]);
        $tenant = $this->shop();
        $sub = $this->resellerBot($tenant);
        $panel = $this->panel($tenant);
        $node = $this->node($panel);
        $mine = $this->service($node, 5001);
        $this->service($node, 6001, seller: $sub);

        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'console@example.com', 'password' => 'password']));
        Filament::setCurrentPanel('admin');
        Livewire::test(EditPanel::class, ['record' => $panel->id])
            ->mountAction('delete')
            ->assertMountedActionModalSee('سرویس‌های فعالی که حذف می‌شوند')
            ->assertMountedActionModalSee('به اعتبار نماینده‌ها هم')
            ->assertMountedActionModalSee('به مشتریانی که سرویسشان حذف می‌شود پیام بده')
            ->callMountedAction(['scope' => 'panel', 'notify' => true])
            ->assertHasNoActionErrors();

        $this->assertNull(Panel::find($panel->id));
        $this->assertSame(0, Account::acrossTenants()->count());
        $this->assertTrue(AuditLog::where('action', 'service.deleted')->where('subject_id', $mine->id)->exists(), 'the per-service audit row');
        $log = AuditLog::where('action', 'panel.deleted')->firstOrFail();
        $this->assertSame('platform', $log->changes['via']);
        $this->assertTrue((bool) $log->changes['without_moving']);
        $this->assertSame([5001], array_keys($this->noticesFor($tenant)));
        $this->assertSame([6001], array_keys($this->noticesFor($sub)), 'the reseller’s customer, through the reseller’s bot');
    }

    public function test_the_console_delete_can_stay_silent_and_take_the_orders(): void
    {
        Queue::fake([NotifyServicesRemovedJob::class]);
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->service($this->node($panel), 5001);

        PanelDeletion::delete($panel, 'all', notify: false);

        $this->assertNull(Panel::find($panel->id));
        $this->assertSame(0, Order::acrossTenants()->count());
        Queue::assertNotPushed(NotifyServicesRemovedJob::class);
    }

        public function test_the_bulk_delete_skips_every_panel_with_something_live_on_it(): void
    {
        // A list checkbox is no place to delete hundreds of people's services: those go one at a
        // time from their own page, where the cost is on screen.
        Queue::fake([NotifyServicesRemovedJob::class]);
        $tenant = $this->shop();
        $busy = $this->panel($tenant);
        $this->service($this->node($busy), 5001);
        $idle = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'Idle server',
            'base_url' => 'http://idle.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);

        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'bulk@example.com', 'password' => 'password']));
        Filament::setCurrentPanel('admin');
        Livewire::test(ListPanels::class)
            ->callTableBulkAction('delete', [$busy, $idle])
            ->assertHasNoTableBulkActionErrors();

        $this->assertNull(Panel::find($idle->id), 'the idle one went');
        $this->assertNotNull(Panel::find($busy->id), 'the one with a live service stayed');
        $this->assertSame(1, Account::acrossTenants()->count());
        $this->assertSame(['deleted' => [], 'skipped' => ['Dead server']], PanelDeletion::deleteIdle([$busy]));
    }

    // ── the notice itself ───────────────────────────────────────────────

    public function test_the_notice_job_writes_through_the_bot_it_was_queued_for(): void
    {
        $tenant = $this->shop();
        $sent = Nutgram::fake();
        $built = [];
        BotFactory::fakeUsing(function (string $token, ?Tenant $for) use ($sent, &$built) {
            $built[] = $for?->id;

            return $sent;
        });
        TelegramSender::flushBots();

        (new NotifyServicesRemovedJob($tenant->id, [5001 => 'سرویس «x» حذف شد.']))->handle();

        $this->assertSame([$tenant->id], $built);
        $raw = '';
        foreach ($sent->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $raw .= TelegramRequests::raw($r['request'])."\n";
            }
        }
        $this->assertStringContainsString('5001', $raw);
        $this->assertStringContainsString('حذف شد', $raw, 'with the text it was queued with');
    }

    public function test_a_suspended_bot_sends_nothing(): void
    {
        $tenant = $this->shop();
        $tenant->update(['status' => 'suspended']);
        $built = 0;
        BotFactory::fakeUsing(function () use (&$built) {
            $built++;

            return Nutgram::fake();
        });
        TelegramSender::flushBots();

        (new NotifyServicesRemovedJob($tenant->id, [5001 => 'x']))->handle();

        $this->assertSame(0, $built);
    }
}
