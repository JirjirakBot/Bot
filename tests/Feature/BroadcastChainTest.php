<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\BroadcastMessageJob;
use App\Models\BotUser;
use App\Models\Raffle;
use App\Models\RaffleEntry;
use App\Models\RaffleWinner;
use App\Models\Tenant;
use App\Support\Segment;
use App\Support\TelegramSender;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A broadcast as a chain of chunks — each sends its hundred, then dispatches the next.
 *
 * What must hold, and what these pin down: every recipient reached exactly once across the whole
 * chain; exactly one link of it in the queue at a time; a chunk retried after dying re-sends to
 * nobody and counts once; a dead link still hands on; the summary's numbers add up; no COUNT query
 * on the fan-out; and, on the admin side, a sub-bot is not offered the «نمایندگان» audience it does
 * not have.
 */
class BroadcastChainTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Nutgram $fake;

    protected function setUp(): void
    {
        parent::setUp();
        TelegramSender::flushBots();
        // The rate gate sleeps to hold 28/s; a test sending hundreds must not take ten seconds.
        config(['services.telegram.broadcast_rate' => 100_000]);
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
        $this->answerEverything(600);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    // ── reach ───────────────────────────────────────────────────────────────────────────────

    public function test_every_recipient_is_reached_exactly_once_across_the_chain(): void
    {
        $tenant = $this->shop();
        $this->customers($tenant, 250);

        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();

        $sends = $this->sendsByChat();
        foreach (range(10_000, 10_249) as $id) {
            $this->assertSame(1, $sends[$id] ?? 0, "chat {$id} got exactly one copy");
        }

        $summary = $this->summary();
        $this->assertStringContainsString('ارسال موفق: 250', $summary);
        $this->assertStringContainsString('کل گیرندگان: 250', $summary);
        $this->assertSame(1, substr_count(implode("\n", $this->textsTo(self::ADMIN)), 'به پایان رسید'), 'one summary, once');
    }

    public function test_a_hand_picked_list_is_deduplicated_and_chained_too(): void
    {
        $tenant = $this->shop();
        $ids = range(20_000, 20_229);
        (new BroadcastMessageJob($tenant->id, [...$ids, 20_000, 20_001], 'سلام', self::ADMIN))->handle();

        $sends = $this->sendsByChat();
        foreach ($ids as $id) {
            $this->assertSame(1, $sends[$id] ?? 0);
        }
        $this->assertStringContainsString('کل گیرندگان: 230', $this->summary());
    }

    public function test_only_one_link_of_the_chain_is_ever_queued(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customers($tenant, 250);

        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();

        $seen = [];
        for ($seq = 1; $seq <= 3; $seq++) {
            $links = Queue::pushed(BroadcastMessageJob::class)->filter(fn ($j) => $j->seq === $seq)->values();
            $this->assertCount(1, $links, "link {$seq} was queued once — and only after link ".($seq - 1).' ran');
            $this->assertCount($seq, Queue::pushed(BroadcastMessageJob::class), 'never more than the next one');
            $link = $links[0];
            $seen = [...$seen, ...$link->telegramIds];
            $link->handle();
        }

        $this->assertCount(3, Queue::pushed(BroadcastMessageJob::class), 'the third page was the last');
        $this->assertSame(range(10_000, 10_249), $seen);
        $this->assertStringContainsString('ارسال موفق: 250', $this->summary());
    }

    public function test_the_fan_out_counts_nobody_up_front(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customers($tenant, 30);

        DB::enableQueryLog();
        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();
        $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");

        $this->assertStringNotContainsString('count(*)', strtolower($queries), 'the chain counts what it sends');
    }

    // ── crash-resume ────────────────────────────────────────────────────────────────────────

    public function test_a_chunk_retried_after_dying_resends_to_nobody_and_counts_once(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customers($tenant, 150);
        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();
        $first = Queue::pushed(BroadcastMessageJob::class)->first();
        $batch = $first->batchId;

        // The first run reached ten people, then its worker died before tallying.
        foreach (array_slice($first->telegramIds, 0, 10) as $id) {
            Cache::put("bcast:{$batch}:got:{$id}", 'sent', now()->addHour());
        }

        $first->handle();

        $sends = $this->sendsByChat();
        foreach (array_slice($first->telegramIds, 0, 10) as $id) {
            $this->assertArrayNotHasKey($id, $sends, 'already reached — not again');
        }
        $this->assertCount(90, $sends);
        $this->assertSame(100, (int) Cache::get("bcast:{$batch}:sent"), 'the ten count as sent, once');
        $this->assertSame(2, (int) Cache::get("bcast:{$batch}:dispatched"));

        // Died again after tallying, before the queue acknowledged it: a pure replay.
        $first->handle();

        $this->assertCount(90, $this->sendsByChat(), 'a replay sends nothing');
        $this->assertSame(100, (int) Cache::get("bcast:{$batch}:sent"), 'and counts nothing');
        $this->assertSame(1, (int) Cache::get("bcast:{$batch}:done"));
        $this->assertSame(2, (int) Cache::get("bcast:{$batch}:dispatched"), 'the successor is counted once');

        // The replay re-dispatched link 2; the earlier copy is now stale and stands down.
        $links = Queue::pushed(BroadcastMessageJob::class)->filter(fn ($j) => $j->seq === 2)->values();
        $this->assertCount(2, $links);
        $links[0]->handle();
        $this->assertCount(90, $this->sendsByChat(), 'the stale copy sent nothing');
        $links[1]->handle();

        $this->assertCount(140, $this->sendsByChat(), 'the live copy sent the last fifty');
        $summary = $this->summary();
        $this->assertStringContainsString('ارسال موفق: 150', $summary);
        $this->assertStringContainsString('کل گیرندگان: 150', $summary);
    }

    public function test_a_dead_link_still_hands_on_and_the_summary_still_arrives(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customers($tenant, 150);
        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();
        $first = Queue::pushed(BroadcastMessageJob::class)->first();

        $first->failed(new \RuntimeException('three real errors'));

        $second = Queue::pushed(BroadcastMessageJob::class)->filter(fn ($j) => $j->seq === 2)->first();
        $this->assertNotNull($second, 'the chain did not stop at the dead link');
        $second->handle();

        $summary = $this->summary();
        $this->assertStringContainsString('ارسال موفق: 50', $summary);
        $this->assertStringContainsString('ناموفق (خطای موقت): 100', $summary);
        $this->assertStringContainsString('کل گیرندگان: 150', $summary);
    }

    public function test_a_second_broadcast_from_the_same_shop_waits_its_turn(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customers($tenant, 5);
        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();
        $link = Queue::pushed(BroadcastMessageJob::class)->first();

        // Another of this shop's broadcasts holds the tenant's turn.
        $held = Cache::lock('bcast-send:'.$tenant->id, 60);
        $this->assertTrue($held->get());

        $link->handle();
        $this->assertSame([], $this->sendsByChat(), 'it sent nothing while the shop was busy');
        $this->assertSame(0, (int) Cache::get("bcast:{$link->batchId}:done"));

        $held->release();
        $link->handle();
        $this->assertCount(5, $this->sendsByChat(), 'and everything once its turn came');
    }

    public function test_a_page_that_cannot_be_read_retries_the_chunk_instead_of_cutting_the_broadcast_short(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customers($tenant, 150);
        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();
        $first = Queue::pushed(BroadcastMessageJob::class)->first();

        // The database drops the next page read — once.
        $blip = true;
        DB::listen(function ($query) use (&$blip) {
            if ($blip && str_contains($query->sql, '"bot_users"."id", "bot_users"."telegram_id"')) {
                $blip = false;
                throw new \RuntimeException('server has gone away');
            }
        });

        try {
            $first->handle();
            $this->fail('the unreadable page must surface so the queue retries the chunk');
        } catch (\RuntimeException $e) {
            $this->assertSame('server has gone away', $e->getMessage());
        }
        $this->assertCount(100, $this->sendsByChat(), 'the first hundred went before the blip');
        $this->assertNull(Cache::get("bcast:{$first->batchId}:sealed"), 'the batch is not sealed on a blip');
        $this->assertSame([], $this->textsTo(self::ADMIN), 'and no early summary');

        // The queue's retry: nothing re-sent, the page read again, the chain goes on.
        $first->handle();
        $second = Queue::pushed(BroadcastMessageJob::class)->filter(fn ($j) => $j->seq === 2)->first();
        $this->assertNotNull($second);
        $second->handle();

        $this->assertCount(150, $this->sendsByChat());
        $this->assertStringContainsString('ارسال موفق: 150', $this->summary());
    }

    public function test_a_root_retried_after_it_started_the_chain_does_not_start_a_second_one(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customers($tenant, 5);

        $root = new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all');
        // Laravel ignores `tries` for a job whose payload carries a retryUntil — the root's «one
        // attempt» only holds if it has no deadline.
        $this->assertNull($root->retryUntil(), "a deadline would make Laravel ignore the root's tries");
        $this->assertSame(1, $root->tries);

        // As a worker runs it: the same queue job (same uuid) on every delivery.
        $root->setJob(new SyncJob(app(), json_encode(['uuid' => 'root-uuid-1', 'job' => 'x', 'data' => []]), 'redis', 'bulk'));
        $root->handle();
        // The worker died before acknowledging it; the queue hands the same job out again — and
        // even if it reached handle() it would stand down.
        $root->handle();
        $this->assertCount(1, Queue::pushed(BroadcastMessageJob::class), 'one chain, not two');

        // What the worker actually does with the re-delivery: MaxAttemptsExceeded → failed(). The
        // chain is running, so the admin is not told to start it again.
        $root->failed(new \RuntimeException('has been attempted too many times'));
        $this->assertSame([], $this->textsTo(self::ADMIN), 'no «آغاز نشد» for a broadcast that did start');

        // A root that failed BEFORE starting anything still says so.
        $never = new BroadcastMessageJob($tenant->id, [], 'دوباره', self::ADMIN, null, 0, null, null, false, null, false, 'all');
        $never->setJob(new SyncJob(app(), json_encode(['uuid' => 'root-uuid-2', 'job' => 'x', 'data' => []]), 'redis', 'bulk'));
        $never->failed(new \RuntimeException('db down'));
        $this->assertStringContainsString('آغاز نشد', implode("\n", $this->textsTo(self::ADMIN)));

        // A different broadcast (another uuid) is its own — queued behind the running chain, not merged.
        $never->handle();
        $this->assertCount(1, Queue::pushed(BroadcastMessageJob::class));
        $this->assertStringContainsString('در صف، پس از پیام قبلی ارسال می‌شود', implode("\n", $this->textsTo(self::ADMIN)));

        $link = Queue::pushed(BroadcastMessageJob::class)->first();
        $this->assertNotNull($link->retryUntil(), 'chunks keep their deadline — they are deferred, not retried');
        $this->assertSame(0, $link->tries);
    }

    public function test_a_second_broadcast_from_the_same_shop_waits_in_line_and_runs_after_the_first(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customers($tenant, 150);

        (new BroadcastMessageJob($tenant->id, [], 'اول', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();
        (new BroadcastMessageJob($tenant->id, [], 'دوم', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();

        $this->assertCount(1, Queue::pushed(BroadcastMessageJob::class), 'the second did not start a chain of its own');
        $this->assertStringContainsString('در صف، پس از پیام قبلی ارسال می‌شود', implode("\n", $this->textsTo(self::ADMIN)));

        $this->drain();

        $byText = $this->sendsByText();
        foreach (['اول', 'دوم'] as $text) {
            $this->assertCount(150, $byText[$text] ?? [], "«{$text}» reached everyone");
            $this->assertSame([1], array_values(array_unique($byText[$text])), 'once each');
        }
        $summaries = array_values(array_filter($this->textsTo(self::ADMIN), fn ($t) => str_contains($t, 'به پایان رسید')));
        $this->assertCount(2, $summaries);
        foreach ($summaries as $summary) {
            $this->assertStringContainsString('ارسال موفق: 150', $summary);
            $this->assertStringNotContainsString('ناموفق', $summary, 'nothing waited itself into «failed»');
        }
        // The first finished before the second sent anything: the order of the sends says so.
        $order = $this->sendOrder();
        $lastFirst = max(array_keys($order, 'اول', true));
        $firstSecond = min(array_keys($order, 'دوم', true));
        $this->assertLessThan($firstSecond, $lastFirst, 'the second began only after the first had finished');
        $this->assertNull(Cache::get('bcast-turn:'.$tenant->id), 'and the shop is free again');
    }

    public function test_a_broadcast_nobody_reports_on_still_hands_the_shop_on(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customers($tenant, 5);

        // A raffle's announcement or a maintenance notice — no admin chat to summarise to.
        (new BroadcastMessageJob($tenant->id, [], 'اعلان', null, segment: 'all'))->handle();
        (new BroadcastMessageJob($tenant->id, [], 'دوم', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();
        $this->drain();

        $this->assertCount(5, $this->sendsByText()['دوم'] ?? [], 'the waiting one was started when the silent one finished');
    }

    public function test_a_chain_that_vanished_frees_the_shop_and_the_oldest_waiting_broadcast_goes_first(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customers($tenant, 5);

        (new BroadcastMessageJob($tenant->id, [], 'گم‌شده', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();
        (new BroadcastMessageJob($tenant->id, [], 'دوم', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();
        // The first chain's only link is lost for good — never run, never failed.
        $lost = Queue::pushed(BroadcastMessageJob::class)->first();

        $this->travel(61)->minutes();
        (new BroadcastMessageJob($tenant->id, [], 'سوم', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();

        $roots = Queue::pushed(BroadcastMessageJob::class)->filter(fn ($j) => $j->batchId === null)->values();
        $this->assertCount(1, $roots, 'one waiting broadcast was started');
        $this->assertSame('دوم', $roots[0]->message, 'the oldest, not the newcomer');
        $this->assertTrue($roots[0]->handedTurn);

        $this->drain(except: [spl_object_id($lost)]);
        $byText = $this->sendsByText();
        $this->assertCount(5, $byText['دوم'] ?? []);
        $this->assertCount(5, $byText['سوم'] ?? [], 'and the newcomer after it');
    }

    public function test_a_stray_link_after_the_summary_recreates_no_counters_and_sends_nothing(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $this->customers($tenant, 150);
        (new BroadcastMessageJob($tenant->id, [], 'سلام', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();
        $batch = Queue::pushed(BroadcastMessageJob::class)->first()->batchId;
        $this->drain();
        $this->summary();
        $sends = count($this->sendsByChat());
        $pushed = Queue::pushed(BroadcastMessageJob::class)->count();
        $last = Queue::pushed(BroadcastMessageJob::class)->last();

        // Someone joins after the broadcast ended; then a copy of its LAST link is redelivered — the
        // one that would page on, find them, and dispatch a link nobody counts.
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 55_555]);
        $last->handle();
        $last->failed(new \RuntimeException('late'));

        $this->assertSame($pushed, Queue::pushed(BroadcastMessageJob::class)->count(), 'no link after the end');
        $this->assertCount($sends, $this->sendsByChat(), 'nothing sent again');
        foreach (['sent', 'failed', 'blocked', 'total', 'done', 'dispatched', 'muted', 'sealed'] as $counter) {
            $this->assertFalse(Cache::has("bcast:{$batch}:{$counter}"), "{$counter} stays cleaned up");
        }
        $this->assertSame(1, substr_count(implode("\n", $this->textsTo(self::ADMIN)), 'به پایان رسید'));
    }

    public function test_every_counter_a_chunk_bumps_expires_even_when_nobody_put_it_first(): void
    {
        // A pre-chain chunk whose batch keys are long gone, abandoned because its shop lost its token.
        $tenant = $this->shop();
        $tenant->update(['bot_token' => null]);
        (new BroadcastMessageJob($tenant->id, [1, 2], 'hi', batchId: 'orphan'))->handle();
        $this->assertSame(2, (int) Cache::get('bcast:orphan:failed'));

        $this->travel(7)->hours();
        $this->assertFalse(Cache::has('bcast:orphan:failed'), 'an INCRBY-created key carries the batch TTL');
        $this->assertFalse(Cache::has('bcast:orphan:done'));
    }

    public function test_two_shops_broadcasting_at_once_each_reach_their_own_customers_once(): void
    {
        Queue::fake();
        $a = $this->shop();
        $b = $this->shop();
        // The same people are customers of both shops.
        $this->customers($a, 150);
        $this->customers($b, 150);

        (new BroadcastMessageJob($a->id, [], 'پیام الف', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();
        (new BroadcastMessageJob($b->id, [], 'پیام ب', self::ADMIN, null, 0, null, null, false, null, false, 'all'))->handle();

        // Interleave the two chains link by link, as two workers would.
        $ran = [];
        for ($round = 0; $round < 10; $round++) {
            $pending = Queue::pushed(BroadcastMessageJob::class)->reject(fn ($j) => in_array(spl_object_id($j), $ran, true))->values();
            if ($pending->isEmpty()) {
                break;
            }
            foreach ($pending as $job) {
                $ran[] = spl_object_id($job);
                $job->handle();
            }
        }

        $byText = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']) ?: [];
            if ((int) ($body['chat_id'] ?? 0) !== self::ADMIN) {
                $byText[(string) $body['text']][(int) $body['chat_id']] = ($byText[(string) $body['text']][(int) $body['chat_id']] ?? 0) + 1;
            }
        }
        foreach (['پیام الف', 'پیام ب'] as $text) {
            $this->assertCount(150, $byText[$text] ?? [], "{$text} reached every customer of its shop");
            $this->assertSame([1], array_values(array_unique($byText[$text])), "{$text} reached each of them once");
        }
        $this->assertCount(2, array_filter($this->textsTo(self::ADMIN), fn ($t) => str_contains($t, 'ارسال موفق: 150')), 'one honest summary per shop');
    }

    public function test_a_forward_keeps_being_a_forward_on_every_link_of_the_chain(): void
    {
        $tenant = $this->shop();
        $this->customers($tenant, 150);

        // The mass forward BroadcastScreen::sendForward dispatches, «با نام منبع».
        (new BroadcastMessageJob($tenant->id, [], '', self::ADMIN, null, 0, self::ADMIN, 77, false, null, false, 'all', null, null, true))->handle();

        $forwards = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            $uri = isset($r['request']) ? (string) $r['request']->getUri() : '';
            $this->assertStringNotContainsString('copyMessage', $uri, 'no link degraded to a copy');
            if (str_contains($uri, 'forwardMessage')) {
                $body = TelegramRequests::decode($r['request']) ?: [];
                $this->assertSame(77, (int) $body['message_id']);
                $forwards[(int) $body['chat_id']] = ($forwards[(int) $body['chat_id']] ?? 0) + 1;
            }
        }
        $this->assertCount(150, $forwards, 'the second link forwarded too');
        $this->assertSame([1], array_values(array_unique($forwards)));
        $this->assertStringContainsString('ارسال موفق: 150', $this->summary());
    }

    public function test_raffle_results_page_the_entrants_and_skip_the_winners(): void
    {
        $tenant = $this->shop();
        $this->customers($tenant, 130);
        $raffle = Raffle::create([
            'tenant_id' => $tenant->id, 'title' => 'جایزه', 'status' => 'drawn', 'prizes' => [], 'conditions' => [],
        ]);
        $users = BotUser::where('tenant_id', $tenant->id)->orderBy('id')->get();
        foreach ($users as $u) {
            RaffleEntry::create(['raffle_id' => $raffle->id, 'bot_user_id' => $u->id]);
        }
        RaffleWinner::create(['raffle_id' => $raffle->id, 'bot_user_id' => $users[7]->id, 'rank' => 1, 'status' => 'pending']);

        (new BroadcastMessageJob($tenant->id, [], 'نتیجه', self::ADMIN, null, 0, null, null, false, null, false, 'raffle:'.$raffle->id))->handle();

        $sends = $this->sendsByChat();
        $this->assertCount(129, $sends, 'every entrant but the winner, across two pages');
        $this->assertArrayNotHasKey((int) $users[7]->telegram_id, $sends);
        $this->assertSame([1], array_values(array_unique($sends)));
    }

    // ── the admin side ──────────────────────────────────────────────────────────────────────

    public function test_a_sub_bot_is_not_offered_the_reseller_audience(): void
    {
        $parent = $this->shop();
        $sub = Tenant::create([
            'slug' => 'subbc', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $parent->id, 'currency' => 'IRT', 'bot_token' => '2:SUBBC', 'bot_username' => 'subbc',
            'branding' => ['admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Res']);

        $this->assertStringContainsString('bcseg:reseller', $this->tap($parent, 'admin:broadcast'));
        $this->assertStringContainsString('fwdseg:reseller', $this->tap($parent, 'admin:forward'));

        $subMenu = $this->tap($sub, 'admin:broadcast');
        $this->assertStringContainsString('bcseg:expired', $subMenu);
        $this->assertStringNotContainsString('bcseg:reseller', $subMenu);
        $this->assertStringNotContainsString('fwdseg:reseller', $this->tap($sub, 'admin:forward'));

        // A stale button from before the rule is refused on the action.
        $this->assertStringContainsString('معتبر نیست', $this->tap($sub, 'bcseg:reseller'));
        $this->assertStringContainsString('معتبر نیست', $this->tap($sub, 'fwdseg:reseller'));
        $this->assertTrue(Segment::availableIn($parent, 'reseller'));
        $this->assertFalse(Segment::availableIn($sub, 'reseller'));
        $this->assertTrue(Segment::availableIn($sub, 'all'));
    }

    public function test_send_quotes_the_headcount_the_preview_drew_instead_of_counting_again(): void
    {
        Queue::fake();
        $tenant = $this->shop();
        $admin = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        $admin->update(['meta' => ['pending_broadcast' => [
            'seg' => 'all', 'message' => 'سلام', 'photo' => null, 'no_preview' => false,
            'parse_mode' => null, 'button' => null, 'count' => 4321,
        ]]]);

        $out = $this->tap($tenant, 'bcsend');

        $this->assertStringContainsString('4321', $out);
        Queue::assertPushed(BroadcastMessageJob::class, 1);
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────

    private function shop(): Tenant
    {
        return Tenant::create([
            'slug' => 'bc'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:TEST', 'bot_username' => 'bcbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
    }

    private function customers(Tenant $tenant, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 10_000 + $i]);
        }
    }

    /** Queue a generous number of «ok» answers — one per request the chain will make. */
    private function answerEverything(int $n): void
    {
        $handler = (new ReflectionProperty($this->fake::class, 'mockHandler'))->getValue($this->fake);
        assert($handler instanceof MockHandler);
        for ($i = 0; $i < $n; $i++) {
            $handler->append(new Response(200, [], json_encode([
                'ok' => true, 'result' => ['message_id' => $i + 1, 'date' => 1000, 'chat' => ['id' => 1, 'type' => 'private']],
            ])));
        }
    }

    /** @return array<int,int> chat id => how many broadcast sends it received (the admin excluded) */
    private function sendsByChat(): array
    {
        $out = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']) ?: [];
            $chat = (int) ($body['chat_id'] ?? 0);
            if ($chat !== self::ADMIN) {
                $out[$chat] = ($out[$chat] ?? 0) + 1;
            }
        }

        return $out;
    }

    /** Run every queued broadcast job, in order, until the queue is empty (skipping `$except`). */
    private function drain(array $except = []): void
    {
        $ran = $except;
        for ($round = 0; $round < 50; $round++) {
            $next = Queue::pushed(BroadcastMessageJob::class)->first(fn ($j) => ! in_array(spl_object_id($j), $ran, true));
            if ($next === null) {
                return;
            }
            $ran[] = spl_object_id($next);
            $next->handle();
        }
        $this->fail('the queue never drained');
    }

    /** @return array<string, array<int,int>> text => chat id => copies (the admin excluded) */
    private function sendsByText(): array
    {
        $out = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']) ?: [];
            $chat = (int) ($body['chat_id'] ?? 0);
            if ($chat !== self::ADMIN) {
                $out[(string) $body['text']][$chat] = ($out[(string) $body['text']][$chat] ?? 0) + 1;
            }
        }

        return $out;
    }

    /** @return list<string> the text of every customer send, in the order it went out */
    private function sendOrder(): array
    {
        $out = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']) ?: [];
            if ((int) ($body['chat_id'] ?? 0) !== self::ADMIN) {
                $out[] = (string) $body['text'];
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function textsTo(int $chat): array
    {
        $out = [];
        foreach ($this->fake->getRequestHistory() as $r) {
            if (! isset($r['request']) || ! str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                continue;
            }
            $body = TelegramRequests::decode($r['request']) ?: [];
            if ((int) ($body['chat_id'] ?? 0) === $chat) {
                $out[] = (string) ($body['text'] ?? '');
            }
        }

        return $out;
    }

    private function summary(): string
    {
        foreach ($this->textsTo(self::ADMIN) as $text) {
            if (str_contains($text, 'به پایان رسید')) {
                return $text;
            }
        }
        $this->fail('no completion summary was sent');
    }

    private function tap(Tenant $tenant, string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'X'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                    'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'X'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= urldecode(TelegramRequests::raw($call['request']));
            }
        }

        return $out;
    }
}
