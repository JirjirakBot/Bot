<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * Every mini-app endpoint the router knows, hit three ways: unsigned, as a customer, as the shop's admin.
 *
 * The routes are discovered from the router, so an endpoint added (or left behind by a removed
 * feature) is covered the day it exists. What is asserted is the contract every one of them shares:
 * no signature → 401 (403 on the admin-only editors), never a 500 and never data; a customer on a staff endpoint → 403; and nobody,
 * given an empty body, gets a server error.
 */
class MiniAppRouteSweepTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:SWEEP';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response('{}', 200)]);
        // The sweep makes hundreds of calls from one address; the budgets are not what is being swept.
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->tenant = Tenant::create([
            'slug' => 'sweep', 'name' => 'Sweep', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'sweepbot', 'branding' => ['admin_ids' => [999]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242, 'first_name' => 'C']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 999, 'first_name' => 'A']);
    }

    private function initData(int $telegramId): string
    {
        $params = ['auth_date' => (string) time(), 'query_id' => 'AAts', 'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'])];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', self::TOKEN, 'WebAppData', true));

        return http_build_query($params);
    }

    /** @return list<string> the `{slug}` api paths, with the slug filled in */
    private function apiPaths(): array
    {
        $paths = [];
        foreach (Route::getRoutes() as $route) {
            if (in_array('POST', $route->methods(), true) && str_starts_with($route->uri(), 'app/{slug}/api/')) {
                $paths[] = '/'.str_replace('{slug}', $this->tenant->slug, $route->uri());
            }
        }

        $this->assertGreaterThan(60, count($paths), 'the sweep found the mini-app api');

        return $paths;
    }

    public function test_no_endpoint_answers_an_unsigned_request(): void
    {
        foreach ($this->apiPaths() as $path) {
            $status = $this->postJson($path, [])->status();
            $this->assertContains($status, [401, 403], "{$path} answered {$status} without initData");

            $status = $this->postJson($path, ['initData' => 'hash=bad&user=%7B%22id%22%3A4242%7D&auth_date=1'])->status();
            $this->assertContains($status, [401, 403], "{$path} answered {$status} to a forged initData");
        }
    }

    public function test_no_endpoint_throws_for_a_customer_or_the_admin(): void
    {
        foreach ([4242, 999] as $who) {
            foreach ($this->apiPaths() as $path) {
                $status = $this->postJson($path, ['initData' => $this->initData($who)])->status();
                $this->assertLessThan(500, $status, "{$path} answered {$status} to {$who} with an empty body");
            }
        }
    }

    public function test_staff_endpoints_refuse_a_customer(): void
    {
        $seen = 0;
        foreach ($this->apiPaths() as $path) {
            if (! str_contains($path, '/api/staff')) {
                continue;
            }
            $seen++;
            $status = $this->postJson($path, ['initData' => $this->initData(4242)])->status();
            $this->assertSame(403, $status, "{$path} answered a customer with {$status}");
        }
        $this->assertGreaterThan(10, $seen);
    }

    public function test_a_removed_or_unknown_flow_is_a_clean_404(): void
    {
        $data = ['initData' => $this->initData(4242)];
        foreach (['cryptoBuy', 'virtualBuy', 'storeOrders', 'aiChat', 'smsReceive', 'ledger', 'affiliate'] as $gone) {
            $this->postJson("/app/{$this->tenant->slug}/api/{$gone}", $data)->assertStatus(404);
        }
        $this->get('/app/no-such-shop')->assertStatus(404);
        $this->postJson('/app/no-such-shop/api/me', $data)->assertStatus(401);
    }

    public function test_the_shell_page_opens_and_an_unknown_shop_is_404(): void
    {
        $this->get("/app/{$this->tenant->slug}")->assertOk();
        $this->get('/app/'.$this->tenant->slug.'/bg')->assertStatus(404);
    }
}
