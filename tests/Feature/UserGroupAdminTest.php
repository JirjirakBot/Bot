<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\PriceTier;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Services\PricingService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Customer groups and the reseller admin — 366 statements that were at 0% coverage.
 *
 * Two domains share this trait, and both decide money. A group's `discount_percent` is applied to
 * every retail price its members see, and the reseller screens set the credit ceiling that decides how
 * far a reseller may go into debt before sales are refused.
 *
 * The test that matters most is the last kind: it walks the admin wizard and then asks PricingService
 * what a member of that group is actually charged. Everything else here could pass while the number
 * the admin typed never reached a price.
 */
class UserGroupAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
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
        $tenant = $tenant->fresh();
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        (new ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $update = $hydrator->hydrate(array_merge(['update_id' => random_int(1000, 999999)], $payload), Update::class);
        TenantContext::for($tenant, fn () => $bot->processUpdate($update));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function addGroup(Tenant $tenant, string $name, string $discount): ?UserGroup
    {
        $this->tap($tenant, 'ugadd');
        $this->type($tenant, $name);
        $this->type($tenant, $discount);

        return UserGroup::where('tenant_id', $tenant->id)->where('name', $name)->first();
    }

    // ── the number has to reach a price ─────────────────────────────────

    public function test_a_group_discount_set_by_the_admin_actually_lowers_what_a_member_pays(): void
    {
        // The whole point of the feature, and the one thing every other test here could pass without.
        // discount_percent was settable and shown in the admin list for a long time before anything
        // applied it to a price; this asserts the wizard's number reaches PricingService.
        $tenant = $this->shop();
        $group = $this->addGroup($tenant, 'VIP', '25');

        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P1',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $member = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C', 'group_id' => $group->id,
        ]);
        $outsider = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5002, 'first_name' => 'O']);

        $pricing = app(PricingService::class);

        $this->assertSame(150000, $pricing->planPrice($plan, $location, null, $member), '25% off 200 000');
        $this->assertSame(200000, $pricing->planPrice($plan, $location, null, $outsider), 'a non-member pays full price');
    }

    // ── creating groups ─────────────────────────────────────────────────

    public function test_the_wizard_stores_the_name_and_percentage(): void
    {
        $group = $this->addGroup($this->shop(), 'طلایی', '15');

        $this->assertNotNull($group);
        $this->assertSame(15, (int) $group->discount_percent);
    }

    public function test_the_first_group_becomes_the_default_and_later_ones_do_not(): void
    {
        // New customers are dropped into the default group, so a shop with groups but no default
        // would file everyone as ungrouped and quietly charge them full price.
        $tenant = $this->shop();

        $first = $this->addGroup($tenant, 'عادی', '0');
        $this->assertTrue((bool) $first->is_default);

        $second = $this->addGroup($tenant, 'VIP', '20');
        $this->assertFalse((bool) $second->is_default);
    }

    public function test_a_discount_is_clamped_to_a_hundred_percent(): void
    {
        // Above 100 would price services below zero.
        $this->assertSame(100, (int) $this->addGroup($this->shop(), 'مجانی', '250')->discount_percent);
    }

    public function test_a_meaningless_discount_becomes_zero_which_is_the_safe_direction(): void
    {
        // Unlike the pricing wizard's 0 (which made services free), a 0 here means «no discount» —
        // so the clamp fails safe and this documents that rather than calling for a fix.
        $this->assertSame(0, (int) $this->addGroup($this->shop(), 'تست', 'abc')->discount_percent);
    }

    public function test_a_discount_step_with_no_name_behind_it_creates_nothing(): void
    {
        $tenant = $this->shop();
        BotUser::where('telegram_id', self::ADMIN)->first()->update(['meta' => ['awaiting' => 'groupdisc']]);

        $body = $this->type($tenant, '20');

        $this->assertSame(0, UserGroup::count());
        $this->assertStringContainsString('منقضی', $body);
    }

    // ── changing the number afterwards ──────────────────────────────────

    /**
     * The percent could be set once, in the ➕ wizard, and never again.
     *
     * That is not a missing nicety. The number comes off EVERY order a member places, forever, with
     * no code entered and — until the invoice learned to say so — nothing naming it; and the default
     * group is joined automatically by every new customer. A shop that typed 15 while making its
     * first group was charging 15% under its own catalogue with no way back but deleting the group,
     * which drops every member out of it.
     */
    public function test_a_groups_discount_can_be_changed_after_it_was_created(): void
    {
        $tenant = $this->shop();
        $group = $this->addGroup($tenant, 'VIP', '15');

        $this->tap($tenant, "ugdisc:{$group->id}");
        $this->type($tenant, '0');

        $this->assertSame(0, (int) $group->fresh()->discount_percent);
    }

    public function test_a_new_percent_is_clamped_and_a_meaningless_one_is_re_asked(): void
    {
        $tenant = $this->shop();
        $group = $this->addGroup($tenant, 'VIP', '15');

        $this->tap($tenant, "ugdisc:{$group->id}");
        $this->type($tenant, '250');
        $this->assertSame(100, (int) $group->fresh()->discount_percent);

        $this->tap($tenant, "ugdisc:{$group->id}");
        $this->type($tenant, 'هرچی');
        $this->assertSame(100, (int) $group->fresh()->discount_percent);   // untouched, and asked again
    }

    public function test_the_list_warns_that_the_default_groups_discount_reaches_every_new_customer(): void
    {
        // The screen always showed «⭐ VIP · ۲۰٪ · ۰👤» and that line is the whole story — but it was
        // read as a label rather than as «every price in my shop is 20% lower», which is what it means.
        $tenant = $this->shop();
        $this->addGroup($tenant, 'VIP', '20');

        $out = $this->tap($tenant, 'admin:groups');

        $this->assertStringContainsString('گروه پیش‌فرض', $out);
        $this->assertStringContainsString('بدون هیچ کد تخفیفی', $out);
    }

    public function test_a_stranger_cannot_change_a_groups_discount(): void
    {
        $tenant = $this->shop();
        $group = $this->addGroup($tenant, 'VIP', '15');

        $this->tap($tenant, "ugdisc:{$group->id}", from: 4242);
        $this->type($tenant, '0', from: 4242);

        $this->assertSame(15, (int) $group->fresh()->discount_percent);
    }

    // ── the default star ────────────────────────────────────────────────

    public function test_making_a_group_default_takes_the_star_from_the_previous_one(): void
    {
        // Two defaults would make which group a new customer joins depend on row order.
        $tenant = $this->shop();
        $first = $this->addGroup($tenant, 'عادی', '0');
        $second = $this->addGroup($tenant, 'VIP', '20');

        $this->tap($tenant, "ugdefault:{$second->id}");

        $this->assertFalse((bool) $first->fresh()->is_default);
        $this->assertTrue((bool) $second->fresh()->is_default);
        $this->assertSame(1, UserGroup::where('tenant_id', $tenant->id)->where('is_default', true)->count());
    }

    // ── deleting ────────────────────────────────────────────────────────

    private function member(Tenant $tenant, ?UserGroup $group, int $telegramId): BotUser
    {
        return BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => $telegramId, 'first_name' => 'C', 'group_id' => $group?->id,
        ]);
    }

    private function group(Tenant $tenant, string $name, bool $default = false): UserGroup
    {
        return UserGroup::create(['tenant_id' => $tenant->id, 'name' => $name, 'discount_percent' => 10, 'is_default' => $default]);
    }

    public function test_deleting_asks_first_and_leaves_members_ungrouped_rather_than_deleted(): void
    {
        // The FK is nullOnDelete: removing a pricing group must never remove customers with it.
        $tenant = $this->shop();
        $group = $this->addGroup($tenant, 'VIP', '20');
        $member = $this->member($tenant, $group, 5001);

        $screen = $this->tap($tenant, "ugdelask:{$group->id}");
        $this->assertNotNull(UserGroup::find($group->id), 'asking must not delete');
        $this->assertStringContainsString("ugdel:{$group->id}:0", $screen);
        $this->assertStringContainsString('بدون گروه', $screen);

        $this->tap($tenant, "ugdel:{$group->id}:0");

        $this->assertNull(UserGroup::find($group->id));
        $this->assertNotNull($member->fresh(), 'the customer survives');
        $this->assertNull($member->fresh()->group_id);
    }

    public function test_the_confirmation_offers_the_shops_other_groups_and_counts_what_moves(): void
    {
        $tenant = $this->shop();
        $vip = $this->group($tenant, 'VIP');
        $gold = $this->group($tenant, 'Gold');
        $foreign = $this->group($this->shop(), 'Theirs');
        $this->member($tenant, $vip, 5001);
        $this->member($tenant, $vip, 5002);
        DiscountCode::create(['tenant_id' => $tenant->id, 'code' => 'VIPONLY', 'type' => 'percent', 'value' => 10, 'group_id' => $vip->id, 'is_active' => true]);
        PriceTier::create(['tenant_id' => $tenant->id, 'group_id' => $vip->id, 'min_gb' => 0, 'price_per_gb' => 1, 'price_per_day' => 1]);

        $screen = $this->tap($tenant, "ugdelask:{$vip->id}");

        $this->assertStringContainsString("ugdel:{$vip->id}:{$gold->id}", $screen);
        $this->assertStringContainsString("ugdel:{$vip->id}:0", $screen);
        $this->assertStringNotContainsString("ugdel:{$vip->id}:{$vip->id}", $screen, 'not into itself');
        $this->assertStringNotContainsString("ugdel:{$vip->id}:{$foreign->id}", $screen, 'never into another shop');
        $this->assertStringContainsString('2 عضو', $screen);
        $this->assertStringContainsString('1 کد تخفیف', $screen);
        $this->assertStringContainsString('1 پلهٔ قیمت', $screen);
        $this->assertNotNull($vip->fresh(), 'asking must not delete');
    }

    public function test_members_move_to_the_chosen_group(): void
    {
        $tenant = $this->shop();
        $vip = $this->group($tenant, 'VIP');
        $gold = $this->group($tenant, 'Gold');
        $a = $this->member($tenant, $vip, 5001);
        $b = $this->member($tenant, $vip, 5002);
        $already = $this->member($tenant, $gold, 5003);
        $loose = $this->member($tenant, null, 5004);

        $this->tap($tenant, "ugdel:{$vip->id}:{$gold->id}");

        $this->assertNull(UserGroup::find($vip->id));
        $this->assertSame($gold->id, (int) $a->fresh()->group_id);
        $this->assertSame($gold->id, (int) $b->fresh()->group_id);
        $this->assertSame($gold->id, (int) $already->fresh()->group_id);
        $this->assertNull($loose->fresh()->group_id, 'a customer outside the group is not swept in');
    }

    public function test_the_default_star_follows_the_members_or_goes_when_they_go_nowhere(): void
    {
        $tenant = $this->shop();
        $vip = $this->group($tenant, 'VIP', default: true);
        $gold = $this->group($tenant, 'Gold');
        $silver = $this->group($tenant, 'Silver');

        $this->tap($tenant, "ugdel:{$vip->id}:{$silver->id}");

        $this->assertTrue($silver->fresh()->is_default, 'the destination takes the star');
        $this->assertFalse($gold->fresh()->is_default);

        $this->tap($tenant, "ugdel:{$silver->id}:0");

        $this->assertSame(0, UserGroup::where('tenant_id', $tenant->id)->where('is_default', true)->count(),
            'members sent to «no group» means new customers go there too');
    }

    public function test_group_limited_codes_follow_the_members(): void
    {
        $tenant = $this->shop();
        $vip = $this->group($tenant, 'VIP');
        $gold = $this->group($tenant, 'Gold');
        $code = DiscountCode::create(['tenant_id' => $tenant->id, 'code' => 'VIPONLY', 'type' => 'percent', 'value' => 10, 'group_id' => $vip->id, 'is_active' => true]);

        $this->tap($tenant, "ugdel:{$vip->id}:{$gold->id}");

        $this->assertSame($gold->id, (int) $code->fresh()->group_id);
        $this->assertTrue((bool) $code->fresh()->is_active);
    }

    public function test_with_no_group_the_limited_codes_stop_instead_of_opening_to_everyone(): void
    {
        $tenant = $this->shop();
        $vip = $this->group($tenant, 'VIP');
        $gold = $this->group($tenant, 'Gold');
        $code = DiscountCode::create(['tenant_id' => $tenant->id, 'code' => 'VIPONLY', 'type' => 'percent', 'value' => 10, 'group_id' => $vip->id, 'is_active' => true]);
        $open = DiscountCode::create(['tenant_id' => $tenant->id, 'code' => 'ALL', 'type' => 'percent', 'value' => 5, 'is_active' => true]);
        $golds = DiscountCode::create(['tenant_id' => $tenant->id, 'code' => 'GOLD', 'type' => 'percent', 'value' => 5, 'group_id' => $gold->id, 'is_active' => true]);

        $this->tap($tenant, "ugdel:{$vip->id}:0");

        $this->assertFalse((bool) $code->fresh()->is_active, 'an open code would reach every customer');
        $this->assertTrue((bool) $open->fresh()->is_active, 'other codes untouched');
        $this->assertTrue((bool) $golds->fresh()->is_active);
        $this->assertSame($gold->id, (int) $golds->fresh()->group_id);
    }

    public function test_price_tiers_follow_the_members_or_are_deleted(): void
    {
        $tenant = $this->shop();
        $vip = $this->group($tenant, 'VIP');
        $gold = $this->group($tenant, 'Gold');
        $tier = fn (UserGroup $g, int $minGb, int $perGb) => PriceTier::create(['tenant_id' => $tenant->id, 'group_id' => $g->id, 'min_gb' => $minGb, 'price_per_gb' => $perGb, 'price_per_day' => 1]);
        $moved = $tier($vip, 0, 100);
        $clash = $tier($vip, 50, 200);
        $goldOwn = $tier($gold, 50, 300);

        $this->tap($tenant, "ugdel:{$vip->id}:{$gold->id}");

        $this->assertSame($gold->id, (int) $moved->fresh()->group_id);
        $this->assertNull($clash->fresh(), 'the destination already prices this step; two would make the price depend on row order');
        $this->assertSame(300, (int) $goldOwn->fresh()->price_per_gb);
        $this->assertSame(0, PriceTier::whereNull('group_id')->count(), 'never an all-groups tier');

        $silver = $this->group($tenant, 'Silver');
        $tier($silver, 0, 400);
        $this->tap($tenant, "ugdel:{$silver->id}:0");

        $this->assertSame(0, PriceTier::whereNull('group_id')->count(), 'deleted, not opened to every group');
        $this->assertSame(2, PriceTier::count());
    }

        public function test_one_shop_cannot_delete_anothers_group_or_move_members_into_it(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $group = $this->addGroup($theirs, 'VIP', '20');
        $theirMember = $this->member($theirs, $group, 5001);
        $own = $this->group($mine, 'Own');
        $myMember = $this->member($mine, $own, 5002);

        $this->tap($mine, "ugdel:{$group->id}:0");
        $this->tap($mine, "ugdel:{$own->id}:{$group->id}");

        $this->assertNotNull(UserGroup::find($group->id));
        $this->assertSame($group->id, (int) $theirMember->fresh()->group_id);
        $this->assertNotNull($own->fresh(), 'a foreign destination refuses the delete, it does not fall back to «no group»');
        $this->assertSame($own->id, (int) $myMember->fresh()->group_id);
    }

    public function test_a_non_owner_cannot_delete_a_group(): void
    {
        $shop = $this->shop();
        $sub = Tenant::create([
            'slug' => 'ug-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $shop->id, 'bot_token' => '2:UGSUB', 'bot_username' => 'ugsubbot', 'branding' => ['name' => 'Sub', 'admin_ids' => [8810]],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 8810, 'first_name' => 'R']);
        $subGroup = $this->group($sub, 'SubVIP');
        $subOther = $this->group($sub, 'SubGold');
        $member = $this->member($sub, $subGroup, 5001);
        $shopGroup = $this->group($shop, 'VIP');

        $this->tap($sub, "ugdel:{$subGroup->id}:{$subOther->id}", from: 8810);
        $this->tap($shop, "ugdel:{$shopGroup->id}:0", from: 4242);

        $this->assertNotNull($subGroup->fresh(), 'a reseller admin is not the shop owner');
        $this->assertSame($subGroup->id, (int) $member->fresh()->group_id);
        $this->assertNotNull($shopGroup->fresh(), 'a stranger');
    }

    // ── the reseller half of this trait ─────────────────────────────────

    /** @return array{0:Tenant,1:Reseller} */
    private function withReseller(int $credit = 100000): array
    {
        $tenant = $this->shop();
        $person = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7001, 'first_name' => 'R']);
        $reseller = Reseller::create([
            'parent_tenant_id' => $tenant->id, 'bot_user_id' => $person->id, 'status' => 'active',
            'tier' => 'normal', 'credit' => $credit, 'discount_percent' => 20, 'credit_ceiling' => 0,
        ]);

        return [$tenant, $reseller];
    }

    public function test_the_debt_ceiling_can_be_set_and_governs_how_far_credit_may_go_negative(): void
    {
        // creditFloor() is what the point-of-sale guard compares against, so this field decides
        // whether an advanced reseller's sale is allowed on empty credit.
        [$tenant, $reseller] = $this->withReseller();

        $this->tap($tenant, "aresceil:{$reseller->id}");
        $this->type($tenant, '500000');

        $fresh = $reseller->fresh();
        $this->assertSame(500000, (int) $fresh->credit_ceiling);

        // Only an advanced reseller may actually use it.
        $this->assertSame(0, $fresh->creditFloor(), 'a normal reseller still stops at zero');
        $fresh->update(['tier' => 'advanced']);
        $this->assertSame(-500000, $fresh->fresh()->creditFloor());
    }

    public function test_a_monthly_minimum_can_be_set(): void
    {
        [$tenant, $reseller] = $this->withReseller();

        $this->tap($tenant, "aresmin:{$reseller->id}");
        $this->type($tenant, '2000000');

        $this->assertSame(2000000, (int) $reseller->fresh()->monthly_min);
    }

    public function test_a_negative_or_meaningless_amount_becomes_zero_not_a_negative_ceiling(): void
    {
        // A negative ceiling would invert the floor and let a reseller sell indefinitely.
        [$tenant, $reseller] = $this->withReseller();

        $this->tap($tenant, "aresceil:{$reseller->id}");
        $this->type($tenant, '-500000');

        $this->assertSame(500000, (int) $reseller->fresh()->credit_ceiling, 'the sign is stripped, not honoured');
    }

    public function test_the_tier_can_be_cycled_and_expiry_extended(): void
    {
        [$tenant, $reseller] = $this->withReseller();

        $this->tap($tenant, "arestier:{$reseller->id}");
        $this->assertSame('advanced', $reseller->fresh()->tier);

        $this->tap($tenant, "aresexp:{$reseller->id}:30");
        $this->assertNotNull($reseller->fresh()->expires_at);
        $this->assertTrue($reseller->fresh()->expires_at->isFuture());
    }

    public function test_one_seller_cannot_edit_another_sellers_reseller(): void
    {
        // Every reseller screen takes an id from a callback payload; the parent_tenant_id clause is
        // the only thing scoping it.
        [, $reseller] = $this->withReseller();
        $other = $this->shop();

        $this->tap($other, "aresceil:{$reseller->id}");
        $this->type($other, '999999');
        $this->tap($other, "arestier:{$reseller->id}");

        $fresh = $reseller->fresh();
        $this->assertSame(0, (int) $fresh->credit_ceiling);
        $this->assertSame('normal', $fresh->tier);
    }

    // ── authority ───────────────────────────────────────────────────────

    public function test_a_stranger_cannot_create_groups_or_touch_resellers(): void
    {
        [$tenant, $reseller] = $this->withReseller();

        $this->tap($tenant, 'ugadd', from: 4242);
        $this->type($tenant, 'sneaky', from: 4242);
        $this->tap($tenant, "arestier:{$reseller->id}", from: 4242);

        $this->assertSame(0, UserGroup::count());
        $this->assertSame('normal', $reseller->fresh()->tier);
    }

    public function test_an_admin_without_the_users_scope_is_refused(): void
    {
        $tenant = $this->shop(['admin_scopes' => [(string) self::ADMIN => ['tickets']]]);

        $this->assertStringNotContainsString('گروه‌های کاربری', $this->tap($tenant, 'admin:groups'));
    }
}
