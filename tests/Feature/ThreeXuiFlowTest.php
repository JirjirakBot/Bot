<?php

namespace Tests\Feature;

use App\Panels\Data\LocationInfo;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The 3x-ui client `flow` decision for VLESS + Reality/TLS (Vision). Without this, clients on
 * Reality/Vision inbounds were created with an empty flow → degraded/broken configs.
 */
class ThreeXuiFlowTest extends TestCase
{
    private function flow(array $inboundIds, array $byRef): string
    {
        $adapter = (new ReflectionClass(ThreeXuiAdapter::class))->newInstanceWithoutConstructor();

        return (new ReflectionMethod(ThreeXuiAdapter::class, 'visionFlow'))->invoke($adapter, $inboundIds, $byRef);
    }

    private function loc(string $ref, ?string $protocol, ?string $security = null): LocationInfo
    {
        return new LocationInfo(
            ref: $ref,
            name: 'n'.$ref,
            protocol: $protocol,
            security: $security,
            flow: LocationInfo::visionFlow($protocol, $security),
        );
    }

    // ── shared derivation helper ─────────────────────────────────────────

    public function test_vision_flow_helper_matrix(): void
    {
        $this->assertSame('xtls-rprx-vision', LocationInfo::visionFlow('vless', 'reality'));
        $this->assertSame('xtls-rprx-vision', LocationInfo::visionFlow('vless', 'tls'));
        $this->assertNull(LocationInfo::visionFlow('vless', 'none'));
        $this->assertNull(LocationInfo::visionFlow('vmess', 'tls'));
        $this->assertNull(LocationInfo::visionFlow('trojan', 'reality'));
    }

    // ── adapter aggregation over the target inbound set ──────────────────

    public function test_vless_reality_gets_vision_flow(): void
    {
        $this->assertSame('xtls-rprx-vision', $this->flow([1], ['1' => $this->loc('1', 'vless', 'reality')]));
    }

    public function test_plain_vless_gets_no_flow(): void
    {
        $this->assertSame('', $this->flow([1], ['1' => $this->loc('1', 'vless', 'none')]));
    }

    public function test_vless_reality_plus_vmess_sets_flow(): void
    {
        // vmess/trojan/ss tolerate an ignored `flow` field, so they don't block Vision on VLESS.
        $byRef = [
            '1' => $this->loc('1', 'vless', 'reality'),
            '3' => $this->loc('3', 'vmess'),
        ];
        $this->assertSame('xtls-rprx-vision', $this->flow([1, 3], $byRef));
    }

    public function test_plain_vless_in_set_blocks_flow(): void
    {
        // A plain (non-Reality/TLS) VLESS inbound can't take Vision flow → can't satisfy both.
        $byRef = [
            '1' => $this->loc('1', 'vless', 'reality'),
            '2' => $this->loc('2', 'vless', 'none'),
            '3' => $this->loc('3', 'vmess'),
        ];
        $this->assertSame('', $this->flow([1, 2, 3], $byRef));
    }

    public function test_all_vless_reality_or_tls_gets_vision(): void
    {
        $byRef = [
            '1' => $this->loc('1', 'vless', 'reality'),
            '2' => $this->loc('2', 'vless', 'tls'),
        ];
        $this->assertSame('xtls-rprx-vision', $this->flow([1, 2], $byRef));
    }

    public function test_unknown_inbound_ref_gets_no_flow(): void
    {
        $this->assertSame('', $this->flow([99], ['1' => $this->loc('1', 'vless', 'reality')]));
    }
}
