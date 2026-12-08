<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\HelpEntries;
use App\Support\MainMenuLayout;
use App\Support\Num;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * The mini app's information pages: help and FAQ, and the purchase report with its CSV.
 *
 * Today is pinned to ۴ مهر ۱۴۰۵ (2026-09-26) so the Jalali month presets have a known answer.
 */
class MiniAppInfoApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:INFO_V2';

    private const BUYER = 5151;

    private const OTHER = 5152;

    private const ADMIN = 900;

    private Tenant $tenant;

    private BotUser $user;

    private BotUser $other;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 9, 26, 12, 0, 0, config('app.timezone')));

        $this->tenant = Tenant::create([
            'slug' => 'info', 'name' => 'Info', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'infobot',
            'branding' => ['admin_ids' => [self::ADMIN]],
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'پلن طلایی',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Sara']);
        $this->other = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OTHER, 'first_name' => 'Other']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function initData(int $telegramId = self::BUYER): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAinfo',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    private function api(string $path, array $body = [], int $as = self::BUYER)
    {
        return $this->postJson("/app/{$this->tenant->slug}/api/{$path}", ['initData' => $this->initData($as)] + $body);
    }

    private function order(BotUser $user, int $amount, string $status, string $at, array $extra = []): Order
    {
        $order = Order::create(array_merge([
            'tenant_id' => $user->tenant_id, 'bot_user_id' => $user->id, 'plan_id' => $this->plan->id, 'type' => 'new',
            'status' => $status, 'amount' => $amount, 'currency' => 'IRT',
        ], $extra));
        $order->forceFill(['created_at' => Carbon::parse($at, config('app.timezone'))])->save();

        return $order;
    }

    private function helpContent(): void
    {
        $this->tenant->update(['branding' => [
            'admin_ids' => [self::ADMIN],
            'faq_categories' => [
                ['id' => 'hcat01', 'name' => 'اتصال', 'emoji' => '🔌', 'color' => ''],
                ['id' => 'hcat02', 'name' => 'پرداخت', 'emoji' => '💳', 'color' => ''],
                ['id' => 'hcat03', 'name' => 'خالی', 'emoji' => '📂', 'color' => ''],
            ],
            'faqs' => [
                ['id' => 'hfaq01', 'q' => 'چطور وصل شوم؟', 'a' => "اول اپ را نصب کنید.\nبعد لینک را وارد کنید.", 'cat' => 'hcat01'],
                ['id' => 'hfaq02', 'q' => 'چطور <tg-emoji emoji-id="5368324170671202286">😀</tg-emoji> پرداخت کنم؟', 'a' => 'از کیف پول.', 'cat' => 'hcat02'],
                ['id' => 'hfaq03', 'q' => 'سؤال بی‌دسته', 'a' => 'پاسخ'],
            ],
            'apps' => [
                ['name' => 'V2Box', 'url' => 'https://example.com/ios', 'platform' => 'ios'],
                ['name' => 'Hiddify', 'url' => 'https://example.com/android', 'platform' => 'android'],
                ['name' => 'Evil', 'url' => 'javascript:alert(1)', 'platform' => 'android'],
                ['name' => 'NoLink', 'url' => '', 'platform' => 'android'],
            ],
        ]]);
        $this->tenant->refresh();
    }

    // ── help ────────────────────────────────────────────────────────────

    public function test_help_lists_categories_with_counts_questions_with_line_breaks_and_apps_by_platform(): void
    {
        $this->helpContent();

        $help = $this->api('help')->assertOk()->json();

        $this->assertTrue($help['offered']);
        $this->assertFalse($help['empty']);
        $this->assertTrue($help['usesCategories']);
        // The category with no question is not offered; the uncategorised ones come last as «سایر سؤال‌ها».
        $this->assertSame(['hcat01', 'hcat02', HelpEntries::NONE], array_column($help['categories'], 'id'));
        $this->assertSame([1, 1, 1], array_column($help['categories'], 'count'));
        $this->assertSame("اول اپ را نصب کنید.\nبعد لینک را وارد کنید.", $help['questions'][0]['answer']);
        $this->assertSame('hcat01', $help['questions'][0]['category']);
        $this->assertSame(HelpEntries::NONE, $help['questions'][2]['category']);
        $this->assertSame('چطور 😀 پرداخت کنم؟', $help['questions'][1]['question'], 'the custom-emoji tag is stripped to its glyph');
        // Android first, then iOS; the app with no link and the non-link scheme are not offered.
        $this->assertSame(['android', 'ios'], array_column($help['appGroups'], 'platform'));
        $this->assertSame(['Hiddify'], array_column($help['appGroups'][0]['apps'], 'name'));
        $this->assertSame('https://example.com/android', $help['appGroups'][0]['apps'][0]['url']);
    }

    public function test_help_with_one_group_does_not_use_categories_and_an_empty_shop_says_so(): void
    {
        $this->tenant->update(['branding' => ['admin_ids' => [self::ADMIN], 'faqs' => [['q' => 'a', 'a' => 'b']]]]);
        $this->assertFalse($this->api('help')->assertOk()->json('usesCategories'));

        $this->tenant->update(['branding' => ['admin_ids' => [self::ADMIN]]]);
        $empty = $this->api('help')->assertOk()->json();
        $this->assertTrue($empty['empty']);
        $this->assertSame([], $empty['questions']);
        $this->assertStringContainsString('هنوز محتوایی در این بخش اضافه نشده است.', $empty['text']);
    }

    public function test_help_hidden_from_the_menu_is_not_offered_to_customers_but_still_to_admins(): void
    {
        $this->helpContent();
        MainMenuLayout::save($this->tenant, MainMenuLayout::toggleVisible(MainMenuLayout::forTenant($this->tenant), 'help'));
        $this->assertFalse(MainMenuLayout::isVisible(MainMenuLayout::forTenant($this->tenant->fresh()), 'help'), 'the fixture hid the button');

        $hidden = $this->api('help')->assertOk()->json();
        $this->assertFalse($hidden['offered']);
        $this->assertSame([], $hidden['questions']);

        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Boss']);
        $this->assertTrue($this->api('help', as: self::ADMIN)->assertOk()->json('offered'), 'the shop\'s own admin is let through, as in the bot');
    }

    public function test_help_refuses_a_bad_signature_and_a_banned_customer(): void
    {
        $this->postJson('/app/info/api/help', ['initData' => 'hash=bad'])->assertStatus(401);

        $this->user->forceFill(['is_banned' => true])->save();
        $this->api('help')->assertStatus(404);
    }

    public function test_a_resellers_sub_bot_shows_the_parents_help(): void
    {
        $this->helpContent();
        $child = Tenant::create([
            'slug' => 'infokid', 'name' => 'Kid', 'type' => 'reseller', 'parent_tenant_id' => $this->tenant->id,
            'status' => 'active', 'currency' => 'IRT', 'bot_token' => '999:KID', 'bot_username' => 'kidbot', 'branding' => [],
        ]);
        BotUser::create(['tenant_id' => $child->id, 'telegram_id' => self::BUYER, 'first_name' => 'S']);
        $params = ['auth_date' => (string) time(), 'query_id' => 'AAkid', 'user' => json_encode(['id' => self::BUYER, 'first_name' => 'T'])];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', '999:KID', 'WebAppData', true));

        $help = $this->postJson('/app/infokid/api/help', ['initData' => http_build_query($params)])->assertOk()->json();

        $this->assertCount(3, $help['questions']);
    }

    // ── purchase report ─────────────────────────────────────────────────

    public function test_report_by_preset_lists_the_bots_rows_totals_the_money_and_hides_bookkeeping(): void
    {
        $in = $this->order($this->user, 200000, 'active', '2026-09-24 10:00:00');
        $pending = $this->order($this->user, 150000, 'pending', '2026-09-25 10:00:00');
        $trial = $this->order($this->user, 0, 'active', '2026-09-25 11:00:00', ['meta' => ['trial' => true]]);
        $this->order($this->user, 0, 'active', '2026-09-25 12:00:00');           // bookkeeping: hidden
        $this->order($this->user, 99000, 'canceled', '2026-09-25 13:00:00');     // cancelled: hidden
        $this->order($this->user, 70000, 'active', '2026-08-01 10:00:00');       // before the range
        $topup = $this->order($this->user, 50000, 'active', '2026-09-25 14:00:00', ['plan_id' => null, 'type' => 'topup', 'meta' => ['wallet_topup' => true]]);
        $this->order($this->other, 500000, 'active', '2026-09-24 10:00:00');     // another customer's

        $report = $this->api('purchaseReport', ['preset' => '7d'])->assertOk()->json();

        $this->assertSame(4, $report['count']);
        $this->assertSame(200000, $report['paid'], 'only money that moved on purchases; the pending invoice and the top-up are not in it');
        $this->assertSame(2, $report['paidCount'], 'the delivered trial counts as a paid order at 0, as in the bot\'s report');
        $this->assertSame(50000, $report['topups']);
        $ids = array_column($report['orders'], 'id');
        $this->assertEqualsCanonicalizing([$in->id, $pending->id, $trial->id, $topup->id], $ids);
        $row = collect($report['orders'])->firstWhere('id', $in->id);
        $this->assertSame('پلن طلایی', $row['what']);
        $this->assertSame((string) $in->tracking_number, $row['tracking']);
        $this->assertSame('شارژ کیف پول', collect($report['orders'])->firstWhere('id', $topup->id)['what']);
        $this->assertTrue(collect($report['orders'])->firstWhere('id', $trial->id)['trial']);
        $this->assertSame('20260920', $report['range']['from']);
        $this->assertSame('20260926', $report['range']['to']);
        $this->assertFalse($report['more']);
        $this->assertNotNull($report['csvUrl']);
    }

    public function test_report_by_jalali_month_and_by_custom_jalali_and_iso_dates(): void
    {
        $this->order($this->user, 200000, 'active', '2026-09-24 10:00:00');   // ۲ مهر
        $this->order($this->user, 300000, 'active', '2026-09-10 10:00:00');   // ۱۹ شهریور

        $month = $this->api('purchaseReport', ['preset' => 'month'])->assertOk()->json();
        $this->assertSame(1, $month['count'], 'این ماه is مهر, not September');
        $this->assertSame('14050701', Num::normalize(preg_replace('/\D/u', '', Num::normalize($month['range']['fromJ']))));

        $prev = $this->api('purchaseReport', ['preset' => 'prev'])->assertOk()->json();
        $this->assertSame(300000, $prev['paid'], 'ماه قبل is شهریور');

        $jalali = $this->api('purchaseReport', ['from' => '۱۴۰۵/۰۶/۱۹', 'to' => '۱۴۰۵/۰۷/۰۲'])->assertOk()->json();
        $this->assertSame(2, $jalali['count']);
        $this->assertSame(500000, $jalali['paid']);

        $iso = $this->api('purchaseReport', ['from' => '2026-09-24', 'to' => '2026-09-24'])->assertOk()->json();
        $this->assertSame(1, $iso['count'], 'a one-day range is that whole day');
    }

    public function test_report_is_paged_twenty_at_a_time_with_the_total(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->order($this->user, 1000 + $i, 'active', '2026-09-25 10:00:00');
        }

        $first = $this->api('purchaseReport', ['preset' => '7d'])->assertOk()->json();
        $this->assertCount(20, $first['orders']);
        $this->assertTrue($first['more']);
        $this->assertSame(25, $first['total']);

        $second = $this->api('purchaseReport', ['preset' => '7d', 'page' => 1])->assertOk()->json();
        $this->assertCount(5, $second['orders']);
        $this->assertFalse($second['more']);
        $this->assertSame([], array_intersect(array_column($first['orders'], 'id'), array_column($second['orders'], 'id')));
    }

    public function test_report_refuses_bad_input(): void
    {
        $this->api('purchaseReport', ['preset' => 'year'])->assertStatus(422)->assertJson(['code' => 'range', 'error' => 'بازهٔ نامعتبر.']);
        $this->api('purchaseReport')->assertStatus(422)->assertJson(['code' => 'date']);
        $this->api('purchaseReport', ['from' => 'دیروز', 'to' => '1405/07/01'])->assertStatus(422)->assertJson(['code' => 'date']);
        $this->api('purchaseReport', ['from' => '1405/13/01', 'to' => '1405/07/01'])->assertStatus(422)->assertJson(['code' => 'date']);
        $this->api('purchaseReport', ['from' => '1405/07/10', 'to' => '1405/07/01'])->assertStatus(422)->assertJson([
            'code' => 'order', 'error' => 'تاریخ پایان نمی‌تواند پیش از تاریخ شروع باشد.',
        ]);
        $this->api('purchaseReport', ['preset' => ['7d']])->assertStatus(422)->assertJson(['code' => 'date'], 'a list where text belongs is no preset');
    }

    public function test_an_empty_range_has_no_csv_link(): void
    {
        $report = $this->api('purchaseReport', ['preset' => '7d'])->assertOk()->json();

        $this->assertSame(0, $report['count']);
        $this->assertSame([], $report['orders']);
        $this->assertNull($report['csvUrl']);
    }

    public function test_the_csv_is_the_bots_file_through_a_signed_link_and_only_the_owners(): void
    {
        $order = $this->order($this->user, 200000, 'active', '2026-09-24 10:00:00');
        $this->order($this->other, 777000, 'active', '2026-09-24 10:00:00');

        $url = $this->api('purchaseReport', ['preset' => '7d'])->json('csvUrl');
        $response = $this->get($url)->assertOk();

        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $body = $response->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body, 'BOM first, so Excel reads the Persian columns');
        $this->assertStringContainsString('کد پیگیری', $body);
        $this->assertStringContainsString((string) $order->tracking_number, $body);
        $this->assertStringContainsString('پلن طلایی', $body);
        $this->assertStringNotContainsString('777000', $body, "another customer's order is never in it");
    }

    public function test_the_csv_refuses_a_forged_expired_or_retargeted_link(): void
    {
        $this->order($this->user, 200000, 'active', '2026-09-24 10:00:00');
        $url = $this->api('purchaseReport', ['preset' => '7d'])->json('csvUrl');

        // A forged parameter breaks the signature: pointing it at another customer is refused.
        $this->get(preg_replace('/u=\d+/', 'u='.$this->other->id, $url))->assertStatus(403);
        $this->get('/app/info/report/20260920/20260926?u='.$this->user->id)->assertStatus(403);

        // Signed but for a banned customer, and signed but past its expiry.
        $this->user->forceFill(['is_banned' => true])->save();
        $this->get($url)->assertStatus(403);
        $this->user->forceFill(['is_banned' => false])->save();
        Carbon::setTestNow(Carbon::now()->addHour());
        $this->get($url)->assertStatus(403);
    }

    public function test_the_csv_of_a_range_with_no_orders_is_not_found_and_a_bad_range_is_refused(): void
    {
        $empty = URL::temporarySignedRoute('miniapp.purchaseReportCsv', now()->addMinutes(5), [
            'slug' => 'info', 'from' => '20260920', 'to' => '20260926', 'u' => $this->user->id,
        ], absolute: false);
        $this->get($empty)->assertStatus(404);

        $backwards = URL::temporarySignedRoute('miniapp.purchaseReportCsv', now()->addMinutes(5), [
            'slug' => 'info', 'from' => '20260926', 'to' => '20260920', 'u' => $this->user->id,
        ], absolute: false);
        $this->get($backwards)->assertStatus(422);

        $notADate = URL::temporarySignedRoute('miniapp.purchaseReportCsv', now()->addMinutes(5), [
            'slug' => 'info', 'from' => '20261340', 'to' => '20260926', 'u' => $this->user->id,
        ], absolute: false);
        $this->get($notADate)->assertStatus(422);
    }
}
