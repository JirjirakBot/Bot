<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Kernel\BackTrail;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\AbandonedCheckoutSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * «🔙» returns to the screen the tap came from, not to the screen's fixed parent.
 *
 * The case that was reported: page 2 of «🎛 مدیریت قابلیت‌ها», a feature's «⚙️» settings, «🔙» —
 * and the seller was in «امکانات و تحویل», then in the admin root. See BackTrail.
 */
class BackTrailTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 7001;

    private const CUSTOMER = 7002;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        // BackTrail never throws into a screen: it reports and sends the request untouched. So a
        // fault in it is silent unless something reported fails the test.
        Exceptions::fake();
        $this->tenant = Tenant::create([
            'slug' => 'trail', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:TRAIL', 'bot_username' => 'trailbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust']);
    }

    protected function tearDown(): void
    {
        Exceptions::assertNothingReported();
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function go(string $data, int $message = 1): void
    {
        $this->tap($this->tenant, $data, self::OWNER, $message);
    }

    /** The callback of the screen's «🔙», or null. */
    private function backOnScreen(): ?string
    {
        foreach ($this->buttons() as $b) {
            if (str_starts_with(ltrim((string) ($b['text'] ?? '')), '🔙')) {
                return $b['callback_data'] ?? null;
            }
        }

        return null;
    }

    /** A hub settings button («… ⚙️») on the screen whose fixed back does not lead to the hub. */
    private function hubSettingsButton(): string
    {
        foreach ($this->buttons() as $b) {
            if (str_ends_with((string) ($b['text'] ?? ''), '⚙️') && ! str_starts_with((string) ($b['callback_data'] ?? ''), 'fh')) {
                return (string) $b['callback_data'];
            }
        }
        $this->fail('no settings button on the hub page');
    }

    public function test_a_setting_opened_from_page_two_of_the_feature_board_goes_back_to_page_two(): void
    {
        $this->go('admin:menu');
        $this->go('admin:featurehub');
        $this->go('fhpg:1');
        $page = $this->callbacks();
        $setting = $this->hubSettingsButton();

        $this->go($setting);
        $back = $this->backOnScreen();
        $this->assertNotNull($back, 'the setting has a back button');
        $this->assertStringStartsWith(BackTrail::PREFIX, $back, "{$setting} goes back along the trail");

        $this->go($back);
        $this->assertContains('fhpg:0', $this->callbacks(), 'page 2 of the board is drawn again (its «قبلی» leads to page 1)');
        $this->assertEqualsCanonicalizing(
            array_values(array_filter($page, fn ($c) => str_starts_with($c, 'fhpg:'))),
            array_values(array_filter($this->callbacks(), fn ($c) => str_starts_with($c, 'fhpg:'))),
        );
    }

    /** A setting opened from its own section keeps the back it was written with. */
    public function test_a_screen_opened_from_its_own_parent_keeps_its_back(): void
    {
        $this->go('admin:menu');
        $this->go('admin:config');
        $this->go('admin:features');
        $own = $this->backOnScreen();
        $this->assertNotNull($own);
        $this->assertStringStartsNotWith(BackTrail::PREFIX, $own);
    }

    /** Back from that setting, then back again: each step goes one screen up the path, not past it. */
    public function test_two_backs_walk_the_path_in_reverse(): void
    {
        $this->go('admin:menu');
        $this->go('admin:featurehub');
        $board = $this->callbacks();
        $setting = $this->hubSettingsButton();
        $this->go($setting);
        $this->go((string) $this->backOnScreen());

        $this->assertSame($board, $this->callbacks(), 'back on the board');
        $back = $this->backOnScreen();
        $this->assertNotNull($back);
        $this->go($back);
        $this->assertNotContains('fhpg:1', $this->callbacks(), 'and from the board to the screen before it');
    }

    /**
     * The owner's film (2026-12-21): admin menu → VPN → panels, «🔙 VPN», then «🔙 بازگشت» on VPN
     * went to the panels again, and the two kept swapping. A screen's own fixed «🔙» is a step back,
     * not a new screen opened from the one it leaves.
     */
    public function test_a_fixed_back_walks_up_the_path_instead_of_bouncing(): void
    {
        $this->go('admin:menu');
        $menu = $this->callbacks();
        $this->go('admin:vpn');
        $hub = $this->callbacks();
        $this->go('admin:panels');
        $toHub = $this->backOnScreen();
        $this->assertSame('admin:vpn', $toHub, 'the panels list keeps its own back to VPN');

        $this->go($toHub);
        $this->assertSame($hub, $this->callbacks(), 'back on the VPN hub');
        $toMenu = $this->backOnScreen();
        $this->assertNotNull($toMenu);
        $this->go($toMenu);
        $this->assertSame($menu, $this->callbacks(), 'and from VPN to the admin menu, not to the panels again');
    }

    /** The same through a rerouted back first: the trail stays one path, whichever back is tapped. */
    public function test_mixed_backs_never_loop(): void
    {
        $this->go('admin:menu');
        $menu = $this->callbacks();
        $this->go('admin:featurehub');
        $board = $this->callbacks();
        $this->go($this->hubSettingsButton());
        $this->go((string) $this->backOnScreen());
        $this->assertSame($board, $this->callbacks());
        $this->go((string) $this->backOnScreen());
        $this->assertSame($menu, $this->callbacks(), 'two backs from the setting reach the admin menu');
        $this->go('admin:vpn');
        $this->go('admin:panels');
        $this->go((string) $this->backOnScreen());
        $this->go((string) $this->backOnScreen());
        $this->assertSame($menu, $this->callbacks(), 'and so do two backs from the panels list');
    }

    /**
     * A button straight to a screen higher up the path (the admin menu from a setting, not via «🔙»)
     * cuts the trail there. Pushed as new, the menu got a back to the setting and the board opened
     * from it got a back to the menu that led to the setting again.
     */
    public function test_a_screen_higher_up_reached_directly_cuts_the_trail_there(): void
    {
        $this->go('admin:menu');
        $menu = $this->callbacks();
        $menuBack = $this->backOnScreen();
        $this->go('admin:featurehub');
        $boardBack = $this->backOnScreen();
        $this->go($this->hubSettingsButton());

        $this->go('admin:menu');
        $this->assertSame($menu, $this->callbacks());
        $this->assertSame($menuBack, $this->backOnScreen(), 'the menu keeps its own back, not one to the setting');

        $this->go('admin:featurehub');
        $this->assertSame($boardBack, $this->backOnScreen(), 'the board opened again goes back to the menu');
        $this->go((string) $this->backOnScreen());
        $this->assertSame($menu, $this->callbacks());
    }

    /**
     * A walk that began below a screen's parent (the panels list drawn first): its fixed «🔙» opens
     * the parent as a fresh walk, whose own «🔙» then goes to its fixed target — never back down.
     */
    public function test_a_parent_the_trail_never_saw_starts_a_fresh_walk(): void
    {
        $this->go('admin:menu', 9);
        $menu = $this->callbacks();

        $this->go('admin:panels', 1);
        $this->assertSame('admin:vpn', $this->backOnScreen());
        $this->go('admin:vpn', 1);
        $up = (string) $this->backOnScreen();
        $this->assertStringStartsNotWith(BackTrail::PREFIX, $up, 'nothing on the trail to reroute to');
        $this->go($up, 1);
        $this->assertSame($menu, $this->callbacks(), 'VPN goes up to the admin menu, not down to the panels');
    }

    /** A rewritten back on a message whose trail is gone still goes somewhere: the fixed target. */
    public function test_without_a_trail_the_back_goes_to_its_fixed_target(): void
    {
        $this->go('admin:features');
        $fixed = $this->backOnScreen();

        cache()->flush();
        BackTrail::reset();
        $this->go(BackTrail::PREFIX.$fixed);

        $this->go($fixed);
        $expected = $this->callbacks();
        cache()->flush();
        $this->go(BackTrail::PREFIX.$fixed);
        $this->assertSame($expected, $this->callbacks());
    }

    /** A tap on an older message starts the trail again: no back is rerouted from a stale path. */
    public function test_a_tap_on_an_older_message_does_not_reroute(): void
    {
        $this->go('admin:menu', 1);
        $this->go('admin:featurehub', 1);
        $setting = $this->hubSettingsButton();

        $this->go($setting, 2);
        $this->assertStringStartsNotWith(BackTrail::PREFIX, (string) $this->backOnScreen());
    }

    /** «↩️ بازگشت به پیش‌فرض» and friends are actions; only a «🔙» is ever rerouted. */
    public function test_only_back_buttons_are_rewritten(): void
    {
        $this->go('admin:menu');
        $this->go('admin:featurehub');
        $this->go($this->hubSettingsButton());

        foreach ($this->buttons() as $b) {
            if (str_starts_with((string) ($b['callback_data'] ?? ''), BackTrail::PREFIX)) {
                $this->assertStringStartsWith('🔙', (string) $b['text']);
            }
        }
    }

    /** Opened from the main menu, a screen's «🔙 منوی اصلی» is already the way back, and stays. */
    public function test_a_screen_opened_from_the_main_menu_keeps_its_back(): void
    {
        $message = 10;
        foreach (['menu:services', 'menu:wallet', 'menu:help'] as $screen) {
            $this->tap($this->tenant, 'menu:main', self::CUSTOMER, ++$message);
            $this->tap($this->tenant, $screen, self::CUSTOMER, $message);
            foreach ($this->buttons() as $b) {
                if (str_starts_with(ltrim((string) ($b['text'] ?? '')), '🔙')) {
                    $this->assertStringStartsNotWith(BackTrail::PREFIX, (string) $b['callback_data'], $screen);
                }
            }
        }
    }

    /**
     * The jump the seller filmed, on the customer side: «👤 حساب کاربری» → «کیف پول», whose own
     * back names the main menu. «🔙» goes back to the account, where the customer came from.
     */
    public function test_a_screen_whose_back_names_the_main_menu_returns_to_where_it_was_opened(): void
    {
        $this->tap($this->tenant, 'menu:main', self::CUSTOMER, 1);
        $doors = array_values(array_filter($this->callbacks(), fn ($c) => str_starts_with($c, 'menu:') && $c !== 'menu:main'));

        // Every screen two taps in whose own back names the main menu, like «کیف پول» under
        // «حساب کاربری»: its «🔙» must lead to the screen it was opened from.
        $checked = 0;
        $message = 100;
        foreach ($doors as $door) {
            $this->tap($this->tenant, 'menu:main', self::CUSTOMER, ++$message);
            $this->tap($this->tenant, $door, self::CUSTOMER, $message);
            $parent = $this->callbacks();
            foreach (array_filter($parent, fn ($c) => str_starts_with($c, 'menu:') && $c !== 'menu:main') as $child) {
                $this->tap($this->tenant, 'menu:main', self::CUSTOMER, ++$message);
                $this->tap($this->tenant, $door, self::CUSTOMER, $message);
                $this->tap($this->tenant, $child, self::CUSTOMER, $message);
                if ($this->backOnScreen() !== BackTrail::PREFIX.'menu:main') {
                    continue;
                }
                $this->tap($this->tenant, BackTrail::PREFIX.'menu:main', self::CUSTOMER, $message);
                $this->assertSame($parent, $this->callbacks(), "{$door} → {$child} → 🔙");
                $checked++;
            }
        }
        if ($checked === 0) {
            $this->markTestSkipped('no screen two taps in names the main menu as its back in this bot');
        }
    }

    /** The back «🛒 خرید ناتمام» is written with, read off the screen opened on its own. */
    private function abandonedOwnBack(): string
    {
        $this->go('admin:abandoned', 50);
        $own = (string) $this->backOnScreen();
        $this->assertStringStartsNotWith(BackTrail::PREFIX, $own);

        return $own;
    }

    /**
     * «admin:abandoned» has «done» in it, and the first version took it for a commit and left its
     * back alone: from «🚀 راه‌اندازی» the seller landed in «پیگیری خودکار». A tap known to open a
     * screen (the admin map lists it) is never a commit, whatever its name holds.
     */
    public function test_a_screen_whose_name_reads_like_a_commit_is_still_rerouted(): void
    {
        $own = $this->abandonedOwnBack();

        $this->go('admin:menu');
        $this->go('admin:setup');
        $setup = $this->callbacks();
        $this->go('admin:abandoned');
        $back = (string) $this->backOnScreen();
        $this->assertSame(BackTrail::PREFIX.$own, $back);

        $this->go($back);
        $this->assertSame($setup, $this->callbacks(), 'back on the setup checklist');
    }

    /** A toggle redraws the same screen: it stays the same step, so «🔙» still leads where it led. */
    public function test_a_toggle_on_a_rerouted_screen_keeps_the_way_back(): void
    {
        $this->go('admin:menu');
        $this->go('admin:setup');
        $this->go('admin:abandoned');
        $this->go('abandoned:toggle');
        $back = (string) $this->backOnScreen();
        $this->assertStringStartsWith(BackTrail::PREFIX, $back, 'still along the trail after the toggle');

        // Opened afresh, so it shows the checklist as it is after the toggle.
        $this->go($back);
        $returned = $this->callbacks();
        $this->go('admin:setup', 60);
        $this->assertSame($this->callbacks(), $returned);
    }

    /** After a commit (a deletion here) the screen keeps the back it was written with. */
    public function test_the_screen_after_a_commit_keeps_its_fixed_back(): void
    {
        $own = $this->abandonedOwnBack();
        AbandonedCheckoutSettings::save($this->tenant, ['stages' => [['reminder' => 1, 'percent' => 10]]]);

        $this->go('admin:menu');
        $this->go('admin:setup');
        $this->go('admin:abandoned');
        $this->go('abstagedelask:0');
        $this->go('abstagedel:0');

        $this->assertSame([], AbandonedCheckoutSettings::forTenant($this->tenant->fresh())['stages'], 'deleted');
        $this->assertSame($own, $this->backOnScreen());
    }

    /**
     * A rerouted back runs its target through the same gates as a tap on it: with sales closed,
     * «bk:menu:buy» is refused like «menu:buy», never a way around the switch.
     */
    public function test_the_closed_sales_gate_holds_behind_a_rerouted_back(): void
    {
        $this->tenant->update(['switches' => array_merge($this->tenant->switches ?? [], ['sales' => false])]);

        $this->tap($this->tenant->fresh(), BackTrail::PREFIX.'menu:buy', self::CUSTOMER);
        $this->assertStringContainsString('فروش موقتاً بسته است', $this->alerts());
    }

    /**
     * A step whose tap may have done something is never run again by «🔙»: it is drawn again from
     * what it showed, buttons and all.
     */
    public function test_a_step_not_known_as_a_screen_is_drawn_again_not_run_again(): void
    {
        $this->go('admin:menu');
        $this->go('admin:featurehub');
        $this->go('fhpg:1');
        $page = $this->buttons();
        $this->go($this->hubSettingsButton());

        // The page's tap, as if it were one the bot cannot vouch for.
        $key = 'backtrail:'.$this->tenant->id.':'.self::OWNER;
        $trail = cache()->get($key);
        $trail['frames'][count($trail['frames']) - 2]['entry'] = 'zz:unknown';
        cache()->put($key, $trail, 600);

        $this->go((string) $this->backOnScreen());
        $this->assertNotEmpty(array_filter($this->calls, fn ($c) => $c['method'] === 'editMessageText'), 'the message is redrawn');
        $this->assertSame(
            array_map(fn ($b) => [$b['text'] ?? '', $b['callback_data'] ?? null], $page),
            array_map(fn ($b) => [$b['text'] ?? '', $b['callback_data'] ?? null], $this->buttons()),
            'page 2 exactly as it was',
        );
    }

    /** A section opened from the admin search's results goes back to the results, not its section. */
    public function test_a_section_opened_from_search_results_goes_back_to_the_results(): void
    {
        $this->go('admin:find');
        $this->say($this->tenant, 'پلن', self::OWNER);
        $results = $this->buttons();
        $this->assertContains('admin:plans', array_column($results, 'callback_data'), 'the search found the plans');

        // The results came as a new message; the taps are on it.
        $message = (int) cache()->get('backtrail:'.$this->tenant->id.':'.self::OWNER)['msg'];
        $this->assertGreaterThan(0, $message);

        $this->go('admin:plans', $message);
        $back = (string) $this->backOnScreen();
        $this->assertStringStartsWith(BackTrail::PREFIX, $back);

        $this->go($back, $message);
        $this->assertSame(array_column($results, 'callback_data'), $this->callbacks(), 'the results again');
    }

    /** «🔙» inside a wizard moves the conversation too: it is the wizard's own step, never a redraw of an old message. */
    public function test_a_wizards_step_back_is_left_to_the_wizard(): void
    {
        $question = fn () => BotUser::where('telegram_id', self::CUSTOMER)->first()->meta['resapp_wizard']['q_pos'] ?? null;
        foreach (['reseller:request', 'rappopt:0:2', 'rappopt:1:1', 'rappopt:2:0'] as $tap) {
            $this->tap($this->tenant, $tap, self::CUSTOMER);
        }
        $this->assertSame(3, $question());
        $this->assertSame('rappprev', $this->backOnScreen());

        $this->tap($this->tenant, 'rappprev', self::CUSTOMER);
        $this->assertSame(2, $question(), 'one question back, on the screen and in the conversation');
    }

    /** A «bk:» button already sitting in a chat from before runs the wizard's step as well. */
    public function test_an_old_rewritten_step_back_still_steps_back(): void
    {
        foreach (['reseller:request', 'rappopt:0:2', 'rappopt:1:1', BackTrail::PREFIX.'rappprev'] as $tap) {
            $this->tap($this->tenant, $tap, self::CUSTOMER);
        }
        $this->assertSame(1, BotUser::where('telegram_id', self::CUSTOMER)->first()->meta['resapp_wizard']['q_pos']);
    }
}
