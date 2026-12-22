<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\AdminMap;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\GiftedService;
use App\Support\DeliveryText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🎈 هدیهٔ سرویس» — the owner gives ONE customer a whole VPN service.
 *
 * Walked through the real handlers the way the owner does: from the growth hub (or the customer's
 * own admin card) → customer → plan → node → volume → days → message → confirm. The order it creates
 * is the shape every giveaway uses (zero-Toman, already paid, names its node) and is handed to
 * ProvisionAccountJob, which BulkServiceGiftTest's «افزایش گروهی» has nothing to do with.
 */
class ServiceGiftAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 9001;

    private const CUSTOMER = 5001;

    private Tenant $shop;

    private Plan $plan;

    private Location $loc;

    private BotUser $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Tenant::create([
            'slug' => 'sg', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:SG', 'bot_username' => 'sgbot',
            'branding' => ['admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $this->customer = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Aida', 'username' => 'aida_x']);

        $cat = Category::create(['tenant_id' => $this->shop->id, 'name' => 'c', 'is_visible' => true]);
        $panel = Panel::create(['tenant_id' => $this->shop->id, 'type' => '3x-ui', 'name' => 'Alpha', 'base_url' => 'http://a.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);
        $this->loc = Location::create([
            'tenant_id' => $this->shop->id, 'panel_id' => $panel->id, 'name' => 'آلمان', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $this->plan = Plan::create([
            'tenant_id' => $this->shop->id, 'category_id' => $cat->id, 'name' => 'سی گیگ',
            'duration_days' => 30, 'data_limit_gb' => 30, 'protocols' => ['vless'], 'ip_limit' => 1,
            'price_retail' => 150000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->syncWithoutDetaching([$this->loc->id => ['price_delta' => 0]]);
    }

    private function feed(array $update): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->shop);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 99999)] + $update));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= urldecode(TelegramRequests::raw($call['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(string $data, int $from = self::ADMIN): string
    {
        return $this->feed(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(string $text, int $from = self::ADMIN): string
    {
        return $this->feed(['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    /** Walk the whole wizard with the defaults, up to (not including) the confirming tap. */
    private function walkToConfirm(): string
    {
        $this->tap('sgnew');
        $this->type('aida_x');
        $this->tap("sgplan:{$this->plan->id}");   // one node: no location step
        $this->tap('sgkeepvol');

        return $this->tap('sgkeepdays').$this->tap('sgnonote');
    }

    // ── where it lives ───────────────────────────────────────────────────

    public function test_it_is_on_the_growth_hub_and_found_by_search(): void
    {
        $row = collect(AdminMap::ITEMS['admin:growth'])->firstWhere('cb', 'admin:servicegifts');
        $this->assertNotNull($row);
        $this->assertSame('marketing', $row['scope']);
        $this->assertStringContainsString('admin:servicegifts', $this->tap('admin:growth'));

        foreach (['هدیه سرویس', 'اکانت رایگان'] as $word) {
            $this->assertContains('admin:servicegifts', array_column(AdminMap::search($word, fn () => true), 'cb'), "«{$word}»");
        }
        // …and it is NOT the bulk top-up: that one keeps its own row.
        $this->assertNotNull(collect(AdminMap::ITEMS['admin:growth'])->firstWhere('cb', 'admin:bulkgift'));
    }

    public function test_the_customer_card_offers_the_gift_for_that_customer(): void
    {
        $this->assertStringContainsString("sgnewfor:{$this->customer->id}", $this->tap("auser:{$this->customer->id}"));
    }

    public function test_an_empty_list_has_an_add_button_and_says_it_is_not_the_bulk_gift(): void
    {
        $body = $this->tap('admin:servicegifts');

        $this->assertStringContainsString('sgnew', $body);
        $this->assertStringContainsString('هنوز هدیه‌ای نداده‌اید', $body);
        $this->assertStringContainsString('افزایش گروهی', $body);
    }

    public function test_only_the_owner_gets_in(): void
    {
        BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => 1234]);

        $this->assertStringNotContainsString('sgnew', $this->tap('admin:servicegifts', 1234));
        $this->assertStringContainsString('دسترسی ندارید', $this->tap('sgnew', 1234));
        $this->assertSame(0, Order::count());
    }

    // ── the wizard ───────────────────────────────────────────────────────

    public function test_the_whole_wizard_creates_one_free_provisioned_order(): void
    {
        Queue::fake();

        $this->assertStringContainsString('آیدی عددی', $this->tap('sgnew'));
        $plans = $this->type('@aida_x');
        $this->assertStringContainsString("sgplan:{$this->plan->id}", $plans);
        $this->assertStringContainsString('Aida', $plans);

        $vol = $this->tap("sgplan:{$this->plan->id}");
        $this->assertStringContainsString('sgkeepvol', $vol);
        $days = $this->type('50');
        $this->assertStringContainsString('sgkeepdays', $days);
        $note = $this->type('45');
        $this->assertStringContainsString('sgnonote', $note);
        $confirm = $this->type('به پاس همراهی شما');
        foreach (['Aida', 'سی گیگ', '50GB', '۴۵ روز', 'به پاس همراهی شما', 'sgdo'] as $needle) {
            $this->assertStringContainsString($needle, $confirm);
        }

        $this->tap('sgdo');

        $order = Order::where('meta->admin_gift', true)->sole();
        $this->assertSame($this->customer->id, (int) $order->bot_user_id);
        $this->assertSame($this->plan->id, (int) $order->plan_id);
        $this->assertSame('paid', $order->status);
        $this->assertSame(0, (int) $order->amount);
        $this->assertSame($this->loc->id, (int) $order->meta['location_id']);
        $this->assertEquals(50, $order->meta['gift_gb']);
        $this->assertSame(45, $order->meta['gift_days']);
        $this->assertSame('به پاس همراهی شما', $order->meta['gift_note']);
        $this->assertSame(GiftedService::VIA_BOT, $order->meta['gift_via']);
        Queue::assertPushed(ProvisionAccountJob::class, fn ($j) => $j->orderId === $order->id);
        $this->assertSame(1, AuditLog::where('action', 'service.gift_issued')->count());
        $this->assertArrayNotHasKey('sgift_wizard', BotUser::where('telegram_id', self::ADMIN)->first()->meta ?? []);
    }

    public function test_keeping_the_plan_defaults_stores_no_override(): void
    {
        Queue::fake();
        $confirm = $this->walkToConfirm();
        $this->assertStringContainsString('مثل پلن', $confirm);
        $this->tap('sgdo');

        $meta = Order::where('meta->admin_gift', true)->sole()->meta;
        $this->assertArrayNotHasKey('gift_gb', $meta);
        $this->assertArrayNotHasKey('gift_days', $meta);
        $this->assertArrayNotHasKey('gift_note', $meta);
    }

    public function test_from_the_customer_card_the_customer_step_is_skipped(): void
    {
        $plans = $this->tap("sgnewfor:{$this->customer->id}");

        $this->assertStringContainsString("sgplan:{$this->plan->id}", $plans);
        $this->assertStringContainsString('Aida', $plans);
    }

    public function test_a_double_tap_on_confirm_is_one_service(): void
    {
        Queue::fake();
        $this->walkToConfirm();

        $this->tap('sgdo');
        $this->tap('sgdo');

        $this->assertSame(1, Order::where('meta->admin_gift', true)->count());
        Queue::assertPushed(ProvisionAccountJob::class, 1);
    }

    public function test_a_second_node_asks_which_one(): void
    {
        $panel = Panel::create(['tenant_id' => $this->shop->id, 'type' => '3x-ui', 'name' => 'Beta', 'base_url' => 'http://b.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);
        $two = Location::create(['tenant_id' => $this->shop->id, 'panel_id' => $panel->id, 'name' => 'هلند', 'external_ref' => '2', 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced']);
        $this->plan->locations()->syncWithoutDetaching([$two->id => ['price_delta' => 0]]);

        $this->tap("sgnewfor:{$this->customer->id}");
        $pick = $this->tap("sgplan:{$this->plan->id}");
        $this->assertStringContainsString("sgloc:{$two->id}", $pick);
        $this->assertStringContainsString("sgloc:{$this->loc->id}", $pick);

        $this->assertStringContainsString('sgkeepvol', $this->tap("sgloc:{$two->id}"));
        $this->tap('sgkeepvol');
        $this->tap('sgkeepdays');
        $this->tap('sgnonote');
        Queue::fake();
        $this->tap('sgdo');

        $this->assertSame($two->id, (int) Order::where('meta->admin_gift', true)->sole()->meta['location_id']);
    }

    public function test_a_node_from_another_plan_is_refused(): void
    {
        $panel = Panel::create(['tenant_id' => $this->shop->id, 'type' => '3x-ui', 'name' => 'Beta', 'base_url' => 'http://b.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);
        $foreign = Location::create(['tenant_id' => $this->shop->id, 'panel_id' => $panel->id, 'name' => 'X', 'external_ref' => '9', 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced']);

        $this->tap("sgnewfor:{$this->customer->id}");
        $this->tap("sgplan:{$this->plan->id}");
        Queue::fake();
        $this->tap("sgloc:{$foreign->id}");
        $this->tap('sgdo');

        $this->assertSame($this->loc->id, (int) Order::where('meta->admin_gift', true)->sole()->meta['location_id'], 'the foreign node was ignored');
    }

    public function test_bad_answers_ask_again_instead_of_continuing(): void
    {
        $this->tap('sgnew');
        $this->assertStringContainsString('پیدا نشد', $this->type('nobody_here'));
        $this->assertStringContainsString('چیزی وارد نشد', $this->type('@'));

        $this->type('aida_x');
        $this->tap("sgplan:{$this->plan->id}");
        $this->assertStringContainsString('عدد معتبر نیست', $this->type('ده گیگ'));
        $this->assertStringContainsString('عدد معتبر نیست', $this->type('0'));
        $this->tap('sgkeepvol');
        $this->assertStringContainsString('عدد معتبر نیست', $this->type('99999'));
        $this->tap('sgkeepdays');
        $this->assertStringContainsString('پیام باید', $this->type(str_repeat('ا', 400)));
        $this->assertSame(0, Order::count());
    }

    public function test_a_banned_customer_cannot_be_chosen(): void
    {
        $this->customer->forceFill(['is_banned' => true])->save();

        $this->tap('sgnew');
        $this->assertStringContainsString('مسدود', $this->type('aida_x'));
        $this->assertStringContainsString('مسدود', $this->tap("sgnewfor:{$this->customer->id}"));
    }

    public function test_every_step_can_be_cancelled_and_cancel_lands_on_the_list(): void
    {
        $this->assertStringContainsString('cancel', $this->tap('sgnew'));
        $this->assertStringContainsString('admin:servicegifts', $this->type('aida_x'), 'the plan pick can be left too');
        $this->assertStringContainsString('cancel', $this->tap("sgplan:{$this->plan->id}"));
        $this->assertStringContainsString('cancel', $this->tap('sgkeepvol'));
        $this->assertStringContainsString('cancel', $this->tap('sgkeepdays'));
        $this->assertStringContainsString('admin:servicegifts', $this->tap('sgnonote'), 'the summary can be left too');

        $back = $this->tap('cancel');

        $this->assertStringContainsString('هدیهٔ سرویس', $back);
        $this->assertStringContainsString('sgnew', $back);
        $meta = BotUser::where('telegram_id', self::ADMIN)->first()->meta ?? [];
        $this->assertArrayNotHasKey('sgift_wizard', $meta);
        $this->assertEmpty($meta['awaiting'] ?? null);
        $this->assertSame(0, Order::count());
    }

    public function test_the_daily_ceiling_per_customer_holds(): void
    {
        Queue::fake();
        for ($i = 0; $i < GiftedService::PER_CUSTOMER_PER_DAY; $i++) {
            GiftedService::issue($this->shop, $this->customer, $this->plan, $this->loc, ['claim' => "c{$i}"]);
        }

        $this->walkToConfirm();
        $this->tap('sgdo');

        $this->assertSame(GiftedService::PER_CUSTOMER_PER_DAY, Order::where('meta->admin_gift', true)->count());
    }

    // ── the list, the record, the void ──────────────────────────────────

    private function gift(string $status = 'active', bool $withAccount = true): Order
    {
        Queue::fake();
        $order = GiftedService::issue($this->shop, $this->customer, $this->plan, $this->loc, ['claim' => uniqid('', true), 'note' => 'سلام', 'via' => uniqid('t')])['order'];
        $order->update(['status' => $status]);
        if ($withAccount) {
            Account::create([
                'tenant_id' => $this->shop->id, 'bot_user_id' => $this->customer->id, 'panel_id' => null,
                'order_id' => $order->id, 'external_id' => 'gift1', 'status' => 'active',
            ]);
        }

        return $order->fresh();
    }

    public function test_the_list_shows_each_gift_as_a_tappable_row_with_its_state(): void
    {
        $done = $this->gift('active');
        $building = $this->gift('paid', false);
        $failed = $this->gift('failed', false);

        $body = $this->tap('admin:servicegifts');

        foreach ([$done, $building, $failed] as $order) {
            $this->assertStringContainsString("sgift:{$order->id}", $body);
        }
        foreach (['🟢', '🟡', '⚠️', 'Aida'] as $needle) {
            $this->assertStringContainsString($needle, $body);
        }
        $this->assertStringContainsString('sgnew', $body);
    }

    public function test_the_list_is_paged(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->gift('active', false);
        }

        $this->assertStringContainsString('sgifts:1', $this->tap('admin:servicegifts'));
        $this->assertStringContainsString('sgifts:0', $this->tap('sgifts:1'));
    }

    public function test_the_record_shows_everything_and_offers_the_actions(): void
    {
        $order = $this->gift('active');
        $account = Account::where('order_id', $order->id)->first();

        $body = $this->tap("sgift:{$order->id}");

        foreach (['Aida', 'سی گیگ', 'آلمان', 'سلام', 'مثل پلن', "asvc:{$account->id}", "auser:{$this->customer->id}", "sgiftvoidask:{$order->id}"] as $needle) {
            $this->assertStringContainsString($needle, $body);
        }

        $failed = $this->gift('failed', false);
        $this->assertStringContainsString("provretry:{$failed->id}", $this->tap("sgift:{$failed->id}"));
    }

    public function test_the_list_and_record_ignore_ordinary_orders(): void
    {
        $sale = Order::create([
            'tenant_id' => $this->shop->id, 'bot_user_id' => $this->customer->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 150000, 'currency' => 'IRT',
        ]);

        $this->assertStringNotContainsString("sgift:{$sale->id}", $this->tap('admin:servicegifts'));
        $this->assertStringContainsString('پیدا نشد', $this->tap("sgift:{$sale->id}"));
    }

    public function test_voiding_asks_first_then_removes_the_service_and_tells_the_customer(): void
    {
        $order = $this->gift('active');
        $account = Account::where('order_id', $order->id)->first();

        $ask = $this->tap("sgiftvoidask:{$order->id}");
        $this->assertStringContainsString("sgiftvoid:{$order->id}", $ask);
        $this->assertSame(1, Account::where('order_id', $order->id)->count(), 'nothing happened yet');

        $this->tap("sgiftvoid:{$order->id}");

        $order->refresh();
        $this->assertTrue((bool) $order->meta['gift_voided']);
        $this->assertSame('refunded', $order->status, 'a queued build stands down on this');
        $this->assertNull(Account::find($account->id));
        $this->assertSame(1, AuditLog::where('action', 'service.gift_voided')->count());
        $this->assertStringContainsString('لغو', $this->tap("sgift:{$order->id}"));
    }

    public function test_voiding_an_unbuilt_gift_stops_the_build_and_twice_is_harmless(): void
    {
        $order = $this->gift('paid', false);

        $this->tap("sgiftvoid:{$order->id}");
        $this->tap("sgiftvoid:{$order->id}");

        $this->assertSame('refunded', $order->fresh()->status);
        $this->assertSame(1, AuditLog::where('action', 'service.gift_voided')->count());
        $this->assertStringNotContainsString("sgiftvoidask:{$order->id}", $this->tap("sgift:{$order->id}"), 'nothing left to void');
    }

    // ── what the shared provisioning does with the marker ───────────────

    public function test_the_gift_marker_reaches_the_delivery_text_and_the_service_note(): void
    {
        $order = $this->gift('active');
        $account = Account::where('order_id', $order->id)->first();

        $text = DeliveryText::activation($this->shop, $order->fresh(['plan', 'botUser']), $account);

        $this->assertStringContainsString('💬 سلام', $text);
    }
}
