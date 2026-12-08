<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Payments\PaymentManager;
use App\Services\PaymentCashbackService;
use App\Support\PaymentKeyboard;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * A payment rail is not one list, it is six, and nothing checked they agreed.
 *
 * Adding a rail means touching the keyboard that draws it, the manager that resolves its provider,
 * the label map that names it in six unrelated screens, the cashback allow-list, the hide-online-
 * rails control and the switch registry. Miss one and there is no error anywhere — there is a
 * feature that is 90% present, which is the hardest kind to notice:
 *
 *  • `plisio` reached PaymentCashbackService::RAILS and never got a button, so the only way to
 *    write a Plisio cashback rule was to already know the callback data.
 *  • «پنهان‌کردن درگاه‌ها» hid three of the five online rails, so an admin hiding the online
 *    methods from a suspicious customer left NowPayments sitting there — same money, one button
 *    lower.
 *  • Payment::RAIL_LABELS says in its own docblock «keep in sync with PaymentManager::forRail()»,
 *    and that instruction was enforced by nobody.
 *
 * These are source-level guards in the spirit of SwitchIntegrityTest: they cost nothing to run and
 * they make a half-added rail impossible to commit.
 */
class PaymentRailIntegrityTest extends TestCase
{
    public function test_every_rail_the_invoice_can_draw_has_a_provider_behind_it(): void
    {
        $manager = app(PaymentManager::class);

        foreach (PaymentKeyboard::RAILS as $rail) {
            try {
                $provider = $manager->forRail($rail);
            } catch (InvalidArgumentException $e) {
                $this->fail("«{$rail}» is offered on the invoice and PaymentManager cannot resolve it: ".$e->getMessage());
            }

            // …and the provider agrees about which rail it is. A provider registered under the wrong
            // key would take the money on one rail and answer callbacks for another.
            $this->assertSame($rail, $provider->rail(), "the provider registered for «{$rail}» calls itself «{$provider->rail()}»");
        }
    }

    public function test_every_rail_has_a_human_name_rather_than_a_raw_key(): void
    {
        // The map's own docblock: «so a newly added rail can't silently show up as a raw English key
        // in one surface and a proper name in another». It is read by the receipt notices, the
        // provisioning message, the stats screen and the Filament tables.
        $missing = array_values(array_diff(PaymentKeyboard::RAILS, array_keys(Payment::RAIL_LABELS)));

        $this->assertSame([], $missing, 'These rails would render as a raw key: '.implode(', ', $missing));
    }

    public function test_the_label_map_describes_no_rail_that_no_longer_exists(): void
    {
        $orphans = array_values(array_diff(array_keys(Payment::RAIL_LABELS), PaymentKeyboard::RAILS));

        $this->assertSame([], $orphans, 'Labels for rails nothing can pay on: '.implode(', ', $orphans));
    }

    public function test_every_cashback_rail_is_a_real_rail(): void
    {
        // «all» is the wildcard the rule engine defines; everything else must be somewhere a
        // customer can actually pay, or the rule can never match a payment.
        $unknown = array_values(array_diff(PaymentCashbackService::RAILS, ['all'], PaymentKeyboard::RAILS));

        $this->assertSame([], $unknown, 'Cashback can be scoped to rails that do not exist: '.implode(', ', $unknown));
    }

    public function test_the_online_rail_list_names_only_real_rails(): void
    {
        // This list drives «پنهان‌کردن درگاه‌ها» and the after-N-purchases gate. A name that is not
        // a rail is a control that silently protects nothing.
        $unknown = array_values(array_diff(PaymentKeyboard::ONLINE_RAILS, PaymentKeyboard::RAILS));

        $this->assertSame([], $unknown, 'Not payment rails: '.implode(', ', $unknown));
    }

    public function test_every_rail_gated_behind_the_earn_it_rules_is_listed_as_online(): void
    {
        // The other direction, and the one that actually broke: a rail the invoice hides until a
        // customer has earned it is by definition an online rail, so the hide-list control has to
        // know about it too. Read from the source, because the gate is applied per-rail inline.
        $source = (string) file_get_contents(base_path('app/Support/PaymentKeyboard.php'));

        $gated = [];
        foreach (explode("\n", $source) as $line) {
            if (str_contains($line, '$gatewaysAllowed') && preg_match("/\\\$show\\('([a-z]+)'\\)/", $line, $hit)) {
                $gated[] = $hit[1];
            }
        }

        $this->assertNotEmpty($gated, 'the scan found no gated rails at all — the regex has drifted');

        $missing = array_values(array_diff($gated, PaymentKeyboard::ONLINE_RAILS));

        $this->assertSame([], $missing,
            'These rails are withheld until a customer earns them but are not in ONLINE_RAILS, '
            .'so «پنهان‌کردن درگاه‌ها» leaves them showing: '.implode(', ', $missing));
    }
}
