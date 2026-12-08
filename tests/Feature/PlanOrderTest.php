<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\PlanOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The order plans appear in, which an admin could not change.
 *
 * Reported as «اینو هر کار می‌کنم بالا نمیره», and the field was not merely awkward — it was unable
 * to do the thing it named. Every plan was created at `sort_order = 0`, the shop sorts ASCENDING, and
 * the setter clamped with `max(0, …)`: to lift a plan above the others an admin needed a number below
 * zero, and zero was the floor. Every value they could send moved it down or did nothing.
 *
 * The second half was invisible and worse: with the whole catalogue tied at 0, the storefront's order
 * was whatever the database returned, and the admin list sorted by category/duration/price — so there
 * were three different «orders» and none of them was the one being edited.
 */
class PlanOrderTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5551;

    /** @return array{tenant:Tenant,category:Category,panel:Panel,location:Location} */
    private function shop(): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'VIP', 'is_visible' => true]);

        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return compact('tenant', 'category', 'panel', 'location');
    }

    /** The seller's catalogue from the screenshot: 10, 20, 50, 100 — and 30 added last. */
    private function plans(array $shop, array $gbs, int $sortOrder = 0): array
    {
        $made = [];
        foreach ($gbs as $gb) {
            $plan = Plan::create([
                'tenant_id' => $shop['tenant']->id, 'category_id' => $shop['category']->id,
                'name' => "{$gb} گیگ", 'duration_days' => 30, 'data_limit_gb' => $gb,
                'protocols' => ['vless'], 'price_retail' => $gb * 5000,
                'visibility' => 'public', 'is_active' => true, 'sort_order' => $sortOrder,
            ]);
            $plan->locations()->syncWithoutDetaching([$shop['location']->id => ['price_delta' => 0]]);
            $made[$gb] = $plan;
        }

        return $made;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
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

    /** @return list<string> plan names in the order a customer would see them */
    private function order(array $shop): array
    {
        return $shop['category']->plans()
            ->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')
            ->pluck('name')->all();
    }

    // ── the bug ─────────────────────────────────────────────────────────

    public function test_the_last_plan_can_finally_be_moved_to_the_top(): void
    {
        // The exact reported case: «۳۰ گیگ» added after the others and stuck at the bottom.
        $shop = $this->shop();
        $plans = $this->plans($shop, [10, 20, 50, 100, 30]);

        $before = $this->order($shop);
        $this->assertSame('30 گیگ', $before[4], 'the newest plan starts at the bottom, as reported');

        // Three nudges up, from fifth to second.
        foreach (range(1, 3) as $ignored) {
            $this->tap($shop['tenant'], 'pmove:up:'.$plans[30]->id);
        }

        $this->assertSame(['10 گیگ', '30 گیگ', '20 گیگ', '50 گیگ', '100 گیگ'], $this->order($shop));
    }

    public function test_one_nudge_moves_a_plan_exactly_one_place(): void
    {
        $shop = $this->shop();
        $plans = $this->plans($shop, [10, 20, 50]);

        $this->tap($shop['tenant'], 'pmove:up:'.$plans[50]->id);

        $this->assertSame(['10 گیگ', '50 گیگ', '20 گیگ'], $this->order($shop));
    }

    public function test_moving_down_is_the_mirror_of_moving_up(): void
    {
        $shop = $this->shop();
        $plans = $this->plans($shop, [10, 20, 50]);

        $this->tap($shop['tenant'], 'pmove:down:'.$plans[10]->id);

        $this->assertSame(['20 گیگ', '10 گیگ', '50 گیگ'], $this->order($shop));
    }

    public function test_the_ends_are_a_no_op_not_an_error(): void
    {
        // A keyboard sitting in a chat can ask to move the first plan up.
        $shop = $this->shop();
        $plans = $this->plans($shop, [10, 20]);

        $this->tap($shop['tenant'], 'pmove:up:'.$plans[10]->id);
        $this->tap($shop['tenant'], 'pmove:down:'.$plans[20]->id);

        $this->assertSame(['10 گیگ', '20 گیگ'], $this->order($shop));
    }

    // ── the order is a fact, not a suggestion ───────────────────────────

    public function test_a_whole_category_tied_at_zero_is_given_real_positions(): void
    {
        // Nothing can be swapped while every row holds the same number.
        $shop = $this->shop();
        $plans = $this->plans($shop, [10, 20, 50]);

        PlanOrder::normalize($plans[10]);

        $this->assertSame([1, 2, 3], $shop['category']->plans()
            ->orderBy('sort_order')->pluck('sort_order')->map(fn ($n) => (int) $n)->all());
    }

    public function test_a_new_plan_lands_after_the_ones_already_arranged(): void
    {
        // It used to be born at 0 — i.e. into a tie with everything, ahead of plans the seller had
        // deliberately numbered.
        $shop = $this->shop();
        $this->plans($shop, [10, 20]);
        PlanOrder::normalize(Plan::first());

        $next = PlanOrder::nextFor($shop['tenant']->id, $shop['category']->id);

        $this->assertSame(3, $next);
    }

    public function test_the_position_shown_to_the_admin_is_the_customers_position(): void
    {
        $shop = $this->shop();
        $plans = $this->plans($shop, [10, 20, 50]);

        $this->assertSame([1, 3], PlanOrder::position($plans[10]));
        $this->assertSame([3, 3], PlanOrder::position($plans[50]));

        $this->tap($shop['tenant'], 'pmove:up:'.$plans[50]->id);

        $this->assertSame([2, 3], PlanOrder::position($plans[50]->fresh()));
    }

    public function test_the_plan_screen_states_the_position_and_offers_only_the_moves_that_exist(): void
    {
        $shop = $this->shop();
        $plans = $this->plans($shop, [10, 20, 50]);

        $first = $this->tap($shop['tenant'], 'aplan:'.$plans[10]->id);
        $this->assertStringContainsString('جای این پلن در فروشگاه', $first);
        // The arrows are on the plan's «⚙️ تنظیمات پیشرفته»; the position stays on the card.
        $first = $this->tap($shop['tenant'], 'planadv:'.$plans[10]->id);
        $this->assertStringNotContainsString('pmove:up:'.$plans[10]->id, $first, 'the first plan has nowhere up to go');
        $this->assertStringContainsString('pmove:down:'.$plans[10]->id, $first);

        $last = $this->tap($shop['tenant'], 'planadv:'.$plans[50]->id);
        $this->assertStringContainsString('pmove:up:'.$plans[50]->id, $last);
        $this->assertStringNotContainsString('pmove:down:'.$plans[50]->id, $last);
    }

    // ── scope ───────────────────────────────────────────────────────────

    public function test_a_move_never_reaches_another_category(): void
    {
        $shop = $this->shop();
        $mine = $this->plans($shop, [10, 20]);

        $other = Category::create(['tenant_id' => $shop['tenant']->id, 'name' => 'Other', 'is_visible' => true]);
        $theirs = Plan::create([
            'tenant_id' => $shop['tenant']->id, 'category_id' => $other->id, 'name' => 'other-plan',
            'duration_days' => 30, 'data_limit_gb' => 5, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true, 'sort_order' => 0,
        ]);

        $this->tap($shop['tenant'], 'pmove:up:'.$mine[20]->id);

        $this->assertSame(0, (int) $theirs->fresh()->sort_order, "another category's numbering is untouched");
        $this->assertSame(['20 گیگ', '10 گیگ'], $this->order($shop));
    }

    public function test_a_move_never_reaches_another_shop(): void
    {
        $shop = $this->shop();
        $mine = $this->plans($shop, [10, 20]);

        $other = Tenant::create([
            'slug' => 'other', 'name' => 'O', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '2:T', 'bot_username' => 'obot', 'branding' => [],
        ]);
        $otherCat = Category::create(['tenant_id' => $other->id, 'name' => 'c', 'is_visible' => true]);
        $foreign = Plan::create([
            'tenant_id' => $other->id, 'category_id' => $otherCat->id, 'name' => 'theirs',
            'duration_days' => 30, 'data_limit_gb' => 5, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true, 'sort_order' => 0,
        ]);

        // The other shop's plan id, sent to this shop's bot.
        $this->tap($shop['tenant'], 'pmove:up:'.$foreign->id);

        $this->assertSame(0, (int) $foreign->fresh()->sort_order);
        $this->assertSame(['10 گیگ', '20 گیگ'], $this->order($shop));
    }

    public function test_a_customer_cannot_rearrange_the_shop(): void
    {
        $shop = $this->shop();
        $plans = $this->plans($shop, [10, 20]);

        $this->tap($shop['tenant'], 'pmove:up:'.$plans[20]->id, from: self::CUSTOMER);

        $this->assertSame(['10 گیگ', '20 گیگ'], $this->order($shop));
    }

    public function test_a_plan_switched_off_keeps_its_place_in_the_arrangement(): void
    {
        // Renumbering around a disabled plan would shuffle the shop the moment it came back.
        $shop = $this->shop();
        $plans = $this->plans($shop, [10, 20, 50]);
        $plans[20]->update(['is_active' => false]);

        PlanOrder::normalize($plans[10]);
        $plans[20]->update(['is_active' => true]);

        $this->assertSame(['10 گیگ', '20 گیگ', '50 گیگ'], $this->order($shop));
    }
}
