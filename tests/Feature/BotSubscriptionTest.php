<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\BotSubscription;
use App\Support\ConfigDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🔗 اشتراک از طریق ربات» — the panel's subscription relayed by the bot with the usage headers.
 *
 * Covers the three things that matter: the relay is byte-for-byte what the panel served plus the
 * headers; a customer's token reaches only their own account, never the panel's internals on failure;
 * and the switch decides whether the link handed out is the bot's.
 */
class BotSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private const BODY = "dmxlc3M6Ly9hQGIuZXhhbXBsZS5jb206NDQz\n";

    private const TOKEN_A = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    private const TOKEN_B = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';

    private Tenant $tenant;

    private Account $account;

    private Account $other;

    private int $hits = 0;

    private bool $down = false;

    private int $status = 200;

    private string $body = self::BODY;

    private string $contentType = 'text/plain; charset=utf-8';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.webhook_base_url' => 'https://bot.example.com']);
        Cache::flush();

        Http::fake(function () {
            $this->hits++;
            if ($this->down) {
                throw new ConnectionException('cURL error 28: timed out at 10.0.0.5:2096');
            }

            return Http::response($this->body, $this->status, ['Content-Type' => $this->contentType, 'subscription-userinfo' => 'upload=1; download=1; total=1']);
        });

        $this->tenant = Tenant::create([
            'slug' => 'subshop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:BOTSUB', 'bot_username' => 'subshop_bot',
            'branding' => ['name' => 'Shop'],
        ]);
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'https://panel.example.com', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->account = $this->accountFor(1, $panel, self::TOKEN_A, 'https://sub.example.com/sub/SECRETPANELID', [
            'data_limit_gb' => 10, 'used_traffic_bytes' => 3 * 1073741824, 'expires_at' => now()->addDays(10),
        ]);
        $this->other = $this->accountFor(2, $panel, self::TOKEN_B, 'https://sub.example.com/sub/OTHERPANELID');
    }

    private function accountFor(int $telegramId, Panel $panel, string $token, string $sub, array $attributes = []): Account
    {
        $user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => $telegramId, 'first_name' => 'C']);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 0, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create(array_merge([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'ext'.$telegramId, 'status' => 'active',
            'sub_token' => $token, 'subscription_url' => $sub,
        ], $attributes));
    }

    private function on(): void
    {
        $this->tenant->update(['switches' => [BotSubscription::SWITCH => true]]);
    }

    public function test_it_is_off_by_default_and_the_link_is_the_panels_own(): void
    {
        $this->get('/sub/'.self::TOKEN_A)->assertNotFound();
        $this->assertSame(0, $this->hits, 'a shop that did not opt in is never relayed for');
        $this->assertSame('https://sub.example.com/sub/SECRETPANELID', BotSubscription::deliveredUrl($this->account->fresh()));
    }

    public function test_on_it_relays_the_body_unchanged_with_the_usage_headers(): void
    {
        $this->on();

        $res = $this->get('/sub/'.self::TOKEN_A)->assertOk();

        $this->assertSame(self::BODY, $res->getContent(), 'the panel body is returned unchanged');
        $info = $res->headers->get('subscription-userinfo');
        $this->assertStringContainsString('download='.(3 * 1073741824), $info, 'usage comes from the account, not the panel header');
        $this->assertStringContainsString('total='.(10 * 1073741824), $info);
        $this->assertStringContainsString('expire='.$this->account->expires_at->getTimestamp(), $info);
        $this->assertSame((string) BotSubscription::UPDATE_INTERVAL_HOURS, $res->headers->get('profile-update-interval'));
        $this->assertStringStartsWith('base64:', (string) $res->headers->get('profile-title'));
    }

    public function test_the_link_handed_out_points_to_the_bot_only_when_on(): void
    {
        $this->on();

        $this->assertSame('https://bot.example.com/sub/'.self::TOKEN_A, BotSubscription::deliveredUrl($this->account->fresh()));
        $this->assertSame('https://sub.example.com/sub/SECRETPANELID', $this->account->fresh()->subscription_url, 'the stored link is never rewritten');
    }

    public function test_an_account_with_no_panel_link_keeps_whatever_it_had(): void
    {
        $this->on();
        $this->account->update(['subscription_url' => null]);

        $this->assertNull(BotSubscription::deliveredUrl($this->account->fresh()));
        $this->get('/sub/'.self::TOKEN_A)->assertNotFound();
    }

    public function test_an_unknown_or_malformed_token_is_a_404_and_never_another_account(): void
    {
        $this->on();

        $this->get('/sub/'.str_repeat('Z', 32))->assertNotFound();
        $this->get('/sub/short')->assertNotFound();

        $res = $this->get('/sub/'.self::TOKEN_B)->assertOk();
        $this->assertStringContainsString('download=0', (string) $res->headers->get('subscription-userinfo'), 'B gets B\'s own usage');
        $this->assertStringContainsString('total=0', (string) $res->headers->get('subscription-userinfo'));
    }

    public function test_a_panel_outage_answers_a_generic_502_with_no_internals(): void
    {
        $this->on();
        $this->down = true;

        $res = $this->get('/sub/'.self::TOKEN_A)->assertStatus(502);

        $this->assertStringNotContainsString('10.0.0.5', $res->getContent());
        $this->assertStringNotContainsString('SECRETPANELID', $res->getContent());
        $this->assertStringNotContainsString('sub.example.com', $res->getContent());
        $this->assertNull($res->headers->get('subscription-userinfo'));
    }

    public function test_a_panel_error_status_or_a_login_page_is_not_relayed(): void
    {
        $this->on();

        $this->status = 500;
        $this->get('/sub/'.self::TOKEN_A)->assertStatus(502);

        Cache::flush();
        $this->status = 200;
        $this->contentType = 'text/html';
        $this->body = '<html><body>login to panel.example.com</body></html>';
        $this->get('/sub/'.self::TOKEN_A)->assertStatus(502)->assertDontSee('panel.example.com');
    }

    public function test_an_unsafe_upstream_content_type_is_forced_to_plain_text_and_hardening_headers_are_set(): void
    {
        $this->on();
        $this->contentType = 'image/svg+xml';
        $this->body = 'vless://a@b.example.com:443';

        $res = $this->get('/sub/'.self::TOKEN_A)->assertOk();

        $this->assertStringStartsWith('text/plain', (string) $res->headers->get('Content-Type'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', (string) $res->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("default-src 'none'", (string) $res->headers->get('Content-Security-Policy'));
    }

    public function test_an_allowlisted_content_type_passes_through(): void
    {
        $this->on();
        $this->contentType = 'application/json';
        $this->body = '{"outbounds":[]}';

        $this->assertStringStartsWith('application/json', (string) $this->get('/sub/'.self::TOKEN_A)->assertOk()->headers->get('Content-Type'));
    }

    public function test_a_burst_of_refreshes_costs_the_panel_one_request(): void
    {
        $this->on();

        $this->get('/sub/'.self::TOKEN_A)->assertOk();
        $this->get('/sub/'.self::TOKEN_A)->assertOk();

        $this->assertSame(1, $this->hits);
    }

    public function test_the_route_is_rate_limited_per_token(): void
    {
        $this->on();
        config(['throttle.bot_sub' => 2]);

        $this->get('/sub/'.self::TOKEN_A)->assertOk();
        $this->get('/sub/'.self::TOKEN_A)->assertOk();
        $this->get('/sub/'.self::TOKEN_A)->assertStatus(429);
    }

    public function test_the_delivery_message_carries_the_bot_link_when_on(): void
    {
        $this->assertSame('https://sub.example.com/sub/SECRETPANELID', $this->deliveredSubFor($this->account));

        $this->on();
        $this->assertSame('https://bot.example.com/sub/'.self::TOKEN_A, $this->deliveredSubFor($this->account->fresh()));
    }

    private function deliveredSubFor(Account $account): string
    {
        $bot = Nutgram::fake();
        ConfigDelivery::send($bot, (int) $account->botUser->telegram_id, $account->load('tenant'));

        $sent = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $sent .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return str_contains($sent, '/sub/'.self::TOKEN_A) ? 'https://bot.example.com/sub/'.self::TOKEN_A : (str_contains($sent, 'SECRETPANELID') ? 'https://sub.example.com/sub/SECRETPANELID' : $sent);
    }
}
