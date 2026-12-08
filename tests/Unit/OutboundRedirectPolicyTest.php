<?php

namespace Tests\Unit;

use App\Panels\AbstractPanelAdapter;
use App\Support\PanelUrlValidator;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use RuntimeException;
use Tests\TestCase;

class OutboundRedirectPolicyTest extends TestCase
{
    protected function tearDown(): void
    {
        PanelUrlValidator::resolveUsing(null);
        parent::tearDown();
    }

    public function test_a_panel_redirect_into_a_private_host_is_refused_when_private_hosts_are_blocked(): void
    {
        config(['services.panels.block_private_hosts' => true]);
        PanelUrlValidator::resolveUsing(fn (string $h): array => ['93.184.216.34']);
        $hook = AbstractPanelAdapter::redirectPolicy()['on_redirect'];

        $this->expectException(RuntimeException::class);
        $hook(new Request('GET', 'https://panel.example.com/'), new Response(302), new Uri('http://169.254.169.254/latest/meta-data/'));
    }

    public function test_a_redirect_to_a_public_host_still_works(): void
    {
        config(['services.panels.block_private_hosts' => true]);
        PanelUrlValidator::resolveUsing(fn (string $h): array => ['93.184.216.34']);
        $hook = AbstractPanelAdapter::redirectPolicy()['on_redirect'];

        $hook(new Request('GET', 'http://panel.example.com/'), new Response(301), new Uri('https://panel.example.com/login'));
        $this->assertTrue(true);
    }
}
