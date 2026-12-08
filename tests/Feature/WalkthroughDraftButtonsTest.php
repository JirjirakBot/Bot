<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\BroadcastButton;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Walkthrough — «🔘 دکمه‌های زیر پیام» on a composed broadcast: ➕ a menu button and a link button
 * (label → url → placement), fill it to the cap with long and premium-emoji labels, move rows,
 * 🗑 one, clear all — with cancel and back at each typed step, and the draft kept through all of it.
 */
class WalkthroughDraftButtonsTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 7701;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'walkbc', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:T', 'bot_username' => 'walkbcbot', 'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        for ($i = 0; $i < 5; $i++) {
            BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 80000 + $i, 'first_name' => 'U'.$i]);
        }
    }

    private function owner(): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::OWNER)->first();
    }

    private function compose(): void
    {
        $this->tap($this->tenant, 'admin:broadcast', self::OWNER);
        $this->tap($this->tenant, 'bcseg:all', self::OWNER);
        $this->say($this->tenant, str_repeat('اطلاعیهٔ مهم <b>& ', 200), self::OWNER);
        $this->assertNotEmpty($this->owner()->meta['pending_broadcast'] ?? null);
    }

    private function draftButtons(): array
    {
        return BroadcastButton::normalizeList($this->owner()->meta['pending_broadcast']['button'] ?? null);
    }

    public function test_the_button_list_end_to_end_up_to_the_cap(): void
    {
        $this->compose();
        $owner = $this->owner();

        $this->tap($this->tenant, 'bcbutton', self::OWNER);
        $this->assertButton('bcbtnadd', 'the list has its ➕');
        $this->assertButton('bcpreview');

        // Link button: cancel at the label and at the url step both land on the list, draft intact.
        foreach (['label', 'url'] as $at) {
            $this->tap($this->tenant, 'bcbtnadd', self::OWNER);
            $this->tap($this->tenant, 'bcbtnurl', self::OWNER);
            $this->assertArmed($owner, 'bcbtnlabel');
            if ($at === 'url') {
                $this->say($this->tenant, 'کانال ما', self::OWNER);
                $this->assertArmed($owner, 'bcbtnurl');
            }
            $this->cancelWizard($this->tenant, self::OWNER);
            $this->assertNoWizard($owner);
            $this->assertButton('bcbtnadd', "cancel at the {$at} step returns to the button list");
            $this->assertNotEmpty($owner->fresh()->meta['pending_broadcast'] ?? null, 'the composed message survives');
        }

        // The two link steps offer only ❌ (no trail): a stale «◀️ مرحله قبل» from an earlier screen
        // leaves the same way a cancel does — to the list, with the composed message kept.
        $this->tap($this->tenant, 'bcbtnadd', self::OWNER);
        $this->tap($this->tenant, 'bcbtnurl', self::OWNER);
        $this->say($this->tenant, 'کانال', self::OWNER);
        $this->assertSame(['cancel'], $this->callbacks());
        $this->tap($this->tenant, 'wizback', self::OWNER);
        $this->assertNoWizard($owner);
        $this->assertButton('bcbtnadd');
        $this->assertNotEmpty($owner->fresh()->meta['pending_broadcast'] ?? null);
        $this->tap($this->tenant, 'bcbtnadd', self::OWNER);
        $this->tap($this->tenant, 'bcbtnurl', self::OWNER);

        // Bad label and url.
        $this->say($this->tenant, '   ', self::OWNER);
        $this->assertArmed($owner, 'bcbtnlabel');
        $this->sayPremium($this->tenant, str_repeat('کانال رسمی ما ', 10).'<b>&', self::OWNER);
        $this->assertArmed($owner, 'bcbtnurl');
        foreach (['', 'not a url', 'javascript:alert(1)', 'http://', '<b>&', '🙂', 'ftp://x.y'] as $bad) {
            $this->say($this->tenant, $bad, self::OWNER);
            $this->assertArmed($owner, 'bcbtnurl', "«{$bad}» accepted as a url");
        }
        $this->say($this->tenant, '@my_channel', self::OWNER);
        $this->assertCount(1, $this->draftButtons(), 'the first button needs no placement question');
        $this->tap($this->tenant, 'bcbtnplace:new', self::OWNER); // a stale placement: not a second copy
        $this->assertCount(1, $this->draftButtons());

        // One menu button, then long-labelled link buttons, up to the cap. The same menu button a
        // second time is refused rather than doubled.
        $this->tap($this->tenant, 'bcbtnadd', self::OWNER);
        $pick = $this->assertButtonLike('/^bcbtn:/');
        $this->tap($this->tenant, $pick, self::OWNER);
        $this->tap($this->tenant, 'bcbtnplace:same', self::OWNER);
        $this->tap($this->tenant, 'bcbtnadd', self::OWNER);
        $this->tap($this->tenant, $pick, self::OWNER);
        $this->assertStringContainsString('دوباره اضافه نشد', $this->alerts());
        for ($i = 0; count($this->draftButtons()) < BroadcastButton::MAX_BUTTONS; $i++) {
            $this->assertLessThan(20, $i, 'the cap is reachable: '.$this->everything());
            $this->tap($this->tenant, 'bcbtnadd', self::OWNER);
            $this->tap($this->tenant, 'bcbtnurl', self::OWNER);
            $this->sayPremium($this->tenant, str_repeat('دکمهٔ خیلی بلند ', 5).$i, self::OWNER, (string) (5368324170671202286 + $i));
            $this->say($this->tenant, "https://example.com/{$i}?a=1&b=<2>", self::OWNER);
            if (in_array('bcbtnplace:same', $this->callbacks(), true)) {
                $this->tap($this->tenant, 'bcbtnplace:'.($i % 2 ? 'new' : 'same'), self::OWNER);
            }
        }
        $this->tap($this->tenant, 'bcbutton', self::OWNER);
        $this->tap($this->tenant, 'bcbtnadd', self::OWNER);
        $this->assertStringContainsString('سقف', $this->alerts().$this->everything());
        $this->assertCount(BroadcastButton::MAX_BUTTONS, $this->draftButtons());

        // Move a row, delete one, a stale 🗑 for the deleted one does nothing else.
        $this->tap($this->tenant, 'bcbutton', self::OWNER);
        $row = $this->assertButtonLike('/^bcbtnrow:/');
        $this->tap($this->tenant, $row, self::OWNER);
        $rm = $this->assertButtonLike('/^bcbtnrm:/');
        $this->tap($this->tenant, $rm, self::OWNER);
        $this->assertCount(BroadcastButton::MAX_BUTTONS - 1, $this->draftButtons());
        $this->tap($this->tenant, $rm, self::OWNER);
        $this->assertCount(BroadcastButton::MAX_BUTTONS - 1, $this->draftButtons());

        // The preview with ten buttons under a long message.
        $this->tap($this->tenant, 'bcpreview', self::OWNER);
        $this->tap($this->tenant, 'bctest', self::OWNER);

        // Clear all.
        $this->tap($this->tenant, 'bcbutton', self::OWNER);
        $this->tap($this->tenant, 'bcbtnnone', self::OWNER);
        $this->assertSame([], $this->draftButtons());
        $this->assertNotEmpty($owner->fresh()->meta['pending_broadcast'] ?? null);

        // Stale placement after everything: nothing appears from nowhere.
        $this->tap($this->tenant, 'bcbtnplace:same', self::OWNER);
        $this->assertSame([], $this->draftButtons());
    }

    public function test_the_button_screens_without_a_draft_say_so(): void
    {
        foreach (['bcbutton', 'bcbtnadd', 'bcbtnurl', 'bcbtn:buy', 'bcbtnplace:new', 'bcbtnrm:0', 'bcbtnrow:0', 'bcbtnnone', 'bcpreview',
            'cpbutton', 'cpbtnadd', 'cpbtnurl', 'cpbtnplace:new', 'cpbtnrm:0', 'cpbtnrow:0'] as $cb) {
            $this->tap($this->tenant, $cb, self::OWNER);
        }
        $this->assertArmed($this->owner(), null);
    }
}
