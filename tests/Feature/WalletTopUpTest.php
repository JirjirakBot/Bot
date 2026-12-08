<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\WalletScreen;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\PaymentReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Topping the wallet up by any amount, not just one of five round ones.
 *
 * The presets are a convenience and were being read as the offer: a customer topping up to cover one
 * specific invoice — 247,000 for a plan plus its location surcharge — had to choose 500,000 and leave
 * the difference sitting in a wallet they may never spend. Every other amount field in this bot has a
 * «دلخواه» twin; this one, on the screen that takes money, did not.
 *
 * The refusals matter as much as the happy path. `Num::intOrNull` is the difference between «۵۰ هزار»
 * and «50000»: the first contains no parsable amount, and casting it would mint a 0-toman top-up order
 * with a payment button under it.
 */
class WalletTopUpTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 6100;

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'topup', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:TOP', 'bot_username' => 'topbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
            // A card to pay into: card-to-card is only offered when the shop has an active card.
            'payment_config' => ['card' => ['cards' => [['number' => '6037991122334455', 'holder' => 'Shop']]]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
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

    // ── the menu ─────────────────────────────────────────────────────────

    public function test_the_amount_menu_offers_a_custom_amount_beside_the_presets(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'wallet:topup');

        $this->assertStringContainsString('wallet:charge:100000', $body, 'the presets stay');
        $this->assertStringContainsString('wallet:chargecustom', $body);
        $this->assertStringContainsString('مبلغ دلخواه', $body);
    }

    public function test_asking_for_a_custom_amount_states_the_limits_and_arms_the_step(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'wallet:chargecustom');

        $this->assertStringContainsString('10,000', $body);
        $this->assertStringContainsString('50,000,000', $body);
        $this->assertSame('topupamount', $this->customer($tenant)->meta['awaiting'] ?? null);
        $this->assertSame(0, Order::count(), 'asking is not charging');
    }

    // ── the amount ───────────────────────────────────────────────────────

    public function test_a_typed_amount_becomes_a_top_up_of_exactly_that(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'wallet:chargecustom');

        $body = $this->type($tenant, '247000');

        $order = Order::firstOrFail();
        $this->assertSame('topup', $order->type);
        $this->assertSame(247000, (int) $order->amount);
        $this->assertTrue((bool) $order->meta['wallet_topup']);
        $this->assertStringContainsString('247,000', $body, 'and the buyer is shown the figure they typed');
        $this->assertStringContainsString('pay:'.$order->id, $body, 'with the payment rails under it');
        $this->assertNull($this->customer($tenant)->meta['awaiting'] ?? null, 'the step is done');
    }

    public function test_persian_digits_are_read_as_the_number_they_are(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'wallet:chargecustom');

        $this->type($tenant, '۲۴۷,۰۰۰');

        $this->assertSame(247000, (int) Order::firstOrFail()->amount);
    }

    public function test_something_that_is_not_a_number_is_refused_rather_than_read_as_zero(): void
    {
        // A 0-toman top-up order is an invoice for nothing with a payment button under it.
        $tenant = $this->shop();
        $this->tap($tenant, 'wallet:chargecustom');

        $body = $this->type($tenant, 'پنجاه هزار');

        $this->assertSame(0, Order::count());
        $this->assertStringContainsString('نامعتبر', $body);
        $this->assertSame('topupamount', $this->customer($tenant)->meta['awaiting'] ?? null, 'the step stays open');
    }

    public function test_an_amount_outside_the_limits_is_refused(): void
    {
        $tenant = $this->shop();

        foreach (['500', '90000000'] as $bad) {
            $this->tap($tenant, 'wallet:chargecustom');
            $this->type($tenant, $bad);
        }

        $this->assertSame(0, Order::count());
    }

    public function test_a_forged_preset_callback_is_refused_too(): void
    {
        // `wallet:charge:{amount}` is a string in a message on somebody's phone; the floor and the
        // ceiling are checked on the action, not only in the keyboard that drew it.
        $tenant = $this->shop();

        $this->tap($tenant, 'wallet:charge:1');
        $this->tap($tenant, 'wallet:charge:99999999999');

        $this->assertSame(0, Order::count());
    }

    public function test_a_preset_still_charges_what_it_says(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'wallet:charge:'.WalletScreen::PRESETS[1]);

        $this->assertSame(WalletScreen::PRESETS[1], (int) Order::firstOrFail()->amount);
    }

    /**
     * ONE PENDING TOP-UP PER FIGURE, however many times the button is tapped.
     *
     * A customer comparing rails, or coming back to a screen they left open, minted a fresh pending
     * order every time — noise in the order list, in the abandoned-checkout sweep that then chases
     * each one, and in the reports. The hybrid top-up has always reused its own; this is the plain
     * one catching up.
     */
    public function test_tapping_the_same_amount_again_reuses_the_pending_order(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'wallet:charge:'.WalletScreen::PRESETS[1]);
        $this->tap($tenant, 'wallet:charge:'.WalletScreen::PRESETS[1]);

        $this->assertSame(1, Order::count());

        // A DIFFERENT figure is a different purchase.
        $this->tap($tenant, 'wallet:charge:'.WalletScreen::PRESETS[2]);
        $this->assertSame(2, Order::count());
    }

    /** A top-up already paid is never reopened — the reuse only ever adopts a PENDING one. */
    public function test_a_settled_top_up_is_not_reopened_by_the_same_amount(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'wallet:charge:'.WalletScreen::PRESETS[1]);
        Order::firstOrFail()->update(['status' => 'active']);

        $this->tap($tenant, 'wallet:charge:'.WalletScreen::PRESETS[1]);

        $this->assertSame(2, Order::count());
    }

    /**
     * A top-up whose receipt is with a reviewer is not adopted either.
     *
     * The customer transferred 100,000 and sent the receipt; within the reuse window they top up the
     * same figure again. The SAME pending order came back, so the second transfer's receipt landed on
     * the order the first one was about to settle: approving the first credited the wallet and closed
     * the order, and approving the second found nothing pending — one of the two transfers simply
     * vanished from the shop's books.
     */
    public function test_a_top_up_with_a_receipt_under_review_is_not_reopened_by_the_same_amount(): void
    {
        $tenant = $this->shop();
        $amount = WalletScreen::PRESETS[1];

        $this->tap($tenant, 'wallet:charge:'.$amount);
        $first = Order::firstOrFail();
        $receiptA = $first->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => $amount, 'currency' => 'IRT',
            'status' => 'pending', 'receipt_path' => 'file-a',
        ]);

        $this->tap($tenant, 'wallet:charge:'.$amount);

        $this->assertSame(2, Order::count(), 'the second top-up was folded into the first');
        $second = Order::whereKeyNot($first->id)->firstOrFail();
        $receiptB = $second->payments()->create([
            'tenant_id' => $tenant->id, 'rail' => 'card', 'amount' => $amount, 'currency' => 'IRT',
            'status' => 'pending', 'receipt_path' => 'file-b',
        ]);

        app(PaymentReviewService::class)->approve($receiptA, 9001);
        app(PaymentReviewService::class)->approve($receiptB->fresh(), 9001);

        $this->assertSame(2 * $amount, (int) $this->customer($tenant)->fresh()->wallet_balance, 'both transfers reach the wallet');
    }

    /**
     * A HYBRID's top-up is not adopted by the wallet screen.
     *
     * It carries `then_pay_order`, which is the instruction «once this lands, pay that order with
     * it». Handing it to a customer who is simply topping up would settle somebody's half-finished
     * checkout out of a payment they made for something else.
     */
    public function test_a_hybrid_top_up_is_never_adopted_by_a_plain_charge(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);

        Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'plan_id' => null,
            'type' => 'topup', 'status' => 'pending', 'amount' => WalletScreen::PRESETS[1],
            'currency' => 'IRT',
            'meta' => ['wallet_topup' => true, 'hybrid' => true, 'then_pay_order' => 999],
        ]);

        $this->tap($tenant, 'wallet:charge:'.WalletScreen::PRESETS[1]);

        $this->assertSame(2, Order::count(), 'a fresh order rather than the hybrid one');
        $this->assertNull(Order::latest('id')->first()->meta['then_pay_order'] ?? null);
    }
}
