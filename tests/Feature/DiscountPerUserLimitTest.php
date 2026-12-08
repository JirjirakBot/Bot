<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\DiscountScreen;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «هر کاربر چند بار» — the question the discount wizard never asked.
 *
 * `per_user_limit` has existed since the codes did, and the create wizard never wrote it. NULL means
 * unlimited, so a code the seller capped at fifty uses so it could be posted to a channel was a code
 * the first person to see it could redeem fifty times — and nothing in the four steps said so. The
 * only way to the setting was to create the code, open it, and find «👤 هر کاربر» among nine other
 * buttons.
 *
 * It is now the last step, as a picker: the seller says «۱ بار» and the code behaves like the gift
 * cards beside it, or says «نامحدود» and has chosen that out loud.
 */
class DiscountPerUserLimitTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const BUYER = 5150;

    private int $shops = 0;

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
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

    /** «🎲 کد تصادفی»: a code nobody had to invent, unique in the shop, and the wizard moves on. */
    public function test_a_random_code_is_offered_and_taken_like_a_typed_one(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('discrandom', $this->tap($tenant, 'discnew'));
        $out = $this->tap($tenant, 'discrandom');

        $this->assertStringContainsString('(۲ از ۵)', $out);
        $code = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first()->meta['disc_wizard']['code'] ?? '';
        $this->assertMatchesRegularExpression('/^OFF[A-HJ-NP-Z2-9]{5}$/', $code, 'no 0/O or 1/I to misread');

        // A second press after the step moved on does nothing.
        $this->assertStringContainsString('این مرحله تمام شده', $this->tap($tenant, 'discrandom'));
    }

    /** «🎲» belongs to the step: a mistyped code and «◀️ مرحله قبل» both keep it. */
    public function test_the_random_code_button_survives_a_retry_and_going_back(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'discnew');

        $this->assertStringContainsString('discrandom', $this->type($tenant, '!'), 'a rejected code re-asks with it');

        $this->type($tenant, 'GOODCODE');
        $this->assertStringContainsString('discrandom', $this->tap($tenant, 'wizback'), 'back to step one shows it again');
    }

    /** Never a code the shop already has. */
    public function test_a_random_code_never_repeats_one_in_use(): void
    {
        $tenant = $this->shop();
        $seen = [];
        foreach (range(1, 30) as $_) {
            $code = DiscountScreen::freshCode($tenant);
            $this->assertNotContains($code, $seen);
            DiscountCode::create(['tenant_id' => $tenant->id, 'code' => $code, 'type' => 'percent', 'value' => 10]);
            $seen[] = $code;
        }
    }

    /** Walk the wizard: code → type → value → total cap → per-user cap. */
    private function make(Tenant $tenant, string $code, string $maxUses, ?int $perUser = 1): string
    {
        $this->tap($tenant, 'discnew');
        $this->type($tenant, $code);
        $this->tap($tenant, 'disctype:percent');
        $this->type($tenant, '20');
        $body = $this->type($tenant, $maxUses);

        return $perUser === null ? $body : $this->tap($tenant, "discpu:{$perUser}");
    }

    // ── the step ────────────────────────────────────────────────────────

    public function test_the_wizard_asks_how_many_times_one_person_may_use_the_code(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'discnew');
        $this->type($tenant, 'OFF20');
        $this->tap($tenant, 'disctype:percent');
        $this->type($tenant, '20');
        $body = $this->type($tenant, '50');

        $this->assertSame(0, DiscountCode::count(), 'the code is not published before the last answer');
        $this->assertStringContainsString('discpu:1', $body);
        $this->assertStringContainsString('discpu:0', $body, 'and «unlimited» is a deliberate choice, not the default');
    }

    public function test_one_tap_stores_a_one_per_person_code(): void
    {
        $tenant = $this->shop();

        $this->make($tenant, 'OFF20', '50', perUser: 1);

        $code = DiscountCode::first();
        $this->assertNotNull($code);
        $this->assertSame(50, (int) $code->max_uses);
        $this->assertSame(1, (int) $code->per_user_limit);
    }

    public function test_unlimited_per_person_is_stored_as_null_not_zero(): void
    {
        // NULL is what «no limit» is in this column everywhere else; a literal 0 would read as a
        // per-user cap of nothing and refuse the code to everybody.
        $tenant = $this->shop();

        $this->make($tenant, 'FREEFORALL', '50', perUser: 0);

        $this->assertNull(DiscountCode::first()->per_user_limit);
    }

    public function test_a_single_use_code_skips_the_question_and_is_one_per_person_anyway(): void
    {
        // One use in the whole shop IS one use by one person, so there is nothing to ask — and the
        // seller must not be left on a picker whose answers are all the same.
        $tenant = $this->shop();

        $body = $this->make($tenant, 'SOLO', '1', perUser: null);

        $code = DiscountCode::first();
        $this->assertNotNull($code, 'a one-use code is published on the fourth answer');
        $this->assertSame(1, (int) $code->max_uses);
        $this->assertSame(1, (int) $code->per_user_limit);
        $this->assertStringNotContainsString('discpu:', $body);
    }

    public function test_the_stored_limit_is_what_actually_refuses_the_second_order(): void
    {
        // The point of the step: the picker's answer has to reach the buyer. One person, a code
        // capped at fifty uses, two invoices.
        $tenant = $this->shop();
        $this->make($tenant, 'OFF20', '50', perUser: 1);

        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'p',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'B']);

        $orders = [];
        foreach ([0, 1] as $i) {
            $orders[$i] = Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
                'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
            ]);
        }

        $buyer->update(['meta' => ['awaiting' => "discount:{$orders[0]->id}"]]);
        $first = $this->type($tenant, 'OFF20', self::BUYER);
        $this->assertStringContainsString('اعمال شد', $first);
        $this->assertSame(80000, (int) $orders[0]->fresh()->amount);

        $buyer->update(['meta' => ['awaiting' => "discount:{$orders[1]->id}"]]);
        $second = $this->type($tenant, 'OFF20', self::BUYER);

        $this->assertStringContainsString('سقف', $second, 'the same person is refused on a second invoice');
        $this->assertSame(100000, (int) $orders[1]->fresh()->amount, 'and the price is untouched');
        $this->assertSame(1, (int) DiscountCode::first()->used_count);
    }

    public function test_a_torn_wizard_publishes_nothing_when_the_last_tap_arrives_late(): void
    {
        // `discpu:1` is a callback on a message that stays on the admin's phone. Tapped after a
        // cancel — or in a session that has since been cleared — it must not create a code out of an
        // empty bag.
        $tenant = $this->shop();
        BotUser::where('telegram_id', self::ADMIN)->first()->update(['meta' => []]);

        $body = $this->tap($tenant, 'discpu:1');

        $this->assertSame(0, DiscountCode::count());
        $this->assertStringContainsString('کامل نیست', $body);
    }

    public function test_another_shops_admin_cannot_drive_the_last_step(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'discnew');
        $this->type($tenant, 'OFF20');
        $this->tap($tenant, 'disctype:percent');
        $this->type($tenant, '20');
        $this->type($tenant, '50');

        $this->tap($tenant, 'discpu:0', from: 4242);

        $this->assertSame(0, DiscountCode::count(), 'a stranger cannot finish someone else\'s wizard');
    }
}
