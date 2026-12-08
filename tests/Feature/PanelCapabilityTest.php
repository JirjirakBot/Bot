<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Alireza\AlirezaAdapter;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Marzban\MarzbanAdapter;
use App\Panels\PanelType;
use App\Panels\PasarGuard\PasarGuardAdapter;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClass;
use SergiX44\Nutgram\Nutgram;
use Tests\TestCase;

/**
 * The panels are not interchangeable, and the places that assume they are.
 *
 * Every adapter satisfies the interface, but three methods have defaults that are honest no-ops on
 * Marzban and PasarGuard — listOnline returns nothing, setIpLimit changes nothing. A caller that
 * reads those results as facts about the customer rather than as "this panel cannot say" produces
 * confidently wrong behaviour, and there is nothing in the type system to catch it.
 */
class PanelCapabilityTest extends TestCase
{
    use RefreshDatabase;

    /** Every interface method is implemented or inherits a deliberate default — nothing is missing. */
    public function test_every_adapter_satisfies_the_whole_contract(): void
    {
        $methods = (new ReflectionClass(PanelAdapter::class))->getMethods();

        foreach ([ThreeXuiAdapter::class, AlirezaAdapter::class, MarzbanAdapter::class, PasarGuardAdapter::class] as $adapter) {
            foreach ($methods as $method) {
                $this->assertTrue(
                    method_exists($adapter, $method->getName()),
                    "{$adapter} does not satisfy {$method->getName()}()",
                );
            }
        }
    }

    private function panelOf(string $type): Panel
    {
        $tenant = Tenant::create([
            'slug' => 'shop-'.uniqid(), 'name' => 'S', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => $type, 'base_url' => 'http://p.test',
            'token' => 'k', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    /**
     * Every supported panel can now say who is connected, so a null `last_connect_at` means «has not
     * connected» everywhere rather than «we have no idea» on most of them.
     *
     * This used to be the x-ui family alone, and the list had fallen two panels behind the adapters:
     * Rebecca, Marzneshin, S-UI and Hiddify all read a per-user «last seen» and were skipped anyway,
     * while Marzban and PasarGuard genuinely returned nothing until they were given the same read.
     * The one feature downstream is the never-connected nudge, and being wrong in this direction
     * means telling a customer in daily use that their service looks unused.
     */
    public function test_every_panel_type_claims_to_report_online_status(): void
    {
        foreach (array_keys(PanelType::LABELS) as $type) {
            // The sanctioned opt-out, with its reason on the constant: a panel whose API has no online list.
            $silent = in_array($type, Panel::NO_ONLINE_LIST, true);
            $this->assertSame(! $silent, $this->panelOf($type)->reportsOnlineStatus(), $type);
        }
    }

    /**
     * The device cap is NOT the same set, and never was: only the x-ui forks and Rebecca enforce a
     * per-user limit, and «👥 کاربر اضافه» charges for raising it — so it may only be offered where
     * the panel actually applies it.
     */
    public function test_only_panels_that_enforce_a_device_cap_offer_the_upsell(): void
    {
        $expected = ['3x-ui' => true, 'alireza' => true, 'rebecca' => true, 'pasarguard' => true, 'marzban' => false];

        foreach ($expected as $type => $enforces) {
            $this->assertSame($enforces, $this->panelOf($type)->supportsIpLimit(), $type);
        }
    }

    /**
     * The fan-out capability is NOT the same set as the rest.
     *
     * 3x-ui takes inbound ids, Marzban inbound tags and PasarGuard group ids — every one of those
     * adapters fans out. alireza0/x-ui refuses a duplicate email panel-wide, so one account cannot
     * exist on a second inbound at all, which makes it the only real exception.
     */
    public function test_only_panels_that_accept_a_client_on_many_nodes_offer_the_fan_out(): void
    {
        $tenant = Tenant::create([
            'slug' => 'shop-'.uniqid(), 'name' => 'S', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
        ]);

        // PasarGuard belongs here: its adapter attaches the user to every group when the flag is
        // set. It was missing while the adapter already honoured it, so the toggle was never drawn
        // and the only way to set it was editing the database by hand.
        $expected = ['3x-ui' => true, 'marzban' => true, 'pasarguard' => true, 'alireza' => false];
        foreach ($expected as $type => $fansOut) {
            $panel = Panel::create([
                'tenant_id' => $tenant->id, 'type' => $type, 'name' => $type, 'base_url' => 'http://p.test',
                'token' => 'k', 'status' => 'active', 'audience' => 'all',
            ]);
            $this->assertSame($fansOut, $panel->supportsAllNodes(), $type);
        }
    }

    /**
     * The nudge reaches every panel now that every panel can observe silence.
     *
     * The original bug ran the other way: `bot:notify-inactive` selects `last_connect_at IS NULL`,
     * which on Marzban and PasarGuard was every account that ever existed, so it told busy paying
     * customers their service looked unused — every day. The guard added then skipped those panels
     * entirely, which was right while their adapters returned an empty online list and wrong the
     * moment they stopped. Both now read `online_at` out of the user list they already page through.
     */
    public function test_every_panel_observes_silence_well_enough_to_nudge(): void
    {
        $fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fakeBot);

        $tenant = Tenant::create([
            'slug' => 'shop-'.uniqid(), 'name' => 'S', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:TEST',
        ]);

        foreach (['marzban', 'pasarguard', '3x-ui', 'alireza'] as $i => $type) {
            $panel = Panel::create([
                'tenant_id' => $tenant->id, 'type' => $type, 'name' => $type, 'base_url' => 'http://p.test',
                'token' => 'k', 'status' => 'active', 'audience' => 'all',
            ]);
            $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4100 + $i]);
            $order = Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
                'status' => 'active', 'amount' => 1000, 'currency' => 'IRT',
            ]);
            $account = Account::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
                'order_id' => $order->id, 'external_id' => "u{$i}", 'status' => 'active',
                'last_connect_at' => null,
            ]);
            Account::whereKey($account->id)->update(['created_at' => now()->subDays(20)]);
        }

        $this->artisan('bot:notify-inactive')->assertSuccessful();

        $stamped = Account::whereNotNull('meta->inactive_notified')->with('panel')->get();
        $this->assertEqualsCanonicalizing(
            ['marzban', 'pasarguard', '3x-ui', 'alireza'],
            $stamped->pluck('panel.type')->all(),
        );

        BotFactory::fakeUsing(null);
    }

    /**
     * The guard is still a guard.
     *
     * Every supported type answers true today, which would make it easy to delete the check as dead
     * — and the next adapter that cannot report online status would then inherit the original bug
     * silently. «Not in the list» has to keep meaning «do not tell this customer their service looks
     * unused», so an unknown type is asserted rather than assumed.
     */
    public function test_a_panel_that_cannot_report_is_never_asked_to(): void
    {
        $this->assertFalse(Panel::make(['type' => 'something-nobody-has-written-yet'])->reportsOnlineStatus());
    }
}
