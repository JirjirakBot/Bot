<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Support\InvoiceView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * «مبالغ خرید رو ۱۵٪ کمتر میزنه بدون اینکه کد تخفیف وارد کنه — دلیلش چیه؟»
 *
 * A shop owner watched a customer be charged less than the catalogue price with no discount code
 * anywhere, and had no way to find out why. There were two reasons, and this file pins both.
 *
 *  1. A REJECTED reseller applicant was still priced as a reseller. `$user->reseller` is a row, not a
 *     status: an application that was turned down leaves one behind, and planPrice() took any row it
 *     was handed — so `price_reseller`, or the reseller discount, applied to somebody the shop had
 *     explicitly refused.
 *
 *  2. The customer-group discount is invisible. It is a real feature working as designed — the
 *     default group is joined automatically by every new customer, so its percent silently applies to
 *     all of them — but nothing on the invoice named it, which is what turns a policy into a bug
 *     report. The order now carries the quote, and the invoice reads it back.
 */
class UnexplainedDiscountTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Plan $plan;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $this->location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'VIP', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '30G',
            'duration_days' => 30, 'data_limit_gb' => 30, 'price_retail' => 1_000_000,
            'price_reseller' => 850_000, 'is_active' => true, 'visibility' => 'public',
        ]);
        $this->plan->locations()->attach($this->location->id, ['price_delta' => 0]);
    }

    private function customer(int $id = 5551): BotUser
    {
        return BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => $id, 'first_name' => 'C']);
    }

    private function reseller(BotUser $user, string $status, int $percent = 0): Reseller
    {
        return Reseller::create([
            'bot_user_id' => $user->id, 'parent_tenant_id' => $this->tenant->id,
            'tier' => 'normal', 'status' => $status, 'credit' => 0, 'discount_percent' => $percent,
        ]);
    }

    // ── the rejected applicant ──────────────────────────────────────────

    public function test_a_rejected_applicant_pays_the_retail_price(): void
    {
        // «رد کردم» sets the row to suspended and leaves it there — the reseller price must not follow.
        $user = $this->customer();
        $this->reseller($user, 'suspended', 15);

        $price = app(PricingService::class)->planPrice($this->plan, $this->location, $user->fresh()->reseller, $user->fresh());

        $this->assertSame(1_000_000, $price);
    }

    public function test_an_application_still_waiting_for_a_decision_pays_the_retail_price(): void
    {
        $user = $this->customer();
        $this->reseller($user, 'pending', 15);

        $this->assertSame(
            1_000_000,
            app(PricingService::class)->planPrice($this->plan, $this->location, $user->fresh()->reseller, $user->fresh()),
        );
    }

    public function test_an_approved_reseller_keeps_the_reseller_price(): void
    {
        $user = $this->customer();
        $this->reseller($user, 'active', 15);

        $this->assertSame(
            850_000,
            app(PricingService::class)->planPrice($this->plan, $this->location, $user->fresh()->reseller, $user->fresh()),
        );
    }

    public function test_a_rejected_applicants_order_is_not_counted_as_a_reseller_sale(): void
    {
        $user = $this->customer();
        $this->reseller($user, 'suspended', 15);

        $order = app(OrderService::class)->createNew($user->fresh(), $this->plan, $this->location);

        $this->assertNull($order->reseller_id);
        $this->assertSame(1_000_000, (int) $order->amount);
    }

    public function test_the_relation_helper_answers_the_question_the_call_sites_actually_ask(): void
    {
        $user = $this->customer();
        $reseller = $this->reseller($user, 'suspended');

        $this->assertNotNull($user->fresh()->reseller);          // there IS a row
        $this->assertNull($user->fresh()->activeReseller());     // …and this person is not a reseller

        $reseller->update(['status' => 'active']);
        $this->assertNotNull($user->fresh()->activeReseller());
    }

    // ── the discount nobody could see ───────────────────────────────────

    public function test_the_invoice_names_the_group_that_took_the_money_off(): void
    {
        $group = UserGroup::create([
            'tenant_id' => $this->tenant->id, 'name' => 'طلایی',
            'discount_percent' => 15, 'is_default' => true,
        ]);
        $user = $this->customer();
        $user->forceFill(['group_id' => $group->id])->save();

        $order = app(OrderService::class)->createNew($user->fresh(), $this->plan, $this->location);

        $this->assertSame(850_000, (int) $order->amount);

        $invoice = InvoiceView::text($order->fresh());

        $this->assertStringContainsString('طلایی', $invoice);
        $this->assertStringContainsString('۱۵٪', $invoice);
        $this->assertStringContainsString('1,000,000', $invoice);   // the price it came down FROM
        $this->assertStringContainsString('150,000', $invoice);     // and what came off
    }

    public function test_a_reseller_invoice_says_it_is_the_reseller_price(): void
    {
        $user = $this->customer();
        $this->reseller($user, 'active', 15);

        $order = app(OrderService::class)->createNew($user->fresh(), $this->plan, $this->location);

        $this->assertStringContainsString('نمایندگی', InvoiceView::text($order->fresh()));
    }

    public function test_a_full_price_invoice_says_nothing_about_discounts(): void
    {
        $order = app(OrderService::class)->createNew($this->customer()->fresh(), $this->plan, $this->location);

        $invoice = InvoiceView::text($order->fresh());

        $this->assertSame(1_000_000, (int) $order->amount);
        $this->assertStringNotContainsString('قیمت پلن', $invoice);
        $this->assertStringNotContainsString('تخفیف', $invoice);
    }

    public function test_the_quote_prices_the_location_surcharge_before_the_group_discount(): void
    {
        // The discount is off the real total, and the «قیمت پلن» line has to say the same total —
        // otherwise the two numbers on the invoice do not subtract to the third.
        $this->plan->locations()->updateExistingPivot($this->location->id, ['price_delta' => 200_000]);
        $group = UserGroup::create([
            'tenant_id' => $this->tenant->id, 'name' => 'طلایی', 'discount_percent' => 10, 'is_default' => true,
        ]);
        $user = $this->customer();
        $user->forceFill(['group_id' => $group->id])->save();

        $quote = app(PricingService::class)->quote($this->plan->fresh(), $this->location, null, $user->fresh());

        $this->assertSame(1_200_000, $quote['list']);
        $this->assertSame(1_080_000, $quote['amount']);
        $this->assertSame('group', $quote['source']);
        $this->assertSame(10, $quote['percent']);
    }

    public function test_a_group_with_no_discount_leaves_no_explanation_to_give(): void
    {
        $group = UserGroup::create([
            'tenant_id' => $this->tenant->id, 'name' => 'عادی', 'discount_percent' => 0, 'is_default' => true,
        ]);
        $user = $this->customer();
        $user->forceFill(['group_id' => $group->id])->save();

        $quote = app(PricingService::class)->quote($this->plan, $this->location, null, $user->fresh());

        $this->assertSame(1_000_000, $quote['amount']);
        $this->assertNull($quote['source']);
    }

    // ── a price that was computed somewhere else ────────────────────────

    public function test_a_typed_wholesale_price_rides_a_quoted_list_price_as_a_ratio(): void
    {
        // A supplier-fulfilled product's list price is quoted per sale — it moves with the dollar and
        // with how many the customer asked for. «۸۵۰٬۰۰۰ تومان» typed against a ۱٬۰۰۰٬۰۰۰ catalogue
        // price means «my resellers pay 85٪», and that is what has to hold when the sale is
        // ۱۰٬۰۰۰٬۰۰۰. Read as a frozen number it would sell ten thousand Stars for the price of one
        // thousand.
        $user = $this->customer();
        $this->reseller($user, 'active', 15);

        $quote = app(PricingService::class)->quoteAmount($this->plan, 10_000_000, $user->fresh()->reseller, $user->fresh());

        $this->assertSame(8_500_000, $quote['amount']);
        $this->assertSame(10_000_000, $quote['list']);
        $this->assertSame('reseller', $quote['source']);
    }

    public function test_a_reseller_with_no_typed_price_gets_their_percent_off_the_quoted_price(): void
    {
        $this->plan->forceFill(['price_reseller' => null])->save();
        $user = $this->customer();
        $this->reseller($user, 'active', 15);

        $quote = app(PricingService::class)->quoteAmount($this->plan->fresh(), 10_000_000, $user->fresh()->reseller, $user->fresh());

        $this->assertSame(8_500_000, $quote['amount']);
    }

    public function test_the_plan_path_returns_the_typed_price_whole_and_not_through_a_ratio(): void
    {
        // The route every VPN sale takes. A price is not a thing to round-trip through a float, so
        // the list price being the very column the wholesale price was typed against short-circuits.
        $this->plan->forceFill(['price_retail' => 999_999, 'price_reseller' => 333_333])->save();
        $user = $this->customer();
        $this->reseller($user, 'active', 15);

        $this->assertSame(
            333_333,
            app(PricingService::class)->planPrice($this->plan->fresh(), null, $user->fresh()->reseller, $user->fresh()),
        );
    }
}
