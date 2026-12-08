<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\WelcomePhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🖼 عکس خوش‌آمد» — the main menu sent under a picture, with the welcome as its caption.
 *
 * Driven through the whole pipeline (middleware included) because that is where the upload is
 * caught: the bot's onPhoto belongs to the card-receipt queue, and a picture nothing claims first is
 * filed as somebody's payment proof.
 */
class WelcomePhotoTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5551;

    private function shop(array $branding = [], string $slug = 'shop'): Tenant
    {
        $tenant = Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T'.$slug, 'bot_username' => $slug.'bot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function pipeline(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);

        $preflight = new \ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= $r['request']->getUri()->getPath()."\n".urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    /** The body of the first call to one API method, out of a pipeline() transcript. */
    private function request(string $out, string $method): string
    {
        $parts = preg_split('#^/?(?:bot[^/\n]*/)?([a-z][A-Za-z]+)\n#m', $out, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        for ($i = 0; $i + 1 < count($parts); $i += 2) {
            if ($parts[$i] === $method) {
                return $parts[$i + 1];
            }
        }
        $this->fail("no {$method} call");
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->pipeline($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 77, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'text' => 'old screen',
            ],
        ]]);
    }

    private function say(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->pipeline($tenant, ['message' => [
            'message_id' => 3, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
        ] + (str_starts_with($text, '/') ? ['entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => strlen(explode(' ', $text)[0])]]] : [])]);
    }

    private function sendPhoto(Tenant $tenant, int $from = self::ADMIN): string
    {
        return $this->pipeline($tenant, ['message' => [
            'message_id' => 3, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'photo' => [
                ['file_id' => 'SMALL', 'file_unique_id' => 'u1', 'width' => 90, 'height' => 45],
                ['file_id' => 'WELCOME-FILE-ID', 'file_unique_id' => 'u2', 'width' => 1280, 'height' => 720],
            ],
        ]]);
    }

    public function test_the_admin_uploads_a_welcome_photo_and_it_is_not_taken_for_a_receipt(): void
    {
        $tenant = $this->shop();
        $other = $this->shop([], 'other');

        $this->tap($tenant, 'welcomeimgset');
        $out = $this->sendPhoto($tenant);

        $this->assertSame('WELCOME-FILE-ID', WelcomePhoto::of($tenant->fresh()), 'the largest size is kept');
        $this->assertNull(WelcomePhoto::of($other->fresh()), 'another shop is untouched');
        $this->assertStringContainsString('عکس خوش‌آمد ذخیره شد', $out);
        $this->assertStringNotContainsString('در انتظار رسید', $out, 'never the receipt queue');
        $this->assertNull(BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null);
    }

    public function test_text_sent_to_the_photo_step_is_refused_and_the_step_stays_armed(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'welcomeimgset');
        $out = $this->say($tenant, 'سلام');

        $this->assertStringContainsString('این مرحله عکس می‌خواهد', $out);
        $this->assertSame('welcomeimg', BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null);
        $this->assertNull(WelcomePhoto::of($tenant->fresh()));
    }

    public function test_a_customer_cannot_arm_or_fill_the_photo_step(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'welcomeimgset', self::CUSTOMER);
        $this->sendPhoto($tenant, self::CUSTOMER);

        $this->assertNull(WelcomePhoto::of($tenant->fresh()));
    }

    public function test_start_sends_the_menu_under_the_photo_with_the_welcome_as_caption(): void
    {
        $tenant = $this->shop([WelcomePhoto::KEY => 'WELCOME-FILE-ID', 'texts' => ['welcome' => 'خوش آمدید {user}']]);

        $out = $this->say($tenant, '/start', self::CUSTOMER);

        $this->assertStringContainsString('sendPhoto', $out);
        $this->assertStringContainsString('WELCOME-FILE-ID', $out);
        $photo = $this->request($out, 'sendPhoto');
        $this->assertStringContainsString('name="caption"', $photo);
        $this->assertStringContainsString('خوش آمدید C', $photo);
        $this->assertStringContainsString('menu:buy', $photo, 'one message: photo, caption and the menu buttons on it');
    }

    public function test_without_a_photo_the_menu_is_text_as_before(): void
    {
        $tenant = $this->shop();

        $out = $this->say($tenant, '/start', self::CUSTOMER);

        $this->assertStringNotContainsString('sendPhoto', $out);
        $this->assertStringContainsString('menu:buy', $out);
    }

    public function test_back_to_the_main_menu_replaces_the_screen_with_the_photo_menu(): void
    {
        $tenant = $this->shop([WelcomePhoto::KEY => 'WELCOME-FILE-ID']);

        $out = $this->tap($tenant, 'menu:main', self::CUSTOMER);

        $this->assertStringContainsString('sendPhoto', $out, 'a text message cannot be edited into a photo');
        $this->assertStringContainsString('deleteMessage', $out, 'the screen it was tapped from is removed');
        $this->assertStringNotContainsString('editMessageText', $out);
    }

    public function test_a_welcome_too_long_for_a_caption_goes_as_photo_then_text_menu(): void
    {
        $long = str_repeat('متن ', 400); // 1600 characters
        $tenant = $this->shop([WelcomePhoto::KEY => 'WELCOME-FILE-ID', 'texts' => ['welcome' => $long]]);

        $out = $this->say($tenant, '/start', self::CUSTOMER);

        $photo = $this->request($out, 'sendPhoto');
        $this->assertStringContainsString('WELCOME-FILE-ID', $photo);
        $this->assertStringNotContainsString('name="caption"', $photo, 'the photo alone');
        $this->assertStringContainsString('menu:buy', $this->request($out, 'sendMessage'), 'then the welcome with the menu');
    }

    public function test_the_admin_screen_offers_preview_and_delete_and_delete_clears_it(): void
    {
        $tenant = $this->shop([WelcomePhoto::KEY => 'WELCOME-FILE-ID']);

        $screen = $this->tap($tenant, 'welcomeimg');
        $this->assertStringContainsString('welcomeimgview', $screen);
        $this->assertStringContainsString('welcomeimgclear', $screen);

        $preview = $this->tap($tenant, 'welcomeimgview');
        $this->assertStringContainsString('sendPhoto', $preview);

        $this->tap($tenant, 'welcomeimgclear');
        $this->assertNull(WelcomePhoto::of($tenant->fresh()));
    }

    /**
     * A file_id Telegram refuses — one another bot uploaded (a reseller's bot handed its parent's
     * picture), or one that expired. The menu still goes out, as text, and the refusal is reported.
     */
    public function test_a_photo_telegram_refuses_falls_back_to_the_text_menu_and_is_reported(): void
    {
        Exceptions::fake();
        $tenant = $this->shop([WelcomePhoto::KEY => 'FOREIGN-FILE-ID', 'texts' => ['welcome' => 'خوش آمدید']]);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        // Replaces the outgoing normalizers for this one update: every sendPhoto is refused the way
        // Telegram refuses a file_id this bot never uploaded.
        $bot->beforeApiRequest(function (Nutgram $bot, array $request, string $endpoint): array {
            if (str_ends_with($endpoint, 'sendPhoto')) {
                throw new RuntimeException('Bad Request: wrong file identifier/HTTP URL specified');
            }

            return $request;
        });
        $preflight = new \ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'message' => [
            'message_id' => 3, 'date' => 1000, 'text' => '/start',
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => 6]],
        ]], Update::class));

        $menu = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_ends_with($r['request']->getUri()->getPath(), 'sendMessage')) {
                $menu .= urldecode(TelegramRequests::raw($r['request']));
            }
        }
        $this->assertStringContainsString('menu:buy', $menu, 'the shop is never without its main menu');
        $this->assertStringContainsString('خوش آمدید', $menu);
        Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'wrong file identifier'));
    }

    public function test_the_welcome_text_screen_links_to_the_photo(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('welcomeimg', $this->tap($tenant, 'txtedit:bot:welcome'));
        $this->assertStringContainsString('welcomeimg', $this->tap($tenant, 'admin:texts'));
    }
}
