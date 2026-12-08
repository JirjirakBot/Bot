<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\ResellerCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A product a reseller hid in their sub-bot (ResellerCatalog) must be unsellable on EVERY surface that
 * can start a sale, not only the ones that draw the list: ids arrive in callback data and request
 * bodies, which live on somebody's phone for ever.
 */
class ResellerHiddenPlanSaleTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '2:HIDDEN_SUB';

    private const CUSTOMER = 8402;

    private Tenant $shop;

    private Tenant $sub;

    private BotUser $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        $this->shop = Tenant::create([
            'slug' => 'hp-shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:HPS', 'bot_username' => 'hpshopbot', 'branding' => ['name' => 'Shop', 'admin_ids' => [8400]],
            'switches' => ['bot' => true, 'sales' => true, 'virtual_services' => true],
        ]);
        $holder = BotUser::create(['tenant_id' => $this->shop->id, 'telegram_id' => 8401, 'first_name' => 'R']);
        $this->sub = Tenant::create([
            'slug' => 'hp-sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->shop->id, 'bot_token' => self::TOKEN, 'bot_username' => 'hpsubbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [8401]],
            'switches' => ['bot' => true, 'sales' => true, 'virtual_services' => true],
        ]);
        Reseller::create(['bot_user_id' => $holder->id, 'parent_tenant_id' => $this->shop->id, 'tenant_id' => $this->sub->id, 'tier' => 'normal', 'credit' => 0, 'status' => 'active']);
        $this->customer = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function vpnPlan(string $name): Plan
    {
        $panel = Panel::create(['tenant_id' => $this->shop->id, 'type' => '3x-ui', 'name' => 'DE'.$name, 'base_url' => 'http://de'.$name.'.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);
        $node = Location::create(['tenant_id' => $this->shop->id, 'panel_id' => $panel->id, 'name' => 'N'.$name, 'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced']);
        $category = Category::firstOrCreate(['tenant_id' => $this->shop->id, 'name' => 'c'], ['is_visible' => true, 'sort_order' => 0]);
        $plan = Plan::create([
            'tenant_id' => $this->shop->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$node->id => ['price_delta' => 0]]);

        return $plan;
    }

        private function hide(Plan $plan): void
    {
        ResellerCatalog::setHidden($this->sub, (int) $plan->id, true);
        $this->sub->refresh();
    }

    private function dispatch(array $payload, ?callable $extra = null): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->sub->fresh());
        $extra && $extra($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(string $data, ?callable $extra = null): string
    {
        $from = ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'];

        return $this->dispatch(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data, 'from' => $from,
            'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => self::CUSTOMER, 'type' => 'private'], 'from' => $from],
        ]], $extra);
    }

    private function initData(BotUser $user): string
    {
        $params = ['auth_date' => (string) time(), 'query_id' => 'AAts', 'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'T'])];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', self::TOKEN, 'WebAppData', true));

        return http_build_query($params);
    }

    public function test_the_mini_app_refuses_to_buy_a_plan_the_reseller_hid(): void
    {
        $hidden = $this->vpnPlan('Hidden');
        $shown = $this->vpnPlan('Shown');
        $this->hide($hidden);
        $this->customer->forceFill(['wallet_balance' => 5_000_000])->save();
        $buy = fn (Plan $p) => $this->postJson('/app/hp-sub/api/buy', ['initData' => $this->initData($this->customer), 'plan' => $p->id]);

        $buy($hidden)->assertStatus(422)->assertJson(['error' => 'این پلن در دسترس نیست.']);
        $this->assertSame(0, Order::where('tenant_id', $this->sub->id)->where('plan_id', $hidden->id)->count());
        $this->assertSame(5_000_000, (int) $this->customer->fresh()->wallet_balance, 'nothing was debited');

        // The same call for the plan the reseller kept is not stopped by THIS guard.
        $this->assertNotSame('این پلن در دسترس نیست.', $buy($shown)->json('error'));
    }

            }
