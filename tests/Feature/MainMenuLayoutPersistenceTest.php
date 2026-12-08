<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Support\MainMenuLayout;
use App\Support\MiniApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MainMenuLayoutPersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_layout_is_persisted_only_for_the_selected_tenant(): void
    {
        $first = Tenant::create([
            'slug' => 'menu-one', 'name' => 'Menu One', 'type' => 'seller', 'currency' => 'IRT',
            'branding' => ['name' => 'فروشگاه اول'],
        ]);
        $second = Tenant::create([
            'slug' => 'menu-two', 'name' => 'Menu Two', 'type' => 'seller', 'currency' => 'IRT',
            'branding' => ['name' => 'فروشگاه دوم'],
        ]);

        $layout = MainMenuLayout::move(MainMenuLayout::forTenant($first), 'wallet', 'previous');
        $layout = MainMenuLayout::withStyle($layout, 'buy', 'primary');
        $layout = MainMenuLayout::toggleVisible($layout, 'support');
        MainMenuLayout::save($first, $layout);

        $this->assertSame(['wallet', 'services'], MainMenuLayout::forTenant($first->fresh())['rows'][2]);
        $this->assertSame('primary', MainMenuLayout::style(MainMenuLayout::forTenant($first->fresh()), 'buy'));
        $this->assertFalse(MainMenuLayout::isVisible(MainMenuLayout::forTenant($first->fresh()), 'support'));
        $this->assertSame('فروشگاه اول', $first->fresh()->branding['name']);

        $this->assertSame(MainMenuLayout::defaults(), MainMenuLayout::forTenant($second->fresh()));
        $this->assertArrayNotHasKey('main_menu_layout', $second->fresh()->branding);
        $this->assertSame('فروشگاه دوم', $second->fresh()->branding['name']);
    }

    public function test_reset_restores_defaults_without_removing_other_branding(): void
    {
        $tenant = Tenant::create([
            'slug' => 'menu-reset', 'name' => 'Menu Reset', 'type' => 'seller', 'currency' => 'IRT',
            'branding' => ['welcome_text' => 'سلام'],
        ]);
        MainMenuLayout::save($tenant, MainMenuLayout::withStyle(MainMenuLayout::defaults(), 'buy', 'danger'));

        MainMenuLayout::save($tenant, MainMenuLayout::defaults());

        $tenant->refresh();
        $this->assertSame(MainMenuLayout::defaults(), MainMenuLayout::forTenant($tenant));
        $this->assertSame('سلام', $tenant->branding['welcome_text']);
    }

    public function test_hidden_miniapp_cannot_be_opened_from_an_old_button(): void
    {
        $tenant = Tenant::create([
            'slug' => 'hidden-miniapp', 'name' => 'Hidden Miniapp', 'type' => 'seller', 'currency' => 'IRT',
            'branding' => [],
        ]);

        $this->get('/app/'.$tenant->slug)->assertOk();

        MiniApp::setClosed($tenant, true);

        $this->get('/app/'.$tenant->slug)->assertNotFound();
    }

    /** The menu button ships off, yet the mini-app is open: the chat's menu button is how customers reach it. */
    public function test_the_miniapp_is_open_while_its_menu_button_ships_off(): void
    {
        $tenant = Tenant::create(['slug' => 'ship-off', 'name' => 'Ship Off', 'type' => 'seller', 'currency' => 'IRT', 'branding' => []]);

        $this->assertFalse(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant), 'miniapp'));
        $this->assertTrue(MiniApp::offered($tenant));

        // Saving the layout (any edit) does not close the app: the default-off button is not a choice.
        MainMenuLayout::save($tenant, MainMenuLayout::forTenant($tenant));
        $this->assertTrue(MiniApp::offered($tenant->fresh()));
    }

    /** A shop that had hidden the OLD button to close the app stays closed, even after its layout is re-saved. */
    public function test_a_legacy_hidden_miniapp_button_keeps_the_app_closed(): void
    {
        $tenant = Tenant::create([
            'slug' => 'legacy-off', 'name' => 'Legacy Off', 'type' => 'seller', 'currency' => 'IRT',
            'branding' => ['main_menu_layout' => ['rows' => [['buy'], ['miniapp']], 'styles' => [], 'hidden' => ['miniapp']]],
        ]);
        $this->assertFalse(MiniApp::offered($tenant));

        MainMenuLayout::save($tenant, MainMenuLayout::move(MainMenuLayout::forTenant($tenant), 'buy', 'next'));
        $this->assertFalse(MiniApp::offered($tenant->fresh()), 'the old meaning is written down before the layout is stamped');
    }
}
