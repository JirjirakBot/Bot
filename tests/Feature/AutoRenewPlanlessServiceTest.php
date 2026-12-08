<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Console\Commands\AutoRenewCommand;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\WalletService;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * Auto-renew on a service with no plan behind it says so, instead of letting it lapse in silence.
 *
 * Everything «انتقال از ربات قبلی» imported and every config adopted with «افزودن سرویس قبلی» has no
 * plan until the customer renews it once by hand and picks one (InvoiceScreen::askRenewPlan). The
 * toggle let such a service be switched on — «مبلغ تمدید هنگام سررسید محاسبه می‌شود؛ کیف پولتان را
 * شارژ نگه دارید» — and the hourly run then skipped it on `! $plan` without a word: a customer who did
 * exactly what they were told, a full wallet, and a service that expired.
 */
class AutoRenewPlanlessServiceTest extends TestCase
{
    use RefreshDatabase;

    private ?Nutgram $bot = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => $this->bot ??= Nutgram::fake());
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function sent(): int
    {
        return count(array_filter(
            $this->bot?->getRequestHistory() ?? [],
            fn ($r) => isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage'),
        ));
    }

    /** @return array{user:BotUser,account:Account} */
    private function migratedService(): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123456:TEST',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242]);
        app(WalletService::class)->credit($user, 500000, 'topup', 'seed');
        $imported = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => null,
            'type' => 'new', 'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => ['imported' => true],
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $imported->id, 'external_id' => 'old-1', 'status' => 'active',
            'expires_at' => now()->addHours(5), 'data_limit_gb' => 50, 'meta' => ['auto_renew' => true],
        ]);

        return ['user' => $user, 'account' => $account];
    }

    public function test_a_planless_service_is_told_once_instead_of_skipped_in_silence(): void
    {
        ['user' => $user] = $this->migratedService();

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(1, $this->sent(), 'told once per period, not every hour');
        $this->assertSame(0, Order::where('type', 'renew')->count(), 'nothing to charge on');
        $this->assertSame(500000, (int) $user->fresh()->wallet_balance);
    }

    public function test_the_next_period_is_told_again(): void
    {
        ['account' => $account] = $this->migratedService();

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $account->fresh()->update(['expires_at' => now()->addDays(30)->addHours(5)]);
        $this->travel(30)->days();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(2, $this->sent());
    }
}
