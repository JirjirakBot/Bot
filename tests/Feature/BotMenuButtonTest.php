<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Kernel\BotContext;
use App\Bot\Screens\MainMenuScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\BotMenuButton;
use App\Support\MainMenuLayout;
use App\Support\MiniApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The blue button beside the message box, pointed at the shop whose bot it is.
 *
 * Telegram keeps one default menu button per bot and nothing in this application ever set it, so it
 * was whatever had been typed into BotFather — which when one install runs several bots
 * (a shop and its reseller sub-bots) is the URL of whichever bot was configured there last. A customer of one seller tapped
 * «Bot» and opened another seller's storefront, and no setting inside the bot could explain it.
 *
 * It is written in BOTH directions on purpose: a shop that cannot have a mini-app gets the ordinary
 * commands button rather than being left pointing at somebody else's.
 */
class BotMenuButtonTest extends TestCase
{
    use RefreshDatabase;

    /** A fake bot reporting an admin, for the screen call above. */
    private function botWithAdmin(): Nutgram
    {
        $bot = Nutgram::fake();
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => 1,
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => 'mltoggle:miniapp',
                'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => 900, 'type' => 'private'],
                    'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        return $bot;
    }

    /** A shop that offers the mini-app (the default — its main-menu button is a separate, default-off shortcut). */
    private function tenant(string $slug): Tenant
    {
        return Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:'.Str::random(6), 'bot_username' => 'b'.$slug,
            'branding' => ['name' => 'Shop'],
        ]);
    }

    /** …and one that has switched «مینی‌اپ برای مشتری‌ها» off. */
    private function optedOut(string $slug): Tenant
    {
        $tenant = $this->tenant($slug);
        MiniApp::setClosed($tenant, true);

        return $tenant->fresh();
    }

    /** @return array<int, array<string, mixed>> the decoded body of each API call */
    private function calls(Nutgram $bot): array
    {
        $out = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out[] = TelegramRequests::decode($r['request']) ?: [];
            }
        }

        return $out;
    }

    public function test_each_bot_points_at_its_own_shop(): void
    {
        config()->set('services.telegram.webhook_base_url', 'https://shop.example.com');
        $mine = $this->tenant('mine');
        $theirs = $this->tenant('theirs');

        $bot = Nutgram::fake();
        BotMenuButton::apply($bot, $mine);

        $body = $this->calls($bot)[0] ?? [];
        $this->assertSame('web_app', $body['menu_button']['type'] ?? null);
        $this->assertSame('https://shop.example.com/app/mine', $body['menu_button']['web_app']['url'] ?? null);
        $this->assertStringNotContainsString('theirs', json_encode($body, JSON_UNESCAPED_SLASHES),
            'the whole bug was one bot advertising another shop');
    }

    public function test_a_shop_with_no_public_url_gets_the_commands_button_rather_than_a_strangers_app(): void
    {
        // Writing in both directions is the point: a bot left with an old BotFather URL keeps opening
        // whatever that URL was, and nothing in the shop can say otherwise.
        config()->set('services.telegram.webhook_base_url', 'http://localhost:8091');

        $bot = Nutgram::fake();
        BotMenuButton::apply($bot, $this->tenant('local'));

        $this->assertSame('commands', $this->calls($bot)[0]['menu_button']['type'] ?? null);
        $this->assertNull(BotMenuButton::url($this->tenant('local2')));
    }

    public function test_a_shop_that_switched_the_mini_app_off_gets_no_mini_app_button(): void
    {
        // The bug this file exists for, in its second form. The page controller 404s a shop that has
        // switched «مینی‌اپ» off — that is how a seller opts out — while this button only checked for
        // an HTTPS base. So every customer of an opted-out shop got a «مینی‌اپ» button beside the
        // message box, opening a 404: «پایین صفحه رو ببینید اینجوری شده… برای همه مشتری هام».
        config()->set('services.telegram.webhook_base_url', 'https://shop.example.com');
        $tenant = $this->optedOut('optedout');

        $bot = Nutgram::fake();
        BotMenuButton::apply($bot, $tenant);

        $this->assertNull(BotMenuButton::url($tenant));
        $this->assertSame('commands', $this->calls($bot)[0]['menu_button']['type'] ?? null,
            'and the ordinary Menu button is put back, not left pointing at a 404');
    }

    public function test_a_bot_with_the_master_switch_off_advertises_nothing_either(): void
    {
        config()->set('services.telegram.webhook_base_url', 'https://shop.example.com');
        $tenant = $this->tenant('off');
        $tenant->update(['switches' => ['bot' => false]]);

        $this->assertNull(BotMenuButton::url($tenant->fresh()));
    }

    public function test_switching_the_menu_button_off_takes_the_bots_menu_button_with_it(): void
    {
        // The two are one decision seen twice: the button inside the menu, and the copy of it that
        // sits beside the message box for every customer whether or not they open the menu.
        config()->set('services.telegram.webhook_base_url', 'https://shop.example.com');
        $tenant = $this->tenant('sync');
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'A']);
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], ['admin_ids' => [900]])]);

        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);

        try {
            app(MainMenuScreen::class)->toggleApp(
                new BotContext($this->botWithAdmin(), $tenant->fresh()),
            );
        } finally {
            BotFactory::fakeUsing(null);
        }

        $this->assertFalse(MiniApp::offered($tenant->fresh()), 'the app switch flipped');
        $applied = collect($this->calls($bot))->first(fn (array $c) => isset($c['menu_button']));
        $this->assertSame('commands', $applied['menu_button']['type'] ?? null);
    }

    public function test_the_label_is_short_enough_for_the_button(): void
    {
        // Telegram truncates the menu button hard at the width of the field, and a clipped label is
        // the first thing every customer of the shop sees.
        $this->assertLessThanOrEqual(12, mb_strlen(BotMenuButton::LABEL));
    }

    public function test_the_label_is_left_to_right_so_it_cannot_sit_on_the_typing_box(): void
    {
        // Telegram draws this button INSIDE the composer row, sharing one line with the message
        // field. A right-to-left label there is laid out from the opposite end to everything around
        // it, and the reported bug was exactly that: the label appeared written across the box the
        // customer types in. Latin script keeps the whole row going one way.
        $this->assertSame(1, preg_match('/^[\x20-\x7E]+$/', BotMenuButton::LABEL),
            'an RTL menu-button label overlaps the message field it shares a row with');
        $this->assertStringNotContainsString("\u{200c}", BotMenuButton::LABEL,
            'a zero-width non-joiner is width the client counts and the reader cannot see');
    }

    /**
     * The correction reaches shops that are already running, without the seller toggling anything.
     *
     * The button is written when a bot BECOMES a tenant's bot — webhook arming, provisioning, a change
     * to the mini-app row — and at no other time. So when the label changed, every live shop kept the
     * old right-to-left one, and the only advice available was «می نی اپ رو خاموش روشن کنید». A shop
     * should not have to toggle a feature off and on to receive a fix.
     */
    public function test_the_button_can_be_pushed_to_every_running_shop_at_once(): void
    {
        config()->set('services.telegram.webhook_base_url', 'https://shop.example.com');
        $offering = $this->tenant('pushed');
        $optedOut = $this->optedOut('pushedout');

        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);

        try {
            $this->artisan('bot:menu-button', ['--all' => true])->assertSuccessful();
        } finally {
            BotFactory::fakeUsing(null);
        }

        $applied = collect($this->calls($bot))->filter(fn (array $c) => isset($c['menu_button']))->values();
        $types = $applied->map(fn (array $c) => $c['menu_button']['type'] ?? null)->all();
        $labels = $applied->pluck('menu_button.text')->filter()->all();

        $this->assertContains('web_app', $types, 'the shop offering a mini-app gets one');
        $this->assertContains('commands', $types, 'and the shop that opted out is written too, not left as it was');
        $this->assertNotContains('مینی‌اپ', $labels, 'the old right-to-left label must not be re-applied anywhere');
        foreach ($labels as $label) {
            $this->assertSame(BotMenuButton::LABEL, $label);
        }
        $this->assertNotSame($offering->id, $optedOut->id);
    }

    public function test_naming_nothing_and_asking_for_nothing_is_refused_rather_than_guessed(): void
    {
        // «bot:menu-button» with no argument could plausibly mean «all of them». Writing the menu
        // button of every bot on the install is not something to infer from an empty command line.
        $this->artisan('bot:menu-button')->assertFailed();
    }

    public function test_an_insecure_or_slugless_shop_has_no_mini_app_url(): void
    {
        // Telegram will not load a Web App over http, and a URL it cannot load is worse than no
        // button: it opens a blank sheet with the shop's name on it.
        config()->set('services.telegram.webhook_base_url', 'http://shop.example.com');
        $this->assertNull(BotMenuButton::url($this->tenant('insecure')));

        config()->set('services.telegram.webhook_base_url', 'https://shop.example.com');
        $slugless = $this->tenant('temp');
        $slugless->forceFill(['slug' => ''])->save();
        $this->assertNull(BotMenuButton::url($slugless));
    }
}
