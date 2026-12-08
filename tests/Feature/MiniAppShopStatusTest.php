<?php

namespace Tests\Feature;

use App\Models\BotUser;
use App\Models\Category;
use App\Models\GiftCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * The mini app of a shop that is not running.
 *
 * The webhook refuses every update for a tenant whose status is not `active`, so the BOT of a
 * suspended shop is silent. The mini app is reached by URL and signed with the same bot token, and it
 * never asked: a reseller bot its parent admin switched off («⛔ غیرفعال»), one its reseller paused or
 * deleted, and a shop the operator suspended all went on selling, redeeming gift codes and answering
 * `me` from a page somebody still had open. Every one of those switches works by setting that status
 * (Tenant::syncResellerBotStatus), so the app has to read it too.
 */
class MiniAppShopStatusTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:SUB_TOKEN';

    private Tenant $parent;

    private Tenant $sub;

    private Reseller $reseller;

    private Plan $plan;

    private BotUser $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->parent = Tenant::create([
            'slug' => 'par', 'name' => 'Parent', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:PARENT', 'bot_username' => 'parbot',
        ]);
        $panel = Panel::create([
            'tenant_id' => $this->parent->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $this->parent->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->parent->id, 'name' => '1m', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->parent->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'price_reseller' => 120000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);
        GiftCode::create(['tenant_id' => $this->parent->id, 'code' => 'FREE50', 'amount' => 50000, 'max_uses' => 10, 'is_active' => true]);

        $owner = BotUser::create(['tenant_id' => $this->parent->id, 'telegram_id' => 8001]);
        $this->reseller = Reseller::create([
            'parent_tenant_id' => $this->parent->id, 'bot_user_id' => $owner->id,
            'status' => 'active', 'credit' => 900000, 'discount_percent' => 0, 'max_bots' => 3,
        ]);
        $this->sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'parent_tenant_id' => $this->parent->id,
            'reseller_id' => $this->reseller->id, 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => self::TOKEN, 'bot_username' => 'subbot',
        ]);
        $this->reseller->update(['tenant_id' => $this->sub->id]);

        $buyer = BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 8100]);
        app(WalletService::class)->credit($buyer, 1000000, 'topup', 'seed');
        $this->buyer = $buyer->fresh();
    }

    private function initData(BotUser $user, string $token = self::TOKEN): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', $token, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    private function hit(string $path, array $body = [])
    {
        return $this->postJson("/app/{$this->sub->slug}/api/{$path}", array_merge(['initData' => $this->initData($this->buyer)], $body));
    }

    /** @return array<string, callable(self):void> */
    public static function stoppedStates(): array
    {
        return [
            'switched off by the parent admin' => [fn (self $t) => $t->stop(['admin_disabled_at' => now()])],
            'paused by the reseller' => [fn (self $t) => $t->stop(['reseller_paused_at' => now()])],
            'deleted by the reseller' => [fn (self $t) => $t->stop(['removed_at' => now()])],
            'the whole reseller suspended' => [function (self $t) {
                $t->reseller->update(['status' => 'suspended']);
                $t->reseller->syncBotStatuses();
            }],
            'suspended by the platform' => [fn (self $t) => $t->sub->forceFill(['status' => 'suspended', 'suspended_by' => 'platform'])->save()],
        ];
    }

    public function stop(array $switch): void
    {
        $this->sub->forceFill($switch)->save();
        $this->sub->syncResellerBotStatus($this->reseller->fresh());
    }

    public function test_a_running_shop_answers(): void
    {
        $this->hit('me')->assertOk();
        $this->hit('wallet', ['op' => 'gift', 'code' => 'FREE50'])->assertOk();
        $this->assertSame(1050000, (int) $this->buyer->fresh()->wallet_balance);
    }

    #[DataProvider('stoppedStates')]
    public function test_a_stopped_shop_answers_nothing(callable $stopIt): void
    {
        $stopIt($this);
        $this->assertNotSame('active', $this->sub->fresh()->status, 'the fixture stopped the bot');

        $this->hit('me')->assertStatus(403)->assertJson(['error' => 'این فروشگاه در حال حاضر فعال نیست.']);
        $this->hit('catalog')->assertStatus(403);
        $this->hit('buy', ['plan' => $this->plan->id, 'panel' => 0])->assertStatus(403);
        $this->hit('topup', ['amount' => 100000])->assertStatus(403);
        $this->hit('wallet', ['op' => 'gift', 'code' => 'FREE50'])->assertStatus(403);
        $this->get("/app/{$this->sub->slug}")->assertNotFound();

        $this->assertSame(1000000, (int) $this->buyer->fresh()->wallet_balance, 'no gift credited, nothing charged');
        $this->assertSame(0, Order::where('tenant_id', $this->sub->id)->count(), 'no order written');
    }

    /**
     * The PARENT seller stopped (suspended by the operator for not paying, or removed). Nothing writes
     * that onto the sub-bot's row — its own status still says `active` — so the app asking only
     * isActive() kept selling the suspended seller's servers from the reseller's page, which is
     * exactly what the webhook's isOperational() check exists to refuse.
     */
    public function test_a_reseller_bot_whose_parent_is_suspended_answers_nothing(): void
    {
        $this->parent->forceFill(['status' => 'suspended', 'suspended_by' => 'platform'])->save();
        $this->assertSame('active', $this->sub->fresh()->status, 'the sub-bot row itself is untouched');

        $this->hit('me')->assertStatus(403)->assertJson(['error' => 'این فروشگاه در حال حاضر فعال نیست.']);
        $this->hit('buy', ['plan' => $this->plan->id, 'panel' => 0])->assertStatus(403);
        $this->hit('wallet', ['op' => 'gift', 'code' => 'FREE50'])->assertStatus(403);
        $this->get("/app/{$this->sub->slug}")->assertNotFound();

        $this->assertSame(1000000, (int) $this->buyer->fresh()->wallet_balance, 'no gift credited, nothing charged');
        $this->assertSame(0, Order::where('tenant_id', $this->sub->id)->count(), 'no order written');
    }

    public function test_the_parent_shop_keeps_working_while_one_reseller_bot_is_off(): void
    {
        $this->stop(['admin_disabled_at' => now()]);
        $customer = BotUser::create(['tenant_id' => $this->parent->id, 'telegram_id' => 9100]);

        $this->postJson('/app/par/api/me', ['initData' => $this->initData($customer, '1:PARENT')])->assertOk();
    }
}
