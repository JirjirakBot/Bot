<?php

namespace Tests\Feature;

use App\Bot\Kernel\BotContext;
use App\Bot\Screens\ServiceTopUpScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * Extra days on a service that has no end date yet — or never will.
 *
 * addTime() counted from «the current expiry if it is in the future, otherwise now()». A service
 * with NO expiry fell into «now()» in two shapes, both losing the customer what they had:
 *
 *  · «شروع پس از اولین استفاده», not yet connected: thirty paid days waiting. Five extra days — bought,
 *    or handed out by a bulk «🎁 هدیه روز» campaign or a referral reward — wrote now()+5 onto the panel,
 *    and the thirty were gone.
 *  · unlimited time: a service sold never to end was given an end date N days from now, by a gift.
 *
 * A held service keeps its days: the extension counts from the end the held days would reach today.
 * An unlimited one stays unlimited, and the customer is not offered days on it in the first place.
 */
class AddTimeOnUndatedServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{tenant:Tenant,user:BotUser,account:Account} */
    private function service(array $accountAttrs, array $planAttrs = []): array
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'branding' => ['price_per_day' => 1000],
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '30d',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ], $planAttrs));
        $plan->locations()->sync([$location->id => ['price_delta' => 0]]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242]);
        $bought = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $location->id],
        ]);
        $account = Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $bought->id, 'external_id' => 'acc-1', 'status' => 'active', 'data_limit_gb' => 50,
        ], $accountAttrs));

        return ['tenant' => $tenant, 'user' => $user, 'account' => $account];
    }

    private function addDays(Account $account, int $days): Account
    {
        $order = Order::create([
            'tenant_id' => $account->tenant_id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => null,
            'type' => 'topup', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'add_days' => $days, 'bulk_gift' => true],
        ]);

        return app(ProvisioningService::class)->addTime($order)->fresh();
    }

    public function test_extra_days_on_a_held_service_are_added_to_its_held_days_not_instead_of_them(): void
    {
        ['account' => $account] = $this->service([
            'starts_on_first_use' => true, 'hold_days' => 30, 'expires_at' => null,
        ]);

        $after = $this->addDays($account, 5);

        $this->assertNotNull($after->expires_at);
        $this->assertTrue(
            $after->expires_at->gte(now()->addDays(35)->subMinute()),
            'thirty held days plus five extra, not five: got '.$after->expires_at,
        );
    }

    public function test_a_held_service_without_a_reported_length_falls_back_to_its_plan(): void
    {
        ['account' => $account] = $this->service([
            'starts_on_first_use' => true, 'hold_days' => null, 'expires_at' => null,
        ]);

        $after = $this->addDays($account, 5);

        $this->assertTrue($after->expires_at->gte(now()->addDays(35)->subMinute()), 'got '.$after->expires_at);
    }

    public function test_gifted_days_leave_an_unlimited_time_service_unlimited(): void
    {
        ['account' => $account] = $this->service(['expires_at' => null], ['duration_days' => 0]);

        $after = $this->addDays($account, 7);

        $this->assertNull($after->expires_at, 'a service sold never to end must not be given an end date by a gift');
        $this->assertSame('active', $after->status);
    }

    public function test_a_dated_service_still_extends_from_its_current_end(): void
    {
        $end = now()->addDays(10)->startOfMinute();
        ['account' => $account] = $this->service(['expires_at' => $end]);

        $after = $this->addDays($account, 5);

        $this->assertSame($end->copy()->addDays(5)->toDateTimeString(), $after->expires_at->toDateTimeString());
    }

    public function test_extra_days_are_not_sold_on_an_unlimited_time_service(): void
    {
        ['tenant' => $tenant, 'user' => $user, 'account' => $account] = $this->service(['expires_at' => null], ['duration_days' => 0]);
        $before = Order::count();

        $r = (new ReflectionMethod(ServiceTopUpScreen::class, 'daysOrder'))
            ->invoke(app(ServiceTopUpScreen::class), new BotContext(Nutgram::fake(), $tenant), $account, $user, 30);

        $this->assertNull($r, 'no invoice for days on a service with no end date');
        $this->assertSame($before, Order::count());
    }

    public function test_extra_days_are_still_sold_on_a_held_service(): void
    {
        ['tenant' => $tenant, 'user' => $user, 'account' => $account] = $this->service([
            'starts_on_first_use' => true, 'hold_days' => 30, 'expires_at' => null,
        ]);

        $r = (new ReflectionMethod(ServiceTopUpScreen::class, 'daysOrder'))
            ->invoke(app(ServiceTopUpScreen::class), new BotContext(Nutgram::fake(), $tenant), $account, $user, 30);

        $this->assertIsArray($r);
    }
}
