<?php

namespace Tests\Unit;

use App\Support\PremiumEmoji;
use PHPUnit\Framework\TestCase;

/**
 * PremiumEmoji::truncate at its edges — the clamp now used by FAQ questions/answers, app names,
 * broadcast button labels and the help keyboard.
 *
 * A tag counts as the glyph a reader sees; the cut stops before a tag rather than inside it, and a
 * tag that ends exactly on the limit is kept.
 */
class PremiumEmojiTruncateTest extends TestCase
{
    private const TAG = '<tg-emoji emoji-id="5368324170671202286">👍</tg-emoji>';

    public function test_a_tag_that_ends_exactly_on_the_limit_is_kept(): void
    {
        $this->assertSame('abcd'.self::TAG, PremiumEmoji::truncate('abcd'.self::TAG.'efg', 5));
    }

    public function test_a_tag_one_past_the_limit_is_dropped_whole(): void
    {
        $this->assertSame('abcde', PremiumEmoji::truncate('abcde'.self::TAG.'f', 5));
    }

    public function test_text_after_a_tag_fills_the_remaining_room(): void
    {
        $this->assertSame('ab'.self::TAG.'cd', PremiumEmoji::truncate('ab'.self::TAG.'cdef', 5));
    }

    public function test_two_tags_back_to_back_count_one_each(): void
    {
        $this->assertSame(self::TAG.self::TAG, PremiumEmoji::truncate(self::TAG.self::TAG.self::TAG, 2));
    }

    public function test_a_string_within_the_limit_comes_back_unchanged(): void
    {
        $text = 'سؤال '.self::TAG.' متداول';

        $this->assertSame($text, PremiumEmoji::truncate($text, mb_strlen(PremiumEmoji::strip($text))));
    }

    public function test_the_result_never_holds_half_a_tag_at_any_limit(): void
    {
        $text = 'خرید '.self::TAG.' سرویس '.self::TAG;

        for ($limit = 0; $limit <= 20; $limit++) {
            $cut = PremiumEmoji::truncate($text, $limit);
            $this->assertSame(substr_count($cut, '<tg-emoji'), substr_count($cut, '</tg-emoji>'), "limit {$limit}");
            $this->assertLessThanOrEqual($limit, mb_strlen(PremiumEmoji::strip($cut)), "limit {$limit}: what the reader sees fits");
        }
    }

    public function test_plain_text_is_cut_by_characters_not_bytes(): void
    {
        $this->assertSame('سلام', PremiumEmoji::truncate('سلام دنیا', 4));
    }
}
