<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Work a reseller's sub-bot does in production, run inside the SUB-BOT's tenant context.
 *
 * A reseller sub-bot's webhook runs inside its own tenant, and several of the rows it needs belong
 * elsewhere: the reseller's own person is a customer of the PARENT (they signed up there), and a
 * supplier product's quote is the parent's, priced on the parent's supplier. A read of those under
 * the sub-bot's context sees nothing unless it crosses the scope on purpose. These tests drive the
 * code paths the sub-bot's handlers reach, in the context those handlers run in — which the suite
 * never did, so each of these passed while the sub-bot got nothing.
 */
class ResellerSubBotContextTest extends TestCase
{
    use RefreshDatabase;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    public function test_a_reseller_whose_sub_bot_sale_suspends_them_is_told_and_loses_the_reseller_role(): void
    {
        // A sale paid inside the sub-bot — its wallet, or its admin approving a card receipt — runs
        // markPaid() in the sub-bot's context. The reseller's person is the PARENT's BotUser, so
        // `$reseller->botUser` came back null there: no «فروشگاه شما موقتاً تعلیق شد», and a
        // suspended reseller kept the `reseller` role on the parent's shop.
        ['parent' => $parent, 'sub' => $sub, 'owner' => $owner, 'plan' => $plan] = $this->world(credit: 1000);
        $customer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 8821]);

        Bus::fake(); // the sale itself has nothing to provision on; only the charge matters here
        TenantContext::for($sub, function () use ($customer, $plan) {
            $order = app(OrderService::class)->createNew($customer, $plan);
            app(OrderService::class)->markPaid($order);
        });

        $reseller = Reseller::where('tenant_id', $sub->id)->firstOrFail();
        $this->assertSame('suspended', $reseller->status);
        $this->assertStringContainsString('فروشگاه شما موقتاً تعلیق شد', $this->sentTo((int) $owner->telegram_id));
        $this->assertSame('customer', $owner->fresh()->role, 'the suspended reseller is a customer again');
    }

    public function test_a_reseller_whose_sub_bot_sale_runs_into_debt_is_warned(): void
    {
        ['sub' => $sub, 'owner' => $owner, 'plan' => $plan] = $this->world(credit: 1000, tier: 'advanced', ceiling: 10_000_000);
        $customer = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 8822]);

        Bus::fake();
        TenantContext::for($sub, function () use ($customer, $plan) {
            $order = app(OrderService::class)->createNew($customer, $plan);
            app(OrderService::class)->markPaid($order);
        });

        $this->assertLessThan(0, (int) Reseller::where('tenant_id', $sub->id)->firstOrFail()->credit, 'precondition: in debt');
        $this->assertStringContainsString('اعتبار نمایندگی شما منفی شد', $this->sentTo((int) $owner->telegram_id));
    }

            /** @return array{parent: Tenant, sub: Tenant, owner: BotUser, plan: Plan} */
    private function world(int $credit, string $tier = 'normal', int $ceiling = 0): array
    {
        $parent = Tenant::create([
            'slug' => 'par', 'name' => 'Parent', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PAR', 'bot_username' => 'parbot',
            'branding' => ['name' => 'مادر', 'admin_ids' => [8801]],
        ]);
        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'parent_tenant_id' => $parent->id,
            'currency' => 'IRT', 'bot_token' => '2:SUB', 'bot_username' => 'subbot',
            'branding' => ['name' => 'نماینده', 'admin_ids' => [8802]],
        ]);
        // The reseller's person signed up in the PARENT's bot, which is where this row lives.
        $owner = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 8802, 'first_name' => 'Res', 'role' => 'reseller']);
        Reseller::create([
            'parent_tenant_id' => $parent->id, 'tenant_id' => $sub->id, 'bot_user_id' => $owner->id,
            'status' => 'active', 'tier' => $tier, 'discount_percent' => 0, 'credit' => $credit, 'credit_ceiling' => $ceiling,
        ]);
        $category = Category::create(['tenant_id' => $parent->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $parent->id, 'category_id' => $category->id, 'name' => 'P',
            'duration_days' => 30, 'data_limit_gb' => 10, 'price_retail' => 200000,
            'visibility' => 'public', 'is_active' => true,
        ]);

        return ['parent' => $parent, 'sub' => $sub, 'owner' => $owner, 'plan' => $plan];
    }

        /** Every text the fake bot sent to one chat. */
    private function sentTo(int $chatId): string
    {
        $out = '';
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (! isset($r['request'])) {
                continue;
            }
            $params = TelegramRequests::decode($r['request']) ?: [];
            if ((int) ($params['chat_id'] ?? 0) === $chatId) {
                $out .= ($params['text'] ?? '')."\n";
            }
        }

        return $out;
    }
}
