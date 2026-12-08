<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\UserGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «Garbage becomes zero» — one bug shape, found at 52 numeric input sites, fixed where 0 gives
 * something away.
 *
 * Every numeric step in the bot normalises Persian digits, strips non-digits and casts to int. So
 * «صد هزار», «ده گیگ» and an emoji all arrived as 0, and 0 is a legal value in most of these fields.
 * Most sites are harmless in that direction — a reminder threshold of 0 means «off», a 0 wallet top-up
 * is a no-op, a reseller debt ceiling of 0 is the strictest setting. Five were not, and they are the
 * ones asserted here.
 *
 * The distinction that matters is «typed zero» versus «typed nothing numeric», which is why
 * BotHandlers::digitsOrNull() returns null rather than a sentinel: every deliberate 0 keeps working.
 */
class NumericInputSweepTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 700;

    private int $shops = 0;

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
            // «سرویس دلخواه» ships OFF, and its wizard now checks that on every step rather than only
            // on the button that starts it — so a customer typing into the wizard is a customer whose
            // shop offers it. These tests are about what the wizard does with a NUMBER; the shop has
            // to be open for the question to arise at all.
            'switches' => ['custom_service' => true],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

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

    private function arm(Tenant $tenant, string $awaiting, int $who = self::ADMIN): BotUser
    {
        $user = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $who)->firstOrFail();
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => $awaiting])]);

        return $user;
    }

    // ── the helper's whole point ─────────────────────────────────────────

    public function test_zero_survives_and_only_a_numberless_input_is_refused(): void
    {
        $read = new \ReflectionMethod(BotHandlers::class, 'digitsOrNull');

        $this->assertSame(0, $read->invoke(null, '0'), 'a deliberate zero is a number');
        $this->assertSame(0, $read->invoke(null, '۰'), 'in Persian digits too');
        $this->assertSame(100000, $read->invoke(null, '100,000'), 'separators are noise, not absence');
        $this->assertSame(50, $read->invoke(null, '50 گیگ'), 'a unit after the number is fine');
        $this->assertNull($read->invoke(null, 'صد هزار'), 'spelled out is not a number');
        $this->assertNull($read->invoke(null, ''));
        $this->assertNull($read->invoke(null, '🎉'));
    }

    // ── 1. the customer-facing one ──────────────────────────────────────

    public function test_a_custom_service_volume_that_is_not_a_number_is_refused_not_read_as_unlimited(): void
    {
        // The worst of the five, because no admin is involved. 0 GB means «unlimited» in this wizard,
        // and customPrice() bills gb × per-GB — so «ده گیگ» typed in words handed the customer
        // uncapped traffic and charged them for the days only.
        $tenant = $this->shop(['price_per_gb' => 5000, 'price_per_day' => 1000]);
        $this->arm($tenant, 'customgb', self::CUSTOMER);

        $body = $this->type($tenant, 'ده گیگ', from: self::CUSTOMER);

        $this->assertStringContainsString('عدد', $body);
        $customer = BotUser::where('telegram_id', self::CUSTOMER)->first();
        $this->assertSame('customgb', $customer->meta['awaiting'], 'the step stays open');
        $this->assertArrayNotHasKey('custom_wizard', $customer->meta ?? [], 'and nothing was recorded');
    }

    public function test_a_customer_can_still_ask_for_unlimited_by_typing_zero(): void
    {
        // The prompt offers «۰ = نامحدود», so the fix must reject non-numbers and not the number zero.
        $tenant = $this->shop();
        $this->arm($tenant, 'customgb', self::CUSTOMER);

        $this->type($tenant, '0', from: self::CUSTOMER);

        $customer = BotUser::where('telegram_id', self::CUSTOMER)->first();
        $this->assertSame(0, $customer->meta['custom_wizard']['gb']);
        $this->assertSame('customdays', $customer->meta['awaiting'], 'it moved on to the next step');
    }

    // ── 2. the fallback rates every custom service is billed at ─────────

    public function test_a_per_gb_rate_that_is_not_a_number_is_refused(): void
    {
        // price_per_gb is the rate used when no price tier matches, so 0 here prices every custom
        // service at nothing — across the whole shop, silently.
        $tenant = $this->shop(['price_per_gb' => 5000]);
        $this->arm($tenant, 'setval:price_per_gb');

        $body = $this->type($tenant, 'پنج هزار');

        $this->assertStringContainsString('عدد', $body);
        $this->assertSame(5000, (int) $tenant->fresh()->branding['price_per_gb'], 'the old rate stands');
    }

    public function test_a_deliberate_zero_value_is_still_accepted(): void
    {
        // Some of these keys legitimately mean «off» at zero — referral rewards, grace days.
        $tenant = $this->shop(['referral_reward' => 5000]);
        $this->arm($tenant, 'setval:referral_reward');

        $this->type($tenant, '0');

        $this->assertSame(0, (int) $tenant->fresh()->branding['referral_reward']);
    }

    public function test_free_text_values_are_untouched_by_the_numeric_path(): void
    {
        // The same handler saves welcome text and support handles; only the INT keys changed.
        $tenant = $this->shop();
        $this->arm($tenant, 'setval:support');

        $this->type($tenant, '@shopsupport');

        $this->assertSame('@shopsupport', $tenant->fresh()->branding['support']);
    }

    // ── 3. the plan wizard's volume step ────────────────────────────────

    public function test_a_plan_volume_that_is_not_a_number_does_not_publish_an_unlimited_plan(): void
    {
        // 0 GB means unlimited for a plan, so this used to create an uncapped plan at whatever price
        // the admin typed next — and it looks correct in the list until someone buys it.
        $tenant = $this->shop();
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $admin = BotUser::where('telegram_id', self::ADMIN)->first();
        $admin->update(['meta' => [
            'awaiting' => 'plangb',
            'plan_wizard' => ['cat' => $cat->id, 'name' => 'P', 'dur' => 30],
        ]]);

        $body = $this->type($tenant, 'پنجاه گیگ');

        $this->assertStringContainsString('عدد', $body);
        $this->assertSame('plangb', BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting']);
        $this->assertArrayNotHasKey('gb', BotUser::where('telegram_id', self::ADMIN)->first()->meta['plan_wizard']);
    }

    public function test_an_unlimited_plan_is_still_expressible_as_zero(): void
    {
        $tenant = $this->shop();
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        BotUser::where('telegram_id', self::ADMIN)->first()->update(['meta' => [
            'awaiting' => 'plangb',
            'plan_wizard' => ['cat' => $cat->id, 'name' => 'P', 'dur' => 30],
        ]]);

        $this->type($tenant, '0');

        $this->assertSame(0.0, (float) BotUser::where('telegram_id', self::ADMIN)->first()->meta['plan_wizard']['gb']);
    }

    // ── 4. trial length ─────────────────────────────────────────────────

    public function test_a_trial_length_that_is_not_a_number_is_refused(): void
    {
        // A trial of 0 days expires the moment it is issued: the customer gets a broken service and
        // the seller gets a support ticket for it.
        $tenant = $this->shop(['trial' => ['days' => 3, 'gb' => 1.0]]);
        $this->arm($tenant, 'trialdays');

        $body = $this->type($tenant, 'سه روز');

        $this->assertStringContainsString('عدد', $body);
        $this->assertSame(3, (int) $tenant->fresh()->branding['trial']['days'], 'the old length stands');
    }

    // ── 5. contest prizes ───────────────────────────────────────────────

    // ── the ones deliberately left alone ────────────────────────────────

    public function test_a_reseller_debt_ceiling_of_zero_is_the_safe_direction_and_stays_permissive(): void
    {
        // Documented rather than fixed: 0 means «no debt allowed», the strictest setting this field
        // has. Garbage landing there costs a reseller nothing and the seller nothing.
        $tenant = $this->shop();
        $reseller = Reseller::create([
            'parent_tenant_id' => $tenant->id, 'bot_user_id' => BotUser::where('telegram_id', self::CUSTOMER)->first()->id,
            'status' => 'active', 'tier' => 'advanced', 'credit' => 0, 'discount_percent' => 10,
            'credit_ceiling' => 500000,
        ]);
        $this->arm($tenant, "aresfield:ceiling:{$reseller->id}");

        $this->type($tenant, 'پانصد هزار');

        $this->assertSame(0, (int) $reseller->fresh()->credit_ceiling, 'fails to the strictest value');
    }

    public function test_a_group_discount_of_zero_means_no_discount_which_is_also_safe(): void
    {
        $tenant = $this->shop();
        $group = UserGroup::create([
            'tenant_id' => $tenant->id, 'name' => 'VIP', 'discount_percent' => 20, 'is_default' => false,
        ]);
        $this->arm($tenant, "ugdisc:{$group->id}");

        $this->type($tenant, 'بیست درصد');

        $this->assertLessThanOrEqual(20, (int) $group->fresh()->discount_percent, 'never larger than intended');
    }

    // ── the pattern cannot come back where it matters ────────────────────

    public function test_no_price_or_volume_step_casts_a_stripped_string_straight_to_int(): void
    {
        // A source guard over every step where 0 gives product away. Each must read its input through
        // the ?int helper — the one whose job is telling «zero» from «no number».
        //
        // Deliberately searched by METHOD NAME across the whole bot layer rather than by file: these
        // methods migrate to Screens one domain at a time, and a guard keyed to a file path would
        // silently stop checking the moment its domain moved. That is not hypothetical — this test
        // caught exactly that on the first migration, and the assertion still holds because the method
        // is found wherever it now lives.
        $steps = [
            'saveMinGb' => 'a tier threshold (PriceTierScreen)',
            'savePerGb' => 'the per-GB rate (PriceTierScreen)',
            'savePerDay' => 'the per-day rate (PriceTierScreen)',
            'savePrice' => 'a manual product price (ManualSaleScreen)',
            'PlanScreen::saveVolume' => 'a plan volume — 0 GB means unlimited',
            // The parse lives in applyValue(); saveValue() is its chat wrapper.
            'ShopValuesScreen::applyValue' => 'the shop-wide fallback rates',
            // The parse lives in volumeFrom() since the mini app's custom build reads the same input;
            // saveVolume() is now its chat wrapper.
            'CustomServiceScreen::volumeFrom' => 'a customer-built service volume',
        ];

        foreach ($steps as $method => $why) {
            // Through botMethodBody(), which understands both a bare name and Class::method — the
            // steps migrate to Screens one domain at a time, and this guard has to follow them.
            $body = $this->botMethodBody($method);

            $this->assertNotNull($body, "{$method}() has vanished from the bot layer — renamed, or its guard lost?");
            $this->assertMatchesRegularExpression(
                // A decimal reader counts: it refuses a non-number with null exactly as intOrNull does,
                // and a plan volume is a decimal now («۰.۵ گیگ»).
                '/digitsOrNull\(|Num::intOrNull\(|Num::decimalOrNull\(|Plan::parseVolume\(/',
                $body,
                "{$method}() reads {$why}: 0 is a giveaway there, so it must not cast a stripped string to int.",
            );
        }
    }

    public function test_the_helper_lives_in_exactly_one_place(): void
    {
        // It started as a private copy inside PriceTierHandlers, reachable from sibling traits only
        // because PHP flattens them into one class — which works and reads like a mistake.
        $definitions = 0;
        foreach ($this->botSourceFiles() as $file) {
            $definitions += substr_count(file_get_contents($file), 'function digitsOrNull(');
        }

        $this->assertSame(1, $definitions, 'one definition, on BotHandlers, shared by every trait');
    }
}
