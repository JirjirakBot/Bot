<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\BroadcastMessageJob;
use App\Models\BotUser;
use App\Models\Raffle;
use App\Models\RaffleEntry;
use App\Models\Tenant;
use App\Services\RaffleService;
use App\Support\RaffleRepeat;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «قرعه‌کشی شبانه» — a raffle whose next round opens by itself once a round is drawn.
 *
 * The two things that must not go wrong: the time is TEHRAN wall-clock time whatever timezone a
 * Carbon arrives in, and the every-minute scheduler opens exactly one next round per draw.
 */
class NightlyRaffleTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7801;

    private Tenant $tenant;

    private Nutgram $sender;

    private int $customers = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'night', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:NGT', 'bot_username' => 'nightbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        $this->sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sender);
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    // ── the schedule ────────────────────────────────────────────────────

    public function test_the_next_occurrence_is_tehran_time_whatever_timezone_it_is_asked_in(): void
    {
        // 18:00 UTC is 21:30 in Tehran: tonight's 22:00 is half an hour away.
        $utc = Carbon::parse('2026-10-01 18:00:00', 'UTC');
        $next = RaffleRepeat::next(RaffleRepeat::DAILY, 22 * 60, null, $utc);

        $this->assertSame('2026-10-01 22:00', $next->copy()->setTimezone('Asia/Tehran')->format('Y-m-d H:i'));
        $this->assertSame(config('app.timezone'), $next->getTimezone()->getName(), 'stored in the app timezone');

        // Asked at 22:00:40 Tehran, the draw just past is not «next»: tomorrow's is.
        $late = RaffleRepeat::next(RaffleRepeat::DAILY, 22 * 60, null, Carbon::parse('2026-10-01 22:00:40', 'Asia/Tehran'));
        $this->assertSame('2026-10-02 22:00', $late->copy()->setTimezone('Asia/Tehran')->format('Y-m-d H:i'));
    }

    public function test_a_weekly_schedule_lands_on_its_weekday(): void
    {
        // 2026-10-01 is a Thursday; Friday (5) 21:30 is the next day.
        $next = RaffleRepeat::next(RaffleRepeat::WEEKLY, 21 * 60 + 30, 5, Carbon::parse('2026-10-01 23:00', 'Asia/Tehran'));
        $this->assertSame('2026-10-02 21:30 5', $next->copy()->setTimezone('Asia/Tehran')->format('Y-m-d H:i w'));

        // On Friday after 21:30, the Friday a week later.
        $after = RaffleRepeat::next(RaffleRepeat::WEEKLY, 21 * 60 + 30, 5, Carbon::parse('2026-10-02 21:45', 'Asia/Tehran'));
        $this->assertSame('2026-10-09 21:30', $after->copy()->setTimezone('Asia/Tehran')->format('Y-m-d H:i'));

        $this->assertNull(RaffleRepeat::next(RaffleRepeat::WEEKLY, 600, null, now()), 'weekly with no day is no schedule');
        $this->assertNull(RaffleRepeat::next(RaffleRepeat::DAILY, 1440, null, now()));
        $this->assertNull(RaffleRepeat::next(RaffleRepeat::NONE, 600, null, now()));
    }

    // ── the admin side ──────────────────────────────────────────────────

    public function test_an_admin_sets_a_nightly_draw_by_picking_hour_and_minute(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-01 12:00', 'Asia/Tehran'));
        $raffle = $this->raffle(['status' => Raffle::OPEN]);

        $this->assertStringContainsString("arafrepset:{$raffle->id}:daily", $this->tap("arafrep:{$raffle->id}"));
        $this->assertStringContainsString("arafreph:{$raffle->id}:-1:22", $this->tap("arafrepset:{$raffle->id}:daily"));
        $this->assertStringContainsString("arafrepm:{$raffle->id}:-1:22:30", $this->tap("arafreph:{$raffle->id}:-1:22"));
        $card = $this->tap("arafrepm:{$raffle->id}:-1:22:30");

        $raffle->refresh();
        $this->assertSame(RaffleRepeat::DAILY, $raffle->repeat);
        $this->assertSame(22 * 60 + 30, $raffle->repeat_minute);
        $this->assertSame($raffle->id, (int) $raffle->series_id);
        $this->assertSame('2026-10-01 22:30', $raffle->ends_at->copy()->setTimezone('Asia/Tehran')->format('Y-m-d H:i'), 'tonight');
        $this->assertStringContainsString('۲۲:۳۰', $card);
    }

    public function test_a_weekly_draw_and_stopping_it(): void
    {
        $raffle = $this->raffle(['status' => Raffle::OPEN]);

        $this->tap("arafrepset:{$raffle->id}:weekly");
        $this->tap("arafrepm:{$raffle->id}:5:21:15");
        $this->assertSame([RaffleRepeat::WEEKLY, 5, 21 * 60 + 15], [$raffle->fresh()->repeat, $raffle->fresh()->repeat_weekday, $raffle->fresh()->repeat_minute]);

        $this->tap("arafrepset:{$raffle->id}:none");
        $this->assertFalse($raffle->fresh()->repeats(), 'the admin can stop the repetition');
    }

    public function test_another_shops_raffle_cannot_be_scheduled_from_here(): void
    {
        $other = Tenant::create(['slug' => 'o2', 'name' => 'O', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);
        $foreign = Raffle::create(['tenant_id' => $other->id, 'title' => 'X', 'status' => Raffle::OPEN, 'prizes' => [], 'conditions' => []]);

        $this->tap("arafrepm:{$foreign->id}:-1:22:0");

        $this->assertSame(RaffleRepeat::NONE, $foreign->fresh()->repeat);
    }

    // ── the rounds ──────────────────────────────────────────────────────

    public function test_the_scheduler_opens_exactly_one_next_round_per_draw_and_announces_it(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        Carbon::setTestNow(Carbon::parse('2026-10-01 21:00', 'Asia/Tehran'));
        $raffle = $this->raffle([
            'status' => Raffle::OPEN, 'repeat' => RaffleRepeat::DAILY, 'repeat_minute' => 22 * 60,
            'ends_at' => Carbon::parse('2026-10-01 22:00', 'Asia/Tehran'), 'conditions' => ['buyers'],
        ]);
        $this->enter($raffle);

        // Not yet due.
        $this->artisan('bot:raffles-due')->assertExitCode(0);
        $this->assertSame(1, Raffle::count());

        // Due: the every-minute scheduler fires twice more in the same minute.
        Carbon::setTestNow(Carbon::parse('2026-10-01 22:00:30', 'Asia/Tehran'));
        $this->artisan('bot:raffles-due')->assertExitCode(0);
        $this->artisan('bot:raffles-due')->assertExitCode(0);

        $this->assertSame(2, Raffle::count(), 'one next round, not one per scheduler tick');
        $raffle->refresh();
        $next = Raffle::findOrFail($raffle->next_round_id);
        $this->assertSame(Raffle::DRAWN, $raffle->status);
        $this->assertSame(Raffle::OPEN, $next->status);
        $this->assertSame(2, $next->round);
        $this->assertSame($raffle->id, (int) $next->series_id);
        $this->assertSame($raffle->prizes, $next->prizes, 'the same prizes');
        $this->assertSame(['buyers'], $next->conditions, 'the same rules');
        $this->assertSame('2026-10-02 22:00', $next->ends_at->copy()->setTimezone('Asia/Tehran')->format('Y-m-d H:i'));
        $this->assertSame(0, $next->entries()->count(), 'a fresh round starts empty');

        // The customers are told, the way «📣 اعلام به کاربران» tells them.
        Bus::assertDispatched(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => ($job->button['id'] ?? null) === $next->id
            && $job->segment === 'all' && str_contains($job->message, 'دور ۲'));
        $this->assertStringContainsString('دور ۲ باز شد', $this->sentText(), 'the draw report says so');

        // A manual draw of the drawn round again is refused, and still opens nothing.
        try {
            app(RaffleService::class)->draw($raffle);
        } catch (\RuntimeException) {
        }
        $this->assertSame(2, Raffle::count());

        // Tomorrow night: the second round is drawn and the third opens.
        $this->enter($next);
        Carbon::setTestNow(Carbon::parse('2026-10-02 22:01', 'Asia/Tehran'));
        $this->artisan('bot:raffles-due')->assertExitCode(0);
        $this->assertSame(3, Raffle::count());
        $this->assertSame(3, Raffle::findOrFail($next->fresh()->next_round_id)->round);
    }

    public function test_a_stopped_raffle_opens_no_next_round(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'repeat' => RaffleRepeat::DAILY, 'repeat_minute' => 600, 'ends_at' => now()->subMinute()]);
        $this->enter($raffle);
        $this->tap("arafrepset:{$raffle->id}:none");

        $this->artisan('bot:raffles-due')->assertExitCode(0);

        $this->assertSame(Raffle::DRAWN, $raffle->fresh()->status);
        $this->assertSame(1, Raffle::count());
    }

    public function test_the_next_round_waits_as_a_draft_while_another_raffle_is_open(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['status' => Raffle::CLOSED, 'repeat' => RaffleRepeat::DAILY, 'repeat_minute' => 600]);
        $this->enter($raffle);
        $this->raffle(['status' => Raffle::OPEN, 'title' => 'دیگری']);

        app(RaffleService::class)->draw($raffle, self::ADMIN);

        $next = Raffle::findOrFail($raffle->fresh()->next_round_id);
        $this->assertSame(Raffle::DRAFT, $next->status, 'only one raffle takes entries at a time');
        Bus::assertNotDispatched(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => ($job->button['id'] ?? null) === $next->id);
    }

    public function test_last_nights_join_button_joins_tonights_round(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'repeat' => RaffleRepeat::DAILY, 'repeat_minute' => 600]);
        $this->enter($raffle);
        app(RaffleService::class)->draw($raffle, self::ADMIN);
        $next = Raffle::findOrFail($raffle->fresh()->next_round_id);
        $late = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 9950, 'first_name' => 'Late']);

        $this->tap("rafjoin:{$raffle->id}", 9950);

        $this->assertTrue(RaffleEntry::where('raffle_id', $next->id)->where('bot_user_id', $late->id)->exists());
        $this->assertFalse(RaffleEntry::where('raffle_id', $raffle->id)->where('bot_user_id', $late->id)->exists());
    }

    // ── harness ─────────────────────────────────────────────────────────

    private function raffle(array $attrs = []): Raffle
    {
        return Raffle::create(array_merge([
            'tenant_id' => $this->tenant->id, 'title' => 'قرعه شبانه', 'status' => Raffle::DRAFT,
            'prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000]], 'conditions' => [],
        ], $attrs));
    }

    private function enter(Raffle $raffle): BotUser
    {
        $n = ++$this->customers;
        $user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 9800 + $n, 'first_name' => 'C'.$n]);
        RaffleEntry::create(['raffle_id' => $raffle->id, 'bot_user_id' => $user->id]);

        return $user;
    }

    private function sentText(): string
    {
        $out = '';
        foreach ($this->sender->getRequestHistory() as $r) {
            $body = TelegramRequests::decode($r['request'] ?? null) ?: [];
            $out .= ($body['text'] ?? '')."\n";
        }

        return $out;
    }

    private function tap(string $data, int $from = self::ADMIN): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 999999),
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
                $out .= json_encode(TelegramRequests::decode($r['request']), JSON_UNESCAPED_UNICODE)."\n";
            }
        }

        return $out;
    }
}
