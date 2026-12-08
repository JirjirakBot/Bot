<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\InvoiceView;
use App\Support\PlanLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A plan may be sold in fractions of a gigabyte — «۰.۵ گیگ», «۰.۲۵ گیگ».
 *
 * The column was an integer and the wizard read the volume through a digit filter, so «0.5» was
 * saved as a FIVE-gigabyte plan, and an (int) anywhere between the plan and the panel would have
 * turned half a gig into «unlimited». Each of those is asserted here, from the admin's keystroke to
 * the spec the panel is handed.
 */
class FractionalPlanVolumeTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'frac', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:FRAC', 'bot_username' => 'fracbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
    }

    private function panelAndNode(): array
    {
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://p.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $node = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);

        return [$panel, $node];
    }

    private function plan(?float $gb, ?Location $at = null): Plan
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'Mini',
            'duration_days' => 30, 'data_limit_gb' => $gb, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        if ($at) {
            $plan->locations()->sync([$at->id => ['price_delta' => 0]]);
        }

        return $plan;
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

    private function type(string $text): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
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

    // ── storage ────────────────────────────────────────────────────────

    public function test_the_column_keeps_a_fraction_of_a_gigabyte(): void
    {
        $plan = $this->plan(0.25);

        $this->assertSame(0.25, $plan->fresh()->data_limit_gb);
        $this->assertFalse($plan->fresh()->isUnlimited());
        $this->assertSame('0.25 گیگ', $plan->fresh()->volumeLabel());
    }

    // ── the create wizard ──────────────────────────────────────────────

    public function test_the_wizard_reads_a_persian_decimal_as_half_a_gigabyte_not_five(): void
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $this->arm('plangb', ['plan_wizard' => ['category_id' => $category->id, 'name' => 'Mini', 'duration' => 30]]);

        $this->type('۰٫۵');

        $admin = $this->admin();
        $this->assertSame('planiplimit', $admin->meta['awaiting']);
        $this->assertSame(0.5, (float) $admin->meta['plan_wizard']['gb']);
    }

    public function test_the_wizard_refuses_a_cap_below_ten_megabytes(): void
    {
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $this->arm('plangb', ['plan_wizard' => ['category_id' => $category->id, 'name' => 'Mini', 'duration' => 30]]);

        $out = $this->type('0.001');

        $this->assertStringContainsString('کمترین حجم', $out);
        $admin = $this->admin();
        $this->assertSame('plangb', $admin->meta['awaiting']);
        $this->assertArrayNotHasKey('gb', $admin->meta['plan_wizard']);
    }

    public function test_the_last_step_saves_the_fraction_on_the_plan(): void
    {
        [$panel, $node] = $this->panelAndNode();
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $this->arm('planprice', ['plan_wizard' => [
            'category_id' => $category->id, 'name' => 'Mini', 'duration' => 30, 'gb' => 0.5,
            'ip_limit' => 0, 'panel_id' => $panel->id, 'location_ids' => [$node->id],
        ]]);

        $this->type('15000');

        $plan = Plan::where('tenant_id', $this->tenant->id)->where('name', 'Mini')->firstOrFail();
        $this->assertSame(0.5, $plan->data_limit_gb);
    }

    // ── the edit field ─────────────────────────────────────────────────

    public function test_editing_the_volume_accepts_a_fraction(): void
    {
        $plan = $this->plan(10);
        $this->arm("pfield:gb:{$plan->id}");

        $this->type('0.25');

        $this->assertSame(0.25, $plan->fresh()->data_limit_gb);
    }

    public function test_editing_the_volume_refuses_a_non_number_and_keeps_the_old_one(): void
    {
        $plan = $this->plan(10);
        $this->arm("pfield:gb:{$plan->id}");

        $this->type('نیم گیگ');

        $this->assertSame(10.0, $plan->fresh()->data_limit_gb);
        $this->assertSame("pfield:gb:{$plan->id}", $this->admin()->meta['awaiting']);
    }

    public function test_zero_is_still_unlimited(): void
    {
        $plan = $this->plan(10);
        $this->arm("pfield:gb:{$plan->id}");

        $this->type('0');

        $this->assertNull($plan->fresh()->data_limit_gb);
        $this->assertTrue($plan->fresh()->isUnlimited());
    }

    // ── what the panel is asked for ────────────────────────────────────

    public function test_a_half_gigabyte_plan_reaches_the_panel_as_half_a_gigabyte(): void
    {
        [, $node] = $this->panelAndNode();
        $plan = $this->plan(0.5, $node);
        $user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242]);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT',
            'meta' => ['location_id' => $node->id],
        ]);

        $account = app(ProvisioningService::class)->provision($order);

        $this->assertSame(0.5, FakePanelAdapter::$createdSpecs[0]->dataLimitGb);
        $this->assertSame(0.5, $account->fresh()->data_limit_gb);
    }

    // ── labels ─────────────────────────────────────────────────────────

    public function test_labels_print_the_fraction_and_invoice_says_it(): void
    {
        $plan = $this->plan(0.5);

        $this->assertSame('0.5GB', PlanLabel::volume(0.5));
        $this->assertSame('نامحدود', PlanLabel::volume(null));
        $this->assertStringContainsString('0.5GB', PlanLabel::button($plan));

        $user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4243]);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 1000, 'currency' => 'IRT',
        ]);
        $this->assertStringContainsString('0.5 گیگ', InvoiceView::text($order));
    }

    public function test_a_name_that_already_says_the_fraction_is_not_repeated(): void
    {
        $this->assertFalse(PlanLabel::volumeIsNews('۰٫۵ گیگ', 0.5));
        $this->assertFalse(PlanLabel::volumeIsNews('0.5GB', 0.5));
        // …but half a gig is not five, and five is not half.
        $this->assertTrue(PlanLabel::volumeIsNews('5 گیگ', 0.5));
        $this->assertTrue(PlanLabel::volumeIsNews('0.5 گیگ', 5.0));
        $this->assertFalse(PlanLabel::volumeIsNews('50 گیگ', 50.0));
    }
}
