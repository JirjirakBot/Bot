<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\GiftCode;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\GiftClaim;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The gift-code paths the feature tests had not walked: how the owner's numbers are read on create
 * and on edit, who may build codes at all, codes that are switched off or out of date, guessing, and
 * what the customer is told after a successful top-up.
 */
class GiftCodeEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private const CUSTOMER = 5150;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create([
            'slug' => 'giftshop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:GIFT', 'bot_username' => 'giftbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'O']);
    }

    /** @param  array<string, mixed>  $payload */
    private function send(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(string $data, int $from = self::OWNER, ?Tenant $tenant = null): string
    {
        return $this->send($tenant ?? $this->tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function say(string $text, int $from = self::OWNER, ?Tenant $tenant = null): string
    {
        return $this->send($tenant ?? $this->tenant, ['message' => [
            'message_id' => 2, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }

    private function card(array $attrs = []): GiftCode
    {
        return GiftCode::create(array_merge([
            'tenant_id' => $this->tenant->id, 'code' => 'NOWRUZ', 'kind' => GiftCode::KIND_WALLET,
            'amount' => 10000, 'max_uses' => 50, 'used_count' => 0, 'is_active' => true,
        ], $attrs));
    }

    private function customer(int $id = self::CUSTOMER, ?Tenant $tenant = null): BotUser
    {
        return BotUser::firstOrCreate(
            ['tenant_id' => ($tenant ?? $this->tenant)->id, 'telegram_id' => $id],
            ['first_name' => 'C'],
        );
    }

    private function redeem(string $code, int $id = self::CUSTOMER): string
    {
        $user = $this->customer($id);
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => 'gift'])]);

        return $this->say($code, $id);
    }

    /** The wallet wizard up to the amount step. */
    private function toAmountStep(string $code = 'SPRING'): void
    {
        $this->tap('giftnew');
        $this->say($code);
        $this->tap('gifttype:wallet');
    }

    private function initData(BotUser $user): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', (string) $this->tenant->bot_token, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    // ── the owner's numbers ─────────────────────────────────────────────

    public function test_a_zero_or_negative_or_worded_amount_is_asked_again_and_persian_digits_are_read(): void
    {
        $this->toAmountStep();

        foreach (['0', '-5000', '۵۰ هزار', '1.5'] as $typed) {
            $out = $this->say($typed);
            $this->assertStringContainsString('بیشتر از صفر', $out, "«{$typed}» was not refused");
        }
        $this->say('۵۰٬۰۰۰');
        $this->say('۱۰');

        $code = GiftCode::where('code', 'SPRING')->sole();
        $this->assertSame(50000, (int) $code->amount);
        $this->assertSame(10, (int) $code->max_uses);
    }

    public function test_editing_the_amount_reads_persian_digits_and_refuses_zero_minus_and_exponents(): void
    {
        $card = $this->card();

        $this->tap("gset:amount:{$card->id}");
        foreach (['0', '-5', '1e5', '1.5'] as $typed) {
            $this->assertStringContainsString('بیشتر از صفر', $this->say($typed), "«{$typed}» was not refused");
            $this->assertSame(10000, (int) $card->fresh()->amount);
        }
        $this->say('۲۵۰۰۰');
        $this->assertSame(25000, (int) $card->fresh()->amount);
    }

    public function test_editing_the_cap_reads_persian_digits_and_zero_is_unlimited(): void
    {
        $card = $this->card();

        $this->tap("gset:max_uses:{$card->id}");
        $this->assertStringContainsString('با رقم', $this->say('-3'));
        $this->assertSame(50, (int) $card->fresh()->max_uses);
        $this->say('۳۰');
        $this->assertSame(30, (int) $card->fresh()->max_uses);

        $this->tap("gset:max_uses:{$card->id}");
        $this->say('۰');
        $this->assertNull($card->fresh()->max_uses);
    }

    /**
     * The cap was the one number still read by the lenient parser, which keeps every digit and drops
     * the rest: «1e5» was a code for 15 people, «ده5» for 5. And neither number had a ceiling — the
     * cap column is 32-bit (a 500 on MySQL past four billion) and one typo of extra zeros on the
     * amount went out as a fortune.
     */
    public function test_the_cap_and_the_amount_are_read_strictly_and_bounded(): void
    {
        $this->toAmountStep('BOUNDS');
        $this->assertStringContainsString('بیشتر از صفر', $this->say('10000000000000'), 'a typo of extra zeros on the amount');
        $this->say('۵۰٬۰۰۰');
        foreach (['1e5', 'ده5', '12abc', '1,5', '5000000000'] as $typed) {
            $this->assertStringContainsString('با رقم', $this->say($typed), "«{$typed}» was not refused");
        }
        $this->assertSame(0, GiftCode::where('code', 'BOUNDS')->count());
        $this->say('۱٬۰۰۰');
        $this->assertSame(1000, (int) GiftCode::where('code', 'BOUNDS')->value('max_uses'));

        $card = $this->card();
        $this->tap("gset:max_uses:{$card->id}");
        $this->assertStringContainsString('با رقم', $this->say('1e5'));
        $this->assertSame(50, (int) $card->fresh()->max_uses);
    }

    // ── who builds codes ────────────────────────────────────────────────

    public function test_a_reseller_cannot_build_codes_in_their_own_bot_that_could_never_be_redeemed_there(): void
    {
        $sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'parent_tenant_id' => $this->tenant->id,
            'status' => 'active', 'currency' => 'IRT', 'bot_token' => '1:SUB', 'bot_username' => 'subbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [7001]],
        ]);
        $agent = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 7001, 'first_name' => 'R']);
        Reseller::create(['tenant_id' => $sub->id, 'parent_tenant_id' => $this->tenant->id, 'bot_user_id' => $agent->id, 'tier' => 'normal', 'status' => 'active']);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 7001, 'first_name' => 'R']);

        $list = $this->tap('admin:gift', 7001, $sub);
        $this->assertStringNotContainsString('giftnew', $list, 'the gift list is the shop owner\'s');

        $this->tap('giftnew', 7001, $sub);
        $this->say('MYCODE', 7001, $sub);
        $this->assertSame(0, GiftCode::where('tenant_id', $sub->id)->count());
    }

    // ── redeeming ───────────────────────────────────────────────────────

    public function test_a_switched_off_or_expired_wallet_code_credits_nothing(): void
    {
        $this->card(['code' => 'OFFCODE', 'is_active' => false]);
        $this->card(['code' => 'OLDCODE', 'expires_at' => now()->subDay()]);

        $this->assertStringContainsString('معتبر نیست', $this->redeem('OFFCODE'));
        $this->assertStringContainsString('معتبر نیست', $this->redeem('OLDCODE'));
        $this->assertSame(0, (int) $this->customer()->fresh()->wallet_balance);
    }

    public function test_a_code_typed_in_lower_case_or_with_spaces_redeems(): void
    {
        $this->card();

        $this->assertStringContainsString('اعمال شد', $this->redeem(' now ruz '));
        $this->assertSame(10000, (int) $this->customer()->fresh()->wallet_balance);
    }

    public function test_an_unlimited_code_serves_many_people_once_each(): void
    {
        $card = $this->card(['max_uses' => null]);

        foreach (range(1, 5) as $i) {
            $this->assertStringContainsString('اعمال شد', $this->redeem('NOWRUZ', 6000 + $i));
        }
        $this->assertSame(5, (int) $card->fresh()->used_count);
    }

    public function test_the_success_message_names_what_was_credited_and_offers_a_way_on(): void
    {
        $this->card(['amount' => 12345]);

        $out = $this->redeem('NOWRUZ');

        $this->assertStringContainsString('12,345 تومان به کیف پول', $out);
        $this->assertStringContainsString('menu:wallet', $out);
    }

    public function test_guessing_codes_is_paused_after_ten_misses_in_the_bot_and_the_mini_app(): void
    {
        $this->card();

        foreach (range(1, GiftClaim::MAX_MISSES) as $i) {
            $this->assertStringContainsString('معتبر نیست', $this->redeem("WRONG{$i}"));
        }
        // Even the right code is refused while guessing is paused…
        $this->assertStringContainsString('از حد مجاز گذشت', $this->redeem('NOWRUZ'));
        $this->assertSame(0, (int) $this->customer()->fresh()->wallet_balance);

        // …through the other door too: one count per person.
        $this->postJson("/app/{$this->tenant->slug}/api/wallet", ['initData' => $this->initData($this->customer()), 'op' => 'gift', 'code' => 'NOWRUZ'])
            ->assertStatus(429);

        // Somebody else is not affected.
        $this->assertStringContainsString('اعمال شد', $this->redeem('NOWRUZ', 6100));

        // And the pause ends.
        $this->travel(GiftClaim::MISS_WINDOW_SECONDS + 1)->seconds();
        $this->assertStringContainsString('اعمال شد', $this->redeem('NOWRUZ'));
    }

    public function test_the_mini_app_reports_the_amount_actually_credited(): void
    {
        $this->card(['amount' => 7000]);

        $this->postJson("/app/{$this->tenant->slug}/api/wallet", ['initData' => $this->initData($this->customer()), 'op' => 'gift', 'code' => 'NOWRUZ'])
            ->assertOk()->assertJson(['ok' => true, 'amount' => 7000, 'wallet' => 7000]);
    }
}
