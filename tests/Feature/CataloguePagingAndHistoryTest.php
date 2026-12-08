<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The last three paged lists in the catalogue, and the history a price never had.
 *
 * ── Paging ──────────────────────────────────────────────────────────────────────────────────
 *
 * `panellocp`, `nodeplansp` and the plan list had no test between them, and they are the lists that
 * grow: a panel with forty inbounds, a node offered on thirty plans. The failure mode is the one the
 * shared Pager bug had — nothing errors, the ninth row is simply absent.
 *
 * The plan list is here for a second reason: it was the one screen doing its own paging arithmetic
 * and drawing its own nav row, which is how it ended up printing the page number CORRECTLY while the
 * shared `Pager` printed «صفحه ۰ از ۴». Two implementations of one thing means only one of them gets
 * fixed. It runs on Pager now, at its own twenty-per-page.
 *
 * ── History ─────────────────────────────────────────────────────────────────────────────────
 *
 * A price edit overwrote the column and left nothing behind, so «قبلاً چند بود؟» — asked by every
 * seller who has ever argued with a customer about a price — had no answer anywhere. It is built on
 * the audit trail rather than a table of its own, which is what lets it show BULK changes too: those
 * are recorded once for the whole catalogue, and this plan's share is recomputed from the operation.
 */
class CataloguePagingAndHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 4401;

    private const CUSTOMER = 4402;

    private int $shops = 0;

    /** @var list<array<string,mixed>> the decoded requests of the last dispatch() */
    private array $sent = [];

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "cph{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:CPH{$n}", 'bot_username' => "cphbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);

        return $tenant;
    }

    private function panel(Tenant $tenant): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'DE',
            'base_url' => 'http://p'.random_int(1, 999999).'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
    }

    private function plan(Tenant $tenant, string $name, int $price, ?Category $category = null): Plan
    {
        return Plan::create([
            'tenant_id' => $tenant->id,
            'category_id' => ($category ?? Category::create([
                'tenant_id' => $tenant->id, 'name' => 'ماهانه', 'is_visible' => true, 'sort_order' => 1,
            ]))->id,
            'name' => $name, 'data_limit_gb' => 30, 'duration_days' => 30, 'price_retail' => $price,
            'is_active' => true, 'is_manual' => false, 'visibility' => 'public',
        ]);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Admin'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Admin'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Admin'],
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
        $this->sent = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
                $this->sent[] = TelegramRequests::decode($r['request']);
            }
        }

        return $out;
    }

    /**
     * The callback of the «بعدی ▶️» the last screen drew. Tapped AS DRAWN, not rebuilt by hand: the
     * paging tests used to type `nodeplansp:{id}:2` themselves, so they passed while the button on
     * page one said `nodeplans:5:2` — which Nutgram reads as `nodeplans:{id}` with id «5:2», and draws
     * page one again. «بعدی» did nothing in production and nothing here noticed.
     */
    private function nextButton(): string
    {
        foreach ($this->sent as $request) {
            foreach ($request['reply_markup']['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    if (str_contains((string) ($button['text'] ?? ''), 'بعدی')) {
                        return (string) $button['callback_data'];
                    }
                }
            }
        }
        $this->fail('the screen drew no «بعدی» button');
    }

    // ── 📦 the plan list, now on the shared pager ──────────────────────

    public function test_a_catalogue_past_one_page_can_be_paged_to_the_end(): void
    {
        $tenant = $this->shop();
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);
        // Sorted by category, then duration, then price — so the dearest is last.
        for ($i = 1; $i <= 25; $i++) {
            $this->plan($tenant, "plan-{$i}", 10000 * $i, $category);
        }

        $first = $this->tap($tenant, 'admin:plans');
        $second = $this->tap($tenant, 'aplanpg:1');

        $this->assertStringContainsString('250,000', $second, 'the dearest plan is unreachable without paging');
        $this->assertStringNotContainsString('250,000', $first);
    }

    /** The bug that made two paginators worth merging: one printed the page number, one did not. */
    public function test_the_page_number_is_one_based_like_every_other_list(): void
    {
        $tenant = $this->shop();
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);
        for ($i = 1; $i <= 25; $i++) {
            $this->plan($tenant, "plan-{$i}", 10000 * $i, $category);
        }

        $body = $this->tap($tenant, 'admin:plans');

        $this->assertStringContainsString('صفحه ۱ از ۲', $body);
        $this->assertStringNotContainsString('صفحه ۰', $body);
        $this->assertStringContainsString('۱/۲', $body, 'and the nav button agrees with it');
    }

    public function test_a_page_past_the_end_lands_on_the_last_one(): void
    {
        $tenant = $this->shop();
        $this->plan($tenant, 'only', 50000);

        $body = $this->tap($tenant, 'aplanpg:40');

        $this->assertStringContainsString('50,000', $body);
    }

    public function test_a_single_page_catalogue_draws_no_nav_at_all(): void
    {
        $tenant = $this->shop();
        $this->plan($tenant, 'one', 50000);

        $body = $this->tap($tenant, 'admin:plans');

        $this->assertStringNotContainsString('aplanpg:', $body);
        $this->assertStringNotContainsString('صفحه', $body);
    }

    // ── 🧩 a panel's locations, and a node's plans ─────────────────────

    public function test_a_panel_with_many_locations_can_be_paged_through(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        for ($i = 1; $i <= 25; $i++) {
            Location::create([
                'tenant_id' => $tenant->id, 'panel_id' => $panel->id,
                'name' => sprintf('loc-%02d', $i), 'external_ref' => (string) $i, 'sale_enabled' => true,
            ]);
        }

        // This screen counts pages from ONE, not zero — a third convention in the same bot, and the
        // reason a test written against Pager's numbering would have silently checked page one twice.
        $first = $this->tap($tenant, "panelloc:{$panel->id}");
        $second = $this->tap($tenant, $this->nextButton());

        $this->assertStringContainsString('loc-25', $second, 'the twenty-fifth inbound has to exist');
        $this->assertStringNotContainsString('loc-25', $first);
        $this->assertStringContainsString('2/2', $second);
    }

    public function test_a_node_offered_on_many_plans_can_be_paged_through(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id,
            'name' => 'DE-1', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);
        for ($i = 1; $i <= 25; $i++) {
            $this->plan($tenant, sprintf('p-%02d', $i), 10000 * $i, $category)
                ->locations()->attach($location->id, ['price_delta' => 0]);
        }

        $first = $this->tap($tenant, "nodeplans:{$location->id}");
        $second = $this->tap($tenant, $this->nextButton());

        $this->assertStringContainsString('p-25', $second, 'the twenty-fifth plan has to be reachable');
        $this->assertStringNotContainsString('p-25', $first);
        $this->assertStringContainsString('2/2', $second);
    }

    public function test_a_customer_cannot_page_a_panels_locations(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id,
            'name' => 'secret-node', 'external_ref' => '1', 'sale_enabled' => true,
        ]);

        $this->assertStringNotContainsString('secret-node', $this->tap($tenant, "panellocp:{$panel->id}:0", from: self::CUSTOMER));
    }

    // ── 🔁 the move-in switch ──────────────────────────────────────────

    /**
     * Whether a customer may move a service ONTO this server.
     *
     * A seller keeps a spare box out of the shop precisely so a customer whose node is filtered can
     * move onto it — and the same seller sometimes needs to close one that is full. The switch is the
     * difference, and nothing tested it.
     */
    public function test_a_server_can_refuse_incoming_moves(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->assertTrue($panel->allowsMoveIn(), 'open until the seller closes it');

        $this->tap($tenant, "panelmovein:{$panel->id}");
        $this->assertFalse($panel->fresh()->allowsMoveIn());

        $this->tap($tenant, "panelmovein:{$panel->id}");
        $this->assertTrue($panel->fresh()->allowsMoveIn());
    }

    public function test_a_customer_cannot_flip_the_move_in_switch(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $this->tap($tenant, "panelmovein:{$panel->id}", from: self::CUSTOMER);

        $this->assertTrue($panel->fresh()->allowsMoveIn());
    }

    // ── 📈 the history a price never had ───────────────────────────────

    public function test_a_hand_edited_price_is_recorded_with_both_numbers(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 'یک ماهه', 100000);

        $this->tap($tenant, "pset:price:{$plan->id}");
        $this->type($tenant, '130000');

        $this->assertSame(130000, (int) $plan->fresh()->price_retail);
        $body = $this->tap($tenant, "planprice:{$plan->id}");
        $this->assertStringContainsString('100,000 تومان ← 130,000 تومان', $body);
        $this->assertStringContainsString('🔺', $body, 'up or down, at a glance');
        $this->assertStringContainsString('Admin', $body, 'and who did it');
    }

    public function test_a_price_set_to_the_same_number_is_not_a_change(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 'یک ماهه', 100000);

        $this->tap($tenant, "pset:price:{$plan->id}");
        $this->type($tenant, '100000');

        $this->assertStringContainsString('تغییر نکرده است', $this->tap($tenant, "planprice:{$plan->id}"));
    }

    public function test_a_cut_is_marked_as_one(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 'یک ماهه', 100000);

        $this->tap($tenant, "pset:price:{$plan->id}");
        $this->type($tenant, '80000');

        $this->assertStringContainsString('🔻', $this->tap($tenant, "planprice:{$plan->id}"));
    }

                    public function test_the_history_states_the_price_it_is_a_history_of(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 'یک ماهه', 100000);

        $body = $this->tap($tenant, "planprice:{$plan->id}");

        $this->assertStringContainsString('قیمت فعلی', $body);
        $this->assertStringContainsString('100,000', $body);
        $this->assertStringContainsString("pset:price:{$plan->id}", $body, 'and the way to change it from here');
    }

    public function test_a_history_never_shows_another_plans_changes(): void
    {
        $tenant = $this->shop();
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);
        $mine = $this->plan($tenant, 'مال من', 100000, $category);
        $other = $this->plan($tenant, 'دیگری', 500000, $category);

        $this->tap($tenant, "pset:price:{$other->id}");
        $this->type($tenant, '640000');

        $body = $this->tap($tenant, "planprice:{$mine->id}");

        $this->assertStringNotContainsString('640,000', $body);
        $this->assertStringContainsString('تغییر نکرده است', $body);
    }

    public function test_a_customer_cannot_read_a_plans_price_history(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 'یک ماهه', 100000);
        $this->tap($tenant, "pset:price:{$plan->id}");
        $this->type($tenant, '130000');

        $this->assertStringNotContainsString('تاریخچهٔ قیمت', $this->tap($tenant, "planprice:{$plan->id}", from: self::CUSTOMER));
    }

    public function test_the_plan_card_leads_to_the_history(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 'یک ماهه', 100000);

        // Card → «⚙️ تنظیمات پیشرفته» → the history.
        $this->assertStringContainsString("planadv:{$plan->id}", $this->tap($tenant, "aplan:{$plan->id}"));
        $this->assertStringContainsString("planprice:{$plan->id}", $this->tap($tenant, "planadv:{$plan->id}"));
    }
}
