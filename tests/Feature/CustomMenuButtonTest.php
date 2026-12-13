<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\CustomMenuButtons;
use App\Support\MainMenuLayout;
use App\Support\ReplyMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Buttons the shop invents, and the guard that keeps them from becoming a route nobody wrote.
 *
 * `MainMenuLayout::BUTTONS` is a closed registry because every id in it names a screen this
 * application can draw; an id out of tenant data reaching a `callback_data` is how a crafted button
 * becomes an action. So the interesting assertions here are not «the button appears» — they are the
 * ones about what happens to an id nobody should have been able to save.
 */
class CustomMenuButtonTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5551;

    private function tenant(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);
    }

    private function send(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        // The production send path. Premium-emoji markup is rendered or reduced to its glyph HERE, so
        // a test without it cannot tell a working tag from one printed at the reader.
        BotFactory::normalizeOutgoing($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    // ── the wizard ──────────────────────────────────────────────────────

    public function test_an_admin_builds_a_link_button_in_three_steps(): void
    {
        $tenant = $this->tenant();

        $this->tap($tenant, 'cbtnadd');
        $this->send($tenant->fresh(), '📣 کانال ما');
        $this->tap($tenant->fresh(), 'cbtnkind:url');
        $this->send($tenant->fresh(), 'https://t.me/mychannel');

        $buttons = CustomMenuButtons::of($tenant->fresh());

        $this->assertCount(1, $buttons);
        $button = reset($buttons);
        $this->assertSame('📣 کانال ما', $button['label']);
        $this->assertSame('url', $button['kind']);
        $this->assertSame('https://t.me/mychannel', $button['value']);
    }

    public function test_a_text_button_keeps_the_paragraph_it_was_given(): void
    {
        // The value is routed RAW: a «قوانین» button's message is a paragraph and its line breaks are
        // its paragraphs. Trimming them would tidy the input by destroying it.
        $tenant = $this->tenant();

        $this->tap($tenant, 'cbtnadd');
        $this->send($tenant->fresh(), '📜 قوانین');
        $this->tap($tenant->fresh(), 'cbtnkind:text');
        $this->send($tenant->fresh(), "خط اول\n\nخط دوم");

        $buttons = CustomMenuButtons::of($tenant->fresh());
        $button = reset($buttons);
        $this->assertSame("خط اول\n\nخط دوم", $button['value']);
    }

    public function test_an_address_telegram_would_open_against_the_customers_own_app_is_refused(): void
    {
        // `tg://` is accepted by Telegram and drives the CLIENT — resolve, settings pages. A shop's
        // menu is not the place to put an instruction to somebody's app.
        $this->assertNull(CustomMenuButtons::cleanUrl('tg://resolve?domain=x'));
        $this->assertNull(CustomMenuButtons::cleanUrl('javascript:alert(1)'));
        $this->assertNull(CustomMenuButtons::cleanUrl('not a url'));
        $this->assertSame('https://t.me/x', CustomMenuButtons::cleanUrl(' https://t.me/x '));
    }

    public function test_a_bad_url_is_re_asked_rather_than_saved(): void
    {
        $tenant = $this->tenant();

        $this->tap($tenant, 'cbtnadd');
        $this->send($tenant->fresh(), '🌐 سایت');
        $this->tap($tenant->fresh(), 'cbtnkind:url');
        $body = $this->send($tenant->fresh(), 'tg://resolve?domain=x');

        $this->assertStringContainsString('معتبر نیست', $body);
        $this->assertSame([], CustomMenuButtons::of($tenant->fresh()));
    }

    public function test_a_shop_cannot_bury_its_own_menu(): void
    {
        $tenant = $this->tenant();
        $buttons = [];
        for ($i = 1; $i <= CustomMenuButtons::MAX + 3; $i++) {
            $buttons['c_'.$i] = ['id' => 'c_'.$i, 'label' => "b{$i}", 'kind' => 'text', 'value' => 'x'];
        }
        CustomMenuButtons::save($tenant, $buttons);

        $this->assertCount(CustomMenuButtons::MAX, CustomMenuButtons::of($tenant->fresh()));
        $this->assertTrue(CustomMenuButtons::full($tenant->fresh()));
    }

    // ── the layout accepts them, and only them ──────────────────────────

    public function test_a_new_button_lands_at_the_end_of_the_menu_by_itself(): void
    {
        // Appending is what makes «add a button» a complete action; the bottom is the one place that
        // cannot displace something the seller already arranged.
        $tenant = $this->tenant();
        CustomMenuButtons::add($tenant, '📣 کانال', 'url', 'https://t.me/c');

        $rows = MainMenuLayout::forTenant($tenant->fresh())['rows'];

        $this->assertSame(['c_1'], end($rows));
    }

    public function test_a_custom_button_can_be_moved_coloured_and_hidden_like_any_other(): void
    {
        $tenant = $this->tenant();
        $id = CustomMenuButtons::add($tenant, '📣 کانال', 'url', 'https://t.me/c');

        MainMenuLayout::save($tenant->fresh(), [
            'rows' => [[$id, 'buy'], ['wallet']],
            'styles' => [$id => 'success'],
            'hidden' => [],
        ]);
        $layout = MainMenuLayout::forTenant($tenant->fresh());

        $this->assertSame([$id, 'buy'], $layout['rows'][0], 'a custom id survives a save');
        $this->assertSame('success', $layout['styles'][$id]);
        $this->assertTrue(MainMenuLayout::isVisible($layout, $id));

        $hidden = MainMenuLayout::toggleVisible($layout, $id);
        $this->assertFalse(MainMenuLayout::isVisible($hidden, $id));
    }

    /**
     * «دکمه‌ی دلخواه … قابلیت تغییر رنگ رو نداره» — the colour WAS saved, and then lost on the next edit
     * of any other button: each editor action normalized the layout with only the button it acted on
     * allowed as a custom id, so every OTHER custom button dropped out of the rows, styles and hidden
     * list, and save() appended it back at the bottom, plain and switched on.
     */
    public function test_editing_another_button_keeps_a_custom_buttons_colour_place_and_switch(): void
    {
        $tenant = $this->tenant();
        $channel = CustomMenuButtons::add($tenant, '📣 کانال', 'url', 'https://t.me/c');
        $rules = CustomMenuButtons::add($tenant->fresh(), '📜 قوانین', 'text', 'قوانین ما');

        $this->tap($tenant->fresh(), "mlstyle:{$channel}:success");
        $this->tap($tenant->fresh(), "mltoggle:{$rules}");
        $before = MainMenuLayout::forTenant($tenant->fresh());
        $this->assertSame('success', $before['styles'][$channel] ?? null);
        $this->assertFalse(MainMenuLayout::isVisible($before, $rules));

        // Every editor action, on a built-in button and on the other custom one.
        $this->tap($tenant->fresh(), 'mlstyle:buy:primary');
        $this->tap($tenant->fresh(), 'mltoggle:wallet');
        $this->tap($tenant->fresh(), 'mlmove:buy:next');
        $this->tap($tenant->fresh(), 'mlrow:services');
        $this->tap($tenant->fresh(), "mlstyle:{$rules}:danger");

        $after = MainMenuLayout::forTenant($tenant->fresh());
        $this->assertSame('success', $after['styles'][$channel] ?? null, 'the custom colour survives other edits');
        $this->assertSame('danger', $after['styles'][$rules] ?? null);
        $this->assertSame('primary', $after['styles']['buy'] ?? null);
        $this->assertFalse(MainMenuLayout::isVisible($after, $rules), 'a hidden custom button stays hidden');
        // Its place in the reading order, not its row number: «mlrow:services» splitting a row above it
        // is meant to push every later row down by one.
        $this->assertSame(
            array_search($channel, array_merge(...$before['rows']), true),
            array_search($channel, array_merge(...$after['rows']), true),
            'it stays where the seller put it',
        );

        // And the customer's menu draws it in that colour.
        $styleOfLink = null;
        foreach (explode("\n", trim($this->send($tenant->fresh(), '/start', self::CUSTOMER))) as $line) {
            $markup = json_decode($line, true)['reply_markup'] ?? [];
            $markup = is_string($markup) ? json_decode($markup, true) : $markup;
            foreach (array_merge(...($markup['inline_keyboard'] ?? [[]])) as $button) {
                if (($button['url'] ?? null) === 'https://t.me/c') {
                    $styleOfLink = $button['style'] ?? null;
                }
            }
        }
        $this->assertSame('success', $styleOfLink);
    }

    /** A scheduled switch flips one button through the same mutator, so it had the same leak. */
    public function test_a_scheduled_toggle_of_a_built_in_button_keeps_custom_buttons_intact(): void
    {
        $tenant = $this->tenant();
        $channel = CustomMenuButtons::add($tenant, '📣 کانال', 'url', 'https://t.me/c');
        MainMenuLayout::save($tenant->fresh(), ['rows' => [[$channel], ['buy']], 'styles' => [$channel => 'primary'], 'hidden' => []]);

        $layout = MainMenuLayout::toggleVisible(MainMenuLayout::forTenant($tenant->fresh()), 'trial');

        $this->assertSame([$channel], $layout['rows'][0]);
        $this->assertSame('primary', $layout['styles'][$channel] ?? null);
    }

    public function test_an_id_the_shop_does_not_own_is_dropped_from_the_layout(): void
    {
        // The reason custom ids are passed IN rather than added to BUTTONS: the allow-list is still
        // an allow-list, and «c_99» belongs to no button here.
        $tenant = $this->tenant();
        CustomMenuButtons::add($tenant, '📣 کانال', 'url', 'https://t.me/c');

        MainMenuLayout::save($tenant->fresh(), [
            'rows' => [['c_1', 'c_99'], ['buy']],
            'styles' => ['c_99' => 'danger'],
            'hidden' => ['c_99'],
        ]);
        $layout = MainMenuLayout::forTenant($tenant->fresh());

        $flat = collect($layout['rows'])->flatten()->all();
        $this->assertContains('c_1', $flat);
        $this->assertNotContains('c_99', $flat);
        $this->assertArrayNotHasKey('c_99', $layout['styles']);
        $this->assertNotContains('c_99', $layout['hidden']);
    }

    public function test_deleting_a_button_takes_its_colour_and_hidden_flag_with_it(): void
    {
        // Otherwise re-adding a button would inherit a colour and a hidden flag from a button the
        // seller deleted — and «I made a new button and it is invisible» is impossible to debug.
        $tenant = $this->tenant();
        $id = CustomMenuButtons::add($tenant, '📣 کانال', 'url', 'https://t.me/c');
        MainMenuLayout::save($tenant->fresh(), [
            'rows' => [[$id], ['buy']],
            'styles' => [$id => 'danger'],
            'hidden' => [$id],
        ]);

        CustomMenuButtons::remove($tenant->fresh(), $id);
        $layout = MainMenuLayout::forTenant($tenant->fresh());

        $this->assertNotContains($id, collect($layout['rows'])->flatten()->all());
        $this->assertArrayNotHasKey($id, $layout['styles']);
        $this->assertNotContains($id, $layout['hidden']);
    }

    public function test_a_deleted_ids_number_is_never_reused(): void
    {
        // «highest + 1», not «count + 1»: after a delete those differ, and a reused id would attach a
        // new button to the position and colour the old one left behind.
        $tenant = $this->tenant();
        $first = CustomMenuButtons::add($tenant, 'a', 'text', 'x');
        $second = CustomMenuButtons::add($tenant->fresh(), 'b', 'text', 'y');
        CustomMenuButtons::remove($tenant->fresh(), $second);

        $third = CustomMenuButtons::add($tenant->fresh(), 'c', 'text', 'z');

        $this->assertSame('c_1', $first);
        $this->assertSame('c_2', $second);
        $this->assertSame('c_3', $third, 'the deleted number is not handed out again');
    }

    // ── what the customer sees ──────────────────────────────────────────

    public function test_the_customers_menu_shows_a_link_button_as_a_link(): void
    {
        $tenant = $this->tenant();
        CustomMenuButtons::add($tenant, '📣 کانال ما', 'url', 'https://t.me/mychannel');

        $body = $this->send($tenant->fresh(), '/start', from: self::CUSTOMER);

        $this->assertStringContainsString('کانال ما', $body);
        $this->assertStringContainsString('https://t.me/mychannel', $body);
    }

    public function test_a_text_button_sends_what_the_seller_wrote(): void
    {
        $tenant = $this->tenant();
        $id = CustomMenuButtons::add($tenant, '📜 قوانین', 'text', 'قانون اول: احترام.');

        $body = $this->tap($tenant->fresh(), "cbtn:{$id}", from: self::CUSTOMER);

        $this->assertStringContainsString('قانون اول', $body);
    }

    public function test_a_button_the_shop_deleted_answers_politely_instead_of_crashing(): void
    {
        // Callback data lives in a message on a customer's phone forever.
        $tenant = $this->tenant();

        $body = $this->tap($tenant, 'cbtn:c_42', from: self::CUSTOMER);

        $this->assertStringContainsString('در دسترس نیست', $body);
    }

    public function test_a_hidden_custom_button_is_not_drawn_for_a_customer(): void
    {
        $tenant = $this->tenant();
        $id = CustomMenuButtons::add($tenant, '📣 کانال ما', 'url', 'https://t.me/mychannel');
        $layout = MainMenuLayout::forTenant($tenant->fresh());
        $layout['hidden'][] = $id;
        MainMenuLayout::save($tenant->fresh(), $layout);

        $body = $this->send($tenant->fresh(), '/start', from: self::CUSTOMER);

        $this->assertStringNotContainsString('کانال ما', $body);
    }

    // ── the bottom keyboard ─────────────────────────────────────────────

    public function test_the_bottom_keyboard_carries_custom_buttons_too(): void
    {
        // visibleRows() used to intersect with BUTTONS, which silently dropped every custom button
        // before it reached this keyboard.
        $tenant = $this->tenant();
        $id = CustomMenuButtons::add($tenant, '📣 کانال ما', 'url', 'https://t.me/c');
        ReplyMenu::setEnabled($tenant->fresh(), true);

        $keyboard = ReplyMenu::keyboard(
            $tenant->fresh(),
            ['buy', 'wallet', $id],
            isAdmin: false,
        );

        $labels = collect($keyboard->keyboard)->flatten(1)->map(fn ($b) => $b->text)->all();
        $this->assertContains('📣 کانال ما', $labels);
    }

    public function test_a_tapped_custom_label_resolves_to_its_own_action(): void
    {
        $tenant = $this->tenant();
        $id = CustomMenuButtons::add($tenant, '📜 قوانین', 'text', 'متن قوانین');
        ReplyMenu::setEnabled($tenant->fresh(), true);

        $this->assertSame("cbtn:{$id}", ReplyMenu::actionFor($tenant->fresh(), '📜 قوانین'));
        $this->assertNull(ReplyMenu::actionFor($tenant->fresh(), 'قوانین'), 'the whole label, emoji included');
    }

    // ── who may edit them ───────────────────────────────────────────────

    public function test_a_customer_cannot_reach_the_editor_or_create_a_button(): void
    {
        $tenant = $this->tenant();

        $this->tap($tenant, 'cbtnadd', from: self::CUSTOMER);
        $this->send($tenant->fresh(), '😈 hacked', from: self::CUSTOMER);
        $this->tap($tenant->fresh(), 'cbtnkind:url', from: self::CUSTOMER);
        $this->send($tenant->fresh(), 'https://evil.example', from: self::CUSTOMER);

        $this->assertSame([], CustomMenuButtons::of($tenant->fresh()));
    }

    public function test_an_admin_edits_a_label_and_a_value_in_place(): void
    {
        $tenant = $this->tenant();
        $id = CustomMenuButtons::add($tenant, '📣 کانال', 'url', 'https://t.me/old');

        $this->tap($tenant->fresh(), "cbtnfield:label:{$id}");
        $this->send($tenant->fresh(), '📣 کانال جدید');
        $this->tap($tenant->fresh(), "cbtnfield:value:{$id}");
        $this->send($tenant->fresh(), 'https://t.me/new');

        $button = CustomMenuButtons::find($tenant->fresh(), $id);
        $this->assertSame('📣 کانال جدید', $button['label']);
        $this->assertSame('https://t.me/new', $button['value']);
    }

    public function test_deleting_asks_first(): void
    {
        $tenant = $this->tenant();
        $id = CustomMenuButtons::add($tenant, '📣 کانال', 'url', 'https://t.me/c');

        $body = $this->tap($tenant->fresh(), "cbtndelask:{$id}");
        $this->assertStringContainsString('حذف کن', $body);
        $this->assertNotNull(CustomMenuButtons::find($tenant->fresh(), $id), 'still there until confirmed');

        $this->tap($tenant->fresh(), "cbtndel:{$id}");
        $this->assertNull(CustomMenuButtons::find($tenant->fresh(), $id));
    }

    public function test_a_malformed_stored_button_is_dropped_rather_than_half_drawn(): void
    {
        // A button with no label is an empty button, which Telegram rejects outright — one bad row in
        // branding would otherwise take the whole main menu down.
        $tenant = $this->tenant();
        $tenant->update(['branding' => array_merge($tenant->branding, ['custom_menu_buttons' => [
            ['id' => 'c_1', 'label' => '', 'kind' => 'url', 'value' => 'https://t.me/x'],
            ['id' => 'c_2', 'label' => 'ok', 'kind' => 'nonsense', 'value' => 'x'],
            ['id' => 'nope', 'label' => 'ok', 'kind' => 'text', 'value' => 'x'],
            ['id' => 'c_4', 'label' => 'good', 'kind' => 'text', 'value' => 'x'],
        ]])]);

        $this->assertSame(['c_4'], array_keys(CustomMenuButtons::of($tenant->fresh())));
    }

    // ── a message with a premium emoji in it ────────────────────────────────────────────────

    /**
     * «انصافا ربات منو باید لایف تایم کنی ۲۰۰ باگ در آوردم» — with a photo of the button's own screen
     * printing `<tg-emoji emoji-id="5260452209562776385">✅</tg-emoji>`, once per line.
     *
     * A seller types the premium emoji straight into their button's message and it is STORED as that
     * markup (MessageHtml::withPremiumEmoji). The edit screen showed the value with `e()` inside a
     * `<code>` block — and escaping the `<` is what turns a working tag into visible markup, because
     * it happens before the outgoing normalizer, which can then find nothing to render.
     */
    public function test_the_edit_screen_shows_the_message_and_not_its_emoji_markup(): void
    {
        $tenant = $this->tenant();
        $tenant->update(['branding' => array_merge($tenant->branding, [
            'premium_emoji' => ['enabled' => true, 'auto' => false, 'library' => []],
        ])]);
        $id = CustomMenuButtons::add(
            $tenant->fresh(),
            'کانال ما',
            'text',
            '<tg-emoji emoji-id="5260452209562776385">✅</tg-emoji> اشتراک VIP',
        );

        $body = $this->tap($tenant->fresh(), "cbtnedit:{$id}");

        $this->assertStringNotContainsString('&lt;tg-emoji', $body, 'the markup must never be printed at the seller');
        $this->assertStringContainsString('اشتراک VIP', $body, 'the message itself is shown');
        $this->assertStringContainsString('tg-emoji emoji-id=', $body, 'and the emoji goes out as a real entity');
    }

    /** The same screen in a shop that cannot send custom emoji: the glyph, still never the markup. */
    public function test_a_shop_without_premium_emoji_sees_the_plain_glyph(): void
    {
        $tenant = $this->tenant();
        $id = CustomMenuButtons::add(
            $tenant,
            'کانال ما',
            'text',
            '<tg-emoji emoji-id="5260452209562776385">✅</tg-emoji> اشتراک VIP',
        );

        $body = $this->tap($tenant->fresh(), "cbtnedit:{$id}");

        $this->assertStringNotContainsString('tg-emoji', $body, 'no markup, escaped or otherwise');
        $this->assertStringContainsString('✅', $body, 'the fallback glyph is what a reader can see');
    }

    /** A URL is still shown as code — it is a string to copy, and it can never hold emoji markup. */
    public function test_a_link_button_still_shows_its_url_as_code(): void
    {
        $tenant = $this->tenant();
        $id = CustomMenuButtons::add($tenant, 'کانال ما', 'url', 'https://t.me/mychannel');

        $body = $this->tap($tenant->fresh(), "cbtnedit:{$id}");

        $this->assertStringContainsString('<code>https://t.me/mychannel</code>', $body);
    }

    /**
     * A stored value is cut by visible length, so a tag is never sliced in half.
     *
     * mb_substr counts a tag's ~50 characters of markup, so a cut inside one STORES half a tag — and
     * half a tag is printed at every customer on every send, long after the admin who typed it has
     * forgotten about it.
     */
    public function test_a_long_message_is_cut_without_slicing_a_tag(): void
    {
        $tenant = $this->tenant();
        $tag = '<tg-emoji emoji-id="5260452209562776385">✅</tg-emoji>';
        $filler = str_repeat('ا', CustomMenuButtons::MAX_TEXT);

        $id = CustomMenuButtons::add($tenant, 'کانال ما', 'text', $filler.$tag);
        $stored = (string) CustomMenuButtons::find($tenant->fresh(), $id)['value'];

        $this->assertStringNotContainsString('<tg-emoji', $stored, 'no room for it, so it is dropped whole');

        $id2 = CustomMenuButtons::add($tenant->fresh(), 'دو', 'text', $tag.$filler);
        $stored2 = (string) CustomMenuButtons::find($tenant->fresh(), $id2)['value'];

        $this->assertStringContainsString($tag, $stored2, 'and one that fits is kept intact');
    }
}
