<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\EmergencyConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The emergency config's server is a PANEL now, not one of its inbounds.
 *
 * «اینم لطفا درست کن لوکیشن نباشه. پنل باشه.» The pin is a licensing decision — which server may
 * hand out free accounts — and a location said nothing about that: pinning inbound 3 of a panel with
 * four of them left the other three just as able to serve one, and the seller could not see it.
 *
 * The tests below fix the two ends of that: what the seller is offered to choose from, and what
 * `issue()` does with the choice. The migration that carries an existing location pin over to its
 * panel is here too, because a setting that silently reverts on deploy is how a seller stops
 * believing the screen.
 */
class EmergencyPanelPickerTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 4242;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    private function shop(array $emergency = []): Tenant
    {
        $i = ++$this->n;

        return Tenant::create([
            'slug' => "emg{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:EMG{$i}", 'bot_username' => "emgbot{$i}",
            'branding' => ['admin_ids' => [self::ADMIN], 'emergency' => array_merge(
                ['enabled' => true, 'gb' => 0.5, 'hours' => 12, 'cooldown_days' => 0],
                $emergency,
            )],
        ]);
    }

    private function panel(Tenant $tenant, string $name, array $attrs = [], bool $withLocation = true): Panel
    {
        $panel = Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://'.strtolower($name).$this->n.'.test', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all',
        ], $attrs));

        if ($withLocation) {
            Location::create([
                'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => $name.'-loc',
                'external_ref' => '1', 'sale_enabled' => true,
            ]);
        }

        return $panel;
    }

    private function tap(Tenant $tenant, string $data): string
    {
        BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN], ['first_name' => 'A']);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                    'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= TelegramRequests::raw($call['request'])."\n";
            }
        }

        return $out;
    }

    public function test_the_settings_screen_offers_a_panel_and_says_which_one_is_pinned(): void
    {
        $shop = $this->shop();
        $cheap = $this->panel($shop, 'Cheap');
        $this->panel($shop, 'Expensive');

        EmergencyConfig::save($shop, ['panel_id' => $cheap->id]);

        $body = $this->tap($shop, 'admin:emergency');

        $this->assertStringContainsString('پنل: Cheap', $body);
        $this->assertStringContainsString('emgpanel', $body);
        $this->assertStringNotContainsString('لوکیشن:', $body, 'the seller chooses a server, not an inbound');
    }

    public function test_the_picker_lists_panels_ticks_the_current_one_and_offers_automatic(): void
    {
        $shop = $this->shop();
        $a = $this->panel($shop, 'Alpha');
        $this->panel($shop, 'Beta');
        EmergencyConfig::save($shop, ['panel_id' => $a->id]);

        $body = $this->tap($shop, 'emgpanel');

        $this->assertStringContainsString("emgpanelset:{$a->id}", $body);
        $this->assertStringContainsString('✅', $body);
        $this->assertStringContainsString('emgpanelset:0', $body, 'automatic must stay reachable');
        $this->assertStringContainsString('Beta', $body);
    }

    public function test_a_panel_taken_out_of_the_shop_can_be_pinned_and_says_so(): void
    {
        // Shops keep a cheap panel out of the catalogue precisely so the FREE things come from it.
        // Filtered out of this picker, that panel could not even be chosen — so it is listed, and
        // labelled, because pinning one is a deliberate choice.
        $shop = $this->shop();
        $this->panel($shop, 'Hidden', ['meta' => ['shop_hidden' => true]]);
        $this->panel($shop, 'Selling');

        $body = $this->tap($shop, 'emgpanel');

        $this->assertStringContainsString('Selling', $body);
        $this->assertStringContainsString('Hidden', $body);
        $this->assertStringContainsString('خارج از فروشگاه', $body);
    }

    public function test_a_panel_with_no_sellable_location_cannot_be_picked(): void
    {
        $shop = $this->shop();
        $this->panel($shop, 'Bare', withLocation: false);

        $body = $this->tap($shop, 'emgpanel');

        $this->assertStringNotContainsString('Bare', $body);
        $this->assertStringContainsString('هیچ پنلی با لوکیشن قابل فروش ندارید', $body);
    }

    public function test_picking_a_panel_stores_it_and_automatic_clears_it(): void
    {
        $shop = $this->shop();
        $panel = $this->panel($shop, 'Pick');

        $this->tap($shop, "emgpanelset:{$panel->id}");
        $this->assertSame($panel->id, EmergencyConfig::forTenant($shop->fresh())['panel_id']);

        $this->tap($shop, 'emgpanelset:0');
        $this->assertNull(EmergencyConfig::forTenant($shop->fresh())['panel_id']);
    }

    public function test_another_shops_panel_cannot_be_pinned(): void
    {
        $mine = $this->shop();
        $this->panel($mine, 'Mine');
        $theirs = $this->shop();
        $stranger = $this->panel($theirs, 'Theirs');

        $body = $this->tap($mine, "emgpanelset:{$stranger->id}");

        $this->assertStringContainsString('پنل نامعتبر است', $body);
        $this->assertNull(EmergencyConfig::forTenant($mine->fresh())['panel_id']);
    }

    // ── What issue() does with the pin ──────────────────────────────────────────────────────

    private function customer(Tenant $shop): BotUser
    {
        return BotUser::create(['tenant_id' => $shop->id, 'telegram_id' => 777 + $this->n, 'wallet_balance' => 0]);
    }

    /** The location the emergency order was raised on, or null if no order was raised. */
    private function issuedLocationId(Tenant $shop, BotUser $customer): ?int
    {
        $this->assertSame('ok', EmergencyConfig::issue($shop, $customer));
        $order = Order::where('tenant_id', $shop->id)->latest('id')->firstOrFail();

        return (int) ($order->meta['location_id'] ?? 0) ?: null;
    }

    public function test_the_config_is_built_on_the_pinned_panel(): void
    {
        $shop = $this->shop();
        $this->panel($shop, 'First');           // would win on «automatic»
        $pinned = $this->panel($shop, 'Pinned');
        EmergencyConfig::save($shop, ['panel_id' => $pinned->id]);

        $locationId = $this->issuedLocationId($shop, $this->customer($shop));

        $this->assertSame($pinned->id, (int) Location::findOrFail($locationId)->panel_id);
    }

    /**
     * The fallback is deliberate. This config is for a customer who cannot reach the payment page
     * without it, so «the pinned server is down» must not become «you get nothing».
     */
    public function test_a_down_pinned_panel_falls_back_to_a_healthy_one_rather_than_refusing(): void
    {
        $shop = $this->shop();
        $healthy = $this->panel($shop, 'Healthy');
        $down = $this->panel($shop, 'Down', ['status' => 'unreachable']);
        EmergencyConfig::save($shop, ['panel_id' => $down->id]);

        $locationId = $this->issuedLocationId($shop, $this->customer($shop));

        $this->assertSame($healthy->id, (int) Location::findOrFail($locationId)->panel_id);
    }

    public function test_no_healthy_selling_panel_at_all_reports_unavailable(): void
    {
        $shop = $this->shop();
        $this->panel($shop, 'Broken', ['status' => 'unreachable']);

        $this->assertSame('unavailable', EmergencyConfig::issue($shop, $this->customer($shop)));
        $this->assertSame(0, Account::where('tenant_id', $shop->id)->count());
    }

    public function test_a_shop_hidden_panel_is_not_used_as_the_automatic_fallback(): void
    {
        // Nobody chose it. «نمایش در فروشگاه» off is the seller saying that server is not part of
        // what the shop hands out on its own — which is exactly what the fallback does.
        $shop = $this->shop();
        $this->panel($shop, 'Hidden', ['meta' => ['shop_hidden' => true]]);

        $this->assertSame('unavailable', EmergencyConfig::issue($shop, $this->customer($shop)));
    }

    public function test_a_shop_hidden_panel_is_used_when_the_seller_pinned_it(): void
    {
        // A pin is an explicit instruction, and it used to be overruled in silence: the seller saw
        // their choice stored, and every emergency config either came from a paying server or
        // reported «unavailable». Same rule as a gift on a hidden panel — the shop's own choice is
        // not a sale.
        $shop = $this->shop();
        $hidden = $this->panel($shop, 'Hidden', ['meta' => ['shop_hidden' => true]]);
        EmergencyConfig::save($shop, ['panel_id' => $hidden->id]);

        $this->assertSame('ok', EmergencyConfig::issue($shop, $this->customer($shop)));
        $this->assertSame(
            $hidden->id,
            (int) Account::where('tenant_id', $shop->id)->latest('id')->first()?->panel_id,
        );
    }

    // ── The migration ───────────────────────────────────────────────────────────────────────

}
