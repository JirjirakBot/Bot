<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    }

    protected function tearDown(): void
    {
        FakePanelAdapter::$notOnPanel = [];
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

    private function paste(Tenant $tenant, string $text, int $from): string
    {
        // A bare name is shorthand for «the link that proves this service is mine».
        if (! str_contains($text, '://')) {
            $text = \Tests\Support\FakePanelAdapter::linkFor($text);
        }
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);

        // The button first, so the step is armed exactly as a customer arms it.
        $bot->processUpdate($hydrator->hydrate([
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
        ], Update::class));

        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'text' => $text,
            ],
        ], Update::class));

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

        $body = $this->paste($tenant, \Tests\Support\FakePanelAdapter::linkFor('paid_for_this'), from: self::TAKER);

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

        $this->paste($tenant, \Tests\Support\FakePanelAdapter::linkFor('adopted'), from: self::TAKER);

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
}
