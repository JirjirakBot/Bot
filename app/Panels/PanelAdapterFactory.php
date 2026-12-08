<?php

namespace App\Panels;

use App\Models\Panel;
use App\Panels\Alireza\AlirezaAdapter;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Hiddify\HiddifyAdapter;
use App\Panels\Ibsng\IbsngAdapter;
use App\Panels\Marzban\MarzbanAdapter;
use App\Panels\Marzneshin\MarzneshinAdapter;
use App\Panels\MikroTik\MikroTikAdapter;
use App\Panels\Nexora\NexoraAdapter;
use App\Panels\Ovira\OviraAdapter;
use App\Panels\PasarGuard\PasarGuardAdapter;
use App\Panels\Rebecca\RebeccaAdapter;
use App\Panels\Remnawave\RemnawaveAdapter;
use App\Panels\Sui\SuiAdapter;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use App\Panels\VpnUi\VpnUiAdapter;
use App\Panels\WgDashboard\WgDashboardAdapter;
use App\Panels\WgMate\WgMateAdapter;
use App\Panels\WgPanel\WgPanelAdapter;
use InvalidArgumentException;

class PanelAdapterFactory
{
    public function make(Panel $panel): PanelAdapter
    {
        return match ($panel->type) {
            '3x-ui' => new ThreeXuiAdapter($panel),
            'alireza' => new AlirezaAdapter($panel),
            'pasarguard' => new PasarGuardAdapter($panel),
            'marzban' => new MarzbanAdapter($panel),
            'marzneshin' => new MarzneshinAdapter($panel),
            's-ui' => new SuiAdapter($panel),
            'rebecca' => new RebeccaAdapter($panel),
            'hiddify' => new HiddifyAdapter($panel),
            'vpn-ui' => new VpnUiAdapter($panel),
            'wgdashboard' => new WgDashboardAdapter($panel),
            'wgpanel' => new WgPanelAdapter($panel),
            'nexora' => new NexoraAdapter($panel),
            'remnawave' => new RemnawaveAdapter($panel),
            'mikrotik' => new MikroTikAdapter($panel),
            'ibsng' => new IbsngAdapter($panel),
            'wgmate' => new WgMateAdapter($panel),
            'ovira' => new OviraAdapter($panel),
            default => throw new InvalidArgumentException("Unsupported panel type [{$panel->type}]"),
        };
    }
}
