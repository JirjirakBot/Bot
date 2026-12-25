<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\ChannelScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\CustomMenuButtons;
use App\Support\MainMenuLayout;
use App\Support\When;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The settings area, exercised the way an operator meets it: taps and typed answers.
 *
 * The guards in BotUiIntegrityTest and SwitchIntegrityTest read the SOURCE — every button has a
 * handler, every switch can flip, no row is too wide. That is a great deal, and it is blind to the
 * class of defect collected here: a control that is wired, registered and rendered, and still refuses
 * to do the thing its own screen says it does.
 *
 * Each test below is one such control, found by driving the screens rather than reading them.
 */
class SettingsScreensTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private function shop(array $branding = [], array $payment = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "set{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "setbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
            'payment_config' => $payment,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function fire(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            Update::class,
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->fire($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    // ── the shop's own menu buttons, in the layout editor ────────────────

    /**
     * A custom button is arranged from «چیدمان منوی کاربر», like every other button.
     *
     * The editor drew them — buttonsFor() includes them, so «کانال ما» appeared in the preview with a
     * live `mlbtn:c_1` — and then every control on that button checked `isset(BUTTONS[$id])`, the
     * registry of BUILT-INS. So each one answered «این دکمه از یک پیام قدیمی است و دیگر کار نمی‌کند»
     * for a button made a moment earlier, while «دکمه‌های دلخواه» told the seller in as many words
     * that custom buttons move like the rest.
     */
    public function test_a_custom_menu_button_can_be_arranged_like_any_other(): void
    {
        $tenant = $this->shop();
        $id = CustomMenuButtons::add($tenant->fresh(), 'کانال ما', 'url', 'https://t.me/shop');

        $detail = $this->tap($tenant->fresh(), "mlbtn:{$id}");
        $this->assertStringNotContainsString('پیام قدیمی', $detail, 'the editor refuses the shop\'s own button');
        $this->assertStringContainsString('کانال ما', $detail, 'and it must be named, not shown as «c_1»');

        $this->tap($tenant->fresh(), "mltoggle:{$id}");
        $this->assertFalse(
            MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant->fresh()), $id),
            'switching a custom button off did nothing',
        );

        $this->tap($tenant->fresh(), "mlstyle:{$id}:success");
        $this->assertSame('success', MainMenuLayout::forTenant($tenant->fresh())['styles'][$id] ?? null);

        $before = MainMenuLayout::position(MainMenuLayout::forTenant($tenant->fresh()), $id);
        $this->tap($tenant->fresh(), "mlmove:{$id}:previous");
        $this->assertNotSame($before, MainMenuLayout::position(MainMenuLayout::forTenant($tenant->fresh()), $id));
    }

    /**
     * Renaming a custom button goes to the button's own editor, not to the built-in rename wizard.
     *
     * MenuLabels stores an override of a SHIPPED name and refuses a `c_*` id outright, so pointing
     * this row at `mlname:` would accept a new name and drop it.
     */
    public function test_renaming_a_custom_button_opens_its_own_editor(): void
    {
        $tenant = $this->shop();
        $id = CustomMenuButtons::add($tenant->fresh(), 'قوانین', 'text', 'متن قوانین');

        $detail = $this->tap($tenant->fresh(), "mlbtn:{$id}");

        $this->assertStringContainsString("cbtnedit:{$id}", $detail);
        $this->assertStringNotContainsString("mlname:{$id}", $detail);
    }

    // ── cancelling out of a shared «type a value» step ───────────────────

    /**
     * «❌ لغو» returns a scoped admin to the screen they were ASKED from.
     *
     * `setval:{key}` is one step shared by several sections, and its cancel resolved to «قیمت‌های
     * پایه» for all of them — a screen guarded by `catalog` and owner-only. So the support admin who
     * opened «🆔 آیدی پشتیبانی» from «تنظیمات پشتیبانی» and changed their mind was answered with
     * «این بخش در دسترسی شما نیست» and left sitting on the prompt, with the only button on it being
     * the one that had just failed.
     */
    #[DataProvider('scopedValueSteps')]
    public function test_a_scoped_admin_can_cancel_a_value_they_were_asked_for(string $scope, string $step, string $lands): void
    {
        $tenant = $this->shop(['admin_scopes' => [(string) self::ADMIN => [$scope]]]);

        $this->tap($tenant->fresh(), $step);
        $out = $this->tap($tenant->fresh(), 'cancel');

        $this->assertStringNotContainsString('در دسترسی شما نیست', $out, 'cancel refused the admin who was asked');
        $this->assertStringContainsString($lands, $out, 'cancel did not return them to the screen that asked');
    }

    public static function scopedValueSteps(): array
    {
        return [
            'support id, asked from «تنظیمات پشتیبانی»' => ['tickets', 'setval:support', 'تنظیمات پشتیبانی'],
            'gateway after N purchases, asked from «قوانین پرداخت»' => ['finance', 'setval:gateway_after_n', 'قوانین پرداخت'],
            'gateway after N days, asked from «قوانین پرداخت»' => ['finance', 'setval:gateway_after_days', 'قوانین پرداخت'],
        ];
    }

    /** The prompt shows what the value is NOW — otherwise changing a number means guessing at it. */
    public function test_a_value_prompt_states_the_current_setting(): void
    {
        $tenant = $this->shop(['price_per_gb' => 7000]);

        $out = $this->tap($tenant->fresh(), 'setval:price_per_gb');

        $this->assertStringContainsString('قیمت هر گیگ', $out);
        $this->assertStringContainsString('مقدار فعلی', $out);
        $this->assertStringContainsString('7,000', $out);
    }

    // ── payment rails ───────────────────────────────────────────────────

    /**
     * A rail that is ON but has no credentials is marked, not drawn as if it sells.
     *
     * The screen has always stated the rule — «هم روشن باشد و هم تنظیم شده» — and then showed a
     * gateway with no merchant code in exactly the green a working one gets.
     */
    public function test_payments_marks_a_rail_that_is_on_but_unconfigured(): void
    {
        // HooshPay with half its keys: begun, and unable to take money.
        $configured = $this->shop([], [
            'card' => ['cards' => [['number' => '6037000000000000', 'holder' => 'A']]],
            'hooshpay' => ['api_key' => 'half-a-pair'],
        ]);

        $this->tap($configured->fresh(), 'admin:toggle:payment_hooshpay');

        $out = $this->tap($configured->fresh(), 'admin:payments');

        // One button per rail now, opening its page (the switch is there) — not a toggle beside a ⚙️.
        $this->assertMatchesRegularExpression(
            '/"text":"🟢[^"]*"[^}]*"callback_data":"payrail:card"/u',
            $out,
            'a configured, switched-on rail must read as ready',
        );
        $this->assertMatchesRegularExpression(
            '/"text":"⚠️[^"]*"[^}]*"callback_data":"payrail:hooshpay"/u',
            $out,
            'a half-configured rail must not read as ready',
        );
        // One never set up is not a fault to list: it waits behind «➕ افزودن روش پرداخت».
        $this->assertStringNotContainsString('payrail:gateway', $out);
        $this->assertStringContainsString('payrail:gateway', $this->tap($configured->fresh(), 'admin:railadd'));

        // …and the rail's page says so in words, with the switch and the rail's own settings.
        $page = $this->tap($configured->fresh(), 'payrail:gateway');
        $this->assertStringContainsString('روشن ولی تنظیم نشده', $page);
        $this->assertStringContainsString('admin:toggle:payment_gateway', $page);
        $this->assertStringContainsString('admin:gwcred', $page);
    }

    // ── required channels ───────────────────────────────────────────────

    /**
     * A pasted channel LINK is read as the channel, not as a broken username.
     *
     * A seller adding a required channel has it open in Telegram, so what they paste is
     * `https://t.me/mychannel`. The rule was `'@'.ltrim($value, '@')`, which made that
     * `@https://t.me/mychannel`, asked Telegram about it, and reported that the bot was not a member
     * of a channel whose name the seller had typed perfectly well.
     *
     * A private invite is still refused: its hash is not a name, and getChatMember cannot read
     * membership from one — so storing it would be a join requirement that silently checks nothing.
     */
    public function test_a_required_channel_may_be_pasted_as_a_link(): void
    {
        $handle = new \ReflectionMethod(ChannelScreen::class, 'handle');

        foreach (['@mychannel', 'mychannel', 'https://t.me/mychannel', 't.me/mychannel', 'https://t.me/s/mychannel'] as $typed) {
            $this->assertSame('@mychannel', $handle->invoke(null, $typed), "«{$typed}» was not read as the channel");
        }

        foreach (['https://t.me/+AbCdEfGh', 'https://t.me/joinchat/xyz', 'ab', '۱۲۳'] as $typed) {
            $this->assertNull($handle->invoke(null, $typed), "«{$typed}» must not be stored as a channel");
        }
    }

    /**
     * A Jalali date is accepted wherever a moment is asked for.
     *
     * Every admin scheduling something here reads their own calendar, and the field took 2026-07-25
     * only — so announcing an outage began with converting a date by hand. The two cannot collide:
     * a Gregorian year is 2024 and up, a Jalali one is 13xx–15xx.
     */
    public function test_a_moment_can_be_typed_on_either_calendar(): void
    {
        $jalali = When::parse('۱۴۰۵/۰۵/۰۳ ۰۲:۰۰');

        $this->assertNotNull($jalali);
        $this->assertSame('2026-07-25 02:00:00', $jalali->toDateTimeString());
        $this->assertSame($jalali->toDateTimeString(), When::parse('2026-07-25 02:00')?->toDateTimeString());

        // An impossible date still comes back as «invalid» rather than rolling forward into one that
        // is — the round-tripping rule the Gregorian branch already followed.
        $this->assertNull(When::parse('1405/13/03 02:00'));
        $this->assertNull(When::parse('2026-13-45 99:99'));
    }
}
