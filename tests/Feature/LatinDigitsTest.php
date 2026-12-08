<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\LatinDigits;
use App\Support\PremiumEmoji;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/** «🔢 اعداد لاتین» — «کاش تمام اعداد ربات رو لاتین میکردی». */
class LatinDigitsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7700;

    private function shop(bool $latin): Tenant
    {
        return Tenant::create([
            'slug' => 'ld'.($latin ? 1 : 0), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:LD'.($latin ? 1 : 0), 'bot_username' => 'ldbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => ['bot' => true, LatinDigits::SWITCH => $latin],
        ]);
    }

    /** One message through the real outgoing hook; the request body as sent. */
    private function sent(Tenant $tenant): array
    {
        $bot = Nutgram::fake();
        BotFactory::normalizeOutgoing($bot, $tenant);
        $bot->sendMessage(
            text: '⏳ مدت: ۳۰ روز — ١٢ گیگ',
            chat_id: 1,
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('۳ ماهه', callback_data: 'plan:7'),
            ),
        );
        $request = $bot->getRequestHistory()[0]['request'];

        return TelegramRequests::decode($request);
    }

    public function test_every_digit_a_customer_reads_goes_out_latin(): void
    {
        $body = $this->sent($this->shop(true));

        $this->assertSame('⏳ مدت: 30 روز — 12 گیگ', $body['text']);
        $markup = is_string($body['reply_markup']) ? json_decode($body['reply_markup'], true) : $body['reply_markup'];
        $this->assertSame('3 ماهه', $markup['inline_keyboard'][0][0]['text']);
        $this->assertSame('plan:7', $markup['inline_keyboard'][0][0]['callback_data']);
    }

    /** A photo caption travels as multipart, with the keyboard already JSON-encoded. */
    public function test_a_caption_and_an_encoded_keyboard_on_the_multipart_path_are_converted_too(): void
    {
        $out = LatinDigits::normalizeRequest(['multipart' => [
            ['name' => 'chat_id', 'contents' => 1],
            ['name' => 'caption', 'contents' => 'رسید ۲۵۰٬۰۰۰ تومان'],
            ['name' => 'reply_markup', 'contents' => json_encode(['inline_keyboard' => [[['text' => '۳ ماهه', 'callback_data' => 'plan:۷']]]], JSON_UNESCAPED_UNICODE)],
            ['name' => 'photo', 'filename' => 'r.jpg', 'contents' => 'binary ۱۲۳'],
        ]], $this->shop(true));

        $fields = [];
        foreach ($out['multipart'] as $part) {
            $fields[$part['name']] = $part['contents'];
        }
        $this->assertSame('رسید 250,000 تومان', $fields['caption']);
        $markup = json_decode($fields['reply_markup'], true);
        $this->assertSame('3 ماهه', $markup['inline_keyboard'][0][0]['text']);
        $this->assertSame('plan:۷', $markup['inline_keyboard'][0][0]['callback_data'], 'only what a reader sees');
        $this->assertSame('binary ۱۲۳', $fields['photo'], 'a file is never touched');
    }

    public function test_a_shop_that_did_not_ask_keeps_its_persian_digits(): void
    {
        $this->assertSame('⏳ مدت: ۳۰ روز — ١٢ گیگ', $this->sent($this->shop(false))['text']);
    }

    public function test_a_bottom_keyboard_tap_still_matches_its_button(): void
    {
        // The tap sends the label as the phone shows it — Latin — and the keyboard map is keyed by it.
        $this->assertSame('3 ماهه', PremiumEmoji::buttonLabel($this->shop(true), '۳ ماهه'));
        $this->assertSame('۳ ماهه', PremiumEmoji::buttonLabel($this->shop(false), '۳ ماهه'));
    }

    public function test_the_admin_turns_it_on_from_the_features_screen(): void
    {
        $tenant = $this->shop(false);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        (new ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => 'admin:toggle:'.LatinDigits::SWITCH,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A']],
        ]], Update::class));

        $this->assertTrue($tenant->fresh()->switch(LatinDigits::SWITCH, false));
    }
}
