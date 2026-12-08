<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\LotteryScreen;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Tenant;
use App\Support\OrderPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A wheel prize code belongs to the customer who won it, and to an order worth winning it for.
 *
 * Found on a live shop: one person ran a dozen accounts, spun the wheel on each, and
 * typed every won code into the invoices of the one account that held the service — four 30-day
 * add-days orders paid in ten minutes with four 30,000-toman codes, two of them won by other accounts.
 * Two things made that work, and each gets its tests here:
 *
 *   • «one code for one person» was only `max_uses = 1`, which caps how often a code is used and says
 *     nothing about who uses it;
 *   • a prize the size of the shop's cheapest order IS that order, free, every time it is won.
 *
 * The codes are applied the way a customer applies them — typed into the armed «کد تخفیف دارم» step —
 * so the refusal is the one the customer reads, not a method's return value.
 */
class LotteryPrizeCodeOwnerTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7100;

    private const WINNER = 7101;

    private const OTHER = 7102;

    private function shop(array $lottery = []): Tenant
    {
        return Tenant::create([
            'slug' => 'wheel-owner', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:WO', 'bot_username' => 'wheelownerbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'lottery' => array_merge(['enabled' => true], $lottery)],
        ]);
    }

    private function customer(Tenant $tenant, int $telegramId): BotUser
    {
        return BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $telegramId, 'first_name' => 'C']);
    }

    /** Spin a wheel whose only prize is a fixed code, as the winner. */
    private function win(Tenant $tenant, BotUser $winner, int $value = 30000): DiscountCode
    {
        $result = $this->onScreenRaw(
            LotteryScreen::class,
            'spin',
            $winner,
            [['kind' => 'discount', 'type' => 'fixed', 'value' => $value, 'days' => 7]],
            24,
            fn (int $count): int => 0,
            $tenant,
        );

        $this->assertTrue($result['allowed']);
        $this->assertNotNull($result['code']);

        return $result['code'];
    }

    /** A 30-day add-days invoice — the order the farm made free — or any other amount. */
    private function invoice(Tenant $tenant, BotUser $buyer, int $amount = 30000): Order
    {
        return Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'type' => 'topup', 'status' => 'pending',
            'amount' => $amount, 'currency' => 'IRT', 'meta' => ['add_days' => 30],
        ]);
    }

    /** Type the code into the invoice, exactly as the customer does. @return array{0:Order,1:string} */
    private function typeCode(Tenant $tenant, BotUser $buyer, Order $order, string $code): array
    {
        $buyer->update(['meta' => array_merge($buyer->fresh()->meta ?? [], ['awaiting' => "discount:{$order->id}"])]);

        return [$order, $this->send($tenant, (int) $buyer->telegram_id, ['text' => $code])];
    }

    /** @param array<string,mixed> $payload a `text` for a typed message, a `data` for a tapped button */
    private function send(Tenant $tenant, int $from, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $message = [
            'message_id' => 5, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'U'],
        ];
        $bot->processUpdate($hydrator->hydrate(isset($payload['data'])
            ? ['update_id' => random_int(1000, 99999), 'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $payload['data'],
                'from' => $message['from'], 'message' => $message,
            ]]
            : ['update_id' => random_int(1000, 99999), 'message' => $message + ['text' => $payload['text']]],
            Update::class));

        $said = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $said .= TelegramRequests::raw($call['request'])."\n";
            }
        }

        return $said;
    }

    // ── Whose code it is ────────────────────────────────────────────────────────────────────

    public function test_a_won_code_names_its_winner(): void
    {
        $tenant = $this->shop();
        $winner = $this->customer($tenant, self::WINNER);

        $code = $this->win($tenant, $winner);

        $this->assertSame(self::WINNER, (int) $code->fresh()->owner_telegram_id);
    }

    public function test_another_account_cannot_spend_a_code_it_did_not_win(): void
    {
        $tenant = $this->shop();
        $code = $this->win($tenant, $this->customer($tenant, self::WINNER));
        $other = $this->customer($tenant, self::OTHER);
        $order = $this->invoice($tenant, $other);

        [, $said] = $this->typeCode($tenant, $other, $order, $code->code);

        $this->assertStringContainsString('برای کاربر دیگری صادر شده است', $said);
        $order->refresh();
        $this->assertNull($order->discount_code, 'the invoice carries no code');
        $this->assertSame(30000, (int) $order->amount, 'and nothing came off its total');
        $this->assertSame(0, (int) $code->fresh()->used_count, 'the refusal spent no use — the winner can still have it');
    }

    public function test_the_winner_spends_their_own_code(): void
    {
        $tenant = $this->shop();
        $winner = $this->customer($tenant, self::WINNER);
        $code = $this->win($tenant, $winner, 10000);
        $order = $this->invoice($tenant, $winner);

        $this->typeCode($tenant, $winner, $order, $code->code);

        $order->refresh();
        $this->assertSame($code->code, $order->discount_code);
        $this->assertSame(20000, (int) $order->amount);
    }

    /**
     * The same question is asked again when the invoice is charged (OrderPricing::reprice), so a code
     * that reached an invoice it does not belong to takes nothing off it there either.
     */
    public function test_a_code_on_somebody_elses_invoice_takes_nothing_off_at_the_charge(): void
    {
        $tenant = $this->shop();
        $code = $this->win($tenant, $this->customer($tenant, self::WINNER));
        $other = $this->customer($tenant, self::OTHER);
        $order = $this->invoice($tenant, $other);
        $order->update(['discount_code' => $code->code, 'meta' => array_merge($order->meta, ['discount_id' => $code->id])]);

        $this->assertNotNull($code->scopeRefusal($order->fresh()));
        [$amount] = OrderPricing::reprice($order->fresh(), 30000, $order->fresh()->meta);

        $this->assertSame(30000, $amount);
    }

    /** A code nobody was named on is what it always was: anybody holding it may spend it. */
    public function test_a_code_with_no_owner_is_still_anybodys(): void
    {
        $tenant = $this->shop();
        $buyer = $this->customer($tenant, self::OTHER);
        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'OPEN10', 'type' => 'fixed', 'value' => 10000, 'is_active' => true,
        ]);
        $order = $this->invoice($tenant, $buyer);

        $this->typeCode($tenant, $buyer, $order, $code->code);

        $this->assertSame(20000, (int) $order->fresh()->amount);
    }

    /**
     * A person is one Telegram account and several rows: one in the seller's bot, one in each
     * reseller's. The code lives on the seller, and it is theirs in every one of those bots — but
     * still nobody else's.
     */
    public function test_the_winner_keeps_their_code_across_the_shops_family_of_bots(): void
    {
        $parent = $this->shop();
        $sub = Tenant::create([
            'slug' => 'wheel-owner-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $parent->id, 'currency' => 'IRT', 'bot_token' => '1:WOS', 'bot_username' => 'wheelownersubbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::ADMIN]],
        ]);
        $inSub = $this->customer($sub, self::WINNER);

        // Won in the reseller's bot: minted on the seller, named for the person.
        $code = $this->win($parent, $inSub);
        $this->assertSame($parent->id, (int) $code->tenant_id);
        $this->assertSame(self::WINNER, (int) $code->fresh()->owner_telegram_id);

        $this->assertNull($code->scopeRefusal($this->invoice($sub, $inSub)), 'where they won it');
        $this->assertNull($code->scopeRefusal($this->invoice($parent, $this->customer($parent, self::WINNER))), "and in the seller's own bot");
        $this->assertSame(
            'این کد تخفیف برای کاربر دیگری صادر شده است.',
            $code->scopeRefusal($this->invoice($sub, $this->customer($sub, self::OTHER))),
            'somebody else in the same bot is still somebody else',
        );
    }

    /** The seller's card for the code says whose it is — every other line on it reads «no restriction». */
    public function test_the_sellers_card_for_a_personal_code_names_its_customer(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, self::ADMIN);
        $code = $this->win($tenant, $this->customer($tenant, self::WINNER));

        $card = $this->send($tenant, self::ADMIN, ['data' => 'disc:'.$code->id]);

        $this->assertStringContainsString('فقط برای مشتری با شناسهٔ تلگرام '.self::WINNER, $card);
    }

    // ── What it may be spent on ─────────────────────────────────────────────────────────────

    public function test_a_wheel_with_no_minimum_mints_a_code_with_none(): void
    {
        $tenant = $this->shop();

        $code = $this->win($tenant, $this->customer($tenant, self::WINNER));

        $this->assertNull($code->fresh()->min_amount);
    }

    public function test_the_wheels_minimum_order_rides_on_every_code_it_mints(): void
    {
        $tenant = $this->shop(['code_min_order' => 100000]);
        $winner = $this->customer($tenant, self::WINNER);

        $code = $this->win($tenant, $winner);
        $this->assertSame(100000, (int) $code->fresh()->min_amount);

        // The order the farm made free: 30 days for 30,000, paid with a 30,000 prize.
        $small = $this->invoice($tenant, $winner, 30000);
        [, $said] = $this->typeCode($tenant, $winner, $small, $code->code);
        $this->assertStringContainsString('حداقل مبلغ خرید برای این کد 100,000 تومان است', $said);
        $this->assertSame(30000, (int) $small->fresh()->amount);

        // An order the shop meant the prize for.
        $large = $this->invoice($tenant, $winner, 150000);
        $this->typeCode($tenant, $winner, $large, $code->code);
        $this->assertSame(120000, (int) $large->fresh()->amount);
    }

    // ── The seller's switch ─────────────────────────────────────────────────────────────────

    public function test_the_admin_sets_and_clears_the_minimum_order(): void
    {
        $tenant = $this->shop();
        $admin = $this->customer($tenant, self::ADMIN);

        $card = $this->send($tenant, self::ADMIN, ['data' => 'admin:lottery']);
        $this->assertStringContainsString('lotterymin', $card);
        $this->assertStringContainsString('بدون حداقل سفارش', $card);

        $this->send($tenant, self::ADMIN, ['data' => 'lotterymin']);
        $this->assertSame('lotterymin', $admin->fresh()->meta['awaiting'], 'the step is armed for the reply');

        $this->send($tenant, self::ADMIN, ['text' => '۱۰۰٬۰۰۰']);
        $this->assertSame(100000, $tenant->fresh()->branding['lottery']['code_min_order']);
        $this->assertTrue($tenant->fresh()->branding['lottery']['enabled'], 'the rest of the wheel is untouched');
        $this->assertStringContainsString('100,000', $this->send($tenant, self::ADMIN, ['data' => 'admin:lottery']));

        $this->send($tenant, self::ADMIN, ['data' => 'lotterymin']);
        $this->send($tenant, self::ADMIN, ['text' => '0']);
        $this->assertArrayNotHasKey('code_min_order', $tenant->fresh()->branding['lottery']);
    }

    public function test_cancelling_the_prompt_returns_to_the_wheel_and_saves_nothing(): void
    {
        $tenant = $this->shop(['code_min_order' => 50000]);
        $admin = $this->customer($tenant, self::ADMIN);

        $this->send($tenant, self::ADMIN, ['data' => 'lotterymin']);
        $back = $this->send($tenant, self::ADMIN, ['data' => 'cancel']);

        $this->assertNull($admin->fresh()->meta['awaiting'] ?? null);
        $this->assertStringContainsString('تنظیم گردونه شانس', $back, 'back on the wheel, not on the main menu');
        $this->assertSame(50000, $tenant->fresh()->branding['lottery']['code_min_order']);
    }

    public function test_an_answer_that_is_not_an_amount_asks_again_and_saves_nothing(): void
    {
        $tenant = $this->shop();
        $admin = $this->customer($tenant, self::ADMIN);

        $this->send($tenant, self::ADMIN, ['data' => 'lotterymin']);
        $said = $this->send($tenant, self::ADMIN, ['text' => 'صد هزار']);

        $this->assertStringContainsString('یک مبلغ معتبر', $said);
        $this->assertSame('lotterymin', $admin->fresh()->meta['awaiting'], 'still armed — the prompt on screen is still true');
        $this->assertArrayNotHasKey('code_min_order', $tenant->fresh()->branding['lottery']);
    }

    public function test_a_customer_cannot_set_the_minimum_order(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, self::ADMIN);
        $customer = $this->customer($tenant, self::OTHER);

        $this->send($tenant, self::OTHER, ['data' => 'lotterymin']);
        $this->assertNotSame('lotterymin', $customer->fresh()->meta['awaiting'] ?? null);

        // Even with the step forced onto them, the typed answer is not the owner's.
        $customer->update(['meta' => ['awaiting' => 'lotterymin']]);
        $this->send($tenant, self::OTHER, ['text' => '5000']);
        $this->assertArrayNotHasKey('code_min_order', $tenant->fresh()->branding['lottery']);
    }
}
