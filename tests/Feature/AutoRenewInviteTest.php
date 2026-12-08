<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Services\WalletService;
use App\Support\AutoRenewInvite;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🔁 دفعهٔ بعد خودکار تمدید شود؟» — the single invitation after a renewal paid by hand.
 *
 * Driven through the provisioning JOB, which is where the «تمدید شد» notice is delivered and the
 * invitation hooks in after it.
 */
class AutoRenewInviteTest extends TestCase
{
    use RefreshDatabase;

    private const BUYER = 7301;

    private const INVITE = 'دفعهٔ بعد خودکار تمدید شود';

    private Tenant $tenant;

    private Location $location;

    private Plan $plan;

    private BotUser $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        TelegramSender::flushBots();

        $this->tenant = Tenant::create([
            'slug' => 'ari'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:ARI', 'bot_username' => 'aribot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [9001]],
        ]);
        $this->buyer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Bahar']);
        app(WalletService::class)->credit($this->buyer, 30000, 'topup', 'seed');
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => 'http://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->location = Location::create(['tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'گیمینگ',
            'duration_days' => 30, 'data_limit_gb' => 20, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->sync([$this->location->id => ['price_delta' => 0]]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    public function test_it_is_sent_once_after_a_card_renewal_with_price_balance_and_both_buttons(): void
    {
        $account = $this->account();

        $calls = $this->renew($account, 'card');

        $invite = $this->invite($calls);
        $this->assertNotNull($invite, 'no invitation after a card renewal');
        $this->assertStringContainsString('100,000 تومان', $invite['body']['text'], 'renewal price');
        $this->assertStringContainsString('30,000 تومان', $invite['body']['text'], 'wallet balance');
        $this->assertStringContainsString('70,000 تومان', $invite['body']['text'], 'what is missing');
        $buttons = json_encode($invite['body']['reply_markup'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('svcautoon:'.$account->id, $buttons);
        $this->assertStringContainsString('شارژ کیف پول', $buttons);
        $this->assertNotNull($account->fresh()->meta['auto_renew_invited_at'] ?? null, 'not stamped');

        // …after the «تمدید شد» notice, never before it.
        $texts = array_column(array_column($calls, 'body'), 'text');
        $renewedAt = array_search(true, array_map(fn ($t) => str_contains((string) $t, 'تمدید شد'), $texts), true);
        $this->assertLessThan(array_search($invite['body']['text'], $texts, true), $renewedAt);
    }

    public function test_a_wallet_renewal_is_not_invited(): void
    {
        $this->assertNull($this->invite($this->renew($this->account(), 'wallet')));
    }

    public function test_a_service_with_auto_renew_already_on_is_not_invited(): void
    {
        $account = $this->account(['meta' => ['auto_renew' => true]]);

        $this->assertNull($this->invite($this->renew($account, 'card')));
    }

    public function test_the_same_service_is_not_invited_twice_within_the_window(): void
    {
        $account = $this->account();
        $this->assertNotNull($this->invite($this->renew($account, 'card')));

        $this->assertNull($this->invite($this->renew($account, 'card')), 'asked again at once');

        $this->travel(AutoRenewInvite::DAYS - 1)->days();
        $this->assertNull($this->invite($this->renew($account, 'card')), 'asked again inside the window');

        $this->travel(2)->days();
        $this->assertNotNull($this->invite($this->renew($account, 'card')), 'never asked again after the window');
    }

    public function test_the_shops_switch_turns_it_off(): void
    {
        $this->tenant->update(['switches' => [AutoRenewInvite::SWITCH => false]]);

        $this->assertNull($this->invite($this->renew($this->account(), 'card')));
    }

    public function test_a_customer_who_blocked_the_bot_is_skipped(): void
    {
        $this->buyer->forceFill(['blocked_bot_at' => now()])->save();

        $this->assertNull($this->invite($this->renew($this->account(), 'card')));
    }

    public function test_a_panel_that_does_not_renew_is_not_invited(): void
    {
        $account = $this->account();
        $this->location->panel->update(['meta' => ['no_renew' => true]]);
        $this->assertFalse($this->location->panel->fresh()->renewable(), 'fixture: the panel must refuse renewals');

        $this->assertNull($this->invite($this->renew($account, 'card')));
    }

    public function test_a_pool_config_and_a_trial_are_not_invited(): void
    {
        // A pool-sold config cannot be renewed at all, so the invitation is asked directly.
        $pool = $this->account(['panel_id' => null]);
        $this->assertNull(AutoRenewInvite::message($this->paidRenewal($pool, 'card'), $pool), 'pool-sold config');

        $trial = $this->account();
        $trial->order->update(['meta' => ['trial' => true, 'location_id' => $this->location->id]]);
        $this->assertNull($this->invite($this->renew($trial, 'card')), 'trial');
    }

    public function test_the_enable_button_turns_it_on_through_the_toggles_guards(): void
    {
        $account = $this->account();

        $out = $this->tap('svcautoon:'.$account->id);

        $this->assertTrue((bool) ($account->fresh()->meta['auto_renew'] ?? false), 'not switched on');
        $this->assertStringContainsString('روشن شد', $out);

        // A second tap never flips it back off (the toggle would).
        $again = $this->tap('svcautoon:'.$account->id);
        $this->assertTrue((bool) ($account->fresh()->meta['auto_renew'] ?? false), 'a second tap switched it off');
        $this->assertStringContainsString('از قبل', $again, 'a second tap is told it is already on');
    }

    public function test_the_enable_button_refuses_where_the_toggle_refuses_and_for_a_stranger(): void
    {
        $account = $this->account();
        $this->location->panel->update(['meta' => ['no_renew' => true]]);
        $this->tap('svcautoon:'.$account->id);
        $this->assertFalse((bool) ($account->fresh()->meta['auto_renew'] ?? false), 'switched on for a panel that refuses renewals');

        $this->location->panel->update(['meta' => []]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 7399, 'first_name' => 'X']);
        $this->tap('svcautoon:'.$account->id, 7399);
        $this->assertFalse((bool) ($account->fresh()->meta['auto_renew'] ?? false), "someone else's service was switched on");
    }

    public function test_a_stale_button_on_a_service_that_is_gone_or_stopped_is_refused(): void
    {
        $expired = $this->account(['status' => 'expired']);
        $this->assertStringContainsString('دیگر فعال نیست', $this->tap('svcautoon:'.$expired->id));
        $this->assertFalse((bool) ($expired->fresh()->meta['auto_renew'] ?? false), 'switched on for an expired service');

        $vanished = $this->account(['missing_strikes' => Account::VANISHED_STRIKES]);
        $this->tap('svcautoon:'.$vanished->id);
        $this->assertFalse((bool) ($vanished->fresh()->meta['auto_renew'] ?? false), 'switched on for a service gone from the panel');
    }

    public function test_a_panel_refusing_writes_for_now_says_try_again_later(): void
    {
        $account = $this->account();
        $this->location->panel->update(['meta' => ['writes_blocked' => true]]);

        $out = $this->tap('svcautoon:'.$account->id);

        $this->assertStringContainsString('کمی بعد دوباره', $out);
        $this->assertFalse((bool) ($account->fresh()->meta['auto_renew'] ?? false));
    }

    // ── plumbing ─────────────────────────────────────────────────────────────

    private function account(array $attrs = []): Account
    {
        $origin = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $this->location->id],
        ]);

        return Account::create(array_merge([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'panel_id' => $this->location->panel_id,
            'location_id' => $this->location->id, 'order_id' => $origin->id, 'external_id' => 'bahar_'.uniqid(),
            'subscription_url' => 'https://p.test/sub/x', 'data_limit_gb' => 20,
            'expires_at' => now()->addDays(3), 'status' => 'active',
        ], $attrs))->fresh();
    }

    private function paidRenewal(Account $account, string $rail): Order
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $this->plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'location_id' => $this->location->id],
        ]);
        Payment::create([
            'order_id' => $order->id, 'tenant_id' => $this->tenant->id, 'rail' => $rail,
            'amount' => 100000, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now(),
        ]);

        return $order;
    }

    /** Pay and provision a renewal of the service on `$rail`; return what the customer's chat received. */
    private function renew(Account $account, string $rail): array
    {
        $order = $this->paidRenewal($account, $rail);

        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        TelegramSender::flushBots();
        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));
        $this->assertContains($order->fresh()->status, ['active', 'completed'], 'the renewal provisioned');

        return array_values(array_filter($this->calls($fake), fn ($c) => (int) ($c['body']['chat_id'] ?? 0) === self::BUYER));
    }

    private function invite(array $calls): ?array
    {
        foreach ($calls as $c) {
            if (str_contains((string) ($c['body']['text'] ?? ''), self::INVITE)) {
                return $c;
            }
        }

        return null;
    }

    private function calls(Nutgram $bot): array
    {
        $out = [];
        foreach ($bot->getRequestHistory() as $r) {
            if ($req = $r['request'] ?? null) {
                $out[] = ['method' => basename($req->getUri()->getPath()), 'body' => TelegramRequests::decode($req)];
            }
        }

        return $out;
    }

    private function tap(string $data, int $who = self::BUYER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $who, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $who, 'type' => 'private'],
                'from' => ['id' => $who, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], Update::class));

        $out = '';
        foreach ($this->calls($bot) as $c) {
            $out .= json_encode($c['body'], JSON_UNESCAPED_UNICODE)."\n";
        }

        return $out;
    }
}
