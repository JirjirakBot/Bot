<?php

namespace Tests\Feature;

use App\Filament\Pages\ShopSettings;
use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Payments\PaymentResource;
use App\Filament\Resources\Resellers\ResellerResource;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CsvExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create(['name' => 'Admin', 'email' => 'a@b.com', 'password' => 'password']);
    }

    public function test_dashboard_renders_with_stats(): void
    {
        $this->actingAs($this->admin());

        // The dashboard renders the auto-discovered PlatformStatsWidget.
        $this->get('/admin')->assertSuccessful();
    }

    /**
     * The shop-settings page renders — every tab, every entry, with a fully configured shop behind it.
     *
     * Worth an HTTP request rather than a source scan, because what this form is made of is mostly
     * CALLBACKS: read-only entries whose state is computed per record, toggles whose default comes
     * from Support\Switches, tab visibility keyed to the page being an edit. None of that is checked
     * until something renders it, and a form that throws is a shop nobody can administer.
     *
     * The record is deliberately furnished — channels, emoji, stars, an admin list — so the entries
     * that summarise those run their real branches instead of their «nothing configured» ones.
     */
    public function test_shop_settings_page_renders_every_tab(): void
    {
        $this->actingAs($this->admin());

        $tenant = Tenant::create([
            'slug' => 'edit-me', 'name' => 'Edit Me', 'type' => 'seller', 'currency' => 'IRT',
            'bot_token' => '123:token', 'bot_username' => 'editbot', 'status' => 'active',
            'switches' => ['bot' => false, 'payment_stars' => true],
            'branding' => [
                'admin_ids' => [111, 222],
                'admin_scopes' => ['222' => ['settings']],
                'name' => 'برند',
                'gateway_after_n' => 2,
                'faqs' => [['q' => 'q', 'a' => 'a']],
                'premium_emoji' => ['enabled' => true, 'library' => ['fire' => ['id' => '5', 'fallback' => '🔥']]],
                'reply_menu' => ['enabled' => true],
                'notify_channels' => [
                    'orders' => ['chat_id' => -100, 'title' => 'Ops', 'thread_id' => 7, 'topic_name' => 'سفارش‌ها', 'is_forum' => true],
                ],
            ],
            'payment_config' => ['gateway' => ['merchant_id' => 'm']],
        ]);

        $this->get(ShopSettings::getUrl())->assertSuccessful()->assertSee('Edit Me');
    }

    /** An install with no shop yet still opens the page — and says how to make one. */
    public function test_shop_settings_page_on_an_install_without_a_shop_says_how_to_create_it(): void
    {
        $this->actingAs($this->admin());

        $this->get(ShopSettings::getUrl())->assertSuccessful()->assertSee('bot:create-shop');
    }

    /** There is no list of shops and no «new shop» page: the install has exactly one. */
    public function test_there_is_no_shop_list_or_create_route(): void
    {
        $this->actingAs($this->admin());

        $this->get('/admin/tenants')->assertNotFound();
        $this->get('/admin/tenants/create')->assertNotFound();
    }

    public function test_audit_log_viewer_renders(): void
    {
        $this->actingAs($this->admin());
        $t = Tenant::create([
            'slug' => 't2', 'name' => 'T2', 'type' => 'seller', 'currency' => 'IRT', 'bot_token' => null,
        ]);
        AuditLog::record($t->id, 'payment.approved', 123, $t, ['amount' => 5000]);

        $this->get(AuditLogResource::getUrl('index'))->assertSuccessful();
    }

    public function test_orders_payments_resellers_and_charts_render_with_data(): void
    {
        $this->actingAs($this->admin());

        $t = Tenant::create(['slug' => 'r', 'name' => 'R', 'type' => 'seller', 'currency' => 'IRT', 'bot_token' => null]);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5, 'wallet_balance' => 0]);
        $o = Order::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'type' => 'new',
            'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
        ]);
        Payment::create([
            'order_id' => $o->id, 'tenant_id' => $t->id, 'rail' => 'card',
            'amount' => 100000, 'currency' => 'IRT', 'status' => 'confirmed',
        ]);
        Reseller::create([
            'parent_tenant_id' => $t->id, 'bot_user_id' => $u->id,
            'status' => 'active', 'credit' => 50000, 'discount_percent' => 10,
        ]);

        $this->get(OrderResource::getUrl('index'))->assertSuccessful();
        $this->get(PaymentResource::getUrl('index'))->assertSuccessful();
        $this->get(ResellerResource::getUrl('index'))->assertSuccessful();
        $this->get(CustomerResource::getUrl('index'))->assertSuccessful();
        // Dashboard renders financial stats + revenue + revenue-per-tenant charts against real data.
        $this->get('/admin')->assertSuccessful();
    }

    public function test_csv_exporter_builds_valid_csv(): void
    {
        $csv = CsvExporter::build(['ID', 'Name'], [[1, 'Alice'], [2, 'has, comma']]);

        $this->assertStringContainsString('ID,Name', $csv);
        $this->assertStringContainsString('1,Alice', $csv);
        $this->assertStringContainsString('"has, comma"', $csv); // comma-containing field is quoted
    }
}
