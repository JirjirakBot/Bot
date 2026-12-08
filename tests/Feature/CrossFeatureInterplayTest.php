<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\SyncPanelAccountsJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use ReflectionMethod;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Where the v1.29 features meet each other and the subsystems that predate them — the cells of the
 * interaction matrix no single feature's tests walk.
 */
class CrossFeatureInterplayTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Panel $panel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => Nutgram::fake());

        $this->tenant = Tenant::create([
            'slug' => 'x'.Str::random(5), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:X', 'bot_username' => 'xbot',
            'branding' => ['admin_ids' => [900]],
        ]);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    /** A live service with this cap and this much used, as the sync has just read it. */
    private function account(float $limitGb, int $usedBytes, ?Tenant $bot = null): Account
    {
        $bot ??= $this->tenant;
        $user = BotUser::create(['tenant_id' => $bot->id, 'telegram_id' => random_int(2000, 999999), 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $bot->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT',
        ]);

        return Account::create([
            'tenant_id' => $bot->id, 'bot_user_id' => $user->id, 'panel_id' => $this->panel->id,
            'order_id' => $order->id, 'external_id' => 'u'.$order->id, 'data_limit_gb' => $limitGb,
            'used_traffic_bytes' => $usedBytes, 'expires_at' => now()->addDays(20), 'status' => 'active',
            'last_sync_at' => now(),
        ]);
    }

    /** The sync's usage-alert step for these services (the fake panel reports a fixed 10 GB cap). */
    private function alert(Account ...$accounts): void
    {
        $step = new ReflectionMethod(SyncPanelAccountsJob::class, 'maybeAlertTraffic');
        $job = new SyncPanelAccountsJob($this->panel->id, 50);
        foreach ($accounts as $account) {
            $step->invoke($job, $account->fresh());
        }
    }

    // ── F6 sub-gigabyte plans × usage alerts ───────────────────────────────

    /**
     * A half-gigabyte service has «less than 1 GB left» from the moment it is built. The heads-up
     * fired on the first sync after purchase — «⚠️ کمتر از ۱ گیگ از حجم سرویس باقی مانده (حدود ۵۱۲
     * مگابایت)» to a customer who had not used a byte. The percentage alerts are what a small cap
     * is warned by.
     */
    public function test_a_sub_gigabyte_service_is_not_told_it_is_running_low_before_it_is_used(): void
    {
        $half = $this->account(0.5, 0);
        $one = $this->account(1.0, 10 * 1024 * 1024);

        $this->alert($half, $one);

        $this->assertSame([], $half->fresh()->meta['traffic_alerts'] ?? [], 'nothing used, nothing to warn about');
        $this->assertSame([], $one->fresh()->meta['traffic_alerts'] ?? [], '10 MB of a 1 GB cap is not «running low»');
    }

    public function test_a_small_cap_is_still_warned_by_percentage_and_a_big_one_by_the_last_gigabyte(): void
    {
        $half = $this->account(0.5, (int) (0.45 * 1073741824));   // 90% of half a gig
        $big = $this->account(50.0, (int) (49.5 * 1073741824));   // 99% — and under a gig left

        $this->alert($half, $big);

        $this->assertSame([80], $half->fresh()->meta['traffic_alerts'] ?? null);
        $this->assertContains('low1g', $big->fresh()->meta['traffic_alerts'] ?? []);
    }

    // ── F14 reseller multi-bot × the panel sync's customer notices ─────────

    /**
     * A bot the reseller deleted («🗑 حذف ربات») keeps its customers and their live services — they
     * sit on the parent's panels and the sync still reads them. What it must not keep is a voice:
     * its webhook is gone, and its token is free to be added by another shop («ربات به فروشگاه
     * دیگری متصل است» only guards bots nobody deleted). Usage notices went out through it anyway —
     * into a bot that may now be somebody else's, with buttons nothing here will ever answer.
     */
    public function test_a_deleted_reseller_bot_sends_its_old_customers_nothing(): void
    {
        $sent = [];
        BotFactory::fakeUsing(function (string $token) use (&$sent) {
            $bot = Nutgram::fake();
            $sent[$token] = $bot;

            return $bot;
        });
        TelegramSender::flushBots();

        $reseller = Reseller::create([
            'parent_tenant_id' => $this->tenant->id,
            'bot_user_id' => BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 777, 'first_name' => 'R'])->id,
            'status' => 'active', 'credit' => 100000, 'max_bots' => 3,
        ]);
        $live = $this->subBot($reseller, 'tok-live', 'live_bot');
        $gone = $this->subBot($reseller, 'tok-gone', 'gone_bot');
        $gone->forceFill(['removed_at' => now()])->save();
        $gone->syncResellerBotStatus($reseller);

        $this->alert(
            $this->account(50.0, (int) (45 * 1073741824), $live),
            $this->account(50.0, (int) (45 * 1073741824), $gone->fresh()),
        );

        $this->assertArrayHasKey('tok-live', $sent, 'a running bot still warns its customer');
        $this->assertNotEmpty($this->sentTexts($sent['tok-live']));
        $this->assertSame([], isset($sent['tok-gone']) ? $this->sentTexts($sent['tok-gone']) : [], 'a deleted bot is silent');
        $this->assertNull(TelegramSender::bot($gone->fresh()));
    }

    private function subBot(Reseller $reseller, string $token, string $username): Tenant
    {
        return Tenant::create([
            'slug' => 'r'.Str::random(6), 'name' => $username, 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $this->tenant->id, 'reseller_id' => $reseller->id, 'currency' => 'IRT',
            'bot_token' => $token, 'bot_username' => $username, 'webhook_secret' => Str::random(40),
            'branding' => ['admin_ids' => [777]],
        ]);
    }

    /** @return list<string> */
    private function sentTexts(Nutgram $bot): array
    {
        $out = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                $out[] = urldecode(TelegramRequests::raw($r['request']));
            }
        }

        return $out;
    }

    // ── F14 per-bot disable × the mini app ─────────────────────────────────

    /**
     * «⛔ غیرفعال‌سازی ربات» takes the bot's webhook dark — but the bot's menu button still opens its
     * mini app, which signs in with the same token and never asked whether the bot was running. So
     * a bot the parent admin switched off (or the reseller paused, or deleted) went on selling from
     * the wallet on the parent's panels, and billing the reseller for it.
     */
    public function test_a_switched_off_reseller_bot_sells_nothing_through_its_mini_app(): void
    {
        $location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => 'DE',
            'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'P', 'duration_days' => 30,
            'data_limit_gb' => 10, 'protocols' => ['vless'], 'price_retail' => 1000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);

        $reseller = Reseller::create([
            'parent_tenant_id' => $this->tenant->id,
            'bot_user_id' => BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 777, 'first_name' => 'R'])->id,
            'status' => 'active', 'credit' => 100000, 'max_bots' => 3,
        ]);
        $bot = $this->subBot($reseller, 'tok-sub', 'sub_bot');
        $customer = BotUser::create(['tenant_id' => $bot->id, 'telegram_id' => 4242, 'first_name' => 'C']);
        $customer->forceFill(['wallet_balance' => 50000])->save();
        $bot->forceFill(['admin_disabled_at' => now()])->save();
        $bot->syncResellerBotStatus($reseller);
        $this->assertSame('suspended', $bot->fresh()->status);

        $buy = fn () => $this->postJson('/app/'.$bot->slug.'/api/buy', [
            'initData' => $this->initData($bot->fresh(), 4242), 'plan' => $plan->id, 'panel' => $this->panel->id,
        ]);

        $buy()->assertStatus(403)->assertJson(['code' => 'inactive']);
        $this->postJson('/app/'.$bot->slug.'/api/me', ['initData' => $this->initData($bot->fresh(), 4242)])
            ->assertStatus(403)->assertJson(['code' => 'inactive', 'error' => 'این فروشگاه در حال حاضر فعال نیست.']);
        $this->assertSame(0, Order::where('tenant_id', $bot->id)->count(), 'no sale on a bot that is off');
        $this->assertSame(50000, (int) $customer->fresh()->wallet_balance);

        // Switched back on, the same request goes through.
        $bot->forceFill(['admin_disabled_at' => null])->save();
        $bot->syncResellerBotStatus($reseller);
        $this->assertSame(200, $this->postJson('/app/'.$bot->slug.'/api/me', ['initData' => $this->initData($bot->fresh(), 4242)])->status());
    }

    private function initData(Tenant $tenant, int $telegramId): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', (string) $tenant->bot_token, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    // ── the mini app × every refusal the new features answer with ──────────

    /**
     * A refusal is only worth writing if it reaches the customer. The page's api() helper put its
     * catch AFTER the reject, so it caught the server's own answer too: every 4xx the mini app ever
     * returned — «insufficient» (which is meant to send the customer to top up), «no_user», and each
     * Persian reason (a gift product out of stock, a card kept for trusted customers, sales closed,
     * a shop that is off) — arrived as the one word «خطا».
     */
    public function test_the_mini_app_client_passes_the_servers_refusal_through(): void
    {
        $app = (string) file_get_contents(resource_path('js/miniapp-v2/app.js'));
        $buy = (string) file_get_contents(resource_path('js/miniapp-v2/flow-buy.js'));

        // The body reaches the caller as the rejection — after the shared refusals (phone lock, auth, a closed shop) looked at it.
        $this->assertStringNotContainsString('.then(j=>Promise.reject(j)).catch(', str_replace(' ', '', $app), 'a catch after the reject swallows the body');
        $this->assertMatchesRegularExpression('/j\.status = r\.status;\s*if \(!opts\.raw\) JK\.shared\(j\);\s*return Promise\.reject\(j\);/', $app);
        $this->assertStringContainsString("j.code === 'inactive'", $app, 'a switched-off shop is said as such');
        $this->assertStringContainsString("j.code === 'phone'", $app);
        // The checkout acts on the refusal it was given — «insufficient» opens the shortfall instead of a generic «خطا».
        $this->assertStringContainsString("e.code === 'insufficient'", $buy);
        $this->assertStringContainsString("e.code === 'price_changed'", $buy);
        $this->assertStringContainsString('fmt.text(e.error)', $buy, "the server's own sentence is what the customer reads");
    }
}
