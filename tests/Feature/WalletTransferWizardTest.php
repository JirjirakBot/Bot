<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🔄 انتقال موجودی» — the two-step wizard in front of WalletService::transfer.
 *
 * The money itself is well covered: CommerceTest proves the balances move, MoneyIntegrityTest proves
 * a failed receiving leg rolls the sender back whole, NotificationsTest proves the recipient hears
 * about it. None of that is reachable by a customer without these two steps, and neither step had a
 * test — so every way the wizard can be answered wrongly was unexercised.
 *
 * Wrong answers are most of the traffic here. The step asks for a bare numeric Telegram id, which is
 * a thing customers mistype, paste with an @ in front of, or send as «۵۰ هزار» when the second step
 * wanted a number. Each of those must RE-ASK — a wizard that dies on a typo leaves the customer on a
 * dead screen with their money still in their own wallet and no idea why, and «بعد از انتقال پولم گم
 * شد» is the ticket that follows.
 */
class WalletTransferWizardTest extends TestCase
{
    use RefreshDatabase;

    private const SENDER = 3101;

    private const RECIPIENT = 3102;

    private const BROKE = 3103;

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'wt', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:WT', 'bot_username' => 'wtbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [1], 'transfer_limits' => ['enabled' => true]],
        ]);
        $sender = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::SENDER, 'first_name' => 'Ali']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::RECIPIENT, 'first_name' => 'Sara']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BROKE, 'first_name' => 'Empty']);

        // `wallet_balance` is guarded on purpose — money only moves through WalletService — so the
        // sender is funded the way the shop would fund them, not by mass assignment.
        app(WalletService::class)->credit($sender, 100000, 'topup');

        return $tenant;
    }

    private function user(Tenant $tenant, int $telegramId): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $telegramId)->firstOrFail();
    }

    private function awaiting(Tenant $tenant, int $telegramId = self::SENDER): ?string
    {
        return $this->user($tenant, $telegramId)->meta['awaiting'] ?? null;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::SENDER): string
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

    private function type(Tenant $tenant, string $text, int $from = self::SENDER): string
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
            Update::class,
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── step one: who ───────────────────────────────────────────────────

    public function test_opening_the_transfer_asks_for_the_recipients_id(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'wallet:transfer');

        $this->assertStringContainsString('شناسهٔ عددی تلگرام گیرنده', $body);
        $this->assertSame('transferto', $this->awaiting($tenant));
    }

    /**
     * An empty wallet has nothing to send, and the wizard must not open on one.
     *
     * Not a nicety: the second step would take a figure, fail against the balance, and re-ask —
     * three screens to tell somebody what the first tap already knew.
     */
    public function test_a_customer_with_no_balance_is_stopped_at_the_button(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'wallet:transfer', from: self::BROKE);

        $this->assertStringContainsString('کافی نیست', $body);
        $this->assertNull($this->awaiting($tenant, self::BROKE), 'and no step is left armed behind it');
    }

    public function test_an_id_that_belongs_to_nobody_is_asked_for_again(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'wallet:transfer');

        $body = $this->type($tenant, '999888777');

        $this->assertStringContainsString('کاربری با این آیدی در ربات یافت نشد', $body);
        $this->assertSame('transferto', $this->awaiting($tenant), 'the step stays armed so they can correct it');
    }

    public function test_sending_to_yourself_is_refused_and_asked_again(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'wallet:transfer');

        $body = $this->type($tenant, (string) self::SENDER);

        $this->assertStringContainsString('انتقال به کیف پول خودتان', $body);
        $this->assertSame('transferto', $this->awaiting($tenant));
    }

    /** A customer in ANOTHER shop's bot is not a recipient here, however real their id is. */
    public function test_an_id_from_another_shop_is_not_found(): void
    {
        $tenant = $this->shop();
        $other = Tenant::create([
            'slug' => 'wt2', 'name' => 'Other', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:WT2', 'bot_username' => 'wt2bot',
        ]);
        BotUser::create(['tenant_id' => $other->id, 'telegram_id' => 4444, 'first_name' => 'Foreign']);

        $this->tap($tenant, 'wallet:transfer');
        $body = $this->type($tenant, '4444');

        $this->assertStringContainsString('یافت نشد', $body);
        $this->assertSame('transferto', $this->awaiting($tenant));
    }

    public function test_a_found_recipient_is_named_back_and_the_amount_is_asked_for(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'wallet:transfer');

        $body = $this->type($tenant, (string) self::RECIPIENT);

        $recipient = $this->user($tenant, self::RECIPIENT);
        $this->assertSame("transferamt:{$recipient->id}", $this->awaiting($tenant));
        $this->assertStringContainsString('Sara', $body, 'the sender sees who they are about to pay');
        $this->assertStringContainsString('100,000', $body, 'and what they have to send');
    }

    // ── step two: how much ──────────────────────────────────────────────

    private function armAmount(Tenant $tenant): void
    {
        $this->tap($tenant, 'wallet:transfer');
        $this->type($tenant, (string) self::RECIPIENT);
    }

    /** The typed amount is shown back, and nothing has moved until the confirm is tapped. */
    public function test_the_amount_is_confirmed_before_the_money_moves(): void
    {
        $tenant = $this->shop();
        $this->armAmount($tenant);
        $recipient = $this->user($tenant, self::RECIPIENT);

        $body = $this->type($tenant, '30000');

        $this->assertSame(100000, (int) $this->user($tenant, self::SENDER)->wallet_balance, 'nothing moved on a typed number');
        $this->assertStringContainsString('تأیید انتقال', $body);
        $this->assertStringContainsString('Sara', $body, 'the recipient is named, not just numbered');
        $this->assertStringContainsString((string) self::RECIPIENT, $body, 'and their id is repeated to be checked');
        $this->assertStringContainsString('30,000', $body);
        $this->assertStringContainsString('70,000', $body, 'and what will be left');
        $this->assertStringContainsString('برگشت‌پذیر نیست', $body);
        $this->assertStringContainsString("wtok:{$recipient->id}:30000", $body);
        $this->assertSame("transferamt:{$recipient->id}", $this->awaiting($tenant), 'a typed correction must still be heard');
    }

    /** «۳۰۰٬۰۰۰ → no, 30,000» — the correction people actually make when they read the preview. */
    public function test_retyping_the_amount_replaces_the_preview_instead_of_being_lost(): void
    {
        $tenant = $this->shop();
        $this->armAmount($tenant);
        $recipient = $this->user($tenant, self::RECIPIENT);

        $this->type($tenant, '90000');
        $second = $this->type($tenant, '10000');

        $this->assertStringContainsString("wtok:{$recipient->id}:10000", $second);
        $this->assertStringNotContainsString('/start', $second);

        // And the newer confirm is the one that moves money.
        $this->tap($tenant, "wtok:{$recipient->id}:10000");
        $this->assertSame(90000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
    }

    public function test_the_money_moves_and_both_sides_are_told(): void
    {
        $tenant = $this->shop();
        $this->armAmount($tenant);
        $recipient = $this->user($tenant, self::RECIPIENT);

        $this->type($tenant, '30000');
        $body = $this->tap($tenant, "wtok:{$recipient->id}:30000");

        $this->assertSame(70000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
        $this->assertSame(30000, (int) $this->user($tenant, self::RECIPIENT)->wallet_balance);
        $this->assertStringContainsString('انتقال انجام شد', $body);
        $this->assertStringContainsString('70,000', $body, 'the sender is shown what they have left');
        $this->assertNull($this->awaiting($tenant), 'and the wizard is closed once the money has moved');
        // The recipient's own «money arrived» DM is sent by WalletService, through the tenant's bot
        // rather than this update's — NotificationsTest owns that half, and asserting it here would
        // only prove which Nutgram instance the test happened to register.
    }

    /**
     * The confirm sits in a chat forever, and taps are cheap.
     *
     * Without re-checking the balance at the confirm, one preview would authorise as many transfers
     * as the customer taps it — which is a double-spend with a button for it.
     */
    public function test_tapping_the_same_confirmation_twice_transfers_once(): void
    {
        $tenant = $this->shop();
        $this->armAmount($tenant);
        $recipient = $this->user($tenant, self::RECIPIENT);

        $this->type($tenant, '100000');
        $this->tap($tenant, "wtok:{$recipient->id}:100000");
        $body = $this->tap($tenant, "wtok:{$recipient->id}:100000");

        $this->assertSame(0, (int) $this->user($tenant, self::SENDER)->wallet_balance);
        $this->assertSame(100000, (int) $this->user($tenant, self::RECIPIENT)->wallet_balance);
        $this->assertStringContainsString('کافی نیست', $body);
    }

    public function test_a_confirmation_for_a_recipient_who_is_gone_is_refused(): void
    {
        $tenant = $this->shop();
        $this->armAmount($tenant);
        $recipient = $this->user($tenant, self::RECIPIENT);

        $this->type($tenant, '30000');
        $recipient->delete();
        $body = $this->tap($tenant, "wtok:{$recipient->id}:30000");

        $this->assertSame(100000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
        $this->assertStringContainsString('گیرنده دیگر در دسترس نیست', $body);
    }

    /** Callback data is a string on a phone: the amount in it is not evidence of anything. */
    public function test_an_amount_edited_into_the_callback_cannot_exceed_the_balance(): void
    {
        $tenant = $this->shop();
        $this->armAmount($tenant);
        $recipient = $this->user($tenant, self::RECIPIENT);

        $body = $this->tap($tenant, "wtok:{$recipient->id}:999999999");

        $this->assertSame(100000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
        $this->assertSame(0, (int) $this->user($tenant, self::RECIPIENT)->wallet_balance);
        $this->assertStringContainsString('کافی نیست', $body);
    }

    public function test_a_confirmation_naming_yourself_is_refused(): void
    {
        $tenant = $this->shop();
        $sender = $this->user($tenant, self::SENDER);

        $body = $this->tap($tenant, "wtok:{$sender->id}:10000");

        $this->assertSame(100000, (int) $sender->fresh()->wallet_balance);
        $this->assertStringContainsString('در دسترس نیست', $body);
    }

    public function test_both_legs_are_written_to_the_ledger(): void
    {
        $tenant = $this->shop();
        $this->armAmount($tenant);

        $this->type($tenant, '25000');
        $this->tap($tenant, 'wtok:'.$this->user($tenant, self::RECIPIENT)->id.':25000');

        $this->assertSame(-25000, (int) WalletTransaction::where('bot_user_id', $this->user($tenant, self::SENDER)->id)->latest('id')->first()->amount);
        $this->assertSame(25000, (int) WalletTransaction::where('bot_user_id', $this->user($tenant, self::RECIPIENT)->id)->latest('id')->first()->amount);
    }

    /** Persian digits are what a Persian keyboard produces; they are a number, not a typo. */
    public function test_an_amount_typed_in_persian_digits_is_understood(): void
    {
        $tenant = $this->shop();
        $this->armAmount($tenant);

        $this->type($tenant, '۲۰٬۰۰۰');
        $this->tap($tenant, 'wtok:'.$this->user($tenant, self::RECIPIENT)->id.':20000');

        $this->assertSame(80000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
    }

    public function test_an_amount_that_is_not_a_number_is_refused_and_asked_again(): void
    {
        $tenant = $this->shop();
        $this->armAmount($tenant);
        $recipient = $this->user($tenant, self::RECIPIENT);

        // «۵۰ هزار» contains no parsable figure; reading it as zero would move nothing and say
        // «done», which is the worst of the three possible outcomes.
        $body = $this->type($tenant, '۵۰ هزار');

        $this->assertSame(100000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
        $this->assertStringContainsString('مبلغ نامعتبر', $body);
        $this->assertSame("transferamt:{$recipient->id}", $this->awaiting($tenant), 'still armed on the same recipient');
    }

    public function test_more_than_the_balance_is_refused_without_touching_either_wallet(): void
    {
        $tenant = $this->shop();
        $this->armAmount($tenant);

        $body = $this->type($tenant, '500000');

        $this->assertSame(100000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
        $this->assertSame(0, (int) $this->user($tenant, self::RECIPIENT)->wallet_balance);
        // Said as a shortfall with the real balance in it, rather than as a generic failure — the
        // customer's next action is to send a smaller number, and they need to know which.
        $this->assertStringContainsString('موجودی شما 100,000 تومان است', $body);
        $this->assertStringNotContainsString('wtok:', $body, 'and no confirm is offered for it');
    }

    public function test_zero_is_refused(): void
    {
        $tenant = $this->shop();
        $this->armAmount($tenant);

        $body = $this->type($tenant, '0');
        $this->assertStringNotContainsString('wtok:', $body);

        $this->assertSame(100000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
        $this->assertSame(0, WalletTransaction::where('bot_user_id', $this->user($tenant, self::RECIPIENT)->id)->count());
    }

    /**
     * The recipient can stop existing between the two steps — the id is in `awaiting`, not a lock.
     *
     * It must not resolve to «somebody else», and it must not throw: the customer is told to start
     * again, with their money where they left it.
     */
    public function test_a_recipient_deleted_between_the_steps_is_reported_not_guessed_at(): void
    {
        $tenant = $this->shop();
        $this->armAmount($tenant);
        $this->user($tenant, self::RECIPIENT)->delete();

        $body = $this->type($tenant, '10000');

        $this->assertSame(100000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
        $this->assertStringContainsString('گیرنده یافت نشد', $body);
        $this->assertStringContainsString('menu:wallet', $body, 'with a way back rather than a dead screen');
    }

    // ── getting out ─────────────────────────────────────────────────────

    public function test_cancelling_either_step_returns_to_the_wallet_and_disarms(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'wallet:transfer');
        $this->tap($tenant, 'cancel');
        $this->assertNull($this->awaiting($tenant));

        $this->armAmount($tenant);
        $body = $this->tap($tenant, 'cancel');
        $this->assertNull($this->awaiting($tenant));
        // Cancel lands ON the wallet rather than offering a button back to it.
        $this->assertStringContainsString('موجودی فعلی', $body);
    }

    /** A cancelled transfer must leave no half-moved money behind it. */
    public function test_cancelling_moves_nothing(): void
    {
        $tenant = $this->shop();
        $this->armAmount($tenant);

        $this->tap($tenant, 'cancel');

        $this->assertSame(100000, (int) $this->user($tenant, self::SENDER)->wallet_balance);
        $this->assertSame(0, (int) $this->user($tenant, self::RECIPIENT)->wallet_balance);
    }

    public function test_the_wallet_screen_offers_the_transfer_at_all(): void
    {
        $tenant = $this->shop();

        // The id the wallet shows has to be the one a transfer accepts — WalletIdentityTest owns
        // that rule; this is only that the button reaching this wizard is on the screen.
        $this->assertStringContainsString('wallet:transfer', $this->tap($tenant, 'menu:wallet'));
    }
}
