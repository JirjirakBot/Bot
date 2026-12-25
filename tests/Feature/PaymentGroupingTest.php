<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use App\Support\PaymentKeyboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The payment picker groups its rails (redesign item 9): more than one ready crypto rail sits behind
 * «🪙 ارز دیجیتال», more than one Iranian online gateway behind «🏦 درگاه آنلاین»; a single ready rail of a
 * kind stays a direct button. Order, limits and the shop's switches are untouched.
 */
class PaymentGroupingTest extends TestCase
{
    use RefreshDatabase;

    private function shop(array $config = [], array $switches = [], array $branding = []): Tenant
    {
        return Tenant::create([
            'slug' => 'pay'.random_int(1, 999999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:PAY'.random_int(1, 999999), 'switches' => $switches, 'payment_config' => $config,
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [1]], $branding),
        ]);
    }

    private function order(Tenant $tenant, int $amount = 200000): Order
    {
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => random_int(100000, 999999), 'first_name' => 'A']);

        return Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'pending',
            'amount' => $amount, 'currency' => 'IRT', 'meta' => [],
        ]);
    }

    /** @return list<string> */
    private function rows(Tenant $tenant, Order $order, ?string $group = null): array
    {
        $out = [];
        foreach (PaymentKeyboard::forOrder($tenant, $order->id, 'menu:buy', $group)->inline_keyboard as $row) {
            foreach ($row as $b) {
                $out[] = $b->text.' => '.($b->callback_data ?? '');
            }
        }

        return $out;
    }

    private const CRYPTO = ['nowpay' => ['api_key' => 'k', 'usd_irt_rate' => 200000], 'plisio' => ['api_key' => 'k', 'usd_irt_rate' => 200000]];

    public function test_two_ready_crypto_rails_collapse_behind_one_button(): void
    {
        $tenant = $this->shop(self::CRYPTO);
        $order = $this->order($tenant);

        $rows = $this->rows($tenant, $order);

        $this->assertContains("🪙 ارز دیجیتال => paygrp:{$order->id}:crypto", $rows);
        $this->assertNotContains("🪙 ارز دیجیتال (NowPayments) => pay:{$order->id}:nowpay", $rows);
        $this->assertSame([], array_values(array_filter($rows, fn ($r) => str_contains($r, ':plisio'))));
    }

    public function test_the_sublist_holds_the_grouped_rails_and_a_way_back(): void
    {
        $tenant = $this->shop(self::CRYPTO);
        $order = $this->order($tenant);

        $this->assertSame([
            "🪙 ارز دیجیتال (NowPayments) => pay:{$order->id}:nowpay",
            "🪙 ارز دیجیتال (Plisio) => pay:{$order->id}:plisio",
            "🔙 بازگشت => paygrp:{$order->id}:main",
        ], $this->rows($tenant, $order, 'crypto'));
    }

    public function test_a_single_ready_rail_stays_a_direct_button(): void
    {
        $tenant = $this->shop(['nowpay' => ['api_key' => 'k', 'usd_irt_rate' => 200000]]);
        $order = $this->order($tenant);

        $rows = $this->rows($tenant, $order);

        $this->assertContains("🪙 ارز دیجیتال (NowPayments) => pay:{$order->id}:nowpay", $rows);
        $this->assertSame([], array_values(array_filter($rows, fn ($r) => str_contains($r, 'paygrp'))));
    }

    public function test_a_rail_the_shop_switched_off_does_not_count_toward_the_group(): void
    {
        $tenant = $this->shop(self::CRYPTO, ['payment_plisio' => false]);
        $order = $this->order($tenant);

        $rows = $this->rows($tenant, $order);

        $this->assertContains("🪙 ارز دیجیتال (NowPayments) => pay:{$order->id}:nowpay", $rows, 'one ready rail: direct');
        $this->assertSame([], array_values(array_filter($rows, fn ($r) => str_contains($r, 'paygrp'))));
    }

    public function test_several_iranian_gateways_group_under_one_online_gateway_button(): void
    {
        $tenant = $this->shop(
            ['gateway' => ['merchant_id' => 'm'], 'tonpays' => ['api_key' => 'k'], 'cubepay' => ['api_token' => 't']],
            ['payment_tonpays' => true, 'payment_cubepay' => true],
        );
        $order = $this->order($tenant);

        $rows = $this->rows($tenant, $order);
        $this->assertContains("🏦 درگاه آنلاین => paygrp:{$order->id}:iran", $rows);

        $sub = $this->rows($tenant, $order, 'iran');
        $this->assertCount(4, $sub);
        $this->assertContains("🏦 درگاه پرداخت => pay:{$order->id}:gateway", $sub);
        $this->assertContains("🏦 درگاه تون‌پی => pay:{$order->id}:tonpays", $sub);
        $this->assertContains("🏦 درگاه کیوب‌پی => pay:{$order->id}:cubepay", $sub);
    }

    public function test_the_groups_sit_at_the_slot_of_their_first_member_in_the_shops_order(): void
    {
        $tenant = $this->shop(
            ['nowpay' => ['api_key' => 'k', 'usd_irt_rate' => 200000], 'plisio' => ['api_key' => 'k', 'usd_irt_rate' => 200000]],
            [],
            ['rail_order' => ['plisio', 'wallet', 'card', 'nowpay']],
        );
        $order = $this->order($tenant);

        $rows = $this->rows($tenant, $order);
        $group = array_search("🪙 ارز دیجیتال => paygrp:{$order->id}:crypto", $rows, true);
        $wallet = array_search("👛 پرداخت از کیف پول => wconfirm:{$order->id}", $rows, true);

        $this->assertNotFalse($group);
        $this->assertLessThan($wallet, $group, 'plisio was first, so the group is first');
    }

    public function test_cards_the_wallet_and_stars_are_never_grouped(): void
    {
        $tenant = $this->shop(self::CRYPTO);
        $order = $this->order($tenant);

        $rows = $this->rows($tenant, $order);

        $this->assertContains("👛 پرداخت از کیف پول => wconfirm:{$order->id}", $rows);
    }

    public function test_an_unknown_group_draws_the_full_keyboard(): void
    {
        $tenant = $this->shop(self::CRYPTO);
        $order = $this->order($tenant);

        $this->assertSame($this->rows($tenant, $order), $this->rows($tenant, $order, 'nonsense'));
    }

    /** @return string everything the bot sent for one tap from `$from` */
    private function tap(Tenant $tenant, string $data, int $from): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A']],
            ],
        ]));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    public function test_the_group_button_swaps_the_keyboard_of_the_same_message_and_back_restores_it(): void
    {
        $tenant = $this->shop(self::CRYPTO);
        $order = $this->order($tenant);
        $owner = (int) $order->botUser->telegram_id;

        $open = $this->tap($tenant, "paygrp:{$order->id}:crypto", $owner);
        $this->assertStringContainsString("pay:{$order->id}:plisio", $open);
        $this->assertStringContainsString("paygrp:{$order->id}:main", $open);

        $back = $this->tap($tenant, "paygrp:{$order->id}:main", $owner);
        $this->assertStringContainsString("paygrp:{$order->id}:crypto", $back, 'the full list again');
    }

    public function test_someone_elses_invoice_cannot_be_opened(): void
    {
        $tenant = $this->shop(self::CRYPTO);
        $order = $this->order($tenant);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 777001, 'first_name' => 'X']);

        $out = $this->tap($tenant, "paygrp:{$order->id}:crypto", 777001);

        $this->assertStringNotContainsString("pay:{$order->id}:plisio", $out);
        $this->assertStringContainsString('دیگر در دسترس نیست', $out);
    }
}
