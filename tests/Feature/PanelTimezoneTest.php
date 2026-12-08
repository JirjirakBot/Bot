<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Marzban\MarzbanAdapter;
use App\Panels\Marzneshin\MarzneshinAdapter;
use App\Panels\PasarGuard\PasarGuardAdapter;
use App\Panels\Rebecca\RebeccaAdapter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The Python panels speak UTC without saying so.
 *
 * Marzban, Marzneshin and Rebecca serialise their datetimes as NAIVE UTC — «2026-09-29T08:12:45»,
 * no «Z», no offset. `CarbonImmutable::parse()` reads a zone-less string in the APP's zone
 * (Asia/Tehran), so every stamp landed 3.5 hours in the past:
 *
 *  • `online_at` of a client connected 30 seconds ago read as 3h30m ago — never inside the 2-minute
 *    window — so on production active Marzban accounts carrying traffic had not ONE
 *    `last_connect_at` in a week.
 *  • Marzneshin's `expire_date` was parsed as UTC but never moved into the app zone, so Eloquent wrote
 *    the UTC wall-clock and the stored expiry was 3.5 hours early.
 *
 * Every fixture here uses the panel's real wire format. The old tests built stamps with
 * toIso8601String(), which carries «+03:30» — a shape no panel sends — and so passed throughout.
 */
class PanelTimezoneTest extends TestCase
{
    use RefreshDatabase;

    private function panel(string $type): Panel
    {
        $tenant = Tenant::create([
            'slug' => 'x'.Str::random(6), 'name' => 'X', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => 'P',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    /** A naive UTC datetime, the way the Python panels send it. */
    private static function naiveUtc(CarbonImmutable $at, bool $micro = false): string
    {
        return $at->utc()->format($micro ? 'Y-m-d\TH:i:s.u' : 'Y-m-d\TH:i:s');
    }

    public function test_marzneshin_sees_a_client_connected_seconds_ago(): void
    {
        Http::fake(['*/api/users*' => Http::response([
            'items' => [
                ['username' => 'live', 'online_at' => self::naiveUtc(CarbonImmutable::now()->subSeconds(30), true)],
                ['username' => 'idle', 'online_at' => self::naiveUtc(CarbonImmutable::now()->subHours(5))],
                ['username' => 'never', 'online_at' => null],
            ],
            'pages' => 1,
        ])]);

        $this->assertSame(['live'], (new MarzneshinAdapter($this->panel('marzneshin')))->listOnline());
    }

    public function test_marzban_and_rebecca_see_a_client_connected_seconds_ago(): void
    {
        Http::fake(['*/api/users*' => Http::response([
            'users' => [
                ['username' => 'live', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 0, 'expire' => 0,
                    'online_at' => self::naiveUtc(CarbonImmutable::now()->subSeconds(45))],
                ['username' => 'idle', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 0, 'expire' => 0,
                    'online_at' => self::naiveUtc(CarbonImmutable::now()->subMinutes(10))],
            ],
            'total' => 2,
        ])]);

        $this->assertSame(['live'], (new MarzbanAdapter($this->panel('marzban')))->listOnline());
        $this->assertSame(['live'], (new RebeccaAdapter($this->panel('rebecca')))->listOnline());
    }

    /** A stamp that states its zone is still honoured — the UTC default applies only to naive input. */
    public function test_a_stamp_with_its_own_zone_is_read_as_written(): void
    {
        Http::fake(['*/api/users*' => Http::response(['users' => [
            ['username' => 'z', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 0, 'expire' => 0,
                'online_at' => CarbonImmutable::now()->utc()->subSeconds(20)->format('Y-m-d\TH:i:s\Z')],
            ['username' => 'tehran', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 0, 'expire' => 0,
                'online_at' => CarbonImmutable::now('Asia/Tehran')->subSeconds(20)->format('Y-m-d\TH:i:sP')],
            ['username' => 'old', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 0, 'expire' => 0,
                'online_at' => CarbonImmutable::now()->utc()->subHour()->format('Y-m-d\TH:i:s\Z')],
        ]])]);

        $this->assertSame(['z', 'tehran'], (new PasarGuardAdapter($this->panel('pasarguard')))->listOnline());
    }

    /**
     * The stored expiry is the panel's instant, in the app's wall-clock.
     *
     * Eloquent writes a Carbon's wall-clock without converting it, so a UTC Carbon for 20:30Z lands in
     * the column as «20:30» — which the app then reads back as 20:30 TEHRAN, 3.5 hours before the
     * service actually ends.
     */
    public function test_marzneshin_expiry_is_stored_at_the_right_wall_clock(): void
    {
        Http::fake(['*/api/users/*' => Http::response([
            'username' => 'ali', 'enabled' => true, 'expired' => false, 'is_active' => true,
            'expire_strategy' => 'fixed_date', 'expire_date' => '2026-12-31T20:30:00',
            'used_traffic' => 0, 'data_limit' => 0, 'subscription_url' => '/sub/ali/k',
        ])]);

        $panel = $this->panel('marzneshin');
        $result = (new MarzneshinAdapter($panel))->getAccount('ali');

        $user = BotUser::create(['tenant_id' => $panel->tenant_id, 'telegram_id' => 5551, 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $panel->tenant_id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
        ]);
        $account = Account::create([
            'tenant_id' => $panel->tenant_id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'ali', 'status' => 'active', 'expires_at' => $result->expiresAt,
        ]);

        // 20:30 UTC is 00:00 on 1 January in Tehran (+03:30).
        $this->assertSame('2027-01-01 00:00:00', $account->fresh()->getRawOriginal('expires_at'));
        $this->assertSame(
            CarbonImmutable::parse('2026-12-31T20:30:00Z')->getTimestamp(),
            $account->fresh()->expires_at->getTimestamp(),
        );
    }

    /** The shared parser treats a zone-less ISO `expire` (newer Marzban-family builds) as UTC too. */
    public function test_a_naive_iso_expire_is_read_as_utc(): void
    {
        Http::fake(['*/api/user/*' => Http::response([
            'username' => 'ali', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 0,
            'expire' => '2026-12-31T20:30:00', 'links' => [],
        ])]);

        $result = (new MarzbanAdapter($this->panel('marzban')))->getAccount('ali');

        $this->assertSame(
            CarbonImmutable::parse('2026-12-31T20:30:00Z')->getTimestamp(),
            $result->expiresAt?->getTimestamp(),
        );
        $this->assertSame('2027-01-01 00:00:00', $result->expiresAt?->format('Y-m-d H:i:s'));
    }
}
