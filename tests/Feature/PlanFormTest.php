<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Plan;
use App\Models\PlanField;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;
use App\Models\Category;

/**
 * «فرم سفارش» — the seller's own questions, asked before the money.
 *
 * Two halves that must not be tested as one. The ADMIN half builds a form and has to obey
 * Project rule: one prompt per field, a list with ➕ and 🗑, no separators anywhere. The CUSTOMER half
 * answers it, and its whole contract is that nothing is charged until the last required answer is
 * in — so half these tests assert that no `Order` row exists yet.
 */
class PlanFormTest extends TestCase
{
    use RefreshDatabase;

    private static int $updateId = 1000;

    private const ADMIN = 7701;

    private const BUYER = 7702;

    private Nutgram $fakeBot;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    // ── the seller builds one ───────────────────────────────────────────────────────────────

    public function test_a_question_is_built_one_step_at_a_time_and_never_from_one_line(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);

        $this->tap($tenant, "pfadd:{$plan->id}");
        $out = $this->type($tenant, 'شناسهٔ بازیکن شما؟');
        $this->assertStringContainsString('جواب این سؤال چه شکلی است', $out, 'the type is a step of its own');

        $this->tap($tenant, "pftype:{$plan->id}:".PlanField::TEXT);
        $this->assertStringContainsString('الزامی', $this->lastText());

        $this->tap($tenant, "pfreq:{$plan->id}:1");
        $out = $this->type($tenant, 'در تنظیمات بازی، بالای صفحه');

        $field = PlanField::where('plan_id', $plan->id)->firstOrFail();
        $this->assertSame('شناسهٔ بازیکن شما؟', $field->label);
        $this->assertSame(PlanField::TEXT, $field->type);
        $this->assertTrue($field->is_required);
        $this->assertSame('در تنظیمات بازی، بالای صفحه', $field->help);
        $this->assertStringContainsString('فرم سفارش', $out, 'and lands back on the list');
    }

    public function test_the_help_line_can_be_skipped_with_a_button(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);

        $this->tap($tenant, "pfadd:{$plan->id}");
        $this->type($tenant, 'ایمیل شما؟');
        $this->tap($tenant, "pftype:{$plan->id}:".PlanField::EMAIL);
        $this->tap($tenant, "pfreq:{$plan->id}:0");
        $this->tap($tenant, "pfhelpskip:{$plan->id}");

        $field = PlanField::where('plan_id', $plan->id)->firstOrFail();
        $this->assertNull($field->help);
        $this->assertFalse($field->is_required);
    }

    public function test_choice_options_are_collected_one_per_message_with_their_own_delete(): void
    {
        // The separator shortcut this design exists to refuse: «تومان,دلار» typed as one line would
        // make «۱٬۰۰۰ تومان» unofferable as an option.
        $tenant = $this->shop();
        $plan = $this->product($tenant);

        $this->tap($tenant, "pfadd:{$plan->id}");
        $this->type($tenant, 'کدام منطقه؟');
        $out = $this->tap($tenant, "pftype:{$plan->id}:".PlanField::CHOICE);
        $this->assertStringContainsString('هنوز گزینه‌ای ندارد', $out);
        $this->assertStringNotContainsString('pfoptdone', $out, 'cannot finish with no options');

        $this->tap($tenant, "pfoptadd:{$plan->id}");
        $this->type($tenant, 'ایران');
        $this->tap($tenant, "pfoptadd:{$plan->id}");
        $out = $this->type($tenant, 'ترکیه');

        // A typed step ends in a fresh message with a button back to the list — house style, because
        // the only message in hand on a text update is the admin's own and cannot be edited.
        $this->assertStringContainsString('اضافه شد', $out);
        $this->assertStringContainsString("pfoptlist:{$plan->id}", $out);

        $out = $this->tap($tenant, "pfoptlist:{$plan->id}");
        $this->assertStringContainsString('pfoptdrop:'.$plan->id.':0', $out, 'each option has its own 🗑');
        $this->assertStringContainsString('pfoptdone', $out, 'two is enough to finish');

        $this->tap($tenant, "pfoptdone:{$plan->id}");
        $this->tap($tenant, "pfreq:{$plan->id}:1");
        $this->tap($tenant, "pfhelpskip:{$plan->id}");

        $field = PlanField::where('plan_id', $plan->id)->firstOrFail();
        $this->assertSame(['ایران', 'ترکیه'], $field->choices());
    }

    public function test_a_duplicate_option_is_refused_rather_than_stored_twice(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);

        $this->tap($tenant, "pfadd:{$plan->id}");
        $this->type($tenant, 'کدام منطقه؟');
        $this->tap($tenant, "pftype:{$plan->id}:".PlanField::CHOICE);
        $this->tap($tenant, "pfoptadd:{$plan->id}");
        $this->type($tenant, 'ایران');
        $this->tap($tenant, "pfoptadd:{$plan->id}");
        $out = $this->type($tenant, 'ایران');

        $this->assertStringContainsString('از قبل هست', $out);
    }

    public function test_questions_are_reordered_by_swapping_and_deleted_one_by_one(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $first = $this->field($plan, ['label' => 'یک', 'sort_order' => 1]);
        $second = $this->field($plan, ['label' => 'دو', 'sort_order' => 2]);

        $this->tap($tenant, "pfdown:{$first->id}");

        $this->assertSame(2, (int) $first->fresh()->sort_order);
        $this->assertSame(1, (int) $second->fresh()->sort_order);

        $out = $this->tap($tenant, "pfdelask:{$second->id}");
        $this->assertStringContainsString('✅ بله، حذف کن', $out, 'never a one-tap delete');

        $this->tap($tenant, "pfdel:{$second->id}");
        $this->assertNull(PlanField::find($second->id));
    }

    public function test_renaming_a_question_keeps_its_key_so_old_answers_stay_addressed(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $field = $this->field($plan, ['label' => 'ایمیل', 'key' => 'email']);

        $this->tap($tenant, "pfset:label:{$field->id}");
        $this->type($tenant, 'ایمیل شما برای تحویل');

        $this->assertSame('ایمیل شما برای تحویل', $field->fresh()->label);
        $this->assertSame('email', $field->fresh()->key);
    }

    public function test_the_preview_reads_exactly_as_the_customer_will_be_asked(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'منطقه؟', 'key' => 'r', 'type' => PlanField::CHOICE, 'options' => ['ایران', 'ترکیه'], 'help' => 'کشور حساب', 'sort_order' => 1]);
        $this->field($plan, ['label' => 'چند نفر؟', 'key' => 'n', 'type' => PlanField::NUMBER, 'min_value' => 1, 'max_value' => 5, 'is_required' => false, 'sort_order' => 2]);

        $out = $this->tap($tenant, "pfpreview:{$plan->id}");

        $this->assertStringContainsString('منطقه؟', $out);
        $this->assertStringContainsString('کشور حساب', $out, 'the help line');
        $this->assertStringContainsString('ایران · ترکیه', $out, 'the options');
        $this->assertStringContainsString('(اختیاری)', $out);
        $this->assertStringContainsString('از ۱ تا ۵', $out, 'the bounds, in Persian digits');
    }

    public function test_help_and_bounds_are_edited_from_the_card_and_cleared_with_a_dash(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $field = $this->field($plan, ['label' => 'چند نفر؟', 'key' => 'n', 'type' => PlanField::NUMBER]);

        $this->tap($tenant, "pfset:help:{$field->id}");
        $this->type($tenant, 'تعداد صندلی');
        $this->assertSame('تعداد صندلی', $field->fresh()->help);

        $this->tap($tenant, "pfset:min:{$field->id}");
        $this->type($tenant, '۲');
        $this->tap($tenant, "pfset:max:{$field->id}");
        $this->type($tenant, '۱۰');
        $this->assertSame([2, 10], [$field->fresh()->min_value, $field->fresh()->max_value], 'Persian digits read');

        $this->tap($tenant, "pfset:help:{$field->id}");
        $this->type($tenant, '-');
        $this->tap($tenant, "pfset:max:{$field->id}");
        $this->type($tenant, '-');

        $this->assertNull($field->fresh()->help);
        $this->assertNull($field->fresh()->max_value);
        $this->assertSame(2, $field->fresh()->min_value, 'the other bound is untouched');
    }

    public function test_a_bound_that_crosses_the_other_is_refused(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $field = $this->field($plan, ['label' => 'چند؟', 'key' => 'n', 'type' => PlanField::NUMBER, 'min_value' => 5]);

        $this->tap($tenant, "pfset:max:{$field->id}");
        $out = $this->type($tenant, '3');

        $this->assertStringContainsString('نمی‌خواند', $out);
        $this->assertNull($field->fresh()->max_value);
    }

    public function test_required_is_toggled_from_the_card(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $field = $this->field($plan, ['label' => 'ایمیل؟', 'key' => 'e', 'is_required' => true]);

        $out = $this->tap($tenant, "pftoggle:{$field->id}");

        $this->assertFalse($field->fresh()->is_required);
        $this->assertStringContainsString('اختیاری شد', $out);
    }

    public function test_a_saved_choice_gains_and_loses_options_one_at_a_time(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $field = $this->field($plan, ['label' => 'منطقه؟', 'key' => 'r', 'type' => PlanField::CHOICE, 'options' => ['ایران', 'ترکیه']]);

        $this->tap($tenant, "pfoptnew:{$field->id}");
        $this->type($tenant, 'امارات');
        $this->assertSame(['ایران', 'ترکیه', 'امارات'], $field->fresh()->choices());

        $this->tap($tenant, "pfoptdel:{$field->id}:0");
        $this->assertSame(['ترکیه', 'امارات'], $field->fresh()->choices(), 'the rest close ranks');

        $out = $this->tap($tenant, "pfoptdel:{$field->id}:0");
        $this->assertStringContainsString('حداقل دو گزینه', $out, 'and the list warns when it drops under two');
    }

    public function test_a_form_is_capped_at_twelve_questions(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        for ($i = 1; $i <= 12; $i++) {
            $this->field($plan, ['label' => "سؤال {$i}", 'key' => "q{$i}", 'sort_order' => $i]);
        }

        $list = $this->tap($tenant, "pform:{$plan->id}");
        $this->assertStringNotContainsString('pfadd:', $list, 'no ➕ on a full form');

        $out = $this->tap($tenant, "pfadd:{$plan->id}");
        $this->assertStringContainsString('زیاد است', $out);
        $this->assertSame(12, PlanField::where('plan_id', $plan->id)->count());
    }

    public function test_the_first_question_has_no_up_arrow_and_moving_up_swaps(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $first = $this->field($plan, ['label' => 'یک', 'sort_order' => 1]);
        $second = $this->field($plan, ['label' => 'دو', 'sort_order' => 2]);

        $list = $this->tap($tenant, "pform:{$plan->id}");
        $this->assertStringNotContainsString("pfup:{$first->id}", $list);
        $this->assertStringNotContainsString("pfdown:{$second->id}", $list);

        $this->tap($tenant, "pfup:{$second->id}");
        $this->assertSame(1, (int) $second->fresh()->sort_order);
        $this->assertSame(2, (int) $first->fresh()->sort_order);
    }

    public function test_a_stale_type_tap_after_the_wizard_expired_says_so_and_stores_nothing(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);

        // No wizard armed at all — the admin's meta was cleared by a cancel or by the TTL.
        $out = $this->tap($tenant, "pftype:{$plan->id}:".PlanField::TEXT);

        $this->assertStringContainsString('منقضی شد', $out);
        $this->assertSame(0, PlanField::where('plan_id', $plan->id)->count());
    }

    public function test_the_key_is_derived_and_kept_unique_without_the_seller_typing_one(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);

        $this->assertSame('player_id', PlanField::keyFor($plan, 'Player ID'));
        $this->assertSame('f1', PlanField::keyFor($plan, 'شناسهٔ بازیکن؟'), 'a Persian label has no ascii slug; positional is honest');

        $this->field($plan, ['label' => 'x', 'key' => 'player_id']);
        $this->assertSame('player_id_2', PlanField::keyFor($plan, 'Player ID'), 'a taken slug gets a suffix, never a collision');
    }

    // ── the customer answers it ─────────────────────────────────────────────────────────────

    public function test_the_questions_are_asked_before_any_order_exists(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'شناسهٔ بازیکن؟', 'key' => 'pid']);
        $this->stock($plan);

        $out = $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);

        $this->assertStringContainsString('شناسهٔ بازیکن؟', $out);
        $this->assertStringNotContainsString('روش پرداخت', $out);
        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->count(), 'nothing charged, nothing reserved');
    }

    public function test_the_last_answer_produces_the_invoice(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'شناسهٔ بازیکن؟', 'key' => 'pid', 'sort_order' => 1]);
        $this->field($plan, ['label' => 'ایمیل؟', 'key' => 'email', 'type' => PlanField::EMAIL, 'sort_order' => 2]);
        $this->stock($plan);

        $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);
        $this->type($tenant, '123456', from: self::BUYER);
        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->count(), 'one answer is not a sale');

        $out = $this->type($tenant, 'ALI@Example.COM', from: self::BUYER);

        $this->assertStringContainsString('روش پرداخت', $out);
        $order = Order::where('tenant_id', $tenant->id)->firstOrFail();
        // Field by field rather than whole-array: MySQL stores a JSON object with its keys reordered
        // (by length, then value), so an identity check on the map would pass on sqlite and fail in
        // production. The ORDER OF THE ANSWERS is a JSON array and is preserved on both, which is
        // the part that has to hold — the seller reads them in the order they were asked.
        $answers = $order->meta['answers'];
        $this->assertCount(2, $answers);
        $this->assertSame(['pid', 'شناسهٔ بازیکن؟', 'text', '123456'],
            [$answers[0]['key'], $answers[0]['label'], $answers[0]['type'], $answers[0]['value']]);
        $this->assertSame(['email', 'ایمیل؟', 'email', 'ali@example.com'],
            [$answers[1]['key'], $answers[1]['label'], $answers[1]['type'], $answers[1]['value']],
            'the question as asked, and the answer normalised');
    }

    public function test_a_bad_answer_is_refused_and_the_question_asked_again(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'ایمیل؟', 'key' => 'email', 'type' => PlanField::EMAIL]);
        $this->stock($plan);

        $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);
        $out = $this->type($tenant, 'not-an-email', from: self::BUYER);

        $this->assertStringContainsString('ایمیل معتبر نیست', $out);
        $this->assertStringContainsString('ایمیل؟', $out, 'and asked again');
        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->count());
    }

    public function test_a_number_outside_its_bounds_is_refused(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, [
            'label' => 'چند نفر؟', 'key' => 'seats', 'type' => PlanField::NUMBER,
            'min_value' => 2, 'max_value' => 10,
        ]);
        $this->stock($plan);

        $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);
        $out = $this->type($tenant, '۱', from: self::BUYER);

        $this->assertStringContainsString('حداقل ۲', $out, 'and the Persian digit was read');
        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->count());
    }

    public function test_an_optional_question_can_be_skipped_and_a_required_one_cannot(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'الزامی؟', 'key' => 'must', 'sort_order' => 1]);
        $this->field($plan, ['label' => 'اختیاری؟', 'key' => 'maybe', 'is_required' => false, 'sort_order' => 2]);
        $this->stock($plan);

        $out = $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);
        $this->assertStringNotContainsString('sfskip', $out, 'no skip button on a required question');

        $out = $this->type($tenant, 'جواب', from: self::BUYER);
        $this->assertStringContainsString('sfskip', $out);

        $this->tap($tenant, "sfskip:{$plan->id}", from: self::BUYER);

        $order = Order::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('', $order->meta['answers'][1]['value'], 'recorded as skipped, not absent');
    }

    public function test_going_back_drops_the_answer_it_returns_to(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'اول؟', 'key' => 'a', 'sort_order' => 1]);
        $this->field($plan, ['label' => 'دوم؟', 'key' => 'b', 'sort_order' => 2]);
        $this->stock($plan);

        $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);
        $this->type($tenant, 'یک', from: self::BUYER);
        $out = $this->tap($tenant, "sfback:{$plan->id}", from: self::BUYER);

        $this->assertStringContainsString('اول؟', $out, 'the first question again');

        $this->type($tenant, 'یک دوباره', from: self::BUYER);
        $this->type($tenant, 'دو', from: self::BUYER);

        $order = Order::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('یک دوباره', $order->meta['answers'][0]['value']);
        $this->assertCount(2, $order->meta['answers'], 'and no duplicate left behind');
    }

    public function test_a_choice_is_answered_by_tapping_and_a_typed_stranger_is_refused(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, [
            'label' => 'منطقه؟', 'key' => 'region', 'type' => PlanField::CHOICE,
            'options' => ['ایران', 'ترکیه'],
        ]);
        $this->stock($plan);

        $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);
        $out = $this->type($tenant, 'آلمان', from: self::BUYER);
        $this->assertStringContainsString('یکی از گزینه‌ها', $out);

        $this->tap($tenant, "sfpick:{$plan->id}:1", from: self::BUYER);

        $order = Order::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('ترکیه', $order->meta['answers'][0]['value']);
    }

    public function test_a_half_built_choice_is_not_asked_at_all(): void
    {
        // A `choice` with one option is a question with no way to answer it. It is dropped rather
        // than shown, and the product still sells.
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'منطقه؟', 'key' => 'region', 'type' => PlanField::CHOICE, 'options' => ['ایران']]);
        $this->stock($plan);

        $out = $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);

        $this->assertStringContainsString('روش پرداخت', $out);
        $this->assertStringNotContainsString('منطقه؟', $out);
    }

    public function test_a_username_question_offers_the_customers_own_and_fills_it_in_one_tap(): void
    {
        // A wrong @username is the commonest reason a delivery fails, and the customer most likely
        // to mistype their own is the one retyping it from memory.
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'یوزرنیم تلگرام؟', 'key' => 'tg', 'type' => PlanField::USERNAME]);
        $this->stock($plan);

        // Sent the way Telegram sends it — on the update itself. The bot refreshes the stored
        // username off every message, which is right and which means a fixture that only writes the
        // column is testing a value the next update would overwrite.
        $out = $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER, username: 'sampleuser');
        $this->assertStringContainsString('@sampleuser', $out, 'offered on the button');
        $this->assertStringContainsString("sfme:{$plan->id}", $out);

        $this->tap($tenant, "sfme:{$plan->id}", from: self::BUYER, username: 'sampleuser');

        $order = Order::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('@sampleuser', $order->meta['answers'][0]['value']);
    }

    public function test_the_same_button_fills_a_phone_question_from_what_the_shop_already_holds(): void
    {
        $tenant = $this->shop();
        BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::BUYER)->update(['phone' => '989120724013']);
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'شماره؟', 'key' => 'ph', 'type' => PlanField::PHONE]);
        $this->stock($plan);

        $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);
        $this->tap($tenant, "sfme:{$plan->id}", from: self::BUYER);

        $order = Order::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('989120724013', $order->meta['answers'][0]['value']);
    }

    public function test_the_button_is_absent_when_the_shop_has_nothing_to_fill_it_with(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'یوزرنیم؟', 'key' => 'tg', 'type' => PlanField::USERNAME]);
        $this->stock($plan);

        $out = $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);

        $this->assertStringNotContainsString('sfme:', $out, 'this buyer has no username on file');
    }

    public function test_cancelling_the_form_disarms_it_so_a_later_message_is_not_an_answer(): void
    {
        // The bug this closes: «✖️ انصراف» drew the shelf but left `sform:{plan}` armed, so the
        // customer's next message — «سلام» to support, say — was stored as their answer and the
        // next question followed them around the shop.
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'شناسه؟', 'key' => 'pid']);
        $this->stock($plan);

        $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);
        $this->tap($tenant, "sfcancel:{$plan->id}", from: self::BUYER);
        $out = $this->type($tenant, 'سلام', from: self::BUYER);

        $this->assertStringNotContainsString('شناسه؟', $out, 'not re-asked');
        $buyer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::BUYER)->first();
        $this->assertArrayNotHasKey('service_form', $buyer->meta ?? []);
        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->count());
    }

    public function test_a_product_withdrawn_mid_form_tells_the_customer_and_disarms(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'شناسه؟', 'key' => 'pid']);
        $this->stock($plan);

        $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);
        $plan->update(['is_active' => false]);
        $out = $this->type($tenant, '123', from: self::BUYER);

        $this->assertStringContainsString('دیگر در دسترس نیست', $out);
        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->count());
    }

    public function test_a_photo_answers_a_file_question_and_is_called_a_photo(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'اسکرین‌شات؟', 'key' => 'shot', 'type' => PlanField::FILE]);
        $this->stock($plan);

        $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);
        $out = $this->dispatch($tenant, ['message' => [
            'message_id' => 4, 'date' => 1000,
            'chat' => ['id' => self::BUYER, 'type' => 'private'],
            'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'X'],
            'photo' => [
                ['file_id' => 'small', 'file_unique_id' => 's', 'width' => 90, 'height' => 90],
                ['file_id' => 'LARGEST-PHOTO', 'file_unique_id' => 'l', 'width' => 1280, 'height' => 1280],
            ],
        ]]);

        $this->assertStringContainsString('روش پرداخت', $out);
        $order = Order::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('LARGEST-PHOTO', $order->meta['answers'][0]['value'], 'the largest size, which is the one worth keeping');
        $this->assertSame('عکس', $order->meta['answers'][0]['file_name']);
    }

            public function test_answers_are_normalised_the_way_the_seller_reads_them(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'یوزرنیم؟', 'key' => 'u', 'type' => PlanField::USERNAME, 'sort_order' => 1]);
        $this->field($plan, ['label' => 'شماره؟', 'key' => 'p', 'type' => PlanField::PHONE, 'sort_order' => 2]);
        $this->field($plan, ['label' => 'توضیح؟', 'key' => 't', 'type' => PlanField::TEXTAREA, 'sort_order' => 3]);
        $this->stock($plan);

        $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);
        $this->type($tenant, '@SampleUser', from: self::BUYER);
        $this->type($tenant, '۰۹۱۲-۰۷۲ ۴۰۱۳', from: self::BUYER);
        $out = $this->type($tenant, str_repeat('ب', 1001), from: self::BUYER);
        $this->assertStringContainsString('خیلی بلند', $out, 'a textarea has a ceiling too');

        $this->type($tenant, "خط اول\nخط دوم", from: self::BUYER);

        $answers = Order::where('tenant_id', $tenant->id)->firstOrFail()->meta['answers'];
        $this->assertSame('@sampleuser', $answers[0]['value'], 'lower-cased, with the @');
        $this->assertSame('09120724013', $answers[1]['value'], 'digits only, Persian folded');
        $this->assertSame("خط اول\nخط دوم", $answers[2]['value'], 'line breaks survive — they are the paragraphs');
    }

    public function test_a_scoped_admin_without_catalog_cannot_touch_the_form(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        // A support-only admin: real, trusted, and not the person who shapes the catalogue.
        $branding = $tenant->branding;
        $branding['admin_scopes'] = [(string) 8808 => ['support']];
        $branding['admin_ids'] = [self::ADMIN, 8808];
        $tenant->update(['branding' => $branding]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 8808, 'first_name' => 'Support']);

        $this->tap($tenant, "pfadd:{$plan->id}", from: 8808);
        $this->type($tenant, 'سؤال قاچاقی', from: 8808);

        $this->assertSame(0, PlanField::where('plan_id', $plan->id)->count());
    }

            public function test_a_typed_answer_to_a_file_question_is_refused(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'فایل؟', 'key' => 'f', 'type' => PlanField::FILE]);
        $this->stock($plan);

        $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);
        $out = $this->type($tenant, 'اینجا بگیرش', from: self::BUYER);

        $this->assertStringContainsString('فایل یا عکس بفرستید', $out);
        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->count());
    }

    public function test_the_answers_are_on_every_surface_the_seller_reads_an_order_from(): void
    {
        // «جواب سوال فرم کجاست؟؟» — they were on the order and on the queue card, and a pool
        // product never reaches the queue. So: the customer's invoice before paying, the sale
        // notification, and the admin's service card once it is delivered.
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->field($plan, ['label' => 'شناسهٔ بازیکن؟', 'key' => 'pid']);
        $this->stock($plan);

        $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);
        $invoice = $this->type($tenant, '99887766', from: self::BUYER);

        $this->assertStringContainsString('پاسخ‌های فرم', $invoice, 'the customer sees what they answered');
        $this->assertStringContainsString('99887766', $invoice);

        $order = Order::where('tenant_id', $tenant->id)->firstOrFail();
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $order->bot_user_id, 'order_id' => $order->id,
            'external_id' => 'pool-1', 'status' => 'active',
        ]);

        $card = $this->tap($tenant, "asvc:{$account->id}");
        $this->assertStringContainsString('شناسهٔ بازیکن؟', $card, 'and so does the operator, afterwards');
        $this->assertStringContainsString('99887766', $card);
    }

    public function test_a_product_with_no_form_is_untouched(): void
    {
        $tenant = $this->shop();
        $plan = $this->product($tenant);
        $this->stock($plan);

        $out = $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);

        $this->assertStringContainsString('روش پرداخت', $out);
        $order = Order::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertArrayNotHasKey('answers', $order->meta ?? []);
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "pf{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:PF{$n}", 'bot_username' => "pfbot{$n}",
            'branding' => ['name' => 'فروشگاه', 'admin_ids' => [self::ADMIN]],
            'switches' => ['virtual_services' => true],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Ali']);

        return $tenant;
    }

        /** @param array<string,mixed> $attrs */
    private function field(Plan $plan, array $attrs = []): PlanField
    {
        return PlanField::create(array_merge([
            'tenant_id' => $plan->tenant_id,
            'plan_id' => $plan->id,
            'key' => 'k'.PlanField::where('plan_id', $plan->id)->count(),
            'label' => 'سؤال',
            'type' => PlanField::TEXT,
            'is_required' => true,
            'sort_order' => PlanField::where('plan_id', $plan->id)->count() + 1,
        ], $attrs));
    }

    private function stock(Plan $plan): void
    {
        ManualConfig::create([
            'tenant_id' => $plan->tenant_id, 'plan_id' => $plan->id,
            'config' => 'SECRET-CODE',
        ]);
    }

    private string $last = '';

    private function lastText(): string
    {
        return $this->last;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN, ?string $username = null): string
    {
        // Nulls only — a bare array_filter() drops `is_bot => false` and the hydrator refuses it.
        $sender = array_filter(
            ['id' => $from, 'is_bot' => false, 'first_name' => 'X', 'username' => $username],
            fn ($v) => $v !== null,
        );

        return $this->last = $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => $sender,
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => $sender,
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->last = $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
            'text' => $text,
        ]]);
    }

    private function sendDocument(Tenant $tenant, string $fileId, string $name, int $from = self::ADMIN): string
    {
        return $this->last = $this->dispatch($tenant, ['message' => [
            'message_id' => 3, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
            'document' => ['file_id' => $fileId, 'file_unique_id' => 'u1', 'file_name' => $name],
        ]]);
    }

    /** @param array<string,mixed> $payload */
    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        // Inside the tenant's context, exactly as WebhookController runs an update: without it the
        // BelongsToTenant scope filters nothing, and a read that only works because of that (a
        // reseller's bot reading its parent's scoped rows) passes here and fails in production.
        TenantContext::for($tenant, fn () => $bot->processUpdate($hydrator->hydrate(
            // A counter, not a random number. BotHandlers memoises one BotContext per update id, so two
            // consecutive updates that drew the same id shared the first one's stale `awaiting` — and
            // the second answer of a three-step form was read as the first. Rare enough to pass for
            // months and still fail a full run (reproduced by pinning the id).
            array_merge(['update_id' => ++self::$updateId], $payload),
            Update::class,
        )));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= TelegramRequests::raw($call['request']);
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $attrs */
    private function product(Tenant $tenant, array $attrs = []): Plan
    {
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'مجازی', 'is_visible' => true, 'kind' => 'product']);

        return Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'شارژ بازی',
            'duration_days' => 30, 'price_retail' => 500_000,
            'is_active' => true, 'is_manual' => true, 'visibility' => 'public', 'kind' => 'product',
        ], $attrs));
    }}
