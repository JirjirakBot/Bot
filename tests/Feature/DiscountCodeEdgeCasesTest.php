<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\DiscountEntryScreen;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\CodeGuesses;
use App\Support\Jalali;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Discount codes: the paths the feature tests had not walked — how the owner's numbers are read on
 * create and on edit, a code taken by somebody else mid-wizard, how a customer's typing is matched to
 * a code, a code that has not opened yet, and guessing.
 */
class DiscountCodeEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 8101;

    private const CLERK = 8102;

    private const BUYER = 8202;

    private Tenant $shop;

    private Plan $plan;

    private Location $loc;

    private BotUser $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->shop = Tenant::create([
            'slug' => 'dce'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:DCE', 'bot_username' => 'dcebot',
            'branding' => ['admin_ids' => [self::ADMIN, self::CLERK], 'admin_scopes' => [(string) self::CLERK => ['tickets']]],
            'switches' => ['service_name' => false],
        ]);
        BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::CLERK, 'first_name' => 'C']);
        $category = Category::create(['tenant_id' => $this->shop->id, 'name' => '1m', 'is_visible' => true]);
        $panel = Panel::create([
            'tenant_id' => $this->shop->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->loc = Location::create([
            'tenant_id' => $this->shop->id, 'panel_id' => $panel->id, 'name' => 'L', 'external_ref' => '1',
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $this->plan = Plan::create([
            'tenant_id' => $this->shop->id, 'category_id' => $category->id, 'name' => 'Alpha',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'], 'ip_limit' => 1,
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->syncWithoutDetaching([$this->loc->id => ['price_delta' => 0]]);
        $this->buyer = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => self::BUYER, 'first_name' => 'B']);
    }

    /** @param  array<string, mixed>  $payload */
    private function dispatch(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->shop->fresh());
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

    private function tap(string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch(['callback_query' => [
            'id' => (string) random_int(1, 99999), 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A']],
        ]]);
    }

    private function say(string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch(['message' => [
            'message_id' => 2, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }

    private function code(array $attrs = []): DiscountCode
    {
        return DiscountCode::create(array_merge([
            'tenant_id' => $this->shop->id, 'code' => 'OFF20', 'type' => 'percent', 'value' => 20, 'is_active' => true,
        ], $attrs));
    }

    private function order(): Order
    {
        return Order::create([
            'tenant_id' => $this->shop->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $this->loc->id],
        ]);
    }

    private function applyCode(Order $order, string $typed): string
    {
        $this->buyer->fresh()->update(['meta' => ['awaiting' => "discount:{$order->id}"]]);

        return $this->say($typed, self::BUYER);
    }

    /** The wizard up to the value step, for a code of `$type`. */
    private function toValueStep(string $type, string $code = 'SPRING'): void
    {
        $this->tap('discnew');
        $this->say($code);
        $this->tap("disctype:{$type}");
    }

    // ── the owner's numbers ─────────────────────────────────────────────

    public function test_a_fixed_amount_of_zero_or_words_or_a_minus_is_asked_again(): void
    {
        $this->toValueStep('fixed');

        foreach (['0', '۵۰ هزار', '-5000', '12.5'] as $typed) {
            $this->assertStringContainsString('بیشتر از صفر', $this->say($typed), "«{$typed}» was not refused");
        }
        $this->say('۵۰٬۰۰۰');
        $this->say('۱۰');
        $this->tap('discpu:1');

        $code = DiscountCode::where('code', 'SPRING')->sole();
        $this->assertSame('fixed', $code->type);
        $this->assertSame(50000, (int) $code->value);
        $this->assertSame(10, (int) $code->max_uses);
    }

    public function test_a_fractional_percent_is_refused_rather_than_read_as_ten_times_it(): void
    {
        $this->toValueStep('percent');

        $this->assertStringContainsString('بدون اعشار', $this->say('12.5'));
        $this->say('۲۰');

        $this->assertSame(20, BotUser::where('telegram_id', self::ADMIN)->first()->meta['disc_wizard']['value']);
    }

    /** «1,5» lost its comma and became a 15٪ code; a comma that does not group thousands is refused like the dot. */
    public function test_a_percent_with_a_decimal_comma_is_refused_too(): void
    {
        $this->toValueStep('percent');

        $this->assertStringContainsString('بدون اعشار', $this->say('1,5'));
        $this->assertArrayNotHasKey('value', BotUser::where('telegram_id', self::ADMIN)->first()->meta['disc_wizard'] ?? []);
    }

    /** The cap columns are 32-bit: «5000000000» was a database error mid-wizard on MySQL. Refused and asked again. */
    public function test_caps_and_amounts_past_the_ceiling_are_asked_again(): void
    {
        $this->toValueStep('fixed');
        $this->assertStringContainsString('بیشتر از صفر', $this->say('10000000000000'));
        $this->say('۵۰٬۰۰۰');
        $this->assertStringContainsString('با رقم', $this->say('5000000000'));

        $code = $this->code();
        $this->tap("dset:per_user_limit:{$code->id}");
        $this->assertStringContainsString('عدد صحیح', $this->say('5000000000'));
        $this->assertNull($code->fresh()->per_user_limit);
    }

    public function test_a_cap_typed_as_a_word_is_asked_again_not_saved_as_unlimited(): void
    {
        $this->toValueStep('percent');
        $this->say('20');

        $this->assertStringContainsString('با رقم', $this->say('ده'));
        $this->assertStringContainsString('با رقم', $this->say('-5'));
        $this->say('۰');
        $this->tap('discpu:0');

        $this->assertNull(DiscountCode::where('code', 'SPRING')->sole()->max_uses, '«۰» is the unlimited the prompt promises');
    }

    public function test_editing_a_cap_reads_persian_digits_and_refuses_a_minus_or_an_exponent(): void
    {
        $code = $this->code(['max_uses' => 50]);

        foreach (['-5', '1e3', '1.5'] as $typed) {
            $this->tap("dset:max_uses:{$code->id}");
            $this->say($typed);
            $this->assertSame(50, (int) $code->fresh()->max_uses, "«{$typed}» changed the cap");
        }

        $this->tap("dset:max_uses:{$code->id}");
        $this->say('۳۰');
        $this->assertSame(30, (int) $code->fresh()->max_uses);

        $this->tap("dset:min_amount:{$code->id}");
        $this->say('۱۵۰٬۰۰۰');
        $this->assertSame(150000, (int) $code->fresh()->min_amount);
    }

    public function test_a_code_another_admin_created_meanwhile_is_not_overwritten(): void
    {
        $this->toValueStep('percent');
        $this->say('90');
        $this->say('100');

        // Somebody else publishes the same word while this admin is on the per-user step.
        $theirs = $this->code(['code' => 'SPRING', 'value' => 10, 'max_uses' => 5]);
        $out = $this->tap('discpu:0');

        $this->assertStringContainsString('ساخته نشد', $out);
        $theirs->refresh();
        $this->assertSame(10, (int) $theirs->value, 'their code keeps its value');
        $this->assertSame(5, (int) $theirs->max_uses);
        $this->assertSame(1, DiscountCode::where('code', 'SPRING')->count());
    }

    public function test_an_admin_without_marketing_cannot_type_into_a_codes_fields(): void
    {
        $code = $this->code(['max_uses' => 50]);
        BotUser::where('telegram_id', self::CLERK)->first()->update(['meta' => ['awaiting' => "dfield:max_uses:{$code->id}"]]);

        $this->say('0', self::CLERK);

        $this->assertSame(50, (int) $code->fresh()->max_uses);
    }

    // ── the customer's typing ───────────────────────────────────────────

    public function test_a_code_typed_in_lower_case_persian_digits_or_with_a_direction_mark_applies(): void
    {
        $this->code(['code' => 'NOROOZ1404']);

        foreach (['noorooz', 'norooz۱۴۰۴', "\u{200F}NOROOZ1404\u{200E}", ' norooz1404 '] as $i => $typed) {
            $order = $this->order();
            $this->applyCode($order, $typed);
            if ($i === 0) {
                $this->assertNull($order->fresh()->discount_code, 'a real typo is still a typo');

                continue;
            }
            $this->assertSame('NOROOZ1404', $order->fresh()->discount_code, "«{$typed}» did not apply");
            $this->assertSame(80000, (int) $order->fresh()->amount);
        }
    }

    public function test_a_code_that_has_not_opened_yet_says_when_it_does(): void
    {
        $this->code(['starts_at' => now()->addDays(2)]);
        $order = $this->order();

        $out = $this->applyCode($order, 'OFF20');

        $this->assertStringContainsString('فعال می‌شود', $out);
        $this->assertStringContainsString(Jalali::dateTime(now()->addDays(2)), $out);
        $this->assertNull($order->fresh()->discount_code);
    }

    public function test_a_switched_off_code_that_has_not_opened_yet_is_just_invalid(): void
    {
        $this->code(['starts_at' => now()->addDays(2), 'is_active' => false]);

        $this->assertStringContainsString('نامعتبر', $this->applyCode($this->order(), 'OFF20'));
    }

    public function test_guessing_codes_is_paused_after_ten_misses_and_a_refused_real_code_is_not_a_miss(): void
    {
        $this->code(['min_amount' => 500000]);
        $order = $this->order();

        // A real code refused for its minimum is not a guess.
        foreach (range(1, 12) as $_) {
            $this->assertStringContainsString('حداقل مبلغ', $this->applyCode($order, 'OFF20'));
        }

        foreach (range(1, CodeGuesses::MAX_MISSES) as $i) {
            $this->assertStringContainsString('نامعتبر', $this->applyCode($order, "WRONG{$i}"));
        }
        DiscountCode::where('code', 'OFF20')->update(['min_amount' => null]);
        $this->assertStringContainsString('از حد مجاز گذشت', $this->applyCode($order, 'OFF20'));
        $this->assertNull($order->fresh()->discount_code);

        $this->travel(CodeGuesses::WINDOW_SECONDS + 1)->seconds();
        $this->applyCode($order, 'OFF20');
        $this->assertSame('OFF20', $order->fresh()->discount_code);
    }

    public function test_gift_and_discount_guesses_are_counted_apart(): void
    {
        foreach (range(1, CodeGuesses::MAX_MISSES) as $i) {
            CodeGuesses::miss('gift', $this->shop, $this->buyer);
        }
        $this->code();
        $order = $this->order();

        $this->applyCode($order, 'OFF20');

        $this->assertSame('OFF20', $order->fresh()->discount_code);
    }

    public function test_the_bots_own_code_wins_over_the_owners_of_the_same_word(): void
    {
        $sub = Tenant::create([
            'slug' => 'sub'.uniqid(), 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->shop->id, 'bot_token' => '1:SUBD', 'bot_username' => 'subdbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [7001]],
        ]);
        $this->code(['value' => 50]);
        $mine = DiscountCode::create(['tenant_id' => $sub->id, 'code' => 'OFF20', 'type' => 'percent', 'value' => 20, 'is_active' => true]);
        $customer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 9001, 'first_name' => 'S']);

        $found = (new \ReflectionMethod(DiscountEntryScreen::class, 'find'))
            ->invoke(app(DiscountEntryScreen::class), $sub, 'off20', true);

        $this->assertSame($mine->id, $found->id);
        $this->assertNotNull($customer);
        $this->assertSame(1, DB::table('discount_codes')->where('tenant_id', $sub->id)->count());
    }
}
