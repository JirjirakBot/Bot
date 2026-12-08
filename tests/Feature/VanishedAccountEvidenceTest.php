<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\SyncPanelAccountsJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Marzban\MarzbanAdapter;
use App\Panels\PanelAdapterFactory;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * What counts as evidence that a service has left its panel — the cases production showed the
 * vanished-service detector never reaching a verdict on.
 *
 *  • 3x-ui answers a read of a deleted client with HTTP 200 and `success: false`,
 *    «Obtain (record not found)». That is the panel's definitive «no such client», and it was being
 *    filed as an unreadable read — so on one panel eight deleted accounts were polled 94 times a day
 *    each, for ever, and never counted once.
 *  • A page of accounts the panel does not have was treated as «the panel is faulty» whenever the
 *    whole page was missing — even in a run whose very next page read 287 accounts fine. A migration
 *    that imported 531 services the panel never had filled the first page on every run (they never
 *    sync, so they always sort first) and was protected from detection for ever.
 */
class VanishedAccountEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Tenant $tenant;

    private BotUser $user;

    private Order $order;

    private function shop(string $type): Panel
    {
        $n = ++$this->n;
        $this->tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'S', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'branding' => ['admin_ids' => [900]],
        ]);
        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 6000 + $n, 'first_name' => 'C']);
        $this->order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
        ]);

        return Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => $type, 'name' => 'P',
            'base_url' => "http://p{$n}.test", 'username' => 'u', 'password' => 'p',
            'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    private function account(Panel $panel, string $externalId, array $attrs = []): Account
    {
        return Account::create(array_merge([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'panel_id' => $panel->id,
            'order_id' => $this->order->id, 'external_id' => $externalId, 'data_limit_gb' => 50,
            'expires_at' => now()->addDays(20), 'status' => 'active',
        ], $attrs));
    }

    private function sync(Panel $panel, int $limit = 500): void
    {
        (new SyncPanelAccountsJob($panel->id, $limit))->handle(app(PanelAdapterFactory::class));
    }

    // ── 3x-ui: «record not found» is an answer ───────────────────────────────

    /** 3x-ui's inbound list, holding the given client emails. */
    private function inbounds(array $emails): array
    {
        return ['success' => true, 'msg' => '', 'obj' => [[
            'id' => 1, 'remark' => 'in', 'protocol' => 'vless', 'enable' => true,
            'settings' => json_encode(['clients' => array_map(fn ($e) => ['email' => $e, 'id' => "uuid-{$e}", 'subId' => "s{$e}"], $emails)]),
            'clientStats' => array_map(fn ($e) => [
                'email' => $e, 'up' => 1, 'down' => 2, 'total' => 0,
                'expiryTime' => now()->addDays(20)->getTimestamp() * 1000, 'enable' => true,
            ], $emails),
        ]]];
    }

    /**
     * One dynamic fake (Http::fake merges stubs): the list, and the panel's REAL answer to a read of
     * a client it does not have — HTTP 200, `success: false`, GORM's «record not found».
     */
    private function fakeThreeXui(array $knows, string $missingMsg = 'Obtain (record not found)', int $missingStatus = 200): void
    {
        Http::fake(function ($request) use ($knows, $missingMsg, $missingStatus) {
            $url = $request->url();
            if (str_contains($url, '/panel/api/inbounds/list')) {
                return Http::response($this->inbounds($knows));
            }
            if (str_contains($url, '/panel/api/clients/get/')) {
                return Http::response(['success' => false, 'msg' => $missingMsg, 'obj' => null], $missingStatus);
            }

            return Http::response(['success' => true, 'msg' => '', 'obj' => []]);
        });
    }

    public function test_three_x_ui_record_not_found_is_an_absence_not_an_unreadable_read(): void
    {
        $this->fakeThreeXui(['alive']);
        $adapter = new ThreeXuiAdapter($this->shop('3x-ui'));

        $results = $adapter->getAccounts(['alive', 'ghost']);

        $this->assertArrayHasKey('alive', $results);
        $this->assertArrayNotHasKey('ghost', $results);
        $this->assertSame([], $adapter->unreadable(), '«record not found» is the panel answering, not failing');
    }

    public function test_a_client_deleted_on_three_x_ui_is_detected_as_vanished(): void
    {
        $panel = $this->shop('3x-ui');
        $this->account($panel, 'alive');
        $ghost = $this->account($panel, 'ghost');
        $this->fakeThreeXui(['alive']);

        for ($i = 0; $i < Account::VANISHED_STRIKES; $i++) {
            $this->sync($panel);
        }

        $this->assertTrue($ghost->fresh()->hasVanished());
    }

    /** Any OTHER `success: false` is still no answer — the fix must not turn refusals into deletions. */
    public function test_a_three_x_ui_refusal_that_is_not_record_not_found_stays_unreadable(): void
    {
        $this->fakeThreeXui(['alive'], 'Obtain (database is locked)');
        $adapter = new ThreeXuiAdapter($this->shop('3x-ui'));

        $adapter->getAccounts(['alive', 'ghost']);

        $this->assertSame(['ghost'], $adapter->unreadable());
    }

    // ── A page of absences, in a run that proves the panel is answering ──────

    /** A Marzban-shaped panel knowing exactly these usernames; everything else answers 404. */
    private function fakeMarzban(array $knows): void
    {
        Http::fake(fn ($request) => str_contains($request->url(), '/api/users')
            ? Http::response(['users' => array_map(fn (string $u) => [
                'username' => $u, 'status' => 'active', 'used_traffic' => 5, 'data_limit' => 0,
                'expire' => now()->addDays(20)->getTimestamp(), 'links' => [],
            ], $knows), 'total' => count($knows)])
            : Http::response(['detail' => 'User not found'], 404));
    }

    /**
     * The ShekafNet shape, scaled down: ghosts that never synced (so they head the first page every
     * run) and real accounts behind them. The first page describes nobody; the second, in the same
     * run, reads the real ones fine — so the panel is demonstrably answering and the ghosts' page is
     * a genuine absence.
     */
    public function test_an_all_missing_page_counts_when_the_same_run_reads_real_accounts(): void
    {
        $panel = $this->shop('marzban');
        $ghosts = [];
        for ($i = 0; $i < 8; $i++) {
            $ghosts[] = $this->account($panel, "ghost{$i}", ['expires_at' => null, 'last_sync_at' => null]);
        }
        $real = [];
        for ($i = 0; $i < 3; $i++) {
            $real[] = "real{$i}";
            $this->account($panel, "real{$i}", ['last_sync_at' => now()->subHour()]);
        }
        $this->fakeMarzban($real);

        $this->sync($panel, 8);   // page 1 = exactly the eight ghosts; page 2 = the real three

        foreach ($ghosts as $ghost) {
            $this->assertSame(1, (int) $ghost->fresh()->missing_strikes, "{$ghost->external_id} must be counted");
        }
        $this->assertSame(0, Account::where('panel_id', $panel->id)->where('external_id', 'like', 'real%')
            ->where('missing_strikes', '>', 0)->count());

        $this->sync($panel, 8);
        $this->sync($panel, 8);

        foreach ($ghosts as $ghost) {
            $this->assertTrue($ghost->fresh()->hasVanished(), "{$ghost->external_id} is not on the panel");
        }
    }

    /** …and the protection still holds for a panel that answers about NOBODY in the whole run. */
    public function test_a_run_that_describes_nobody_still_accuses_nobody(): void
    {
        $panel = $this->shop('marzban');
        for ($i = 0; $i < 12; $i++) {
            $this->account($panel, "u{$i}", ['last_sync_at' => $i < 8 ? null : now()->subHour()]);
        }
        $this->fakeMarzban([]);   // a dead token / a list that comes back empty

        for ($i = 0; $i < 4; $i++) {
            $this->sync($panel, 8);
        }

        $this->assertSame(0, Account::where('panel_id', $panel->id)->where('missing_strikes', '>', 0)->count());
    }

    /**
     * Accounts the panel keeps not knowing must not hold the head of the queue: they never get a
     * fresh last_sync_at, so by that alone they would lead every page of every run for ever. Once
     * struck they go to the back, and the live accounts behind them are reached first.
     */
    public function test_a_never_found_account_does_not_starve_the_rest(): void
    {
        $panel = $this->shop('marzban');
        for ($i = 0; $i < 3; $i++) {
            $this->account($panel, "ghost{$i}", ['last_sync_at' => null, 'missing_strikes' => 1, 'missing_since' => now()->subHour()]);
        }
        $live = $this->account($panel, 'live', ['last_sync_at' => now()->subDay(), 'used_traffic_bytes' => 0]);
        $this->fakeMarzban(['live']);

        // A run that reaches ONE page of three — what a slow panel's time budget, or a bulk read
        // failing on the second page, leaves. Which three it reaches is the whole question.
        $onePageOnly = new class extends PanelAdapterFactory
        {
            public function make(Panel $panel): PanelAdapter
            {
                return new class($panel) extends MarzbanAdapter
                {
                    private int $reads = 0;

                    public function getAccounts(array $externalIds): array
                    {
                        if (++$this->reads > 1) {
                            throw new RuntimeException('the run ran out of budget');
                        }

                        return parent::getAccounts($externalIds);
                    }
                };
            }
        };
        Exceptions::fake();
        (new SyncPanelAccountsJob($panel->id, 3))->handle($onePageOnly);

        $this->assertSame(5, (int) $live->fresh()->used_traffic_bytes, 'the live account was starved by the ghosts');
    }

    /** The operator's read-only view of the same question: lists the ghosts, changes nothing. */
    public function test_the_orphan_report_lists_ghosts_and_writes_nothing(): void
    {
        $panel = $this->shop('marzban');
        $ghost = $this->account($panel, 'ghost', ['expires_at' => null, 'meta' => ['unverified_import' => true]]);
        $this->account($panel, 'real');
        $this->fakeMarzban(['real']);

        $this->artisan('bot:panel-orphans', ['panel' => $panel->id])
            ->expectsOutputToContain('on the panel 1, NOT on the panel 1, could not be read 0')
            ->assertSuccessful();

        $this->assertSame(0, (int) $ghost->fresh()->missing_strikes, 'a report, not a sweep');
        $this->assertNull($ghost->fresh()->last_sync_at);
        $this->assertSame(0, collect(Http::recorded())->filter(fn ($c) => $c[0]->method() !== 'GET')->count(), 'reads only');
    }

    // ── Imports the panel has to confirm ─────────────────────────────────────

    /** The first read that finds an imported service takes its «not yet confirmed» mark off. */
    public function test_a_read_confirms_an_import(): void
    {
        $panel = $this->shop('marzban');
        $account = $this->account($panel, 'imported', ['expires_at' => null, 'meta' => ['unverified_import' => true, 'wizsky' => ['service' => '7']]]);
        $this->fakeMarzban(['imported']);

        $this->sync($panel);

        $meta = $account->fresh()->meta;
        $this->assertArrayNotHasKey('unverified_import', $meta);
        $this->assertSame('7', $meta['wizsky']['service'], 'only the mark comes off');
        $this->assertNotNull($account->fresh()->expires_at, 'and the panel\'s real expiry is filled in');
    }

    /**
     * A migration's ghosts are told to the seller ONCE, as a batch — not as one «👻» alert per
     * service, which for 531 imports would be 531 messages in one pass.
     */
    public function test_imports_the_panel_never_held_are_reported_in_one_notice(): void
    {
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);

        try {
            $panel = $this->shop('marzban');
            for ($i = 0; $i < 12; $i++) {
                $this->account($panel, "ghost{$i}", ['expires_at' => null, 'meta' => ['unverified_import' => true]]);
            }
            $this->account($panel, 'real', ['last_sync_at' => now()->subHour()]);
            $this->fakeMarzban(['real']);

            for ($i = 0; $i < Account::VANISHED_STRIKES; $i++) {
                $this->sync($panel);
            }

            $ghostNotices = collect($bot->getRequestHistory())
                ->map(fn ($call) => isset($call['request']) ? (TelegramRequests::decode($call['request'])['text'] ?? '') : '')
                ->filter(fn (string $text) => str_contains($text, '👻'))
                ->values();

            $this->assertCount(1, $ghostNotices, 'one notice for the batch, not twelve');
            $this->assertStringContainsString('12', $ghostNotices[0]);
            $this->assertSame(12, Account::where('panel_id', $panel->id)->where('missing_strikes', '>=', Account::VANISHED_STRIKES)->count());
        } finally {
            BotFactory::fakeUsing(null);
        }
    }

    /**
     * The 531 on ShekafNet were imported BEFORE `unverified_import` existed, so they carry no mark.
     * What they do carry is a last_sync_at that was never set: the panel never once confirmed them
     * either, and the first run after deploy must not send the seller one «👻» alert per service.
     */
    public function test_never_synced_accounts_from_before_the_mark_are_batched_too(): void
    {
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);

        try {
            $panel = $this->shop('marzban');
            for ($i = 0; $i < 12; $i++) {
                $this->account($panel, "old{$i}", ['expires_at' => null, 'last_sync_at' => null]);
            }
            $this->account($panel, 'real', ['last_sync_at' => now()->subHour()]);
            $this->fakeMarzban(['real']);

            for ($i = 0; $i < Account::VANISHED_STRIKES; $i++) {
                $this->sync($panel);
            }

            $ghostNotices = collect($bot->getRequestHistory())
                ->map(fn ($call) => isset($call['request']) ? (TelegramRequests::decode($call['request'])['text'] ?? '') : '')
                ->filter(fn (string $text) => str_contains($text, '👻'))
                ->values();

            $this->assertCount(1, $ghostNotices, 'one notice for the batch, not twelve');
        } finally {
            BotFactory::fakeUsing(null);
        }
    }
}
