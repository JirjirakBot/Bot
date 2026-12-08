<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Raffle;
use App\Models\RaffleEntry;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\MainMenuLayout;
use App\Support\ReferralGift;
use App\Support\TrialPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * The mini app's rewards area: the free test, the membership gift, the wheel, raffles, the waiting
 * list, and the referral page.
 *
 * These endpoints give value away, so the tests are about the two things that must not happen —
 * the same customer getting it twice, and one customer touching another's record — and about the
 * bot's refusals arriving intact. Balances and rows are asserted, not just status codes.
 */
class MiniAppRewardsApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:REWARDS_V2';

    private Tenant $tenant;

    private BotUser $user;

    private Panel $panel;

    private Location $location;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->tenant = $this->shop();
        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242, 'first_name' => 'علی']);
    }

    private function shop(array $branding = [], array $switches = []): Tenant
    {
        static $n = 0;
        $n++;
        $tenant = Tenant::create([
            'slug' => 'rw'.$n, 'name' => 'RW', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'rwbot', 'switches' => $switches,
            'branding' => array_merge(['admin_ids' => [999], 'trial' => ['gb' => 1, 'days' => 1, 'hours' => 0]], $branding),
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'آلمان',
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '50GB',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 180000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->sync([$this->location->id => ['price_delta' => 0]]);

        return $tenant;
    }

    private function initData(int $telegramId = 4242): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AArw',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    private function api(string $path, array $body = [], ?int $as = null)
    {
        return $this->postJson("/app/{$this->tenant->slug}/api/{$path}", ['initData' => $this->initData($as ?? 4242)] + $body);
    }

    private function stranger(): BotUser
    {
        return BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 7777, 'first_name' => 'غریبه']);
    }

    private function wallet(?BotUser $user = null): int
    {
        return (int) ($user ?? $this->user)->fresh()->wallet_balance;
    }

    // ── auth (every endpoint) ───────────────────────────────────────────

    public function test_every_endpoint_refuses_a_request_without_valid_init_data(): void
    {
        foreach (['trial', 'trialClaim', 'lottery', 'lotterySpin', 'raffles', 'raffleJoin', 'referralClub'] as $name) {
            $this->postJson("/app/{$this->tenant->slug}/api/{$name}", ['initData' => 'hash=bad'])->assertStatus(401);
        }
    }

    // ── free trial ──────────────────────────────────────────────────────

    public function test_the_trial_page_lists_the_servers_with_their_allowance(): void
    {
        $page = $this->api('trial')->assertOk()->json();

        $this->assertTrue($page['offered']);
        $this->assertSame(1, $page['remaining']);
        $this->assertFalse($page['exempt']);
        $this->assertCount(1, $page['servers']);
        $this->assertSame($this->panel->id, $page['servers'][0]['id']);
        $this->assertFalse($page['servers'][0]['done']);
        $this->assertNull($page['refusal']);
    }

    public function test_the_trial_page_says_not_offered_when_the_switch_is_off(): void
    {
        $this->tenant->update(['switches' => ['trial' => false]]);

        $page = $this->api('trial')->assertOk()->json();

        $this->assertFalse($page['offered']);
        $this->assertSame('تست رایگان غیرفعال است.', $page['reason']);
    }

    public function test_the_trial_page_says_so_when_no_server_is_open_for_tests(): void
    {
        $this->panel->update(['status' => 'disabled']);

        $page = $this->api('trial')->assertOk()->json();

        $this->assertFalse($page['offered']);
        $this->assertSame('در حال حاضر سروری برای تست باز نیست.', $page['reason']);
    }

    public function test_claiming_a_trial_builds_the_order_and_marks_the_allowance_spent(): void
    {
        $claimed = $this->api('trialClaim', ['server' => $this->panel->id])->assertOk()->json();

        $this->assertTrue($claimed['ok']);
        $order = Order::findOrFail($claimed['orderId']);
        $this->assertTrue((bool) $order->meta['trial']);
        $this->assertSame($this->panel->id, $order->meta['trial_panel_id']);
        $this->assertSame(0, (int) $order->amount);
        $this->assertSame($this->user->id, $order->bot_user_id);
        // The job ran inline: the account exists and the response says so.
        $this->assertSame('ready', $claimed['state']);
        $this->assertSame(1, Account::where('order_id', $order->id)->where('bot_user_id', $this->user->id)->count());
        $this->assertSame(Account::where('order_id', $order->id)->value('id'), $claimed['accountId']);

        $page = $this->api('trial')->assertOk()->json();
        $this->assertSame(0, $page['remaining']);
        $this->assertSame('شما قبلاً از تست رایگان استفاده کرده‌اید.', $page['refusal']);
    }

    public function test_a_second_trial_claim_is_refused_with_the_bots_sentence_and_makes_no_second_order(): void
    {
        $this->api('trialClaim', ['server' => $this->panel->id])->assertOk();

        $second = $this->api('trialClaim', ['server' => $this->panel->id])->assertStatus(422);

        $this->assertSame('used', $second->json('code'));
        $this->assertSame('شما قبلاً از تست رایگان استفاده کرده‌اید.', $second->json('error'));
        $this->assertSame(1, Order::where('bot_user_id', $this->user->id)->count());
    }

    public function test_a_per_server_shop_marks_the_tested_server_done_and_refuses_it_again(): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['trial' => ['gb' => 1, 'days' => 1, 'hours' => 0, 'max' => 0]])]);

        $this->api('trialClaim', ['server' => $this->panel->id])->assertOk();

        $page = $this->api('trial')->assertOk()->json();
        $this->assertTrue($page['servers'][0]['done']);
        $this->assertNull($page['remaining']);
        $this->api('trialClaim', ['server' => $this->panel->id])->assertStatus(422);
        $this->assertSame(1, Order::where('bot_user_id', $this->user->id)->count());
    }

    public function test_a_trial_claim_is_refused_when_the_switch_is_off(): void
    {
        $this->tenant->update(['switches' => ['trial' => false]]);

        $this->api('trialClaim', ['server' => $this->panel->id])->assertStatus(403)
            ->assertJson(['error' => 'تست رایگان غیرفعال است.']);
        $this->assertSame(0, Order::count());
    }

    public function test_a_trial_claim_for_a_server_that_is_not_open_for_tests_is_refused(): void
    {
        $other = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'بسته',
            'base_url' => 'http://q.test', 'token' => 't', 'status' => 'disabled', 'audience' => 'all',
        ]);

        $this->api('trialClaim', ['server' => $other->id])->assertStatus(422)->assertJson(['code' => 'gone']);
        $this->assertSame(0, Order::count());
    }

    public function test_a_trial_claim_cannot_use_another_shops_server(): void
    {
        $foreign = Panel::create([
            'tenant_id' => Tenant::create([
                'slug' => 'other', 'name' => 'O', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
                'bot_token' => '9:O', 'bot_username' => 'o', 'branding' => [],
            ])->id,
            'type' => '3x-ui', 'name' => 'مال دیگری', 'base_url' => 'http://o.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);

        $this->api('trialClaim', ['server' => $foreign->id])->assertStatus(422)->assertJson(['code' => 'gone']);
        $this->assertSame(0, Order::count());
    }

    public function test_a_trial_claim_with_a_bad_server_id_is_invalid_input(): void
    {
        $this->api('trialClaim', ['server' => 'abc'])->assertStatus(422);
        $this->api('trialClaim', ['server' => ['x']])->assertStatus(422);
        $this->api('trialClaim', [])->assertStatus(422);
        $this->api('trialClaim', ['server' => $this->panel->id, 'location' => 'zz'])->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    public function test_a_trial_claim_accepts_persian_digits_in_the_server_id(): void
    {
        $persian = strtr((string) $this->panel->id, array_combine(str_split('0123456789'), mb_str_split('۰۱۲۳۴۵۶۷۸۹')));

        $this->api('trialClaim', ['server' => $persian])->assertOk();
    }

    public function test_a_trial_claim_while_one_is_in_progress_is_answered_busy(): void
    {
        $lock = Cache::lock('miniapp:trial:'.$this->user->id, 15);
        $this->assertTrue($lock->get());

        $this->api('trialClaim', ['server' => $this->panel->id])->assertStatus(429)
            ->assertJson(['error' => 'درخواست قبلی شما در حال بررسی است؛ چند لحظه دیگر دوباره تلاش کنید.']);
        $this->assertSame(0, Order::count());
        $lock->release();
    }

    public function test_the_family_wide_trial_lock_also_answers_busy(): void
    {
        $lock = Cache::lock(TrialPolicy::claimLock($this->tenant, $this->user), 10);
        $this->assertTrue($lock->get());

        $this->api('trialClaim', ['server' => $this->panel->id])->assertStatus(429)->assertJson(['code' => 'busy']);
        $this->assertSame(0, Order::count());
        $lock->release();
    }

    public function test_choose_mode_asks_for_a_location_and_refuses_a_stale_one(): void
    {
        $second = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'FI', 'external_ref' => '2', 'sale_enabled' => true,
        ]);
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['trial' => ['gb' => 1, 'days' => 1, 'hours' => 0, 'locations' => 'choose']])]);

        $page = $this->api('trial')->assertOk()->json();
        $this->assertCount(2, $page['servers'][0]['locations']);

        $ask = $this->api('trialClaim', ['server' => $this->panel->id])->assertStatus(422);
        $this->assertSame('pick_location', $ask->json('code'));
        $this->assertCount(2, $ask->json('locations'));
        $this->assertSame(0, Order::count());

        $gone = $this->api('trialClaim', ['server' => $this->panel->id, 'location' => 999999])->assertStatus(409);
        $this->assertSame('location_gone', $gone->json('code'));
        $this->assertSame(0, Order::count());

        $this->api('trialClaim', ['server' => $this->panel->id, 'location' => $second->id])->assertOk();
        $this->assertSame([$second->id], Order::first()->meta['trial_location_ids']);
    }

    public function test_an_invite_only_shop_turns_a_stranger_away_from_the_trial(): void
    {
        $this->tenant->update(['switches' => ['invite_only' => true]]);

        $this->api('trialClaim', ['server' => $this->panel->id])->assertStatus(403)->assertJson(['code' => 'invite_only']);
        $this->assertFalse($this->api('trial')->json('offered'));
        $this->assertSame(0, Order::count());
    }

    public function test_the_shop_rules_stand_in_front_of_the_trial(): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['rules' => ['enabled' => true, 'text' => 'قوانین', 'version' => 1]])]);

        $response = $this->api('trialClaim', ['server' => $this->panel->id]);

        $response->assertStatus(403)->assertJson(['code' => 'gate']);
        $this->assertSame(0, Order::count());
    }

    // ── join gift ───────────────────────────────────────────────────────

    // ── lucky wheel ─────────────────────────────────────────────────────

    private function wheel(array $prizes, int $hours = 24, array $extra = []): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, [
            'lottery' => array_merge(['enabled' => true, 'cooldown_hours' => $hours, 'prizes' => $prizes, 'animate' => false], $extra),
        ])]);
    }

    public function test_the_wheel_page_shows_state_but_never_the_prizes_or_odds(): void
    {
        $this->wheel([5000, 7000]);

        $page = $this->api('lottery')->assertOk()->json();

        $this->assertTrue($page['offered']);
        $this->assertTrue($page['winnable']);
        $this->assertSame(24, $page['cooldownHours']);
        $this->assertTrue($page['canSpin']);
        $this->assertNull($page['next']);
        $this->assertArrayNotHasKey('prizes', $page);
        $this->assertArrayNotHasKey('odds', $page);
        $this->assertStringNotContainsString('5000', json_encode($page));
    }

    public function test_the_wheel_page_says_not_offered_when_off(): void
    {
        $this->wheel([5000], extra: ['enabled' => false]);

        $this->assertFalse($this->api('lottery')->json('offered'));
    }

    public function test_a_spin_pays_cash_to_the_wallet_and_starts_the_cooldown(): void
    {
        $this->wheel([5000]);

        $spin = $this->api('lotterySpin')->assertOk()->json();

        $this->assertSame('wallet', $spin['result']['kind']);
        $this->assertSame(5000, $spin['result']['amount']);
        $this->assertSame(5000, $spin['wallet']);
        $this->assertSame(5000, $this->wallet());
        $this->assertNotNull($this->user->fresh()->last_lottery_spin_at);

        $page = $this->api('lottery')->json();
        $this->assertFalse($page['canSpin']);
        $this->assertNotNull($page['next']['at']);
        $this->assertFalse($page['last']['blank']);
    }

    public function test_a_second_spin_inside_the_cooldown_is_refused_and_pays_nothing(): void
    {
        $this->wheel([5000]);
        $this->api('lotterySpin')->assertOk();

        $again = $this->api('lotterySpin')->assertStatus(422);

        $this->assertSame('cooldown', $again->json('code'));
        $this->assertStringStartsWith('قبلاً چرخانده‌اید. نوبت بعدی', $again->json('error'));
        $this->assertNotNull($again->json('next.at'));
        $this->assertSame(5000, $this->wallet());
    }

    public function test_the_spin_is_available_again_once_the_cooldown_has_passed(): void
    {
        $this->wheel([5000], hours: 1);
        $this->api('lotterySpin')->assertOk();
        $this->user->forceFill(['last_lottery_spin_at' => now()->subHours(2)])->save();

        $this->api('lotterySpin')->assertOk();

        $this->assertSame(10000, $this->wallet());
    }

    public function test_a_discount_prize_returns_the_minted_code(): void
    {
        $this->wheel([['kind' => 'discount', 'type' => 'percent', 'value' => 20, 'days' => 5]]);

        $spin = $this->api('lotterySpin')->assertOk()->json();

        $this->assertSame('code', $spin['result']['kind']);
        $row = DiscountCode::where('code', $spin['result']['code'])->firstOrFail();
        $this->assertSame(20, (int) $row->value);
        $this->assertNotNull($spin['result']['expiresAt']);
        $this->assertSame(0, $this->wallet());
    }

    public function test_a_blank_wheel_answers_nothing_and_still_spends_the_turn(): void
    {
        $this->wheel([['kind' => 'cash', 'amount' => 0]]);

        $spin = $this->api('lotterySpin')->assertOk()->json();

        $this->assertSame('nothing', $spin['result']['kind']);
        $this->assertNull($spin['result']['label']);
        $this->assertSame(0, $this->wallet());
        $this->api('lotterySpin')->assertStatus(422);
    }

    public function test_a_service_prize_orders_a_free_service(): void
    {
        $this->wheel([['kind' => 'config', 'plan_id' => $this->plan->id]]);

        $spin = $this->api('lotterySpin')->assertOk()->json();

        $this->assertSame('service', $spin['result']['kind']);
        $order = Order::findOrFail($spin['result']['orderId']);
        $this->assertSame(0, (int) $order->amount);
        $this->assertTrue((bool) $order->meta['wheel_prize']);
        $this->assertSame($this->user->id, $order->bot_user_id);
    }

    public function test_a_spin_is_refused_when_the_wheel_is_off(): void
    {
        $this->wheel([5000], extra: ['enabled' => false]);

        $this->api('lotterySpin')->assertStatus(403)->assertJson(['error' => 'گردونه شانس غیرفعال است.']);
        $this->assertSame(0, $this->wallet());
    }

    public function test_a_spin_while_busy_is_a_429(): void
    {
        $this->wheel([5000]);
        $lock = Cache::lock('miniapp:lottery:'.$this->user->id, 15);
        $lock->get();

        $this->api('lotterySpin')->assertStatus(429);
        $this->assertSame(0, $this->wallet());
        $lock->release();
    }

    public function test_an_invite_only_shop_turns_a_stranger_away_from_the_wheel(): void
    {
        $this->wheel([5000]);
        $this->tenant->update(['switches' => ['invite_only' => true]]);

        $this->api('lotterySpin')->assertStatus(403)->assertJson(['code' => 'invite_only']);
        $this->assertSame(0, $this->wallet());
        $this->assertNull($this->user->fresh()->last_lottery_spin_at);
    }

    public function test_one_customers_spin_does_not_use_up_anothers_turn(): void
    {
        $this->wheel([5000]);
        $other = $this->stranger();

        $this->api('lotterySpin')->assertOk();
        $this->api('lotterySpin', [], 7777)->assertOk();

        $this->assertSame(5000, $this->wallet($other));
    }

    // ── raffles ─────────────────────────────────────────────────────────

    private function raffle(array $attrs = [], ?Tenant $tenant = null): Raffle
    {
        return Raffle::create(array_merge([
            'tenant_id' => ($tenant ?? $this->tenant)->id, 'title' => 'قرعه‌کشی', 'status' => Raffle::OPEN,
            'prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000]],
            'conditions' => [], 'ends_at' => now()->addDay(),
        ], $attrs));
    }

    public function test_the_raffle_list_shows_open_raffles_with_the_customers_own_entry(): void
    {
        $open = $this->raffle(['title' => 'باز']);
        $this->raffle(['title' => 'پیش‌نویس', 'status' => Raffle::DRAFT]);
        $this->raffle(['title' => 'تمام‌شده', 'ends_at' => now()->subHour()]);
        $this->raffle(['title' => 'مال دیگری'], $this->shop());
        RaffleEntry::create(['raffle_id' => $open->id, 'bot_user_id' => $this->user->id]);

        $list = $this->api('raffles')->assertOk()->json();

        $this->assertSame(1, $list['total']);
        $this->assertFalse($list['more']);
        $this->assertSame('باز', $list['raffles'][0]['title']);
        $this->assertTrue($list['raffles'][0]['joined']);
        $this->assertSame(1, $list['raffles'][0]['entries']);
        $this->assertSame('🥇 نفر اول', $list['raffles'][0]['prizes'][0]['rankLabel']);
    }

    public function test_a_raffle_list_is_paged(): void
    {
        for ($i = 0; $i < 21; $i++) {
            $this->raffle(['title' => "R{$i}"]);
        }

        $first = $this->api('raffles')->json();
        $second = $this->api('raffles', ['page' => 1])->json();

        $this->assertCount(20, $first['raffles']);
        $this->assertTrue($first['more']);
        $this->assertCount(1, $second['raffles']);
        $this->assertFalse($second['more']);
        $this->assertSame(21, $first['total']);
    }

    public function test_joining_a_raffle_enters_the_customer_once(): void
    {
        $raffle = $this->raffle();

        $first = $this->api('raffleJoin', ['raffle' => $raffle->id])->assertOk()->json();
        $second = $this->api('raffleJoin', ['raffle' => $raffle->id])->assertOk()->json();

        $this->assertFalse($first['already']);
        $this->assertTrue($second['already']);
        $this->assertSame(1, RaffleEntry::where('raffle_id', $raffle->id)->where('bot_user_id', $this->user->id)->count());
        $this->assertSame(1, $second['entries']);
    }

    public function test_another_shops_raffle_is_a_404(): void
    {
        $theirs = $this->raffle([], $this->shop());

        $this->api('raffleJoin', ['raffle' => $theirs->id])->assertStatus(404)
            ->assertJson(['error' => 'این قرعه‌کشی دیگر وجود ندارد.']);
        $this->assertSame(0, RaffleEntry::count());
    }

    public function test_a_closed_raffle_is_refused_with_the_services_sentence(): void
    {
        $closed = $this->raffle(['status' => Raffle::CLOSED]);

        $this->api('raffleJoin', ['raffle' => $closed->id])->assertStatus(422)
            ->assertJson(['error' => 'ثبت‌نام این قرعه‌کشی بسته شده است.', 'code' => 'refused']);
        $this->assertSame(0, RaffleEntry::count());
    }

    public function test_a_buyers_only_raffle_refuses_a_customer_with_no_purchase(): void
    {
        $raffle = $this->raffle(['conditions' => ['buyers']]);

        $this->api('raffleJoin', ['raffle' => $raffle->id])->assertStatus(422)
            ->assertJson(['error' => 'این قرعه‌کشی مخصوص مشتریانی است که دست‌کم یک خرید داشته‌اند.']);

        $list = $this->api('raffles')->json();
        $this->assertFalse($list['raffles'][0]['canJoin']);
    }

    public function test_raffle_join_with_bad_input_is_a_404_and_enters_nobody(): void
    {
        $this->api('raffleJoin', ['raffle' => 'abc'])->assertStatus(404);
        $this->api('raffleJoin', ['raffle' => [1]])->assertStatus(404);
        $this->api('raffleJoin')->assertStatus(404);
        $this->assertSame(0, RaffleEntry::count());
    }

    public function test_a_raffle_join_while_busy_is_a_429(): void
    {
        $raffle = $this->raffle();
        $lock = Cache::lock('miniapp:raffle:'.$this->user->id.':'.$raffle->id, 10);
        $lock->get();

        $this->api('raffleJoin', ['raffle' => $raffle->id])->assertStatus(429);
        $this->assertSame(0, RaffleEntry::count());
        $lock->release();
    }

    public function test_the_shop_rules_stand_in_front_of_a_raffle(): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['rules' => ['enabled' => true, 'text' => 'قوانین', 'version' => 1]])]);
        $raffle = $this->raffle();

        $this->api('raffleJoin', ['raffle' => $raffle->id])->assertStatus(403)->assertJson(['code' => 'gate']);
        $this->assertSame(0, RaffleEntry::count());
    }

    public function test_a_drawn_nightly_round_hands_the_join_to_the_round_it_opened(): void
    {
        $tonight = $this->raffle(['title' => 'امشب']);
        $last = $this->raffle(['title' => 'دیشب', 'status' => Raffle::DRAWN, 'next_round_id' => $tonight->id]);

        $this->api('raffleJoin', ['raffle' => $last->id])->assertOk()->assertJson(['raffle' => $tonight->id]);

        $this->assertSame(1, RaffleEntry::where('raffle_id', $tonight->id)->count());
        $this->assertSame(0, RaffleEntry::where('raffle_id', $last->id)->count());
    }

    // ── referral club ───────────────────────────────────────────────────

    private function invitee(BotUser $referrer, int $telegramId): BotUser
    {
        return BotUser::create([
            'tenant_id' => $this->tenant->id, 'telegram_id' => $telegramId, 'first_name' => 'D'.$telegramId, 'referrer_id' => $referrer->id,
        ]);
    }

    public function test_disabling_invite_in_the_bot_also_disables_it_in_the_mini_app(): void
    {
        $this->api('me')->assertOk()->assertJsonPath('referral.link', 'https://t.me/rwbot?start=4242');

        MainMenuLayout::save($this->tenant, MainMenuLayout::toggleVisible(MainMenuLayout::forTenant($this->tenant), 'invite'));

        $this->api('me')->assertOk()->assertJsonPath('referral', null);
        $this->api('referralClub')->assertForbidden();
    }

    public function test_the_referral_club_shows_link_count_and_the_reward_the_shop_really_pays(): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['referral_reward_mode' => 'days', 'referral_reward_days' => 7])]);
        $this->invitee($this->user, 9001);
        $this->invitee($this->user, 9002);

        $club = $this->api('referralClub')->assertOk()->json();

        $this->assertSame('https://t.me/rwbot?start=4242', $club['link']);
        $this->assertSame(2, $club['count']);
        $this->assertStringContainsString('روز اشتراک رایگان', $club['reward']);
        $this->assertNull($club['welcomeCode']);
    }

    public function test_the_invitees_own_welcome_code_is_returned_until_it_expires(): void
    {
        $code = DiscountCode::create([
            'tenant_id' => $this->tenant->id, 'code' => 'REFTEST1', 'type' => 'percent', 'value' => 10,
            'is_active' => true, 'expires_at' => now()->addDays(3),
        ]);
        $this->user->forceFill(['meta' => [ReferralGift::POCKET_KEY => $code->code]])->save();

        $this->assertSame('REFTEST1', $this->api('referralClub')->json('welcomeCode.code'));

        $code->update(['expires_at' => now()->subDay()]);
        $this->assertNull($this->api('referralClub')->json('welcomeCode'));
    }

    public function test_the_club_counts_only_my_own_invitees(): void
    {
        $other = $this->stranger();
        $this->invitee($other, 9001);

        $this->assertSame(0, $this->api('referralClub')->json('count'));
    }
}
