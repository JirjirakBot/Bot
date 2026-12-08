<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\OnboardingGate;
use App\Support\ReplyMenu;
use App\Support\RequiredChannels;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The `start` stage of the onboarding gate stands in front of every customer screen that is «using the
 * bot» — the wallet, the account, the invite link — not just the main menu: a button left in an old
 * message or on the bottom keyboard is the other way in. Support stays reachable; admins are exempt.
 */
class StartGateCustomerScreensTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5551;

    private function shop(array $branding): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:SHOP', 'bot_username' => 'shopbot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C'])
            ->forceFill(['wallet_balance' => 50000])->save();

        return $tenant;
    }

    private function channel(string $mode): array
    {
        return [
            RequiredChannels::PRIVATE_KEY => [['id' => -1001234567890, 'title' => 'VIP', 'invite' => 'https://t.me/+SECRET']],
            RequiredChannels::MODE_KEY => $mode,
        ];
    }

    private function left(int $id = self::CUSTOMER): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'result' => [
            'status' => 'left', 'user' => ['id' => $id, 'is_bot' => false, 'first_name' => 'C'],
        ]]));
    }

    private function pipeline(Tenant $tenant, array $payload, array $responses = []): string
    {
        $bot = Nutgram::fake(responses: $responses);
        BotHandlers::register($bot, $tenant);

        $preflight = new \ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= $r['request']->getUri()->getPath()."\n".urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER, ?array $responses = null): string
    {
        return $this->pipeline($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 77, 'date' => 1000, 'text' => 'screen',
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]], $responses ?? [$this->left($from)]);
    }

    private function say(Tenant $tenant, string $text): string
    {
        return $this->pipeline($tenant, ['message' => [
            'message_id' => 3, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
        ]]);
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    /** @return list<string> */
    private static function gatedTaps(int $recipientId): array
    {
        return [
            'menu:wallet', 'wallet:history', 'whpage:1', 'wallet:topup', 'wallet:chargecustom',
            'wallet:charge:100000', 'wallet:transfer', "wtok:{$recipientId}:1000", 'wallet:gift',
            'menu:account', 'menu:invite',
        ];
    }

    public function test_in_start_mode_every_non_buying_screen_and_old_button_waits_for_the_gate(): void
    {
        $tenant = $this->shop($this->channel(RequiredChannels::MODE_START));
        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();

        foreach (self::gatedTaps($admin->id) as $tap) {
            $out = $this->tap($tenant, $tap);
            $this->assertStringContainsString('gateok:0', $out, "{$tap} must draw the gate");
        }

        $this->assertSame(50000, (int) $this->customer($tenant)->wallet_balance, 'an old transfer confirmation moved nothing');
        $this->assertSame(0, (int) $admin->fresh()->wallet_balance);
        $this->assertNull($this->customer($tenant)->meta['awaiting'] ?? null, 'no wallet step was armed behind the gate');
        $this->assertSame(['stage' => OnboardingGate::START, 'tap' => 'menu:invite'], $this->customer($tenant)->meta[OnboardingGate::RESUME_KEY]);
    }

    public function test_an_act_resumes_on_its_section_not_on_the_act(): void
    {
        $tenant = $this->shop($this->channel(RequiredChannels::MODE_START));

        $this->tap($tenant, 'wallet:charge:100000');
        $this->assertSame('wallet:topup', $this->customer($tenant)->meta[OnboardingGate::RESUME_KEY]['tap']);

        $this->tap($tenant, 'wtok:1:1000');
        $this->assertSame('menu:wallet', $this->customer($tenant)->meta[OnboardingGate::RESUME_KEY]['tap']);
    }

    public function test_owed_rules_gate_the_wallet_too(): void
    {
        $tenant = $this->shop(['rules' => ['enabled' => true, 'text' => 'قانون ۱', 'version' => 1, 'reaccept' => true]]);

        $this->assertStringContainsString('gateok:1', $this->tap($tenant, 'menu:wallet'));
        $this->assertStringContainsString('gateok:1', $this->tap($tenant, 'menu:account'));
    }

    public function test_the_bottom_keyboard_button_is_gated_as_well(): void
    {
        // The rules rather than a channel: no membership round trip competing for the fake's replies.
        $tenant = $this->shop(['rules' => ['enabled' => true, 'text' => 'قانون ۱', 'version' => 1, 'reaccept' => true]]);
        ReplyMenu::setMode($tenant, ReplyMenu::MODE_FULL);

        $out = $this->say($tenant->fresh(), '👛 کیف پول');
        $this->assertStringContainsString('gateok:1', $out);
        $this->assertStringNotContainsString('wallet:topup', $out, 'the wallet itself is not drawn');
    }

    public function test_support_stays_reachable_and_admins_are_never_stopped(): void
    {
        $tenant = $this->shop($this->channel(RequiredChannels::MODE_START));

        $this->assertStringNotContainsString('gateok:', $this->tap($tenant, 'menu:support', responses: []));

        $admin = $this->tap($tenant, 'menu:wallet', self::ADMIN, responses: []);
        $this->assertStringNotContainsString('gateok:', $admin);
        $this->assertStringContainsString('wallet:topup', $admin);
    }

    public function test_in_buy_mode_the_wallet_stays_open(): void
    {
        $tenant = $this->shop($this->channel(RequiredChannels::MODE_BUY));

        $out = $this->tap($tenant, 'menu:wallet', responses: []);
        $this->assertStringNotContainsString('gateok:', $out);
        $this->assertStringContainsString('wallet:topup', $out);
        $this->assertStringNotContainsString('gateok:', $this->tap($tenant, 'menu:invite', responses: []));
    }
}
