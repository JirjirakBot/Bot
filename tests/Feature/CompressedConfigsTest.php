<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `accounts.configs` is the largest column in the database — 55.4MB of a 96.9MB table on a live
 * server, averaging 13.5KB per service — and it compresses by ~89%. What these assert is that the
 * saving costs nothing anybody can see: every caller still asks for `$account->configs` and still
 * gets its list of links.
 *
 * The fallback matters as much as the compression. A backfill over a live table runs for as long
 * as it runs, so both shapes are readable at once BY DESIGN, and a row the sweep has not reached
 * must keep serving its customer.
 */
class CompressedConfigsTest extends TestCase
{
    use RefreshDatabase;

    private const LINKS = [
        'vless://11111111-2222-3333-4444-555555555555@de1.example.com:443?type=ws&security=tls#DE-1',
        'vless://11111111-2222-3333-4444-555555555555@de2.example.com:443?type=ws&security=tls#DE-2',
    ];

    private function account(array $attrs = []): Account
    {
        $tenant = Tenant::create([
            'slug' => 'shop'.uniqid(), 'name' => 'Shop', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://p.test', 'token' => 'k', 'status' => 'active', 'audience' => 'all',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => random_int(10000, 99999)]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT',
        ]);

        return Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'u'.uniqid(), 'status' => 'active',
            'configs' => self::LINKS,
        ], $attrs));
    }

    public function test_configs_read_back_exactly_as_they_were_written(): void
    {
        $account = $this->account();

        $this->assertSame(self::LINKS, $account->fresh()->configs);
    }

    /** The bytes are actually in the compressed column, and the plain one is left empty. */
    public function test_the_links_are_stored_compressed_and_not_in_the_json_column(): void
    {
        $account = $this->account();

        $row = DB::table('accounts')->where('id', $account->id)->first();

        $this->assertNull($row->configs, 'the plain column would double the cost of the row');
        $this->assertNotEmpty($row->configs_gz);
        $this->assertSame(self::LINKS, json_decode((string) gzdecode($row->configs_gz), true));
    }

    /** The whole point: the stored form is materially smaller than the JSON it replaces. */
    public function test_the_stored_form_is_smaller_than_the_json_it_replaces(): void
    {
        // A realistic service: several links, which is where the repetition — and the saving — is.
        $links = [];
        for ($i = 0; $i < 12; $i++) {
            $links[] = 'vless://11111111-2222-3333-4444-555555555555@node'.$i
                .'.example.com:443?type=ws&security=tls&sni=example.com&path=%2Fws#Node-'.$i;
        }

        $account = $this->account(['configs' => $links]);
        $row = DB::table('accounts')->where('id', $account->id)->first();

        $plain = strlen((string) json_encode($links));
        $packed = strlen((string) $row->configs_gz);

        $this->assertLessThan($plain, $packed, "compressed {$packed}B vs plain {$plain}B");
        $this->assertSame($links, $account->fresh()->configs);
    }

    /**
     * A row written before this release keeps working, untouched.
     *
     * The backfill runs over a live table, so «not yet compressed» is a normal state for as long
     * as it takes — not an edge case.
     */
    public function test_a_row_that_predates_compression_still_serves_its_customer(): void
    {
        $account = $this->account();

        // Put it back the old way: links in the JSON column, nothing compressed.
        DB::table('accounts')->where('id', $account->id)->update([
            'configs' => json_encode(self::LINKS),
            'configs_gz' => null,
        ]);

        $this->assertSame(self::LINKS, $account->fresh()->configs);
    }

    /** A truncated BLOB falls back to the plain copy rather than failing the service screen. */
    public function test_an_unreadable_compressed_value_falls_back_instead_of_throwing(): void
    {
        $account = $this->account();

        DB::table('accounts')->where('id', $account->id)->update([
            'configs' => json_encode(self::LINKS),
            'configs_gz' => 'not gzip at all',
        ]);

        $this->assertSame(self::LINKS, $account->fresh()->configs);
    }

    public function test_clearing_the_configs_clears_both_columns(): void
    {
        $account = $this->account();
        $account->update(['configs' => []]);

        $row = DB::table('accounts')->where('id', $account->id)->first();

        $this->assertNull($row->configs);
        $this->assertNull($row->configs_gz);
        $this->assertSame([], $account->fresh()->configs);
    }

    // ── the backfill ────────────────────────────────────────────────────

    public function test_the_backfill_moves_old_rows_and_is_safe_to_run_twice(): void
    {
        $account = $this->account();
        DB::table('accounts')->where('id', $account->id)->update([
            'configs' => json_encode(self::LINKS),
            'configs_gz' => null,
        ]);

        $this->artisan('bot:compress-configs')->assertSuccessful();

        $row = DB::table('accounts')->where('id', $account->id)->first();
        $this->assertNull($row->configs, 'the plain copy is what we are reclaiming');
        $this->assertNotEmpty($row->configs_gz);
        $this->assertSame(self::LINKS, $account->fresh()->configs);

        // Re-running must be a no-op rather than a second rewrite.
        $this->artisan('bot:compress-configs')->assertSuccessful();
        $this->assertSame(self::LINKS, $account->fresh()->configs);
    }

    /** `--dry-run` measures and changes nothing — the first thing to run on a live table. */
    public function test_a_dry_run_changes_nothing(): void
    {
        $account = $this->account();
        DB::table('accounts')->where('id', $account->id)->update([
            'configs' => json_encode(self::LINKS),
            'configs_gz' => null,
        ]);

        $this->artisan('bot:compress-configs --dry-run')->assertSuccessful();

        $row = DB::table('accounts')->where('id', $account->id)->first();
        $this->assertNotNull($row->configs, 'a dry run must leave the plain column alone');
        $this->assertNull($row->configs_gz);
    }

    /** `--restore` is the rollback path the migration's down() depends on. */
    public function test_restore_puts_the_links_back_in_the_plain_column(): void
    {
        $account = $this->account();

        $this->artisan('bot:compress-configs --restore')->assertSuccessful();

        $row = DB::table('accounts')->where('id', $account->id)->first();
        $this->assertSame(self::LINKS, json_decode((string) $row->configs, true));
        $this->assertSame(self::LINKS, $account->fresh()->configs);
    }
}
