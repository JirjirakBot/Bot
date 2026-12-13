<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\BuyScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\PanelNewCustomers;
use App\Support\ServiceTargets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🆕 فقط مشتری‌های جدید»: a server only people who joined the bot after the switch was turned on are
 * offered. Customers and users who were already there do not see it anywhere it is sold, and a service
 * already on it keeps renewing.
 */
class NewCustomersPanelTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const OLD = 7001;

    private const NEW = 7002;

    private Tenant $tenant;

    private Panel $fresh;

    private Panel $main;

    private Category $cat;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->travelTo(now()->subDays(10));
        $this->tenant = Tenant::create([
            'slug' => 'ncp', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:NCP', 'bot_username' => 'ncpbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => [BuyScreen::AUTO_SKIP_SWITCH => false],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OLD, 'first_name' => 'O']);
        $this->travelBack();

        $this->main = $this->panel('Germany');
        $this->fresh = $this->panel('Welcome');
        $this->cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true, 'default_duration_days' => 30, 'sort_order' => 0]);
        $this->plan($this->main);
        $this->plan($this->fresh);
    }

    private function panel(string $name): Panel
    {
        return Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => $name,
            'base_url' => 'http://'.$name.'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
    }

    private function plan(Panel $panel): Plan
    {
        $loc = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'L'.$panel->name,
            'external_ref' => (string) random_int(1, 99999), 'sale_enabled' => true, 'protocol' => 'vless',
        ]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $this->cat->id, 'name' => 'P'.$panel->name,
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$loc->id => ['price_delta' => 0]]);

        return $plan;
    }

    private function user(int $telegramId): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', $telegramId)->firstOrFail();
    }

    /** A user who joins the bot now — after the switch, when it was turned on before this. */
    private function joinNow(): BotUser
    {
        return BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::NEW, 'first_name' => 'N']);
    }

    private function tap(string $data, int $from): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        (new ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
            'message' => ['message_id' => 1, 'date' => 1000, 'text' => 's', 'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X']],
        ]], Update::class));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    public function test_off_by_default_everyone_is_offered_every_server(): void
    {
        $this->assertFalse(PanelNewCustomers::restricted($this->fresh));
        $menu = $this->tap('menu:buy', self::OLD);

        $this->assertStringContainsString("buyp:{$this->fresh->id}\"", $menu);
        $this->assertStringContainsString("buyp:{$this->main->id}\"", $menu);
        $this->assertSame([], ServiceTargets::hiddenPanels($this->tenant, $this->user(self::OLD)));
    }

    public function test_the_admin_turns_it_on_from_the_panel_page_and_off_again(): void
    {
        $page = $this->tap("panelsale:{$this->fresh->id}", self::ADMIN);
        $this->assertStringContainsString("pnewc:{$this->fresh->id}", $page);
        $this->assertStringContainsString('فقط مشتری‌های جدید: خاموش', $page);

        $on = $this->tap("pnewc:{$this->fresh->id}", self::ADMIN);
        $this->assertTrue(PanelNewCustomers::restricted($this->fresh->fresh()));
        $this->assertStringContainsString('فقط مشتری‌های جدید: روشن', $on, 'the page is redrawn with the date');
        $this->assertSame(1, AuditLog::where('action', 'panel.new_customers_only')->count());

        $this->tap("pnewc:{$this->fresh->id}", self::ADMIN);
        $this->assertFalse(PanelNewCustomers::restricted($this->fresh->fresh()));
        $this->assertStringContainsString("buyp:{$this->fresh->id}\"", $this->tap('menu:buy', self::OLD), 'off: everyone again');
    }

    public function test_a_customer_cannot_turn_it_on(): void
    {
        $this->tap("pnewc:{$this->fresh->id}", self::OLD);

        $this->assertFalse(PanelNewCustomers::restricted($this->fresh->fresh()));
    }

    public function test_on_an_old_user_is_not_offered_the_server_and_a_user_who_joins_afterwards_is(): void
    {
        PanelNewCustomers::set($this->fresh, true);
        $this->travel(1)->seconds();
        $this->joinNow();

        $old = $this->tap('menu:buy', self::OLD);
        $this->assertStringNotContainsString("buyp:{$this->fresh->id}\"", $old);
        $this->assertStringContainsString("buyp:{$this->main->id}\"", $old, 'the other servers are untouched');
        // A stale or crafted button is refused too.
        $this->assertStringNotContainsString('buypc:', $this->tap("buyp:{$this->fresh->id}", self::OLD));

        $new = $this->tap('menu:buy', self::NEW);
        $this->assertStringContainsString("buyp:{$this->fresh->id}\"", $new);
        $this->assertStringContainsString("buypc:{$this->fresh->id}:{$this->cat->id}", $this->tap("buyp:{$this->fresh->id}", self::NEW));
    }

    public function test_it_flows_through_every_hidden_panel_path(): void
    {
        PanelNewCustomers::set($this->fresh, true);
        $this->travel(1)->seconds();
        $new = $this->joinNow();
        $old = $this->user(self::OLD);

        $this->assertSame([$this->fresh->id], ServiceTargets::hiddenPanels($this->tenant, $old));
        $this->assertSame([], ServiceTargets::hiddenByReseller($this->tenant));
        $this->assertSame([], ServiceTargets::hiddenPanels($this->tenant, $new));
        // No particular person (status board, reseller API, a gift): hidden.
        $this->assertSame([$this->fresh->id], ServiceTargets::hiddenPanels($this->tenant));

        // Mini app, storefront, move targets and the location choice at provisioning go through query().
        $this->assertSame(['LGermany'], ServiceTargets::query($this->tenant, $old)->pluck('locations.name')->all());
        $this->assertSame(['LGermany', 'LWelcome'], ServiceTargets::query($this->tenant, $new)->pluck('locations.name')->sort()->values()->all());
        $this->assertSame(['LGermany'], ServiceTargets::query($this->tenant, $old, ServiceTargets::MOVE, $this->main->id)->pluck('locations.name')->all(), 'an old customer cannot move onto it');
    }

    public function test_the_refusal_says_why(): void
    {
        PanelNewCustomers::set($this->fresh, true);
        $old = $this->user(self::OLD);
        $location = Location::where('panel_id', $this->fresh->id)->first();

        $reason = ServiceTargets::refusalReason(
            $location, ServiceTargets::audiencesFor($old),
            ServiceTargets::hiddenPanels($this->tenant, $old), ServiceTargets::SALE,
        );

        $this->assertStringContainsString('فقط برای مشتری‌های جدید', (string) $reason);
    }

    public function test_pressing_on_again_keeps_the_original_moment(): void
    {
        PanelNewCustomers::set($this->fresh, true);
        $since = PanelNewCustomers::since($this->fresh->fresh());
        $this->travel(2)->days();
        $this->joinNow();

        PanelNewCustomers::set($this->fresh->fresh(), true);

        $this->assertTrue($since->equalTo(PanelNewCustomers::since($this->fresh->fresh())));
        $this->assertSame([], ServiceTargets::hiddenPanels($this->tenant, $this->user(self::NEW)), 'who joined in between is still new');
    }

    public function test_turning_it_off_and_on_again_moves_the_moment(): void
    {
        PanelNewCustomers::set($this->fresh, true);
        $this->travel(1)->seconds();
        $this->joinNow();
        PanelNewCustomers::set($this->fresh->fresh(), false);
        $this->travel(1)->days();

        PanelNewCustomers::set($this->fresh->fresh(), true);

        $this->assertSame([$this->fresh->id], ServiceTargets::hiddenPanels($this->tenant, $this->user(self::NEW)), 'a new start: everyone before it is old');
    }

    public function test_a_reseller_sub_bot_applies_it_to_its_own_users_on_top_of_its_hidden_list(): void
    {
        $sub = Tenant::create([
            'slug' => 'ncpsub', 'name' => 'Sub', 'type' => 'reseller', 'parent_tenant_id' => $this->tenant->id,
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $subOld = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 8001]);
        Reseller::create([
            'tenant_id' => $sub->id, 'parent_tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user(self::OLD)->id,
            'tier' => 'normal', 'status' => 'active', 'limits' => ['hidden_panels' => [$this->main->id]],
        ]);
        $this->travel(1)->seconds();
        PanelNewCustomers::set($this->fresh, true);
        $this->travel(1)->seconds();
        $subNew = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 8002]);

        // The parent's server, switched on in the parent: the sub-bot's users who were there before are old.
        $this->assertEqualsCanonicalizing([$this->main->id, $this->fresh->id], ServiceTargets::hiddenPanels($sub->fresh(), $subOld));
        $this->assertSame([$this->main->id], ServiceTargets::hiddenPanels($sub->fresh(), $subNew));
        $this->assertSame([], ServiceTargets::query($sub->fresh(), $subOld)->pluck('locations.name')->all());
        $this->assertSame(['LWelcome'], ServiceTargets::query($sub->fresh(), $subNew)->pluck('locations.name')->all());
    }

    public function test_a_service_already_on_the_server_keeps_renewing(): void
    {
        $old = $this->user(self::OLD);
        $plan = Plan::where('name', 'PWelcome')->first();
        $location = Location::where('panel_id', $this->fresh->id)->first();
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $old->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000,
            'meta' => ['location_id' => $location->id],
        ]);
        $account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $old->id, 'order_id' => $order->id,
            'panel_id' => $this->fresh->id, 'location_id' => $location->id, 'external_id' => 'svc-old',
            'data_limit_gb' => 100.0, 'used_traffic_bytes' => 0, 'status' => 'active', 'expires_at' => now()->addDays(3),
        ]);
        PanelNewCustomers::set($this->fresh, true);

        $invoice = $this->tap("svcrenew:{$account->id}", self::OLD);

        $this->assertStringNotContainsString('در دسترس نیست', $invoice);
        $this->assertSame(1, Order::where('type', 'renew')->where('plan_id', $plan->id)->count(), 'the renewal invoice was minted on the same plan');
    }

    public function test_a_broken_stored_value_restricts_nobody(): void
    {
        $this->fresh->update(['meta' => [PanelNewCustomers::KEY => 'not a date']]);

        $this->assertFalse(PanelNewCustomers::restricted($this->fresh->fresh()));
        $this->assertSame([], ServiceTargets::hiddenPanels($this->tenant, $this->user(self::OLD)));
    }
}
