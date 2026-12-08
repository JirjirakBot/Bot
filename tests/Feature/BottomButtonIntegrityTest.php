<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\ReplyMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Every button on the bottom keyboard, pressed the way a PHONE presses it.
 *
 * «از دکمه های پایین استفاده میکنم اینجوری میشه» — with a photo of a customer holding a keyboard of
 * plan names whose taps produced «برای شروع دستور /start را بزنید».
 *
 * ── Why the existing tests could not see it ─────────────────────────────────────────────────
 *
 * They pressed the label as the CODE wrote it. A phone can only press the label as TELEGRAM RECEIVED
 * it, and those are not the same string: `BotFactory::normalizeOutgoing()` rewrites every outgoing
 * keyboard on the way out, and for a shop using premium emoji it moves a label's first emoji into the
 * button's `icon_custom_emoji_id` field — because a button's text cannot carry an entity. «🖥 آلمان»
 * leaves as text «آلمان» plus an icon, so that is what comes back when somebody taps it.
 *
 * ReplyNav stored «🖥 آلمان» in the customer's label→callback map and looked up «آلمان». No shop with
 * premium emoji switched on had a working bottom menu below the top level — every server, category,
 * plan, service, ticket, FAQ, wallet action, «🔙 بازگشت» and «🏠 منوی اصلی» was a dead button, and a
 * dead button here falls through to «press /start», which is what the photo shows.
 *
 * So this file installs the real normalizers and presses what they produce. Every test below is
 * therefore end-to-end in the only sense that matters: the string in the assertion is the string a
 * customer's phone sends.
 */
class BottomButtonIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 7311;

    /** What the bot says when it could not route a message — a dead button's signature. */
    private const NUDGE = 'برای شروع دستور /start';

    private int $n = 0;

    /**
     * A shop with something behind every branch of the bottom menu.
     *
     * `$emoji` is the whole point of the fixture: the same shop, once plainly and once with premium
     * emoji auto-applied, must behave identically. The library covers the glyphs THIS BOT puts on its
     * own buttons (🛒 🖥 🏠 🔙 …), which is exactly what a seller does when they buy a set.
     *
     * @return array{tenant:Tenant,panel:Panel,other:Panel,category:Category,plan:Plan,user:BotUser,ticket:Ticket}
     */
    private function world(bool $emoji = false): array
    {
        $i = ++$this->n;
        $branding = [
            'admin_ids' => [1],
            'reply_menu' => ['enabled' => true],
            'faqs' => [['q' => 'چطور وصل شوم؟', 'a' => 'اپ را نصب کنید.']],
            // A shop's own button, and a built-in the shop renamed — the two things on the top level
            // that are not constants. The rename carries a tag on purpose: an admin types the premium
            // emoji they want and it is stored as markup (see MenuLabels), so the drawn label, the
            // stored label and the tapped label are three different strings for this one button.
            'custom_menu_buttons' => [
                ['id' => 'c_1', 'label' => '📣 کانال ما', 'kind' => 'text', 'value' => 'به کانال ما بپیوندید'],
            ],
            'menu_labels' => [
                'wallet' => '<tg-emoji emoji-id="5368324170671202286">👛</tg-emoji> حساب من',
            ],
        ];
        if ($emoji) {
            $branding['premium_emoji'] = [
                'enabled' => true,
                'auto' => true,
                'library' => [
                    'set' => [
                        'id' => '5368324170671202286',
                        'fallback' => '⭐',
                        // One entry standing in for a bought set: every glyph the bot's own labels use.
                        'glyphs' => ['🛒', '🖥', '🏠', '🔙', '🔧', '👛', '📦', '🆘', '📚', '💳', '🎁', '🔄', '📜', '➕', '❓', '🟢', '💬', '📡', '🐞', '🧾', '🛠', '🎰', '👥', '📣', '🤝'],
                    ],
                ],
            ];
        }

        $tenant = Tenant::create([
            'slug' => "bbi{$i}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:BBI{$i}", 'bot_username' => "bbibot{$i}",
            'branding' => $branding,
        ]);

        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'آلمان',
            'base_url' => "http://de{$i}.test", 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $other = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'هلند',
            'base_url' => "http://nl{$i}.test", 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);

        $category = Category::create([
            'tenant_id' => $tenant->id, 'name' => 'یک‌ماهه', 'is_visible' => true, 'icon' => '📦',
        ]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'پنجاه گیگ',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);

        foreach ([$panel, $other] as $p) {
            $location = Location::create([
                'tenant_id' => $tenant->id, 'panel_id' => $p->id, 'name' => $p->name.'-1',
                'external_ref' => '1', 'sale_enabled' => true,
            ]);
            $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);
        }

        $user = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali', 'wallet_balance' => 0,
        ]);

        // One service, so «📦 سرویس‌های من» has a row; one open ticket, so «🆘 پشتیبانی» does.
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000,
        ]);
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'ali_1', 'data_limit_gb' => 50.0,
            'status' => 'active', 'expires_at' => now()->addDays(10),
        ]);
        $ticket = Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'subject' => 'کند است',
            'status' => 'open', 'last_message_at' => now(),
        ]);

        return compact('tenant', 'panel', 'other', 'category', 'plan', 'user', 'ticket');
    }

    /**
     * One tap: send `$label` as a plain message and report what came back.
     *
     * `BotFactory::normalizeOutgoing()` is installed here for the reason this file exists — it is the
     * production send path, so the keyboard this returns is the keyboard a phone would draw, character
     * for character, and pressing one of ITS labels is a real tap rather than a re-press of the
     * source code.
     *
     * @return array{keyboard:list<string>, pressable:list<string>, dead:bool, json:string}
     */
    private function press(Tenant $tenant, string $label): array
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        BotFactory::normalizeOutgoing($bot, $tenant);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => random_int(2, 9999), 'date' => 1000, 'text' => $label,
                'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
            ],
        ], Update::class));

        $keyboard = [];
        $pressable = [];
        $json = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (! isset($call['request'])) {
                continue;
            }
            $raw = TelegramRequests::raw($call['request']);
            $json .= $raw."\n";
            $body = json_decode($raw, true) ?: [];
            foreach ($body['reply_markup']['keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    $keyboard[] = (string) ($button['text'] ?? '');
                    // A `web_app` button opens the mini-app and sends NOTHING, and a `request_contact`
                    // one sends a contact rather than its label. Only a plain button reaches the bot
                    // as text, so only a plain button can be «pressed» here.
                    $sendsSomethingElse = false;
                    foreach (['web_app', 'request_contact', 'request_location', 'request_users', 'request_chat', 'request_poll'] as $kind) {
                        $sendsSomethingElse = $sendsSomethingElse || isset($button[$kind]);
                    }
                    if (! $sendsSomethingElse) {
                        $pressable[] = (string) ($button['text'] ?? '');
                    }
                }
            }
        }

        return [
            'keyboard' => $keyboard,
            'pressable' => $pressable,
            'dead' => str_contains($json, self::NUDGE),
            'json' => $json,
        ];
    }

    /** The keyboard this customer is currently holding, without pressing anything. */
    private function keyboardAfter(Tenant $tenant, array $path): array
    {
        $result = ['keyboard' => [], 'pressable' => [], 'dead' => false, 'json' => ''];
        foreach ($path as $label) {
            $result = $this->press($tenant, $label);
        }

        return $result;
    }

    // ── the reported bug ────────────────────────────────────────────────────────────────────

    /**
     * A shop using premium emoji: the label Telegram receives is not the label the code wrote.
     *
     * This is the whole report in one test. The first press proves the top level survives (ReplyMenu
     * already compared against the split label), the second proves the section keyboard does not —
     * that press used to answer «برای شروع دستور /start را بزنید».
     */
    public function test_a_premium_emoji_shop_can_walk_the_bottom_menu(): void
    {
        $w = $this->world(emoji: true);

        // What the phone shows for «🛒 خرید سرویس» — the emoji has moved to the icon field.
        $start = $this->press($w['tenant'], '/start');
        $this->assertContains('خرید سرویس', $start['keyboard'], 'the label arrives without its lifted emoji');
        $this->assertNotContains('🛒 خرید سرویس', $start['keyboard']);

        $buy = $this->press($w['tenant'], 'خرید سرویس');
        $this->assertFalse($buy['dead'], 'the top-level tap must route');
        $this->assertContains('آلمان', $buy['keyboard'], 'and the servers arrive stripped the same way');

        // …and pressing a server, exactly as the phone sends it.
        $server = $this->press($w['tenant'], 'آلمان');
        $this->assertFalse($server['dead'], 'a server on the bottom keyboard must open, not answer «press /start»');
        $this->assertContains('یک‌ماهه', $server['keyboard'], 'its categories become the bottom menu');

        $category = $this->press($w['tenant'], 'یک‌ماهه');
        $this->assertFalse($category['dead'], 'and so must a category');
        $this->assertStringContainsString('پنجاه گیگ', implode(' ', $category['keyboard']));
    }

    /** «🔙 بازگشت» and «🏠 منوی اصلی» are the two buttons on every section keyboard. */
    public function test_back_and_home_survive_the_emoji_stripper(): void
    {
        $w = $this->world(emoji: true);
        $this->press($w['tenant'], 'خرید سرویس');
        $this->press($w['tenant'], 'آلمان');

        $back = $this->press($w['tenant'], 'بازگشت');
        $this->assertFalse($back['dead'], '«بازگشت» must climb a level, not answer «press /start»');
        $this->assertContains('آلمان', $back['keyboard'], 'back from a server is the server list');

        $home = $this->press($w['tenant'], 'منوی اصلی');
        $this->assertFalse($home['dead'], '«منوی اصلی» must come home');
        $this->assertContains('حساب من', $home['keyboard'], 'the top level is back — and a renamed label works too');
        $this->assertNotContains('آلمان', $home['keyboard']);

        // Again from the top level, where there is no section map to resolve it — this one is matched
        // against ReplyMenu's own HOME constant, which used to be compared with `===` and therefore
        // never matched a label the stripper had shortened.
        $again = $this->press($w['tenant'], 'منوی اصلی');
        $this->assertFalse($again['dead'], '«منوی اصلی» must work while holding the MAIN keyboard too');
        $this->assertContains('خرید سرویس', $again['keyboard']);
    }

    // ── switching it off ────────────────────────────────────────────────────────────────────

    /**
     * «دکمه های پایین غیر فعال کردم ولی اینا موندن … ربات‌م استارت ردم، نرفت — برای کاربر.»
     *
     * The keyboard is taken back on the customer's next `/start`, and the STAMP on their row is the
     * only record of what they are holding. ReplyNav clears that stamp every time it installs a
     * section keyboard — it has to, or coming home would see «already installed» — and it cleared it
     * to `null`, which `wasNeverInstalled()` read as «this person never had one, so say nothing».
     *
     * So every customer who had ever tapped «🛒 خرید سرویس» kept the keyboard forever, while the
     * seller — who had not — lost theirs correctly: «مال خودم درسته».
     */
    public function test_switching_the_bottom_menu_off_takes_it_back_from_a_customer_who_browsed(): void
    {
        $w = $this->world();

        $this->press($w['tenant'], '/start');
        // Into a section, which is what clears the stamp.
        $this->press($w['tenant'], '🛒 خرید سرویس');

        ReplyMenu::setEnabled($w['tenant'], false);
        $back = $this->press($w['tenant']->fresh(), '/start');

        $this->assertStringContainsString('remove_keyboard', $back['json'], 'the keyboard must be taken away');
        $this->assertSame([], $back['keyboard'], 'and none drawn in its place');
    }

    /** A shop that never used the feature must still say nothing to anybody. */
    public function test_a_shop_that_never_used_it_says_nothing_when_it_is_off(): void
    {
        $w = $this->world();
        ReplyMenu::setEnabled($w['tenant'], false);

        $body = $this->press($w['tenant']->fresh(), '/start')['json'];

        $this->assertStringNotContainsString('remove_keyboard', $body);
        $this->assertStringNotContainsString('غیرفعال شد', $body);
    }

    // ── the admin's own bottom keyboard ─────────────────────────────────────────────────────

    /**
     * «برای کاربر اینجوری میاد … برای ادمین به منو دیگه میاد» — the two halves of one root cause.
     *
     * A dead label does not fail the same way for both people. A customer's unrouted text answers
     * «برای شروع دستور /start را بزنید»; an ADMIN's is offered to AdminSearchScreen first, which
     * answers with a menu of search hits — so the same broken button looked like two different bugs,
     * and neither looked like «the label did not match».
     *
     * With the labels matching, an admin gets the same navigation as a customer, plus «🔧 مدیریت
     * ربات» — which must open the panel rather than search for the words «مدیریت ربات».
     */
    public function test_an_admin_gets_navigation_from_the_bottom_keyboard_not_a_search(): void
    {
        $w = $this->world(emoji: true);
        // The customer of this fixture IS the admin here: same person, admin rights.
        $w['tenant']->update(['branding' => array_merge($w['tenant']->branding, ['admin_ids' => [self::CUSTOMER]])]);
        $tenant = $w['tenant']->fresh();

        $start = $this->press($tenant, '/start');
        $this->assertContains('مدیریت ربات', $start['keyboard'], 'an admin gets the panel row');

        $panel = $this->press($tenant, 'مدیریت ربات');
        $this->assertFalse($panel['dead']);
        // The hub's own words, not merely a message containing «مدیریت» — an unrouted label reaches
        // AdminSearchScreen, whose answer to «مدیریت ربات» also mentions it. That near-miss is what
        // «برای ادمین به منو دیگه میاد» describes, so the assertion has to tell the two apart.
        $this->assertStringContainsString('دنبال چیزی می‌گردید؟', $panel['json'], 'the admin hub itself opened');

        $buy = $this->press($tenant, 'خرید سرویس');
        $this->assertFalse($buy['dead'], 'and the shop is still navigable as a customer would');
        $this->assertContains('آلمان', $buy['keyboard']);

        $server = $this->press($tenant, 'آلمان');
        $this->assertFalse($server['dead'], 'a server must open for an admin too, not run a search');
        $this->assertContains('یک‌ماهه', $server['keyboard']);
    }

    // ── the second trap: a step armed by the tap itself ─────────────────────────────────────

    /**
     * Opening a plan from the bottom menu arms «🏷 نام اشتراک» — and every button then answered it.
     *
     * The naming step is armed by the very tap that opens a plan, so from that moment the customer
     * was holding a keyboard of plans, «🔙 بازگشت» and «🏠 منوی اصلی» in which every button replied
     * «❌ این نام قابل استفاده نیست»: the bottom keyboard had become a text field. The only way out
     * was the inline «❌ لغو», which scrolls away with the message it arrived on.
     */
    public function test_a_bottom_button_escapes_a_step_the_tap_itself_armed(): void
    {
        $w = $this->world();
        $this->press($w['tenant'], '🛒 خرید سرویس');
        $this->press($w['tenant'], '🖥 آلمان');
        $plans = $this->press($w['tenant'], '📦 یک‌ماهه')['pressable'];
        $plan = $this->firstProduct($plans);

        $opened = $this->press($w['tenant'], $plan);
        $this->assertFalse($opened['dead'], 'the plan itself must open');
        $this->assertNotSame('', (string) ($w['user']->fresh()->meta['awaiting'] ?? ''), 'buying arms a step');

        $home = $this->press($w['tenant'], '🏠 منوی اصلی');

        $this->assertFalse($home['dead'], 'the way home must not be read as a subscription name');
        $this->assertStringNotContainsString('قابل استفاده نیست', $home['json']);
        $this->assertContains('🛒 خرید سرویس', $home['keyboard'], 'the top level is back');
        $this->assertSame('', (string) ($w['user']->fresh()->meta['awaiting'] ?? ''), 'and the step was abandoned');
    }

    /**
     * The other half of that trade: a real answer still belongs to the wizard.
     *
     * A tap wins over an armed step, so this is the case that must not regress — «ali» is not a label
     * on anybody's keyboard, and the naming step must still receive it.
     */
    public function test_a_typed_answer_still_reaches_the_step_it_was_asked_for(): void
    {
        $w = $this->world();
        $this->press($w['tenant'], '🛒 خرید سرویس');
        $this->press($w['tenant'], '🖥 آلمان');
        $plans = $this->press($w['tenant'], '📦 یک‌ماهه')['pressable'];
        $this->press($w['tenant'], $this->firstProduct($plans));

        $answer = $this->press($w['tenant'], 'ali');

        $this->assertFalse($answer['dead']);
        $this->assertStringNotContainsString('قابل استفاده نیست', $answer['json'], 'a plain word is a valid name');
        // The purchase moved on to paying for it, which is the step after the name.
        $this->assertMatchesRegularExpression('/ali|پرداخت|کیف پول/u', $answer['json']);
    }

    /** The first real product on a plan keyboard — anything that is not the navigation row. */
    private function firstProduct(array $labels): string
    {
        foreach ($labels as $label) {
            if (! in_array($label, ['بازگشت', '🔙 بازگشت', 'منوی اصلی', '🏠 منوی اصلی'], true)) {
                return $label;
            }
        }

        $this->fail('the plan keyboard had nothing on it but the way out');
    }

    // ── every button, both shops ────────────────────────────────────────────────────────────

    /**
     * Walk the whole bottom-menu tree and press everything on it. No dead buttons, either shop.
     *
     * This is the mandate rather than a single case: a label that renders on a bottom keyboard and
     * does not route is a bug wherever it is, and the tree is small enough to visit exhaustively.
     * Each node is reached by replaying the path to it, because the map that routes a tap lives on
     * the customer's row and moves as they walk.
     */
    public function test_no_button_on_any_reachable_bottom_keyboard_is_dead(): void
    {
        foreach ([false, true] as $emoji) {
            $w = $this->world(emoji: $emoji);
            $shop = $emoji ? 'premium-emoji shop' : 'plain shop';

            $top = $this->press($w['tenant'], '/start')['pressable'];
            $this->assertNotEmpty($top, "{$shop}: no bottom keyboard was installed at all");

            $visited = [];
            foreach ($top as $label) {
                $this->walk($w['tenant'], [$label], $visited, $shop, depth: 1);
            }

            // A guard on the guard: if a rename or a switch ever empties the tree, this test would
            // pass by visiting nothing at all. The plain shop's tree is 20-odd nodes.
            // A guard on the guard: a rename or a switch that emptied the tree would otherwise let
            // this test pass by visiting nothing. Every branch of this fixture's menu has content.
            foreach ([
                '🛒 خرید سرویس › 🖥 آلمان › 📦 یک‌ماهه',
                '📦 سرویس‌های من › 🟢 ali_1',
                '👛 حساب من › 💳 شارژ کیف پول',
                '🆘 پشتیبانی › 🟢 تیکت #'.$w['ticket']->id,
                '📚 راهنما › ❓ چطور وصل شوم؟',
            ] as $branch) {
                $this->assertNotEmpty(
                    array_filter(array_keys($visited), fn (string $k): bool => $this->sameWalk($k, $branch)),
                    "{$shop}: «{$branch}» was never reached — the walk is not covering the tree"
                );
            }
        }
    }

    /**
     * Is this walked path the branch we expected, allowing for the lifted emoji?
     *
     * A premium-emoji shop's buttons arrive without their first emoji, so «🖥 آلمان» is walked as
     * «آلمان». Comparing on the words alone lets one expectation cover both shops, which is the
     * point: the two must offer the SAME tree.
     */
    private function sameWalk(string $walked, string $expected): bool
    {
        $strip = function (string $s): string {
            $s = (string) preg_replace('/[\p{So}\p{Sk}\x{FE0F}\x{200D}]/u', '', $s);

            // Removing an emoji leaves the space that followed it, so the gaps are collapsed too —
            // «🛒 خرید سرویس › 🖥 آلمان» and «خرید سرویس › آلمان» are the same branch.
            return trim((string) preg_replace('/\s+/u', ' ', $s));
        };

        return $strip($walked) === $strip($expected);
    }

    /**
     * Press one path, then everything the keyboard it produced offers.
     *
     * Depth 4 covers the deepest branch the bottom menu has (buy → server → category → plan), and
     * `$visited` is keyed by the path so two servers holding the same categories are not walked twice.
     */
    private function walk(Tenant $tenant, array $path, array &$visited, string $shop, int $depth): void
    {
        $key = implode(' › ', $path);
        if (isset($visited[$key]) || $depth > 4) {
            return;
        }
        $visited[$key] = true;

        $result = $this->keyboardAfter($tenant, $path);

        $this->assertFalse(
            $result['dead'],
            "{$shop}: pressing «{$key}» answered «press /start» — that button is dead."
        );

        if ($depth === 4) {
            return;
        }

        foreach ($result['pressable'] as $label) {
            // «بازگشت» and «منوی اصلی» are asserted on their own above; following them here would
            // walk the tree backwards forever.
            if (in_array($label, ['بازگشت', '🔙 بازگشت', 'منوی اصلی', '🏠 منوی اصلی'], true)) {
                continue;
            }
            $this->walk($tenant, [...$path, $label], $visited, $shop, $depth + 1);
        }
    }
}
