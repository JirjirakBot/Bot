<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\BroadcastMessageJob;
use App\Jobs\ProvisionAccountJob;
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
use App\Models\RaffleWinner;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Services\RaffleService;
use App\Support\RafflePrize;
use App\Support\Segment;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🎲 قرعه‌کشی» — announced, joined with one tap, drawn once, one prize per rank.
 *
 * «توی ربات واسشون یه پیام بره، بعد یه دکمه بزنن توی اون قرعه‌کشی شرکت کنن، و بعد توی مدیریت بشه
 * قرعه‌کشی ساخت، ویرایش کرد، شرکت‌کننده‌ها رو دید و قرعه‌کشی رو انجام داد. نفر اول، دوم، سوم هم بشه
 * مشخص کرد. جایزهٔ برنده‌ها ارسال بشه.»
 */
class RaffleTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7501;

    private Tenant $tenant;

    private Nutgram $sender;

    private int $customers = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'raf', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:RAF', 'bot_username' => 'rafbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        // Every message the draw sends to a winner goes through TelegramSender → this bot.
        $this->sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sender);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    // ── creating ────────────────────────────────────────────────────────

    public function test_the_create_wizard_walks_every_field_one_question_at_a_time(): void
    {
        $plan = $this->plan();

        $this->tap('arafnew');
        $this->type('جشنوارهٔ پاییز');
        $this->type('سه برنده، جایزه‌های ویژه');
        $this->tap('arafcnt:4');
        $raffle = Raffle::firstOrFail();

        // Rank 1: a 20% code valid 5 days.
        $this->tap("arafpk:{$raffle->id}:1:percent");
        $this->type('20');
        $next = $this->type('5');
        $this->assertStringContainsString("arafrank:{$raffle->id}:2", $next, 'the wizard chains to the next rank');

        // Rank 2: wallet credit.
        $this->tap("arafpk:{$raffle->id}:2:wallet");
        $this->type('50000');

        // Rank 3: a plan.
        $this->tap("arafpk:{$raffle->id}:3:plan");
        $afterPlan = $this->tap("arafplan:{$raffle->id}:3:{$plan->id}");
        $this->assertStringContainsString("arafpk:{$raffle->id}:4:", $afterPlan, 'a tapped step draws the next rank in place');

        // Rank 4: the admin's own text — then on to who may join.
        $this->tap("arafpk:{$raffle->id}:4:text");
        $toRules = $this->type("vless://abc@host:443#gift\nبا تشکر");
        $this->assertStringContainsString("arafcond:{$raffle->id}", $toRules);

        $this->tap("arafcondt:{$raffle->id}:buyers");
        $this->tap("arafconddone:{$raffle->id}");
        $card = $this->tap("arafendset:{$raffle->id}:3");

        $raffle->refresh();
        $this->assertSame('جشنوارهٔ پاییز', $raffle->title);
        $this->assertSame(Raffle::DRAFT, $raffle->status);
        $this->assertSame(['buyers'], $raffle->conditionKeys());
        $this->assertTrue($raffle->ends_at->between(now()->addDays(3)->subMinute(), now()->addDays(3)->addMinute()));
        $this->assertSameIgnoringKeyOrder([
            ['rank' => 1, 'kind' => 'percent', 'value' => 20, 'days' => 5],
            ['rank' => 2, 'kind' => 'wallet', 'value' => 50000],
            ['rank' => 3, 'kind' => 'plan', 'plan_id' => $plan->id],
            ['rank' => 4, 'kind' => 'text', 'text' => "vless://abc@host:443#gift\nبا تشکر"],
        ], $raffle->rankedPrizes());
        $this->assertStringContainsString("arafopen:{$raffle->id}", $card, 'the wizard ends on the card');
    }

    public function test_a_blank_title_and_a_percentage_over_a_hundred_are_refused_and_asked_again(): void
    {
        $this->tap('arafnew');
        $this->type('   ');
        $this->assertSame('raftitle', $this->adminAwaiting());

        $raffle = $this->raffle(['prizes' => [['rank' => 1]]]);
        $this->tap("arafpk:{$raffle->id}:1:percent");
        $this->type('150');

        $this->assertSame("rafval:{$raffle->id}:1:percent", $this->adminAwaiting());
        $this->assertSame([['rank' => 1]], $raffle->fresh()->rankedPrizes());
    }

    public function test_cancelling_a_prize_step_returns_to_that_raffles_card(): void
    {
        $raffle = $this->raffle(['prizes' => [['rank' => 1]]]);
        $this->tap("arafpk:{$raffle->id}:1:wallet");

        $out = $this->tap('cancel');

        $this->assertStringContainsString("arafprizes:{$raffle->id}", $out, 'the card, not the top of the panel');
        $this->assertNull($this->adminAwaiting());
    }

    public function test_ranks_can_be_added_and_the_last_one_removed(): void
    {
        $raffle = $this->raffle();

        $this->tap("arafrankadd:{$raffle->id}");
        $this->assertCount(3, $raffle->fresh()->rankedPrizes());

        $this->tap("arafrankdel:{$raffle->id}");
        $this->tap("arafrankdel:{$raffle->id}");
        $this->assertCount(1, $raffle->fresh()->rankedPrizes());

        $this->tap("arafrankdel:{$raffle->id}");
        $this->assertCount(1, $raffle->fresh()->rankedPrizes(), 'a raffle keeps at least one rank');
    }

    // ── opening ─────────────────────────────────────────────────────────

    public function test_a_raffle_with_an_unfinished_prize_cannot_open(): void
    {
        $raffle = $this->raffle(['prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000], ['rank' => 2]]]);

        $out = $this->tap("arafopen:{$raffle->id}");

        $this->assertSame(Raffle::DRAFT, $raffle->fresh()->status);
        $this->assertStringContainsString('تعیین نشده', $out);
    }

    public function test_only_one_raffle_takes_entries_at_a_time(): void
    {
        $this->raffle(['status' => Raffle::OPEN, 'title' => 'اولی']);
        $second = $this->raffle();

        $out = $this->tap("arafopen:{$second->id}");

        $this->assertSame(Raffle::DRAFT, $second->fresh()->status);
        $this->assertStringContainsString('اولی', $out);
    }

    public function test_announcing_broadcasts_the_raffle_with_its_join_button(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'conditions' => ['active']]);

        $this->tap("arafannok:{$raffle->id}");

        Bus::assertDispatched(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => $job->button === ['kind' => 'raffle', 'id' => $raffle->id, 'label' => '🎟 شرکت در قرعه‌کشی']
            && $job->segment === 'active'   // only those who may join are invited
            && str_contains($job->message, $raffle->title));
    }

    // ── joining ─────────────────────────────────────────────────────────

    public function test_a_customer_joins_with_one_tap_and_a_second_tap_is_not_a_second_entry(): void
    {
        $raffle = $this->raffle(['status' => Raffle::OPEN]);
        $customer = $this->customer();

        $first = $this->tap("rafjoin:{$raffle->id}", $customer->telegram_id);
        $second = $this->tap("rafjoin:{$raffle->id}", $customer->telegram_id);

        $this->assertSame(1, RaffleEntry::count());
        $this->assertStringContainsString('ثبت‌نام شدید', $first);
        $this->assertStringContainsString('قبلاً', $second);
    }

    public function test_the_rules_are_checked_on_the_tap(): void
    {
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'conditions' => ['buyers', 'active']]);
        $customer = $this->customer();

        $out = $this->tap("rafjoin:{$raffle->id}", $customer->telegram_id);
        $this->assertStringContainsString('خرید', $out);
        $this->assertSame(0, RaffleEntry::count());

        // A real purchase and a live service: now they may.
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 90000, 'currency' => 'IRT',
        ]);
        Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'external_id' => 'c1', 'status' => 'active', 'expires_at' => now()->addDays(5),
        ]);

        $this->tap("rafjoin:{$raffle->id}", $customer->telegram_id);
        $this->assertSame(1, RaffleEntry::count());
    }

    public function test_a_closed_raffle_an_admin_and_another_shops_raffle_take_no_entry(): void
    {
        $closed = $this->raffle(['status' => Raffle::CLOSED]);
        $open = $this->raffle(['status' => Raffle::OPEN]);
        $customer = $this->customer();

        $this->assertStringContainsString('بسته', $this->tap("rafjoin:{$closed->id}", $customer->telegram_id));
        $this->assertStringContainsString('ادمین', $this->tap("rafjoin:{$open->id}", self::ADMIN));

        $other = Tenant::create([
            'slug' => 'raf2', 'name' => 'Other', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:RAF2', 'bot_username' => 'raf2bot',
        ]);
        $theirs = Raffle::create(['tenant_id' => $other->id, 'title' => 'مال آن‌ها', 'status' => Raffle::OPEN, 'prizes' => []]);
        $this->tap("rafjoin:{$theirs->id}", $customer->telegram_id);

        $this->assertSame(0, RaffleEntry::count());
    }

    // ── the draw ────────────────────────────────────────────────────────

    public function test_the_draw_picks_distinct_winners_and_hands_every_prize_over(): void
    {
        Bus::fake([BroadcastMessageJob::class, ProvisionAccountJob::class]);
        $plan = $this->plan();
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'prizes' => [
            ['rank' => 1, 'kind' => 'percent', 'value' => 20, 'days' => 5],
            ['rank' => 2, 'kind' => 'wallet', 'value' => 50000],
            ['rank' => 3, 'kind' => 'plan', 'plan_id' => $plan->id],
            ['rank' => 4, 'kind' => 'text', 'text' => 'vless://gift'],
        ]]);
        $entrants = collect(range(1, 6))->map(fn () => $this->enter($raffle, $this->customer()));

        $this->tap("arafdrawok:{$raffle->id}");

        $raffle->refresh();
        $winners = $raffle->currentWinners()->get();
        $this->assertSame(Raffle::DRAWN, $raffle->status);
        $this->assertSame([1, 2, 3, 4], $winners->pluck('rank')->all());
        $this->assertCount(4, $winners->pluck('bot_user_id')->unique(), 'nobody wins two ranks');

        $byRank = $winners->keyBy('rank');
        $code = DiscountCode::where('code', $byRank[1]->delivery['code'])->firstOrFail();
        $this->assertSame(['percent', 20, 1], [$code->type, (int) $code->value, (int) $code->max_uses]);
        $this->assertSame(50000, (int) BotUser::find($byRank[2]->bot_user_id)->wallet_balance);
        $order = Order::findOrFail($byRank[3]->delivery['order_id']);
        $this->assertSame([$plan->id, 'paid', 0, $byRank[3]->bot_user_id], [(int) $order->plan_id, $order->status, (int) $order->amount, (int) $order->bot_user_id]);
        Bus::assertDispatched(ProvisionAccountJob::class, fn ($job) => $job->orderId === $order->id);
        $this->assertSame('vless://gift', $byRank[4]->delivery['text']);

        $this->assertSame([RaffleWinner::DELIVERED], $winners->pluck('status')->unique()->values()->all());
        $sent = $this->sentText();
        $this->assertStringContainsString($code->code, $sent, 'the winner is told their code');
        $this->assertStringContainsString('vless://gift', $sent);

        // …and everyone who entered and did not win hears the result.
        // A segment the broadcast job pages, not an id array carried in its payload.
        $losers = $entrants->pluck('telegram_id')->diff(BotUser::whereIn('id', $winners->pluck('bot_user_id'))->pluck('telegram_id'))->sort()->values()->all();
        Bus::assertDispatched(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => $job->segment === "raffle:{$raffle->id}"
            && $job->telegramIds === []
            && str_contains($job->message, '***'));
        $this->assertSame($losers, Segment::users($this->tenant, "raffle:{$raffle->id}")->pluck('telegram_id')->sort()->values()->all());
    }

    public function test_admins_and_banned_users_are_never_drawn(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['status' => Raffle::CLOSED, 'prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000], ['rank' => 2, 'kind' => 'wallet', 'value' => 1000]]]);
        $honest = $this->enter($raffle, $this->customer());
        $banned = $this->customer();
        $banned->forceFill(['is_banned' => true])->save();
        $this->enter($raffle, $banned);
        $this->enter($raffle, BotUser::where('telegram_id', self::ADMIN)->first());

        app(RaffleService::class)->draw($raffle);

        $this->assertSame([$honest->id], $raffle->currentWinners()->pluck('bot_user_id')->all(),
            'fewer eligible entrants than ranks: the last rank stays empty rather than going to either');
    }

    public function test_a_raffle_is_drawn_once(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000]]]);
        $winner = $this->enter($raffle, $this->customer());

        $this->tap("arafdrawok:{$raffle->id}");
        $again = $this->tap("arafdrawok:{$raffle->id}");

        $this->assertSame(1, RaffleWinner::count());
        $this->assertSame(1000, (int) $winner->fresh()->wallet_balance, 'paid once');
        $this->assertStringContainsString('قبلاً', $again);
    }

    public function test_a_draw_that_breaks_is_reported_and_never_shows_the_admin_sql(): void
    {
        Exceptions::fake();
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000]]]);
        $this->enter($raffle, $this->customer());
        // A schema fault inside the draw: a QueryException is a RuntimeException too, and used to be
        // shown to the admin as if it were one of drawRefusal()'s sentences.
        Schema::drop('raffle_winners');

        $out = $this->tap("arafdrawok:{$raffle->id}");

        $this->assertStringNotContainsString('raffle_winners', $out, 'no SQL in the alert');
        $this->assertStringContainsString('show_alert', $out);
        Exceptions::assertReported(QueryException::class);
        $this->assertSame(Raffle::OPEN, $raffle->fresh()->status, 'rolled back');
    }

    public function test_a_refused_draw_still_tells_the_admin_why_without_reporting(): void
    {
        Exceptions::fake();
        $raffle = $this->raffle(['status' => Raffle::DRAFT]);

        $out = $this->tap("arafdrawok:{$raffle->id}");

        $this->assertStringContainsString('هنوز شروع نشده', $out);
        Exceptions::assertNothingReported();
    }

    public function test_a_winner_who_never_got_the_message_keeps_the_same_prize_on_a_resend(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'prizes' => [['rank' => 1, 'kind' => 'fixed', 'value' => 30000, 'days' => 7]]]);
        $this->enter($raffle, $this->customer());
        $this->sender->willReceive([], ok: false);   // blocked the bot

        app(RaffleService::class)->draw($raffle);

        $winner = $raffle->currentWinners()->firstOrFail();
        $this->assertSame(RaffleWinner::UNNOTIFIED, $winner->status);
        $code = $winner->delivery['code'];

        $this->tap("arafresend:{$winner->id}");

        $this->assertSame(RaffleWinner::DELIVERED, $winner->fresh()->status);
        $this->assertSame($code, $winner->fresh()->delivery['code'], 'the same code, not a second one');
        $this->assertSame(1, DiscountCode::count());
        $this->assertSame((int) $winner->botUser->telegram_id, (int) DiscountCode::sole()->owner_telegram_id, 'a prize only its winner can spend');
    }

    public function test_a_replaced_winner_hands_the_rank_to_someone_new_and_loses_an_unseen_code(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'prizes' => [['rank' => 1, 'kind' => 'percent', 'value' => 10, 'days' => 3]]]);
        $this->enter($raffle, $this->customer());
        $this->enter($raffle, $this->customer());
        $this->sender->willReceive([], ok: false);
        app(RaffleService::class)->draw($raffle);
        $first = $raffle->currentWinners()->firstOrFail();

        $this->tap("arafreplok:{$first->id}");

        $current = $raffle->currentWinners()->firstOrFail();
        $this->assertNotSame($first->bot_user_id, $current->bot_user_id);
        $this->assertNotNull($first->fresh()->replaced_at);
        $this->assertFalse((bool) DiscountCode::where('code', $first->delivery['code'])->value('is_active'), 'nobody saw it, so it is switched off');
        $this->assertSame(RaffleWinner::DELIVERED, $current->status);
    }

    public function test_a_drawn_raffle_can_no_longer_be_edited(): void
    {
        $raffle = $this->raffle(['status' => Raffle::DRAWN]);

        $out = $this->tap("arafpk:{$raffle->id}:1:wallet");

        $this->assertStringContainsString('قابل ویرایش نیست', $out);
        $this->assertNull($this->adminAwaiting());
    }

    public function test_a_winner_who_has_their_prize_is_not_replaced_by_a_stale_button(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000]]]);
        $this->enter($raffle, $this->customer());
        $this->enter($raffle, $this->customer());
        app(RaffleService::class)->draw($raffle);
        $winner = $raffle->currentWinners()->firstOrFail();
        $this->assertSame(RaffleWinner::DELIVERED, $winner->status);

        $this->tap("arafreplok:{$winner->id}");

        $this->assertSame($winner->id, $raffle->currentWinners()->firstOrFail()->id);
        $this->assertSame(1, RaffleWinner::count());
    }

    public function test_a_text_prize_is_not_given_away_in_the_announcement(): void
    {
        // It is usually the thing itself — a config, a gift-card code — and the announcement goes to
        // every customer.
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'prizes' => [['rank' => 1, 'kind' => 'text', 'text' => 'vless://SECRET@host:443']]]);

        $preview = $this->tap("arafann:{$raffle->id}");
        $this->tap("arafannok:{$raffle->id}");

        $this->assertStringNotContainsString('SECRET', $preview);
        $this->assertStringContainsString('جایزهٔ ویژه', $preview);
        Bus::assertDispatched(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => ! str_contains($job->message, 'SECRET'));
    }

    public function test_an_unfinished_prize_cannot_be_announced(): void
    {
        // A rank added after opening starts empty.
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000], ['rank' => 2]]]);

        $out = $this->tap("arafannok:{$raffle->id}");

        $this->assertStringContainsString('تعیین نشده', $out);
        Bus::assertNotDispatched(BroadcastMessageJob::class);
    }

    public function test_a_product_whose_stock_is_gone_is_not_drawn_for(): void
    {
        $plan = $this->plan();
        $plan->update(['stock' => 0]);
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'prizes' => [['rank' => 1, 'kind' => 'plan', 'plan_id' => $plan->id]]]);
        $this->enter($raffle, $this->customer());

        $out = $this->tap("arafdraw:{$raffle->id}");

        $this->assertStringContainsString('موجودی', $out);
        $this->assertSame(Raffle::OPEN, $raffle->fresh()->status);
        $this->assertSame(0, RaffleWinner::count());
    }

    public function test_the_card_says_when_a_service_prize_failed_to_build(): void
    {
        Bus::fake([BroadcastMessageJob::class, ProvisionAccountJob::class]);
        $plan = $this->plan();
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'prizes' => [['rank' => 1, 'kind' => 'plan', 'plan_id' => $plan->id]]]);
        $this->enter($raffle, $this->customer());
        app(RaffleService::class)->draw($raffle);
        $order = Order::findOrFail($raffle->currentWinners()->firstOrFail()->delivery['order_id']);

        $this->assertStringContainsString('در حال ساخت', $this->tap("araf:{$raffle->id}"));

        $order->update(['status' => 'failed']);
        $this->assertStringContainsString('ساخت سرویس ناموفق', $this->tap("araf:{$raffle->id}"));
    }

    public function test_a_service_prize_does_not_reach_the_admin_as_a_zero_toman_sale(): void
    {
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $plan = $this->plan();
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $plan->locations()->attach($location->id);
        $winner = $this->customer();
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $winner->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT', 'meta' => ['raffle_id' => 1, 'raffle_rank' => 1],
        ]);

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $this->assertSame('active', $order->fresh()->status, 'the prize was built');
        $this->assertStringNotContainsString('خرید جدید', $this->sentText());
    }

    // ── the scheduler ───────────────────────────────────────────────────
    // ── the scheduler ───────────────────────────────────────────────────

    public function test_a_raffle_whose_end_has_passed_is_drawn_by_itself(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $due = $this->raffle(['status' => Raffle::OPEN, 'ends_at' => now()->subMinute(), 'prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000]]]);
        $this->enter($due, $this->customer());
        $later = $this->raffle(['status' => Raffle::OPEN, 'ends_at' => now()->addDay(), 'prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000]]]);

        $this->artisan('bot:raffles-due')->assertExitCode(0);

        $this->assertSame(Raffle::DRAWN, $due->fresh()->status);
        $this->assertSame(Raffle::OPEN, $later->fresh()->status);
        $this->assertStringContainsString('خودکار انجام شد', $this->sentText(), 'the admins are told');
    }

    public function test_a_due_raffle_with_a_broken_prize_is_closed_and_the_admin_told_not_drawn(): void
    {
        $plan = $this->plan();
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'ends_at' => now()->subMinute(), 'prizes' => [['rank' => 1, 'kind' => 'plan', 'plan_id' => $plan->id]]]);
        $this->enter($raffle, $this->customer());
        $plan->delete();

        $this->artisan('bot:raffles-due')->assertExitCode(0);
        $this->artisan('bot:raffles-due')->assertExitCode(0);

        $this->assertSame(Raffle::CLOSED, $raffle->fresh()->status);
        $this->assertSame(0, RaffleWinner::count());
        $this->assertSame(1, substr_count($this->sentText(), 'انجام نشد'), 'told once, not every minute');
    }

    public function test_a_shop_whose_bot_is_switched_off_is_not_drawn_until_it_is_back(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'ends_at' => now()->subMinute(), 'prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000]]]);
        $this->enter($raffle, $this->customer());
        $this->tenant->update(['switches' => ['bot' => false]]);

        $this->artisan('bot:raffles-due')->assertExitCode(0);
        $this->assertSame(Raffle::OPEN, $raffle->fresh()->status);

        $this->tenant->update(['switches' => ['bot' => true]]);
        $this->artisan('bot:raffles-due')->assertExitCode(0);
        $this->assertSame(Raffle::DRAWN, $raffle->fresh()->status);
    }

    public function test_a_suspended_shops_raffle_is_not_drawn(): void
    {
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'ends_at' => now()->subMinute(), 'prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000]]]);
        $this->enter($raffle, $this->customer());
        $this->tenant->update(['status' => 'suspended']);

        $this->artisan('bot:raffles-due')->assertExitCode(0);

        $this->assertSame(Raffle::OPEN, $raffle->fresh()->status);
    }

    // ── fairness ────────────────────────────────────────────────────────

    public function test_the_pick_is_distinct_and_does_not_favour_anyone(): void
    {
        $ids = range(1, 10);
        $hits = array_fill_keys($ids, 0);

        for ($i = 0; $i < 3000; $i++) {
            $picked = RaffleService::pick($ids, 3);
            $this->assertCount(3, array_unique($picked));
            foreach ($picked as $id) {
                $hits[$id]++;
            }
        }

        // 3000 draws × 3 of 10: each id expected 900 times. A biased shuffle lands far outside this.
        foreach ($hits as $id => $count) {
            $this->assertGreaterThan(750, $count, "id {$id} drawn too rarely");
            $this->assertLessThan(1050, $count, "id {$id} drawn too often");
        }
        $this->assertSame([], RaffleService::pick([], 3));
        $this->assertCount(2, RaffleService::pick([4, 5], 3), 'never more than there are');
    }

    public function test_the_results_hide_the_winners_names(): void
    {
        $user = new BotUser(['first_name' => 'علی رضایی']);

        $this->assertSame('علی ***', RaffleService::maskedName($user));
        $this->assertSame('کاربر ***', RaffleService::maskedName(new BotUser));
        $this->assertSame('🥇 نفر اول', RafflePrize::rankLabel(1));
    }

    // ── the card ────────────────────────────────────────────────────────

    public function test_the_card_lists_entrants_and_deletes_only_after_a_confirmation(): void
    {
        $raffle = $this->raffle(['status' => Raffle::OPEN]);
        $this->enter($raffle, $this->customer('مریم'));

        $this->assertStringContainsString('مریم', $this->tap("arafent:{$raffle->id}:0"));

        $ask = $this->tap("arafdelask:{$raffle->id}");
        $this->assertNotNull($raffle->fresh(), 'the first tap only asks');
        $this->assertStringContainsString("arafdel:{$raffle->id}", $ask);

        $this->tap("arafdel:{$raffle->id}");
        $this->assertNull($raffle->fresh());
        $this->assertSame(0, RaffleEntry::count());
    }

    public function test_another_shops_raffle_cannot_be_opened_from_this_one(): void
    {
        $other = Tenant::create([
            'slug' => 'raf3', 'name' => 'Other', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:RAF3', 'bot_username' => 'raf3bot',
        ]);
        $theirs = Raffle::create(['tenant_id' => $other->id, 'title' => 'مال آن‌ها', 'status' => Raffle::DRAFT, 'prizes' => []]);

        $this->assertStringNotContainsString('مال آن‌ها', $this->tap("araf:{$theirs->id}"));
        $this->tap("arafdel:{$theirs->id}");
        $this->assertNotNull($theirs->fresh());
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function raffle(array $attrs = []): Raffle
    {
        return Raffle::create(array_merge([
            'tenant_id' => $this->tenant->id, 'title' => 'قرعه‌کشی '.uniqid(), 'status' => Raffle::DRAFT,
            'prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000], ['rank' => 2, 'kind' => 'wallet', 'value' => 500]],
            'conditions' => [],
        ], $attrs));
    }

    private function customer(string $name = 'Cust'): BotUser
    {
        $n = ++$this->customers;

        return BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 8800 + $n, 'first_name' => $name.' '.$n, 'wallet_balance' => 0]);
    }

    private function enter(Raffle $raffle, BotUser $user): BotUser
    {
        RaffleEntry::create(['raffle_id' => $raffle->id, 'bot_user_id' => $user->id]);

        return $user;
    }

    private function plan(): Plan
    {
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => '۱ ماهه', 'is_visible' => true]);

        return Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => '۵۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 100000,
            'is_active' => true, 'visibility' => 'public',
        ]);
    }

    private function adminAwaiting(): ?string
    {
        $awaiting = BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null;

        return is_array($awaiting) ? ($awaiting['state'] ?? null) : $awaiting;
    }

    /** Everything TelegramSender sent (winner messages, admin notices), as one string. */
    private function sentText(): string
    {
        $out = '';
        foreach ($this->sender->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return json_decode('"'.addcslashes($out, '"').'"') ?? $out;
    }

    private function tap(string $data, int $from = self::ADMIN): string
    {
        return $this->send([
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ]);
    }

    private function type(string $text, int $from = self::ADMIN): string
    {
        return $this->send([
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'text' => $text,
            ],
        ]);
    }

    private function send(array $update): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $update, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= json_encode(TelegramRequests::decode($r['request']), JSON_UNESCAPED_UNICODE)."\n";
            }
        }

        return $out;
    }

    public function test_the_condition_and_end_pickers_can_be_left_without_saving(): void
    {
        $raffle = $this->raffle();

        // Bare, or behind BackTrail's «bk:» when one picker was opened from the other.
        $this->assertMatchesRegularExpression('/"(bk:)?araf:'.$raffle->id.'"/', $this->tap("arafcond:{$raffle->id}"));
        $this->assertMatchesRegularExpression('/"(bk:)?araf:'.$raffle->id.'"/', $this->tap("arafend:{$raffle->id}"));
    }
}
