<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\BuyScreen;
use App\Bot\Screens\TrialScreenCustomer;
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
use App\Services\Provisioning\LocationSelector;
use App\Support\PanelFirstPurchase;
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
 * «🎯 ویژهٔ خرید اول»: someone who joins the bot after the switch was turned on, and has not bought
 * yet, is offered only that server; after their first delivered purchase, every server. Members who
 * were already there — buyers or not — keep seeing every server, that one included. Trials, gifts and
 * moves are never narrowed by it.
 */
class FirstPurchasePanelTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const OLD = 7001;

    private const NEW = 7002;

    private Tenant $tenant;

    private Panel $first;

    private Panel $main;

    private Category $cat;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->travelTo(now()->subDays(10));
        $this->tenant = Tenant::create([
            'slug' => 'fpp', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:FPP', 'bot_username' => 'fppbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => [BuyScreen::AUTO_SKIP_SWITCH => false],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OLD, 'first_name' => 'O']);
        $this->travelBack();

        $this->main = $this->panel('Germany');
        $this->first = $this->panel('Tunnel');
        $this->cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true, 'default_duration_days' => 30, 'sort_order' => 0]);
        $this->plan($this->main);
        $this->plan($this->first);
    }

    private function panel(string $name): Panel
    {
        return Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => $name,
            'base_url' => 'http://'.$name.'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
    }

    private function location(Panel $panel, int $sortOrder = 0): Location
    {
        return Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'L'.$panel->name,
            'external_ref' => (string) random_int(1, 99999), 'sale_enabled' => true, 'protocol' => 'vless',
            'sort_order' => $sortOrder,
        ]);
    }

    private function plan(Panel $panel): Plan
    {
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $this->cat->id, 'name' => 'P'.$panel->name,
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$this->location($panel)->id => ['price_delta' => 0]]);

        return $plan;
    }

    private function user(int $telegramId): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', $telegramId)->firstOrFail();
    }

    /** Switch it on, then a newcomer joins. */
    private function onThenJoin(): BotUser
    {
        PanelFirstPurchase::set($this->first, true);
        $this->travel(1)->seconds();

        return BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::NEW, 'first_name' => 'N']);
    }

    /** @param  array<string, mixed>  $meta */
    private function order(BotUser $user, string $status, int $amount, array $meta = []): Order
    {
        return Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id,
            'plan_id' => Plan::where('name', 'PTunnel')->value('id'),
            'type' => 'new', 'status' => $status, 'amount' => $amount, 'meta' => $meta,
        ]);
    }

    private function tap(string $data, int $from): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        (new ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
            'message' => ['message_id' => 1, 'date' => 1000, 'text' => 's', 'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X']],
        ]]));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    public function test_the_admin_turns_it_on_from_the_panel_page_and_off_again(): void
    {
        $page = $this->tap("panelsale:{$this->first->id}", self::ADMIN);
        $this->assertStringContainsString("pfirst:{$this->first->id}", $page);
        $this->assertStringContainsString('ویژهٔ خرید اول: خاموش', $page);

        $on = $this->tap("pfirst:{$this->first->id}", self::ADMIN);
        $this->assertTrue(PanelFirstPurchase::enabled($this->first->fresh()));
        $this->assertStringContainsString('ویژهٔ خرید اول: روشن', $on, 'the page is redrawn with the date');
        $this->assertSame(1, AuditLog::where('action', 'panel.first_purchase')->count());

        $this->tap("pfirst:{$this->first->id}", self::ADMIN);
        $this->assertFalse(PanelFirstPurchase::enabled($this->first->fresh()));
        $this->assertSame(2, AuditLog::where('action', 'panel.first_purchase')->count());
    }

    public function test_a_customer_cannot_turn_it_on(): void
    {
        $this->tap("pfirst:{$this->first->id}", self::OLD);

        $this->assertFalse(PanelFirstPurchase::enabled($this->first->fresh()));
    }

    public function test_a_newcomer_is_offered_only_the_first_purchase_server(): void
    {
        $this->onThenJoin();

        $menu = $this->tap('menu:buy', self::NEW);
        $this->assertStringContainsString("buyp:{$this->first->id}\"", $menu);
        $this->assertStringNotContainsString("buyp:{$this->main->id}\"", $menu);
        // A stale or crafted button for another server is refused too.
        $this->assertStringNotContainsString('buypc:', $this->tap("buyp:{$this->main->id}", self::NEW));
        $this->assertStringContainsString("buypc:{$this->first->id}:{$this->cat->id}", $this->tap("buyp:{$this->first->id}", self::NEW));
    }

    public function test_an_old_member_who_never_bought_still_sees_every_server_this_one_included(): void
    {
        $this->onThenJoin();

        $menu = $this->tap('menu:buy', self::OLD);
        $this->assertStringContainsString("buyp:{$this->first->id}\"", $menu);
        $this->assertStringContainsString("buyp:{$this->main->id}\"", $menu);
        $this->assertSame([], PanelFirstPurchase::hiddenFor($this->tenant, $this->user(self::OLD)));
    }

    public function test_after_the_first_delivered_purchase_every_server_opens(): void
    {
        $new = $this->onThenJoin();

        // Paid but still being built: still a newcomer, so a plan spanning servers lands on this one.
        $building = $this->order($new, 'paid', 100000);
        $this->assertSame([$this->main->id], PanelFirstPurchase::hiddenFor($this->tenant, $new));

        $building->update(['status' => 'active']);
        $this->assertSame([], PanelFirstPurchase::hiddenFor($this->tenant, $new));
        $menu = $this->tap('menu:buy', self::NEW);
        $this->assertStringContainsString("buyp:{$this->first->id}\"", $menu);
        $this->assertStringContainsString("buyp:{$this->main->id}\"", $menu);
    }

    public function test_a_trial_a_gift_a_top_up_or_a_refunded_order_is_not_a_first_purchase(): void
    {
        $new = $this->onThenJoin();
        $this->order($new, 'active', 0, ['trial' => true]);
        $this->order($new, 'active', 0, ['gift_claim' => true]);
        $this->order($new, 'active', 50000, ['wallet_topup' => true])->update(['type' => 'topup']);
        $this->order($new, 'refunded', 100000);

        $this->assertSame([$this->main->id], PanelFirstPurchase::hiddenFor($this->tenant, $new));
    }

    public function test_it_narrows_a_sale_only_never_a_move_a_trial_or_a_giveaway(): void
    {
        $new = $this->onThenJoin();

        $this->assertSame(['LTunnel'], ServiceTargets::query($this->tenant, $new)->pluck('locations.name')->all(), 'mini app and every SALE query');
        $this->assertSame(['LGermany', 'LTunnel'], ServiceTargets::query($this->tenant, $new, ServiceTargets::MOVE, $this->first->id)->pluck('locations.name')->sort()->values()->all(), 'a move is not narrowed');
        $this->assertSame([], ServiceTargets::hiddenPanels($this->tenant, $new), 'not part of the general hidden list');
        $this->assertSame([], PanelFirstPurchase::hiddenFor($this->tenant, null), 'no particular person: never narrowed');

        $trial = app(TrialScreenCustomer::class)->testablePanelsFor($this->tenant, $new)->pluck('id')->sort()->values()->all();
        $this->assertSame([$this->main->id, $this->first->id], $trial, 'the free-test list is untouched');
    }

    public function test_a_first_purchase_on_a_plan_spanning_servers_is_built_on_this_one(): void
    {
        $new = $this->onThenJoin();
        $plan = Plan::where('name', 'PGermany')->first();
        // Ahead of Germany's own node, so without the rule the selector would build on Germany.
        $tunnel = $this->location($this->first, -1);
        $plan->locations()->syncWithoutDetaching([$tunnel->id => ['price_delta' => 0]]);
        Location::where('panel_id', $this->main->id)->update(['sort_order' => -5]);

        $sale = app(LocationSelector::class)->candidates($plan, null, $this->tenant, $new);
        $this->assertSame([$this->first->id], $sale->pluck('panel_id')->unique()->values()->all());

        $gift = app(LocationSelector::class)->candidates($plan, null, $this->tenant, $new, ServiceTargets::CHOSEN);
        $this->assertSame($this->main->id, (int) $gift->first()->panel_id, 'a giveaway is not narrowed');
    }

    public function test_a_server_that_cannot_sell_narrows_nothing(): void
    {
        $new = $this->onThenJoin();

        $this->first->update(['status' => 'disabled']);
        $this->assertSame([], PanelFirstPurchase::hiddenFor($this->tenant, $new), 'switched off');

        $this->first->update(['status' => 'active', 'meta' => array_merge($this->first->fresh()->meta ?? [], ['shop_hidden' => true])]);
        $this->assertSame([], PanelFirstPurchase::hiddenFor($this->tenant, $new), 'out of the shop');

        $meta = $this->first->fresh()->meta;
        unset($meta['shop_hidden']);
        $this->first->update(['meta' => $meta]);
        Plan::where('name', 'PTunnel')->update(['is_active' => false]);
        $this->assertSame([], PanelFirstPurchase::hiddenFor($this->tenant, $new), 'nothing on sale on it');
    }

    public function test_it_and_new_customers_only_cannot_both_be_on(): void
    {
        PanelNewCustomers::set($this->first, true);
        PanelFirstPurchase::set($this->first->fresh(), true);
        $this->assertFalse(PanelNewCustomers::restricted($this->first->fresh()));
        $this->assertTrue(PanelFirstPurchase::enabled($this->first->fresh()));

        PanelNewCustomers::set($this->first->fresh(), true);
        $this->assertTrue(PanelNewCustomers::restricted($this->first->fresh()));
        $this->assertFalse(PanelFirstPurchase::enabled($this->first->fresh()));
    }

    public function test_pressing_on_again_keeps_the_original_moment(): void
    {
        PanelFirstPurchase::set($this->first, true);
        $since = PanelFirstPurchase::since($this->first->fresh());
        $this->travel(2)->days();
        $new = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::NEW, 'first_name' => 'N']);

        PanelFirstPurchase::set($this->first->fresh(), true);

        $this->assertTrue($since->equalTo(PanelFirstPurchase::since($this->first->fresh())));
        $this->assertSame([$this->main->id], PanelFirstPurchase::hiddenFor($this->tenant, $new), 'who joined in between is still a newcomer');
    }

    public function test_the_refusal_says_why(): void
    {
        $new = $this->onThenJoin();
        $location = Location::where('panel_id', $this->main->id)->first();
        $firstPurchase = PanelFirstPurchase::hiddenFor($this->tenant, $new);

        $reason = ServiceTargets::refusalReason(
            $location, ServiceTargets::audiencesFor($new),
            [...ServiceTargets::hiddenPanels($this->tenant, $new), ...$firstPurchase], ServiceTargets::SALE, $firstPurchase,
        );

        $this->assertStringContainsString('ویژهٔ خرید اول', (string) $reason);
    }

    public function test_a_broken_stored_value_narrows_nobody(): void
    {
        $new = $this->onThenJoin();
        $this->first->update(['meta' => [PanelFirstPurchase::KEY => 'not a date']]);

        $this->assertFalse(PanelFirstPurchase::enabled($this->first->fresh()));
        $this->assertSame([], PanelFirstPurchase::hiddenFor($this->tenant, $new));
    }

    public function test_a_first_purchase_server_the_parent_hid_from_a_reseller_narrows_nothing(): void
    {
        $sub = Tenant::create([
            'slug' => 'fpphide', 'name' => 'Sub', 'type' => 'reseller', 'parent_tenant_id' => $this->tenant->id,
            'status' => 'active', 'currency' => 'IRT',
        ]);
        // The parent hid the first-purchase server from this one reseller's sub-bot.
        Reseller::create([
            'tenant_id' => $sub->id, 'parent_tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user(self::OLD)->id,
            'tier' => 'normal', 'status' => 'active', 'limits' => ['hidden_panels' => [$this->first->id]],
        ]);
        PanelFirstPurchase::set($this->first, true);
        $this->travel(1)->seconds();
        $subNew = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 8003]);

        $this->assertContains($this->first->id, ServiceTargets::hiddenPanels($sub->fresh(), $subNew));
        $this->assertSame([], PanelFirstPurchase::hiddenFor($sub->fresh(), $subNew));
        $this->assertSame(['LGermany'], ServiceTargets::query($sub->fresh(), $subNew)->pluck('locations.name')->all(),
            'the newcomer can still buy on the other server');
    }

    public function test_a_reseller_sub_bot_follows_the_parents_switch_for_its_own_newcomers(): void
    {
        $sub = Tenant::create([
            'slug' => 'fppsub', 'name' => 'Sub', 'type' => 'reseller', 'parent_tenant_id' => $this->tenant->id,
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $subOld = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 8001]);
        Reseller::create([
            'tenant_id' => $sub->id, 'parent_tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user(self::OLD)->id,
            'tier' => 'normal', 'status' => 'active',
        ]);
        $this->travel(1)->seconds();
        PanelFirstPurchase::set($this->first, true);
        $this->travel(1)->seconds();
        $subNew = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 8002]);

        $this->assertSame([], PanelFirstPurchase::hiddenFor($sub->fresh(), $subOld));
        $this->assertSame([$this->main->id], PanelFirstPurchase::hiddenFor($sub->fresh(), $subNew));
        $this->assertSame(['LTunnel'], ServiceTargets::query($sub->fresh(), $subNew)->pluck('locations.name')->all());
    }
}
