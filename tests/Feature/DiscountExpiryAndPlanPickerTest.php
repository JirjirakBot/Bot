<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\Jalali;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Two things a seller could not do on a discount code, and one they could not see.
 *
 * «why coupon has not expire date? fix this» — `expires_at` has been on the table since the codes
 * were born and DiscountEntryScreen has always refused a code past it, but no admin screen could set
 * it and none showed it. Every code the shop ever published was therefore permanent.
 *
 * «in select plan for coupon i cant know which plan is for which server? category?» — the product
 * picker printed `$p->name` alone, so a shop selling the same plan on three servers offered three
 * rows reading «تک کاربره» and the seller picked one at random.
 */
class DiscountExpiryAndPlanPickerTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 4242;

    // ── «⏳ تاریخ انقضا» ─────────────────────────────────────────────────────────────────────

    public function test_the_code_card_shows_its_expiry_and_offers_the_control(): void
    {
        [$tenant, $code] = $this->world();

        $body = $this->tap($tenant, 'disc:'.$code->id);

        $this->assertStringContainsString('⏳ انقضا: ندارد', $body);
        $this->assertStringContainsString('dexp:'.$code->id, $body);
    }

    public function test_a_preset_sets_the_expiry_and_the_card_counts_down_to_it(): void
    {
        [$tenant, $code] = $this->world();

        $this->tap($tenant, "dexpset:{$code->id}:7");

        $expires = $code->fresh()->expires_at;
        $this->assertNotNull($expires);
        $this->assertSame(7, (int) now()->startOfDay()->diffInDays($expires->copy()->startOfDay()));
        $this->assertStringContainsString('روز مانده', $this->tap($tenant, 'disc:'.$code->id));
    }

    public function test_no_expiry_at_all_is_a_choice_the_picker_can_return_to(): void
    {
        [$tenant, $code] = $this->world();
        $code->update(['expires_at' => now()->addDays(3)]);

        $this->tap($tenant, "dexpset:{$code->id}:0");

        $this->assertNull($code->fresh()->expires_at);
    }

    /**
     * A hand-made callback must not schedule a code out to an arbitrary date — or into the past,
     * which would switch it off behind the seller's back while the screen said «ذخیره شد».
     */
    public function test_a_value_the_picker_never_offered_is_refused(): void
    {
        [$tenant, $code] = $this->world();
        $code->update(['expires_at' => now()->addDays(3)]);
        $was = $code->fresh()->expires_at;

        $this->tap($tenant, "dexpset:{$code->id}:9999");
        $this->tap($tenant, "dexpset:{$code->id}:-5");

        $this->assertEquals($was, $code->fresh()->expires_at);
    }

    public function test_a_typed_jalali_date_is_read_as_the_end_of_that_day(): void
    {
        [$tenant, $code] = $this->world();
        $this->tap($tenant, "dexpask:{$code->id}");

        $target = now()->addDays(10);
        $jalali = Jalali::parts($target);
        $this->say($tenant, "{$jalali['year']}/{$jalali['month']}/{$jalali['day']}");

        $expires = $code->fresh()->expires_at;
        $this->assertNotNull($expires);
        $this->assertSame($target->format('Y-m-d'), $expires->format('Y-m-d'));
        $this->assertSame('23:59', $expires->format('H:i'), 'a bare date means the end of that day');
    }

    public function test_a_date_already_behind_us_is_refused_rather_than_saved(): void
    {
        [$tenant, $code] = $this->world();
        $this->tap($tenant, "dexpask:{$code->id}");

        $body = $this->say($tenant, now()->subDays(3)->format('Y-m-d'));

        $this->assertNull($code->fresh()->expires_at);
        $this->assertStringContainsString('گذشته است', $body);
    }

    public function test_an_expired_code_is_not_reported_as_active(): void
    {
        [$tenant, $code] = $this->world();
        $code->update(['expires_at' => now()->subDay(), 'is_active' => true]);

        $card = $this->tap($tenant, 'disc:'.$code->id);
        $list = $this->tap($tenant, 'admin:discounts');

        $this->assertStringContainsString('منقضی شده', $card);
        $this->assertStringNotContainsString('🟢 فعال', $card);
        $this->assertStringContainsString('⚪️ '.$code->code, $list);
    }

    // ── the product picker ───────────────────────────────────────────────────────────────────

    public function test_the_product_rows_name_the_server_and_the_category_that_tell_them_apart(): void
    {
        [$tenant, $code] = $this->world();
        $this->plan($tenant, 'تک کاربره', 'DE-1', 'یک‌ماهه', gb: 30, days: 30, price: 150000);
        $this->plan($tenant, 'تک کاربره', 'NL-2', 'یک‌ماهه', gb: 30, days: 30, price: 180000);

        $body = $this->tap($tenant, 'dplan:'.$code->id);

        $this->assertStringContainsString('📂 یک‌ماهه', $body, 'the category is a heading over its group');
        $this->assertStringContainsString('DE-1', $body);
        $this->assertStringContainsString('NL-2', $body);
        $this->assertStringContainsString('150,000', $body);
        $this->assertStringContainsString('180,000', $body);
    }

    public function test_the_current_choice_is_ticked_and_can_be_cleared(): void
    {
        [$tenant, $code] = $this->world();
        $plan = $this->plan($tenant, '۵۰ گیگ', 'DE-1', 'یک‌ماهه');
        $code->update(['plan_id' => $plan->id]);

        $this->assertStringContainsString('✅', $this->tap($tenant, 'dplan:'.$code->id));

        $this->tap($tenant, "dsetplan:{$code->id}:0");
        $this->assertNull($code->fresh()->plan_id);
    }

    /**
     * `take(30)` hid the 31st plan with nothing on screen to say so — a product the code simply
     * could not be bound to.
     */
    public function test_a_catalogue_bigger_than_one_screen_pages_instead_of_being_cut_off(): void
    {
        [$tenant, $code] = $this->world();
        for ($i = 1; $i <= 12; $i++) {
            $this->plan($tenant, "پلن {$i}", 'DE-1', 'یک‌ماهه', gb: $i, days: 30, price: 1000 * $i);
        }

        $first = $this->tap($tenant, 'dplan:'.$code->id);
        $this->assertStringContainsString("dplanpg:{$code->id}:1", $first);

        $second = $this->tap($tenant, "dplanpg:{$code->id}:1");
        $this->assertStringContainsString('12GB', $second);
        $this->assertStringNotContainsString('12GB', $first);
    }

    // ── world ────────────────────────────────────────────────────────────────────────────────

    /** @return array{0: Tenant, 1: DiscountCode} */
    private function world(): array
    {
        $tenant = Tenant::create([
            'slug' => 'disc-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        $code = DiscountCode::create([
            'tenant_id' => $tenant->id, 'code' => 'DEV30', 'type' => 'percent', 'value' => 30,
            'is_active' => true, 'used_count' => 0,
        ]);

        return [$tenant, $code];
    }

    private function plan(Tenant $tenant, string $name, string $panelName, string $categoryName, int $gb = 30, int $days = 30, int $price = 150000): Plan
    {
        $panel = Panel::firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => $panelName],
            ['type' => '3x-ui', 'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all'],
        );
        $location = Location::firstOrCreate(
            ['tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'external_ref' => '1'],
            ['name' => $panelName, 'sale_enabled' => true],
        );
        $category = Category::firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => $categoryName],
            ['is_visible' => true],
        );
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => $days, 'data_limit_gb' => $gb, 'protocols' => ['vless'],
            'price_retail' => $price, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        return $plan;
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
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

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function say(Tenant $tenant, string $text): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => random_int(2, 9999), 'date' => 1000, 'text' => $text,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }
}
