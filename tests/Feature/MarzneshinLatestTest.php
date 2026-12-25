<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Marzneshin, where its own source (app/routes/user.py, app/models/user.py) and the adapter disagreed. */
class MarzneshinLatestTest extends TestCase
{
    use RefreshDatabase;

    private function adapter(): PanelAdapter
    {
        $tenant = Tenant::create(['slug' => 'mz', 'name' => 'M', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);

        return app(PanelAdapterFactory::class)->make(Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzneshin', 'name' => 'P', 'base_url' => 'http://mz.test',
            'username' => 'a', 'password' => 'b', 'status' => 'active', 'audience' => 'all',
        ]));
    }

    private const USER = ['username' => 'u1', 'enabled' => true, 'is_active' => true, 'activated' => true, 'expire_strategy' => 'never', 'service_ids' => [1]];

    public function test_enabling_a_user_that_is_on_is_not_a_failure(): void
    {
        Http::fake([
            '*token*' => Http::response(['access_token' => 't']),
            '*/enable' => Http::response(['detail' => 'User is already enabled'], 409),
            '*' => Http::response(self::USER),
        ]);

        $this->assertSame('active', $this->adapter()->setEnabled('u1', true)->status);
    }

    /** The column has no zone: «20:30+03:30» was stored as 20:30 UTC, three and a half hours late. */
    public function test_a_date_is_sent_in_utc(): void
    {
        Http::fake(['*token*' => Http::response(['access_token' => 't']), '*' => Http::response(self::USER)]);

        $this->adapter()->extend('u1', CarbonImmutable::parse('2027-03-01 20:30:00', 'Asia/Tehran'));

        $sent = collect(Http::recorded())->first(fn ($c) => $c[0]->method() === 'PUT')[0]->data();
        $this->assertStringStartsWith('2027-03-01T17:00:00', $sent['expire_date']);
    }
}
