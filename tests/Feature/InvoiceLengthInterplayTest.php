<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Category;
use App\Models\InfoBlock;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\InvoiceView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The pre-invoice once every workstream has put something on it.
 *
 * Info blocks (WS1) were budgeted at 1400 glyphs on their own, and the rest of the invoice was never
 * counted: a 400-character description, a twelve-question order form, the price breakdown, the tax
 * lines — and the notice a caller puts above it. Together they passed Telegram's 4096 and the send
 * failed as «message is too long»: the customer picked a plan and received nothing.
 */
class InvoiceLengthInterplayTest extends TestCase
{
    use RefreshDatabase;

    private function world(int $answers, ?string $value = null, string $type = 'text', array $meta = [], bool $blocks = true): Order
    {
        $tenant = Tenant::create([
            'slug' => 'longinv', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:LONG', 'bot_username' => 'longbot', 'branding' => ['name' => 'Shop'],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4401, 'first_name' => 'C']);
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $cat->id, 'name' => str_repeat('پلن ', 15),
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 100000,
            'is_active' => true, 'visibility' => 'public', 'description' => str_repeat('توضیح بلند ', 40),
        ]);
        foreach ($blocks ? range(1, InfoBlock::MAX_PER_OWNER) : [] as $i) {
            InfoBlock::create([
                'tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'type' => 'faq', 'sort_order' => $i,
                'title' => mb_substr(str_repeat("سؤال {$i} ", 20), 0, InfoBlock::MAX_TITLE),
                'body' => mb_substr(str_repeat('پاسخ مفصل ', 100), 0, InfoBlock::MAX_BODY),
            ]);
        }

        $form = [];
        foreach (range(1, $answers) as $i) {
            $form[] = ['label' => mb_substr(str_repeat("پرسش {$i} ", 10), 0, 40), 'value' => $value ?? str_repeat('پاسخ ', 50), 'type' => $type];
        }

        return Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => array_merge($meta, $form === [] ? [] : ['answers' => $form]),
        ]);
    }

    private function units(string $html): int
    {
        $visible = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);

        return intdiv(strlen(mb_convert_encoding($visible, 'UTF-16LE', 'UTF-8')), 2);
    }

    public function test_a_full_order_form_and_every_info_block_still_fit_one_message_with_room_for_a_notice(): void
    {
        $text = InvoiceView::text($this->world(answers: 12));

        $this->assertLessThanOrEqual(4096 - 300, $this->units($text), 'no room left for the notice callers prepend');
        $this->assertStringContainsString('مبلغ قابل پرداخت', $text, 'the amount survives');
        $this->assertStringContainsString('پرسش 12', $text, 'the customer\'s own answers survive');
    }

    public function test_without_a_form_the_blocks_are_shown_as_before(): void
    {
        $text = InvoiceView::text($this->world(answers: 0));

        $this->assertStringContainsString('<blockquote expandable>', $text);
        $this->assertStringContainsString('سؤال 1', $text);
        $this->assertStringContainsString('مورد دیگر', $text, 'the budget still folds the rest into a count');
    }

    public function test_twelve_full_textarea_answers_are_shortened_for_display_only(): void
    {
        // Twelve textarea questions (the form's maximum), each answered to its 1000-character cap,
        // with emoji — two UTF-16 units apiece, which is how Telegram counts.
        $value = str_repeat('پاسخ طولانی 🎮 ', 72);
        $order = $this->world(answers: 12, value: $value, type: 'textarea', meta: ['gift' => true, 'family_qty' => 3], blocks: false);
        $order->tenant->update(['branding' => array_merge($order->tenant->branding ?? [], ['vat' => ['enabled' => true, 'percent' => 10, 'tax_id' => '1234567890']])]);

        $text = InvoiceView::text($order->fresh());

        $this->assertLessThanOrEqual(4096 - 300, $this->units($text), 'the answers alone must not push the invoice past Telegram\'s cap');
        $this->assertStringContainsString('مبلغ قابل پرداخت', $text);
        $this->assertStringContainsString('روش پرداخت را انتخاب کنید', $text, 'the tail after the answers survives');
        foreach (range(1, 12) as $i) {
            $this->assertStringContainsString("پرسش {$i}", $text, "question {$i} is still listed");
        }
        $this->assertStringContainsString('…', $text, 'a shortened answer says so');
        $this->assertSame($value, $order->fresh()->meta['answers'][11]['value'], 'the stored answer stays complete');
    }

    public function test_short_answers_are_shown_whole(): void
    {
        $text = InvoiceView::text($this->world(answers: 3, value: 'player-4471', blocks: false));

        $this->assertStringContainsString('player-4471', $text);
        $this->assertStringNotContainsString('player-4471…', $text);
    }
}
