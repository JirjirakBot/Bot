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
 * «قرعه‌کشی شبانه» at the edges a real series meets: summer (Iran has had no DST since 2022, so
 * the offset is +03:30 all year), a midnight draw, a scheduler that missed the minute or the whole
 * night, an admin who edits a round in the middle of the series, and a round that is deleted.
 */
class NightlyRaffleEdgeTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7901;

    private Tenant $tenant;

    private int $customers = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'nightx', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:NGX', 'bot_username' => 'nightxbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        $sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $sender);
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    public function test_tehran_is_three_and_a_half_hours_ahead_in_summer_too(): void
    {
        // 1 July — a date that used to be daylight-saving time in Iran.
        $next = RaffleRepeat::next(RaffleRepeat::DAILY, 22 * 60, null, Carbon::parse('2027-07-01 10:00', 'UTC'));

        $this->assertSame('2027-07-01 18:30', $next->copy()->setTimezone('UTC')->format('Y-m-d H:i'));
        $this->assertSame('2027-07-01 22:00', $next->copy()->setTimezone('Asia/Tehran')->format('Y-m-d H:i'));
    }

    public function test_a_midnight_draw_and_a_late_draw_across_midnight_keep_the_calendar(): void
    {
        // Drawn half a minute after a 00:00 draw time: tomorrow's midnight, never the one just passed.
        $midnight = RaffleRepeat::next(RaffleRepeat::DAILY, 0, null, Carbon::parse('2026-10-05 00:00:30', 'Asia/Tehran'));
        $this->assertSame('2026-10-06 00:00', $midnight->copy()->setTimezone('Asia/Tehran')->format('Y-m-d H:i'));

        // A 23:45 round the scheduler only reached at 00:10: tonight's 23:45 follows, no day is skipped.
        $late = RaffleRepeat::next(RaffleRepeat::DAILY, 23 * 60 + 45, null, Carbon::parse('2026-10-06 00:10', 'Asia/Tehran'));
        $this->assertSame('2026-10-06 23:45', $late->copy()->setTimezone('Asia/Tehran')->format('Y-m-d H:i'));

        // Weekly, asked on the day itself before the hour: today.
        $friday = Carbon::parse('2026-10-09 20:00', 'Asia/Tehran'); // a Friday
        $this->assertSame(5, $friday->dayOfWeek);
        $weekly = RaffleRepeat::next(RaffleRepeat::WEEKLY, 21 * 60, 5, $friday);
        $this->assertSame('2026-10-09 21:00', $weekly->copy()->setTimezone('Asia/Tehran')->format('Y-m-d H:i'));
        // …and after it: a week later.
        $weekly = RaffleRepeat::next(RaffleRepeat::WEEKLY, 21 * 60, 5, $friday->copy()->setTime(21, 0, 5));
        $this->assertSame('2026-10-16 21:00', $weekly->copy()->setTimezone('Asia/Tehran')->format('Y-m-d H:i'));
    }

    public function test_a_bot_that_was_off_for_three_nights_opens_one_round_not_four(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        Carbon::setTestNow(Carbon::parse('2026-10-04 15:00', 'Asia/Tehran'));
        $raffle = $this->raffle([
            'status' => Raffle::OPEN, 'repeat' => RaffleRepeat::DAILY, 'repeat_minute' => 22 * 60,
            'ends_at' => Carbon::parse('2026-10-01 22:00', 'Asia/Tehran'),
        ]);
        $this->enter($raffle);
        $this->enter($raffle); // one winner, one who hears the results

        $this->artisan('bot:raffles-due')->assertExitCode(0);
        $this->artisan('bot:raffles-due')->assertExitCode(0);

        $this->assertSame(2, Raffle::count());
        $next = Raffle::findOrFail($raffle->fresh()->next_round_id);
        $this->assertSame('2026-10-04 22:00', $next->ends_at->copy()->setTimezone('Asia/Tehran')->format('Y-m-d H:i'), 'tonight, not a backlog');
        $this->assertTrue($next->acceptsEntries());

        // Announced once — the second tick found nothing due.
        Bus::assertDispatchedTimes(BroadcastMessageJob::class, 2); // results + the new round
        Bus::assertDispatched(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => ($job->button['id'] ?? null) === $next->id);
    }

    public function test_an_admin_edit_to_tonights_round_carries_into_the_rounds_after_it(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'repeat' => RaffleRepeat::DAILY, 'repeat_minute' => 600]);
        $this->enter($raffle);
        app(RaffleService::class)->draw($raffle, self::ADMIN);
        $tonight = Raffle::findOrFail($raffle->fresh()->next_round_id);

        // Mid-series: a bigger prize and a later hour for tonight.
        $tonight->update(['prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 5000]], 'title' => 'قرعه ویژه']);
        $this->tap("arafrepm:{$tonight->id}:-1:23:30");
        $tonight->refresh();
        $this->assertSame(23 * 60 + 30, $tonight->repeat_minute);
        $this->assertSame('23:30', $tonight->ends_at->copy()->setTimezone('Asia/Tehran')->format('H:i'), 'tonight moves to the new time');

        $this->enter($tonight);
        app(RaffleService::class)->draw($tonight, self::ADMIN);
        $after = Raffle::findOrFail($tonight->fresh()->next_round_id);

        $this->assertSame(5000, $after->prizes[0]['value']);
        $this->assertSame('قرعه ویژه', $after->title);
        $this->assertSame(23 * 60 + 30, $after->repeat_minute);
        $this->assertSame(3, $after->round);
        $this->assertSame($raffle->id, (int) $after->series_id);
    }

    public function test_deleting_tonights_round_ends_the_series_and_leaves_no_dead_button(): void
    {
        Bus::fake([BroadcastMessageJob::class]);
        $raffle = $this->raffle(['status' => Raffle::OPEN, 'repeat' => RaffleRepeat::DAILY, 'repeat_minute' => 600]);
        $this->enter($raffle);
        app(RaffleService::class)->draw($raffle, self::ADMIN);
        $tonight = Raffle::findOrFail($raffle->fresh()->next_round_id);

        $this->tap("arafdel:{$tonight->id}");
        $this->assertNull(Raffle::find($tonight->id));

        // Last night's card no longer offers «🔁 دور بعد» to a round that is gone.
        $card = $this->tap("araf:{$raffle->id}");
        $this->assertStringNotContainsString("araf:{$tonight->id}\"", $card);

        // Last night's join button: the round it pointed on to is gone, so it says registration is closed.
        $late = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 9960, 'first_name' => 'Late']);
        $reply = $this->tap("rafjoin:{$raffle->id}", 9960);
        $this->assertStringContainsString('بسته', $reply);
        $this->assertSame(0, RaffleEntry::where('bot_user_id', $late->id)->count());

        // And nothing reopens by itself.
        $this->artisan('bot:raffles-due')->assertExitCode(0);
        $this->assertSame(1, Raffle::count());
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
        $user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 9700 + $n, 'first_name' => 'C'.$n]);
        RaffleEntry::create(['raffle_id' => $raffle->id, 'bot_user_id' => $user->id]);

        return $user;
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
