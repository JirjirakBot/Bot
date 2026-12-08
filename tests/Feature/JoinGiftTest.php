<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\JoinGiftClaim;
use App\Models\Tenant;
use App\Support\JoinGift;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🎁 هدیه عضویت» — one gift per customer per shop: offered to a new member after /start, kept in
 * «👤 حساب کاربری» until taken, claimed with one tap.
 */
class JoinGiftTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5551;

    private function shop(array $gift = [], array $branding = [], string $slug = 'shop'): Tenant
    {
        $tenant = Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T'.$slug, 'bot_username' => $slug.'bot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $gift === [] ? [] : [JoinGift::KEY => $gift], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function credit(int $amount = 20000): array
    {
        return ['enabled' => true, 'type' => JoinGift::CREDIT, 'amount' => $amount];
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first();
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

    // ── the button ──────────────────────────────────────────────────────

    public function test_the_account_card_offers_it_only_while_on_and_unclaimed(): void
    {
        $off = $this->shop(['enabled' => false, 'type' => JoinGift::CREDIT, 'amount' => 20000]);
        $this->assertStringNotContainsString('menu:joingift', $this->tap($off, 'menu:account'), 'hidden while off');

        $on = $this->shop($this->credit(), [], 'on');
        $this->assertStringContainsString('menu:joingift', $this->tap($on, 'menu:account'));

        $this->tap($on, 'menu:joingift');
        $this->assertStringNotContainsString('menu:joingift', $this->tap($on, 'menu:account'), 'gone once claimed');
    }

    public function test_a_new_member_is_offered_it_after_their_first_start_and_only_then(): void
    {
        $tenant = $this->shop($this->credit(15000));

        $first = $this->say($tenant, '/start', 7001);
        $this->assertStringContainsString('menu:joingift', $first, 'a brand-new member is offered the gift');
        $this->assertStringContainsString('هدیهٔ عضویت شماست', $first);

        $again = $this->say($tenant, '/start', 7001);
        $this->assertStringNotContainsString('هدیهٔ عضویت شماست', $again, 'a second /start is not a new member');

        $off = $this->shop(['enabled' => false, 'type' => JoinGift::CREDIT, 'amount' => 15000], [], 'off');
        $this->assertStringNotContainsString('menu:joingift', $this->say($off, '/start', 7002), 'nothing while the gift is off');
    }

    public function test_the_offer_is_claimable_straight_from_the_start_message(): void
    {
        $tenant = $this->shop($this->credit(15000));
        $this->say($tenant, '/start', 7003);

        $this->tap($tenant, 'menu:joingift', 7003);

        $this->assertSame(15000, (int) BotUser::where('tenant_id', $tenant->id)->where('telegram_id', 7003)->value('wallet_balance'));
    }

    // ── the claim ───────────────────────────────────────────────────────

    public function test_a_wallet_gift_is_credited_once_however_often_it_is_tapped(): void
    {
        $tenant = $this->shop($this->credit(25000));

        $first = $this->tap($tenant, 'menu:joingift');
        $second = $this->tap($tenant, 'menu:joingift');

        $this->assertSame(25000, (int) $this->customer($tenant)->wallet_balance);
        $this->assertSame(1, JoinGiftClaim::where('tenant_id', $tenant->id)->count());
        $this->assertStringContainsString('به کیف پول شما اضافه شد', $first);
        $this->assertStringContainsString('قبلاً دریافت کرده‌اید', $second);
    }

    /** A shop with no payment rail but the wallet (one balance, nothing «paid» in it) can give wallet credit. */
    public function test_a_wallet_only_shop_can_give_wallet_credit(): void
    {
        $tenant = $this->shop($this->credit(40000), ['payment_methods' => ['wallet' => true], 'switches' => ['wallet' => true]]);
        $user = $this->customer($tenant);

        $this->assertSame('ok', JoinGift::claim($tenant, $user)['status']);

        $this->assertSame(40000, (int) $user->fresh()->wallet_balance);
        $this->assertSame(1, $user->fresh()->walletTransactions()->count());
    }

    /** The unique key is the last word: a row that already exists answers `claimed`, nothing is paid. */
    public function test_a_claim_that_loses_the_race_pays_nothing(): void
    {
        $tenant = $this->shop($this->credit(10000));
        $user = $this->customer($tenant);
        JoinGiftClaim::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => JoinGift::CREDIT, 'amount' => 10000]);

        $this->assertSame('claimed', JoinGift::claim($tenant, $user)['status']);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);

        $this->expectException(UniqueConstraintViolationException::class);
        JoinGiftClaim::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => JoinGift::CREDIT, 'amount' => 10000]);
    }

    public function test_the_claim_itself_is_idempotent(): void
    {
        $tenant = $this->shop($this->credit(10000));
        $user = $this->customer($tenant);

        $this->assertSame('ok', JoinGift::claim($tenant, $user)['status']);
        $this->assertSame('claimed', JoinGift::claim($tenant, $user->fresh())['status']);
        $this->assertSame(10000, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_code_gift_mints_a_one_use_code_for_that_customer(): void
    {
        $tenant = $this->shop(['enabled' => true, 'type' => JoinGift::PERCENT, 'amount' => 15, 'days' => 7]);

        $out = $this->tap($tenant, 'menu:joingift');

        $claim = JoinGiftClaim::where('tenant_id', $tenant->id)->firstOrFail();
        $code = DiscountCode::where('tenant_id', $tenant->id)->where('code', $claim->code)->firstOrFail();
        $this->assertSame('percent', $code->type);
        $this->assertSame(15, (int) $code->value);
        $this->assertSame(1, (int) $code->max_uses);
        // …and theirs alone: one gift per ACCOUNT is one per account a person opens, unless the code
        // can only be spent by the account that claimed it.
        $this->assertSame((int) $this->customer($tenant)->telegram_id, (int) $code->owner_telegram_id);
        $this->assertStringContainsString($claim->code, $out);
        $this->assertSame(0, (int) $this->customer($tenant)->wallet_balance);
    }

    public function test_only_newcomers_when_the_shop_says_so(): void
    {
        $tenant = $this->shop(['enabled' => true, 'type' => JoinGift::CREDIT, 'amount' => 5000, 'new_only' => true,
            'enabled_at' => now()->addMinute()->toIso8601String()]);

        $this->assertStringNotContainsString('menu:joingift', $this->tap($tenant, 'menu:account'), 'an old customer does not see it');
        $out = $this->tap($tenant, 'menu:joingift');
        $this->assertStringContainsString('بعد از شروع این طرح', $out);
        $this->assertSame(0, JoinGiftClaim::count());
    }

    public function test_the_gift_waits_for_the_rules(): void
    {
        $tenant = $this->shop($this->credit(), ['rules' => ['enabled' => true, 'text' => 'قوانین', 'version' => 1, 'reaccept' => true]]);

        $out = $this->tap($tenant, 'menu:joingift');

        $this->assertStringContainsString('gateok:1', $out);
        $this->assertSame(0, JoinGiftClaim::count(), 'not given before the rules are accepted');

        $this->tap($tenant, 'gateok:1');
        $this->assertSame(1, JoinGiftClaim::count(), 'resumed after acceptance');
    }

    public function test_one_shops_claim_does_not_count_in_another(): void
    {
        $a = $this->shop($this->credit());
        $b = $this->shop($this->credit(), [], 'b');

        $this->tap($a, 'menu:joingift');

        $this->assertTrue(JoinGift::offeredTo($b, $this->customer($b)));
        $this->assertSame(['count' => 0, 'credit' => 0, 'codes' => 0], JoinGift::stats($b));
        $this->assertSame(1, JoinGift::stats($a)['count']);
    }

    // ── the seller ──────────────────────────────────────────────────────

    public function test_the_seller_sets_it_up_step_by_step(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('ابتدا مبلغ', $this->tap($tenant, 'jgtoggle', self::ADMIN), 'nothing to give yet');
        $this->assertFalse(JoinGift::config($tenant->fresh())['enabled']);

        $this->tap($tenant, 'jgtypeset:fixed', self::ADMIN);
        $this->tap($tenant, 'jgamount', self::ADMIN);
        $this->say($tenant, '۳۰۰۰۰', self::ADMIN);
        $this->tap($tenant, 'jgdays', self::ADMIN);
        $this->say($tenant, '10', self::ADMIN);
        $this->tap($tenant, 'jgtoggle', self::ADMIN);

        $config = JoinGift::config($tenant->fresh());
        $this->assertSame(JoinGift::FIXED, $config['type']);
        $this->assertSame(30000, $config['amount']);
        $this->assertSame(10, $config['days']);
        $this->assertTrue($config['enabled']);
        $this->assertNotNull($config['enabled_at']);

        $screen = $this->tap($tenant, 'admin:joingift', self::ADMIN);
        $this->assertStringContainsString('jgresetask', $screen);
        $this->tap($tenant, 'jgresetok', self::ADMIN);
        $this->assertFalse(JoinGift::ready($tenant->fresh()));
    }

    public function test_an_invalid_percentage_is_asked_again(): void
    {
        $tenant = $this->shop(['enabled' => false, 'type' => JoinGift::PERCENT, 'amount' => 0]);

        $this->tap($tenant, 'jgamount', self::ADMIN);
        $out = $this->say($tenant, '150', self::ADMIN);

        $this->assertStringContainsString('بین ۱ تا ۱۰۰', $out);
        $this->assertSame(0, JoinGift::config($tenant->fresh())['amount']);
        $this->assertSame('jgamount', BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null);
    }

    public function test_a_customer_cannot_change_the_gift(): void
    {
        $tenant = $this->shop($this->credit());

        $this->tap($tenant, 'jgtoggle');
        $this->tap($tenant, 'jgresetok');

        $this->assertTrue(JoinGift::ready($tenant->fresh()));
    }
}
