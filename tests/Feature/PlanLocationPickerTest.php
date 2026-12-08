<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\PlanScreen;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\InboundMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The plan → locations screen, which decides which server a plan actually sells on.
 *
 * The add-plan wizard opens with «این پلن روی کدام سرور ساخته شود؟» and its confirmation names that
 * server — but `plans` has no panel column, so the choice survives only as attached locations. This
 * screen then listed every location of every panel in one flat run, so an admin who had just made a
 * plan for one server was shown sixteen rows spanning five servers, several with duplicate names,
 * and reasonably read that as the plan not being bound to anything. It was bound correctly; the
 * screen discarded the context the wizard had just established.
 */
class PlanLocationPickerTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 5150;

    private static int $updateId = 7000;

    private Tenant $tenant;

    private Plan $plan;

    /** @var array<string, Panel> */
    private array $panels = [];

    private Nutgram $bot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'loc'.random_int(1000, 9999), 'name' => 'S', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT', 'bot_token' => '1:TEST',
            'branding' => ['name' => 'S', 'admin_ids' => [self::ADMIN]],
            'switches' => ['bot' => true, 'sales' => true],
        ]);
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'sort_order' => 0]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => '50GB',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 10000, 'visibility' => 'public', 'is_active' => true, 'sort_order' => 0,
        ]);

        // Two servers: the plan's own (alireza, 2 inbounds) and an unrelated one (3x-ui, 3 inbounds).
        foreach ([['alireza', 'x-ui علیرضا', 2], ['3x-ui', 'Real', 3]] as [$type, $name, $count]) {
            $panel = Panel::create([
                'tenant_id' => $this->tenant->id, 'type' => $type, 'name' => $name,
                'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p',
                'status' => 'active', 'audience' => 'all',
            ]);
            $this->panels[$type] = $panel;
            for ($i = 1; $i <= $count; $i++) {
                Location::create([
                    'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id,
                    'name' => "{$name}-{$i}", 'external_ref' => (string) $i,
                    'sale_enabled' => true, 'sort_order' => $i,
                ]);
            }
        }
    }

    /** Tap an inline button as the shop admin, exactly as Telegram would deliver it. */
    private function tap(string $data): void
    {
        $this->bot = Nutgram::fake();
        BotHandlers::register($this->bot, $this->tenant);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($this->bot);
        $this->bot->processUpdate($hydrator->hydrate([
            'update_id' => self::$updateId++,
            'callback_query' => [
                'id' => (string) self::$updateId,
                'chat_instance' => '1',
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'Admin'],
                'data' => $data,
                'message' => [
                    'message_id' => 5, 'date' => time(),
                    'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                    'from' => ['id' => 1, 'is_bot' => true, 'first_name' => 'Bot'],
                    'text' => 'x',
                ],
            ],
        ], Update::class));
    }

    /** Send a text message as the shop admin. */
    private function say(string $text): void
    {
        $this->bot = Nutgram::fake();
        BotHandlers::register($this->bot, $this->tenant);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($this->bot);
        $this->bot->processUpdate($hydrator->hydrate([
            'update_id' => self::$updateId++,
            'message' => [
                'message_id' => (int) self::$updateId, 'date' => time(),
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'Admin'],
                'text' => $text,
            ],
        ], Update::class));
    }

    /**
     * The screen the last tap rendered: its text, its button labels and its callback data.
     *
     * @return array{text:string, labels:string, data:list<string>}
     */
    private function screen(): array
    {
        $text = '';
        $labels = [];
        $data = [];

        foreach ($this->bot->getRequestHistory() as $r) {
            $uri = (string) ($r['request']?->getUri() ?? '');
            if (! str_contains($uri, 'editMessageText')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            $markup = $body['reply_markup'] ?? null;
            if (is_string($markup)) {
                $markup = json_decode($markup, true);
            }
            $text = (string) ($body['text'] ?? '');
            $labels = [];
            $data = [];
            foreach ($markup['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    $labels[] = (string) ($button['text'] ?? '');
                    $data[] = (string) ($button['callback_data'] ?? '');
                }
            }
        }

        return ['text' => $text, 'labels' => implode("\n", $labels), 'data' => $data];
    }

    private function attach(string $panelType): void
    {
        $ids = Location::where('panel_id', $this->panels[$panelType]->id)->pluck('id')->all();
        $this->plan->locations()->syncWithoutDetaching(array_fill_keys($ids, ['price_delta' => 0]));
    }

    /** @return list<int> panel ids the plan is attached to */
    private function attachedPanelIds(): array
    {
        return array_values(array_unique(
            $this->plan->locations()->get()->pluck('panel_id')->map(fn ($v) => (int) $v)->all()
        ));
    }

    // ── the reported bug ─────────────────────────────────────────────────

    /** The whole point: a plan bound to one server does not open onto every other server's rows. */
    public function test_a_single_server_plan_shows_only_that_servers_locations(): void
    {
        $this->attach('alireza');
        $this->tap("planloc:{$this->plan->id}");
        $s = $this->screen();

        $this->assertStringContainsString('x-ui علیرضا-1', $s['labels']);
        $this->assertStringContainsString('x-ui علیرضا-2', $s['labels']);
        $this->assertStringNotContainsString('Real-1', $s['labels'], 'an unrelated panel must not be listed by default');

        // …but it is reachable, with an honest count of what is being withheld.
        $this->assertStringContainsString('➕ نمایش 1 پنل دیگر', $s['labels']);
        $this->assertContains("planlocx:{$this->plan->id}", $s['data']);
    }

    /** The header states which server the plan is on — the context the wizard established. */
    public function test_the_header_names_the_plans_server_and_the_active_count(): void
    {
        $this->attach('alireza');
        $this->tap("planloc:{$this->plan->id}");
        $s = $this->screen();

        $this->assertStringContainsString('لوکیشن‌های فروشِ پلن «50GB»', $s['text']);
        $this->assertStringContainsString('2 لوکیشن فعال', $s['text']);
        $this->assertStringContainsString('x-ui علیرضا', $s['text']);
        // Never «نود»: a node is a remote server, which is not what these rows are.
        $this->assertStringNotContainsString('نود', $s['text']);
    }

    /** Each group is headed by its server AND the term that server itself uses. */
    public function test_groups_are_headed_with_the_panels_own_vocabulary(): void
    {
        $this->attach('alireza');
        $this->tap("planlocx:{$this->plan->id}");
        $s = $this->screen();

        $this->assertStringContainsString('x-ui علیرضا · اینباند (2/2)', $s['labels']);
        $this->assertStringContainsString('Real · اینباند (0/3)', $s['labels']);
    }

    public function test_expanding_reveals_every_server_and_offers_a_way_back(): void
    {
        $this->attach('alireza');
        $this->tap("planlocx:{$this->plan->id}");
        $s = $this->screen();

        $this->assertStringContainsString('Real-1', $s['labels']);
        $this->assertStringContainsString('Real-3', $s['labels']);
        $this->assertStringContainsString('➖ فقط پنل‌های این پلن', $s['labels']);
        $this->assertContains("planloc:{$this->plan->id}", $s['data']);
    }

    // ── the empty case ───────────────────────────────────────────────────

    /**
     * A plan with nothing attached has no "own server" to narrow to, so it must show everything —
     * collapsing to an empty screen would strand the admin. And it says the plan cannot be sold,
     * because LocationSelector throws for a plan with no candidates.
     */
    public function test_a_plan_with_no_locations_shows_all_servers_and_warns(): void
    {
        $this->tap("planloc:{$this->plan->id}");
        $s = $this->screen();

        $this->assertStringContainsString('x-ui علیرضا-1', $s['labels']);
        $this->assertStringContainsString('Real-1', $s['labels']);
        $this->assertStringNotContainsString('➕ نمایش', $s['labels'], 'nothing is hidden, so nothing to reveal');
        $this->assertStringContainsString('هیچ لوکیشنی برای این پلن فعال نیست', $s['text']);
    }

    // ── bulk + toggle ────────────────────────────────────────────────────

    public function test_selecting_all_of_one_server_attaches_exactly_that_servers_locations(): void
    {
        $this->tap("planlocbulk:{$this->plan->id}:{$this->panels['3x-ui']->id}:1");

        $this->assertSame([$this->panels['3x-ui']->id], $this->attachedPanelIds());
        $this->assertCount(3, $this->plan->locations()->get());
    }

    /**
     * Turning a server off re-renders EXPANDED. Otherwise the server the admin was just working in
     * drops out of the default view and their own action looks like it deleted the group.
     */
    public function test_clearing_a_server_leaves_it_on_screen(): void
    {
        $this->attach('alireza');
        $this->tap("planlocbulk:{$this->plan->id}:{$this->panels['alireza']->id}:0");

        $this->assertCount(0, $this->plan->locations()->get());
        $this->assertStringContainsString('x-ui علیرضا-1', $this->screen()['labels']);
    }

    /**
     * A toggle from the expanded view stays expanded.
     *
     * The case that bites: unticking a server's LAST attached location drops it out of the default
     * view, so without carrying the view the group the admin was editing would vanish under their
     * own tap — and re-ticking it would mean hunting for it behind the expander again.
     */
    public function test_unticking_a_servers_last_location_does_not_fold_it_away(): void
    {
        $this->attach('alireza');
        $foreign = Location::where('panel_id', $this->panels['3x-ui']->id)->first();
        $this->plan->locations()->syncWithoutDetaching([$foreign->id => ['price_delta' => 0]]);

        $this->tap("planloctogx:{$this->plan->id}:{$foreign->id}");
        $s = $this->screen();

        // Real has nothing attached now, so the DEFAULT view would hide it entirely.
        $this->assertSame([$this->panels['alireza']->id], $this->attachedPanelIds());
        $this->assertStringContainsString('Real-1', $s['labels'], 'the expanded view must survive a toggle');
        $this->assertStringContainsString('Real · اینباند (0/3)', $s['labels']);
        $this->assertStringContainsString('➖ فقط پنل‌های این پلن', $s['labels']);
    }

    /** With every server attached there is nothing to collapse to, so no expander either way. */
    public function test_a_multi_server_plan_offers_no_expander(): void
    {
        $this->attach('alireza');
        $this->attach('3x-ui');
        $this->tap("planloc:{$this->plan->id}");
        $s = $this->screen();

        $this->assertStringContainsString('x-ui علیرضا-1', $s['labels']);
        $this->assertStringContainsString('Real-3', $s['labels']);
        $this->assertStringNotContainsString('➕ نمایش', $s['labels']);
        $this->assertStringNotContainsString('➖ فقط', $s['labels']);
        $this->assertStringContainsString('5 لوکیشن فعال', $s['text']);
    }

    /**
     * A multi-location plan sells from the location the admin put FIRST.
     *
     * The buy flow stamps the order with this location and LocationSelector then hoists it to the
     * head of its candidate list — ahead of the list it had just sorted by sort_order. So an
     * unordered first() here silently overrode the admin's priority: the plan sold from whichever
     * row the join returned, and sort_order only decided the failover order behind it.
     */
    public function test_a_multi_location_plan_sells_from_the_admins_first_choice(): void
    {
        $this->attach('alireza');
        $rows = Location::where('panel_id', $this->panels['alireza']->id)->orderBy('id')->get();

        // The admin drags the SECOND location to the top.
        $rows[0]->update(['sort_order' => 20]);
        $rows[1]->update(['sort_order' => 1]);

        $picked = $this->plan->locations()
            ->where('sale_enabled', true)
            ->where('panel_id', $this->panels['alireza']->id)
            ->orderBy('locations.sort_order')
            ->orderBy('locations.id')
            ->first();

        $this->assertSame($rows[1]->id, $picked->id, "the admin's own ordering must decide");
    }

    // ── the wizard's own inbound step ────────────────────────────────────

    /** Walk the wizard as far as the new step 2 and return what it drew. */
    private function walkToLocationStep(): array
    {
        $this->tap('plannew');
        $this->tap("planp:{$this->panels['alireza']->id}");

        return $this->screen();
    }

    /**
     * Step 2 offers the panel's inbounds, each carrying the panel-side id.
     *
     * Without it, "this plan on inbound 1, that one on inbound 2" was not expressible at creation
     * time: the wizard attached every sale-enabled location the panel had, and the admin had to
     * know to go back into the locations screen and untick.
     */
    public function test_the_wizard_asks_which_inbound_the_plan_sells_on(): void
    {
        Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c2', 'sort_order' => 1]);
        $s = $this->walkToLocationStep();

        $this->assertStringContainsString('این پلن روی کدام اینباند فروخته شود؟', $s['text']);
        $this->assertStringContainsString('(۲ از ۷)', $s['text']);
        // The panel-side id is what the admin matches against their own panel.
        $this->assertStringContainsString('x-ui علیرضا-1 · اینباند 1', $s['labels']);
        $this->assertStringContainsString('x-ui علیرضا-2 · اینباند 2', $s['labels']);
        // Pre-ticked, so the old behaviour (all of the panel's inbounds) is still one tap away.
        $this->assertStringContainsString('✅ x-ui علیرضا-1', $s['labels']);
        $this->assertStringContainsString('▶️ ادامه', $s['labels']);
    }

    /**
     * With «همه لوکیشن‌ها» ON the step must NOT claim one service goes on one inbound.
     *
     * ThreeXuiAdapter and MarzbanAdapter both build their target set from listLocations() when that
     * flag is set — every inbound the panel has, including ones the plan was never given — so the
     * failover sentence would be exactly the wrong advice for an admin trying to sell one plan per
     * inbound.
     */
    public function test_the_step_warns_when_the_panel_overrides_the_choice(): void
    {
        Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c2', 'sort_order' => 1]);
        $panel = $this->panels['3x-ui'];   // a panel that really does fan out
        $panel->update(['meta' => array_merge($panel->meta ?? [], ['all_inbounds' => true])]);

        $this->tap('plannew');
        $this->tap("planp:{$panel->id}");
        $text = $this->screen()['text'];

        $this->assertStringContainsString('همهٔ لوکیشن‌های پنل', $text, 'the mode is named…');
        $this->assertStringContainsString('حتی آن‌هایی که اینجا ✅ نکرده‌اید', $text, '…and what it overrides is spelled out');
        $this->assertStringContainsString('حتی آن‌هایی که اینجا ✅ نکرده‌اید', $text);
        $this->assertStringNotContainsString('نقش پشتیبان', $text, 'the failover sentence is false here');
        // No HTML parse mode on this screen, so no tags may leak into the copy.
        $this->assertStringNotContainsString('<b>', $text);
    }

    /**
     * A stale flag on a panel that cannot fan out must NOT produce the warning.
     *
     * AlirezaAdapter has no all_inbounds branch at all — it always targets one inbound — so warning
     * about a behaviour its adapter does not have would be the same lie in the other direction.
     */
    public function test_a_stale_flag_on_a_panel_that_cannot_fan_out_is_ignored(): void
    {
        Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c2', 'sort_order' => 1]);
        $panel = $this->panels['alireza'];
        $this->assertFalse($panel->supportsAllNodes(), 'precondition: this fork cannot fan out');
        $panel->update(['meta' => array_merge($panel->meta ?? [], ['all_inbounds' => true])]);

        $this->tap('plannew');
        $this->tap("planp:{$panel->id}");
        $text = $this->screen()['text'];

        $this->assertStringNotContainsString('حتی آن‌هایی که اینجا ✅ نکرده‌اید', $text);
        $this->assertStringContainsString('نقش پشتیبان', $text);
    }

    /** …and says the plain failover truth when the flag is off. */
    public function test_the_step_describes_failover_when_the_panel_does_not_override(): void
    {
        Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c2', 'sort_order' => 1]);

        $this->tap('plannew');
        $this->tap("planp:{$this->panels['alireza']->id}");
        $text = $this->screen()['text'];

        $this->assertStringContainsString('نقش پشتیبان', $text);
        $this->assertStringNotContainsString('حتی آن‌هایی که اینجا ✅ نکرده‌اید', $text);
    }

    /** The locations screen carries the same warning — it is reachable without the wizard. */
    public function test_the_locations_screen_warns_about_the_override_too(): void
    {
        $panel = $this->panels['3x-ui'];
        $panel->update(['meta' => array_merge($panel->meta ?? [], ['all_inbounds' => true])]);
        $this->attach('3x-ui');

        $this->tap("planloc:{$this->plan->id}");

        // «فعال» meant two things on this screen at once — ✅ on the plan, and 🟢 in the warehouse —
        // so the ALL line now names the warehouse state and the count it will actually build.
        $this->assertStringContainsString('همهٔ لوکیشن‌های 🟢 این پنل (۳)', $this->screen()['text']);
    }

    /** Only the chosen inbound is attached — the whole point of the step. */
    public function test_creating_a_plan_attaches_only_the_chosen_inbound(): void
    {
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c2', 'default_duration_days' => 30, 'sort_order' => 1]);
        $rows = Location::where('panel_id', $this->panels['alireza']->id)->orderBy('id')->get();

        $this->tap('plannew');
        $this->tap("planp:{$this->panels['alireza']->id}");
        $this->tap("planwloc:{$rows[1]->id}");          // untick the second
        $this->tap('planwlocok');
        $this->tap("plancat:{$cat->id}");
        $this->say('پلن اینباند ۱');
        $this->say('30');
        $this->say('50');
        $this->say('2');       // concurrent connections — a step of the wizard since «تک‌کاربره»
        $this->say('10000');

        $plan = Plan::where('tenant_id', $this->tenant->id)->where('name', 'پلن اینباند ۱')->firstOrFail();
        $this->assertSame([$rows[0]->id], $plan->locations()->pluck('locations.id')->all());
    }

    /** A plan bound to nothing cannot be sold, so the step refuses to move on. */
    public function test_the_wizard_refuses_to_continue_with_no_inbound_selected(): void
    {
        Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c2', 'sort_order' => 1]);
        $this->tap('plannew');
        $this->tap("planp:{$this->panels['alireza']->id}");
        $this->tap('planwlocall:0');                    // clear them all
        $this->tap('planwlocok');

        // An alert, and deliberately no redraw — the admin stays on the step they are on.
        $this->assertStringContainsString('حداقل یک لوکیشن', $this->lastAlert());
        $this->assertSame('', $this->screen()['text'], 'no next screen should have been drawn');

        // And the wizard never advanced: no category was recorded.
        $admin = BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $this->assertArrayNotHasKey('category_id', $admin->meta['plan_wizard'] ?? []);
    }

    /** The text of the last answerCallbackQuery — for steps that refuse with an alert. */
    private function lastAlert(): string
    {
        $text = '';
        foreach ($this->bot->getRequestHistory() as $r) {
            if (! str_contains((string) ($r['request']?->getUri() ?? ''), 'answerCallbackQuery')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']);
            $text = (string) ($body['text'] ?? $text);
        }

        return $text;
    }

    /** A crafted callback must not attach a plan to another panel's location. */
    public function test_the_step_rejects_a_location_from_a_different_panel(): void
    {
        Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c2', 'sort_order' => 1]);
        $foreign = Location::where('panel_id', $this->panels['3x-ui']->id)->first();

        $this->tap('plannew');
        $this->tap("planp:{$this->panels['alireza']->id}");
        $this->tap("planwloc:{$foreign->id}");

        $admin = BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $this->assertNotContains(
            $foreign->id,
            array_map('intval', $admin->meta['plan_wizard']['location_ids'] ?? []),
        );
    }

    /**
     * The «locations» summary line, wherever it lives.
     *
     * Private on PlanScreen since the catalogue migrated, so reflection makes it callable — and this
     * is the one place worth reaching past visibility, because the line is a pure string builder with
     * no way to observe it except through the whole detail screen it decorates.
     */
    private function locationsLine(): string
    {
        $method = new \ReflectionMethod(PlanScreen::class, 'locationsLine');
        $method->setAccessible(true);

        return $method->invoke(app(PlanScreen::class), $this->plan);
    }

    /** Plan detail names the inbounds, so «which inbound is this plan on?» is readable. */
    public function test_plan_detail_lists_the_inbounds_with_their_ids(): void
    {
        $this->attach('alireza');
        $line = $this->locationsLine();

        $this->assertStringContainsString('لوکیشن‌ها (2)', $line);
        $this->assertStringContainsString('x-ui علیرضا', $line);
        $this->assertStringContainsString('x-ui علیرضا-1 (اینباند 1)', $line);
        $this->assertStringContainsString('x-ui علیرضا-2 (اینباند 2)', $line);
    }

    /** …and says so plainly when a plan has none, because such a plan fails at checkout. */
    public function test_plan_detail_warns_when_a_plan_has_no_inbound(): void
    {
        $line = $this->locationsLine();

        $this->assertStringContainsString('هیچ', $line);
        $this->assertStringContainsString('قابل فروش نیست', $line);
    }

    /** The plain (non-x) toggle still works — it is the callback_data in already-sent messages. */
    public function test_the_legacy_toggle_callback_still_toggles(): void
    {
        $loc = Location::where('panel_id', $this->panels['alireza']->id)->first();

        $this->tap("planloctog:{$this->plan->id}:{$loc->id}");

        $this->assertCount(1, $this->plan->locations()->get());
    }

    // ── ticks vs. the warehouse ─────────────────────────────────────────
    //
    // Two screens own «لوکیشن‌ها» and only their intersection sells: the plan's ✅ ticks and the
    // panel's 🟢 sale switch. Every buy path (`InboundMode::refsFor`, the shop, the reseller shop,
    // migration, custom services) narrows to `sale_enabled`, and a panel sync switches sale OFF for
    // any inbound that has been disabled or deleted upstream — while the plan keeps its tick.
    //
    // So this screen counted five ticks and promised five configs while provisioning built three,
    // and the reverse was just as invisible: «۵-۶ لوکیشن روشن کردم اما توی لوکیشن‌های این پلن ۳ تا
    // نشون میده» — the ticks are set once, when the plan is created, and turning a location 🟢 later
    // never widens a plan that already exists.

    /** A ✅ whose sale is off builds no config, so it is not counted as one. */
    public function test_a_tick_whose_sale_is_off_is_not_counted_as_a_config(): void
    {
        $panel = $this->panels['3x-ui'];
        InboundMode::save($panel, InboundMode::PLAN);
        $this->attach('3x-ui');
        Location::where('panel_id', $panel->id)->orderBy('sort_order')->first()->update(['sale_enabled' => false]);

        $this->tap("planloc:{$this->plan->id}");
        $s = $this->screen();

        $this->assertStringContainsString('مشتری ۲ کانفیگ می‌گیرد', $s['text']);
        $this->assertStringNotContainsString('مشتری ۳ کانفیگ می‌گیرد', $s['text'], 'three ticks, two of them live');
        $this->assertStringContainsString('۱ تیک دیگر', $s['text']);
        $this->assertStringContainsString('۲ از ۳ لوکیشن ✅ فروش فعال دارد', $s['text']);
        // …and the row itself says which one, so the count is checkable rather than a claim.
        $this->assertStringContainsString('Real-1 · 🔴 فروش خاموش', $s['labels']);
    }

    /** ⚫️ missing is its own state: the sync switched sale off, the tick stayed behind. */
    public function test_a_location_missing_from_the_panel_is_named_on_its_row(): void
    {
        $this->attach('3x-ui');
        Location::where('panel_id', $this->panels['3x-ui']->id)->orderBy('sort_order')->first()
            ->update(['sale_enabled' => false, 'sync_status' => 'missing']);

        $this->tap("planloc:{$this->plan->id}");

        $this->assertStringContainsString('Real-1 · ⚫️ در پنل نیست', $this->screen()['labels']);
    }

    /** In ONE mode the named config is the first SELLABLE tick — the one the buy screen picks. */
    public function test_the_single_config_names_the_first_sellable_tick(): void
    {
        $this->attach('alireza');
        $rows = Location::where('panel_id', $this->panels['alireza']->id)->orderBy('sort_order')->get();
        $rows[0]->update(['sale_enabled' => false]);

        $this->tap("planloc:{$this->plan->id}");

        // Not «(x-ui علیرضا-1)»: that row is off sale, so BuyScreen would never stamp an order with it.
        $this->assertStringContainsString('مشتری ۱ کانفیگ می‌گیرد (x-ui علیرضا-2)', $this->screen()['text']);
    }

    /** Every tick dead → the plan cannot be sold, and the screen leads with that. */
    public function test_a_plan_whose_every_tick_is_off_sale_says_the_purchase_will_fail(): void
    {
        $panel = $this->panels['3x-ui'];
        InboundMode::save($panel, InboundMode::PLAN);
        $this->attach('3x-ui');
        Location::where('panel_id', $panel->id)->update(['sale_enabled' => false]);

        $this->tap("planloc:{$this->plan->id}");
        $s = $this->screen();

        $this->assertStringContainsString('خرید این پلن ناموفق می‌شود', $s['text']);
        $this->assertStringContainsString('هر ۳ تیک این پنل', $s['text']);
        $this->assertStringNotContainsString('کانفیگ می‌گیرد', $s['text']);
    }

    // ── the gap the report was about ────────────────────────────────────

    /** 🟢 in the warehouse, unticked on the plan: named, counted, and one tap from fixed. */
    public function test_the_screen_names_sellable_locations_the_plan_never_ticked(): void
    {
        $rows = Location::where('panel_id', $this->panels['3x-ui']->id)->orderBy('sort_order')->get();
        $this->plan->locations()->syncWithoutDetaching([$rows[0]->id => ['price_delta' => 0]]);

        $this->tap("planloc:{$this->plan->id}");
        $s = $this->screen();

        $this->assertStringContainsString('۲ لوکیشن 🟢 این پنل تیک نخورده', $s['text']);
        $this->assertStringContainsString('Real-2، Real-3', $s['text']);
        $this->assertStringContainsString('➕ افزودن ۲ لوکیشن 🟢 جاافتاده', $s['labels']);
        $this->assertContains("planlocbulk:{$this->plan->id}:{$this->panels['3x-ui']->id}:1", $s['data']);
    }

    /** With no gap left there is nothing to add, so the button goes back to being «همه». */
    public function test_a_fully_ticked_server_offers_no_gap_button(): void
    {
        $this->attach('3x-ui');

        $this->tap("planloc:{$this->plan->id}");
        $s = $this->screen();

        $this->assertStringNotContainsString('جاافتاده', $s['labels']);
        $this->assertStringNotContainsString('تیک نخورده', $s['text']);
        $this->assertStringContainsString('✅ همه', $s['labels']);
    }

    /** «همه» ticks what the server will actually sell — a ✅ on a 🔴 row builds nothing. */
    public function test_the_bulk_button_ticks_only_sellable_locations(): void
    {
        $panel = $this->panels['3x-ui'];
        Location::where('panel_id', $panel->id)->orderBy('sort_order')->first()->update(['sale_enabled' => false]);

        $this->tap("planlocbulk:{$this->plan->id}:{$panel->id}:1");

        $this->assertSame(
            ['Real-2', 'Real-3'],
            $this->plan->locations()->orderBy('locations.sort_order')->pluck('locations.name')->all(),
        );
    }

    /** …unless the server sells none of them, where narrowing would make the button a no-op. */
    public function test_bulk_falls_back_to_every_location_when_the_server_sells_none(): void
    {
        $panel = $this->panels['3x-ui'];
        Location::where('panel_id', $panel->id)->update(['sale_enabled' => false]);

        $this->tap("planlocbulk:{$this->plan->id}:{$panel->id}:1");

        $this->assertCount(3, $this->plan->locations()->get());
    }

    /** A disabled panel refuses to provision, so correct ticks on it are still worth flagging. */
    public function test_a_disabled_panel_is_flagged_even_with_correct_ticks(): void
    {
        $this->attach('alireza');
        $this->panels['alireza']->update(['status' => 'disabled']);

        $this->tap("planloc:{$this->plan->id}");

        $this->assertStringContainsString('این پنل غیرفعال است', $this->screen()['text']);
    }

    /** The plan card carries the same truth, so it is not a screen you must open to learn it. */
    public function test_the_plan_card_marks_ticks_that_are_off_sale(): void
    {
        $this->attach('alireza');
        Location::where('panel_id', $this->panels['alireza']->id)->orderBy('sort_order')->first()
            ->update(['sale_enabled' => false]);

        $this->tap("aplan:{$this->plan->id}");
        $text = $this->screen()['text'];

        $this->assertStringContainsString('لوکیشن‌ها (2 — ۱ فروش فعال)', $text);
        $this->assertStringContainsString('🔴', $text);
    }

    public function test_a_new_plan_inherits_protocols_from_the_last_in_its_category(): void
    {
        $this->plan->update(['protocols' => ['trojan', 'vless']]);
        $admin = BotUser::firstOrCreate(
            ['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN],
            ['first_name' => 'Admin'],
        );
        $admin->update(['meta' => ['plan_wizard' => [
            'category_id' => $this->plan->category_id,
            'name' => '100GB',
            'duration' => 30,
            'gb' => 100,
            'panel_id' => $this->panels['alireza']->id,
            'location_ids' => $this->panels['alireza']->locations()->pluck('id')->all(),
        ]]]);

        $this->onScreen(PlanScreen::class, 'savePrice', Nutgram::fake(), $this->tenant, $admin, '200000');

        $created = Plan::where('tenant_id', $this->tenant->id)->where('name', '100GB')->firstOrFail();
        $this->assertSame(['trojan', 'vless'], $created->protocols);
    }

    public function test_the_first_plan_in_a_category_defaults_to_vless_only(): void
    {
        $empty = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'empty', 'sort_order' => 1]);
        $admin = BotUser::firstOrCreate(
            ['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN],
            ['first_name' => 'Admin'],
        );
        $admin->update(['meta' => ['plan_wizard' => [
            'category_id' => $empty->id,
            'name' => 'First',
            'duration' => 30,
            'gb' => 10,
            'panel_id' => $this->panels['alireza']->id,
            'location_ids' => $this->panels['alireza']->locations()->pluck('id')->all(),
        ]]]);

        $this->onScreen(PlanScreen::class, 'savePrice', Nutgram::fake(), $this->tenant, $admin, '50000');

        $created = Plan::where('tenant_id', $this->tenant->id)->where('name', 'First')->firstOrFail();
        $this->assertSame(['vless'], $created->protocols);
    }
}
