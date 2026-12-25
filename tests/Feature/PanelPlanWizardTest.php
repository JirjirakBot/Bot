<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Jobs\CheckPanelHealthJob;
use App\Jobs\SyncPanelNodesJob;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Panels\PanelType;
use App\Support\InboundMode;
use App\Support\Num;
use App\Support\PanelConnect;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «افزودن پنل» and «پلن جدید», walked the way a seller walks them.
 *
 * What these hold: a connection that fails costs correcting one answer and not the whole wizard; a panel is
 * never saved with a login it refuses; a question with one possible answer is not asked; and an amount
 * typed the way people say it («۱۲۰ هزار») is that amount.
 */
class PanelPlanWizardTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Tenant $tenant;

    /** What the fake panel does: ok | badpass | cert | down. */
    private string $panelIs = 'ok';

    /** @var list<string> */
    private array $methods = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.panels.resolve_hosts' => false]);
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        Queue::fake();
        $this->tenant = Tenant::create([
            'slug' => 'wiz', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:T', 'bot_username' => 'wizbot', 'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        Http::fake(fn ($request) => $this->panel($request));
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function panel($request)
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            $this->panelIs === 'cert' => throw new ConnectionException('cURL error 60: SSL certificate problem: self-signed certificate'),
            $this->panelIs === 'down' => throw new ConnectionException('cURL error 28: Connection timed out after 10001 milliseconds'),
            str_ends_with($path, '/api/admin/token') => $this->panelIs === 'badpass'
                ? Http::response(['detail' => 'Incorrect username or password'], 401)
                : Http::response(['access_token' => 'jwt']),
            str_ends_with($path, '/api/inbounds') => Http::response(['vless' => [['tag' => 'in-1']]]),
            // Hiddify: only the current admin link is served.
            str_contains($path, '/NEWPATH/') => Http::response(['name' => 'admin']),
            default => Http::response(['detail' => 'Not Found'], 404),
        };
    }

    private function feed(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1, 1 << 30)] + $payload));

        $out = '';
        $this->methods = [];
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $this->methods[] = basename((string) $r['request']->getUri());
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function tap(string $data): string
    {
        $from = ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'];

        return $this->feed(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data, 'from' => $from,
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'from' => $from],
        ]]);
    }

    private function say(string $text): string
    {
        $from = ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'];

        return $this->feed(['message' => [
            'message_id' => 2, 'date' => 1000, 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'from' => $from, 'text' => $text,
        ]]);
    }

    private function meta(): array
    {
        return BotUser::where('telegram_id', self::ADMIN)->firstOrFail()->meta ?? [];
    }

    private function savedPanel(int $locations = 1, array $attrs = []): Panel
    {
        $panel = Panel::create($attrs + [
            'tenant_id' => $this->tenant->id, 'name' => 'آلمان', 'type' => 'marzban', 'base_url' => 'https://p'.uniqid().'.test',
            'username' => 'admin', 'password' => 'pw', 'status' => 'active', 'audience' => 'all',
        ]);
        for ($i = 1; $i <= $locations; $i++) {
            Location::create([
                'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => "loc-{$i}",
                'external_ref' => "in-{$i}", 'sale_enabled' => true, 'sort_order' => $i,
            ]);
        }

        return $panel;
    }

    private function category(array $attrs = []): Category
    {
        return Category::create($attrs + ['tenant_id' => $this->tenant->id, 'name' => 'یک ماهه', 'default_duration_days' => 30, 'sort_order' => 1]);
    }

    /** Type, name and address of a Marzban panel. */
    private function toLogin(string $url = 'https://mz.test:8000'): string
    {
        $this->tap('panelnew');
        $this->tap('paneltype:marzban');
        $this->say('آلمان');

        return $this->say($url);
    }

    // ── adding a panel ──────────────────────────────────────────────────

    public function test_a_wrong_password_is_named_and_only_the_login_is_asked_again(): void
    {
        $this->toLogin();
        $this->say('admin');
        $this->panelIs = 'badpass';
        $out = $this->say('wrong');

        $this->assertSame(0, Panel::count(), 'a login the panel refuses is not saved');
        $this->assertStringContainsString('این اطلاعات ورود را قبول نکرد', $out);
        $this->assertStringContainsString('panelfix:cred', $out);

        $this->panelIs = 'ok';
        $this->tap('panelfix:cred');
        $this->say('admin');
        $this->say('right');

        $panel = Panel::sole();
        $this->assertSame(['آلمان', 'https://mz.test:8000', 'right'], [$panel->name, $panel->base_url, $panel->password]);
    }

    public function test_correcting_the_address_does_not_ask_for_the_login_again(): void
    {
        $this->toLogin('https://typo.test:8000');
        $this->say('admin');
        $this->panelIs = 'down';
        $out = $this->say('s3cret');
        $this->assertStringContainsString('از سرور ربات جواب نداد', $out);
        $this->assertStringContainsString('panelfix:proxy', $out);

        $this->panelIs = 'ok';
        $this->assertStringContainsString('https://typo.test:8000', $this->tap('panelfix:url'));
        $this->say('https://mz.test:8000');

        $panel = Panel::sole();
        $this->assertSame(['https://mz.test:8000', 'admin', 's3cret'], [$panel->base_url, $panel->username, $panel->password]);
    }

    /** The setting lived on the panel's own screen, so a panel with its own certificate could not be added to reach it. */
    public function test_a_self_signed_panel_can_be_added(): void
    {
        $this->toLogin();
        $this->say('admin');
        $this->panelIs = 'cert';
        $this->assertStringContainsString('panelfix:tls', $this->say('pw'));

        $this->panelIs = 'ok';
        $this->tap('panelfix:tls');

        $this->assertFalse(Panel::sole()->meta['verify_tls']);
    }

    public function test_a_panel_only_a_proxy_reaches_can_be_added(): void
    {
        $this->toLogin();
        $this->say('admin');
        $this->panelIs = 'down';
        $this->say('pw');
        $this->tap('panelfix:proxy');
        $this->assertStringContainsString('❌', $this->say('nonsense'));
        $this->assertSame('panelproxy', $this->meta()['awaiting']);

        $this->panelIs = 'ok';
        $this->say('socks5://8.8.8.8:1080');

        $this->assertSame('socks5://8.8.8.8:1080', Panel::sole()->meta['proxy']);
    }

    public function test_the_login_is_wiped_from_the_chat_and_kept_encrypted_until_the_panel_is_saved(): void
    {
        $this->toLogin();
        $this->panelIs = 'badpass';
        $out = $this->say("admin\ns3cret-pw");

        $this->assertContains('deleteMessage', $this->methods);
        $this->assertStringContainsString('panelfix:cred', $out, 'both on one message fails into the same way on');
        $this->assertStringNotContainsString('s3cret-pw', $out);
        $this->assertStringNotContainsString('s3cret-pw', (string) json_encode($this->meta()));

        $this->panelIs = 'ok';
        $this->tap('panelfix:retry');
        $this->assertSame('s3cret-pw', Panel::sole()->password);
        $this->assertArrayNotHasKey('panel_wizard', $this->meta(), 'nothing of the login outlives the wizard');
    }

    public function test_an_address_without_its_scheme_is_completed(): void
    {
        $this->toLogin('mz.test:8000/dashboard/');
        $this->say("admin\npw");
        $this->assertSame('https://mz.test:8000', Panel::sole()->base_url);
    }

    public function test_the_name_can_be_the_suggested_one_and_a_stale_button_changes_nothing(): void
    {
        $this->savedPanel(attrs: ['name' => 'سرور ۲']);
        $this->tap('panelnew');
        $out = $this->tap('paneltype:marzban');
        $this->assertStringContainsString('سرور ۳', $out, '«سرور ۲» is taken');
        $this->tap('panelnamedef');
        $this->assertSame('سرور ۳', $this->meta()['panel_wizard']['name']);
        $this->assertSame('panelurl', $this->meta()['awaiting']);

        $this->tap('panelnamedef');
        $this->assertSame('panelurl', $this->meta()['awaiting'], 'the name was already answered');
    }

    public function test_back_from_the_name_returns_to_the_panel_types(): void
    {
        $this->tap('panelnew');
        $this->tap('paneltype:marzban');
        $this->assertStringContainsString('paneltype:3x-ui', $this->tap('wizback'));
    }

    public function test_a_way_on_from_a_wizard_that_is_over_does_nothing(): void
    {
        foreach (['retry', 'tls', 'url', 'cred', 'proxy'] as $what) {
            $this->assertStringContainsString('دیگر معتبر نیست', $this->tap("panelfix:{$what}"));
        }
        $this->assertSame(0, Panel::count());
        Http::assertNothingSent();
    }

    public function test_an_admin_without_the_panels_scope_cannot_finish_a_step_armed_before(): void
    {
        $this->toLogin();
        BotUser::where('telegram_id', self::ADMIN)->first();
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['admin_ids' => []])]);
        $this->say("admin\npw");
        $this->assertSame(0, Panel::count());
    }

    /**
     * Every unsaved panel of every shop had ONE key, `panel::auth:session`: the admin session opened by one
     * seller's probe was sent to the next seller's server.
     */
    public function test_two_panels_being_tried_never_share_a_login(): void
    {
        $key = fn (array $a) => (new Panel($a + ['type' => 'alireza', 'username' => 'admin', 'password' => 'pw']))->authCacheKey('session');

        $this->assertNotSame($key(['base_url' => 'https://a.test']), $key(['base_url' => 'https://b.test']));
        $this->assertNotSame($key(['base_url' => 'https://a.test']), $key(['base_url' => 'https://a.test', 'password' => 'other']));
        $this->assertStringNotContainsString('pw', $key(['base_url' => 'https://a.test']));

        $this->panelIs = 'ok';
        $first = new Panel(['type' => 'marzban', 'base_url' => 'https://a.test', 'username' => 'admin', 'password' => 'one']);
        $this->assertTrue(app(PanelAdapterFactory::class)->make($first)->health()->reachable);
        $this->panelIs = 'badpass';
        $second = new Panel(['type' => 'marzban', 'base_url' => 'https://b.test', 'username' => 'admin', 'password' => 'two']);
        $this->assertFalse(app(PanelAdapterFactory::class)->make($second)->health()->reachable, 'the second login is really tried');
        $this->assertFalse(Cache::has('panel::auth:jwt'));
    }

    // ── the step after a panel ──────────────────────────────────────────

    public function test_a_new_panel_ends_on_the_button_to_its_first_plan(): void
    {
        $sent = [];
        BotFactory::fakeUsing(function () use (&$sent) {
            return $sent[] = Nutgram::fake();
        });
        $panel = $this->savedPanel(0);
        app()->call([new SyncPanelNodesJob($panel->id, self::ADMIN, justAdded: true), 'handle']);

        $out = '';
        foreach (end($sent)->getRequestHistory() as $r) {
            $out .= isset($r['request']) ? TelegramRequests::raw($r['request']) : '';
        }
        $this->assertStringContainsString("plannewon:{$panel->id}", $out);
        $this->assertStringContainsString('آمادهٔ فروش', $out);
    }

    public function test_a_sync_queued_by_the_previous_release_still_runs(): void
    {
        $panel = $this->savedPanel(0);
        $old = str_replace('s:9:"justAdded";b:0;', '', serialize(new SyncPanelNodesJob($panel->id, self::ADMIN)), $n);
        $this->assertSame(1, $n);
        $count = (int) explode(':', $old)[3];
        $old = preg_replace('/^(O:\d+:"[^"]+":)\d+/', '${1}'.((int) explode(':', $old)[3] - 1), $old);
        $this->assertGreaterThan(1, $count);

        app()->call([unserialize($old), 'handle']);
        $this->assertSame(1, $panel->locations()->count());
    }

    // ── editing a panel's connection ────────────────────────────────────

    public function test_a_changed_login_is_checked_at_once_and_the_card_shows_it(): void
    {
        $panel = $this->savedPanel(attrs: ['health' => ['reachable' => true], 'last_health_at' => now()]);
        $this->panelIs = 'badpass';
        $this->tap("peset:user:{$panel->id}");
        $out = $this->say('someone');

        $this->assertStringContainsString('ارتباط با پنل برقرار نشد', $out);
        $this->assertStringContainsString("peset:pass:{$panel->id}", $out, 'the other half of the login is one tap away');
        $this->assertFalse($panel->fresh()->health['reachable'], '«تست اتصال» answered with the OLD login\'s reading');
        $this->assertStringContainsString('🔴 قطع', $this->tap("apanel:{$panel->id}"));
    }

    public function test_fixing_the_login_of_a_closed_panel_reopens_it_now(): void
    {
        $panel = $this->savedPanel(attrs: ['status' => 'unreachable']);
        $card = $this->tap("apanel:{$panel->id}");
        $this->assertStringContainsString("paneloff:{$panel->id}", $card, 'a server that is down can still be switched off');
        $this->tap("peset:pass:{$panel->id}");
        $this->say('right');

        $this->assertContains('deleteMessage', $this->methods);
        Queue::assertPushed(CheckPanelHealthJob::class);
    }

    /** Hiddify's secret path moves with its settings; saved as a plain address, the new link broke the panel. */
    public function test_a_new_hiddify_admin_link_replaces_address_path_and_key(): void
    {
        $uuid = '8e5f1a2b-1111-4222-8333-444455556666';
        $panel = $this->savedPanel(attrs: ['type' => 'hiddify', 'username' => null, 'password' => null, 'token' => 'old', 'meta' => ['proxy_path' => 'OLDPATH']]);
        $card = $this->tap("apanel:{$panel->id}");
        $this->assertStringContainsString('لینک ادمین', $card);
        $this->assertStringNotContainsString("peset:pass:{$panel->id}", $card, 'there is no password to change');

        $this->tap("peset:url:{$panel->id}");
        $this->assertStringContainsString('لینک ادمین هیدیفای نیست', $this->say('https://h.test/dashboard'));
        $this->say("https://h.test/NEWPATH/{$uuid}/admin/");

        $panel->refresh();
        $this->assertSame(['https://h.test', 'NEWPATH', $uuid], [$panel->base_url, $panel->meta['proxy_path'], $panel->token]);
    }

    // ── making a plan ───────────────────────────────────────────────────

    public function test_without_a_server_the_way_to_add_one_is_offered(): void
    {
        $this->assertStringContainsString('panelnew', $this->tap('plannew'));
    }

    public function test_one_server_with_one_location_opens_on_the_category(): void
    {
        $this->savedPanel();
        $category = $this->category();
        $out = $this->tap('plannew');

        $this->assertStringContainsString("plancat:{$category->id}", $out);
        $this->assertStringContainsString('(۱ از ۶)', $out);
        $this->assertStringNotContainsString('wizback', $out, 'there is no step before the first');
    }

    public function test_a_plan_is_made_with_taps_and_one_typed_price(): void
    {
        $panel = $this->savedPanel();
        $this->tap("plannewon:{$panel->id}");
        $this->tap('plancatsug:30');
        $this->tap('planq:name:auto');
        $this->tap('planq:dur:30');
        $this->tap('planq:gb:50');
        $this->tap('planq:ip:2');
        $this->tap('pwreset:no_reset');
        $out = $this->say('۱۲۰ هزار');

        $plan = Plan::sole();
        $this->assertSame(['۵۰ گیگ', 30, 50.0, 2, 120000], [$plan->name, $plan->duration_days, (float) $plan->data_limit_gb, $plan->ip_limit, (int) $plan->price_retail]);
        $this->assertSame('یک ماهه', $plan->category->name);
        $this->assertSame([$panel->id], $plan->locations->pluck('panel_id')->all());
        $this->assertStringContainsString("planlike:{$plan->id}", $out);
    }

    public function test_the_next_size_asks_only_for_volume_and_price(): void
    {
        $panel = $this->savedPanel(2);
        $first = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $this->category()->id, 'name' => '۵۰ گیگ', 'duration_days' => 1, 'duration_hours' => 12,
            'data_limit_gb' => 50, 'ip_limit' => 2, 'price_retail' => 120000, 'is_active' => true, 'protocols' => ['vless'], 'visibility' => 'reseller_only',
        ]);
        $first->locations()->attach($panel->locations()->first()->id);

        $this->assertStringContainsString('(۱ از ۲)', $this->tap("planlike:{$first->id}"));
        $this->assertStringContainsString('(۲ از ۲)', $this->say('100'));
        $this->say('200000');

        $next = Plan::latest('id')->first();
        $this->assertSame(
            ['۱۰۰ گیگ', 36, 2, 'reseller_only', $first->locations->pluck('id')->all(), 200000],
            [$next->name, $next->durationHours(), $next->ip_limit, $next->visibility, $next->locations->pluck('id')->all(), (int) $next->price_retail],
        );
    }

    /** Hidden after it was made: its copy must not go on sale to everybody. */
    public function test_a_copy_of_a_hidden_plan_is_hidden(): void
    {
        $panel = $this->savedPanel();
        $first = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $this->category()->id, 'name' => 'x', 'duration_days' => 30,
            'data_limit_gb' => 50, 'price_retail' => 120000, 'is_active' => true, 'protocols' => ['vless'], 'visibility' => 'hidden',
        ]);
        $first->locations()->attach($panel->locations()->first()->id);

        $this->tap("planlike:{$first->id}");
        $this->say('100');
        $this->say('200000');

        $this->assertSame([2, 'hidden'], [Plan::count(), Plan::latest('id')->first()->visibility]);
    }

    public function test_a_price_too_small_to_be_one_is_asked_about(): void
    {
        $panel = $this->savedPanel();
        $category = $this->category();
        $first = Plan::create(['tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'x', 'duration_days' => 30, 'data_limit_gb' => 10, 'price_retail' => 1, 'is_active' => true]);
        $first->locations()->attach($panel->locations()->first()->id);
        $this->tap("planlike:{$first->id}");
        $this->tap('planq:gb:20');

        $out = $this->say('۱۲۰');
        $this->assertSame(1, Plan::count(), 'nothing on sale at 120 Toman by accident');
        $this->assertStringContainsString('planpriceok:120000', $out);
        $this->tap('planpriceok:120000');
        $this->tap('planpriceok:120000');

        $this->assertSame(2, Plan::count(), 'and a second tap makes no second plan');
        $this->assertSame(120000, (int) Plan::latest('id')->first()->price_retail);
    }

    public function test_a_category_is_made_inside_the_wizard_and_only_once(): void
    {
        $this->savedPanel();
        $this->category(['name' => 'اقتصادی', 'default_duration_days' => 45]);
        $this->assertStringContainsString('plancatnew', $this->tap('plannew'));
        $this->tap('plancatnew');
        $this->say('ویژه');
        $this->assertSame('planname', $this->meta()['awaiting']);
        $this->tap('wizback');
        $this->say('ویژه');
        $this->assertSame(1, Category::where('name', 'ویژه')->count());

        $this->tap('wizback');
        $this->tap('wizback');
        $this->tap('plancat:'.Category::where('name', 'اقتصادی')->value('id'));
        $this->assertStringContainsString('planq:dur:45', $this->tap('planq:name:auto'), "the category's own length is a tap too");
    }

    public function test_a_button_of_a_question_already_answered_changes_nothing(): void
    {
        $this->savedPanel();
        $category = $this->category();
        $this->tap('plannew');
        $this->tap("plancat:{$category->id}");
        $this->tap('planq:name:auto');
        $this->tap('planq:dur:30');
        $this->assertStringContainsString('قبلاً جواب داده شده', $this->tap('planq:dur:90'));
        $this->assertSame(30, $this->meta()['plan_wizard']['duration']);
        $this->assertSame('plangb', $this->meta()['awaiting']);
    }

    public function test_a_new_server_can_be_told_to_give_every_ticked_location(): void
    {
        $panel = $this->savedPanel(2);
        $this->assertStringContainsString('planwmode', $this->tap('plannew'));
        $this->tap('planwmode');
        $this->assertSame(InboundMode::PLAN, InboundMode::of($panel->fresh()));
    }

    /** The mode is the panel's: on a server that already sells, it would change what others bought. */
    public function test_a_server_that_already_sells_keeps_its_mode(): void
    {
        $panel = $this->savedPanel(2);
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => BotUser::first()->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1, 'currency' => 'IRT',
        ]);
        Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => BotUser::first()->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'x', 'sub_token' => 't', 'status' => 'active', 'expires_at' => now()->addMonth(),
        ]);
        $this->assertStringNotContainsString('planwmode', $this->tap('plannew'));
        $this->tap('planwmode');
        $this->assertSame(InboundMode::ONE, InboundMode::of($panel->fresh()));
    }

    public function test_editing_a_price_reads_words_and_says_the_new_price(): void
    {
        $plan = Plan::create(['tenant_id' => $this->tenant->id, 'category_id' => $this->category()->id, 'name' => 'x', 'duration_days' => 30, 'price_retail' => 90000, 'is_active' => true]);
        $this->assertStringContainsString('90,000', $this->tap("pset:price:{$plan->id}"), 'the current one is in view');
        $this->assertStringContainsString('50,000', $this->say('۵۰ هزار'));
        $this->assertSame(50000, (int) $plan->fresh()->price_retail);

        $this->tap("pset:price:{$plan->id}");
        $this->assertStringContainsString('❌', $this->say('۵۰ تا ۶۰ هزار'));
        $this->assertSame(50000, (int) $plan->fresh()->price_retail);
    }

    public function test_a_copy_of_a_plan_ends_on_its_name_and_the_switch(): void
    {
        $plan = Plan::create(['tenant_id' => $this->tenant->id, 'category_id' => $this->category()->id, 'name' => 'x', 'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 90000, 'is_active' => true]);
        $this->tap("planclone:{$plan->id}");
        $copy = Plan::latest('id')->first();
        $out = $this->say('۱۰۰ هزار');

        $this->assertStringContainsString("pset:name:{$copy->id}", $out);
        $this->assertStringContainsString("plantoggle:{$copy->id}", $out);
    }

    public function test_the_unlimited_note_is_only_on_a_plan_shown_as_unlimited(): void
    {
        $plan = Plan::create(['tenant_id' => $this->tenant->id, 'category_id' => $this->category()->id, 'name' => 'x', 'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 90000, 'is_active' => true]);
        $this->assertStringNotContainsString('هدر اشتراک', $this->tap("aplan:{$plan->id}"));
        $plan->update(['fair_use' => true]);
        $this->assertStringContainsString('هدر اشتراک', $this->tap("aplan:{$plan->id}"));
        $this->assertStringContainsString('الان: ۵۰ گیگ', $this->tap("pset:gb:{$plan->id}"));
    }

    // ── the pieces ──────────────────────────────────────────────────────

    /** @return array<string, array{0:string, 1:?int}> */
    public static function amounts(): array
    {
        return [
            'digits' => ['120000', 120000], 'persian grouped' => ['۱۲۰٬۰۰۰ تومان', 120000], 'comma' => ['120,000', 120000],
            'thousands' => ['۱۲۰ هزار', 120000], 'thousands, toman' => ['۱۲۰ هزار تومان', 120000], 'k' => ['120k', 120000],
            'millions' => ['۱.۵ میلیون', 1500000], 'persian decimal' => ['۱٫۵ میلیون', 1500000], 'zero' => ['0', 0],
            'a range' => ['۵۰ تا ۶۰', null], 'a word' => ['رایگان', null], 'negative' => ['-5000', null], 'a fraction' => ['1.5', null],
            'half said' => ['۵۰ هزار و پانصد', null], 'absurd' => ['99999999999999999', null], 'empty' => ['', null],
        ];
    }

    #[DataProvider('amounts')]
    public function test_an_amount_in_toman(string $typed, ?int $expected): void
    {
        $this->assertSame($expected, Num::toman($typed));
    }

    public function test_every_panel_type_explains_a_failure_nobody_recognises(): void
    {
        foreach (PanelType::all() as $type) {
            $text = PanelConnect::failure($type, 'something odd');
            $this->assertStringContainsString('پنل اضافه نشد', $text);
            $this->assertStringContainsString('۲) ', $text, "{$type} has no checklist");
        }
    }
}
