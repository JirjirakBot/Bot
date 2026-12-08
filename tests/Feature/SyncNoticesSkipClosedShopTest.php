<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\SyncPanelAccountsJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * The panel sync keeps a suspended reseller bot's figures current — and stops talking through it.
 *
 * SyncPanelAccountsJob is gated on the PANEL's shop, which is the seller. The customers on that
 * panel include those of the seller's reseller bots, and a reseller bot the seller suspended (or one
 * the operator closed) still has a working token: its 80/95/100% warnings, «کمتر از ۱ گیگ» and
 * «▶️ سرویس با اولین اتصال فعال شد» went on going out under the closed shop's name, with «تمدید»
 * and «افزایش حجم» buttons that land on a bot that refuses every tap. Every other sweep asks
 * Tenant::isOperational() of the shop it speaks for; these two did not.
 */
class SyncNoticesSkipClosedShopTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, Nutgram> */
    private array $bots = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $this->bots = [];
        BotFactory::fakeUsing(fn (string $token) => $this->bots[$token] = Nutgram::fake());
        TelegramSender::flushBots();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function sends(string $token): int
    {
        $bot = $this->bots[$token] ?? null;
        if (! $bot) {
            return 0;
        }

        return count(array_filter(
            $bot->getRequestHistory(),
            fn ($r) => isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage'),
        ));
    }

    /** @return array{sub:Tenant,account:Account} */
    private function subBotService(string $subStatus): array
    {
        $shop = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '111:SHOP',
        ]);
        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => $subStatus,
            'parent_tenant_id' => $shop->id, 'currency' => 'IRT', 'bot_token' => '222:SUB',
        ]);
        $panel = Panel::create([
            'tenant_id' => $shop->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $user = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 4242]);
        $order = Order::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $user->id, 'plan_id' => null,
            'type' => 'new', 'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $account = Account::create([
            'tenant_id' => $sub->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'acc-1', 'status' => 'active', 'expires_at' => now()->addDays(20),
            'data_limit_gb' => 10, 'used_traffic_bytes' => (int) (8.5 * 1073741824),
        ]);

        return ['sub' => $sub, 'account' => $account];
    }

    private function alert(Account $account): void
    {
        (new ReflectionMethod(SyncPanelAccountsJob::class, 'maybeAlertTraffic'))
            ->invoke(new SyncPanelAccountsJob($account->panel_id), $account->fresh(['tenant']));
    }

    private function started(Account $account): void
    {
        (new ReflectionMethod(SyncPanelAccountsJob::class, 'notifyStarted'))
            ->invoke(new SyncPanelAccountsJob($account->panel_id), $account->fresh(['tenant']));
    }

    public function test_no_usage_warning_goes_out_through_a_suspended_reseller_bot(): void
    {
        ['account' => $account] = $this->subBotService('suspended');

        $this->alert($account);

        $this->assertSame(0, $this->sends('222:SUB'), 'a closed shop does not warn its customers');
        // …and the threshold is not burnt: reopened, the shop's customer is still told.
        $this->assertSame([], $account->fresh()->meta['traffic_alerts'] ?? []);
    }

    public function test_no_started_notice_goes_out_through_a_suspended_reseller_bot(): void
    {
        ['account' => $account] = $this->subBotService('suspended');

        $this->started($account);

        $this->assertSame(0, $this->sends('222:SUB'));
    }

                private function sharing(Account $account): bool
    {
        return (new ReflectionMethod(SyncPanelAccountsJob::class, 'reportSharing'))->invoke(
            new SyncPanelAccountsJob($account->panel_id),
            $account->fresh(['tenant']),
            ['sharing' => true, 'reasons' => ['x'], 'peak_ips' => 3, 'peak_gbpd' => null, 'samples' => 3],
            ['notify_customer' => true, 'notify_admin' => false],
        );
    }
}
