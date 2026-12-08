<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\TopUpPresets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «این ۴ تا پیش فرض رو میشه تغییر داد؟» — the add-volume / add-days quick picks, set by the shop.
 *
 * The admin side is a list with ➕ and a 🗑 per item, one typed number per step, cancelable; the
 * customer side reads the list; and the order builder is NOT loosened — a forged amount outside the
 * range it has always accepted is still refused.
 */
class TopUpPresetsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private int $people = 0;

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;

        return Tenant::create([
            'slug' => "tpshop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:TP{$n}", 'bot_username' => "tpbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN], 'price_per_gb' => 5000, 'price_per_day' => 1000], $branding),
        ]);
    }

    private function service(Tenant $tenant): Account
    {
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P',
            'base_url' => 'http://tp'.$this->shops.'-'.random_int(1, 99999).'.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $customer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => 5000 + (++$this->people), 'first_name' => 'C',
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'external_id' => 'e'.$order->id, 'sub_token' => 't'.$order->id,
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 50,
            'expires_at' => now()->addMonth(), 'ip_limit' => 2,
        ]);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => $from], ['first_name' => 'X']);

        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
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
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function awaiting(Tenant $tenant, int $who = self::ADMIN): ?string
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $who)->first()?->meta['awaiting'] ?? null;
    }

    /** @return list<int> */
    private function stored(Tenant $tenant, string $key = 'topup_gb_presets'): array
    {
        return $tenant->fresh()->branding[$key] ?? [];
    }

    // ── the customer's screens ───────────────────────────────────────────

    public function test_the_defaults_are_unchanged(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $volume = $this->tap($tenant, "svctraffic:{$account->id}", $account->botUser->telegram_id);
        foreach ([10, 30, 50, 100] as $gb) {
            $this->assertStringContainsString("svcaddgb:{$account->id}:{$gb}", $volume);
        }
        $time = $this->tap($tenant, "svcaddtime:{$account->id}", $account->botUser->telegram_id);
        foreach ([30, 60, 90, 180] as $d) {
            $this->assertStringContainsString("svcaddtimeset:{$account->id}:{$d}", $time);
        }
    }

    /**
     * «مقادیر پیش فرض اینو قابل ویرایش کن» — the setting existed and was not found. An admin looking at
     * this very screen now has a door to it; a customer never sees the button.
     */
    public function test_an_admin_on_the_top_up_screen_has_a_door_to_its_presets(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $customer = $this->tap($tenant, "svctraffic:{$account->id}", $account->botUser->telegram_id);
        $this->assertStringNotContainsString('"callback_data":"tpgb"', $customer, 'not for customers');

        $admin = BotUser::firstOrCreate(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN], ['first_name' => 'Admin']);
        $account->update(['bot_user_id' => $admin->id]);

        $this->assertStringContainsString('"callback_data":"tpgb"', $this->tap($tenant, "svctraffic:{$account->id}"));
        $this->assertStringContainsString('"callback_data":"tpdays"', $this->tap($tenant, "svcaddtime:{$account->id}"));
    }

    public function test_a_shops_own_presets_are_what_the_customer_sees_ascending(): void
    {
        $tenant = $this->shop(['topup_gb_presets' => [25, 5], 'topup_days_presets' => [365, 7]]);
        $account = $this->service($tenant);
        $who = $account->botUser->telegram_id;

        $volume = $this->tap($tenant, "svctraffic:{$account->id}", $who);
        $this->assertStringContainsString("svcaddgb:{$account->id}:5", $volume);
        $this->assertStringContainsString("svcaddgb:{$account->id}:25", $volume);
        $this->assertLessThan(strpos($volume, ":{$account->id}:25"), strpos($volume, "svcaddgb:{$account->id}:5\""), 'ascending');
        $this->assertStringNotContainsString("svcaddgb:{$account->id}:10", $volume);

        $time = $this->tap($tenant, "svcaddtime:{$account->id}", $who);
        $this->assertStringContainsString("svcaddtimeset:{$account->id}:365", $time);
        $this->assertStringContainsString("svcaddtimeset:{$account->id}:7", $time);
        $this->assertStringNotContainsString("svcaddtimeset:{$account->id}:30", $time);
    }

    public function test_a_configured_preset_buys_and_a_forged_amount_is_still_refused(): void
    {
        $tenant = $this->shop(['topup_gb_presets' => [5, 10000]]);
        $account = $this->service($tenant);
        $who = $account->botUser->telegram_id;

        $this->tap($tenant, "svcaddgb:{$account->id}:5", $who);
        $this->assertSame(1, Order::where('type', 'topup')->where('status', 'pending')->count());
        $this->assertSame(5, (int) Order::where('type', 'topup')->first()->meta['add_gb']);

        foreach ([0, -3, 10001, 99999] as $forged) {
            $this->tap($tenant, "svcaddgb:{$account->id}:{$forged}", $who);
        }
        $this->assertSame(1, Order::where('type', 'topup')->count(), 'nothing outside 1–10000 becomes an order');

        $this->tap($tenant, "svcaddtimeset:{$account->id}:3651", $who);
        $this->assertSame(1, Order::where('type', 'topup')->count());
    }

    public function test_a_reseller_bot_shows_the_sellers_presets(): void
    {
        $seller = $this->shop(['topup_gb_presets' => [7, 77], 'topup_days_presets' => [14]]);
        $child = Tenant::create([
            'slug' => 'tpsub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '2:TPS', 'bot_username' => 'tpsubbot',
            'parent_tenant_id' => $seller->id, 'branding' => ['name' => 'Sub', 'topup_gb_presets' => [1]],
        ]);

        $this->assertSame([7, 77], TopUpPresets::get($child, TopUpPresets::GB), 'the offer source wins, as for the per-GB price');
        $this->assertSame([14], TopUpPresets::get($child, TopUpPresets::DAYS));
    }

    public function test_garbage_in_storage_falls_back_instead_of_breaking_the_screen(): void
    {
        $tenant = $this->shop(['topup_gb_presets' => ['abc', -5, 99999, 0]]);

        $this->assertSame([10, 30, 50, 100], TopUpPresets::get($tenant, TopUpPresets::GB));
    }

    // ── the admin wizard ─────────────────────────────────────────────────

    public function test_the_entry_lives_on_the_base_prices_screen_and_lists_with_add_and_delete(): void
    {
        $tenant = $this->shop();

        $values = $this->tap($tenant, 'admin:values');
        $this->assertStringContainsString('"callback_data":"tpgb"', $values);
        $this->assertStringContainsString('"callback_data":"tpdays"', $values);

        $list = $this->tap($tenant, 'tpgb');
        $this->assertStringContainsString('tpgbadd', $list);
        foreach ([10, 30, 50, 100] as $n) {
            $this->assertStringContainsString("tpgbdel:{$n}", $list);
        }
        $this->assertStringNotContainsString('tpgbdef', $list, 'nothing to reset while on the defaults');
    }

    public function test_adding_one_number_per_step_keeps_the_list_sorted(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'tpgbadd');
        $this->assertSame('tpgbval', $this->awaiting($tenant));

        $body = $this->type($tenant, '۲۰');

        $this->assertSame([10, 20, 30, 50, 100], $this->stored($tenant));
        $this->assertNull($this->awaiting($tenant), 'the step is done');
        $this->assertStringContainsString('tpgbdel:20', $body);
        $this->assertStringContainsString('tpgbdef', $body, 'now customised, so the reset shows');
    }

    public function test_days_have_their_own_list(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'tpdaysadd');
        $this->assertSame('tpdaysval', $this->awaiting($tenant));
        $this->type($tenant, '365');

        $this->assertSame([30, 60, 90, 180, 365], $this->stored($tenant, 'topup_days_presets'));
        $this->assertSame([], $this->stored($tenant, 'topup_gb_presets'));
    }

    public function test_invalid_input_is_asked_again_and_nothing_is_saved(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'tpgbadd');

        foreach (['2.5', '1,2', 'abc', '0', '10001', '10', ''] as $bad) {
            $this->type($tenant, $bad === '' ? ' ' : $bad);
            $this->assertSame('tpgbval', $this->awaiting($tenant), "«{$bad}» keeps the step armed");
            $this->assertSame([], $this->stored($tenant), "«{$bad}» saves nothing");
        }

        $this->type($tenant, '5');
        $this->assertSame([5, 10, 30, 50, 100], $this->stored($tenant));
    }

    public function test_cancel_leaves_the_list_as_it_was(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'tpgbadd');

        $body = $this->tap($tenant, 'cancel');

        $this->assertNull($this->awaiting($tenant));
        $this->assertSame([], $this->stored($tenant));
        $this->assertStringContainsString('tpgbadd', $body, 'back on the presets list');
    }

    public function test_cancelling_the_days_step_returns_to_the_days_list(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'tpdaysadd');

        $body = $this->tap($tenant, 'cancel');

        $this->assertStringContainsString('tpdaysadd', $body);
    }

    public function test_each_item_can_be_deleted_but_never_the_last(): void
    {
        $tenant = $this->shop(['topup_gb_presets' => [5, 10]]);

        $this->tap($tenant, 'tpgbdel:5');
        $this->assertSame([10], $this->stored($tenant));

        $this->tap($tenant, 'tpgbdel:10');
        $this->assertSame([10], $this->stored($tenant), 'at least one stays');

        $this->tap($tenant, 'tpgbdel:77');
        $this->assertSame([10], $this->stored($tenant), 'an item that is not there is a no-op');
    }

    public function test_reset_returns_to_the_defaults_by_removing_the_key(): void
    {
        $tenant = $this->shop(['topup_gb_presets' => [5]]);

        $this->tap($tenant, 'tpgbdef');

        $this->assertArrayNotHasKey('topup_gb_presets', $tenant->fresh()->branding);
        $this->assertSame([10, 30, 50, 100], TopUpPresets::get($tenant->fresh(), TopUpPresets::GB));
    }

    public function test_eight_is_the_ceiling(): void
    {
        $tenant = $this->shop(['topup_gb_presets' => [1, 2, 3, 4, 5, 6, 7, 8]]);

        $this->tap($tenant, 'tpgbadd');

        $this->assertNull($this->awaiting($tenant), 'a full list does not open a step that can never succeed');
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8], $this->stored($tenant));
    }

    public function test_a_customer_cannot_edit_the_presets(): void
    {
        $tenant = $this->shop();
        $customer = 4242;

        foreach (['tpgb', 'tpgbadd', 'tpgbdel:10', 'tpgbdef', 'tpdaysadd', 'tpdaysdel:30'] as $data) {
            $this->tap($tenant, $data, $customer);
        }

        $this->assertNull($this->awaiting($tenant, $customer));
        $this->assertSame([], $this->stored($tenant));
        $this->assertSame([], $this->stored($tenant, 'topup_days_presets'));
    }

    public function test_a_step_armed_for_a_customer_does_not_write(): void
    {
        $tenant = $this->shop();
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4343, 'first_name' => 'C']);
        $customer->update(['meta' => ['awaiting' => 'tpgbval']]);

        $this->type($tenant, '5', 4343);

        $this->assertSame([], $this->stored($tenant));
    }

    public function test_another_shops_admin_cannot_change_this_shops_presets(): void
    {
        $mine = $this->shop();
        $other = $this->shop();

        $this->tap($other, 'tpgbdel:10');
        $this->tap($other, 'tpgbadd');
        $this->type($other, '5');

        $this->assertSame([], $this->stored($mine));
        $this->assertSame([5, 10, 30, 50, 100][0], $this->stored($other)[0] ?? null);
    }
}
