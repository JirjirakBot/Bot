<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Filament\Pages\ShopSettings;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Switches;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use SergiX44\Nutgram\Nutgram;
use Tests\TestCase;

/**
 * Saving a shop in the admin console must not switch off what nobody touched.
 *
 * A switch that ships ON has no key in `tenants.switches` until somebody changes it. The edit form
 * drew each of those as OFF and the first save wrote that down. Once, an admin
 * opened one shop to change a single setting and nineteen features went dark with it — card-to-card, renewals,
 * the crons, the sale report — while the shop's data sat untouched in the database and its owner
 * reported it «gone».
 */
class ConsoleSaveKeepsUnsetSwitchesTest extends TestCase
{
    use RefreshDatabase;

    /** Default-ON switches the incident took down; each has a toggle on the form. */
    private const TAKEN_DOWN = ['renew', 'payment_card', 'cron_monitor', 'cron_traffic', 'notify_admin_sales', 'sub_links'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'a@b.com', 'password' => 'password']));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /** @param array<string,bool> $switches */
    private function shop(array $switches): Tenant
    {
        return Tenant::create([
            'type' => 'seller', 'name' => 'Shop', 'slug' => 's-'.Str::lower(Str::random(8)), 'bot_token' => '123:token',
            'status' => 'active', 'currency' => 'IRT', 'branding' => ['admin_ids' => [111]],
            'switches' => $switches,
        ]);
    }

    private function edit(Tenant $tenant): Testable
    {
        return Livewire::test(ShopSettings::class);
    }

    public function test_the_switches_under_test_really_ship_on(): void
    {
        foreach (self::TAKEN_DOWN as $key) {
            $this->assertTrue(Switches::defaultFor($key), "{$key} is expected to default ON");
        }
    }

    public function test_the_form_shows_a_never_set_switch_as_its_default(): void
    {
        $page = $this->edit($this->shop(['bot' => true, 'sales' => true]));

        foreach (self::TAKEN_DOWN as $key) {
            $page->assertSet("data.switches.{$key}", true);
        }
    }

    public function test_saving_without_touching_anything_leaves_the_switches_as_they_were(): void
    {
        $tenant = $this->shop(['bot' => true, 'sales' => true]);

        $this->edit($tenant)->call('save')->assertHasNoFormErrors();

        $tenant->refresh();
        // Not merely «still on»: nothing was written at all, so a later change of a default still
        // reaches this shop.
        $this->assertSame(['bot' => true, 'sales' => true], $tenant->switches);
        foreach (self::TAKEN_DOWN as $key) {
            $this->assertTrue($tenant->switch($key, Switches::defaultFor($key)), "{$key} went off on a save that changed nothing");
        }
    }

    public function test_a_switch_turned_off_on_purpose_is_saved_and_only_that_one(): void
    {
        $tenant = $this->shop(['bot' => true, 'sales' => true]);

        $this->edit($tenant)->set('data.switches.renew', false)->call('save')->assertHasNoFormErrors();

        $this->assertSame(['bot' => true, 'sales' => true, 'renew' => false], $tenant->fresh()->switches);
    }

    public function test_a_switch_the_shop_had_turned_off_stays_off_and_can_be_turned_back_on(): void
    {
        $tenant = $this->shop(['bot' => true, 'sales' => true, 'payment_card' => false]);

        $this->edit($tenant)->assertSet('data.switches.payment_card', false)->call('save');
        $this->assertFalse($tenant->fresh()->switches['payment_card']);

        $this->edit($tenant)->set('data.switches.payment_card', true)->call('save');
        $this->assertTrue($tenant->fresh()->switches['payment_card']);
    }

    public function test_a_switch_this_form_does_not_draw_survives_a_save(): void
    {
        $tenant = $this->shop(['bot' => true, 'sales' => true, 'some_future_switch' => false]);

        $this->edit($tenant)->call('save');

        $this->assertFalse($tenant->fresh()->switches['some_future_switch']);
    }

    public function test_waking_the_bot_and_then_saving_keeps_the_unset_switches(): void
    {
        // «روشن‌کردن ربات» reloads the switches into the open form — from the stored, sparse column.
        $tenant = $this->shop(['bot' => false, 'sales' => true]);

        $this->edit($tenant)->callAction('wake')->call('save')->assertHasNoFormErrors();

        $this->assertSame(['bot' => true, 'sales' => true], $tenant->fresh()->switches);
    }

    // ── second review ───────────────────────────────────────────────────────────────────────

    /** A switch that ships OFF. */
    private function offByDefault(Tenant $tenant): string
    {
        foreach (array_keys((array) $this->edit($tenant)->get('data.switches')) as $key) {
            if (! Switches::defaultFor((string) $key)) {
                return (string) $key;
            }
        }
        $this->fail('the form draws no switch that defaults to off');
    }

    public function test_a_switch_that_ships_off_is_shown_off_stays_unset_and_is_saved_when_turned_on(): void
    {
        $tenant = $this->shop(['bot' => true, 'sales' => true]);
        $key = $this->offByDefault($tenant);

        $this->edit($tenant)->assertSet("data.switches.{$key}", false)->call('save');
        $this->assertArrayNotHasKey($key, $tenant->fresh()->switches, 'unset stays unset in this direction too');

        $this->edit($tenant)->set("data.switches.{$key}", true)->call('save');
        $this->assertTrue($tenant->fresh()->switches[$key]);

        // …and off again is written down, because now it is somebody's choice.
        $this->edit($tenant)->set("data.switches.{$key}", false)->call('save');
        $this->assertFalse($tenant->fresh()->switches[$key]);
    }

    public function test_two_saves_in_a_row_from_the_same_open_page_change_nothing(): void
    {
        $tenant = $this->shop(['bot' => true, 'sales' => true]);

        $this->edit($tenant)->call('save')->call('save')->assertHasNoFormErrors();

        $this->assertSame(['bot' => true, 'sales' => true], $tenant->fresh()->switches);
    }

    public function test_a_shop_with_no_switches_column_at_all_opens_and_saves_with_everything_at_its_default(): void
    {
        $tenant = $this->shop([]);
        Tenant::whereKey($tenant->id)->update(['switches' => null]);

        $page = $this->edit($tenant);
        foreach (self::TAKEN_DOWN as $key) {
            $page->assertSet("data.switches.{$key}", true);
        }
        $page->call('save')->assertHasNoFormErrors();

        $after = (array) $tenant->fresh()->switches;
        foreach (self::TAKEN_DOWN as $key) {
            $this->assertNotSame(false, $after[$key] ?? null, "{$key} was written off for a shop that had no switches at all");
        }
    }

    public function test_a_shop_created_by_the_install_command_starts_with_nothing_switched_off_that_ships_on(): void
    {
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        config()->set('services.telegram.webhook_base_url', 'https://s1.test');

        $this->artisan('bot:create-shop', ['--name' => 'Fresh shop', '--admin' => '123456789', '--token' => '987:'.str_repeat('a', 30)])
            ->assertSuccessful();

        $tenant = Tenant::where('name', 'Fresh shop')->firstOrFail();
        foreach ((array) $tenant->switches as $key => $value) {
            if (Switches::defaultFor((string) $key)) {
                $this->assertNotSame(false, $value, "{$key} ships on and a brand-new shop has it off");
            }
        }
        BotFactory::fakeUsing(null);
    }
}
