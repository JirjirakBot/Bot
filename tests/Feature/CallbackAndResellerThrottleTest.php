<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class CallbackAndResellerThrottleTest extends TestCase
{
    private function hit(string $uri, string $ip, array $headers = []): int
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->withHeaders($headers)->json(str_starts_with($uri, '/api/') ? 'GET' : 'POST', $uri)->status();
    }

    public function test_an_attacker_hammering_a_payment_id_does_not_block_the_provider(): void
    {
        config(['throttle.payment_callback' => 3, 'throttle.payment_callback_ip' => 1000]);
        RateLimiter::clear('x');

        $statuses = [];
        for ($i = 0; $i < 6; $i++) {
            $statuses[] = $this->hit('/payments/callback/nowpay/987654', '203.0.113.9');
        }
        $this->assertContains(429, $statuses, 'the attacker is throttled');

        $this->assertNotSame(429, $this->hit('/payments/callback/nowpay/987654', '198.51.100.7'), 'a different caller still gets through');
    }

    public function test_rotating_tokens_from_one_ip_is_capped_but_another_ip_is_not(): void
    {
        config(['throttle.reseller_api' => 1000, 'throttle.reseller_api_ip' => 3]);

        $codes = [];
        for ($i = 0; $i < 6; $i++) {
            $codes[] = $this->hit('/api/reseller/me', '203.0.113.50', ['Authorization' => 'Bearer random-token-number-'.$i.'-xxxxxxxxxx']);
        }
        $this->assertContains(429, $codes);
        $this->assertNotSame(429, $this->hit('/api/reseller/me', '198.51.100.51', ['Authorization' => 'Bearer another-random-token-xxxxxxxx']));
    }
}
