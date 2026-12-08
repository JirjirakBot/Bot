<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\BroadcastMessageJob;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\BroadcastReach;
use App\Support\Segment;
use App\Support\TelegramSender;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\TestCase;

/**
 * The recipients a broadcast can never reach, and the report that used to hide them.
 *
 * TelegramSender sorts every send into `sent`, `failed` (a real error, worth retrying) and `skipped`
 * — «this chat will never receive anything»: they blocked the bot, deleted the account, never
 * started it. The completion summary counted the first two. The third simply vanished, so a
 * broadcast to four thousand people could report «ارسال موفق: ۱۲ / کل گیرندگان: ۴٫۰۰۰» and leave
 * 3,988 unexplained.
 *
 * The audience that suffers most is exactly «بدون سرویس فعال» — people who tried the shop once and
 * left, blocking the bot on the way out. So «پیام همگانی که میخوام بفرستم برای اونایی که سرویس فعال
 * ندارن ارسال نمیشه» is a correct reading of a report that told the seller nothing. The segment
 * itself was never wrong (BroadcastAdminTest pins that); what was wrong was the silence.
 *
 * The mark then went from advisory to a filter: a stamped customer is left out of every audience
 * and nudge until Telegram or the customer says they are back (BlockedCustomersAreSkippedTest has
 * the sweeps). Here: the stamp, the exclusion, the count beside the headcount, and the clearing.
 */
class BroadcastReachTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    protected function setUp(): void
    {
        parent::setUp();
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'reach', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:TEST', 'bot_username' => 'reachbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    /**
     * A 403 whose description Telegram actually sends.
     *
     * `FakeNutgram::willReceive()` writes only `ok` and `result`, and the exception message is built
     * from the body's `description` — which is the half TelegramSender::isPermanent() reads. So the
     * response has to be appended as itself.
     */
    private function queueBlocked(Nutgram $fake): void
    {
        $handler = (new ReflectionProperty($fake::class, 'mockHandler'))->getValue($fake);
        assert($handler instanceof MockHandler);
        $handler->append(new Response(403, [], json_encode([
            'ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user',
        ])));
    }

    /** Any refusal, with the description Telegram sends for it. */
    private function queueRefusal(Nutgram $fake, int $code, string $description): void
    {
        $handler = (new ReflectionProperty($fake::class, 'mockHandler'))->getValue($fake);
        assert($handler instanceof MockHandler);
        $handler->append(new Response($code, [], json_encode([
            'ok' => false, 'error_code' => $code, 'description' => $description,
        ])));
    }

    private function queueSent(Nutgram $fake): void
    {
        $handler = (new ReflectionProperty($fake::class, 'mockHandler'))->getValue($fake);
        assert($handler instanceof MockHandler);
        $handler->append(new Response(200, [], json_encode([
            'ok' => true, 'result' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => 1, 'type' => 'private']],
        ])));
    }

    public function test_a_blocked_recipient_is_counted_and_remembered_rather_than_dropped(): void
    {
        $tenant = $this->shop();
        $reachable = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'A']);
        $blocked = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5002, 'first_name' => 'B']);

        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        $this->queueSent($fake);
        $this->queueBlocked($fake);

        (new BroadcastMessageJob($tenant->id, [5001, 5002], 'سلام', null, 'batch-1'))->handle();

        $this->assertSame(1, (int) Cache::get('bcast:batch-1:sent'));
        $this->assertSame(1, (int) Cache::get('bcast:batch-1:blocked'), 'a skipped recipient has to land somewhere');
        $this->assertSame(0, (int) Cache::get('bcast:batch-1:failed', 0), 'blocked is not a retryable failure');

        $this->assertTrue(BroadcastReach::isBlocked($blocked->fresh()));
        $this->assertFalse(BroadcastReach::isBlocked($reachable->fresh()));
    }

    /**
     * A Premium user may take voice and video messages from nobody. Telegram answers a voice
     * broadcast to them with VOICE_MESSAGES_FORBIDDEN — and in production each one was an
     * ERROR with a stack trace. It is not an error, and above all it is not a block: a text reaches
     * the same person, so they must stay in every later audience.
     */
    public function test_a_recipient_who_refuses_voice_messages_is_not_delivered_not_blocked_and_not_an_error(): void
    {
        $tenant = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'A']);
        $refuses = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5002, 'first_name' => 'B']);

        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        $this->queueSent($fake);
        $this->queueRefusal($fake, 400, 'Bad Request: VOICE_MESSAGES_FORBIDDEN');
        Exceptions::fake();

        (new BroadcastMessageJob($tenant->id, [5001, 5002], 'سلام', null, 'batch-voice'))->handle();

        $this->assertSame(1, (int) Cache::get('bcast:batch-voice:sent'));
        $this->assertSame(1, (int) Cache::get('bcast:batch-voice:failed'), 'it did not arrive, and the seller is told so');
        $this->assertSame(0, (int) Cache::get('bcast:batch-voice:blocked', 0));
        $this->assertFalse(BroadcastReach::isBlocked($refuses->fresh()), 'the next text broadcast still reaches them');
        Exceptions::assertNothingReported();
    }

    /** In the shop's list, never pressed Start (or deleted the chat): unreachable until they do. */
    public function test_someone_who_never_started_the_bot_is_filed_as_unreachable_without_an_error(): void
    {
        $tenant = $this->shop();
        $never = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5002, 'first_name' => 'B']);

        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        $this->queueRefusal($fake, 403, "Forbidden: bot can't initiate conversation with a user");
        Exceptions::fake();

        (new BroadcastMessageJob($tenant->id, [5002], 'سلام', null, 'batch-never'))->handle();

        $this->assertSame(1, (int) Cache::get('bcast:batch-never:blocked'));
        $this->assertSame(0, (int) Cache::get('bcast:batch-never:failed', 0));
        $this->assertTrue(BroadcastReach::isBlocked($never->fresh()));
        Exceptions::assertNothingReported();
    }

    public function test_only_the_recipients_own_refusal_is_quiet(): void
    {
        $voice = new TelegramException('Bad Request: VOICE_MESSAGES_FORBIDDEN', 400);
        $other = new TelegramException('Bad Request: wrong file identifier', 400);

        $this->assertTrue(TelegramSender::declinedByRecipient($voice));
        $this->assertFalse(TelegramSender::declinedByRecipient($other), 'a broken broadcast is still reported');
        $this->assertFalse(TelegramSender::declinedByRecipient(new \RuntimeException('VOICE_MESSAGES_FORBIDDEN')));
        $this->assertFalse(TelegramSender::recipientGone($voice), 'and it is never «gone»');
    }

    /**
     * The mark is a filter: a blocked customer is not in the audience, and the confirm screen says
     * how many were left out, so the seller sees «۲ نفر — ۱ نفر ربات را بلاک کرده‌اند» before the
     * send rather than a short «ارسال موفق» after it.
     */
    public function test_a_blocked_customer_is_left_out_of_the_audience_and_counted(): void
    {
        $tenant = $this->shop();
        $blocked = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5002, 'first_name' => 'B']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5003, 'first_name' => 'C']);
        BroadcastReach::unreachable($tenant->id, [5002]);

        $audience = Segment::reachable($tenant, 'all')->pluck('telegram_id')->map(fn ($i) => (int) $i)->all();
        $this->assertNotContains(5002, $audience);
        $this->assertContains(5003, $audience);
        $this->assertSame(2, Segment::reachable($tenant, 'all')->count(), 'the admin and the reachable customer');
        $this->assertSame(3, Segment::users($tenant, 'all')->count(), 'still a member of the segment: only messages skip them');
        $this->assertSame(1, BroadcastReach::blockedIn($tenant, 'all'));
        $this->assertSame([5002], Segment::blocked($tenant, 'all')->pluck('telegram_id')->map(fn ($i) => (int) $i)->all());
        $this->assertStringContainsString('بلاک کرده‌اند', BroadcastReach::note($tenant, 'all'));
        $this->assertTrue(BroadcastReach::isBlocked($blocked->fresh()));
        $this->assertNotNull($blocked->fresh()->blocked_bot_at, 'a column, not a JSON flag: every sweep filters on it');
    }

    /** Blocked is per SEGMENT: the count beside «active» does not include a blocked customer with no service. */
    public function test_the_blocked_count_is_the_segments_own(): void
    {
        $tenant = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5002, 'first_name' => 'B']);
        BroadcastReach::unreachable($tenant->id, [5002]);

        $this->assertSame(1, BroadcastReach::blockedIn($tenant, 'noactive'));
        $this->assertSame(0, BroadcastReach::blockedIn($tenant, 'active'));
        $this->assertSame('', BroadcastReach::note($tenant, 'active'));
    }

    /** Nothing to explain, nothing appended — a healthy audience keeps its plain headcount. */
    public function test_an_audience_with_nobody_blocked_says_nothing_about_it(): void
    {
        $tenant = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'A']);

        $this->assertSame('', BroadcastReach::note($tenant, 'all'));
    }

    /**
     * An update from the customer is the only evidence that ever arrives to say they came back.
     */
    public function test_the_mark_clears_the_moment_they_talk_to_the_bot_again(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5002, 'first_name' => 'B']);
        BroadcastReach::unreachable($tenant->id, [5002]);
        $this->assertTrue(BroadcastReach::isBlocked($customer->fresh()));

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => 1,
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => 5002, 'type' => 'private'],
                'from' => ['id' => 5002, 'is_bot' => false, 'first_name' => 'B'],
                'text' => '/start',
            ],
        ], Update::class));

        $this->assertFalse(BroadcastReach::isBlocked($customer->fresh()));
    }

    /**
     * A mass forward reaches people, and the report has to say so.
     *
     * `copyMessage` is the only delivery in the product that Telegram does not answer with a
     * Message — it answers with a bare MessageId. BroadcastDelivery::to() was declared `?Message`,
     * so every recipient of a mass forward was delivered to and then killed by a TypeError on the
     * way out of the method, which TelegramSender can only read as `failed`. A 5 188-recipient
     * forward reported «ارسال موفق: ۰ · ناموفق: ۲۳۶۲» to the seller — who had in fact reached all
     * 2 362 of them, and then re-sent the whole broadcast believing it had not gone out.
     */
    public function test_a_mass_forward_counts_a_copied_message_as_sent(): void
    {
        $tenant = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'A']);

        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        $this->queueCopied($fake);

        (new BroadcastMessageJob(
            tenantId: $tenant->id,
            telegramIds: [5001],
            message: '',
            batchId: 'batch-fwd',
            copyFromChatId: self::ADMIN,
            copyMessageId: 42,
        ))->handle();

        $this->assertSame(1, (int) Cache::get('bcast:batch-fwd:sent'), 'the copy arrived; it is not a failure');
        $this->assertSame(0, (int) Cache::get('bcast:batch-fwd:failed', 0));
        $this->assertSame(0, (int) Cache::get('bcast:batch-fwd:blocked', 0));
    }

    /** What Telegram answers `copyMessage` with: a MessageId, not a Message. */
    private function queueCopied(Nutgram $fake): void
    {
        $handler = (new ReflectionProperty($fake::class, 'mockHandler'))->getValue($fake);
        assert($handler instanceof MockHandler);
        $handler->append(new Response(200, [], json_encode(['ok' => true, 'result' => ['message_id' => 7]])));
    }

    /** Marking is idempotent: the second broadcast must not rewrite every blocked customer's row. */
    public function test_a_customer_already_marked_is_not_written_again(): void
    {
        $tenant = $this->shop();
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5002, 'first_name' => 'B']);

        BroadcastReach::unreachable($tenant->id, [5002]);
        $first = $customer->fresh()->blocked_bot_at;
        $touched = $customer->fresh()->updated_at;

        $this->travel(5)->minutes();
        BroadcastReach::unreachable($tenant->id, [5002]);

        $this->assertEquals($first, $customer->fresh()->blocked_bot_at, 'the first observation is kept');
        $this->assertEquals($touched, $customer->fresh()->updated_at);
        $this->assertArrayNotHasKey('bot_blocked', $customer->fresh()->meta ?? [], 'the fact lives in one place');
    }
}
