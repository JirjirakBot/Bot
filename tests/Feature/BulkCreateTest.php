<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🏭 ساخت انبوه» — fifty configs for a seller who sells outside the bot.
 *
 * Two things were wrong with it, and they compounded. `BULK_MAX` was referenced twice and defined
 * nowhere, so picking a location raised «Undefined constant» and the count was never asked: nothing
 * could be created at all past step two. And the plan list was `$plan->name` and nothing else — which
 * on a shop with two panels is «تک کاربره», «تک کاربره», with no way to tell which server each is on.
 *
 * So what is pinned here is that the flow completes, and that the rows a seller chooses from carry
 * the facts the names leave out: the server, the size and the duration.
 */
class BulkCreateTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'bulk', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:BULK', 'bot_username' => 'bulkbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        return $tenant;
    }

    private function panel(Tenant $tenant, string $name, string $status = 'active'): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://'.$name.'.test', 'token' => 't', 'status' => $status, 'audience' => 'all',
        ]);
    }

    private function location(Panel $panel, string $name, bool $sale = true): Location
    {
        return Location::create([
            'tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id, 'name' => $name,
            'external_ref' => '1', 'sale_enabled' => $sale, 'sort_order' => 0,
        ]);
    }

    private function plan(Tenant $tenant, string $name, ?int $gb, int $days, Location ...$locations): Plan
    {
        $category = Category::firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'دسته'],
            ['is_visible' => true],
        );
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name, 'data_limit_gb' => $gb,
            'duration_days' => $days, 'price_retail' => 50000, 'is_active' => true,
            'is_manual' => false, 'visibility' => 'public', 'sort_order' => 0,
        ]);
        $plan->locations()->attach(collect($locations)->pluck('id')->all(), ['price_delta' => 0]);

        return $plan;
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);

        $preflight = new \ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= $r['request']->getUri()->getPath()."\n".urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    // ── the batch can be created at all ────────────────────────────────

    /**
     * The whole flow, which used to die on step three with «Undefined constant BULK_MAX».
     */
    public function test_a_batch_is_created_from_plan_location_and_count(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, 'DE');
        $location = $this->location($panel, 'Frankfurt');
        $plan = $this->plan($tenant, 'تک کاربره', 25, 30, $location);

        $this->tap($tenant, 'admin:bulk');
        $this->tap($tenant, "bulkplanp:{$plan->id}:0");
        $prompt = $this->tap($tenant, "bulkloc:{$plan->id}:{$location->id}");

        $this->assertStringContainsString('چند سرویس', $prompt, 'the count is finally asked');
        $this->assertSame("bulkcount:{$plan->id}:{$location->id}", BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting']);

        $done = $this->type($tenant, '3');

        $this->assertSame(3, Order::where('tenant_id', $tenant->id)->where('meta->bulk', true)->count());
        Queue::assertPushed(ProvisionAccountJob::class, 3);
        $this->assertStringContainsString('DE', $done, 'the summary names the server it landed on');
    }

    /** The ceiling is real, and it is applied rather than trusted from the message. */
    public function test_a_count_over_the_ceiling_is_clamped(): void
    {
        $tenant = $this->shop();
        $location = $this->location($this->panel($tenant, 'DE'), 'FRA');
        $plan = $this->plan($tenant, 'پلن', 10, 30, $location);

        $this->tap($tenant, "bulkloc:{$plan->id}:{$location->id}");
        $this->type($tenant, '9999');

        $this->assertSame(50, Order::where('tenant_id', $tenant->id)->count());
    }

    /** A word instead of a number re-asks, rather than quietly creating one service. */
    public function test_a_non_number_re_asks_instead_of_creating_one_service(): void
    {
        $tenant = $this->shop();
        $location = $this->location($this->panel($tenant, 'DE'), 'FRA');
        $plan = $this->plan($tenant, 'پلن', 10, 30, $location);

        $this->tap($tenant, "bulkloc:{$plan->id}:{$location->id}");
        $out = $this->type($tenant, 'سه تا');

        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->count());
        $this->assertStringContainsString('عدد نبود', $out);
        $this->assertSame("bulkcount:{$plan->id}:{$location->id}", BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting']);
    }

    // ── the rows can be told apart ─────────────────────────────────────

    /** Two panels means the server is the first question, because that is what the names hide. */
    public function test_a_shop_with_two_servers_is_asked_which_one_first(): void
    {
        $tenant = $this->shop();
        $de = $this->panel($tenant, 'آلمان');
        $nl = $this->panel($tenant, 'هلند');
        $this->plan($tenant, 'تک کاربره', 25, 30, $this->location($de, 'FRA'));
        $this->plan($tenant, 'تک کاربره', 25, 30, $this->location($nl, 'AMS'));

        $out = $this->tap($tenant, 'admin:bulk');

        $this->assertStringContainsString('آلمان', $out);
        $this->assertStringContainsString('هلند', $out);
        $this->assertStringContainsString('bulksrv:', $out, 'the server is a step, not a guess');
    }

    /** One panel is not a choice: that shop goes straight to its plans. */
    public function test_a_shop_with_one_server_skips_the_server_step(): void
    {
        $tenant = $this->shop();
        $this->plan($tenant, 'تک کاربره', 25, 30, $this->location($this->panel($tenant, 'DE'), 'FRA'));

        $out = $this->tap($tenant, 'admin:bulk');

        $this->assertStringContainsString('bulkplanp:', $out, 'straight to the plans');
        $this->assertStringNotContainsString('همهٔ سرورها', $out);
    }

    /** A row says the size and the duration, so two plans with one name are two different rows. */
    public function test_a_plan_row_carries_the_size_and_the_duration(): void
    {
        $tenant = $this->shop();
        $location = $this->location($this->panel($tenant, 'DE'), 'FRA');
        $this->plan($tenant, 'تک کاربره', 25, 30, $location);

        $out = $this->tap($tenant, 'admin:bulk');

        $this->assertStringContainsString('25GB', $out);
        $this->assertStringContainsString('۳۰ روز', $out);
    }

    /** On «همهٔ سرورها» the server is what the row is missing, so that is what it gains. */
    public function test_the_all_servers_list_names_the_server_on_each_row(): void
    {
        $tenant = $this->shop();
        $this->plan($tenant, 'تک کاربره', 25, 30, $this->location($this->panel($tenant, 'آلمان'), 'FRA'));
        $this->plan($tenant, 'تک کاربره', 25, 30, $this->location($this->panel($tenant, 'هلند'), 'AMS'));

        $out = $this->tap($tenant, 'bulksrv:0:0');

        $this->assertStringContainsString('🖥 آلمان', $out);
        $this->assertStringContainsString('🖥 هلند', $out);
    }

    // ── what cannot be created is not offered ──────────────────────────

    /**
     * A plan whose only location is closed for sale, or sits on a disabled panel, is not listed.
     *
     * It used to be listed and then refused with an alert on the next tap, which reads as the button
     * being broken rather than the plan not being ready.
     */
    public function test_a_plan_with_no_live_location_is_not_offered(): void
    {
        $tenant = $this->shop();
        $offSale = $this->location($this->panel($tenant, 'DE'), 'FRA', sale: false);
        $deadPanel = $this->location($this->panel($tenant, 'NL', status: 'disabled'), 'AMS');
        $this->plan($tenant, 'بسته', 10, 30, $offSale, $deadPanel);

        $out = $this->tap($tenant, 'admin:bulk');

        $this->assertStringContainsString('هیچ پلنی برای ساخت انبوه آماده نیست', $out);
        $this->assertStringNotContainsString('bulkplanp:', $out);
    }

    /** A location that does not serve the plan cannot be smuggled in through the callback data. */
    public function test_a_location_that_does_not_serve_the_plan_is_refused(): void
    {
        $tenant = $this->shop();
        $mine = $this->location($this->panel($tenant, 'DE'), 'FRA');
        $stranger = $this->location($this->panel($tenant, 'NL'), 'AMS');
        $plan = $this->plan($tenant, 'پلن', 10, 30, $mine);

        $this->tap($tenant, "bulkloc:{$plan->id}:{$stranger->id}");
        $this->type($tenant, '5');

        $this->assertSame(0, Order::where('tenant_id', $tenant->id)->count());
    }

    /** Not an admin, not a batch. */
    public function test_a_customer_cannot_reach_the_screen(): void
    {
        $tenant = $this->shop();
        $this->plan($tenant, 'پلن', 10, 30, $this->location($this->panel($tenant, 'DE'), 'FRA'));

        $out = $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => 'admin:bulk',
            'from' => ['id' => 5551, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => 5551, 'type' => 'private'],
                'from' => ['id' => 5551, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);

        $this->assertStringNotContainsString('bulkplanp:', $out);
        $this->assertStringNotContainsString('bulksrv:', $out);
    }
}
