<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\PurchaseReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🧾 گزارش خرید» — a customer's orders over a date range, for the admin and for the customer.
 *
 * Today is pinned to ۴ مهر ۱۴۰۵ (2026-09-26) so the Jalali month presets have a known answer.
 */
class PurchaseReportTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const BUYER = 5551;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 9, 26, 12, 0, 0, config('app.timezone')));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{Tenant, BotUser, Plan} */
    private function world(): array
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "rep{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:R{$n}", 'bot_username' => "repbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => ['bot' => true, 'sales' => true],
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'پلن طلایی',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Sara']);

        return [$tenant, $user, $plan];
    }

    private function order(BotUser $user, ?Plan $plan, int $amount, string $status, string $at): Order
    {
        $order = Order::create([
            'tenant_id' => $user->tenant_id, 'bot_user_id' => $user->id, 'plan_id' => $plan?->id, 'type' => 'new',
            'status' => $status, 'amount' => $amount, 'currency' => 'IRT',
        ]);
        $order->forceFill(['created_at' => Carbon::parse($at, config('app.timezone'))])->save();

        return $order;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);
    }

    private function send(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => $from === self::BUYER ? 'Sara' : 'C'],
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
                $uri = (string) $r['request']->getUri();
                $out .= (str_contains($uri, 'sendDocument') ? "[sendDocument]\n" : '')
                    .urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function awaiting(Tenant $tenant, int $telegramId): ?string
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $telegramId)->first()?->meta['awaiting'] ?? null;
    }

    // ── the helper ──────────────────────────────────────────────────────

    public function test_a_typed_jalali_date_is_that_day_in_tehran(): void
    {
        $this->assertSame('2026-09-23 00:00:00', PurchaseReport::parseDay('۱۴۰۵/۰۷/۰۱')?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-23', PurchaseReport::parseDay('1405-7-1')?->format('Y-m-d'));
        $this->assertSame('2026-09-23', PurchaseReport::parseDay('2026/09/23')?->format('Y-m-d'), 'a Gregorian date is read too');
        $this->assertNull(PurchaseReport::parseDay('۱۴۰۵/۱۳/۰۱'));
        $this->assertNull(PurchaseReport::parseDay('1405/08/31'), 'آبان has 30 days');
        $this->assertNull(PurchaseReport::parseDay('دیروز'));
    }

    public function test_the_presets_are_tehran_days_and_jalali_months(): void
    {
        [$from, $to] = PurchaseReport::preset('7d');
        $this->assertSame(['2026-09-20 00:00:00', '2026-09-26 23:59:59'], [$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')]);

        // «این ماه» is مهر ۱۴۰۵ — 1 مهر (Sep 23) to 30 مهر (Oct 22).
        [$from, $to] = PurchaseReport::preset('month');
        $this->assertSame(['2026-09-23', '2026-10-22'], [$from->format('Y-m-d'), $to->format('Y-m-d')]);

        // «ماه قبل» is شهریور — 31 days, Aug 23 to Sep 22.
        [$from, $to] = PurchaseReport::preset('prev');
        $this->assertSame(['2026-08-23', '2026-09-22'], [$from->format('Y-m-d'), $to->format('Y-m-d')]);

        $this->assertNull(PurchaseReport::preset('year'));
    }

    public function test_the_callback_key_round_trips_and_rejects_nonsense(): void
    {
        $day = PurchaseReport::parseDay('۱۴۰۵/۰۷/۰۱');
        $this->assertSame('20260923', PurchaseReport::key($day));
        $this->assertTrue(PurchaseReport::fromKey('20260923')->eq($day));
        $this->assertNull(PurchaseReport::fromKey('20261341'));
        $this->assertNull(PurchaseReport::fromKey('x'));
    }

    public function test_last_month_in_farvardin_is_the_previous_years_esfand_leap_or_not(): void
    {
        // ۵ فروردین ۱۴۰۴: «ماه قبل» is اسفند ۱۴۰۳, a leap year — 30 days.
        [$from, $to] = PurchaseReport::preset('prev', Carbon::create(2025, 3, 25, 12, 0, 0, config('app.timezone')));
        $this->assertSame(['2025-02-19', '2025-03-20'], [$from->format('Y-m-d'), $to->format('Y-m-d')]);
        $this->assertSame('۱۴۰۳/۱۲/۳۰', Num::persian(Jalali::date($to)));

        // ۵ فروردین ۱۴۰۵: اسفند ۱۴۰۴ has 29.
        [$from, $to] = PurchaseReport::preset('prev', Carbon::create(2026, 3, 25, 12, 0, 0, config('app.timezone')));
        $this->assertSame(['2026-02-20', '2026-03-20'], [$from->format('Y-m-d'), $to->format('Y-m-d')]);
    }

    public function test_this_month_in_esfand_ends_the_day_before_nowruz(): void
    {
        [$from, $to] = PurchaseReport::preset('month', Carbon::create(2026, 3, 1, 12, 0, 0, config('app.timezone')));

        $this->assertSame(['2026-02-20 00:00:00', '2026-03-20 23:59:59'], [$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')]);
    }

    public function test_a_date_in_arabic_digits_or_with_dashes_is_read(): void
    {
        $this->assertSame('2026-09-23', PurchaseReport::parseDay('١٤٠٥/٠٧/٠١')?->format('Y-m-d'));
        $this->assertSame('2026-09-23', PurchaseReport::parseDay(' ۱۴۰۵-۷-۱ ')?->format('Y-m-d'));
        $this->assertSame('2025-03-20', PurchaseReport::parseDay('۱۴۰۳/۱۲/۳۰')?->format('Y-m-d'), 'اسفند ۳۰ exists in a leap year');
        $this->assertNull(PurchaseReport::parseDay('۱۴۰۴/۱۲/۳۰'), '…and not in a common one');
    }

    public function test_an_order_at_the_edges_of_the_range_is_inside_it(): void
    {
        [, $user, $plan] = $this->world();
        $this->order($user, $plan, 111000, 'active', '2026-09-23 00:00:00'); // first second of ۱ مهر
        $this->order($user, $plan, 222000, 'active', '2026-10-22 23:59:59'); // last second of ۳۰ مهر
        $this->order($user, $plan, 333000, 'active', '2026-09-22 23:59:59'); // شهریور
        $this->order($user, $plan, 444000, 'active', '2026-10-23 00:00:00'); // آبان

        $totals = PurchaseReport::totals($user, ...PurchaseReport::preset('month'));

        $this->assertSame(['count' => 2, 'paid' => 333000, 'paid_count' => 2, 'topups' => 0], $totals);
    }

    public function test_the_file_escapes_a_cell_a_spreadsheet_would_run(): void
    {
        [, $user, $plan] = $this->world();
        $plan->update(['name' => '=HYPERLINK("http://evil.test","x")']);
        $this->order($user, $plan, 200000, 'active', '2026-09-24 10:00');

        $csv = PurchaseReport::csv($user, ...PurchaseReport::preset('7d'));

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',"=HYPERLINK', $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
    }

    public function test_every_report_button_fits_telegrams_64_bytes(): void
    {
        [$tenant, $user, $plan] = $this->world();
        // A large customer id and a far range with many pages — the longest callbacks this screen draws.
        $user->forceFill(['id' => 2147483000])->save();
        for ($i = 0; $i < 25; $i++) {
            $this->order($user, $plan, 1000 + $i, 'active', '2026-09-2'.(4 + $i % 2).' 10:00');
        }

        $this->tap($tenant, "ausrepc:{$user->id}");
        $this->send($tenant, '۱۳۰۰/۰۱/۰۱');
        $body = $this->tap($tenant, "ausrept:{$user->id}")
            .$this->tap($tenant, "ausrepv:{$user->id}:19210321:20260926:1");

        preg_match_all('/"callback_data":"([^"]*)"/', $body, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $data) {
            $this->assertLessThanOrEqual(64, strlen($data), $data);
        }
        $this->assertStringContainsString("ausrepv:{$user->id}:19210321:20260926:2", $body);
    }

    public function test_a_tampered_or_reversed_range_in_a_button_is_refused(): void
    {
        [$tenant, $user, $plan] = $this->world();
        $this->order($user, $plan, 555000, 'active', '2026-09-24 10:00');

        $this->assertStringNotContainsString('555,000', $this->tap($tenant, 'ordrepv:20260926:20260920:0', self::BUYER));
        $this->assertStringNotContainsString('555,000', $this->tap($tenant, 'ordrepv:2026xx26:20260920:0', self::BUYER));
        $this->assertStringNotContainsString('[sendDocument]', $this->tap($tenant, 'ordrepd:20260926:20260920', self::BUYER));
    }

    public function test_cancel_on_the_custom_range_goes_back_to_the_report_menu(): void
    {
        [$tenant] = $this->world();

        $this->tap($tenant, 'ordrepc', self::BUYER);
        $body = $this->tap($tenant, 'cancel', self::BUYER);

        $this->assertNull($this->awaiting($tenant, self::BUYER));
        $this->assertStringContainsString('ordrepc', $body, 'back on the report menu');
    }

    // ── the admin's report ──────────────────────────────────────────────

    public function test_the_admin_sees_the_customers_orders_in_the_range_with_totals(): void
    {
        [$tenant, $user, $plan] = $this->world();
        $this->order($user, $plan, 200000, 'active', '2026-09-24 10:00');
        $this->order($user, $plan, 150000, 'pending', '2026-09-25 10:00');
        $this->order($user, $plan, 999000, 'active', '2026-07-01 10:00');   // outside 30 days
        $other = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7777, 'first_name' => 'X']);
        $this->order($other, $plan, 888000, 'active', '2026-09-24 10:00'); // someone else

        $body = $this->tap($tenant, "ausrepp:{$user->id}:30d");

        $this->assertStringContainsString('پلن طلایی', $body);
        $this->assertStringContainsString('200,000', $body);
        $this->assertStringContainsString('در انتظار پرداخت', $body, 'a pending invoice is listed…');
        $this->assertStringNotContainsString('350,000', $body, '…but not counted as paid');
        $this->assertStringNotContainsString('999,000', $body);
        $this->assertStringNotContainsString('888,000', $body);

        $totals = PurchaseReport::totals($user, ...PurchaseReport::preset('30d'));
        $this->assertSame(['count' => 2, 'paid' => 200000, 'paid_count' => 1, 'topups' => 0], $totals);
    }

    public function test_the_user_page_offers_the_report(): void
    {
        [$tenant, $user] = $this->world();

        $this->assertStringContainsString("ausrep:{$user->id}", $this->tap($tenant, "auser:{$user->id}"));
    }

    public function test_the_custom_range_is_two_steps_and_refuses_an_end_before_the_start(): void
    {
        [$tenant, $user, $plan] = $this->world();
        $this->order($user, $plan, 200000, 'active', '2026-09-24 10:00');
        $this->order($user, $plan, 777000, 'active', '2026-09-26 10:00'); // after the range

        $this->tap($tenant, "ausrepc:{$user->id}");
        $this->assertSame("ausrepfrom:{$user->id}", $this->awaiting($tenant, self::ADMIN));

        $this->send($tenant, 'فردا');
        $this->assertSame("ausrepfrom:{$user->id}", $this->awaiting($tenant, self::ADMIN), 'not a date — asked again');

        $this->send($tenant, '۱۴۰۵/۰۷/۰۱');
        $this->assertSame("ausrepto:{$user->id}", $this->awaiting($tenant, self::ADMIN));

        $this->send($tenant, '۱۴۰۵/۰۶/۰۱');
        $this->assertSame("ausrepto:{$user->id}", $this->awaiting($tenant, self::ADMIN), 'an end before the start is refused');

        $body = $this->send($tenant, '۱۴۰۵/۰۷/۰۳'); // 2026-09-25, inclusive
        $this->assertNull($this->awaiting($tenant, self::ADMIN));
        $this->assertStringContainsString('200,000', $body);
        $this->assertStringNotContainsString('777,000', $body);
    }

    public function test_the_custom_range_can_end_today_with_one_tap(): void
    {
        [$tenant, $user, $plan] = $this->world();
        $this->order($user, $plan, 777000, 'active', '2026-09-26 10:00');

        $this->tap($tenant, "ausrepc:{$user->id}");
        $this->send($tenant, '۱۴۰۵/۰۷/۰۱');
        $body = $this->tap($tenant, "ausrept:{$user->id}");

        $this->assertStringContainsString('777,000', $body);
        $this->assertNull($this->awaiting($tenant, self::ADMIN));
    }

    public function test_an_admin_cannot_report_on_another_shops_customer(): void
    {
        [$tenant] = $this->world();
        [, $stranger, $plan] = $this->world();
        $this->order($stranger, $plan, 555000, 'active', '2026-09-24 10:00');

        $body = $this->tap($tenant, "ausrepp:{$stranger->id}:30d");

        $this->assertStringNotContainsString('555,000', $body);
        $this->assertStringContainsString('پیدا نشد', $body);
    }

    public function test_a_customer_cannot_open_the_admin_report(): void
    {
        [$tenant, $user, $plan] = $this->world();
        $this->order($user, $plan, 555000, 'active', '2026-09-24 10:00');

        $body = $this->tap($tenant, "ausrepp:{$user->id}:30d", self::BUYER);

        $this->assertStringNotContainsString('555,000', $body);
    }

    public function test_a_long_report_pages_and_offers_the_file(): void
    {
        [$tenant, $user, $plan] = $this->world();
        for ($i = 0; $i < 12; $i++) {
            $this->order($user, $plan, 100000 + $i, 'active', '2026-09-2'.(4 + $i % 2).' 10:00');
        }

        $body = $this->tap($tenant, "ausrepp:{$user->id}:7d");
        $this->assertStringContainsString("ausrepv:{$user->id}:20260920:20260926:1", $body);
        $this->assertStringContainsString("ausrepd:{$user->id}:20260920:20260926", $body);

        $file = $this->tap($tenant, "ausrepd:{$user->id}:20260920:20260926");
        $this->assertStringContainsString('[sendDocument]', $file);
    }

    // ── the customer's own ──────────────────────────────────────────────

    public function test_the_purchase_history_offers_the_report(): void
    {
        [$tenant, $user, $plan] = $this->world();
        $this->order($user, $plan, 200000, 'active', '2026-09-24 10:00');

        $this->assertStringContainsString('"ordrep"', $this->tap($tenant, 'menu:orders', self::BUYER));
    }

    public function test_a_customer_sees_only_their_own_orders(): void
    {
        [$tenant, $user, $plan] = $this->world();
        $this->order($user, $plan, 200000, 'active', '2026-09-24 10:00');
        $other = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7777, 'first_name' => 'X']);
        $this->order($other, $plan, 888000, 'active', '2026-09-24 10:00');

        $body = $this->tap($tenant, 'ordrepp:month', self::BUYER);

        $this->assertStringContainsString('200,000', $body);
        $this->assertStringNotContainsString('888,000', $body);
    }

    public function test_a_customer_picks_a_custom_range(): void
    {
        [$tenant, $user, $plan] = $this->world();
        $this->order($user, $plan, 300000, 'active', '2026-08-25 10:00'); // شهریور
        $this->order($user, $plan, 200000, 'active', '2026-09-24 10:00'); // مهر

        $this->tap($tenant, 'ordrepc', self::BUYER);
        $this->assertSame('ordrepfrom', $this->awaiting($tenant, self::BUYER));
        $this->send($tenant, '۱۴۰۵/۰۶/۰۱', self::BUYER);
        $this->assertSame('ordrepto', $this->awaiting($tenant, self::BUYER));
        $body = $this->send($tenant, '۱۴۰۵/۰۶/۳۱', self::BUYER);

        $this->assertStringContainsString('300,000', $body);
        $this->assertStringNotContainsString('200,000', $body);
    }

    public function test_a_customers_file_is_their_own(): void
    {
        [$tenant, $user, $plan] = $this->world();
        $this->order($user, $plan, 200000, 'active', '2026-09-24 10:00');

        $csv = PurchaseReport::csv($user, ...PurchaseReport::preset('7d'));
        $this->assertStringContainsString('پلن طلایی', $csv);
        $this->assertStringContainsString('200000', $csv);

        $this->assertStringContainsString('[sendDocument]', $this->tap($tenant, 'ordrepd:20260920:20260926', self::BUYER));
    }
}
