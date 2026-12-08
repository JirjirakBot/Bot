<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Jobs\TestPanelNodeJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\Provisioning\LocationSelector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The node half of the panel admin — the manual-node wizard, protocols, capacity and plan attachment.
 *
 * PanelAdminTest covers what deleting and disabling do; this covers what an admin does the rest of the
 * time, which the split left visible at 47%. Two things here decide whether a customer can be served at
 * all: `external_ref`, which is how the provisioner addresses the inbound on the panel, and the plan
 * attachment, which is what makes a node one of a plan's answers.
 *
 * A manual node is the escape hatch for a panel whose inbounds cannot be discovered — the admin types
 * the reference by hand, so nothing downstream can check it. That is why the wizard validates the shape
 * per panel type and refuses a duplicate: a wrong ref is not found until a customer has paid.
 */
class NodeAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function panel(Tenant $tenant, string $type = 'marzban'): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => 'P',
            'base_url' => 'http://p'.$this->shops.'-'.$type.'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
    }

    private function node(Panel $panel, array $attrs = []): Location
    {
        return Location::create(array_merge([
            'tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id, 'name' => 'DE-1',
            'external_ref' => '1', 'sale_enabled' => true,
        ], $attrs));
    }

    private function plan(Tenant $tenant, string $name = 'P1'): Plan
    {
        $category = Category::firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'c'],
            ['is_visible' => true, 'default_duration_days' => 30],
        );

        return Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'protocols' => ['vless'], 'price_retail' => 1000,
            'visibility' => 'public', 'is_active' => true,
        ]);
    }

    private function admin(): BotUser
    {
        return BotUser::where('telegram_id', self::ADMIN)->firstOrFail();
    }

    /** Walk the three-step manual-node wizard. */
    private function addNode(Panel $panel, string $ref, string $name, string $protocol = 'auto'): ?Location
    {
        $tenant = $panel->tenant;
        $this->tap($tenant, "nodenew:{$panel->id}");
        $this->type($tenant, $ref);
        $this->type($tenant, $name);
        $this->tap($tenant, "nodeproto:{$protocol}");

        // Looked up by panel rather than by the reference typed: a numeric ref is normalised on the
        // way in («۷» becomes «7»), so matching on the input would miss the row it just created.
        return Location::where('panel_id', $panel->id)->latest('id')->first();
    }

    // ── the manual node wizard ──────────────────────────────────────────

    public function test_a_hand_made_node_is_born_closed_for_sales(): void
    {
        // The escape hatch for a panel whose inbounds cannot be discovered. Nothing downstream can
        // check a hand-typed reference, so the node starts with sales OFF — the admin opens it once
        // they have seen it work, rather than the wizard putting an unverified server on the shelf.
        $tenant = $this->shop();
        $node = $this->addNode($this->panel($tenant), '7', '🇩🇪 آلمان ۱');

        $this->assertNotNull($node);
        $this->assertFalse((bool) $node->sale_enabled, 'closed until the admin says otherwise');
        $this->assertTrue((bool) $node->is_manual);
        $this->assertSame('manual', $node->sync_status, 'so a panel sync will not delete it');
        $this->assertNull($node->protocol, '«auto» is stored as no preference');
    }

    public function test_a_chosen_protocol_is_kept_and_an_invented_one_is_refused(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->assertSame('vless', $this->addNode($panel, '1', 'DE-1', 'vless')->protocol);

        $this->tap($tenant, "nodenew:{$panel->id}");
        $this->type($tenant, '2');
        $this->type($tenant, 'DE-2');
        $body = $this->tap($tenant, 'nodeproto:carrier-pigeon');

        $this->assertStringContainsString('نامعتبر', $body);
        $this->assertSame(1, Location::count(), 'nothing was created');
    }

    public function test_a_panel_that_addresses_inbounds_by_number_refuses_a_word(): void
    {
        // 3x-ui, alireza, pasarguard, marzneshin and s-ui all take a numeric id. A tag typed there is
        // not found until a customer has paid, so the wizard is the only place it can be caught.
        $tenant = $this->shop();
        $panel = $this->panel($tenant, '3x-ui');

        $this->tap($tenant, "nodenew:{$panel->id}");
        $body = $this->type($tenant, 'inbound-reality');

        $this->assertStringContainsString('نامعتبر', $body);
        $this->assertSame("noderef:{$panel->id}", $this->admin()->meta['awaiting'], 'the step stays open');
        $this->assertSame(0, Location::count());
    }

    public function test_marzban_takes_a_tag_because_that_is_how_it_addresses_inbounds(): void
    {
        // The mirror of the test above: the same input that is wrong for 3x-ui is right here, which is
        // why the rule is per panel type rather than one global shape.
        $node = $this->addNode($this->panel($this->shop(), 'marzban'), 'VLESS_TCP_REALITY', 'DE');

        $this->assertSame('VLESS_TCP_REALITY', $node?->external_ref);
    }

    public function test_persian_digits_in_a_numeric_reference_are_accepted_and_stored_as_ascii(): void
    {
        // The admin's keyboard produces «۷»; the panel expects «7».
        $node = $this->addNode($this->panel($this->shop(), '3x-ui'), '۷', 'DE');

        $this->assertSame('7', $node?->external_ref);
    }

    public function test_a_name_too_short_to_read_in_a_picker_is_refused(): void
    {
        // This name is what a customer chooses between on the location screen, so «A» is not one. Two
        // to sixty characters — the upper bound is the same reason, a button row that still fits.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->tap($tenant, "nodenew:{$panel->id}");
        $this->type($tenant, 'TAG');
        $body = $this->type($tenant, 'A');

        $this->assertStringContainsString('۲ تا ۶۰', $body);
        $this->assertSame("nodename:{$panel->id}", $this->admin()->meta['awaiting']);

        $this->type($tenant, 'آلمان');
        $this->tap($tenant, 'nodeproto:auto');
        $this->assertSame('آلمان', Location::first()->name);
    }

    public function test_the_same_reference_twice_on_one_panel_is_refused(): void
    {
        // Two rows for one inbound: plans attach to one and not the other, capacity is counted per row
        // so each half looks half-loaded, and the health monitor probes the same thing twice.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->addNode($panel, 'TAG-A', 'first');

        $this->tap($tenant, "nodenew:{$panel->id}");
        $body = $this->type($tenant, 'TAG-A');

        $this->assertStringContainsString('قبلاً ثبت شده', $body);
        $this->assertSame(1, Location::count());
    }

    public function test_the_same_reference_on_a_different_panel_is_fine(): void
    {
        // Inbound ids are per panel, so «1» on two servers is two different things.
        $tenant = $this->shop();
        $this->addNode($this->panel($tenant, 'marzban'), 'TAG-A', 'on one');
        $this->addNode($this->panel($tenant, 'marzban'), 'TAG-A', 'on the other');

        $this->assertSame(2, Location::count());
    }

    public function test_a_blank_or_overlong_reference_is_refused(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->tap($tenant, "nodenew:{$panel->id}");
        $this->type($tenant, '   ');
        $this->assertSame(0, Location::count());

        $this->type($tenant, str_repeat('x', 200));
        $this->assertSame(0, Location::count(), 'the column is 190 wide');

        $this->type($tenant, 'ok-tag');
        $this->type($tenant, 'Fine');
        $this->tap($tenant, 'nodeproto:auto');
        $this->assertSame(1, Location::count(), 'and a good one still lands afterwards');
    }

    public function test_the_wizard_prompt_names_what_this_panel_type_calls_its_reference(): void
    {
        // «شناسه منبع» tells an admin nothing. Marzneshin sells services, s-ui sells inbounds, marzban
        // wants a tag — the prompt says which, because the admin is copying it out of another dashboard.
        $tenant = $this->shop();

        $this->assertStringContainsString('Inbound Tag', $this->tap($tenant, 'nodenew:'.$this->panel($tenant, 'marzban')->id));
        $this->assertStringContainsString('Service', $this->tap($tenant, 'nodenew:'.$this->panel($tenant, 'marzneshin')->id));
    }

    public function test_a_node_wizard_finished_after_the_panel_was_deleted_creates_nothing(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->tap($tenant, "nodenew:{$panel->id}");
        $this->type($tenant, 'TAG');
        $this->type($tenant, 'DE');
        $panel->delete();

        $body = $this->tap($tenant, 'nodeproto:auto');

        $this->assertStringContainsString('منقضی', $body);
        $this->assertSame(0, Location::count());
    }

    public function test_another_shops_panel_cannot_have_a_node_added_to_it(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $panel = $this->panel($theirs);

        $this->tap($mine, "nodenew:{$panel->id}");
        $this->type($mine, 'TAG');

        $this->assertSame(0, Location::count());
    }

    // ── capacity: the safety limit on one server ────────────────────────

    public function test_a_capacity_the_admin_sets_stops_the_selector_overfilling_a_node(): void
    {
        // Capacity is a hard limit in LocationSelector, so this number decides whether a sale can land
        // here at all — worth asserting end to end rather than as a stored field.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $full = $this->node($panel, ['name' => 'FULL', 'external_ref' => '1']);
        $free = $this->node($panel, ['name' => 'FREE', 'external_ref' => '2']);
        $plan = $this->plan($tenant);
        $plan->locations()->attach([$full->id, $free->id]);

        $this->tap($tenant, "nodefield:capacity:{$full->id}");
        $this->type($tenant, '1');
        $this->assertSame(1, (int) $full->fresh()->capacity);

        // One live service fills it.
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'location_id' => $full->id, 'external_id' => 'e1',
            'sub_token' => 't1', 'status' => 'active', 'used_traffic_bytes' => 0,
        ]);

        $candidates = app(LocationSelector::class)->candidates($plan->fresh());

        $this->assertSame(['FREE'], $candidates->pluck('name')->all(), 'the full node is out of the running');
    }

    public function test_a_capacity_of_zero_means_no_limit_rather_than_no_room(): void
    {
        // Stored as null, not 0 — a literal zero would read as «this node can hold nothing» and quietly
        // take a server out of service.
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant), ['capacity' => 50]);

        $this->tap($tenant, "nodefield:capacity:{$node->id}");
        $this->type($tenant, '0');

        $this->assertNull($node->fresh()->capacity);
    }

    public function test_capacity_and_sort_refuse_a_non_number_and_an_absurd_one(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant), ['capacity' => 50, 'sort_order' => 10]);

        $this->tap($tenant, "nodefield:capacity:{$node->id}");
        $this->type($tenant, 'خیلی زیاد');
        $this->assertSame(50, (int) $node->fresh()->capacity, 'the old value stands');

        $this->type($tenant, '9999999');
        $this->assertSame(50, (int) $node->fresh()->capacity, 'and a million services is not a capacity');

        $this->tap($tenant, "nodefield:sort:{$node->id}");
        $this->type($tenant, '70000');
        $this->assertSame(10, (int) $node->fresh()->sort_order);
    }

    public function test_the_sort_order_the_admin_sets_is_the_order_the_selector_prefers(): void
    {
        // Priority between nodes is the admin's, not the database's: LocationSelector sorts by it
        // before falling back to least-loaded.
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $first = $this->node($panel, ['name' => 'SECOND-ADDED', 'external_ref' => '1']);
        $second = $this->node($panel, ['name' => 'PREFERRED', 'external_ref' => '2']);
        $plan = $this->plan($tenant);
        $plan->locations()->attach([$first->id, $second->id]);

        $this->tap($tenant, "nodefield:sort:{$second->id}");
        $this->type($tenant, '1');
        $this->tap($tenant, "nodefield:sort:{$first->id}");
        $this->type($tenant, '9');

        $candidates = app(LocationSelector::class)->candidates($plan->fresh());

        $this->assertSame('PREFERRED', $candidates->first()->name);
    }

    public function test_a_flag_is_stored_and_a_dash_clears_it(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant));

        $this->tap($tenant, "nodefield:flag:{$node->id}");
        $this->type($tenant, '🇩🇪');
        $this->assertSame('🇩🇪', $node->fresh()->flag);

        $this->tap($tenant, "nodefield:flag:{$node->id}");
        $this->type($tenant, '-');
        $this->assertNull($node->fresh()->flag);
    }

    public function test_an_unknown_field_from_a_stale_button_changes_nothing(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant), ['capacity' => 50]);

        $this->tap($tenant, "nodefield:pricing:{$node->id}");
        $this->type($tenant, '999');

        $this->assertSame(50, (int) $node->fresh()->capacity);
    }

    public function test_another_shops_node_cannot_have_its_capacity_set(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $node = $this->node($this->panel($theirs), ['capacity' => 50]);

        $this->tap($mine, "nodefield:capacity:{$node->id}");
        $this->type($mine, '1');

        $this->assertSame(50, (int) $node->fresh()->capacity);
    }

    // ── protocol on an existing node ────────────────────────────────────

    public function test_a_nodes_protocol_can_be_pinned_and_returned_to_auto(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant));

        $this->assertStringContainsString('nodesetproto:', $this->tap($tenant, "nodeeditproto:{$node->id}"));

        $this->tap($tenant, "nodesetproto:{$node->id}:trojan");
        $this->assertSame('trojan', $node->fresh()->protocol);

        $this->tap($tenant, "nodesetproto:{$node->id}:auto");
        $this->assertNull($node->fresh()->protocol, 'auto is «no preference», not a protocol named auto');
    }

    public function test_an_invented_protocol_is_refused_on_an_existing_node_too(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant), ['protocol' => 'vless']);

        $this->tap($tenant, "nodesetproto:{$node->id}:carrier-pigeon");

        $this->assertSame('vless', $node->fresh()->protocol);
    }

    // ── which plans a node serves ───────────────────────────────────────

    public function test_the_plan_screen_lists_every_plan_and_marks_the_attached_ones(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant));
        $on = $this->plan($tenant, 'ATTACHED');
        $off = $this->plan($tenant, 'DETACHED');
        $node->plans()->attach($on->id);

        $body = $this->tap($tenant, "nodeplans:{$node->id}");

        $this->assertStringContainsString('ATTACHED', $body);
        $this->assertStringContainsString('DETACHED', $body);
        $this->assertStringContainsString("nodeplantogp:{$node->id}:{$on->id}", $body);
    }

    public function test_attaching_a_plan_makes_the_node_one_of_its_answers(): void
    {
        // The end of the chain: a node nobody attached is a server that never sells.
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant), ['name' => 'BERLIN']);
        $plan = $this->plan($tenant);
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5002, 'first_name' => 'C']);

        $this->tap($tenant, "nodeplantog:{$node->id}:{$plan->id}");

        $this->tap($tenant, "buypp:{$node->panel_id}:{$plan->id}", from: (int) $customer->telegram_id);
        $this->assertSame($node->id, (int) Order::where('plan_id', $plan->id)->firstOrFail()->meta['location_id'], 'the attached node is what the plan sells');

        $this->tap($tenant, "nodeplantog:{$node->id}:{$plan->id}");
        $this->assertSame(0, $node->fresh()->plans()->count());
    }

    public function test_a_plan_from_another_shop_cannot_be_attached(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $node = $this->node($this->panel($mine));
        $foreign = $this->plan($theirs);

        $this->tap($mine, "nodeplantog:{$node->id}:{$foreign->id}");

        $this->assertSame(0, $node->fresh()->plans()->count());
    }

    // ── testing a node ──────────────────────────────────────────────────

    public function test_testing_a_node_hands_the_probe_to_a_job_rather_than_the_webhook(): void
    {
        // A panel that has gone away answers slowly or not at all, and Telegram gives a webhook
        // seconds. The whole point of the probe living in a job is that this screen returns at once.
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant));

        $this->tap($tenant, "nodetest:{$node->id}");

        Queue::assertPushed(TestPanelNodeJob::class);
    }

    public function test_testing_another_shops_node_dispatches_nothing(): void
    {
        $mine = $this->shop();
        $node = $this->node($this->panel($this->shop()));

        $this->tap($mine, "nodetest:{$node->id}");

        Queue::assertNotPushed(TestPanelNodeJob::class);
    }

    // ── 🟢 with nothing selling on it ────────────────────────────────────
    //
    // Switching sale ON here ticks NO existing plan: a plan's locations are bound when the plan is
    // created and never widen on their own. So a seller who turned five locations 🟢 and then found
    // three on the plan had done nothing wrong and had nothing on either screen to tell them —
    // «من ۵-۶ تا لوکیشن انتخاب کردم اما چرا توی لوکیشن‌های این پلن ۳ تا نشون میده؟».

    public function test_the_warehouse_flags_a_sellable_location_no_plan_sells_on(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->node($panel, ['name' => 'Orphan', 'external_ref' => '1']);
        $sold = $this->node($panel, ['name' => 'Sold', 'external_ref' => '2']);
        $this->plan($tenant)->locations()->syncWithoutDetaching([$sold->id => ['price_delta' => 0]]);

        $body = $this->tap($tenant, "panelloc:{$panel->id}");

        $this->assertStringContainsString('بدون پلن', $body, 'the row itself must say it');
        $this->assertStringContainsString('لوکیشن 🟢 این پنل روی هیچ پلنی تیک نخورده', $body);
        $this->assertStringContainsString('روشن‌کردن فروش، پلن‌های موجود را تیک نمی‌زند', $body);
    }

    public function test_the_warehouse_is_quiet_when_every_sellable_location_sells(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $node = $this->node($panel);
        $this->plan($tenant)->locations()->syncWithoutDetaching([$node->id => ['price_delta' => 0]]);

        $body = $this->tap($tenant, "panelloc:{$panel->id}");

        $this->assertStringNotContainsString('بدون پلن', $body);
        $this->assertStringNotContainsString('تیک نخورده', $body);
    }

    /** A 🔴 location with no plan is not the warning: nothing was expected to sell on it. */
    public function test_a_location_that_is_off_sale_is_not_flagged_as_planless(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->node($panel, ['sale_enabled' => false]);

        $body = $this->tap($tenant, "panelloc:{$panel->id}");

        $this->assertStringNotContainsString('بدون پلن', $body);
    }

    /** The tap that starts the sale says, as an alert, what it did not do. */
    public function test_turning_sale_on_warns_that_it_ticked_no_plan(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant), ['sale_enabled' => false]);

        $body = $this->tap($tenant, "loctoggle:{$node->id}");

        $this->assertTrue((bool) $node->fresh()->sale_enabled);
        $this->assertStringContainsString('هیچ پلنی روی این لوکیشن تیک نخورده', $body);
        $this->assertStringContainsString('اتصال به پلن‌ها', $body);
        // …and on the card underneath it, so the alert is not the only chance to see it.
        $this->assertStringContainsString('بدون پلن', $body);
    }

    public function test_turning_sale_on_for_a_location_a_plan_already_sells_says_nothing_extra(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant), ['sale_enabled' => false]);
        $this->plan($tenant)->locations()->syncWithoutDetaching([$node->id => ['price_delta' => 0]]);

        $body = $this->tap($tenant, "loctoggle:{$node->id}");

        $this->assertStringContainsString('فروش فعال شد', $body);
        $this->assertStringNotContainsString('تیک نخورده', $body);
    }

    public function test_opening_sales_in_bulk_warns_about_the_same_gap(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $healthy = ['sale_enabled' => false, 'remote_enabled' => true, 'sync_status' => 'synced'];
        $this->node($panel, array_merge($healthy, ['name' => 'A', 'external_ref' => '1']));
        $this->node($panel, array_merge($healthy, ['name' => 'B', 'external_ref' => '2']));

        $body = $this->tap($tenant, "nodesale:{$panel->id}:1");

        $this->assertStringContainsString('فروش 2 لوکیشن روشن شد', $body);
        $this->assertStringContainsString('2 لوکیشن روی هیچ پلنی تیک نخورده', $body);
        $this->assertStringContainsString('روشن‌کردن فروش، پلن‌های موجود را تیک نمی‌زند', $body);
    }

    /**
     * «فروش همهٔ سالم‌ها» skips a 🔴/⚫️ location by design — and used to report the skip as
     * «وضعیت فروش ۰ لوکیشن تغییر کرد ✅», a tick beside nothing having happened.
     */
    public function test_opening_sales_in_bulk_says_what_it_skipped(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->node($panel, [
            'name' => 'Gone', 'external_ref' => '1',
            'sale_enabled' => false, 'remote_enabled' => false, 'sync_status' => 'missing',
        ]);

        $body = $this->tap($tenant, "nodesale:{$panel->id}:1");

        $this->assertStringContainsString('فروش 0 لوکیشن روشن شد', $body);
        $this->assertStringContainsString('1 لوکیشن رد شد چون در پنل مفقود یا غیرفعال است', $body);
        $this->assertStringNotContainsString('وضعیت فروش', $body);
    }

    public function test_wireguard_can_be_pinned_on_a_location_the_panel_could_not_label(): void
    {
        $tenant = $this->shop();
        $node = $this->node($this->panel($tenant, 'pasarguard'));

        $picker = $this->tap($tenant, "nodeeditproto:{$node->id}");
        $this->assertStringContainsString("nodesetproto:{$node->id}:wireguard", $picker);

        $this->tap($tenant, "nodesetproto:{$node->id}:wireguard");

        $this->assertSame('wireguard', $node->fresh()->protocol);
    }
}
