<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\AdminMap;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\AdminNav;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The admin tree: seven hubs drawn from one table, and a search for when the tree is not enough.
 *
 * «در خیلی قسمت‌های ادمین گیج می‌شوند و پیدا کردن آپشن‌ها سخت است.»
 *
 * Three things had to be true for that to stop being the case, and each is asserted here because each
 * is the sort of thing that decays silently:
 *
 *  1. A row's scope must match the guard on the screen behind it. A button that appears and then
 *     refuses is worse than one that is hidden — it teaches the operator that the panel lies.
 *  2. Every hub must SAY what is inside it. The blurbs are the body text; a row without one is a
 *     button whose meaning you can only learn by tapping it.
 *  3. Whatever the grouping, somebody will guess wrong. The search is the escape hatch, and it has to
 *     find things by the words an operator actually types.
 *
 * BotUiIntegrityTest scans Bot/Screens for literal keyboards; the rows here are data in
 * Kernel\AdminMap, so its label-budget and dead-callback guards cannot see them. The equivalents are
 * repeated below rather than left uncovered.
 */
class AdminNavigationTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private const SCOPED = 901;

    private const CUSTOMER = 5551;

    /** @param  array<string,list<string>>  $scopes */
    private function shop(array $scopes = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => [
                'name' => 'Shop',
                'admin_ids' => [self::OWNER, self::SCOPED],
                'admin_scopes' => $scopes,
            ],
        ]);
        foreach ([self::OWNER, self::SCOPED, self::CUSTOMER] as $id) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $id, 'first_name' => 'A']);
        }

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
    {
        return $this->dispatch($tenant, $from, [
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ]);
    }

    private function say(Tenant $tenant, string $text, int $from = self::OWNER): string
    {
        return $this->dispatch($tenant, $from, [
            'message' => [
                'message_id' => 2, 'date' => 1000, 'text' => $text,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]);
    }

    /** @param  array<string,mixed>  $payload */
    private function dispatch(Tenant $tenant, int $from, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    // ── The table itself ────────────────────────────────────────────────

    /**
     * Every row points at a callback the bot actually registers.
     *
     * The sibling of BotUiIntegrityTest's literal-callback sweep, which cannot see these because they
     * are strings in a const rather than `callback_data:` in a keyboard.
     */
    public function test_every_row_in_the_map_has_a_registered_handler(): void
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->shop());

        $source = file_get_contents(app_path('Bot/BotHandlers.php'));
        preg_match_all("/onCallbackQueryData\(\s*'([^']+)'/", $source, $m);
        $routes = $m[1];

        foreach (AdminMap::all() as $item) {
            $matched = false;
            foreach ($routes as $route) {
                $pattern = preg_replace('/\\\\\{[^}]+\\\\\}/', '[^:]+', preg_quote($route, '/'));
                if (preg_match('/^'.$pattern.'$/', $item['cb']) === 1) {
                    $matched = true;
                    break;
                }
            }
            $this->assertTrue($matched, "AdminMap row [{$item['label']}] points at [{$item['cb']}], which nothing handles.");
        }
    }

        /** Telegram lays a row's buttons edge to edge; past these budgets a Persian label wraps. */
    public function test_no_row_in_the_map_is_too_wide_to_read(): void
    {
        $budget = [1 => 34, 2 => 24];
        $offenders = [];

        foreach (array_keys(AdminMap::ITEMS) as $hub) {
            foreach (AdminMap::rows($hub, fn () => true) as $row) {
                foreach ($row as $item) {
                    $width = mb_strlen($item['label']);
                    if ($width > $budget[count($row)]) {
                        $offenders[] = "{$hub}: «{$item['label']}» is {$width} chars in a ".count($row).'-up row';
                    }
                }
            }
        }

        $this->assertSame([], $offenders, "Labels that will wrap:\n".implode("\n", $offenders));
    }

    /** Every destination says what it is, and no two on one hub are called the same thing. */
    public function test_every_destination_is_described_and_uniquely_named(): void
    {
        $seenCallbacks = [];
        foreach (AdminMap::all() as $item) {
            $this->assertNotSame('', trim($item['blurb']), "«{$item['label']}» has no description.");
            $this->assertArrayNotHasKey($item['cb'], $seenCallbacks, "[{$item['cb']}] is listed twice in AdminMap.");
            $seenCallbacks[$item['cb']] = true;
        }

        foreach (AdminMap::ITEMS as $hub => $items) {
            $labels = array_column($items, 'label');
            $this->assertSame(array_unique($labels), $labels, "Two rows on {$hub} carry the same label.");

            // The leading emoji is how a row is recognised at a glance, and a repeat scattered down a
            // hub undoes that: «🎁 تست رایگان», «🎁 کد هدیه» and «🎁 هدیه گروهی» all sat on one hub
            // at once and none of them meant anything.
            //
            // A repeat INSIDE one row is the opposite — «📥 خروجی سفارش‌ها | 📥 خروجی پرداخت‌ها» is
            // two halves of one feature, and the shared icon is what says so. So the emoji of a
            // two-up row counts once.
            $emoji = [];
            foreach (AdminMap::rows($hub, fn () => true) as $row) {
                foreach (array_unique(array_map(fn (array $i) => mb_substr($i['label'], 0, 1), $row)) as $glyph) {
                    $emoji[] = $glyph;
                }
            }
            $this->assertSame(array_unique($emoji), $emoji, "Two unrelated rows on {$hub} lead with the same emoji.");
        }
    }

    /** Every hub a screen can name as its parent is a hub that exists, and vice versa. */
    /**
     * A hub entry describes a hub. It never holds a BUTTON.
     *
     * `HUBS` and `ITEMS` are keyed identically, one array level apart, and a row pasted into the
     * wrong one fails completely silently: `rows()` reads only ITEMS, so no button is drawn;
     * `search()` reads only ITEMS, so the word finds nothing; `scopesOf()` reads only ITEMS, so the
     * hub does not even learn it holds that scope. «📊 کنسول آمار» lived in HUBS['admin:finance']
     * that way — a screen with a registered callback, a FeatureBook entry and its own test file that
     * no admin could reach from anywhere in the panel.
     *
     * A hub's keys are all strings; a row is a list entry. So the mistake is exactly «a numeric key».
     */
    public function test_no_hub_entry_hides_a_row_that_belongs_in_its_item_list(): void
    {
        foreach (AdminMap::HUBS as $hub => $meta) {
            foreach (array_keys($meta) as $key) {
                $this->assertIsString(
                    $key,
                    "HUBS[{$hub}] contains a list entry — a row pasted one level too high. "
                    ."Move it into AdminMap::ITEMS['{$hub}'], where it will be drawn and indexed.",
                );
            }
        }
    }

    public function test_hub_labels_and_hubs_agree(): void
    {
        foreach (array_keys(AdminMap::HUBS) as $hub) {
            $this->assertArrayHasKey($hub, AdminNav::SECTION_LABELS, "{$hub} has no back-button label.");
        }
        foreach (array_keys(AdminNav::SECTION_LABELS) as $hub) {
            $this->assertArrayHasKey($hub, AdminMap::HUBS, "AdminNav names {$hub}, which is not a hub.");
        }
    }

    // ── What the operator sees ──────────────────────────────────────────

    public function test_the_root_menu_lists_every_hub_with_a_line_saying_what_it_holds(): void
    {
        $tenant = $this->shop();
        $body = $this->tap($tenant, 'admin:menu');

        foreach (AdminMap::HUBS as $callback => $hub) {
            // A hub inside another one («🛠 ابزارها» under «⚙️ تنظیمات و ابزارها») is a row on its
            // parent, with its line there, not a root door.
            if (isset($hub['parent'])) {
                $parent = $this->tap($tenant, $hub['parent']);
                $this->assertStringContainsString($callback, $parent, "{$callback} is missing from {$hub['parent']}.");
                $this->assertStringNotContainsString($callback, $body, "{$callback} hangs inside {$hub['parent']} and must not be a root door too.");

                continue;
            }
            $this->assertStringContainsString($callback, $body, "{$callback} is missing from the root menu.");
            $this->assertStringContainsString($hub['blurb'], $body, "{$callback} is listed without saying what it is.");
        }
    }

    public function test_each_hub_indexes_its_own_rows(): void
    {
        $tenant = $this->shop();

        foreach (AdminMap::ITEMS as $hub => $items) {
            $body = $this->tap($tenant, $hub);
            foreach ($items as $item) {
                $this->assertStringContainsString($item['cb'], $body, "{$item['label']} is missing from {$hub}.");
                $this->assertStringContainsString($item['blurb'], $body, "{$item['label']} on {$hub} is a button with no explanation.");
            }
        }
    }

    /**
     * An admin scoped to `panels` can reach a panel.
     *
     * They could not: «🖥 پنل‌ها» sat on a hub the root menu gated on `catalog`, so the hub was hidden
     * from them and the panel with it — the one scope that exists for exactly this person led nowhere.
     */
    public function test_a_panels_only_admin_reaches_the_panels(): void
    {
        $tenant = $this->shop([(string) self::SCOPED => ['panels']]);

        $root = $this->tap($tenant, 'admin:menu', self::SCOPED);
        $this->assertStringContainsString('admin:vpn', $root);

        $hub = $this->tap($tenant, 'admin:vpn', self::SCOPED);
        $this->assertStringContainsString('admin:panels', $hub);
        $this->assertStringNotContainsString('admin:plans', $hub, 'plans are `catalog`, which this admin does not hold');
    }

    /** A ticket agent sees the support desk and nothing about wallets. */
    public function test_a_tickets_only_admin_sees_a_hub_that_is_about_support(): void
    {
        $tenant = $this->shop([(string) self::SCOPED => ['tickets']]);

        $hub = $this->tap($tenant, 'admin:people', self::SCOPED);

        $this->assertStringContainsString('admin:tickets', $hub);
        $this->assertStringContainsString('admin:supportcfg', $hub);
        $this->assertStringNotContainsString('admin:users', $hub);
        $this->assertStringNotContainsString('admin:resellers', $hub);
    }

    /** Managing other admins is not something a scoped admin can be delegated. */
    public function test_a_scoped_admin_is_not_shown_the_door_to_the_admin_list(): void
    {
        $tenant = $this->shop([(string) self::SCOPED => ['users', 'tickets']]);

        $this->assertStringNotContainsString('admin:admins', $this->tap($tenant, 'admin:people', self::SCOPED));
        $this->assertStringContainsString('admin:admins', $this->tap($tenant, 'admin:people', self::OWNER));
    }

    // ── The search ──────────────────────────────────────────────────────

    public function test_searching_finds_a_screen_by_a_word_that_is_not_on_its_button(): void
    {
        $tenant = $this->shop();

        // «پورسانت» appears on no button anywhere; it is what a seller calls the referral commission.
        $body = $this->say($tenant, 'پورسانت');

        $this->assertStringContainsString('admin:referral', $body);
        $this->assertStringNotContainsString('برای شروع دستور', $body);
    }

    /**
     * A customer's dead link is answered by «🔍 جستجوی مشتری» (LinkTrace), and the operator holding
     * one thinks «link», not «customer» — the search has to send them there.
     */
    public function test_searching_for_a_dead_link_leads_to_customer_search(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('ausearch', $this->say($tenant, 'لینک اشتراک'));
        $this->assertStringContainsString('ausearch', $this->say($tenant, 'لینک خراب'));
    }

    public function test_searching_finds_a_screen_buried_inside_another_one(): void
    {
        $tenant = $this->shop();

        // Planned maintenance used to live under «اعلان‌ها», which nobody would guess.
        $this->assertStringContainsString('admin:maintenance', $this->say($tenant, 'تعمیرات'));
        // The referral reward is a row inside the referral section.
        $this->assertStringContainsString('admin:refreward', $this->say($tenant, 'پاداش معرف'));
    }

    /** «پنل ها» and «پنل‌ها» are the same word; so are «کيف» typed on an Arabic keyboard and «کیف». */
    public function test_searching_ignores_the_ways_persian_is_spelled(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('admin:panels', $this->say($tenant, 'پنل ها'));
        $this->assertStringContainsString('admin:panels', $this->say($tenant, 'پنل‌ها'));
        // ي and ك are the Arabic forms of ی and ک — the same word to the person typing it.
        $this->assertStringContainsString('admin:tickets', $this->say($tenant, 'تيكت'));
    }

    /** A result an admin could not open must not be offered to them. */
    public function test_the_search_never_offers_a_door_this_admin_cannot_open(): void
    {
        $tenant = $this->shop([(string) self::SCOPED => ['tickets']]);

        $body = $this->say($tenant, 'پنل', self::SCOPED);

        $this->assertStringNotContainsString('admin:panels', $body);
    }

    /** A customer typing into the shop gets the shop, not a staff directory. */
    public function test_a_customer_typing_a_setting_name_learns_nothing_about_the_panel(): void
    {
        $tenant = $this->shop();

        $body = $this->say($tenant, 'تخفیف', self::CUSTOMER);

        $this->assertStringNotContainsString('admin:discounts', $body);
        $this->assertStringContainsString('برای شروع دستور', $body);
    }

    /** An ordinary message is still an ordinary message. */
    public function test_a_word_that_matches_nothing_falls_through_to_the_usual_answer(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('برای شروع دستور', $this->say($tenant, 'سلام'));
    }

    /**
     * A customer can be found by the number the operator was given.
     *
     * The docblock on UserAdminScreen has claimed this for months and the query did not do it, so an
     * operator holding a phone number off a bank statement had to page the whole customer list. Both
     * sides are matched on their last nine digits, because «۰۹۱۲…», «+98912…» and «912…» are one
     * number written three ways.
     */
    public function test_a_customer_can_be_found_by_their_phone_number(): void
    {
        $tenant = $this->shop();
        BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)
            ->update(['phone' => '+989121234567', 'first_name' => 'Reza']);

        foreach (['09121234567', '+989121234567', '989121234567', '۰۹۱۲۱۲۳۴۵۶۷'] as $typed) {
            $this->tap($tenant, 'ausearch');
            $this->assertStringContainsString(
                'auser:',
                $this->say($tenant, $typed),
                "«{$typed}» is the same number and must find the same customer.",
            );
        }

        // And the digits inside a name are not an id: «Reza9121234567» is not customer 9121234567.
        $this->tap($tenant, 'ausearch');
        $this->assertStringContainsString('یافت نشد', $this->say($tenant, 'Zzz9121234567'));
    }

    public function test_slash_admin_opens_the_panel_for_an_admin_and_the_shop_for_anyone_else(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('admin:vpn', $this->say($tenant, '/admin'));
        $this->assertStringNotContainsString('admin:vpn', $this->say($tenant, '/admin', self::CUSTOMER));
    }
}
