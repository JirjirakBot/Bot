<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\BroadcastMessageJob;
use App\Models\BotUser;
use App\Models\Poll;
use App\Models\Tenant;
use App\Support\PremiumEmoji;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📊 نظرسنجی» — writing a native poll, publishing it once, forwarding it everywhere else, and keeping
 * its one result live from Telegram's `poll` updates.
 *
 * The behaviour worth pinning is the ONE-POLL rule: the poll is sent exactly once and every other
 * destination — another channel, every customer — gets a forward of that message, so all votes land
 * on one poll id. A second sendPoll anywhere would split the result and nothing here would notice.
 */
class PollScreenTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CHANNEL = -1001234567890;

    private const CHANNEL_KEY = 'c_-1001234567890';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'poll'.random_int(1, 999999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:POLL', 'bot_username' => 'pollbot',
            'branding' => [
                'name' => 'Shop', 'admin_ids' => [self::ADMIN],
                'post_channels' => [['chat_id' => self::CHANNEL, 'title' => 'کانال اصلی']],
            ],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C1']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5002, 'first_name' => 'C2']);

        return $tenant;
    }

    /** @param  null|callable(Nutgram): void  $prime  queue Telegram's answers, in request order */
    private function dispatch(Tenant $tenant, array $payload, ?callable $prime = null): string
    {
        $bot = Nutgram::fake();
        if ($prime !== null) {
            $prime($bot);
        }
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= $r['request']->getUri()->getPath()."\n".TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN, ?callable $prime = null): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], $prime);
    }

    private function type(Tenant $tenant, string $text): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    /** @return array<string,mixed>|null */
    private function draft(): ?array
    {
        return BotUser::where('telegram_id', self::ADMIN)->firstOrFail()->meta['pending_poll'] ?? null;
    }

    /** A finished draft: question, no description, two options — the wizard walked end to end. */
    private function written(Tenant $tenant): void
    {
        $this->tap($tenant, 'pollnew');
        $this->type($tenant, 'DNS گیمینگ اضافه کنیم؟');
        $this->tap($tenant, 'polldescclear');
        $this->type($tenant, 'آره');
        $this->type($tenant, 'نه');
        $this->tap($tenant, 'polldone');
    }

    /** What Telegram answers a sendPoll with. */
    private function sentPoll(int $chatId, int $messageId, string $pollId): array
    {
        return [
            'message_id' => $messageId, 'date' => 1000,
            'chat' => ['id' => $chatId, 'type' => $chatId < 0 ? 'channel' : 'private'],
            'poll' => [
                'id' => $pollId, 'question' => 'DNS گیمینگ اضافه کنیم؟',
                'options' => [['text' => 'آره', 'voter_count' => 0, 'persistent_id' => 'o1'], ['text' => 'نه', 'voter_count' => 0, 'persistent_id' => 'o2']],
                'total_voter_count' => 0, 'is_closed' => false, 'is_anonymous' => true,
                'type' => 'regular', 'allows_multiple_answers' => false, 'allows_revoting' => true,
            ],
        ];
    }

    public function test_the_wizard_writes_question_options_and_lands_on_the_draft(): void
    {
        $tenant = $this->shop();
        $this->written($tenant);

        $draft = $this->draft();
        $this->assertSame('draft', $draft['stage']);
        $this->assertSame('DNS گیمینگ اضافه کنیم؟', $draft['question']);
        $this->assertNull($draft['description']);
        $this->assertSame(['آره', 'نه'], $draft['options']);
        $this->assertNull(BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null);
    }

    public function test_a_question_over_telegrams_limit_is_asked_again(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'pollnew');
        $out = $this->type($tenant, str_repeat('ا', 301));

        $this->assertStringContainsString('حداکثر', $out);
        $this->assertSame('', $this->draft()['question']);
        $this->assertSame('pollq', BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting']);
    }

    public function test_a_repeated_option_is_refused_and_one_option_is_not_enough(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'pollnew');
        $this->type($tenant, 'سؤال');
        $this->tap($tenant, 'polldescclear');
        $this->type($tenant, 'آره');

        $this->assertStringContainsString('قبلاً نوشته‌اید', $this->type($tenant, ' آره '));
        $this->assertStringContainsString('دست‌کم دو گزینه', $this->tap($tenant, 'polldone'));
        $this->assertSame(['آره'], $this->draft()['options']);
    }

    public function test_publishing_needs_a_destination(): void
    {
        $tenant = $this->shop();
        $this->written($tenant);

        $out = $this->tap($tenant, 'pollsend');

        $this->assertStringContainsString('هنوز مقصدی انتخاب نکرده‌اید', $out);
    }

    public function test_one_poll_in_the_channel_and_a_forward_of_it_to_every_customer(): void
    {
        $tenant = $this->shop();
        $this->written($tenant);
        $this->tap($tenant, 'pollch:'.self::CHANNEL_KEY);
        $this->tap($tenant, 'pollaudset:all');

        $out = $this->tap($tenant, 'pollgo:direct', prime: fn (Nutgram $bot) => $bot
            ->willReceive(true)                                         // answerCallbackQuery
            ->willReceive($this->sentPoll(self::CHANNEL, 77, 'P-1')));  // sendPoll

        $this->assertSame(1, substr_count($out, "sendPoll\n"));
        $this->assertStringContainsString('"chat_id":'.self::CHANNEL, $out);
        $this->assertStringContainsString('"is_anonymous":"1"', $out);

        $poll = Poll::firstOrFail();
        $this->assertSame('P-1', $poll->poll_id);
        $this->assertSame(self::CHANNEL, (int) $poll->source_chat_id);
        $this->assertSame(77, (int) $poll->source_message_id);
        $this->assertSame([['text' => 'آره', 'votes' => 0], ['text' => 'نه', 'votes' => 0]], $poll->options);
        $this->assertSame('all', $poll->segment);
        $this->assertNull($this->draft(), 'the draft is claimed, so a second tap cannot publish it again');

        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => $job->forward
            && $job->copyFromChatId === self::CHANNEL
            && $job->copyMessageId === 77
            && $job->segment === 'all');
    }

    public function test_a_second_publish_tap_finds_nothing_to_publish(): void
    {
        $tenant = $this->shop();
        $this->written($tenant);
        $this->tap($tenant, 'pollch:'.self::CHANNEL_KEY);
        $this->tap($tenant, 'pollgo:direct', prime: fn (Nutgram $bot) => $bot
            ->willReceive(true)
            ->willReceive($this->sentPoll(self::CHANNEL, 77, 'P-1')));

        $out = $this->tap($tenant, 'pollgo:direct');

        $this->assertStringNotContainsString("sendPoll\n", $out);
        $this->assertSame(1, Poll::count());
    }

    public function test_a_poll_update_keeps_the_result_live(): void
    {
        $tenant = $this->shop();
        $poll = Poll::create([
            'tenant_id' => $tenant->id, 'poll_id' => 'P-9', 'question' => 'سؤال',
            'options' => [['text' => 'آره', 'votes' => 0], ['text' => 'نه', 'votes' => 0]],
            'source_chat_id' => self::CHANNEL, 'source_message_id' => 77,
        ]);

        $this->dispatch($tenant, ['poll' => [
            'id' => 'P-9', 'question' => 'سؤال',
            'options' => [['text' => 'آره', 'voter_count' => 7, 'persistent_id' => 'o3'], ['text' => 'نه', 'voter_count' => 2, 'persistent_id' => 'o4']],
            'total_voter_count' => 9, 'is_closed' => false, 'is_anonymous' => true,
            'type' => 'regular', 'allows_multiple_answers' => false, 'allows_revoting' => true,
        ]]);

        $poll->refresh();
        $this->assertSame([7, 2], array_column($poll->options, 'votes'));
        $this->assertSame(9, (int) $poll->total_voters);
        $this->assertNull($poll->closed_at);

        // Another shop's update for an unknown poll — a preview in the admin's chat — touches nothing.
        $this->dispatch($tenant, ['poll' => [
            'id' => 'PREVIEW', 'question' => 'سؤال', 'options' => [['text' => 'آره', 'voter_count' => 1, 'persistent_id' => 'o5'], ['text' => 'نه', 'voter_count' => 0, 'persistent_id' => 'o6']],
            'total_voter_count' => 1, 'is_closed' => false, 'is_anonymous' => true, 'type' => 'regular', 'allows_multiple_answers' => false, 'allows_revoting' => true,
        ]]);
        $this->assertSame(1, Poll::count());
    }

    public function test_closing_stops_the_source_poll_and_keeps_its_final_result(): void
    {
        $tenant = $this->shop();
        $poll = Poll::create([
            'tenant_id' => $tenant->id, 'poll_id' => 'P-3', 'question' => 'سؤال',
            'options' => [['text' => 'آره', 'votes' => 0], ['text' => 'نه', 'votes' => 0]],
            'source_chat_id' => self::CHANNEL, 'source_message_id' => 77,
        ]);

        $out = $this->tap($tenant, 'pollclose:'.$poll->id, prime: fn (Nutgram $bot) => $bot->willReceive([
            'id' => 'P-3', 'question' => 'سؤال',
            'options' => [['text' => 'آره', 'voter_count' => 4, 'persistent_id' => 'o7'], ['text' => 'نه', 'voter_count' => 1, 'persistent_id' => 'o8']],
            'total_voter_count' => 5, 'is_closed' => true, 'is_anonymous' => true, 'type' => 'regular', 'allows_multiple_answers' => false, 'allows_revoting' => true,
        ]));

        $this->assertMatchesRegularExpression('/stopPoll\n[^\n]*"chat_id":'.self::CHANNEL.'[^\n]*"message_id":77/', $out);
        $poll->refresh();
        $this->assertNotNull($poll->closed_at);
        $this->assertSame([4, 1], array_column($poll->options, 'votes'));
    }

    public function test_delete_removes_only_the_row(): void
    {
        $tenant = $this->shop();
        $poll = Poll::create([
            'tenant_id' => $tenant->id, 'poll_id' => 'P-4', 'question' => 'سؤال',
            'options' => [['text' => 'آره', 'votes' => 0], ['text' => 'نه', 'votes' => 0]],
            'source_chat_id' => self::CHANNEL, 'source_message_id' => 77,
        ]);

        $out = $this->tap($tenant, 'polldel:'.$poll->id);

        $this->assertSame(0, Poll::count());
        $this->assertStringNotContainsString("deleteMessage\n", $out);
    }

    public function test_the_preview_carries_premium_emoji_in_question_description_and_options(): void
    {
        $tenant = $this->shop();
        PremiumEmoji::save($tenant, enabled: true, channel: false, library: [
            'fire' => ['id' => '5368324170671202286', 'fallback' => '🔥'],
        ]);
        $tag = '<tg-emoji emoji-id="5368324170671202286">🔥</tg-emoji>';
        $admin = BotUser::where('telegram_id', self::ADMIN)->firstOrFail();
        $admin->update(['meta' => ['pending_poll' => [
            'stage' => 'draft', 'question' => 'سؤال '.$tag, 'description' => 'A & B '.$tag,
            'options' => [$tag.' آره', 'نه'], 'multiple' => false, 'channels' => [], 'pin' => false, 'seg' => null,
        ]]]);

        $out = $this->tap($tenant->fresh(), 'polltest');

        $this->assertMatchesRegularExpression('/sendPoll\n[^\n]*"question_parse_mode":"HTML"/', $out);
        $this->assertMatchesRegularExpression('/sendPoll\n[^\n]*"description":"A &amp; B /', $out);
        $this->assertMatchesRegularExpression('/sendPoll\n[^\n]*"text_parse_mode":"HTML"/', $out);
        $this->assertStringContainsString('"chat_id":'.self::ADMIN, $out);
    }

    public function test_a_customer_cannot_open_or_publish_polls(): void
    {
        $tenant = $this->shop();
        $this->written($tenant);
        $this->tap($tenant, 'pollch:'.self::CHANNEL_KEY);

        $out = $this->tap($tenant, 'pollgo:direct', from: 5001);
        $this->tap($tenant, 'pollnew', from: 5001);

        $this->assertStringNotContainsString("sendPoll\n", $out);
        $this->assertSame(0, Poll::count());
        $this->assertNull(BotUser::where('telegram_id', 5001)->first()->meta['pending_poll'] ?? null);
        $this->assertNotNull($this->draft(), 'the admin\'s own draft is untouched');
    }

    // ── Gaps found in review ────────────────────────────────────────────────────────────────

    private function channels(Tenant $tenant, array $channels): Tenant
    {
        $branding = $tenant->branding;
        $branding['post_channels'] = $channels;
        $tenant->update(['branding' => $branding]);

        return $tenant->fresh();
    }

    public function test_editing_from_the_draft_returns_to_the_draft_not_to_the_wizard(): void
    {
        $tenant = $this->shop();
        $this->written($tenant);

        $this->tap($tenant, 'polleq');
        $this->assertStringContainsString('پیش‌نویس نظرسنجی', $this->type($tenant, 'سؤال تازه'));
        $this->tap($tenant, 'polled');
        $this->type($tenant, 'توضیح');
        $this->assertSame('توضیح', $this->draft()['description']);
        $this->tap($tenant, 'polldescclear');

        $draft = $this->draft();
        $this->assertSame('draft', $draft['stage']);
        $this->assertSame('سؤال تازه', $draft['question']);
        $this->assertNull($draft['description']);
        $this->assertSame(['آره', 'نه'], $draft['options'], 'editing one field leaves the options alone');
    }

    public function test_options_stay_between_two_and_twelve(): void
    {
        $tenant = $this->shop();
        $this->written($tenant);

        $this->assertStringContainsString('دست‌کم دو گزینه', $this->tap($tenant, 'pollrm:0'));
        $this->tap($tenant, 'polladd');
        $this->type($tenant, 'شاید');
        $this->tap($tenant, 'pollrm:1');
        $this->assertSame(['آره', 'شاید'], $this->draft()['options']);

        for ($i = 3; $i <= 12; $i++) {
            $this->tap($tenant, 'polladd');
            $this->type($tenant, 'گزینه '.$i);
        }
        $this->assertCount(12, $this->draft()['options']);
        $this->assertStringContainsString('حداکثر', $this->tap($tenant, 'polladd'));
    }

    public function test_a_premium_emoji_the_admin_typed_is_kept_in_the_question(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'pollnew');
        $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => 'گیم 🎮',
            'entities' => [['type' => 'custom_emoji', 'offset' => 4, 'length' => 2, 'custom_emoji_id' => '6023852878597200124']],
        ]]);

        $this->assertSame('گیم <tg-emoji emoji-id="6023852878597200124">🎮</tg-emoji>', $this->draft()['question']);
    }

    public function test_cancelling_a_step_keeps_the_draft_and_offers_to_continue_it(): void
    {
        $tenant = $this->shop();
        $this->written($tenant);
        $this->tap($tenant, 'polladd');

        $out = $this->tap($tenant, 'cancel');

        $this->assertStringContainsString('ادامهٔ پیش‌نویس', $out);
        $this->assertSame(['آره', 'نه'], $this->draft()['options']);
    }

    public function test_an_unknown_channel_or_audience_is_refused(): void
    {
        $tenant = $this->shop();
        $this->written($tenant);

        $this->assertStringContainsString('دیگر در فهرست', $this->tap($tenant, 'pollch:c_-100999'));
        $this->assertStringContainsString('معتبر نیست', $this->tap($tenant, 'pollaudset:nobody'));
        $this->assertSame([], $this->draft()['channels']);
        $this->assertNull($this->draft()['seg']);
    }

    public function test_a_second_channel_gets_a_forward_and_both_are_pinned(): void
    {
        $tenant = $this->channels($this->shop(), [
            ['chat_id' => self::CHANNEL, 'title' => 'کانال اصلی'],
            ['chat_id' => -1009999, 'title' => 'کانال دوم'],
        ]);
        $this->written($tenant);
        $this->tap($tenant, 'pollch:'.self::CHANNEL_KEY);
        $this->tap($tenant, 'pollch:c_-1009999');
        $this->tap($tenant, 'pollpin');

        $out = $this->tap($tenant, 'pollgo:direct', prime: fn (Nutgram $bot) => $bot
            ->willReceive(true)
            ->willReceive($this->sentPoll(self::CHANNEL, 77, 'P-5'))
            ->willReceive(['message_id' => 12, 'date' => 1000, 'chat' => ['id' => -1009999, 'type' => 'channel']]));

        $this->assertSame(1, substr_count($out, "sendPoll\n"));
        $this->assertMatchesRegularExpression('/forwardMessage\n[^\n]*"chat_id":-1009999[^\n]*"from_chat_id":'.self::CHANNEL.'[^\n]*"message_id":77/', $out);
        $this->assertMatchesRegularExpression('/pinChatMessage\n[^\n]*"chat_id":'.self::CHANNEL.'[^\n]*"message_id":77/', $out);
        $this->assertMatchesRegularExpression('/pinChatMessage\n[^\n]*"chat_id":-1009999[^\n]*"message_id":12/', $out);
        $this->assertSame([77, 12], array_column(Poll::firstOrFail()->channels, 'message_id'));
    }

    public function test_a_channel_that_refuses_leaves_the_poll_in_the_admins_chat_for_the_customers(): void
    {
        $tenant = $this->shop();
        $this->written($tenant);
        $this->tap($tenant, 'pollch:'.self::CHANNEL_KEY);
        $this->tap($tenant, 'pollaudset:all');

        $this->tap($tenant, 'pollgo:direct', prime: fn (Nutgram $bot) => $bot
            ->willReceive(true)
            ->willReceive([], ok: false)                                                              // the channel says no
            ->willReceive(['message_id' => 5, 'date' => 1000, 'chat' => ['id' => self::ADMIN, 'type' => 'private']])
            ->willReceive($this->sentPoll(self::ADMIN, 6, 'P-6')));

        $poll = Poll::firstOrFail();
        $this->assertSame(self::ADMIN, (int) $poll->source_chat_id);
        $this->assertNull($poll->channels[0]['message_id']);
        $this->assertNotNull($poll->channels[0]['error']);
        Queue::assertPushed(BroadcastMessageJob::class, fn (BroadcastMessageJob $job) => $job->copyFromChatId === self::ADMIN && $job->copyMessageId === 6);
    }

    public function test_when_telegram_refuses_the_poll_everywhere_the_draft_survives(): void
    {
        $tenant = $this->shop();
        $this->written($tenant);
        $this->tap($tenant, 'pollaudset:all');

        $out = $this->tap($tenant, 'pollgo:direct', prime: fn (Nutgram $bot) => $bot
            ->willReceive(true)
            ->willReceive(['message_id' => 5, 'date' => 1000, 'chat' => ['id' => self::ADMIN, 'type' => 'private']])
            ->willReceive([], ok: false));

        $this->assertStringContainsString('چیزی منتشر نشد', $out);
        $this->assertSame(0, Poll::count());
        $this->assertNotNull($this->draft());
        Queue::assertNotPushed(BroadcastMessageJob::class);
    }

    public function test_a_refused_close_leaves_the_poll_open(): void
    {
        $tenant = $this->shop();
        $poll = Poll::create([
            'tenant_id' => $tenant->id, 'poll_id' => 'P-7', 'question' => 'سؤال',
            'options' => [['text' => 'آره', 'votes' => 0], ['text' => 'نه', 'votes' => 0]],
            'source_chat_id' => self::CHANNEL, 'source_message_id' => 77,
        ]);

        $out = $this->tap($tenant, 'pollclose:'.$poll->id, prime: fn (Nutgram $bot) => $bot->willReceive([], ok: false));

        $this->assertStringContainsString('بستن را نپذیرفت', $out);
        $this->assertNull($poll->fresh()->closed_at);
    }

    public function test_a_multiple_answer_poll_shows_shares_of_all_ticks(): void
    {
        $tenant = $this->shop();
        $poll = Poll::create([
            'tenant_id' => $tenant->id, 'poll_id' => 'P-8', 'question' => 'سؤال', 'multiple' => true,
            'options' => [['text' => 'آره', 'votes' => 3], ['text' => 'نه', 'votes' => 1]], 'total_voters' => 3,
            'source_chat_id' => self::CHANNEL, 'source_message_id' => 77,
        ]);

        $out = $this->tap($tenant, 'pollv:'.$poll->id);

        // 3 of 4 ticks, not 3 of 3 voters — shares that add up to a hundred.
        $this->assertStringContainsString('(۷۵٪)', $out);
        $this->assertStringContainsString('(۲۵٪)', $out);
    }

    public function test_a_poll_update_only_touches_its_own_shop(): void
    {
        $a = $this->shop();
        $b = $this->shop();
        foreach ([$a, $b] as $tenant) {
            Poll::create([
                'tenant_id' => $tenant->id, 'poll_id' => 'SAME', 'question' => 'سؤال',
                'options' => [['text' => 'آره', 'votes' => 0], ['text' => 'نه', 'votes' => 0]],
                'source_chat_id' => self::CHANNEL, 'source_message_id' => 77,
            ]);
        }

        $this->dispatch($a, ['poll' => [
            'id' => 'SAME', 'question' => 'سؤال',
            'options' => [['text' => 'آره', 'voter_count' => 5, 'persistent_id' => 'x1'], ['text' => 'نه', 'voter_count' => 0, 'persistent_id' => 'x2']],
            'total_voter_count' => 5, 'is_closed' => true, 'is_anonymous' => true, 'type' => 'regular', 'allows_multiple_answers' => false, 'allows_revoting' => true,
        ]]);

        $this->assertSame(5, (int) Poll::withoutGlobalScopes()->where('tenant_id', $a->id)->value('total_voters'));
        $this->assertNotNull(Poll::withoutGlobalScopes()->where('tenant_id', $a->id)->value('closed_at'), 'a poll closed in Telegram is closed here too');
        $this->assertSame(0, (int) Poll::withoutGlobalScopes()->where('tenant_id', $b->id)->value('total_voters'));
    }

    public function test_votes_are_recorded_through_the_webhook_even_with_the_bot_switched_off(): void
    {
        $tenant = $this->shop();
        $tenant->update(['webhook_secret' => 'pollhook'.random_int(1000, 9999), 'switches' => ['bot' => false]]);
        $poll = Poll::create([
            'tenant_id' => $tenant->id, 'poll_id' => 'P-W', 'question' => 'سؤال',
            'options' => [['text' => 'آره', 'votes' => 0], ['text' => 'نه', 'votes' => 0]],
            'source_chat_id' => self::CHANNEL, 'source_message_id' => 77,
        ]);
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $tenant->webhook_secret])
            ->postJson('/bot/webhook/'.$tenant->webhook_secret, [
                'update_id' => random_int(1, 99999),
                'poll' => [
                    'id' => 'P-W', 'question' => 'سؤال',
                    'options' => [['text' => 'آره', 'voter_count' => 2, 'persistent_id' => 'w1'], ['text' => 'نه', 'voter_count' => 1, 'persistent_id' => 'w2']],
                    'total_voter_count' => 3, 'is_closed' => false, 'is_anonymous' => true, 'type' => 'regular', 'allows_multiple_answers' => false, 'allows_revoting' => true,
                ],
            ])->assertSuccessful();

        $this->assertSame(3, (int) $poll->fresh()->total_voters);
        $this->assertSame([], array_filter(array_map(fn ($r) => isset($r['request']) ? $r['request']->getUri()->getPath() : null, $fake->getRequestHistory())), 'a tally is recorded silently');
    }
}
