<?php

namespace Tests\Feature;

use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    public function test_every_response_carries_the_baseline_headers(): void
    {
        $r = $this->get('/up');

        $r->assertHeader('X-Content-Type-Options', 'nosniff');
        $r->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertFalse($r->headers->has('X-Frame-Options'), 'the Mini App is framed by Telegram Web');
    }

    public function test_hsts_only_over_https(): void
    {
        $this->get('/up')->assertHeaderMissing('Strict-Transport-Security');

        $this->get('https://localhost/up')->assertHeader('Strict-Transport-Security');
    }
}
