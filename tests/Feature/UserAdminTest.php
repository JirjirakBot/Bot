<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Filament\Resources\Customers\Tables\CustomersTable;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Services\WalletService;
use App\Support\TelegramSender;
use App\Support\TenantContext;
use App\Support\TransferLimits;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * One customer's admin card — 405 statements at 10.4%, and the only screen where an admin moves money
 * by hand.
 *
 * A wallet adjustment here is real credit: the customer can spend it on services, and a reseller can
 * spend it on their own customers' orders. There is no receipt behind it and no second approval, so the
 * arithmetic and the sign are the whole control. «-50000» must take fifty thousand away rather than
 * adding it, a debit must not take a balance below zero, and both must leave a transaction row — the
 * only record of why a balance changed.
 *
 * The ban is the other consequential button, because it is more than a flag: it silences the bot for
 * that person, so an UNBAN has to reach them, and it mirrors into the shop's force-join channels.
 */
class UserAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private int $people = 0;

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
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

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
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
        // Inside the shop's context, as WebhookController serves every live update.
        TenantContext::for($tenant, fn () => $bot->processUpdate($hydrator->hydrate(
            Update::class,
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
        )));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function customer(Tenant $tenant, array $attrs = []): BotUser
    {
        return BotUser::create(array_merge([
            'tenant_id' => $tenant->id, 'telegram_id' => 5000 + (++$this->people), 'first_name' => 'C',
        ], $attrs));
    }

    /** Credit set outside mass assignment: wallet_balance is guarded, like is_banned. */
    private function withBalance(BotUser $user, int $amount): BotUser
    {
        $user->forceFill(['wallet_balance' => $amount])->save();

        return $user;
    }

    private function admin(): BotUser
    {
        return BotUser::where('telegram_id', self::ADMIN)->firstOrFail();
    }

    // ── the wallet: money moved by hand ─────────────────────────────────

    public function test_a_credit_raises_the_balance_and_tells_the_customer(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);

        $this->tap($tenant, "auswal:{$customer->id}");
        $body = $this->type($tenant, '50000');

        $this->assertSame(50000, (int) $customer->fresh()->wallet_balance);
        $this->assertStringContainsString('50,000', $body, 'and the admin is told the new balance');
    }

    /**
     * The customer hears about it, both ways, and the admin hears that they did. The notice goes out
     * on WalletService's own bot (BotFactory), not the update's fake this harness drives, so that
     * bot is the one watched here.
     */
    public function test_the_customer_is_told_when_an_admin_adds_or_takes_credit(): void
    {
        $tenant = $this->shop();
        $customer = $this->withBalance($this->customer($tenant), 100000);
        $notices = $this->watchCustomerNotices();

        $this->tap($tenant, "auswal:{$customer->id}");
        $added = $this->type($tenant, '50000');
        $this->tap($tenant, "auswal:{$customer->id}");
        $taken = $this->type($tenant, '-30000');

        $toCustomer = $this->sentTo($notices, $customer);
        $this->assertCount(2, $toCustomer, 'one notice per adjustment');
        $this->assertStringContainsString('➕ به کیف پول شما افزوده شد', $toCustomer[0]);
        $this->assertStringContainsString('150,000', $toCustomer[0]);
        $this->assertStringContainsString('➖ از کیف پول شما کسر شد', $toCustomer[1]);
        $this->assertStringContainsString('120,000', $toCustomer[1]);
        $this->assertStringContainsString('📨 به مشتری پیام داده شد', $added);
        $this->assertStringContainsString('📨 به مشتری پیام داده شد', $taken);
    }

    /**
     * The shop's «👛» switch governs the AUTOMATIC wallet notices only. An admin's hand-made change —
     * the bot's «💰 کیف پول» and the panel's «اصلاح موجودی» alike — is announced whatever it says, the
     * way the mass credit always was (owner's decision, 10-21). Off, the switch had been silencing
     * exactly the message the admin was waiting for the customer to get.
     */
    public function test_an_admin_change_is_announced_even_with_the_wallet_switch_off(): void
    {
        $tenant = $this->shop();
        $tenant->update(['switches' => ['notify_wallet' => false]]);
        $customer = $this->withBalance($this->customer($tenant), 100000);
        $notices = $this->watchCustomerNotices();

        $this->tap($tenant, "auswal:{$customer->id}");
        $added = $this->type($tenant, '50000');
        $this->tap($tenant, "auswal:{$customer->id}");
        $taken = $this->type($tenant, '-30000');
        CustomersTable::adjustWallet($customer->fresh(), 10000);
        CustomersTable::adjustWallet($customer->fresh(), -5000);

        $toCustomer = $this->sentTo($notices, $customer);
        $this->assertCount(4, $toCustomer, 'bot and panel, both directions');
        $this->assertStringContainsString('➕ به کیف پول شما افزوده شد', $toCustomer[0]);
        $this->assertStringContainsString('➖ از کیف پول شما کسر شد', $toCustomer[1]);
        $this->assertStringContainsString('➕ به کیف پول شما افزوده شد', $toCustomer[2]);
        $this->assertStringContainsString('➖ از کیف پول شما کسر شد', $toCustomer[3]);
        $this->assertStringContainsString('📨 به مشتری پیام داده شد', $added);
        $this->assertStringContainsString('📨 به مشتری پیام داده شد', $taken);
    }

    /** ...while the switch still silences what the shop turned it off for: the automatic movements. */
    public function test_the_wallet_switch_still_silences_automatic_movements(): void
    {
        $tenant = $this->shop();
        TransferLimits::save($tenant, ['enabled' => true]);
        $tenant->update(['switches' => ['notify_wallet' => false]]);
        $customer = $this->withBalance($this->customer($tenant), 100000);
        $other = $this->customer($tenant);
        $notices = $this->watchCustomerNotices();

        app(WalletService::class)->debit($customer, 20000, 'purchase');
        app(WalletService::class)->transfer($customer->fresh(), $other, 10000);

        $this->assertSame([], $this->sentTo($notices, $customer));
        $this->assertSame([], $this->sentTo($notices, $other));
    }

    public function test_a_customer_who_blocked_the_bot_is_named_as_the_reason(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);
        $notices = $this->watchCustomerNotices();
        // Telegram's own refusal, status and body — willReceive(ok: false) wraps it as a 400 «result».
        $handler = (new ReflectionProperty($notices::class, 'mockHandler'))->getValue($notices);
        $handler->append(new Response(403, [], json_encode([
            'ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user',
        ])));

        $this->tap($tenant, "auswal:{$customer->id}");
        $body = $this->type($tenant, '50000');

        $this->assertSame(50000, (int) $customer->fresh()->wallet_balance);
        $this->assertStringContainsString('⚠️ به مشتری پیامی نرسید', $body);
        $this->assertStringContainsString('بلاک', $body);
    }

    /** The panel's «اصلاح موجودی»: a credit made there used to reach the customer as nothing at all. */
    public function test_the_panel_adjustment_tells_the_customer_both_ways(): void
    {
        $tenant = $this->shop();
        $customer = $this->withBalance($this->customer($tenant), 100000);
        $notices = $this->watchCustomerNotices();

        CustomersTable::adjustWallet($customer, 50000);
        CustomersTable::adjustWallet($customer->fresh(), -30000);

        $toCustomer = $this->sentTo($notices, $customer);
        $this->assertCount(2, $toCustomer);
        $this->assertStringContainsString('➕ به کیف پول شما افزوده شد', $toCustomer[0]);
        $this->assertStringContainsString('➖ از کیف پول شما کسر شد', $toCustomer[1]);
        $this->assertSame(120000, (int) $customer->fresh()->wallet_balance);
    }

    /** The bot every WalletService / TelegramSender send goes through for the rest of the test. */
    private function watchCustomerNotices(): FakeNutgram
    {
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        TelegramSender::flushBots();

        return $fake;
    }

    /** @return list<string> the text of every sendMessage that bot aimed at this customer */
    private function sentTo(FakeNutgram $fake, BotUser $customer): array
    {
        $out = [];
        foreach ($fake->getRequestHistory() as $r) {
            if (! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $data = FakeNutgram::getActualData($r['request']);
            if ((string) ($data['chat_id'] ?? '') === (string) $customer->telegram_id) {
                $out[] = (string) $data['text'];
            }
        }

        return $out;
    }

    public function test_a_leading_minus_takes_credit_away_rather_than_adding_it(): void
    {
        // The sign is the whole difference between refunding a customer and doubling their money, and
        // it is carried by one character in free text.
        $tenant = $this->shop();
        $customer = $this->withBalance($this->customer($tenant), 100000);

        $this->tap($tenant, "auswal:{$customer->id}");
        $this->type($tenant, '-30000');

        $this->assertSame(70000, (int) $customer->fresh()->wallet_balance);
    }

    public function test_a_debit_larger_than_the_balance_is_refused_and_changes_nothing(): void
    {
        // A negative wallet is spendable in some flows and nonsense in all of them.
        $tenant = $this->shop();
        $customer = $this->withBalance($this->customer($tenant), 10000);

        $this->tap($tenant, "auswal:{$customer->id}");
        $body = $this->type($tenant, '-50000');

        $this->assertSame(10000, (int) $customer->fresh()->wallet_balance, 'untouched');
        $this->assertStringContainsString('❌', $body);
    }

    public function test_every_adjustment_leaves_a_transaction_behind(): void
    {
        // The balance is a number with no history in it. The transaction row is the only answer to
        // «why does this customer have 50,000?» — which is the question asked when it is wrong.
        $tenant = $this->shop();
        $customer = $this->customer($tenant);

        $this->tap($tenant, "auswal:{$customer->id}");
        $this->type($tenant, '50000');

        $this->assertDatabaseHas('wallet_transactions', [
            'bot_user_id' => $customer->id, 'type' => 'adjustment', 'amount' => 50000,
        ]);
    }

    /**
     * The ledger row says «Admin adjustment» and nothing about WHICH admin — on a shop with three
     * operators, «who gave this customer 500,000?» had no answer. The panel's own adjustment has always
     * written an audit entry; the bot's did not. Both directions, with the admin's id on it.
     */
    public function test_every_adjustment_is_audited_with_the_admin_who_made_it(): void
    {
        $tenant = $this->shop();
        $customer = $this->withBalance($this->customer($tenant), 100000);

        $this->tap($tenant, "auswal:{$customer->id}");
        $this->type($tenant, '50000');
        $this->tap($tenant, "auswal:{$customer->id}");
        $this->type($tenant, '-30000');

        $logs = AuditLog::where('tenant_id', $tenant->id)->where('action', 'wallet.adjusted')->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame(self::ADMIN, (int) $logs[0]->actor_id);
        $this->assertSame($customer->id, (int) $logs[0]->subject_id);
        $this->assertSame(50000, (int) $logs[0]->changes['amount']);
        $this->assertSame(150000, (int) $logs[0]->changes['balance_after']);
        $this->assertSame(-30000, (int) $logs[1]->changes['amount']);
    }

    /**
     * A number too long to be an amount — a card number or two pasted into the wrong step — used to be
     * cast to PHP_INT_MAX and credited: nine quintillion toman, a figure nobody typed.
     */
    public function test_an_amount_longer_than_any_balance_is_refused_not_saturated(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);

        $this->tap($tenant, "auswal:{$customer->id}");
        $body = $this->type($tenant, '6037991234567890 6219861234567890');

        $this->assertSame(0, (int) $customer->fresh()->wallet_balance, 'untouched');
        $this->assertStringContainsString('نامعتبر', $body);
        $this->assertSame("userwallet:{$customer->id}", $this->admin()->meta['awaiting'], 'and the step stays open for the real figure');
    }

    /** A refused debit moved nothing, so it is not written down as an adjustment. */
    public function test_a_refused_debit_is_not_audited_as_an_adjustment(): void
    {
        $tenant = $this->shop();
        $customer = $this->withBalance($this->customer($tenant), 10000);

        $this->tap($tenant, "auswal:{$customer->id}");
        $this->type($tenant, '-50000');

        $this->assertDatabaseMissing('audit_logs', ['tenant_id' => $tenant->id, 'action' => 'wallet.adjusted']);
    }

    public function test_an_amount_that_is_not_a_number_is_refused_and_the_step_stays_open(): void
    {
        $tenant = $this->shop();
        $customer = $this->withBalance($this->customer($tenant), 10000);

        $this->tap($tenant, "auswal:{$customer->id}");
        $body = $this->type($tenant, 'پنجاه هزار');

        $this->assertStringContainsString('نامعتبر', $body);
        $this->assertSame(10000, (int) $customer->fresh()->wallet_balance);
        $this->assertSame("userwallet:{$customer->id}", $this->admin()->meta['awaiting'], 'so a correction lands');
    }

    public function test_persian_digits_are_accepted(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);

        $this->tap($tenant, "auswal:{$customer->id}");
        $this->type($tenant, '۵۰۰۰۰');

        $this->assertSame(50000, (int) $customer->fresh()->wallet_balance);
    }

    public function test_another_shops_customer_cannot_be_credited(): void
    {
        // The id arrives in callback data, so the tenant clause is the only thing scoping it — and
        // this one hands out money.
        $mine = $this->shop();
        $theirs = $this->shop();
        $victim = $this->withBalance($this->customer($theirs), 1000);

        $this->tap($mine, "auswal:{$victim->id}");
        $this->type($mine, '999999');

        $this->assertSame(1000, (int) $victim->fresh()->wallet_balance);
    }

    public function test_a_stranger_cannot_move_credit(): void
    {
        $tenant = $this->shop();
        $customer = $this->withBalance($this->customer($tenant), 1000);

        $this->tap($tenant, "auswal:{$customer->id}", from: 4242);
        $this->type($tenant, '999999', from: 4242);

        $this->assertSame(1000, (int) $customer->fresh()->wallet_balance);
    }

    // ── the ban ─────────────────────────────────────────────────────────

    public function test_banning_silences_the_bot_for_that_person_and_says_so(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);

        $this->tap($tenant, "ausban:{$customer->id}");

        $this->assertTrue((bool) $customer->fresh()->is_banned);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action' => 'user.banned']);
    }

    public function test_an_unban_has_to_reach_the_person_it_restores(): void
    {
        // The ban gate stops the bot replying at all, so unless the unban is announced the customer
        // has no way to discover access came back — they are left pressing a bot that ignores them.
        $tenant = $this->shop();
        $customer = $this->customer($tenant);
        $customer->forceFill(['is_banned' => true])->save();

        $body = $this->tap($tenant, "ausban:{$customer->id}");

        $this->assertFalse((bool) $customer->fresh()->is_banned);
        $this->assertStringContainsString('/start', $body, 'and it tells them how to begin again');
    }

    /**
     * The button says what it will DO — «⛔️ مسدود کردن» — and a tap must do that, not flip whatever
     * the state is now. Two admins on the same card (or one on an old copy of it): the second's
     * «مسدود کردن» arrived after the first had already banned, toggled, and UNBANNED the person, with
     * a «دسترسی شما دوباره فعال شد» DM to go with it.
     */
    public function test_a_stale_ban_button_does_not_undo_a_ban_made_since(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);

        $card = $this->tap($tenant, "auser:{$customer->id}");
        preg_match('/⛔️ مسدود کردن[^}]*?"callback_data":"([^"]+)"/u', $card, $m);
        $this->assertNotEmpty($m[1] ?? null, 'the card offers the ban');

        $customer->forceFill(['is_banned' => true])->save();   // the other admin got there first

        $body = $this->tap($tenant, $m[1]);

        $this->assertTrue((bool) $customer->fresh()->is_banned, 'still banned — the tap asked for a ban');
        $this->assertStringNotContainsString('/start', $body, 'and nobody was told their access is back');
    }

    public function test_another_shops_customer_cannot_be_banned(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $victim = $this->customer($theirs);

        $this->tap($mine, "ausban:{$victim->id}");

        $this->assertFalse((bool) $victim->fresh()->is_banned);
    }

    // ── finding a customer ──────────────────────────────────────────────

    public function test_search_finds_by_username_name_or_telegram_id(): void
    {
        // Three ways because an admin has whichever one the customer gave them — a forwarded message
        // carries an id, a complaint in a channel carries a @username.
        $tenant = $this->shop();
        $target = $this->customer($tenant, ['username' => 'alireza', 'first_name' => 'علی']);

        foreach (['alireza', '@alireza', 'علی', (string) $target->telegram_id] as $query) {
            $this->tap($tenant, 'ausearch');
            $body = $this->type($tenant, $query);

            $this->assertStringContainsString("auser:{$target->id}", $body, "searching «{$query}» should find them");
        }
    }

    public function test_search_never_returns_another_shops_customer(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $this->customer($theirs, ['username' => 'alireza']);

        $this->tap($mine, 'ausearch');
        $body = $this->type($mine, 'alireza');

        $this->assertStringContainsString('یافت نشد', $body);
    }

    public function test_a_search_that_matches_nobody_says_so_rather_than_showing_an_empty_screen(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, ['username' => 'alireza']);

        $this->tap($tenant, 'ausearch');
        $body = $this->type($tenant, 'nobody-by-that-name');

        $this->assertStringContainsString('یافت نشد', $body);
    }

    // ── the card itself ─────────────────────────────────────────────────

    public function test_the_card_shows_the_balance_and_the_services_the_admin_needs(): void
    {
        $tenant = $this->shop();
        $customer = $this->withBalance($this->customer($tenant, ['username' => 'alireza']), 75000);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'external_id' => 'e1', 'sub_token' => 't1', 'status' => 'active', 'used_traffic_bytes' => 0,
        ]);

        $body = $this->tap($tenant, "auser:{$customer->id}");

        $this->assertStringContainsString('75,000', $body);
        $this->assertStringContainsString('alireza', $body);
        $this->assertStringContainsString("auswal:{$customer->id}", $body, 'and the actions are on it');
    }

    public function test_a_customer_who_has_been_deleted_says_so(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);
        $id = $customer->id;
        $customer->delete();

        $this->assertStringContainsString('پیدا نشد', $this->tap($tenant, "ausban:{$id}"));
    }

    // ── group, note and direct message ──────────────────────────────────

    public function test_moving_a_customer_between_groups_changes_what_they_pay(): void
    {
        // group_id feeds PricingService, so this button is a price change wearing a different name.
        $tenant = $this->shop();
        $group = UserGroup::create([
            'tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 25, 'is_default' => false,
        ]);
        $customer = $this->customer($tenant);

        $this->tap($tenant, "aussetgrp:{$customer->id}:{$group->id}");
        $this->assertSame($group->id, (int) $customer->fresh()->group_id);

        $this->tap($tenant, "aussetgrp:{$customer->id}:0");
        $this->assertNull($customer->fresh()->group_id, 'and back out of every group');
    }

    public function test_a_group_from_another_shop_is_refused(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $foreign = UserGroup::create([
            'tenant_id' => $theirs->id, 'name' => 'X', 'discount_percent' => 90, 'is_default' => false,
        ]);
        $customer = $this->customer($mine);

        $this->tap($mine, "aussetgrp:{$customer->id}:{$foreign->id}");

        $this->assertNull($customer->fresh()->group_id, 'a foreign 90% group must not attach');
    }

    public function test_an_admin_note_is_kept_against_the_customer(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);

        $this->tap($tenant, "ausnote:{$customer->id}");
        $this->type($tenant, 'مشتری قدیمی، تخفیف داده شد');

        $this->assertStringContainsString('مشتری قدیمی', (string) ($customer->fresh()->meta['admin_note'] ?? ''));
    }

    public function test_an_admin_can_message_one_customer_directly(): void
    {
        // Support answering a complaint without needing the customer's chat open elsewhere.
        $tenant = $this->shop();
        $customer = $this->customer($tenant);

        $this->tap($tenant, "ausmsg:{$customer->id}");
        $body = $this->type($tenant, 'سلام، مشکل شما حل شد');

        $this->assertStringContainsString((string) $customer->telegram_id, $body);
        $this->assertStringContainsString('مشکل شما حل شد', $body);
    }

    public function test_a_message_aimed_at_another_shops_customer_is_not_sent(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $victim = $this->customer($theirs);

        $this->tap($mine, "ausmsg:{$victim->id}");
        $body = $this->type($mine, 'یک پیام ناخواسته');

        $this->assertStringNotContainsString((string) $victim->telegram_id, $body);
    }
}
