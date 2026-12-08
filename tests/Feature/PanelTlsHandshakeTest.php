<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\AbstractPanelAdapter;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Every request to a panel offers the classic TLS key-exchange groups only.
 *
 * OpenSSL 3.5 sends a post-quantum key share by default; its two-segment ClientHello was dropped by
 * something on the path to a production panel about one handshake in four (cURL error 28, 0
 * bytes received) — see AbstractPanelAdapter::TLS_CURVES.
 */
class PanelTlsHandshakeTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_panel_type_offers_only_the_classic_groups_and_keeps_its_tls_check(): void
    {
        $this->assertTrue(defined('CURLOPT_SSL_EC_CURVES'), 'the PHP curl build can set the groups');
        $tenant = Tenant::create(['slug' => 'tls', 'name' => 'T', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT', 'bot_token' => '1:TLS', 'bot_username' => 'tlsbot']);

        foreach (['3x-ui', 'alireza', 'marzban', 'marzneshin', 's-ui', 'rebecca', 'hiddify', 'pasarguard', 'vpn-ui'] as $type) {
            $panel = Panel::create([
                'tenant_id' => $tenant->id, 'type' => $type, 'name' => $type, 'base_url' => 'https://panel.test:8000',
                'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all', 'meta' => ['verify_tls' => false],
            ]);
            $adapter = app(PanelAdapterFactory::class)->make($panel);
            $this->assertInstanceOf(AbstractPanelAdapter::class, $adapter, $type);

            /** @var PendingRequest $client */
            $client = (new ReflectionMethod($adapter, 'client'))->invoke($adapter);
            $options = $client->getOptions();

            $this->assertSame(AbstractPanelAdapter::TLS_CURVES, $options['curl'][CURLOPT_SSL_EC_CURVES] ?? null, "{$type}: classic groups only");
            $this->assertFalse($options['verify'], "{$type}: the panel's own verify_tls still decides");
        }
    }

    public function test_every_panel_type_goes_through_the_panels_own_proxy(): void
    {
        $tenant = Tenant::create(['slug' => 'prx', 'name' => 'T', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT', 'bot_token' => '1:PRX', 'bot_username' => 'prxbot']);
        $proxy = 'socks5h://u:p@93.184.216.34:1080';

        foreach (['3x-ui', 'alireza', 'marzban', 'marzneshin', 's-ui', 'rebecca', 'hiddify', 'pasarguard', 'vpn-ui', 'wgdashboard', 'wgpanel', 'nexora', 'ovira'] as $type) {
            $panel = Panel::create([
                'tenant_id' => $tenant->id, 'type' => $type, 'name' => $type, 'base_url' => 'https://panel.test:8000',
                'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all', 'meta' => ['proxy' => $proxy],
            ]);
            $adapter = app(PanelAdapterFactory::class)->make($panel);

            /** @var PendingRequest $client */
            $client = (new ReflectionMethod($adapter, 'client'))->invoke($adapter);
            $this->assertSame($proxy, $client->getOptions()['proxy'] ?? null, $type);
        }

        $this->assertArrayNotHasKey('proxy', AbstractPanelAdapter::transportOptions(new Panel(['meta' => []])), 'no proxy, a direct connection');
    }

    public function test_a_later_option_does_not_drop_the_groups(): void
    {
        $panel = new Panel(['type' => 'pasarguard', 'base_url' => 'https://panel.test', 'meta' => []]);
        $pending = (new PendingRequest)->withOptions(AbstractPanelAdapter::transportOptions($panel))->withOptions(['verify' => true]);

        $this->assertSame(AbstractPanelAdapter::TLS_CURVES, $pending->getOptions()['curl'][CURLOPT_SSL_EC_CURVES]);
    }
}
