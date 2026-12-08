<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Jobs\BroadcastMessageJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\CustomerSegment;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\CustomerSegments;
use App\Support\Segment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Saved rule-based audiences: one condition semantics for preview, explanation and sending; live
 * evaluation (a purchase moves a customer out at once); and no rule can reach another shop's customers.
 */
class CustomerSegmentsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 8100;

    private Tenant $tenant;

    private Category $vpn;

    private Plan $vpnPlan;

    private Plan $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-06 12:00:00', config('app.timezone')));
        $this->tenant = Tenant::create(['slug' => 'sg', 'name' => 'S', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:SG', 'bot_username' => 'sgbot', 'branding' => ['name' => 'S', 'admin_ids' => [self::ADMIN]]]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        $this->vpn = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'VPN', 'is_visible' => true]);
        $other = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'ویژه', 'is_visible' => true]);
        $this->vpnPlan = Plan::create(['tenant_id' => $this->tenant->id, 'category_id' => $this->vpn->id, 'name' => 'تانل', 'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'], 'price_retail' => 70000, 'visibility' => 'public', 'is_active' => true]);
        $this->second = Plan::create(['tenant_id' => $this->tenant->id, 'category_id' => $other->id, 'name' => 'سه‌ماهه', 'duration_days' => 90, 'data_limit_gb' => 100, 'protocols' => ['vless'], 'price_retail' => 400000, 'visibility' => 'public', 'is_active' => true]);
    }

    private function customer(int $tg, array $over = []): BotUser
    {
        return BotUser::create(array_merge(['tenant_id' => $this->tenant->id, 'telegram_id' => $tg, 'first_name' => 'C'.$tg], $over));
    }

    private function buy(BotUser $u, Plan $plan, array $over = []): Order
    {
        return Order::create(array_merge(['tenant_id' => $this->tenant->id, 'bot_user_id' => $u->id, 'plan_id' => $plan->id, 'type' => 'new', 'status' => 'active', 'amount' => (int) $plan->price_retail, 'currency' => 'IRT'], $over));
    }

    private function save(array $rules, string $name = 'A'): CustomerSegment
    {
        [$clean, $errors] = CustomerSegments::validate($this->tenant, $rules);
        $this->assertSame([], $errors);

        return CustomerSegment::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'rules' => $clean]);
    }

    public function test_a_customer_leaves_never_bought_a_plan_after_buying_it(): void
    {
        $u = $this->customer(1);
        $this->buy($u, $this->vpnPlan);
        $seg = $this->save(['match' => 'all', 'conditions' => [
            ['field' => 'purchases', 'op' => 'gte', 'value' => 1],
            ['field' => 'bought_plan', 'op' => 'has_not', 'value' => $this->second->id],
        ]]);

        $this->assertSame([$u->id], Segment::users($this->tenant, 'aud:'.$seg->id)->pluck('id')->all());

        $this->buy($u, $this->second);
        $this->assertSame([], Segment::users($this->tenant, 'aud:'.$seg->id)->pluck('id')->all(), 'live: no sync step');
    }

    public function test_a_refunded_sale_is_not_a_purchase_and_a_wallet_top_up_never_is(): void
    {
        $u = $this->customer(2);
        $this->buy($u, $this->vpnPlan, ['status' => 'refunded']);
        Order::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $u->id, 'type' => 'topup', 'status' => 'active', 'amount' => 500000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true]]);

        $rules = ['match' => 'all', 'conditions' => [['field' => 'purchases', 'op' => 'gte', 'value' => 1]]];

        $this->assertSame(0, CustomerSegments::preview($this->tenant, $rules)['matching']);
    }

    public function test_a_customer_who_blocked_the_bot_matches_but_is_not_messaged(): void
    {
        $keen = $this->customer(3);
        $blocked = $this->customer(4, ['blocked_bot_at' => now()]);
        $seg = $this->save(['match' => 'all', 'conditions' => [['field' => 'purchases', 'op' => 'eq', 'value' => 0]]]);

        $preview = CustomerSegments::preview($this->tenant, $seg->rules);
        $page = (new \ReflectionMethod(BroadcastMessageJob::class, 'page'))->invoke(null, $this->tenant, 'aud:'.$seg->id, 0);

        $this->assertSame(3, $preview['matching'], 'admin, keen and blocked have no purchase');
        $this->assertSame(1, $preview['blocked_the_bot']);
        $this->assertContains(3, $page['ids']);
        $this->assertNotContains(4, $page['ids']);
        $this->assertSame($preview['reachable'], count($page['ids']), 'preview and execution agree');
    }

    public function test_any_group_nested_in_all(): void
    {
        $a = $this->customer(5, ['referrer_id' => null]);
        $this->buy($a, $this->vpnPlan);
        $b = $this->customer(6);
        $panel = Panel::create(['tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);
        $o = $this->buy($b, $this->vpnPlan);
        Account::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $b->id, 'order_id' => $o->id, 'panel_id' => $panel->id, 'external_id' => 'x', 'status' => 'active', 'expires_at' => now()->addDays(10)]);

        $rules = ['match' => 'all', 'conditions' => [
            ['field' => 'bought_category', 'op' => 'has', 'value' => $this->vpn->id],
            ['match' => 'any', 'conditions' => [
                ['field' => 'active_service', 'op' => 'is', 'value' => true],
                ['field' => 'total_spent', 'op' => 'gte', 'value' => 1000000],
            ]],
        ]];

        $this->assertSame([$b->id], CustomerSegments::members($this->tenant, CustomerSegments::validate($this->tenant, $rules)[0])->pluck('bot_users.id')->all());
        $why = CustomerSegments::explain($this->tenant, CustomerSegments::validate($this->tenant, $rules)[0], $a);
        $this->assertTrue($why[0]['matches']);
        $this->assertFalse($why[1]['matches']);
    }

    public function test_rules_cannot_name_another_shops_rows_or_reach_its_customers(): void
    {
        $other = Tenant::create(['slug' => 'sg2', 'name' => 'X', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT', 'bot_token' => '1:SG2', 'bot_username' => 'sg2']);
        $theirCat = Category::create(['tenant_id' => $other->id, 'name' => 'theirs', 'is_visible' => true]);
        BotUser::create(['tenant_id' => $other->id, 'telegram_id' => 999]);
        $theirSeg = CustomerSegment::create(['tenant_id' => $other->id, 'name' => 'T', 'rules' => ['match' => 'all', 'conditions' => [['field' => 'purchases', 'op' => 'eq', 'value' => 0]]]]);

        [, $errors] = CustomerSegments::validate($this->tenant, ['match' => 'all', 'conditions' => [['field' => 'bought_category', 'op' => 'has', 'value' => $theirCat->id]]]);
        $this->assertNotEmpty($errors);
        $this->assertSame(0, Segment::users($this->tenant, 'aud:'.$theirSeg->id)->count(), 'another shop\'s audience resolves to nobody here');
        $mine = $this->save(['match' => 'all', 'conditions' => [['field' => 'purchases', 'op' => 'eq', 'value' => 0]]]);
        $this->assertNotContains(999, Segment::users($this->tenant, 'aud:'.$mine->id)->pluck('telegram_id')->all());
    }

    public function test_an_archived_or_empty_audience_reaches_nobody_never_everybody(): void
    {
        $this->customer(7);
        $seg = $this->save(['match' => 'all', 'conditions' => [['field' => 'purchases', 'op' => 'eq', 'value' => 0]]]);
        $this->assertGreaterThan(0, Segment::users($this->tenant, 'aud:'.$seg->id)->count());

        $seg->update(['status' => CustomerSegment::ARCHIVED]);
        $this->assertSame(0, Segment::users($this->tenant, 'aud:'.$seg->id)->count());

        $empty = CustomerSegment::create(['tenant_id' => $this->tenant->id, 'name' => 'E', 'rules' => ['match' => 'all', 'conditions' => []]]);
        $this->assertSame(0, Segment::users($this->tenant, 'aud:'.$empty->id)->count());
    }

    public function test_invalid_rules_are_refused_with_a_reason(): void
    {
        [$clean, $errors] = CustomerSegments::validate($this->tenant, ['match' => 'all', 'conditions' => [
            ['field' => 'nonsense', 'op' => 'gte', 'value' => 1],
            ['field' => 'purchases', 'op' => 'has', 'value' => 1],
            ['field' => 'bought_plan', 'op' => 'has', 'value' => 987654],
        ]]);

        $this->assertNull($clean);
        $this->assertCount(3, $errors);
    }

    public function test_the_admin_builds_an_audience_step_by_step_and_counts_it(): void
    {
        $u = $this->customer(10);
        $this->buy($u, $this->vpnPlan);

        $this->tap('audnew');
        $this->type('خریداران VPN');
        $seg = CustomerSegment::where('name', 'خریداران VPN')->sole();
        $this->tap("audadd:{$seg->id}");
        $this->tap("audf:{$seg->id}:bought_category");
        $this->tap("audo:{$seg->id}:bought_category:has");
        $this->tap("audval:{$seg->id}:bought_category:has:{$this->vpn->id}");
        $this->tap("audf:{$seg->id}:purchases");
        $this->tap("audo:{$seg->id}:purchases:gte");
        $this->type('1');

        $seg->refresh();
        $this->assertCount(2, $seg->rules['conditions']);
        $out = $this->tap("audcount:{$seg->id}");
        $this->assertStringContainsString('مطابق', $out);
        $this->assertSame(1, $seg->fresh()->last_count);

        $this->tap("audrmq:{$seg->id}:0");
        $this->assertCount(2, $seg->fresh()->rules['conditions'], 'asking does not remove');
        $this->tap("audrm:{$seg->id}:0");
        $this->assertCount(1, $seg->fresh()->rules['conditions']);
    }

    public function test_a_customer_cannot_open_audiences(): void
    {
        $this->customer(11);
        $out = $this->tap('audlist', 11);

        $this->assertStringNotContainsString('مخاطب تازه', $out);
    }

    private function tap(string $data, int $from = self::ADMIN): string
    {
        return $this->fire(['callback_query' => ['id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'], 'text' => 'x']]]);
    }

    private function type(string $text): string
    {
        return $this->fire(['message' => ['message_id' => 2, 'date' => 1000, 'text' => $text, 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A']]]);
    }

    private function fire(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $h = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($h->hydrate(array_merge(['update_id' => random_int(1000, 999999)], $payload), Update::class));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }
}
