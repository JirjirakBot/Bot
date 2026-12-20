<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\CustomMenuButtons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Walkthrough — «🔗 لینک‌های میان‌بر» with a full menu of the shop's own buttons, every link opened as
 * a customer would open it, and the help section's FAQ/app wizards with premium emoji in them, seen
 * from both sides.
 */
class WalkthroughMenuAndHelpTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 7801;

    private const CUSTOMER = 7802;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'walkmenu', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:T', 'bot_username' => 'a_very_long_shop_bot_username_x_bot', 'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);
    }

    private function owner(): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::OWNER)->first();
    }

    public function test_shortcut_links_for_a_full_menu_and_each_one_opens(): void
    {
        for ($i = 0; $i < CustomMenuButtons::MAX; $i++) {
            CustomMenuButtons::add(
                $this->tenant->fresh(),
                '<tg-emoji emoji-id="53683241706712022'.$i.'">🔥</tg-emoji> '.mb_substr(str_repeat('دکمهٔ <b>& ', 6), 0, 36),
                $i % 2 ? 'url' : 'text',
                $i % 2 ? 'https://example.com/'.$i : str_repeat('متن پیام <i>& ', 30),
            );
        }

        $this->tap($this->tenant, 'admin:menulayout', self::OWNER);
        $this->assertButton('mlshortcuts');
        $this->tap($this->tenant, 'mlshortcuts', self::OWNER);
        $this->assertButton('cbtnadd', 'the list has its ➕');
        $this->assertButton('admin:menulayout');
        preg_match_all('#start=(menu_[A-Za-z0-9_-]+)#', $this->screenText(), $m);
        $this->assertGreaterThanOrEqual(10 + CustomMenuButtons::MAX, count($m[1]));

        // Every link, opened by a customer: no crash, never a raw error, always somewhere to go.
        foreach (array_unique($m[1]) as $payload) {
            $this->assertLessThanOrEqual(64, strlen($payload));
            $this->say($this->tenant, '/start '.$payload, self::CUSTOMER);
            $this->assertNotNull($this->screen(), "«{$payload}» drew nothing");
        }
        $this->say($this->tenant, '/start menu_nonexistent', self::CUSTOMER);
        $this->assertNotNull($this->screen());

        // A customer cannot open the admin list.
        $this->tap($this->tenant, 'mlshortcuts', self::CUSTOMER);
        $this->assertStringNotContainsString('start=menu_', $this->everything());
    }

    public function test_faq_and_app_wizards_with_premium_emoji(): void
    {
        $owner = $this->owner();
        $this->tap($this->tenant, 'admin:help', self::OWNER);
        $this->assertButton('hfaqadd');
        $this->assertButton('happadd');

        // FAQ: cancel at each step, back from the answer, then a premium question and a long answer.
        $this->tap($this->tenant, 'hfaqadd', self::OWNER);
        $this->cancelWizard($this->tenant, self::OWNER);
        $this->assertNoWizard($owner);
        $this->assertButton('hfaqadd');
        $this->tap($this->tenant, 'hfaqadd', self::OWNER);
        $this->sayPremium($this->tenant, str_repeat('چطور وصل شوم <b>& ', 10), self::OWNER);
        $this->assertArmed($owner, 'faqa');
        $this->tap($this->tenant, 'wizback', self::OWNER);
        $this->assertArmed($owner, 'faqq');
        $this->sayPremium($this->tenant, 'چطور وصل شوم؟ <b>&', self::OWNER);
        $this->cancelWizard($this->tenant, self::OWNER);
        $this->assertNoWizard($owner);
        $this->assertSame([], $this->tenant->fresh()->branding['faqs'] ?? []);

        for ($n = 0; $n < 12; $n++) {
            $this->tap($this->tenant, 'hfaqadd', self::OWNER);
            $this->sayPremium($this->tenant, "سؤال {$n} ".str_repeat('خیلی بلند <b>& ', 12), self::OWNER);
            $this->sayPremium($this->tenant, str_repeat('پاسخ کامل <i>& ', 150), self::OWNER);
        }
        $this->assertCount(12, $this->tenant->fresh()->branding['faqs']);

        // App: name then url; a bad url is asked again.
        $this->tap($this->tenant, 'happadd', self::OWNER);
        $this->sayPremium($this->tenant, str_repeat('اپلیکیشن <b>& ', 8), self::OWNER);
        foreach (['', 'not a url', '<b>&'] as $bad) {
            $this->say($this->tenant, $bad, self::OWNER);
            $this->assertArmed($owner, 'appurl', "«{$bad}» accepted as an app url");
        }
        $this->say($this->tenant, 'https://play.google.com/store/apps/details?id=x&hl=fa', self::OWNER);
        $this->assertNoWizard($owner);

        // Both sides render; every entry is addressed by its own id.
        $this->tap($this->tenant, 'admin:help', self::OWNER);
        $ids = array_column($this->tenant->fresh()->branding['faqs'], 'id');
        $this->assertCount(12, array_unique($ids));
        $this->assertButton("faqdelask:{$ids[0]}");
        $this->tap($this->tenant, "faqedit:{$ids[0]}", self::OWNER);
        $this->cancelWizard($this->tenant, self::OWNER);
        $this->tap($this->tenant, 'menu:help', self::CUSTOMER);
        $this->assertButton("faq:{$ids[0]}");
        $this->tap($this->tenant, "faq:{$ids[0]}", self::CUSTOMER);
        $this->tap($this->tenant, 'faq:99', self::CUSTOMER);
        $this->tap($this->tenant, 'faq:hzzzz9', self::CUSTOMER);

        // 🗑 asks; stale confirm after delete is harmless.
        $this->tap($this->tenant, "faqdelask:{$ids[11]}", self::OWNER);
        $this->assertButton("faqdel:{$ids[11]}");
        $this->tap($this->tenant, "faqdel:{$ids[11]}", self::OWNER);
        $this->tap($this->tenant, "faqdel:{$ids[11]}", self::OWNER);
        $this->assertStringContainsString('دیگر آن‌جا نیست', $this->alerts());
        $this->assertCount(11, $this->tenant->fresh()->branding['faqs']);
    }

    // ── a long help section, paged ──────────────────────────────────────

    /**
     * 60 questions — every third one written before ids existed — and 45 apps, 5 of them with no
     * link: 210 admin buttons and 100 customer ones, both past Telegram's hundred.
     */
    private function bigHelp(): void
    {
        $faqs = [];
        for ($i = 0; $i < 60; $i++) {
            $faqs[] = ['q' => "سؤال {$i} <b>&", 'a' => "پاسخ {$i}"] + ($i % 3 === 0 ? [] : ['id' => 'h'.str_pad(base_convert((string) $i, 10, 36), 5, '0', STR_PAD_LEFT)]);
        }
        $apps = [];
        for ($i = 0; $i < 45; $i++) {
            $apps[] = ['name' => "اپ {$i}", 'url' => $i % 9 === 4 ? '' : "https://example.com/app{$i}"];
        }
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['faqs' => $faqs, 'apps' => $apps])]);
    }

    public function test_the_admin_help_list_is_paged_with_the_add_buttons_on_every_page(): void
    {
        $this->bigHelp();

        $this->tap($this->tenant, 'admin:help', self::OWNER);
        $this->assertButton('hadmpg:1');
        $this->assertStringContainsString('سؤال‌های متداول: 60', $this->screenText(), 'the counts are of the whole list');
        $this->assertStringContainsString('صفحه ۱ از ۱۱', $this->screenText());

        $edits = [];
        for ($page = 0; $page < 11; $page++) {
            $this->tap($this->tenant, "hadmpg:{$page}", self::OWNER);
            $this->assertButton('hfaqadd', "page {$page} has its ➕");
            $this->assertButton('happadd', "page {$page} has its ➕");
            foreach ($this->callbacks() as $cb) {
                // A question opens its edit, an app its card (name and link, platform, colour, order).
                if (preg_match('/^(faq)edit:(h[a-z0-9]{5})$/', $cb, $m) || preg_match('/^(app)card:(h[a-z0-9]{5})$/', $cb, $m)) {
                    $edits[] = $m[1].':'.$m[2];
                    $this->assertButton("{$m[1]}delask:{$m[2]}");
                }
            }
        }
        $branding = $this->tenant->fresh()->branding;
        $this->assertSame(
            [...array_map(fn ($f) => 'faq:'.$f['id'], $branding['faqs']), ...array_map(fn ($a) => 'app:'.$a['id'], $branding['apps'])],
            $edits,
            'every entry once, questions then apps, by its id',
        );
        $this->tap($this->tenant, 'hadmpg:99', self::OWNER);
        $this->assertButton('appcard:'.$branding['apps'][44]['id'], 'past the end is the last page');

        // Deleting from page 4 (entries 30–39) comes back to page 4; the confirm's ❌ does too.
        $victim = $branding['faqs'][33]['id'];
        $this->tap($this->tenant, "faqdelask:{$victim}", self::OWNER);
        $this->assertButton('hadmpg:3');
        $this->tap($this->tenant, "faqdel:{$victim}", self::OWNER);
        $this->assertButton('faqedit:'.$branding['faqs'][34]['id']);
        $this->assertNotContains("faqedit:{$victim}", $this->callbacks());
        $this->assertCount(59, $this->tenant->fresh()->branding['faqs']);

        // An app, too: the list counts the questions before it.
        $app = $branding['apps'][20]['id'];                  // entry 59 + 20 = 79 → page 8
        $this->tap($this->tenant, "appdelask:{$app}", self::OWNER);
        $this->assertButton('hadmpg:7');
        $this->tap($this->tenant, "appdel:{$app}", self::OWNER);
        $this->assertButton('appcard:'.$branding['apps'][21]['id']);

        // A first-page entry's ❌ goes to the list's own door.
        $this->tap($this->tenant, 'faqdelask:'.$branding['faqs'][0]['id'], self::OWNER);
        $this->assertButton('admin:help');

        // Not for a customer.
        $this->tap($this->tenant, 'hadmpg:1', self::CUSTOMER);
        $this->assertNotContains('hfaqadd', $this->callbacks());
    }

    public function test_the_customer_help_screen_is_paged_and_a_question_returns_to_its_page(): void
    {
        $this->bigHelp();

        $this->tap($this->tenant, 'menu:help', self::CUSTOMER);
        $this->assertButton('helppg:1');
        $this->assertButton('menu:main');

        $faqs = [];
        $urls = [];
        for ($page = 0; $page < 10; $page++) {
            $this->tap($this->tenant, "helppg:{$page}", self::CUSTOMER);
            $this->assertButton('menu:main', "page {$page} has its way back");
            foreach ($this->buttons() as $b) {
                if (str_starts_with((string) ($b['callback_data'] ?? ''), 'faq:')) {
                    $faqs[] = substr($b['callback_data'], 4);
                }
                if (isset($b['url'])) {
                    $urls[] = $b['url'];
                }
            }
        }
        // The customer side writes no ids: the legacy entries are still addressed by position.
        $stored = $this->tenant->fresh()->branding;
        $this->assertSame(array_map(fn ($f, $i) => $f['id'] ?? (string) $i, $stored['faqs'], array_keys($stored['faqs'])), $faqs);
        $this->assertCount(40, $urls, 'every app with a link, once');
        $this->assertCount(40, array_unique($urls));

        // A question on page 4 — by id, and a legacy one by position — comes back to page 4.
        // Each question on a message of its own: the back written into the answer, not the trail
        // of the pages walked above (see BackTrail).
        $message = 100;
        foreach ([$stored['faqs'][34]['id'], '33'] as $ref) {
            $this->tap($this->tenant, "faq:{$ref}", self::CUSTOMER, ++$message);
            $this->assertButton('helppg:3', "«{$ref}» goes back to its page");
        }
        $this->tap($this->tenant, "faq:{$stored['faqs'][1]['id']}", self::CUSTOMER, ++$message);
        $this->assertButton('menu:help', 'and a first-page one to the help itself');
    }

    public function test_the_bottom_menu_carries_the_first_help_page_only(): void
    {
        $this->bigHelp();
        $this->tenant->update(['branding' => array_merge($this->tenant->fresh()->branding, ['reply_menu' => ['enabled' => true]])]);

        $this->say($this->tenant, '📚 راهنما', self::CUSTOMER);

        $keyboard = [];
        foreach ($this->calls as $call) {
            foreach ($call['params']['reply_markup']['keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    $keyboard[] = (string) ($button['text'] ?? $button);
                }
            }
        }
        $questions = array_values(array_filter($keyboard, fn ($l) => str_contains($l, 'سؤال')));
        $this->assertCount(10, $questions, implode(' | ', $keyboard));
        $this->assertStringContainsString('سؤال 0 ', $questions[0]);
        $this->assertStringContainsString('سؤال 9 ', $questions[9]);

        // The inline pager is still there to reach the rest, and the next page's questions work.
        $this->assertButton('helppg:1');
        $this->tap($this->tenant, 'helppg:1', self::CUSTOMER);
        $this->assertButton('faq:12', 'a legacy question on page 2, by position');
    }
}
