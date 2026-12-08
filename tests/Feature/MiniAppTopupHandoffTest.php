<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Support\MiniApp;
use App\Support\MiniAppInvoice;
use App\Support\RailLimits;
use App\Support\TopUpHandoff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The mini app's top-up when its own rails are out of range: a rail only the BOT serves (Stars here)
 * that accepts the amount gets the customer handed over to the bot, on the invoice for that amount;
 * only when nothing anywhere accepts it is it a 422 — naming the range that WOULD be accepted.
 */
class MiniAppTopupHandoffTest extends TestCase
{
    use RefreshDatabase;

    private const BUYER = 5551;

    private const TOKEN = '123456:HAND_TOKEN';

    /** @return array{Tenant, BotUser} */
    private function world(array $payment = []): array
    {
        $tenant = Tenant::create([
            'slug' => 'hand', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'handbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
            'switches' => ['bot' => true, 'sales' => true, 'payment_card' => true, 'payment_stars' => true],
            'payment_config' => array_merge([
                'card' => ['number' => '6037991234567893', 'holder' => 'علی رضایی'],
                'stars' => ['rate' => 1000],
            ], $payment),
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Sara']);
        RailLimits::set($tenant, 'card', '*', 0, 200000);

        return [$tenant->fresh(), $user];
    }

    private function topup(Tenant $tenant, BotUser $user, int $amount)
    {
        return $this->postJson("/app/{$tenant->slug}/api/topup", ['initData' => $this->initData($user), 'amount' => $amount]);
    }

    private function start(Tenant $tenant, string $payload): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::BUYER, 'type' => 'private'],
            'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'Sara'],
            'text' => '/start '.$payload,
            'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => 6]],
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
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
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    /**
     * «روش پرداخت»: every rail the customer may top up this amount with, in the shop's order — the ones the app
     * completes, and the bot-only ones marked for the bot — and `topup` takes exactly the one picked.
     */
    public function test_the_app_lists_every_rail_and_takes_the_one_picked(): void
    {
        [$tenant, $user] = $this->world();
        $rails = fn (int $amount) => $this->postJson("/app/{$tenant->slug}/api/topupRails", ['initData' => $this->initData($user), 'amount' => $amount])->assertOk();

        $both = $rails(100000)->json('rails');
        $this->assertSame([['card', true], ['stars', false]], array_map(fn ($r) => [$r['rail'], $r['inApp']], $both));
        // Over the card's range only Stars is left; nothing was created by asking.
        $this->assertSame(['stars'], array_column($rails(500000)->json('rails'), 'rail'));
        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->count());

        $pick = fn (string $rail) => $this->postJson("/app/{$tenant->slug}/api/topup", ['initData' => $this->initData($user), 'amount' => 100000, 'rail' => $rail]);
        // A bot-only rail: handed to the bot's invoice for this amount, never silently dropped.
        $pick('stars')->assertOk()->assertJsonPath('handoff', true)->assertJsonPath('botLink', 'https://t.me/handbot?start=topup_100000')
            ->assertJsonPath('rail', 'stars');
        $this->assertSame(0, Payment::where('tenant_id', $tenant->id)->count());
        // A rail the shop does not take: refused, nothing created.
        $pick('gateway')->assertStatus(422)->assertJsonPath('code', 'rail');
        $this->assertSame(0, Payment::where('tenant_id', $tenant->id)->count());
        // Card-to-card, in the app.
        $pick('card')->assertOk()->assertJsonPath('card', true);
        $this->assertSame(['card'], Payment::where('tenant_id', $tenant->id)->pluck('rail')->all());
    }

    public function test_with_pay_in_bot_on_the_app_lists_nothing_and_leaves_the_choice_to_the_bot(): void
    {
        [$tenant, $user] = $this->world();
        $tenant->update(['switches' => array_merge($tenant->switches ?? [], [MiniApp::PAY_IN_BOT => true])]);

        $this->postJson("/app/{$tenant->slug}/api/topupRails", ['initData' => $this->initData($user), 'amount' => 100000])->assertOk()
            ->assertJsonPath('payInBot', true)->assertJsonPath('rails', []);
    }

    public function test_a_bot_only_rail_in_range_hands_the_customer_to_the_bot_with_a_working_deep_link(): void
    {
        [$tenant, $user] = $this->world();

        $json = $this->topup($tenant, $user, 500000)->assertOk()->json();

        $this->assertTrue($json['handoff']);
        $this->assertSame('https://t.me/handbot?start=topup_500000', $json['botLink']);
        $this->assertSame('topup_500000', $json['payload']);
        $this->assertSame(500000, $json['amount']);
        $this->assertSame(0, Payment::where('tenant_id', $tenant->id)->count(), 'the webview created nothing');

        // The link lands on the invoice for that amount.
        $out = $this->start($tenant, $json['payload']);
        $this->assertStringContainsString('500,000', $out);
        $this->assertStringContainsString('پرداخت با استارز', $out);
        $order = Order::where('tenant_id', $tenant->id)->where('type', 'topup')->first();
        $this->assertSame(500000, (int) $order->amount);
        $this->assertSame($user->id, (int) $order->bot_user_id);
    }

    public function test_the_deep_link_re_checks_the_limits_the_bot_has(): void
    {
        [$tenant, $user] = $this->world();
        RailLimits::set($tenant, 'stars', '*', 0, 300000); // changed after the webview answered

        $out = $this->start($tenant, TopUpHandoff::payload(500000));

        $this->assertStringContainsString('500,000', $out);
        $this->assertStringContainsString('حداکثر', $out, 'the stars row is inert and says why');
        $this->assertStringNotContainsString('pay:'.Order::where('type', 'topup')->value('id').':stars', $out);
    }

    public function test_the_shop_can_send_wallet_topups_to_the_bot_even_when_an_in_app_method_is_available(): void
    {
        [$tenant, $user] = $this->world();
        $tenant->update(['switches' => $tenant->switches + ['miniapp_pay_in_bot' => true]]);

        $this->topup($tenant, $user, 100000)->assertOk()
            ->assertJsonPath('handoff', true)->assertJsonPath('payload', 'topup_100000')
            ->assertJsonMissingPath('payUrl');
        $this->assertFalse($tenant->botUsers()->findOrFail($user->id)->orders()->exists());
    }

    public function test_the_order_deep_link_opens_the_mini_app_buyers_existing_bot_invoice(): void
    {
        [$tenant, $user] = $this->world();
        $order = MiniAppInvoice::stamp(Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
        ]), MiniAppInvoice::PLAN);

        $out = $this->start($tenant, MiniAppInvoice::paymentPayload($order));
        $this->assertStringContainsString('روش پرداخت را انتخاب کنید', $out);

        $other = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5552]);
        $order->update(['bot_user_id' => $other->id]);
        $this->assertStringContainsString('این فاکتور برای پرداخت در دسترس نیست.', $this->start($tenant, MiniAppInvoice::paymentPayload($order)));
    }

    public function test_a_malformed_or_out_of_range_payload_never_makes_an_order(): void
    {
        [$tenant] = $this->world();

        foreach (['topup_abc', 'topup_', 'topup_5', 'topup_999999999999'] as $payload) {
            $this->start($tenant, $payload);
        }

        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->where('type', 'topup')->count());
    }

    public function test_no_rail_anywhere_takes_it_so_it_is_a_422_naming_the_overall_range(): void
    {
        [$tenant, $user] = $this->world();
        RailLimits::set($tenant, 'stars', '*', 0, 300000);

        $error = $this->topup($tenant, $user, 500000)->assertStatus(422)->json('error');

        $this->assertStringContainsString(RailLimits::describe(10000, 300000), $error);
    }

    public function test_a_rail_hidden_from_this_customer_is_not_counted(): void
    {
        [$tenant, $user] = $this->world();
        $user->update(['meta' => ['hidden_rails' => ['stars']]]);

        $res = $this->topup($tenant, $user->fresh(), 500000)->assertStatus(422);

        $this->assertArrayNotHasKey('handoff', $res->json());
        $this->assertStringContainsString(RailLimits::describe(10000, 200000), $res->json('error'));
    }

    public function test_a_group_range_decides_whether_the_bot_rail_counts(): void
    {
        [$tenant, $user] = $this->world();
        $group = UserGroup::create(['tenant_id' => $tenant->id, 'name' => 'VIP']);
        RailLimits::set($tenant, 'stars', (string) $group->id, 0, 100000);
        $user->update(['group_id' => $group->id]);

        $this->topup($tenant, $user->fresh(), 500000)->assertStatus(422);

        $user->update(['group_id' => null]);
        $this->assertTrue((bool) $this->topup($tenant, $user->fresh(), 500000)->json('handoff'));
    }

    public function test_an_unconfigured_bot_rail_is_not_a_hand_off(): void
    {
        [$tenant, $user] = $this->world(['stars' => ['rate' => 0]]);

        $this->topup($tenant, $user, 500000)->assertStatus(422);
    }
}
