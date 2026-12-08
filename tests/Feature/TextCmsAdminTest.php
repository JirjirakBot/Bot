<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\BotText;
use App\Support\MainMenuLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The words customers read and the menu they read them on — TextCmsHandlers, 516 statements at 12%.
 *
 * Nothing here moves money, and everything here is the first thing a customer sees. A tenant-editable
 * text is the shop's voice: a seller rewrites the welcome, the buy prompt, the support message, and if
 * the editor stores it somewhere nothing reads, they are talking to themselves.
 *
 * Two properties carry it. What the admin types has to come back out of BotText for that tenant and no
 * other, and «-» has to genuinely restore the default — a reset that leaves the old text in a second
 * place is how a seller ends up unable to undo their own edit.
 *
 * SwitchIntegrityTest owns the switch registry itself; this covers the screens that draw it.
 */
class TextCmsAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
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

    private function admin(): BotUser
    {
        return BotUser::where('telegram_id', self::ADMIN)->firstOrFail();
    }

    // ── the shop's voice ────────────────────────────────────────────────

    public function test_a_rewritten_text_is_what_the_customer_is_shown(): void
    {
        // The whole point of the CMS. The editor could store perfectly and BotText could still read
        // somewhere else, and the seller would be talking to themselves.
        $tenant = $this->shop();

        $this->tap($tenant, 'txtset:bot:welcome');
        $this->type($tenant, 'به فروشگاه ما خوش آمدید — پشتیبانی ۲۴ ساعته');

        $this->assertSame(
            'به فروشگاه ما خوش آمدید — پشتیبانی ۲۴ ساعته',
            BotText::get($tenant->fresh(), 'welcome'),
        );
    }

    public function test_a_text_is_per_shop(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();

        $this->tap($mine, 'txtset:bot:welcome');
        $this->type($mine, 'متن من');

        $this->assertSame('متن من', BotText::get($mine->fresh(), 'welcome'));
        $this->assertNotSame('متن من', BotText::get($theirs->fresh(), 'welcome'));
    }

    public function test_a_dash_restores_the_default_completely(): void
    {
        // «-» is the only way back. The welcome has a SECOND home — a legacy `welcome_text` key —
        // and a reset that clears one but not the other leaves the seller looking at their old text
        // with no way to remove it.
        $tenant = $this->shop(['welcome_text' => 'متن خیلی قدیمی']);
        $default = BotText::get($this->shop(), 'welcome');

        $this->tap($tenant, 'txtset:bot:welcome');
        $this->type($tenant, 'یک متن تازه');
        $this->assertSame('یک متن تازه', BotText::get($tenant->fresh(), 'welcome'));

        $this->tap($tenant->fresh(), 'txtset:bot:welcome');
        $this->type($tenant->fresh(), '-');

        $this->assertSame($default, BotText::get($tenant->fresh(), 'welcome'), 'back to the shipped wording');
    }

    public function test_the_reset_button_does_the_same_as_typing_a_dash(): void
    {
        $tenant = $this->shop();
        $default = BotText::get($this->shop(), 'welcome');

        $this->tap($tenant, 'txtset:bot:welcome');
        $this->type($tenant, 'یک متن تازه');

        $this->tap($tenant->fresh(), 'txtdef:bot:welcome');

        $this->assertSame($default, BotText::get($tenant->fresh(), 'welcome'));
    }

    public function test_newlines_and_markup_survive_the_editor(): void
    {
        // These texts are sent with a parse mode, and a seller writing a two-line message with bold
        // in it is the ordinary case rather than the exotic one.
        $tenant = $this->shop();
        $rich = "خوش آمدید\n<b>تخفیف ویژه</b> امروز";

        $this->tap($tenant, 'txtset:bot:welcome');
        $this->type($tenant, $rich);

        $this->assertSame($rich, BotText::get($tenant->fresh(), 'welcome'));
    }

    public function test_an_unknown_text_key_from_a_stale_button_writes_nothing(): void
    {
        $tenant = $this->shop();
        $this->admin()->update(['meta' => ['awaiting' => 'txtset:bot:not_a_real_key']]);

        $this->type($tenant, 'متن سرگردان');

        $this->assertArrayNotHasKey('not_a_real_key', $tenant->fresh()->branding['texts'] ?? []);
    }

    public function test_the_mini_app_texts_are_a_separate_bucket(): void
    {
        // Two scopes share this editor. Writing a mini-app string into the bot's bucket would show it
        // in the wrong place and leave the right one on its default.
        $tenant = $this->shop();

        $this->tap($tenant, 'txtset:bot:welcome');
        $this->type($tenant, 'متن ربات');

        $branding = $tenant->fresh()->branding;
        $this->assertSame('متن ربات', $branding['texts']['welcome'] ?? null);
        $this->assertArrayNotHasKey('welcome', $branding['miniapp_texts'] ?? []);
    }

    public function test_a_stranger_cannot_rewrite_the_shops_voice(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'txtset:bot:welcome', from: 4242);
        $this->type($tenant, 'متن مهاجم', from: 4242);

        $this->assertNotSame('متن مهاجم', BotText::get($tenant->fresh(), 'welcome'));
    }

    // ── the main menu a customer lands on ───────────────────────────────

    public function test_hiding_a_menu_button_takes_it_off_the_customers_menu(): void
    {
        $tenant = $this->shop();
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C']);

        $this->assertStringContainsString('menu:wallet', $this->tap($tenant, 'menu:main', from: 5001));

        $this->tap($tenant, 'mltoggle:wallet');

        $this->assertFalse(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant->fresh()), 'wallet'));
        $this->assertStringNotContainsString(
            'menu:wallet',
            $this->tap($tenant->fresh(), 'menu:main', from: (int) $customer->telegram_id),
        );
    }

    public function test_the_menu_can_be_put_back_the_way_it_shipped(): void
    {
        // A seller who has rearranged themselves into a corner needs one way out.
        $tenant = $this->shop();

        $this->tap($tenant, 'mltoggle:wallet');
        $this->assertFalse(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant->fresh()), 'wallet'));

        $this->tap($tenant->fresh(), 'mlresetok');

        $this->assertTrue(MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant->fresh()), 'wallet'));
    }

    public function test_reordering_a_button_moves_it(): void
    {
        // The directions are «previous»/«next», not up/down, and a button already at the end refuses
        // with «این دکمه در انتهای منو است» rather than silently doing nothing.
        $tenant = $this->shop();
        $before = MainMenuLayout::forTenant($tenant);

        $this->tap($tenant, 'mlmove:wallet:previous');

        $this->assertNotSame(
            json_encode($before),
            json_encode(MainMenuLayout::forTenant($tenant->fresh())),
            'the layout changed',
        );
    }

    public function test_a_button_already_at_the_start_says_so_instead_of_pretending(): void
    {
        $tenant = $this->shop();
        $before = json_encode(MainMenuLayout::forTenant($tenant));

        $body = $this->tap($tenant, 'mlmove:buy:previous');

        $this->assertStringContainsString('ابتدای منو', $body);
        $this->assertSame($before, json_encode(MainMenuLayout::forTenant($tenant->fresh())));
    }

    public function test_an_unknown_menu_button_from_a_stale_message_changes_nothing(): void
    {
        $tenant = $this->shop();
        $before = json_encode(MainMenuLayout::forTenant($tenant));

        $this->tap($tenant, 'mltoggle:not_a_button');

        $this->assertSame($before, json_encode(MainMenuLayout::forTenant($tenant->fresh())));
    }

    public function test_another_shops_menu_is_untouched(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();

        $this->tap($mine, 'mltoggle:wallet');

        $this->assertTrue(MainMenuLayout::isVisible(MainMenuLayout::forTenant($theirs->fresh()), 'wallet'));
    }

    // ── the switches, from the screens that draw them ───────────────────

    public function test_a_switch_tapped_on_the_settings_screen_really_flips(): void
    {
        $tenant = $this->shop();
        $before = $tenant->switch('antispam', true);

        $this->tap($tenant, 'admin:toggle:antispam');

        $this->assertNotSame($before, $tenant->fresh()->switch('antispam', true));
    }

    public function test_a_switch_that_is_not_in_the_registry_is_refused(): void
    {
        // The allowlist is what stops a crafted callback writing an arbitrary key into `switches`.
        $tenant = $this->shop();

        $this->tap($tenant, 'admin:toggle:is_platform_owner');

        $this->assertArrayNotHasKey('is_platform_owner', $tenant->fresh()->switches ?? []);
    }

    public function test_a_stranger_cannot_flip_a_switch(): void
    {
        $tenant = $this->shop();
        $before = $tenant->switch('antispam', true);

        $this->tap($tenant, 'admin:toggle:antispam', from: 4242);

        $this->assertSame($before, $tenant->fresh()->switch('antispam', true));
    }

    public function test_another_shops_switches_are_untouched(): void
    {
        $mine = $this->shop();
        $theirs = $this->shop();
        $before = $theirs->switch('antispam', true);

        $this->tap($mine, 'admin:toggle:antispam');

        $this->assertSame($before, $theirs->fresh()->switch('antispam', true));
    }
}
