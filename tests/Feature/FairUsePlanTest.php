<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\AuditLog;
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
use App\Support\ServiceView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «♾ نامحدود منصفانه»: sold as unlimited, capped on the panel.
 *
 * The flag changes what the CUSTOMER reads and nothing else — the panel must still be handed the
 * real 100 GB, or "fair use" would be a plain unlimited plan.
 */
class FairUsePlanTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 2001;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$createdSpecs = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{tenant:Tenant,plan:Plan,location:Location} */
    private function world(bool $fair = false, string $name = 'ویژه'): array
    {
        $tenant = Tenant::create([
            'slug' => 'fair'.random_int(1, 99999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:F'.random_int(1, 99999), 'bot_username' => 'fairbot'.random_int(1, 99999),
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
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
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true, 'fair_use' => $fair,
        ]);
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);

        return compact('tenant', 'plan', 'location');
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

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function buy(Tenant $tenant, Plan $plan, Location $at): Account
    {
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => random_int(5000, 999999)]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 200000, 'currency' => 'IRT',
            'meta' => ['location_id' => $at->id],
        ]);

        return app(ProvisioningService::class)->provision($order);
    }

    public function test_the_button_says_unlimited_and_not_the_cap(): void
    {
        ['plan' => $plan] = $this->world(true);

        $label = PlanLabel::button($plan);

        $this->assertStringContainsString('نامحدود', $label);
        $this->assertStringNotContainsString('100GB', $label);
        $this->assertStringNotContainsString('100', $label);
    }

    public function test_without_the_flag_the_button_is_unchanged(): void
    {
        ['plan' => $plan] = $this->world(false);

        $label = PlanLabel::button($plan);

        $this->assertStringContainsString('100GB', $label);
        $this->assertStringNotContainsString('نامحدود', $label);
    }

    public function test_the_admin_row_keeps_the_real_cap_and_marks_it(): void
    {
        ['plan' => $plan] = $this->world(true);

        $row = PlanLabel::adminRow($plan);

        $this->assertStringContainsString('100GB', $row);
        $this->assertStringContainsString('♾', $row);
        $this->assertStringNotContainsString('♾', PlanLabel::adminRow($this->world(false)['plan']));
    }

    public function test_the_invoice_line_says_unlimited(): void
    {
        ['tenant' => $tenant, 'plan' => $plan] = $this->world(true);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 200000, 'currency' => 'IRT',
        ]);

        $text = InvoiceView::text($order);

        $this->assertStringContainsString('نامحدود', $text);
        $this->assertStringNotContainsString('100 گیگ', $text);

        $plan->update(['fair_use' => false]);
        $this->assertStringContainsString('100 گیگ', InvoiceView::text($order->fresh()));
    }

    public function test_the_panel_still_gets_the_real_cap_and_the_customer_card_reads_fair_use(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->world(true);

        $account = $this->buy($tenant, $plan, $location);

        $this->assertNotEmpty(FakePanelAdapter::$createdSpecs);
        $this->assertSame(100.0, (float) FakePanelAdapter::$createdSpecs[0]->dataLimitGb, 'the panel enforces the real cap');
        $this->assertSame(100.0, (float) $account->data_limit_gb);
        $this->assertStringContainsString('مصرف منصفانه', ServiceView::statusLine($account->fresh()));
        $this->assertStringNotContainsString('100', ServiceView::statusLine($account->fresh()));
    }

    public function test_an_ordinary_service_card_still_shows_the_cap(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->world(false);

        $account = $this->buy($tenant, $plan, $location);

        $this->assertStringContainsString('100 GB', ServiceView::statusLine($account->fresh()));
    }

    public function test_the_admin_toggles_it_from_the_plan_card(): void
    {
        ['tenant' => $tenant, 'plan' => $plan] = $this->world(false);

        $card = $this->tap($tenant, "planadv:{$plan->id}");
        $this->assertStringContainsString("planfair:{$plan->id}", $card);
        $this->assertStringContainsString('خاموش', $card);

        $after = $this->tap($tenant, "planfair:{$plan->id}");
        $this->assertTrue((bool) $plan->fresh()->fair_use);
        $this->assertStringContainsString('روشن', $after, 'the card re-draws as on');
        $this->assertSame(1, AuditLog::where('action', 'plans.fair_use')->count());

        $off = $this->tap($tenant, "planfair:{$plan->id}");
        $this->assertFalse((bool) $plan->fresh()->fair_use);
        $this->assertStringContainsString('خاموش', $off);
    }

    public function test_a_customer_cannot_toggle_it(): void
    {
        ['tenant' => $tenant, 'plan' => $plan] = $this->world(false);

        $this->tap($tenant, "planfair:{$plan->id}", self::CUSTOMER);

        $this->assertFalse((bool) $plan->fresh()->fair_use);
    }

    public function test_another_shops_admin_cannot_toggle_this_shops_plan(): void
    {
        ['plan' => $plan] = $this->world(false);
        ['tenant' => $other] = $this->world(false);

        $this->tap($other, "planfair:{$plan->id}");

        $this->assertFalse((bool) $plan->fresh()->fair_use);
    }

    public function test_a_plan_with_no_cap_has_nothing_to_hide(): void
    {
        ['tenant' => $tenant, 'plan' => $plan] = $this->world(false);
        $plan->update(['data_limit_gb' => null]);

        $this->tap($tenant, "planfair:{$plan->id}");

        $this->assertFalse((bool) $plan->fresh()->fair_use);
    }
}
