<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\ReferralGift;
use App\Support\RequiredChannels;
use App\Support\TenantContext;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📢 عضویت اجباری: معاف» — an admin lets ONE customer past the forced channel join, from their card.
 *
 * The flag is read where membership is asked (RequiredChannels::missing), so the /start gate, the
 * purchase gate and the referral payout gate all honour it without asking Telegram.
 */
class ForcedJoinExemptTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5551;

    private const REFERRER = 7101;

    private int $shops = 0;

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "exempt{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "{$n}11111:AAaaBBbbCCccDDdd", 'bot_username' => "exemptbot{$n}",
            'branding' => array_merge([
                'name' => 'Shop', 'admin_ids' => [self::ADMIN],
                'channels' => ['@shopnews'], RequiredChannels::MODE_KEY => RequiredChannels::MODE_START,
            ], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    private function member(string $status): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'result' => [
            'status' => $status, 'user' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
        ]]));
    }

    private function pipeline(Tenant $tenant, array $payload, array $responses = []): string
    {
        $tenant = $tenant->fresh();
        $bot = Nutgram::fake(responses: $responses);
        BotHandlers::register($bot, $tenant);
        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $update = $hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class);
        TenantContext::for($tenant, fn () => $bot->processUpdate($update));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= $r['request']->getUri()->getPath()."\n".urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER, array $responses = []): string
    {
        return $this->pipeline($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 77, 'date' => 1000, 'text' => 'screen',
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]], $responses);
    }

    private function start(Tenant $tenant, string $payload = '', array $responses = []): string
    {
        $text = trim('/start '.$payload);

        return $this->pipeline($tenant, ['message' => [
            'message_id' => 3, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => 6]],
        ]], $responses);
    }

    public function test_an_exempt_customer_passes_start_and_buy_without_joining(): void
    {
        $tenant = $this->shop();
        $id = $this->customer($tenant)->id;

        $card = $this->tap($tenant, "ausjoinex:{$id}", self::ADMIN);
        $this->assertTrue(RequiredChannels::exempt($this->customer($tenant)));
        $this->assertStringContainsString('عضویت اجباری: معاف', $card);
        $this->assertStringContainsString('معاف از عضویت اجباری', $card);
        $this->assertTrue(AuditLog::where('tenant_id', $tenant->id)->where('action', 'user.join_exempt')
            ->where('actor_id', self::ADMIN)->where('subject_id', $id)->exists());

        // No getChatMember answer is queued: Telegram is not asked at all (an unanswered ask fails open).
        $menu = $this->start($tenant);
        $this->assertStringNotContainsString('getChatMember', $menu, 'membership is not asked of an exempt customer');
        $this->assertStringContainsString('menu:buy', $menu, 'straight to the menu');

        $buy = $this->tap($tenant, 'menu:buy');
        $this->assertStringNotContainsString('getChatMember', $buy);
        $this->assertStringNotContainsString('gateok:', $buy, 'no join gate at the purchase');
    }

    public function test_lifting_the_exemption_puts_the_gate_back(): void
    {
        $tenant = $this->shop();
        $id = $this->customer($tenant)->id;

        $this->tap($tenant, "ausjoinex:{$id}", self::ADMIN);
        $card = $this->tap($tenant, "ausjoinex:{$id}", self::ADMIN);
        $this->assertFalse(RequiredChannels::exempt($this->customer($tenant)));
        $this->assertStringContainsString('عضویت اجباری: لازم', $card);
        $this->assertTrue(AuditLog::where('tenant_id', $tenant->id)->where('action', 'user.join_required')->where('subject_id', $id)->exists());

        $menu = $this->start($tenant, '', [$this->member('left')]);
        $this->assertStringContainsString('https://t.me/shopnews', $menu);
        $this->assertStringNotContainsString('menu:buy', $menu);

        $buy = $this->tap($tenant, 'menu:buy', responses: [$this->member('left')]);
        $this->assertStringContainsString('gateok:', $buy);
    }

    public function test_a_customer_cannot_exempt_themselves(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'ausjoinex:'.$this->customer($tenant)->id);

        $this->assertFalse(RequiredChannels::exempt($this->customer($tenant)));
        $this->assertSame(0, AuditLog::where('action', 'user.join_exempt')->count());
    }

    public function test_an_admin_cannot_exempt_another_shops_customer(): void
    {
        $tenant = $this->shop();
        $other = $this->shop();

        $this->tap($tenant, 'ausjoinex:'.$this->customer($other)->id, self::ADMIN);

        $this->assertFalse(RequiredChannels::exempt($this->customer($other)));
        $this->assertSame(0, AuditLog::where('action', 'user.join_exempt')->count());
    }

    public function test_an_exempt_invitee_is_through_the_referral_gate(): void
    {
        $tenant = $this->shop([
            ReferralGift::MODE_KEY => ReferralGift::SIGNUP_CREDIT,
            ReferralGift::LEGACY_AMOUNT_KEY => 10000,
            'referral_join_reward' => 5000,
        ]);
        $this->customer($tenant)->delete();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::REFERRER, 'first_name' => 'R']);

        $this->start($tenant, (string) self::REFERRER, [$this->member('left'), $this->member('left')]);
        $this->assertSame(0, (int) $this->customer($tenant)->wallet_balance, 'held while not a member');

        $this->tap($tenant, 'ausjoinex:'.$this->customer($tenant)->id, self::ADMIN);
        $this->assertStringNotContainsString('getChatMember', $this->start($tenant), 'passed without asking Telegram');

        $this->assertSame(10000, (int) $this->customer($tenant)->wallet_balance, 'the exempt invitee is paid');
        $referrer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::REFERRER)->first();
        $this->assertSame(5000, (int) $referrer->wallet_balance, 'and the referrer');
    }
}
