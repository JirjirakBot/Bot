<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Renewing a service that came from somewhere else.
 *
 * A shop that moves in brings services this bot never sold: «انتقال از ربات قبلی» writes them from
 * the other bot's export, and «افزودن سرویس قبلی» adopts whatever a customer pastes. Neither knows
 * which of THIS shop's plans the thing was sold on, so both leave the order behind it with no plan —
 * and a renewal is a plan, so every one of them answered «پلن این سرویس یافت نشد» and stopped.
 *
 * On the shop this was found in that was 947 of 2 238 services — 697 of them live. The seller's own
 * migration had made most of their shop unrenewable, and the message named a thing the customer has
 * never heard of, so there was not even a support answer to give.
 *
 * The tests below are the way out and its edges: pick a plan once, off that service's own server,
 * and have the choice stick the moment a renewal is actually paid for.
 */
class MigratedServiceRenewTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 7311;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    public function test_a_migrated_service_is_asked_which_plan_instead_of_being_refused(): void
    {
        ['tenant' => $tenant, 'account' => $account, 'plan' => $plan] = $this->shop();

        $out = $this->tap($tenant, "svcrenew:{$account->id}");

        $this->assertStringNotContainsString('پلن این سرویس یافت نشد', $out, 'a migrated service must not dead-end');
        $this->assertStringContainsString("svcrenewp:{$account->id}:{$plan->id}", $out, 'the chooser must offer the plan sold on this service\'s panel');
        // Nothing is bought by looking.
        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    public function test_picking_a_plan_invoices_the_renewal_for_that_service(): void
    {
        ['tenant' => $tenant, 'account' => $account, 'plan' => $plan] = $this->shop();

        $out = $this->tap($tenant, "svcrenewp:{$account->id}:{$plan->id}");

        // What is left on the service is said before the customer pays to extend it.
        $this->assertStringContainsString('📦 باقی‌مانده', $out);

        $order = Order::where('type', 'renew')->firstOrFail();
        $this->assertSame('pending', $order->status);
        $this->assertSame($plan->id, $order->plan_id);
        $this->assertSame($account->id, (int) $order->meta['account_id']);
        // The location the service already sits on, so the surcharge it was priced with carries over.
        $this->assertSame((int) $account->location_id, (int) $order->meta['location_id']);
        $this->assertSame(90000, (int) $order->amount);
    }

    public function test_a_plan_from_another_server_cannot_be_renewed_onto_this_one(): void
    {
        ['tenant' => $tenant, 'account' => $account] = $this->shop();

        // A second server with its own product. Renewing extends the account that is already on the
        // FIRST one, so this plan describes a service it cannot become.
        $other = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P2',
            'base_url' => 'http://p2.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $otherLoc = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $other->id, 'name' => 'NL',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $elsewhere = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => Category::where('tenant_id', $tenant->id)->value('id'),
            'name' => 'NL-50', 'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 50000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $elsewhere->locations()->syncWithoutDetaching([$otherLoc->id => ['price_delta' => 0]]);

        $out = $this->tap($tenant, "svcrenewp:{$account->id}:{$elsewhere->id}");

        $this->assertStringContainsString('این پلن برای این سرویس در دسترس نیست', $out);
        $this->assertSame(0, Order::where('type', 'renew')->count(), 'a refused plan must not mint an order');
        // …and it is not on the chooser either.
        $this->assertStringNotContainsString("svcrenewp:{$account->id}:{$elsewhere->id}", $this->tap($tenant, "svcrenew:{$account->id}"));
    }

    public function test_a_switched_off_plan_stops_being_renewable_through_a_button_still_on_the_phone(): void
    {
        ['tenant' => $tenant, 'account' => $account, 'plan' => $plan] = $this->shop();

        $plan->forceFill(['is_active' => false])->save();

        $out = $this->tap($tenant, "svcrenewp:{$account->id}:{$plan->id}");

        $this->assertStringContainsString('این پلن برای این سرویس در دسترس نیست', $out);
        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    public function test_the_chosen_plan_sticks_to_the_service_once_the_renewal_is_paid(): void
    {
        ['tenant' => $tenant, 'account' => $account, 'plan' => $plan] = $this->shop();

        $renewal = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 90000,
            'meta' => ['account_id' => $account->id],
        ]);

        app(ProvisioningService::class)->renew($renewal);
        $renewal->update(['status' => 'active']);   // what the job does next; a `paid` one still blocks a second renewal

        $this->assertSame($plan->id, $account->fresh()->order->plan_id, 'the service must learn its plan from the renewal it was paid on');

        // Which is the whole point: the NEXT renewal is one tap, no chooser.
        $out = $this->tap($tenant, "svcrenew:{$account->id}");
        $this->assertStringNotContainsString("svcrenewp:{$account->id}", $out);
        $this->assertStringContainsString('روش پرداخت را انتخاب کنید', $out);
    }

    public function test_a_pool_sold_config_is_still_told_it_has_no_panel_to_renew_on(): void
    {
        ['tenant' => $tenant, 'account' => $account] = $this->shop();

        // A pool («کانفیگ آماده») service belongs to no panel.
        $account->forceFill(['panel_id' => null])->save();

        $out = $this->tap($tenant, "svcrenew:{$account->id}");

        $this->assertStringContainsString('انبار محصولات آماده', $out, 'the no-panel notice must render, not raise');
        $this->assertSame(0, Order::where('type', 'renew')->count());
    }

    public function test_a_service_the_panel_has_lost_is_not_sold_a_renewal(): void
    {
        ['tenant' => $tenant, 'account' => $account, 'plan' => $plan] = $this->shop();

        // What the sync writes after three consecutive passes could not find it on the panel — the
        // commonest shape of a migration that mapped a server slightly wrong.
        $account->forceFill(['missing_strikes' => Account::VANISHED_STRIKES])->save();

        $this->assertStringContainsString('روی سرور پیدا نمی‌شود', $this->tap($tenant, "svcrenew:{$account->id}"));
        // And not through the chooser's own button either.
        $this->assertStringContainsString('روی سرور پیدا نمی‌شود', $this->tap($tenant, "svcrenewp:{$account->id}:{$plan->id}"));
        $this->assertSame(0, Order::where('type', 'renew')->count(), 'a renewal that cannot land must not be charged for');
    }

    /**
     * A shop with one server, one plan on it, and one migrated service that has no plan behind it.
     *
     * @return array{tenant:Tenant,account:Account,plan:Plan}
     */
    private function shop(): array
    {
        $tenant = Tenant::create([
            'slug' => 'moved-in', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:MOVED', 'bot_username' => 'movedbot',
            'branding' => ['admin_ids' => [999]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 90000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        $user = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali', 'wallet_balance' => 0,
        ]);
        // What ShopImport writes: an order with the price they paid the OTHER shop and no plan.
        $sold = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => null,
            'type' => 'new', 'status' => 'active', 'amount' => 125000,
            'meta' => ['wizwiz' => ['service' => '8183']],
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'location_id' => $location->id, 'order_id' => $sold->id,
            'external_id' => 'shop-25137', 'data_limit_gb' => 100.0, 'used_traffic_bytes' => 0,
            'status' => 'active', 'expires_at' => now()->addDays(3),
            'meta' => ['wizwiz' => ['service' => '8183']],
        ]);

        return ['tenant' => $tenant, 'account' => $account, 'plan' => $plan];
    }

    /** One tap of one inline button, and everything the bot sent back. */
    private function tap(Tenant $tenant, string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        BotFactory::normalizeOutgoing($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                    'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= TelegramRequests::raw($call['request'])."\n";
            }
        }

        return $out;
    }
}
