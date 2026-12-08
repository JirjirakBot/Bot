<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\ResellerSelfScreen;
use App\Models\BotMessageExpiry;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A reseller running several white-label bots, and the parent admin switching one of them off.
 *
 * The rules pinned here: ownership is per bot (routing, billing, refunds, cost of goods); an admin
 * disable is the admin's alone — the reseller can neither resume it nor launder it through delete
 * and re-add; a reseller-wide suspend stops every bot and reactivation restores only the ones that
 * were running; the per-reseller limit holds; and a deleted bot keeps its customers.
 */
class ResellerMultiBotTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 900;

    private const RESELLER = 777;

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    /** @return array{parent:Tenant,reseller:Reseller,user:BotUser} */
    private function world(int $maxBots = 3): array
    {
        $parent = Tenant::create([
            'slug' => 'acme', 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT', 'locale' => 'fa',
            'bot_token' => 'parent-token', 'bot_username' => 'acme_bot', 'status' => 'active',
            'webhook_secret' => 'parent-secret', 'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $user = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Sara', 'role' => 'reseller']);
        $reseller = Reseller::create([
            'parent_tenant_id' => $parent->id, 'bot_user_id' => $user->id,
            'status' => 'active', 'discount_percent' => 15, 'credit' => 100000, 'max_bots' => $maxBots,
        ]);

        return compact('parent', 'reseller', 'user');
    }

    /** Submit a token through a screen step, with getMe() canned to answer as $username. */
    private function submit(Tenant $parent, BotUser $user, string $method, string $token, string $username, ?int $botId = null): Nutgram
    {
        $bot = Nutgram::fake();
        $bot->willReceive(['id' => crc32($username), 'is_bot' => true, 'first_name' => 'Child', 'username' => $username]);
        BotFactory::fakeUsing(fn () => $bot);

        try {
            $args = $botId === null ? [$user->fresh(), $token] : [$user->fresh(), $botId, $token];
            $this->onScreen(ResellerSelfScreen::class, $method, $bot, $parent, ...$args);
        } finally {
            BotFactory::fakeUsing(null);
        }

        return $bot;
    }

    private function addBot(Tenant $parent, BotUser $user, string $token, string $username): ?Tenant
    {
        $this->submit($parent, $user, 'saveNewBot', $token, $username);

        return Tenant::where('bot_username', $username)->orderByDesc('id')->first();
    }

    /** Run one update through the parent bot's handlers, returning every request body it made. */
    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);

        $preflight = new ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from): string
    {
        return $this->dispatch($tenant, [
            'callback_query' => [
                'id' => (string) random_int(1, 99999), 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ]);
    }

    private function say(Tenant $tenant, string $text, int $from): string
    {
        return $this->dispatch($tenant, [
            'message' => [
                'message_id' => 2, 'date' => 1000, 'text' => $text,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]);
    }

    /** POST a /start to a bot's webhook, the way Telegram does. */
    private function deliver(Tenant $bot, int $from = 5001)
    {
        $fakes = [];
        BotFactory::fakeUsing(function (string $token) use (&$fakes) {
            return $fakes[$token] ??= Nutgram::fake();
        });

        return $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $bot->webhook_secret])
            ->postJson("/bot/webhook/{$bot->webhook_secret}", [
                'update_id' => random_int(1, 99999),
                'message' => [
                    'message_id' => 1, 'date' => time(), 'text' => '/start',
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Ali'],
                ],
            ]);
    }

    // ── two bots, one reseller ─────────────────────────────────────────────

    public function test_two_bots_for_one_reseller_are_both_theirs_and_both_route(): void
    {
        ['parent' => $parent, 'reseller' => $reseller, 'user' => $user] = $this->world();

        $one = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');
        $two = $this->addBot($parent, $user, 'tok-2', 'sara_two_bot');

        $this->assertNotNull($one);
        $this->assertNotNull($two);
        $this->assertNotSame($one->id, $two->id);
        foreach ([$one, $two] as $bot) {
            $this->assertSame($reseller->id, (int) $bot->reseller_id);
            $this->assertSame($parent->id, (int) $bot->parent_tenant_id);
            $this->assertSame('reseller', $bot->type);
            $this->assertSame('active', $bot->status);
            $this->assertSame($reseller->id, Reseller::owning($bot)?->id, 'ownership is asked of the bot');
        }
        $this->assertSame($one->id, (int) $reseller->fresh()->tenant_id, 'the first bot is the primary');
        $this->assertSame(2, $reseller->fresh()->liveBots()->count());

        // Each webhook lands on its own shop.
        $this->deliver($one, 5001)->assertNoContent();
        $this->deliver($two, 5002)->assertNoContent();
        $this->assertDatabaseHas('bot_users', ['tenant_id' => $one->id, 'telegram_id' => 5001]);
        $this->assertDatabaseHas('bot_users', ['tenant_id' => $two->id, 'telegram_id' => 5002]);
    }

    /** A sale on the SECOND bot is the reseller's too: refunded to their credit, blocked by their standing. */
    public function test_a_sale_on_the_second_bot_is_attributed_to_the_reseller(): void
    {
        ['parent' => $parent, 'reseller' => $reseller, 'user' => $user] = $this->world();
        $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');
        $two = $this->addBot($parent, $user, 'tok-2', 'sara_two_bot');

        $buyer = BotUser::create(['tenant_id' => $two->id, 'telegram_id' => 6001]);
        $order = Order::create([
            'tenant_id' => $two->id, 'bot_user_id' => $buyer->id, 'type' => 'new', 'status' => 'paid',
            'amount' => 50000, 'currency' => 'IRT',
            'meta' => ['reseller_charged' => true, 'reseller_cost' => 30000],
        ]);

        app(OrderService::class)->reverseResellerCharge($order);
        $this->assertSame(130000, (int) $reseller->fresh()->credit, 'the charge from bot #2 went back to its reseller');

        $reseller->update(['status' => 'suspended']);
        $this->assertNotNull(app(OrderService::class)->resellerSaleBlock($two->fresh(), null, 'new'), 'bot #2 answers to its reseller\'s standing');
    }

    public function test_replacing_a_token_touches_only_that_bot(): void
    {
        ['parent' => $parent, 'user' => $user] = $this->world();
        $one = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');
        $two = $this->addBot($parent, $user, 'tok-2', 'sara_two_bot');
        $secret = $two->webhook_secret;

        $this->submit($parent, $user, 'saveReplacedToken', 'tok-2b', 'sara_new_bot', $two->id);

        $this->assertSame('tok-2b', $two->fresh()->bot_token);
        $this->assertSame('sara_new_bot', $two->fresh()->bot_username);
        $this->assertSame($secret, $two->fresh()->webhook_secret, 'the shop identity is stable');
        $this->assertSame('tok-1', $one->fresh()->bot_token, 'the other bot is untouched');
        $this->assertSame(2, Tenant::where('type', 'reseller')->count(), 'no new sub-tenant');
    }

    // ── the limit ──────────────────────────────────────────────────────────

    public function test_the_per_reseller_bot_limit_holds(): void
    {
        ['parent' => $parent, 'reseller' => $reseller, 'user' => $user] = $this->world(maxBots: 1);
        $this->assertSame(1, Reseller::DEFAULT_MAX_BOTS, 'backward compatible: one bot unless the admin says more');

        $this->assertNotNull($this->addBot($parent, $user, 'tok-1', 'sara_one_bot'));
        $this->assertNull($this->addBot($parent, $user, 'tok-2', 'sara_two_bot'), 'the second bot is refused');

        $out = $this->tap($parent, 'resbotnew', self::RESELLER);
        $this->assertStringContainsString('سقف 1 ربات', $out);
        $this->assertNotSame('resbotadd', $user->fresh()->meta['awaiting'] ?? null, 'the step is not armed at the limit');

        // The admin raises it, as a typed number through the existing field step.
        $this->tap($parent, "aresmaxbots:{$reseller->id}", self::OWNER);
        $this->say($parent, '۲', self::OWNER);
        $this->assertSame(2, (int) $reseller->fresh()->max_bots);
        $this->assertNotNull($this->addBot($parent, $user, 'tok-2', 'sara_two_bot'));

        // …and a typo cannot open the floodgates.
        $this->tap($parent, "aresmaxbots:{$reseller->id}", self::OWNER);
        $this->say($parent, '500', self::OWNER);
        $this->assertSame(Reseller::MAX_BOTS_CAP, (int) $reseller->fresh()->max_bots);
    }

    public function test_a_bot_another_shop_runs_cannot_be_added(): void
    {
        ['parent' => $parent, 'user' => $user] = $this->world();

        $this->submit($parent, $user, 'saveNewBot', 'parent-token', 'acme_bot');

        $this->assertSame(0, Tenant::where('type', 'reseller')->count(), 'the parent\'s own bot was not taken over');
    }

    // ── admin disable ──────────────────────────────────────────────────────

    public function test_the_admin_disables_one_bot_and_only_that_one_stops(): void
    {
        ['parent' => $parent, 'reseller' => $reseller, 'user' => $user] = $this->world();
        $one = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');
        $two = $this->addBot($parent, $user, 'tok-2', 'sara_two_bot');

        $confirm = $this->tap($parent, "aresbotoff:{$one->id}", self::OWNER);
        $this->assertStringContainsString('aresbotoffok:'.$one->id, $confirm, 'disabling asks first');
        $this->assertSame('active', $one->fresh()->status, 'nothing happens on the first tap');

        $this->tap($parent, "aresbotoffok:{$one->id}", self::OWNER);

        $this->assertSame('suspended', $one->fresh()->status);
        $this->assertNotNull($one->fresh()->admin_disabled_at);
        $this->assertSame('active', $two->fresh()->status, 'the other bot keeps running');
        $this->assertSame('active', $reseller->fresh()->status, 'the reseller is not suspended');

        $this->deliver($one->fresh())->assertForbidden();
        $this->deliver($two->fresh(), 5003)->assertNoContent();

        // The admin lists it that way, and brings it back.
        $this->assertStringContainsString('aresboton:'.$one->id, $this->tap($parent, "aresbots:{$reseller->id}", self::OWNER));
        $this->tap($parent, "aresboton:{$one->id}", self::OWNER);
        $this->assertSame('active', $one->fresh()->status);
        $this->assertNull($one->fresh()->admin_disabled_at);
    }

    public function test_the_reseller_cannot_resume_an_admin_disabled_bot(): void
    {
        ['parent' => $parent, 'user' => $user] = $this->world();
        $one = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');
        $this->tap($parent, "aresbotoffok:{$one->id}", self::OWNER);

        $out = $this->tap($parent, "resbotpause:{$one->id}", self::RESELLER);

        $this->assertStringContainsString('فقط مدیر', $out);
        $this->assertSame('suspended', $one->fresh()->status);
        $this->assertNotNull($one->fresh()->admin_disabled_at);
        $this->assertStringNotContainsString('resbotpause:'.$one->id, $this->tap($parent, "resbot:{$one->id}", self::RESELLER), 'no resume button for a bot the admin disabled');
    }

    /** Delete + re-add must not be a way round the admin's disable. */
    public function test_deleting_and_re_adding_an_admin_disabled_bot_keeps_it_disabled(): void
    {
        ['parent' => $parent, 'user' => $user] = $this->world();
        $one = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');
        $this->tap($parent, "aresbotoffok:{$one->id}", self::OWNER);

        $this->tap($parent, "resbotdelok:{$one->id}", self::RESELLER);
        $again = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');

        $this->assertSame($one->id, $again->id, 'the same shop came back');
        $this->assertNull($again->removed_at);
        $this->assertNotNull($again->admin_disabled_at);
        $this->assertSame('suspended', $again->status);
    }

    public function test_the_reseller_pauses_and_resumes_their_own_bot(): void
    {
        ['parent' => $parent, 'user' => $user] = $this->world();
        $one = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');

        $this->tap($parent, "resbotpause:{$one->id}", self::RESELLER);
        $this->assertSame('suspended', $one->fresh()->status);
        $this->assertNotNull($one->fresh()->reseller_paused_at);
        $this->deliver($one->fresh())->assertForbidden();

        $this->tap($parent, "resbotpause:{$one->id}", self::RESELLER);
        $this->assertSame('active', $one->fresh()->status);
        $this->assertNull($one->fresh()->reseller_paused_at);
    }

    /** Another reseller's bot id in a crafted callback resolves to nothing. */
    public function test_a_reseller_cannot_touch_someone_elses_bot(): void
    {
        ['parent' => $parent, 'user' => $user] = $this->world();
        $one = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');

        $other = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 888, 'first_name' => 'Other']);
        Reseller::create(['parent_tenant_id' => $parent->id, 'bot_user_id' => $other->id, 'status' => 'active']);

        $this->tap($parent, "resbotpause:{$one->id}", 888);
        $this->tap($parent, "resbotdelok:{$one->id}", 888);

        $this->assertSame('active', $one->fresh()->status);
        $this->assertNull($one->fresh()->removed_at);
    }

    // ── whole-reseller suspend ─────────────────────────────────────────────

    public function test_suspending_the_reseller_stops_every_bot_and_reactivating_restores_only_the_running_ones(): void
    {
        ['parent' => $parent, 'reseller' => $reseller, 'user' => $user] = $this->world();
        $disabled = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');
        $running = $this->addBot($parent, $user, 'tok-2', 'sara_two_bot');
        $paused = $this->addBot($parent, $user, 'tok-3', 'sara_three_bot');
        $this->tap($parent, "aresbotoffok:{$disabled->id}", self::OWNER);
        $this->tap($parent, "resbotpause:{$paused->id}", self::RESELLER);

        $this->tap($parent, "aressusp:{$reseller->id}", self::OWNER);
        foreach ([$disabled, $running, $paused] as $bot) {
            $this->assertSame('suspended', $bot->fresh()->status, "bot #{$bot->id} stops with its reseller");
        }
        $this->assertSame('reseller', $running->fresh()->suspended_by);

        $this->tap($parent, "aresreac:{$reseller->id}", self::OWNER);
        $this->assertSame('active', $running->fresh()->status, 'the running bot comes back');
        $this->assertSame('suspended', $disabled->fresh()->status, 'the admin-disabled one does not');
        $this->assertSame('suspended', $paused->fresh()->status, 'nor the one the reseller paused');
    }

    /** The credit-floor auto-suspend reaches every bot, not just the primary. */
    public function test_the_credit_floor_suspend_stops_every_bot(): void
    {
        ['parent' => $parent, 'reseller' => $reseller, 'user' => $user] = $this->world();
        $one = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');
        $two = $this->addBot($parent, $user, 'tok-2', 'sara_two_bot');

        $reseller->update(['status' => 'suspended']);
        $reseller->syncBotStatuses();

        $this->assertSame('suspended', $one->fresh()->status);
        $this->assertSame('suspended', $two->fresh()->status);
    }

    // ── delete ─────────────────────────────────────────────────────────────

    public function test_deleting_a_bot_keeps_its_customers_and_re_adding_revives_it(): void
    {
        ['parent' => $parent, 'reseller' => $reseller, 'user' => $user] = $this->world();
        $one = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');
        $two = $this->addBot($parent, $user, 'tok-2', 'sara_two_bot');
        BotUser::create(['tenant_id' => $one->id, 'telegram_id' => 7001]);

        $ask = $this->tap($parent, "resbotdelask:{$one->id}", self::RESELLER);
        $this->assertStringContainsString('resbotdelok:'.$one->id, $ask, 'delete asks first');
        $this->assertNull($one->fresh()->removed_at);

        $this->tap($parent, "resbotdelok:{$one->id}", self::RESELLER);

        $this->assertNotNull($one->fresh(), 'a status, never a row delete');
        $this->assertNotNull($one->fresh()->removed_at);
        $this->assertSame('suspended', $one->fresh()->status);
        $this->assertDatabaseHas('bot_users', ['tenant_id' => $one->id, 'telegram_id' => 7001]);
        $this->assertSame($two->id, (int) $reseller->fresh()->tenant_id, 'the primary moves to a bot they still have');
        $this->assertSame($reseller->id, Reseller::owning($one->fresh())?->id, 'still theirs for refunds');
        $this->assertStringNotContainsString('resbot:'.$one->id, $this->tap($parent, 'resbots', self::RESELLER), 'gone from their list');

        $again = $this->addBot($parent, $user, 'tok-1b', 'sara_one_bot');
        $this->assertSame($one->id, $again->id, 'the same shop, with its customers');
        $this->assertNull($again->removed_at);
        $this->assertSame('active', $again->status);
        $this->assertSame('tok-1b', $again->bot_token);
    }

    // ── the legacy single-bot path ─────────────────────────────────────────

    /** A reseller made the old way (`resellers.tenant_id`) owns that bot by the new rule too. */
    public function test_a_legacy_primary_pointer_links_the_bot(): void
    {
        ['parent' => $parent, 'user' => $user] = $this->world();
        $sub = Tenant::create([
            'slug' => 'legacy', 'name' => 'L', 'type' => 'reseller', 'parent_tenant_id' => $parent->id,
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $other = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 999]);
        $legacy = Reseller::create([
            'parent_tenant_id' => $parent->id, 'bot_user_id' => $other->id, 'tenant_id' => $sub->id, 'status' => 'active',
        ]);

        $this->assertSame($legacy->id, (int) $sub->fresh()->reseller_id);
        $this->assertSame([$sub->id], $legacy->botIds());
    }

    // ── review: money through the real sale path ───────────────────────────

    /** A plan on the parent's catalog, sold through a reseller sub-bot at 25% off (cost 150 000). */
    private function catalog(Tenant $parent): array
    {
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $panel = Panel::create([
            'tenant_id' => $parent->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create([
            'tenant_id' => $parent->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $category = Category::create(['tenant_id' => $parent->id, 'name' => '1m', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $parent->id, 'category_id' => $category->id, 'name' => '100GB',
            'duration_days' => 30, 'data_limit_gb' => 100, 'protocols' => ['vless'],
            'price_retail' => 200000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);

        return [$plan, $location];
    }

    /**
     * A customer of bot #2 buys: THIS reseller's credit pays for it (not another reseller of the same
     * shop), the ledger line points at that order, and breaking the floor stops every bot they run.
     */
    public function test_a_sale_on_the_second_bot_bills_its_own_reseller_and_the_floor_stops_every_bot(): void
    {
        ['parent' => $parent, 'reseller' => $reseller, 'user' => $user] = $this->world();
        $reseller->update(['discount_percent' => 25, 'credit' => 200000, 'tier' => 'normal']);
        [$plan, $location] = $this->catalog($parent);
        $one = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');
        $two = $this->addBot($parent, $user, 'tok-2', 'sara_two_bot');

        // Another reseller of the same shop, with a bot of their own, who must not be touched.
        $otherUser = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 888, 'first_name' => 'Other']);
        $other = Reseller::create(['parent_tenant_id' => $parent->id, 'bot_user_id' => $otherUser->id, 'status' => 'active', 'credit' => 500000, 'discount_percent' => 10]);
        $otherBot = $this->addBot($parent, $otherUser, 'tok-9', 'other_bot');
        $this->assertSame($other->id, (int) $otherBot->reseller_id);

        $customer = BotUser::create(['tenant_id' => $two->id, 'telegram_id' => 6001, 'wallet_balance' => 0]);
        $sale = app(OrderService::class)->createNew($customer, $plan, $location);
        app(OrderService::class)->markPaid($sale->fresh());

        $this->assertSame(50000, (int) $reseller->fresh()->credit, '200 000 − 150 000');
        $this->assertSame(500000, (int) $other->fresh()->credit, 'the other reseller is untouched');
        $tx = ResellerTransaction::where('reseller_id', $reseller->id)->where('type', 'purchase')->sole();
        $this->assertSame($sale->id, (int) $tx->reference_id);
        $this->assertSame('active', $one->fresh()->status);

        // A second sale on bot #2 breaks the floor (0 for a normal reseller) → every bot stops.
        $again = app(OrderService::class)->createNew($customer, $plan, $location);
        app(OrderService::class)->markPaid($again->fresh());

        $this->assertSame(-100000, (int) $reseller->fresh()->credit);
        $this->assertSame('suspended', $reseller->fresh()->status);
        foreach ([$one, $two] as $bot) {
            $this->assertSame('suspended', $bot->fresh()->status, "bot #{$bot->id} stops with its reseller");
            $this->assertSame('reseller', $bot->fresh()->suspended_by);
        }
        $this->assertSame('active', $otherBot->fresh()->status, 'another reseller\'s bot keeps running');

        // Refunding the sale on bot #2 goes back to the reseller who paid for it.
        app(OrderService::class)->reverseResellerCharge($again->fresh());
        $this->assertSame(50000, (int) $reseller->fresh()->credit);
    }

    // ── review: tenant isolation on the admin side ─────────────────────────

    public function test_an_admin_of_another_shop_cannot_touch_this_shops_reseller_bots(): void
    {
        ['parent' => $parent, 'reseller' => $reseller, 'user' => $user] = $this->world();
        $one = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');

        $shopB = Tenant::create([
            'slug' => 'shop-b', 'name' => 'B', 'type' => 'seller', 'currency' => 'IRT', 'locale' => 'fa',
            'bot_token' => 'b-token', 'bot_username' => 'b_bot', 'status' => 'active',
            'webhook_secret' => 'b-secret', 'branding' => ['admin_ids' => [4242]],
        ]);
        BotUser::create(['tenant_id' => $shopB->id, 'telegram_id' => 4242, 'first_name' => 'B']);

        $this->tap($shopB, "aresbotoffok:{$one->id}", 4242);
        $list = $this->tap($shopB, "aresbots:{$reseller->id}", 4242);
        $this->tap($shopB, "aresmaxbots:{$reseller->id}", 4242);
        $this->say($shopB, '9', 4242);

        $this->assertSame('active', $one->fresh()->status);
        $this->assertNull($one->fresh()->admin_disabled_at);
        $this->assertStringNotContainsString('sara_one_bot', $list);
        $this->assertSame(3, (int) $reseller->fresh()->max_bots);
    }

    public function test_a_word_for_the_bot_cap_is_asked_again_not_saved_as_zero(): void
    {
        ['parent' => $parent, 'reseller' => $reseller] = $this->world(maxBots: 2);

        $this->tap($parent, "aresmaxbots:{$reseller->id}", self::OWNER);
        $out = $this->say($parent, 'دو', self::OWNER);

        $this->assertSame(2, (int) $reseller->fresh()->max_bots, 'a word is not a zero');
        $this->assertStringContainsString('فقط عدد', $out);
        $owner = BotUser::where('tenant_id', $parent->id)->where('telegram_id', self::OWNER)->first();
        $this->assertSame("aresfield:maxbots:{$reseller->id}", $owner->meta['awaiting'] ?? null, 'the step stays armed');

        $this->say($parent, '۰', self::OWNER);
        $this->assertSame(0, (int) $reseller->fresh()->max_bots, 'an explicit zero is still allowed');
    }

    // ── review: tokens ─────────────────────────────────────────────────────

    /** An admin-disabled bot is still its reseller's: another reseller account cannot take it over. */
    public function test_another_resellers_disabled_bot_cannot_be_taken_over(): void
    {
        ['parent' => $parent, 'user' => $user] = $this->world();
        $one = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');
        $this->tap($parent, "aresbotoffok:{$one->id}", self::OWNER);
        $this->assertSame('suspended', $one->fresh()->status);

        $otherUser = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 888, 'first_name' => 'Other']);
        Reseller::create(['parent_tenant_id' => $parent->id, 'bot_user_id' => $otherUser->id, 'status' => 'active', 'max_bots' => 3]);

        $bot = $this->submit($parent, $otherUser, 'saveNewBot', 'tok-1', 'sara_one_bot');

        $this->assertSame(1, Tenant::where('bot_username', 'sara_one_bot')->count(), 'no second shop on the same bot');
        $this->assertSame('suspended', $one->fresh()->status);
        $sent = '';
        foreach ($bot->getRequestHistory() as $r) {
            $sent .= isset($r['request']) ? urldecode(TelegramRequests::raw($r['request'])) : '';
        }
        $this->assertStringNotContainsString('setWebhook', $sent);
    }

    /**
     * The same bot name on a live bot of theirs and on a deleted one: adding it again must find the
     * live one, not revive the deleted row into a second live shop on the same token.
     */
    public function test_re_adding_a_name_finds_the_live_bot_before_a_deleted_one(): void
    {
        ['parent' => $parent, 'reseller' => $reseller, 'user' => $user] = $this->world();
        $one = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');
        $two = $this->addBot($parent, $user, 'tok-2', 'sara_two_bot');
        $this->tap($parent, "resbotdelok:{$two->id}", self::RESELLER);
        // The reseller moves @sara_two_bot's token onto bot #1.
        $this->submit($parent, $user, 'saveReplacedToken', 'tok-2', 'sara_two_bot', $one->id);
        $this->assertSame('sara_two_bot', $one->fresh()->bot_username);

        $this->submit($parent, $user, 'saveNewBot', 'tok-2', 'sara_two_bot');

        $this->assertNotNull($two->fresh()->removed_at, 'the deleted row is not revived');
        $this->assertSame(1, $reseller->fresh()->liveBots()->where('bot_username', 'sara_two_bot')->count());
    }

    // ── review: deleting ───────────────────────────────────────────────────

    /** Telegram refusing deleteWebhook (token already revoked) must not leave the bot half-deleted. */
    public function test_deleting_a_bot_whose_token_is_dead_still_deletes_it(): void
    {
        ['parent' => $parent, 'reseller' => $reseller, 'user' => $user] = $this->world();
        $one = $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');

        BotFactory::fakeUsing(function (string $token) {
            if ($token === 'tok-1') {
                throw new RuntimeException('Unauthorized');
            }

            return Nutgram::fake();
        });
        try {
            $this->tap($parent, "resbotdelok:{$one->id}", self::RESELLER);
        } finally {
            BotFactory::fakeUsing(null);
        }

        $this->assertNotNull($one->fresh()->removed_at);
        $this->assertSame('suspended', $one->fresh()->status);
        $this->assertNull($reseller->fresh()->tenant_id, 'no primary left');
        $this->assertFalse($reseller->fresh()->hasOwnBot());

        // A second tap of the same stale «✅ بله، حذف کن» is refused, not re-applied.
        $removedAt = $one->fresh()->removed_at;
        $this->assertStringContainsString('پیدا نشد', $this->tap($parent, "resbotdelok:{$one->id}", self::RESELLER));
        $this->assertEquals($removedAt, $one->fresh()->removed_at);

        // With nothing left, the menu offers to build a bot again.
        $this->assertStringContainsString('ساخت ربات اختصاصی', $this->tap($parent, 'reseller:menu', self::RESELLER));
    }

    // ── review: auto-deleted payment messages on a second bot ──────────────

    /** A payment message sent by bot #2 is deleted through bot #2's token, not the primary's. */
    public function test_payment_messages_of_the_second_bot_are_deleted_with_its_own_token(): void
    {
        ['parent' => $parent, 'user' => $user] = $this->world();
        $this->addBot($parent, $user, 'tok-1', 'sara_one_bot');
        $two = $this->addBot($parent, $user, 'tok-2', 'sara_two_bot');
        $two->update(['branding' => array_merge($two->branding ?? [], ['paymsg_delete' => true, 'paymsg_hours' => 1])]);
        $row = BotMessageExpiry::acrossTenants()->create(['tenant_id' => $two->id, 'chat_id' => 6001, 'message_id' => 55, 'kind' => 'invoice']);
        $row->created_at = now()->subHours(2);
        $row->save();

        $tokens = [];
        TelegramSender::flushBots();
        BotFactory::fakeUsing(function (string $token) use (&$tokens) {
            $tokens[] = $token;
            $bot = Nutgram::fake();
            $bot->willReceive(true);

            return $bot;
        });
        try {
            Artisan::call('bot:expire-payment-messages');
        } finally {
            BotFactory::fakeUsing(null);
            TelegramSender::flushBots();
        }

        $this->assertSame(['tok-2'], $tokens);
        $this->assertSame('deleted', $row->fresh()->outcome);
    }
}
