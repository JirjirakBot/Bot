<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** The public API docs page: renders, and documents every live reseller route. */
class ApiDocsPageTest extends TestCase
{
    public function test_page_renders_and_lists_every_documented_path(): void
    {
        $html = $this->get('/docs/api')->assertOk()->getContent();

        foreach ([
            '/me', '/transactions', '/catalog', '/services', '/services/{id}',
            '/services/{id}/renew', '/services/{id}/revoke', '/orders/{id}',
            'Authorization: Bearer', 'X-Signature', '/api/reseller',
        ] as $needle) {
            $this->assertStringContainsString(htmlspecialchars($needle, ENT_QUOTES), $html, $needle);
        }
    }

    /** A route added to the API without a docs entry fails here. */
    public function test_every_live_reseller_route_is_documented(): void
    {
        $html = html_entity_decode($this->get('/docs/api')->getContent(), ENT_QUOTES);

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            foreach (['api/reseller'] as $prefix) {
                if (! str_starts_with($uri, $prefix.'/')) {
                    continue;
                }
                $path = substr($uri, strlen($prefix));
                $verb = collect($route->methods())->first(fn ($m) => ! in_array($m, ['HEAD'], true));
                $this->assertMatchesRegularExpression(
                    '/class="verb '.$verb.'">'.$verb.'<\/span>\s*<code>'.preg_quote($path, '/').'<\/code>/',
                    $html,
                    "$verb $uri is not documented",
                );
            }
        }
    }

    public function test_it_carries_no_secrets(): void
    {
        $html = $this->get('/docs/api')->getContent();

        $this->assertDoesNotMatchRegularExpression('/jk_[A-Za-z0-9]{16,}/', $html);
    }
}
