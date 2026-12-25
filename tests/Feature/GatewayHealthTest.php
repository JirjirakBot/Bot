<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Payments\PaymentManager;
use App\Support\GatewayHealth;
use App\Support\PaymentKeyboard;
use App\Support\TelegramSender;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/** An online rail our server cannot reach is hidden from customers; its shops hear once each way. */
class GatewayHealthTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 930;

    /** Flipped by the tests; read by the ONE Http::fake closure (Http::fake stacks, so never fake twice). */
    private bool $plisioUp = true;

    private ?Nutgram $sender = null;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        PlatformSetting::put('usd_irt_rate', '60000');
        PlatformSetting::put('usd_irt_rate_at', now()->toIso8601String());
        $this->sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sender);
        TelegramSender::flushBots();
        Http::fake(function ($request) {
            $url = (string) $request->url();
            if (str_contains($url, 'plisio.net')) {
                if (! $this->plisioUp) {
                    throw new ConnectionException('cURL error 28: Operation timed out');
                }

                return Http::response(['status' => 'error'], 401); // keyless → 401 still means reachable
            }

            return Http::response('ok', 200);
        });
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function sweep(int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->artisan('bot:gateway-health')->assertSuccessful();
        }
    }

    private function shop(array $config, array $switches = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "gh{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:G{$n}", 'bot_username' => "ghbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'payment_config' => $config, 'switches' => $switches,
        ]);
        TenantContext::for($tenant, fn () => BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']));

        return $tenant;
    }

    private function bothRails(array $switches = []): Tenant
    {
        return $this->shop(['plisio' => ['api_key' => 'pk'], 'nowpay' => ['api_key' => 'nk']], $switches + ['payment_plisio' => true, 'payment_nowpay' => true]);
    }

    private function keyboard(Tenant $tenant): string
    {
        return TenantContext::for($tenant, function () use ($tenant) {
            $user = BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => 777], ['first_name' => 'C']);
            $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'pending', 'amount' => 600000]);

            // The top level and every group behind it: rails are grouped now, so a rail can sit one tap down.
            $out = json_encode(PaymentKeyboard::forOrder($tenant, $order->id, 'menu:buy'), JSON_UNESCAPED_UNICODE);
            foreach (array_keys(PaymentKeyboard::GROUPS) as $group) {
                $out .= json_encode(PaymentKeyboard::forOrder($tenant, $order->id, 'menu:buy', $group), JSON_UNESCAPED_UNICODE);
            }

            return $out;
        });
    }

    private function sent(): string
    {
        $out = '';
        foreach ($this->sender->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    public function test_a_rail_goes_down_only_after_n_consecutive_failures_and_up_after_one_success(): void
    {
        $this->plisioUp = false;
        $this->sweep(GatewayHealth::DOWN_AFTER - 1);
        $this->assertFalse(GatewayHealth::down('plisio'), 'two dropped probes are noise');

        $this->sweep();
        $this->assertTrue(GatewayHealth::down('plisio'));
        $this->assertFalse(GatewayHealth::down('nowpay'), 'a provider that answers is untouched');

        $this->plisioUp = true;
        $this->sweep();
        $this->assertFalse(GatewayHealth::down('plisio'), 'one success brings it back');
    }

    public function test_a_success_between_failures_resets_the_count(): void
    {
        $this->plisioUp = false;
        $this->sweep(GatewayHealth::DOWN_AFTER - 1);
        $this->plisioUp = true;
        $this->sweep();
        $this->plisioUp = false;
        $this->sweep(GatewayHealth::DOWN_AFTER - 1);

        $this->assertFalse(GatewayHealth::down('plisio'));
    }

    public function test_an_unreachable_rail_is_hidden_from_the_keyboard_and_back_when_it_recovers(): void
    {
        $tenant = $this->bothRails();
        $order = fn () => $this->keyboard($tenant);
        $this->assertStringContainsString(':plisio', $order());

        $this->plisioUp = false;
        $this->sweep(GatewayHealth::DOWN_AFTER);
        $keyboard = $order();
        $this->assertStringNotContainsString(':plisio', $keyboard);
        $this->assertStringContainsString(':nowpay', $keyboard, 'the healthy rail stays');

        $this->plisioUp = true;
        $this->sweep();
        $this->assertStringContainsString(':plisio', $order());
    }

    public function test_the_shops_last_way_to_pay_is_never_hidden(): void
    {
        $only = $this->shop(['plisio' => ['api_key' => 'pk']], ['payment_plisio' => true]);

        $this->plisioUp = false;
        $this->sweep(GatewayHealth::DOWN_AFTER);

        $this->assertTrue(GatewayHealth::down('plisio'));
        $this->assertTrue(TenantContext::for($only, fn () => PaymentKeyboard::railReady($only, 'plisio')));
        $this->assertStringContainsString(':plisio', $this->keyboard($only));
    }

    public function test_a_buyer_who_cannot_see_the_other_rail_keeps_the_down_one(): void
    {
        // The shop has nowpay too — but not for this customer (an admin hid it from them). Counting
        // nowpay as «another way» hid plisio as well and left them nothing to pay with.
        $tenant = $this->bothRails();
        TenantContext::for($tenant, fn () => BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 777, 'first_name' => 'C', 'meta' => ['hidden_rails' => ['nowpay']]]));

        $this->plisioUp = false;
        $this->sweep(GatewayHealth::DOWN_AFTER);

        $keyboard = $this->keyboard($tenant);
        $this->assertStringContainsString(':plisio', $keyboard, 'the only rail this buyer can see was hidden');
        $this->assertStringNotContainsString(':nowpay', $keyboard);

        // Another customer who does see nowpay still gets the down rail hidden.
        $other = TenantContext::for($tenant, function () use ($tenant) {
            $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 778, 'first_name' => 'D']);
            $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'pending', 'amount' => 600000]);

            return json_encode(PaymentKeyboard::forOrder($tenant, $order->id, 'menu:buy'), JSON_UNESCAPED_UNICODE)
                .json_encode(PaymentKeyboard::forOrder($tenant, $order->id, 'menu:buy', 'crypto'), JSON_UNESCAPED_UNICODE);
        });
        $this->assertStringNotContainsString(':plisio', $other);
    }

    public function test_a_verdict_nobody_refreshed_is_ignored(): void
    {
        $this->plisioUp = false;
        $this->sweep(GatewayHealth::DOWN_AFTER);
        $this->assertTrue(GatewayHealth::down('plisio'));

        $this->travel(GatewayHealth::STALE_AFTER + 60)->seconds();

        $this->assertFalse(GatewayHealth::down('plisio'), 'a dead scheduler must not hide a rail forever');
    }

    public function test_the_owner_is_told_once_when_it_goes_down_and_once_when_it_is_back(): void
    {
        $this->bothRails();

        $this->plisioUp = false;
        $this->sweep(GatewayHealth::DOWN_AFTER + 3);
        $this->assertSame(1, substr_count($this->sent(), 'درگاه در دسترس نیست'), 'one notice however long it stays down');
        $this->assertStringContainsString('نشان داده نمی‌شود', $this->sent());

        $this->plisioUp = true;
        $this->sweep(3);
        $this->assertSame(1, substr_count($this->sent(), 'دوباره در دسترس است'));
    }

    public function test_the_only_rail_shop_is_told_it_stays_on_offer(): void
    {
        $this->shop(['plisio' => ['api_key' => 'pk']], ['payment_plisio' => true]);

        $this->plisioUp = false;
        $this->sweep(GatewayHealth::DOWN_AFTER);

        $this->assertStringContainsString('تنها روش پرداخت فعال', $this->sent());
    }

    public function test_a_shop_that_does_not_use_the_rail_hears_nothing(): void
    {
        $this->shop(['nowpay' => ['api_key' => 'nk']], ['payment_nowpay' => true]);              // never configured plisio
        $this->shop(['plisio' => ['api_key' => 'pk']], ['payment_plisio' => false]);             // configured but switched off

        $this->plisioUp = false;
        $this->sweep(GatewayHealth::DOWN_AFTER);
        $this->plisioUp = true;
        $this->sweep();

        $this->assertStringNotContainsString('درگاه', $this->sent());
    }

    public function test_the_notice_switch_silences_it(): void
    {
        $this->bothRails(['notify_gateway_down' => false]);

        $this->plisioUp = false;
        $this->sweep(GatewayHealth::DOWN_AFTER);

        $this->assertStringNotContainsString('درگاه در دسترس نیست', $this->sent());
    }

    public function test_a_payment_already_created_on_the_rail_is_untouched(): void
    {
        $tenant = $this->bothRails();
        $payment = TenantContext::for($tenant, function () use ($tenant) {
            $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 778, 'first_name' => 'C']);
            $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'pending', 'amount' => 600000]);

            return Payment::create(['tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'plisio', 'amount' => 600000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => ['txn_id' => 'abc']]);
        });

        $this->plisioUp = false;
        $this->sweep(GatewayHealth::DOWN_AFTER);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('plisio', app(PaymentManager::class)->forRail('plisio')->rail(), 'the provider still resolves for verify and callbacks');
        $this->assertSame(['txn_id' => 'abc'], $payment->fresh()->payload);
    }
}
