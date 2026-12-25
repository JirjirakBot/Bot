<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A service that has not seen its first connection, through what happens to it after the sale.
 *
 * The fake below follows the panels' own source (Marzban v0.8.4 crud.py, PasarGuard v5.6.0
 * crud/user.py, Rebecca v1.13.1 mutation_repository.go) where it matters: `expire` leaves `on_hold`
 * alone, `status: active` drops the hold without setting a date, and the first connection writes
 * `expire = now + on_hold_expire_duration`.
 */
class FirstUseHoldTest extends TestCase
{
    use RefreshDatabase;

    private array $user = [];

    /** Does this panel have PasarGuard's `PUT …/disabled`? */
    private bool $toggle = true;

    public static function panels(): array
    {
        return ['Marzban' => ['marzban'], 'PasarGuard' => ['pasarguard'], 'Rebecca' => ['rebecca']];
    }

    private function adapter(string $type, array $user): PanelAdapter
    {
        $this->user = $user + [
            'id' => 7, 'username' => 'u1', 'status' => 'on_hold', 'expire' => null, 'data_limit' => 0, 'used_traffic' => 0,
            'on_hold_expire_duration' => 30 * 86400, 'subscription_url' => '/sub/x', 'links' => ['vless://a@b:1'], 'service_id' => 1,
        ];
        Http::fake(fn (Request $r) => $this->answer($type, $r));

        $tenant = Tenant::create(['slug' => 'h'.Str::random(5), 'name' => 'H', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);

        return app(PanelAdapterFactory::class)->make(Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => 'P', 'base_url' => 'http://p.test',
            'username' => 'a', 'password' => 'b', 'status' => 'active', 'audience' => 'all',
        ]));
    }

    private function answer(string $type, Request $r)
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        if (str_contains($path, 'token')) {
            return Http::response(['access_token' => 't']);
        }
        if (str_ends_with($path, '/disabled')) {
            if ($type !== 'pasarguard' || ! $this->toggle) {
                return Http::response(['detail' => 'Not Found'], 404);
            }
            $this->user['status'] = $r['disabled'] ? 'disabled' : $this->restored();
        } elseif (str_ends_with($path, '/reset')) {
            $this->user['used_traffic'] = 0;
            if ($type === 'marzban' && $this->user['status'] !== 'expired') {
                $this->user['status'] = 'active';
            }
        } elseif ($r->method() === 'PUT') {
            $data = $r->data();
            if (isset($data['status'])) {
                $resolves = $type === 'pasarguard' && $data['status'] === 'active' && $this->user['status'] === 'disabled';
                $this->user['status'] = $resolves ? $this->restored() : $data['status'];
            }
            if (isset($data['expire'])) {
                $this->user['expire'] = $data['expire'] ?: null;
                if ($this->user['status'] === 'expired') {
                    $this->user['status'] = 'active';
                }
            }
            $this->user['on_hold_expire_duration'] = $data['on_hold_expire_duration'] ?? $this->user['on_hold_expire_duration'];
        }

        return Http::response($this->user);
    }

    private function restored(): string
    {
        return $this->user['on_hold_expire_duration'] ? 'on_hold' : 'active';
    }

    /** The customer connects: what the panel's own job does. Returns the days the service then has. */
    private function connect(): ?int
    {
        if ($this->user['status'] === 'on_hold') {
            $this->user = ['status' => 'active', 'expire' => now()->timestamp + $this->user['on_hold_expire_duration'], 'on_hold_expire_duration' => null] + $this->user;
        }

        return $this->user['expire'] ? (int) round(($this->user['expire'] - now()->timestamp) / 86400) : null;
    }

    #[DataProvider('panels')]
    public function test_bought_days_survive_the_first_connection(string $type): void
    {
        $r = $this->adapter($type, [])->extend('u1', now()->addDays(35));

        $this->assertTrue($r->notStarted);
        $this->assertSame(35, $r->holdDays);
        $this->assertSame(35, $this->connect());
    }

    #[DataProvider('panels')]
    public function test_a_shorter_date_never_takes_held_days_away(string $type): void
    {
        $this->adapter($type, [])->extend('u1', now()->addDays(5));

        $this->assertSame(30, $this->connect());
    }

    #[DataProvider('panels')]
    public function test_a_paused_held_service_goes_back_on_hold(string $type): void
    {
        $adapter = $this->adapter($type, []);

        $paused = $adapter->setEnabled('u1', false);
        $this->assertSame('disabled', $paused->status);
        $this->assertTrue($paused->notStarted, 'a pause is not a first connection');

        $adapter->extend('u1', now()->addDays(40));
        $adapter->setEnabled('u1', true);
        $this->assertSame('on_hold', $adapter->setEnabled('u1', true)->status, 'said twice, as a retry does');
        $this->assertSame(40, $this->connect());
    }

    public function test_a_pasarguard_without_the_switch_is_put_back_on_hold_too(): void
    {
        $this->toggle = false;
        $adapter = $this->adapter('pasarguard', []);
        $adapter->setEnabled('u1', false);
        $adapter->setEnabled('u1', true);

        $this->assertSame('on_hold', $adapter->setEnabled('u1', true)->status);
        $this->assertSame(30, $this->connect());
    }

    #[DataProvider('panels')]
    public function test_a_traffic_reset_leaves_the_status_as_it_was(string $type): void
    {
        $adapter = $this->adapter($type, []);
        $this->assertSame('on_hold', $adapter->resetTraffic('u1')->status);
        $this->assertSame(30, $this->connect());

        $this->user['status'] = 'disabled';
        $this->assertSame('disabled', $adapter->resetTraffic('u1')->status, 'a paused service stays paused');
    }

    #[DataProvider('panels')]
    public function test_a_running_service_is_extended_by_date_and_a_paused_one_stays_paused(string $type): void
    {
        $until = now()->addDays(12)->startOfSecond();
        $adapter = $this->adapter($type, ['status' => 'expired', 'expire' => now()->subDay()->timestamp, 'on_hold_expire_duration' => null]);

        $r = $adapter->extend('u1', $until);
        $this->assertSame(['active', $until->timestamp], [$r->status, $r->expiresAt?->getTimestamp()]);

        $this->user['status'] = 'disabled';
        $this->assertSame('disabled', $adapter->extend('u1', $until->addDay())->status);
        $this->assertSame('active', $adapter->setEnabled('u1', true)->status);
    }
}
