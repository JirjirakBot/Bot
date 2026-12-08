<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\LotteryScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Support\FairLottery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The wheel's two new abilities: a free config as a prize, and the seller's own percentages.
 *
 * «🎁 کانفیگ» is delivered as a raffle's plan prize is — a zero-toman paid order the provisioning job
 * builds — so it must never touch the wallet, a reseller's credit or anybody's commission. «🎲 حالت
 * شانسی» must leave the default wheel exactly as it was, and what the customer is shown must be
 * the table the draw reads.
 */
class WheelConfigAndOddsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 6100;

    private const CUSTOMER = 6200;

    private function shop(array $lottery = [], string $slug = 'wheel'): Tenant
    {
        $tenant = Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:W'.$slug, 'bot_username' => $slug.'bot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'lottery' => $lottery],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust']);

        return $tenant;
    }

    private function plan(Tenant $tenant, string $name = '۵۰ گیگ', bool $active = true): Plan
    {
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);

        return Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $cat->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 100000,
            'is_active' => $active, 'visibility' => 'public',
        ]);
    }

    private function lottery(Tenant $tenant): array
    {
        return $tenant->fresh()->branding['lottery'] ?? [];
    }

    // ── 🎁 کانفیگ: the admin side ──────────────────────────────────────

    public function test_an_admin_puts_a_config_prize_on_the_wheel_by_picking_a_plan(): void
    {
        $tenant = $this->shop(['enabled' => true, 'prizes' => [10000]]);
        $plan = $this->plan($tenant);

        $this->tap($tenant, 'lprizeadd');
        $picker = $this->tap($tenant, 'lprizekind:config');
        $this->assertStringContainsString("lprizeplan:{$plan->id}", $picker, 'a plan is picked, not typed');

        $this->tap($tenant, "lprizeplan:{$plan->id}");

        $prizes = $this->lottery($tenant)['prizes'];
        $this->assertSame(10000, $prizes[0]);
        $this->assertSameIgnoringKeyOrder(['kind' => 'config', 'plan_id' => $plan->id, 'name' => '۵۰ گیگ'], $prizes[1]);
    }

    public function test_another_shops_plan_and_a_repeated_plan_are_refused(): void
    {
        $tenant = $this->shop(['enabled' => true, 'prizes' => []]);
        $other = $this->shop([], 'other');
        $foreign = $this->plan($other);
        $mine = $this->plan($tenant);

        $this->tap($tenant, 'lprizekind:config');
        $body = $this->tap($tenant, "lprizeplan:{$foreign->id}");
        $this->assertStringContainsString('پیدا نشد', $body);
        $this->assertSame([], $this->lottery($tenant)['prizes']);

        $this->tap($tenant, "lprizeplan:{$mine->id}");
        $again = $this->tap($tenant, "lprizeplan:{$mine->id}");
        $this->assertStringContainsString('قبلاً', $again);
        $this->assertCount(1, $this->lottery($tenant)['prizes']);
    }

    // ── 🎁 کانفیگ: the spin ─────────────────────────────────────────────

    public function test_a_won_config_is_a_zero_toman_paid_order_and_nothing_else(): void
    {
        Bus::fake([ProvisionAccountJob::class]);
        $tenant = $this->shop(['enabled' => true]);
        $plan = $this->plan($tenant);
        $user = BotUser::where('telegram_id', self::CUSTOMER)->first();

        $result = $this->onScreenRaw(LotteryScreen::class, 'spin', $user, [FairLottery::config($plan->id, $plan->name)], 24, fn (int $total): int => 0, $tenant);

        $this->assertTrue($result['allowed']);
        $order = Order::where('bot_user_id', $user->id)->sole();
        $this->assertSame($tenant->id, (int) $order->tenant_id);
        $this->assertSame($plan->id, (int) $order->plan_id);
        $this->assertSame('paid', $order->status);
        $this->assertSame(0, (int) $order->amount);
        $this->assertTrue($order->meta['wheel_prize']);
        Bus::assertDispatched(ProvisionAccountJob::class, fn ($job) => $job->orderId === $order->id);

        // Not cash, not a coupon: the wallet is untouched and no ledger row exists.
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
        $this->assertSame(0, WalletTransaction::where('bot_user_id', $user->id)->count());

        // The spin is spent: a second tap (a double delivery) builds nothing more.
        $second = $this->onScreenRaw(LotteryScreen::class, 'spin', $user->fresh(), [FairLottery::config($plan->id)], 24, fn (int $total): int => 0, $tenant);
        $this->assertFalse($second['allowed']);
        $this->assertSame(1, Order::where('bot_user_id', $user->id)->count());
    }

    public function test_a_config_whose_plan_is_gone_leaves_the_table_and_never_costs_a_spin(): void
    {
        Bus::fake([ProvisionAccountJob::class]);
        $tenant = $this->shop(['enabled' => true]);
        $plan = $this->plan($tenant);
        $user = BotUser::where('telegram_id', self::CUSTOMER)->first();

        // Off the table the customer is shown, and the draw reads.
        $plan->update(['is_active' => false]);
        $odds = FairLottery::odds(['prizes' => [5000, FairLottery::compact(FairLottery::config($plan->id))]], fn (array $p) => LotteryScreen::available($tenant, $p));
        $this->assertCount(1, $odds);

        // And if it goes between the screen and the tap: refused BEFORE the cooldown is consumed.
        $result = $this->onScreenRaw(LotteryScreen::class, 'spin', $user, [FairLottery::config($plan->id)], 24, fn (int $total): int => 0, $tenant);

        $this->assertTrue($result['unavailable'] ?? false);
        $this->assertNull($user->fresh()->last_lottery_spin_at, 'the spin is still theirs');
        $this->assertSame(0, Order::count());
    }

    // ── 🎲 حالت شانسی ───────────────────────────────────────────────────

    public function test_turning_on_weighted_mode_starts_from_the_current_equal_odds(): void
    {
        $tenant = $this->shop(['enabled' => true, 'prizes' => [0, 10000, 50000]]);

        $this->tap($tenant, 'lotterymode');

        $config = $this->lottery($tenant);
        $this->assertSame(FairLottery::WEIGHTED, $config['mode']);
        $this->assertSame(['cash:0' => 34, 'cash:10000' => 33, 'cash:50000' => 33], $config['weights']);

        // Off again: the percentages are kept for next time, and the wheel is equal once more.
        $this->tap($tenant, 'lotterymode');
        $this->assertSame(FairLottery::EQUAL, $this->lottery($tenant)['mode']);
        $this->assertSame(34, $this->lottery($tenant)['weights']['cash:0']);
    }

    public function test_a_new_prize_on_a_weighted_wheel_asks_its_percentage_with_persian_digits(): void
    {
        $tenant = $this->shop(['enabled' => true, 'mode' => 'weighted', 'prizes' => [10000], 'weights' => ['cash:10000' => 60]]);

        $this->tap($tenant, 'lprizeadd');
        $this->tap($tenant, 'lprizekind:cash');
        $this->type($tenant, '50000');
        $this->assertSame('lprizepct', $this->awaiting(), 'the share is its own step');
        $this->assertSame([10000], $this->lottery($tenant)['prizes'], 'nothing stored before the share is known');

        $refused = $this->type($tenant, '۱۵۰');
        $this->assertStringContainsString('۰ تا ۱۰۰', $refused);
        $this->assertSame('lprizepct', $this->awaiting(), 'a bad share re-arms the step');

        $done = $this->type($tenant, '۴۰');

        $config = $this->lottery($tenant);
        $this->assertSame([10000, 50000], $config['prizes']);
        $this->assertSame(40, $config['weights']['cash:50000']);
        $this->assertStringContainsString('۱۰۰٪', $done, 'the admin is told the total now adds up');
    }

    public function test_a_rows_share_and_the_blank_share_are_edited_and_a_bad_total_is_explained(): void
    {
        $tenant = $this->shop(['enabled' => true, 'mode' => 'weighted', 'prizes' => [10000, 50000], 'weights' => ['cash:10000' => 70, 'cash:50000' => 30]]);

        $list = $this->tap($tenant, 'lotteryprizes');
        $this->assertStringContainsString('lprizewt:'.FairLottery::id(FairLottery::cash(50000)), $list);
        $this->assertStringContainsString('lprizewt:'.FairLottery::id(FairLottery::cash(0)), $list, 'the «پوچ» share has its own row');

        $this->tap($tenant, 'lprizewt:'.FairLottery::id(FairLottery::cash(0)));
        $body = $this->type($tenant, '20');

        $this->assertSame(20, $this->lottery($tenant)['weights']['cash:0']);
        $this->assertStringContainsString('۱۲۰٪', $body, 'a total that is not 100 is named');
        $this->assertStringContainsString('به نسبت', $body, 'and what happens meanwhile is said');
    }

    /** The odds are the seller's: the customer sees no prize list and no percentage, only the spin. */
    public function test_the_customer_sees_neither_the_prizes_nor_their_chances(): void
    {
        $tenant = $this->shop(['enabled' => true, 'mode' => 'weighted', 'prizes' => [10000, 50000], 'weights' => ['cash:10000' => 70, 'cash:50000' => 10, 'cash:0' => 20]]);

        $screen = $this->tap($tenant, 'menu:lottery', self::CUSTOMER);

        $this->assertStringNotContainsString('٪', $screen, 'no chance is shown');
        $this->assertStringNotContainsString('۱۰,۰۰۰', $screen, 'no prize is listed');
        $this->assertStringNotContainsString('۵۰,۰۰۰', $screen, 'no prize is listed');
        $this->assertStringContainsString('ممکن است جایزه ببرید', $screen);
        $this->assertStringContainsString('lotteryspin', $screen);
        $this->assertNull(BotUser::where('telegram_id', self::CUSTOMER)->first()->last_lottery_spin_at, 'looking is not spinning');
    }

    public function test_the_default_wheel_shows_no_odds_and_still_pays(): void
    {
        $tenant = $this->shop(['enabled' => true, 'prizes' => [0, 10000, 20000, 50000]]);

        $screen = $this->tap($tenant, 'menu:lottery', self::CUSTOMER);
        $this->assertStringNotContainsString('٪', $screen);

        $this->tap($tenant, 'lotteryspin', self::CUSTOMER);
        $this->assertNotNull(BotUser::where('telegram_id', self::CUSTOMER)->first()->last_lottery_spin_at);
    }

    public function test_a_weighted_spin_draws_by_the_percentages(): void
    {
        $tenant = $this->shop(['enabled' => true]);
        $user = BotUser::where('telegram_id', self::CUSTOMER)->first();
        $config = ['prizes' => [10000, 50000], 'mode' => 'weighted', 'weights' => ['cash:10000' => 90, 'cash:50000' => 10]];

        // Rolls 0..89 are the first prize, 90..99 the second.
        $result = $this->onScreenRaw(LotteryScreen::class, 'spin', $user, [], 24, fn (int $total): int => $total - 1, $tenant, FairLottery::odds($config));

        $this->assertSame(50000, $result['prize']['amount']);
        $this->assertSame(50000, (int) $user->fresh()->wallet_balance);
    }

    public function test_the_mode_switch_and_shares_are_admin_only(): void
    {
        $tenant = $this->shop(['enabled' => true, 'prizes' => [10000]]);

        $this->tap($tenant, 'lotterymode', self::CUSTOMER);

        $this->assertArrayNotHasKey('mode', $this->lottery($tenant));
    }

    // ── harness ─────────────────────────────────────────────────────────

    private function awaiting(): ?string
    {
        return BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->send($tenant, [
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->send($tenant, [
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'text' => $text,
            ],
        ]);
    }

    private function send(Tenant $tenant, array $update): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $update, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= json_encode(TelegramRequests::decode($r['request']), JSON_UNESCAPED_UNICODE)."\n";
            }
        }

        return $out;
    }

    public function test_the_spin_names_the_prize_that_was_won(): void
    {
        $tenant = $this->shop(['enabled' => true, 'prizes' => [10000]]);

        $spin = $this->tap($tenant, 'lotteryspin', self::CUSTOMER);

        $this->assertStringContainsString('بردید', $spin);
        $this->assertStringContainsString(FairLottery::label(FairLottery::cash(10000)), $spin);
        $this->assertStringNotContainsString('برنده نشدید', $spin);
    }

    public function test_a_discount_prize_is_not_named_on_the_customer_screen(): void
    {
        $tenant = $this->shop(['enabled' => true, 'prizes' => [FairLottery::compact(FairLottery::discount('percent', 30, 7))]]);

        $screen = $this->tap($tenant, 'menu:lottery', self::CUSTOMER);

        $this->assertStringContainsString('ممکن است جایزه ببرید', $screen);
        $this->assertStringNotContainsString('٪', $screen);
        $this->assertStringNotContainsString('کد تخفیف', $screen);
        $this->assertStringNotContainsString('۳۰', $screen);
    }
}
