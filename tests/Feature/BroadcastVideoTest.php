<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\BroadcastMessageJob;
use App\Models\BotUser;
use App\Models\ScheduledBroadcast;
use App\Models\Tenant;
use App\Support\BroadcastDelivery;
use App\Support\TelegramSender;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «پیام همگانی» with a video, a GIF or a round video message — captured at the compose step, shown
 * to the admin through the same delivery the recipients get, sent and scheduled with its type intact.
 */
class BroadcastVideoTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Tenant $tenant;

    /** @var list<array<string, mixed>> the last dispatch's requests, as [method, body] */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'bcvid', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:BCV', 'bot_username' => 'bcvbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        foreach (range(1, 3) as $i) {
            BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 5000 + $i, 'first_name' => "C{$i}"]);
        }
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    // ── capture and preview ─────────────────────────────────────────────

    public function test_a_video_with_a_caption_becomes_the_draft_and_is_previewed_as_a_video(): void
    {
        Queue::fake();
        $this->tap('bcseg:all');
        $this->send(['video' => $this->videoFile('BAvideo'), 'caption' => 'آموزش اتصال {name}']);

        $p = $this->admin()->meta['pending_broadcast'];
        $this->assertSame('BAvideo', $p['photo']);
        $this->assertSame('video', $p['media_type']);
        $this->assertSame('آموزش اتصال {name}', $p['message']);
        $this->assertNull($this->admin()->meta['awaiting'] ?? null, 'the step was answered');

        $video = $this->apiCall('sendVideo');
        $this->assertSame('BAvideo', $video['video']);
        $this->assertSame('آموزش اتصال A', $video['caption'], 'the preview fills the variables for the admin');
        $this->assertNull($this->apiCall('sendPhoto'), 'never sent as a photo');
        $this->assertStringContainsString('🎬 دارای ویدیو', $this->texts());
    }

    public function test_a_gif_is_kept_as_a_gif_and_not_read_as_a_file(): void
    {
        Queue::fake();
        $this->tap('bcseg:all');
        // Telegram sends a GIF with `document` set too.
        $this->send([
            'animation' => ['file_id' => 'CgGif', 'file_unique_id' => 'u', 'width' => 1, 'height' => 1, 'duration' => 1],
            'document' => ['file_id' => 'CgGif', 'file_unique_id' => 'u', 'mime_type' => 'video/mp4'],
            'caption' => 'تخفیف',
        ]);

        $p = $this->admin()->meta['pending_broadcast'];
        $this->assertSame(['CgGif', 'animation'], [$p['photo'], $p['media_type']]);
        $this->assertSame('CgGif', $this->apiCall('sendAnimation')['animation'] ?? null);
        $this->assertStringContainsString('🎞 دارای گیف', $this->texts());
    }

    public function test_a_round_video_message_is_sent_as_one_with_its_buttons(): void
    {
        Queue::fake();
        $this->tap('bcseg:all');
        $this->send(['video_note' => ['file_id' => 'DQnote', 'file_unique_id' => 'u', 'length' => 240, 'duration' => 3]]);

        $p = $this->admin()->meta['pending_broadcast'];
        $this->assertSame(['DQnote', 'video_note', ''], [$p['photo'], $p['media_type'], $p['message']]);
        $note = $this->apiCall('sendVideoNote');
        $this->assertSame('DQnote', $note['video_note'] ?? null);
        $this->assertArrayNotHasKey('caption', $note, 'a video message has nowhere to put text');
        $this->assertStringContainsString('⏺ ویدیو مسیج', $this->texts());
    }

    public function test_a_video_sent_as_a_file_is_refused_with_the_step_still_armed(): void
    {
        Queue::fake();
        $this->tap('bcseg:all');
        $this->send(['document' => ['file_id' => 'BQdoc', 'file_unique_id' => 'u', 'mime_type' => 'video/mp4', 'file_name' => 'a.mp4']]);

        $this->assertStringContainsString('به‌صورت «فایل» رسید', $this->texts());
        $this->assertEmpty($this->admin()->meta['pending_broadcast'] ?? null);
        $this->assertSame('broadcast:all', $this->admin()->meta['awaiting'] ?? null);
    }

    // ── send ────────────────────────────────────────────────────────────

    public function test_sending_hands_the_job_the_media_type_and_every_recipient_gets_the_video(): void
    {
        Queue::fake();
        $this->tap('bcseg:all');
        $this->send(['video' => $this->videoFile('BAvideo'), 'caption' => 'سلام {name}']);
        $this->tap('bcsend');

        $job = Queue::pushed(BroadcastMessageJob::class)->first();
        $this->assertNotNull($job);
        $this->assertSame(['BAvideo', 'video'], [$job->photo, $job->mediaType]);

        // The fan-out itself: each customer gets a sendVideo with their own name in the caption.
        $fake = $this->fakeSender();
        $ran = [spl_object_id($job)];
        $job->handle();
        while (($next = Queue::pushed(BroadcastMessageJob::class)->first(fn ($j) => ! in_array(spl_object_id($j), $ran, true))) !== null) {
            $ran[] = spl_object_id($next);
            $this->assertSame('video', $next->mediaType, 'each link of the chain carries the type on');
            $next->handle();
        }

        $videos = [];
        foreach ($fake->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendVideo')) {
                $body = TelegramRequests::decode($r['request']);
                $videos[(int) $body['chat_id']] = $body['caption'] ?? null;
            }
        }
        $this->assertSame([5001 => 'سلام C1', 5002 => 'سلام C2', 5003 => 'سلام C3'], array_intersect_key($videos, array_flip([5001, 5002, 5003])));
    }

    // ── schedule ────────────────────────────────────────────────────────

    public function test_a_scheduled_video_keeps_its_type_through_the_row_the_edit_and_the_cron(): void
    {
        Queue::fake();
        $this->tap('bcseg:all');
        $this->send(['animation' => ['file_id' => 'CgGif', 'file_unique_id' => 'u', 'width' => 1, 'height' => 1, 'duration' => 1], 'caption' => 'x']);
        $this->tap('bcschedgo:1');

        $row = ScheduledBroadcast::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->assertSame(['CgGif', 'animation'], [$row->photo, $row->media_type]);

        $out = $this->tap("bcschview:{$row->id}");
        $this->assertStringContainsString('🎞 دارای گیف', $out);
        $this->tap("bcschpv:{$row->id}");
        $this->assertSame('CgGif', $this->apiCall('sendAnimation')['animation'] ?? null, 'the scheduled preview is a GIF too');

        // Back to the draft and scheduled again — the type survives the round trip.
        $this->tap("bcschedit:{$row->id}");
        $this->assertSame('animation', $this->admin()->meta['pending_broadcast']['media_type'] ?? null);
        $this->tap('bcschedgo:1');
        $row = ScheduledBroadcast::where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->assertSame('animation', $row->media_type);

        $row->update(['send_at' => now()->subMinute()]);
        Artisan::call('bot:scheduled-broadcasts');
        $job = Queue::pushed(BroadcastMessageJob::class)->first();
        $this->assertNotNull($job);
        $this->assertSame(['CgGif', 'animation'], [$job->photo, $job->mediaType]);
    }

    public function test_a_job_queued_before_the_media_type_existed_does_not_crash_after_the_deploy(): void
    {
        // A promoted parameter's default is not a property default: a job serialised by the old code
        // and read back by the new one has an UNINITIALISED $mediaType, and reading it throws.
        $job = new BroadcastMessageJob(1, [101], 'سلام', null, 'b1', 1, photo: 'AgADfile');
        unset($job->mediaType);

        $copy = (new ReflectionMethod($job, 'waitingCopy'))->invoke($job);

        $this->assertNull($copy->mediaType, 'the rebuilt chunk carries no type, which reads as a photo');
    }

    public function test_a_long_html_caption_is_cut_without_leaving_broken_markup(): void
    {
        $caption = str_repeat('<b>ویژه</b> &amp; ', 200);

        $cut = BroadcastMessageJob::clipCaption($caption, true);

        $this->assertLessThanOrEqual(1024, mb_strlen($cut));
        $this->assertStringNotContainsString('<', $cut, 'a tag cut in half makes Telegram refuse the caption');
        $this->assertDoesNotMatchRegularExpression('/&[#a-zA-Z0-9]*…$/u', $cut, 'an entity cut in half');
        $this->assertSame(1024, mb_strlen(BroadcastMessageJob::clipCaption(str_repeat('a', 2000), false)));
    }

    public function test_an_old_row_or_job_without_a_type_is_still_a_photo(): void
    {
        $this->assertSame('photo', BroadcastDelivery::mediaType(null));
        $this->assertSame('photo', BroadcastDelivery::mediaType('sticker'));

        $bot = Nutgram::fake();
        (new BroadcastDelivery(message: 'c', photo: 'AgPhoto'))->to($bot, 5001);
        $this->assertStringContainsString('sendPhoto', (string) $bot->getRequestHistory()[0]['request']->getUri());
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function videoFile(string $id): array
    {
        return ['file_id' => $id, 'file_unique_id' => 'u'.$id, 'width' => 640, 'height' => 360, 'duration' => 12, 'mime_type' => 'video/mp4'];
    }

    private function fakeSender(): Nutgram
    {
        TelegramSender::flushBots();
        config(['services.telegram.broadcast_rate' => 100_000]);
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        $handler = (new ReflectionProperty($fake::class, 'mockHandler'))->getValue($fake);
        assert($handler instanceof MockHandler);
        for ($i = 0; $i < 50; $i++) {
            $handler->append(new Response(200, [], json_encode([
                'ok' => true, 'result' => ['message_id' => $i + 1, 'date' => 1000, 'chat' => ['id' => 1, 'type' => 'private']],
            ])));
        }

        return $fake;
    }

    private function admin(): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
    }

    /** @param  array<string, mixed>  $payload */
    private function dispatch(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        // The file captures live in the global middleware, which Nutgram attaches in preflight().
        (new ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

        $this->calls = [];
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $method = basename($r['request']->getUri()->getPath());
                $this->calls[] = [$method, TelegramRequests::decode($r['request'])];
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(string $data): string
    {
        return $this->dispatch(['callback_query' => [
            'id' => (string) random_int(1, 99999), 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A']],
        ]]);
    }

    /** @param  array<string, mixed>  $content */
    private function send(array $content): string
    {
        return $this->dispatch(['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
        ] + $content]);
    }

    /** @return array<string, mixed>|null the body of the last dispatch's first call to $method */
    private function apiCall(string $method): ?array
    {
        foreach ($this->calls as [$m, $body]) {
            if ($m === $method) {
                return $body;
            }
        }

        return null;
    }

    private function texts(): string
    {
        return implode("\n", array_map(fn ($c) => (string) ($c[1]['text'] ?? ''), $this->calls));
    }
}
