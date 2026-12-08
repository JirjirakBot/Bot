<?php

namespace App\Services\Provisioning;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Creates THE shop of this install.
 *
 * One install = one root shop (a tenant with no parent) plus its resellers' own sub-bots, which are
 * child tenants and are made by the reseller flow, never here. This is the only place a root shop is
 * born, and it refuses to make a second one — a second root shop would share the database, the
 * webhook host and the web panel with an unrelated shop, which this edition does not host.
 *
 * The model itself is deliberately NOT guarded: reseller sub-bots, tests and the restore tooling
 * write tenant rows directly. The one-shop rule lives at the creation paths.
 */
class ShopBootstrap
{
    /**
     * @param  array{name: string, bot_token: string, admin_ids: list<int>, slug?: string|null, locale?: string, currency?: string}  $data
     *
     * @throws RuntimeException when a root shop already exists
     */
    public function create(array $data): Tenant
    {
        return DB::transaction(function () use ($data): Tenant {
            if ($existing = Tenant::root()) {
                throw new RuntimeException(self::alreadyExistsMessage($existing));
            }

            $name = trim($data['name']);
            $slug = Str::slug((string) ($data['slug'] ?? '')) ?: (Str::slug($name) ?: 'shop');

            return Tenant::forceCreate([
                'type' => 'seller',
                'slug' => $slug,
                'name' => $name,
                'bot_token' => trim($data['bot_token']),
                'webhook_secret' => Str::random(40),
                'status' => 'active',
                'locale' => $data['locale'] ?? 'fa',
                'currency' => $data['currency'] ?? 'IRT',
                'branding' => ['admin_ids' => array_values(array_unique(array_map('intval', $data['admin_ids'])))],
            ]);
        });
    }

    /** What to tell somebody who tries to make a second root shop — and what to do instead. */
    public static function alreadyExistsMessage(Tenant $existing): string
    {
        return "This install already has its shop: «{$existing->name}» (slug {$existing->slug}). "
            .'The free edition runs exactly one shop (plus its resellers\' own bots), so a second one cannot be created. '
            .'To change the shop\'s bot token, name or admins, open the web panel → «تنظیمات فروشگاه» '
            .'(or run `php artisan bot:tenant-admin '.$existing->slug.'` for the bot admins). '
            .'To run a different shop, install a separate copy with its own database.';
    }
}
