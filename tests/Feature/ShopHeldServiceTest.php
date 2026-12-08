<?php

namespace Tests\Feature;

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
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A service the SHOP stopped is not the customer's to switch back on.
 *
 * Two things stop a service without its owner asking: metered billing, when the wallet runs dry
 * (`metered_suspended`), and a refund that kept the service but disabled it. The card's
 * «▶️ فعال‌سازی» only asked `status === 'disabled'` — the same state a customer's own «⏸» leaves —
 * so one tap undid either: a metered service came back on with `metered_suspended` still set, which
 * is exactly the set the meter skips (free, unmetered traffic until the next top-up), and a refunded
 * one came back with the money already in the wallet. «🧩 تغییر لوکیشن» did the same by another
 * road: a move rebuilds the service on the target as `active`, whatever stopped it here.
 */
class ShopHeldServiceTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 6611;

    private Tenant $tenant;

    private Location $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'held'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:HELD', 'bot_username' => 'heldbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [1], 'location_change_price' => 0],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);
    }

    /** A disabled service on one node of a two-node plan, so a move has somewhere to go. */
    private function service(array $attrs = [], array $orderAttrs = []): Account
    {
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'MAIN',
            'base_url' => 'http://main'.uniqid().'.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $here = Location::create(['tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced']);
        $this->target = Location::create(['tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'NL', 'external_ref' => '2', 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced']);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => '۱۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => 30000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$here->id => ['price_delta' => 0], $this->target->id => ['price_delta' => 0]]);

        $customer = BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
        $order = Order::create(array_merge([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id, 'type' => 'new',
            'status' => 'active', 'amount' => 30000, 'currency' => 'IRT', 'meta' => ['location_id' => $here->id],
        ], $orderAttrs));

        return Account::create(array_merge([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'location_id' => $here->id, 'external_id' => 'ali_1', 'sub_token' => 'tok'.$order->id,
            'subscription_url' => 'https://sub.test/x', 'status' => 'disabled', 'used_traffic_bytes' => 0,
            'data_limit_gb' => 10, 'expires_at' => now()->addDays(20),
        ], $attrs));
    }

    private function metered(): Account
    {
        $account = $this->service();
        $account->forceFill(['metered_suspended' => true])->save();

        return $account;
    }

    private function refunded(): Account
    {
        return $this->service([], ['status' => 'refunded', 'meta' => ['refunded' => true]]);
    }

    private function tap(string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                    'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

                            // ── 🧩 تغییر لوکیشن ──────────────────────────────────────────────────

    public function test_a_metered_suspended_service_cannot_be_moved_back_to_life(): void
    {
        $account = $this->metered();

        $body = $this->tap("svcmigrateto:{$account->id}:{$this->target->id}");

        $this->assertNull(Order::where('type', 'migrate')->first(), 'no move — it would rebuild the service as active');
        $this->assertSame('disabled', $account->fresh()->status);
        $this->assertStringContainsString('شارژ کیف پول', $body);
    }

    public function test_a_refunded_service_cannot_be_moved_back_to_life(): void
    {
        $account = $this->refunded();

        $this->tap("svcmigrateto:{$account->id}:{$this->target->id}");

        $this->assertNull(Order::where('type', 'migrate')->first());
        $this->assertSame('disabled', $account->fresh()->status);
    }

        }
