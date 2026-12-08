<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The mini-app's ticket composer, pinned at the source.
 *
 * The composer is JavaScript inside the blade and there is no browser in this suite, so these read
 * the script the way MiniAppUiTest does: they cannot prove a tap works, but they do stop the parts
 * that are easy to lose in a redesign — a picker wired to one box and not the other, or a «quick»
 * emoji library pulled in from a CDN — from going unnoticed.
 */
class MiniAppTicketComposerTest extends TestCase
{
    private function source(): string
    {
        return file_get_contents(resource_path('js/miniapp-v2/flow-support.js'));
    }

    public function test_the_emoji_picker_is_built_in_and_loads_nothing_from_outside(): void
    {
        $js = $this->source();

        // The picker is the design system's own EmojiPanel component; no emoji library is fetched.
        $this->assertStringContainsString('C.EmojiPanel(', $js);
        // (t.me links in this file are links the customer taps, never something the page loads.)
        $this->assertDoesNotMatchRegularExpression('#createElement\\(.script.\\)|src="https?://|import\\(|<link[^>]+href="https?://#', $js, 'the ticket flow loads something from an outside origin');

        // The only external script is Telegram's own SDK, served from our host first (customers behind
        // an MTProto proxy cannot reach telegram.org); telegram.org is only its fallback.
        $blade = file_get_contents(resource_path('views/miniapp.blade.php'));
        preg_match_all('/<script[^>]+src="([^"]+)"/', $blade, $scripts);
        $external = array_values(array_filter($scripts[1], fn (string $src) => ! str_starts_with($src, '/') && ! str_contains($src, '{{')));
        $this->assertLessThanOrEqual(1, count($external));
        foreach ($external as $src) {
            $this->assertSame('https://telegram.org/js/telegram-web-app.js', $src);
        }
    }

    public function test_both_message_boxes_have_the_picker(): void
    {
        $js = $this->source();

        // The thread's composer (smile key, panel #tk-emo) and the «تیکت جدید» page (nt-emoji, #nt-emo).
        $this->assertStringContainsString('id="tk-emo"', $js);
        $this->assertStringContainsString('id="nt-emo"', $js);
        $this->assertStringContainsString("JK.act_('nt-emoji')", $js);
        // One key handler serves both boxes: it inserts into whichever of the two is on screen.
        $this->assertStringContainsString("document.getElementById('tk-msg') || document.getElementById('nt-body')", $js);
    }

    /** At the caret, not appended — and without stealing focus, which folds a phone's keyboard. */
    public function test_an_emoji_goes_in_at_the_caret_without_blurring_the_box(): void
    {
        $js = $this->source();

        $this->assertMatchesRegularExpression('/function insertAtCaret\(ta, text\) \{.*selectionStart.*selectionEnd/s', $js);
        $this->assertMatchesRegularExpression("/addEventListener\('pointerdown', \(ev\) => \{ if \(ev\.target\.closest[^}]*c-EmojiPanel[^}]*ev\.preventDefault\(\)/", $js);
    }

    /** ✏️ only where the SERVER said the message is still editable, and «ویرایش شد» on every edited one. */
    public function test_the_thread_offers_edit_only_where_the_server_allows_it(): void
    {
        $js = $this->source();

        $this->assertStringContainsString("if (mine && m.editable && !T.closedReason) items.push(C.ListItem({ Title: 'ویرایش پیام'", $js);
        $this->assertStringContainsString("m.edited ? fmt.sep + 'ویرایش شد'", $js);
        $this->assertStringContainsString("JK.api('ticketEdit', { message: id, body: v })", $js);
    }

    /**
     * The open thread polls — and ONLY while it is open and the app is on screen, backing off on
     * errors. A poll that outlives its thread is a battery and a rate budget spent on nobody.
     */
    public function test_the_thread_polls_only_while_open_and_visible_and_backs_off(): void
    {
        $js = $this->source();

        $this->assertStringContainsString("JK.api('ticketPoll', { id: id, after_id: T.after, since: T.since }", $js);
        $this->assertStringContainsString("document.visibilityState !== 'visible'", $js);
        $this->assertStringContainsString("document.addEventListener('visibilitychange'", $js);
        $this->assertStringContainsString("!host || host.getAttribute('data-ticket') !== String(id)", $js, 'a poll keeps running after its thread left the screen');
        $this->assertStringContainsString('Math.min(MAX, EVERY * Math.pow(2, LIVE.fails))', $js);
        // The staff-typing indicator is the component's own default text.
        $this->assertStringContainsString('C.ChatTyping(', $js);
    }

    /** The keys are tap targets like any other: 44px tall (the generated EmojiPanel key and composer buttons). */
    public function test_the_emoji_keys_meet_the_touch_target_floor(): void
    {
        $css = file_get_contents(resource_path('css/miniapp-components.css'));

        preg_match('/class="c-EmojiPanel [^"]*"/', file_get_contents(resource_path('js/miniapp-v2/components.js')), $panel);
        $this->assertNotEmpty($panel, 'EmojiPanel is not generated');
        // The key is the panel's second-level frame: its generated rule carries the 44px size.
        preg_match('/<div class="(j\w+) j5"><div class="(j\w+) je">/', file_get_contents(resource_path('js/miniapp-v2/components.js')), $keys);
        $this->assertNotEmpty($keys, 'the key frame changed; fix this guard');
        $this->assertMatchesRegularExpression('/\.je\{[^}]*height:44px;width:44px/', $css, 'the composer buttons / emoji keys are under 44px');
        $this->assertMatchesRegularExpression('/\.'.$keys[2].'\b/', $css);
    }
}
