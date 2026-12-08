<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Support\Segment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🎯 هدف‌گیری دقیق‌تر» — the audiences Segment could resolve and no screen could choose.
 *
 * Two halves. Segment understands «group:{id}», «panel:{id}», «plan:{id}» and «aud:{id}» (a saved
 * audience); the broadcast screen offers five fixed buttons plus this picker, so a shop can message
 * the buyers of one plan, a customer group, one server's users or an audience it built from rules.
 */
class AudienceTargetingTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Tenant $tenant;

    private Plan $plan;

    private Panel $panel;

    private UserGroup $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'aud', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'audbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'سرور آلمان',
            'base_url' => 'https://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $node = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id,
            'name' => 'DE-1', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'عمومی', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => 'یک‌ماهه',
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 150000, 'is_active' => true,
        ]);
        $this->group = UserGroup::create(['tenant_id' => $this->tenant->id, 'name' => 'ویژه', 'discount_percent' => 10]);

        // A buyer of the plan, who also has a live service on the panel.
        $buyer = $this->customer(101);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 150000, 'currency' => 'IRT', 'meta' => [],
        ]);
        Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'order_id' => $order->id,
            'panel_id' => $this->panel->id, 'location_id' => $node->id,
            'external_id' => 'e1', 'sub_token' => 't1', 'status' => 'active',
        ]);

        // A member of the group.
        $this->customer(103, ['group_id' => $this->group->id]);
    }

    private function customer(int $id, array $extra = []): BotUser
    {
        return BotUser::create(array_merge([
            'tenant_id' => $this->tenant->id, 'telegram_id' => $id, 'first_name' => 'C'.$id,
        ], $extra));
    }

    private function fire(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $h = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($h->hydrate(array_merge(['update_id' => random_int(1000, 99999)], $payload), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function tap(string $data): string
    {
        return $this->fire(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(string $text): string
    {
        return $this->fire(['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    // ── what each audience resolves to ──────────────────────────────────

    public function test_each_audience_resolves_to_the_people_it_names(): void
    {
        $ids = fn (string $seg) => Segment::users($this->tenant, $seg)->pluck('telegram_id')->sort()->values()->all();

        $this->assertSame([101], $ids('plan:'.$this->plan->id), 'buyers of one plan');
        $this->assertSame([103], $ids('group:'.$this->group->id), 'members of one group');
        $this->assertSame([101], $ids('panel:'.$this->panel->id), 'live services on one server');
    }

    /** A pending invoice is not a purchase, so it must not make somebody a «buyer». */
    public function test_an_unpaid_invoice_does_not_make_a_buyer(): void
    {
        $browser = $this->customer(107);
        Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $browser->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 150000, 'currency' => 'IRT', 'meta' => [],
        ]);

        $this->assertNotContains(
            107,
            Segment::users($this->tenant, 'plan:'.$this->plan->id)->pluck('telegram_id')->all(),
        );
    }

    /** «خریداران قبلی»: paid at least once and has nothing live — not a never-buyer, a trial or a current customer. */
    public function test_past_buyers_are_the_ones_who_paid_and_have_nothing_live(): void
    {
        // Paid once and has no service row at all — a sale imported from the shop's previous bot.
        Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->customer(110)->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 90000, 'currency' => 'IRT', 'meta' => [],
            'created_at' => now()->subMonths(3),
        ]);
        // Paid today, service not built yet — waiting for their order, not lost.
        Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->customer(112)->id,
            'type' => 'new', 'status' => 'provisioning', 'amount' => 90000, 'currency' => 'IRT', 'meta' => [],
        ]);
        // A free trial is type=new, status=paid, amount 0 — not a purchase.
        Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->customer(111)->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT', 'meta' => ['trial' => true],
        ]);

        // 101 bought and is live; 102–106 and 111 never paid; 112 paid this week.
        $this->assertSame([110], Segment::users($this->tenant, 'lapsed')->pluck('telegram_id')->all());
        $this->assertTrue(Segment::isKnown('lapsed'));
    }

    /** The audience can be chosen wherever a fixed one can: broadcast and mass forward. */
    public function test_past_buyers_can_be_picked_for_a_broadcast_and_a_forward(): void
    {
        $this->assertStringContainsString('bcseg:lapsed', $this->tap('admin:broadcast'));
        $this->assertStringContainsString('fwdseg:lapsed', $this->tap('admin:forward'));

        // A past buyer to address: picking an audience of nobody is refused (BroadcastScreen::pickSegment).
        $lapsed = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4040, 'first_name' => 'L']);
        $old = Order::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $lapsed->id, 'type' => 'new', 'status' => 'active', 'amount' => 90000, 'currency' => 'IRT']);
        $old->forceFill(['created_at' => now()->subDays(30)])->save();

        $this->assertStringContainsString('خریداران قبلی بدون سرویس فعال', $this->tap('bcseg:lapsed'));
    }

    /** A banned customer is in no audience, whichever way it is described. */
    public function test_a_banned_customer_is_in_no_audience(): void
    {
        BotUser::where('telegram_id', 101)->update(['is_banned' => true]);

        $this->assertSame([], Segment::users($this->tenant, 'plan:'.$this->plan->id)->pluck('telegram_id')->all());
        $this->assertSame([], Segment::users($this->tenant, 'panel:'.$this->panel->id)->pluck('telegram_id')->all());
    }

    /** One shop's audiences never reach into another's. */
    public function test_an_audience_is_scoped_to_its_own_shop(): void
    {
        $other = Tenant::create([
            'slug' => 'other', 'name' => 'Other', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '2:T', 'bot_username' => 'otherbot',
            'branding' => ['admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $other->id, 'telegram_id' => 101, 'first_name' => 'Twin']);

        $this->assertSame([], Segment::users($other, 'plan:'.$this->plan->id)->pluck('telegram_id')->all());
    }

    // ── the picker ──────────────────────────────────────────────────────

    public function test_the_picker_lists_every_kind_with_its_size(): void
    {
        $out = $this->tap('aud:bc');

        foreach (['audk:bc:aud', 'audk:bc:plan', 'audk:bc:group', 'audk:bc:panel'] as $cb) {
            $this->assertStringContainsString($cb, $out);
        }
    }

    public function test_a_row_is_listed_with_the_number_of_people_it_reaches(): void
    {
        $out = $this->tap('audk:bc:plan');

        $this->assertStringContainsString('audp:bc:plan:'.$this->plan->id, $out);
        $this->assertStringContainsString('یک‌ماهه', $out);
        $this->assertStringContainsString('۱ نفر', $out);
    }

    /** Choosing one carries straight into composing, with the audience named rather than «نامشخص». */
    public function test_choosing_a_plan_composes_a_broadcast_to_its_buyers(): void
    {
        $out = $this->tap('audp:bc:plan:'.$this->plan->id);

        $this->assertStringContainsString('خریداران پلن', $out);
        $this->assertStringContainsString('یک‌ماهه', $out);
        $this->assertStringNotContainsString('نامشخص', $out);

        $preview = $this->type('سلام');
        $this->assertStringContainsString('۱ نفر', str_replace(['1 نفر'], ['۱ نفر'], $preview));
    }

    /**
     * An audience with nobody in it is refused where it is CHOSEN.
     *
     * Otherwise the broadcast is composed, sent, and reports «۰ نفر» — and the admin cannot tell
     * that from a delivery failure.
     */
    public function test_an_empty_audience_is_refused_before_a_message_is_composed(): void
    {
        $empty = UserGroup::create(['tenant_id' => $this->tenant->id, 'name' => 'خالی', 'discount_percent' => 5]);

        $out = $this->tap('audp:bc:group:'.$empty->id);

        $this->assertStringContainsString('هنوز کسی نیست', $out);
        $this->assertStringNotContainsString('را ارسال کنید', $out, 'it must not reach the compose step');
    }

    /** An id from callback data is re-scoped to the shop before it can address anybody. */
    public function test_a_row_belonging_to_another_shop_is_refused(): void
    {
        $other = Tenant::create([
            'slug' => 'other2', 'name' => 'Other', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '3:T', 'bot_username' => 'otherbot2',
            'branding' => ['admin_ids' => [1]],
        ]);
        $theirs = UserGroup::create(['tenant_id' => $other->id, 'name' => 'مال دیگری', 'discount_percent' => 5]);

        $out = $this->tap('audp:bc:group:'.$theirs->id);

        $this->assertStringContainsString('پیدا نشد', $out);
    }

    /** The forward flow gets the same picker and hands back to its own step. */
    public function test_the_forward_flow_uses_the_same_picker(): void
    {
        $this->assertStringContainsString('aud:fwd', $this->tap('admin:forward'));

        $out = $this->tap('audp:fwd:group:'.$this->group->id);
        $this->assertStringContainsString('فوروارد', $out);
    }

    /** The direct-message button next to the picker still works (`audm:` vs `aud:`). */
    public function test_the_direct_message_button_still_works(): void
    {
        $out = $this->tap('audm:users');

        $this->assertStringContainsString('پیام مستقیم به کاربر', $out);
    }

    /** The seller can SEE the audience — names and numeric ids — before pressing send. */
    public function test_the_audience_can_be_listed_with_numeric_ids(): void
    {
        $this->tap('audp:bc:plan:'.$this->plan->id);
        $this->type('سلام');

        $out = $this->tap('bcwho:0');

        $this->assertStringContainsString('101', $out, 'the buyer\'s numeric id');
        $this->assertStringContainsString('خریداران پلن', $out);
        $this->assertStringContainsString('bcpreview', $out, 'and a way back to the preview');
    }

    /** It reads the composed broadcast, so it cannot be pointed at an audience with no message. */
    public function test_the_audience_list_needs_a_composed_message(): void
    {
        $out = $this->tap('bcwho:0');

        $this->assertStringContainsString('پیامی برای ارسال نیست', $out);
    }

    /** A segment nothing can resolve never reaches the compose step. */
    public function test_an_unknown_segment_is_refused(): void
    {
        $out = $this->tap('bcseg:not_a_segment');

        $this->assertStringContainsString('معتبر نیست', $out);
    }
}
