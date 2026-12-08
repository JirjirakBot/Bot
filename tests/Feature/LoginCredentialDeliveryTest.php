<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\ConfigDelivery;
use App\Support\LoginCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A username + password service (MikroTik, IBSng) is delivered as a credentials message — never as a QR of a
 * string nothing can scan — and every place that shows an account's configs shows it the same way.
 */
class LoginCredentialDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function account(array $configs, string $mode = 'both', string $type = 'mikrotik'): Account
    {
        $n = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "lc{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:L{$n}", 'bot_username' => "lcbot{$n}",
            'branding' => ['name' => 'Shop', 'delivery_mode' => $mode],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 9100 + $n, 'first_name' => 'C']);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => 'Router', 'base_url' => "http://r{$n}.test",
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => "ali_{$n}", 'subscription_url' => null, 'configs' => $configs,
            'data_limit_gb' => 10, 'expires_at' => now()->addDays(7), 'status' => 'active',
        ]);
    }

    /** @return array{0:string,1:int} everything sent, and how many photos */
    private function deliver(Account $account, ?callable $send = null): array
    {
        $bot = Nutgram::fake();
        $send ? $send($bot, $account) : ConfigDelivery::send($bot, (int) $account->botUser->telegram_id, $account);

        $all = '';
        $photos = 0;
        foreach ($bot->getRequestHistory() as $r) {
            if (! isset($r['request'])) {
                continue;
            }
            $all .= urldecode(TelegramRequests::raw($r['request']))."\n";
            $photos += str_contains((string) $r['request']->getUri(), 'sendPhoto') ? 1 : 0;
        }

        return [$all, $photos];
    }

    public function test_the_codec_round_trips_odd_characters_and_ignores_links(): void
    {
        $c = LoginCredential::make('ali.1', 'p:a@s s/#%');

        $this->assertTrue(LoginCredential::is($c));
        $this->assertSame(['username' => 'ali.1', 'password' => 'p:a@s s/#%'], LoginCredential::parse($c));
        $this->assertFalse(LoginCredential::is('vless://a@b:1#x'));
        $this->assertNull(LoginCredential::parse('vless://a@b:1#x'));
        $this->assertSame(['vless://a@b:1#x'], LoginCredential::links([$c, 'vless://a@b:1#x', '']));
        $this->assertSame("نام کاربری: ali.1\nرمز عبور: p:a@s s/#%", LoginCredential::text($c));
    }

    public function test_the_delivery_is_a_credentials_message_with_copy_buttons_and_no_qr(): void
    {
        $account = $this->account([LoginCredential::make('ali_1', 'secret123')]);

        [$all, $photos] = $this->deliver($account);

        $this->assertSame(0, $photos, 'nothing to scan');
        $this->assertStringContainsString('اطلاعات اتصال', $all);
        $this->assertStringContainsString('<code>ali_1</code>', $all);
        $this->assertStringContainsString('<code>secret123</code>', $all);
        $this->assertStringContainsString('copy_text', $all);
        $this->assertStringContainsString('کپی رمز عبور', $all);
        $this->assertStringContainsString('Router', $all);
    }

    public function test_it_is_sent_in_every_delivery_mode(): void
    {
        foreach (['sublink', 'configs', 'both'] as $mode) {
            [$all] = $this->deliver($this->account([LoginCredential::make('ali_1', 'secret123')], $mode));
            $this->assertStringContainsString('<code>secret123</code>', $all, "mode {$mode}");
        }
    }

    public function test_a_service_that_also_has_links_gets_both(): void
    {
        $account = $this->account([LoginCredential::make('ali_1', 'secret123'), 'vless://uuid@a.example:443#Only']);

        [$all, $photos] = $this->deliver($account);

        $this->assertStringContainsString('<code>secret123</code>', $all);
        $this->assertSame(1, $photos, 'the one real link is still a QR');
    }

    public function test_the_resend_by_picker_index_skips_credentials_so_indexes_line_up(): void
    {
        $account = $this->account([LoginCredential::make('ali_1', 'secret123'), 'vless://uuid@a.example:443#Only']);

        [$all] = $this->deliver($account, fn ($bot, $a) => ConfigDelivery::sendOne($bot, (int) $a->botUser->telegram_id, $a, 0));

        $this->assertStringContainsString('vless://uuid@a.example:443#Only', $all);
        $this->assertFalse(ConfigDelivery::sendOne(Nutgram::fake(), (int) $account->botUser->telegram_id, $account, 1));
    }

    public function test_copy_all_shows_the_pair_as_text(): void
    {
        $account = $this->account([LoginCredential::make('ali_1', 'secret123')]);

        [$all] = $this->deliver($account, fn ($bot, $a) => ConfigDelivery::copyAll($bot, (int) $a->botUser->telegram_id, $a, (array) $a->configs));
        $this->assertStringContainsString('رمز عبور: secret123', $all);
        $this->assertStringNotContainsString('login://', $all);
    }
}
