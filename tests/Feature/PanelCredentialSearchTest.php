<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Finding a client by the secret a customer holds — a config's UUID or password, or the fixed token
 * of a 3x-ui subscription link — for «➕ افزودن سرویس قبلی» when the paste names nobody.
 */
class PanelCredentialSearchTest extends TestCase
{
    use RefreshDatabase;

    private function panel(string $type): Panel
    {
        $tenant = Tenant::create(['slug' => 'cs'.Str::random(6), 'name' => 'S', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);

        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => 'P', 'base_url' => 'http://panel.test',
            'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    private const UUID = '3f2a9c4e-7b1d-4e8a-9c2f-5d6e7f8a9b0c';

    private function xuiClients(): array
    {
        return [
            ['id' => 7, 'email' => 'ali-de', 'uuid' => self::UUID, 'subId' => 'k3j9xq2m7vbp4tz8', 'password' => ''],
            ['id' => 8, 'email' => 'ali-nl', 'uuid' => '9a8b7c6d-1111-2222-3333-444455556666', 'subId' => 'k3j9xq2m7vbp4tz8', 'password' => ''],
            ['id' => 9, 'email' => 'reza', 'uuid' => '', 'subId' => 'zzzzzzzzzzzzzzzz', 'password' => 'trojan-pass-0123456789'],
        ];
    }

    public function test_3xui_finds_the_client_holding_a_uuid_or_a_password(): void
    {
        Http::fake(['*/clients/list' => Http::response(['success' => true, 'obj' => $this->xuiClients()])]);
        $adapter = app(PanelAdapterFactory::class)->make($this->panel('3x-ui'));

        $this->assertSame(['ali-de'], $adapter->accountsWithCredential(self::UUID));
        $this->assertSame(['reza'], $adapter->accountsWithCredential('trojan-pass-0123456789'));
        $this->assertSame([], $adapter->accountsWithCredential('00000000-0000-0000-0000-000000000000'));
    }

    /** One subscription over several inbounds: every client row sharing the subId comes back. */
    public function test_3xui_finds_every_client_behind_a_sub_id(): void
    {
        Http::fake(['*/clients/list' => Http::response(['success' => true, 'obj' => $this->xuiClients()])]);
        $adapter = app(PanelAdapterFactory::class)->make($this->panel('3x-ui'));

        $this->assertSame(['ali-de', 'ali-nl'], $adapter->accountsWithSubscriptionToken('k3j9xq2m7vbp4tz8'));
    }

    /** A UUID is not a subscription token and a subId is not a credential: neither answers for the other. */
    public function test_3xui_keeps_credentials_and_sub_ids_apart(): void
    {
        Http::fake(['*/clients/list' => Http::response(['success' => true, 'obj' => $this->xuiClients()])]);
        $adapter = app(PanelAdapterFactory::class)->make($this->panel('3x-ui'));

        $this->assertSame([], $adapter->accountsWithCredential('k3j9xq2m7vbp4tz8'));
        $this->assertSame([], $adapter->accountsWithSubscriptionToken(self::UUID));
    }

    /** The row number `id` of clients/list is never matched, and short secrets are refused outright. */
    public function test_3xui_ignores_row_numbers_and_short_secrets(): void
    {
        Http::fake(['*/clients/list' => Http::response(['success' => true, 'obj' => $this->xuiClients()])]);
        $adapter = app(PanelAdapterFactory::class)->make($this->panel('3x-ui'));

        $this->assertSame([], $adapter->accountsWithCredential('7'));
        $this->assertSame([], $adapter->accountsWithCredential('short'));
        Http::assertNothingSent();
    }

    /** A build without clients/list is searched through the inbound list, where the UUID is `id`. */
    public function test_3xui_without_the_client_list_falls_back_to_the_inbounds(): void
    {
        Http::fake([
            '*/clients/list' => Http::response('404 page not found', 404),
            '*/inbounds/list' => Http::response(['success' => true, 'obj' => [
                ['id' => 1, 'settings' => json_encode(['clients' => [['id' => self::UUID, 'email' => 'old-ali', 'subId' => 'k3j9xq2m7vbp4tz8']]])],
            ]]),
        ]);
        $adapter = app(PanelAdapterFactory::class)->make($this->panel('3x-ui'));

        $this->assertSame(['old-ali'], $adapter->accountsWithCredential(self::UUID));
        $this->assertSame(['old-ali'], $adapter->accountsWithSubscriptionToken('k3j9xq2m7vbp4tz8'));
    }

    /** @return list<array<string, mixed>> */
    private function pgUsers(int $from, int $count, array $extra = []): array
    {
        $out = [];
        for ($i = $from; $i < $from + $count; $i++) {
            $out[] = ['username' => "u{$i}", 'proxy_settings' => [
                'vless' => ['id' => sprintf('00000000-0000-0000-0000-%012d', $i)],
                'trojan' => ['password' => "pw-{$i}-xxxxxxxx"],
            ]];
        }

        return [...$out, ...$extra];
    }

    /** The user list carries each user's proxy_settings: a vless UUID or trojan password names its user. */
    public function test_pasarguard_finds_the_user_holding_a_secret_and_stops_reading_there(): void
    {
        Http::fake(function ($request) {
            $offset = (int) ($request->data()['offset'] ?? 0);

            return Http::response(['users' => $this->pgUsers($offset, 200), 'total' => 1000]);
        });
        $adapter = app(PanelAdapterFactory::class)->make($this->panel('pasarguard'));

        $this->assertSame(['u250'], $adapter->accountsWithCredential(sprintf('00000000-0000-0000-0000-%012d', 250)));
        // Page two held it; pages three to five were never asked.
        $this->assertCount(2, Http::recorded(fn ($r) => str_contains($r->url(), '/api/users')));

        $this->assertSame(['u3'], $adapter->accountsWithCredential('pw-3-xxxxxxxx'));
        $this->assertSame([], $adapter->accountsWithCredential('nobody-has-this-secret'));
    }

    /** A webhook request cannot read a huge panel to the end: the search stops at its cap. */
    public function test_pasarguard_search_is_capped(): void
    {
        Http::fake(function ($request) {
            $offset = (int) ($request->data()['offset'] ?? 0);

            return Http::response(['users' => $this->pgUsers($offset, 200), 'total' => 50000]);
        });
        $adapter = app(PanelAdapterFactory::class)->make($this->panel('pasarguard'));

        $this->assertSame([], $adapter->accountsWithCredential('nobody-has-this-secret'));
        $this->assertLessThanOrEqual(31, count(Http::recorded(fn ($r) => str_contains($r->url(), '/api/users'))));
    }

    /** PasarGuard mints its subscription tokens per answer: no user «has» one, and nothing is asked. */
    public function test_pasarguard_never_matches_a_subscription_token(): void
    {
        Http::fake();
        $adapter = app(PanelAdapterFactory::class)->make($this->panel('pasarguard'));

        $this->assertSame([], $adapter->accountsWithSubscriptionToken('cGdfdXNlcl8xNzAwMDAwMDAw.c2lnbmF0dXJl'));
        Http::assertNothingSent();
    }
}
