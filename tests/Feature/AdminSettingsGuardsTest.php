<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\SettingsScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\UserGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The admin settings screens, and the four ways they used to say «✅ ذخیره شد» about nothing.
 *
 * Every one of these is the same shape of bug and every one of them costs the seller something
 * different: a number parsed out of a message that had no number in it, a ceiling that was only ever
 * printed in the prompt, and one callback carrying every switch in the bot behind a single scope.
 * They are grouped because they are grouped in the code — a settings screen is a wizard whose steps
 * all write to `branding`, and «did the write happen, and was it the write the admin asked for» is
 * the only question worth asking of any of them.
 */
class AdminSettingsGuardsTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private const AGENT = 222;

    private int $shops = 0;

    /** @param array<string,list<string>> $scopes keyed by telegram id */
    private function shop(array $scopes = []): Tenant
    {
        $n = ++$this->shops;
        $branding = ['name' => 'Shop', 'admin_ids' => [self::OWNER, self::AGENT]];
        if ($scopes !== []) {
            $branding['admin_scopes'] = $scopes;
        }

        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => $branding,
        ]);
        foreach ([self::OWNER, self::AGENT] as $id) {
            BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $id, 'first_name' => 'A']);
        }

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

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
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

    private function type(Tenant $tenant, string $text, int $from = self::OWNER): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    // ── one callback, every switch, one scope ───────────────────────────

    public function test_a_switch_is_guarded_by_the_scope_of_the_screen_it_is_drawn_on(): void
    {
        // `admin:toggle:{key}` is shared by every switch in the bot, and a single `settings` scope on
        // it was wrong in both directions at once.
        $method = new ReflectionMethod(SettingsScreen::class, 'scopeFor');
        $method->setAccessible(true);
        $screen = app(SettingsScreen::class);

        $this->assertSame('finance', $method->invoke($screen, 'payment_card'));
        $this->assertSame('finance', $method->invoke($screen, 'payment_gateway'));
        $this->assertSame('finance', $method->invoke($screen, 'refund_request'));
        $this->assertSame('catalog', $method->invoke($screen, 'custom_service'));
        $this->assertSame('marketing', $method->invoke($screen, 'trial'));
        $this->assertSame('tickets', $method->invoke($screen, 'support_tickets'));
        // Anything unlisted is what it always was.
        $this->assertSame('settings', $method->invoke($screen, 'join_notify'));
        $this->assertSame('settings', $method->invoke($screen, 'anything_new'));
    }

    public function test_a_settings_admin_can_no_longer_flip_the_payment_rails_finance_guards(): void
    {
        $tenant = $this->shop([(string) self::AGENT => ['settings']]);

        $this->tap($tenant, 'admin:toggle:payment_card', from: self::AGENT);

        // Nothing was WRITTEN, which is the unambiguous form: a refused toggle leaves the key
        // absent, while `switch('payment_card', true)` would answer `true` either way.
        $this->assertArrayNotHasKey(
            'payment_card',
            $tenant->fresh()->switches ?? [],
            'the rails belong to «💳 پرداخت‌ها», which is finance',
        );

        // And the owner, who holds every scope, still can.
        $this->tap($tenant, 'admin:toggle:payment_card', from: self::OWNER);
        $this->assertFalse(($tenant->fresh()->switches ?? [])['payment_card'] ?? null);
    }

    public function test_a_catalog_admin_can_flip_the_switch_on_their_own_screen(): void
    {
        // The other direction, and the one a seller actually reports: a limited admin refused on a
        // button drawn on a screen they are trusted with.
        //
        // Asserted on the STORED value rather than through `switch($key, $default)`: passing a
        // default of `true` to that reader answers `true` both when the switch is on and when it has
        // never been written, so it cannot tell a working toggle from a refused one. `custom_service`
        // is off by default (Switches::OFF_BY_DEFAULT), so the flip writes `true`.
        $tenant = $this->shop([(string) self::AGENT => ['catalog']]);
        $this->assertArrayNotHasKey('custom_service', $tenant->switches ?? []);

        $this->tap($tenant, 'admin:toggle:custom_service', from: self::AGENT);

        $this->assertTrue(
            ($tenant->fresh()->switches ?? [])['custom_service'] ?? null,
            'the switch «سرویس دلخواه» is drawn on the catalog admin\'s own pricing screen',
        );
    }

    public function test_a_stranger_still_flips_nothing(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'admin:toggle:join_notify', from: 4242);

        $this->assertArrayNotHasKey('join_notify', $tenant->fresh()->switches ?? []);
    }

    // ── «✅ ذخیره شد» about a message with no number in it ───────────────

    public function test_a_referral_percent_above_a_hundred_is_refused_instead_of_stored(): void
    {
        // OrderService pays `base × percent / 100` with no clamp of its own, so 1500 typed for 15
        // credits a referrer fifteen times the order value on every first purchase.
        $tenant = $this->shop();

        $this->tap($tenant, 'setval:referral_percent');
        $body = $this->type($tenant, '1500');

        $this->assertNull($tenant->fresh()->branding['referral_percent'] ?? null);
        $this->assertStringContainsString('۱۰۰', $body, 'and the ceiling is stated');

        $this->type($tenant, '15');
        $this->assertSame(15, (int) $tenant->fresh()->branding['referral_percent']);
    }

    // ── one group has to be the default ─────────────────────────────────

    public function test_deleting_the_default_group_hands_the_star_to_where_its_members_went(): void
    {
        // New customers land where the old default's members were sent, not on whichever group the
        // database happens to list first.
        $tenant = $this->shop();
        $first = UserGroup::create([
            'tenant_id' => $tenant->id, 'name' => 'عادی', 'min_spend' => 0,
            'discount_percent' => 0, 'is_default' => true, 'sort_order' => 0,
        ]);
        $second = UserGroup::create([
            'tenant_id' => $tenant->id, 'name' => 'نقره‌ای', 'min_spend' => 100,
            'discount_percent' => 5, 'is_default' => false, 'sort_order' => 1,
        ]);

        $this->tap($tenant, "ugdel:{$first->id}:{$second->id}");

        $this->assertNull(UserGroup::find($first->id));
        $this->assertTrue((bool) $second->fresh()->is_default, 'the destination takes over');
    }

    public function test_deleting_a_non_default_group_leaves_the_default_alone(): void
    {
        $tenant = $this->shop();
        $default = UserGroup::create([
            'tenant_id' => $tenant->id, 'name' => 'عادی', 'min_spend' => 0,
            'discount_percent' => 0, 'is_default' => true, 'sort_order' => 0,
        ]);
        $other = UserGroup::create([
            'tenant_id' => $tenant->id, 'name' => 'نقره‌ای', 'min_spend' => 100,
            'discount_percent' => 5, 'is_default' => false, 'sort_order' => 1,
        ]);

        $this->tap($tenant, "ugdel:{$other->id}:0");

        $this->assertTrue((bool) $default->fresh()->is_default);
        $this->assertSame(1, UserGroup::where('tenant_id', $tenant->id)->where('is_default', true)->count());
    }
}
