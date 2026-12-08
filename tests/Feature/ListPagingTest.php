<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\WalletTransaction;
use App\Support\Pager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The second page of every list a customer or an operator can open.
 *
 * Pager itself was tested, and so was the mini-app's paging, but not one of the bot's own page
 * callbacks — `whpage:` (wallet history), `ordpage:` (purchase history), `utpage:` (the customer's
 * tickets) and `atpage:` (the operator's queue) had zero references in the suite. They are the four
 * lists that grow without bound, so they are exactly the ones where «the 9th row does not exist»
 * goes unnoticed: nothing errors, the row is simply absent.
 *
 * ── The page number the customer reads ───────────────────────────────────────────────────────
 *
 * `Pager::label()` printed the ZERO-based page straight out of the callback data, so the first page
 * of every one of these lists said «صفحه ۰ از ۴» while `addNav()` drew «۱/۴» on the button directly
 * beneath it. Two numbers for one page on one screen. The only existing assertion looked at page 1,
 * where zero-based and one-based happen to differ by a digit nobody had reason to check.
 */
class ListPagingTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 700;

    private const CUSTOMER = 7777;

    private const OTHER = 7778;

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'pg', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PG', 'bot_username' => 'pgbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali', 'wallet_balance' => 50000]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OTHER, 'first_name' => 'Sara']);

        return $tenant;
    }

    private function customer(Tenant $tenant, int $telegramId = self::CUSTOMER): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $telegramId)->firstOrFail();
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── the number on the screen ────────────────────────────────────────

    public function test_the_first_page_calls_itself_one_not_zero(): void
    {
        // 30 rows over 8 per page: four pages, and the reader is on the first of them.
        $this->assertStringContainsString('صفحه ۱ از ۴', Pager::label(30, 0));
        $this->assertStringNotContainsString('صفحه ۰', Pager::label(30, 0));
    }

    public function test_every_page_agrees_with_the_marker_on_its_own_nav_button(): void
    {
        $total = 30;

        for ($page = 0; $page < Pager::pages($total); $page++) {
            $kb = InlineKeyboardMarkup::make();
            Pager::addNav($kb, $total, $page, fn (int $p) => "x:{$p}");

            // The middle button of the nav row is the position marker: «۲/۴».
            $marker = '';
            foreach ($kb->inline_keyboard[0] as $button) {
                if ($button->callback_data === "x:{$page}") {
                    $marker = (string) $button->text;
                }
            }

            [$shown] = explode('/', $marker, 2);
            $this->assertStringContainsString(
                "صفحه {$shown} از",
                Pager::label($total, $page),
                "the text and the button disagree about which page {$page} is",
            );
        }
    }

    public function test_the_range_still_belongs_to_the_page_it_names(): void
    {
        // The one-based rename must not have moved the rows: page 1 is still rows 1–8.
        $this->assertStringContainsString('۱–۸', Pager::label(30, 0));
        $this->assertStringContainsString('۹–۱۶', Pager::label(30, 1));
    }

    public function test_a_single_page_list_says_only_how_many_there_are(): void
    {
        $this->assertSame('۵ مورد', Pager::label(5, 0));
        $this->assertSame('', Pager::label(0, 0));
    }

    // ── 👛 wallet history ───────────────────────────────────────────────

    public function test_the_second_page_of_the_wallet_history_shows_the_rows_the_first_one_could_not(): void
    {
        $tenant = $this->shop();
        $user = $this->customer($tenant);

        for ($i = 1; $i <= 10; $i++) {
            WalletTransaction::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $user->id,
                'amount' => $i * 1000, 'type' => 'topup', 'description' => "txn-{$i}",
                'balance_after' => $i * 1000,
            ]);
        }

        // Newest first, so rows 10..3 are page one and 2..1 fall onto page two.
        $first = $this->tap($tenant, 'wallet:history');
        $second = $this->tap($tenant, 'whpage:1');

        // number_format, so the ledger prints «1,000» — Latin digits, as the screen sends them.
        $this->assertStringContainsString('1,000 تومان', $second, 'the oldest row is unreachable without paging');
        $this->assertStringNotContainsString('1,000 تومان', $first);
        $this->assertStringContainsString('صفحه ۲ از ۲', $second);
    }

    public function test_a_page_past_the_end_of_the_wallet_history_lands_on_the_last_one(): void
    {
        $tenant = $this->shop();
        $user = $this->customer($tenant);
        WalletTransaction::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id,
            'amount' => 5000, 'type' => 'topup', 'description' => 'only', 'balance_after' => 5000,
        ]);

        // Callback data is a string on a phone; «page 40» must not draw an empty ledger.
        $body = $this->tap($tenant, 'whpage:40');

        $this->assertStringContainsString('5,000 تومان', $body);
        $this->assertStringNotContainsString('هنوز تراکنشی ثبت نشده', $body);
    }

    public function test_the_wallet_history_never_pages_into_another_customers_ledger(): void
    {
        $tenant = $this->shop();
        $mine = $this->customer($tenant);
        $theirs = $this->customer($tenant, self::OTHER);

        for ($i = 1; $i <= 9; $i++) {
            WalletTransaction::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $mine->id,
                'amount' => 1000, 'type' => 'topup', 'description' => 'mine', 'balance_after' => 1000,
            ]);
        }
        WalletTransaction::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $theirs->id,
            'amount' => 999999, 'type' => 'topup', 'description' => 'theirs', 'balance_after' => 999999,
        ]);

        foreach (['wallet:history', 'whpage:1'] as $data) {
            $this->assertStringNotContainsString('999,999 تومان', $this->tap($tenant, $data));
        }
    }

    // ── 🧾 purchase history ─────────────────────────────────────────────

    public function test_the_second_page_of_the_purchase_history_reaches_the_older_orders(): void
    {
        $tenant = $this->shop();
        $user = $this->customer($tenant);

        $first = null;
        for ($i = 1; $i <= 10; $i++) {
            $order = Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
                'status' => 'active', 'amount' => 10000 + $i, 'currency' => 'IRT', 'meta' => [],
            ]);
            $first ??= $order;
        }

        $body = $this->tap($tenant, 'ordpage:1');

        $this->assertStringContainsString((string) $first->tracking_number, $body, 'the oldest purchase is unreachable');
        $this->assertStringContainsString('صفحه ۲ از ۲', $body);
    }

    public function test_paging_the_purchase_history_keeps_hiding_bookkeeping_orders(): void
    {
        $tenant = $this->shop();
        $user = $this->customer($tenant);

        for ($i = 1; $i <= 9; $i++) {
            Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
                'status' => 'active', 'amount' => 50000, 'currency' => 'IRT', 'meta' => [],
            ]);
        }
        // A zero-amount fulfilment: not a purchase, and paging must not be the way it leaks back in.
        $free = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => ['gift' => true],
        ]);

        $seen = $this->tap($tenant, 'menu:orders').$this->tap($tenant, 'ordpage:1');

        $this->assertStringNotContainsString((string) $free->tracking_number, $seen);
    }

    // ── 🎫 the customer's tickets ───────────────────────────────────────

    public function test_the_customer_can_page_to_their_older_open_tickets(): void
    {
        $tenant = $this->shop();
        $user = $this->customer($tenant);

        for ($i = 1; $i <= 10; $i++) {
            Ticket::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $user->id,
                'subject' => sprintf('ticket-subject-%02d', $i), 'status' => 'open',
                'last_message_at' => now()->subMinutes(60 - $i),
            ]);
        }

        $second = $this->tap($tenant, 'utpage:1');

        // Ordered by last_message_at descending, so the two oldest sit on page two.
        $this->assertStringContainsString('ticket-subject-01', $second);
        $this->assertStringNotContainsString('ticket-subject-01', $this->tap($tenant, 'menu:support'));
    }

    public function test_paging_the_ticket_list_never_shows_another_customers_ticket(): void
    {
        $tenant = $this->shop();
        $mine = $this->customer($tenant);
        $theirs = $this->customer($tenant, self::OTHER);

        for ($i = 1; $i <= 9; $i++) {
            Ticket::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $mine->id,
                'subject' => "mine-{$i}", 'status' => 'open', 'last_message_at' => now()->subMinutes($i),
            ]);
        }
        Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $theirs->id,
            'subject' => 'somebody-elses-problem', 'status' => 'open', 'last_message_at' => now(),
        ]);

        foreach (['menu:support', 'utpage:1'] as $data) {
            $this->assertStringNotContainsString('somebody-elses-problem', $this->tap($tenant, $data));
        }
    }

    // ── 🎫 the operator's queue ─────────────────────────────────────────

    public function test_the_operator_can_page_to_the_oldest_tickets_in_the_queue(): void
    {
        $tenant = $this->shop();
        $user = $this->customer($tenant);

        for ($i = 1; $i <= 10; $i++) {
            Ticket::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $user->id,
                'subject' => sprintf('queued-%02d', $i), 'status' => 'open',
                'last_message_at' => now()->subMinutes(60 - $i),
            ]);
        }

        $second = $this->tap($tenant, 'atpage:1', from: self::ADMIN);

        $this->assertStringContainsString('queued-01', $second);
        $this->assertStringContainsString('صفحه ۲ از ۲', $second);
    }

    public function test_a_customer_cannot_page_the_operators_queue(): void
    {
        $tenant = $this->shop();
        $user = $this->customer($tenant);
        Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id,
            'subject' => 'internal-queue-row', 'status' => 'open', 'last_message_at' => now(),
        ]);

        $this->assertStringNotContainsString('internal-queue-row', $this->tap($tenant, 'atpage:0'));
    }

    // ── 📦 services, the list that already paged ────────────────────────

    public function test_the_service_list_page_marker_matches_its_text(): void
    {
        $tenant = $this->shop();
        $user = $this->customer($tenant);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);

        for ($i = 1; $i <= 10; $i++) {
            $order = Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
                'status' => 'active', 'amount' => 10000, 'currency' => 'IRT', 'meta' => [],
            ]);
            Account::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
                'panel_id' => $panel->id, 'external_id' => "svc-{$i}", 'sub_token' => "t{$i}",
                'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 10,
                'expires_at' => now()->addMonth(),
            ]);
        }

        $first = $this->tap($tenant, 'menu:services');

        $this->assertStringContainsString('صفحه ۱ از ۲', $first);
        $this->assertStringContainsString('۱/۲', $first, 'the nav button says the same thing');
    }
}
