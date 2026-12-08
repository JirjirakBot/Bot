<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Kernel\TextRouter;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use ReflectionClass;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\WalksBot;
use Tests\TestCase;
use Throwable;

/**
 * A step that asks for text, answered with something that is not text — a photo, a file, a shared
 * contact, a location, a sticker, a voice note, a forward.
 *
 * Every wizard reads `$message->text`, and for these messages it is null. A step that passes that to a
 * string parameter throws a TypeError, the admin sees nothing, and (since the step is already
 * disarmed) their next message goes to the main menu. The contract: no throw, and the person is told
 * something. Also the same attachments with NO step armed, which is how most of them really arrive.
 */
class WizardWrongMediaTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const ADMIN = 9401;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response('{}', 200)]);
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        $this->tenant = Tenant::create([
            'slug' => 'media', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:ME', 'bot_username' => 'mebot', 'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** @return array<string, array<string,mixed>> */
    private function attachments(): array
    {
        return [
            'photo' => ['photo' => [['file_id' => 'AgAD', 'file_unique_id' => 'u1', 'width' => 90, 'height' => 90, 'file_size' => 1000]]],
            'photo+caption' => ['photo' => [['file_id' => 'AgAD', 'file_unique_id' => 'u1', 'width' => 90, 'height' => 90]], 'caption' => 'یادداشت'],
            'document' => ['document' => ['file_id' => 'BQAD', 'file_unique_id' => 'u2', 'file_name' => 'a.pdf', 'mime_type' => 'application/pdf']],
            'contact' => ['contact' => ['phone_number' => '+989121234567', 'first_name' => 'علی', 'user_id' => self::ADMIN]],
            'location' => ['location' => ['latitude' => 35.7, 'longitude' => 51.4]],
            'sticker' => ['sticker' => ['file_id' => 'CAAC', 'file_unique_id' => 'u3', 'type' => 'regular', 'width' => 512, 'height' => 512, 'is_animated' => false, 'is_video' => false]],
            'voice' => ['voice' => ['file_id' => 'AwAD', 'file_unique_id' => 'u4', 'duration' => 3]],
            'video' => ['video' => ['file_id' => 'BAAD', 'file_unique_id' => 'u5', 'width' => 100, 'height' => 100, 'duration' => 2]],
            'forwarded' => ['text' => 'سلام', 'forward_origin' => ['type' => 'user', 'date' => 1000, 'sender_user' => ['id' => 5, 'is_bot' => false, 'first_name' => 'F']]],
        ];
    }

    private function send(array $body): array
    {
        return $this->dispatchUpdate($this->tenant, ['message' => $body + [
            'message_id' => random_int(2, 999999), 'date' => time(),
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'U'],
        ]]);
    }

    public function test_no_step_throws_when_answered_with_an_attachment(): void
    {
        $keys = array_keys((new ReflectionClass(TextRouter::class))->getReflectionConstant('STEPS')->getValue());
        $failures = [];

        foreach ($keys as $key) {
            foreach ($this->attachments() as $kind => $body) {
                BotUser::where('telegram_id', self::ADMIN)->update(['meta' => json_encode(['awaiting' => "{$key}:1"])]);
                try {
                    $this->send($body);
                } catch (Throwable $e) {
                    $failures["{$key} ← {$kind}"] = get_class($e).': '.mb_substr(strtok($e->getMessage(), "\n"), 0, 170);
                }
            }
        }

        $this->assertSame([], $failures, "Steps that threw:\n".implode("\n", array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($failures), $failures)));
    }

    public function test_an_attachment_with_nothing_armed_is_answered_or_ignored_cleanly(): void
    {
        foreach ($this->attachments() as $kind => $body) {
            BotUser::where('telegram_id', self::ADMIN)->update(['meta' => null]);
            try {
                $this->send($body);
            } catch (Throwable $e) {
                $this->fail("{$kind} with nothing armed threw ".get_class($e).': '.$e->getMessage());
            }
        }
        $this->assertTrue(true);
    }
}
