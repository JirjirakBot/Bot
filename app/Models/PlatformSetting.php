<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Install-wide key→value settings (see the migration for why .env cannot serve this purpose).
 *
 * The whole table is held in one cache key and busted on write, so a per-request query for a value
 * that rarely changes is avoided. The cache store is shared (Redis) in every environment that has more than one container,
 * so a rotation in the web container is seen by Horizon and the scheduler too.
 */
class PlatformSetting extends Model
{
    protected $guarded = [];

    private const CACHE_KEY = 'platform_settings';

    /** @return array<string,string|null> */
    private static function all_(): array
    {
        return Cache::rememberForever(
            self::CACHE_KEY,
            fn () => self::query()->pluck('value', 'key')->all(),
        );
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return self::all_()[$key] ?? $default;
    }

    public static function put(string $key, ?string $value): void
    {
        self::updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget(self::CACHE_KEY);
    }

    public static function forget(string $key): void
    {
        self::query()->where('key', $key)->delete();
        Cache::forget(self::CACHE_KEY);
    }
}
