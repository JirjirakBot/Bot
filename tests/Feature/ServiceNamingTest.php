<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\CancelRouter;
use App\Jobs\ProvisionAccountJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Services\Provisioning\ProvisioningService;
use App\Support\ServiceNote;
use App\Support\ServiceUsername;
use App\Support\UsernameStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «ali_6788755» — a subscription carries the buyer's own name and their Telegram id.
 *
 * Accounts used to be provisioned as `u{botUserId}o{orderId}`, which is unique and tells nobody
 * anything: an admin cannot say whose a panel row is without three lookups, and a customer with four
 * configs cannot tell them apart at all. So the buy flow asks for a name and the panel username is
 * built from it.
 *
 * Two halves are tested here, because the feature is only worth having if both hold:
 *
 *  • the STEP — asked before the invoice, skippable, refuses a name no panel would accept, and
 *    belongs to the customer who armed it;
 *  • the NAME — «name_id», deduplicated against the panel it is going onto, stable across a retry,
 *    and inside the 32-character ceiling Marzban and PasarGuard enforce.
 *
 * The deduplication is the part that is not cosmetic. Every adapter's createAccount() is idempotent by
 * username — it returns the EXISTING account rather than making a second one — so one person buying
 * twice under the same name would silently point two of our rows at one panel account, and the second
 * purchase would arrive with the first one's traffic and expiry.
 */
class ServiceNamingTest extends TestCase
{
    use RefreshDatabase;

    private const BUYER = 6788755;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    /** @return array{tenant:Tenant,panel:Panel,location:Location,plan:Plan,user:BotUser} */
    private function world(array $userAttrs = [], array $switches = []): array
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
            'switches' => $switches,
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P1',
            'base_url' => "http://p{$n}.test", 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        $user = BotUser::create(array_merge([
            'tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Milad',
        ], $userAttrs));

        return compact('tenant', 'panel', 'location', 'plan', 'user');
    }

    private function tap(Tenant $tenant, string $data, int $from = self::BUYER): string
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

    private function type(Tenant $tenant, string $text, int $from = self::BUYER): string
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
            Update::class,
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function account(array $attrs): Account
    {
        return Account::create(array_merge([
            'status' => 'active', 'data_limit_gb' => 100, 'expires_at' => now()->addDays(30),
        ], $attrs));
    }

    // ── the name itself ──────────────────────────────────────────────────

    public function test_a_typed_name_is_reduced_to_what_a_panel_accepts(): void
    {
        $this->assertSame('ali', ServiceUsername::slug('Ali'));
        $this->assertSame('ali', ServiceUsername::slug('  ali  '), 'stray spaces are a slip');
        $this->assertSame('ali_reza', ServiceUsername::slug('Ali Reza!'), 'separators collapse to one _');
        $this->assertSame('phone2024', ServiceUsername::slug('phone۲۰۲۴'), 'Persian digits are folded');
        $this->assertSame('averylongname', mb_substr('averylongnameindeed', 0, 13), 'sanity: the fixture is long');
        $this->assertSame(ServiceUsername::MAX_BASE, mb_strlen((string) ServiceUsername::slug('averylongnameindeed')));

        // Nothing a panel would take: username is `[a-zA-Z0-9_]`, so a Persian name has to be
        // refused rather than silently replaced with something the customer never chose.
        $this->assertNull(ServiceUsername::slug('علی'));
        $this->assertNull(ServiceUsername::slug('🎉'));
        $this->assertNull(ServiceUsername::slug(''));
        $this->assertNull(ServiceUsername::slug('a'), 'one character is not a name anybody means');
    }

    public function test_the_username_is_the_name_then_the_telegram_id(): void
    {
        $this->assertSame('ali_6788755', ServiceUsername::unique('ali', self::BUYER));
        $this->assertSame('ali_6788755', ServiceUsername::unique('Ali!', self::BUYER), 'and it slugs what it is given');
    }

    public function test_a_second_service_under_the_same_name_gets_its_own_username(): void
    {
        // Without this, createAccount()'s idempotency-by-username hands the second purchase the FIRST
        // one's panel account — same traffic, same expiry, two of our rows pointing at it.
        ['tenant' => $tenant, 'panel' => $panel, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $this->account([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'ali_'.self::BUYER,
        ]);

        $this->assertSame('ali_6788755_2', ServiceUsername::unique('ali', self::BUYER, $panel->id));
    }

    public function test_a_retry_of_the_same_order_recomputes_the_same_username(): void
    {
        // A provisioning job that failed after writing its account row must not step around itself:
        // the second attempt has to ask the panel for the SAME username, or it leaves the account the
        // first attempt made behind as an orphan.
        ['tenant' => $tenant, 'panel' => $panel, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $this->account([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'ali_'.self::BUYER,
        ]);

        $this->assertSame('ali_6788755', ServiceUsername::unique('ali', self::BUYER, $panel->id, $order->id));
    }

    public function test_the_same_name_is_free_again_on_a_different_panel(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $other = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P2',
            'base_url' => 'http://p-other.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all',
        ]);
        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $this->account([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => 'ali_'.self::BUYER,
        ]);

        $this->assertSame('ali_6788755', ServiceUsername::unique('ali', self::BUYER, $other->id));
    }

    public function test_a_username_never_exceeds_the_panels_limit(): void
    {
        $name = ServiceUsername::unique('abcdefghijklmnopqrstuvwxyz', '123456789012345678');

        $this->assertLessThanOrEqual(ServiceUsername::MAX_LENGTH, strlen($name));
        $this->assertStringEndsWith('123456789012345678', $name, 'the id is the part that must survive');
    }

    // ── provisioning uses it ─────────────────────────────────────────────

    public function test_a_named_purchase_arrives_on_the_panel_as_name_plus_telegram_id(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $order = app(OrderService::class)->createNew($user, $plan, $location);
        $order->update(['meta' => array_merge($order->meta ?? [], ['custom_name' => 'ali'])]);

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $account = Account::where('order_id', $order->id)->firstOrFail();
        $this->assertSame('ali_'.self::BUYER, $account->external_id);
        $this->assertSame('ali', $account->displayName(), 'and the customer still sees their own word for it');
    }

    public function test_an_unnamed_purchase_is_still_attributable(): void
    {
        // A trial, a claimed gift and a skipped naming step are never named by anybody, and an admin
        // still has to be able to tell whose a panel row is.
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world(['username' => 'MiladVpn']);
        $order = app(OrderService::class)->createNew($user, $plan, $location);

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $this->assertSame('miladvpn_'.self::BUYER, Account::where('order_id', $order->id)->value('external_id'));
    }

    public function test_a_buyer_with_nothing_latin_about_them_still_gets_a_valid_username(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world(['first_name' => 'میلاد']);
        $order = app(OrderService::class)->createNew($user, $plan, $location);

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $this->assertSame(ServiceUsername::FALLBACK.'_'.self::BUYER, Account::where('order_id', $order->id)->value('external_id'));
    }

    public function test_two_purchases_under_one_name_provision_two_distinct_panel_accounts(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();

        $first = app(OrderService::class)->createNew($user, $plan, $location);
        $first->update(['meta' => array_merge($first->meta ?? [], ['custom_name' => 'ali'])]);
        (new ProvisionAccountJob($first->id))->handle(app(ProvisioningService::class));

        $second = app(OrderService::class)->createNew($user, $plan, $location);
        $second->update(['meta' => array_merge($second->meta ?? [], ['custom_name' => 'ali'])]);
        (new ProvisionAccountJob($second->id))->handle(app(ProvisioningService::class));

        $this->assertSame('ali_'.self::BUYER, Account::where('order_id', $first->id)->value('external_id'));
        $this->assertSame('ali_'.self::BUYER.'_2', Account::where('order_id', $second->id)->value('external_id'));
    }

    public function test_a_node_change_keeps_the_name_and_never_reuses_the_old_username(): void
    {
        // A migration provisions on the target and then DELETES the old account, so the new username
        // has to differ from the old one — otherwise a move between two nodes of one panel hands back
        // the very account the teardown removes, and the customer's service disappears.
        ['tenant' => $tenant, 'panel' => $panel, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $origin = app(OrderService::class)->createNew($user, $plan, $location);
        $account = $this->account([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $origin->id, 'external_id' => 'ali_'.self::BUYER, 'meta' => ['label' => 'ali'],
        ]);
        $second = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-2',
            'external_ref' => '2', 'sale_enabled' => true,
        ]);

        $migrate = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'migrate', 'status' => 'pending', 'amount' => 0, 'currency' => 'IRT',
            'meta' => ['account_id' => $account->id, 'location_id' => $second->id],
        ]);
        (new ProvisionAccountJob($migrate->id))->handle(app(ProvisioningService::class));

        $moved = $account->fresh();
        $this->assertNotSame('ali_'.self::BUYER, $moved->external_id, 'the old username was deleted from the panel');
        $this->assertSame('ali_'.self::BUYER.'_o'.$migrate->id, $moved->external_id);
        $this->assertSame('ali', $moved->displayName(), 'the customer keeps their name for it');
    }

    // ── the shop's chosen style ──────────────────────────────────────────

    /** The style a shop picks is what its panel rows are actually called. */
    public function test_each_style_shapes_the_name_the_panel_receives(): void
    {
        $cases = [
            UsernameStyle::NAME_ID => fn (Order $o, Tenant $t) => 'ali_'.self::BUYER,
            UsernameStyle::NAME_ONLY => fn (Order $o, Tenant $t) => 'ali',
            UsernameStyle::PREFIX_ID => fn (Order $o, Tenant $t) => 'vpn_'.self::BUYER,
            UsernameStyle::PREFIX_TOKEN => fn (Order $o, Tenant $t) => 'vpn_'.ServiceUsername::token($o, 6),
            UsernameStyle::TOKEN => fn (Order $o, Tenant $t) => ServiceUsername::token($o, 8),
        ];

        foreach ($cases as $style => $expected) {
            ['tenant' => $tenant, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
            $tenant->update(['branding' => array_merge($tenant->branding ?? [], [
                'username_style' => $style, 'username_prefix' => 'vpn',
            ])]);

            $order = app(OrderService::class)->createNew($user->fresh(), $plan, $location);
            $order->update(['meta' => array_merge($order->meta ?? [], ['custom_name' => 'ali'])]);
            (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

            $this->assertSame(
                $expected($order->fresh(), $tenant),
                Account::where('order_id', $order->id)->value('external_id'),
                "style {$style}",
            );
        }
    }

    /** PasarGuard refuses a username under three characters, which failed a two-letter customer's trial. */
    public function test_a_two_letter_name_on_its_own_is_long_enough_for_the_panel(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], [
            'username_style' => UsernameStyle::NAME_ONLY,
        ])]);

        $names = [];
        foreach ([1, 2] as $purchase) {
            $order = app(OrderService::class)->createNew($user->fresh(), $plan, $location);
            $order->update(['meta' => array_merge($order->meta ?? [], ['custom_name' => 'al'])]);
            (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));
            $names[] = Account::where('order_id', $order->id)->value('external_id');
        }

        $this->assertSame(['al_1', 'al_1_2'], $names);
        $this->assertSame(
            'al_1',
            ServiceUsername::forOrder($tenant->fresh(), Order::orderBy('id')->firstOrFail(), $user, $panel->id, Order::min('id')),
            'a retry asks for the same name',
        );
        $this->assertSame('al_1', ServiceUsername::preview($tenant->fresh(), $user, 'al'), 'and the buyer is told that name');
        $this->assertSame('ali', ServiceUsername::preview($tenant->fresh(), $user, 'ali'), 'a longer name is left alone');
    }

    /** `u42o1337`: the scheme this bot used before names, for a shop whose panel notes still expect it. */
    public function test_the_legacy_style_names_by_user_and_order(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], [
            'username_style' => UsernameStyle::USER_ORDER,
        ])]);

        $order = app(OrderService::class)->createNew($user, $plan, $location);
        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $this->assertSame(
            'u'.$user->id.'o'.$order->id,
            Account::where('order_id', $order->id)->value('external_id'),
        );
    }

    /**
     * The token styles look random and must not BE random.
     *
     * A provisioning job that dies after writing its account row recomputes the name on retry. A
     * genuinely random token would compute a different one and leave the first attempt's account
     * orphaned on the panel — paid for, and belonging to nobody.
     */
    public function test_a_token_name_is_the_same_on_a_retry(): void
    {
        ['tenant' => $tenant, 'panel' => $panel, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], [
            'username_style' => UsernameStyle::TOKEN,
        ])]);
        $order = app(OrderService::class)->createNew($user, $plan, $location);

        $first = ServiceUsername::forOrder($tenant->fresh(), $order, $user, $panel->id, $order->id);
        // The failed attempt's row, holding the name the retry is about to compute again.
        $this->account([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id,
            'order_id' => $order->id, 'external_id' => $first,
        ]);
        $second = ServiceUsername::forOrder($tenant->fresh(), $order, $user, $panel->id, $order->id);

        $this->assertSame($first, $second, 'the retry recomputes its own name, not a second one');
        $this->assertSame(ServiceUsername::token($order, 8), $first);
    }

    /** Two shops on one shared panel must not derive the same token for their order #1. */
    public function test_two_shops_do_not_derive_the_same_token(): void
    {
        ['tenant' => $a, 'plan' => $planA, 'location' => $locA, 'user' => $userA] = $this->world();
        ['tenant' => $b, 'plan' => $planB, 'location' => $locB, 'user' => $userB] = $this->world();

        $orderA = app(OrderService::class)->createNew($userA, $planA, $locA);
        $orderB = app(OrderService::class)->createNew($userB, $planB, $locB);
        // Same order id in both shops is the collision worth ruling out; force it.
        $orderB->forceFill(['id' => $orderA->id])->syncOriginal();

        $this->assertNotSame(
            ServiceUsername::token($orderA, 8),
            ServiceUsername::token($orderB, 8),
        );
    }

    /** A style with no room for a name must not make the buyer type one. */
    public function test_a_nameless_style_skips_the_naming_step_and_shows_the_invoice(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->world();
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], [
            'username_style' => UsernameStyle::TOKEN,
        ])]);

        $body = $this->tap($tenant->fresh(), "buypp:{$location->panel_id}:{$plan->id}");

        $this->assertStringNotContainsString('نام اشتراک', $body, 'nothing to do with a typed name here');
        $this->assertStringContainsString('200,000', $body, 'straight to the invoice');
    }

    /** «فقط نام مشتری»: the step is still asked, and the example drops the id it will not use. */
    public function test_the_name_only_style_promises_what_it_will_deliver(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->world();
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], [
            'username_style' => UsernameStyle::NAME_ONLY,
        ])]);

        $body = $this->tap($tenant->fresh(), "buypp:{$location->panel_id}:{$plan->id}");

        $this->assertStringContainsString('نام اشتراک', $body);
        $this->assertStringNotContainsString('ali_'.self::BUYER, $body, 'the id is not part of this shape');
    }

    /** No prefix set: the shop's own brand is the prefix, which is why most shops never set one. */
    public function test_the_prefix_falls_back_to_the_shops_brand(): void
    {
        ['tenant' => $tenant] = $this->world();
        $tenant->update(['branding' => ['name' => 'VPN Land', 'admin_ids' => [900]]]);

        $this->assertSame('vpn_land', UsernameStyle::prefix($tenant->fresh()));
    }

    /** A reseller sells onto the seller's panels, so it names services the seller's way. */
    public function test_a_reseller_bot_inherits_the_sellers_style(): void
    {
        ['tenant' => $seller] = $this->world();
        $seller->update(['branding' => array_merge($seller->branding ?? [], [
            'username_style' => UsernameStyle::PREFIX_ID, 'username_prefix' => 'vpn',
        ])]);

        $child = Tenant::create([
            'slug' => 'sub-shop', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '2:T', 'bot_username' => 'subbot',
            'parent_tenant_id' => $seller->id, 'branding' => ['name' => 'Sub'],
        ]);

        $this->assertSame(UsernameStyle::PREFIX_ID, UsernameStyle::of($child));
        $this->assertSame('vpn', UsernameStyle::prefix($seller->fresh()));

        // Its own choice still wins — a white-label shop may want its own prefix.
        $child->update(['branding' => array_merge($child->branding ?? [], [
            'username_style' => UsernameStyle::TOKEN,
        ])]);
        $this->assertSame(UsernameStyle::TOKEN, UsernameStyle::of($child->fresh()));
    }

    /** The admin picker writes the style, and refuses a prefix no panel would accept. */
    public function test_the_admin_picks_a_style_and_a_valid_prefix(): void
    {
        ['tenant' => $tenant] = $this->world();

        $this->tap($tenant, 'unstyle:'.UsernameStyle::PREFIX_TOKEN, from: 900);
        $this->assertSame(UsernameStyle::PREFIX_TOKEN, UsernameStyle::of($tenant->fresh()));

        $this->tap($tenant->fresh(), 'unstyle:not_a_style', from: 900);
        $this->assertSame(UsernameStyle::PREFIX_TOKEN, UsernameStyle::of($tenant->fresh()), 'an invented key is refused');

        $this->tap($tenant->fresh(), 'unprefix', from: 900);
        $body = $this->type($tenant->fresh(), 'فروشگاه', from: 900);
        $this->assertStringContainsString('قابل استفاده نیست', $body, 'a Persian prefix cannot reach a panel');

        $this->type($tenant->fresh(), 'VPN Land', from: 900);
        $this->assertSame('vpn_land', UsernameStyle::prefix($tenant->fresh()));

        $this->tap($tenant->fresh(), 'unprefix', from: 900);
        $this->type($tenant->fresh(), '-', from: 900);
        $this->assertSame('shop', UsernameStyle::prefix($tenant->fresh()), '«-» returns to the brand default');
    }

    // ── the step in the buy flow ─────────────────────────────────────────

    public function test_the_buyer_is_asked_to_name_the_subscription_before_the_invoice(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();

        $body = $this->tap($tenant, "buypp:{$location->panel_id}:{$plan->id}");

        $this->assertStringContainsString('نام اشتراک', $body);
        $this->assertStringContainsString('ali_'.self::BUYER, $body, 'the example uses their own id');
        $this->assertStringNotContainsString('200,000', $body, 'the invoice waits for the answer');

        $order = Order::firstOrFail();
        $this->assertSame("buysvcname:{$order->id}", $user->fresh()->meta['awaiting'] ?? null);
        $this->assertNull($order->meta['custom_name'] ?? null);
    }

    public function test_the_typed_name_is_stamped_on_the_order_and_the_invoice_follows(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $this->tap($tenant, "buypp:{$location->panel_id}:{$plan->id}");

        $body = $this->type($tenant, 'Ali');

        $this->assertSame('ali', Order::firstOrFail()->meta['custom_name'] ?? null);
        $this->assertStringContainsString('ali_'.self::BUYER, $body, 'the buyer is told the full name');
        $this->assertStringContainsString('200,000', $body, 'and then asked to pay');
        $this->assertNull($user->fresh()->meta['awaiting'] ?? null, 'the step is done');
        $this->assertSame('ali', $user->fresh()->meta['service_name'] ?? null, 'remembered for next time');
    }

    public function test_a_name_no_panel_would_accept_is_refused_and_asked_again(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $this->tap($tenant, "buypp:{$location->panel_id}:{$plan->id}");
        $order = Order::firstOrFail();

        $body = $this->type($tenant, 'علی');

        $this->assertStringContainsString('حروف انگلیسی', $body);
        $this->assertNull($order->fresh()->meta['custom_name'] ?? null);
        $this->assertSame("buysvcname:{$order->id}", $user->fresh()->meta['awaiting'] ?? null, 'still armed');
    }

    public function test_skipping_the_name_goes_straight_to_the_invoice_and_disarms_the_step(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $this->tap($tenant, "buypp:{$location->panel_id}:{$plan->id}");
        $order = Order::firstOrFail();

        $body = $this->tap($tenant, "svcnm:{$order->id}:skip");

        $this->assertStringContainsString('200,000', $body);
        $this->assertNull($order->fresh()->meta['custom_name'] ?? null);
        // A left-over `awaiting` would swallow the customer's next message — a support question, a
        // «سلام» — into a wizard they have finished with.
        $this->assertNull($user->fresh()->meta['awaiting'] ?? null);
    }

    public function test_a_returning_buyer_reuses_their_last_name_in_one_tap(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $user->update(['meta' => ['service_name' => 'ali']]);

        $prompt = $this->tap($tenant, "buypp:{$location->panel_id}:{$plan->id}");
        $this->assertStringContainsString('svcnm:', $prompt);
        $this->assertStringContainsString('ali', $prompt);

        $order = Order::firstOrFail();
        $this->tap($tenant, "svcnm:{$order->id}:last");

        $this->assertSame('ali', $order->fresh()->meta['custom_name'] ?? null);
    }

    public function test_a_shop_can_turn_the_naming_step_off(): void
    {
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->world([], ['service_name' => false]);

        $body = $this->tap($tenant, "buypp:{$location->panel_id}:{$plan->id}");

        $this->assertStringContainsString('200,000', $body, 'the invoice comes straight away');
        $this->assertStringNotContainsString('نام اشتراک', $body);
    }

    public function test_the_name_step_cannot_be_pointed_at_someone_elses_order(): void
    {
        // The order id arrives in callback data, so it is never taken on trust: the shortcut resolves
        // it THROUGH the customer asking.
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location, 'user' => $owner] = $this->world();
        $order = app(OrderService::class)->createNew($owner, $plan, $location);
        $stranger = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242, 'first_name' => 'X']);
        $stranger->update(['meta' => ['service_name' => 'mine']]);

        $this->tap($tenant, "svcnm:{$order->id}:last", 4242);

        $this->assertNull($order->fresh()->meta['custom_name'] ?? null);
    }

    public function test_cancelling_the_name_step_returns_to_the_invoice_it_belongs_to(): void
    {
        // The order is made and payable; a buyer who does not want to name it must land back on their
        // own invoice rather than at the top of the shop.
        $this->assertSame('orderback:7', app(CancelRouter::class)->destination('buysvcname:7', false));
    }

    public function test_the_step_still_delivers_the_invoice_for_a_plan_with_a_multi_line_description(): void
    {
        // The production failure this guards. The invoice is sent with parse_mode HTML, the plan
        // description used to run through nl2br(), and Telegram refuses `<br>` outright — so for a
        // plan whose description had a line break in it, answering this step produced NOTHING: the
        // send 400'd, the customer sat looking at the prompt, and the order stayed unpaid. 87 of them
        // in one evening on the shop that had written a two-paragraph description.
        ['tenant' => $tenant, 'plan' => $plan, 'location' => $location] = $this->world();
        $plan->update(['description' => "خط اول.\nخط دوم\n\n\n--------------------"]);
        $this->tap($tenant, "buypp:{$location->panel_id}:{$plan->id}");

        $typed = $this->type($tenant, 'ali');
        $tapped = $this->tap($tenant, 'svcnm:'.Order::firstOrFail()->id.':skip');

        foreach (['typed' => $typed, 'shortcut' => $tapped] as $how => $body) {
            $this->assertStringNotContainsString('<br', $body, "the {$how} path still emits a tag Telegram rejects");
            $this->assertStringContainsString('200,000', $body, "the {$how} path did not reach the invoice");
        }
    }

    // ── the note the panel keeps ─────────────────────────────────────────

    public function test_the_note_names_the_customer_and_how_they_bought_it(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user] = $this->world(['username' => 'hakimham']);
        $order = app(OrderService::class)->createNew($user, $plan, $location);

        $note = ServiceNote::forOrder($order->fresh());

        $this->assertStringStartsWith(self::BUYER.' | hakimham | buy', $note);
        $this->assertStringContainsString('100GB', $note, 'which plan');
        $this->assertStringContainsString((string) $order->tracking_number, $note, 'and which order');
    }

    public function test_the_note_says_how_a_service_was_obtained(): void
    {
        // «did this person pay for it» is the reason an admin reads this field, and a trial, a gift and
        // an emergency config are all `type = new` orders — so the type alone cannot answer it.
        ['plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $order = app(OrderService::class)->createNew($user, $plan, $location);

        foreach ([
            [['trial' => true], 'trial'],
            [['emergency' => true], 'emergency'],
            [['custom' => true], 'custom'],
        ] as [$meta, $expected]) {
            $order->update(['meta' => $meta]);
            $this->assertStringContainsString(" | {$expected} | ", ServiceNote::forOrder($order->fresh()));
        }
    }

    public function test_a_pipe_inside_a_value_cannot_forge_another_field(): void
    {
        ['plan' => $plan, 'location' => $location, 'user' => $user] = $this->world();
        $plan->update(['name' => 'A | B']);
        $order = app(OrderService::class)->createNew($user, $plan->fresh(), $location);

        $note = ServiceNote::forOrder($order->fresh());

        $this->assertStringContainsString('A B', $note);
        $this->assertSame(5, count(explode(' | ', $note)), 'id, handle, kind, plan, tracking — and no more');
    }

    public function test_marzban_sends_the_note_with_the_new_user(): void
    {
        $bodies = $this->captureCreate('marzban', fn ($adapter) => $adapter->createAccount(new AccountSpec(
            label: 'ali_'.self::BUYER, protocols: ['vless'], dataLimitGb: 10,
            expiresAt: now()->addDays(30), locationRef: '1', note: '115027650 | hakimham | buy',
        )));

        $body = collect($bodies)->first(fn ($b) => isset($b['username']));
        $this->assertSame('115027650 | hakimham | buy', $body['note'] ?? null);
    }

    public function test_threexui_sends_the_note_as_the_clients_comment(): void
    {
        $bodies = $this->captureCreate('3x-ui', fn ($adapter) => $adapter->createAccount(new AccountSpec(
            label: 'ali_'.self::BUYER, protocols: ['vless'], dataLimitGb: 10,
            expiresAt: now()->addDays(30), locationRef: '1', note: '115027650 | hakimham | buy',
        )));

        $client = collect($bodies)->first(fn ($b) => isset($b['email']));
        $this->assertSame('115027650 | hakimham | buy', $client['comment'] ?? null);
    }

    public function test_every_panel_adapter_puts_the_note_somewhere(): void
    {
        // A source-level guard, in the spirit of the conformance kit: the field each panel keeps it in
        // has a different name on every one of them («note», «comment», «desc»), so the only thing that
        // can be checked mechanically is that a new adapter does not silently drop it.
        foreach (glob(app_path('Panels/*/*Adapter.php')) as $file) {
            if (basename($file) === 'PanelAdapter.php') {
                continue;   // the interface, which has no bodies to check
            }
            // IBSng: the user is made through two admin web forms (username/password only); the form field of its
            // «Comment» attribute is not part of the flow this adapter is built from, and guessing a field name
            // into a production billing system is worse than a note that stays in the bot.
            if (basename($file) === 'IbsngAdapter.php') {
                continue;
            }
            $this->assertStringContainsString(
                '$spec->note',
                (string) file_get_contents($file),
                basename($file).' never writes the buyer note into its panel.',
            );
        }
    }

    /**
     * The create body an adapter really sends. The idempotency probe must MISS — every adapter reuses
     * an existing account rather than 409-ing a paid order, and a fake that answered it would return
     * before sending anything.
     *
     * @return array<int, array<string,mixed>>
     */
    private function captureCreate(string $type, callable $create): array
    {
        $tenant = Tenant::create([
            'slug' => 'note'.(++$this->shops), 'name' => 'N', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => 'P',
            'base_url' => 'https://panel.test:8000', 'token' => 't',
            'username' => 'admin', 'password' => 'pw', 'status' => 'active', 'audience' => 'all',
            'meta' => ['verify_tls' => false],
        ]);

        $bodies = [];
        Http::fake(function ($request) use (&$bodies) {
            $url = (string) $request->url();
            $method = strtoupper($request->method());

            if (str_contains($url, '/token')) {
                return Http::response(['access_token' => 'tok'], 200);
            }
            if ($method === 'GET' && str_contains($url, '/api/user/')) {
                return Http::response(['detail' => 'not found'], 404);
            }
            if (str_contains($url, '/panel/api/clients/get/')) {
                return Http::response(['success' => false, 'obj' => null], 200);
            }
            if ($method === 'POST' && str_ends_with(rtrim($url, '/'), '/api/user')) {
                $bodies[] = $request->data();

                return Http::response(['username' => 'x'], 200);
            }
            if (str_contains($url, '/panel/api/inbounds/list')) {
                return Http::response(['success' => true, 'obj' => [
                    ['id' => 1, 'protocol' => 'vless', 'remark' => 'n1', 'enable' => true, 'streamSettings' => '{}'],
                ]], 200);
            }
            if (str_contains($url, '/panel/api/clients/add')) {
                $client = $request->data()['client'] ?? [];
                $bodies[] = is_array($client) ? $client : (json_decode((string) $client, true) ?: []);

                return Http::response(['success' => true], 200);
            }

            return Http::response(['success' => true, 'obj' => null], 200);
        });

        try {
            // The REAL factory, not the fake bound in setUp(): this test is about the HTTP body.
            $create((new PanelAdapterFactory)->make($panel));
        } catch (\Throwable) {
            // The read-back after the create is deliberately unsatisfiable; the body is already caught.
        }

        return $bodies;
    }
}
