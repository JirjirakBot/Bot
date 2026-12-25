<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\AutoReceiptApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Walkthrough — «⭐ کاربران قابل اعتماد» and «🧹 حذف خودکار پیام‌های پرداخت», as the owner clicks them.
 *
 * Entry from «💳 پرداخت‌ها», every control, the one typed step each screen has (cancel, bad input in
 * every shape, a stale button, a double tap), and the trusted list at a realistic size with names
 * that would break the markup if they reached it unescaped.
 */
class WalkthroughPaymentSettingsTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 7001;

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'walkpay', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:T', 'bot_username' => 'walkbot', 'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);

        return $tenant;
    }

    private function owner(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::OWNER)->first();
    }

    public function test_the_payments_screen_leads_to_both_new_screens(): void
    {
        $tenant = $this->shop();
        // The rules around the rails are on «⚙️ قوانین پرداخت», one tap from the rails screen.
        $this->tap($tenant, 'admin:payments', self::OWNER);
        $this->assertButton('admin:payrules');
        $this->tap($tenant, 'admin:payrules', self::OWNER);

        $this->assertButton('admin:paytrust');
        $this->assertButton('admin:paymsg');
    }

    /** The rules page says what is in force, so nobody opens twelve screens to learn how a receipt gets approved. */
    public function test_the_rules_page_shows_what_is_in_force(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'admin:payrules', self::OWNER);
        $this->assertStringContainsString('درگاه آنلاین: برای همه', $this->screenText());
        $this->assertStringContainsString('خودکار بعد از مهلت: 🔴 خاموش', $this->screenText());

        $tenant->update([
            'branding' => ($tenant->branding ?? []) + ['gateway_after_n' => 2, 'rail_surcharge' => ['gateway' => ['mode' => 'percent', 'value' => 1]]],
            'switches' => [AutoReceiptApproval::SWITCH => true],
        ]);
        $this->tap($tenant->fresh(), 'admin:payrules', self::OWNER);

        $text = $this->screenText();
        $this->assertStringContainsString('دقیقه پس از رسید', $text);
        $this->assertStringContainsString('درگاه آنلاین: پس از ۲ خرید', $text);
        $this->assertStringContainsString('کارمزد با مشتری: روی ۱ درگاه', $text);
    }

    /** Eighteen rows for the two rails a shop has: the lists show what customers can pay by, and what was already set. */
    public function test_the_per_rail_lists_show_only_the_rails_this_shop_has(): void
    {
        $tenant = $this->shop();
        $tenant->update(['payment_config' => ['card' => ['cards' => [['number' => '6037991122334455', 'holder' => 'x']]]]]);

        foreach (['admin:raillimits' => 'rlimview:', 'admin:hybrid' => 'hybridrail:'] as $screen => $row) {
            $this->tap($tenant->fresh(), $screen, self::OWNER);
            $this->assertButton($row.'card');
            $this->assertStringNotContainsString($row.'plisio', json_encode($this->buttons()), $screen);
        }
    }

    public function test_trusted_screen_walkthrough_rails_and_auto_after(): void
    {
        $tenant = $this->shop();
        $owner = $this->owner($tenant);

        $this->tap($tenant, 'admin:paytrust', self::OWNER);
        $this->assertStringContainsString('کاربران قابل اعتماد', $this->screenText());
        foreach (['paytrustrail:card', 'paytrustrail:customgw', 'paytrustn', 'paytrustlist', 'ausearch', 'admin:payrules'] as $cb) {
            $this->assertButton($cb);
        }

        // Toggle a rail, then double-tap it: two taps are two flips, never a stuck state.
        $this->tap($tenant, 'paytrustrail:card', self::OWNER);
        $this->assertSame(['card'], $tenant->fresh()->branding['trusted_only_rails']);
        $this->tap($tenant, 'paytrustrail:card', self::OWNER);
        $this->assertSame([], $tenant->fresh()->branding['trusted_only_rails']);
        $this->tap($tenant, 'paytrustrail:bogus', self::OWNER);
        $this->assertStringContainsString('نامعتبر', $this->alerts());

        // The one typed step: cancel returns to the screen and disarms.
        $this->tap($tenant, 'paytrustn', self::OWNER);
        $this->assertArmed($owner, 'paytrustn');
        $this->tap($tenant, 'cancel', self::OWNER);
        $this->assertNoWizard($owner);
        $this->assertStringContainsString('کاربران قابل اعتماد', $this->screenText());
        $this->assertButton('paytrustn');

        // Every shape of bad input keeps the step armed and says so.
        $this->tap($tenant, 'paytrustn', self::OWNER);
        foreach (['', '   ', 'پنج', '🙂', '<b>&', '-3', '2.5', '۲٫۵', '1001', str_repeat('9', 400)] as $bad) {
            $this->say($tenant, $bad, self::OWNER);
            $this->assertArmed($owner, 'paytrustn', "«{$bad}» was accepted");
            $this->assertArrayNotHasKey('trust_after_n', $tenant->fresh()->branding ?? []);
        }

        // Persian digits are read.
        $this->say($tenant, '۳', self::OWNER);
        $this->assertSame(3, $tenant->fresh()->branding['trust_after_n']);
        $this->assertNoWizard($owner);
        $this->assertButton('admin:paytrust');

        // Arabic digits and zero = off.
        $this->tap($tenant, 'paytrustn', self::OWNER);
        $this->say($tenant, '٠', self::OWNER);
        $this->assertSame(0, $tenant->fresh()->branding['trust_after_n']);
        $this->assertStringContainsString('خاموش', $this->screenText());

        // A stale «🔢 اعتماد خودکار» prompt answered after the step was already saved: plain text
        // goes nowhere near the setting.
        $this->say($tenant, '9', self::OWNER);
        $this->assertSame(0, $tenant->fresh()->branding['trust_after_n']);
    }

    public function test_trusted_list_at_size_with_hostile_names_and_confirmed_delete(): void
    {
        $tenant = $this->shop();
        $ids = [];
        for ($i = 1; $i <= 45; $i++) {
            $u = BotUser::create([
                'tenant_id' => $tenant->id, 'telegram_id' => 90000 + $i,
                'first_name' => '<b>&'.str_repeat('نام‌خیلی‌بلند', 8).$i, 'username' => 'user_'.$i,
            ]);
            $u->forceFill(['is_trusted' => true])->save();
            $ids[] = $u->id;
        }

        $this->tap($tenant, 'paytrustlist', self::OWNER);
        $this->assertButton('ausearch', 'the list has an ➕ add');
        $rm = $this->callbacks();
        $this->assertNotEmpty(array_filter($rm, fn ($c) => str_starts_with($c, 'paytrustrmask:')), 'each row has a 🗑');
        $this->assertButtonLike('/^paytrustlistp:1$/', 'the second page is reachable');

        $this->tap($tenant, 'paytrustlistp:1', self::OWNER);
        $this->tap($tenant, 'paytrustlistp:999', self::OWNER); // stale/past-the-end page clamps

        $victim = $ids[0];
        $this->tap($tenant, "paytrustrmask:{$victim}", self::OWNER);
        $this->assertButton("paytrustrmok:{$victim}");
        $this->assertButton('paytrustlist');
        $this->assertTrue((bool) BotUser::find($victim)->is_trusted, 'asking is not removing');

        $this->tap($tenant, "paytrustrmok:{$victim}", self::OWNER);
        $this->assertFalse((bool) BotUser::find($victim)->is_trusted);
        // Double-tap of the confirm and the stale 🗑: harmless.
        $this->tap($tenant, "paytrustrmok:{$victim}", self::OWNER);
        $this->tap($tenant, "paytrustrmask:{$victim}", self::OWNER);
        $this->tap($tenant, 'paytrustrmask:999999', self::OWNER);
        $this->assertStringContainsString('پیدا نشد', $this->alerts());
    }

    public function test_trust_from_the_customer_page_and_a_customer_cannot_reach_any_of_it(): void
    {
        $tenant = $this->shop();
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5555, 'first_name' => 'C<i>']);

        $this->tap($tenant, "auser:{$customer->id}", self::OWNER);
        $this->assertButton("austrust:{$customer->id}");
        $this->tap($tenant, "austrust:{$customer->id}", self::OWNER);
        $this->assertTrue((bool) $customer->fresh()->is_trusted);

        foreach (['admin:paytrust', 'paytrustrail:card', 'paytrustn', 'paytrustlist', "paytrustrmok:{$customer->id}", "austrust:{$customer->id}", 'admin:paymsg', 'paymsgtoggle', 'paymsghours'] as $cb) {
            $this->tap($tenant, $cb, 5555);
        }
        $this->assertTrue((bool) $customer->fresh()->is_trusted);
        $this->assertEmpty($tenant->fresh()->branding['trusted_only_rails'] ?? []);
        $this->assertArmed($customer, null);
    }

    public function test_payment_message_expiry_walkthrough(): void
    {
        $tenant = $this->shop();
        $owner = $this->owner($tenant);

        $this->tap($tenant, 'admin:paymsg', self::OWNER);
        foreach (['paymsgtoggle', 'paymsghours', 'admin:payrules'] as $cb) {
            $this->assertButton($cb);
        }

        $this->tap($tenant, 'paymsgtoggle', self::OWNER);
        $this->assertTrue((bool) $tenant->fresh()->branding['paymsg_delete']);
        $this->tap($tenant, 'paymsgtoggle', self::OWNER);
        $this->assertFalse((bool) $tenant->fresh()->branding['paymsg_delete']);

        $this->tap($tenant, 'paymsghours', self::OWNER);
        $this->assertArmed($owner, 'paymsghours');
        $this->tap($tenant, 'cancel', self::OWNER);
        $this->assertNoWizard($owner);
        $this->assertButton('paymsgtoggle', 'cancel lands back on the expiry screen');

        $this->tap($tenant, 'paymsghours', self::OWNER);
        foreach (['', '0', '48', '۴۸', '1.5', '۱٫۵', '-5', 'دو', '🙂', '<b>&', str_repeat('۱', 300)] as $bad) {
            $this->say($tenant, $bad, self::OWNER);
            $this->assertArmed($owner, 'paymsghours', "«{$bad}» was accepted");
        }
        $this->say($tenant, '۴۷', self::OWNER);
        $this->assertSame(47, $tenant->fresh()->branding['paymsg_hours']);
        $this->assertNoWizard($owner);
        $this->assertButton('admin:paymsg');
        $this->assertStringContainsString('۴۷', $this->screenText());
    }
}
