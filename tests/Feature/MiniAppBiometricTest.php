<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Services\WalletService;
use App\Support\MiniAppBiometric;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The optional biometric confirmation for mini-app money-out calls: off by default, then a registered secret,
 * a proof that mints a one-time short-lived grant, and a guarded wallet transfer that moves nothing without it.
 */
class MiniAppBiometricTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '1:BIO';

    private Tenant $tenant;

    private BotUser $me;

    private BotUser $friend;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'bio', 'name' => 'B', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'biobot', 'branding' => ['name' => 'B', 'admin_ids' => [1], 'transfer_limits' => ['enabled' => true]]]);
        $this->me = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242, 'first_name' => 'Me']);
        app(WalletService::class)->credit($this->me, 50000, 'topup', 'seed');
        $this->friend = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4343, 'first_name' => 'Friend', 'wallet_balance' => 0]);
    }

    private function turnOn(): void
    {
        $this->tenant->update(['switches' => [MiniAppBiometric::SWITCH => true]]);
    }

    private function api(string $path, array $body = [], int $telegramId = 4242, ?int $authAgo = null)
    {
        $params = ['auth_date' => (string) (time() - ($authAgo ?? 0)), 'query_id' => 'AAb', 'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE)];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', self::TOKEN, 'WebAppData', true));

        return $this->postJson("/app/{$this->tenant->slug}/api/{$path}", ['initData' => http_build_query($params)] + $body);
    }

    private function transfer(array $extra = [], int $amount = 1000)
    {
        return $this->api('wallet', ['op' => 'transfer', 'to' => '4343', 'amount' => (string) $amount] + $extra);
    }

    private function register(): string
    {
        return $this->api('biometricRegister')->assertOk()->json('secret');
    }

    private function grant(string $secret, int $telegramId = 4242): string
    {
        return $this->api('biometricProof', ['secret' => $secret], $telegramId)->assertOk()->json('grant');
    }

    public function test_off_by_default_nothing_is_asked_and_a_transfer_works_as_before(): void
    {
        $this->api('biometricStatus')->assertOk()->assertJson(['enabled' => false, 'registered' => false]);
        $this->transfer()->assertOk();

        $this->assertSame(1000, (int) $this->friend->fresh()->wallet_balance);
        $this->api('biometricRegister')->assertForbidden()->assertJsonPath('code', 'biometric_off');
        $this->assertFalse(MiniAppBiometric::registered($this->me->fresh()));
    }

    public function test_when_on_a_customer_who_registered_nothing_is_sent_to_set_it_up_and_nothing_moves(): void
    {
        $this->turnOn();

        $this->transfer()->assertForbidden()->assertJsonPath('code', 'biometric_setup');

        $this->assertSame(50000, (int) $this->me->fresh()->wallet_balance);
        $this->assertSame(0, (int) $this->friend->fresh()->wallet_balance);
    }

    public function test_the_secret_is_returned_once_and_only_its_hash_is_kept(): void
    {
        $this->turnOn();

        $secret = $this->register();

        $meta = json_encode($this->me->fresh()->meta);
        $this->assertStringNotContainsString($secret, $meta);
        $this->assertStringContainsString(hash('sha256', $secret), $meta);
        $this->api('biometricStatus')->assertJson(['enabled' => true, 'registered' => true]);
        $this->assertSame(1, AuditLog::where('action', 'miniapp.biometric_registered')->count());
    }

    public function test_a_secret_is_replaced_only_by_presenting_the_old_one_and_only_from_a_fresh_launch(): void
    {
        $this->turnOn();
        $secret = $this->register();

        $this->api('biometricRegister')->assertForbidden()->assertJsonPath('code', 'biometric_current_required');
        $this->api('biometricRegister', ['current' => 'wrong'])->assertForbidden();
        $new = $this->api('biometricRegister', ['current' => $secret])->assertOk()->json('secret');
        $this->assertNotSame($secret, $new);
        $this->api('biometricProof', ['secret' => $secret])->assertForbidden();   // the old one is dead

        // A launch older than five minutes cannot plant a secret even on a fresh account.
        $this->api('biometricRegister', [], 4343, authAgo: 600)->assertForbidden()->assertJsonPath('code', 'biometric_stale');
        $this->assertFalse(MiniAppBiometric::registered($this->friend->fresh()));
    }

    public function test_a_proof_gives_a_single_use_grant_and_the_transfer_needs_it(): void
    {
        $this->turnOn();
        $secret = $this->register();

        $this->transfer()->assertForbidden()->assertJsonPath('code', 'biometric_required');
        $this->transfer(['biometricGrant' => 'made-up'])->assertForbidden()->assertJsonPath('code', 'biometric_required');
        $this->assertSame(0, (int) $this->friend->fresh()->wallet_balance);

        $grant = $this->grant($secret);
        $this->transfer(['biometricGrant' => $grant])->assertOk();
        $this->assertSame(1000, (int) $this->friend->fresh()->wallet_balance);

        $this->transfer(['biometricGrant' => $grant])->assertForbidden()->assertJsonPath('code', 'biometric_required');
        $this->assertSame(1000, (int) $this->friend->fresh()->wallet_balance, 'the grant was spent by the first transfer');
    }

    public function test_a_grant_that_another_request_spends_between_our_read_and_our_claim_is_refused(): void
    {
        $this->turnOn();
        $secret = $this->register();
        $grant = $this->grant($secret);
        $store = Cache::store()->getStore();
        $key = 'mab:grant:'.$this->me->id.':'.hash('sha256', $grant);

        // The competing request wins the grant the instant ours has looked at it.
        $raced = false;
        Event::listen(CacheHit::class, function (CacheHit $e) use (&$raced, $store, $key): void {
            if (! $raced && str_ends_with($e->key, $key)) {
                $raced = true;
                $store->forget($key);
            }
        });

        $this->transfer(['biometricGrant' => $grant])->assertForbidden()->assertJsonPath('code', 'biometric_required');
        $this->assertSame(0, (int) $this->friend->fresh()->wallet_balance, 'one grant, one transfer — never two');
    }

    public function test_a_grant_expires_and_is_bound_to_the_customer_who_proved(): void
    {
        $this->turnOn();
        $secret = $this->register();

        $old = $this->grant($secret);
        $this->travel(MiniAppBiometric::GRANT_SECONDS + 5)->seconds();
        $this->transfer(['biometricGrant' => $old])->assertForbidden()->assertJsonPath('code', 'biometric_required');
        $this->travelBack();

        // A friend who registered their own secret cannot use MY grant, nor can a customer with none.
        $mine = $this->grant($secret);
        $friendSecret = $this->api('biometricRegister', [], 4343)->assertOk()->json('secret');
        $this->api('wallet', ['op' => 'transfer', 'to' => '4242', 'amount' => '10', 'biometricGrant' => $mine], 4343)->assertForbidden();
        $this->assertNotSame('', $friendSecret);
        $this->assertSame(0, (int) $this->friend->fresh()->wallet_balance);
    }

    public function test_wrong_secrets_lock_the_proof_even_for_the_right_one(): void
    {
        $this->turnOn();
        $secret = $this->register();

        for ($i = 0; $i < MiniAppBiometric::FAILED_LIMIT; $i++) {
            $this->api('biometricProof', ['secret' => 'guess'.$i])->assertForbidden()->assertJsonPath('code', 'biometric_invalid');
        }

        $this->api('biometricProof', ['secret' => $secret])->assertStatus(429)->assertJsonPath('code', 'biometric_locked');
        $this->travel(MiniAppBiometric::LOCK_MINUTES + 1)->minutes();
        $this->api('biometricProof', ['secret' => $secret])->assertOk();
    }

    public function test_clearing_a_secret_from_the_bots_side_removes_it_and_is_audited(): void
    {
        $this->turnOn();
        $this->register();

        MiniAppBiometric::clear($this->tenant, $this->me->fresh(), 1);

        $this->assertFalse(MiniAppBiometric::registered($this->me->fresh()));
        $this->assertSame(1, AuditLog::where('action', 'miniapp.biometric_cleared')->count());
    }

    public function test_the_shop_switch_is_a_tenant_setting_and_one_shop_never_turns_on_another(): void
    {
        $other = Tenant::create(['slug' => 'bio2', 'name' => 'B2', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT', 'bot_token' => '1:B2', 'bot_username' => 'b2bot', 'branding' => ['name' => 'B2', 'admin_ids' => [1]]]);
        $this->turnOn();

        $this->assertTrue(MiniAppBiometric::enabled($this->tenant->fresh()));
        $this->assertFalse(MiniAppBiometric::enabled($other));
    }
}
