<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\DurationTabs;
use App\Support\InvoiceView;
use App\Support\PlanLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A plan's length can be given in hours — «۱۲ ساعته», «۱ روز و ۶ ساعت».
 *
 * Every expiry used to be `addDays($plan->duration_days)` at its own call site, so a twelve-hour
 * plan (zero days) would have been read by each of them as «never expires». The length now comes
 * from one helper, and each path that builds or extends a service is asserted against it here.
 */
class HourlyPlanDurationTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-09-26 10:00:00', config('app.timezone')));
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        FakePanelAdapter::$delayedStart = true;
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'hourly', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:HOUR', 'bot_username' => 'hourbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function node(): Location
    {
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://p.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);

        return Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
    }

    private function plan(int $days, ?int $hours, ?Location $at = null, array $attrs = []): Plan
    {
        $category = Category::firstOrCreate(['tenant_id' => $this->tenant->id, 'name' => 'c'], ['is_visible' => true]);
        $plan = Plan::create(array_merge([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'Hourly',
            'duration_days' => $days, 'duration_hours' => $hours, 'data_limit_gb' => 5, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ], $attrs));
        if ($at) {
            $plan->locations()->sync([$at->id => ['price_delta' => 0]]);
        }

        return $plan;
    }

    private function order(Plan $plan, array $attrs = []): Order
    {
        $user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => random_int(2000, 999999)]);

        return Order::create(array_merge([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
        ], $attrs));
    }

    private function admin(): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
    }

    private function arm(string $awaiting, array $meta = []): void
    {
        $admin = $this->admin();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => $awaiting], $meta)]);
    }

    private function tap(string $data): string
    {
        return $this->dispatch(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(string $text): string
    {
        return $this->dispatch(['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            Update::class,
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── the helper ─────────────────────────────────────────────────────

    public function test_the_length_is_days_plus_hours_and_says_so(): void
    {
        $twelveHours = $this->plan(0, 12);
        $dayAndSix = $this->plan(1, 6);
        $month = $this->plan(30, null);

        $this->assertSame(12, $twelveHours->durationHours());
        $this->assertSame('۱۲ ساعت', $twelveHours->durationLabel());
        $this->assertSame('۱ روز و ۶ ساعت', $dayAndSix->durationLabel());
        $this->assertSame('۳۰ روز', $month->durationLabel());
        $this->assertSame('بدون انقضا', $this->plan(0, null)->durationLabel());

        $this->assertEquals(now()->addHours(12), $twelveHours->expiresFrom(now()));
        $this->assertEquals(now()->addDays(30), $month->expiresFrom(now()));
        $this->assertNull($this->plan(0, null)->expiresFrom(now()), 'zero is «no expiry», not «now»');
        $this->assertSame([1, 12], Plan::splitHours(36));
    }

    // ── every path that builds or extends a service ────────────────────

    public function test_a_twelve_hour_plan_is_built_to_expire_in_twelve_hours(): void
    {
        $node = $this->node();
        $plan = $this->plan(0, 12, $node);

        $account = app(ProvisioningService::class)->provision($this->order($plan, ['meta' => ['location_id' => $node->id]]));

        $this->assertEquals(now()->addHours(12), FakePanelAdapter::$createdSpecs[0]->expiresAt);
        $this->assertEquals(now()->addHours(12)->toDateTimeString(), $account->fresh()->expires_at->toDateTimeString());
    }

    public function test_a_held_hourly_plan_holds_for_at_least_its_length(): void
    {
        $node = $this->node();
        $plan = $this->plan(0, 12, $node, ['start_on_first_use' => true]);

        app(ProvisioningService::class)->provision($this->order($plan, ['meta' => ['location_id' => $node->id]]));

        $this->assertSame(1, FakePanelAdapter::$createdSpecs[0]->holdDays, 'rounded UP to a whole day, never zero');
    }

    public function test_a_renewal_extends_by_the_plans_hours(): void
    {
        $node = $this->node();
        $plan = $this->plan(0, 6, $node);
        $first = $this->order($plan);
        $account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $first->bot_user_id, 'order_id' => $first->id,
            'panel_id' => $node->panel_id, 'external_id' => 'u1', 'status' => 'active',
            'data_limit_gb' => 5, 'expires_at' => now()->subHour(),
        ]);
        $renewal = $this->order($plan, ['type' => 'renew', 'meta' => ['account_id' => $account->id]]);

        app(ProvisioningService::class)->renew($renewal);

        $this->assertEquals(now()->addHours(6)->toDateTimeString(), $account->fresh()->expires_at->toDateTimeString());
    }

    public function test_a_pooled_item_handed_over_expires_by_the_plans_hours(): void
    {
        $plan = $this->plan(0, 8, null, ['is_manual' => true]);
        $order = $this->order($plan);
        $config = ManualConfig::create(['tenant_id' => $this->tenant->id, 'plan_id' => $plan->id, 'config' => 'vless://x']);

        $account = app(ProvisioningService::class)->accountFromManualConfig($order, $plan, $config);

        $this->assertEquals(now()->addHours(8)->toDateTimeString(), $account->fresh()->expires_at->toDateTimeString());
    }

    // ── the create wizard ──────────────────────────────────────────────

    public function test_the_wizard_offers_hours_beside_the_days(): void
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $this->arm('planname', ['plan_wizard' => ['category_id' => $category->id, 'default_dur' => 30]]);

        $out = $this->type('Night pass');
        $this->assertStringContainsString('planunit:h', $out);
        $this->assertStringContainsString('planq:dur:30', $out, 'days are answered on the same screen');
        $this->assertSame('plandur', $this->admin()->meta['awaiting']);

        $this->tap('planunit:h');
        $this->assertSame('plandurh', $this->admin()->meta['awaiting']);

        $this->type('۳۶');
        $bag = $this->admin()->meta['plan_wizard'];
        $this->assertSame(36, (int) $bag['duration_h'], 'one answer, split only when the plan is written');
        $this->assertArrayNotHasKey('duration', $bag);
        $this->assertSame('plangb', $this->admin()->meta['awaiting']);
    }

    public function test_typing_days_at_the_unit_step_still_means_days(): void
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $this->arm('plandurunit', ['plan_wizard' => ['category_id' => $category->id, 'name' => 'P', 'default_dur' => 30]]);

        $this->type('60');

        $bag = $this->admin()->meta['plan_wizard'];
        $this->assertSame(60, (int) $bag['duration']);
        $this->assertArrayNotHasKey('duration_h', $bag);
        // …and «back» from the volume step still lands on the days prompt.
        $this->assertContains('plandur', array_column($this->admin()->meta['step_trail'], 's'));
    }

    public function test_the_last_step_saves_the_hours_on_the_plan(): void
    {
        $node = $this->node();
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $this->arm('planprice', ['plan_wizard' => [
            'category_id' => $category->id, 'name' => 'Night', 'duration_h' => 36, 'gb' => 1,
            'ip_limit' => 0, 'panel_id' => $node->panel_id, 'location_ids' => [$node->id],
        ]]);

        $out = $this->type('5000');

        $plan = Plan::where('tenant_id', $this->tenant->id)->where('name', 'Night')->firstOrFail();
        $this->assertSame(1, $plan->duration_days);
        $this->assertSame(12, $plan->duration_hours);
        $this->assertStringContainsString('۱ روز و ۱۲ ساعت', $out);
    }

    public function test_a_zero_or_non_numeric_hour_count_is_refused(): void
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $this->arm('plandurh', ['plan_wizard' => ['category_id' => $category->id, 'name' => 'P']]);

        $this->type('0');
        $this->assertSame('plandurh', $this->admin()->meta['awaiting']);
        $this->type('دوازده');
        $this->assertSame('plandurh', $this->admin()->meta['awaiting']);
        $this->assertArrayNotHasKey('duration_h', $this->admin()->meta['plan_wizard']);
    }

    // ── the edit field ─────────────────────────────────────────────────

    public function test_the_duration_can_be_edited_in_hours_and_back_in_days(): void
    {
        $plan = $this->plan(30, null);

        $out = $this->tap("pset:dur:{$plan->id}");
        $this->assertStringContainsString("pdurunit:h:{$plan->id}", $out);

        $this->tap("pdurunit:h:{$plan->id}");
        $this->assertSame("pfield:durh:{$plan->id}", $this->admin()->meta['awaiting']);
        $this->type('12');
        $this->assertSame(0, $plan->fresh()->duration_days);
        $this->assertSame(12, $plan->fresh()->duration_hours);

        // Days replace the whole length — the hours go with them.
        $this->tap("pset:dur:{$plan->id}");
        $this->type('7');
        $this->assertSame(7, $plan->fresh()->duration_days);
        $this->assertSame(0, (int) $plan->fresh()->duration_hours);
    }

    public function test_the_wizard_offers_no_expiry_as_a_unit_and_takes_it_as_zero_days(): void
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $this->arm('planname', ['plan_wizard' => ['category_id' => $category->id, 'default_dur' => 30, 'duration_h' => 12]]);

        $this->assertStringContainsString('planunit:n', $this->type('Forever pass'));

        $this->tap('planunit:n');

        $bag = $this->admin()->meta['plan_wizard'];
        $this->assertSame(0, (int) $bag['duration'], 'zero days is «بدون انقضا»');
        $this->assertArrayNotHasKey('duration_h', $bag, 'one answer per unit');
        $this->assertSame('plangb', $this->admin()->meta['awaiting']);
        // «◀️ مرحله قبل» from the volume step lands on the days prompt, as after typed days.
        $this->assertContains('plandur', array_column($this->admin()->meta['step_trail'], 's'));
    }

    public function test_the_duration_edit_offers_no_expiry_in_either_unit(): void
    {
        $plan = $this->plan(1, 6);

        $this->assertStringContainsString("pdurunit:n:{$plan->id}", $this->tap("pset:dur:{$plan->id}"));
        $this->assertStringContainsString("pdurunit:n:{$plan->id}", $this->tap("pdurunit:h:{$plan->id}"));

        $this->tap("pdurunit:n:{$plan->id}");

        $plan->refresh();
        $this->assertSame(0, $plan->duration_days);
        $this->assertSame(0, (int) $plan->duration_hours);
        $this->assertFalse($plan->hasExpiry());
        $this->assertSame('بدون انقضا', $plan->durationLabel());
    }

    public function test_no_expiry_by_button_leaves_no_duration_question_listening(): void
    {
        $plan = $this->plan(30, null);

        $this->tap("pset:dur:{$plan->id}");
        $this->assertSame("pfield:dur:{$plan->id}", $this->admin()->meta['awaiting']);

        $this->tap("pdurunit:n:{$plan->id}");
        $this->assertNull($this->admin()->meta['awaiting'] ?? null, 'the typed-days question is answered by the button');

        // The seller's next message is not a new length for the plan they just set to «never».
        $this->type('45');
        $this->assertSame(0, $plan->fresh()->duration_days);
    }

    public function test_a_batch_wizard_takes_no_expiry_and_moves_to_its_volume_keyboard(): void
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $this->arm('plandurunit', ['plan_wizard' => ['category_id' => $category->id, 'batch' => true, 'default_dur' => 30]]);

        $this->tap('planunit:n');

        $this->assertSame(0, (int) $this->admin()->meta['plan_wizard']['duration']);
        $this->assertSame('pbvol', $this->admin()->meta['awaiting']);
    }

    // ── what the customer and the admin read ───────────────────────────

    public function test_lists_and_the_invoice_say_hours(): void
    {
        $plan = $this->plan(0, 12);

        $this->assertStringContainsString('۱۲ ساعت', PlanLabel::adminRow($plan));
        $this->assertStringContainsString('۱۲ ساعت', InvoiceView::text($this->order($plan, ['status' => 'pending'])));
        $this->assertStringContainsString('۱۲ ساعت', $this->tap("aplan:{$plan->id}"));
    }

    public function test_an_hourly_plan_gets_its_own_duration_tab(): void
    {
        $hourly = $this->plan(0, 12);
        $month = $this->plan(30, null);

        [$shown, $tabs, $selected] = DurationTabs::split(collect([$month, $hourly]), null);

        $this->assertCount(2, $tabs);
        $this->assertSame(DurationTabs::key($hourly), $selected, 'the shortest tab opens first');
        $this->assertSame([$hourly->id], $shown->pluck('id')->all());
        $this->assertSame('۱۲ ساعت', DurationTabs::label(DurationTabs::key($hourly), false));
        $this->assertSame(30, DurationTabs::key($month), 'a whole-day plan keeps its day-count key');

        [$shown] = DurationTabs::split(collect([$month, $hourly]), 30);
        $this->assertSame([$month->id], $shown->pluck('id')->all());
    }
}
