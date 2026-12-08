<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Screens\ServiceTopUpScreen;
use App\Jobs\ProvisionAccountJob;
use App\Jobs\SyncPanelAccountsJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\MoveReport;
use App\Support\PlanLabel;
use App\Support\ProRata;
use App\Support\ServiceView;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * «♾ نمایش نامحدود (مصرف منصفانه)» — every place the CUSTOMER could read the real cap.
 *
 * The seller sells the plan as unlimited while the panel enforces the real cap, so nothing the
 * customer is shown may name that cap, a percentage of it, or offer to sell more of it. The admin
 * always sees the real numbers. The flag is a SNAPSHOT taken at sale (accounts.meta.fair_use).
 */
class FairUseLeaksTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    /** @var array<string, Nutgram> */
    private array $bots = [];

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$createdSpecs = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->bots = [];
        BotFactory::fakeUsing(function (string $token) {
            return $this->bots[$token] = Nutgram::fake();
        });
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    /** @return array{tenant:Tenant,plan:Plan,location:Location,category:Category} */
    private function world(bool $fair = true, string $name = 'ویژه'): array
    {
        $tenant = Tenant::create([
            'slug' => 'fl'.random_int(1, 99999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:L'.random_int(1, 99999), 'bot_username' => 'flbot'.random_int(1, 99999),
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'price_per_gb' => 5000, 'price_per_day' => 1000],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => 'http://p'.random_int(1, 99999).'.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '5', 'sale_enabled' => true, 'protocol' => 'vless',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = $this->plan($tenant, $category, $location, $fair, $name);

        return compact('tenant', 'plan', 'location', 'category');
    }

    private function plan(Tenant $tenant, Category $category, Location $location, bool $fair, string $name = 'ویژه', array $extra = []): Plan
    {
        $plan = Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true, 'fair_use' => $fair,
        ], $extra));
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);

        return $plan;
    }

    private function buy(Tenant $tenant, Plan $plan, Location $at, ?BotUser $user = null): Account
    {
        $user ??= BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => random_int(5000, 999999), 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => ['location_id' => $at->id],
        ]);

        return app(ProvisioningService::class)->provision($order)->fresh();
    }

    private function renewOn(Account $account, Plan $plan): Account
    {
        $order = Order::create([
            'tenant_id' => $account->tenant_id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);

        return app(ProvisioningService::class)->renew($order)->fresh();
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => $from], ['first_name' => 'X']);
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
                ],
            ],
        ], Update::class));

        return $this->bodies($bot);
    }

    private function bodies(Nutgram $bot): string
    {
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode((string) $r['request']->getBody())."\n";
            }
        }

        // JSON bodies carry «\uXXXX» for Persian; decode so assertions read the real text.
        return (string) preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', fn ($m) => mb_chr(hexdec($m[1]), 'UTF-8'), $out);
    }

    /** Everything the shop's own bot was told to send, as one readable string. */
    private function sent(Tenant $tenant): string
    {
        $bot = $this->bots[$tenant->bot_token] ?? null;

        return $bot ? $this->bodies($bot) : '';
    }

    private function fairAccount(array $w): Account
    {
        return $this->buy($w['tenant'], $w['plan'], $w['location']);
    }

    // ── 1. the snapshot ─────────────────────────────────────────────────

    public function test_the_sale_stamps_the_flag_on_the_account(): void
    {
        $w = $this->world(true);

        $this->assertTrue($this->fairAccount($w)->meta['fair_use']);
        $this->assertFalse($this->buy($w['tenant'], $this->plan($w['tenant'], $w['category'], $w['location'], false), $w['location'])->meta['fair_use']);
    }

    public function test_a_deleted_plan_does_not_rewrite_what_was_sold(): void
    {
        $w = $this->world(true);
        $account = $this->fairAccount($w);

        $account->order->update(['plan_id' => null]);   // what plans.nullOnDelete does to the order
        $w['plan']->delete();

        $this->assertTrue(Account::find($account->id)->isFairUse());
        $this->assertSame('نامحدود (مصرف منصفانه)', Account::find($account->id)->usageCapLabel());
    }

    public function test_turning_the_flag_off_later_leaves_an_existing_account_alone(): void
    {
        $w = $this->world(true);
        $account = $this->fairAccount($w);

        $w['plan']->update(['fair_use' => false]);

        $this->assertTrue(Account::find($account->id)->isFairUse());
    }

    public function test_an_account_sold_before_the_stamp_falls_back_to_the_live_plan(): void
    {
        $w = $this->world(true);
        $account = $this->fairAccount($w);
        $meta = $account->meta;
        unset($meta['fair_use']);
        $account->update(['meta' => $meta]);

        $this->assertTrue(Account::find($account->id)->isFairUse());
        $w['plan']->update(['fair_use' => false]);
        $this->assertFalse(Account::find($account->id)->isFairUse());
    }

    public function test_a_renewal_sets_or_clears_it_by_the_plan_it_is_sold_on(): void
    {
        $w = $this->world(true);
        $normal = $this->plan($w['tenant'], $w['category'], $w['location'], false, 'عادی');
        $account = $this->fairAccount($w);

        $account = $this->renewOn($account, $normal);
        $this->assertFalse($account->isFairUse(), 'a renewal onto a normal plan clears it');
        $this->assertFalse($account->meta['fair_use']);

        $account = $this->renewOn($account, $w['plan']);
        $this->assertTrue($account->isFairUse(), 'a renewal onto a fair-use plan sets it');
    }

    public function test_a_metered_or_uncapped_plan_with_the_flag_is_not_fair_use(): void
    {
        $w = $this->world(false);
        $uncapped = $this->plan($w['tenant'], $w['category'], $w['location'], true, 'u', ['data_limit_gb' => null]);
        $metered = $this->plan($w['tenant'], $w['category'], $w['location'], true, 'm', ['billing' => 'metered', 'price_per_gb' => 100]);
        $manual = $this->plan($w['tenant'], $w['category'], $w['location'], true, 'p', ['is_manual' => true]);

        $this->assertFalse($uncapped->isFairUse());
        $this->assertFalse($metered->isFairUse());
        $this->assertFalse($manual->isFairUse());
        $this->assertTrue($this->plan($w['tenant'], $w['category'], $w['location'], true)->isFairUse());
    }

        public function test_the_plan_card_warns_when_the_name_gives_the_cap_away_and_hints_at_v2ray_apps(): void
    {
        $leaky = $this->world(true, 'پلن ۱۰۰ گیگ ویژه');
        $card = $this->tap($leaky['tenant'], "aplan:{$leaky['plan']->id}");
        $this->assertStringContainsString('نام پلن حجم را نشان می‌دهد', $card);
        $this->assertStringContainsString('V2Ray', $card);

        $clean = $this->world(true, 'ویژه');
        $this->assertStringNotContainsString('نام پلن حجم را نشان می‌دهد', $this->tap($clean['tenant'], "aplan:{$clean['plan']->id}"));
    }

    // ── 2a. mini app ────────────────────────────────────────────────────

    private function initData(Tenant $tenant, BotUser $user): string
    {
        $params = [
            'auth_date' => (string) time(), 'query_id' => 'AAts',
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', $tenant->bot_token, 'WebAppData', true));

        return http_build_query($params);
    }

    public function test_the_mini_app_service_list_carries_no_cap_for_a_fair_use_account(): void
    {
        $w = $this->world(true);
        $user = BotUser::create(['tenant_id' => $w['tenant']->id, 'telegram_id' => 4242, 'first_name' => 'Ali']);
        $fair = $this->buy($w['tenant'], $w['plan'], $w['location'], $user);
        $plain = $this->buy($w['tenant'], $this->plan($w['tenant'], $w['category'], $w['location'], false), $w['location'], $user);

        $rows = collect($this->postJson("/app/{$w['tenant']->slug}/api/me", ['initData' => $this->initData($w['tenant'], $user)])
            ->assertOk()->json('services'))->keyBy('id');

        $this->assertNull($rows[$fair->id]['limitGb']);
        $this->assertTrue($rows[$fair->id]['fairUse']);
        $this->assertEquals(100.0, $rows[$plain->id]['limitGb']);
        $this->assertFalse($rows[$plain->id]['fairUse']);

        // …and the page draws that as the fair-use wording with no percentage ring.
        $list = (string) file_get_contents(base_path('resources/js/miniapp-v2/flow-services.js'));
        $home = (string) file_get_contents(base_path('resources/js/miniapp-v2/flow-home.js'));
        $this->assertStringContainsString('s.fairUse', $list, 'the list card reads the flag');
        $this->assertStringContainsString('s.fairUse', $home, 'the pass reads the flag');
        $this->assertStringContainsString("'نامحدود'", $list);
        $this->assertStringContainsString('مصرف منصفانه', $home);
        // The bar of a fair-use card is drawn full, never as a share of a cap the customer must not see.
        $this->assertMatchesRegularExpression('/s\.fairUse \|\| !limit \? 100/', $list);
    }

    public function test_the_mini_app_catalog_marks_a_fair_use_plan(): void
    {
        $w = $this->world(true);
        $user = BotUser::create(['tenant_id' => $w['tenant']->id, 'telegram_id' => 4243, 'first_name' => 'Ali']);

        $json = $this->postJson("/app/{$w['tenant']->slug}/api/catalog", ['initData' => $this->initData($w['tenant'], $user)])
            ->assertOk()->json();
        $plan = collect($json['panels'] ?? $json)->pluck('cats')->flatten(2)->first();

        $this->assertStringContainsString('"fairUse":true', json_encode($json));
        $this->assertStringNotContainsString('"gb":100', json_encode($json));
    }

    // ── 2b. digest ──────────────────────────────────────────────────────

    public function test_the_usage_digest_does_not_name_the_cap(): void
    {
        $w = $this->world(true);
        $w['tenant']->update(['switches' => ['notify_usage_digest' => true]]);
        $this->fairAccount($w);

        $this->travelTo(now()->startOfMonth()->addMonth()->setTime(10, 0));
        $this->artisan('bot:usage-digest', ['--limit' => 5])->assertSuccessful();

        $text = $this->sent($w['tenant']);
        $this->assertStringContainsString('نامحدود (مصرف منصفانه)', $text);
        // A whole «100», not the digits inside the random chat id (e.g. 100514), which made this flaky.
        $this->assertDoesNotMatchRegularExpression('/(?<!\d)100(?!\d)/', $text);
        $this->assertStringNotContainsString('افزایش حجم', $text);
    }

    // ── 2c. traffic alerts ──────────────────────────────────────────────

    private function alert(Account $account): void
    {
        (new ReflectionMethod(SyncPanelAccountsJob::class, 'maybeAlertTraffic'))
            ->invoke(new SyncPanelAccountsJob($account->panel_id, 50), $account->fresh());
    }

    private function useGb(Account $account, float $gb): void
    {
        $account->update(['used_traffic_bytes' => (int) ($gb * 1073741824)]);
    }

    public function test_a_fair_use_account_gets_no_80_percent_or_last_gigabyte_alert(): void
    {
        $w = $this->world(true);
        $account = $this->fairAccount($w);

        $this->useGb($account, 85);
        $this->alert($account);
        // A small cap: 4.5 of 5 GB is 90% and under a gig left — both alerts for an ordinary plan.
        $account->update(['data_limit_gb' => 5]);
        $this->useGb($account, 4.5);
        $this->alert($account);

        $this->assertSame('', trim($this->sent($w['tenant'])), 'below 95% nothing is said');
    }

    public function test_a_fair_use_account_is_told_once_at_the_ceiling_without_numbers_or_the_buy_button(): void
    {
        $w = $this->world(true);
        $account = $this->fairAccount($w);

        $this->useGb($account, 96);
        $this->alert($account);
        $this->useGb($account, 100);
        $this->alert($account);

        $text = $this->sent($w['tenant']);
        $this->assertSame(1, substr_count($text, '"chat_id"'), 'one message for the whole 95–100% range');
        $this->assertStringContainsString('مصرف منصفانه', $text);
        $this->assertStringNotContainsString('%', $text);
        $this->assertDoesNotMatchRegularExpression('/(?<![0-9a-zA-Z])100(?![0-9a-zA-Z])/', $text);
        $this->assertStringNotContainsString('svctraffic', $text);
        $this->assertStringNotContainsString('حجم سرویس', $text);
    }

    public function test_an_ordinary_account_still_gets_the_percentage_alerts(): void
    {
        $w = $this->world(false);
        $account = $this->fairAccount($w);

        $this->useGb($account, 85);
        $this->alert($account);

        $this->assertStringContainsString('80%', $this->sent($w['tenant']));
    }

    // ── 2d. admin volume change ─────────────────────────────────────────

    public function test_the_customer_is_not_told_the_new_cap_but_the_admin_still_sees_it(): void
    {
        $w = $this->world(true);
        $account = $this->fairAccount($w);

        $body = $this->tap($w['tenant'], "asvcvolset:{$account->id}:add:10");

        $this->assertStringContainsString('110', $body, 'the admin toast keeps the real number');
        $this->assertSame(1, substr_count($body, 'سقف جدید: 110 گیگ'), 'only the admin toast quotes it');
        $this->assertStringContainsString('وضعیت: نامحدود (مصرف منصفانه)', $body, 'the customer notice');
    }

    // ── 2e. delivery messages ───────────────────────────────────────────

    public function test_the_gift_and_top_up_deliveries_do_not_quote_the_total(): void
    {
        $w = $this->world(true);
        $account = $this->fairAccount($w);
        $order = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $account->bot_user_id, 'type' => 'new', 'status' => 'paid',
            'amount' => 0, 'currency' => 'IRT', 'meta' => ['account_id' => $account->id, 'add_gb' => 10, 'bulk_gift' => true],
        ]);

        $account->update(['data_limit_gb' => 110]);
        (new ReflectionMethod(ProvisionAccountJob::class, 'notifyCustomer'))
            ->invoke(new ProvisionAccountJob($order->id), $order->fresh(), $account->fresh());

        $text = $this->sent($w['tenant']);
        $this->assertStringContainsString('حجم کل سرویس', $text);
        $this->assertStringContainsString('نامحدود (مصرف منصفانه)', $text);
        // As a number of its own: the payload also carries the random chat id, and «511062» is not a cap.
        $this->assertDoesNotMatchRegularExpression('/(?<!\d)110(?!\d)/', $text);
    }

    // ── 2f. refund screen ───────────────────────────────────────────────

    public function test_the_refund_split_shows_usage_without_the_cap_to_the_customer_only(): void
    {
        $w = $this->world(true);
        $account = $this->fairAccount($w);
        $this->useGb($account, 40);
        $account = $account->fresh();

        $customer = implode("\n", ProRata::unused($account, $account->order)['lines']);
        $admin = implode("\n", ProRata::unused($account, $account->order, adminView: true)['lines']);

        $this->assertStringContainsString('40', $customer);
        $this->assertStringNotContainsString('100', $customer);
        $this->assertStringContainsString('100', $admin);
    }

    // ── 2g. move report ─────────────────────────────────────────────────

    public function test_the_move_report_omits_the_volume_of_a_fair_use_account(): void
    {
        $w = $this->world(true);
        $account = $this->fairAccount($w);
        $order = Order::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $account->bot_user_id, 'type' => 'migrate', 'status' => 'paid',
            'amount' => 0, 'currency' => 'IRT',
            'meta' => ['moved' => ['to_panel' => 'B', 'from_panel' => 'A', 'was_gb' => 100, 'used_gb' => 60, 'now_gb' => 40]],
        ]);

        $this->assertStringNotContainsString('حجم', MoveReport::summary($order, $account));

        $account->update(['meta' => array_merge($account->meta, ['fair_use' => false])]);
        $this->assertStringContainsString('حجم', MoveReport::summary($order, $account->fresh()));
    }

    // ── 2i. selling extra GB ────────────────────────────────────────────

    public function test_the_service_card_hides_extra_volume_and_the_top_up_screens_refuse_it(): void
    {
        $w = $this->world(true);
        $user = BotUser::create(['tenant_id' => $w['tenant']->id, 'telegram_id' => 5151, 'first_name' => 'C']);
        $account = $this->buy($w['tenant'], $w['plan'], $w['location'], $user);

        $card = $this->tap($w['tenant'], "svc:{$account->id}", 5151);
        $this->assertStringNotContainsString("svctraffic:{$account->id}", $card);
        $this->assertStringContainsString("svcrenew:{$account->id}", $card);
        $this->assertStringContainsString("svcaddtime:{$account->id}", $card, 'time is still on sale');
        // The number, not three digits inside the request's random multipart boundary.
        $this->assertDoesNotMatchRegularExpression('/(?<![0-9a-zA-Z])100(?![0-9a-zA-Z])/', $card);

        foreach (["svctraffic:{$account->id}", "svcaddgb:{$account->id}:5", "svcaddgbc:{$account->id}"] as $data) {
            $before = Order::count();
            $body = $this->tap($w['tenant'], $data, 5151);
            $this->assertStringContainsString('مصرف منصفانه', $body, $data);
            $this->assertStringNotContainsString('svcaddgb', $body, "{$data} must not offer amounts to buy");
            $this->assertStringNotContainsString('awaiting', $body);
            $this->assertSame($before, Order::count(), "{$data} must not open an invoice");
        }

        $bot = Nutgram::fake();
        $order = (new ReflectionMethod(ServiceTopUpScreen::class, 'volumeOrder'))
            ->invoke(app(ServiceTopUpScreen::class), new BotContext($bot, $w['tenant']), $account, $user, 5);
        $this->assertNull($order, 'the builder refuses it as well — crafted callbacks and the typed amount reach it');
    }

        // ── 4. resellers ────────────────────────────────────────────────────

    public function test_a_reseller_buying_wholesale_sees_the_real_cap_with_the_marker(): void
    {
        $w = $this->world(true);

        $wholesale = PlanLabel::button($w['plan'], 100000, wholesale: true);
        $this->assertStringContainsString('100GB', $wholesale);
        $this->assertStringContainsString('♾ نامحدود منصفانه', $wholesale);

        $this->assertStringNotContainsString('100GB', PlanLabel::button($w['plan'], 100000), 'their customers read the fair-use wording');
    }

    public function test_a_sub_bot_customer_reads_the_parents_fair_use_wording(): void
    {
        $w = $this->world(true);
        $account = $this->fairAccount($w);   // snapshot travels with the account, whatever the tenant scope

        $this->assertSame('نامحدود (مصرف منصفانه)', $account->customerVolumeLabel());
        $this->assertStringContainsString('مصرف منصفانه', ServiceView::statusLine($account));
    }
}
