<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\LotterySpinRevealJob;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\FairLottery;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🎞 انیمیشن چرخش» — the reel turns and stops on the prize the server drew.
 *
 * What must hold: the prize is the customer's before a single frame is drawn; the reel stops on THAT
 * prize's symbol (a wheel that shows one thing and pays another is lying); the animation never runs
 * inside the webhook; and a reveal whose message is gone still reaches the customer.
 */
class WheelAnimationTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7300;

    private const CUSTOMER = 7400;

    private Nutgram $sender;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.lottery_animation' => true]);
        $this->sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sender);
        TelegramSender::flushBots();
        Sleep::fake();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function shop(array $lottery): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'wanim', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:WANIM', 'bot_username' => 'wanimbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'lottery' => $lottery + ['enabled' => true]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust']);

        return $tenant;
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    public function test_the_spin_pays_at_once_and_the_reel_is_left_to_the_queue(): void
    {
        Queue::fake();
        $tenant = $this->shop(['mode' => 'weighted', 'prizes' => [10000], 'weights' => ['cash:10000' => 1]]);

        $tap = $this->tap($tenant, 'lotteryspin', self::CUSTOMER);

        $this->assertSame(10000, (int) $this->customer($tenant)->wallet_balance, 'the prize does not wait for the show');
        $this->assertStringContainsString('در حال چرخش', $tap);
        $this->assertStringNotContainsString('تبریک', $tap, 'the result is not given away before the reel stops');
        Queue::assertPushedOn('high', LotterySpinRevealJob::class, fn (LotterySpinRevealJob $job) => $job->symbol === '💰'
            && $job->chatId === self::CUSTOMER && $job->messageId === 1 && str_contains($job->resultText, 'تبریک'));
    }

    public function test_the_reel_slows_and_stops_on_the_drawn_prize_then_shows_the_result(): void
    {
        $tenant = $this->shop(['mode' => 'weighted', 'prizes' => [10000], 'weights' => ['cash:0' => 1, 'cash:10000' => 0]]);

        $this->tap($tenant, 'lotteryspin', self::CUSTOMER);   // the sync queue runs the reveal inline

        $edits = $this->edits();
        $this->assertCount(count(LotterySpinRevealJob::PAUSES), $edits, 'one edit per frame, the last with the result');
        $this->assertStringContainsString('▸ 😔 ◂', end($edits), 'a blank stops on the blank');
        $this->assertStringContainsString('برنده نشدید', end($edits));
        $this->assertStringContainsString('menu:main', $this->raw(), 'and the way back comes with it');
        Sleep::assertSequence(array_map(fn (int $ms) => Sleep::for($ms)->milliseconds(), LotterySpinRevealJob::PAUSES));
    }

    public function test_each_prize_kind_has_its_own_stop_and_every_frame_is_a_real_window(): void
    {
        foreach ([['💰', ['kind' => 'cash', 'amount' => 5]], ['🎟', ['kind' => 'discount']], ['📦', ['kind' => 'config']]] as [$symbol, $prize]) {
            $this->assertSame($symbol, LotterySpinRevealJob::symbolFor($prize, false));
            $frames = LotterySpinRevealJob::frames($symbol);
            $this->assertStringContainsString("▸ {$symbol} ◂", end($frames));
            $this->assertCount(count(array_unique($frames)), $frames, 'the reel moves on every frame');
        }
        $this->assertSame('😔', LotterySpinRevealJob::symbolFor(['kind' => 'cash', 'amount' => 0], true));
    }

    /** A code prize keeps its copy button and its HTML once the reel stops. */
    public function test_a_won_code_arrives_copyable(): void
    {
        $tenant = $this->shop(['prizes' => [FairLottery::compact(FairLottery::discount('percent', 10, 3))]]);

        $this->tap($tenant, 'lotteryspin', self::CUSTOMER);

        $raw = $this->raw();
        $this->assertStringContainsString('copy_text', $raw);
        $this->assertStringContainsString('"parse_mode":"HTML"', $raw);
    }

    /** The customer deleted the message mid-spin: the result still reaches them, as a new message. */
    public function test_a_result_that_cannot_be_edited_in_is_sent_instead(): void
    {
        $tenant = $this->shop(['mode' => 'weighted', 'prizes' => [10000], 'weights' => ['cash:10000' => 1]]);
        $job = new LotterySpinRevealJob($tenant->id, self::CUSTOMER, 99, '💰', '🎉 تبریک! برنده شدید.');
        foreach (LotterySpinRevealJob::PAUSES as $_) {
            $this->sender->willReceive(['error_code' => 400, 'description' => 'Bad Request: message to edit not found'], false);
        }

        $job->handle();

        $methods = array_map(fn ($r) => (string) $r['request']->getUri(), array_filter($this->sender->getRequestHistory(), fn ($r) => isset($r['request'])));
        $this->assertStringContainsString('sendMessage', (string) end($methods));
        $this->assertStringContainsString('تبریک', $this->raw());
    }

    public function test_the_owner_can_switch_the_animation_off(): void
    {
        $tenant = $this->shop(['mode' => 'weighted', 'prizes' => [10000], 'weights' => ['cash:10000' => 1]]);

        $this->assertStringContainsString('lotteryanim', $this->tap($tenant, 'admin:lottery'));
        $this->tap($tenant, 'lotteryanim');
        $this->assertFalse($tenant->fresh()->branding['lottery']['animate']);
        $this->tap($tenant, 'lotteryanim', self::CUSTOMER);
        $this->assertFalse($tenant->fresh()->branding['lottery']['animate'], 'a customer cannot flip it');

        Queue::fake();
        $tap = $this->tap($tenant, 'lotteryspin', self::CUSTOMER);
        $this->assertStringContainsString('تبریک', $tap, 'off: the result at once, as before');
        Queue::assertNotPushed(LotterySpinRevealJob::class);
    }

    /** While the next turn is not due, the wheel's page still says what the last spin won. */
    public function test_the_wheel_page_remembers_the_last_result(): void
    {
        Queue::fake();
        $tenant = $this->shop(['mode' => 'weighted', 'prizes' => [10000], 'weights' => ['cash:10000' => 1]]);
        $this->tap($tenant, 'lotteryspin', self::CUSTOMER);

        $this->assertStringContainsString('جایزهٔ آخرین چرخش', $this->tap($tenant, 'menu:lottery', self::CUSTOMER));
    }

    // ── harness ─────────────────────────────────────────────────────────

    /** @return list<string> the text of each edit the reveal made */
    private function edits(): array
    {
        $out = [];
        foreach ($this->sender->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'editMessageText')) {
                $out[] = (string) (TelegramRequests::decode($r['request'])['text'] ?? '');
            }
        }

        return $out;
    }

    private function raw(): string
    {
        $out = '';
        foreach ($this->sender->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= json_encode(TelegramRequests::decode($r['request']), JSON_UNESCAPED_UNICODE)."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= json_encode(TelegramRequests::decode($r['request']), JSON_UNESCAPED_UNICODE)."\n";
            }
        }

        return $out;
    }
}
