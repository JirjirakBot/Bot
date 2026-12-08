<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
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
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\ConfigDelivery;
use App\Support\Switches;
use App\Support\TelegramSender;
use App\Support\TutorialButton;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📚 دکمهٔ کانال آموزش» — a link button under every message that hands a customer their service.
 *
 * Two halves: what the customer gets (the provisioning job and every ConfigDelivery path — purchase,
 * resend, the config picked from the list), and the admin screen that switches it and sets its link.
 */
class TutorialButtonTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 8171;

    private const SCOPED = 8172;   // an admin holding only «tickets»

    private const BUYER = 8201;

    private const GUIDE = 'https://t.me/guidechan';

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
            'slug' => 'tut'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:TUT', 'bot_username' => 'tutbot',
            'branding' => [
                'name' => 'Shop', 'admin_ids' => [self::ADMIN, self::SCOPED],
                'admin_scopes' => [(string) self::SCOPED => ['tickets']],
                'delivery_mode' => 'sublink',
            ],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::SCOPED, 'first_name' => 'Scoped']);
        $this->buyer = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Bahar']);

        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => 'http://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $this->location = Location::create(['tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true]);
        $category = Category::create(['tenant_id' => $this->tenant->id, 'name' => '1m', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'name' => 'Gold',
            'duration_days' => 30, 'data_limit_gb' => 20, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->syncWithoutDetaching([$this->location->id => ['price_delta' => 0]]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    // ── what the customer receives ───────────────────────────────────────────────────────────

    public function test_a_purchase_carries_the_button_on_the_link_message_when_on(): void
    {
        $this->configure(on: true);

        $calls = $this->provision($this->order());

        $link = $this->first($calls, fn ($c) => str_contains((string) ($c['body']['caption'] ?? ''), 'لینک اشتراک'));
        $this->assertNotNull($link, 'the subscription link was delivered');
        $rows = $link['body']['reply_markup']['inline_keyboard'];
        $last = end($rows);
        $this->assertCount(1, $last, 'the tutorial button sits alone on its row');
        $this->assertSame(self::GUIDE, $last[0]['url']);
        $this->assertSame(TutorialButton::DEFAULT_LABEL, $last[0]['text']);
    }

    public function test_switched_off_the_delivery_has_no_button_even_with_a_link_saved(): void
    {
        $this->configure(on: false);

        $calls = $this->provision($this->order());

        $this->assertNotNull($this->first($calls, fn ($c) => str_contains((string) ($c['body']['caption'] ?? ''), 'لینک اشتراک')));
        $this->assertStringNotContainsString('guidechan', $this->dump($calls));
    }

    public function test_switched_on_with_no_link_nothing_is_drawn(): void
    {
        $this->tenant->update(['switches' => [TutorialButton::SWITCH => true]]);

        $calls = $this->provision($this->order());

        $link = $this->first($calls, fn ($c) => str_contains((string) ($c['body']['caption'] ?? ''), 'لینک اشتراک'));
        $this->assertNotNull($link);
        $this->assertStringNotContainsString('t.me', $this->dump($calls));
        $this->assertNull(TutorialButton::button($this->tenant->fresh()));
    }

    public function test_a_resend_and_the_config_picked_from_the_list_carry_it_too(): void
    {
        $this->configure(on: true, label: '🎓 آموزش اتصال');
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['delivery_mode' => 'both'])]);
        $account = $this->account([
            'configs' => ['vless://a@h:443#CDN', 'vless://b@h:443#Direct'],
        ]);

        // «دریافت لینک» / an admin's resend: the subscription QR and the config list both carry it.
        $calls = $this->deliver(fn (Nutgram $bot) => ConfigDelivery::send($bot, self::BUYER, $account));
        $sub = $this->first($calls, fn ($c) => str_contains((string) ($c['body']['caption'] ?? ''), 'لینک اشتراک'));
        $picker = $this->first($calls, fn ($c) => str_contains((string) ($c['body']['text'] ?? ''), 'کانفیگ‌های سرویس شما'));
        $this->assertSame(self::GUIDE, $this->lastButton($sub)['url']);
        $this->assertSame('🎓 آموزش اتصال', $this->lastButton($sub)['text']);
        $this->assertSame(self::GUIDE, $this->lastButton($picker)['url']);
        // …and the list's own buttons are still there, above it.
        $this->assertStringContainsString('svccopy:'.$account->id, json_encode($picker['body']['reply_markup']));
        // The closing «✅ تمام شد» is not a service message and stays as it was.
        $done = $this->first($calls, fn ($c) => str_contains((string) ($c['body']['text'] ?? ''), 'تمام شد'));
        $this->assertStringNotContainsString('guidechan', json_encode($done['body']));

        $picked = $this->deliver(fn (Nutgram $bot) => ConfigDelivery::sendOne($bot, self::BUYER, $account, 1));
        $this->assertSame(self::GUIDE, $this->lastButton($picked[0])['url']);
    }

    public function test_a_resellers_bot_uses_its_own_setting_never_the_parents(): void
    {
        $this->configure(on: true);
        $sub = Tenant::create([
            'slug' => 'tutsub'.uniqid(), 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->tenant->id, 'bot_token' => '1:TUTSUB', 'bot_username' => 'tutsubbot',
            'branding' => ['name' => 'Sub', 'admin_ids' => [9001]],
        ]);
        $account = $this->account(['tenant_id' => $sub->id]);

        $calls = $this->deliver(fn (Nutgram $bot) => ConfigDelivery::send($bot, self::BUYER, $account->fresh()));
        $this->assertNotNull($this->first($calls, fn ($c) => str_contains((string) ($c['body']['caption'] ?? ''), 'لینک اشتراک')));
        $this->assertStringNotContainsString('guidechan', $this->dump($calls), "the parent's channel never reaches the reseller's customer");

        // Its own link, its own switch.
        TutorialButton::save($sub, ['url' => 'https://t.me/subguide']);
        $sub->update(['switches' => [TutorialButton::SWITCH => true]]);
        $calls = $this->deliver(fn (Nutgram $bot) => ConfigDelivery::send($bot, self::BUYER, $account->fresh()));
        $sent = $this->first($calls, fn ($c) => str_contains((string) ($c['body']['caption'] ?? ''), 'لینک اشتراک'));
        $this->assertSame('https://t.me/subguide', $this->lastButton($sent)['url']);
    }

    // ── the link it accepts ──────────────────────────────────────────────────────────────────

    public function test_only_telegram_links_are_accepted_and_normalised(): void
    {
        $this->assertSame('https://t.me/guidechan', TutorialButton::parse('@guidechan'));
        $this->assertSame('https://t.me/guidechan', TutorialButton::parse(' t.me/guidechan '));
        $this->assertSame('https://t.me/guidechan', TutorialButton::parse('https://telegram.me/guidechan'));
        $this->assertSame('https://t.me/+AbCdEf123', TutorialButton::parse('https://t.me/+AbCdEf123'));
        $this->assertSame('https://t.me/guidechan/12', TutorialButton::parse('t.me/guidechan/12'));
        $this->assertNull(TutorialButton::parse('https://example.com/guide'));
        $this->assertNull(TutorialButton::parse('guidechan'));
        $this->assertNull(TutorialButton::parse('t.me/guide chan'));
        $this->assertNull(TutorialButton::parse('@ab'));
    }

    // ── the admin screen ─────────────────────────────────────────────────────────────────────

    public function test_it_ships_off_and_is_reachable_from_the_features_screen_and_the_hub(): void
    {
        $this->assertFalse(Switches::enabled($this->tenant, TutorialButton::SWITCH));
        $this->assertContains(TutorialButton::SWITCH, Switches::toggleable());
        $this->assertStringContainsString('admin:tutbtn', $this->tap('admin:features'));
        $this->assertStringContainsString('admin:toggle:'.TutorialButton::SWITCH, $this->tap('admin:tutbtn'));
    }

    public function test_first_setup_asks_the_link_then_the_label_and_turns_it_on(): void
    {
        $this->tap('admin:tutbtn');
        $prompt = $this->tap('tutbtnurl');
        $this->assertStringContainsString('(۱ از ۲)', $prompt);

        // Not a Telegram link: refused, and the step stays armed.
        $this->assertStringContainsString('لینک تلگرام نیست', $this->send('https://example.com'));
        $this->assertSame('tutbtnurl', $this->admin()->meta['awaiting'] ?? null);

        $label = $this->send('@guidechan');
        $this->assertStringContainsString('(۲ از ۲)', $label);
        $this->assertNull(TutorialButton::url($this->tenant->fresh()), 'nothing is saved until the wizard ends');

        $this->send('🎓 آموزش اتصال');
        $tenant = $this->tenant->fresh();
        $this->assertSame(self::GUIDE, TutorialButton::url($tenant));
        $this->assertSame('🎓 آموزش اتصال', TutorialButton::label($tenant));
        $this->assertTrue(Switches::enabled($tenant, TutorialButton::SWITCH), 'giving it a link turns it on');
        $this->assertArrayNotHasKey('tutbtn_wizard', $this->admin()->meta ?? []);
    }

    public function test_a_required_channel_is_a_one_tap_answer_and_the_default_label_one_more(): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['channels' => ['@shopnews']])]);

        $prompt = $this->tap('tutbtnurl');
        $this->assertStringContainsString('tutbtnpick:0', $prompt);
        $this->assertStringContainsString('@shopnews', $prompt);

        $this->tap('tutbtnpick:0');
        $this->tap('tutbtnlblok');

        $tenant = $this->tenant->fresh();
        $this->assertSame('https://t.me/shopnews', TutorialButton::url($tenant));
        $this->assertSame(TutorialButton::DEFAULT_LABEL, TutorialButton::label($tenant));
        $this->assertFalse(TutorialButton::hasOwnLabel($tenant));
        $this->assertTrue(Switches::enabled($tenant, TutorialButton::SWITCH));
    }

    public function test_a_channel_picked_after_the_setup_was_cancelled_still_turns_the_button_on(): void
    {
        $this->tenant->update(['branding' => array_merge($this->tenant->branding, ['channels' => ['@shopnews']])]);
        $this->tap('tutbtnurl');
        $this->tap('cancel');

        $this->tap('tutbtnpick:0');   // a tap on the old prompt: no setup bag any more

        $tenant = $this->tenant->fresh();
        $this->assertSame('https://t.me/shopnews', TutorialButton::url($tenant));
        $this->assertTrue(Switches::enabled($tenant, TutorialButton::SWITCH), 'a first link saved with the button left off');
    }

    public function test_only_links_a_button_can_carry_are_accepted(): void
    {
        foreach (['@shopnews', 't.me/shopnews', 'https://t.me/shopnews/12', 't.me/+AbCdEfGh123', 'https://t.me/joinchat/AbCdEfGh123'] as $ok) {
            $this->assertNotNull(TutorialButton::parse($ok), "refused {$ok}");
        }
        foreach (['t.me/a/b/c', 't.me/addstickers/pack', 't.me/shopnews/abc', 'https://example.com/x', 't.me/s/shopnews', 'shopnews'] as $bad) {
            $this->assertNull(TutorialButton::parse($bad), "accepted {$bad} — a button Telegram refuses would fail the config delivery");
        }
    }

    public function test_the_link_and_the_label_are_each_edited_alone(): void
    {
        $this->configure(on: false, label: 'قدیمی');

        $this->tap('tutbtnurl');
        $this->send('t.me/newguide');
        $tenant = $this->tenant->fresh();
        $this->assertSame('https://t.me/newguide', TutorialButton::url($tenant));
        $this->assertSame('قدیمی', TutorialButton::label($tenant), 'editing the link keeps the label');
        $this->assertFalse(Switches::enabled($tenant, TutorialButton::SWITCH), 'an edit does not flip the switch');

        $this->tap('tutbtnlbl');
        $this->send('  📘   راهنما  ');
        $this->assertSame('📘 راهنما', TutorialButton::label($this->tenant->fresh()));

        $this->tap('tutbtnlbl');
        $this->tap('tutbtnlblok');
        $this->assertSame(TutorialButton::DEFAULT_LABEL, TutorialButton::label($this->tenant->fresh()));
        $this->assertSame('https://t.me/newguide', TutorialButton::url($this->tenant->fresh()));
    }

    public function test_the_switch_flips_from_its_screen_and_returns_there(): void
    {
        $this->configure(on: false);

        $out = $this->tap('admin:toggle:'.TutorialButton::SWITCH);
        $this->assertTrue(Switches::enabled($this->tenant->fresh(), TutorialButton::SWITCH));
        $this->assertStringContainsString('دکمهٔ کانال آموزش', $out);
        $this->assertStringContainsString('tutbtnprev', $out, 'lands back on its own screen');

        $this->tap('admin:toggle:'.TutorialButton::SWITCH);
        $this->assertFalse(Switches::enabled($this->tenant->fresh(), TutorialButton::SWITCH));
    }

    public function test_remove_asks_first_then_clears_the_link_and_the_label(): void
    {
        $this->configure(on: true, label: '🎓 آموزش');

        $ask = $this->tap('tutbtndelask');
        $this->assertStringContainsString('tutbtndelok', $ask);
        $this->assertSame(self::GUIDE, TutorialButton::url($this->tenant->fresh()), 'asking deletes nothing');

        $this->tap('tutbtndelok');
        $tenant = $this->tenant->fresh();
        $this->assertNull(TutorialButton::url($tenant));
        $this->assertArrayNotHasKey(TutorialButton::KEY, $tenant->branding);
        $this->assertNull(TutorialButton::button($tenant));
    }

    public function test_preview_sends_the_admin_the_button_as_the_customer_sees_it(): void
    {
        $this->configure(on: true);

        $calls = $this->tapCalls('tutbtnprev');
        $sent = $this->first($calls, fn ($c) => $c['method'] === 'sendMessage');
        $this->assertNotNull($sent);
        $this->assertSame(self::ADMIN, (int) $sent['body']['chat_id']);
        $this->assertSame(self::GUIDE, $this->lastButton($sent)['url']);
    }

    public function test_cancel_returns_to_the_screen_and_a_scoped_admin_is_refused(): void
    {
        $router = app(CancelRouter::class);
        $this->assertSame('admin:tutbtn', $router->destination('tutbtnurl', true));
        $this->assertSame('admin:tutbtn', $router->destination('tutbtnlbl', true));

        $this->tap('tutbtnurl', self::SCOPED);
        $this->assertNull(BotUser::where('telegram_id', self::SCOPED)->first()->meta['awaiting'] ?? null);
        $this->tap('tutbtndelok', self::SCOPED);
        $this->tap('admin:toggle:'.TutorialButton::SWITCH, self::SCOPED);
        $this->assertFalse(Switches::enabled($this->tenant->fresh(), TutorialButton::SWITCH));
    }

    // ── plumbing ─────────────────────────────────────────────────────────────────────────────

    private function configure(bool $on, ?string $label = null): void
    {
        TutorialButton::save($this->tenant, ['url' => self::GUIDE, 'label' => $label]);
        $this->tenant->update(['switches' => array_merge($this->tenant->switches ?? [], [TutorialButton::SWITCH => $on])]);
        $this->tenant->refresh();
    }

    private function admin(): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::ADMIN)->first();
    }

    private function order(): Order
    {
        return Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $this->location->id],
        ]);
    }

    private function account(array $attrs = []): Account
    {
        $origin = Order::create([
            'tenant_id' => $attrs['tenant_id'] ?? $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $this->location->id],
        ]);

        return Account::create(array_merge([
            'order_id' => $origin->id,
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->buyer->id, 'panel_id' => $this->location->panel_id,
            'location_id' => $this->location->id, 'external_id' => 'bahar_1',
            'subscription_url' => 'https://p.test/sub/x', 'data_limit_gb' => 20,
            'expires_at' => now()->addDays(10), 'status' => 'active',
        ], $attrs));
    }

    /** Run the provisioning job — the queue worker's context — and return what reached the buyer. */
    private function provision(Order $order): array
    {
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        TelegramSender::flushBots();

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));
        $this->assertContains($order->fresh()->status, ['active', 'completed'], 'the order provisioned');

        return array_values(array_filter($this->calls($fake), fn ($c) => (int) ($c['body']['chat_id'] ?? 0) === self::BUYER));
    }

    private function deliver(callable $send): array
    {
        $bot = Nutgram::fake();
        $send($bot);

        return $this->calls($bot);
    }

    /** @return list<array{method:string, body:array<string,mixed>}> */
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

    private function first(array $calls, callable $match): ?array
    {
        foreach ($calls as $c) {
            if ($match($c)) {
                return $c;
            }
        }

        return null;
    }

    private function lastButton(?array $call): array
    {
        $this->assertNotNull($call);
        $rows = $call['body']['reply_markup']['inline_keyboard'] ?? [];
        $last = end($rows);

        return is_array($last) ? end($last) : [];
    }

    private function dump(array $calls): string
    {
        return json_encode(array_column($calls, 'body'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function dispatch(array $payload): Nutgram
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $payload, Update::class));

        return $bot;
    }

    private function tapCalls(string $data, int $who = self::ADMIN): array
    {
        return $this->calls($this->dispatch(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $who, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $who, 'type' => 'private'],
                'from' => ['id' => $who, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]));
    }

    private function tap(string $data, int $who = self::ADMIN): string
    {
        return $this->dump($this->tapCalls($data, $who));
    }

    private function send(string $text): string
    {
        return $this->dump($this->calls($this->dispatch(['message' => [
            'message_id' => random_int(2, 9999), 'date' => 1000, 'text' => $text,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
        ]])));
    }
}
