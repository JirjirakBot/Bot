<?php

namespace Tests\Unit;

use App\Support\HelpEntries;
use PHPUnit\Framework\TestCase;

/** The pure helpers behind FAQ categories and app cards: which category, which order, which colour. */
class HelpEntriesOrderTest extends TestCase
{
    private const CATS = [['id' => 'hcat01', 'name' => 'الف'], ['id' => 'hcat02', 'name' => 'ب']];

    public function test_a_question_is_in_its_category_only_while_that_category_exists(): void
    {
        $this->assertSame('hcat02', HelpEntries::categoryOf(['cat' => 'hcat02'], self::CATS));
        $this->assertSame(HelpEntries::NONE, HelpEntries::categoryOf(['q' => 'legacy'], self::CATS), 'written before categories');
        $this->assertSame(HelpEntries::NONE, HelpEntries::categoryOf(['cat' => 'hgone1'], self::CATS), 'its category was deleted');
    }

    public function test_moving_swaps_with_the_neighbour_and_stops_at_the_edges(): void
    {
        $list = [['id' => 'ha0001'], ['id' => 'hb0002'], ['id' => 'hc0003']];

        $this->assertSame(['hb0002', 'ha0001', 'hc0003'], array_column(HelpEntries::move($list, 'hb0002', 'up'), 'id'));
        $this->assertSame(['ha0001', 'hc0003', 'hb0002'], array_column(HelpEntries::move($list, 'hb0002', 'down'), 'id'));
        $this->assertSame($list, HelpEntries::move($list, 'ha0001', 'up'), 'the first cannot go higher');
        $this->assertSame($list, HelpEntries::move($list, 'hc0003', 'down'));
        $this->assertSame($list, HelpEntries::move($list, 'hzzzz9', 'up'), 'an id that is not there moves nothing');
    }

    public function test_apps_group_by_platform_keeping_the_admins_order_inside_a_group(): void
    {
        $apps = [
            ['name' => 'legacy'],
            ['name' => 'win', 'platform' => 'windows'],
            ['name' => 'ng', 'platform' => 'android'],
            ['name' => 'hiddify', 'platform' => 'android'],
            ['name' => 'bogus', 'platform' => 'symbian'],
        ];

        $this->assertSame(['ng', 'hiddify', 'win', 'legacy', 'bogus'], array_column(HelpEntries::byPlatform($apps), 'name'));
        $this->assertSame('other', HelpEntries::platformOf(['platform' => 'symbian']));
    }

    public function test_a_colour_is_a_telegram_style_or_nothing(): void
    {
        $this->assertSame('success', HelpEntries::style(['color' => 'success']));
        $this->assertNull(HelpEntries::style(['color' => '']));
        $this->assertNull(HelpEntries::style(['color' => 'warning']), 'a style Telegram ignores is not passed on');
        $this->assertNull(HelpEntries::style([]));
    }
}
