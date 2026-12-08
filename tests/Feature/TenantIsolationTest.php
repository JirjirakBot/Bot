<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\TestCase;

/**
 * Tenant isolation (F4).
 *
 * Customer data was kept apart by 482 hand-written `where('tenant_id', …)` clauses, most of them
 * inside one 16k-line file. Forgetting one shows a shop its neighbour's customers, orders or wallet
 * balances — the single defect class that would end a multi-tenant install — so it should not
 * depend on remembering.
 *
 * Three properties are asserted here, and all three have teeth:
 *
 *  1. **Unbound means unfiltered.** Crons, queue jobs, Filament and the reseller API span
 *     tenants by design. A scope that filtered them to nothing would turn every scheduled task into
 *     a silent no-op — quieter, and worse, than the leak it guards against.
 *  2. **Catalog models stay unscoped.** A reseller sub-bot reads its PARENT's plans, panels,
 *     locations and categories. Scoping those to the current tenant empties every reseller's
 *     storefront, so the split between scoped and exempt is pinned down table by table.
 *  3. **The context cannot outlive its request.** Under Octane the worker survives between
 *     requests; a tenant left behind in a static would be picked up by the NEXT tenant's webhook.
 */
class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Tables that carry `tenant_id` but must NOT be auto-scoped, each with the reason.
     *
     * Every entry here is a deliberate decision, not an oversight. Anything that grows a
     * `tenant_id` later and belongs to a customer will fail the audit test below until it is either
     * scoped or listed — which is the point.
     */
    private const EXEMPT = [
        // Catalog + pricing: read through OfferCode::source(), which resolves to the PARENT seller
        // for a reseller sub-bot. `tenant_id = current` is simply the wrong rule for these.
        'categories' => 'sub-bot reads parent catalog via source()',
        'plans' => 'sub-bot reads parent catalog via source()',
        'topup_tiers' => 'a sub-bot prices extra volume/days with the parent shop\'s brackets (the price code reads the parent via the catalog source)',
        // A plan's/category's FAQ, tip and warning cards travel with the parent's plans into a sub-bot.
        'info_blocks' => 'catalog content shown with the parent\'s plans via source()',
        'locations' => 'sub-bot reads parent catalog via source()',
        'panels' => 'sub-bot reads parent panels via source()',
        // A route between two of the parent's panels governs a reseller's customers too, so it is
        // read under source() exactly like the panels it joins (TransferRules::from).
        'panel_transfer_rules' => 'routes between parent panels, read via source()',
        'price_tiers' => 'pricing config, resolved per source tenant',
        // The parent's reseller price list, read through a reseller row from the sub-bot side too.
        'reseller_levels' => 'parent pricing config, read via the reseller row from either side',
        'manual_configs' => 'pool is keyed by plan_id, and the plan belongs to the parent',
        // Same argument as manual_configs, one table along: a binding is addressed through its
        // plan, and the plan a reseller sub-bot sells is its PARENT's. Scoping it would empty the
        // routing table for every product a reseller shows, so the plan carries the isolation and
        // every query here goes through plan_id.
        'discount_codes' => 'applyDiscount() resolves codes against source()',
        'gift_codes' => 'redeemed against source() — see GiftCode::where(tenant_id, $src->id)',
        'payment_cashback_rules' => 'cashback config, resolved per source tenant',
        'user_groups' => 'grouping/pricing config rather than customer-owned data',
        'scheduled_broadcasts' => 'driven by a cron with no bound tenant',
        // Crosses the boundary by definition: a reseller record links a parent seller to a
        // sub-tenant, and is queried from both sides (parent_tenant_id AND tenant_id).
        'resellers' => 'links parent seller ↔ sub-tenant; queried from both sides',
    ];

    // ── the audit ───────────────────────────────────────────────────────

    public function test_every_tenant_owned_table_is_either_scoped_or_explicitly_exempted(): void
    {
        $unaccounted = [];

        foreach ($this->modelsByTable() as $table => $class) {
            $scoped = in_array(BelongsToTenant::class, class_uses_recursive($class), true);
            $exempt = array_key_exists($table, self::EXEMPT);

            if ($scoped && $exempt) {
                $this->fail("[{$table}] is both scoped and exempted — decide which.");
            }
            if (! $scoped && ! $exempt) {
                $unaccounted[] = "{$table} ({$class})";
            }
        }

        $this->assertSame([], $unaccounted, "These tenant-owned tables are neither scoped nor exempted:\n  ".
            implode("\n  ", $unaccounted)."\nAdd BelongsToTenant, or list the table in self::EXEMPT with a reason.");
    }

    public function test_the_exempt_list_has_no_stale_entries(): void
    {
        // An exemption for a table that no longer exists is a reason nobody will re-examine.
        $tables = array_keys($this->modelsByTable());

        foreach (array_keys(self::EXEMPT) as $table) {
            $this->assertContains($table, $tables, "[{$table}] is exempted but has no model with a tenant_id column.");
        }
    }

    /** @return array<string,class-string> table => model, for every model with a tenant_id column */
    private function modelsByTable(): array
    {
        $out = [];

        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }
            $table = (new $class)->getTable();
            if (Schema::hasColumn($table, 'tenant_id')) {
                $out[$table] = $class;
            }
        }

        return $out;
    }

    // ── unbound means unfiltered ────────────────────────────────────────

    public function test_with_no_bound_tenant_nothing_is_filtered(): void
    {
        [$a, $b] = [$this->shop('a'), $this->shop('b')];
        $this->customer($a, 111);
        $this->customer($b, 222);

        // This is what every cron, queue job and Filament page relies on.
        $this->assertNull(TenantContext::current());
        $this->assertSame(2, BotUser::count());
    }

    // ── bound means isolated ────────────────────────────────────────────

    public function test_a_bound_tenant_hides_its_neighbours_rows_even_without_a_where_clause(): void
    {
        [$a, $b] = [$this->shop('a'), $this->shop('b')];
        $this->customer($a, 111);
        $this->customer($b, 222);

        TenantContext::for($a, function () {
            // Deliberately NO where('tenant_id') — this is the forgotten clause the scope exists for.
            $this->assertSame(1, BotUser::count());
            $this->assertSame(111, (int) BotUser::first()->telegram_id);
            $this->assertNull(BotUser::where('telegram_id', 222)->first());
        });

        TenantContext::for($b, function () {
            $this->assertSame(222, (int) BotUser::first()->telegram_id);
        });
    }

    public function test_a_neighbours_row_cannot_be_reached_by_its_primary_key_either(): void
    {
        [$a, $b] = [$this->shop('a'), $this->shop('b')];
        $mine = $this->customer($a, 111);
        $theirs = $this->customer($b, 222);

        TenantContext::for($a, function () use ($mine, $theirs) {
            // An id arriving in a callback payload is attacker-controlled; find() must not honour it.
            $this->assertNotNull(BotUser::find($mine->id));
            $this->assertNull(BotUser::find($theirs->id));
        });
    }

    public function test_money_and_service_tables_are_isolated_too(): void
    {
        [$a, $b] = [$this->shop('a'), $this->shop('b')];
        $mine = $this->customer($a, 111);
        $theirs = $this->customer($b, 222);

        WalletTransaction::create(['tenant_id' => $a->id, 'bot_user_id' => $mine->id, 'type' => 'topup', 'amount' => 100, 'balance_after' => 100]);
        WalletTransaction::create(['tenant_id' => $b->id, 'bot_user_id' => $theirs->id, 'type' => 'topup', 'amount' => 900, 'balance_after' => 900]);

        TenantContext::for($a, function () {
            $this->assertSame(1, WalletTransaction::count());
            $this->assertSame(100, (int) WalletTransaction::sum('amount'));
        });
    }

    // ── writes ──────────────────────────────────────────────────────────

    public function test_a_create_inside_a_context_is_stamped_with_that_tenant(): void
    {
        $a = $this->shop('a');

        $user = TenantContext::for($a, fn () => BotUser::create(['telegram_id' => 777, 'first_name' => 'X']));

        $this->assertSame($a->id, (int) $user->tenant_id);
    }

    public function test_an_explicit_tenant_id_is_never_overwritten(): void
    {
        // Cross-tenant writes are legitimate in places (a parent acting on a sub-tenant's row), so
        // the stamp only fills a blank — it must not silently redirect a deliberate one.
        [$a, $b] = [$this->shop('a'), $this->shop('b')];

        $user = TenantContext::for($a, fn () => BotUser::create([
            'tenant_id' => $b->id, 'telegram_id' => 888, 'first_name' => 'X',
        ]));

        $this->assertSame($b->id, (int) $user->tenant_id);
    }

    // ── the escape hatch ────────────────────────────────────────────────

    public function test_across_tenants_reaches_past_the_scope_when_that_is_the_intent(): void
    {
        [$a, $b] = [$this->shop('a'), $this->shop('b')];
        $this->customer($a, 111);
        $this->customer($b, 222);

        TenantContext::for($a, function () {
            $this->assertSame(1, BotUser::count());
            $this->assertSame(2, BotUser::acrossTenants()->count());
        });
    }

    // ── the Octane property ─────────────────────────────────────────────

    public function test_the_context_is_restored_even_when_the_body_throws(): void
    {
        // The whole reason the only setter takes a callback. A tenant left behind in a static after
        // a failed webhook would be picked up by the NEXT tenant's request in the same worker.
        $a = $this->shop('a');

        try {
            TenantContext::for($a, fn () => throw new RuntimeException('handler blew up'));
        } catch (RuntimeException) {
            // expected
        }

        $this->assertNull(TenantContext::current(), 'A crashed request must not leak its tenant.');
    }

    public function test_nested_contexts_restore_the_outer_tenant(): void
    {
        [$a, $b] = [$this->shop('a'), $this->shop('b')];

        TenantContext::for($a, function () use ($a, $b) {
            TenantContext::for($b, fn () => $this->assertSame($b->id, TenantContext::currentId()));
            $this->assertSame($a->id, TenantContext::currentId());
        });

        $this->assertNull(TenantContext::current());
    }

    // ── the reseller trap ───────────────────────────────────────────────

    public function test_a_reseller_sub_bot_still_sees_its_parents_catalog(): void
    {
        // The failure this guards against is total: scope the catalog and every reseller's
        // storefront is empty, with no error to point at.
        $parent = $this->shop('owner');
        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '9:T', 'bot_username' => 'subbot',
            'parent_tenant_id' => $parent->id, 'branding' => ['name' => 'Sub'],
        ]);

        $panel = Panel::create([
            'tenant_id' => $parent->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $category = Category::create(['tenant_id' => $parent->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $parent->id, 'category_id' => $category->id, 'name' => 'P1', 'duration_days' => 30,
            'data_limit_gb' => 50, 'protocols' => ['vless'], 'price_retail' => 1000,
            'visibility' => 'public', 'is_active' => true,
        ]);
        Location::create([
            'tenant_id' => $parent->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);

        TenantContext::for($sub, function () use ($parent, $plan) {
            $this->assertSame(1, $parent->plans()->count(), 'Sub-bot lost the parent catalog.');
            $this->assertSame(1, $parent->categories()->count());
            $this->assertSame(1, $parent->locations()->count());
            $this->assertSame(1, $parent->panels()->count());
            $this->assertNotNull(Plan::find($plan->id));
        });
    }

    // ── the deliberate cross-tenant reads ───────────────────────────────
    //
    // Four places read across the tenant family ON PURPOSE, and the scope would have narrowed every
    // one of them back to the current tenant — silently, with no error to notice. They are pinned
    // here because the rest of the suite drives handlers with no bound context, so nothing else in
    // 863 tests would have caught the regression.

    public function test_the_free_trial_stays_once_per_person_across_the_whole_tenant_family(): void
    {
        // The money leak. Narrowed to one sub-bot, one person collects a free trial from the parent
        // AND from every reseller — the exact farming hole the family-wide check exists to close.
        $parent = $this->shop('owner');
        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '9:T', 'bot_username' => 'subbot',
            'parent_tenant_id' => $parent->id, 'branding' => ['name' => 'Sub'],
        ]);

        // Same human, already took their trial on the parent's bot.
        BotUser::create([
            'tenant_id' => $parent->id, 'telegram_id' => 4242, 'first_name' => 'C',
            'meta' => ['trial_used' => true],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 4242, 'first_name' => 'C']);

        $familyIds = array_merge([$parent->id], $parent->children()->pluck('id')->all());

        // Inside the SUB-bot's context, exactly as a real webhook would run it.
        TenantContext::for($sub, function () use ($familyIds) {
            $used = BotUser::acrossTenants()->whereIn('tenant_id', $familyIds)
                ->where('telegram_id', 4242)
                ->get()
                ->contains(fn (BotUser $u) => (bool) ($u->meta['trial_used'] ?? false));

            $this->assertTrue($used, 'Trial farming is reopened: the family-wide check was scoped away.');

            // And this is what it would have said without the escape hatch.
            $scoped = BotUser::whereIn('tenant_id', $familyIds)
                ->where('telegram_id', 4242)
                ->get()
                ->contains(fn (BotUser $u) => (bool) ($u->meta['trial_used'] ?? false));

            $this->assertFalse($scoped, 'Scope no longer narrows — this test has stopped proving anything.');
        });
    }

    public function test_reseller_statistics_still_see_the_sub_bots_activity_from_the_owners_bot(): void
    {
        // Read from the OWNER's context about a reseller's SUB-tenant. Scoped, every reseller reports
        // zero customers and zero sales — a stats screen that is wrong rather than broken.
        $parent = $this->shop('owner');
        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '9:T', 'bot_username' => 'subbot',
            'parent_tenant_id' => $parent->id, 'branding' => ['name' => 'Sub'],
        ]);
        $customer = $this->customer($sub, 333);
        Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'paid', 'amount' => 5000, 'currency' => 'IRT', 'meta' => [],
        ]);

        TenantContext::for($parent, function () use ($sub) {
            $this->assertSame(1, BotUser::acrossTenants()->where('tenant_id', $sub->id)->count());
            $this->assertSame(5000, (int) Order::acrossTenants()->where('tenant_id', $sub->id)->sum('amount'));

            // Without the hatch:
            $this->assertSame(0, BotUser::where('tenant_id', $sub->id)->count());
        });
    }

    public function test_no_handler_reads_a_scoped_model_across_tenants_without_the_escape_hatch(): void
    {
        // A source guard, so the next family-wide or sub-tenant read added to the bot layer cannot
        // quietly go through the scope. Only BotHandlers is checked: services and jobs run with no
        // bound tenant, where the scope is inert by design.
        $scoped = ['BotUser', 'Account', 'Order', 'Payment', 'WalletTransaction', 'Ticket',
            'Feedback', 'AuditLog',
            'PaymentCashbackRedemption'];

        $source = $this->botSource();
        $offenders = [];

        foreach ($this->botSourceFiles() as $file) {
            $source = file_get_contents($file);
            foreach (preg_split('/\R/', $source) as $i => $line) {
                foreach ($scoped as $model) {
                    // A family-wide `whereIn('tenant_id', …)`, or a `where('tenant_id', $x)` where
                    // $x is not one of the expressions that always denote the CURRENT tenant:
                    // $tenant->id / $t->id / $this->tenant->id / $tid, and $user->tenant_id (the
                    // acting customer, resolved from the current tenant — a same-tenant re-read).
                    // $context->tenant->id is the Screen-kernel spelling of the first: BotContext is
                    // built from the update being handled and holds nothing else.
                    // Anything else — $r->tenant_id, $sub->id, $order->tenant_id — is flagged.
                    $crossTenant = preg_match("/{$model}::whereIn\('tenant_id'/", $line)
                        || preg_match("/{$model}::where\('tenant_id',\s*\\\$(?!tenant->id|t->id|this->tenant->id|context->tenant->id|tid\b|user->tenant_id)/", $line);

                    if ($crossTenant && ! str_contains($line, 'acrossTenants')) {
                        $offenders[] = basename($file).':'.($i + 1).' — '.trim($line);
                    }
                }
            }
        }

        $this->assertSame([], $offenders, "Cross-tenant read of a scoped model without acrossTenants():\n  ".
            implode("\n  ", $offenders));
    }

    // ── end to end, through the real webhook route ──────────────────────

    public function test_the_webhook_binds_the_tenant_and_releases_it(): void
    {
        // The suite drives handlers directly almost everywhere, so this is the only place that
        // proves the chain route → context → scope → handler is actually wired together.
        $captured = null;
        BotFactory::fakeUsing(function () use (&$captured) {
            return $captured = Nutgram::fake();
        });

        $a = $this->shop('a', secret: 'sec-a');
        $b = $this->shop('b', secret: 'sec-b');
        $this->customer($b, 222);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'sec-a'])
            ->postJson('/bot/webhook/sec-a', [
                'update_id' => 1,
                'message' => [
                    'message_id' => 1, 'date' => time(),
                    'chat' => ['id' => 111, 'type' => 'private'],
                    'from' => ['id' => 111, 'is_bot' => false, 'first_name' => 'Ali'],
                    'text' => '/start',
                ],
            ])->assertNoContent();

        BotFactory::fakeUsing(null);

        // The update was really handled (a customer row for tenant A now exists)…
        $this->assertDatabaseHas('bot_users', ['tenant_id' => $a->id, 'telegram_id' => 111]);
        // …tenant B's customer was untouched…
        $this->assertDatabaseHas('bot_users', ['tenant_id' => $b->id, 'telegram_id' => 222]);
        // …and the context did not survive the request.
        $this->assertNull(TenantContext::current());
    }

    /**
     * Every relationship picker in the seller's own panel is confined to that seller.
     *
     * `/store` authenticates a TenantAdmin through Filament rather than through BindTenantContext,
     * so there is no bound TenantContext and the global scope does nothing there — which is exactly
     * why ScopedToShop::getEloquentQuery() exists. But that only narrows the RESOURCE's own query.
     * A `->relationship()` on a form field or a table filter runs a query of its own, against the
     * whole table, and several of the models it reaches (Plan, Category, Location) deliberately
     * carry no tenant scope at all because a reseller sub-bot has to read its parent's catalogue.
     *
     * The result is a dropdown listing every shop's product names. PlanForm already
     * documents the trap for categories; this makes it impossible to re-introduce quietly, which it
     * was — an order-page plan filter added without the closure did exactly this.
     */
    public function test_no_relationship_picker_in_the_shop_panel_queries_the_whole_install(): void
    {
        $unscoped = [];

        foreach ($this->storePanelFiles() as $file) {
            // Comments stripped first. PlanForm's own explanation of this trap contains the literal
            // «->relationship(», so a raw scan flags the one file that documents the rule.
            $source = $this->withoutComments(file_get_contents($file));
            $offset = 0;

            while (($at = strpos($source, '->relationship(', $offset)) !== false) {
                $offset = $at + 1;

                // The closure is the third argument, so it is within reach of the call itself.
                if (! str_contains(substr($source, $at, 400), 'shopKey()')) {
                    $unscoped[] = basename($file).' @ '.substr_count(substr($source, 0, $at), "\n") + 1;
                }
            }
        }

        $this->assertSame([], $unscoped,
            "A relationship picker here queries the whole table. Pass a closure narrowing it to\n"
            ."shopKey(), as PlanForm does, or the dropdown lists other shops' rows:\n  "
            .implode("\n  ", $unscoped));
    }

    /** PHP source with every comment blanked out, line count preserved. */
    private function withoutComments(string $source): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                // Keep the newlines so the reported line numbers still point at the real line.
                $out .= str_repeat("\n", substr_count($token[1], "\n"));

                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    /** @return list<string> */
    private function storePanelFiles(): array
    {
        $files = [];
        $dir = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Filament/Store')));

        foreach ($dir as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function shop(string $slug, ?string $secret = null): Tenant
    {
        return Tenant::create([
            'slug' => $slug, 'name' => ucfirst($slug), 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:{$slug}", 'bot_username' => "{$slug}bot",
            'webhook_secret' => $secret ?? "sec-{$slug}",
            'branding' => ['name' => ucfirst($slug)],
        ]);
    }

    private function customer(Tenant $tenant, int $telegramId): BotUser
    {
        return BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => $telegramId, 'first_name' => 'C',
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::flush();
        parent::tearDown();
    }
}
