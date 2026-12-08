<?php

namespace Tests\Feature;

use App\Bot\TenantResolver;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WebhookSecretAtRestTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(array $extra = []): Tenant
    {
        return Tenant::create($extra + ['slug' => 's'.uniqid(), 'name' => 'S', 'type' => 'seller', 'status' => 'active']);
    }

    public function test_the_secret_is_encrypted_in_the_row_but_found_by_its_blind_index(): void
    {
        $t = $this->tenant(['webhook_secret' => 'plain-secret-123']);

        $raw = (string) DB::table('tenants')->where('id', $t->id)->value('webhook_secret');
        $this->assertStringNotContainsString('plain-secret-123', $raw);
        $this->assertSame('plain-secret-123', $t->fresh()->webhook_secret);

        $resolver = app(TenantResolver::class);
        $this->assertSame($t->id, $resolver->byWebhookSecret('plain-secret-123')?->id);
        $this->assertNull($resolver->byWebhookSecret('wrong'));

        $t->update(['webhook_secret' => 'rotated-456']);
        $this->assertSame($t->id, $resolver->byWebhookSecret('rotated-456')?->id);
    }

}
