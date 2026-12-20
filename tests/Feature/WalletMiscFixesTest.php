<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Http\Middleware\TelegramWebAppAuth;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\WalletService;
use App\Support\TelegramSender;
use App\Support\TransferLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\WalksBot;
use Tests\TestCase;

/** Wallet transfers, resumed mass wallet jobs and the auto-renew gates. */
class WalletMiscFixesTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 900;

    private const CUSTOMER = 7001;

    private const FRIEND = 7002;

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'wal', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:WALLET', 'bot_username' => 'walbot', 'switches' => [],
            'branding' => ['name' => 'فروشگاه', 'admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'O']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C', 'username' => 'cust'])
            ->forceFill(['wallet_balance' => 2_000_000, 'phone' => '+989121234567', 'phone_verified_at' => now()])->save();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::FRIEND, 'first_name' => 'F', 'username' => 'friend']);

        return $tenant->fresh();
    }

    private function person(Tenant $tenant, int $telegramId = self::CUSTOMER): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $telegramId)->firstOrFail();
    }

    public function test_wallet_transfer_accepts_persian_digits_for_recipient_id_and_preserves_balances(): void
    {
        $tenant = $this->shop();
        TransferLimits::save($tenant, ['enabled' => true]);
        $sender = $this->person($tenant, self::CUSTOMER);
        $friend = $this->person($tenant, self::FRIEND);

        $this->tap($tenant, 'wallet:transfer', self::CUSTOMER);
        $this->say($tenant, '۷۰۰۲', self::CUSTOMER);
        $this->assertSame("transferamt:{$friend->id}", $this->person($tenant, self::CUSTOMER)->meta['awaiting'] ?? null);

        app(WalletService::class)->transfer($sender->fresh(), $friend->fresh(), 300_000);
        app(WalletService::class)->transfer($friend->fresh(), $sender->fresh(), 100_000);

        $this->assertSame(1_800_000, (int) $sender->fresh()->wallet_balance);
        $this->assertSame(200_000, (int) $friend->fresh()->wallet_balance);
    }

    public function test_auto_renew_respects_payment_wallet_switch_and_hidden_rails(): void
    {
        $tenant = $this->shop();
        $user = $this->person($tenant);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'name' => 'P', 'type' => 'marzban',
            'base_url' => 'http://panel.example.com', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id,
            'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '1M',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100_000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100_000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'usr_1', 'status' => 'active',
            'expires_at' => now()->addHours(2),
            'meta' => ['auto_renew' => false],
        ]);

        // 1) Turning auto-renew ON is refused when payment_wallet switch is disabled.
        $tenant->update(['switches' => array_merge($tenant->switches ?? [], ['payment_wallet' => false])]);
        $this->tap($tenant->fresh(), "svcar:{$account->id}", self::CUSTOMER);
        $this->assertFalse((bool) ($account->fresh()->meta['auto_renew'] ?? false));

        // MiniApp toggle also refuses when payment_wallet is off.
        $this->withoutMiddleware([TelegramWebAppAuth::class]);
        $this->postJson("/app/{$tenant->slug}/api/service", [
            'initData' => $this->initDataFor($tenant->fresh(), $user),
            'id' => $account->id,
            'op' => 'autorenew',
        ])->assertStatus(422);

        // 2) Turning it ON while allowed, then hiding wallet for user -> AutoRenewCommand must NOT debit.
        $tenant->update(['switches' => array_merge($tenant->fresh()->switches ?? [], ['payment_wallet' => true])]);
        $account->stampMeta(['auto_renew' => true]);
        $user->forceFill(['meta' => array_merge($user->meta ?? [], ['hidden_rails' => ['wallet']])])->save();

        BotFactory::fakeUsing(fn () => Nutgram::fake());
        $this->artisan('bot:auto-renew')->assertExitCode(0);

        $this->assertSame(2_000_000, (int) $user->fresh()->wallet_balance);
        $this->assertTrue((bool) ($account->fresh()->meta['auto_renew_blocked'] ?? false));
    }

    private function initDataFor(Tenant $tenant, BotUser $user): string
    {
        $userPayload = json_encode(['id' => $user->telegram_id, 'first_name' => $user->first_name]);
        $params = [
            'auth_date' => (string) time(),
            'user' => $userPayload,
        ];
        ksort($params);
        $checkString = collect($params)->map(fn ($v, $k) => "{$k}={$v}")->implode("\n");
        $secret = hash_hmac('sha256', (string) $tenant->bot_token, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', $checkString, $secret);

        return http_build_query($params);
    }
}
