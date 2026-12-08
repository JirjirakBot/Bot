<?php

namespace Tests\Unit;

use App\Support\ButtonGrid;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class ButtonGridTest extends TestCase
{
    /** @return list<InlineKeyboardButton> */
    private static function buttons(int $n, string $label = '🇩🇪 آلمان'): array
    {
        return array_map(fn ($i) => InlineKeyboardButton::make($label.' '.$i, callback_data: "loc:{$i}"), range(1, $n));
    }

    public function test_a_long_list_of_short_names_goes_two_by_two(): void
    {
        $kb = ButtonGrid::addTo(InlineKeyboardMarkup::make(), self::buttons(7));

        $this->assertSame([2, 2, 2, 1], array_map('count', $kb->inline_keyboard));
    }

    public function test_a_short_list_stays_one_per_row(): void
    {
        $kb = ButtonGrid::addTo(InlineKeyboardMarkup::make(), self::buttons(5));

        $this->assertSame([1, 1, 1, 1, 1], array_map('count', $kb->inline_keyboard));
    }

    public function test_one_long_name_keeps_the_whole_list_in_one_column(): void
    {
        $buttons = self::buttons(8);
        $buttons[3] = InlineKeyboardButton::make('🇩🇪 آلمان · سرور ویژهٔ گیمینگ با پینگ پایین', callback_data: 'loc:x');

        $this->assertCount(8, ButtonGrid::addTo(InlineKeyboardMarkup::make(), $buttons)->inline_keyboard);
    }
}
