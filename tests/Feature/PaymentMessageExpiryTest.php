<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotMessageExpiry;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\PaymentMessages;
use App\Support\TelegramSender;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🧹 حذف خودکار پیام‌های پرداخت» — the invoice is recorded when the shop asked, and deleted once
 * its delay has passed, through that shop's own bot and nobody else's.
 */
class PaymentMessageExpiryTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const BUYER = 5551;

    private int $shops = 0;

    private ?Nutgram $sweepBot = null;

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function shop(array $branding = [], string $status = 'active'): Tenant
    {
        $n = ++$this->shops;

        return Tenant::create([
            'slug' => "pm{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => $status,
            'currency' => 'IRT', 'bot_token' => "1:PM{$n}", 'bot_username' => "pmbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
            'switches' => ['bot' => true, 'sales' => true, 'payment_card' => true],
            'payment_config' => ['card' => ['number' => '6037991234567893', 'holder' => 'علی رضایی']],
        ]);
    }

    private function on(int $hours = 24): array
    {
        return ['paymsg_delete' => true, 'paymsg_hours' => $hours];
    }

    private function row(Tenant $tenant, int $messageId, int $hoursAgo): BotMessageExpiry
    {
        $row = new BotMessageExpiry([
            'tenant_id' => $tenant->id, 'chat_id' => self::BUYER, 'message_id' => $messageId, 'kind' => 'invoice',
        ]);
        $row->created_at = now()->subHours($hoursAgo);
        $row->save();

        return $row;
    }

    private function tap(Tenant $tenant, string $data, int $from, int $messageId = 77, ?int $sentAt = null, bool $withUri = false): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        // The real pipeline: run() attaches the global middleware in preflight(), and that is where
        // a tap on a recorded invoice is noticed. processUpdate() alone would skip it.
        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                // A message sent a moment ago, unless the test says otherwise: how old it is decides
                // whether the invoice can be edited into it (see PaymentMessages::tooOldToDelete).
                'message_id' => $messageId, 'date' => $sentAt ?? time(),
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= ($withUri ? '['.basename((string) $r['request']->getUri()).'] ' : '')
                    .urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function sweep(): string
    {
        $this->sweepBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sweepBot);
        Artisan::call('bot:expire-payment-messages');

        return $this->deletes();
    }

    private function deletes(): string
    {
        $out = '';
        foreach ($this->sweepBot?->getRequestHistory() ?? [] as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'deleteMessage')) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function order(Tenant $tenant): Order
    {
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Sara']);

        return Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT',
        ]);
    }

    // ── recording ───────────────────────────────────────────────────────

    public function test_the_card_invoice_is_recorded_when_the_shop_asked(): void
    {
        $tenant = $this->shop($this->on());
        $order = $this->order($tenant);

        $this->tap($tenant, "pay:{$order->id}:card", self::BUYER, 77);

        $row = BotMessageExpiry::where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($row);
        $this->assertSame(self::BUYER, $row->chat_id);
        $this->assertSame(77, $row->message_id);
        $this->assertSame($order->payments()->value('id'), $row->payment_id);
    }

    public function test_a_protected_card_invoice_is_sent_as_its_own_protected_message(): void
    {
        // «جلوگیری از اسکرین‌شات و فوروارد پیام شماره کارت»: Telegram protects only what is SENT, so
        // the invoice cannot be edited into the tapped message the way it otherwise is.
        $tenant = $this->shop();
        $tenant->update(['switches' => array_merge($tenant->switches, ['card_protect' => true])]);
        $order = $this->order($tenant);

        $out = $this->tap($tenant->fresh(), "pay:{$order->id}:card", self::BUYER, withUri: true);

        $this->assertMatchesRegularExpression('/\[sendMessage\][^\n]*6037991234567893[^\n]*"protect_content":true/', $out);
        $this->assertDoesNotMatchRegularExpression('/\[editMessageText\][^\n]*6037991234567893/', $out);
    }

    public function test_without_the_switch_the_card_invoice_is_edited_in_place_unprotected(): void
    {
        $tenant = $this->shop();
        $order = $this->order($tenant);

        $out = $this->tap($tenant, "pay:{$order->id}:card", self::BUYER, withUri: true);

        $this->assertMatchesRegularExpression('/\[editMessageText\][^\n]*6037991234567893/', $out);
        $this->assertStringNotContainsString('protect_content', $out);
    }

    public function test_nothing_is_recorded_when_the_setting_is_off(): void
    {
        $tenant = $this->shop();
        $order = $this->order($tenant);

        $this->tap($tenant, "pay:{$order->id}:card", self::BUYER);

        $this->assertSame(0, BotMessageExpiry::count());
    }

    public function test_recording_the_same_message_again_restarts_its_clock(): void
    {
        $tenant = $this->shop($this->on());
        $old = $this->row($tenant, 77, 30);

        PaymentMessages::remember($tenant, self::BUYER, 77);

        $this->assertSame(1, BotMessageExpiry::count());
        $this->assertTrue($old->fresh()->created_at->gt(now()->subMinute()));
    }

    // ── the sweep ───────────────────────────────────────────────────────

    public function test_expired_messages_are_deleted_and_fresh_ones_kept(): void
    {
        $tenant = $this->shop($this->on(24));
        $expired = $this->row($tenant, 11, 25);
        $fresh = $this->row($tenant, 12, 2);

        $deletes = $this->sweep();

        $this->assertStringContainsString('"message_id":11', $deletes);
        $this->assertStringNotContainsString('"message_id":12', $deletes);
        $this->assertSame('deleted', $expired->fresh()->outcome);
        $this->assertNotNull($expired->fresh()->done_at);
        $this->assertNull($fresh->fresh()->done_at);
    }

    public function test_the_shops_own_delay_is_used(): void
    {
        $tenant = $this->shop($this->on(3));
        $row = $this->row($tenant, 11, 4);

        $this->assertStringContainsString('"message_id":11', $this->sweep());
        $this->assertSame('deleted', $row->fresh()->outcome);
    }

    public function test_a_shop_with_the_setting_off_is_left_alone(): void
    {
        $tenant = $this->shop(['paymsg_delete' => false, 'paymsg_hours' => 1]);
        $row = $this->row($tenant, 11, 30);

        $this->assertSame('', $this->sweep());
        $this->assertNull($row->fresh()->done_at);
    }

    public function test_another_tenants_rows_are_untouched(): void
    {
        $on = $this->shop($this->on(24));
        $off = $this->shop();
        $suspended = $this->shop($this->on(1), 'suspended');
        $mine = $this->row($on, 11, 25);
        $theirs = $this->row($off, 21, 25);
        $gone = $this->row($suspended, 31, 25);

        $deletes = $this->sweep();

        $this->assertStringContainsString('"message_id":11', $deletes);
        $this->assertStringNotContainsString('"message_id":21', $deletes);
        $this->assertStringNotContainsString('"message_id":31', $deletes, 'a suspended shop is not swept');
        $this->assertSame('deleted', $mine->fresh()->outcome);
        $this->assertNull($theirs->fresh()->done_at);
        $this->assertNull($gone->fresh()->done_at);
    }

    public function test_a_message_telegram_cannot_delete_is_closed_not_retried(): void
    {
        $tenant = $this->shop($this->on(24));
        $row = $this->row($tenant, 11, 25);

        $this->sweepBot = Nutgram::fake();
        $this->sweepBot->willReceive(['description' => 'Bad Request: message to delete not found'], false);
        BotFactory::fakeUsing(fn () => $this->sweepBot);
        Artisan::call('bot:expire-payment-messages');

        $this->assertSame('gone', $row->fresh()->outcome);
        $this->assertNotNull($row->fresh()->done_at);

        // The next run does not try again.
        $this->assertSame('', $this->sweep());
    }

    public function test_rows_past_telegrams_48_hours_are_closed_without_a_call(): void
    {
        $tenant = $this->shop($this->on(24));
        $row = $this->row($tenant, 11, 49);

        $this->assertSame('', $this->sweep());
        $this->assertSame('expired', $row->fresh()->outcome);
    }

    // ── a message that stops being an invoice is not deleted ────────────

    public function test_tapping_on_from_the_invoice_stops_it_being_deleted(): void
    {
        // «❌ انصراف» turns the invoice into the order screen, and from there the customer goes on
        // to their services or the menu — on the same message. Deleting it later deleted THAT.
        $tenant = $this->shop($this->on(24));
        $order = $this->order($tenant);
        $this->tap($tenant, "pay:{$order->id}:card", self::BUYER, 77);
        $row = BotMessageExpiry::where('tenant_id', $tenant->id)->sole();

        $this->tap($tenant->fresh(), 'cancel', self::BUYER, 77);

        $this->assertSame('replaced', $row->fresh()->outcome);
        $row->forceFill(['created_at' => now()->subHours(25)])->save();
        $this->assertStringNotContainsString('"message_id":77', $this->sweep());
    }

    public function test_paying_again_from_the_same_message_records_it_again(): void
    {
        $tenant = $this->shop($this->on(24));
        $order = $this->order($tenant);
        $this->tap($tenant, "pay:{$order->id}:card", self::BUYER, 77);
        $this->tap($tenant->fresh(), 'cancel', self::BUYER, 77);

        $this->tap($tenant->fresh(), "pay:{$order->id}:card", self::BUYER, 77);

        $row = BotMessageExpiry::where('tenant_id', $tenant->id)->sole();
        $this->assertNull($row->done_at, 'the invoice is back on that message, so it is due again');
    }

    public function test_a_tap_on_another_message_or_in_another_shop_leaves_the_row_alone(): void
    {
        $tenant = $this->shop($this->on(24));
        $other = $this->shop($this->on(24));
        $row = $this->row($tenant, 77, 1);

        $this->tap($tenant, 'menu:main', self::BUYER, 78);
        $this->tap($other, 'menu:main', self::BUYER, 77);

        $this->assertNull($row->fresh()->done_at);
    }

    public function test_switching_it_off_abandons_what_was_waiting(): void
    {
        $tenant = $this->shop($this->on(24));
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $row = $this->row($tenant, 11, 25);

        $this->tap($tenant, 'paymsgtoggle', self::ADMIN, 500);   // off
        $this->assertSame('off', $row->fresh()->outcome);

        $this->tap($tenant->fresh(), 'paymsgtoggle', self::ADMIN, 500); // on again
        $this->assertStringNotContainsString('"message_id":11', $this->sweep(), 'nothing from before «off» is deleted');
    }

    // ── an invoice on a message too old to ever be deleted ──────────────

    public function test_an_invoice_on_an_old_menu_goes_out_as_a_new_message(): void
    {
        // The menu was sent 30 hours ago; 24 more and it is past Telegram's 48-hour delete window.
        $tenant = $this->shop($this->on(24));
        $order = $this->order($tenant);

        $out = $this->tap($tenant, "pay:{$order->id}:card", self::BUYER, 77, time() - 30 * 3600, true);

        $this->assertMatchesRegularExpression('/\[sendMessage\][^\n]*6037991234567893/u', $out);
        $this->assertDoesNotMatchRegularExpression('/\[editMessageText\][^\n]*6037991234567893/u', $out);
        $row = BotMessageExpiry::where('tenant_id', $tenant->id)->sole();
        $this->assertNotSame(77, $row->message_id, 'the new message is the one recorded');
    }

    public function test_a_recent_menu_is_still_edited_in_place(): void
    {
        $tenant = $this->shop($this->on(3));
        $order = $this->order($tenant);

        $out = $this->tap($tenant, "pay:{$order->id}:card", self::BUYER, 77, time() - 30 * 3600, true);

        $this->assertMatchesRegularExpression('/\[editMessageText\][^\n]*6037991234567893/u', $out, '30h + 3h is inside the window');
        $this->assertSame(77, BotMessageExpiry::where('tenant_id', $tenant->id)->sole()->message_id);
    }

    public function test_with_the_setting_off_an_old_menu_is_edited_as_always(): void
    {
        $tenant = $this->shop();
        $order = $this->order($tenant);

        $out = $this->tap($tenant, "pay:{$order->id}:card", self::BUYER, 77, time() - 40 * 3600, true);

        $this->assertMatchesRegularExpression('/\[editMessageText\][^\n]*6037991234567893/u', $out);
    }

    // ── whose bot deletes it ────────────────────────────────────────────

    public function test_a_reseller_sub_bots_invoice_is_deleted_with_the_sub_bots_own_token(): void
    {
        $parent = $this->shop($this->on(24));
        $sub = Tenant::create([
            'slug' => 'pmsub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'parent_tenant_id' => $parent->id,
            'currency' => 'IRT', 'bot_token' => '1:SUBTOKEN', 'bot_username' => 'pmsubbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::ADMIN], 'paymsg_delete' => true, 'paymsg_hours' => 24],
            'switches' => ['bot' => true, 'sales' => true, 'payment_card' => true],
            'payment_config' => ['card' => ['number' => '6219861234567890', 'holder' => 'رضا']],
        ]);
        $order = $this->order($sub);
        $this->tap($sub, "pay:{$order->id}:card", self::BUYER, 77);

        $row = BotMessageExpiry::sole();
        $this->assertSame($sub->id, $row->tenant_id, 'recorded against the bot that sent it');
        $row->forceFill(['created_at' => now()->subHours(25)])->save();

        $tokens = [];
        $this->sweepBot = Nutgram::fake();
        BotFactory::fakeUsing(function (string $token) use (&$tokens) {
            $tokens[] = $token;

            return $this->sweepBot;
        });
        Artisan::call('bot:expire-payment-messages');

        $this->assertSame(['1:SUBTOKEN'], $tokens);
        $this->assertStringContainsString('"message_id":77', $this->deletes());
    }

    /**
     * A reseller who PAUSES their bot (or whose shop's admin switches it off) still holds a working
     * token — the pause only takes the webhook down. Scoping the sweep to running shops left the card
     * numbers sitting in those customers' chats until Telegram's 48 hours closed the rows, the very
     * thing the setting promised would not happen. A bot the reseller DELETED is still left alone:
     * its token may be serving another shop by now.
     */
    public function test_a_paused_reseller_bot_still_deletes_its_payment_messages_but_a_deleted_one_does_not(): void
    {
        $parent = $this->shop();
        $bots = [];
        foreach (['paused' => 'reseller_paused_at', 'disabled' => 'admin_disabled_at', 'removed' => 'removed_at'] as $name => $column) {
            $reseller = Reseller::create([
                'parent_tenant_id' => $parent->id, 'status' => 'active', 'credit' => 0,
                'bot_user_id' => BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => random_int(10000, 99999), 'first_name' => 'R'])->id,
            ]);
            $bots[$name] = Tenant::create([
                'slug' => "pm-{$name}", 'name' => $name, 'type' => 'reseller', 'status' => 'active',
                'parent_tenant_id' => $parent->id, 'reseller_id' => $reseller->id, 'currency' => 'IRT',
                'bot_token' => "1:{$name}", 'bot_username' => "{$name}bot",
                'branding' => array_merge(['admin_ids' => [self::ADMIN]], $this->on(1)),
            ]);
            $bots[$name]->forceFill([$column => now()])->save();
            $bots[$name]->syncResellerBotStatus($reseller);
            $this->assertSame('suspended', $bots[$name]->fresh()->status);
        }
        $this->row($bots['paused'], 41, 3);
        $this->row($bots['disabled'], 42, 3);
        $this->row($bots['removed'], 43, 3);

        $tokens = [];
        $this->sweepBot = Nutgram::fake();
        BotFactory::fakeUsing(function (string $token) use (&$tokens) {
            $tokens[] = $token;

            return $this->sweepBot;
        });
        Artisan::call('bot:expire-payment-messages');
        $deletes = $this->deletes();

        $this->assertStringContainsString('"message_id":41', $deletes, 'a paused bot still cleans up');
        $this->assertStringContainsString('"message_id":42', $deletes, 'an admin-disabled bot still cleans up');
        $this->assertStringNotContainsString('"message_id":43', $deletes);
        $this->assertNotContains('1:removed', $tokens, 'a deleted bot\'s token is never used');
    }

    public function test_a_429_is_retried_on_the_next_run_and_then_given_up(): void
    {
        $tenant = $this->shop($this->on(24));
        $row = $this->row($tenant, 11, 25);

        foreach ([1, 2, 3] as $attempt) {
            TelegramSender::flushBots(); // each scheduled run is a fresh process
            $this->sweepBot = Nutgram::fake();
            $this->tooManyRequests($this->sweepBot);
            BotFactory::fakeUsing(fn () => $this->sweepBot);
            Artisan::call('bot:expire-payment-messages');
            $this->assertSame($attempt, $row->fresh()->attempts);
            if ($attempt < 3) {
                $this->assertNull($row->fresh()->done_at, "attempt {$attempt} leaves it for the next run");
            }
        }

        $this->assertSame('failed', $row->fresh()->outcome, 'three 429s in a row and it is given up');
    }

    /** Telegram's own 429 body: `error_code` at the top, which willReceive() cannot produce. */
    private function tooManyRequests(Nutgram $bot): void
    {
        $mock = (new ReflectionProperty($bot, 'mockHandler'))->getValue($bot);
        $mock->append(new Response(429, [], json_encode([
            'ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 5',
            'parameters' => ['retry_after' => 5],
        ])));
    }

    public function test_the_sweep_is_on_the_schedule(): void
    {
        Artisan::call('schedule:list');

        $this->assertStringContainsString('bot:expire-payment-messages', Artisan::output());
    }

    // ── the admin setting ───────────────────────────────────────────────

    public function test_the_admin_switches_it_on_and_sets_the_hours(): void
    {
        $tenant = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        $this->tap($tenant, 'paymsgtoggle', self::ADMIN);
        $this->assertTrue(PaymentMessages::enabled($tenant->fresh()));
        $this->assertSame(24, PaymentMessages::hours($tenant->fresh()), 'starts at 24 hours');

        $this->tap($tenant->fresh(), 'paymsghours', self::ADMIN);
        $this->assertSame('paymsghours', BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null);
    }

    public function test_the_typed_hours_are_saved_and_out_of_range_refused(): void
    {
        $tenant = $this->shop($this->on(24));
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        $this->tap($tenant, 'paymsghours', self::ADMIN);
        $this->text($tenant->fresh(), '۴۸');
        $this->assertSame(24, PaymentMessages::hours($tenant->fresh()), '48 is past Telegram\'s window');

        $this->text($tenant->fresh(), '۶');
        $this->assertSame(6, PaymentMessages::hours($tenant->fresh()));
    }

    private function text(Tenant $tenant, string $text): void
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]], Update::class));
    }

    public function test_the_hours_must_be_within_telegrams_window(): void
    {
        $this->assertFalse(PaymentMessages::validHours(0));
        $this->assertFalse(PaymentMessages::validHours(48));
        $this->assertFalse(PaymentMessages::validHours(null));
        $this->assertTrue(PaymentMessages::validHours(1));
        $this->assertTrue(PaymentMessages::validHours(47));

        $tenant = $this->shop(['paymsg_hours' => 500]);
        $this->assertSame(47, PaymentMessages::hours($tenant), 'a stored value past the window is clamped');
    }

    public function test_a_customer_cannot_change_the_setting(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'paymsgtoggle', self::BUYER);

        $this->assertFalse(PaymentMessages::enabled($tenant->fresh()));
    }
}
