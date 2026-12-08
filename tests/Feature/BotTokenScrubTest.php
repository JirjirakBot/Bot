<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Screens\MigrationScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\SecretScrubber;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * No bot token in a log line, an order's meta or an admin's chat.
 *
 * Real logs once held a dozen distinct tokens: Nutgram redacts a ConnectException only, and
 * every other transport error — a timeout, a 404 on a file download — quotes the URL it failed on,
 * whose path IS the token.
 */
class BotTokenScrubTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456789:AAFakeSecret_abc-XYZ0123456789';

    private const SECRET = 'AAFakeSecret_abc-XYZ0123456789';

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        BotFactory::flushConnections();
        parent::tearDown();
    }

    public function test_a_timeout_surfaces_as_the_same_exception_without_the_token(): void
    {
        $url = 'https://api.telegram.org/bot'.self::TOKEN.'/sendMessage';
        $bot = $this->botOver(new MockHandler([
            new NetworkTimeoutException("Operation timed out after 30001 milliseconds for {$url}", new Request('POST', $url)),
        ]));

        try {
            $bot->sendMessage(text: 'سلام', chat_id: 1);
            $this->fail('the timeout must still surface');
        } catch (NetworkTimeoutException $e) {
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
            $this->assertStringNotContainsString(self::SECRET, (string) $e, 'nor in its trace');
            $this->assertStringContainsString('Operation timed out', $e->getMessage(), 'the rest of the message is kept');
        }
    }

    public function test_a_telegram_api_error_still_maps_to_a_telegram_exception_and_its_cause_is_clean(): void
    {
        $bot = $this->botOver(new MockHandler([
            new Response(429, ['Content-Type' => 'application/json'], json_encode([
                'ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 5',
                'parameters' => ['retry_after' => 5],
            ])),
        ]));

        try {
            $bot->sendMessage(text: 'سلام', chat_id: 1);
            $this->fail('a 429 must surface');
        } catch (TelegramException $e) {
            // Exactly as before: the code, the description and the retry hint callers act on.
            $this->assertSame(429, $e->getCode());
            $this->assertSame('Too Many Requests: retry after 5', $e->getMessage());
            $this->assertSame(5, $e->getParameter('retry_after'));
            // The Guzzle error it wraps quotes the URL, and a log prints the whole chain.
            $this->assertInstanceOf(ClientException::class, $e->getPrevious());
            $this->assertStringNotContainsString(self::SECRET, $e->getPrevious()->getMessage());
            $this->assertStringNotContainsString(self::SECRET, (string) $e);
        }
    }

    public function test_a_failed_file_download_does_not_quote_the_token(): void
    {
        $bot = $this->botOver(new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'ok' => true, 'result' => ['file_id' => 'F', 'file_unique_id' => 'U', 'file_path' => 'documents/file_1.sql'],
            ])),
            new Response(404, [], 'Not Found'),
        ]));
        $path = sys_get_temp_dir().'/scrub-'.bin2hex(random_bytes(4)).'.sql';

        try {
            $bot->getFile('F')->save($path);
            $this->fail('a 404 on the download must surface');
        } catch (ClientException $e) {
            $this->assertSame(404, $e->getResponse()->getStatusCode(), 'the response is still on it');
            $this->assertStringContainsString('/file/'.SecretScrubber::MASK.'/documents/file_1.sql', $e->getMessage());
            $this->assertStringNotContainsString(self::SECRET, (string) $e);
        } finally {
            @unlink($path);
        }
    }

    public function test_the_migration_upload_never_shows_the_admin_the_token(): void
    {
        $tenant = Tenant::create([
            'slug' => 'scrub', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'scrubbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'A', 'meta' => ['awaiting' => 'migrationfile']]);

        $bot = Nutgram::fake();
        $bot->processUpdate((new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot)->hydrate([
            'update_id' => random_int(1, 99999),
            'message' => [
                'message_id' => 77, 'date' => 1000,
                'chat' => ['id' => 900, 'type' => 'private'],
                'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'],
                'document' => ['file_id' => 'f1', 'file_unique_id' => 'u1', 'file_name' => 'backup.sql', 'file_size' => 1024],
            ],
        ], Update::class));
        // «⏳ در حال خواندن فایل…», then getFile, then the download fails quoting its URL — which is
        // what the fake bot cannot do on its own, so the failure goes straight onto its queue.
        $bot->willReceive(['message_id' => 1, 'date' => 1, 'chat' => ['id' => 900, 'type' => 'private']]);
        $bot->willReceive(['file_id' => 'f1', 'file_unique_id' => 'u1', 'file_path' => 'documents/file_1.sql']);
        $url = 'https://api.telegram.org/file/bot'.self::TOKEN.'/documents/file_1.sql';
        (new ReflectionProperty($bot, 'mockHandler'))->getValue($bot)->append(
            new NetworkTimeoutException("Operation timed out after 30001 milliseconds for {$url}", new Request('GET', $url)),
        );

        $this->onScreen(MigrationScreen::class, 'receive', $bot, $tenant);

        $sent = '';
        foreach ($bot->getRequestHistory() as $r) {
            $sent .= TelegramRequests::raw($r['request']);
        }
        $this->assertStringContainsString('Operation timed out', $sent, 'the admin is told what failed');
        $this->assertStringNotContainsString(self::SECRET, $sent, 'but not the token');
    }

    public function test_a_log_line_never_carries_the_token(): void
    {
        $file = sys_get_temp_dir().'/scrub-'.bin2hex(random_bytes(4)).'.log';
        // The real channel config — stack over single, as production runs — pointed at a temp file.
        config([
            'logging.default' => 'stack',
            'logging.channels.stack.channels' => ['single'],
            'logging.channels.single.path' => $file,
        ]);
        Log::forgetChannel('stack');
        Log::forgetChannel('single');

        $url = 'https://api.telegram.org/bot'.self::TOKEN.'/sendMessage';
        Log::error("Timed out for {$url}", ['url' => $url, 'nested' => ['u' => $url]]);
        report(new RuntimeException('outer', 0, new RuntimeException("inner {$url}")));

        $written = (string) @file_get_contents($file);
        @unlink($file);

        $this->assertStringContainsString('inner https://api.telegram.org/'.SecretScrubber::MASK.'/sendMessage', $written, 'the chain is still logged');
        $this->assertStringNotContainsString(self::SECRET, $written);
    }

    public function test_the_scrubber_masks_only_the_token(): void
    {
        $this->assertSame(
            'GET https://api.telegram.org/file/bot••••/photos/a.jpg failed',
            SecretScrubber::scrub('GET https://api.telegram.org/file/bot'.self::TOKEN.'/photos/a.jpg failed'),
        );
        $this->assertSame('no token here: bot12 / robot', SecretScrubber::scrub('no token here: bot12 / robot'));
    }

    /** A bot built by the real factory, whose transport is the given mock. */
    private function botOver(MockHandler $transport): Nutgram
    {
        // The real builder, not the suite's fake — the scrubber lives in the stack it builds. The
        // transport is swapped for the mock, so nothing leaves the process.
        BotFactory::fakeUsing(null);
        BotFactory::flushConnections();
        $bot = BotFactory::make(self::TOKEN);

        /** @var HandlerStack $stack */
        $stack = (new ReflectionProperty(BotFactory::class, 'handler'))->getValue();
        $stack->setHandler($transport);

        return $bot;
    }
}
