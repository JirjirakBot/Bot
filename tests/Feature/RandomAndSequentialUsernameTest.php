<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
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
use App\Services\OrderService;
use App\Services\Provisioning\ProvisioningService;
use App\Support\ServiceUsername;
use App\Support\UsernameStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🎲 تصادفی» and «🔢 ترتیبی» — the two username styles whose tail is NOT derived from the order.
 *
 * Both are therefore generated once and kept on the order, and this is mostly a test of that: a
 * retry of the same provisioning must land on the same name, or the first attempt's panel account is
 * orphaned — paid for, and belonging to nobody.
 */
class RandomAndSequentialUsernameTest extends TestCase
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
    private function world(array $branding = []): array
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "rs{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:R{$n}", 'bot_username' => "rsbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [900], 'username_prefix' => 'vpn'], $branding),
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P1',
            'base_url' => "http://r{$n}.test", 'username' => 'u', 'password' => 'p',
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
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Milad']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 900, 'first_name' => 'Admin']);

        return compact('tenant', 'panel', 'location', 'plan', 'user');
    }

    private function order(array $w): Order
    {
        return app(OrderService::class)->createNew($w['user']->fresh(), $w['plan'], $w['location']);
    }

    private function provision(Order $order): ?string
    {
        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        return Account::where('order_id', $order->id)->value('external_id');
    }

    // ── 🎲 ─────────────────────────────────────────────────────────────

    public function test_a_random_name_is_prefix_then_a_tail_of_the_chosen_length(): void
    {
        $w = $this->world(['username_style' => UsernameStyle::RANDOM, 'username_random' => ['length' => 6]]);
        $order = $this->order($w);

        $name = $this->provision($order);

        $this->assertMatchesRegularExpression('/^vpn_[a-z0-9]{6}$/', (string) $name);
        $this->assertSame(substr((string) $name, 4), $order->fresh()->meta['username_random'], 'the tail is kept on the order');
    }

    public function test_a_random_name_without_the_prefix(): void
    {
        $w = $this->world(['username_style' => UsernameStyle::RANDOM, 'username_random' => ['prefix' => false, 'length' => 10]]);

        $this->assertMatchesRegularExpression('/^[a-z0-9]{10}$/', (string) $this->provision($this->order($w)));
    }

    public function test_a_retry_reuses_the_random_name_instead_of_rolling_a_new_one(): void
    {
        $w = $this->world(['username_style' => UsernameStyle::RANDOM]);
        $order = $this->order($w);
        $tenant = $w['tenant']->fresh();

        $first = ServiceUsername::forOrder($tenant, $order, $w['user'], $w['panel']->id, $order->id);
        // The failed attempt's own row holds the name; the retry must find itself, not step around.
        Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $w['user']->id, 'panel_id' => $w['panel']->id,
            'order_id' => $order->id, 'external_id' => $first, 'status' => 'active', 'data_limit_gb' => 1, 'expires_at' => now()->addDay(),
        ]);
        $second = ServiceUsername::forOrder($tenant, Order::find($order->id), $w['user'], $w['panel']->id, $order->id);

        $this->assertSame($first, $second);
    }

    public function test_a_random_name_somebody_else_holds_is_rolled_again_and_remembered(): void
    {
        $w = $this->world(['username_style' => UsernameStyle::RANDOM]);
        $order = $this->order($w);
        $order->update(['meta' => array_merge($order->meta ?? [], ['username_random' => 'taken01'])]);
        $other = $this->order($w);
        Account::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['user']->id, 'panel_id' => $w['panel']->id,
            'order_id' => $other->id, 'external_id' => 'vpn_taken01', 'status' => 'active', 'data_limit_gb' => 1, 'expires_at' => now()->addDay(),
        ]);

        $name = ServiceUsername::forOrder($w['tenant']->fresh(), $order->fresh(), $w['user'], $w['panel']->id, $order->id);

        $this->assertNotSame('vpn_taken01', $name);
        $this->assertSame('vpn_'.$order->fresh()->meta['username_random'], $name, 'the new tail replaces the taken one on the order');
    }

    // ── 🔢 ─────────────────────────────────────────────────────────────

    public function test_sequential_names_count_up_with_the_chosen_padding(): void
    {
        $w = $this->world(['username_style' => UsernameStyle::SEQUENTIAL, 'username_seq' => ['padding' => 3]]);

        $this->assertSame('vpn_001', $this->provision($this->order($w)));
        $this->assertSame('vpn_002', $this->provision($this->order($w)));
        $this->assertSame(2, (int) $w['tenant']->fresh()->username_seq);
    }

    public function test_a_retry_keeps_its_number_and_does_not_spend_another(): void
    {
        $w = $this->world(['username_style' => UsernameStyle::SEQUENTIAL]);
        $order = $this->order($w);
        $tenant = $w['tenant']->fresh();

        $first = ServiceUsername::forOrder($tenant, $order, $w['user'], $w['panel']->id, $order->id);
        $second = ServiceUsername::forOrder($tenant->fresh(), Order::find($order->id), $w['user'], $w['panel']->id, $order->id);

        $this->assertSame('vpn_0001', $first);
        $this->assertSame($first, $second);
        $this->assertSame(1, (int) $tenant->fresh()->username_seq, 'the retry did not take a second number');
    }

    public function test_a_number_already_on_the_panel_is_skipped(): void
    {
        $w = $this->world(['username_style' => UsernameStyle::SEQUENTIAL]);
        $imported = $this->order($w);
        Account::create([
            'tenant_id' => $w['tenant']->id, 'bot_user_id' => $w['user']->id, 'panel_id' => $w['panel']->id,
            'order_id' => $imported->id, 'external_id' => 'vpn_0001', 'status' => 'active', 'data_limit_gb' => 1, 'expires_at' => now()->addDay(),
        ]);

        $this->assertSame('vpn_0002', $this->provision($this->order($w)));
    }

    public function test_each_shop_counts_on_its_own_and_a_reseller_bot_counts_on_its_parents(): void
    {
        $a = $this->world(['username_style' => UsernameStyle::SEQUENTIAL]);
        $b = $this->world(['username_style' => UsernameStyle::SEQUENTIAL]);
        $this->provision($this->order($a));
        $this->provision($this->order($a));

        $this->assertSame('vpn_0001', $this->provision($this->order($b)), 'another shop starts at one');

        $child = Tenant::create([
            'slug' => 'child', 'name' => 'Child', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $a['tenant']->id, 'branding' => ['name' => 'Child'],
        ]);
        $this->assertSame($a['tenant']->id, UsernameStyle::settingsSource($child)->id);
        $this->assertSame(3, ServiceUsername::nextSequence(UsernameStyle::settingsSource($child)));
    }

    public function test_the_counter_hands_a_number_out_once(): void
    {
        $w = $this->world();
        $numbers = [];
        for ($i = 0; $i < 5; $i++) {
            $numbers[] = ServiceUsername::nextSequence($w['tenant']);
        }

        $this->assertSame([1, 2, 3, 4, 5], $numbers);
        $this->assertSame(5, (int) $w['tenant']->fresh()->username_seq);
    }

    // ── The picker ──────────────────────────────────────────────────────

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->send($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => 900, 'type' => 'private']],
        ]]);
    }

    private function type(Tenant $tenant, string $text): string
    {
        return $this->send($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => 900, 'type' => 'private'], 'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }

    private function send(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
        }

        return $out;
    }

    public function test_the_picker_previews_both_styles_from_the_shops_own_settings(): void
    {
        $w = $this->world(['username_seq' => ['padding' => 5], 'username_random' => ['length' => 4]]);

        $out = $this->tap($w['tenant'], 'admin:usernamestyle');

        $this->assertStringContainsString('vpn_00001', $out);
        $this->assertStringContainsString('vpn_k3x9', $out);
        $this->assertStringContainsString('unstyle:random', $out);
        $this->assertStringContainsString('unstyle:sequential', $out);
    }

    public function test_the_knobs_are_set_step_by_step_and_out_of_range_is_refused(): void
    {
        $w = $this->world();
        $tenant = $w['tenant'];

        $this->tap($tenant, 'unstyle:'.UsernameStyle::RANDOM);
        $this->assertStringContainsString('unrndlen', $this->tap($tenant->fresh(), 'admin:usernamestyle'));

        $this->tap($tenant->fresh(), 'unrndlen');
        $this->assertStringContainsString('❌', $this->type($tenant->fresh(), '۲۰'));
        $this->type($tenant->fresh(), '۱۰');
        $this->assertSame(10, UsernameStyle::randomLength($tenant->fresh()));

        $this->tap($tenant->fresh(), 'unrndpfx');
        $this->assertFalse(UsernameStyle::randomPrefixed($tenant->fresh()));

        $this->tap($tenant->fresh(), 'unstyle:'.UsernameStyle::SEQUENTIAL);
        $this->tap($tenant->fresh(), 'unseqpad');
        $this->type($tenant->fresh(), '6');
        $this->assertSame(6, UsernameStyle::padding($tenant->fresh()));
        $this->assertSame('vpn_000001', UsernameStyle::example($tenant->fresh(), UsernameStyle::SEQUENTIAL));
    }

    public function test_neither_style_asks_the_buyer_for_a_name(): void
    {
        foreach ([UsernameStyle::RANDOM, UsernameStyle::SEQUENTIAL] as $style) {
            $w = $this->world(['username_style' => $style]);
            $this->assertFalse(UsernameStyle::asksName($w['tenant']));
        }
    }
}
