<?php

namespace Tests\Unit;

use App\Models\Panel;
use App\Support\PanelDisplay;
use PHPUnit\Framework\TestCase;

class PanelDisplayTest extends TestCase
{
    public function test_one_emoji_of_any_kind_is_accepted_and_words_are_not(): void
    {
        foreach (['🇩🇪', '⚡️', '👨‍👩‍👧', '<tg-emoji emoji-id="5368324170671202286">🔥</tg-emoji>', ':fire:'] as $ok) {
            $this->assertTrue(PanelDisplay::validEmoji($ok), "«{$ok}» should be accepted");
        }
        foreach (['', 'VIP', '🔥 fast', 'آلمان', '🔥🔥🔥🔥🔥🔥🔥🔥🔥'] as $bad) {
            $this->assertFalse(PanelDisplay::validEmoji($bad), "«{$bad}» should be refused");
        }
    }

    public function test_the_label_and_style_fall_back_to_the_defaults(): void
    {
        $panel = new Panel;
        $panel->name = 'Germany';
        $panel->meta = [];
        $this->assertSame('🖥 Germany', PanelDisplay::label($panel));
        $this->assertNull(PanelDisplay::style($panel));

        $panel->meta = ['display_emoji' => '🇩🇪', 'display_color' => 'primary'];
        $this->assertSame('🇩🇪 Germany', PanelDisplay::label($panel));
        $this->assertSame('primary', PanelDisplay::style($panel));

        $panel->meta = ['display_color' => 'rainbow'];
        $this->assertNull(PanelDisplay::style($panel), 'an unknown colour is no colour');
    }

    public function test_a_premium_emoji_in_the_name_is_never_cut_through(): void
    {
        // The reported button: 🖥 + «مولتی تانل » + the tag came to exactly 60 at `</tg`, and the
        // customer read `<tg-emoji emoji-id="…">🇦🇿</tg` on the buy list.
        $panel = new Panel;
        $panel->name = 'مولتی تانل <tg-emoji emoji-id="5224426544163728284">🇦🇿</tg-emoji>';
        $panel->meta = [];

        $this->assertSame('🖥 '.$panel->name, PanelDisplay::label($panel, 60), 'a tag counts as its one glyph');

        $panel->name = str_repeat('ا', 58).' <tg-emoji emoji-id="5224426544163728284">🇦🇿</tg-emoji>';
        $label = PanelDisplay::label($panel, 60);
        $this->assertStringNotContainsString('<tg-emoji', $label, 'no room for the emoji: dropped whole, not clipped');
        $this->assertStringNotContainsString('</tg', $label);
    }
}
