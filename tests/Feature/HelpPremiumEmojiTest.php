<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\PremiumEmoji;
use App\Support\Storefront;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A premium emoji typed into an FAQ question/answer or an app's name must survive to the customer.
 *
 * It arrives as a fallback GLYPH in `text` plus a `custom_emoji` entity; the three help steps were
 * routed as plain answers, so the entity — the emoji itself — was thrown away and the customer saw the
 * stand-in glyph.
 */
class HelpPremiumEmojiTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const EMOJI_ID = '5456140674028019486';

    private function shop(array $branding = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'shop'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= $this->leaves(TelegramRequests::decode($r['request']))."\n";
            }
        }

        return $out;
    }

    /** Every string in a decoded request, JSON-in-JSON (reply_markup) included, unescaped. */
    private function leaves(mixed $value): string
    {
        if (is_string($value)) {
            $inner = json_decode($value, true);

            return is_array($inner) ? $this->leaves($inner) : $value;
        }
        if (is_array($value)) {
            return implode("\n", array_map(fn ($v) => $this->leaves($v), $value));
        }

        return (string) $value;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function send(Tenant $tenant, string $text, array $entities = []): string
    {
        $message = [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ];
        if ($entities !== []) {
            $message['entities'] = $entities;
        }

        return $this->dispatch($tenant, ['message' => $message]);
    }

    private function emojiAt0(): array
    {
        return [['type' => 'custom_emoji', 'offset' => 0, 'length' => 2, 'custom_emoji_id' => self::EMOJI_ID]];
    }

    private function tag(string $glyph = '🎧'): string
    {
        return '<tg-emoji emoji-id="'.self::EMOJI_ID.'">'.$glyph.'</tg-emoji>';
    }

    public function test_a_faq_question_sent_with_a_premium_emoji_keeps_it(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'hfaqadd');
        $this->send($tenant->fresh(), '🎧 چطور وصل شوم؟', $this->emojiAt0());
        $this->send($tenant->fresh(), '🎧 اپ را نصب کنید.', $this->emojiAt0());

        $faq = $tenant->fresh()->branding['faqs'][0];
        $this->assertSame($this->tag().' چطور وصل شوم؟', $faq['q']);
        $this->assertSame($this->tag().' اپ را نصب کنید.', $faq['a']);
    }

    public function test_editing_a_faq_keeps_the_premium_emoji_too(): void
    {
        $tenant = $this->shop(['faqs' => [['q' => 'قدیمی', 'a' => 'قدیمی', 'id' => 'haaaa1']]]);

        $this->tap($tenant, 'faqedit:haaaa1');
        $this->send($tenant->fresh(), '🎧 جدید', $this->emojiAt0());
        $this->send($tenant->fresh(), 'پاسخ');

        $this->assertSame($this->tag().' جدید', $tenant->fresh()->branding['faqs'][0]['q']);
    }

    public function test_an_app_name_sent_with_a_premium_emoji_keeps_it(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'happadd');
        $this->send($tenant->fresh(), '🎧 v2rayNG', $this->emojiAt0());
        $this->send($tenant->fresh(), 'https://example.test/app.apk');

        $this->assertSame($this->tag().' v2rayNG', $tenant->fresh()->branding['apps'][0]['name']);
    }

    public function test_a_long_question_is_never_cut_through_the_tag(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'hfaqadd');
        $this->send($tenant->fresh(), '🎧 '.str_repeat('آ', 200), $this->emojiAt0());

        $q = (string) BotUser::where('telegram_id', self::ADMIN)->first()->meta['help_wizard']['q'];
        $this->assertStringStartsWith($this->tag(), $q);
        $this->assertSame(substr_count($q, '<tg-emoji'), substr_count($q, '</tg-emoji>'));
        $this->assertSame(120, mb_strlen(PremiumEmoji::strip($q)), 'counted as the glyph a reader sees');
    }

    public function test_a_tag_near_the_button_limit_is_never_split(): void
    {
        // 24 letters, a space, then the emoji: mb_substr(…, 30) counted the tag's markup and stopped
        // INSIDE it, putting `<tg-e` on the admin's edit button.
        $q = str_repeat('س', 24).' '.$this->tag();
        $tenant = $this->shop(['faqs' => [['q' => $q, 'a' => 'پ']]]);

        $body = $this->tap($tenant, 'admin:help');

        $this->assertStringContainsString('faqedit:'.$tenant->fresh()->branding['faqs'][0]['id'], $body);
        $this->assertStringNotContainsString('<tg-e', $body, 'no half tag on a button');
        $this->assertStringNotContainsString('emoji-id', $body);
    }

    public function test_the_customer_sees_the_premium_emoji_in_the_answer_text(): void
    {
        $tenant = $this->shop([
            'faqs' => [['q' => $this->tag().' چطور؟', 'a' => $this->tag().' این‌طور & آن‌طور']],
            'emoji' => ['enabled' => true],
        ]);
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C']);

        $body = $this->tap($tenant->fresh(), 'faq:0', from: (int) $customer->telegram_id);

        // Whether the shop can SEND it (Fragment username) decides tag vs glyph at the API boundary;
        // either way the markup must never leak half-open, and the text must survive.
        $this->assertStringContainsString('این‌طور', $body);
        $this->assertStringNotContainsString('&lt;tg-emoji', $body);
    }

    /**
     * A bot whose owner never bought a Fragment username cannot send a custom emoji at all — Telegram
     * answers 400 and the message is lost. A tag stored while the gate was on (or typed by an admin of
     * a shop that later lost eligibility) must degrade to its glyph, not break the FAQ, and the rest of
     * the answer must arrive as plain text, ampersand and all.
     */
    public function test_a_shop_that_cannot_send_premium_emoji_shows_the_glyph_and_plain_text(): void
    {
        $tenant = $this->shop([
            'faqs' => [['q' => $this->tag().' چطور؟', 'a' => $this->tag().' این‌طور & <آن‌طور>']],
            'emoji' => ['enabled' => false],
        ]);
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C']);

        $body = $this->tap($tenant->fresh(), 'faq:0', from: (int) $customer->telegram_id);

        $this->assertStringNotContainsString('tg-emoji', $body);
        $this->assertStringContainsString('🎧 این‌طور & <آن‌طور>', $body, 'glyph kept, text sent as typed');
        $this->assertStringNotContainsString("\nHTML\n", $body, 'no parse mode switched on for a tag that is not sent');
    }

    public function test_the_customer_help_button_carries_the_emoji_as_its_icon_not_as_markup(): void
    {
        $tenant = $this->shop(['faqs' => [['q' => $this->tag().' چطور؟', 'a' => 'پ']]]);
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C']);

        $body = $this->tap($tenant->fresh(), 'menu:help', from: (int) $customer->telegram_id);

        $this->assertStringContainsString('faq:0', $body);
        $this->assertStringContainsString('چطور؟', $body);
        $this->assertStringNotContainsString('<tg-emoji', $body, 'a button label cannot render the tag');
    }
}
