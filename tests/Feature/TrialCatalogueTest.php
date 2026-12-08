<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\TrialPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The free test: the seller says which SERVERS may carry one, and the customer picks from those.
 *
 * The old trial was one boolean and one admin-pinned node, which decided two separate things at once
 * and got both wrong. A customer wants to know whether a given server works from their network; a
 * seller needs to say which servers a free account may exist on at all — and that second one is a
 * constraint, not a preference: a panel bought on a per-user licence cannot carry free accounts, so a
 * shop adds a cheap panel and points tests at that.
 *
 * Four rules, each asserted from both sides:
 *
 *  • WHICH PANELS — the seller's tick list, «all» stored as no restriction so a panel added next month
 *    joins the menu on its own;
 *  • the CAP — how many tests one person gets, «از هر سرور یک تست» when there is no number;
 *  • the PER-SERVER rule, which has no setting because a second test on the same panel proves nothing;
 *  • the WINDOW, which is what makes «tests reset every 30 days» true without a cron and without
 *    resetting the customer who tested yesterday alongside the one who tested last month.
 *
 * The claim path had no test at all before this file, which is how it stayed a single-boolean feature
 * for so long.
 */
class TrialCatalogueTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 7788991;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{tenant:Tenant,panel:Panel,location:Location,plan:Plan,user:BotUser} */
    private function world(array $trial = []): array
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "trial{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [900], 'trial' => array_merge(
                ['gb' => 1, 'days' => 1, 'hours' => 0],
                $trial,
            )],
        ]);
        $panel = $this->panel($tenant);
        $location = $this->node($panel);
        $plan = $this->plan($tenant, $location);
        $user = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C',
        ]);

        return compact('tenant', 'panel', 'location', 'plan', 'user');
    }

    private function panel(Tenant $tenant, array $attrs = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P'.random_int(1, 9999),
            'base_url' => 'http://p'.random_int(1, 99999).'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function node(Panel $panel, array $attrs = []): Location
    {
        return Location::create(array_merge([
            'tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => (string) random_int(1, 99999), 'sale_enabled' => true, 'protocol' => 'vless',
        ], $attrs));
    }

    private function plan(Tenant $tenant, ?Location $location = null, array $attrs = []): Plan
    {
        $category = Category::firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'c'],
            ['is_visible' => true, 'default_duration_days' => 30, 'sort_order' => 0],
        );
        $plan = Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P1',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ], $attrs));

        if ($location) {
            $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);
        }

        return $plan;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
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

    /** A test already taken, dated — the shape the claim path writes. */
    private function stamp(BotUser $user, ?int $panelId, ?string $at = null): void
    {
        $log = TrialPolicy::own($user);
        $log[] = ['panel_id' => $panelId, 'at' => $at ?? now()->toIso8601String()];
        $user->forceFill(['meta' => array_merge($user->meta ?? [], ['trials' => $log, 'trial_used' => true])])->save();
    }

    // ── the menu ─────────────────────────────────────────────────────────

    public function test_the_test_button_offers_the_servers_rather_than_building_a_config(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();
        $second = $this->panel($tenant, ['name' => 'CHEAP']);
        $this->node($second);

        $body = $this->tap($tenant, 'menu:trial');

        $this->assertStringContainsString("trialpanel:{$panel->id}", $body);
        $this->assertStringContainsString("trialpanel:{$second->id}", $body);
        $this->assertStringContainsString('CHEAP', $body);
        $this->assertStringNotContainsString('trialplan:', $body, 'a test is of a server, not of a plan');
        $this->assertSame(0, Order::count(), 'the menu is a question, not a claim');
    }

    public function test_the_menu_states_what_a_test_gives_and_how_many_are_left(): void
    {
        ['tenant' => $tenant] = $this->world(['gb' => 0.5, 'days' => 0, 'hours' => 6, 'max' => 3]);

        $body = $this->tap($tenant, 'menu:trial');

        $this->assertStringContainsString('0.5', $body);
        // Persian digits, like every other number on the screen. The duration was the one line still
        // counting in Latin, which read as a bug beside «تست باقی‌مانده: ۳» directly under it.
        $this->assertStringContainsString('۶ ساعت', $body);
        $this->assertStringContainsString('۳', $body, 'the remaining allowance is stated in Persian digits');
    }

    public function test_only_the_panels_the_seller_ticked_are_offered(): void
    {
        // The whole point of the feature: a panel bought on a per-user licence cannot carry free
        // accounts, and no plan or inbound setting can express that.
        ['tenant' => $tenant, 'panel' => $cheap] = $this->world();
        $perUser = $this->panel($tenant, ['name' => 'PERUSER']);
        $this->node($perUser);

        TrialPolicy::save($tenant, 'panels', [$cheap->id]);
        $body = $this->tap($tenant->fresh(), 'menu:trial');

        $this->assertStringContainsString("trialpanel:{$cheap->id}", $body);
        $this->assertStringNotContainsString('PERUSER', $body);
        $this->assertStringNotContainsString("trialpanel:{$perUser->id}", $body);
    }

    public function test_a_panel_that_cannot_carry_a_test_is_not_offered(): void
    {
        ['tenant' => $tenant] = $this->world();
        $disabled = $this->panel($tenant, ['name' => 'DISABLED', 'status' => 'disabled']);
        $this->node($disabled);
        $tradeOnly = $this->panel($tenant, ['name' => 'TRADEONLY', 'audience' => 'reseller']);
        $this->node($tradeOnly);
        $nodeless = $this->panel($tenant, ['name' => 'NODELESS']);
        $unsellable = $this->panel($tenant, ['name' => 'UNSELLABLE']);
        $this->node($unsellable, ['sale_enabled' => false]);

        $body = $this->tap($tenant, 'menu:trial');

        foreach (['DISABLED', 'TRADEONLY', 'NODELESS', 'UNSELLABLE'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $body, "{$hidden} must not be offered for testing");
        }
    }

    // ── the claim ────────────────────────────────────────────────────────

    public function test_choosing_a_server_builds_the_test_on_it(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'location' => $location] = $this->world(['gb' => 0.5, 'days' => 2, 'hours' => 3]);

        $this->tap($tenant, "trialpanel:{$panel->id}");

        $order = Order::firstOrFail();
        // Provisioning runs inline in the suite, so the order has already moved paid → active.
        $this->assertContains($order->status, ['paid', 'active']);
        $this->assertSame(0, (int) $order->amount);
        $this->assertTrue((bool) $order->meta['trial']);
        $this->assertSame($panel->id, (int) $order->meta['trial_panel_id']);
        $this->assertSame($location->id, (int) $order->meta['location_id'], 'on that panel\'s own location');
        $this->assertSame(0.5, (float) $order->meta['trial_gb']);
        $this->assertSame(2, (int) $order->meta['trial_days']);
        $this->assertSame(3, (int) $order->meta['trial_hours']);
    }

    public function test_the_account_really_lands_on_the_chosen_panel(): void
    {
        ['tenant' => $tenant, 'panel' => $first] = $this->world();
        $second = $this->panel($tenant, ['name' => 'SECOND']);
        $secondNode = $this->node($second);

        $this->tap($tenant, "trialpanel:{$second->id}");
        (new ProvisionAccountJob(Order::firstOrFail()->id))->handle(app(ProvisioningService::class));

        $account = Account::firstOrFail();
        $this->assertSame($second->id, (int) $account->panel_id);
        $this->assertSame($secondNode->id, (int) $account->location_id);
        $this->assertTrue((bool) $account->meta['trial']);
    }

    public function test_a_panel_from_a_stale_message_is_re_checked_on_the_claim(): void
    {
        // The list filters; a callback in a message from yesterday does not. Every refusal here is a
        // free account on a server the seller had taken out of the test pool.
        ['tenant' => $tenant, 'panel' => $allowed] = $this->world();
        $disabled = $this->panel($tenant, ['name' => 'DISABLED', 'status' => 'disabled']);
        $this->node($disabled);
        $tradeOnly = $this->panel($tenant, ['name' => 'TRADEONLY', 'audience' => 'reseller']);
        $this->node($tradeOnly);
        $untickedPanel = $this->panel($tenant, ['name' => 'UNTICKED']);
        $this->node($untickedPanel);
        TrialPolicy::save($tenant, 'panels', [$allowed->id]);

        foreach ([$disabled, $tradeOnly, $untickedPanel] as $panel) {
            $this->tap($tenant->fresh(), "trialpanel:{$panel->id}");
        }

        $this->assertSame(0, Order::count());
    }

    public function test_two_taps_in_the_same_second_mint_one_test(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->tap($tenant, "trialpanel:{$panel->id}");

        $this->assertSame(1, Order::count());
    }

    // ── the cap ──────────────────────────────────────────────────────────

    public function test_one_test_per_person_is_still_the_default(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();
        $other = $this->panel($tenant, ['name' => 'OTHER']);
        $this->node($other);

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->tap($tenant, "trialpanel:{$other->id}");

        $this->assertSame(1, Order::count(), 'the second server is refused by the cap, not by the per-server rule');
    }

    public function test_a_seller_can_hand_out_three(): void
    {
        ['tenant' => $tenant, 'panel' => $first] = $this->world(['max' => 3]);
        $panels = [$first];
        foreach (['B', 'C', 'D'] as $name) {
            $panel = $this->panel($tenant, ['name' => $name]);
            $this->node($panel);
            $panels[] = $panel;
        }

        foreach ($panels as $panel) {
            $this->tap($tenant, "trialpanel:{$panel->id}");
        }

        $this->assertSame(3, Order::count(), 'three allowed, the fourth refused');
    }

    /**
     * The report that found the bug: «سهمیه رو گذاشتم ۱۰ اما یک بار تست میده». A shop with ONE
     * server and a cap of ten was handing out exactly one test, because the per-server rule — the
     * meaning of «no cap» — was being applied on top of the cap. A number is a number.
     */
    public function test_a_single_server_shop_with_a_cap_of_ten_hands_out_ten(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'user' => $user] = $this->world(['max' => 10]);

        foreach (range(1, 10) as $i) {
            $this->assertNull(TrialPolicy::refusal($tenant, $user->fresh(), $panel->id), "test {$i} on the only server");
            $this->tap($tenant, "trialpanel:{$panel->id}");
        }

        $this->assertSame(10, Order::count(), 'ten allowed on one server');
        $this->assertSame(0, TrialPolicy::remaining($tenant, $user->fresh()));

        $refusal = TrialPolicy::refusal($tenant, $user->fresh(), $panel->id);
        $this->assertNotNull($refusal);
        $this->assertStringContainsString('۱۰', $refusal, 'the eleventh is refused by the CAP');
        $this->assertStringNotContainsString('یک سرور دیگر', $refusal, 'and not told to find another server it does not have');
    }

    public function test_the_quota_screen_no_longer_promises_one_per_server_under_a_cap(): void
    {
        ['tenant' => $tenant] = $this->world(['max' => 3]);

        $body = $this->tap($tenant, 'attquota', 900);

        $this->assertStringContainsString('۳ تست', $body);
        $this->assertStringNotContainsString('از هر سرور بیش از یک بار', $body);
        $this->assertStringContainsString('حتی یک سرور', $body);
    }

    public function test_an_unlimited_cap_means_one_test_on_every_server(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world(['max' => TrialPolicy::UNLIMITED]);
        $other = $this->panel($tenant, ['name' => 'OTHER']);
        $this->node($other);

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->tap($tenant, "trialpanel:{$other->id}");
        $this->tap($tenant, "trialpanel:{$panel->id}");   // the same server again

        $this->assertSame(2, Order::count());
        $this->assertSame(
            [$panel->id, $other->id],
            Order::orderBy('id')->get()->map(fn (Order $o) => (int) $o->meta['trial_panel_id'])->all(),
        );
    }

    public function test_a_tested_server_is_marked_as_tested_in_the_menu(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'user' => $user] = $this->world(['max' => TrialPolicy::UNLIMITED]);
        $this->stamp($user, $panel->id);

        $body = $this->tap($tenant, 'menu:trial');

        $this->assertStringContainsString('تست‌شده', $body);
    }

    // ── the window ───────────────────────────────────────────────────────

    public function test_the_allowance_comes_back_after_the_reset_period(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'user' => $user] = $this->world(['window' => 30]);
        $this->stamp($user, $panel->id, now()->subDays(31)->toIso8601String());

        $this->assertNull(TrialPolicy::refusal($tenant, $user->fresh()), 'a 31-day-old test no longer counts');

        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertSame(1, Order::count());
    }

    public function test_a_test_inside_the_reset_period_still_counts(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'user' => $user] = $this->world(['window' => 30]);
        $this->stamp($user, $panel->id, now()->subDays(3)->toIso8601String());

        $refusal = TrialPolicy::refusal($tenant, $user->fresh());

        $this->assertNotNull($refusal);
        $this->assertStringContainsString('روز دیگر', $refusal, 'and it says when they can come back');
        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertSame(0, Order::count());
    }

    public function test_an_old_installs_boolean_counts_until_a_reset_period_is_set(): void
    {
        // Installed shops carry customers with `trial_used` and no log. It is one undated test: it must
        // keep blocking while there is no reset (today's behaviour), and be forgiven once a seller says
        // tests come back — which is the only reading available when the date was never recorded.
        ['tenant' => $tenant, 'user' => $user] = $this->world();
        $user->forceFill(['meta' => ['trial_used' => true]])->save();

        $this->assertNotNull(TrialPolicy::refusal($tenant, $user->fresh()));

        TrialPolicy::save($tenant, 'window', 30);
        $this->assertNull(TrialPolicy::refusal($tenant->fresh(), $user->fresh()));
    }

    // ── family-wide, per person ──────────────────────────────────────────

    public function test_a_test_taken_in_the_parent_shop_blocks_the_resellers_own_bot(): void
    {
        // One person with several chat windows is still one person. Counting per sub-bot is how a
        // customer collects the whole allowance again from every reseller in the family.
        ['tenant' => $parent, 'panel' => $panel, 'user' => $user] = $this->world();
        $this->stamp($user, $panel->id);

        $child = Tenant::create([
            'slug' => 'sub-shop', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:SUB', 'bot_username' => 'subbot',
            'parent_tenant_id' => $parent->id, 'branding' => ['name' => 'Sub'],
        ]);
        $inSubBot = BotUser::create([
            'tenant_id' => $child->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C',
        ]);

        $this->assertNotNull(TrialPolicy::refusal($parent, $inSubBot), 'the same Telegram id, one allowance');
    }

    // ── giving one back ──────────────────────────────────────────────────

    public function test_a_failed_test_is_given_back_and_only_that_one(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'user' => $user] = $this->world(['max' => 3]);
        $other = $this->panel($tenant, ['name' => 'OTHER']);
        $this->stamp($user, $other->id);
        $this->stamp($user, $panel->id);

        $meta = TrialPolicy::rollback($user->fresh(), $panel->id);
        $user->forceFill(['meta' => $meta])->save();

        $left = TrialPolicy::own($user->fresh());
        $this->assertCount(1, $left, 'the delivered test survives');
        $this->assertSame($other->id, (int) $left[0]['panel_id']);
    }

    public function test_the_admin_reset_clears_both_the_log_and_the_legacy_mark(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'user' => $user] = $this->world();
        $this->stamp($user, $panel->id);

        $this->tap($tenant, 'admin:trialresetok', 900);

        $fresh = $user->fresh();
        $this->assertSame([], TrialPolicy::own($fresh));
        $this->assertFalse((bool) ($fresh->meta['trial_used'] ?? false));
        $this->assertNull(TrialPolicy::refusal($tenant, $fresh));
    }

    // ── a server's own allowance ─────────────────────────────────────────

    /**
     * «امکان سقف تست برای هر پنل مشخص بشه — مثلاً پنل تانل اینقدر حجم تست، پنل مولتی لوکیشن ۲۰۰
     * مگابایت تست».
     *
     * What a free test costs the seller is a property of the MACHINE it runs on: a tunnel panel
     * bought by the terabyte can afford a gigabyte, a multi-location panel licensed per user cannot
     * afford anything but a taste. With one shop-wide figure, a shop holding both had to set the
     * trial low enough for the expensive server — or open only one of them for testing, which is
     * what most did, and then the free test proved nothing about the server the customer wanted.
     */
    public function test_a_test_is_built_to_the_allowance_of_the_server_it_was_claimed_on(): void
    {
        ['tenant' => $tenant, 'panel' => $cheap, 'user' => $user] = $this->world(['gb' => 5, 'days' => 3]);
        $expensive = $this->panel($tenant, ['name' => 'multi']);
        $this->node($expensive);

        TrialPolicy::savePanel($expensive, 'gb', 0.2);
        TrialPolicy::savePanel($expensive, 'days', 0);
        TrialPolicy::savePanel($expensive, 'hours', 6);

        $this->tap($tenant, "trialpanel:{$expensive->id}");
        $order = Order::where('bot_user_id', $user->id)->latest('id')->firstOrFail();

        $this->assertSame(0.2, (float) $order->meta['trial_gb'], 'the server said 200 MB, not the shop default');
        $this->assertSame(0, (int) $order->meta['trial_days']);
        $this->assertSame(6, (int) $order->meta['trial_hours']);

        // And the untouched server still hands out the shop's own figures.
        $this->assertSame(5.0, TrialPolicy::forPanel($tenant, $cheap)['gb']);
        $this->assertSame(3, TrialPolicy::forPanel($tenant, $cheap)['days']);
    }

    /** No override means «follow the shop», and it has to keep following it when the shop changes. */
    public function test_a_server_with_no_allowance_of_its_own_follows_the_shop(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world(['gb' => 1]);

        $this->assertFalse(TrialPolicy::panelDiffers($panel));
        $this->assertSame(1.0, TrialPolicy::forPanel($tenant, $panel)['gb']);

        TrialPolicy::save($tenant, 'gb', 2);
        $this->assertSame(2.0, TrialPolicy::forPanel($tenant->fresh(), $panel)['gb']);
    }

    /**
     * Overriding either half of the duration replaces BOTH.
     *
     * A seller thinks in whole trials — «این سرور شش ساعت». If the two were separate, a server that
     * set six HOURS while the shop said one DAY would hand out a day and six hours: the seller asked
     * for less and got more.
     */
    public function test_a_servers_duration_override_replaces_the_shops_days_as_well(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world(['days' => 3, 'hours' => 0]);

        TrialPolicy::savePanel($panel, 'hours', 6);

        $this->assertSame(0, TrialPolicy::forPanel($tenant, $panel->fresh())['days']);
        $this->assertSame(6, TrialPolicy::forPanel($tenant, $panel->fresh())['hours']);
    }

    /** A server whose override says no length at all still gives a day, like the shop's own floor. */
    public function test_a_servers_zero_duration_is_floored_at_a_day(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();

        TrialPolicy::savePanel($panel, 'days', 0);
        TrialPolicy::savePanel($panel, 'hours', 0);

        $this->assertSame(1, TrialPolicy::forPanel($tenant, $panel->fresh())['days']);
    }

    /** «🔄 پیش‌فرض» removes the override rather than storing a zero that reads as a real setting. */
    public function test_clearing_a_servers_allowance_returns_it_to_the_shop(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world(['gb' => 1, 'days' => 1]);

        TrialPolicy::savePanel($panel, 'gb', 0.2);
        TrialPolicy::savePanel($panel, 'hours', 6);
        $this->assertTrue(TrialPolicy::panelDiffers($panel->fresh()));

        $this->tap($tenant, "attpgbclear:{$panel->id}", 900);
        $this->tap($tenant, "attpdurclear:{$panel->id}", 900);

        $panel->refresh();
        $this->assertFalse(TrialPolicy::panelDiffers($panel));
        $this->assertArrayNotHasKey(TrialPolicy::PANEL_KEY, $panel->meta ?? []);
        $this->assertSame(1.0, TrialPolicy::forPanel($tenant, $panel)['gb']);
    }

    /** The seller sets it from the server's own screen, and a customer cannot. */
    public function test_only_an_admin_can_set_a_servers_allowance(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();

        $this->tap($tenant, "attpgb:{$panel->id}:0.5");
        $this->assertFalse(TrialPolicy::panelDiffers($panel->fresh()));

        $this->tap($tenant, "attpgb:{$panel->id}:0.5", 900);
        $this->assertSame(0.5, TrialPolicy::forPanel($tenant, $panel->fresh())['gb']);
    }

    /**
     * The customer's own menu has to say what each server gives, or the header promises one figure
     * and the account arrives with another.
     */
    public function test_the_test_menu_names_each_servers_allowance_when_they_differ(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world(['gb' => 5]);
        TrialPolicy::savePanel($panel, 'gb', 0.2);

        $body = $this->tap($tenant, 'menu:trial');

        $this->assertStringContainsString('0.2 گیگ', $body);
        $this->assertStringContainsString('برای هر سرور متفاوت است', $body);
    }

    // ── the seller's controls ────────────────────────────────────────────

    public function test_the_admin_can_set_the_cap_and_the_reset_period(): void
    {
        ['tenant' => $tenant] = $this->world();

        $body = $this->tap($tenant, 'attmax:3', 900);
        $this->assertSame(3, TrialPolicy::settings($tenant->fresh())['max']);
        $this->assertStringContainsString('سهمیهٔ هر کاربر', $body);

        $this->tap($tenant->fresh(), 'attwindow:30', 900);
        $this->assertSame(30, TrialPolicy::settings($tenant->fresh())['window']);

        $this->tap($tenant->fresh(), 'attwindow:0', 900);
        $this->assertSame(0, TrialPolicy::settings($tenant->fresh())['window'], '0 turns the periodic reset off');
    }

    public function test_a_customer_cannot_change_the_trial_settings(): void
    {
        ['tenant' => $tenant] = $this->world();

        $this->tap($tenant, 'attmax:5');

        $this->assertSame(TrialPolicy::DEFAULT_MAX, TrialPolicy::settings($tenant->fresh())['max']);
    }

    public function test_the_cap_is_clamped_to_something_sane(): void
    {
        ['tenant' => $tenant] = $this->world();

        $this->tap($tenant, 'attmax:9999', 900);

        $this->assertSame(TrialPolicy::MAX_CAP, TrialPolicy::settings($tenant->fresh())['max']);
    }

    public function test_the_admin_ticks_which_panels_carry_tests(): void
    {
        ['tenant' => $tenant, 'panel' => $first] = $this->world();
        $second = $this->panel($tenant, ['name' => 'SECOND']);
        $this->node($second);

        // Everything is on by default, so the first tap un-ticks one rather than pinning to it — the
        // other way round, un-ticking one panel out of three would silently pin the shop to that one.
        $this->tap($tenant, "attpanel:{$second->id}", 900);
        $this->assertSame([$first->id], TrialPolicy::settings($tenant->fresh())['panels']);

        // Ticking it back means «all», which is stored as no restriction so a panel added later joins
        // the test menu on its own.
        $this->tap($tenant->fresh(), "attpanel:{$second->id}", 900);
        $this->assertSame([], TrialPolicy::settings($tenant->fresh())['panels']);
    }

    public function test_the_admin_can_reopen_every_panel_in_one_tap(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();
        TrialPolicy::save($tenant, 'panels', [$panel->id]);

        $this->tap($tenant->fresh(), 'attpanelall', 900);

        $this->assertSame([], TrialPolicy::settings($tenant->fresh())['panels']);
    }

    public function test_a_customer_cannot_change_which_panels_carry_tests(): void
    {
        ['tenant' => $tenant, 'panel' => $panel] = $this->world();

        $this->tap($tenant, "attpanel:{$panel->id}");

        $this->assertSame([], TrialPolicy::settings($tenant->fresh())['panels']);
    }

    public function test_a_trial_never_lasts_forever_by_misconfiguration(): void
    {
        // 0 days AND 0 hours would expire the moment it is issued — or, read as «unlimited» by the
        // panel, never at all. One day is the floor.
        ['tenant' => $tenant] = $this->world(['days' => 0, 'hours' => 0]);

        $this->assertSame(1, TrialPolicy::settings($tenant)['days']);
    }

    /**
     * A SERVER THAT CANNOT COUNT HOURS IS QUOTED IN DAYS.
     *
     * Hiddify keeps `package_days` counted from a date, so it rounds a five-hour test up to a day.
     * The shop's setting said five hours, the screen said five hours, and the customer's client said
     * a day and a bit — with the seller giving away roughly five times what they had chosen. The
     * rounding is the panel's and cannot be argued with; what can be fixed is which figure the shop
     * quotes, and that it is the same figure the order is built from.
     */
    public function test_an_hourly_trial_is_quoted_in_whole_days_on_a_panel_that_counts_days(): void
    {
        ['tenant' => $tenant] = $this->world(['days' => 0, 'hours' => 5]);
        $hiddify = $this->panel($tenant, ['type' => 'hiddify', 'token' => 'k', 'meta' => ['proxy_path' => 'p']]);
        $marzban = $this->panel($tenant);

        $this->assertSame(
            ['days' => 1, 'hours' => 0],
            array_intersect_key(TrialPolicy::forPanel($tenant, $hiddify), array_flip(['days', 'hours'])),
        );

        // …and every other panel keeps the hours it can actually keep.
        $this->assertSame(
            ['days' => 0, 'hours' => 5],
            array_intersect_key(TrialPolicy::forPanel($tenant, $marzban), array_flip(['days', 'hours'])),
        );

        // The customer-facing screen names the difference even though the seller overrode nothing.
        $this->assertTrue(TrialPolicy::panelEffectivelyDiffers($tenant, $hiddify));
        $this->assertFalse(TrialPolicy::panelEffectivelyDiffers($tenant, $marzban));
    }
}
