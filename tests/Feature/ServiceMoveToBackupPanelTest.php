<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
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
use App\Support\LocationChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapter;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Moving a service onto the BACKUP panel — the setup a seller actually builds, and the one the
 * self-service move could not see.
 *
 * «چطوری کاری کنم یه کاربر سرویسش رو از یه پنل به پنل جدید ببره؟ … میدونم میخوام پنل حسین شروع کنم
 * فروختن. بعد ممکنه برای بعضی‌ها کار نکنه. میخوام کاربر بتونه خودش تغییر بده بره روی اون یکی پنل —
 * ولی فقط پنل حسین داخل فروشگاه نمایش داده بشه، پنل بکاپ نمایش داده نشه.»
 *
 * Told the two plans had to be «شبیه هم», the seller did exactly that — «از دو پنل جدا، دو تا پلن
 * هم‌نام و هم‌قیمت ساختم. رو یکی اشتراک گرفتم، اومدم تغییر بدم به پلن دوم، گزینش نمیاد.» — and got an
 * empty picker, for two separate reasons that both had to go:
 *
 *   · the candidates came from `plan->locations()`, so a twin plan on another panel was invisible
 *     however identically it was named;
 *   · and they were filtered by «نمایش در فروشگاه», which is off on a backup panel by definition.
 *
 * Every OTHER clause still has to hold, and the second half of this file is about that: the location
 * id arrives in callback data from a message that lives on the customer's phone forever.
 */
class ServiceMoveToBackupPanelTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 7788;

    protected function setUp(): void
    {
        parent::setUp();
        FakePanelAdapter::$locations = null;
        FakePanelAdapter::$createdSpecs = [];
        FakePanelAdapter::$failPanelIds = [];
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    // ── fixtures ────────────────────────────────────────────────────────

    private function shop(array $branding = []): Tenant
    {
        return Tenant::create([
            'slug' => 'shop'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [1]], $branding),
        ]);
    }

    private function panel(Tenant $tenant, string $name, array $attrs = []): Panel
    {
        return Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://'.strtolower($name).uniqid().'.test', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all',
        ], $attrs));
    }

    private function node(Panel $panel, string $name): Location
    {
        static $ref = 0;

        return Location::create([
            'tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id,
            'name' => $name, 'external_ref' => (string) (++$ref),
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced',
        ]);
    }

    private function plan(Tenant $tenant, string $name, Location $at, int $price = 100000): Plan
    {
        $category = Category::firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'c'],
            ['is_visible' => true],
        );
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => $name,
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => $price, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$at->id => ['price_delta' => 0]]);

        return $plan;
    }

    private function buy(Tenant $tenant, Plan $plan, Location $at): Account
    {
        $user = BotUser::firstOrCreate(
            ['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER],
            ['first_name' => 'C'],
        );
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => $plan->price_retail, 'currency' => 'IRT',
            'meta' => ['location_id' => $at->id],
        ]);

        return app(ProvisioningService::class)->provision($order);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                ],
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

    /** The seller's real shape: one panel in the shop, one hidden behind it, one plan name on both. */
    private function twoPanelShop(array $branding = []): array
    {
        $tenant = $this->shop($branding);
        $live = $this->panel($tenant, 'HOSSEIN');
        $backup = $this->panel($tenant, 'BACKUP', ['meta' => ['shop_hidden' => true]]);
        $liveNode = $this->node($live, 'DE-live');
        $backupNode = $this->node($backup, 'DE-backup');

        $sold = $this->plan($tenant, 'آلمان ۵۰ گیگ', $liveNode);
        $twin = $this->plan($tenant, 'آلمان ۵۰ گیگ', $backupNode);

        return [$tenant, $this->buy($tenant, $sold, $liveNode), $backupNode, $twin, $backup];
    }

    // ── the move the seller was trying to build ─────────────────────────

    public function test_the_picker_offers_a_same_named_plan_on_a_panel_the_shop_hides(): void
    {
        [$tenant, $account, $backupNode] = $this->twoPanelShop();

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringContainsString("svcmigrateto:{$account->id}:{$backupNode->id}", $body);
        $this->assertStringContainsString('BACKUP', $body, 'and it says WHICH server, since the move changes box');
    }

    public function test_the_node_the_service_is_already_on_is_not_offered_back(): void
    {
        [$tenant, $account] = $this->twoPanelShop();

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringNotContainsString(
            "svcmigrateto:{$account->id}:{$account->location_id}",
            $body,
            'a paid rebuild of the same node is not a location change',
        );
    }

    public function test_the_move_is_booked_against_the_twin_plan_on_the_target_panel(): void
    {
        // migrate() reads protocols and inbound targets off the order's plan. Booked against the OLD
        // panel's plan it would hand the new panel inbound ids that are not its own — so the order
        // carries the twin, while the volume and expiry still come from the account.
        [$tenant, $account, $backupNode, $twin] = $this->twoPanelShop(['location_change_price' => 25000]);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$backupNode->id}");

        $order = Order::where('type', 'migrate')->latest('id')->first();
        $this->assertNotNull($order);
        $this->assertSame($twin->id, (int) $order->plan_id);
        $this->assertSame($backupNode->id, (int) $order->meta['location_id']);
        $this->assertSame($account->id, (int) $order->meta['account_id']);
    }

    public function test_a_free_move_puts_the_service_on_the_hidden_panel_for_real(): void
    {
        // End to end, because the picker being right is worth nothing if the build then refuses: the
        // failover behind a sale asks the SAME predicate, and a move is the one caller that asks it
        // with the shop flag switched off.
        [$tenant, $account, $backupNode, , $backup] = $this->twoPanelShop();

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$backupNode->id}");

        $fresh = $account->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame($backup->id, (int) $fresh->panel_id);
        $this->assertSame($backupNode->id, (int) $fresh->location_id);
        $this->assertSame('active', $fresh->status);
    }

    public function test_a_service_on_the_backup_can_be_moved_back_to_the_main_server(): void
    {
        // The other direction, and the one that decides whether this is a feature or a trap: a
        // customer who moved themselves onto the spare because the main box was blocked has to be
        // able to come back when it is not. The main panel is IN the shop, so nothing about the
        // hidden-panel relaxation is needed here — what makes it work is that the twin set is
        // symmetric: the plan the account still carries and the plan the backup node came from name
        // each other either way round.
        [$tenant, $account, $backupNode, , $backup] = $this->twoPanelShop();
        $mainPanelId = (int) $account->panel_id;
        $mainNodeId = (int) $account->location_id;

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$backupNode->id}");
        $moved = $account->fresh();
        $this->assertNotNull($moved);
        $this->assertSame($backup->id, (int) $moved->panel_id, 'it went out to the backup');

        $body = $this->tap($tenant, "svcmigrate:{$moved->id}");
        $this->assertStringContainsString(
            "svcmigrateto:{$moved->id}:{$mainNodeId}",
            $body,
            'and the main server is offered for the trip home',
        );
        $this->assertStringNotContainsString(
            "svcmigrateto:{$moved->id}:{$backupNode->id}",
            $body,
            'while the node it is sitting on is not offered back to it',
        );

        $this->tap($tenant, "svcmigrateto:{$moved->id}:{$mainNodeId}");

        $home = $account->fresh();
        $this->assertNotNull($home);
        $this->assertSame($mainPanelId, (int) $home->panel_id, 'and the rollback lands');
        $this->assertSame($mainNodeId, (int) $home->location_id);
        $this->assertSame('active', $home->status);
    }

    public function test_the_round_trip_counts_against_the_shops_own_change_limit(): void
    {
        // Free self-service moves with no ceiling are a way to churn accounts on every panel the shop
        // owns, so the existing `max_location_changes` cap has to survive the widening — a move onto
        // a twin is still a move.
        [$tenant, $account, $backupNode] = $this->twoPanelShop(['max_location_changes' => 1]);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$backupNode->id}");
        $this->assertSame(1, (int) ($account->fresh()->meta['migrations'] ?? 0));

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringContainsString('سقف', $body, 'the second move is refused, not offered');
    }

    public function test_the_premium_box_is_offered_at_its_own_price_not_hidden_behind_a_name(): void
    {
        // What the name rule used to do, and why it no longer has to. It was standing in for a price
        // check: with the destination's worth unknown, matching names was the only thing keeping a
        // 50 GB customer off the premium box. Now the box is offered and the difference is on the
        // button — and the seller who wants the old answer sets the rule to HIDE (below).
        $tenant = $this->shop();
        $live = $this->panel($tenant, 'HOSSEIN');
        $other = $this->panel($tenant, 'PREMIUM');
        $liveNode = $this->node($live, 'DE-live');
        $premiumNode = $this->node($other, 'NL-premium');

        $sold = $this->plan($tenant, 'آلمان ۵۰ گیگ', $liveNode);
        $this->plan($tenant, 'هلند اختصاصی', $premiumNode, price: 900000);
        $account = $this->buy($tenant, $sold, $liveNode);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringContainsString("svcmigrateto:{$account->id}:{$premiumNode->id}", $body);
        $this->assertStringContainsString('800,000', $body, 'the 900 000 node minus the 100 000 they hold');
    }

    public function test_the_shop_can_still_have_the_old_answer_by_hiding_dearer_nodes(): void
    {
        $tenant = $this->shop(['location_change_mode' => LocationChange::HIDE]);
        $live = $this->panel($tenant, 'HOSSEIN');
        $other = $this->panel($tenant, 'PREMIUM');
        $liveNode = $this->node($live, 'DE-live');
        $premiumNode = $this->node($other, 'NL-premium');

        $sold = $this->plan($tenant, 'آلمان ۵۰ گیگ', $liveNode);
        $this->plan($tenant, 'هلند اختصاصی', $premiumNode, price: 900000);
        $account = $this->buy($tenant, $sold, $liveNode);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringNotContainsString("svcmigrateto:{$account->id}:{$premiumNode->id}", $body);
        $this->assertStringContainsString('موجود نیست', $body, 'and the customer is told so, not shown an empty list');
    }

    public function test_the_backup_panels_plan_does_not_have_to_be_named_the_same(): void
    {
        // The report that ended the name rule: «روی تغییر لوکیشن میزنم، پنل‌های دیگه رو نمایش نمیده
        // و فقط اینباندهای همون پنل رو نشون میده.» Two panels built at different times are «آلمان
        // ۵۰ گیگ» and «آلمان ۵۰ گیگ (بکاپ)», and the shop had no way to say they were one product.
        $tenant = $this->shop();
        $live = $this->panel($tenant, 'HOSSEIN');
        $backup = $this->panel($tenant, 'BACKUP', ['meta' => ['shop_hidden' => true]]);
        $liveNode = $this->node($live, 'DE-live');
        $backupNode = $this->node($backup, 'DE-backup');

        $sold = $this->plan($tenant, 'آلمان ۵۰ گیگ', $liveNode);
        $this->plan($tenant, 'آلمان ۵۰ گیگ (بکاپ)', $backupNode);
        $account = $this->buy($tenant, $sold, $liveNode);

        $body = $this->tap($tenant, "svcmigrate:{$account->id}");

        $this->assertStringContainsString("svcmigrateto:{$account->id}:{$backupNode->id}", $body);
        $this->assertStringNotContainsString('+', $body, 'and at the same price it is still a free sideways move');
    }

    // ── the id in the callback is untrusted ─────────────────────────────

    /**
     * A crafted target the picker never offered, and each reason it must be refused.
     *
     * @return array<string, array{0:array<string,mixed>, 1:string}>
     */
    public static function refusedTargets(): array
    {
        return [
            'a disabled panel' => [['status' => 'disabled'], 'نامعتبر'],
            'a reseller-only panel' => [['audience' => 'reseller'], 'نامعتبر'],
            'a panel whose volume quota is spent' => [['sale_quota_gb' => 5, 'sold_gb' => 5], 'نامعتبر'],
        ];
    }

    #[DataProvider('refusedTargets')]
    public function test_a_crafted_target_the_picker_never_offered_is_refused(array $panelAttrs, string $expected): void
    {
        $tenant = $this->shop();
        $live = $this->panel($tenant, 'HOSSEIN');
        $liveNode = $this->node($live, 'DE-live');
        $sold = $this->plan($tenant, 'آلمان ۵۰ گیگ', $liveNode);
        $account = $this->buy($tenant, $sold, $liveNode);

        // Priced the same as the one they hold, so the ONLY thing standing between the customer and
        // this node is the panel clause under test — a dearer fixture would also be refused by the
        // price rule and would pass with the clause deleted.
        $target = $this->panel($tenant, 'CRAFTED', $panelAttrs);
        $targetNode = $this->node($target, 'DE-crafted');
        $this->plan($tenant, 'آلمان ۵۰ گیگ', $targetNode);

        $body = $this->tap($tenant, "svcmigrateto:{$account->id}:{$targetNode->id}");

        $this->assertStringContainsString($expected, $body);
        $this->assertSame(0, Order::where('type', 'migrate')->count());
        $this->assertSame($live->id, (int) $account->fresh()->panel_id);
    }

    public function test_another_customers_service_cannot_be_moved(): void
    {
        [$tenant, $account, $backupNode] = $this->twoPanelShop();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242, 'first_name' => 'X']);

        $this->tap($tenant, "svcmigrateto:{$account->id}:{$backupNode->id}", from: 4242);

        $this->assertSame(0, Order::where('type', 'migrate')->count());
        $this->assertSame(
            (int) $account->panel_id,
            (int) $account->fresh()->panel_id,
            'the account id came from callback data, so the owner clause is the only check',
        );
    }
}
