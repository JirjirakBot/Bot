<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\FairLottery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «ورود فقط با لینک دعوت» in front of the shop's free services — the test and the wheel.
 *
 * A stranger in an invite-only shop is turned away at `/start` and at the till, but they still have a
 * row (that `/start` made it), so a broadcast reaches them and the buttons on messages from before the
 * shop closed its door still work. The free test asked the rules, the channels and the phone — and not
 * the invitation. So a stranger tapped «🎁 تست رایگان», got a free service, and the ACCOUNT that test
 * created is itself one of the things BuyGate::invited() accepts as «already a customer»: the free test
 * was a key to the front door. A config won on the wheel is the same key.
 */
class TrialInviteOnlyDoorTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const STRANGER = 6611;

    private function shop(array $branding = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'closed', 'name' => 'Closed', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:TCLOSED', 'bot_username' => 'closedbot',
            'switches' => ['invite_only' => true],
            'branding' => array_merge(['name' => 'Closed', 'admin_ids' => [self::ADMIN], 'trial' => ['gb' => 1, 'days' => 1]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::STRANGER, 'first_name' => 'S']);

        return $tenant;
    }

    private function panel(Tenant $tenant): Panel
    {
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => 'http://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '7', 'sale_enabled' => true, 'protocol' => 'vless',
        ]);

        return $panel;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::STRANGER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'S'],
            'message' => [
                'message_id' => 1, 'date' => 1000, 'text' => 'old',
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'S'],
            ],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= json_encode(TelegramRequests::decode($r['request']), JSON_UNESCAPED_UNICODE)."\n";
            }
        }

        return $out;
    }

    private function stranger(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::STRANGER)->firstOrFail();
    }

    public function test_a_stranger_cannot_take_a_free_test_in_an_invite_only_shop(): void
    {
        Bus::fake([ProvisionAccountJob::class]);
        $tenant = $this->shop();
        $panel = $this->panel($tenant);

        $menu = $this->tap($tenant, 'menu:trial');
        $claim = $this->tap($tenant, "trialpanel:{$panel->id}");

        $this->assertStringContainsString('لینک دعوت', $menu.$claim, 'the closed door, not the test');
        $this->assertSame(0, Order::where('bot_user_id', $this->stranger($tenant)->id)->count(), 'no free service');
        Bus::assertNotDispatched(ProvisionAccountJob::class);

        // An invited customer — somebody brought them — still gets the test.
        $referrer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->firstOrFail();
        $this->stranger($tenant)->update(['referrer_id' => $referrer->id]);
        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertSame(1, Order::where('bot_user_id', $this->stranger($tenant)->id)->where('meta->trial', true)->count());
    }

    /**
     * «Already a customer» meant ANY order — and picking an amount on an old «👛 کیف پول» button opens
     * a pending top-up before anything is paid. That unpaid invoice let the stranger in for good.
     */
    public function test_an_unpaid_top_up_does_not_make_a_stranger_a_customer_but_a_real_purchase_does(): void
    {
        Bus::fake([ProvisionAccountJob::class]);
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $stranger = $this->stranger($tenant);

        Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $stranger->id, 'type' => 'topup', 'status' => 'pending',
            'amount' => 50000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true]]);
        Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $stranger->id, 'type' => 'topup', 'status' => 'active',
            'amount' => 50000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true]]);
        Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $stranger->id, 'type' => 'new', 'status' => 'canceled',
            'amount' => 90000, 'currency' => 'IRT', 'meta' => []]);

        $this->assertStringContainsString('لینک دعوت', $this->tap($tenant, "trialpanel:{$panel->id}"), 'unpaid / top-up / canceled: still the closed door');
        $this->assertSame(0, Order::where('bot_user_id', $stranger->id)->where('meta->trial', true)->count());

        // A sale that was actually paid makes them a customer.
        Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $stranger->id, 'type' => 'new', 'status' => 'active',
            'amount' => 90000, 'currency' => 'IRT', 'meta' => []]);
        $this->tap($tenant, "trialpanel:{$panel->id}");
        $this->assertSame(1, Order::where('bot_user_id', $stranger->id)->where('meta->trial', true)->count());
    }

    public function test_a_stranger_cannot_spin_the_wheel_in_an_invite_only_shop(): void
    {
        Bus::fake([ProvisionAccountJob::class]);
        $tenant = $this->shop();
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '۵۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 100000, 'is_active' => true, 'visibility' => 'public',
        ]);
        $tenant->update(['branding' => array_merge($tenant->branding, ['lottery' => [
            'enabled' => true, 'prizes' => [FairLottery::compact(FairLottery::config($plan->id, $plan->name))],
        ]])]);

        $spin = $this->tap($tenant, 'lotteryspin');

        $this->assertStringContainsString('لینک دعوت', $spin);
        $this->assertNull($this->stranger($tenant)->last_lottery_spin_at, 'the spin is not spent');
        $this->assertSame(0, Order::where('bot_user_id', $this->stranger($tenant)->id)->count(), 'and no free service');
    }
}
