<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Category;
use App\Models\Plan;
use App\Models\PlanGroupPrice;
use App\Models\Tenant;
use App\Models\UserGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Walkthrough — «👥 گروه‌های کاربری ← 💰 قیمت پلن‌ها»: list, ➕ pick a plan (by category on a big
 * catalogue), type the price, ✏️ edit, 🗑 with confirm — at the size a real shop reaches (60 plans,
 * every one priced for the group, long hostile names).
 */
class WalkthroughGroupPriceTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 7201;

    private Tenant $tenant;

    private UserGroup $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'walkgrp', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:T', 'bot_username' => 'walkgrpbot', 'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $this->group = UserGroup::create(['tenant_id' => $this->tenant->id, 'name' => 'VIP <b>&', 'discount_percent' => 15]);
    }

    private function owner(): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::OWNER)->first();
    }

    /** @return list<Plan> */
    private function plans(int $n, int $categories = 3): array
    {
        $cats = [];
        for ($c = 0; $c < $categories; $c++) {
            $cats[] = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'دسته <i>'.$c, 'is_visible' => true]);
        }
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = Plan::create([
                'tenant_id' => $this->tenant->id, 'category_id' => $cats[$i % $categories]->id,
                'name' => str_repeat('نام بسیار بلند پلن ', 4).'<b>&'.$i, 'duration_days' => 30, 'data_limit_gb' => 50,
                'protocols' => ['vless'], 'price_retail' => 1_250_000 + $i, 'visibility' => 'public', 'is_active' => true,
            ]);
        }

        return $out;
    }

    public function test_the_whole_journey_add_edit_delete(): void
    {
        [$plan] = $this->plans(3, 1);
        $owner = $this->owner();

        $this->tap($this->tenant, 'admin:groups', self::OWNER);
        $this->assertButton("ugpr:{$this->group->id}");

        $this->tap($this->tenant, "ugpr:{$this->group->id}", self::OWNER);
        $this->assertButton("ugpradd:{$this->group->id}", 'the list has its ➕');
        $this->assertButton('admin:groups');

        $this->tap($this->tenant, "ugpradd:{$this->group->id}", self::OWNER);
        $this->assertButton("ugprset:{$this->group->id}:{$plan->id}");

        $this->tap($this->tenant, "ugprset:{$this->group->id}:{$plan->id}", self::OWNER);
        $this->assertArmed($owner, "ugprice:{$this->group->id}:{$plan->id}");

        // Cancel lands on this group's prices, not the group list.
        $this->tap($this->tenant, 'cancel', self::OWNER);
        $this->assertNoWizard($owner);
        $this->assertButton("ugpradd:{$this->group->id}");

        $this->tap($this->tenant, "ugprset:{$this->group->id}:{$plan->id}", self::OWNER);
        foreach (['', '🙂', '<b>&', 'صد هزار', '0', '۰', '-5'] as $bad) {
            $this->say($this->tenant, $bad, self::OWNER);
            $this->assertArmed($owner, "ugprice:{$this->group->id}:{$plan->id}", "«{$bad}» accepted as a price");
        }
        $this->assertSame(0, PlanGroupPrice::count());

        $this->say($this->tenant, '۱۸۰٬۰۰۰', self::OWNER);
        $this->assertSame(180000, (int) PlanGroupPrice::sole()->price);
        $this->assertNoWizard($owner);
        $this->assertButton("ugpr:{$this->group->id}");

        // Typed again after it was saved: goes nowhere.
        $this->say($this->tenant, '999', self::OWNER);
        $this->assertSame(180000, (int) PlanGroupPrice::sole()->price);

        // ✏️ from the list edits the same row.
        $this->tap($this->tenant, "ugpr:{$this->group->id}", self::OWNER);
        $this->assertButton("ugprdelask:{$this->group->id}:{$plan->id}", 'each row has a 🗑');
        $this->tap($this->tenant, "ugprset:{$this->group->id}:{$plan->id}", self::OWNER);
        $this->say($this->tenant, '200000', self::OWNER);
        $this->assertSame(200000, (int) PlanGroupPrice::sole()->price);
        $this->assertSame(1, PlanGroupPrice::count());

        // 🗑 asks, the confirm deletes, a stale confirm or 🗑 is harmless.
        $this->tap($this->tenant, "ugprdelask:{$this->group->id}:{$plan->id}", self::OWNER);
        $this->assertButton("ugprdel:{$this->group->id}:{$plan->id}");
        $this->assertSame(1, PlanGroupPrice::count());
        $this->tap($this->tenant, "ugprdel:{$this->group->id}:{$plan->id}", self::OWNER);
        $this->assertSame(0, PlanGroupPrice::count());
        $this->tap($this->tenant, "ugprdel:{$this->group->id}:{$plan->id}", self::OWNER);
        $this->tap($this->tenant, "ugprdelask:{$this->group->id}:{$plan->id}", self::OWNER);
        $this->assertStringContainsString('پیدا نشد', $this->alerts());

        // A plan deleted while its price prompt is open.
        $this->tap($this->tenant, "ugprset:{$this->group->id}:{$plan->id}", self::OWNER);
        $plan->delete();
        $this->say($this->tenant, '5000', self::OWNER);
        $this->assertNoWizard($owner);
        $this->assertSame(0, PlanGroupPrice::count());
    }

    public function test_sixty_priced_plans_still_render_and_page(): void
    {
        $plans = $this->plans(60);
        foreach ($plans as $p) {
            PlanGroupPrice::create(['tenant_id' => $this->tenant->id, 'user_group_id' => $this->group->id, 'plan_id' => $p->id, 'price' => 999_999_999]);
        }

        $this->tap($this->tenant, "ugpr:{$this->group->id}", self::OWNER);
        $this->assertButton("ugpradd:{$this->group->id}");
        $this->assertNotEmpty(array_filter($this->callbacks(), fn ($c) => str_starts_with($c, 'ugprdelask:')));
        // Every priced plan is reachable, page by page.
        $seen = [];
        for ($page = 0; $page < 20; $page++) {
            $this->tap($this->tenant, $page === 0 ? "ugpr:{$this->group->id}" : "ugprpg:{$this->group->id}:{$page}", self::OWNER);
            foreach ($this->callbacks() as $cb) {
                if (preg_match('/^ugprdelask:\d+:(\d+)$/', $cb, $m)) {
                    $seen[(int) $m[1]] = true;
                }
            }
        }
        $this->assertCount(60, $seen, 'every priced plan has its row on some page');

        // The ➕ goes through categories on a catalogue this size.
        $this->tap($this->tenant, "ugpradd:{$this->group->id}", self::OWNER);
        $cat = $this->assertButtonLike('/^ugprpick:\d+:\d+:0$/');
        $this->tap($this->tenant, $cat, self::OWNER);
        $this->assertButtonLike('/^ugprset:/');
        $this->tap($this->tenant, preg_replace('/:0$/', ':1', $cat), self::OWNER);
        $this->tap($this->tenant, preg_replace('/:0$/', ':99', $cat), self::OWNER);
        $this->tap($this->tenant, "ugprpick:{$this->group->id}:n:0", self::OWNER);
        $this->tap($this->tenant, "ugprpick:{$this->group->id}:zz:0", self::OWNER);
    }

    public function test_another_shops_group_or_a_customer_gets_nothing(): void
    {
        [$plan] = $this->plans(1, 1);
        $other = Tenant::create([
            'slug' => 'othergrp', 'name' => 'Other', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '2:T', 'bot_username' => 'othergrpbot', 'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        $this->tap($other, "ugpr:{$this->group->id}", self::OWNER);
        $this->assertStringContainsString('یافت نشد', $this->alerts());
        $this->tap($other, "ugprset:{$this->group->id}:{$plan->id}", self::OWNER);
        $this->tap($other, "ugprdel:{$this->group->id}:{$plan->id}", self::OWNER);

        $customer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 5151, 'first_name' => 'C']);
        $this->tap($this->tenant, "ugprset:{$this->group->id}:{$plan->id}", 5151);
        $this->assertArmed($customer, null);
    }

    public function test_thirty_groups_page_under_the_button_cap(): void
    {
        // Five buttons a group: at twenty the index was refused by Telegram outright.
        $ids = [$this->group->id];
        for ($i = 1; $i < 30; $i++) {
            $ids[] = UserGroup::create([
                'tenant_id' => $this->tenant->id, 'name' => str_repeat('گروه بسیار بلند ', 4).'<b>&'.$i,
                'discount_percent' => $i % 50, 'min_spend' => $i % 2 ? 1_000_000 * $i : null,
            ])->id;
        }
        UserGroup::whereKey($ids[29])->update(['is_default' => true]);

        $this->tap($this->tenant, 'admin:groups', self::OWNER);
        $this->assertButton('ugadd', 'the ➕ is on every page');
        $this->assertButton('ugpage:1');
        $this->assertStringContainsString('صفحه ۱ از ۴', $this->screenText());
        $this->assertStringContainsString('گروه پیش‌فرض', $this->screenText(), 'the default group on page 4 is still warned about on page 1');

        $seen = [];
        for ($page = 0; $page < 4; $page++) {
            $this->tap($this->tenant, "ugpage:{$page}", self::OWNER);
            $this->assertButton('ugadd');
            foreach ($this->callbacks() as $cb) {
                if (preg_match('/^ugdisc:(\d+)$/', $cb, $m)) {
                    $seen[(int) $m[1]] = true;
                }
            }
        }
        $this->assertEqualsCanonicalizing($ids, array_keys($seen), 'every group is reachable, once');

        $this->tap($this->tenant, 'ugpage:99', self::OWNER);
        $this->assertStringContainsString('صفحه ۴ از ۴', $this->screenText());
        $this->tap($this->tenant, 'ugpage:-1', self::OWNER);
        $this->assertStringContainsString('صفحه ۱ از ۴', $this->screenText());

        // A customer, or an admin without the users scope, is turned away.
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 5152, 'first_name' => 'C']);
        $this->tap($this->tenant, 'ugpage:1', 5152);
        $this->assertNotContains('ugadd', $this->callbacks());
    }

    public function test_a_handful_of_groups_draws_no_pager(): void
    {
        $this->tap($this->tenant, 'admin:groups', self::OWNER);

        $this->assertSame([], array_values(array_filter($this->callbacks(), fn ($c) => str_starts_with($c, 'ugpage:'))));
        $this->assertStringNotContainsString('صفحه', $this->screenText());
        $this->assertButton("ugdisc:{$this->group->id}");
    }
}
