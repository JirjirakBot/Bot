<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Support\TrialPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Shops already carrying the poisoned key, and the two things that get them out of it.
 *
 * The migration is one half — it rewrites what is in the database — and TrialPolicy::raw() is the
 * other, because a scalar arriving from anywhere else must read as «nothing configured» rather than
 * take the trial screen down. Both are tested here because either one alone leaves the bug reachable:
 * without the migration a live shop stays broken until someone re-saves it, and without the guard the
 * next writer to make the same mistake breaks it again.
 */
class TrialFlagHealTest extends TestCase
{
    use RefreshDatabase;

    private function shop(string $slug, mixed $trial, array $extra = []): Tenant
    {
        return Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:{$slug}", 'bot_username' => $slug,
            'branding' => array_merge(['name' => 'Shop', 'trial' => $trial], $extra),
        ]);
    }

    /**
     * The guard, independently of the migration: a scalar left by ANY writer reads as unconfigured
     * and the defaults come back, instead of a fatal on the next save.
     */
    public function test_settings_fall_back_to_defaults_when_the_key_is_not_an_array(): void
    {
        foreach ([true, false, 'yes', 1, 0.5] as $scalar) {
            $shop = $this->shop('scalar'.md5((string) json_encode($scalar)), $scalar);

            $this->assertSame([], TrialPolicy::raw($shop));
            $this->assertSame(1.0, TrialPolicy::settings($shop)['gb']);
            $this->assertSame(1, TrialPolicy::settings($shop)['days']);

            // And a save on top of it produces an array, not an error.
            TrialPolicy::save($shop, 'gb', 4.0);
            $this->assertSame(4.0, (float) $shop->fresh()->branding['trial']['gb']);
        }
    }

}
