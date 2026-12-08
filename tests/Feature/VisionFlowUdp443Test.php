<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\LocationInfo;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use App\Support\VisionFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * «✅ روشن + udp443»: the second Vision flow 3x-ui takes. Upstream (MHSanaei/3x-ui v3.11.0): the flow
 * enum is '', 'xtls-rprx-vision', 'xtls-rprx-vision-udp443', and the bulk `flow` directive accepts
 * exactly those plus «none».
 */
class VisionFlowUdp443Test extends TestCase
{
    use RefreshDatabase;

    private Panel $panel;

    private function seedPanel(array $settings): ThreeXuiAdapter
    {
        $tenant = Tenant::create(['slug' => 'udp'.uniqid(), 'name' => 'X', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);
        $this->panel = Panel::create(['tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);
        foreach ($settings as $ref => $vision) {
            Location::create(['tenant_id' => $tenant->id, 'panel_id' => $this->panel->id, 'name' => 'L'.$ref, 'external_ref' => (string) $ref, 'vision' => $vision, 'sale_enabled' => true]);
        }

        return new ThreeXuiAdapter($this->panel);
    }

    private function flow(ThreeXuiAdapter $adapter, array $ids): string
    {
        $byRef = [];
        foreach ($ids as $id) {
            $byRef[(string) $id] = new LocationInfo(ref: (string) $id, name: 'n', protocol: 'vless', security: 'reality', flow: 'xtls-rprx-vision');
        }

        return (new ReflectionMethod(ThreeXuiAdapter::class, 'visionFlow'))->invoke($adapter, $ids, $byRef);
    }

    public function test_the_udp443_choice_is_sent_as_the_udp443_flow(): void
    {
        $this->assertSame('xtls-rprx-vision-udp443', $this->flow($this->seedPanel([1 => VisionFlow::UDP443]), [1]));
    }

    public function test_on_off_and_auto_keep_their_old_meaning(): void
    {
        $this->assertSame('xtls-rprx-vision', $this->flow($this->seedPanel([1 => VisionFlow::ON]), [1]));
        $this->assertSame('', $this->flow($this->seedPanel([1 => VisionFlow::OFF]), [1]));
        $this->assertSame('xtls-rprx-vision', $this->flow($this->seedPanel([1 => null]), [1]));
    }

    public function test_a_set_that_asks_for_both_variants_gets_the_plain_one_and_off_still_wins(): void
    {
        $this->assertSame('xtls-rprx-vision', $this->flow($this->seedPanel([1 => VisionFlow::UDP443, 2 => VisionFlow::ON]), [1, 2]));
        $this->assertSame('xtls-rprx-vision-udp443', $this->flow($this->seedPanel([1 => VisionFlow::UDP443, 2 => null]), [1, 2]));
        $this->assertSame('', $this->flow($this->seedPanel([1 => VisionFlow::UDP443, 2 => VisionFlow::OFF]), [1, 2]));
    }

    public function test_helpers(): void
    {
        $this->assertTrue(VisionFlow::requests(VisionFlow::UDP443));
        $this->assertTrue(VisionFlow::requests(VisionFlow::ON));
        $this->assertFalse(VisionFlow::requests(VisionFlow::OFF));
        $this->assertFalse(VisionFlow::requests(null));
        $this->assertSame(VisionFlow::FLOW_UDP443, VisionFlow::flowFor(VisionFlow::UDP443));
        $this->assertSame(VisionFlow::FLOW, VisionFlow::flowFor(VisionFlow::ON));
        $this->assertLessThanOrEqual(8, strlen(VisionFlow::UDP443), 'fits locations.vision string(8)');
    }
}
