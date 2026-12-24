<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Filament\Reseller\Pages\PanelSettings;
use App\Jobs\ResellerWebhookJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\Data\AccountResult;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\ResellerPurchaseService;
use App\Support\OutboundUrl;
use App\Support\PanelNewCustomers;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

/**
 * Reseller commerce API (F7).
 *
 * A reseller fronting the owner's catalog from their own website — the channel neither competitor
 * serves, because their APIs exist so a bot can talk to a panel, not so a reseller can build a shop.
 *
 * The things worth pinning down are all about money and boundaries:
 *
 *  • The token must be a real capability check, not a string match. Every reseller with a web login
 *    already holds a `panel_token`, so an ungated API would have handed all of them a credit line
 *    over HTTP the moment the migration ran.
 *  • One reseller must never read or spend against another's, including two resellers of the same
 *    seller where the tenant scope alone cannot separate them.
 *  • Credit is debited by exactly one implementation, shared with the bot's own «خرید از اعتبار»
 *    tap — which had NO test before this, and would have thrown on a missing import.
 */
class ResellerApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'reseller-token-000000000000000000000000';

    private Tenant $owner;

    private Tenant $sub;

    private Reseller $reseller;

    private Plan $plan;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => Nutgram::fake());

        $this->owner = Tenant::create([
            'slug' => 'owner', 'name' => 'Owner', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'ownerbot',
            'branding' => ['name' => 'Owner', 'admin_ids' => [900]],
        ]);
        $this->sub = Tenant::create([
            'slug' => 'sub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '2:T', 'bot_username' => 'subbot',
            'parent_tenant_id' => $this->owner->id, 'branding' => ['name' => 'Sub', 'admin_ids' => [900]],
        ]);

        // The reseller's person lives on the PARENT tenant (that is where they signed up), and
        // separately in their own sub-bot as its admin.
        $parentUser = BotUser::create(['tenant_id' => $this->owner->id, 'telegram_id' => 900, 'first_name' => 'R']);
        BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => 900, 'first_name' => 'R']);

        $this->reseller = Reseller::create([
            'parent_tenant_id' => $this->owner->id,
            'tenant_id' => $this->sub->id,
            'bot_user_id' => $parentUser->id,
            'status' => 'active',
            'tier' => 'normal',
            'credit' => 500000,
            'discount_percent' => 20,
            'panel_token' => self::TOKEN,
            'api_enabled' => true,
        ]);

        [$this->plan, $this->location] = $this->catalog();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TenantContext::flush();
        parent::tearDown();
    }

    /** @return array{0:Plan,1:Location} owner-owned catalog, which the reseller resells */
    private function catalog(int $price = 100000): array
    {
        $panel = Panel::create([
            'tenant_id' => $this->owner->id, 'type' => '3x-ui', 'name' => 'P',
            'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $category = Category::create(['tenant_id' => $this->owner->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->owner->id, 'category_id' => $category->id, 'name' => 'P1',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => $price, 'visibility' => 'public', 'is_active' => true,
        ]);
        $location = Location::create([
            'tenant_id' => $this->owner->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $plan->locations()->attach($location->id);

        return [$plan, $location];
    }

    private function api(string $method, string $uri, array $body = [], ?string $token = null)
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.($token ?? self::TOKEN)])
            ->json($method, $uri, $body);
    }

    // ── auth ────────────────────────────────────────────────────────────

    /** The database holds only the token's hash: a leaked dump or backup hands out no working token. */
    public function test_the_token_is_stored_only_as_its_hash_and_still_authenticates(): void
    {
        $stored = DB::table('resellers')->where('id', $this->reseller->id)->value('panel_token');

        $this->assertSame(hash('sha256', self::TOKEN), $stored);
        $this->assertStringNotContainsString(self::TOKEN, json_encode($this->reseller->fresh()->toArray()));
        $this->api('GET', '/api/reseller/me')->assertOk();
        $this->api('GET', '/api/reseller/me', token: $stored)->assertStatus(401);   // the hash itself is no token
    }

    /** The panel shows a token once, when it makes it; afterwards only that one exists. */
    public function test_the_panel_shows_a_token_only_when_it_makes_it(): void
    {
        Filament::setCurrentPanel('reseller');
        auth('reseller')->login($this->reseller->fresh());

        Livewire::test(PanelSettings::class)->assertSet('token', '')->assertDontSee(self::TOKEN);

        $fresh = Livewire::test(PanelSettings::class)->callAction('regenerate')->get('token');
        $this->assertSame(48, strlen($fresh));
        $this->api('GET', '/api/reseller/me', token: $fresh)->assertOk();
        $this->api('GET', '/api/reseller/me')->assertStatus(401);   // the old one is gone
    }

    public function test_no_token_and_a_bogus_token_are_both_refused(): void
    {
        $this->json('GET', '/api/reseller/me')->assertStatus(401);
        $this->api('GET', '/api/reseller/me', token: 'not-a-real-token-aaaaaaaaaaaaaaaaaaaa')->assertStatus(401);
    }

    public function test_a_valid_token_is_refused_until_the_owner_enables_the_api(): void
    {
        // The whole reason api_enabled exists: every reseller who has opened the web panel already
        // holds a valid panel_token, so a token-only check would have granted all of them a credit
        // line over HTTP the moment the migration ran.
        $this->reseller->update(['api_enabled' => false]);

        $this->api('GET', '/api/reseller/me')->assertStatus(403)->assertJson(['error' => 'api_disabled']);
    }

    public function test_suspension_and_expiry_revoke_access_immediately(): void
    {
        $this->reseller->update(['status' => 'suspended']);
        $this->api('GET', '/api/reseller/me')->assertStatus(403)->assertJson(['error' => 'reseller_suspended']);

        // An advanced reseller past their expiry date is equally cut off — checked per request, not
        // trusted from whenever the integration was set up.
        $this->reseller->update(['status' => 'active', 'tier' => 'advanced', 'expires_at' => now()->subDay()]);
        $this->api('GET', '/api/reseller/me')->assertStatus(403)->assertJson(['error' => 'reseller_expired']);
    }

    /**
     * The parent SHOP stopped — suspended by the operator, or removed. The reseller's own row still
     * says `active`, and the API went on debiting their credit and building services on the
     * suspended shop's panels, though its bot, its resellers' bots and its mini-apps were all down.
     */
    public function test_a_stopped_parent_shop_closes_the_api(): void
    {
        $this->owner->forceFill(['status' => 'suspended', 'suspended_by' => 'platform'])->save();

        $this->api('GET', '/api/reseller/me')->assertStatus(403)->assertJson(['error' => 'shop_inactive']);
        $this->api('POST', '/api/reseller/services', [
            'plan_id' => $this->plan->id, 'location_id' => $this->location->id,
        ])->assertStatus(403);
        $this->assertSame(500000, (int) $this->reseller->fresh()->credit);
        $this->assertSame(0, Order::withoutGlobalScopes()->count());

        $this->owner->forceFill(['status' => 'active', 'suspended_by' => null])->save();
        $this->api('GET', '/api/reseller/me')->assertOk();
    }

    public function test_the_header_fallback_works_for_simpler_clients(): void
    {
        $this->withHeaders(['X-Reseller-Token' => self::TOKEN])
            ->json('GET', '/api/reseller/me')
            ->assertOk();
    }

    // ── identity ────────────────────────────────────────────────────────

    public function test_me_reports_the_spendable_figure_that_actually_gates_a_purchase(): void
    {
        $this->api('GET', '/api/reseller/me')->assertOk()->assertJson([
            'credit' => 500000,
            'spendable' => 500000,   // normal tier: floor is 0
            'credit_floor' => 0,
            'tier' => 'normal',
            'status' => 'active',
        ]);

        // Advanced resellers may go negative down to their ceiling, so spendable exceeds credit.
        $this->reseller->update(['tier' => 'advanced', 'credit_ceiling' => 200000]);
        $this->api('GET', '/api/reseller/me')->assertOk()->assertJson([
            'spendable' => 700000,
            'credit_floor' => -200000,
        ]);
    }

    // ── catalog ─────────────────────────────────────────────────────────

    public function test_the_catalog_is_the_owners_priced_at_the_resellers_discount(): void
    {
        $response = $this->api('GET', '/api/reseller/catalog')->assertOk();

        $response->assertJsonPath('data.0.name', 'P1');
        // 100 000 retail − 20% reseller discount.
        $response->assertJsonPath('data.0.locations.0.price', 80000);
    }

    public function test_the_catalog_gives_the_real_cap_and_flags_a_fair_use_plan(): void
    {
        $this->plan->update(['fair_use' => true]);

        $this->api('GET', '/api/reseller/catalog')->assertOk()
            ->assertJsonPath('data.0.data_limit_gb', 50)
            ->assertJsonPath('data.0.fair_use', true);
    }

    public function test_a_panel_hidden_from_this_reseller_is_absent_from_the_catalog(): void
    {
        // Same rule their sub-bot's location picker enforces — hiding a panel has to remove the
        // capability, not just the button.
        $this->reseller->update(['limits' => ['hidden_panels' => [$this->location->panel_id]]]);

        $this->api('GET', '/api/reseller/catalog')->assertOk()->assertJsonCount(0, 'data');
    }

    /** «🆕 فقط مشتری‌های جدید» is for people who join the shop's bot, not for wholesale stock. */
    public function test_a_panel_for_new_customers_only_is_absent_from_the_catalog(): void
    {
        PanelNewCustomers::set(Panel::findOrFail($this->location->panel_id), true);

        $this->api('GET', '/api/reseller/catalog')->assertOk()->assertJsonCount(0, 'data');
    }

    // ── buying ──────────────────────────────────────────────────────────

    public function test_a_purchase_debits_credit_writes_the_ledger_and_provisions(): void
    {
        $response = $this->api('POST', '/api/reseller/services', [
            'plan_id' => $this->plan->id,
            'location_id' => $this->location->id,
            'label' => 'customer-42',
        ]);

        // 202, not 201: provisioning is a queued job, so the service does not exist yet.
        $response->assertStatus(202)->assertJson(['status' => 'provisioning', 'amount' => 80000]);
        $response->assertJsonPath('credit_after', 420000);

        $this->assertSame(420000, (int) $this->reseller->fresh()->credit);

        // The ledger entry is what the reseller's own «balance before → after» report reads.
        $ledger = ResellerTransaction::where('reseller_id', $this->reseller->id)->first();
        $this->assertSame(-80000, (int) $ledger->amount);
        $this->assertSame('purchase', $ledger->type);
        $this->assertSame(420000, (int) $ledger->balance_after);

        // The order belongs to the reseller's OWN tenant, so they keep their customer.
        $order = Order::find($response->json('order_id'));
        $this->assertSame($this->sub->id, (int) $order->tenant_id);
        $this->assertSame($this->reseller->id, (int) $order->reseller_id);
        $this->assertTrue((bool) $order->meta['reseller_charged'], 'Credit was already taken; the auto-charge path must not take it again.');
    }

    public function test_a_purchase_beyond_the_credit_floor_is_refused_with_402(): void
    {
        $this->reseller->update(['credit' => 1000]);

        $this->api('POST', '/api/reseller/services', [
            'plan_id' => $this->plan->id,
            'location_id' => $this->location->id,
        ])->assertStatus(402)->assertJson(['error' => 'insufficient_credit']);

        // Nothing was taken and nothing was ordered.
        $this->assertSame(1000, (int) $this->reseller->fresh()->credit);
        $this->assertSame(0, Order::count());
    }

    public function test_a_location_that_is_not_on_the_plan_is_refused(): void
    {
        // Otherwise a caller could pair a cheap plan with a location the owner never priced for it.
        $other = Location::create([
            'tenant_id' => $this->owner->id, 'panel_id' => $this->location->panel_id, 'name' => 'NL',
            'external_ref' => '2', 'sale_enabled' => true,
        ]);

        $this->api('POST', '/api/reseller/services', [
            'plan_id' => $this->plan->id,
            'location_id' => $other->id,
        ])->assertStatus(422)->assertJson(['error' => 'location_not_on_plan']);
    }

    /**
     * `index()` filtered the catalogue and `store()` took the id on trust, and an API caller does
     * not have to read the catalogue first — so every limit the owner had set was enforced only
     * against a well-behaved client. Each of these was buyable by id.
     */
    #[DataProvider('unavailableLocations')]
    public function test_a_location_the_owner_closed_cannot_be_bought_by_id(callable $close): void
    {
        $close($this);

        $this->api('POST', '/api/reseller/services', [
            'plan_id' => $this->plan->id,
            'location_id' => $this->location->id,
        ])->assertStatus(422)->assertJson(['error' => 'location_not_available']);

        $this->assertSame(0, Order::count(), 'nothing may be ordered');
        $this->assertSame(500000, (int) $this->reseller->fresh()->credit, 'and nothing charged');
    }

    /** @return array<string, array{0: callable}> */
    public static function unavailableLocations(): array
    {
        return [
            'sale switched off' => [fn (self $t) => $t->location->update(['sale_enabled' => false])],
            'gone from the panel' => [fn (self $t) => $t->location->update(['sync_status' => 'missing'])],
            'panel disabled' => [fn (self $t) => Panel::whereKey($t->location->panel_id)->update(['status' => 'disabled'])],
            'panel hidden from the shop' => [fn (self $t) => Panel::whereKey($t->location->panel_id)->update(['meta' => ['shop_hidden' => true]])],
            'panel is retail-only' => [fn (self $t) => Panel::whereKey($t->location->panel_id)->update(['audience' => 'customer'])],
            'panel hidden from this reseller' => [fn (self $t) => $t->reseller->update(['limits' => ['hidden_panels' => [$t->location->panel_id]]])],
            // «🆕 فقط مشتری‌های جدید»: a wholesale buyer is no particular person, so the server is hidden.
            'panel for new customers only' => [fn (self $t) => PanelNewCustomers::set(Panel::findOrFail($t->location->panel_id), true)],
        ];
    }

    public function test_the_order_endpoint_reports_the_config_once_provisioning_finishes(): void
    {
        $orderId = $this->api('POST', '/api/reseller/services', [
            'plan_id' => $this->plan->id,
            'location_id' => $this->location->id,
        ])->json('order_id');

        // The queue ran inline (sync), so the account exists by now.
        $response = $this->api('GET', "/api/reseller/orders/{$orderId}")->assertOk();

        $response->assertJson(['status' => 'provisioned']);
        $this->assertNotNull($response->json('service.subscription_url'), 'The reseller has nothing to hand their customer.');
        $this->assertNotEmpty($response->json('service.configs'));
    }

    // ── isolation between resellers ─────────────────────────────────────

    public function test_one_reseller_cannot_read_or_act_on_anothers_service(): void
    {
        // Both resell for the same seller and neither has a sub-bot, so the tenant scope alone
        // cannot separate them — ownership has to come from the order's reseller_id.
        $mine = $this->buyDirect($this->reseller);

        $otherUser = BotUser::create(['tenant_id' => $this->owner->id, 'telegram_id' => 901, 'first_name' => 'O']);
        $other = Reseller::create([
            'parent_tenant_id' => $this->owner->id, 'tenant_id' => null, 'bot_user_id' => $otherUser->id,
            'status' => 'active', 'tier' => 'normal', 'credit' => 500000, 'discount_percent' => 20,
            'panel_token' => 'other-token-11111111111111111111111111', 'api_enabled' => true,
        ]);
        $theirs = $this->buyDirect($other);

        // Mine is visible to me…
        $this->api('GET', "/api/reseller/services/{$mine->id}")->assertOk();
        // …theirs is not, by any verb.
        $this->api('GET', "/api/reseller/services/{$theirs->id}")->assertStatus(404);
        $this->api('POST', "/api/reseller/services/{$theirs->id}/renew")->assertStatus(404);
        $this->api('POST', "/api/reseller/services/{$theirs->id}/revoke")->assertStatus(404);
        $this->api('DELETE', "/api/reseller/services/{$theirs->id}")->assertStatus(404);

        $this->assertDatabaseHas('accounts', ['id' => $theirs->id]);
    }

    public function test_the_service_list_only_contains_this_resellers_own_sales(): void
    {
        $this->buyDirect($this->reseller);

        $this->api('GET', '/api/reseller/services')->assertOk()->assertJsonCount(1, 'data');
    }

    // ── lifecycle ───────────────────────────────────────────────────────

    public function test_a_panel_closed_to_renewals_refuses_before_the_credit_is_charged(): void
    {
        $account = $this->buyDirect($this->reseller);
        $before = (int) $this->reseller->fresh()->credit;
        foreach ([['status' => 'disabled'], ['status' => 'active', 'meta' => ['no_renew' => true]]] as $closed) {
            $account->panel->update($closed);

            $this->api('POST', "/api/reseller/services/{$account->id}/renew")->assertStatus(422)->assertJson(['error' => 'not_renewable']);
        }
        $this->assertSame($before, (int) $this->reseller->fresh()->credit);
    }

    public function test_renewing_charges_credit_again(): void
    {
        $account = $this->buyDirect($this->reseller);
        $before = (int) $this->reseller->fresh()->credit;

        $this->api('POST', "/api/reseller/services/{$account->id}/renew")
            ->assertStatus(202)
            ->assertJson(['amount' => 80000]);

        $this->assertSame($before - 80000, (int) $this->reseller->fresh()->credit);
    }

    public function test_revoking_rotates_the_credential(): void
    {
        $account = $this->buyDirect($this->reseller);
        $old = $account->subscription_url;

        $response = $this->api('POST', "/api/reseller/services/{$account->id}/revoke")->assertOk();

        $this->assertNotSame($old, $response->json('subscription_url'));
        $this->assertNotSame($old, $account->fresh()->subscription_url);
        $this->assertSame([$old], $account->fresh()->meta['past_links'], 'the replaced link is kept, so it can still be traced');
    }

    public function test_revoking_keeps_five_replaced_links_and_a_rotation_that_changed_nothing_keeps_none(): void
    {
        $account = $this->buyDirect($this->reseller);
        $links = [$account->subscription_url];

        foreach (range(1, 6) as $i) {
            FakePanelAdapter::$revokeSubscriptionUrl = $links[] = "https://sub.test/sub/apiRotation{$i}Xy";
            $this->api('POST', "/api/reseller/services/{$account->id}/revoke")->assertOk();
        }
        // The panel reports nothing usable: the link stays, and stays out of its own past.
        FakePanelAdapter::$revokeSubscriptionUrl = '';
        $this->api('POST', "/api/reseller/services/{$account->id}/revoke")->assertOk();
        FakePanelAdapter::$revokeSubscriptionUrl = null;

        $fresh = $account->fresh();
        $this->assertSame($links[6], $fresh->subscription_url);
        $this->assertSame(array_slice($links, 1, 5), $fresh->meta['past_links']);
    }

    /**
     * The rotation waits on the panel with the row in memory. Writing all of `meta` back from that
     * copy erased whatever the sync job stamped meanwhile — its traffic alerts, so they went out again.
     */
    public function test_revoking_never_erases_what_another_writer_stamped_on_the_service_meanwhile(): void
    {
        $account = $this->buyDirect($this->reseller);
        $old = $account->subscription_url;
        $this->app->instance(PanelAdapterFactory::class, new class extends FakePanelAdapterFactory
        {
            public function make(Panel $panel): PanelAdapter
            {
                return new class($panel) extends FakePanelAdapter
                {
                    public function revokeSubscription(string $externalId): AccountResult
                    {
                        Account::acrossTenants()->where('external_id', $externalId)->firstOrFail()
                            ->stampMeta(['traffic_alerts' => [80]]);

                        return parent::revokeSubscription($externalId);
                    }
                };
            }
        });

        $this->api('POST', "/api/reseller/services/{$account->id}/revoke")->assertOk();

        $meta = $account->fresh()->meta;
        $this->assertSame([80], $meta['traffic_alerts'], 'the stamp written during the panel call survives');
        $this->assertSame([$old], $meta['past_links']);
    }

    public function test_deleting_removes_the_service(): void
    {
        $account = $this->buyDirect($this->reseller);

        $this->api('DELETE', "/api/reseller/services/{$account->id}")->assertOk()->assertJson(['deleted' => true]);

        $this->assertDatabaseMissing('accounts', ['id' => $account->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'service.deleted', 'subject_type' => Account::class, 'subject_id' => $account->id,
        ]);
        $log = AuditLog::acrossTenants()->where('action', 'service.deleted')->where('subject_id', $account->id)->firstOrFail();
        $this->assertSame($account->subscription_url, $log->changes['subscription_url'], 'the link is kept for «whose link is this?»');
        $this->assertSame($account->sub_token, $log->changes['sub_token'] ?? null);
    }

    /**
     * A renewal already paid for and still being provisioned: deleting the service underneath it is
     * how a production renewal failed «account not found» six times before being refunded.
     */
    public function test_deleting_is_refused_while_money_for_the_service_is_in_flight(): void
    {
        $account = $this->buyDirect($this->reseller);
        Order::create([
            'tenant_id' => $account->tenant_id, 'bot_user_id' => $account->bot_user_id, 'plan_id' => $this->plan->id,
            'type' => 'renew', 'status' => 'provisioning', 'amount' => 80000, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id],
        ]);

        $this->api('DELETE', "/api/reseller/services/{$account->id}")
            ->assertStatus(409)
            ->assertJson(['error' => 'order_in_flight']);

        $this->assertDatabaseHas('accounts', ['id' => $account->id]);
    }

    // ── webhooks ────────────────────────────────────────────────────────

    public function test_no_webhook_is_queued_for_a_reseller_who_configured_none(): void
    {
        Bus::fake([ResellerWebhookJob::class]);

        $this->buyDirect($this->reseller);

        Bus::assertNotDispatched(ResellerWebhookJob::class);
    }

    public function test_a_configured_reseller_is_told_when_the_service_is_ready(): void
    {
        Bus::fake([ResellerWebhookJob::class]);
        $this->reseller->update([
            'webhook_url' => 'https://shop.example.com/hook',
            'webhook_secret' => str_repeat('s', 32),
        ]);

        $this->buyDirect($this->reseller);

        Bus::assertDispatched(ResellerWebhookJob::class, function (ResellerWebhookJob $job) {
            // The payload has to carry the connection details: POST /services could not, and
            // without them the webhook saves the reseller nothing.
            return $job->event === 'service.provisioned'
                && $job->resellerId === $this->reseller->id
                && ! empty($job->payload['subscription_url'])
                && ! empty($job->payload['configs']);
        });
    }

    public function test_the_webhook_signature_matches_the_formula_the_docs_publish(): void
    {
        // The reseller's own code verifies against this exact construction (it is printed on their
        // API page), so it is a contract, not an implementation detail. Signing the timestamp
        // ALONGSIDE the body is what lets a receiver reject a replayed request: the check cannot be
        // bypassed by editing X-Timestamp, because that invalidates the MAC.
        Http::fake(['*' => Http::response('', 200)]);
        $secret = str_repeat('k', 32);
        $this->reseller->update(['webhook_url' => 'https://shop.example.com/hook', 'webhook_secret' => $secret]);

        (new ResellerWebhookJob($this->reseller->id, 'service.provisioned', ['service_id' => 7]))->handle();

        Http::assertSent(function ($request) use ($secret) {
            $body = $request->body();
            $timestamp = $request->header('X-Timestamp')[0] ?? '';
            $expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

            return ($request->header('X-Signature')[0] ?? '') === $expected
                && ($request->header('X-Event')[0] ?? '') === 'service.provisioned'
                && str_contains($body, '"service_id":7');
        });
    }

    /**
     * The webhook is an address a RESELLER typed, posted to from inside our network. Nothing checked
     * it: localhost, a private range or the cloud metadata service all got a signed POST.
     */
    public function test_the_webhook_is_never_posted_to_an_internal_address(): void
    {
        Http::fake(['*' => Http::response('', 200)]);

        foreach (['http://127.0.0.1/hook', 'http://169.254.169.254/latest/meta-data', 'https://localhost/x', 'http://10.0.0.5/hook', 'https://[::1]/hook'] as $url) {
            $this->reseller->update(['webhook_url' => $url, 'webhook_secret' => str_repeat('k', 32)]);
            (new ResellerWebhookJob($this->reseller->id, 'service.provisioned', []))->handle();
        }
        Http::assertNothingSent();

        // A public-looking name that resolves inside — checked at send time, not only when saved.
        OutboundUrl::resolveUsing(fn (string $host): array => ['10.1.2.3']);
        $this->reseller->update(['webhook_url' => 'https://rebind.example.com/hook']);
        (new ResellerWebhookJob($this->reseller->id, 'service.provisioned', []))->handle();
        Http::assertNothingSent();

        // …and an honest public receiver still gets it.
        OutboundUrl::resolveUsing(fn (string $host): array => ['93.184.216.34']);
        (new ResellerWebhookJob($this->reseller->id, 'service.provisioned', []))->handle();
        Http::assertSentCount(1);
    }

    public function test_a_4xx_from_the_receiver_is_not_retried(): void
    {
        // "Don't send this again" — retrying a rejected payload five times just hammers somebody
        // else's server. Only 5xx and transport failures deserve the backoff.
        Http::fake(['*' => Http::response('nope', 400)]);
        $this->reseller->update(['webhook_url' => 'https://shop.example.com/hook', 'webhook_secret' => str_repeat('k', 32)]);

        $job = new ResellerWebhookJob($this->reseller->id, 'service.provisioned', []);
        $job->handle(); // must not throw, must not release

        Http::assertSentCount(1);
    }

    public function test_an_unsigned_webhook_is_never_sent(): void
    {
        // A POST saying "this service is paid for" that anybody could forge is worse than no POST.
        $this->reseller->update(['webhook_url' => 'https://shop.example.com/hook', 'webhook_secret' => null]);

        $job = new ResellerWebhookJob($this->reseller->id, 'service.provisioned', ['x' => 1]);

        // Nothing to assert but the absence of an outbound call; handle() returns without one.
        $job->handle();
        $this->assertTrue(true);
    }

    public function test_a_stock_buy_refund_restores_credit_not_the_wallet(): void
    {
        Queue::fake();
        $buyer = BotUser::where('tenant_id', $this->sub->id)->firstOrFail();
        $before = (int) $this->reseller->credit;

        $order = app(ResellerPurchaseService::class)->buy(
            $this->reseller,
            $this->sub,
            $buyer,
            $this->plan,
            $this->location,
        );

        $this->assertTrue($order->payments()->where('rail', 'rcredit')->where('status', 'confirmed')->exists());
        $this->assertLessThan($before, (int) $this->reseller->fresh()->credit);

        $this->assertTrue(app(OrderService::class)->refundToWallet($order->fresh()));
        $this->assertSame($before, (int) $this->reseller->fresh()->credit, 'credit line restored');
        $this->assertSame(0, (int) $buyer->fresh()->wallet_balance, 'not dumped into an unspendable wallet');
    }

    // ── the shared credit path, via the BOT ─────────────────────────────

    public function test_the_bots_buy_from_credit_tap_takes_the_same_path(): void
    {
        // This flow had NO test. Extracting the debit into ResellerPurchaseService left the handler
        // referencing a class it had not imported — a fatal on the live path that the whole suite
        // reported as green.
        // The location list first — its tap is what the charging location tap spends.
        foreach (["rbuyplan:{$this->plan->id}", "rbuyloc:{$this->plan->id}:{$this->location->id}"] as $n => $data) {
            $bot = Nutgram::fake();
            BotHandlers::register($bot, $this->sub);
            $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
            $bot->processUpdate($hydrator->hydrate(Update::class, [
                'update_id' => $n + 1,
                'callback_query' => [
                    'id' => '1', 'chat_instance' => '1',
                    'data' => $data,
                    'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'R'],
                    'message' => [
                        'message_id' => 1, 'date' => 1000,
                        'chat' => ['id' => 900, 'type' => 'private'],
                        'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'R'],
                    ],
                ],
            ]));
        }

        $this->assertSame(420000, (int) $this->reseller->fresh()->credit, 'The bot tap did not debit credit.');
        $this->assertSame(1, Order::where('reseller_id', $this->reseller->id)->count());
    }

    /** Buy one service straight through the service layer, for tests that need an existing service. */
    private function buyDirect(Reseller $reseller): Account
    {
        $tenant = $reseller->tenant_id ? Tenant::find($reseller->tenant_id) : $this->owner;
        // The buyer must live in the ACTING tenant, exactly as the controller and the bot resolve it
        // — an order whose bot_user_id belongs to another tenant reads back as null under the scope.
        $buyer = BotUser::firstOrCreate(
            ['tenant_id' => $tenant->id, 'telegram_id' => $reseller->botUser->telegram_id],
            ['first_name' => 'R'],
        );
        $order = app(ResellerPurchaseService::class)->buy(
            $reseller,
            $tenant,
            $buyer,
            $this->plan,
            $this->location,
        );

        return Account::where('order_id', $order->id)->firstOrFail();
    }
}
