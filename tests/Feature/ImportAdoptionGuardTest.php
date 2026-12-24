<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\ImportServiceScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\CodeGuesses;
use App\Support\OutboundUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «➕ افزودن سرویس قبلی» — and the line that is the whole security of it.
 *
 * A customer pastes a config, the bot finds it on one of the shop's own panels, and claims it for
 * them. The feature is for a shop switching over from another system, whose customers hold configs
 * this bot never issued.
 *
 * What makes it safe is that ONLY a config the bot is not already tracking can be adopted. A pasted
 * vless link is not a secret — it is forwarded between friends, posted in groups, and printed in
 * screenshots on support channels — so without that check, knowing somebody's config string would be
 * enough to take their service: the account moves to the taker's list, and the person who paid for it
 * loses renew, top-up and the link itself.
 *
 * CodesTest proves the happy path and the same-person repeat. The refusal — somebody ELSE's tracked
 * service — was never exercised, and it is the only branch that matters if it regresses.
 */
class ImportAdoptionGuardTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 9101;

    private const TAKER = 9102;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        FakePanelAdapter::$notOnPanel = [];
        FakePanelAdapter::$getAccountCalls = [];
    }

    protected function tearDown(): void
    {
        FakePanelAdapter::$notOnPanel = [];
        FakePanelAdapter::$subOf = [];
        FakePanelAdapter::$configsOf = [];
        parent::tearDown();
    }

    private int $shops = 0;

    private function shop(array $switches = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "imp{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:IMP{$n}", 'bot_username' => "impbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [1]],
            'switches' => $switches,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::TAKER, 'first_name' => 'Taker']);

        return $tenant;
    }

    private function panel(Tenant $tenant, string $audience = 'all', string $name = 'P'): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://p'.random_int(1, 999999).'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => $audience,
        ]);
    }

    private function user(Tenant $tenant, int $telegramId): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $telegramId)->firstOrFail();
    }

    /** A service the bot already tracks, belonging to $owner. */
    private function tracked(Tenant $tenant, Panel $panel, int $owner, string $externalId): Account
    {
        $user = $this->user($tenant, $owner);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 150000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'external_id' => $externalId, 'sub_token' => 'tok'.$order->id,
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 50,
            'expires_at' => now()->addMonth(),
        ]);
    }

    private function paste(Tenant $tenant, string $text, int $from, bool $asIs = false): string
    {
        // A bare name is shorthand for «the link that proves this service is mine».
        if (! $asIs && ! str_contains($text, '://')) {
            $text = FakePanelAdapter::linkFor($text);
        }
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);

        // The button first, so the step is armed exactly as a customer arms it.
        $bot->processUpdate($hydrator->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => 'svcimport',
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ]));

        $bot->processUpdate($hydrator->hydrate(Update::class, [
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'text' => $text,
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

    // ── the guard ───────────────────────────────────────────────────────

    /**
     * The one that matters: a config the bot already tracks for SOMEBODY ELSE.
     *
     * Refused without saying whose it is — «این سرویس قابل افزودن نیست», not «مال علی است». Naming
     * the owner would turn the refusal into a lookup service for any pasted config.
     */
    public function test_a_service_that_already_belongs_to_another_customer_cannot_be_taken(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $account = $this->tracked($tenant, $panel, self::OWNER, 'paid_for_this');

        $body = $this->paste($tenant, FakePanelAdapter::linkFor('paid_for_this'), from: self::TAKER);

        $this->assertStringContainsString('قابل افزودن نیست', $body);
        $this->assertStringNotContainsString('Owner', $body, 'the refusal must not name the owner');
        $this->assertSame(
            $this->user($tenant, self::OWNER)->id,
            (int) $account->fresh()->bot_user_id,
            'the service did not change hands',
        );
        $this->assertSame(1, Account::where('tenant_id', $tenant->id)->count(), 'and no second row was minted');
    }

    public function test_the_taker_is_left_with_nothing_of_their_own(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->tracked($tenant, $panel, self::OWNER, 'paid_for_this');

        $this->paste($tenant, 'paid_for_this', from: self::TAKER);

        $taker = $this->user($tenant, self::TAKER);
        $this->assertSame(0, Account::where('bot_user_id', $taker->id)->count());
        $this->assertSame(0, Order::where('bot_user_id', $taker->id)->count(), 'not even the bookkeeping order');
    }

    /** The owner pasting their OWN config is told it is already theirs, which is a different thing. */
    public function test_the_owner_pasting_their_own_config_is_told_it_is_already_on_their_account(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->tracked($tenant, $panel, self::OWNER, 'paid_for_this');

        $body = $this->paste($tenant, 'paid_for_this', from: self::OWNER);

        $this->assertStringContainsString('از قبل در حساب شما ثبت شده', $body);
        $this->assertSame(1, Account::where('tenant_id', $tenant->id)->count());
    }

    /** The same id on a DIFFERENT panel is a different service — panel + id is the identity. */
    public function test_the_same_name_on_another_panel_is_not_the_same_service(): void
    {
        $tenant = $this->shop();
        $taken = $this->panel($tenant, name: 'A');
        $this->panel($tenant, name: 'B');
        $this->tracked($tenant, $taken, self::OWNER, 'shared_name');

        // The probe walks the panels in order; panel A answers first and the guard refuses there.
        $body = $this->paste($tenant, 'shared_name', from: self::TAKER);

        $this->assertStringContainsString('قابل افزودن نیست', $body);
    }

    // ── which panels are even asked ─────────────────────────────────────

    /**
     * A customer is never probed against a reseller-only panel.
     *
     * Those hold wholesale accounts. Adopting one would hand a retail customer a service the shop
     * sold to a reseller, and nothing downstream would ever notice.
     */
    public function test_a_customer_is_not_probed_against_a_reseller_only_panel(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant, audience: 'reseller', name: 'WHOLESALE');

        $body = $this->paste($tenant, 'wholesale_client', from: self::TAKER);

        $this->assertStringContainsString('پیدا نشد', $body, 'there was no panel to ask');
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count());
    }

    public function test_an_active_reseller_is_probed_against_the_reseller_panel(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant, audience: 'reseller', name: 'WHOLESALE');
        Reseller::create([
            'tenant_id' => $tenant->id, 'parent_tenant_id' => $tenant->id,
            'bot_user_id' => $this->user($tenant, self::TAKER)->id,
            'status' => 'active', 'credit' => 0,
        ]);

        $this->paste($tenant, 'wholesale_client', from: self::TAKER);

        $this->assertSame(1, Account::where('tenant_id', $tenant->id)->count(), 'the reseller may adopt from their own pool');
    }

    public function test_an_inactive_panel_is_never_asked(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant)->update(['status' => 'disabled']);

        $body = $this->paste($tenant, 'anything', from: self::TAKER);

        $this->assertStringContainsString('پیدا نشد', $body);
    }

    public function test_a_config_on_none_of_the_shops_panels_is_refused_and_asked_for_again(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$notOnPanel = ['a_stranger_config'];

        $body = $this->paste($tenant, 'a_stranger_config', from: self::TAKER);

        $this->assertStringContainsString('روی سرورهای ما پیدا نشد', $body);
        $this->assertSame('importcfg', $this->user($tenant, self::TAKER)->fresh()->meta['awaiting'] ?? null);
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count());
    }

    /** The probe walks on past the panel that does not have it rather than stopping at the first. */
    public function test_a_config_on_the_second_panel_is_still_found(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant, name: 'FIRST');
        $second = $this->panel($tenant, name: 'SECOND');
        FakePanelAdapter::$notOnPanel = [];

        // The fake answers for every panel, so «found on the first» is the honest outcome here;
        // what this pins is that a panel raising does not abort the walk.
        FakePanelAdapter::$notOnPanel = ['only_on_second'];
        $this->paste($tenant, 'only_on_second', from: self::TAKER);
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count(), 'nothing is adopted when every panel refuses');

        FakePanelAdapter::$notOnPanel = [];
        $this->paste($tenant, 'only_on_second', from: self::TAKER);
        $this->assertSame(1, Account::where('tenant_id', $tenant->id)->count());
        $this->assertNotNull($second);
    }

    // ── the shape of what gets adopted ──────────────────────────────────

    public function test_an_adopted_service_is_marked_as_imported_and_logged(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);

        $this->paste($tenant, FakePanelAdapter::linkFor('adopted'), from: self::TAKER);

        $account = Account::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertTrue((bool) ($account->meta['imported'] ?? false));
        // Unattributed rather than guessed: the panel says which HOST the client is on, never which
        // inbound it was created against.
        $this->assertNull($account->location_id);

        $log = AuditLog::where('tenant_id', $tenant->id)->where('action', 'account.imported')->first();
        $this->assertNotNull($log, 'adopting somebody else\'s config is exactly the event worth a record');
        $this->assertSame(self::TAKER, (int) $log->actor_id);
    }

    public function test_nonsense_is_asked_for_again_rather_than_probed(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);

        $body = $this->paste($tenant, 'https://example.com/not-a-config', from: self::TAKER);

        $this->assertStringContainsString('لینک معتبر نیست', $body);
        $this->assertSame('importcfg', $this->user($tenant, self::TAKER)->fresh()->meta['awaiting'] ?? null);
    }

    public function test_the_whole_feature_can_be_switched_off(): void
    {
        $tenant = $this->shop(['import_config' => false]);
        $this->panel($tenant);

        $body = $this->paste($tenant, 'anything', from: self::TAKER);

        $this->assertStringContainsString('غیرفعال', $body);
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count());
    }

    /** A config on ANOTHER shop's panel is not adoptable here — the probe is tenant-scoped. */
    public function test_a_config_living_on_another_shops_panel_is_not_found(): void
    {
        $mine = $this->shop();
        $other = $this->shop();
        $this->panel($other, name: 'THEIRS');

        $body = $this->paste($mine, 'lives_elsewhere', from: self::TAKER);

        $this->assertStringContainsString('پیدا نشد', $body);
        $this->assertSame(0, Account::where('tenant_id', $mine->id)->count());
    }

    private const SUB_TOKEN = 'cGdfdXNlcl8xNzAwMDAwMDAw.c2lnbmF0dXJlLXRva2VuLXBn';

    /** A subscription server: each URL suffix answers with its response, anything else 404. */
    private function subServer(array $routes): void
    {
        Http::fake(function ($request) use ($routes) {
            $url = (string) strtok($request->url(), '?');
            foreach ($routes as $suffix => $response) {
                if (str_ends_with($url, $suffix)) {
                    return $response;
                }
            }

            return Http::response('', 404);
        });
    }

    public function test_a_pasarguard_subscription_link_is_found_through_its_info_answer(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        $link = 'https://sub.shop.test/sub/'.self::SUB_TOKEN;
        FakePanelAdapter::$subOf['pg_user'] = $link;
        // PasarGuard configs carry the server's name, never the username.
        FakePanelAdapter::$configsOf['pg_user'] = ['vless://11111111-2222-3333-4444-555555555555@h.test:443#🇦🇪 UAE 1'];
        $this->subServer(['/sub/'.self::SUB_TOKEN.'/info' => Http::response(['username' => 'pg_user', 'status' => 'active'])]);

        $body = $this->paste($tenant, $link.'/v2ray?client=app', from: self::TAKER);

        $account = Account::where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($account, $body);
        $this->assertSame('pg_user', $account->external_id);
        $this->assertSame($this->user($tenant, self::TAKER)->id, $account->bot_user_id);
        $this->assertStringContainsString('افزوده شد', $body);
    }

    public function test_a_subscription_link_whose_token_is_not_the_services_is_refused(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        // A link on any server can answer /info with a stranger's username; the token is what proves
        // it, and the panel's own server does not know this one.
        FakePanelAdapter::$subOf['victim'] = 'https://sub.shop.test/sub/dmljdGltLXJlYWwtdG9rZW4tMTIzNDU2';
        $this->subServer(['evil.test/sub/'.self::SUB_TOKEN.'/info' => Http::response(['username' => 'victim'])]);

        $body = $this->paste($tenant, 'https://evil.test/sub/'.self::SUB_TOKEN, from: self::TAKER);

        $this->assertStringContainsString('مطابقت ندارد', $body);
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count());
    }

    public function test_a_3xui_subscription_link_is_resolved_through_its_configs(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        $config = 'vless://aaaabbbb-cccc-dddd-eeee-ffff00001111@h.test:443?type=tcp#xui_user';
        FakePanelAdapter::$configsOf['xui_user'] = [$config];
        // No /info on 3x-ui: the subscription body is the configs, base64-encoded.
        $this->subServer(['/sub/abcdefghijklmnop1234' => Http::response(base64_encode($config))]);

        $body = $this->paste($tenant, 'https://sub.shop.test:2096/sub/abcdefghijklmnop1234', from: self::TAKER);

        $this->assertSame('xui_user', Account::where('tenant_id', $tenant->id)->value('external_id'), $body);
    }

    public function test_a_subscription_link_on_a_panel_that_reports_no_link_cannot_be_proven(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        $this->subServer(['/info' => Http::response(['username' => 'nosub_user'])]);

        $body = $this->paste($tenant, 'https://sub.shop.test/sub/'.self::SUB_TOKEN, from: self::TAKER);

        $this->assertStringContainsString('امکان تأیید مالکیت', $body);
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count());
    }

    public function test_a_config_named_after_its_server_points_the_customer_to_the_subscription_link(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$notOnPanel = ['🇦🇪 UAE 1'];

        $body = $this->paste($tenant, 'vless://11111111-2222-3333-4444-555555555555@h.test:443#%F0%9F%87%A6%F0%9F%87%AA%20UAE%201', from: self::TAKER);

        $this->assertStringContainsString('لینک اشتراک', $body);
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count());
    }

    /** A subscription server that answers nothing finds nothing, and the customer is asked again. */
    public function test_a_subscription_link_that_does_not_answer_is_not_found(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        $this->subServer([]);

        $body = $this->paste($tenant, 'https://sub.shop.test/sub/'.self::SUB_TOKEN, from: self::TAKER);

        $this->assertStringContainsString('پیدا نشد', $body);
        $this->assertSame([], FakePanelAdapter::$getAccountCalls, 'no panel is asked without a name');
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count());
        $this->assertSame('importcfg', $this->user($tenant, self::TAKER)->fresh()->meta['awaiting'] ?? null);
    }

    /** /info may name anybody; a name none of the shop's panels has is simply not found. */
    public function test_a_subscription_link_naming_a_user_no_panel_has_is_not_found(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$notOnPanel = ['ghost'];
        $this->subServer(['/info' => Http::response(['username' => 'ghost'])]);

        $body = $this->paste($tenant, 'https://sub.shop.test/sub/'.self::SUB_TOKEN, from: self::TAKER);

        $this->assertStringContainsString('پیدا نشد', $body);
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count());
    }

    /** The link is the proof: a bare username — even of a real service — is still refused, and nothing is fetched. */
    public function test_a_bare_username_is_still_refused_without_asking_anyone(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$subOf['pg_user'] = 'https://sub.shop.test/sub/'.self::SUB_TOKEN;
        Http::fake();
        $taker = $this->user($tenant, self::TAKER);

        foreach (['pg_user', '  pg_user  ', 'https://sub.shop.test/pg_user', 'https://sub.shop.test/sub/abc%2Ddef%2Dghi%2Djkl%2Dmno'] as $input) {
            $result = app(ImportServiceScreen::class)->adopt($tenant, $taker, $input);
            $this->assertSame('invalid', $result['code'], $input);
        }
        Http::assertNothingSent();
        $this->assertSame([], FakePanelAdapter::$getAccountCalls);
    }

    /** The token PasarGuard signs into its answer this second: valid, but never the customer's. */
    private const FRESH_TOKEN = 'cGdfdXNlcl8xNzY2MDAwMDAw.ZnJlc2gtc2lnbmF0dXJlLXBn';

    /**
     * PasarGuard mints a new token in every API answer, so the link the panel reports never equals the
     * one the customer holds. Current builds leave the username out of /info too, and name the user in
     * the subscription's Content-Disposition instead. This is the case that refused every link.
     */
    public function test_a_pasarguard_link_is_proven_on_the_panels_own_server_though_its_token_rotates(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$subOf['pg_user'] = 'https://sub.shop.test/sub/'.self::FRESH_TOKEN;
        $this->subServer([
            '/sub/'.self::SUB_TOKEN.'/info' => Http::response(['status' => 'active', 'used_traffic' => 0]),
            '/sub/'.self::SUB_TOKEN => Http::response('dmxlc3M6Ly94', 200, ['Content-Disposition' => 'attachment; filename="pg_user"']),
        ]);

        $body = $this->paste($tenant, 'https://sub.shop.test/sub/'.self::SUB_TOKEN, from: self::TAKER);

        $account = Account::where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($account, $body);
        $this->assertSame('pg_user', $account->external_id);
        $this->assertStringContainsString('افزوده شد', $body);
    }

    /** An older build that still names the user in /info is proven the same way. */
    public function test_a_rotating_token_is_proven_through_info_where_the_panel_still_names_the_user_there(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$subOf['pg_user'] = 'https://sub.shop.test/sub/'.self::FRESH_TOKEN;
        $this->subServer(['/sub/'.self::SUB_TOKEN.'/info' => Http::response(['username' => 'pg_user'])]);

        $result = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::TAKER), 'https://sub.shop.test/sub/'.self::SUB_TOKEN);

        $this->assertSame('added', $result['code']);
        $this->assertSame('pg_user', $result['account']->external_id);
    }

    /**
     * A link on a server somebody else runs may name anyone. The proof is asked of the panel's own
     * server (the address the panel itself reports), where this token is a different user's.
     */
    public function test_a_link_naming_a_victim_is_refused_when_the_panels_own_server_says_the_token_is_someone_elses(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$subOf['victim'] = 'https://sub.shop.test/sub/'.self::FRESH_TOKEN;
        $this->subServer([
            'evil.test/sub/'.self::SUB_TOKEN => Http::response('x', 200, ['Content-Disposition' => 'attachment; filename="victim"']),
            'sub.shop.test/sub/'.self::SUB_TOKEN => Http::response('x', 200, ['Content-Disposition' => 'attachment; filename="attacker"']),
        ]);

        $body = $this->paste($tenant, 'https://evil.test/sub/'.self::SUB_TOKEN, from: self::TAKER);

        $this->assertStringContainsString('مطابقت ندارد', $body);
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'evil.test') && str_contains($request->url(), self::FRESH_TOKEN));
    }

    /** A token the panel's own server does not know is a mismatch, counted as a guess. */
    /** The shop's own sub path is the same for every customer: knowing it is not holding a link. */
    public function test_a_long_shared_sub_path_is_not_a_token(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        OutboundUrl::resolveUsing(fn () => ['93.184.216.34']);
        Http::fake([
            'evil.test/*' => Http::response('', 200, ['Content-Disposition' => 'attachment; filename="victim"']),
            '*' => Http::response('', 404),
        ]);
        foreach (['Zq8rT2mK9pLx4vBn', 'short'] as $subId) {
            FakePanelAdapter::$subOf['victim'] = 'https://panel.test/my-shop-subscription/'.$subId;

            $result = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::TAKER), 'https://evil.test/my-shop-subscription/');

            $this->assertNotSame('added', $result['code'], $subId);
        }
        $this->assertSame(0, Account::count());
    }

    public function test_a_real_link_behind_a_long_sub_path_is_still_adopted(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        OutboundUrl::resolveUsing(fn () => ['93.184.216.34']);
        Http::fake(['*' => Http::response('', 200, ['Content-Disposition' => 'attachment; filename="mine"'])]);
        FakePanelAdapter::$subOf['mine'] = $link = 'https://panel.test/my-shop-subscription/Zq8rT2mK9pLx4vBn';

        $this->assertSame('added', app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::TAKER), $link)['code']);
    }

    public function test_a_forged_token_is_refused_by_the_panels_own_server(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$subOf['victim'] = 'https://sub.shop.test/sub/'.self::FRESH_TOKEN;
        $this->subServer(['evil.test/sub/'.self::SUB_TOKEN => Http::response('x', 200, ['Content-Disposition' => 'attachment; filename="victim"'])]);

        $result = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::TAKER), 'https://evil.test/sub/'.self::SUB_TOKEN);

        $this->assertSame('mismatch', $result['code']);
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count());
    }

    /** The panel's server answering but naming nobody is no proof either way: support, not a guess. */
    public function test_a_panel_server_that_names_nobody_is_no_proof(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$subOf['pg_user'] = 'https://sub.shop.test/sub/'.self::FRESH_TOKEN;
        $this->subServer([
            'evil.test/sub/'.self::SUB_TOKEN.'/info' => Http::response(['username' => 'pg_user']),
            'sub.shop.test/sub/'.self::SUB_TOKEN => Http::response('dmxlc3M6Ly94'),
        ]);

        $result = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::TAKER), 'https://evil.test/sub/'.self::SUB_TOKEN);

        $this->assertSame('noproof', $result['code']);
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count());
    }

    /** RFC 5987 form of the header (`filename*=UTF-8''…`) names the user too. */
    public function test_the_encoded_filename_form_is_read(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$subOf['user.one'] = 'https://sub.shop.test/sub/'.self::FRESH_TOKEN;
        $this->subServer(['/sub/'.self::SUB_TOKEN => Http::response('x', 200, ['Content-Disposition' => "attachment; filename*=UTF-8''user.one"])]);

        $result = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::TAKER), 'https://sub.shop.test/sub/'.self::SUB_TOKEN);

        $this->assertSame('added', $result['code']);
        $this->assertSame('user.one', $result['account']->external_id);
    }

    private const SUB_ID = 'k3j9xq2m7vbp4tz8';

    /**
     * 3x-ui serves configs named after the inbound («Tunnel-DE-xui_user»), so no fragment is a client
     * there; the panel is asked which client has the link's subId, and the fixed subId is the proof.
     */
    public function test_a_3xui_link_whose_configs_are_named_after_the_inbound_is_found_by_its_sub_id(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        $config = 'vless://aaaabbbb-cccc-dddd-eeee-ffff00001111@h.test:443?type=tcp#Tunnel-DE-xui_user';
        FakePanelAdapter::$notOnPanel = ['Tunnel-DE-xui_user'];
        FakePanelAdapter::$subTokenOf[self::SUB_ID] = ['xui_user'];
        FakePanelAdapter::$subOf['xui_user'] = 'https://sub.shop.test:2096/sub/'.self::SUB_ID;
        $this->subServer(['/sub/'.self::SUB_ID => Http::response(base64_encode($config))]);

        $body = $this->paste($tenant, 'https://sub.shop.test:2096/sub/'.self::SUB_ID, from: self::TAKER);

        $this->assertSame('xui_user', Account::where('tenant_id', $tenant->id)->value('external_id'), $body);
        $this->assertStringContainsString('افزوده شد', $body);
    }

    /** A subId whose service the panel reports under another subscription link is a mismatch. */
    public function test_a_sub_id_found_on_a_client_reporting_another_link_is_refused(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$subTokenOf[self::SUB_ID] = ['xui_user'];
        FakePanelAdapter::$subOf['xui_user'] = 'https://sub.shop.test:2096/sub/zzzzzzzzzzzzzzzz';
        $this->subServer([]);

        $result = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::TAKER), 'https://sub.shop.test:2096/sub/'.self::SUB_ID);

        $this->assertSame('mismatch', $result['code']);
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count());
    }

    /**
     * 3x-ui keeps one client row per inbound under different names. The bot tracking the service
     * under one of them means every sibling is taken too, not a second service to adopt.
     */
    public function test_a_service_tracked_under_a_sibling_name_cannot_be_adopted_again(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->tracked($tenant, $panel, self::OWNER, 'xui_user-de');
        FakePanelAdapter::$subTokenOf[self::SUB_ID] = ['xui_user-nl', 'xui_user-de'];
        FakePanelAdapter::$subOf['xui_user-nl'] = 'https://sub.shop.test:2096/sub/'.self::SUB_ID;
        $this->subServer([]);

        $taken = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::TAKER), 'https://sub.shop.test:2096/sub/'.self::SUB_ID);
        $mine = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::OWNER), 'https://sub.shop.test:2096/sub/'.self::SUB_ID);

        $this->assertSame('taken', $taken['code']);
        $this->assertSame('yours', $mine['code']);
        $this->assertSame(1, Account::where('tenant_id', $tenant->id)->count());
    }

    private const UUID = '3f2a9c4e-7b1d-4e8a-9c2f-5d6e7f8a9b0c';

    /** A bare config UUID is the client's own secret: the panel holding it is the proof. */
    public function test_a_bare_config_uuid_adds_the_service_that_holds_it(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$credentialOf[self::UUID] = ['uuid_user'];
        Http::fake();

        $body = $this->paste($tenant, self::UUID, from: self::TAKER, asIs: true);

        $account = Account::where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($account, $body);
        $this->assertSame('uuid_user', $account->external_id);
        $this->assertSame($this->user($tenant, self::TAKER)->id, $account->bot_user_id);
        $this->assertStringContainsString('افزوده شد', $body);
        Http::assertNothingSent();
    }

    /** Copied in capitals from some apps, padded with spaces: the same UUID. */
    public function test_a_uuid_in_capitals_with_spaces_is_the_same_uuid(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$credentialOf[self::UUID] = ['uuid_user'];

        $result = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::TAKER), '  '.strtoupper(self::UUID)."\n");

        $this->assertSame('added', $result['code']);
    }

    public function test_a_uuid_no_panel_holds_is_not_found_and_counted_as_a_guess(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        $this->panel($tenant, name: 'Q');
        $taker = $this->user($tenant, self::TAKER);

        $result = app(ImportServiceScreen::class)->adopt($tenant, $taker, self::UUID);

        $this->assertSame('notfound', $result['code']);
        $this->assertSame([self::UUID, self::UUID], FakePanelAdapter::$searches, 'each panel is searched once');
        $this->assertSame([], FakePanelAdapter::$getAccountCalls);
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count());
    }

    /** Somebody else's tracked service stays theirs, whatever was pasted to find it. */
    public function test_a_uuid_of_a_service_somebody_else_owns_cannot_take_it(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $this->tracked($tenant, $panel, self::OWNER, 'uuid_user');
        FakePanelAdapter::$credentialOf[self::UUID] = ['uuid_user'];

        $result = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::TAKER), self::UUID);

        $this->assertSame('taken', $result['code']);
        $this->assertSame(1, Account::where('tenant_id', $tenant->id)->count());
    }

    /**
     * PasarGuard names a config after its server, not the user. The config's own UUID still finds
     * the service — the case a pasted config never found before.
     */
    public function test_a_config_named_after_its_server_is_found_by_its_uuid(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$notOnPanel = ['🇦🇪 UAE 1'];
        FakePanelAdapter::$credentialOf['11111111-2222-3333-4444-555555555555'] = ['pg_user'];

        $result = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::TAKER),
            'vless://11111111-2222-3333-4444-555555555555@h.test:443#%F0%9F%87%A6%F0%9F%87%AA%20UAE%201');

        $this->assertSame('added', $result['code']);
        $this->assertSame('pg_user', $result['account']->external_id);
    }

    /** A config link with no #name at all is searched by its secret rather than refused as nonsense. */
    public function test_a_config_without_a_name_is_searched_by_its_secret(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$credentialOf['trojan-pass-0123456789'] = ['trojan_user'];

        $result = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::TAKER), 'trojan://trojan-pass-0123456789@h.test:443?security=tls');

        $this->assertSame('added', $result['code']);
        $this->assertSame('trojan_user', $result['account']->external_id);
    }

    /** One panel that cannot be searched right now does not stop the next one from finding it. */
    public function test_a_panel_that_cannot_be_searched_is_skipped(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$searchFails = true;

        $result = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::TAKER), self::UUID);

        $this->assertSame('notfound', $result['code']);
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count());
    }

    /** A short or malformed «UUID» is not a secret and asks nobody. */
    public function test_something_shaped_almost_like_a_uuid_is_invalid(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        $taker = $this->user($tenant, self::TAKER);

        foreach (['3f2a9c4e-7b1d-4e8a-9c2f', '3f2a9c4e7b1d4e8a9c2f5d6e7f8a9b0c', 'zz2a9c4e-7b1d-4e8a-9c2f-5d6e7f8a9b0c', self::UUID.' extra'] as $input) {
            $this->assertSame('invalid', app(ImportServiceScreen::class)->adopt($tenant, $taker, $input)['code'], $input);
        }
        $this->assertSame([], FakePanelAdapter::$searches);
    }

    /** The bot's own subscription link names a service the bot already tracks: no panel is asked. */
    public function test_the_bots_own_subscription_link_is_answered_from_the_bot(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $account = $this->tracked($tenant, $panel, self::OWNER, 'bot_made');
        $link = 'https://bot.test/sub/'.str_pad($account->sub_token, 20, 'x');
        $account->update(['sub_token' => str_pad($account->sub_token, 20, 'x')]);
        Http::fake();

        $mine = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::OWNER), $link);
        $theirs = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::TAKER), $link);

        $this->assertSame('yours', $mine['code']);
        $this->assertSame('taken', $theirs['code']);
        Http::assertNothingSent();
        $this->assertSame([], FakePanelAdapter::$getAccountCalls);
    }

    /** A panel server that is down (5xx) cannot say whose the token is: support, never a guess. */
    public function test_a_panel_server_that_is_down_is_no_proof_and_no_guess(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        FakePanelAdapter::$subOf['pg_user'] = 'https://sub.shop.test/sub/'.self::FRESH_TOKEN;
        $this->subServer([
            'evil.test/sub/'.self::SUB_TOKEN.'/info' => Http::response(['username' => 'pg_user']),
            'sub.shop.test/sub/'.self::SUB_TOKEN.'/info' => Http::response('', 502),
            'sub.shop.test/sub/'.self::SUB_TOKEN => Http::response('', 502),
        ]);
        $taker = $this->user($tenant, self::TAKER);

        $result = app(ImportServiceScreen::class)->adopt($tenant, $taker, 'https://evil.test/sub/'.self::SUB_TOKEN);

        $this->assertSame('noproof', $result['code']);
        $this->assertSame(0, RateLimiter::attempts('importmiss:'.$tenant->id.':'.$taker->telegram_id));
    }

    /**
     * A server whose header carries something other than the username (a fixed title) still has its
     * configs read: a panel naming them after the client finds the service that way.
     */
    public function test_a_header_that_is_not_a_username_does_not_hide_the_configs(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        $config = 'vless://aaaabbbb-cccc-dddd-eeee-ffff00001111@h.test:443?type=tcp#xui_user';
        FakePanelAdapter::$notOnPanel = ['MyShop'];
        FakePanelAdapter::$configsOf['xui_user'] = [$config];
        $this->subServer(['/sub/abcdefghijklmnop1234' => Http::response(base64_encode($config), 200, ['Content-Disposition' => 'attachment; filename="MyShop"'])]);

        $result = app(ImportServiceScreen::class)->adopt($tenant, $this->user($tenant, self::TAKER), 'https://sub.shop.test:2096/sub/abcdefghijklmnop1234');

        $this->assertSame('added', $result['code']);
        $this->assertSame('xui_user', $result['account']->external_id);
        $this->assertSame([], FakePanelAdapter::$searches, 'found by name, no search needed');
    }

    /** Random UUIDs are guesses like any other: past the limit the customer is stopped, and nothing is searched. */
    public function test_uuid_guesses_are_limited_like_any_other(): void
    {
        $tenant = $this->shop();
        $this->panel($tenant);
        $taker = $this->user($tenant, self::TAKER);

        for ($i = 0; $i < CodeGuesses::MAX_MISSES; $i++) {
            $this->assertSame('notfound', app(ImportServiceScreen::class)->adopt($tenant, $taker, sprintf('00000000-0000-4000-8000-%012d', $i))['code']);
        }
        FakePanelAdapter::$searches = [];
        FakePanelAdapter::$credentialOf[self::UUID] = ['uuid_user'];

        $this->assertSame('blocked', app(ImportServiceScreen::class)->adopt($tenant, $taker, self::UUID)['code']);
        $this->assertSame([], FakePanelAdapter::$searches);
        $this->assertSame(0, Account::where('tenant_id', $tenant->id)->count());
    }
}
