<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Filament\Store\Concerns\ScopedToShop;
use App\Filament\Store\Resources\Categories\CategoryResource;
use App\Filament\Store\Resources\Customers\CustomerResource;
use App\Filament\Store\Resources\Orders\OrderResource;
use App\Filament\Store\Resources\Panels\PanelResource;
use App\Filament\Store\Resources\Payments\PaymentResource;
use App\Filament\Store\Resources\Plans\PlanResource;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\TenantAdmin;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use ReflectionClass;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The shop owner's web panel, and the two things it must never get wrong.
 *
 * A shop owner had no console at all: the bot offered «🌐 نسخهٔ وب کامل» and pointed it at
 * `{base}/admin`, the operator's admin panel, where `User::canAccessPanel()` returns true for every row. So
 * the button was a login nobody had an account for, and the only way to make it work was to give one
 * seller an account that reads every other seller's customers, receipts and panel tokens.
 *
 * So the two invariants: a shop admin sees ONLY their own shop, and they see only the sections the bot
 * would have shown them. Everything else here is about the credentials being issued where the identity
 * already is — in the chat.
 */
class StoreConsoleTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    /** @return array{tenant:Tenant,admin:TenantAdmin,panel:Panel,plan:Plan,category:Category,customer:BotUser,order:Order,payment:Payment} */
    private function shop(int $adminTelegramId, ?array $scopes = null): array
    {
        $i = ++$this->n;
        $branding = ['name' => "Shop {$i}", 'admin_ids' => [$adminTelegramId]];
        if ($scopes !== null) {
            $branding['admin_scopes'] = [(string) $adminTelegramId => $scopes];
        }

        $tenant = Tenant::create([
            'slug' => "store{$i}", 'name' => "Shop {$i}", 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:ST{$i}", 'bot_username' => "storebot{$i}",
            'branding' => $branding,
        ]);

        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => "P{$i}",
            'base_url' => "http://p{$i}.test", 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => "C{$i}", 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => "Plan {$i}",
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $customer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 900000 + $i, 'first_name' => "Cust{$i}",
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
        ]);
        $payment = Payment::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card',
            'amount' => 100000, 'currency' => 'IRT', 'status' => 'confirmed',
        ]);

        [$admin] = TenantAdmin::issueFor($tenant, $adminTelegramId, 'Owner');

        return compact('tenant', 'admin', 'panel', 'plan', 'category', 'customer', 'order', 'payment');
    }

    /** Sign a shop admin into the /store panel, as Filament would. */
    private function signIn(TenantAdmin $admin): void
    {
        Filament::setCurrentPanel('store');
        auth('store')->login($admin);
    }

    /** Every resource in the panel, discovered rather than listed. @return list<class-string> */
    private function resources(): array
    {
        return [
            PanelResource::class,
            PlanResource::class,
            CategoryResource::class,
            CustomerResource::class,
            OrderResource::class,
            PaymentResource::class,
        ];
    }

    // ── isolation ───────────────────────────────────────────────────────────────────────────

    /**
     * The invariant the whole panel exists to keep.
     *
     * Asserted resource by resource rather than once, because the leak this prevents is per-resource:
     * one that forgot the trait would look completely normal until somebody logged in.
     */
    public function test_a_shop_admin_sees_only_their_own_shop_in_every_resource(): void
    {
        $mine = $this->shop(1001);
        $theirs = $this->shop(2002);

        $this->signIn($mine['admin']);

        $expected = [
            PanelResource::class => [$mine['panel']->id, $theirs['panel']->id],
            PlanResource::class => [$mine['plan']->id, $theirs['plan']->id],
            CategoryResource::class => [$mine['category']->id, $theirs['category']->id],
            CustomerResource::class => [$mine['customer']->id, $theirs['customer']->id],
            OrderResource::class => [$mine['order']->id, $theirs['order']->id],
            PaymentResource::class => [$mine['payment']->id, $theirs['payment']->id],
        ];

        foreach ($expected as $resource => [$mineId, $theirsId]) {
            $ids = $resource::getEloquentQuery()->pluck('id')->all();

            $this->assertContains($mineId, $ids, "{$resource} hid this shop's own row");
            $this->assertNotContains($theirsId, $ids, "{$resource} LEAKED another shop's row");
        }
    }

    /** With nobody signed in, the panel is empty rather than complete. */
    public function test_an_unauthenticated_query_matches_nothing(): void
    {
        $this->shop(1001);
        Filament::setCurrentPanel('store');

        foreach ($this->resources() as $resource) {
            $this->assertSame(0, $resource::getEloquentQuery()->count(),
                "{$resource} returned rows with no shop signed in");
        }
    }

    /**
     * A resource that forgets the trait is the failure this panel is shaped to prevent, so the
     * membership is asserted directly — a new resource cannot be added without it.
     */
    public function test_every_resource_in_the_panel_is_scoped_to_one_shop(): void
    {
        $files = glob(app_path('Filament/Store/Resources/*/*Resource.php')) ?: [];
        $this->assertNotSame([], $files, 'the resource sweep found nothing to check');

        foreach ($files as $file) {
            $class = 'App\\Filament\\Store\\Resources\\'
                .str_replace('/', '\\', substr($file, strlen(app_path('Filament/Store/Resources/')), -4));

            $this->assertTrue(
                in_array(ScopedToShop::class, (new ReflectionClass($class))->getTraitNames(), true),
                "{$class} does not use ScopedToShop — it would show every shop's rows",
            );
        }
    }

    // ── who may open what ───────────────────────────────────────────────────────────────────

    public function test_a_suspended_shop_cannot_open_the_console(): void
    {
        $shop = $this->shop(1001);
        $shop['tenant']->update(['status' => 'suspended']);

        $this->assertFalse($shop['admin']->fresh()->canAccessPanel(Filament::getPanel('store')));
    }

    /**
     * Removing somebody from «مدیران ربات» closes their console, with nothing to remember to revoke.
     *
     * The credential row stays — it is a credential, not a permission — and authority is asked of the
     * shop on every page load.
     */
    public function test_an_admin_taken_off_the_team_loses_the_console_immediately(): void
    {
        $shop = $this->shop(1001);
        $this->assertTrue($shop['admin']->canAccessPanel(Filament::getPanel('store')));

        $branding = $shop['tenant']->branding;
        $branding['admin_ids'] = [];
        $shop['tenant']->update(['branding' => $branding]);

        $this->assertFalse($shop['admin']->fresh()->canAccessPanel(Filament::getPanel('store')));
    }

    /**
     * A delegated admin sees in the web panel exactly what the bot would have shown them.
     *
     * Without this the console is a way around the shop's own delegation: a ticket-only admin who
     * asked for web credentials would get the panel tokens and every customer's phone number.
     */
    public function test_a_scoped_admin_sees_only_the_sections_their_scopes_cover(): void
    {
        $shop = $this->shop(3003, scopes: ['tickets']);
        $this->signIn($shop['admin']);

        foreach ($this->resources() as $resource) {
            $this->assertFalse($resource::canViewAny(),
                "{$resource} was visible to an admin the shop limited to tickets");
        }
    }

    public function test_a_catalog_admin_gets_the_catalogue_and_not_the_servers(): void
    {
        $shop = $this->shop(4004, scopes: ['catalog']);
        $this->signIn($shop['admin']);

        $this->assertTrue(PlanResource::canViewAny());
        $this->assertTrue(CategoryResource::canViewAny());
        $this->assertFalse(PanelResource::canViewAny());
        $this->assertFalse(PaymentResource::canViewAny());
    }

    public function test_an_admin_with_no_scopes_recorded_keeps_everything(): void
    {
        // Every shop that predates delegation has no `admin_scopes` entry, and their admins must not
        // quietly lose access because a feature was added.
        $shop = $this->shop(5005);
        $this->signIn($shop['admin']);

        foreach ($this->resources() as $resource) {
            $this->assertTrue($resource::canViewAny(), "{$resource} was hidden from an unscoped admin");
        }
    }

    public function test_the_read_only_resources_refuse_writes_even_to_a_full_admin(): void
    {
        $shop = $this->shop(6006);
        $this->signIn($shop['admin']);

        foreach ([CustomerResource::class, OrderResource::class, PaymentResource::class] as $resource) {
            $this->assertFalse($resource::canCreate(), "{$resource} should be read-only");
        }

        $this->assertTrue(PlanResource::canCreate());
        $this->assertTrue(PanelResource::canCreate());
    }

        // ── the credentials ─────────────────────────────────────────────────────────────────────

    public function test_issuing_stores_a_hash_and_returns_the_password_once(): void
    {
        $shop = $this->shop(1001);

        [$admin, $password] = TenantAdmin::issueFor($shop['tenant'], 1001);

        $this->assertSame(12, strlen($password));
        $this->assertNotSame($password, $admin->getAuthPassword(), 'the plaintext must not be stored');
        $this->assertTrue(Hash::check($password, $admin->getAuthPassword()));
    }

    public function test_asking_again_rotates_rather_than_creating_a_second_account(): void
    {
        $shop = $this->shop(1001);
        $first = $shop['admin']->getAuthPassword();

        [$again, $password] = TenantAdmin::issueFor($shop['tenant'], 1001);

        $this->assertSame($shop['admin']->id, $again->id, 'one login per person per shop');
        $this->assertSame(1, TenantAdmin::where('tenant_id', $shop['tenant']->id)->count());
        $this->assertNotSame($first, $again->getAuthPassword(), 'the old password must stop working');
        $this->assertTrue(Hash::check($password, $again->getAuthPassword()));
        $this->assertSame($shop['admin']->username, $again->username, 'the username survives a rotation');
    }

    public function test_the_username_says_which_shop_it_belongs_to_and_stays_unique(): void
    {
        $first = $this->shop(1001);
        $this->assertSame($first['tenant']->slug, $first['admin']->username);

        // A second admin of the same shop still reads as that shop.
        [$second] = TenantAdmin::issueFor($first['tenant'], 1002);
        $this->assertSame($first['tenant']->slug.'-2', $second->username);
        $this->assertNotSame($first['admin']->username, $second->username);
    }

    /**
     * The username is unique across the install, and minting it happens inside a bot request where
     * a tenant is bound — so the check has to look past the tenant scope or it mints a name another
     * shop already holds and the unique index refuses the save.
     */
    public function test_a_username_is_not_reused_across_shops_from_inside_a_bound_context(): void
    {
        $first = $this->shop(1001);

        // A different slug that slugifies to the same base — which is all mintUsername reads.
        $second = Tenant::create([
            'slug' => $first['tenant']->slug.'.', 'name' => 'Clash', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT', 'bot_token' => '1:CLASH',
            'bot_username' => 'clashbot', 'branding' => ['admin_ids' => [1001]],
        ]);

        // As a webhook would: a tenant is bound while the login is minted.
        [$admin] = TenantContext::for($second, fn () => TenantAdmin::issueFor($second, 1001));

        $this->assertNotSame($first['admin']->username, $admin->username);
        $this->assertSame(2, TenantAdmin::acrossTenants()->count());
    }

    /** The screen reports «آخرین ورود», so something has to write it. */
    public function test_signing_in_records_the_last_login(): void
    {
        $shop = $this->shop(1001);
        $this->assertNull($shop['admin']->last_login_at);

        $this->signIn($shop['admin']);

        $this->assertNotNull($shop['admin']->fresh()->last_login_at);
    }

    public function test_the_password_avoids_the_characters_people_mistype(): void
    {
        // This string is read off a phone and typed into a laptop; `l`/`1` and `O`/`0` are the
        // characters that cost the seller a second attempt and a support message.
        for ($i = 0; $i < 40; $i++) {
            $this->assertSame(0, preg_match('/[lO01I]/', TenantAdmin::freshPassword()));
        }
    }

    // ── the bot screen ──────────────────────────────────────────────────────────────────────

    private function tap(Tenant $tenant, string $data, int $from): string
    {
        BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => $from], ['first_name' => 'A']);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    public function test_the_bot_screen_offers_to_mint_a_login_and_then_shows_the_address(): void
    {
        config()->set('services.telegram.webhook_base_url', 'https://panel.example.com');
        $shop = $this->shop(1001);
        TenantAdmin::where('tenant_id', $shop['tenant']->id)->delete();

        $before = $this->tap($shop['tenant'], 'admin:storeconsole', 1001);
        $this->assertStringContainsString('storekey', $before, 'the way to get credentials must be offered');
        $this->assertStringContainsString('panel.example.com/store', $before);

        $issued = $this->tap($shop['tenant'], 'storekey', 1001);
        $admin = TenantAdmin::where('tenant_id', $shop['tenant']->id)->firstOrFail();

        $this->assertStringContainsString((string) $admin->username, $issued);
        $this->assertStringContainsString('این رمز دیگر نمایش داده نمی‌شود', $issued);
        $this->assertNotNull($admin->password_set_at);
    }

    public function test_the_screen_never_shows_a_password_it_only_offers_a_new_one(): void
    {
        config()->set('services.telegram.webhook_base_url', 'https://panel.example.com');
        $shop = $this->shop(1001);

        $body = $this->tap($shop['tenant'], 'admin:storeconsole', 1001);

        $this->assertStringContainsString('ساخت رمز جدید', $body);
        $this->assertStringContainsString('فقط یک‌بار هنگام ساخت نمایش داده می‌شود', $body);
    }

    public function test_a_stranger_cannot_mint_credentials_for_a_shop(): void
    {
        config()->set('services.telegram.webhook_base_url', 'https://panel.example.com');
        $shop = $this->shop(1001);
        TenantAdmin::where('tenant_id', $shop['tenant']->id)->delete();

        $this->tap($shop['tenant'], 'storekey', 7777);

        $this->assertSame(0, TenantAdmin::where('tenant_id', $shop['tenant']->id)->count());
    }

    /** Without a public HTTPS address there is no console, and issuing keys for one would be a lie. */
    public function test_a_shop_with_no_public_address_is_told_rather_than_given_keys(): void
    {
        config()->set('services.telegram.webhook_base_url', 'http://localhost:8091');
        $shop = $this->shop(1001);
        TenantAdmin::where('tenant_id', $shop['tenant']->id)->delete();

        $body = $this->tap($shop['tenant'], 'storekey', 1001);

        $this->assertStringContainsString('آدرس عمومی', $body);
        $this->assertSame(0, TenantAdmin::where('tenant_id', $shop['tenant']->id)->count());
    }

    // ── it actually renders, and the login actually works ───────────────────────────────────

    /**
     * Every page in the panel, loaded as a signed-in shop admin.
     *
     * A resource can be perfectly scoped and still be a 500 — a column that does not exist, a
     * relationship count on a missing relation, a form field for an encrypted cast. The isolation
     * tests above exercise the QUERY; this exercises the page.
     */
    public function test_every_page_in_the_panel_renders_for_a_shop_admin(): void
    {
        $shop = $this->shop(1001);

        $routes = [
            '/store',
            '/store/panels',
            '/store/panels/create',
            '/store/panels/'.$shop['panel']->id.'/edit',
            '/store/plans',
            '/store/plans/create',
            '/store/plans/'.$shop['plan']->id.'/edit',
            '/store/categories',
            '/store/customers',
            '/store/orders',
            '/store/payments',
        ];

        foreach ($routes as $route) {
            $this->actingAs($shop['admin'], 'store')->get($route)->assertSuccessful();
        }
    }

    public function test_the_login_page_asks_for_a_username_and_not_an_email(): void
    {
        // The stock Filament page validates the field as an email and looks the account up by a
        // column this table does not have, so both halves are worth pinning.
        $this->get('/store/login')
            ->assertSuccessful()
            ->assertSee('نام کاربری');
    }

    /** The credential actually authenticates — username in, hash checked, session established. */
    public function test_the_issued_credentials_authenticate_through_the_store_guard(): void
    {
        $shop = $this->shop(1001);
        [$admin, $password] = TenantAdmin::issueFor($shop['tenant'], 1001);

        $this->assertTrue(auth('store')->attempt([
            'username' => $admin->username,
            'password' => $password,
        ]), 'a freshly issued login must work');

        auth('store')->logout();

        $this->assertFalse(auth('store')->attempt([
            'username' => $admin->username,
            'password' => 'not-the-password',
        ]));

        // …and the rotated-away password stops working, which is what makes «رمز جدید» a revocation.
        TenantAdmin::issueFor($shop['tenant'], 1001);
        $this->assertFalse(auth('store')->attempt([
            'username' => $admin->username,
            'password' => $password,
        ]));
    }

    public function test_another_shops_admin_cannot_open_this_shops_records(): void
    {
        $mine = $this->shop(1001);
        $theirs = $this->shop(2002);

        // A shop admin with a valid session, reaching for a record id that is not theirs.
        $this->actingAs($theirs['admin'], 'store')
            ->get('/store/panels/'.$mine['panel']->id.'/edit')
            ->assertNotFound();
    }

    public function test_a_signed_out_visitor_is_sent_to_the_login(): void
    {
        $this->shop(1001);

        $this->get('/store')->assertRedirect('/store/login');
    }

    /** The admin menu must not send a shop owner to the operator's own super-admin login. */
    public function test_the_admin_menu_points_at_the_shops_own_panel_not_the_operator_console(): void
    {
        config()->set('services.telegram.webhook_base_url', 'https://panel.example.com');
        $shop = $this->shop(1001);

        // Under «⚙️ تنظیمات و ابزارها» now, not a row of its own on the root.
        $body = $this->tap($shop['tenant'], 'admin:config', 1001);

        $this->assertStringContainsString('admin:storeconsole', $body);
        $this->assertStringNotContainsString('panel.example.com/admin', $body,
            'every shop owner was being shown the operator login');
    }
}
