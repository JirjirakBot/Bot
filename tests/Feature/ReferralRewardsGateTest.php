<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Support\ReferralGift;
use App\Support\ReferralRewards;
use App\Support\RequiredChannels;
use App\Support\ShopRules;
use App\Support\TelegramSender;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * An invite's rewards — the invitee's welcome credit and the referrer's join reward — wait for the
 * shop's gate (rules, forced-join channels): a referral link opened by accounts that never accept
 * anything pays nobody. Attributed at once, paid once on passing, never twice.
 */
class ReferralRewardsGateTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const REFERRER = 7101;

    private const INVITEE = 7250;

    private string $token = '111111:AAaaBBbbCCccDDddEEeeFFffGGgg';

    private function shop(array $branding = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => $this->token, 'bot_username' => 'shopbot',
            'branding' => array_merge([
                'name' => 'Shop', 'admin_ids' => [self::ADMIN],
                ReferralGift::MODE_KEY => ReferralGift::SIGNUP_CREDIT,
                ReferralGift::LEGACY_AMOUNT_KEY => 10000,
                ReferralRewards::JOIN_KEY => 5000,
            ], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::REFERRER, 'first_name' => 'R']);

        return $tenant;
    }

    private function rules(int $version = 1): array
    {
        return ['rules' => ['enabled' => true, 'text' => 'قانون ۱', 'version' => $version, 'reaccept' => true]];
    }

    private function channelAtStart(): array
    {
        return [
            RequiredChannels::PRIVATE_KEY => [['id' => -1001234567890, 'title' => 'VIP', 'invite' => 'https://t.me/+SECRET']],
            RequiredChannels::MODE_KEY => RequiredChannels::MODE_START,
        ];
    }

    private function member(string $status): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'result' => [
            'status' => $status, 'user' => ['id' => self::INVITEE, 'is_bot' => false, 'first_name' => 'C'],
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
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 999999)] + $payload));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= $r['request']->getUri()->getPath()."\n".urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function start(Tenant $tenant, string $payload = '', array $responses = []): string
    {
        $text = trim('/start '.$payload);

        return $this->pipeline($tenant, ['message' => [
            'message_id' => 3, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => self::INVITEE, 'type' => 'private'],
            'from' => ['id' => self::INVITEE, 'is_bot' => false, 'first_name' => 'C'],
            'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => 6]],
        ]], $responses);
    }

    private function tap(Tenant $tenant, string $data, array $responses = []): string
    {
        return $this->pipeline($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::INVITEE, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 77, 'date' => 1000, 'text' => 'screen',
                'chat' => ['id' => self::INVITEE, 'type' => 'private'],
                'from' => ['id' => self::INVITEE, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]], $responses);
    }

    private function invitee(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::INVITEE)->firstOrFail();
    }

    private function referrer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::REFERRER)->firstOrFail();
    }

    private function assertPaid(Tenant $tenant, bool $paid, string $why = ''): void
    {
        $this->assertSame($paid ? 10000 : 0, (int) $this->invitee($tenant)->wallet_balance, "invitee welcome {$why}");
        $this->assertSame($paid ? 5000 : 0, (int) $this->referrer($tenant)->wallet_balance, "referrer join reward {$why}");
    }

    public function test_with_no_gate_the_rewards_are_paid_on_the_start_as_before(): void
    {
        $tenant = $this->shop();

        $this->start($tenant, (string) self::REFERRER);

        $this->assertSame($this->referrer($tenant)->id, $this->invitee($tenant)->referrer_id);
        $this->assertPaid($tenant, true, 'with no gate');
        $this->assertArrayNotHasKey(ReferralRewards::PENDING, $this->invitee($tenant)->meta ?? []);
    }

    public function test_the_rules_gate_holds_the_rewards_until_accepted_then_pays_once(): void
    {
        $tenant = $this->shop($this->rules());

        $this->start($tenant, (string) self::REFERRER);
        $this->assertSame($this->referrer($tenant)->id, $this->invitee($tenant)->referrer_id, 'attributed at once');
        $this->assertPaid($tenant, false, 'before the rules are accepted');

        $this->tap($tenant, 'gateok:1');
        $this->assertPaid($tenant, true, 'after accepting');

        // Double tap, a redelivered /start with the same link, and re-accepting bumped rules.
        $this->tap($tenant, 'gateok:1');
        $this->start($tenant, (string) self::REFERRER);
        $tenant->forceFill(['branding' => array_merge($tenant->branding, $this->rules(2))])->save();
        $this->start($tenant->fresh(), (string) self::REFERRER);
        $this->tap($tenant->fresh(), 'gateok:2');
        $this->assertSame(2, ShopRules::acceptedVersion($tenant->fresh(), $this->invitee($tenant)));
        $this->assertPaid($tenant, true, 'paid exactly once');
    }

    public function test_a_start_mode_channel_holds_the_rewards_until_joined(): void
    {
        $tenant = $this->shop($this->channelAtStart());

        $this->start($tenant, (string) self::REFERRER, [$this->member('left'), $this->member('left')]);
        $this->assertPaid($tenant, false, 'not a member yet');

        $this->tap($tenant, 'gateok:0', [$this->member('left'), $this->member('left')]);
        $this->assertPaid($tenant, false, 'still not a member');

        $this->tap($tenant, 'gateok:0', [$this->member('member')]);
        $this->assertPaid($tenant, true, 'joined');

        $this->tap($tenant, 'gateok:0', [$this->member('member')]);
        $this->assertPaid($tenant, true, 'once');
    }

    public function test_joining_on_their_own_is_settled_on_the_next_gate_passed(): void
    {
        $tenant = $this->shop($this->channelAtStart());

        $this->start($tenant, (string) self::REFERRER, [$this->member('left'), $this->member('left')]);
        $this->assertPaid($tenant, false);

        // Never taps «✅»: simply comes back through /start once a member.
        $this->start($tenant, '', [$this->member('member'), $this->member('member')]);
        $this->assertPaid($tenant, true, 'settled on the next pass');
    }

    public function test_accepting_in_the_mini_app_pays_what_was_owed(): void
    {
        $tenant = $this->shop($this->rules());
        $this->start($tenant, (string) self::REFERRER);
        $this->assertPaid($tenant, false);

        TelegramSender::flushBots();
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        try {
            $this->postJson('/app/shop/api/rules', ['initData' => $this->initData(self::INVITEE), 'version' => 1])
                ->assertOk()->assertJsonPath('gate', null);
            $this->postJson('/app/shop/api/rules', ['initData' => $this->initData(self::INVITEE), 'version' => 1])->assertOk();
        } finally {
            BotFactory::fakeUsing(null);
            TelegramSender::flushBots();
        }

        $this->assertPaid($tenant, true, 'accepted in the mini app, paid once');
    }

    // ── «پاداش معرف به ازای هر عضویت» ────────────────────────────────────

    /** Only the join reward: no welcome gift, no milestone, so the referrer's balance is the reward. */
    private function joinShop(array $branding = []): Tenant
    {
        return $this->shop(array_merge([
            ReferralGift::MODE_KEY => ReferralGift::NONE,
            ReferralRewards::JOIN_KEY => 3000,
        ], $branding));
    }

    private function joinCredits(Tenant $tenant): int
    {
        return WalletTransaction::where('bot_user_id', $this->referrer($tenant)->id)->where('type', 'commission')->count();
    }

    public function test_a_new_member_through_the_gate_earns_the_referrer_the_join_reward_once(): void
    {
        $tenant = $this->joinShop($this->rules());

        $this->start($tenant, (string) self::REFERRER);
        $this->assertSame(0, (int) $this->referrer($tenant)->wallet_balance, 'nothing before the rules are accepted');

        $out = $this->tap($tenant, 'gateok:1');
        $this->assertSame(3000, (int) $this->referrer($tenant)->wallet_balance, 'paid on passing the gate');
        $this->assertStringContainsString('"chat_id":'.self::REFERRER, $out, 'the referrer is told');
        $this->assertStringContainsString('عضو', $out);

        // Double tap, a redelivered /start with the same link, a bare /start.
        $this->tap($tenant, 'gateok:1');
        $this->start($tenant, (string) self::REFERRER);
        $this->start($tenant);
        $this->assertSame(3000, (int) $this->referrer($tenant)->wallet_balance, 'paid exactly once');
        $this->assertSame(1, $this->joinCredits($tenant));
        $this->assertSame(0, (int) $this->invitee($tenant)->wallet_balance, 'the referrer is paid, not the invitee');
    }

    public function test_with_no_gate_the_join_reward_is_paid_on_the_start_and_only_once(): void
    {
        $tenant = $this->joinShop();

        $this->start($tenant, (string) self::REFERRER);
        $this->start($tenant, (string) self::REFERRER);

        $this->assertSame(3000, (int) $this->referrer($tenant)->wallet_balance);
        $this->assertSame(1, $this->joinCredits($tenant));
    }

    public function test_the_join_reward_is_off_by_default(): void
    {
        $tenant = $this->shop([ReferralGift::MODE_KEY => ReferralGift::NONE, ReferralRewards::JOIN_KEY => 0]);

        $this->start($tenant, (string) self::REFERRER);

        $this->assertSame($this->referrer($tenant)->id, $this->invitee($tenant)->referrer_id, 'still attributed');
        $this->assertSame(0, (int) $this->referrer($tenant)->wallet_balance);
        $this->assertSame(0, $this->joinCredits($tenant));
    }

    public function test_a_join_reward_of_zero_pays_nothing(): void
    {
        $tenant = $this->joinShop([ReferralRewards::JOIN_KEY => 0]);

        $this->start($tenant, (string) self::REFERRER);

        $this->assertSame(0, (int) $this->referrer($tenant)->wallet_balance);
        $this->assertSame(0, $this->joinCredits($tenant));
    }

    public function test_an_invitee_who_was_already_a_member_earns_nothing(): void
    {
        $tenant = $this->joinShop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::INVITEE, 'first_name' => 'C']);

        $this->start($tenant, (string) self::REFERRER);

        $this->assertSame($this->referrer($tenant)->id, $this->invitee($tenant)->referrer_id);
        $this->assertSame(0, (int) $this->referrer($tenant)->wallet_balance);
    }

    public function test_a_new_member_is_credited_once_even_if_the_link_is_opened_again(): void
    {
        $tenant = $this->shop();

        $this->start($tenant, (string) self::REFERRER);
        $this->start($tenant, (string) self::REFERRER);

        $this->assertPaid($tenant, true);
        $this->assertSame(1, WalletTransaction::where('bot_user_id', $this->invitee($tenant)->id)->count());
    }

    public function test_an_existing_customer_opening_a_ref_link_is_neither_attributed_nor_credited(): void
    {
        $tenant = $this->shop();
        $existing = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::INVITEE, 'first_name' => 'C']);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true])->id,
            'name' => 'P', 'duration_days' => 30, 'price_retail' => 1000, 'is_active' => true,
        ]);
        Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $existing->id, 'plan_id' => $plan->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT',
        ]);

        $this->start($tenant, (string) self::REFERRER);

        $this->assertNull($this->invitee($tenant)->referrer_id);
        $this->assertSame(0, (int) $this->invitee($tenant)->wallet_balance);
        $this->assertSame(0, (int) $this->referrer($tenant)->wallet_balance);
    }

    public function test_the_own_link_is_refused_and_pays_nothing(): void
    {
        $tenant = $this->shop();

        $this->start($tenant, (string) self::INVITEE);

        $this->assertNull($this->invitee($tenant)->referrer_id);
        $this->assertSame(0, (int) $this->invitee($tenant)->wallet_balance);
    }

    public function test_a_self_referral_or_a_loop_earns_nothing(): void
    {
        $tenant = $this->joinShop();

        // Their own link.
        $this->start($tenant, (string) self::INVITEE);
        $this->assertNull($this->invitee($tenant)->referrer_id);
        $this->assertSame(0, (int) $this->invitee($tenant)->wallet_balance);

        // The referrer was brought in by the invitee: opening the referrer's link is a loop.
        $this->referrer($tenant)->forceFill(['referrer_id' => $this->invitee($tenant)->id])->save();
        $this->start($tenant, (string) self::REFERRER);
        $this->assertNull($this->invitee($tenant)->referrer_id);
        $this->assertSame(0, (int) $this->referrer($tenant)->wallet_balance);
        $this->assertSame(0, (int) $this->invitee($tenant)->wallet_balance);
    }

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
}
