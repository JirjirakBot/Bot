<?php

namespace Tests\Unit;

use App\Panels\WgPanel\RequestSigner;
use PHPUnit\Framework\TestCase;

/**
 * The vectors below were computed outside PHP, with
 * `printf 'POST\n/api/v1/accounts\n1767225600\n{…}' | openssl dgst -sha256 -hmac test-secret`,
 * so the test does not merely agree with itself.
 */
class WgPanelRequestSignerTest extends TestCase
{
    public function test_a_body_is_signed_byte_for_byte(): void
    {
        $this->assertSame(
            'bceff405bc21461939eb24b667e957fafaa5a8664585a2864f8eafd4c16cbe54',
            RequestSigner::signature('test-secret', 'POST', '/api/v1/accounts', '1767225600', '{"label":"ali_1","external_ref":"tg:42:7"}'),
        );
    }

    public function test_a_bodyless_request_signs_an_empty_body(): void
    {
        $this->assertSame(
            '6727b6cd78a96474f5ebbb6c456179e5bbce35e8619884a0db774baf01bc3a0d',
            RequestSigner::signature('test-secret', 'get', '/api/v1/accounts/0b8f0c7e-1111-4222-8333-444455556666', '1767225600', ''),
            'the method is upper-cased',
        );
    }

    public function test_the_headers_carry_the_key_the_timestamp_and_its_signature(): void
    {
        $h = RequestSigner::headers('wgk_1', 'test-secret', 'POST', '/api/v1/accounts', '{"label":"ali_1","external_ref":"tg:42:7"}', 1767225600);

        $this->assertSame('wgk_1', $h['X-API-Key']);
        $this->assertSame('1767225600', $h['X-Timestamp']);
        $this->assertSame('bceff405bc21461939eb24b667e957fafaa5a8664585a2864f8eafd4c16cbe54', $h['X-Signature']);
    }

    public function test_one_changed_byte_is_a_different_signature(): void
    {
        $a = RequestSigner::signature('s', 'POST', '/api/v1/accounts', '1', '{"a":1}');

        $this->assertNotSame($a, RequestSigner::signature('s', 'POST', '/api/v1/accounts', '1', '{"a": 1}'));
        $this->assertNotSame($a, RequestSigner::signature('s', 'POST', '/api/v1/accounts', '2', '{"a":1}'));
        $this->assertNotSame($a, RequestSigner::signature('s2', 'POST', '/api/v1/accounts', '1', '{"a":1}'));
    }
}
