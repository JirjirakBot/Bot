<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\ReplyNav;
use App\Bot\Kernel\SyntheticTap;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\MainMenuLayout;
use App\Support\PlanLabel;
use App\Support\ReplyMenu;
use App\Support\Stars;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Hydrator\Hydrator;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Three additions a customer meets at the moment of buying: the bottom menu, the price on the
 * button, and paying in Telegram Stars.
 */
class BottomMenuAndStarsTest extends TestCase
{
    use RefreshDatabase;

    // ── the bottom keyboard ─────────────────────────────────────────────

    public function test_a_shop_that_has_not_asked_for_one_gets_no_keyboard(): void
    {
        $tenant = $this->tenant();

        $this->assertFalse(ReplyMenu::enabled($tenant));
        $this->assertNull(ReplyMenu::keyboard($tenant, array_keys(MainMenuLayout::BUTTONS), isAdmin: false));
        $this->assertNull(ReplyMenu::actionFor($tenant, '👛 کیف پول'), 'a tapped label must mean nothing while the menu is off');
    }

    public function test_the_keyboard_mirrors_the_inline_menu_and_ends_with_home(): void
    {
        $tenant = $this->tenant();
        ReplyMenu::setEnabled($tenant, true);

        $keyboard = ReplyMenu::keyboard($tenant, array_keys(MainMenuLayout::BUTTONS), isAdmin: false);
        $labels = [];
        foreach ($keyboard->keyboard as $row) {
            foreach ($row as $button) {
                $labels[] = $button->text;
            }
        }

        // NOT persistent: `is_persistent: true` asks Telegram to keep the keyboard on screen even
        // when the customer puts it away, so the keyboard icon stopped working and the menu could not
        // be closed at all. A menu that cannot be closed has taken the person's keyboard hostage.
        $this->assertNotTrue($keyboard->is_persistent);
        $this->assertTrue($keyboard->resize_keyboard);
        $this->assertContains('🛒 خرید سرویس', $labels);
        $this->assertSame('🏠 منوی اصلی', end($labels), 'the way back is always the last button');
        $this->assertNotContains('🔧 مدیریت ربات', $labels, 'a customer must not be offered the admin panel');
    }

    public function test_turning_the_bottom_menu_off_takes_it_away_from_the_admin_at_once(): void
    {
        // The layout screen is not the main menu, so the keyboard used to arrive — or leave — only on
        // the seller's next `/start`: they tapped «off», watched the buttons stay exactly where they
        // were, and reported a switch that does nothing.
        $tenant = $this->tenant();
        $admin = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 999, 'first_name' => 'A',
        ]);
        ReplyMenu::setEnabled($tenant, true);
        ReplyMenu::remember($admin, ReplyMenu::fingerprint($tenant->fresh(), array_keys(MainMenuLayout::BUTTONS), true));

        $body = $this->tap($tenant->fresh(), 'mlreply');

        $this->assertFalse(ReplyMenu::enabled($tenant->fresh()), 'the switch flipped');
        $this->assertStringContainsString('remove_keyboard', $body, 'and the keyboard was taken back there and then');
    }

    public function test_turning_it_on_puts_the_keyboard_up_at_once(): void
    {
        $tenant = $this->tenant();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 999, 'first_name' => 'A']);

        $body = $this->tap($tenant, 'mlreply');

        $this->assertTrue(ReplyMenu::enabled($tenant->fresh()));
        $this->assertStringContainsString('keyboard', $body);
        $this->assertStringContainsString('خرید سرویس', $body);
    }

    // ── the compact bar: «🏠 منوی اصلی» and «🔄 شروع مجدد», nothing else ──

    public function test_a_shop_that_turned_the_old_switch_on_keeps_the_full_menu(): void
    {
        // Every shop that had this on wrote `['enabled' => true]` and nothing else. Reading that as
        // anything but the full menu would change their customers' keyboard on deploy.
        $tenant = $this->tenant();
        $branding = $tenant->branding;
        $branding['reply_menu'] = ['enabled' => true];
        $tenant->update(['branding' => $branding]);

        $this->assertSame(ReplyMenu::MODE_FULL, ReplyMenu::mode($tenant->fresh()));
        $keyboard = ReplyMenu::keyboard($tenant->fresh(), array_keys(MainMenuLayout::BUTTONS), isAdmin: false);
        $this->assertContains('🛒 خرید سرویس', $this->labels($keyboard));
    }

    public function test_the_compact_bar_is_the_two_buttons_and_nothing_else(): void
    {
        $tenant = $this->tenant();
        ReplyMenu::setMode($tenant, ReplyMenu::MODE_COMPACT);

        $keyboard = ReplyMenu::keyboard($tenant->fresh(), array_keys(MainMenuLayout::BUTTONS), isAdmin: false);

        $this->assertSame(['🏠 منوی اصلی', '🔄 شروع مجدد'], $this->labels($keyboard),
            'no menu buttons: the bar\'s whole job is to be the way out');
    }

    public function test_the_compact_bar_still_gives_an_admin_their_way_in(): void
    {
        $tenant = $this->tenant();
        ReplyMenu::setMode($tenant, ReplyMenu::MODE_COMPACT);

        $keyboard = ReplyMenu::keyboard($tenant->fresh(), array_keys(MainMenuLayout::BUTTONS), isAdmin: true);

        $this->assertSame(['🏠 منوی اصلی', '🔄 شروع مجدد', '🔧 مدیریت ربات'], $this->labels($keyboard));
    }

    public function test_restart_drops_a_half_finished_step_and_starts_over(): void
    {
        // The difference between the two buttons. «شروع مجدد» is the whole of /start — every armed
        // step dropped — so a customer stuck mid-wizard has one tap out.
        $tenant = $this->tenant();
        ReplyMenu::setMode($tenant, ReplyMenu::MODE_COMPACT);
        $customer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 5501, 'first_name' => 'C',
            'meta' => ['awaiting' => 'svcnm:1'],
        ]);

        $out = $this->type($tenant->fresh(), '🔄 شروع مجدد', 5501);

        $this->assertNull($customer->fresh()->meta['awaiting'] ?? null, 'the stuck step is gone');
        // …and it went HOME, which is what only /start does. Asserting the cleared step alone was not
        // enough: that step's own handler also lets go of an answer it cannot use, so a test that
        // stopped there passed with this button doing nothing at all.
        $this->assertStringContainsString('menu:buy', $out, 'the main menu, drawn by /start');
    }

    public function test_slash_restart_does_what_the_button_does(): void
    {
        // The spelling another shop's bot taught customers. Registered as a real command, so it works
        // whether or not this shop shows the bar at all.
        $tenant = $this->tenant();
        $customer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 5502, 'first_name' => 'C',
            'meta' => ['awaiting' => 'svcnm:1'],
        ]);

        $this->type($tenant, '/restart', 5502);

        $this->assertNull($customer->fresh()->meta['awaiting'] ?? null);
    }

    public function test_the_two_switches_are_one_tap_each_and_never_both_on(): void
    {
        // A single button cycling three states made turning the full menu OFF pass through the
        // compact bar first. Two switches, each one tap to where it says, at most one green.
        $tenant = $this->tenant();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 999, 'first_name' => 'A']);

        $this->tap($tenant, 'mlreplycompact');
        $this->assertSame(ReplyMenu::MODE_COMPACT, ReplyMenu::mode($tenant->fresh()), 'off → compact in one tap');

        $this->tap($tenant->fresh(), 'mlreply');
        $this->assertSame(ReplyMenu::MODE_FULL, ReplyMenu::mode($tenant->fresh()), 'compact → full in one tap');

        $this->tap($tenant->fresh(), 'mlreplycompact');
        $this->assertSame(ReplyMenu::MODE_COMPACT, ReplyMenu::mode($tenant->fresh()), 'full → compact in one tap');

        $this->tap($tenant->fresh(), 'mlreplycompact');
        $this->assertSame(ReplyMenu::MODE_OFF, ReplyMenu::mode($tenant->fresh()), 'and off again in one');
    }

    public function test_switching_from_the_compact_bar_to_the_full_menu_actually_changes_the_keyboard(): void
    {
        // Reported the day it shipped: compact on, then the full menu on — and the compact bar stayed.
        // Both are built from the same layout, and the fingerprint hashed only the layout, so the
        // second keyboard looked «already installed» and was never sent. The test beside this one
        // only checked the stored mode, which is exactly why it passed while the screen did not change.
        $tenant = $this->tenant();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 999, 'first_name' => 'A']);

        $compact = $this->replyKeyboardSent($this->tap($tenant, 'mlreplycompact'));
        $this->assertSame(['🏠 منوی اصلی', '🔄 شروع مجدد', '🔧 مدیریت ربات'], $compact, 'the compact bar went up');

        // Read off the REPLY keyboard that was sent, not the reply text: the layout screen redraws
        // itself with «🛒 خرید سرویس» as one of its own inline buttons, so a plain string search
        // passed whether or not the bottom keyboard changed. That is how this bug shipped.
        $full = $this->replyKeyboardSent($this->tap($tenant->fresh(), 'mlreply'));
        $this->assertContains('🛒 خرید سرویس', $full, 'and was REPLACED by the full menu');
    }

    public function test_switching_from_the_full_menu_to_the_compact_bar_actually_changes_the_keyboard(): void
    {
        // The same bug the other way round.
        $tenant = $this->tenant();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 999, 'first_name' => 'A']);

        $this->tap($tenant, 'mlreply');
        $compact = $this->replyKeyboardSent($this->tap($tenant->fresh(), 'mlreplycompact'));

        $this->assertSame(['🏠 منوی اصلی', '🔄 شروع مجدد', '🔧 مدیریت ربات'], $compact,
            'the full menu was replaced by the compact bar');
    }

    public function test_rearranging_the_menu_does_not_resend_the_compact_bar(): void
    {
        // The compact bar shows none of the layout, so moving a menu button changes nothing on it —
        // and must not cost every customer a fresh «⌨️» message the way a real change would.
        $tenant = $this->tenant();
        ReplyMenu::setMode($tenant, ReplyMenu::MODE_COMPACT);
        $before = ReplyMenu::fingerprint($tenant->fresh(), array_keys(MainMenuLayout::BUTTONS), false);

        MainMenuLayout::save($tenant, MainMenuLayout::withStyle(MainMenuLayout::forTenant($tenant), 'buy', 'danger'));

        $this->assertSame($before, ReplyMenu::fingerprint($tenant->fresh(), array_keys(MainMenuLayout::BUTTONS), false));
    }

    public function test_a_hidden_menu_button_is_hidden_on_the_bottom_keyboard_too(): void
    {
        $tenant = $this->tenant();
        ReplyMenu::setEnabled($tenant, true);
        MainMenuLayout::save($tenant, MainMenuLayout::toggleVisible(MainMenuLayout::forTenant($tenant), 'wallet'));

        $keyboard = ReplyMenu::keyboard($tenant->fresh(), array_keys(MainMenuLayout::BUTTONS), isAdmin: false);
        $labels = [];
        foreach ($keyboard->keyboard as $row) {
            foreach ($row as $button) {
                $labels[] = $button->text;
            }
        }

        $this->assertNotContains('👛 کیف پول', $labels);
    }

    /**
     * «اگه امکانش هست به آپدیت بیارین که دکمه های پایین هم رنگی بشه».
     *
     * A reply button carries a `style` exactly like an inline one does, and it was simply never
     * passed: a shop that painted «خرید سرویس» blue on «چیدمان منوی کاربر» got a blue button on the
     * inline menu and a plain one on the keyboard directly under it.
     */
    public function test_the_colour_a_seller_picked_reaches_the_bottom_keyboard_too(): void
    {
        $tenant = $this->tenant();
        ReplyMenu::setEnabled($tenant, true);
        MainMenuLayout::save($tenant, MainMenuLayout::withStyle(MainMenuLayout::forTenant($tenant), 'buy', 'success'));

        $keyboard = ReplyMenu::keyboard($tenant->fresh(), array_keys(MainMenuLayout::BUTTONS), isAdmin: false);
        $styles = [];
        foreach ($keyboard->keyboard as $row) {
            foreach ($row as $button) {
                $styles[$button->text] = $button->style;
            }
        }

        $this->assertSame('success', $styles['🛒 خرید سرویس']);
        $this->assertNull($styles['👛 کیف پول'], 'a button the seller left alone keeps the client default');
    }

    /**
     * Recolouring is a change to the keyboard, so the keyboard has to be reinstalled — otherwise the
     * new colours reach only customers who arrive after some OTHER change to the menu.
     */
    public function test_recolouring_a_button_changes_the_keyboard_fingerprint(): void
    {
        $tenant = $this->tenant();
        ReplyMenu::setEnabled($tenant, true);
        $available = array_keys(MainMenuLayout::BUTTONS);

        $before = ReplyMenu::fingerprint($tenant->fresh(), $available, false);
        MainMenuLayout::save($tenant, MainMenuLayout::withStyle(MainMenuLayout::forTenant($tenant), 'buy', 'danger'));

        $this->assertNotSame($before, ReplyMenu::fingerprint($tenant->fresh(), $available, false));
    }

    /**
     * A mini-app button with no URL is not drawn at all.
     *
     * Every other label on this keyboard is a word the customer sends, which the router turns back
     * into a menu action — and «miniapp» is the one menu id with no entry in ACTIONS, because the
     * real button opens the app itself and sends nothing. Drawn plainly it would send «🚀 مینی‌اپ»
     * and be answered with «برای شروع دستور /start را بزنید». Both callers derive the id list from
     * the same place as the URL, so this is a guard on an unreachable state rather than a live fix.
     */
    public function test_a_mini_app_button_without_a_url_is_left_out(): void
    {
        $tenant = $this->tenant();
        ReplyMenu::setEnabled($tenant, true);

        $keyboard = ReplyMenu::keyboard($tenant, array_keys(MainMenuLayout::BUTTONS), isAdmin: false, miniAppUrl: null);
        $labels = [];
        foreach ($keyboard->keyboard as $row) {
            foreach ($row as $button) {
                $labels[] = $button->text;
            }
        }

        $this->assertNotContains('🚀 مینی‌اپ', $labels);
        $this->assertContains('🛒 خرید سرویس', $labels, 'and the rest of the menu is untouched');
    }

    public function test_a_tapped_label_resolves_to_the_callback_its_inline_twin_carries(): void
    {
        $tenant = $this->tenant();
        ReplyMenu::setEnabled($tenant, true);

        $this->assertSame('menu:wallet', ReplyMenu::actionFor($tenant, '👛 کیف پول'));
        $this->assertSame('menu:main', ReplyMenu::actionFor($tenant, '🏠 منوی اصلی'));
        $this->assertSame('admin:menu', ReplyMenu::actionFor($tenant, '🔧 مدیریت ربات'));
        // The emoji is load-bearing: the router runs on ordinary customer messages, and «کیف پول»
        // is something a person might well type at a support desk.
        $this->assertNull(ReplyMenu::actionFor($tenant, 'کیف پول'));
        $this->assertNull(ReplyMenu::actionFor($tenant, 'سلام'));
    }

    public function test_the_keyboard_is_installed_once_and_again_only_when_it_changes(): void
    {
        $tenant = $this->tenant();
        ReplyMenu::setEnabled($tenant, true);
        $user = $this->user($tenant);
        $available = array_keys(MainMenuLayout::BUTTONS);

        $first = ReplyMenu::fingerprint($tenant, $available, false);
        $this->assertTrue(ReplyMenu::wasNeverInstalled($user));
        $this->assertFalse(ReplyMenu::isInstalled($user, $first));

        ReplyMenu::remember($user, $first);
        $this->assertTrue(ReplyMenu::isInstalled($user->fresh(), $first));

        MainMenuLayout::save($tenant, MainMenuLayout::toggleVisible(MainMenuLayout::forTenant($tenant), 'buy'));
        $this->assertFalse(
            ReplyMenu::isInstalled($user->fresh(), ReplyMenu::fingerprint($tenant->fresh(), $available, false)),
            'rearranging the menu must reach people who already have the old one',
        );
    }

    /**
     * A tapped label becomes the callback query its inline twin would have sent.
     *
     * The reply keyboard sends TEXT, and every destination in the bot is a callback handler that
     * redraws the message it was tapped from — two facts that do not meet, because a bot cannot edit
     * the customer's own message. SyntheticTap manufactures the missing half; this pins the payload
     * it builds, which is the part that would fail silently if Telegram's shape ever moved.
     */
    public function test_a_tap_hydrates_into_a_real_callback_query_update(): void
    {
        $bot = Nutgram::fake();
        $payload = [
            'update_id' => 99,
            'callback_query' => [
                'id' => SyntheticTap::SENTINEL,
                'chat_instance' => '4242',
                'data' => 'menu:wallet',
                'from' => ['id' => 4242, 'is_bot' => false, 'first_name' => 'A'],
                'message' => ['message_id' => 7, 'date' => 1, 'chat' => ['id' => 4242, 'type' => 'private']],
            ],
        ];

        /** @var Update $update */
        $update = $bot->getContainer()->get(Hydrator::class)->hydrate($payload, Update::class);

        $this->assertSame('menu:wallet', $update->callback_query->data);
        $this->assertSame(7, $update->callback_query->message->message_id);
        $this->assertSame(4242, $update->callback_query->from->id);
        $this->assertSame(99, $update->update_id, 'the real id, so the per-update context memo still hits');
    }

    /** The refusal that always follows the sentinel is recognised, and nothing else is. */
    public function test_only_the_sentinel_refusal_is_treated_as_noise(): void
    {
        $this->assertTrue(SyntheticTap::isSentinelRefusal('Bad Request: query is too old and response timeout expired'));
        $this->assertTrue(SyntheticTap::isSentinelRefusal('Bad Request: query ID is invalid'));
        $this->assertFalse(SyntheticTap::isSentinelRefusal('Bad Request: chat not found'));
    }

    // ── the plan button ─────────────────────────────────────────────────

    /**
     * Sellers name plans after their size, and the button then said the size twice.
     *
     * «۱۰ گیگ · 10GB · 20,000 ت» — the same fact in two scripts and two units, on the narrowest
     * screen in the product.
     */
    public function test_the_size_is_not_repeated_when_the_plan_name_already_says_it(): void
    {
        $tenant = $this->tenant();

        $named = $this->plan($tenant, ['name' => '۱۰ گیگ', 'data_limit_gb' => 10, 'price_retail' => 20000]);
        $this->assertSame('۱۰ گیگ | 20,000 تومان', ReplyNav::withoutDirectionMarks(PlanLabel::button($named)));

        $descriptive = $this->plan($tenant, ['name' => 'ویژه', 'data_limit_gb' => 10, 'price_retail' => 20000]);
        $this->assertSame('ویژه · 10GB | 20,000 تومان', ReplyNav::withoutDirectionMarks(PlanLabel::button($descriptive)));

        $unlimited = $this->plan($tenant, ['name' => 'نامحدود', 'data_limit_gb' => null, 'price_retail' => 50000]);
        $this->assertSame('نامحدود | 50,000 تومان', ReplyNav::withoutDirectionMarks(PlanLabel::button($unlimited)));
    }

    /**
     * The reported case: a name that says the size AND something else.
     *
     * «۵۰ گیگ ۳۰ روزه» went out as «50 گیگ 30 روزه · 50GB · 360,000 ت». The check only recognised a
     * name that was nothing but the size, and most sellers put the duration in the name too.
     */
    public function test_the_size_is_not_repeated_when_the_name_says_it_among_other_things(): void
    {
        $tenant = $this->tenant();

        $withDays = $this->plan($tenant, ['name' => '۵۰ گیگ ۳۰ روزه', 'data_limit_gb' => 50, 'price_retail' => 360000]);
        $this->assertSame('۵۰ گیگ ۳۰ روزه | 360,000 تومان', ReplyNav::withoutDirectionMarks(PlanLabel::button($withDays)));

        $latin = $this->plan($tenant, ['name' => 'پلن 50GB ویژه', 'data_limit_gb' => 50, 'price_retail' => 360000]);
        $this->assertSame('پلن 50GB ویژه | 360,000 تومان', ReplyNav::withoutDirectionMarks(PlanLabel::button($latin)));
    }

    public function test_a_number_that_is_not_the_volume_does_not_hide_it(): void
    {
        // The two ways a looser check would lie. «۳۰ روزه» on a 30 GB plan is thirty DAYS; «۵۰۰ گیگ»
        // on a 50 GB plan is a different size. Both must still get the real volume printed.
        $tenant = $this->tenant();

        $days = $this->plan($tenant, ['name' => 'ویژه ۳۰ روزه', 'data_limit_gb' => 30, 'price_retail' => 90000]);
        $this->assertSame('ویژه ۳۰ روزه · 30GB | 90,000 تومان', ReplyNav::withoutDirectionMarks(PlanLabel::button($days)));

        $bigger = $this->plan($tenant, ['name' => 'تا ۵۰۰ گیگ', 'data_limit_gb' => 50, 'price_retail' => 90000]);
        $this->assertSame('تا ۵۰۰ گیگ · 50GB | 90,000 تومان', ReplyNav::withoutDirectionMarks(PlanLabel::button($bigger)));
    }

    public function test_a_badge_and_a_held_start_still_reach_the_button(): void
    {
        $plan = $this->plan($this->tenant(), [
            'name' => 'ویژه',
            'data_limit_gb' => 30,
            'price_retail' => 90000,
            'badges' => ['prefix' => '🔥'],
            'start_on_first_use' => true,
        ]);

        $this->assertSame('🔥 · ویژه · 30GB ⏳ | 90,000 تومان', ReplyNav::withoutDirectionMarks(PlanLabel::button($plan, hold: true)));
        $this->assertSame('🔥 · ویژه · 30GB | 45,000 تومان', ReplyNav::withoutDirectionMarks(PlanLabel::button($plan, 45000)));
    }

    public function test_a_plan_description_is_trimmed_and_never_null(): void
    {
        $plan = $this->plan($this->tenant(), ['description' => "  مناسب استریم  \n"]);

        $this->assertSame('مناسب استریم', PlanLabel::description($plan));
        $this->assertSame('', PlanLabel::description($this->plan($this->tenant())));
    }

    // ── Telegram Stars ──────────────────────────────────────────────────

    public function test_stars_are_not_offered_until_the_seller_prices_them(): void
    {
        $tenant = $this->tenant();

        $this->assertFalse(Stars::configured($tenant));
        $this->assertNull(Stars::forToman($tenant, 20000));
    }

    /** Always up: a half star cannot be charged, and rounding down sells at a discount nobody agreed to. */
    public function test_the_toman_price_rounds_up_to_whole_stars(): void
    {
        $tenant = $this->tenant();
        Stars::setRate($tenant, 15000);

        $this->assertSame(1, Stars::forToman($tenant, 15000));
        $this->assertSame(2, Stars::forToman($tenant, 15001));
        $this->assertSame(2, Stars::forToman($tenant, 20000));
    }

    public function test_an_order_too_large_for_one_invoice_is_not_offered_in_stars(): void
    {
        $tenant = $this->tenant();
        Stars::setRate($tenant, 1);

        $this->assertNull(Stars::forToman($tenant, Stars::MAX + 1), 'above Telegram’s per-invoice ceiling');
        $this->assertSame(Stars::MAX, Stars::forToman($tenant, Stars::MAX));
    }

    /**
     * The payload carries the tenant as well as the payment.
     *
     * A payment id is unique in this database, not in this Telegram conversation — one bot may serve
     * a reseller's shop as well as its own, and confirming another shop's payment because the number
     * matched would be the worst possible way to find that out.
     */
    public function test_the_invoice_payload_names_the_shop_and_the_payment(): void
    {
        $this->assertSame('stars:7:42', Stars::payload(7, 42));
        $this->assertSame([7, 42], Stars::parse('stars:7:42'));
        $this->assertNull(Stars::parse('stars:7'));
        $this->assertNull(Stars::parse('something-else'));
        $this->assertNull(Stars::parse(null));
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** One admin tap on this shop's bot, and everything the bot sent back. */
    /**
     * A notification button whose screen answers with nothing but an alert must not leave a clock.
     *
     * Reported from a shop: «➕ افزایش حجم» on a low-traffic notification returned «⏳ …» and never
     * became anything. The button is a `notice:` tap, so SyntheticTap posts that anchor and hands
     * the screen a callback id Telegram refuses by design — and ServiceTopUpScreen answers the
     * «this panel does not sell extra volume» case with an alert and nothing else. The alert was
     * refused, the refusal is swallowed on purpose, and the customer was left with the clock. No
     * error was logged anywhere, because nothing had failed.
     */
    public function test_a_notification_button_whose_screen_only_alerts_says_so_in_the_anchor(): void
    {
        $tenant = $this->tenant();
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 999, 'first_name' => 'A']);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://p.test', 'token' => 'k', 'status' => 'active', 'audience' => 'all',
            'meta' => ['sell_extra_gb' => false],   // the seller closed the add-on on this server
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT',
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'u1', 'status' => 'active',
            'data_limit_gb' => 30, 'expires_at' => now()->addDays(10),
        ]);

        $out = $this->tap($tenant, "notice:svctraffic:{$account->id}");

        // The alert Telegram refused, delivered into the anchor instead: an edit (it carries a
        // message_id) whose text is the sentence the screen meant the customer to read.
        $sent = array_values(array_filter(explode("\n", trim($out))));
        $last = json_decode((string) end($sent), true);

        $this->assertIsArray($last);
        $this->assertArrayHasKey('message_id', $last, 'the last call must be an edit of the anchor');
        $this->assertStringContainsString('فعال نیست', (string) ($last['text'] ?? ''));
        $this->assertNotSame('⏳ …', $last['text'] ?? null, 'the customer must not be left with the clock');
        $this->assertStringContainsString('menu:main', $out, 'and must be given a way out, or they tap the dead button again');
    }

    private function tap(Tenant $tenant, string $data, int $from = 999): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    /**
     * The labels of the REPLY keyboard a tap sent, or [] if it sent none.
     *
     * Only `reply_markup.keyboard` counts — the bottom keyboard. `inline_keyboard` is the screen
     * itself, and its buttons share names with the menu, which is what made string matching lie.
     *
     * @return list<string>
     */
    private function replyKeyboardSent(string $bodies): array
    {
        $labels = [];
        foreach (preg_split('/\R/u', $bodies) as $line) {
            $body = json_decode($line, true);
            $markup = $body['reply_markup'] ?? null;
            if (is_string($markup)) {
                $markup = json_decode($markup, true);
            }
            foreach ((array) ($markup['keyboard'] ?? []) as $row) {
                foreach ((array) $row as $button) {
                    $labels[] = is_array($button) ? (string) ($button['text'] ?? '') : (string) $button;
                }
            }
        }

        return $labels;
    }

    /** @return list<string> every label on a reply keyboard, row by row */
    private function labels(?ReplyKeyboardMarkup $keyboard): array
    {
        $this->assertNotNull($keyboard);
        $out = [];
        foreach ($keyboard->keyboard as $row) {
            foreach ($row as $button) {
                $out[] = $button->text;
            }
        }

        return $out;
    }

    private function type(Tenant $tenant, string $text, int $from): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                'text' => $text,
                // A command arrives with its entity — Nutgram routes onCommand() by it.
                'entities' => str_starts_with($text, '/')
                    ? [['type' => 'bot_command', 'offset' => 0, 'length' => mb_strlen($text)]]
                    : [],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function tenant(): Tenant
    {
        return Tenant::create([
            'type' => 'seller',
            'name' => 'Shop',
            'slug' => 's-'.Str::lower(Str::random(8)),
            'bot_token' => '123:token',
            'status' => 'active',
            'currency' => 'IRT',
            'branding' => ['admin_ids' => [999]],
        ]);
    }

    private function user(Tenant $tenant): BotUser
    {
        return BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242, 'first_name' => 'A']);
    }

    private function plan(Tenant $tenant, array $attrs = []): Plan
    {
        $category = $tenant->categories()->create(['name' => 'C', 'sort_order' => 0]);

        return Plan::create(array_merge([
            'tenant_id' => $tenant->id,
            'category_id' => $category->id,
            'name' => 'P',
            'duration_days' => 30,
            'data_limit_gb' => 10,
            'price_retail' => 10000,
            'visibility' => 'public',
            'is_active' => true,
        ], $attrs));
    }
}
