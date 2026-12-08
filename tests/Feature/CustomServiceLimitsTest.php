<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\CustomServiceLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📏 محدودهٔ سرویس دلخواه» — the seller's own min/max volume and days for a customer-built service.
 *
 * The bounds were constants (0–100000 GB, 1–3650 days). Now each of the four is set from its own
 * cancelable prompt, shown on a view with a per-field reset, stored per shop — and the customer
 * wizard both quotes and enforces whatever the seller chose.
 */
class CustomServiceLimitsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 700;

    private int $shops = 0;

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "cs{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:CS{$n}", 'bot_username' => "csbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
            'switches' => ['custom_service' => true],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function user(Tenant $tenant, int $who): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $who)->firstOrFail();
    }

    private function arm(Tenant $tenant, string $awaiting, int $who, array $meta = []): void
    {
        $user = $this->user($tenant, $who);
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => $awaiting], $meta)]);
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

    // ── the rules ──────────────────────────────────────────────────────

    public function test_defaults_are_the_old_hard_coded_range(): void
    {
        $limits = CustomServiceLimits::forTenant($this->shop());

        $this->assertSame(['min_gb' => 0.0, 'max_gb' => 100000.0, 'min_days' => 1, 'max_days' => 3650, 'min_users' => 1, 'max_users' => 10, 'base_users' => 1], $limits);
        $this->assertTrue(CustomServiceLimits::acceptsGb($limits, 0), 'unlimited is on offer by default');
        $this->assertFalse(CustomServiceLimits::acceptsDays($limits, 0));
        $this->assertFalse(CustomServiceLimits::acceptsDays($limits, 3651));
    }

    public function test_a_volume_floor_switches_unlimited_off(): void
    {
        $limits = ['min_gb' => 5, 'max_gb' => 50, 'min_days' => 1, 'max_days' => 30];

        $this->assertFalse(CustomServiceLimits::acceptsGb($limits, 0));
        $this->assertFalse(CustomServiceLimits::acceptsGb($limits, 4));
        $this->assertTrue(CustomServiceLimits::acceptsGb($limits, 5));
        $this->assertTrue(CustomServiceLimits::acceptsGb($limits, 50));
        $this->assertFalse(CustomServiceLimits::acceptsGb($limits, 51));
        $this->assertStringNotContainsString('نامحدود', CustomServiceLimits::gbRange($limits));
        $this->assertStringContainsString('نامحدود', CustomServiceLimits::gbRange(CustomServiceLimits::DEFAULTS));
    }

    public function test_the_range_can_never_be_saved_upside_down(): void
    {
        $tenant = $this->shop(['custom_limits' => ['max_gb' => 50, 'min_days' => 10]]);

        $this->assertNotNull(CustomServiceLimits::problem($tenant, 'min_gb', 60));
        $this->assertNull(CustomServiceLimits::problem($tenant, 'min_gb', 50));
        $this->assertNotNull(CustomServiceLimits::problem($tenant, 'max_days', 9));
        $this->assertNotNull(CustomServiceLimits::problem($tenant, 'max_gb', 0), 'below the field bound');
        $this->assertNotNull(CustomServiceLimits::problem($tenant, 'max_days', 4000), 'above the field bound');
    }

    // ── the admin screen ───────────────────────────────────────────────

    public function test_the_view_shows_the_current_values_and_is_reachable_from_the_tiers(): void
    {
        $tenant = $this->shop(['custom_limits' => ['min_gb' => 5]]);

        $this->assertStringContainsString('cslimits', $this->tap($tenant, 'admin:tiers'));

        $out = $this->tap($tenant, 'cslimits');
        $this->assertStringContainsString('cslimset:min_gb', $out);
        $this->assertStringContainsString('cslimset:max_days', $out);
        $this->assertStringContainsString('cslimreset:min_gb', $out, 'a custom field offers its reset');
        $this->assertStringNotContainsString('cslimreset:max_gb', $out, 'a default field does not');
        $this->assertStringContainsString('cslimresetall', $out);
    }

    public function test_each_field_is_set_from_its_own_prompt(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'cslimset:min_gb');
        $this->assertSame('cslimit:min_gb', $this->user($tenant, self::ADMIN)->meta['awaiting']);
        $this->type($tenant, '۵');

        $this->tap($tenant, 'cslimset:max_days');
        $this->type($tenant, '90');

        $limits = CustomServiceLimits::forTenant($tenant->fresh());
        $this->assertSame(5.0, $limits['min_gb']);
        $this->assertSame(90, $limits['max_days']);
        $this->assertNull($this->user($tenant, self::ADMIN)->meta['awaiting'] ?? null);
    }

    public function test_a_bad_value_is_refused_and_the_prompt_stays_open(): void
    {
        $tenant = $this->shop(['custom_limits' => ['max_gb' => 50]]);

        $this->tap($tenant, 'cslimset:min_gb');
        $this->type($tenant, 'پنج');
        $this->assertSame('cslimit:min_gb', $this->user($tenant, self::ADMIN)->meta['awaiting']);

        $out = $this->type($tenant, '80');
        $this->assertStringContainsString('بیشترین', $out, 'a minimum above the maximum says why');
        $this->assertSame(0.0, CustomServiceLimits::forTenant($tenant->fresh())['min_gb']);
    }

    public function test_cancel_returns_to_the_view_without_saving(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'cslimset:max_gb');
        $this->tap($tenant, 'cancel');

        $this->assertNull($this->user($tenant, self::ADMIN)->meta['awaiting'] ?? null);
        $this->assertFalse(CustomServiceLimits::isCustom($tenant->fresh(), 'max_gb'));
    }

    public function test_a_field_and_then_all_fields_go_back_to_default(): void
    {
        $tenant = $this->shop(['custom_limits' => ['min_gb' => 5, 'max_days' => 30]]);

        $this->tap($tenant, 'cslimreset:min_gb');
        $this->assertFalse(CustomServiceLimits::isCustom($tenant->fresh(), 'min_gb'));
        $this->assertTrue(CustomServiceLimits::isCustom($tenant->fresh(), 'max_days'));

        $this->tap($tenant, 'cslimresetall');
        $this->assertTrue(CustomServiceLimits::isCustom($tenant->fresh(), 'max_days'), 'the first tap only asks');
        $this->tap($tenant, 'cslimresetallok');
        $this->assertArrayNotHasKey('custom_limits', $tenant->fresh()->branding);
    }

    public function test_settings_belong_to_one_shop_and_a_customer_cannot_write_them(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop(['custom_limits' => ['max_gb' => 20]]);

        $this->tap($mine, 'cslimset:max_gb');
        $this->type($mine, '40');

        $this->assertSame(40.0, CustomServiceLimits::forTenant($mine->fresh())['max_gb']);
        $this->assertSame(20.0, CustomServiceLimits::forTenant($theirs->fresh())['max_gb'], 'the other shop is untouched');

        $this->tap($mine, 'cslimresetallok', self::CUSTOMER);
        $this->assertSame(40.0, CustomServiceLimits::forTenant($mine->fresh())['max_gb'], 'a customer cannot reset them');
    }

    // ── the customer wizard ────────────────────────────────────────────

    public function test_the_prompt_quotes_the_shops_range(): void
    {
        $tenant = $this->shop(['custom_limits' => ['min_gb' => 5, 'max_gb' => 50]]);

        $out = $this->tap($tenant, 'custom:start', self::CUSTOMER);

        $this->assertStringContainsString('۵ تا ۵۰ گیگ', $out);
    }

    public function test_a_volume_outside_the_range_is_refused_with_the_range(): void
    {
        $tenant = $this->shop(['custom_limits' => ['min_gb' => 5, 'max_gb' => 50]]);
        $this->arm($tenant, 'customgb', self::CUSTOMER, ['custom_wizard' => []]);

        $out = $this->type($tenant, '2', self::CUSTOMER);
        $this->assertStringContainsString('۵ تا ۵۰ گیگ', $out);
        $this->assertSame('customgb', $this->user($tenant, self::CUSTOMER)->meta['awaiting']);

        $this->type($tenant, '0', self::CUSTOMER);
        $this->assertSame('customgb', $this->user($tenant, self::CUSTOMER)->meta['awaiting'], 'unlimited is off under a floor');

        $this->type($tenant, '60', self::CUSTOMER);
        $this->assertSame('customgb', $this->user($tenant, self::CUSTOMER)->meta['awaiting']);

        $out = $this->type($tenant, '10', self::CUSTOMER);
        $this->assertSame('customdays', $this->user($tenant, self::CUSTOMER)->meta['awaiting']);
        $this->assertStringContainsString('۱ تا ۳,۶۵۰ روز', $out);
    }

    public function test_days_outside_the_range_are_refused(): void
    {
        $tenant = $this->shop(['custom_limits' => ['min_days' => 7, 'max_days' => 30]]);
        $this->arm($tenant, 'customdays', self::CUSTOMER, ['custom_wizard' => ['gb' => 10]]);

        $out = $this->type($tenant, '3', self::CUSTOMER);
        $this->assertStringContainsString('۷ تا ۳۰ روز', $out);
        $this->assertSame('customdays', $this->user($tenant, self::CUSTOMER)->meta['awaiting']);

        $this->type($tenant, '31', self::CUSTOMER);
        $this->assertSame('customdays', $this->user($tenant, self::CUSTOMER)->meta['awaiting']);

        $this->type($tenant, '۱۰', self::CUSTOMER);
        $this->assertSame('customname', $this->user($tenant, self::CUSTOMER)->meta['awaiting']);
        $this->assertSame(10, $this->user($tenant, self::CUSTOMER)->meta['custom_wizard']['days']);
    }

    public function test_confirm_refuses_an_answer_the_range_no_longer_allows(): void
    {
        $tenant = $this->shop(['custom_limits' => ['max_gb' => 50]]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://p.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $node = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        // Answered before the seller narrowed the range.
        $this->arm($tenant, '', self::CUSTOMER, ['custom_wizard' => ['gb' => 100, 'days' => 10, 'name' => 'x']]);

        $this->tap($tenant, "customloc:{$node->id}", self::CUSTOMER);
        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->count());

        // …while an answer inside the range still becomes an order.
        $this->arm($tenant, '', self::CUSTOMER, ['custom_wizard' => ['gb' => 40, 'days' => 10, 'name' => 'x']]);
        $this->tap($tenant, "customloc:{$node->id}", self::CUSTOMER);
        $this->assertSame(1, Order::where('tenant_id', $tenant->id)->count());
    }

    public function test_a_wizard_in_progress_cannot_create_an_order_once_sales_are_closed(): void
    {
        $tenant = $this->shop();
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://p.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $node = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $this->arm($tenant, '', self::CUSTOMER, ['custom_wizard' => ['gb' => 10, 'days' => 10, 'name' => 'x']]);

        // Sales close while the customer is mid-wizard.
        $tenant->update(['switches' => ['custom_service' => true, 'sales' => false]]);
        $this->tap($tenant, "customloc:{$node->id}", self::CUSTOMER);
        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->count());

        // The control: the same step with sales open still builds the order.
        $tenant->update(['switches' => ['custom_service' => true, 'sales' => true]]);
        $this->tap($tenant, "customloc:{$node->id}", self::CUSTOMER);
        $this->assertSame(1, Order::where('tenant_id', $tenant->id)->count());
    }
}
