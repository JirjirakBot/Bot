<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Deleting a user the PasarGuard panel no longer has is success, not a failure.
 *
 * Seen in production: a seller's panel auto-deleted expired users, and bot:purge then failed to
 * delete each of them every night for three nights before letting the row go — many ERROR lines, the
 * commonest in the log.
 */
class PasarGuardDeleteTest extends TestCase
{
    use RefreshDatabase;

    private function panel(string $slug = 'pg-del'): Panel
    {
        $tenant = Tenant::create([
            'slug' => $slug, 'name' => 'S', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'pasarguard', 'name' => 'PG',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    public function test_a_user_the_panel_no_longer_has_is_already_deleted(): void
    {
        Http::fake(['*' => Http::response(['detail' => 'User not found'], 404)]);

        app(PanelAdapterFactory::class)->make($this->panel())->deleteAccount('gone_1');

        // Both user paths were asked before the answer was believed.
        Http::assertSentCount(2);
    }

    public function test_a_refused_delete_still_throws(): void
    {
        Http::fake(['*' => Http::response(['detail' => 'Permission denied: users.delete'], 403)]);

        $this->expectException(PanelRequestFailed::class);

        app(PanelAdapterFactory::class)->make($this->panel())->deleteAccount('ali_1');
    }

    public function test_a_user_already_gone_is_deleted_even_for_an_account_that_may_not_delete(): void
    {
        Http::fake(fn (Request $r) => $r->method() === 'DELETE'
            ? Http::response(['detail' => 'Permission denied: users.delete'], 403)
            : Http::response(['detail' => 'User not found'], 404));

        app(PanelAdapterFactory::class)->make($this->panel())->deleteAccount('gone_1');

        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), 'gone_1'));
    }

    public function test_a_refused_delete_of_a_user_still_there_is_a_failure(): void
    {
        foreach ([200, 403, 500] as $lookup) {
            Http::swap(new Factory);
            Http::fake(fn (Request $r) => $r->method() === 'DELETE'
                ? Http::response(['detail' => 'Permission denied: users.delete'], 403)
                : Http::response(['username' => 'ali_1'], $lookup));

            try {
                app(PanelAdapterFactory::class)->make($this->panel('pg-del-'.$lookup))->deleteAccount('ali_1');
                $this->fail("a lookup answering {$lookup} is no proof that the user is gone");
            } catch (PanelRequestFailed $e) {
                $this->assertStringContainsString('users.delete', $e->getMessage());
            }
        }
    }

    public function test_the_purge_sweep_lets_the_row_go_on_the_first_run(): void
    {
        Http::fake(['*' => Http::response(['detail' => 'User not found'], 404)]);
        $panel = $this->panel();
        $user = BotUser::create(['tenant_id' => $panel->tenant_id, 'telegram_id' => 77, 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $panel->tenant_id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT',
        ]);
        $account = Account::create([
            'tenant_id' => $panel->tenant_id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'gone_1', 'status' => 'expired', 'expires_at' => now()->subDays(30),
        ]);

        $this->assertTrue($account->removeForSweep());
        $this->assertArrayNotHasKey('panel_delete_attempts', $account->fresh()->meta ?? []);
    }
}
