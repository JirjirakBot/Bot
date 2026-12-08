<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\BroadcastMessageJob;
use App\Jobs\MassWalletCreditJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Services\WalletService;
use App\Support\BroadcastReach;
use App\Support\Segment;
use App\Support\TelegramSender;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * A customer who blocked the bot is remembered, and nothing is sent to them until they are back.
 *
 * TelegramSender had classified the 403 for years and the broadcast job had stamped it into `meta`
 * — as a note on the report, never as a filter. So every broadcast, every «you have not connected
 * yet» nudge, every reminder paid Telegram one refused call per
 * blocked customer, out of the same ~30/s budget the reachable customers were queued behind, and
 * on a shop where most of «بدون سرویس فعال» left by blocking the bot that was most of the budget.
 *
 * The stamp is now `bot_users.blocked_bot_at`, written from the one place a send is classified as
 * permanently undeliverable and from Telegram's own `my_chat_member: kicked`; cleared by `member`
 * and by any update from the person. Every audience (Segment::users) and the three nightly sweeps
 * skip a stamped customer; the owner sees the count on «📊 آمار».
 */
class BlockedCustomersAreSkippedTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const ADMIN = 900;

    private Nutgram $fake;

    protected function setUp(): void
    {
        parent::setUp();
        TelegramSender::flushBots();
        config(['services.telegram.broadcast_rate' => 100_000]);
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function shop(array $switches = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'blk'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:TEST', 'bot_username' => 'blkbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => $switches,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function customer(Tenant $tenant, int $telegramId, bool $blocked = false): BotUser
    {
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $telegramId, 'first_name' => 'C']);
        if ($blocked) {
            BroadcastReach::unreachable($tenant->id, [$telegramId]);
        }

        return $user->fresh();
    }

    private function panel(Tenant $tenant): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    private function account(Tenant $tenant, Panel $panel, BotUser $user, array $attrs = []): Account
    {
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'active', 'amount' => 1000, 'currency' => 'IRT']);

        return Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'acc-'.uniqid(), 'data_limit_gb' => 10, 'status' => 'active',
        ], $attrs));
    }

    private function handler(): MockHandler
    {
        $handler = (new ReflectionProperty($this->fake::class, 'mockHandler'))->getValue($this->fake);
        assert($handler instanceof MockHandler);

        return $handler;
    }

    /** A 403 whose description Telegram actually sends — the half isPermanent() reads. */
    private function queueBlocked(): void
    {
        $this->handler()->append(new Response(403, [], json_encode([
            'ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user',
        ])));
    }

    private function queueRevokedToken(): void
    {
        $this->handler()->append(new Response(401, [], json_encode([
            'ok' => false, 'error_code' => 401, 'description' => 'Unauthorized',
        ])));
    }

    private function queueSent(int $n = 1): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->handler()->append(new Response(200, [], json_encode([
                'ok' => true, 'result' => ['message_id' => $i + 1, 'date' => 1000, 'chat' => ['id' => 1, 'type' => 'private']],
            ])));
        }
    }

    /** @return list<int> chat ids a sendMessage went to, in order */
    private function sentTo(): array
    {
        $out = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']) ?: [];
            $out[] = (int) ($body['chat_id'] ?? 0);
        }

        return $out;
    }

    private function myChatMember(Tenant $tenant, int $telegramId, string $status): void
    {
        $bot = ['id' => 123456, 'is_bot' => true, 'first_name' => 'Bot'];
        $this->dispatchUpdate($tenant, ['my_chat_member' => [
            'chat' => ['id' => $telegramId, 'type' => 'private', 'first_name' => 'C'],
            'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'C'],
            'date' => 1000,
            'old_chat_member' => ['status' => $status === 'kicked' ? 'member' : 'kicked', 'user' => $bot] + ($status === 'kicked' ? [] : ['until_date' => 0]),
            'new_chat_member' => ['status' => $status, 'user' => $bot] + ($status === 'kicked' ? ['until_date' => 0] : []),
        ]]);
    }

    // ── the stamp ───────────────────────────────────────────────────────

    /** The one place every sweep sends through classifies the 403, so it is the one place that stamps. */
    public function test_a_403_on_any_send_through_the_sender_stamps_the_customer(): void
    {
        $tenant = $this->shop();
        $gone = $this->customer($tenant, 5002);
        $this->queueBlocked();

        $outcome = TelegramSender::toTenantChat($tenant, 5002, fn (Nutgram $bot) => $bot->sendMessage(text: 'x', chat_id: 5002));

        $this->assertSame('skipped', $outcome);
        $this->assertTrue(BroadcastReach::isBlocked($gone->fresh()));
    }

    /** A revoked bot token is permanent too, and says nothing about the person: nobody is stamped for it. */
    public function test_a_dead_bot_token_stamps_nobody(): void
    {
        $tenant = $this->shop();
        $fine = $this->customer($tenant, 5002);
        $this->queueRevokedToken();

        $outcome = TelegramSender::toTenantChat($tenant, 5002, fn (Nutgram $bot) => $bot->sendMessage(text: 'x', chat_id: 5002));

        $this->assertSame('skipped', $outcome);
        $this->assertFalse(BroadcastReach::isBlocked($fine->fresh()), 'the shop owner deleting the bot is not the customer blocking it');
    }

    public function test_telegram_saying_kicked_stamps_and_member_clears(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant, 5002);

        $this->myChatMember($tenant, 5002, 'kicked');
        $this->assertTrue(BroadcastReach::isBlocked($customer->fresh()), 'Telegram said they blocked the bot');

        $this->myChatMember($tenant, 5002, 'member');
        $this->assertFalse(BroadcastReach::isBlocked($customer->fresh()), 'and said they unblocked it — before they typed a word');
    }

    public function test_a_stranger_blocking_the_bot_creates_no_customer(): void
    {
        $tenant = $this->shop();

        $this->myChatMember($tenant, 7777, 'kicked');

        $this->assertSame(0, BotUser::where('tenant_id', $tenant->id)->where('telegram_id', 7777)->count());
    }

    // ── broadcasts ──────────────────────────────────────────────────────

    /**
     * A segment broadcast neither counts nor sends to a stamped customer: the headcount the confirm
     * screen shows is the number of people the chain then reaches.
     */
    public function test_a_segment_broadcast_skips_stamped_customers_and_the_count_agrees(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 5001);
        $this->customer($tenant, 5002, blocked: true);
        $this->customer($tenant, 5003);
        $this->queueSent(20);

        $headcount = Segment::reachable($tenant, 'all')->count();
        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();

        $reached = array_values(array_unique(array_filter($this->sentTo(), fn ($id) => $id !== self::ADMIN || true)));
        $recipients = array_values(array_filter($reached, fn ($id) => in_array($id, [5001, 5002, 5003, self::ADMIN], true)));
        $this->assertNotContains(5002, $recipients);
        $this->assertContains(5001, $recipients);
        $this->assertContains(5003, $recipients);
        $this->assertSame(3, $headcount, 'the admin and the two reachable customers');
        $this->assertSame($headcount, count($recipients), 'what the seller confirmed is what went out');
    }

    /**
     * A chunk handed explicit ids (a raffle's entrants, an old scheduled draft) can still carry a
     * stamped customer. They are filed as blocked without asking Telegram again.
     */
    public function test_an_explicit_recipient_list_skips_a_stamped_customer_without_an_api_call(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 5001);
        $this->customer($tenant, 5002, blocked: true);
        $this->queueSent(1);   // exactly one answer: a second send would have nothing to consume

        (new BroadcastMessageJob($tenant->id, [5001, 5002], 'سلام', null, 'batch-x'))->handle();

        $this->assertSame([5001], $this->sentTo());
        $this->assertSame(1, (int) Cache::get('bcast:batch-x:sent'));
        $this->assertSame(1, (int) Cache::get('bcast:batch-x:blocked'), 'still reported, so the summary explains the gap');
    }

    // ── the sweeps ──────────────────────────────────────────────────────

    public function test_the_never_connected_nudge_skips_a_stamped_customer_and_does_not_burn_their_nudge(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $gone = $this->account($tenant, $panel, $this->customer($tenant, 5002, blocked: true), ['created_at' => now()->subDays(5)]);
        $fine = $this->account($tenant, $panel, $this->customer($tenant, 5001), ['created_at' => now()->subDays(5)]);
        $this->queueSent(5);

        $this->artisan('bot:notify-inactive')->assertSuccessful();

        $this->assertSame([5001], $this->sentTo());
        $this->assertTrue((bool) ($fine->fresh()->meta['inactive_notified'] ?? false));
        $this->assertFalse((bool) ($gone->fresh()->meta['inactive_notified'] ?? false), 'nudged the day they come back');
    }

    // ── the owner sees it ───────────────────────────────────────────────

    public function test_the_stats_screen_says_how_many_blocked_the_bot(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 5001);
        $this->customer($tenant, 5002, blocked: true);
        $this->customer($tenant, 5003, blocked: true);

        $this->tap($tenant, 'admin:stats', self::ADMIN);

        $this->assertStringContainsString('ربات را بلاک کرده‌اند: 2', $this->screenText());
    }

    public function test_a_shop_where_nobody_blocked_the_bot_gets_no_line_for_it(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 5001);

        $this->tap($tenant, 'admin:stats', self::ADMIN);

        $this->assertStringNotContainsString('بلاک', $this->screenText(), 'a zero line is a figure with nothing to act on');
    }

        /** The admin's customer list is not an audience: a blocked customer is still a customer to look up. */
    public function test_the_admin_customer_list_still_shows_a_blocked_customer(): void
    {
        $tenant = $this->shop();
        $gone = $this->customer($tenant, 5002, blocked: true);

        $this->tap($tenant, 'ausmode:all', self::ADMIN);

        $this->assertContains("auser:{$gone->id}", $this->callbacks(), 'listed, and one tap from their card');
        $this->assertSame(1, Segment::users($tenant, 'all')->where('bot_users.id', $gone->id)->count());
    }

    /**
     * The broadcast confirm screen's headcount is the number of chats the send goes to, with the
     * blocked customers named beside it rather than counted in.
     */
    public function test_the_broadcast_preview_counts_reachable_customers_and_says_how_many_were_left_out(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 5001);
        $this->customer($tenant, 5002, blocked: true);
        $this->customer($tenant, 5003, blocked: true);

        $this->tap($tenant, 'bcseg:all', self::ADMIN);
        $this->say($tenant, 'سلام به همه', self::ADMIN);

        $said = $this->everything();
        $this->assertStringContainsString('2 نفر)', $said, 'the admin and the one reachable customer');
        $this->assertStringContainsString('۲ نفر ربات را بلاک کرده‌اند', $said);
        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $this->assertSame(2, (int) $admin->meta['pending_broadcast']['count'], 'the figure «ارسال» then quotes');
    }

    /** A blocked customer's own message is proof enough that they are back: no update from Telegram needed. */
    public function test_any_message_from_a_blocked_customer_brings_them_back_into_the_audience(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 5002, blocked: true);
        $this->assertSame(0, Segment::reachable($tenant, 'all')->where('telegram_id', 5002)->count());

        $this->say($tenant, 'سلام', 5002);

        $this->assertSame(1, Segment::reachable($tenant, 'all')->where('telegram_id', 5002)->count());
    }

    /**
     * The mark stops MESSAGES. A wallet credit to «everyone» is money, and a customer who blocked
     * the bot still owns a wallet they will find the day they come back — so they are credited, just
     * not sent a notice that cannot arrive.
     */
    public function test_a_mass_wallet_credit_still_credits_a_blocked_customer_but_does_not_message_them(): void
    {
        $tenant = $this->shop();
        $this->customer($tenant, 5001);
        $gone = $this->customer($tenant, 5002, blocked: true);
        $this->queueSent(10);

        (new MassWalletCreditJob($tenant->id, 'all', 5000, null, 'mc-blk'))->handle(app(WalletService::class));

        $this->assertSame(5000, (int) $gone->fresh()->wallet_balance, 'their money, whether or not they can be told');
        $this->assertNotContains(5002, $this->sentTo());
        $this->assertContains(5001, $this->sentTo());
    }
}
