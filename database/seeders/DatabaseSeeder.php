<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // A demo seed is a development convenience: it writes a second root shop with a published
        // webhook secret and a console login whose password is «password». This edition runs exactly
        // one shop (bot:create-shop), so it never seeds over a real install.
        if (app()->isProduction() || Tenant::root()) {
            $this->command?->warn('Refusing to seed the demo shop: this install is in production or already has its shop. Use bot:create-shop and bot:create-admin instead.');

            return;
        }

        // Filament super-admin.
        User::updateOrCreate(
            ['email' => 'admin@example.com'],
            ['name' => 'Admin', 'password' => 'password'],
        );

        $this->call(DemoSeeder::class);
    }
}
