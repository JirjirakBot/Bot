<?php

namespace Tests\Feature;

use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\Provisioning\ProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * A name that comes back identical, and the account it must not hand over.
 *
 * Reported by a seller: «کاربر وقتی که می‌زد خودکار انتخاب بشه نام، نمی‌اومد یه چیز دیگه براش انتخاب
 * کنه و در واقع سرویس قبلی‌شو بهش تحویل می‌داد.» They worked around it by moving their shop off
 * «نام مشتری + آیدی عددی».
 *
 * The shape: under `name_id` with «⏭ رد کردن (نام خودکار)», the generated username is a pure
 * function of the BUYER — their handle, then their Telegram id — so it is byte-identical on every
 * purchase they ever make. `ServiceUsername::forOrder()` deduplicates it against the bot's own
 * `accounts` table, which is right until the panel holds a client the table has forgotten. It does,
 * routinely: every delete path (`ServiceScreen::delete`, `bot:purge`, `bot:cleanup-trials`) deletes
 * the panel account BEST-EFFORT and the local row unconditionally, so one unreachable panel is a
 * client that outlives every record of itself. A shared panel does it too.
 *
 * Then the adapters finished the job. Each one opens `createAccount()` by reading the name back and
 * returning whatever it finds — «idempotent: reuse an existing user on retry» — and
 * `createUnderFreeName()` did the same thing again one round trip later, on the reasoning that «the
 * pre-check said the name was free moments ago, so nothing else can have claimed it». Neither asked
 * WHOSE account it was. The buyer paid, and was handed their own old service: last month's traffic,
 * last month's expiry, and a fresh invoice.
 *
 * So «reuse» now needs a claim, and only the caller can make one. These tests are the two answers it
 * has to get right — adopt this order's own work, never anybody else's.
 */
class RegeneratedNameTest extends TestCase
{
    use RefreshDatabase;

    /** username => the user row the fake panel holds. */
    private array $panelUsers = [];

    /** Every POST /api/user body the adapter sent, in order. */
    private array $created = [];

    /** A panel that answers «already exists» to every name, however free it is. */
    private bool $refusesEverything = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->panelUsers = [];
        $this->created = [];

        Http::fake(function ($request) {
            $url = (string) $request->url();
            $method = strtoupper($request->method());

            if (str_contains($url, '/api/inbounds')) {
                return Http::response(['vless' => [['tag' => 'VLESS_WS', 'tls' => 'tls', 'network' => 'ws']]], 200);
            }

            if ($method === 'POST' && str_contains($url, '/api/user')) {
                $body = $request->data();
                $name = (string) ($body['username'] ?? '');
                $this->created[] = $body;

                if ($this->refusesEverything || isset($this->panelUsers[$name])) {
                    return Http::response(['detail' => 'User already exists'], 409);
                }

                $this->panelUsers[$name] = $this->user($name, (string) ($body['note'] ?? ''));

                return Http::response($this->panelUsers[$name], 200);
            }

            if ($method === 'GET' && str_contains($url, '/api/user/')) {
                $name = rawurldecode(basename(parse_url($url, PHP_URL_PATH) ?: ''));

                return isset($this->panelUsers[$name])
                    ? Http::response($this->panelUsers[$name], 200)
                    : Http::response(['detail' => 'Not Found'], 404);
            }

            return Http::response([], 200);
        });
    }

    public function test_a_client_the_bot_has_forgotten_is_stepped_over_not_handed_to_the_buyer(): void
    {
        // The service a failed delete left on the panel months ago. The bot has no row for it, so
        // ServiceUsername sees the name as free and asks the panel for it.
        $this->panelUsers['ali_5423'] = $this->user('ali_5423', '99 | someone_else | buy | OLDTRACK1', used: 47_000_000_000);

        $order = $this->shop();
        $account = app(ProvisioningService::class)->provision($order);

        $this->assertSame('ali_5423_2', $account->external_id, 'the buyer must get a NEW account, not the forgotten one');
        $this->assertSame(0, $account->used_traffic_bytes, 'and not a service already 47 GB into its life');
        // Both names were attempted, in order, and the second one is what got created.
        $this->assertSame(['ali_5423', 'ali_5423_2'], array_column($this->created, 'username'));
        $this->assertArrayHasKey('ali_5423_2', $this->panelUsers);
        // The old one is untouched — somebody may still be using it.
        $this->assertSame(47_000_000_000, $this->panelUsers['ali_5423']['used_traffic']);
    }

    public function test_a_retry_adopts_the_account_its_own_first_attempt_created(): void
    {
        $order = $this->shop();

        // The first attempt got as far as the panel and then died — no local row, but the account is
        // there, carrying THIS order's note. Recognising it is the whole reason `reuse` exists.
        $this->panelUsers['ali_5423'] = $this->user(
            'ali_5423',
            '5423 | ali | buy | '.$order->tracking_number,
            used: 1024,
        );

        $account = app(ProvisioningService::class)->provision($order);

        $this->assertSame('ali_5423', $account->external_id, 'its own work is adopted, not duplicated');
        $this->assertSame([], $this->created, 'and nothing was created a second time');
        $this->assertCount(1, $this->panelUsers);
    }

    public function test_this_orders_own_account_row_is_proof_enough_on_its_own(): void
    {
        $order = $this->shop();

        // The other half of a retry: the row WAS written, and the panel's copy carries no note this
        // test can lean on (a fork that does not return the field, a note the seller edited).
        Account::create([
            'tenant_id' => $order->tenant_id, 'bot_user_id' => $order->bot_user_id,
            'order_id' => $order->id, 'panel_id' => Panel::first()->id,
            'external_id' => 'ali_5423', 'status' => 'active',
        ]);
        $this->panelUsers['ali_5423'] = $this->user('ali_5423', '');

        $account = app(ProvisioningService::class)->provision($order);

        $this->assertSame('ali_5423', $account->external_id);
        $this->assertSame([], $this->created);
    }

    public function test_a_panel_whose_every_alternate_is_taken_gets_a_name_nobody_was_using(): void
    {
        // «createAccount failed: «mohamadrezat_1286914951» and its alternates are all taken by
        // accounts that are not this order's» — a real order, 50,000 تومان, paid and never built.
        //
        // The customer had four services on that node and the bot's database had a row for none of
        // them: the panel was added after they were made. So ServiceUsername asked «is this name
        // free on that panel», the `accounts` table said yes, and the panel refused all three
        // suffixed names it had never heard of. No fixed ceiling helps — the bot cannot count what
        // it cannot see.
        //
        // Stepping over a stranger's account is still refused. What changed is the ending: a random
        // tail, the same last resort ServiceUsername has always had, which collides with nobody.
        foreach (['ali_5423', 'ali_5423_2', 'ali_5423_3'] as $name) {
            $this->panelUsers[$name] = $this->user($name, '99 | someone_else | buy | OTHER');
        }

        $order = $this->shop();

        app(ProvisioningService::class)->provision($order);

        $account = Account::where('order_id', $order->id)->first();
        $this->assertNotNull($account, 'the paid order was built rather than failed');
        $this->assertMatchesRegularExpression('/^ali_5423_[a-z0-9]{5}$/', (string) $account->external_id);

        // And none of the four names anybody else holds was adopted on the way there.
        foreach (['ali_5423', 'ali_5423_2', 'ali_5423_3'] as $name) {
            $this->assertNotSame($name, (string) $account->external_id, "adopted [{$name}]");
            $this->assertStringContainsString('someone_else', (string) $this->panelUsers[$name]['note'],
                "[{$name}] was overwritten instead of stepped over");
        }
    }

    public function test_it_still_fails_rather_than_looping_when_the_panel_refuses_every_name(): void
    {
        // A panel that answers «already exists» to anything at all is not a collision, it is broken,
        // and a paid order must reach the refund path rather than spin. The sequence is finite.
        $this->refusesEverything = true;

        $order = $this->shop();

        $this->expectException(RuntimeException::class);

        try {
            app(ProvisioningService::class)->provision($order);
        } finally {
            $this->assertNull(Account::where('order_id', $order->id)->first(), 'no row points at a stranger');
        }
    }

        public function test_a_real_purchase_still_reads_as_one(): void
    {
        $order = $this->shop();
        $account = Account::create([
            'tenant_id' => $order->tenant_id, 'bot_user_id' => $order->bot_user_id,
            'order_id' => $order->id, 'panel_id' => Panel::first()->id,
            'external_id' => 'u1o3', 'status' => 'active',
        ]);

        $this->assertStringContainsString('🛒 خرید جدید', ProvisionAccountJob::adminSaleMessage($order->fresh(), $account));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * A shop on the default «نام مشتری + آیدی عددی» style, and one paid order from a buyer who
     * skipped the naming step — so the username is `ali_5423` and will be again next time.
     */
    private function shop(): Order
    {
        $tenant = Tenant::create([
            'slug' => 'regen', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:REGEN', 'bot_username' => 'regenbot',
            'branding' => ['admin_ids' => [900]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'DE',
            'base_url' => 'https://panel.test:8000', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all', 'meta' => ['verify_tls' => false],
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1',
            'external_ref' => 'VLESS_WS', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '10GB',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        $user = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 5423, 'username' => 'ali', 'first_name' => 'Ali',
        ]);

        return Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);
    }

    /** One Marzban user row, as the panel's API returns it. */
    private function user(string $name, string $note, int $used = 0): array
    {
        return [
            'username' => $name,
            'status' => 'active',
            'data_limit' => 10 * 1073741824,
            'used_traffic' => $used,
            'expire' => time() + 86400 * 30,
            'note' => $note,
            'subscription_url' => '/sub/'.$name,
            'links' => ['vless://uuid@host:443'],
        ];
    }

    /**
     * «what is this? not test but is order!!» — an emergency config, reported by a seller who read
     * «🛒 خرید جدید · ۰ تومان · روش پرداخت: —» at midnight and went looking for what had broken.
     */
    public function test_an_emergency_config_is_not_announced_as_a_purchase(): void
    {
        $order = $this->shop();
        $order->update(['amount' => 0, 'plan_id' => null, 'meta' => ['emergency' => true, 'emergency_gb' => 0.5]]);
        $account = Account::create([
            'tenant_id' => $order->tenant_id, 'bot_user_id' => $order->bot_user_id,
            'order_id' => $order->id, 'panel_id' => Panel::first()->id,
            'external_id' => 'u1o1', 'status' => 'active', 'data_limit_gb' => 0.5,
        ]);

        $message = ProvisionAccountJob::adminSaleMessage($order->fresh(), $account);

        $this->assertStringContainsString('🆘 کانفیگ اضطراری', $message);
        $this->assertStringNotContainsString('🛒 خرید جدید', $message);
        $this->assertStringContainsString('رایگان', $message, 'a free config states that it is free');
    }
}
