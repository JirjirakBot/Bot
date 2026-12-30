<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Console\Commands\CleanupTrialsCommand;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\Provisioning\ProvisioningService;
use App\Support\InboundMode;
use App\Support\NextPlanRenewal;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;
use Throwable;

/**
 * An emergency config (or free test) renewed with a plan is that plan — locations included.
 *
 * v2rayroad, 2026-12-23: three customers took the free emergency config, which is built on one CDN
 * location, and paid for a «تانل» plan on top of it. The renewal added the volume and the days and
 * left them on the CDN location for the whole paid period, with none of the tunnel they had bought.
 */
class RenewedFreebieLocationsTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<int> where the panel has the account */
    private array $on = [];

    /** @var list<string> the writes the panel took, in order */
    private array $writes = [];

    private bool $refusePlacement = false;

    private bool $refuseDetach = false;

    private bool $noLinks = false;

    /** @var list<int> where the shop's template user is */
    private array $template = [];

    private Tenant $tenant;

    private Panel $panel;

    private BotUser $buyer;

    /** @var array<int, Location> by the panel's own id */
    private array $locations = [];

    /** @var array<string,mixed> */
    private array $user = [];

    private function shop(string $type, string $mode = InboundMode::PLAN, array $meta = []): void
    {
        $this->tenant = Tenant::create(['slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);
        $this->panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => $type, 'name' => 'VIP', 'base_url' => 'http://p.test',
            'token' => 'tok', 'status' => 'active', 'audience' => 'all',
            'meta' => ['inbound_mode' => $mode, 'all_inbounds' => $mode !== InboundMode::ONE] + $meta,
        ]);
        foreach ([1 => 'تانل', 2 => 'نامحدود', 3 => 'تانل ۲'] as $ref => $name) {
            $this->locations[$ref] = Location::create([
                'tenant_id' => $this->tenant->id, 'panel_id' => $this->panel->id, 'name' => $name,
                'external_ref' => (string) $ref, 'protocol' => 'vless', 'sale_enabled' => true, 'sort_order' => $ref,
            ]);
        }
        $this->buyer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 4242]);
        $this->user = ['expire' => now()->addHours(3)->getTimestamp(), 'data_limit' => 1073741824];
        $type === 'pasarguard' ? $this->fakePasarGuard() : $this->fakeXui();
    }

    private function fakePasarGuard(): void
    {
        Http::fake(function ($request) {
            $path = (string) parse_url((string) $request->url(), PHP_URL_PATH);
            if (str_ends_with($path, '/links')) {
                return Http::response($this->noLinks ? [] : array_map(fn (int $g) => "vless://u@group{$g}", $this->on));
            }
            if (! str_contains($path, '/api/user/')) {
                return Http::response([]);
            }
            if (str_contains($path, '/model')) {
                return Http::response(['username' => 'model', 'status' => 'active', 'group_ids' => $this->template, 'proxy_settings' => []]);
            }
            if ($request->method() === 'PUT') {
                if (isset($request->data()['group_ids'])) {
                    if ($this->refusePlacement) {
                        return Http::response(['detail' => 'boom'], 500);
                    }
                    $this->on = $request->data()['group_ids'];
                }
                $this->writes[] = (string) array_key_first($request->data());
                $this->user = array_merge($this->user, $request->data());
            }

            return Http::response(['username' => 'free-1', 'status' => 'active', 'group_ids' => $this->on,
                'subscription_url' => 'http://p.test/sub/tok', 'proxy_settings' => []] + $this->user);
        });
    }

    private function fakeXui(): void
    {
        Http::fake(function ($request) {
            $url = (string) $request->url();
            if (preg_match('#/clients/(bulkAttach|bulkDetach)$#', $url, $m)) {
                if ($m[1] === 'bulkDetach' && $this->refuseDetach) {
                    return Http::response(['success' => false, 'msg' => 'database is locked']);
                }
                $this->writes[] = $m[1];
                $ids = $request->data()['inboundIds'];
                $this->on = array_values($m[1] === 'bulkAttach' ? array_unique([...$this->on, ...$ids]) : array_diff($this->on, $ids));

                return Http::response(['success' => true, 'obj' => [$m[1] === 'bulkAttach' ? 'attached' : 'detached' => ['free-1']]]);
            }
            if (str_contains($url, '/clients/links/')) {
                return Http::response(['success' => true, 'obj' => array_map(fn (int $i) => "vless://u@in{$i}", $this->on)]);
            }
            if (str_contains($url, '/clients/get/')) {
                return Http::response(['success' => true, 'obj' => [
                    'client' => ['email' => 'free-1', 'enable' => true, 'totalGB' => 1073741824, 'expiryTime' => 0, 'subId' => 's'],
                    'inboundIds' => $this->on,
                ]]);
            }

            return Http::response(['success' => true, 'obj' => []]);
        });
    }

    /** @param  list<int>  $refs  the locations the plan sells */
    private function plan(array $refs): Plan
    {
        $category = Category::firstOrCreate(['tenant_id' => $this->tenant->id, 'name' => 'c'], ['is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'تانل ۵۰ گیگ',
            'duration_days' => 45, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 350000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync(array_fill_keys(array_map(fn (int $r) => $this->locations[$r]->id, $refs), ['price_delta' => 0]));

        return $plan;
    }

    /** @param  list<int>  $on */
    private function service(array $on, array $flags, ?Plan $plan = null): Account
    {
        $this->on = $on;
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $plan?->id,
            'type' => 'new', 'status' => 'active', 'amount' => 0, 'currency' => 'IRT',
            'meta' => $flags + ['location_id' => ($this->locations[$on[0]] ?? $this->locations[2])->id],
        ]);

        return Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'panel_id' => $this->panel->id,
            'order_id' => $order->id, 'external_id' => 'free-1', 'status' => 'active',
            'location_id' => ($this->locations[$on[0]] ?? $this->locations[2])->id,
            'location_refs' => array_map('strval', $on), 'configs' => ['vless://u@old'],
            'expires_at' => now()->addHours(3), 'data_limit_gb' => 1, 'meta' => $flags,
        ]);
    }

    private function renew(Account $account, Plan $plan): Order
    {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $plan->id,
            'type' => 'renew', 'status' => 'paid', 'amount' => 350000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);
        app(ProvisioningService::class)->renew($order);
        $order->update(['status' => 'active']);

        return $order;
    }

    public static function freebies(): array
    {
        return [
            'emergency on PasarGuard' => ['pasarguard', 'emergency'],
            'free test on PasarGuard' => ['pasarguard', 'trial'],
            'emergency on 3x-ui' => ['3x-ui', 'emergency'],
            'free test on 3x-ui' => ['3x-ui', 'trial'],
        ];
    }

    #[DataProvider('freebies')]
    public function test_a_renewed_freebie_goes_on_the_locations_of_the_plan_that_was_bought(string $type, string $flag): void
    {
        $this->shop($type);
        $account = $this->service([2], [$flag => true]);
        $sub = $account->subscription_url;

        $this->renew($account, $this->plan([1, 3]));

        $this->assertEqualsCanonicalizing([1, 3], $this->on, 'the panel holds the plan\'s locations, and only those');
        $account->refresh();
        $this->assertEqualsCanonicalizing(['1', '3'], $account->location_refs);
        $this->assertSame($this->locations[1]->id, (int) $account->location_id);
        $this->assertCount(2, $account->configs);
        $this->assertStringNotContainsString('old', implode($account->configs));
        $this->assertSame($sub, $account->subscription_url, 'the customer keeps the link they have');
        $this->assertSame($this->locations[1]->id, (int) $account->order->fresh()->meta['location_id'], 'the next renewal is priced there');
    }

    public function test_only_the_first_renewal_places_it(): void
    {
        $this->shop('pasarguard');
        $account = $this->service([2], ['emergency' => true]);
        $plan = $this->plan([1]);
        $this->renew($account, $plan);

        // The seller moves this one service by hand; the next renewal is not a reason to undo that.
        $this->on = [3];
        $this->renew($account->fresh(), $plan);

        $this->assertSame([3], $this->on);
    }

    public function test_a_paid_service_renews_where_it_is(): void
    {
        $this->shop('pasarguard');
        $plan = $this->plan([1]);
        $account = $this->service([2], [], $plan);

        $this->renew($account, $plan);

        $this->assertSame([2], $this->on);
        $this->assertNotContains('group_ids', $this->writes);
    }

    public function test_a_freebie_already_on_the_plans_locations_is_not_written_to(): void
    {
        $this->shop('pasarguard');
        $account = $this->service([1], ['trial' => true]);

        $this->renew($account, $this->plan([1]));

        $this->assertSame([1], $this->on);
        $this->assertNotContains('group_ids', $this->writes);
    }

    public function test_a_location_the_bot_does_not_know_is_kept(): void
    {
        $this->shop('pasarguard');
        $account = $this->service([2, 77], ['emergency' => true]);

        $this->renew($account, $this->plan([1]));

        $this->assertEqualsCanonicalizing([1, 77], $this->on);
    }

    public function test_a_plan_with_nothing_on_this_panel_leaves_it_where_it_is(): void
    {
        $this->shop('pasarguard');
        $account = $this->service([2], ['emergency' => true]);

        $this->renew($account, $this->plan([]));

        $this->assertSame([2], $this->on);
    }

    public function test_one_location_mode_moves_it_only_when_the_plan_is_not_sold_there(): void
    {
        $this->shop('pasarguard', InboundMode::ONE);
        $sold = $this->service([2], ['trial' => true]);
        $this->renew($sold, $this->plan([1, 2]));
        $this->assertSame([2], $this->on, 'the plan sells the location it is on');

        $elsewhere = $this->service([2], ['trial' => true]);
        $this->renew($elsewhere, $this->plan([1, 3]));
        $this->assertSame([1], $this->on, 'one location, like a new sale in this mode');
    }

    public function test_a_refused_placement_fails_before_anything_is_applied_and_a_retry_finishes_it(): void
    {
        $this->shop('pasarguard');
        $account = $this->service([2], ['emergency' => true]);
        $plan = $this->plan([1]);
        $before = $account->expires_at->getTimestamp();

        $this->refusePlacement = true;
        try {
            $this->renew($account, $plan);
            $refused = false;
        } catch (Throwable) {
            $refused = true;
        }
        $this->assertTrue($refused);
        $this->assertNotContains('expire', $this->writes);
        $this->assertSame($before, $account->fresh()->expires_at->getTimestamp());
        $this->assertTrue($account->fresh()->meta['emergency']);

        $this->refusePlacement = false;
        $order = Order::where('type', 'renew')->firstOrFail();
        app(ProvisioningService::class)->renew($order);

        $this->assertSame([1], $this->on);
        $this->assertSame(45, (int) round(now()->diffInDays($account->fresh()->expires_at)));
    }

    public function test_a_reserved_renewal_places_it_too_and_the_trial_sweep_leaves_it_alone(): void
    {
        $this->shop('pasarguard', InboundMode::PLAN, ['next_plan_mode' => NextPlanRenewal::RESERVE]);
        $account = $this->service([2], ['trial' => true]);

        $this->renew($account, $this->plan([1]));

        $account->refresh();
        $this->assertNotNull(NextPlanRenewal::reserved($account), 'queued behind the free hours');
        $this->assertSame([1], $this->on);

        // The free hours end; the panel starts the paid period before the bot reads it back.
        $account->update(['expires_at' => now()->subMinute()]);
        $this->artisan(CleanupTrialsCommand::class)->assertSuccessful();

        $this->assertNotNull(Account::find($account->id), 'a paid service is not a burnt test');
    }

    public function test_a_server_that_gives_every_location_gives_them_all_to_a_renewed_freebie(): void
    {
        $this->shop('pasarguard', InboundMode::ALL);
        $account = $this->service([2], ['trial' => true]);

        $this->renew($account, $this->plan([1]));

        $this->assertEqualsCanonicalizing([1, 2, 3], $this->on);
    }

    public function test_the_sellers_fixed_locations_apply_to_it_like_to_a_new_sale(): void
    {
        $this->shop('pasarguard', InboundMode::FIXED);
        InboundMode::setFixed($this->panel, [$this->locations[3]->id]);
        $account = $this->service([2], ['emergency' => true]);

        $this->renew($account, $this->plan([1]));

        $this->assertSame([3], $this->on);
        $this->assertSame($this->locations[3]->id, (int) $account->fresh()->location_id);
    }

    public function test_the_template_users_locations_apply_to_it_like_to_a_new_sale(): void
    {
        $this->shop('pasarguard', InboundMode::TEMPLATE, [InboundMode::TEMPLATE_KEY => 'model']);
        $this->template = [1, 3];
        $account = $this->service([2], ['emergency' => true]);

        $this->renew($account, $this->plan([1]));

        $this->assertEqualsCanonicalizing([1, 3], $this->on);
    }

    public function test_a_paused_tick_of_the_plan_is_not_handed_out(): void
    {
        $this->shop('pasarguard');
        $plan = $this->plan([1, 3]);
        $this->locations[3]->update(['sale_enabled' => false]);
        $account = $this->service([2], ['emergency' => true]);

        $this->renew($account, $plan);

        $this->assertSame([1], $this->on);
    }

    public function test_a_plan_sold_on_wireguard_does_not_strand_a_service_built_without_its_keys(): void
    {
        $this->shop('pasarguard');
        $this->locations[1]->update(['protocol' => 'wireguard']);
        $account = $this->service([2], ['trial' => true]);

        $this->renew($account, $this->plan([1]));

        $this->assertSame([2], $this->on);
        $this->assertSame(45, (int) round(now()->diffInDays($account->fresh()->expires_at)), 'the renewal itself is applied');
    }

    public function test_3x_ui_is_never_left_on_nothing_and_a_half_done_move_is_finished_by_the_retry(): void
    {
        $this->shop('3x-ui');
        $account = $this->service([2], ['emergency' => true]);
        $plan = $this->plan([1]);

        $this->refuseDetach = true;
        try {
            $this->renew($account, $plan);
            $this->assertTrue(false, 'a half-done move must not pass as done');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('inbound 2', $e->getMessage());
        }
        $this->assertEqualsCanonicalizing([1, 2], $this->on, 'attached first: still connected while it waits');

        $this->refuseDetach = false;
        app(ProvisioningService::class)->renew(Order::where('type', 'renew')->firstOrFail());

        $this->assertSame([1], $this->on);
        $this->assertSame(['1'], $account->fresh()->location_refs);
    }

    public function test_configs_that_no_longer_connect_are_not_kept_when_the_panel_lists_none(): void
    {
        $this->shop('pasarguard');
        $this->noLinks = true;
        $account = $this->service([2], ['emergency' => true]);

        $this->renew($account, $this->plan([1]));

        $this->assertSame([], $account->fresh()->configs);
    }

    public function test_a_resellers_customer_gets_the_shops_plan_too(): void
    {
        $this->shop('pasarguard');
        $account = $this->service([2], ['emergency' => true]);
        $plan = $this->plan([1]);
        $reseller = Tenant::create(['slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'parent_tenant_id' => $this->tenant->id]);
        foreach ([$this->buyer, $account, $account->order] as $row) {
            $row->forceFill(['tenant_id' => $reseller->id])->save();
        }
        $this->tenant = $reseller;

        $this->renew($account->fresh(), $plan);

        $this->assertSame([1], $this->on);
    }

    public function test_the_customer_is_told_to_refresh_only_when_the_servers_changed(): void
    {
        $bot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $bot);
        TelegramSender::flushBots();
        try {
            $this->shop('pasarguard');
            $this->tenant->update(['bot_token' => '1:T', 'bot_username' => 'shopbot']);
            $plan = $this->plan([1]);
            $account = $this->service([2], ['emergency' => true]);

            foreach ([true, false] as $first) {
                $seen = count($bot->getRequestHistory());
                $order = Order::create([
                    'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $plan->id,
                    'type' => 'renew', 'status' => 'paid', 'amount' => 350000, 'currency' => 'IRT',
                    'meta' => ['account_id' => $account->id],
                ]);
                ProvisionAccountJob::dispatchSync($order->id);

                $this->assertSame('active', $order->fresh()->status);
                $said = implode("\n", array_map(
                    fn (array $r) => (string) (TelegramRequests::decodeOf($r)['text'] ?? ''),
                    array_slice($bot->getRequestHistory(), $seen),
                ));
                $this->assertStringContainsString('با موفقیت تمدید شد', $said);
                $this->assertSame($first, str_contains($said, 'آپدیت کنید'));
            }
        } finally {
            BotFactory::fakeUsing(null);
            TelegramSender::flushBots();
        }
    }
}
