<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Jobs\DeliverReceiptForReviewJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Support\PaymentKeyboard;
use App\Support\RailLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📏 حداقل و حداکثر مبلغ» — per-rail amount range, default + per customer group.
 *
 * What costs money if it fails: a customer outside the range neither SEES the rail as payable nor can
 * pay through it from an old invoice button, a receipt for an out-of-range card invoice is not filed,
 * the mini app does not hand out the card/pay URL, and a provider's own floor can never be lowered.
 */
class RailLimitsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const BUYER = 5551;

    private const TOKEN = '123456:RLIM_TOKEN';

    private int $shops = 0;

    private function world(array $branding = []): array
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "rlim{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => $n === 1 ? self::TOKEN : "1:T{$n}", 'bot_username' => "rlimbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
            'switches' => ['bot' => true, 'sales' => true, 'payment_card' => true, 'payment_customgw' => true],
            'payment_config' => ['card' => ['number' => '6037991234567893', 'holder' => 'علی رضایی']],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Sara']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT',
        ]);

        return [$tenant, $user, $order];
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);
    }

    private function send(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'text' => $text,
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

    private function keyboardJson(Tenant $tenant, Order $order): string
    {
        return json_encode(PaymentKeyboard::forOrder($tenant->fresh(), $order->id, 'menu:main'), JSON_UNESCAPED_UNICODE);
    }

    private function photo(Tenant $tenant, string $unique = 'U1', int $from = self::BUYER): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 3, 'date' => time(),
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Sara'],
            'photo' => [['file_id' => 'F-'.$unique, 'file_unique_id' => $unique, 'width' => 10, 'height' => 10]],
        ]]);
    }

    private function openCardInvoice(Tenant $tenant, Order $order): Payment
    {
        $this->tap($tenant->fresh(), "pay:{$order->id}:card", self::BUYER);

        return Payment::where('order_id', $order->id)->where('rail', 'card')->sole();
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

    private function group(Tenant $tenant, string $name = 'VIP'): UserGroup
    {
        return UserGroup::create(['tenant_id' => $tenant->id, 'name' => $name]);
    }

    // ── the rule ────────────────────────────────────────────────────────

    public function test_default_applies_to_everybody_and_a_group_rule_replaces_it_for_that_group(): void
    {
        [$tenant, $user] = $this->world();
        $vip = $this->group($tenant);

        $this->assertTrue(RailLimits::set($tenant, 'card', '*', 100000, 1000000));
        $this->assertTrue(RailLimits::set($tenant->fresh(), 'card', (string) $vip->id, 0, 5000000));
        $tenant = $tenant->fresh();

        $this->assertSame(['min' => 100000, 'max' => 1000000], RailLimits::effective($tenant, $user, 'card'));

        $user->forceFill(['group_id' => $vip->id])->save();
        $this->assertSame(['min' => 0, 'max' => 5000000], RailLimits::effective($tenant, $user->fresh(), 'card'));

        // A group without a row of its own follows the default.
        $other = $this->group($tenant, 'Other');
        $user->forceFill(['group_id' => $other->id])->save();
        $this->assertSame(['min' => 100000, 'max' => 1000000], RailLimits::effective($tenant, $user->fresh(), 'card'));
    }

    public function test_min_above_max_is_refused_and_the_wallet_and_unknown_rails_have_no_limits(): void
    {
        [$tenant] = $this->world();

        $this->assertFalse(RailLimits::set($tenant, 'card', '*', 500, 100));
        $this->assertFalse(RailLimits::set($tenant, 'wallet', '*', 1, 2));
        $this->assertFalse(RailLimits::set($tenant, 'nope', '*', 1, 2));
        $this->assertFalse(RailLimits::set($tenant, 'card', 'x', 1, 2));
        $this->assertArrayNotHasKey(RailLimits::KEY, $tenant->fresh()->branding);
    }

    public function test_a_provider_floor_can_be_raised_but_never_lowered(): void
    {
        [$tenant, $user] = $this->world();

        RailLimits::set($tenant, 'tonpays', '*', 5000, 0);
        $this->assertSame(20000, RailLimits::effective($tenant->fresh(), $user, 'tonpays')['min'], 'below TonPays floor');

        RailLimits::set($tenant->fresh(), 'tonpays', '*', 50000, 0);
        $this->assertSame(50000, RailLimits::effective($tenant->fresh(), $user, 'tonpays')['min']);

        // Even a group «no limit» override cannot go under the provider's own floor.
        $vip = $this->group($tenant);
        RailLimits::set($tenant->fresh(), 'tonpays', (string) $vip->id, 0, 0);
        $user->forceFill(['group_id' => $vip->id])->save();
        $this->assertSame(20000, RailLimits::effective($tenant->fresh(), $user->fresh(), 'tonpays')['min']);
    }

    public function test_clearing_the_default_removes_the_rule_but_a_group_zero_rule_stays(): void
    {
        [$tenant] = $this->world();
        $vip = $this->group($tenant);
        RailLimits::set($tenant, 'card', '*', 1000, 0);
        RailLimits::set($tenant->fresh(), 'card', (string) $vip->id, 0, 0);
        RailLimits::set($tenant->fresh(), 'card', '*', 0, 0);

        $this->assertNull(RailLimits::stored($tenant->fresh(), 'card', '*'));
        $this->assertSame(['min' => 0, 'max' => 0], RailLimits::stored($tenant->fresh(), 'card', (string) $vip->id));
    }

    // ── the keyboard and the tap ────────────────────────────────────────

    public function test_an_out_of_range_rail_is_drawn_inert_with_its_reason_and_the_in_range_amount_pays(): void
    {
        [$tenant, , $order] = $this->world(); // order is 250 000
        RailLimits::set($tenant, 'card', '*', 300000, 0);

        $json = $this->keyboardJson($tenant, $order);
        $this->assertStringNotContainsString("pay:{$order->id}:card", $json);
        $this->assertStringContainsString('حداقل', $json);

        RailLimits::set($tenant->fresh(), 'card', '*', 100000, 250000);
        $this->assertStringContainsString("pay:{$order->id}:card", $this->keyboardJson($tenant, $order));

        RailLimits::set($tenant->fresh(), 'card', '*', 0, 200000);
        $json = $this->keyboardJson($tenant, $order);
        $this->assertStringNotContainsString("pay:{$order->id}:card", $json);
        $this->assertStringContainsString('حداکثر', $json);
    }

    public function test_the_group_rule_decides_what_that_customer_sees(): void
    {
        [$tenant, $user, $order] = $this->world();
        $vip = $this->group($tenant);
        RailLimits::set($tenant, 'card', '*', 0, 100000);
        RailLimits::set($tenant->fresh(), 'card', (string) $vip->id, 0, 0);

        $this->assertStringNotContainsString("pay:{$order->id}:card", $this->keyboardJson($tenant, $order));

        $user->forceFill(['group_id' => $vip->id])->save();
        $this->assertStringContainsString("pay:{$order->id}:card", $this->keyboardJson($tenant, $order));
    }

    public function test_every_rail_out_of_range_still_gives_the_customer_a_way_forward(): void
    {
        [$tenant, , $order] = $this->world();
        $tenant->update(['switches' => array_merge($tenant->switches, ['payment_wallet' => false])]);
        RailLimits::set($tenant->fresh(), 'card', '*', 0, 1000);

        $json = $this->keyboardJson($tenant, $order);
        $this->assertStringContainsString('حداکثر', $json);
        $this->assertStringContainsString('menu:support', $json);
    }

    public function test_an_old_button_cannot_get_past_the_limit_and_no_payment_is_opened(): void
    {
        [$tenant, , $order] = $this->world();
        RailLimits::set($tenant, 'card', '*', 300000, 0);

        $body = $this->tap($tenant->fresh(), "pay:{$order->id}:card", self::BUYER);

        $this->assertStringContainsString('حداقل مبلغ پرداخت', $body);
        $this->assertStringNotContainsString('6037991234567893', $body);
        $this->assertSame(0, Payment::where('order_id', $order->id)->count());
    }

    public function test_a_wallet_topup_order_is_held_to_the_same_range(): void
    {
        [$tenant, $user] = $this->world();
        RailLimits::set($tenant, 'card', '*', 0, 100000);
        $topup = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'topup', 'status' => 'pending',
            'amount' => 400000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true],
        ]);

        $this->assertStringNotContainsString("pay:{$topup->id}:card", $this->keyboardJson($tenant, $topup));
        $this->tap($tenant->fresh(), "pay:{$topup->id}:card", self::BUYER);
        $this->assertSame(0, Payment::where('order_id', $topup->id)->count());
    }

    public function test_a_reseller_sub_bot_has_its_own_rules_and_inherits_nothing(): void
    {
        [$tenant, , $order] = $this->world();
        RailLimits::set($tenant, 'card', '*', 999999999, 0);

        $sub = Tenant::create([
            'slug' => 'rlimsub', 'name' => 'Sub', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:RS', 'bot_username' => 'rlimsubbot', 'parent_tenant_id' => $tenant->id,
            'branding' => ['name' => 'Sub'], 'switches' => ['bot' => true, 'sales' => true, 'payment_card' => true],
            'payment_config' => ['card' => ['number' => '6037991234567893', 'holder' => 'x']],
        ]);
        $u = BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => 77, 'first_name' => 'S']);
        $o = Order::create(['tenant_id' => $sub->id, 'bot_user_id' => $u->id, 'type' => 'new', 'status' => 'pending', 'amount' => 1000, 'currency' => 'IRT']);

        $this->assertStringContainsString("pay:{$o->id}:card", $this->keyboardJson($sub, $o));
        $this->assertSame(['min' => 0, 'max' => 0], RailLimits::effective($sub, $u, 'card'));
        unset($order);
    }

    // ── a receipt for an invoice opened before the limit ────────────────

    public function test_a_receipt_for_an_invoice_that_is_now_out_of_range_is_refused(): void
    {
        Bus::fake([DeliverReceiptForReviewJob::class]);
        [$tenant, $user, $order] = $this->world();
        $payment = $this->openCardInvoice($tenant, $order);

        RailLimits::set($tenant->fresh(), 'card', '*', 0, 100000);
        $body = $this->photo($tenant->fresh());

        $this->assertStringContainsString('حداکثر مبلغ پرداخت', $body);
        $this->assertStringContainsString('menu:support', $body);
        $this->assertNull($payment->fresh()->receipt_path);
        Bus::assertNotDispatched(DeliverReceiptForReviewJob::class);
        unset($user);
    }

    // ── the mini app ────────────────────────────────────────────────────

    public function test_the_mini_app_topup_says_why_when_every_rail_is_out_of_range_and_serves_the_card_inside_it(): void
    {
        [$tenant, $user] = $this->world();
        RailLimits::set($tenant, 'card', '*', 0, 200000);

        $this->postJson("/app/{$tenant->slug}/api/topup", ['initData' => $this->initData($user), 'amount' => 500000])
            ->assertStatus(422)
            ->assertJsonPath('error', fn ($e) => str_contains($e, 'مبلغ مجاز شارژ'));
        $this->assertSame(0, Payment::where('tenant_id', $tenant->id)->count());

        $this->postJson("/app/{$tenant->slug}/api/topup", ['initData' => $this->initData($user), 'amount' => 150000])
            ->assertOk()->assertJson(['card' => true]);
    }

    public function test_the_mini_app_refuses_a_receipt_for_a_card_payment_that_is_now_out_of_range(): void
    {
        Storage::fake();
        Bus::fake([DeliverReceiptForReviewJob::class]);
        [$tenant, $user] = $this->world();

        $pending = $this->postJson("/app/{$tenant->slug}/api/topup", ['initData' => $this->initData($user), 'amount' => 500000])
            ->assertOk()->json('paymentId');

        RailLimits::set($tenant->fresh(), 'card', '*', 0, 100000);

        $this->post("/app/{$tenant->slug}/api/receipt", [
            'initData' => $this->initData($user), 'payment' => $pending,
            'receipt' => UploadedFile::fake()->image('r.png', 20, 20),
        ], ['Accept' => 'application/json'])->assertStatus(403);
        $this->assertNull(Payment::find($pending)->receipt_path);
    }

    // ── the admin wizard ────────────────────────────────────────────────

    public function test_the_default_wizard_saves_min_then_max_and_can_be_skipped(): void
    {
        [$tenant] = $this->world();

        $this->assertStringContainsString('card', $this->tap($tenant, 'admin:raillimits'));
        $this->tap($tenant, 'rlimset:card:*');
        $this->send($tenant->fresh(), '۵۰۰۰۰');
        $body = $this->send($tenant->fresh(), '2000000');

        $this->assertStringContainsString('ذخیره شد', $body);
        $this->assertSame(['min' => 50000, 'max' => 2000000], RailLimits::stored($tenant->fresh(), 'card', '*'));

        // Skip the min, keep a max.
        $this->tap($tenant->fresh(), 'rlimset:card:*');
        $this->tap($tenant->fresh(), 'rlimskipmin');
        $this->send($tenant->fresh(), '900000');
        $this->assertSame(['min' => 0, 'max' => 900000], RailLimits::stored($tenant->fresh(), 'card', '*'));

        // Skip both: no limit at all.
        $this->tap($tenant->fresh(), 'rlimset:card:*');
        $this->tap($tenant->fresh(), 'rlimskipmin');
        $this->tap($tenant->fresh(), 'rlimskipmax');
        $this->assertNull(RailLimits::stored($tenant->fresh(), 'card', '*'));
    }

    public function test_a_max_below_the_min_is_asked_again_and_a_bad_number_too(): void
    {
        [$tenant] = $this->world();
        $this->tap($tenant, 'rlimset:card:*');
        $this->send($tenant->fresh(), '500000');

        $this->assertStringContainsString('نباید از حداقل', $this->send($tenant->fresh(), '1000'));
        $this->assertNull(RailLimits::stored($tenant->fresh(), 'card', '*'));
        $this->assertStringContainsString('فقط با عدد', $this->send($tenant->fresh(), 'abc'));

        $this->send($tenant->fresh(), '800000');
        $this->assertSame(['min' => 500000, 'max' => 800000], RailLimits::stored($tenant->fresh(), 'card', '*'));
    }

    public function test_a_group_override_is_added_picked_from_a_list_edited_and_deleted_with_a_confirm(): void
    {
        [$tenant] = $this->world();
        $vip = $this->group($tenant);

        $this->assertStringContainsString("rlimset:card:{$vip->id}", $this->tap($tenant, 'rlimadd:card'));
        $this->tap($tenant->fresh(), "rlimset:card:{$vip->id}");
        $this->send($tenant->fresh(), '1000');
        $this->send($tenant->fresh(), '3000');
        $this->assertSame(['min' => 1000, 'max' => 3000], RailLimits::stored($tenant->fresh(), 'card', (string) $vip->id));

        $view = $this->tap($tenant->fresh(), 'rlimview:card');
        $this->assertStringContainsString("rlimdelask:card:{$vip->id}", $view);
        // The group already has a rule, so it is no longer offered as new.
        $this->assertStringNotContainsString("rlimset:card:{$vip->id}", $this->tap($tenant->fresh(), 'rlimadd:card'));

        $this->tap($tenant->fresh(), "rlimdelask:card:{$vip->id}");
        $this->assertNotNull(RailLimits::stored($tenant->fresh(), 'card', (string) $vip->id), 'asking does not delete');
        $this->tap($tenant->fresh(), "rlimdelok:card:{$vip->id}");
        $this->assertNull(RailLimits::stored($tenant->fresh(), 'card', (string) $vip->id));
    }

    public function test_another_shops_group_cannot_be_used_and_a_customer_cannot_open_the_screens(): void
    {
        [$tenant] = $this->world();
        [$other] = $this->world();
        $foreign = $this->group($other, 'Foreign');

        $this->tap($tenant, "rlimset:card:{$foreign->id}");
        $this->assertNull($this->meta($tenant, 'rlim_wizard'));

        $this->tap($tenant->fresh(), 'rlimset:card:*', self::BUYER);
        $this->assertNull(RailLimits::stored($tenant->fresh(), 'card', '*'));
        $this->assertNull($this->meta($tenant, 'rlim_wizard', self::BUYER));
    }

    public function test_cancel_leaves_the_wizard_and_saves_nothing(): void
    {
        [$tenant] = $this->world();
        $this->tap($tenant, 'rlimset:card:*');
        $this->send($tenant->fresh(), '500000');
        $this->tap($tenant->fresh(), 'cancel');

        $this->assertNull($this->meta($tenant, 'awaiting'));
        $this->assertNull($this->meta($tenant, 'rlim_wizard'));
        $this->assertNull(RailLimits::stored($tenant->fresh(), 'card', '*'));
    }

    private function meta(Tenant $tenant, string $key, int $tid = self::ADMIN): mixed
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $tid)->first()?->meta[$key] ?? null;
    }
}
