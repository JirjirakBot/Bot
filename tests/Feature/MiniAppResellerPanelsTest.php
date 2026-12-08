<?php

namespace Tests\Feature;

use App\Bot\Screens\TrialScreenCustomer;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Panel;
use App\Support\PanelDisplay;
use App\Support\ResellerCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ResellerBotFixture;
use Tests\TestCase;

/**
 * The mini app's «ترتیب و رنگ سرورها» — a reseller's own order and colour for the servers their customers
 * pick from, written through the app and honoured in the bot's buy menu, the free-test list and the app's
 * own catalogue.
 */
class MiniAppResellerPanelsTest extends TestCase
{
    use RefreshDatabase;
    use ResellerBotFixture;

    private Panel $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildResellerWorld();
        $this->shop->update(['branding' => array_merge($this->shop->branding, ['trial' => ['gb' => 1, 'days' => 1, 'hours' => 0]])]);

        $this->panel->update(['name' => 'Alpha-DE', 'meta' => ['display_color' => 'danger']]);
        $this->second = Panel::create(['tenant_id' => $this->shop->id, 'type' => '3x-ui', 'name' => 'Beta-NL', 'base_url' => 'http://nl.test', 'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all']);
        $nl = Location::create(['tenant_id' => $this->shop->id, 'panel_id' => $this->second->id, 'name' => 'NL-1', 'external_ref' => '9', 'protocol' => 'vless', 'sale_enabled' => true]);
        $this->plan->locations()->syncWithoutDetaching([$nl->id => ['price_delta' => 0]]);
    }

    private function initData(string $token, int $telegramId): string
    {
        $fields = ['auth_date' => (string) time(), 'query_id' => 'AAA', 'user' => json_encode(['id' => $telegramId, 'first_name' => 'X'], JSON_UNESCAPED_UNICODE)];
        ksort($fields);
        $check = [];
        foreach ($fields as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $fields['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', $token, 'WebAppData', true));

        return http_build_query($fields);
    }

    /** @param array<string,mixed> $body */
    private function sub(string $path, int $as, array $body = [])
    {
        return $this->postJson("/app/rfx-sub/api/{$path}", array_merge(['initData' => $this->initData('2:RFXS', $as)], $body));
    }

    private function names(string $out): array
    {
        preg_match_all('/(Alpha-DE|Beta-NL)/u', $out, $m);

        return array_values(array_unique($m[1]));
    }

    public function test_only_a_reseller_bots_admin_is_offered_and_allowed_the_editor(): void
    {
        $this->sub('me', self::RESELLER)->assertOk()->assertJson(['canEditPanels' => true]);
        $this->sub('me', self::CUSTOMER)->assertOk()->assertJson(['canEditPanels' => false]);

        $this->sub('menuPanels', self::CUSTOMER)->assertForbidden();
        $this->sub('menuPanelsSave', self::CUSTOMER, ['order' => [$this->second->id]])->assertForbidden();
        $this->assertSame([], (array) ($this->sub->fresh()->branding['reseller_catalog'] ?? []));

        // The shop's own bot has no such editor: order and colour there are the owner's, per server.
        $this->postJson('/app/rfx/api/menuPanels', ['initData' => $this->initData('1:RFX', self::OWNER)])->assertForbidden();
        $this->postJson('/app/rfx/api/menuPanelsSave', ['initData' => $this->initData('1:RFX', self::OWNER), 'order' => [$this->second->id]])->assertForbidden();
    }

    public function test_the_editor_lists_the_servers_with_their_colour_and_saves_order_and_colour(): void
    {
        $list = $this->sub('menuPanels', self::RESELLER)->assertOk()->json();
        $this->assertSame(['Alpha-DE', 'Beta-NL'], array_column($list['panels'], 'name'));
        $this->assertSame(['default', 'default'], array_column($list['panels'], 'style'));

        $saved = $this->sub('menuPanelsSave', self::RESELLER, [
            'order' => [$this->second->id, $this->panel->id],
            'styles' => [$this->second->id => 'success', $this->panel->id => 'none'],
        ])->assertOk()->json();

        $this->assertSame(['Beta-NL', 'Alpha-DE'], array_column($saved['panels'], 'name'));
        $this->assertSame(['success', 'none'], array_column($saved['panels'], 'style'));
    }

    public function test_the_order_and_colour_show_in_the_bots_buy_menu_and_only_in_this_bot(): void
    {
        $this->assertSame(['Alpha-DE', 'Beta-NL'], $this->names($this->tap($this->sub, 'menu:buy', self::CUSTOMER)));

        $this->sub('menuPanelsSave', self::RESELLER, ['order' => [$this->second->id, $this->panel->id], 'styles' => [$this->second->id => 'success']])->assertOk();

        $out = $this->tap($this->sub->fresh(), 'menu:buy', self::CUSTOMER);
        $this->assertSame(['Beta-NL', 'Alpha-DE'], $this->names($out));
        $this->assertMatchesRegularExpression('/Beta-NL[^}]*"style":"success"/u', $out, 'the reseller colour is on the button');

        $shop = $this->tap($this->shop, 'menu:buy', self::OWNER);
        $this->assertSame(['Alpha-DE', 'Beta-NL'], $this->names($shop), 'the shop keeps its order');
        $this->assertSame('danger', PanelDisplay::style($this->panel->fresh()), "and the server's own colour");
    }

    public function test_none_overrides_the_shops_colour_and_default_gives_it_back(): void
    {
        $panel = $this->panel->fresh();
        $this->assertSame('danger', PanelDisplay::style($panel, $this->sub->fresh()), 'nothing chosen: the shop colour');

        $this->sub('menuPanelsSave', self::RESELLER, ['order' => [], 'styles' => [$this->panel->id => 'none']])->assertOk();
        $this->assertNull(PanelDisplay::style($panel, $this->sub->fresh()), 'chosen: no colour at all');

        $this->sub('menuPanelsSave', self::RESELLER, ['order' => [], 'styles' => [$this->panel->id => 'primary']])->assertOk();
        $this->assertSame('primary', PanelDisplay::style($panel, $this->sub->fresh()));

        $this->sub('menuPanelsSave', self::RESELLER, ['order' => [], 'styles' => [$this->panel->id => 'default']])->assertOk();
        $this->assertSame('danger', PanelDisplay::style($panel, $this->sub->fresh()), 'back to the shop colour');
    }

    public function test_garbage_in_the_body_is_dropped_not_stored(): void
    {
        $this->sub('menuPanelsSave', self::RESELLER, [
            'order' => [999999, 'x', $this->second->id, $this->second->id],
            'styles' => [999999 => 'danger', $this->panel->id => 'rainbow', 'abc' => 'primary'],
        ])->assertOk();

        $catalog = $this->sub->fresh()->branding['reseller_catalog'];
        $this->assertSame([$this->second->id], $catalog['panel_order']);
        $this->assertArrayNotHasKey($this->panel->id, (array) ($catalog['panel_style'] ?? []));
        $this->assertArrayNotHasKey(999999, (array) ($catalog['panel_style'] ?? []));
    }

    public function test_the_order_reaches_the_free_test_list_and_the_apps_catalogue(): void
    {
        $this->sub('menuPanelsSave', self::RESELLER, ['order' => [$this->second->id, $this->panel->id]])->assertOk();
        $sub = $this->sub->fresh();
        $customer = BotUser::where('tenant_id', $sub->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();

        $trial = app(TrialScreenCustomer::class)->menuState($sub, $customer)['panels']->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame([$this->second->id, $this->panel->id], $trial);

        $catalog = $this->sub('catalog', self::CUSTOMER)->assertOk()->json('panels');
        $this->assertSame([$this->second->id, $this->panel->id], array_column($catalog, 'id'));
    }

    public function test_the_editor_cannot_add_a_server_the_shop_does_not_sell_to_this_bot(): void
    {
        $hidden = Panel::create(['tenant_id' => $this->shop->id, 'type' => '3x-ui', 'name' => 'Hidden', 'base_url' => 'http://h.test', 'username' => 'u', 'password' => 'p', 'status' => 'inactive', 'audience' => 'all']);

        $list = $this->sub('menuPanels', self::RESELLER)->assertOk()->json('panels');
        $this->assertNotContains($hidden->id, array_column($list, 'id'));

        $this->sub('menuPanelsSave', self::RESELLER, ['order' => [$hidden->id, $this->panel->id], 'styles' => [$hidden->id => 'danger']])->assertOk();
        $this->assertSame([$this->panel->id], $this->sub->fresh()->branding['reseller_catalog']['panel_order']);
        $this->assertNull(ResellerCatalog::panelStyle($this->sub->fresh(), (int) $hidden->id));
    }
}
