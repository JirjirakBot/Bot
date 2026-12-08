<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\RefundRequest;
use App\Models\Tenant;
use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The admin root as an inbox, and the record the bot kept but never showed.
 *
 * Two halves of the same complaint. The root menu listed seven hubs and one number, so everything
 * else needing a person — an unanswered ticket, a refund request, a server that stopped answering —
 * was announced only by a push notification into a channel a busy shop has muted. And `AuditLog`,
 * written from 149 places, was readable only in the Filament web console: a surface most sellers
 * never open and a scoped agent has no account for.
 *
 * The property that matters most here is agreement: the «امروز» block and the hub badge are two
 * renderings of one count, and a queue that says «۳» over a badge that says «۵» is worse than
 * neither, because the operator now has to work out which is lying.
 */
class AdminInboxTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 2201;

    private const AGENT = 2202;

    private const CUSTOMER = 2299;

    private int $shops = 0;

    private function shop(array $scopes = []): Tenant
    {
        $n = ++$this->shops;
        $branding = ['name' => 'Shop', 'admin_ids' => [self::OWNER, self::AGENT]];
        if ($scopes !== []) {
            $branding['admin_scopes'] = $scopes;
        }

        $tenant = Tenant::create([
            'slug' => "inbox{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:INB{$n}", 'bot_username' => "inbbot{$n}",
            'branding' => $branding,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::AGENT, 'first_name' => 'Reza']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);

        return $tenant;
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    private function waitingTicket(Tenant $tenant, string $subject = 'سؤال'): Ticket
    {
        $ticket = Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->customer($tenant)->id,
            'subject' => $subject, 'status' => 'open', 'last_message_at' => now(),
        ]);
        $ticket->post('user', $subject);

        return $ticket->fresh();
    }

    private function pendingReceipt(Tenant $tenant): void
    {
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->customer($tenant)->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
        Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
            'receipt_path' => 'receipts/x.jpg',
        ]);
    }

    private function pendingRefund(Tenant $tenant): void
    {
        $user = $this->customer($tenant);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
            'external_id' => 'e'.$order->id, 'sub_token' => 't'.$order->id,
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 10,
            'expires_at' => now()->addMonth(),
        ]);
        RefundRequest::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'account_id' => $account->id,
            'order_id' => $order->id, 'status' => 'pending', 'reason' => 'کار نمی‌کند',
        ]);
    }

    private function downPanel(Tenant $tenant): void
    {
        Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'DE',
            'base_url' => 'http://p'.random_int(1, 999999).'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'unreachable', 'audience' => 'all',
        ]);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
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

    // ── 📌 امروز ────────────────────────────────────────────────────────

    public function test_the_root_lists_what_is_actually_waiting(): void
    {
        $tenant = $this->shop();
        $this->waitingTicket($tenant);
        $this->waitingTicket($tenant);
        $this->pendingReceipt($tenant);
        $this->pendingRefund($tenant);
        $this->downPanel($tenant);

        $body = $this->tap($tenant, 'admin:menu');

        $this->assertStringContainsString('📌 امروز', $body);
        $this->assertStringContainsString('۲ تیکت منتظر پاسخ', $body);
        $this->assertStringContainsString('۱ رسید در انتظار بررسی', $body);
        $this->assertStringContainsString('۱ درخواست بازگشت وجه', $body);
        $this->assertStringContainsString('۱ سرور در دسترس نیست', $body);
    }

    /** A block that always lists four zeros is a block people stop reading. */
    public function test_a_quiet_shop_gets_no_block_at_all(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'admin:menu');

        $this->assertStringNotContainsString('📌 امروز', $body);
    }

    public function test_only_what_is_waiting_is_listed(): void
    {
        $tenant = $this->shop();
        $this->waitingTicket($tenant);

        $body = $this->tap($tenant, 'admin:menu');

        $this->assertStringContainsString('تیکت منتظر پاسخ', $body);
        $this->assertStringNotContainsString('درخواست بازگشت وجه', $body);
        $this->assertStringNotContainsString('سرور در دسترس نیست', $body);
    }

    /**
     * A ticket the desk has already answered is not a backlog item.
     *
     * `post('admin')` writes `pending`, which is «waiting on the customer» — counting it would mark
     * every answered ticket as outstanding, which is most of them.
     */
    public function test_an_answered_ticket_is_not_counted_as_waiting(): void
    {
        $tenant = $this->shop();
        $this->waitingTicket($tenant)->post('admin', 'پاسخ');

        $this->assertStringNotContainsString('📌 امروز', $this->tap($tenant, 'admin:menu'));
    }

    /** A support agent is not told about money they cannot open. */
    public function test_each_line_is_filtered_by_the_readers_own_scopes(): void
    {
        $tenant = $this->shop([(string) self::AGENT => ['tickets']]);
        $this->waitingTicket($tenant);
        $this->pendingRefund($tenant);
        $this->downPanel($tenant);

        $body = $this->tap($tenant, 'admin:menu', from: self::AGENT);

        $this->assertStringContainsString('تیکت منتظر پاسخ', $body);
        $this->assertStringNotContainsString('درخواست بازگشت وجه', $body);
        $this->assertStringNotContainsString('سرور در دسترس نیست', $body);
    }

    public function test_nothing_leaks_from_another_shop(): void
    {
        $mine = $this->shop();
        $other = $this->shop();
        $this->waitingTicket($other);
        $this->downPanel($other);

        $this->assertStringNotContainsString('📌 امروز', $this->tap($mine, 'admin:menu'));
    }

    // ── بَج روی هاب‌ها ──────────────────────────────────────────────────

    public function test_the_hub_that_holds_the_backlog_carries_its_number(): void
    {
        $tenant = $this->shop();
        $this->waitingTicket($tenant);
        $this->waitingTicket($tenant);
        $this->waitingTicket($tenant);

        $body = $this->tap($tenant, 'admin:menu');

        $this->assertStringContainsString('👥 مشتریان و نمایندگان (۳)', $body);
    }

    /** The two renderings of one count must agree, which is why there is one definition. */
    public function test_the_block_and_the_badge_never_disagree(): void
    {
        $tenant = $this->shop();
        foreach (range(1, 4) as $i) {
            $this->waitingTicket($tenant, "t{$i}");
        }

        $body = $this->tap($tenant, 'admin:menu');

        $this->assertStringContainsString('۴ تیکت منتظر پاسخ', $body);
        $this->assertStringContainsString('مشتریان و نمایندگان (۴)', $body);
    }

    public function test_a_hub_with_nothing_waiting_carries_no_badge(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'admin:menu');

        $this->assertStringContainsString('👥 مشتریان و نمایندگان', $body);
        $this->assertStringNotContainsString('مشتریان و نمایندگان (', $body);
    }

    public function test_a_down_server_badges_the_vpn_hub(): void
    {
        $tenant = $this->shop();
        $this->downPanel($tenant);

        // The servers are under «🖥 سرورها و پلن‌ها» now; the old catalogue hub was split by product.
        $this->assertStringContainsString('🖥 سرورها و پلن‌ها (۱)', $this->tap($tenant, 'admin:menu'));
    }

    // ── 📜 رویدادها ─────────────────────────────────────────────────────

    private function record(Tenant $tenant, string $action, ?int $actor = self::OWNER): void
    {
        AuditLog::record($tenant->id, $action, $actor, $tenant, ['x' => 1]);
    }

    public function test_the_feed_names_the_action_the_person_and_the_time(): void
    {
        $tenant = $this->shop();
        $this->record($tenant, 'plans.bulk_price');

        $body = $this->tap($tenant, 'admin:audit');

        $this->assertStringContainsString('تغییر گروهی قیمت', $body, 'in the shop\'s own words, not the raw key');
        $this->assertStringContainsString('Owner', $body);
        $this->assertStringContainsString('🏪 فروشگاه', $body, 'and which record it happened to');
    }

    public function test_an_action_with_no_persian_name_still_shows_its_key(): void
    {
        $tenant = $this->shop();
        $this->record($tenant, 'some.brand_new_action');

        $this->assertStringContainsString('some.brand_new_action', $this->tap($tenant, 'admin:audit'));
    }

    public function test_a_system_action_is_named_as_the_system_rather_than_left_blank(): void
    {
        $tenant = $this->shop();
        $this->record($tenant, 'ticket.released', actor: null);

        $this->assertStringContainsString('سیستم', $this->tap($tenant, 'admin:audit'));
    }

    public function test_the_filters_narrow_by_family(): void
    {
        $tenant = $this->shop();
        $this->record($tenant, 'plans.bulk_price');
        $this->record($tenant, 'ticket.assigned');

        $money = $this->tap($tenant, 'audit:money:0');
        $this->assertStringContainsString('تغییر گروهی قیمت', $money);
        $this->assertStringNotContainsString('واگذاری تیکت', $money);

        $people = $this->tap($tenant, 'audit:people:0');
        $this->assertStringContainsString('واگذاری تیکت', $people);
        $this->assertStringNotContainsString('تغییر گروهی قیمت', $people);
    }

    public function test_an_empty_filter_says_so_and_keeps_its_tabs(): void
    {
        $tenant = $this->shop();
        $this->record($tenant, 'ticket.assigned');

        $body = $this->tap($tenant, 'audit:money:0');

        $this->assertStringContainsString('در این دسته رویدادی ثبت نشده', $body);
        $this->assertStringContainsString('audit:all:0', $body);
    }

    public function test_the_feed_pages(): void
    {
        $tenant = $this->shop();
        foreach (range(1, 10) as $i) {
            $this->record($tenant, "some.action_{$i}");
        }

        $second = $this->tap($tenant, 'audit:all:1');

        $this->assertStringContainsString('some.action_1', $second, 'newest first, so the oldest is on page two');
        $this->assertStringContainsString('صفحه ۲ از ۲', $second);
    }

    public function test_an_unknown_filter_falls_back_to_all(): void
    {
        $tenant = $this->shop();
        $this->record($tenant, 'ticket.assigned');

        $this->assertStringContainsString('واگذاری تیکت', $this->tap($tenant, 'audit:nonsense:0'));
    }

    /**
     * Full admins only.
     *
     * The feed names amounts, customers and decisions from every corner of the shop, so gating it by
     * any single scope would be a way around the scope an agent was given.
     */
    public function test_a_scoped_admin_cannot_read_the_feed(): void
    {
        $tenant = $this->shop([(string) self::AGENT => ['tickets']]);
        $this->record($tenant, 'plans.bulk_price');

        $this->assertStringNotContainsString('تغییر گروهی قیمت', $this->tap($tenant, 'admin:audit', from: self::AGENT));
    }

    public function test_a_customer_cannot_read_the_feed(): void
    {
        $tenant = $this->shop();
        $this->record($tenant, 'plans.bulk_price');

        $this->assertStringNotContainsString('تغییر گروهی قیمت', $this->tap($tenant, 'admin:audit', from: self::CUSTOMER));
    }

    public function test_the_feed_never_shows_another_shops_events(): void
    {
        $mine = $this->shop();
        $other = $this->shop();
        $this->record($other, 'plans.bulk_price');

        $this->assertStringContainsString('هنوز رویدادی ثبت نشده', $this->tap($mine, 'admin:audit'));
    }

    public function test_a_service_adjustment_and_a_replacement_are_about_people(): void
    {
        $tenant = $this->shop();
        $this->record($tenant, 'service.time_adjusted');
        $this->record($tenant, 'replacement.approved');

        $people = $this->tap($tenant, 'audit:people:0');
        $this->assertStringContainsString('service.time_adjusted', $people);
        $this->assertStringContainsString('replacement.approved', $people);
    }
}
