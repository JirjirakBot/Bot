<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Database\Seeder;

class DemoSeeder extends Seeder
{
    public function run(): void
    {
        // Reachable directly (`db:seed --class=DemoSeeder --force`), not only through DatabaseSeeder's guard.
        if (app()->isProduction()) {
            $this->command?->warn('Refusing to seed demo data in production.');

            return;
        }

        $tenant = Tenant::updateOrCreate(
            ['slug' => 'demo'],
            [
                'type' => 'seller',
                'name' => 'Demo Store',
                'webhook_secret' => 'demo-secret-123',
                // Set by hand: DatabaseSeeder runs with model events off, so the saving hook that
                // normally derives this blind index (the webhook lookup key) never fires here.
                'webhook_secret_hash' => Tenant::webhookLookup('demo-secret-123'),
                'status' => 'active',
                'currency' => 'IRT',
                'locale' => 'fa',
                'branding' => ['name' => 'Demo Store', 'support' => '@demo_support'],
                'switches' => ['bot' => true, 'sales' => true, 'renew' => true, 'trial' => true],
            ],
        );

        $panel = Panel::updateOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'DE-1 (placeholder)'],
            [
                'type' => '3x-ui',
                'base_url' => 'https://panel.example.com:2053',
                'username' => 'admin',
                'password' => 'change-me',
                'status' => 'active',
            ],
        );

        $location = Location::updateOrCreate(
            ['tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => '🇩🇪 Germany'],
            ['flag' => '🇩🇪', 'external_ref' => '1', 'sale_enabled' => true, 'sort_order' => 1],
        );

        foreach ([['1 ماهه', 30, 1], ['3 ماهه', 90, 2]] as [$name, $days, $order]) {
            $category = Category::updateOrCreate(
                ['tenant_id' => $tenant->id, 'name' => $name],
                ['default_duration_days' => $days, 'sort_order' => $order, 'is_visible' => true],
            );

            foreach ([['۳۰ گیگ', 30, 90_000], ['۱۰۰ گیگ', 100, 190_000], ['نامحدود', null, 350_000]] as [$pname, $gb, $price]) {
                $plan = Plan::updateOrCreate(
                    ['tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $pname],
                    [
                        'duration_days' => $days,
                        'data_limit_gb' => $gb,
                        'protocols' => ['vless', 'vmess'],
                        'price_retail' => $price * ($days === 90 ? 2 : 1),
                        'visibility' => 'public',
                        'is_active' => true,
                    ],
                );

                $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);
            }
        }

        $this->command->info('Demo tenant ready (slug=demo, webhook_secret=demo-secret-123).');
    }
}
