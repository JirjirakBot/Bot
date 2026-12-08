<?php

namespace Tests\Unit;

use App\Models\Tenant;
use App\Support\WelcomePhoto;
use PHPUnit\Framework\TestCase;

class WelcomePhotoTest extends TestCase
{
    public function test_the_caption_limit_counts_what_the_reader_sees(): void
    {
        $this->assertTrue(WelcomePhoto::fitsCaption(str_repeat('a', 1024)));
        $this->assertFalse(WelcomePhoto::fitsCaption(str_repeat('a', 1025)));

        // A premium-emoji tag is ~40 characters of markup that arrives as one glyph.
        $tag = '<tg-emoji emoji-id="5368324170671202286">🔥</tg-emoji>';
        $this->assertTrue(WelcomePhoto::fitsCaption(str_repeat('a', 1020).$tag));
    }

    public function test_an_unset_or_blank_photo_is_none(): void
    {
        $tenant = new Tenant;
        $tenant->branding = [];
        $this->assertNull(WelcomePhoto::of($tenant));

        $tenant->branding = [WelcomePhoto::KEY => '  '];
        $this->assertNull(WelcomePhoto::of($tenant));

        $tenant->branding = [WelcomePhoto::KEY => 'FILE'];
        $this->assertSame('FILE', WelcomePhoto::of($tenant));
    }
}
