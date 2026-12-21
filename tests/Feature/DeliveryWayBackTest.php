<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\ConfigDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Where a customer goes after a config arrives.
 *
 * A delivery is two or three messages, each carrying a QR image, and they push the menu the customer
 * came from off the top of the screen. The inline keyboard belongs to that older message, so «what now»
 * is answered by scrolling up — and on a phone, past three photos, that is far enough that people stop
 * and message support instead.
 *
 * «بهتره بعد هر عملیات پیغام: برای شروع دستور /start را بزنید، بیاد» — so every delivery ends by saying
 * it, with a button for the tap and the command for the people who have learned to type it.
 */
class DeliveryWayBackTest extends TestCase
{
    use RefreshDatabase;

    private function account(): Account
    {
        $tenant = Tenant::create([
            'slug' => 'delivery', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:DEL', 'bot_username' => 'delbot',
            'branding' => ['name' => 'Shop', 'delivery_mode' => 'sublink'],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 8100, 'first_name' => 'C']);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://p.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'ali_8100',
            'subscription_url' => 'https://p.test/sub/abc', 'configs' => ['vless://x@h:443'],
            'data_limit_gb' => 10, 'expires_at' => now()->addDays(7), 'status' => 'active',
        ]);
    }

    /** @return list<array<string,mixed>> */
    private function deliver(): array
    {
        $bot = Nutgram::fake();
        ConfigDelivery::send($bot, 8100, $this->account());

        $out = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $body = TelegramRequests::raw($r['request']);
                $out[] = ['uri' => (string) $r['request']->getUri(), 'body' => $body];
            }
        }

        return $out;
    }

    public function test_a_delivery_ends_with_the_way_back(): void
    {
        $calls = $this->deliver();

        $this->assertNotEmpty($calls, 'nothing was delivered at all');
        $last = end($calls)['body'];

        $this->assertStringContainsString('menu:main', $last, 'a button, for the tap');
        $this->assertStringContainsString('/start', $last, 'and the command, for the people who type it');
    }

    public function test_the_configs_themselves_still_go_first(): void
    {
        // The closing message is the LAST thing, not a replacement for anything: the customer is left
        // looking at the way back, with their link still above it.
        $calls = $this->deliver();

        $this->assertGreaterThan(1, count($calls), 'the link and the closing message');
        $this->assertStringNotContainsString('menu:main', $calls[0]['body'], 'the first message is the config');
    }

    /** The owner gets their service's screen beside the menu; anyone else (a gift's buyer) the menu alone. */
    public function test_the_way_back_leads_the_owner_to_the_service_too(): void
    {
        $account = $this->account();

        $bot = Nutgram::fake();
        ConfigDelivery::wayBack($bot, 'b', 8100, $account);
        $owner = TelegramRequests::raw($bot->getRequestHistory()[0]['request']);
        $this->assertStringContainsString('svc:'.$account->id, $owner);
        $this->assertStringContainsString('menu:main', $owner);

        $bot = Nutgram::fake();
        ConfigDelivery::wayBack($bot, 'b', 9999, $account);
        $other = TelegramRequests::raw($bot->getRequestHistory()[0]['request']);
        $this->assertStringNotContainsString('svc:'.$account->id, $other);
        $this->assertStringContainsString('menu:main', $other);
    }
}
