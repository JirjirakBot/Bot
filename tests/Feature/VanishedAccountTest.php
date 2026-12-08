<?php

namespace Tests\Feature;

use App\Jobs\SyncPanelAccountsJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Noticing when a service has disappeared from its panel.
 *
 * The sweep used to `continue` past an account the panel did not mention, so one deleted directly on
 * the panel stayed «active» in the bot for ever — and auto-renew kept charging the customer's wallet
 * every cycle for a provisioning job that could only ever fail.
 *
 * The interesting tests here are the ones about NOT concluding. «The panel did not mention it» and
 * «it is gone» are different statements, and a bulk read that half-failed makes every account on the
 * page look absent — so a detector that trusted one pass would mark a whole panel's customers as
 * deleted from a single bad response.
 */
class VanishedAccountTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    /** @return array{0:Tenant,1:Panel,2:Account} */
    private function world(): array
    {
        $n = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'S', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'branding' => ['admin_ids' => [900]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => "http://p{$n}.test", 'username' => 'u', 'password' => 'p',
            // A token, so the adapter does not try to log in against a URL the fake never stubs.
            'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => (string) $n, 'sale_enabled' => true,
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 6000 + $n, 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => "u{$n}", 'data_limit_gb' => 50,
            'expires_at' => now()->addDays(20), 'status' => 'active',
        ]);

        return [$tenant, $panel, $account];
    }

    /** Usernames the fake panel will admit to knowing. Flipped mid-test, hence the property. */
    private array $panelKnows = [];

    /**
     * One dynamic fake for the whole test, because `Http::fake()` MERGES stubs rather than replacing
     * them — calling it twice leaves the first stub matching first, so a test that «changes» the
     * panel's answer silently keeps the old one. (That cost an hour; it is not a product bug.)
     */
    private function fakePanel(): void
    {
        Http::fake(fn ($request) => str_contains($request->url(), '/api/users')
            ? Http::response(['users' => array_map(fn (string $u) => [
                'username' => $u, 'status' => 'active', 'used_traffic' => 5, 'data_limit' => 0,
                'expire' => now()->addDays(20)->getTimestamp(), 'links' => [],
            ], $this->panelKnows)])
            : Http::response(['detail' => 'Not Found'], 404));
    }

    /** The panel answers, and simply does not include our account. */
    private function panelKnowsNobody(): void
    {
        $this->panelKnows = ['somebody-else'];
        $this->fakePanel();
    }

    /**
     * The panel cannot answer about our account at all.
     *
     * The list comes back without it (so the per-account fallback runs) and that read fails with
     * something that is NOT «no such user» — a 500 here, but a dead token's 401, a permission's 403,
     * a proxy timeout or a route the install does not serve are all the same shape. None of them is
     * evidence about whether the service exists.
     */
    private function panelCannotAnswer(int $status = 500): void
    {
        $this->panelKnows = ['somebody-else'];
        Http::fake(fn ($request) => str_contains($request->url(), '/api/users')
            ? Http::response(['users' => array_map(fn (string $u) => [
                'username' => $u, 'status' => 'active', 'used_traffic' => 5, 'data_limit' => 0,
                'expire' => now()->addDays(20)->getTimestamp(), 'links' => [],
            ], $this->panelKnows)])
            : Http::response(['detail' => 'upstream is unwell'], $status));
    }

    private function sync(Panel $panel): void
    {
        (new SyncPanelAccountsJob($panel->id))->handle(app(PanelAdapterFactory::class));
    }

    // ── Not concluding ──────────────────────────────────────────────────

    public function test_one_absence_is_not_a_conclusion(): void
    {
        [, $panel, $account] = $this->world();
        $this->panelKnowsNobody();

        $this->sync($panel);

        $this->assertSame(1, (int) $account->fresh()->missing_strikes);
        $this->assertFalse($account->fresh()->hasVanished(), 'one pass must never conclude');
    }

    /**
     * A read that FAILED is not an absence, however many times it fails.
     *
     * This is the one the seller caught: «سرویسی از روی پنل ناپدید شده» about a service they could
     * see in the panel — «این داخل پنل هستش». The bulk read did not describe the account, the
     * per-account fallback then failed, and a failed read was left out of the result, which is
     * byte-for-byte what a deleted account looks like. Three passes of a routing fault and the shop
     * is told the customer's service is gone and auto-renew is stopped for it.
     *
     * @param  int  $status  every non-404 refusal is the same fact: no answer
     */
    #[DataProvider('noAnswerStatuses')]
    public function test_a_read_that_failed_is_never_counted_as_an_absence(int $status): void
    {
        [, $panel, $account] = $this->world();
        $this->panelCannotAnswer($status);

        for ($i = 0; $i < 5; $i++) {
            $this->sync($panel);
        }

        $account->refresh();
        $this->assertSame(0, (int) $account->missing_strikes, "HTTP {$status} says nothing about the account");
        $this->assertFalse($account->hasVanished());
        $this->assertNull($account->missing_since);
    }

    /** @return list<array{0:int}> */
    public static function noAnswerStatuses(): array
    {
        return [
            'server error' => [500],
            'bad gateway from a proxy' => [502],
            'dead token' => [401],
            'a permission the token lacks' => [403],
            'a route this install does not serve' => [405],
        ];
    }

    /**
     * And the counterpart, so the fix above cannot have simply switched detection off: a 404 IS an
     * answer, and the account really is gone.
     */
    public function test_a_not_found_is_still_an_answer_and_still_counts(): void
    {
        [, $panel, $account] = $this->world();
        $this->panelCannotAnswer(404);

        $this->sync($panel);

        $this->assertSame(1, (int) $account->fresh()->missing_strikes);
    }

    public function test_three_consecutive_absences_do_conclude(): void
    {
        [, $panel, $account] = $this->world();
        $this->panelKnowsNobody();

        for ($i = 0; $i < 3; $i++) {
            $this->sync($panel);
        }

        $account->refresh();
        $this->assertSame(3, (int) $account->missing_strikes);
        $this->assertTrue($account->hasVanished());
        $this->assertNotNull($account->missing_since);
    }

    /** «In a row» has to mean in a row, so being seen resets rather than decrements. */
    public function test_being_seen_again_clears_the_count_entirely(): void
    {
        [, $panel, $account] = $this->world();
        $this->panelKnowsNobody();
        $this->sync($panel);
        $this->sync($panel);
        $this->assertSame(2, (int) $account->fresh()->missing_strikes);

        $this->panelKnows = [$account->external_id];
        $this->sync($panel);

        $account->refresh();
        $this->assertSame(0, (int) $account->missing_strikes);
        $this->assertNull($account->missing_since);
    }

    /**
     * The one that matters most: a read that described NOBODY is a fault, not a page of deletions.
     *
     * Without this guard a dead token or a proxy in the way would mark every customer on the panel
     * as vanished — and stop all their renewals — from a single bad response.
     */
    public function test_a_read_that_describes_nobody_accuses_nobody(): void
    {
        [$tenant, $panel, $account] = $this->world();

        // A page big enough that «they all vanished at once» is not a real explanation — which is
        // the case the guard exists for. A dead token looks exactly like this.
        for ($i = 0; $i < 8; $i++) {
            Account::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $account->bot_user_id,
                'panel_id' => $panel->id, 'order_id' => $account->order_id,
                'external_id' => "extra{$i}", 'expires_at' => now()->addDays(20), 'status' => 'active',
            ]);
        }

        $this->panelKnows = [];   // the panel describes nobody at all
        $this->fakePanel();

        $this->sync($panel);
        $this->sync($panel);
        $this->sync($panel);

        $this->assertSame(0, (int) $account->fresh()->missing_strikes, 'a fault must not accuse anybody');
        $this->assertSame(
            0,
            Account::where('panel_id', $panel->id)->where('missing_strikes', '>', 0)->count(),
            'not one of them may be accused',
        );
    }

    // ── What follows from concluding ────────────────────────────────────

    /**
     * An account auto-renew would otherwise pick up: due inside the window, opted in, on a real plan
     * with a funded wallet. The control below proves this fixture DOES renew without the flag, so
     * the guard is what stops it rather than some unrelated precondition.
     */
    private function renewable(Tenant $tenant, Account $account): Account
    {
        $category = Category::firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'c'],
            ['is_visible' => true, 'default_duration_days' => 30, 'sort_order' => 0],
        );
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 150000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $account->order->forceFill(['plan_id' => $plan->id])->save();
        $account->forceFill(['expires_at' => now()->addHours(6), 'meta' => ['auto_renew' => true]])->save();
        $account->botUser->forceFill(['wallet_balance' => 5_000_000])->save();

        return $account->fresh();
    }

    /**
     * The control. Without it, the guard test below could pass because the fixture was never
     * renewable in the first place — which is exactly what it did on the first attempt.
     */
    public function test_the_fixture_really_would_be_auto_renewed(): void
    {
        [$tenant, , $account] = $this->world();
        $this->renewable($tenant, $account);

        $this->artisan('bot:auto-renew')->assertSuccessful();

        $this->assertLessThan(
            5_000_000,
            (int) $account->botUser->fresh()->wallet_balance,
            'the fixture must be renewable, or the guard test below proves nothing',
        );
    }

    /** The money hole: renewing a service that does not exist debits a wallet for nothing. */
    public function test_a_vanished_service_is_never_auto_renewed(): void
    {
        [$tenant, , $account] = $this->world();
        $this->renewable($tenant, $account);
        $account->forceFill([
            'missing_strikes' => Account::VANISHED_STRIKES,
            'missing_since' => now()->subDay(),
        ])->save();

        $this->artisan('bot:auto-renew')->assertSuccessful();

        $this->assertSame(5_000_000, (int) $account->botUser->fresh()->wallet_balance, 'the wallet must not be touched');
    }

        /** An account with no external id cannot be looked up, so its absence proves nothing. */
    public function test_an_account_with_no_panel_id_is_not_accused(): void
    {
        [, $panel, $account] = $this->world();
        $account->forceFill(['external_id' => ''])->save();
        $this->panelKnowsNobody();

        $this->sync($panel);

        $this->assertSame(0, (int) $account->fresh()->missing_strikes);
    }
}
