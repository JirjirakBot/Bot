<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\OnboardingGate;
use App\Support\ShopRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📜 قوانین» — the rules a customer accepts before the main menu and before any purchase.
 */
class RulesGateTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5551;

    private const REFERRER = 6001;

    private string $token = '111111:AAaaBBbbCCccDDddEEeeFFffGGgg';

    private function shop(array $branding = [], string $slug = 'shop'): Tenant
    {
        $tenant = Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => $slug === 'shop' ? $this->token : '2:T'.$slug, 'bot_username' => $slug.'bot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function withRules(array $extra = []): array
    {
        return ['rules' => array_merge(['enabled' => true, 'text' => 'قانون ۱: بازپرداخت نداریم.', 'version' => 1, 'reaccept' => true], $extra)];
    }

    private function customer(Tenant $tenant, int $tid = self::CUSTOMER): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $tid)->first();
    }

    private function pipeline(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);

        $preflight = new \ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= $r['request']->getUri()->getPath()."\n".urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        return $this->pipeline($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 77, 'date' => 1000, 'text' => 'screen',
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);
    }

    private function say(Tenant $tenant, string $text, int $from = self::CUSTOMER): string
    {
        $message = [
            'message_id' => 3, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
        ];
        if (str_starts_with($text, '/')) {
            $message['entities'] = [['type' => 'bot_command', 'offset' => 0, 'length' => strlen(explode(' ', $text)[0])]];
        }

        return $this->pipeline($tenant, ['message' => $message]);
    }

    // ── the customer's side ─────────────────────────────────────────────

    public function test_start_shows_the_rules_instead_of_the_menu_until_accepted(): void
    {
        $tenant = $this->shop($this->withRules());

        $out = $this->say($tenant, '/start');

        $this->assertStringContainsString('بازپرداخت نداریم', $out);
        $this->assertStringContainsString('gateok:1', $out);
        $this->assertStringNotContainsString('menu:buy', $out, 'no main menu before the rules are accepted');
    }

    public function test_accepting_records_the_version_and_opens_the_menu(): void
    {
        $tenant = $this->shop($this->withRules());
        $this->say($tenant, '/start');

        $out = $this->tap($tenant, 'gateok:1');

        $user = $this->customer($tenant);
        $this->assertSame(1, $user->rules_accepted_version);
        $this->assertNotNull($user->rules_accepted_at);
        $this->assertStringContainsString('menu:buy', $out, 'the main menu follows');
        $this->assertArrayNotHasKey(OnboardingGate::RESUME_KEY, $user->meta ?? []);

        $this->assertStringContainsString('menu:buy', $this->say($tenant, '/start'), 'never asked again for the same version');
    }

    public function test_a_deep_link_payload_survives_the_rules(): void
    {
        $tenant = $this->shop($this->withRules());
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::REFERRER, 'first_name' => 'R']);
        $newcomer = 7777;

        // The referral is attributed on arrival, before the rules — who brought them is not lost.
        $this->say($tenant, '/start '.self::REFERRER, $newcomer);
        $user = $this->customer($tenant, $newcomer);
        $this->assertNotNull($user->referrer_id);
        $this->assertSame(['stage' => 'start', 'start' => (string) self::REFERRER], $user->meta[OnboardingGate::RESUME_KEY]);

        // A screen-opening payload is replayed after acceptance.
        $this->say($tenant, '/start menu_wallet', $newcomer);
        $out = $this->tap($tenant, 'gateok:1', $newcomer);
        $this->assertStringContainsString('wallet:topup', $out, 'the wallet screen the link pointed at');
    }

    public function test_admins_are_never_stopped(): void
    {
        $tenant = $this->shop($this->withRules());

        $this->assertStringContainsString('admin:menu', $this->say($tenant, '/start', self::ADMIN));
    }

    public function test_the_purchase_path_is_gated_too(): void
    {
        $tenant = $this->shop($this->withRules());

        $out = $this->tap($tenant, 'menu:buy');

        $this->assertStringContainsString('gateok:1', $out);
        $this->assertSameIgnoringKeyOrder(['stage' => 'buy', 'tap' => 'menu:buy'], $this->customer($tenant)->meta[OnboardingGate::RESUME_KEY]);
    }

    public function test_a_stale_version_is_not_accepted(): void
    {
        $tenant = $this->shop($this->withRules(['version' => 2]));

        $out = $this->tap($tenant, 'gateok:1');

        $this->assertNull($this->customer($tenant)->rules_accepted_version);
        $this->assertStringContainsString('gateok:2', $out, 'the new wording is shown');
    }

    public function test_rules_of_one_shop_do_not_gate_another(): void
    {
        $this->shop($this->withRules());
        $other = $this->shop([], 'other');

        $this->assertStringContainsString('menu:buy', $this->say($other, '/start'));
    }

    // ── versions ────────────────────────────────────────────────────────

    public function test_an_edit_asks_again_only_when_the_shop_says_so(): void
    {
        $tenant = $this->shop($this->withRules(['reaccept' => false]));
        $user = $this->customer($tenant);
        ShopRules::accept($user, 1);

        ShopRules::saveText($tenant->fresh(), 'متن اصلاح‌شده');
        $this->assertSame(1, ShopRules::version($tenant->fresh()));
        $this->assertFalse(ShopRules::pending($tenant->fresh(), $user->fresh()));

        ShopRules::setReaccept($tenant->fresh(), true);
        ShopRules::saveText($tenant->fresh(), 'بند تازه');
        $this->assertSame(2, ShopRules::version($tenant->fresh()));
        $this->assertTrue(ShopRules::pending($tenant->fresh(), $user->fresh()));
    }

    public function test_acceptance_never_moves_backwards(): void
    {
        $tenant = $this->shop($this->withRules(['version' => 3]));
        $user = $this->customer($tenant);

        ShopRules::accept($user, 3);
        ShopRules::accept($user->fresh(), 2);

        $this->assertSame(3, $user->fresh()->rules_accepted_version);
    }

    public function test_a_reseller_bot_without_rules_inherits_the_sellers(): void
    {
        $parent = $this->shop($this->withRules(['version' => 4]));
        $child = Tenant::create([
            'slug' => 'res', 'name' => 'Res', 'type' => 'reseller', 'status' => 'active', 'parent_tenant_id' => $parent->id,
            'currency' => 'IRT', 'bot_token' => '3:R', 'bot_username' => 'resbot', 'branding' => ['name' => 'Res'],
        ]);

        $this->assertTrue(ShopRules::active($child));
        $this->assertSame(4, ShopRules::version($child));
    }

    // ── the admin's side ────────────────────────────────────────────────

    public function test_the_admin_writes_the_rules_step_by_step_and_it_switches_on(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('rulesedit', $this->tap($tenant, 'admin:rules', self::ADMIN));
        $this->tap($tenant, 'rulesedit', self::ADMIN);
        $out = $this->say($tenant, "بند یک\nبند دو", self::ADMIN);

        $config = ShopRules::own($tenant->fresh());
        $this->assertSame("بند یک\nبند دو", $config['text']);
        $this->assertSame(1, $config['version']);
        $this->assertTrue($config['enabled'], 'writing the first text turns the gate on');
        $this->assertStringContainsString('قوانین ذخیره شد', $out);
    }

    public function test_a_customer_cannot_open_or_change_the_rules_screen(): void
    {
        $tenant = $this->shop($this->withRules());

        $this->tap($tenant, 'rulestoggle');
        $this->tap($tenant, 'rulesdelok');

        $this->assertTrue(ShopRules::own($tenant->fresh())['enabled']);
        $this->assertNotSame('', ShopRules::own($tenant->fresh())['text']);
    }

    public function test_toggle_bump_and_delete(): void
    {
        $tenant = $this->shop($this->withRules());

        $this->tap($tenant, 'rulestoggle', self::ADMIN);
        $this->assertFalse(ShopRules::active($tenant->fresh()));
        $this->tap($tenant, 'rulestoggle', self::ADMIN);
        $this->assertTrue(ShopRules::active($tenant->fresh()));

        $this->assertStringContainsString('rulesbumpok', $this->tap($tenant, 'rulesbumpask', self::ADMIN));
        $this->tap($tenant, 'rulesbumpok', self::ADMIN);
        $this->assertSame(2, ShopRules::version($tenant->fresh()));

        $this->assertStringContainsString('rulesdelok', $this->tap($tenant, 'rulesdelask', self::ADMIN));
        $this->tap($tenant, 'rulesdelok', self::ADMIN);
        $this->assertFalse(ShopRules::active($tenant->fresh()));
        $this->assertSame('', ShopRules::own($tenant->fresh())['text']);
        $this->assertStringContainsString('menu:buy', $this->say($tenant, '/start'), 'the gate is down');
    }

    // ── the mini app ────────────────────────────────────────────────────

    private function initData(int $telegramId): string
    {
        $fields = [
            'auth_date' => (string) time(),
            'query_id' => 'AAA',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'X'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($fields);
        $check = [];
        foreach ($fields as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', $this->token, 'WebAppData', true);
        $fields['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($fields);
    }

    private function api(string $path, int $as, array $body = [])
    {
        return $this->postJson("/app/shop/api/{$path}", array_merge(['initData' => $this->initData($as)], $body));
    }

    public function test_the_mini_app_is_told_the_rules_are_pending_and_refuses_to_sell_until_accepted(): void
    {
        $tenant = $this->shop($this->withRules());

        $this->api('me', self::CUSTOMER)->assertOk()
            ->assertJsonPath('gate.rules.version', 1)
            ->assertJsonPath('gate.rules.text', 'قانون ۱: بازپرداخت نداریم.');
        $this->api('buy', self::CUSTOMER, ['plan' => 1])->assertStatus(403)->assertJsonPath('code', 'gate');

        $this->api('rules', self::CUSTOMER, ['version' => 0])->assertStatus(409);
        $this->assertNull($this->customer($tenant)->rules_accepted_version, 'a version that was not shown is not accepted');

        $this->api('rules', self::CUSTOMER, ['version' => 1])->assertOk()->assertJsonPath('gate', null);
        $this->assertSame(1, $this->customer($tenant)->rules_accepted_version);
        $this->api('me', self::CUSTOMER)->assertOk()->assertJsonPath('gate', null);
        $this->api('me', self::ADMIN)->assertOk()->assertJsonPath('gate', null);
    }

    public function test_the_legacy_buy_endpoint_keeps_an_invite_only_door_shut_to_a_stranger(): void
    {
        $tenant = $this->shop();
        $tenant->update(['switches' => ['invite_only' => true]]);

        $this->api('buy', self::CUSTOMER, ['plan' => 1])->assertStatus(403)->assertJsonPath('code', 'invite_only');
    }
}
