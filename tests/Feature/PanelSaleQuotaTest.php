<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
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
use App\Support\PanelQuota;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «سهمیهٔ فروش» — the volume a shop is allowed to sell on one panel, and the meter behind it.
 *
 * A shop reselling capacity on somebody else's box has bought a finite traffic package on it, and the
 * bot knew nothing about that number: it kept selling and kept handing out free tests until the
 * upstream cut the seller off mid-month with paying customers on the server. «روی تنظیمات هر پنل
 * قابلیت تنظیم اینکه چقدر اجازه داریم روش حجم بفروشیم هم اضافه کن. طوری باشه بعد از اتمام حجم
 * تعیین‌شده از داخل فروشگاه پنهان بشه و همین‌طور تستش مخفی بشه.»
 *
 * Three things have to hold, and they fail in different ways:
 *
 *   · the METER has to move when volume is handed out — a meter that silently misses the purchase
 *     path is a ceiling nothing ever reaches;
 *   · exhaustion has to close BOTH doors, the shop and the free test, because the test is the
 *     cheapest way to burn a package and the two are separate switches everywhere else;
 *   · what is already on the panel must keep working, which is what separates this from `disabled`.
 */
class PanelSaleQuotaTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => ['trial' => true],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function panel(Tenant $tenant, array $attrs = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P'.uniqid(),
            'base_url' => 'http://p'.uniqid().'.test', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function node(Panel $panel, array $attrs = []): Location
    {
        static $ref = 0;

        return Location::create(array_merge([
            'tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id,
            'name' => 'N'.(++$ref), 'external_ref' => (string) $ref,
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ], $attrs));
    }

    private function plan(Tenant $tenant, Location $at, int $gb = 50): Plan
    {
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'p',
            'duration_days' => 30, 'data_limit_gb' => $gb, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$at->id => ['price_delta' => 0]]);

        return $plan;
    }

    private function buy(Tenant $tenant, Plan $plan, Location $at): Account
    {
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => random_int(2000, 999999)]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['location_id' => $at->id],
        ]);

        return app(ProvisioningService::class)->provision($order);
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
        // Randomised: a hardcoded update_id is deduplicated on the second call in one process and the
        // request history comes back empty, which makes assertions pass or fail for reasons that have
        // nothing to do with the code.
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

    // ── the meter ───────────────────────────────────────────────────────

    public function test_a_purchase_moves_the_panels_meter_by_the_volume_it_handed_out(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['sale_quota_gb' => 500]);
        $node = $this->node($panel);
        $plan = $this->plan($tenant, $node, gb: 50);

        $this->buy($tenant, $plan, $node);

        $this->assertSame(50.0, PanelQuota::soldGb($panel->fresh()));
        $this->assertSame(450.0, PanelQuota::remainingGb($panel->fresh()));

        $this->buy($tenant, $plan, $node);

        $this->assertSame(100.0, PanelQuota::soldGb($panel->fresh()), 'the meter is cumulative');
    }

    public function test_a_top_up_counts_against_the_same_package_the_purchase_did(): void
    {
        // A shop selling «شارژ حجم» is handing out more of the SAME bought traffic. Left uncounted,
        // the ceiling is only ever reached by first purchases and a busy shop would sail past it.
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['sale_quota_gb' => 500]);
        $node = $this->node($panel);
        $plan = $this->plan($tenant, $node, gb: 50);
        $account = $this->buy($tenant, $plan, $node);

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => $plan->id,
            'type' => 'topup', 'status' => 'paid', 'amount' => 500, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'add_gb' => 30],
        ]);
        app(ProvisioningService::class)->addTraffic($order);

        $this->assertSame(80.0, PanelQuota::soldGb($panel->fresh()));
    }

    public function test_an_operator_taking_volume_back_off_a_service_gets_it_back_on_the_meter(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['sale_quota_gb' => 500]);
        $node = $this->node($panel);
        $account = $this->buy($tenant, $this->plan($tenant, $node, gb: 50), $node);

        app(ProvisioningService::class)->adjustVolume($account, -20);

        $this->assertSame(30.0, PanelQuota::soldGb($panel->fresh()));
    }

    public function test_the_meter_never_goes_below_zero(): void
    {
        // An adjustment history that could drive the counter negative would let a shop sell past a
        // ceiling it had already reached, which is the one direction that must not be possible.
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['sale_quota_gb' => 100, 'sold_gb' => 5]);

        PanelQuota::record($panel, -50);

        $this->assertSame(0.0, PanelQuota::soldGb($panel->fresh()));
    }

    // ── what exhaustion does ────────────────────────────────────────────

    public function test_a_spent_panel_leaves_the_shop_and_the_free_test_at_once(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['name' => 'HOSSEIN', 'sale_quota_gb' => 60]);
        $node = $this->node($panel);
        $plan = $this->plan($tenant, $node, gb: 50);

        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5150, 'first_name' => 'C']);

        // Both doors open first, so the two assertions after exhaustion are about the quota and not
        // about a callback that never rendered anything.
        $this->assertStringContainsString(
            'HOSSEIN',
            $this->tap($tenant, 'menu:buy', from: (int) $customer->telegram_id),
            'with room, the server is on the buy menu',
        );
        $this->assertStringContainsString(
            "trialpanel:{$panel->id}",
            $this->tap($tenant, 'menu:trial', from: (int) $customer->telegram_id),
            'and in the free-test menu',
        );

        $this->buy($tenant, $plan, $node);   // 50 of 60 — still room
        $this->assertFalse(PanelQuota::exhausted($panel->fresh()));

        $this->buy($tenant, $plan, $node);   // 100 of 60 — spent
        $this->assertTrue(PanelQuota::exhausted($panel->fresh()));

        $shop = $this->tap($tenant, 'menu:buy', from: (int) $customer->telegram_id);
        $trial = $this->tap($tenant, 'menu:trial', from: (int) $customer->telegram_id);

        $this->assertStringNotContainsString('HOSSEIN', $shop, 'a spent server is not sold from');
        $this->assertStringNotContainsString("trialpanel:{$panel->id}", $trial, 'and gives no free tests either');
    }

    public function test_the_services_already_on_a_spent_panel_are_left_alone(): void
    {
        // The whole point of this being separate from `status`: the seller has run out of volume to
        // SELL, not permission to serve what they already sold.
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['sale_quota_gb' => 10]);
        $node = $this->node($panel);
        $account = $this->buy($tenant, $this->plan($tenant, $node, gb: 50), $node);

        $this->assertTrue(PanelQuota::exhausted($panel->fresh()));

        $fresh = $account->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame('active', $fresh->status);
        $this->assertSame('active', $panel->fresh()->status);
    }

    // ── the admin screen ────────────────────────────────────────────────

    public function test_the_advanced_screen_offers_the_quota_and_the_screen_behind_it_reports_the_meter(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['sale_quota_gb' => 500, 'sold_gb' => 120]);

        $advanced = $this->tap($tenant, "apaneladv:{$panel->id}");
        $this->assertStringContainsString("panelquota:{$panel->id}", $advanced);

        $screen = $this->tap($tenant, "panelquota:{$panel->id}");
        $this->assertStringContainsString('500', $screen);
        $this->assertStringContainsString('120', $screen);
        $this->assertStringContainsString("peset:quota:{$panel->id}", $screen);
    }

    public function test_the_wizard_sets_a_quota_and_a_dash_takes_it_off_again(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->tap($tenant, "peset:quota:{$panel->id}");
        $this->type($tenant, '۵۰۰');
        $this->assertSame(500.0, PanelQuota::limitGb($panel->fresh()));

        $this->tap($tenant, "peset:quota:{$panel->id}");
        $this->type($tenant, '-');
        $this->assertNull(PanelQuota::limitGb($panel->fresh()), '«-» means «no ceiling», not zero');
    }

    public function test_a_fractional_quota_survives_the_way_a_fractional_trial_does(): void
    {
        // The money fields strip everything but digits, which would read «۰.۵» as 5 — a ten-fold
        // ceiling on a panel the seller meant to cap tightly.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->tap($tenant, "peset:quota:{$panel->id}");
        $this->type($tenant, '0.5');

        $this->assertSame(0.5, PanelQuota::limitGb($panel->fresh()));
    }

    public function test_a_quota_that_is_not_a_number_is_refused_instead_of_becoming_unlimited(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['sale_quota_gb' => 500]);

        $this->tap($tenant, "peset:quota:{$panel->id}");
        $body = $this->type($tenant, 'پانصد گیگ');

        $this->assertSame(500.0, PanelQuota::limitGb($panel->fresh()), 'the old ceiling stands');
        $this->assertStringContainsString('عدد', $body);

        // The step is still armed, so the correction lands without restarting.
        $this->type($tenant, '800');
        $this->assertSame(800.0, PanelQuota::limitGb($panel->fresh()));
    }

    public function test_zeroing_the_meter_is_confirmed_first_and_then_reopens_the_panel(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['sale_quota_gb' => 100, 'sold_gb' => 100]);
        $this->assertTrue(PanelQuota::exhausted($panel));

        $ask = $this->tap($tenant, "panelqresetask:{$panel->id}");
        $this->assertStringContainsString("panelqreset:{$panel->id}", $ask);
        $this->assertSame(100.0, PanelQuota::soldGb($panel->fresh()), 'asking does not reset');

        $this->tap($tenant, "panelqreset:{$panel->id}");

        $this->assertSame(0.0, PanelQuota::soldGb($panel->fresh()));
        $this->assertFalse(PanelQuota::exhausted($panel->fresh()));
    }

    public function test_the_clear_button_removes_the_ceiling_without_touching_the_meter(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['sale_quota_gb' => 100, 'sold_gb' => 90]);

        $this->tap($tenant, "panelqclear:{$panel->id}");

        $fresh = $panel->fresh();
        $this->assertNull(PanelQuota::limitGb($fresh));
        $this->assertSame(90.0, PanelQuota::soldGb($fresh), 'how much was sold is still true');
    }

    // ── isolation ───────────────────────────────────────────────────────

    public function test_another_shops_panel_quota_cannot_be_set_cleared_or_reset(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $panel = $this->panel($theirs, ['sale_quota_gb' => 100, 'sold_gb' => 90]);

        $this->tap($mine, "peset:quota:{$panel->id}");
        $this->type($mine, '9999');
        $this->tap($mine, "panelqclear:{$panel->id}");
        $this->tap($mine, "panelqreset:{$panel->id}");

        $fresh = $panel->fresh();
        $this->assertSame(100.0, PanelQuota::limitGb($fresh));
        $this->assertSame(90.0, PanelQuota::soldGb($fresh));
    }

    public function test_a_stranger_reaches_none_of_it(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, ['sale_quota_gb' => 100, 'sold_gb' => 90]);

        foreach (["panelqclear:{$panel->id}", "panelqreset:{$panel->id}", "peset:quota:{$panel->id}"] as $data) {
            $this->tap($tenant, $data, from: 4242);
        }

        $fresh = $panel->fresh();
        $this->assertSame(100.0, PanelQuota::limitGb($fresh));
        $this->assertSame(90.0, PanelQuota::soldGb($fresh));
    }
}
