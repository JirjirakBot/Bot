<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\PriceTier;
use App\Models\Tenant;
use App\Models\UserGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The stepped-pricing admin — 179 statements that were at 0% coverage.
 *
 * These five wizard steps decide what a custom-built service COSTS. The pricing maths downstream is
 * tested (PricingService::customPrice picks the most specific tier, covered in CommerceTest); the
 * screens that CREATE those tiers had no coverage at all, so nothing checked that the number an admin
 * types is the number that ends up charging customers.
 *
 * Written before migrating this domain to a screen class, deliberately. Rewriting untested pricing
 * code is the one thing worth refusing to do quickly.
 */
class PriceTierAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, [
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, [
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'text' => $text,
            ],
        ]);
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

    /** Walk the whole 5-step wizard. Returns the created tier. */
    private function buildTier(Tenant $tenant, string $group, string $panelType, string $minGb, string $perGb, string $perDay): ?PriceTier
    {
        $this->tap($tenant, 'tieradd');
        $this->tap($tenant, "tiergrp:{$group}");
        $this->tap($tenant, "tierpt:{$panelType}");
        $this->type($tenant, $minGb);
        $this->type($tenant, $perGb);
        $this->type($tenant, $perDay);

        return PriceTier::where('tenant_id', $tenant->id)->latest('id')->first();
    }

    // ── the happy path ──────────────────────────────────────────────────

    public function test_the_wizard_stores_exactly_the_numbers_the_admin_typed(): void
    {
        $tenant = $this->shop();

        $tier = $this->buildTier($tenant, '0', 'any', '50', '1200', '3000');

        $this->assertNotNull($tier, 'the five steps must produce a tier');
        $this->assertSame(50, (int) $tier->min_gb);
        $this->assertSame(1200, (int) $tier->price_per_gb);
        $this->assertSame(3000, (int) $tier->price_per_day);
    }

    public function test_all_groups_and_all_panels_are_stored_as_null_not_as_zero(): void
    {
        // The pricing lookup treats NULL as «applies to everything» and matches a concrete id
        // otherwise. A 0 stored here would match no group and the tier would never apply.
        $tier = $this->buildTier($this->shop(), '0', 'any', '10', '1000', '2000');

        $this->assertNull($tier->group_id);
        $this->assertNull($tier->panel_type);
    }

    public function test_a_tier_can_be_narrowed_to_one_group_and_one_panel_type(): void
    {
        $tenant = $this->shop();
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP']);

        $tier = $this->buildTier($tenant, (string) $group->id, 'marzban', '100', '900', '2500');

        $this->assertSame($group->id, (int) $tier->group_id);
        $this->assertSame('marzban', $tier->panel_type);
    }

    public function test_persian_digits_are_accepted_for_every_amount(): void
    {
        // Real Persian keyboards send these, and a price is the last place to silently mis-read one.
        $tier = $this->buildTier($this->shop(), '0', 'any', '۲۵', '۱٬۵۰۰', '۴۰۰۰');

        $this->assertSame(25, (int) $tier->min_gb);
        $this->assertSame(1500, (int) $tier->price_per_gb, 'a thousands separator must not split the number');
        $this->assertSame(4000, (int) $tier->price_per_day);
    }

    public function test_the_wizard_payload_is_cleared_once_the_tier_is_saved(): void
    {
        // A payload left behind would send a later cancel to the tier screen from an unrelated flow.
        $tenant = $this->shop();
        $this->buildTier($tenant, '0', 'any', '10', '1000', '2000');

        $admin = BotUser::where('telegram_id', self::ADMIN)->first();
        $this->assertArrayNotHasKey('tier_wizard', $admin->meta ?? []);
    }

    // ── the list ────────────────────────────────────────────────────────

    public function test_the_list_shows_each_tier_with_its_scope_and_prices(): void
    {
        $tenant = $this->shop();
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP']);
        PriceTier::create([
            'tenant_id' => $tenant->id, 'group_id' => $group->id, 'panel_type' => 'marzban',
            'min_gb' => 100, 'price_per_gb' => 900, 'price_per_day' => 2500,
        ]);

        $body = $this->tap($tenant, 'admin:tiers');

        $this->assertStringContainsString('100', $body);
        $this->assertStringContainsString('VIP', $body);
        $this->assertStringContainsString('marzban', $body);
        $this->assertStringContainsString('tieradd', $body);
    }

    public function test_an_unscoped_tier_reads_as_applying_to_everything(): void
    {
        $tenant = $this->shop();
        PriceTier::create([
            'tenant_id' => $tenant->id, 'group_id' => null, 'panel_type' => null,
            'min_gb' => 0, 'price_per_gb' => 1000, 'price_per_day' => 2000,
        ]);

        $body = $this->tap($tenant, 'admin:tiers');

        $this->assertStringContainsString('همه گروه‌ها', $body);
        $this->assertStringContainsString('همه پنل‌ها', $body);
    }

    // ── deleting ────────────────────────────────────────────────────────

    public function test_a_tier_can_be_deleted(): void
    {
        $tenant = $this->shop();
        $tier = PriceTier::create([
            'tenant_id' => $tenant->id, 'min_gb' => 10, 'price_per_gb' => 100, 'price_per_day' => 200,
        ]);

        $this->tap($tenant, "tierdel:{$tier->id}");

        $this->assertNull(PriceTier::find($tier->id));
    }

    public function test_one_shop_cannot_delete_another_shops_pricing(): void
    {
        // The delete is keyed by id from a callback payload, which is attacker-controlled — so the
        // tenant clause is the only thing stopping one seller wiping another's price table.
        $mine = $this->shop();
        $theirs = $this->shop();
        $theirTier = PriceTier::create([
            'tenant_id' => $theirs->id, 'min_gb' => 10, 'price_per_gb' => 100, 'price_per_day' => 200,
        ]);

        $this->tap($mine, "tierdel:{$theirTier->id}");

        $this->assertNotNull(PriceTier::find($theirTier->id), 'a neighbour\'s tier must survive');
    }

    // ── authority ───────────────────────────────────────────────────────

    public function test_a_stranger_cannot_create_or_see_pricing(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'tieradd', from: 4242);
        $this->tap($tenant, 'tiergrp:0', from: 4242);

        $this->assertSame(0, PriceTier::where('tenant_id', $tenant->id)->count());
        $this->assertStringNotContainsString('قیمت‌گذاری پلکانی', $this->tap($tenant, 'admin:tiers', from: 4242));
    }

    public function test_an_admin_without_the_catalog_scope_is_refused(): void
    {
        $tenant = $this->shop(['admin_scopes' => [(string) self::ADMIN => ['tickets']]]);

        $this->assertStringNotContainsString('قیمت‌گذاری پلکانی', $this->tap($tenant, 'admin:tiers'));
    }

    // ── the session guard ───────────────────────────────────────────────

    public function test_a_final_step_with_no_wizard_behind_it_saves_nothing(): void
    {
        // The admin's payload can be gone by the time the last answer arrives — a cancel elsewhere,
        // an expired step, a restart. Creating a tier from half a wizard would price services from
        // numbers nobody entered.
        $tenant = $this->shop();
        $admin = BotUser::where('telegram_id', self::ADMIN)->first();
        $admin->update(['meta' => ['awaiting' => 'tierperday']]);

        $body = $this->type($tenant, '3000');

        $this->assertSame(0, PriceTier::where('tenant_id', $tenant->id)->count());
        $this->assertStringContainsString('منقضی', $body, 'and the admin is told to start again');
    }

    // ── what a typo produces ────────────────────────────────────────────

    public function test_a_price_with_no_digits_is_refused_instead_of_being_saved_as_free(): void
    {
        // This started as a test documenting a real gap: every amount went through
        // preg_replace('/\D+/', '') with no validation, so «abc» became 0 and was SAVED as a tier —
        // with the same confirmation a genuine price gets. A 0 per-GB tier prices custom services off
        // the day rate alone.
        //
        // The refusal is about DIGITS, not value, because a deliberate 0 is legitimate (see below).
        // «abc» and «0» were indistinguishable to this wizard; only the first is refused now.
        $tenant = $this->shop();

        $this->tap($tenant, 'tieradd');
        $this->tap($tenant, 'tiergrp:0');
        $this->tap($tenant, 'tierpt:any');
        $this->type($tenant, '10');
        $body = $this->type($tenant, 'abc');

        $this->assertStringContainsString('عدد', $body, 'the admin is asked again');
        $this->assertSame('tierpergb', BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'],
            'and the step stays armed, so the next thing they type is still the price');

        // Recovering in place completes the tier with the corrected number.
        $this->type($tenant, '1200');
        $this->type($tenant, '2000');

        $tier = PriceTier::where('tenant_id', $tenant->id)->latest('id')->first();
        $this->assertSame(1200, (int) $tier->price_per_gb);
    }

    public function test_a_meaningless_final_amount_creates_no_tier_at_all(): void
    {
        // The last step is the one that WRITES, so its rejection has to happen before the create.
        $tenant = $this->shop();

        $this->tap($tenant, 'tieradd');
        $this->tap($tenant, 'tiergrp:0');
        $this->tap($tenant, 'tierpt:any');
        $this->type($tenant, '10');
        $this->type($tenant, '1000');
        $this->type($tenant, 'oops');

        $this->assertSame(0, PriceTier::where('tenant_id', $tenant->id)->count());
        $this->assertSame('tierperday', BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting']);
    }

    public function test_a_deliberate_zero_is_a_legitimate_price(): void
    {
        // The counterpart to the above, and why rejection has to be about DIGITS rather than value:
        // charging only per day is a real pricing model.
        $tier = $this->buildTier($this->shop(), '0', 'any', '0', '0', '5000');

        $this->assertSame(0, (int) $tier->price_per_gb);
        $this->assertSame(5000, (int) $tier->price_per_day);
    }
}
