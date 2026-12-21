<?php

namespace Tests\Feature;

use App\Bot\Kernel\PromptReply;
use App\Bot\Kernel\TypedShortcut;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardRemove;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * A step that says «-» clears its field offers that as a button, and the button does exactly what
 * typing «-» did — through the step's own handler.
 */
class TypedShortcutTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const ADMIN = 7301;

    private Tenant $tenant;

    private BotUser $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'typed', 'name' => 'Typed', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:TY', 'bot_username' => 'typedbot',
            'branding' => ['name' => 'Typed', 'admin_ids' => [self::ADMIN], 'support' => '@old_support'],
            'switches' => ['bot' => true, 'sales' => true],
        ]);
        $this->admin = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
    }

    public function test_a_clear_step_offers_the_dash_as_a_button_above_cancel_and_the_button_clears_it(): void
    {
        $this->tap($this->tenant, 'setval:support', self::ADMIN);

        $shortcut = $this->assertButtonLike('/^typed:dash:[0-9a-f]{10}$/');
        $this->assertSame('🗑 پاک کردن', $this->buttonLabelFor($shortcut));
        $callbacks = $this->callbacks();
        $this->assertLessThan(array_search('cancel', $callbacks, true), array_search($shortcut, $callbacks, true), 'the shortcut sits above «❌ لغو»');
        $this->assertArmed($this->admin, 'setval:support');

        $this->tap($this->tenant, $shortcut, self::ADMIN);

        $this->assertSame('', trim((string) ($this->tenant->fresh()->branding['support'] ?? '')), 'the id is gone, as with a typed «-»');
        $this->assertArmed($this->admin, null);
    }

    public function test_the_button_does_nothing_once_the_step_is_closed(): void
    {
        $this->tap($this->tenant, 'setval:support', self::ADMIN);
        $shortcut = $this->assertButtonLike('/^typed:dash:/');
        $this->tap($this->tenant, 'cancel', self::ADMIN);

        $this->tap($this->tenant, $shortcut, self::ADMIN);

        $this->assertStringContainsString('این مرحله دیگر باز نیست', $this->alerts());
        $this->assertSame('@old_support', $this->tenant->fresh()->branding['support']);
    }

    public function test_the_label_follows_what_the_sentence_with_the_dash_says(): void
    {
        $this->assertSame(['♻️ برگشت به پیش‌فرض', 'dash'], TypedShortcut::shortcutFor('متن را بفرستید. «-» برای برگشت به پیش‌فرض:'));
        $this->assertSame(['♾ بدون محدودیت', 'dash'], TypedShortcut::shortcutFor("عدد را بفرستید:\n• «-» = بدون محدودیت (پیش‌فرض)"));
        $this->assertSame(['⏭ این مورد بدون تغییر', 'dash'], TypedShortcut::shortcutFor('«-» بفرستید تا این مدت دست نخورد.'));
        // «پیش‌فرض» in another line is not what the dash does.
        $this->assertSame(['🗑 پاک کردن', 'dash'], TypedShortcut::shortcutFor("📍 الان: پیش‌فرض\nبرای حذف، «-» بفرستید."));
        $this->assertSame(['👤 خریدار ناشناس', 'zero'], TypedShortcut::shortcutFor('آیدی خریدار را بفرستید؛ «0» یعنی خریدار ناشناس:'));
        $this->assertNull(TypedShortcut::shortcutFor('کد تخفیف را بفرستید:'));
        $this->assertNull(TypedShortcut::shortcutFor('«-» را بفرستید'), 'a dash whose meaning is not written gets no button');
        $this->assertSame(['↩️ بدون ارسال مستقیم', 'dash'], TypedShortcut::shortcutFor('(«-» را بفرستید تا ارسال مستقیم لغو شود و فقط لینک به شما داده شود)'));
        $this->assertSame(['🗑 پاک کردن (نرخ بازار)', 'zero'], TypedShortcut::shortcutFor('«۰» بفرستید تا پاک شود و نرخ بازار استفاده شود.'));
        $this->assertSame(['♻️ برگشت به پیش‌فرض', 'dash'], TypedShortcut::shortcutFor("الان: ۲\n\nبرای برگشت به ۱، «-» بفرستید:"));
        $this->assertSame(['♻️ برگشت به نرخ بازار', 'dash'], TypedShortcut::shortcutFor('فقط عدد بفرستید. برای برگشت به نرخ بازار (فقط تتر/USDC/تون) «-» بفرستید:'));
        $this->assertSame(['🔄 برگشت به حالت خودکار', 'dash'], TypedShortcut::shortcutFor('عدد استار را بفرستید، یا «-» برای برگشت به حالت خودکار:'));
    }

    public function test_the_text_list_names_each_text_without_its_placeholder_guide_and_the_prompt_shows_the_guide(): void
    {
        $this->tap($this->tenant, 'admin:texts', self::ADMIN);
        $label = (string) $this->buttonLabelFor('txtedit:bot:purchase_activated');
        $this->assertStringNotContainsString('{service}', $label);
        $this->assertLessThan(45, mb_strlen($label), $label);

        $this->tap($this->tenant, 'txtset:bot:purchase_activated', self::ADMIN);
        $this->assertStringContainsString('{service} = نام سرویس', $this->screenText(), 'the guide moved into the prompt');
        $this->assertStringNotContainsString('«-»', $this->screenText());
        $this->assertNotContains('txtdef:bot:purchase_activated', $this->callbacks(), 'nothing to reset yet');

        $this->say($this->tenant, 'سرویس {service} فعال شد', self::ADMIN);
        $this->tap($this->tenant, 'txtset:bot:purchase_activated', self::ADMIN);
        $this->assertButton('txtdef:bot:purchase_activated');

        $this->tap($this->tenant, 'txtdef:bot:purchase_activated', self::ADMIN);
        $this->assertArrayNotHasKey('purchase_activated', $this->tenant->fresh()->branding['texts'] ?? []);
        $this->assertArmed($this->admin, null, 'a reset from the prompt closes the step');
    }

    /** An old prompt's button, tapped while ANOTHER step is open, must not type «-» into that step. */
    public function test_a_button_answers_only_the_step_it_was_drawn_for(): void
    {
        $this->tap($this->tenant, 'setval:support', self::ADMIN);
        $old = $this->assertButtonLike('/^typed:dash:/');

        $this->tap($this->tenant, 'txtset:bot:welcome', self::ADMIN);
        $this->assertArmed($this->admin, 'txtset:bot:welcome');

        $this->tap($this->tenant, $old, self::ADMIN);

        $this->assertStringContainsString('این مرحله دیگر باز نیست', $this->alerts());
        $this->assertArmed($this->admin, 'txtset:bot:welcome', 'the open step is untouched');
        $this->assertArrayNotHasKey('welcome', $this->tenant->fresh()->branding['texts'] ?? [], 'no «-» was typed into it');
        $this->assertSame('@old_support', $this->tenant->fresh()->branding['support']);
    }

    public function test_a_forged_or_unknown_value_is_refused(): void
    {
        $this->tap($this->tenant, 'setval:support', self::ADMIN);
        $stamp = substr($this->assertButtonLike('/^typed:dash:/'), strlen('typed:dash:'));

        $this->tap($this->tenant, 'typed:x:'.$stamp, self::ADMIN);

        $this->assertStringContainsString('این مرحله دیگر باز نیست', $this->alerts());
        $this->assertArmed($this->admin, 'setval:support');
    }

    /**
     * A prompt sent as a new message opens the reply field (PromptReply's `force_reply`). Adding the
     * shortcut must keep that, in whichever order the two rewrite the keyboard.
     */
    public function test_the_reply_field_still_opens_on_a_prompt_with_a_shortcut(): void
    {
        $this->admin->update(['meta' => ['awaiting' => 'usernote:4']]);
        $bot = Nutgram::fake();
        $request = ['json' => [
            'chat_id' => self::ADMIN,
            'text' => 'یادداشت را بفرستید («-» برای حذف):',
            'reply_markup' => InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel')),
        ]];

        foreach ([[TypedShortcut::class, PromptReply::class], [PromptReply::class, TypedShortcut::class]] as $order) {
            $out = $request;
            foreach ($order as $step) {
                $out = $step === PromptReply::class
                    ? PromptReply::normalizeRequest($out, 'sendMessage')
                    : TypedShortcut::normalizeRequest($out, 'sendMessage', $bot, $this->tenant);
            }
            $markup = json_decode(json_encode($out['json']['reply_markup']), true);
            $this->assertTrue($markup['force_reply'] ?? false, implode(' → ', $order).' lost force_reply');
            $this->assertStringStartsWith('typed:dash:', $markup['inline_keyboard'][0][0]['callback_data']);
        }
    }

    public function test_a_prompt_with_no_open_step_gets_no_button(): void
    {
        $out = TypedShortcut::normalizeRequest(['json' => [
            'chat_id' => self::ADMIN,
            'text' => 'برای حذف، «-» بفرستید.',
            'reply_markup' => ['inline_keyboard' => [[['text' => '❌ لغو', 'callback_data' => 'cancel']]]],
        ]], 'sendMessage', Nutgram::fake(), $this->tenant);

        $this->assertCount(1, $out['json']['reply_markup']['inline_keyboard']);
    }

    /** A step whose only way out is «🔙» (the per-GB price step) gets the button above that row. */
    public function test_a_step_whose_way_out_is_back_gets_the_button_above_back(): void
    {
        $this->admin->update(['meta' => ['awaiting' => 'gbprate:0:720']]);
        $out = TypedShortcut::normalizeRequest(['json' => [
            'chat_id' => self::ADMIN,
            'text' => "قیمت هر گیگ را بفرستید.\n«-» بفرستید تا این مدت دست نخورد.",
            'reply_markup' => ['inline_keyboard' => [[['text' => '🔙 بازگشت', 'callback_data' => 'gbpv:0']]]],
        ]], 'editMessageText', Nutgram::fake(), $this->tenant);

        $grid = $out['json']['reply_markup']['inline_keyboard'];
        $this->assertCount(2, $grid);
        $this->assertSame('⏭ این مورد بدون تغییر', $grid[0][0]['text']);
        $this->assertStringStartsWith('typed:dash:', $grid[0][0]['callback_data']);
        $this->assertSame('gbpv:0', $grid[1][0]['callback_data']);
    }

    /** A plain screen with «🔙» and no open step is not a step, whatever its text says. */
    public function test_a_back_screen_with_no_open_step_gets_no_button(): void
    {
        $out = TypedShortcut::normalizeRequest(['json' => [
            'chat_id' => self::ADMIN,
            'text' => '«-» بفرستید تا این مدت دست نخورد.',
            'reply_markup' => ['inline_keyboard' => [[['text' => '🔙 بازگشت', 'callback_data' => 'gbpv:0']]]],
        ]], 'editMessageText', Nutgram::fake(), $this->tenant);

        $this->assertCount(1, $out['json']['reply_markup']['inline_keyboard']);
    }

    /**
     * A reply keyboard sent as an OBJECT (the «✅ شماره شما ثبت شد» answer to a shared contact uses
     * ReplyKeyboardRemove::make(true)) has no inline rows: the request goes out untouched, and
     * nothing is reported. It used to be read as an array, throw, and be reported on every shared
     * contact — the message still went out, but every one left an error behind.
     */
    public function test_a_reply_keyboard_object_passes_through_without_an_error(): void
    {
        Exceptions::fake();
        $request = ['json' => [
            'chat_id' => self::ADMIN,
            'text' => '✅ شماره شما ثبت شد. متشکریم!',
            'reply_markup' => ReplyKeyboardRemove::make(true),
        ]];

        $out = TypedShortcut::normalizeRequest($request, 'sendMessage', Nutgram::fake(), $this->tenant);

        $this->assertSame($request, $out);
        Exceptions::assertNothingReported();
    }
}
