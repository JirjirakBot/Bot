<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Raffle;
use App\Models\RaffleEntry;
use App\Models\Tenant;
use App\Support\OnboardingGate;
use App\Support\ShopRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Walkthrough — the places where features built by different people at the same time meet.
 *
 * Each workstream tested its own feature; nobody walked them together. These are the journeys a
 * real shop takes across two of them at once: the onboarding gate (rules, forced join) in front of
 * the wheel and the raffle, the rules a reseller's bot inherits and then writes for itself, the
 * «🎛 مدیریت قابلیت‌ها» board against switches another workstream added, and so on.
 */
class WalkthroughMergedWorkstreamsTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 8801;

    private const CUSTOMER = 8802;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        BotFactory::fakeUsing(fn () => Nutgram::fake());

        $this->tenant = $this->shop('merged');
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function shop(string $slug, array $branding = [], array $attrs = []): Tenant
    {
        $tenant = Tenant::create(array_merge([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:'.strtoupper($slug), 'bot_username' => $slug.'bot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::OWNER]], $branding),
        ], $attrs));
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust']);

        return $tenant;
    }

    private function customer(?Tenant $tenant = null): BotUser
    {
        return BotUser::where('tenant_id', ($tenant ?? $this->tenant)->id)->where('telegram_id', self::CUSTOMER)->first();
    }

    private function plan(Tenant $tenant, array $attrs = []): Plan
    {
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);

        return Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $cat->id, 'name' => '۵۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 100000,
            'is_active' => true, 'visibility' => 'public',
        ], $attrs));
    }

    private function brand(Tenant $tenant, array $merge): void
    {
        $tenant->update(['branding' => array_merge($tenant->fresh()->branding ?? [], $merge)]);
    }

    private function rules(int $version = 1): array
    {
        return ['rules' => ['enabled' => true, 'text' => 'قانون: بازپرداخت نداریم.', 'version' => $version, 'reaccept' => true]];
    }

    // ── the onboarding gate × the prize wheel ───────────────────────────────────────────────

    /**
     * A spin can build a free service (the wheel's «🎁 کانفیگ») — the very thing the rules gate stands
     * in front of for a trial and the membership gift. The wheel's own screen, reached from the bottom
     * keyboard or an old message, never passed the gate; the spin itself must.
     */
    public function test_a_customer_who_has_not_accepted_the_rules_cannot_spin_a_free_config_off_the_wheel(): void
    {
        Bus::fake([ProvisionAccountJob::class]);
        $plan = $this->plan($this->tenant);
        $this->brand($this->tenant, $this->rules() + ['lottery' => [
            'enabled' => true, 'cooldown_hours' => 24,
            'prizes' => [['kind' => 'config', 'plan_id' => $plan->id, 'name' => '۵۰ گیگ']],
        ]]);

        $this->tap($this->tenant, 'lotteryspin', self::CUSTOMER);

        $this->assertStringContainsString('قانون: بازپرداخت نداریم.', $this->screenText(), 'the gate is drawn instead of the spin');
        $this->assertSame(0, Order::where('tenant_id', $this->tenant->id)->count(), 'no prize order before the rules are accepted');
        $this->assertNull($this->customer()->fresh()->last_lottery_spin_at, 'the spin was not consumed');
        $this->assertSameIgnoringKeyOrder(['stage' => OnboardingGate::BUY, 'tap' => 'menu:lottery'], $this->customer()->fresh()->meta['gate_resume'] ?? null);

        // Accepting hands them back to the wheel, and the spin then works.
        $this->tap($this->tenant, 'gateok:1', self::CUSTOMER);
        $this->assertSame(1, (int) $this->customer()->fresh()->rules_accepted_version);
        $this->tap($this->tenant, 'lotteryspin', self::CUSTOMER);
        $this->assertSame(1, Order::where('tenant_id', $this->tenant->id)->where('meta->wheel_prize', true)->count());
    }

    public function test_the_shop_owner_spins_past_their_own_rules(): void
    {
        $this->brand($this->tenant, $this->rules() + ['lottery' => ['enabled' => true, 'cooldown_hours' => 24, 'prizes' => [0]]]);

        $this->tap($this->tenant, 'lotteryspin', self::OWNER);

        $this->assertStringContainsString('گردونه شانس', $this->screenText());
        $this->assertNotNull(BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::OWNER)->first()->last_lottery_spin_at);
    }

    // ── the onboarding gate × the raffle ────────────────────────────────────────────────────

    public function test_joining_a_raffle_waits_for_the_rules_and_leaves_the_announcement_where_it_is(): void
    {
        $this->brand($this->tenant, $this->rules());
        $raffle = Raffle::create([
            'tenant_id' => $this->tenant->id, 'title' => 'قرعه‌کشی بزرگ', 'status' => Raffle::OPEN,
            'prizes' => [['rank' => 1, 'kind' => 'wallet', 'value' => 1000]], 'conditions' => [],
        ]);

        $this->tap($this->tenant, "rafjoin:{$raffle->id}", self::CUSTOMER);

        $this->assertSame(0, RaffleEntry::count(), 'joined without accepting the rules');
        $this->assertSame([], array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'editMessageText')),
            'the announcement under the button must not be drawn over');
        $gate = collect($this->calls)->firstWhere('method', 'sendMessage');
        $this->assertNotNull($gate, 'the gate goes out as a message of its own');
        $this->assertStringContainsString('قانون: بازپرداخت نداریم.', (string) $gate['params']['text']);
        $this->assertStringContainsString('شرایط فروشگاه', $this->alerts());

        // …and «✅» carries them into the raffle they were joining.
        $this->tap($this->tenant, 'gateok:1', self::CUSTOMER);
        $this->assertSame(1, RaffleEntry::where('raffle_id', $raffle->id)->count());
    }

    // ── rules on a reseller's bot ───────────────────────────────────────────────────────────

    /**
     * The seller's rules are at v3 and a customer accepted them on the reseller's bot. The reseller
     * then writes rules of its own — v1 of ITS text. Comparing 3 < 1 said «already accepted», so the
     * reseller's customers were never shown the reseller's terms at all.
     */
    public function test_a_resellers_own_rules_are_asked_for_even_after_the_sellers_higher_version_was_accepted(): void
    {
        $this->brand($this->tenant, $this->rules(3));
        $sub = $this->shop('mergedsub', ['name' => 'Sub', 'admin_ids' => []], ['type' => 'reseller', 'parent_tenant_id' => $this->tenant->id]);
        $customer = $this->customer($sub);

        $this->assertTrue(ShopRules::pending($sub->fresh(), $customer), 'the inherited rules apply');
        $this->tap($sub, 'gateok:3', self::CUSTOMER);
        $this->assertFalse(ShopRules::pending($sub->fresh(), $customer->fresh()));

        ShopRules::saveText($sub->fresh(), 'قوانین نماینده: فقط یک دستگاه.');
        ShopRules::setEnabled($sub->fresh(), true);
        // Its own text is numbered past the inherited version (ShopRules::saveText), and the holder
        // is recorded on acceptance — either alone would re-ask; the test pins the outcome.
        $version = ShopRules::version($sub->fresh());
        $this->assertGreaterThanOrEqual(1, $version);

        $this->assertTrue(ShopRules::pending($sub->fresh(), $customer->fresh()), 'the reseller\'s own rules were never shown to this customer');

        $this->tap($sub, "gateok:{$version}", self::CUSTOMER);
        $this->assertFalse(ShopRules::pending($sub->fresh(), $customer->fresh()));

        // The reseller deletes its text: the seller's rules are back in force, and accepting the
        // reseller's v1 is not accepting them.
        ShopRules::clear($sub->fresh());
        $this->assertTrue(ShopRules::pending($sub->fresh(), $customer->fresh()), 'the seller\'s rules are a different text');
    }

    public function test_a_customer_who_accepted_before_the_holder_was_recorded_is_not_asked_again(): void
    {
        $this->brand($this->tenant, $this->rules(2));
        $this->customer()->forceFill(['rules_accepted_version' => 2])->save();

        $this->assertFalse(ShopRules::pending($this->tenant->fresh(), $this->customer()->fresh()));
    }

    // ── the onboarding gate × an invoice reached without passing the shop's door ────────────

    /**
     * The gate is asked on the way INTO the shop, but an invoice can be reached without that door: a
     * tracked link naming a plan, an old plan button after the rules were bumped, an invoice left in
     * the chat from before. Paying from it walked past the rules entirely.
     */
    public function test_paying_an_invoice_reached_around_the_shop_door_still_waits_for_the_rules(): void
    {
        Bus::fake([ProvisionAccountJob::class]);
        $plan = $this->plan($this->tenant);
        $this->customer()->forceFill(['wallet_balance' => 500000])->save();
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->customer()->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $this->brand($this->tenant, $this->rules());

        $this->tap($this->tenant, "pay:{$order->id}:wallet", self::CUSTOMER);

        $this->assertStringContainsString('قانون: بازپرداخت نداریم.', $this->screenText());
        $this->assertSame(0, $order->payments()->count(), 'money moved before the rules were accepted');
        $this->assertSame(500000, (int) $this->customer()->fresh()->wallet_balance);

        // Accepting brings the same invoice back, and paying then works.
        $this->tap($this->tenant, 'gateok:1', self::CUSTOMER);
        $this->assertStringContainsString("ادامه پرداخت سفارش #{$order->id}", $this->everything());
        $this->tap($this->tenant, "pay:{$order->id}:wallet", self::CUSTOMER);
        $this->assertNotSame(0, $order->payments()->count());
    }
}
