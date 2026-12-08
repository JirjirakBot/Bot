<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\LotteryScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\FairLottery;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FailingPanelAdapterFactory;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;
use Throwable;

/**
 * The prize wheel where it meets the rest of the shop: the odds the draw really reads, a reseller's
 * sub-bot spinning the parent's wheel, and a won config whose panel refuses it.
 */
class WheelEdgeTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 6300;

    private const CUSTOMER = 6400;

    private function shop(array $lottery = [], string $slug = 'wedge', array $extra = []): Tenant
    {
        $tenant = Tenant::create(array_merge([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:E'.$slug, 'bot_username' => $slug.'bot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'lottery' => $lottery],
        ], $extra));
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust']);

        return $tenant;
    }

    private function plan(Tenant $tenant, bool $active = true): Plan
    {
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);

        return Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $cat->id, 'name' => '۵۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 100000,
            'is_active' => $active, 'visibility' => 'public',
        ]);
    }

    // ── the odds ────────────────────────────────────────────────────────

    /**
     * Every roll of a seeded picker, walked end to end: with a config's plan gone and the seller's
     * percentages no longer adding up, each remaining outcome is landed on exactly as often as its
     * share, and the percentages the customer is shown are those same shares.
     */
    public function test_every_roll_lands_where_the_table_says_with_a_prize_gone_and_a_total_off_100(): void
    {
        $tenant = $this->shop();
        $gone = $this->plan($tenant, active: false);
        $config = [
            'mode' => 'weighted',
            'prizes' => [10000, FairLottery::compact(FairLottery::config($gone->id, 'x')), 50000],
            'weights' => ['cash:10000' => 40, "config:{$gone->id}" => 30, 'cash:50000' => 10, 'cash:0' => 20],
        ];

        $odds = FairLottery::odds($config, fn (array $p) => LotteryScreen::available($tenant, $p));
        $total = FairLottery::total($odds);
        $this->assertSame(70, $total, 'the gone plan leaves the table');

        $hits = [];
        for ($roll = 0; $roll < $total; $roll++) {
            $prize = FairLottery::pick($odds, fn (int $t): int => $roll);
            $hits[FairLottery::key($prize)] = ($hits[FairLottery::key($prize)] ?? 0) + 1;
        }
        $this->assertSame(['cash:10000' => 40, 'cash:50000' => 10, 'cash:0' => 20], $hits);
        $this->assertArrayNotHasKey("config:{$gone->id}", $hits, 'a prize that cannot be built is never drawn');

        $chances = FairLottery::chances($odds);
        $this->assertEqualsWithDelta(100.0, array_sum($chances), 0.0001);
        $this->assertEqualsWithDelta(40 / 70 * 100, $chances[0], 0.0001);
    }

    public function test_a_single_weighted_prize_with_no_blank_share_always_pays(): void
    {
        $tenant = $this->shop(['enabled' => true, 'mode' => 'weighted', 'prizes' => [10000], 'weights' => ['cash:10000' => 5]]);

        $screen = $this->tap($tenant, 'menu:lottery', self::CUSTOMER);
        $this->assertStringNotContainsString('٪', $screen, 'the odds stay with the seller, certain or not');

        $this->tap($tenant, 'lotteryspin', self::CUSTOMER);
        $this->assertSame(10000, (int) BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first()->wallet_balance);
    }

    public function test_a_wheel_whose_only_share_is_the_blank_says_there_is_nothing_to_win(): void
    {
        $tenant = $this->shop(['enabled' => true, 'mode' => 'weighted', 'prizes' => [70000], 'weights' => ['cash:70000' => 0, 'cash:0' => 100]]);

        $screen = $this->tap($tenant, 'menu:lottery', self::CUSTOMER);

        $this->assertStringContainsString('هنوز جایزه‌ای روی گردونه نیست', $screen, 'no promise the draw cannot keep');
        $this->assertStringNotContainsString('۷۰,۰۰۰', $screen);
    }

    public function test_an_all_zero_weighted_wheel_pays_the_blank_and_shows_no_prize(): void
    {
        $tenant = $this->shop(['enabled' => true, 'mode' => 'weighted', 'prizes' => [10000, 50000], 'weights' => []]);

        $screen = $this->tap($tenant, 'menu:lottery', self::CUSTOMER);
        $this->assertStringNotContainsString('۵۰,۰۰۰', $screen);

        $spin = $this->tap($tenant, 'lotteryspin', self::CUSTOMER);
        $this->assertStringContainsString('برنده نشدید', $spin);
        $this->assertSame(0, (int) BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first()->wallet_balance);
    }

    // ── a reseller's sub-bot ────────────────────────────────────────────

    public function test_a_resellers_bot_spins_the_parents_wheel_and_its_config_is_built_on_the_resellers_shop(): void
    {
        Bus::fake([ProvisionAccountJob::class]);
        $parent = $this->shop([], 'wparent');
        $plan = $this->plan($parent);
        $parent->update(['branding' => array_merge($parent->branding, ['lottery' => [
            'enabled' => true, 'prizes' => [FairLottery::compact(FairLottery::config($plan->id, $plan->name))],
        ]])]);
        // The sub-bot's own (stale) settings are not the wheel its customers spin.
        $sub = $this->shop(['enabled' => false], 'wsub', ['type' => 'reseller', 'parent_tenant_id' => $parent->id]);

        // The sub-bot's own wheel is off, so an open wheel with a prize on it can only be the parent's.
        $screen = $this->tap($sub, 'menu:lottery', self::CUSTOMER);
        $this->assertStringContainsString('ممکن است جایزه ببرید', $screen);
        $this->assertStringNotContainsString('۵۰ گیگ', $screen, 'and its prize is not listed');

        $this->tap($sub, 'lotteryspin', self::CUSTOMER);

        $customer = BotUser::where('tenant_id', $sub->id)->where('telegram_id', self::CUSTOMER)->first();
        $order = Order::where('bot_user_id', $customer->id)->sole();
        $this->assertSame($sub->id, (int) $order->tenant_id, 'the customer\'s own shop');
        $this->assertSame($plan->id, (int) $order->plan_id, 'the parent\'s plan');
        $this->assertSame(['paid', 0, true], [$order->status, (int) $order->amount, $order->meta['wheel_prize']]);
        $this->assertNotNull($customer->last_lottery_spin_at);
        $this->assertNull(BotUser::where('tenant_id', $parent->id)->where('telegram_id', self::CUSTOMER)->first()->last_lottery_spin_at, 'the cooldown is the sub-bot customer\'s');
        Bus::assertDispatched(ProvisionAccountJob::class, fn ($job) => $job->orderId === $order->id);

        // A plan the parent switches off leaves the sub-bot's wheel too — and a spin costs nothing.
        $plan->update(['is_active' => false]);
        $customer->forceFill(['last_lottery_spin_at' => null, 'meta' => []])->save();
        $refused = $this->tap($sub, 'lotteryspin', self::CUSTOMER);
        $this->assertSame(1, Order::where('bot_user_id', $customer->id)->count());
        $this->assertStringContainsString('برنده نشدید', $refused, 'an empty table pays the blank');
    }

    /**
     * One person, one spin per cooldown — across the whole shop family.
     *
     * The wheel a reseller's bot shows IS the parent's (same prizes, same cooldown setting), but the
     * cooldown was read off the bot_users row of the bot being tapped, and the same Telegram account
     * has a separate row in every bot of the family. So the parent's bot and each sub-bot were a
     * fresh spin each: a shop with three resellers paid its wheel out four times per cooldown to one
     * person. The same hole TrialPolicy and GiftClaim close by counting on the Telegram id.
     */
    public function test_the_cooldown_spans_the_shop_family_not_the_bot_being_tapped(): void
    {
        $parent = $this->shop(['enabled' => true, 'mode' => 'weighted', 'prizes' => [10000], 'weights' => ['cash:10000' => 1]], 'wfam');
        $sub = $this->shop(['enabled' => false], 'wfamsub', ['type' => 'reseller', 'parent_tenant_id' => $parent->id]);

        $this->tap($parent, 'lotteryspin', self::CUSTOMER);
        $this->assertSame(10000, (int) BotUser::where('tenant_id', $parent->id)->where('telegram_id', self::CUSTOMER)->first()->wallet_balance);

        $second = $this->tap($sub, 'lotteryspin', self::CUSTOMER);
        $subCustomer = BotUser::where('tenant_id', $sub->id)->where('telegram_id', self::CUSTOMER)->first();
        $this->assertSame(0, (int) $subCustomer->wallet_balance, 'the sub-bot is not a second spin');
        $this->assertNull($subCustomer->last_lottery_spin_at);
        $this->assertStringContainsString('قبلاً چرخانده‌اید', $second);
        $this->assertStringContainsString('نوبت بعدی شما', $this->tap($sub, 'menu:lottery', self::CUSTOMER), 'and its wheel says when the next one is');

        // …and the other way round once the cooldown is over: a spin in the sub-bot closes the parent's.
        $this->travel(25)->hours();
        $this->tap($sub, 'lotteryspin', self::CUSTOMER);
        $this->assertSame(10000, (int) $subCustomer->fresh()->wallet_balance);
        $this->tap($parent, 'lotteryspin', self::CUSTOMER);
        $this->assertSame(10000, (int) BotUser::where('tenant_id', $parent->id)->where('telegram_id', self::CUSTOMER)->first()->wallet_balance);
    }

    // ── a won config the panel refuses ──────────────────────────────────

    public function test_a_won_config_the_panel_refuses_is_retried_into_one_service_and_one_report(): void
    {
        $sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $sender);
        TelegramSender::flushBots();

        try {
            $tenant = $this->shop([], 'wfail');
            $tenant->update(['branding' => array_merge($tenant->branding, ['notify_channels' => [
                'reports' => ['chat_id' => -100700, 'title' => 'R'], 'ops' => ['chat_id' => -100800, 'title' => 'O'],
            ]])]);
            $order = $this->prizeOrder($tenant);

            $this->app->instance(PanelAdapterFactory::class, new FailingPanelAdapterFactory);
            $job = new ProvisionAccountJob($order->id);
            try {
                $job->handle(app(ProvisioningService::class));
                $this->fail('the panel refused');
            } catch (Throwable $e) {
                $job->failed($e);
            }

            $this->assertSame('failed', $order->fresh()->status);
            $this->assertStringNotContainsString('جایزهٔ سرویس ساخته شد', $this->sent($sender), 'no report for a service that does not exist');
            $toCustomer = $this->sent($sender, self::CUSTOMER);
            $this->assertStringContainsString('تلاش مجدد', $toCustomer);
            // The winner paid nothing — «your payment is safe» is about money that does not exist.
            $this->assertStringNotContainsString('مبلغ پرداختی', $toCustomer);

            // The panel is back; the retry builds it once and reports it once.
            $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
            (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));
            (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class)); // a duplicate delivery

            $this->assertSame('active', $order->fresh()->status);
            $this->assertSame(1, Account::where('order_id', $order->id)->count(), 'one service, not one per delivery');
            $this->assertSame(1, substr_count($this->sent($sender, -100700), 'جایزهٔ سرویس ساخته شد'));
        } finally {
            BotFactory::fakeUsing(null);
        }
    }

    // ── harness ─────────────────────────────────────────────────────────

    private function prizeOrder(Tenant $tenant): Order
    {
        $plan = $this->plan($tenant);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $plan->locations()->attach($location->id);
        $winner = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first();

        return Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $winner->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT', 'meta' => ['wheel_prize' => true],
        ]);
    }

    private function sent(Nutgram $sender, ?int $chatId = null): string
    {
        $out = '';
        foreach ($sender->getRequestHistory() as $r) {
            $body = TelegramRequests::decode($r['request'] ?? null) ?: [];
            if ($chatId === null || (int) ($body['chat_id'] ?? 0) === $chatId) {
                $out .= ($body['text'] ?? '')."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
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
                $out .= json_encode(TelegramRequests::decode($r['request']), JSON_UNESCAPED_UNICODE)."\n";
            }
        }

        return $out;
    }
}
