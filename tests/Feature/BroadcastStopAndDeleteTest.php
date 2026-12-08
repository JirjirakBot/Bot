<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\BroadcastDeleteJob;
use App\Jobs\BroadcastMessageJob;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\BroadcastControl;
use App\Support\BroadcastDelivery;
use App\Support\BroadcastVariables;
use App\Support\TelegramSender;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «میشه پیام همگانی رو وسط ارسال کنسل کرد؟ یا پاک کرد برا مشتری ها؟» — both, now.
 *
 * Stopping: the chain hands on to nobody after the flag, a chunk mid-way stops within a few sends,
 * a broadcast still waiting its turn never starts, and the summary says it was stopped. Deleting:
 * every delivered message is deleted from the chat it reached, once, within Telegram's 48 hours, by
 * the admin who can see marketing — and a ref from another shop names nothing.
 */
class BroadcastStopAndDeleteTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Nutgram $fake;

    protected function setUp(): void
    {
        parent::setUp();
        TelegramSender::flushBots();
        config(['services.telegram.broadcast_rate' => 100_000]);
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
        $handler = (new ReflectionProperty($this->fake::class, 'mockHandler'))->getValue($this->fake);
        assert($handler instanceof MockHandler);
        for ($i = 0; $i < 900; $i++) {
            $handler->append(new Response(200, [], json_encode([
                'ok' => true, 'result' => ['message_id' => 5000 + $i, 'date' => 1000, 'chat' => ['id' => 1, 'type' => 'private']],
            ])));
        }
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    // ── stopping ────────────────────────────────────────────────────────

    public function test_the_start_message_carries_the_stop_and_the_job_carries_its_ref(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customers($tenant, 3);
        $admin = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $admin->update(['meta' => ['pending_broadcast' => ['message' => 'سلام', 'seg' => 'all', 'count' => 3]]]);

        $screen = $this->tap($tenant, 'bcsend');

        $job = Queue::pushed(BroadcastMessageJob::class)->sole();
        $this->assertNotNull($job->ref);
        $this->assertStringContainsString("bcstop:{$job->ref}", $screen);
    }

    public function test_stopping_between_chunks_ends_the_chain_and_the_summary_says_so(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customers($tenant, 250);
        $ref = BroadcastControl::mint($tenant->id);

        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->withRef($ref)->handle();
        Queue::pushed(BroadcastMessageJob::class)->first(fn ($j) => $j->seq === 1)->handle();   // 100 sent

        $this->tap($tenant, "bcstop:{$ref}");
        Queue::pushed(BroadcastMessageJob::class)->first(fn ($j) => $j->seq === 2)->handle();

        $this->assertCount(100, $this->sendsByChat(), 'not one more after the stop');
        $this->assertNull(Queue::pushed(BroadcastMessageJob::class)->first(fn ($j) => $j->seq === 3), 'and no next page');
        $summary = $this->summary();
        $this->assertStringContainsString('متوقف شد', $summary);
        $this->assertStringContainsString('پیش از توقف ارسال شد: 100', $summary);
        $this->assertStringContainsString("bcdel:{$ref}", $this->rawTo(self::ADMIN), 'what arrived can still be taken back');
    }

    public function test_a_chunk_stops_mid_way_within_a_few_sends(): void
    {
        $tenant = $this->shop();
        $ids = range(30_000, 30_049);
        $ref = BroadcastControl::mint($tenant->id);
        BroadcastControl::stop($tenant->id, $ref);

        (new BroadcastMessageJob($tenant->id, $ids, 'سلام', self::ADMIN))->withRef($ref)->handle();

        $this->assertLessThanOrEqual(BroadcastControl::STOP_CHECK_EVERY, count($this->sendsByChat()));
    }

    public function test_a_broadcast_stopped_while_waiting_its_turn_never_starts(): void
    {
        $tenant = $this->shop();
        $this->customers($tenant, 5);
        $ref = BroadcastControl::mint($tenant->id);
        BroadcastControl::stop($tenant->id, $ref);

        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->withRef($ref)->handle();

        $this->assertSame([], $this->sendsByChat());
        $this->assertStringContainsString('پیش از شروع متوقف شد', implode("\n", $this->textsTo(self::ADMIN)));
        // …and the shop's turn is free for the next one.
        (new BroadcastMessageJob($tenant->id, [], 'دوم', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();
        $this->assertCount(5, $this->sendsByChat());
    }

    public function test_a_broadcast_without_a_ref_is_unaffected_and_offers_no_delete(): void
    {
        $tenant = $this->shop();
        $this->customers($tenant, 3);

        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();

        $this->assertCount(3, $this->sendsByChat());
        $this->assertStringNotContainsString('bcdel:', $this->rawTo(self::ADMIN));
    }

    /** The old «⛔️» under «آغاز شد», tapped after the summary went: it must not claim a stop. */
    public function test_a_stop_after_the_broadcast_finished_is_refused(): void
    {
        $tenant = $this->shop();
        $this->customers($tenant, 2);
        $ref = BroadcastControl::mint($tenant->id);
        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->withRef($ref)->handle();

        $this->assertStringContainsString('قبلاً تمام شده', $this->tap($tenant, "bcstop:{$ref}"));
        $this->assertFalse(BroadcastControl::stopped($tenant->id, $ref));
    }

    /** A stop that lands after the last page had gone stopped nobody — the summary says «به پایان رسید». */
    public function test_a_stop_after_the_last_send_does_not_claim_anybody_missed_it(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customers($tenant, 30);
        $ref = BroadcastControl::mint($tenant->id);

        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->withRef($ref)->handle();
        $link = Queue::pushed(BroadcastMessageJob::class)->first(fn ($j) => $j->seq === 1);
        // Everyone in the only page reached, then the stop — as if tapped between the last send and
        // the hand-on.
        $this->customersSentTo($link);
        BroadcastControl::stop($tenant->id, $ref);
        $link->handle();

        $summary = $this->summary();
        $this->assertStringContainsString('به پایان رسید', $summary);
        $this->assertStringNotContainsString('دریافت نکردند', $summary);
    }

    /** Stopped while another broadcast held the shop's turn: no «⏳ در صف» first, and the turn passes on. */
    public function test_a_queued_broadcast_stopped_before_its_turn_says_so_once_and_the_next_one_runs(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customers($tenant, 5);

        (new BroadcastMessageJob($tenant->id, [], 'اول', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();
        $ref = BroadcastControl::mint($tenant->id);
        BroadcastControl::stop($tenant->id, $ref);
        (new BroadcastMessageJob($tenant->id, [], 'دوم', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->withRef($ref)->handle();
        $third = (new BroadcastMessageJob($tenant->id, [], 'سوم', self::ADMIN, null, 0, null, null, false, null, false, 'all'));
        $third->handle();   // queued behind the first

        $texts = implode("\n", $this->textsTo(self::ADMIN));
        $this->assertStringContainsString('پیش از شروع متوقف شد', $texts);
        $this->assertSame(1, substr_count($texts, 'در صف'), 'only the third waited in line');

        // The first finishes, and hands on to the third — the stopped one is not in the line.
        Queue::pushed(BroadcastMessageJob::class)->first(fn ($j) => $j->seq === 1)->handle();
        $handed = Queue::pushed(BroadcastMessageJob::class)->first(fn ($j) => $j->batchId === null && $j->message === 'سوم');
        $this->assertNotNull($handed, 'the turn went on to the broadcast behind');
    }

    // ── deleting ────────────────────────────────────────────────────────

    public function test_delete_asks_first_then_deletes_each_delivered_message_once(): void
    {
        $tenant = $this->shop();
        $this->customers($tenant, 3);
        $ref = BroadcastControl::mint($tenant->id);
        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->withRef($ref)->handle();

        $ask = $this->tap($tenant, "bcdel:{$ref}");
        $this->assertStringContainsString("bcdelok:{$ref}", $ask, 'a confirm before an irreversible step');
        $this->assertSame([], $this->deletes(), 'nothing deleted on the first tap');

        // Telegram answers deleteMessage with a bare `true`, not a message.
        $this->answer([true, true, true], message: 1);
        $this->tap($tenant, "bcdelok:{$ref}");   // the sync queue runs the delete job inline

        $deletes = $this->deletes();
        $this->assertCount(3, $deletes);
        $this->assertSame([10_000, 10_001, 10_002], array_map(fn ($d) => (int) $d['chat_id'], $deletes));
        $this->assertStringContainsString('حذف‌شده از چت: 3', implode("\n", $this->textsTo(self::ADMIN)));

        $again = $this->tap($tenant, "bcdelok:{$ref}");
        $this->assertCount(3, $this->deletes(), 'a second tap deletes nothing more');
        $this->assertStringContainsString('دیگر قابل حذف نیست', $again);
    }

    public function test_after_forty_eight_hours_delete_is_refused(): void
    {
        $tenant = $this->shop();
        $this->customers($tenant, 2);
        $ref = BroadcastControl::mint($tenant->id);
        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->withRef($ref)->handle();

        $this->travel(BroadcastControl::DELETE_WINDOW_HOURS + 1)->hours();

        $this->assertStringContainsString('دیگر قابل حذف نیست', $this->tap($tenant, "bcdelok:{$ref}"));
        $this->assertSame([], $this->deletes());
    }

    public function test_another_shop_and_a_customer_cannot_reach_it(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $other = $this->shop();
        $this->customers($tenant, 2);
        $ref = BroadcastControl::mint($tenant->id);
        BroadcastControl::record($tenant->id, $ref, 1, [10_000 => 1]);

        $this->tap($other, "bcdelok:{$ref}");
        $this->tap($other, "bcstop:{$ref}");
        $this->tap($tenant, "bcdelok:{$ref}", from: 10_000);
        $this->tap($tenant, "bcstop:{$ref}", from: 10_000);

        Queue::assertNotPushed(BroadcastDeleteJob::class);
        $this->assertFalse(BroadcastControl::stopped($tenant->id, $ref));
    }

    /** A delete run that cannot finish lets go of the button, and says so. */
    public function test_a_delete_run_that_cannot_work_releases_the_claim(): void
    {
        $tenant = $this->shop();
        $ref = BroadcastControl::mint($tenant->id);
        BroadcastControl::record($tenant->id, $ref, 1, [10_000 => 1]);

        $this->assertTrue(BroadcastControl::claimDelete($tenant->id, $ref));
        $tenant->update(['status' => 'suspended']);
        (new BroadcastDeleteJob($tenant->id, $ref, self::ADMIN))->handle();
        $this->assertTrue(BroadcastControl::claimDelete($tenant->id, $ref), 'a suspended shop let it go');

        $tenant->update(['status' => 'active']);
        (new BroadcastDeleteJob($tenant->id, $ref, self::ADMIN))->failed(new \RuntimeException('worker killed'));
        $this->assertTrue(BroadcastControl::claimDelete($tenant->id, $ref), 'a dead run let it go');
        $this->assertStringContainsString('کامل نشد', implode("\n", $this->textsTo(self::ADMIN)));
    }

    /** «message to delete not found» is an answer: counted, never reported, and the rest go on. */
    public function test_a_message_the_customer_already_deleted_is_counted_not_logged(): void
    {
        $tenant = $this->shop();
        $ref = BroadcastControl::mint($tenant->id);
        BroadcastControl::record($tenant->id, $ref, 1, [10_000 => 1, 10_001 => 2]);
        $this->answer([], 0);
        $handler = (new ReflectionProperty($this->fake::class, 'mockHandler'))->getValue($this->fake);
        $handler->append(new Response(400, [], json_encode(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message to delete not found'])));
        $handler->append(new Response(200, [], json_encode(['ok' => true, 'result' => true])));
        $handler->append(new Response(200, [], json_encode(['ok' => true, 'result' => ['message_id' => 1, 'date' => 1, 'chat' => ['id' => 1, 'type' => 'private']]])));
        $reported = 0;
        $this->app->make(ExceptionHandler::class)->reportable(function () use (&$reported) {
            $reported++;
        });

        (new BroadcastDeleteJob($tenant->id, $ref, self::ADMIN))->handle();

        $this->assertSame(0, $reported);
        $report = implode("\n", $this->textsTo(self::ADMIN));
        $this->assertStringContainsString('حذف‌شده از چت: 1', $report);
        $this->assertStringContainsString('حذف نشد: 1', $report);
    }

    /** A retried chunk adds to what its first run recorded. */
    public function test_a_retried_chunk_merges_its_deliveries(): void
    {
        $tenant = $this->shop();
        $ref = BroadcastControl::mint($tenant->id);
        BroadcastControl::record($tenant->id, $ref, 3, [1 => 11]);
        BroadcastControl::record($tenant->id, $ref, 3, [2 => 22]);

        $this->assertSame([3 => [1 => 11, 2 => 22]], iterator_to_array(BroadcastControl::deliveries($tenant->id, $ref)));
    }

    // ── harness ─────────────────────────────────────────────────────────

    /** Mark every recipient of a link as already reached, as its own send loop would have. */
    private function customersSentTo(BroadcastMessageJob $link): void
    {
        foreach ($link->telegramIds as $id) {
            Cache::put("bcast:{$link->batchId}:got:{$id}", 'sent', now()->addHour());
        }
    }

    /**
     * A fresh fake whose next answers are exactly these — `$results` first, then `$message` ordinary
     * messages. The setUp fake's queue is all message answers, which a deleteMessage cannot read.
     */
    private function answer(array $results, int $message = 0): void
    {
        $history = $this->fake->getRequestHistory();
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
        TelegramSender::flushBots();
        $this->earlier = [...$this->earlier, ...$history];
        $handler = (new ReflectionProperty($this->fake::class, 'mockHandler'))->getValue($this->fake);
        foreach ($results as $result) {
            $handler->append(new Response(200, [], json_encode(['ok' => true, 'result' => $result])));
        }
        for ($i = 0; $i < $message; $i++) {
            $handler->append(new Response(200, [], json_encode([
                'ok' => true, 'result' => ['message_id' => 9000 + $i, 'date' => 1000, 'chat' => ['id' => 1, 'type' => 'private']],
            ])));
        }
    }

    /** Requests the fakes replaced by answer() had already recorded. */
    private array $earlier = [];

    // ── variables ───────────────────────────────────────────────────────

    /** «{name} عزیز، موجودی شما {wallet} تومان است» — each customer reads their own. */
    public function test_a_broadcast_fills_each_recipients_own_variables(): void
    {
        $tenant = $this->shop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 41_001, 'first_name' => 'سارا'])->forceFill(['wallet_balance' => 120000])->save();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 41_002, 'first_name' => '<b>Ali', 'username' => 'ali']);

        (new BroadcastMessageJob($tenant->id, [41_001, 41_002, 41_003], '{name} عزیز، موجودی شما {wallet} تومان است · {username} · {shop}', self::ADMIN, null, 0, null, null, false, null, false, null, null, 'HTML'))->handle();

        $this->assertSame(['سارا عزیز، موجودی شما 120,000 تومان است · سارا · Shop'], $this->textsTo(41_001));
        $this->assertSame(['&lt;b&gt;Ali عزیز، موجودی شما 0 تومان است · @ali · Shop'], $this->textsTo(41_002), 'escaped in an HTML message');
        $this->assertSame(['دوست عزیز عزیز، موجودی شما 0 تومان است · دوست عزیز · Shop'], $this->textsTo(41_003), 'a recipient with no row still reads a sentence');
    }

    /** A plain-text broadcast is not escaped; a message without tokens is untouched. */
    public function test_variables_only_where_written_and_unescaped_in_plain_text(): void
    {
        $tenant = $this->shop();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 41_010, 'first_name' => 'A&B']);

        $this->assertSame('سلام A&B', BroadcastVariables::fill('سلام {name}', $user, $tenant, false));
        $this->assertSame('سلام A&amp;B', BroadcastVariables::fill('سلام {name}', $user, $tenant, true));
        $this->assertSame('بدون متغیر {x}', BroadcastVariables::fill('بدون متغیر {x}', $user, $tenant, true));
    }

    /** A forwarded message is Telegram's to deliver as it is: its «{name}» stays literal. */
    public function test_a_forwarded_broadcast_is_never_rewritten(): void
    {
        $delivery = new BroadcastDelivery(message: '{name}', copyFromChatId: 1, copyMessageId: 2);
        $this->assertFalse($delivery->personalised());
        $this->assertTrue((new BroadcastDelivery(message: 'سلام {name}'))->personalised());
    }

    private function shop(): Tenant
    {
        return Tenant::create([
            'slug' => 'bs'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:TEST', 'bot_username' => 'bsbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
    }

    private function customers(Tenant $tenant, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 10_000 + $i]);
        }
    }

    /** @return array<int,int> chat id => broadcast sends it received (the admin excluded) */
    private function sendsByChat(): array
    {
        $out = [];
        foreach ($this->requests('sendMessage') as $body) {
            $chat = (int) ($body['chat_id'] ?? 0);
            if ($chat !== self::ADMIN) {
                $out[$chat] = ($out[$chat] ?? 0) + 1;
            }
        }

        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function deletes(): array
    {
        return $this->requests('deleteMessage');
    }

    /** @return list<array<string,mixed>> */
    private function requests(string $method): array
    {
        $out = [];
        foreach ([...$this->earlier, ...$this->fake->getRequestHistory()] as $r) {
            if (isset($r['request']) && basename((string) $r['request']->getUri()->getPath()) === $method) {
                $out[] = TelegramRequests::decode($r['request']) ?: [];
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function textsTo(int $chat): array
    {
        return array_values(array_map(
            fn ($b) => (string) ($b['text'] ?? ''),
            array_filter($this->requests('sendMessage'), fn ($b) => (int) ($b['chat_id'] ?? 0) === $chat),
        ));
    }

    private function rawTo(int $chat): string
    {
        return json_encode(array_values(array_filter($this->requests('sendMessage'), fn ($b) => (int) ($b['chat_id'] ?? 0) === $chat)), JSON_UNESCAPED_UNICODE);
    }

    private function summary(): string
    {
        foreach ($this->textsTo(self::ADMIN) as $text) {
            if (str_contains($text, 'به پایان رسید') || str_contains($text, 'متوقف شد')) {
                return $text;
            }
        }
        $this->fail('no completion summary was sent');
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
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
