<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\ConfigDelivery;
use App\Support\ConnectAddress;
use App\Support\LoginCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «آدرس سرور» — the optional address a username + password customer connects to: set, edit and clear from the
 * panel's advanced screen as one cancelable typed step, validated loosely, and shown (with a copy button) in
 * the credentials message only when set.
 */
class ConnectAddressTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function shop(): Tenant
    {
        $n = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "ca{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => "1:C{$n}", 'bot_username' => "cabot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function panel(Tenant $tenant, string $type = 'mikrotik', array $meta = []): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => 'Router', 'base_url' => 'http://r'.random_int(1, 99999).'.test',
            'username' => 'api', 'password' => 'pw', 'status' => 'active', 'audience' => 'all', 'meta' => $meta,
        ]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => random_int(1000, 99999)], $payload), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return urldecode($out);
    }

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A']],
        ]]);
    }

    private function type(Tenant $tenant, string $text): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000, 'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'], 'text' => $text,
        ]]);
    }

    public function test_loose_validation_takes_hosts_ips_and_ports_and_refuses_urls(): void
    {
        foreach (['vpn.example.com', '198.51.100.10', '198.51.100.10:1194', 'a-b.c.d:65535', '[2001:db8::1]:443', 'router'] as $ok) {
            $this->assertNull(ConnectAddress::validate($ok), $ok);
        }
        foreach (['', 'http://vpn.example.com', 'vpn.example.com/path', 'two words', 'x.com:70000', '-bad.com', str_repeat('a', 260)] as $bad) {
            $this->assertNotNull(ConnectAddress::validate($bad), $bad);
        }
    }

    public function test_it_is_offered_only_on_credential_panels_and_set_in_one_typed_step(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $screen = $this->tap($tenant, "apaneladv:{$panel->id}");
        $this->assertStringContainsString("peset:host:{$panel->id}", $screen);
        $this->assertStringContainsString('ثبت نشده', $screen);
        $this->assertStringNotContainsString("panelhostclear:{$panel->id}", $screen, 'nothing to clear yet');

        $this->assertStringContainsString('آدرس سرور اتصال', $this->tap($tenant, "peset:host:{$panel->id}"));
        $this->type($tenant, 'vpn.example.com:1194');

        $this->assertSame('vpn.example.com:1194', $panel->fresh()->meta['connect_host']);
        $this->assertTrue(AuditLog::where('tenant_id', $tenant->id)->where('action', 'panel.connect_host_set')->exists());
        $this->assertStringContainsString("panelhostclear:{$panel->id}", $this->tap($tenant, "apaneladv:{$panel->id}"));

        $other = $this->panel($tenant, 'marzban');
        $this->assertStringNotContainsString("peset:host:{$other->id}", $this->tap($tenant, "apaneladv:{$other->id}"));
    }

    public function test_a_bad_address_is_refused_and_asked_again_then_cleared_with_a_dash(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, 'ibsng', ['connect_host' => 'old.example.com']);
        $admin = BotUser::where('tenant_id', $tenant->id)->first();

        $this->tap($tenant, "peset:host:{$panel->id}");
        $this->assertStringContainsString('❌', $this->type($tenant, 'https://evil.example.com/x'));
        $this->assertSame('old.example.com', $panel->fresh()->meta['connect_host']);
        $this->assertSame("pefield:host:{$panel->id}", $admin->fresh()->meta['awaiting'] ?? null, 'the step stays armed');

        $this->type($tenant, '-');
        $this->assertArrayNotHasKey('connect_host', $panel->fresh()->meta ?? []);
        $this->assertTrue(AuditLog::where('tenant_id', $tenant->id)->where('action', 'panel.connect_host_cleared')->exists());
    }

    public function test_the_trash_button_clears_it_and_another_shops_panel_is_untouchable(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, 'mikrotik', ['connect_host' => 'vpn.example.com']);
        $this->tap($tenant, "panelhostclear:{$panel->id}");
        $this->assertArrayNotHasKey('connect_host', $panel->fresh()->meta ?? []);

        $theirs = $this->panel($this->shop(), 'mikrotik', ['connect_host' => 'theirs.example.com']);
        $this->tap($tenant, "panelhostclear:{$theirs->id}");
        $this->tap($tenant, "peset:host:{$theirs->id}");
        $this->type($tenant, 'mine.example.com');
        $this->assertSame('theirs.example.com', $theirs->fresh()->meta['connect_host']);
    }

    private function account(Panel $panel): Account
    {
        $user = BotUser::create(['tenant_id' => $panel->tenant_id, 'telegram_id' => 7000 + $this->n++, 'first_name' => 'C']);
        $order = Order::create(['tenant_id' => $panel->tenant_id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => []]);

        return Account::create([
            'tenant_id' => $panel->tenant_id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'ali_1', 'subscription_url' => null, 'configs' => [LoginCredential::make('ali_1', 'secret123')],
            'data_limit_gb' => 10, 'expires_at' => now()->addDays(7), 'status' => 'active',
        ]);
    }

    private function deliver(Account $account, ?callable $send = null): string
    {
        $bot = Nutgram::fake();
        $send ? $send($bot, $account) : ConfigDelivery::send($bot, (int) $account->botUser->telegram_id, $account);
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    public function test_the_credentials_message_shows_the_address_with_a_copy_button_only_when_set(): void
    {
        $tenant = $this->shop();

        $without = $this->deliver($this->account($this->panel($tenant)));
        $this->assertStringNotContainsString('آدرس سرور', $without);
        $this->assertStringNotContainsString('کپی آدرس', $without);
        $this->assertStringContainsString('این دو را', $without);

        $with = $this->deliver($this->account($this->panel($tenant, 'mikrotik', ['connect_host' => 'vpn.example.com:1194'])));
        $this->assertStringContainsString('آدرس سرور: <code>vpn.example.com:1194</code>', $with);
        $this->assertStringContainsString('کپی آدرس', $with);
        $this->assertStringContainsString('"text":"vpn.example.com:1194"', str_replace('\\"', '"', $with));
        $this->assertStringContainsString('این سه مورد', $with);
    }

    public function test_copy_all_and_the_resend_carry_the_address_too(): void
    {
        $account = $this->account($this->panel($this->shop(), 'ibsng', ['connect_host' => 'ibs.example.com']));

        $all = $this->deliver($account, fn ($bot, $a) => ConfigDelivery::copyAll($bot, (int) $a->botUser->telegram_id, $a, (array) $a->configs));
        $this->assertStringContainsString('آدرس سرور: ibs.example.com', $all);
        $this->assertStringContainsString('نام کاربری: ali_1', $all);

        $this->assertSame(
            "آدرس سرور: ibs.example.com\nنام کاربری: ali_1\nرمز عبور: secret123",
            LoginCredential::texts((array) $account->configs, ConnectAddress::forAccount($account))[0],
        );
        $this->assertSame("نام کاربری: ali_1\nرمز عبور: secret123", LoginCredential::texts((array) $account->configs)[0]);
    }

    public function test_ipv6_is_taken_bare_or_bracketed_with_a_port_and_port_zero_is_not_a_port(): void
    {
        foreach (['2001:db8::1', '[2001:db8::1]', '[2001:db8::1]:1194', '::1'] as $ok) {
            $this->assertNull(ConnectAddress::validate($ok), $ok);
        }
        foreach (['x.com:0', '[2001:db8::1]:0', '[zzz]:1194', '[2001:db8::1', 'a:b'] as $bad) {
            $this->assertNotNull(ConnectAddress::validate($bad), $bad);
        }
    }

    public function test_a_panel_type_with_nowhere_to_connect_cannot_be_given_an_address_by_a_stale_button_or_a_typed_step(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, '3x-ui');

        $this->tap($tenant, "peset:host:{$panel->id}");
        $admin = BotUser::where('tenant_id', $tenant->id)->first();
        $this->assertNotSame("pefield:host:{$panel->id}", $admin->fresh()->meta['awaiting'] ?? null, 'no step is armed');

        // a step armed some other way is still refused on the write
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => "pefield:host:{$panel->id}"])]);
        $this->type($tenant, 'evil.example.com');
        $this->assertArrayNotHasKey('connect_host', $panel->fresh()->meta ?? []);

        $this->tap($tenant, "panelhostclear:{$panel->id}");
        $this->assertTrue(true);
    }

    public function test_an_address_set_later_reaches_a_resend_and_clearing_it_removes_the_line(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, 'mikrotik');
        $account = $this->account($panel);

        $this->assertStringNotContainsString('آدرس سرور', $this->deliver($account));

        $panel->update(['meta' => ['connect_host' => 'later.example.com:1194']]);
        $this->assertStringContainsString('آدرس سرور: <code>later.example.com:1194</code>', $this->deliver($account->fresh()));

        $panel->update(['meta' => []]);
        $this->assertStringNotContainsString('آدرس سرور', $this->deliver($account->fresh()));
    }

    public function test_the_message_escapes_markup_in_every_value_and_keeps_the_copy_buttons_exact(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, 'mikrotik', ['connect_host' => '[2001:db8::1]:1194']);
        $account = $this->account($panel);
        $account->update(['external_id' => 'a<b>&"c', 'configs' => [LoginCredential::make('a<b>&"c', 'p<w>&\'x:y/z')]]);

        $out = $this->deliver($account->fresh());

        $this->assertStringContainsString('<code>a&lt;b&gt;&amp;&quot;c</code>', $out);
        $this->assertStringContainsString('<code>p&lt;w&gt;&amp;&#039;x:y/z</code>', $out);
        $this->assertStringContainsString('<code>[2001:db8::1]:1194</code>', $out);
        $raw = str_replace('\\"', '"', $out);
        $this->assertStringContainsString('"text":"p<w>&\'x:y/z"', str_replace('\\u003c', '<', str_replace('\\u003e', '>', str_replace('\\u0026', '&', str_replace('\\u0027', "'", $raw)))));
    }

    public function test_a_value_too_long_for_a_copy_button_still_arrives_in_the_message(): void
    {
        $tenant = $this->shop();
        $account = $this->account($this->panel($tenant, 'ibsng'));
        $account->update(['configs' => [LoginCredential::make('ali_1', str_repeat('p', 300))]]);

        $out = $this->deliver($account->fresh());

        $this->assertStringContainsString('<code>'.str_repeat('p', 300).'</code>', $out);
        $this->assertStringNotContainsString('کپی رمز عبور', $out, 'Telegram refuses a copy_text over 256: the button is left out, not the message');
        $this->assertStringContainsString('کپی نام کاربری', $out);
    }

    public function test_an_ibsng_group_the_adapter_would_refuse_is_refused_when_the_location_is_added(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, 'ibsng');

        $this->tap($tenant, "nodenew:{$panel->id}");
        foreach (['a&b=1', 'g<x>', str_repeat('g', 70)] as $bad) {
            $this->assertStringContainsString('نامعتبر', $this->type($tenant, $bad), $bad);
        }
        $admin = BotUser::where('tenant_id', $tenant->id)->first();
        $this->assertSame("noderef:{$panel->id}", $admin->fresh()->meta['awaiting'] ?? null, 'still asking');

        $this->assertStringContainsString('۲ از ۳', $this->type($tenant, 'plan 10G-month'));
    }

    public function test_the_private_host_rule_covers_the_new_types_in_the_wizard_and_when_editing(): void
    {
        config(['services.panels.block_private_hosts' => true]);
        $tenant = $this->shop();
        $admin = BotUser::where('tenant_id', $tenant->id)->first();

        foreach (['mikrotik', 'ibsng', 'wgmate'] as $type) {
            $admin->update(['meta' => ['awaiting' => 'panelurl', 'panel_wizard' => ['type' => $type, 'name' => 'X']]]);
            $out = $this->type($tenant, 'http://169.254.169.254');
            $this->assertStringContainsString('❌', $out, $type);
            $this->assertArrayNotHasKey('base_url', $admin->fresh()->meta['panel_wizard'] ?? [], $type);
        }

        $panel = $this->panel($tenant, 'ibsng');
        $before = $panel->base_url;
        $admin->update(['meta' => ['awaiting' => "pefield:url:{$panel->id}"]]);
        $this->type($tenant, 'http://127.0.0.1:8080');
        $this->assertSame($before, $panel->fresh()->base_url);
    }
}
