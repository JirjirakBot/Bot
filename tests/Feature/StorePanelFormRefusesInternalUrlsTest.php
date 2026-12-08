<?php

namespace Tests\Feature;

use App\Filament\Store\Resources\Panels\Pages\CreatePanel;
use App\Models\Panel;
use App\Models\Tenant;
use App\Models\TenantAdmin;
use App\Support\PanelUrlValidator;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** The shop web console must not be a way round the bot's panel-URL (SSRF) gate. */
class StorePanelFormRefusesInternalUrlsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        PanelUrlValidator::resolveUsing(null);
        parent::tearDown();
    }

    public function test_the_store_panel_form_refuses_internal_hosts_when_private_hosts_are_blocked(): void
    {
        config(['services.panels.block_private_hosts' => true]);
        PanelUrlValidator::resolveUsing(fn (string $h): array => ['93.184.216.34']);

        $tenant = Tenant::create([
            'slug' => 'ssrfshop', 'name' => 'S', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:SSRF', 'bot_username' => 'ssrfbot', 'branding' => ['admin_ids' => [4242]],
        ]);
        [$admin] = TenantAdmin::issueFor($tenant, 4242, 'Owner');
        Filament::setCurrentPanel('store');
        auth('store')->login($admin);

        foreach (['http://169.254.169.254/latest/meta-data', 'http://127.0.0.1:6379', 'http://10.0.0.5:3306'] as $url) {
            Livewire::test(CreatePanel::class)
                ->fillForm(['type' => '3x-ui', 'name' => 'x', 'base_url' => $url])
                ->call('create')
                ->assertHasFormErrors(['base_url']);
        }
        $this->assertSame(0, Panel::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());

        Livewire::test(CreatePanel::class)
            ->fillForm(['type' => '3x-ui', 'name' => 'ok', 'base_url' => 'https://panel.example.com:2053', 'sub_url_base' => 'http://169.254.169.254'])
            ->call('create')
            ->assertHasFormErrors(['sub_url_base']);
    }
}
