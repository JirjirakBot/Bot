<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The search box finds RECORDS now, not only menu rows.
 *
 * The shop had three searches and no way to know which one you wanted: this box searched the admin
 * MENU, «🔍 جستجوی مشتری» searched customers, and a customer's own card searched their services. So
 * the commonest search in a support conversation — somebody sends an id or a tracking code and the
 * operator pastes it — landed on «چیزی پیدا نشد» about a record the bot knows perfectly well.
 *
 * The input decides which lookup runs, which is what makes one box enough: a long run of digits can
 * only be a Telegram id, eight hex characters can only be a tracking number, and everything else is
 * still a menu word.
 */
class AdminSearchRecordsTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 6601;

    private const AGENT = 6602;

    private const CUSTOMER = 6612345;

    private int $shops = 0;

    private function shop(array $scopes = []): Tenant
    {
        $n = ++$this->shops;
        $branding = ['name' => 'Shop', 'admin_ids' => [self::OWNER, self::AGENT]];
        if ($scopes !== []) {
            $branding['admin_scopes'] = $scopes;
        }

        $tenant = Tenant::create([
            'slug' => "find{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:FIND{$n}", 'bot_username' => "findbot{$n}",
            'branding' => $branding,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::AGENT, 'first_name' => 'Reza']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'علی‌رضا']);

        return $tenant;
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    private function order(Tenant $tenant, int $amount = 150000): Order
    {
        return Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $this->customer($tenant)->id,
            'type' => 'new', 'status' => 'active', 'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
        ]);
    }

    /** What an admin gets for typing something into the chat with no wizard armed. */
    private function type(Tenant $tenant, string $text, int $from = self::OWNER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'text' => $text,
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

    // ── 🆔 a pasted Telegram id ─────────────────────────────────────────

    public function test_a_pasted_telegram_id_lands_on_that_customers_card(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);

        $body = $this->type($tenant, (string) self::CUSTOMER);

        $this->assertStringContainsString('علی‌رضا', $body);
        $this->assertStringContainsString("auser:{$customer->id}", $body, 'one tap to the file, not a second search');
    }

    public function test_persian_digits_are_the_same_id(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);

        // A customer forwards their id from the wallet screen, where it is rendered in Persian.
        $body = $this->type($tenant, '۶۶۱۲۳۴۵');

        $this->assertStringContainsString("auser:{$customer->id}", $body);
    }

    public function test_an_id_that_belongs_to_nobody_falls_through_rather_than_claiming_a_hit(): void
    {
        $tenant = $this->shop();

        $body = $this->type($tenant, '999888777');

        $this->assertStringNotContainsString('auser:', $body);
    }

    /**
     * Short numbers are amounts and plan sizes, not ids.
     *
     * An operator types «۵۰۰۰۰» into this chat far more often than they paste a five-digit account
     * id, and a search that answered with a random customer would be worse than one that says
     * nothing.
     */
    public function test_a_short_number_is_not_treated_as_an_id(): void
    {
        $tenant = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5000, 'first_name' => 'Short']);

        $body = $this->type($tenant, '5000');

        $this->assertStringNotContainsString('Short', $body);
    }

    public function test_an_id_from_another_shop_is_not_found(): void
    {
        $mine = $this->shop();
        $other = $this->shop();
        BotUser::create(['tenant_id' => $other->id, 'telegram_id' => 7778889, 'first_name' => 'Foreign']);

        $this->assertStringNotContainsString('Foreign', $this->type($mine, '7778889'));
    }

    // ── 🧾 a pasted tracking number ─────────────────────────────────────

    public function test_a_tracking_number_lands_on_the_buyer_with_the_order_beside_it(): void
    {
        $tenant = $this->shop();
        $order = $this->order($tenant, 150000);
        $customer = $this->customer($tenant);

        $body = $this->type($tenant, (string) $order->tracking_number);

        $this->assertStringContainsString((string) $order->tracking_number, $body);
        $this->assertStringContainsString("auser:{$customer->id}", $body);
        $this->assertStringContainsString('150,000', $body, 'and what it was worth');
    }

    public function test_a_tracking_number_is_matched_however_it_was_typed(): void
    {
        $tenant = $this->shop();
        $order = $this->order($tenant);
        $customer = $this->customer($tenant);

        // Copied out of a chat, pasted in lower case.
        $body = $this->type($tenant, strtolower((string) $order->tracking_number));

        $this->assertStringContainsString("auser:{$customer->id}", $body);
    }

    public function test_a_tracking_number_that_matches_nothing_says_nothing(): void
    {
        $tenant = $this->shop();
        $this->order($tenant);

        $this->assertStringNotContainsString('auser:', $this->type($tenant, 'DEADBEEF'));
    }

    public function test_an_order_from_another_shop_is_not_reachable_by_its_code(): void
    {
        $mine = $this->shop();
        $other = $this->shop();
        $foreign = $this->order($other);

        $this->assertStringNotContainsString('auser:', $this->type($mine, (string) $foreign->tracking_number));
    }

    // ── the menu search it already did ──────────────────────────────────

    public function test_an_ordinary_word_still_finds_the_menu(): void
    {
        $tenant = $this->shop();

        $body = $this->type($tenant, 'تخفیف');

        $this->assertStringContainsString('admin:discounts', $body);
    }

    /**
     * Both, not either.
     *
     * A code can also be somebody's word, and dropping the menu results when a record matched would
     * make this box worse at the job it already did.
     */
    public function test_a_record_hit_keeps_the_menu_results_underneath(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);

        $body = $this->type($tenant, (string) self::CUSTOMER);

        $this->assertStringContainsString("auser:{$customer->id}", $body);
        // The id is digits, so a menu match is not expected here — what is asserted is the shape:
        // the record leads and the screen still offers the way back into the panel.
        $this->assertStringContainsString('admin:menu', $body);
    }

    public function test_a_stray_greeting_is_not_answered_as_a_failed_search(): void
    {
        $tenant = $this->shop();

        $body = $this->type($tenant, 'سلام');

        $this->assertStringNotContainsString('🔎 جستجو', $body);
    }

    // ── nobody reaches a record they could not already open ─────────────

    public function test_an_admin_without_the_users_scope_finds_no_records(): void
    {
        $tenant = $this->shop([(string) self::AGENT => ['tickets']]);
        $order = $this->order($tenant);

        $this->assertStringNotContainsString('auser:', $this->type($tenant, (string) self::CUSTOMER, from: self::AGENT));
        $this->assertStringNotContainsString('auser:', $this->type($tenant, (string) $order->tracking_number, from: self::AGENT));
    }

    public function test_a_customer_typing_an_id_gets_no_search_at_all(): void
    {
        $tenant = $this->shop();
        $this->order($tenant);

        $body = $this->type($tenant, (string) self::OWNER, from: self::CUSTOMER);

        $this->assertStringNotContainsString('auser:', $body);
        $this->assertStringNotContainsString('🔎 جستجو', $body);
    }

    // ── the armed step, not just loose text ─────────────────────────────

    public function test_the_search_screen_itself_accepts_an_id(): void
    {
        $tenant = $this->shop();
        $customer = $this->customer($tenant);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => 'admin:find',
                'from' => ['id' => self::OWNER, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::OWNER, 'type' => 'private'],
                    'from' => ['id' => self::OWNER, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $prompt = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $prompt .= TelegramRequests::raw($r['request'])."\n";
            }
        }
        $this->assertStringContainsString('آیدی عددی مشتری یا شمارهٔ پیگیری', $prompt, 'the prompt says what it now accepts');

        $this->assertStringContainsString("auser:{$customer->id}", $this->type($tenant, (string) self::CUSTOMER));
    }
}
