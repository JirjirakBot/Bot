<?php

namespace Tests\Feature;

use App\Bot\TenantResolver;
use App\Models\Tenant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `php artisan db:seed` (`make seed`) is how a contributor gets a demo shop. DatabaseSeeder runs with
 * model events OFF, and a tenant's webhook is found by a hash the `saving` hook derives from its
 * (encrypted) secret — so the seeded shop must carry that hash itself, or its webhook URL is a 404.
 */
class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_seeded_demo_shop_answers_on_its_webhook_url(): void
    {
        $this->seed(DatabaseSeeder::class);

        $demo = Tenant::where('slug', 'demo')->first();
        $this->assertNotNull($demo);
        $this->assertSame($demo->id, app(TenantResolver::class)->byWebhookSecret('demo-secret-123')?->id);
    }

    public function test_the_seeder_refuses_once_the_install_has_its_shop(): void
    {
        Tenant::forceCreate(['type' => 'seller', 'slug' => 'real', 'name' => 'Real', 'status' => 'active', 'currency' => 'IRT']);

        $this->seed(DatabaseSeeder::class);

        $this->assertNull(Tenant::where('slug', 'demo')->first());
    }
}
