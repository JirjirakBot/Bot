<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Console\Commands\AutoRenewCommand;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\WalletService;
use App\Support\AutoRenewInvite;
use App\Support\FixedTerms;
use App\Support\RenewMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Renewing around a plan with «♾ بدون انقضا».
 *
 * A renewal on a timeless plan moves no date (ProvisioningService::renewLocked), and the auto-renew cron
 * takes only services that have a date. So a dated service is never renewed on a plan the seller later
 * made timeless — it would be charged and stay expired — and auto-renew is never switched on for a
 * timeless service, where it would be a promise nobody keeps.
 */
class TimelessPlanRenewalTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 7423;

    private const TOKEN = '123456:TIMELESS';

    private Tenant $tenant;

    private Account $account;

    private Plan $plan;

    private Plan $dated;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->tenant = Tenant::create([
            'slug' => 'timeless', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'timelessbot',
            'branding' => ['admin_ids' => [999]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $make = function (string $name, int $days) use ($category, $location): Plan {
            $plan = Plan::create([
                'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => $name,
                'duration_days' => $days, 'data_limit_gb' => 10, 'protocols' => ['vless'],
                'price_retail' => 50000, 'visibility' => 'public', 'is_active' => true,
            ]);
            $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

            return $plan;
        };
        $this->plan = $make('10GB', 30);
        $this->dated = $make('10GB-other', 30);

        $user = BotUser::create([
            'tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali', 'wallet_balance' => 0,
        ]);
        $sold = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 50000,
            'meta' => ['location_id' => $location->id],
        ]);
        $this->account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'location_id' => $location->id, 'order_id' => $sold->id,
            'external_id' => 'svc-1', 'data_limit_gb' => 10.0, 'used_traffic_bytes' => 0,
            'status' => 'active', 'expires_at' => now()->addDays(3), 'meta' => ['auto_renew' => false],
        ]);
    }

    public function test_a_dated_service_is_not_renewed_on_a_plan_later_made_timeless(): void
    {
        // The seller edits a 30-day plan to «♾ بدون انقضا» under a service already sold on it.
        $this->plan->update(['duration_days' => 0, 'duration_hours' => 0]);
        $this->account->update(['expires_at' => now()->subDay(), 'status' => 'expired']);
        $account = $this->account->fresh();

        $this->assertNotNull(FixedTerms::renewalRefusal($account), 'every renewal path asks this before taking money');
        $this->assertNotNull(FixedTerms::renewalRefusal($account, $this->plan->fresh()));
        $this->assertNull(FixedTerms::renewalRefusal($account, $this->dated), 'a plan with a length still renews it');

        $this->assertStringContainsString('بدون انقضا', $this->tap("svcrenew:{$this->account->id}"));
        $this->assertSame(0, Order::where('type', 'renew')->count(), 'nothing is invoiced');
    }

    public function test_a_timeless_service_still_renews_on_its_timeless_plan(): void
    {
        $this->plan->update(['duration_days' => 0, 'duration_hours' => 0]);
        $this->account->update(['expires_at' => null]);

        $this->assertNull(FixedTerms::renewalRefusal($this->account->fresh()));
    }

    public function test_a_dated_service_with_time_left_still_renews_its_volume_on_a_plan_made_timeless(): void
    {
        // A timeless renewal resets the volume and keeps the date: with the date still ahead, that
        // is a real renewal of an out-of-volume service, not a charge for nothing.
        $this->plan->update(['duration_days' => 0, 'duration_hours' => 0]);
        $this->account->update(['status' => 'limited', 'expires_at' => now()->addDays(3)]);

        $this->assertNull(FixedTerms::renewalRefusal($this->account->fresh()));
    }

    public function test_on_a_volume_only_panel_a_plan_made_timeless_still_renews_a_dated_service(): void
    {
        // «فقط حجم» never moves a date, for a dated plan either; a timeless one renews it the same way.
        $this->account->panel->update(['meta' => ['renew_mode' => RenewMode::VOLUME]]);
        $this->plan->update(['duration_days' => 0, 'duration_hours' => 0]);
        $this->account->update(['expires_at' => now()->subDay(), 'status' => 'expired']);

        $this->assertNull(FixedTerms::renewalRefusal($this->account->fresh()));
    }

    public function test_on_a_time_only_panel_a_timeless_plan_is_not_renewed_because_it_would_apply_nothing(): void
    {
        // «فقط زمان» touches only the date, and a timeless plan moves no date: the customer would pay
        // and the service would not change at all — dated or not.
        $this->account->panel->update(['meta' => ['renew_mode' => RenewMode::TIME]]);
        $this->plan->update(['duration_days' => 0, 'duration_hours' => 0]);
        $this->account->update(['expires_at' => null]);

        $this->assertNotNull(FixedTerms::renewalRefusal($this->account->fresh()));
        $this->assertStringContainsString('بدون انقضا', $this->tap("svcrenew:{$this->account->id}"));
        $this->assertSame(0, Order::where('type', 'renew')->count(), 'nothing is invoiced');
    }

    public function test_auto_renew_is_not_switched_on_for_a_timeless_service_the_cron_never_renews(): void
    {
        $this->plan->update(['duration_days' => 0, 'duration_hours' => 0]);
        $this->account->update(['expires_at' => null]);

        $this->assertStringContainsString('بدون انقضا', $this->tap("svcauto:{$this->account->id}"));
        $this->assertFalse((bool) ($this->account->fresh()->meta['auto_renew'] ?? false));

        $this->postJson("/app/{$this->tenant->slug}/api/service", ['initData' => $this->initData(), 'id' => $this->account->id, 'op' => 'autorenew'])
            ->assertStatus(422)
            ->assertJsonPath('error', fn (string $error): bool => str_contains($error, 'بدون انقضا'));
        $this->assertFalse((bool) ($this->account->fresh()->meta['auto_renew'] ?? false));
        $this->assertFalse(AutoRenewInvite::invitable($this->account->fresh()));
    }

    public function test_auto_renew_still_switches_on_for_a_dated_service_waiting_for_first_use(): void
    {
        $this->account->update(['expires_at' => null]);

        $this->assertStringNotContainsString('بدون انقضا', $this->tap("svcauto:{$this->account->id}"));
        $this->assertTrue((bool) ($this->account->fresh()->meta['auto_renew'] ?? false));
    }

    public function test_a_renewal_invoice_whose_plan_was_made_timeless_before_paying_is_refused_at_pay_time(): void
    {
        // Drawn while the plan had a length; the seller then edits it to «♾ بدون انقضا» and the service
        // lapses before the customer pays. The bot's pay step asked nothing of it, so the wallet was
        // charged for a renewal that moves no date and the service stayed expired.
        $this->tap("svcrenew:{$this->account->id}");
        $order = Order::where('type', 'renew')->where('status', 'pending')->firstOrFail();
        $this->plan->update(['duration_days' => 0, 'duration_hours' => 0]);
        $this->account->update(['expires_at' => now()->subDay(), 'status' => 'expired']);
        $payer = $this->account->botUser;
        app(WalletService::class)->credit($payer, 100000, 'topup', 'seed');

        $this->assertStringContainsString('بدون انقضا', $this->tap("pay:{$order->id}:wallet"));
        $this->assertSame(100000, (int) $payer->fresh()->wallet_balance, 'nothing is taken');
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_the_auto_renew_cron_does_not_charge_a_service_whose_plan_was_made_timeless(): void
    {
        // Auto-renew was switched on while the plan had a length; the seller then made it «بدون انقضا».
        // The cron charged the wallet and the renewal moved no date: paid, and still lapsing tomorrow.
        $this->plan->update(['duration_days' => 0, 'duration_hours' => 0]);
        $this->account->update(['expires_at' => now()->addHours(5), 'meta' => ['auto_renew' => true]]);
        $payer = $this->account->botUser;
        app(WalletService::class)->credit($payer, 100000, 'topup', 'seed');

        $this->artisan(AutoRenewCommand::class)->assertSuccessful();
        $this->artisan(AutoRenewCommand::class)->assertSuccessful();

        $this->assertSame(0, Order::where('type', 'renew')->count(), 'nothing is renewed');
        $this->assertSame(100000, (int) $payer->fresh()->wallet_balance, 'nothing is taken');
        $this->assertTrue((bool) ($this->account->fresh()->meta['auto_renew_blocked'] ?? false), 'the customer is told, once');
    }

    private function initData(): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => self::CUSTOMER, 'first_name' => 'Ali'], JSON_UNESCAPED_UNICODE),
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

    /** One tap of one inline button, and everything the bot sent back. */
    private function tap(string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        BotFactory::normalizeOutgoing($bot, $this->tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                    'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Ali'],
                ],
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $call) {
            if (isset($call['request'])) {
                $out .= TelegramRequests::raw($call['request'])."\n";
            }
        }

        return $out;
    }
}
