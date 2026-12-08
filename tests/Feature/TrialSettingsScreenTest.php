<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Screens\TrialScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The admin side of the free test: the volume and duration rows, and why they looked broken.
 *
 * Nothing marked which value was current. So the obvious move — press the number you want the trial
 * to be — was very often pressing the number it already was, and a redraw that changes no byte of
 * text or markup is a 400 from Telegram, not a no-op. The screen stayed as it was, the tap spun until
 * it timed out, and the seller's reading of that was «I cannot change the volume, the bot is stuck».
 *
 * Two things had to be true for it to stop: the error is swallowed where it means nothing (registered
 * in BotHandlers, so it covers every screen that redraws itself, not just this one), and the current
 * value is visible so the tap does not happen in the first place.
 *
 * The section is four screens now — hub, volume, duration, per-user quota — so each of these taps
 * names the screen the value lives on. The invariants are unchanged and are what is asserted: the
 * tick sits on the stored value, a tap on the current value still answers, and a shop whose
 * `branding['trial']` holds the provisioner's boolean can still be configured at all.
 *
 * The duration also had to stop lying. Zero days and zero hours is a service that expires the instant
 * it is issued, so TrialPolicy floors it at a day — which meant «۰ روز» reported «۰» while the shop
 * actually handed out one day. Every message about duration now reads back the effective value.
 */
class TrialSettingsScreenTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private function shop(array $trial = []): Tenant
    {
        $n = ++$this->shops;

        return Tenant::create([
            'slug' => "trialadmin{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:TA{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => [
                'name' => 'Shop', 'admin_ids' => [self::ADMIN],
                'trial' => array_merge(['gb' => 1, 'days' => 1, 'hours' => 0], $trial),
            ],
        ]);
    }

    /** @return array{text:string,markup:array<mixed>,toasts:list<string>} */
    private function tap(Tenant $tenant, string $data): array
    {
        BotUser::firstOrCreate(
            ['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN],
            ['first_name' => 'A'],
        );

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                    'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $text = '';
        $markup = [];
        $toasts = [];
        foreach ($bot->getRequestHistory() as $call) {
            if (! isset($call['request'])) {
                continue;
            }
            $body = TelegramRequests::decode($call['request']) ?: [];
            if (isset($body['text']) && isset($body['message_id'])) {
                $text = (string) $body['text'];
                $markup = $body['reply_markup']['inline_keyboard'] ?? [];
            } elseif (isset($body['callback_query_id']) && isset($body['text'])) {
                $toasts[] = (string) $body['text'];
            }
        }

        return compact('text', 'markup', 'toasts');
    }

    /** Every button label on the screen, flattened. @return list<string> */
    private function labels(array $markup): array
    {
        $out = [];
        foreach ($markup as $row) {
            foreach ($row as $button) {
                $out[] = (string) ($button['text'] ?? '');
            }
        }

        return $out;
    }

    public function test_each_screen_marks_the_value_it_is_already_set_to(): void
    {
        $shop = $this->shop(['gb' => 0.5, 'days' => 3, 'hours' => 0]);

        $volume = $this->labels($this->tap($shop, 'attvol')['markup']);
        $this->assertContains('✅ ۰.۵ گیگ', $volume, 'the current volume must say so, or the admin taps it');
        // And only the current one: a second tick would be a second claim about what is set.
        $this->assertNotContains('✅ ۱ گیگ', $volume);

        $duration = $this->labels($this->tap($shop, 'atttime')['markup']);
        $this->assertContains('✅ ۳ روز', $duration);
        $this->assertNotContains('✅ ۱ روز', $duration);
    }

    /**
     * The hub states every current answer without carrying any of the value buttons.
     *
     * That is the whole redesign: thirty live buttons on one screen — «ریست تست همهٔ کاربران» two
     * rows above «بازگشت» — became four destinations and a summary. A tap on the hub can no longer
     * change what the shop gives away.
     */
    public function test_the_hub_reports_the_settings_and_offers_one_button_per_question(): void
    {
        $result = $this->tap($this->shop(['gb' => 0.5, 'days' => 3, 'hours' => 0, 'max' => 2, 'window' => 7]), 'admin:trial');

        $this->assertStringContainsString('حجم هر تست: 0.5 گیگ', $result['text']);
        $this->assertStringContainsString('مدت هر تست: ۳ روز', $result['text']);
        $this->assertStringContainsString('سهمیهٔ هر کاربر: ۲ تست', $result['text']);
        $this->assertStringContainsString('بازنشانی سهمیه: هر ۷ روز', $result['text']);

        $data = [];
        foreach ($result['markup'] as $row) {
            foreach ($row as $button) {
                $data[] = (string) ($button['callback_data'] ?? '');
            }
        }
        foreach (['attvol', 'atttime', 'attquota', 'attrialsrv'] as $destination) {
            $this->assertContains($destination, $data, "the hub must lead to {$destination}");
        }
        // No value setter on the hub at all.
        $this->assertSame([], array_values(array_filter(
            $data,
            fn (string $d) => str_starts_with($d, 'atgb:') || str_starts_with($d, 'attdur:') || str_starts_with($d, 'attmax:'),
        )));
    }

    public function test_a_tap_on_the_value_already_set_still_answers_and_redraws(): void
    {
        // The tap that used to hang: the value pressed is the value shown. It must be an ordinary
        // save — Telegram's refusal to redraw an identical message is handled centrally.
        $shop = $this->shop(['gb' => 1, 'days' => 1, 'hours' => 0]);

        foreach (['atgb:1' => 'حجم هر تست', 'attdur:1:0' => 'مدت هر تست'] as $data => $heading) {
            $result = $this->tap($shop, $data);
            $this->assertNotSame([], $result['toasts'], "{$data} answered nothing");
            $this->assertStringContainsString($heading, $result['text']);
        }

        $this->assertSame(
            ['gb' => 1.0, 'days' => 1, 'hours' => 0],
            ['gb' => (float) $shop->fresh()->branding['trial']['gb'], 'days' => (int) $shop->fresh()->branding['trial']['days'], 'hours' => (int) $shop->fresh()->branding['trial']['hours']],
        );
    }

    public function test_zero_days_with_no_hours_is_reported_as_the_one_day_the_customer_will_get(): void
    {
        $shop = $this->shop(['days' => 3, 'hours' => 0]);
        $result = $this->tap($shop, 'attdur:0:0');

        // «روز تست: 0 ✅» was a promise the claim path does not keep: TrialPolicy floors 0+0 at a day.
        $this->assertSame(['مدت تست: ۱ روز ✅'], $result['toasts']);
        $this->assertStringContainsString('۰ روز و ۰ ساعت ممکن نیست', $result['text']);
        $this->assertNotContains('✅ ۱ روز', $this->labels($result['markup']),
            'the tick belongs on the stored value, not on the floored one');
    }

    /**
     * A duration preset writes BOTH halves, so two taps cannot add up to a third answer.
     *
     * The old screen had a row of days and a row of hours. «۳ روز» then «۱۲ ساعت» gave three days
     * and twelve hours — not what either tap said, and the only clue was a summary line.
     */
    public function test_a_duration_preset_replaces_the_whole_duration(): void
    {
        $shop = $this->shop(['days' => 3, 'hours' => 0]);
        $this->tap($shop, 'attdur:0:12');

        $trial = $shop->fresh()->branding['trial'];
        $this->assertSame(0, (int) $trial['days']);
        $this->assertSame(12, (int) $trial['hours']);
    }

    public function test_zero_days_with_hours_set_is_an_hours_only_trial(): void
    {
        $shop = $this->shop(['days' => 1, 'hours' => 0]);
        $result = $this->tap($shop, 'attdur:0:6');

        $this->assertSame(['مدت تست: ۶ ساعت ✅'], $result['toasts']);
        $this->assertStringNotContainsString('ممکن نیست', $result['text']);
        $this->assertSame(0, (int) $shop->fresh()->branding['trial']['days']);
    }

    /**
     * A shop as an older provisioner used to create one: `branding['trial']` is the boolean
     * `true`, not the settings array. This is the shape almost every live shop was in.
     */
    private function provisionedShop(): Tenant
    {
        $n = ++$this->shops;

        return Tenant::create([
            'slug' => "provisioned{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:PV{$n}", 'bot_username' => "provbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'trial' => true],
        ]);
    }

    /**
     * The hang, reproduced and closed: every write on this screen used to be a fatal.
     *
     * `$trial = $branding['trial'] ?? []` then `$trial['gb'] = …` is `Cannot use a scalar value as an
     * array` when the stored value is `true`. It threw before answering the callback, so the button
     * spun for thirty seconds and nothing changed — «نمیتونم حجم و روز تغییر بدم ، ربات هنگ میکنه».
     * Every row on the screen goes through the same two lines, so every row was dead.
     */
    public function test_a_shop_whose_trial_key_holds_a_boolean_can_still_be_configured(): void
    {
        $shop = $this->provisionedShop();

        $taps = [
            'atgb:5' => 'حجم هر تست',
            'attdur:7:12' => 'مدت هر تست',
            'attmax:3' => 'سهمیهٔ هر کاربر',
            'attwindow:30' => 'سهمیهٔ هر کاربر',
        ];

        foreach ($taps as $data => $heading) {
            $result = $this->tap($shop, $data);
            $this->assertNotSame([], $result['toasts'], "{$data} answered nothing — the handler died before it could");
            $this->assertStringContainsString($heading, $result['text'], "{$data} drew no screen");
        }

        // And the boolean is gone, replaced by the settings array it was standing in the way of.
        $trial = $shop->fresh()->branding['trial'];
        $this->assertIsArray($trial);
        $this->assertSame(5.0, (float) $trial['gb']);
        $this->assertSame(7, (int) $trial['days']);
        $this->assertSame(12, (int) $trial['hours']);
        $this->assertSame(3, (int) $trial['max']);
        $this->assertSame(30, (int) $trial['window']);
    }

    /** The screen has to DRAW for such a shop too, with the defaults, before anything is tapped. */
    public function test_the_screen_opens_on_a_shop_whose_trial_key_holds_a_boolean(): void
    {
        $shop = $this->provisionedShop();

        $this->assertStringContainsString('🎁 تست رایگان', $this->tap($shop, 'admin:trial')['text']);
        $this->assertContains('✅ ۱ گیگ', $this->labels($this->tap($shop, 'attvol')['markup']), 'the defaults should be shown as current');
    }

    /** Typed values — the «مقدار دلخواه» path — went through the same fatal two lines. */
    public function test_a_typed_value_saves_on_a_shop_whose_trial_key_holds_a_boolean(): void
    {
        $shop = $this->provisionedShop();
        $admin = BotUser::firstOrCreate(
            ['tenant_id' => $shop->id, 'telegram_id' => self::ADMIN],
            ['first_name' => 'A'],
        );

        $bot = Nutgram::fake();
        BotHandlers::register($bot, $shop);
        app(TrialScreen::class)->saveField(
            new BotContext($bot, $shop),
            $admin,
            'gb',
            '2.5',
        );

        $this->assertSame(2.5, (float) $shop->fresh()->branding['trial']['gb']);
    }
}
