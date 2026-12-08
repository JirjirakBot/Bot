<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Support\PremiumEmoji;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Telegram\Types\Poll\InputPollOption;
use Tests\TestCase;

/**
 * Premium emoji in a native poll — the question, the description and every answer option.
 *
 * The outgoing normalizer used to treat `question` and `description` as plain fields and reduce every
 * tag there to its glyph, so a poll could never carry a premium emoji even where Telegram allows one.
 * In sendPoll they are rich now, each under its own parse-mode parameter; everywhere else
 * `description` stays plain (an invoice's would otherwise print the markup at the buyer).
 */
class PollPremiumEmojiTest extends TestCase
{
    use RefreshDatabase;

    private const TAG = '<tg-emoji emoji-id="5368324170671202286">🔥</tg-emoji>';

    private function shop(bool $enabled = true, bool $channel = false): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'pp'.random_int(1, 999999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PP', 'bot_username' => 'ppbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        PremiumEmoji::save($tenant, enabled: $enabled, channel: $channel, library: [
            'fire' => ['id' => '5368324170671202286', 'fallback' => '🔥'],
        ]);

        return $tenant->fresh();
    }

    /** @return array<string,mixed> */
    private function poll(Tenant $tenant, array $params, bool $channel = false): array
    {
        $send = fn () => PremiumEmoji::normalizeRequest(['json' => $params], 'sendPoll', $tenant)['json'];

        return $channel ? PremiumEmoji::inChannel($send) : $send();
    }

    public function test_question_and_description_keep_their_tags_under_their_own_parse_modes(): void
    {
        $out = $this->poll($this->shop(), [
            'question' => 'DNS گیمینگ؟ '.self::TAG,
            'description' => 'A & B '.self::TAG,
            'options' => [['text' => 'آره'], ['text' => 'نه']],
        ]);

        $this->assertSame('DNS گیمینگ؟ '.self::TAG, $out['question']);
        $this->assertSame('HTML', $out['question_parse_mode']);
        // Everything around the tag is escaped, so «&» cannot break the HTML parse.
        $this->assertSame('A &amp; B '.self::TAG, $out['description']);
        $this->assertSame('HTML', $out['description_parse_mode']);
        $this->assertArrayNotHasKey('parse_mode', $out);
    }

    public function test_a_shortcode_in_an_option_object_becomes_a_premium_emoji(): void
    {
        $option = new InputPollOption;
        $option->text = ':fire: آره';

        $out = $this->poll($this->shop(), ['question' => 'سؤال', 'options' => [$option, ['text' => 'نه']]]);

        $this->assertSame(self::TAG.' آره', $out['options'][0]['text']);
        $this->assertSame('HTML', $out['options'][0]['text_parse_mode']);
        // An option with nothing premium in it is left exactly as the caller wrote it.
        $this->assertSame(['text' => 'نه'], $out['options'][1]);
    }

    public function test_options_on_the_multipart_path_stay_an_encoded_string(): void
    {
        $tenant = $this->shop();
        $request = PremiumEmoji::normalizeRequest(['multipart' => [
            ['name' => 'question', 'contents' => 'سؤال :fire:'],
            ['name' => 'options', 'contents' => json_encode([['text' => ':fire: آره'], ['text' => 'نه']])],
        ]], 'sendPoll', $tenant);

        $parts = array_column($request['multipart'], 'contents', 'name');
        $this->assertSame('HTML', $parts['question_parse_mode'] ?? null, 'an added parse mode needs its own multipart part');

        $options = json_decode($request['multipart'][1]['contents'], true);
        $this->assertSame(self::TAG.' آره', $options[0]['text']);
        $this->assertSame('HTML', $options[0]['text_parse_mode']);
    }

    public function test_a_shop_without_premium_emoji_gets_glyphs_everywhere_in_the_poll(): void
    {
        $out = $this->poll($this->shop(enabled: false), [
            'question' => 'سؤال '.self::TAG,
            'description' => 'توضیح '.self::TAG,
            'options' => [['text' => self::TAG.' آره', 'text_parse_mode' => 'HTML'], ['text' => 'نه']],
        ]);

        $this->assertSame('سؤال 🔥', $out['question']);
        $this->assertSame('توضیح 🔥', $out['description']);
        $this->assertSame('🔥 آره', $out['options'][0]['text']);
    }

    public function test_a_channel_poll_follows_the_shops_channel_rule(): void
    {
        $params = ['question' => 'سؤال '.self::TAG, 'options' => [['text' => 'آره'], ['text' => 'نه']]];

        $this->assertSame('سؤال 🔥', $this->poll($this->shop(channel: false), $params, channel: true)['question']);
        $this->assertSame('سؤال '.self::TAG, $this->poll($this->shop(channel: true), $params, channel: true)['question']);
    }

    public function test_description_outside_a_poll_is_still_plain(): void
    {
        $tenant = $this->shop();
        $out = PremiumEmoji::normalizeRequest(['json' => [
            'title' => 'شارژ', 'description' => 'شارژ کیف پول '.self::TAG, 'payload' => 'x', 'currency' => 'XTR', 'prices' => [],
        ]], 'sendInvoice', $tenant)['json'];

        $this->assertSame('شارژ کیف پول 🔥', $out['description']);
        $this->assertArrayNotHasKey('description_parse_mode', $out);
    }
}
