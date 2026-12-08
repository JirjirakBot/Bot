<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Mini-app list paging.
 *
 * The API returned a hard-capped slice — 50 services, 20 transactions, 50 tickets — with nothing to
 * tell the client more existed, so a long-standing customer simply could not see their older
 * configs or wallet history. Each list now reports a total and a `hasMore` flag, and serves further
 * pages on request.
 */
class MiniAppPagingTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:TEST_TOKEN';

    private function tenant(): Tenant
    {
        return Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'shopbot',
            'branding' => ['admin_ids' => [999]],
        ]);
    }

    /** A correctly-signed initData payload — the mini-app's only authentication. */
    private function initData(BotUser $user): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);

        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    /** Named `hit` rather than `call`, which collides with the framework's own method. */
    private function hit(Tenant $t, BotUser $u, string $path, array $body = [])
    {
        return $this->postJson("/app/{$t->slug}/api/{$path}", array_merge(['initData' => $this->initData($u)], $body));
    }

    private function withServices(Tenant $t, BotUser $u, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $order = Order::create([
                'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'type' => 'new',
                'status' => 'active', 'amount' => 1000, 'currency' => 'IRT',
            ]);
            Account::create([
                'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'panel_id' => null,
                'order_id' => $order->id, 'external_id' => sprintf('svc%03d', $i), 'status' => 'active',
            ]);
        }
    }

    /** Sanity: the signed payload really authenticates, so a failure below is about paging. */
    public function test_a_signed_payload_authenticates(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 555, 'first_name' => 'Ali']);

        $this->hit($t, $u, 'me')->assertOk()->assertJsonPath('name', 'Ali');
    }

    public function test_an_unsigned_payload_is_rejected(): void
    {
        $t = $this->tenant();
        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 556]);

        $this->postJson("/app/{$t->slug}/api/services", ['initData' => 'user=%7B%22id%22%3A556%7D&hash=bogus'])
            ->assertStatus(401);
    }

    // ── services ─────────────────────────────────────────────────────────

    public function test_me_reports_the_total_and_that_more_services_exist(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 557]);
        $this->withServices($t, $u, 25);

        $this->hit($t, $u, 'me')->assertOk()
            ->assertJsonCount(20, 'services')
            ->assertJsonPath('servicesTotal', 25)
            ->assertJsonPath('servicesMore', true);
    }

    public function test_the_second_page_of_services_returns_the_remainder(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 558]);
        $this->withServices($t, $u, 25);

        $this->hit($t, $u, 'services', ['page' => 1])->assertOk()
            ->assertJsonCount(5, 'services')
            ->assertJsonPath('hasMore', false)
            ->assertJsonPath('total', 25);
    }

    /** Pages must not overlap or skip: 25 services across two pages = 25 distinct ids. */
    public function test_the_pages_together_cover_every_service_exactly_once(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 559]);
        $this->withServices($t, $u, 25);

        $ids = array_merge(
            array_column($this->hit($t, $u, 'me')->json('services'), 'id'),
            array_column($this->hit($t, $u, 'services', ['page' => 1])->json('services'), 'id'),
        );

        $this->assertCount(25, $ids);
        $this->assertCount(25, array_unique($ids), 'no duplicates across pages');
    }

    /** A short list must not advertise more, so the client shows no load-more button. */
    public function test_a_short_list_reports_no_more(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 560]);
        $this->withServices($t, $u, 3);

        $this->hit($t, $u, 'me')->assertOk()
            ->assertJsonPath('servicesMore', false)
            ->assertJsonPath('servicesTotal', 3);
    }

    /**
     * A service the panel has stopped knowing says so in the mini app too — not a healthy «فعال» card
     * frozen at 0 GB. Ported from the unmerged worktree-sync-starvation-fix branch; main fixed the
     * queue a different way, this half of it never arrived.
     */
    public function test_a_service_the_panel_has_lost_is_flagged_vanished(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 561]);
        $this->withServices($t, $u, 2);
        Account::where('tenant_id', $t->id)->where('external_id', 'svc000')->update(['missing_strikes' => Account::VANISHED_STRIKES]);

        $flags = collect($this->hit($t, $u, 'me')->json('services'))->pluck('vanished')->all();

        $this->assertContains(true, $flags, 'the lost one is flagged');
        $this->assertContains(false, $flags, 'the healthy one is not');
        // The v2 pass and the service page both read it (JK.svc.state → «منقضی», the page's own «روی سرور پیدا نشد» note).
        $this->assertStringContainsString('s.vanished', file_get_contents(resource_path('js/miniapp-v2/flow-home.js')), 'the pass reads it');
        $this->assertStringContainsString('s.vanished', file_get_contents(resource_path('js/miniapp-v2/flow-services.js')), 'the service page reads it');
        $this->assertStringContainsString('سرویس روی سرور پیدا نشد', file_get_contents(resource_path('js/miniapp-v2/flow-services.js')));
    }

    /** A page past the end is empty rather than an error. */
    public function test_a_page_beyond_the_end_is_empty(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 561]);
        $this->withServices($t, $u, 3);

        $this->hit($t, $u, 'services', ['page' => 9])->assertOk()
            ->assertJsonCount(0, 'services')
            ->assertJsonPath('hasMore', false);
    }

    /** A negative page from a tampered client is clamped, not fatal. */
    public function test_a_negative_page_is_clamped(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 562]);
        $this->withServices($t, $u, 3);

        $this->hit($t, $u, 'services', ['page' => -7])->assertOk()->assertJsonCount(3, 'services');
    }

    /** A customer only ever sees their own services, whatever page they ask for. */
    public function test_paging_never_leaks_another_customers_services(): void
    {
        $t = $this->tenant();
        $mine = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 563]);
        $theirs = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 564]);
        $this->withServices($t, $mine, 2);
        $this->withServices($t, $theirs, 30);

        $this->hit($t, $mine, 'me')->assertOk()->assertJsonPath('servicesTotal', 2);
        $this->hit($t, $mine, 'services', ['page' => 1])->assertOk()->assertJsonCount(0, 'services');
    }

    // ── wallet history ───────────────────────────────────────────────────

    public function test_wallet_history_pages(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 565]);
        $wallet = app(WalletService::class);
        for ($i = 0; $i < 23; $i++) {
            $wallet->credit($u, 1000, 'topup', "t{$i}");
        }

        $this->hit($t, $u, 'me')->assertOk()
            ->assertJsonCount(20, 'transactions')
            ->assertJsonPath('txnsTotal', 23)
            ->assertJsonPath('txnsMore', true);

        $this->hit($t, $u, 'transactions', ['page' => 1])->assertOk()
            ->assertJsonCount(3, 'transactions')
            ->assertJsonPath('hasMore', false);
    }

    // ── tickets ──────────────────────────────────────────────────────────

    public function test_tickets_page(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 566]);
        for ($i = 0; $i < 22; $i++) {
            Ticket::create([
                'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'subject' => "s{$i}",
                'status' => 'open', 'last_message_at' => now()->subMinutes($i),
            ]);
        }

        $this->hit($t, $u, 'tickets')->assertOk()
            ->assertJsonCount(20, 'tickets')
            ->assertJsonPath('total', 22)
            ->assertJsonPath('hasMore', true);

        $this->hit($t, $u, 'tickets', ['page' => 1])->assertOk()
            ->assertJsonCount(2, 'tickets')
            ->assertJsonPath('hasMore', false);
    }
}
