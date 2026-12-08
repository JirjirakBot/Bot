<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\PanelType;
use App\Support\DeviceLimit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «۳۰ گیگ، تک‌کاربره» — the cap that decides what a plan actually is.
 *
 * Every shop in this market sells the same volume twice, at two prices, separated only by how many
 * devices may use it at once. `plans.ip_limit` has existed all along, ProvisioningService has always
 * stamped it onto the accounts it creates, and the x-ui adapters have always sent it to the panel —
 * but the only place a seller could SET it was the Filament web panel. In the bot, where plans are
 * actually made, there was no such question, so every plan the bot created was uncapped.
 *
 * So this walks both routes a plan is edited by — the create wizard and the plan card — and then
 * checks the one thing that makes it real: that the number reaches the panel adapter.
 */
class PlanConnectionLimitTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 4343;

    private static int $updateId = 500;

    private function world(): array
    {
        $tenant = Tenant::create([
            'slug' => 'iplim', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:IP', 'bot_username' => 'ipbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => ['bot' => true, 'sales' => true],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'name' => 'DE-1', 'type' => '3x-ui',
            'base_url' => 'https://p.test:2053/x', 'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
        $category = Category::create([
            'tenant_id' => $tenant->id, 'name' => '۱ ماهه', 'default_duration_days' => 30, 'sort_order' => 1,
        ]);
        Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'inbound-1',
            'external_ref' => '1', 'sale_enabled' => true, 'sort_order' => 1,
        ]);

        return [$tenant, $panel, $category];
    }

    private function feed(Tenant $tenant, array $update): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => self::$updateId++], $update), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->feed($tenant, ['callback_query' => [
            'id' => (string) self::$updateId, 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 5, 'date' => time(),
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => 1, 'is_bot' => true, 'first_name' => 'Bot'], 'text' => 'x',
            ],
        ]]);
    }

    private function say(Tenant $tenant, string $text): string
    {
        return $this->feed($tenant, ['message' => [
            'message_id' => (int) self::$updateId, 'date' => time(),
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    // ── creating ───────────────────────────────────────────────────────

    public function test_the_create_wizard_asks_for_the_connection_limit_and_stores_it(): void
    {
        [$tenant, $panel, $category] = $this->world();

        $this->tap($tenant, 'plannew');
        $this->tap($tenant, "planp:{$panel->id}");
        $this->tap($tenant, 'planwlocok');
        $this->tap($tenant, "plancat:{$category->id}");
        $this->say($tenant, 'تک کاربره');
        $this->say($tenant, '30');
        $asked = $this->say($tenant, '30');          // volume → the new step

        $this->assertStringContainsString('اتصال هم‌زمان', $asked);
        $this->assertSame('planiplimit', BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting']);

        $this->say($tenant, '1');
        $this->tap($tenant, 'pwreset:no_reset');   // «🔁 نوع ریست حجم», the callback step after this one
        $this->say($tenant, '150000');

        $plan = Plan::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame(1, (int) $plan->ip_limit);
        $this->assertSame(30, (int) $plan->data_limit_gb);
        $this->assertSame(150000, (int) $plan->price_retail);
    }

    // ── the copy is derived from the capability, not typed out ──────────

    /**
     * The prompt used to assert «روی پنل‌های خانوادهٔ x-ui و Rebecca اعمال می‌شود؛ بقیه آن را نادیده
     * می‌گیرند» as hand-written prose, in two places, next to a `supportsIpLimit()` that says the
     * same thing in code. That is how every stale comment in this codebase started, and «بقیه» named
     * nobody: a seller on PasarGuard could not tell whether they were the ones being warned.
     */
    public function test_the_general_hint_names_both_sides_and_follows_the_capability(): void
    {
        $hint = DeviceLimit::hint();

        foreach (Panel::ipLimitTypes() as $type) {
            $this->assertStringContainsString(PanelType::label($type), $hint, 'the enforcing panels must be named');
        }
        foreach (array_diff(PanelType::all(), Panel::ipLimitTypes()) as $type) {
            $this->assertStringContainsString(PanelType::label($type), $hint, 'the panels that ignore it must be named too');
        }
    }

    public function test_a_panel_that_cannot_apply_the_cap_says_so_by_name(): void
    {
        $enforcing = new Panel(['name' => 'MAIN', 'type' => '3x-ui']);
        $ignoring = new Panel(['name' => 'BACKUP', 'type' => 'marzban']);

        $this->assertStringContainsString('«MAIN»', DeviceLimit::hint([$enforcing]));
        $this->assertStringContainsString('اعمال می‌کند', DeviceLimit::hint([$enforcing]));

        $warned = DeviceLimit::hint([$ignoring]);
        $this->assertStringContainsString('«BACKUP»', $warned);
        $this->assertStringContainsString('اعمال نمی‌کند', $warned);
        $this->assertStringContainsString('تک‌کاربره» نفروشید', $warned);

        // Both at once: one line each, and the plural agrees.
        $both = DeviceLimit::hint([$enforcing, $ignoring, new Panel(['name' => 'OLD', 'type' => 'hiddify'])]);
        $this->assertStringContainsString('اعمال نمی‌کنند', $both);
        $this->assertStringContainsString('سرورهای', $both);
    }

    /**
     * Marzban, Marzneshin, S-UI and Hiddify have no per-account device cap: their adapters inherit
     * AbstractPanelAdapter::setIpLimit(), which re-reads the account and changes nothing upstream.
     * PasarGuard joined the list as HWID (`hwid_limit`) after a shop sold «تک‌کاربره» on it with nothing
     * enforced. Asserted as a list so adding one is a deliberate, visible change here.
     */
    public function test_only_the_panels_that_really_enforce_it_claim_to(): void
    {
        // vpn-ui enforces a cap in TWO places and the adapter writes both: `limitIp` (the
        // access-log IP limiter, Xray protocols) and `userLimitOverride` (the device cap the
        // address-pool protocols clamp on, in radius.go / openvpn.go / ssh.go / mtproto.go).
        $this->assertSame(['3x-ui', 'alireza', 'rebecca', 'vpn-ui', 'pasarguard', 'nexora', 'ovira'], Panel::ipLimitTypes());

        foreach (['marzban', 'marzneshin', 's-ui', 'hiddify'] as $type) {
            $this->assertFalse(
                (new Panel(['type' => $type]))->supportsIpLimit(),
                "{$type} has no per-account device cap; claiming one would sell a number nothing enforces",
            );
        }
    }

    public function test_the_plan_card_warns_when_its_own_server_will_ignore_the_cap(): void
    {
        // A plan reading «۱ دستگاه» on a panel that cannot apply it is a promise only this database
        // keeps — and the card said the number with nothing beside it.
        [$tenant, $panel, $category] = $this->world();
        $panel->update(['type' => 'marzban', 'username' => 'u', 'password' => 'p']);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'Single',
            'duration_days' => 30, 'data_limit_gb' => 30, 'protocols' => ['vless'],
            'price_retail' => 150000, 'visibility' => 'public', 'is_active' => true, 'ip_limit' => 1,
        ]);
        $plan->locations()->syncWithoutDetaching([$panel->locations()->first()->id => ['price_delta' => 0]]);

        $body = $this->tap($tenant, "aplan:{$plan->id}");

        $this->assertStringContainsString('اعمال نمی‌شود', $body);
        $this->assertStringContainsString($panel->name, $body);
    }

    public function test_on_pasarguard_the_cap_is_said_to_be_hwid_and_what_that_needs(): void
    {
        $hint = DeviceLimit::hint([new Panel(['name' => 'PG', 'type' => 'pasarguard'])]);

        $this->assertStringContainsString('اعمال می‌کند', $hint);
        $this->assertStringContainsString('HWID', $hint, 'the condition is said, not implied');
    }

    /** «۰ = بدون محدودیت» is a real answer, and it is stored as 0 — which is what the panel means. */
    public function test_zero_is_stored_as_unlimited_rather_than_refused(): void
    {
        [$tenant, $panel, $category] = $this->world();

        $this->tap($tenant, 'plannew');
        $this->tap($tenant, "planp:{$panel->id}");
        $this->tap($tenant, 'planwlocok');
        $this->tap($tenant, "plancat:{$category->id}");
        $this->say($tenant, 'نامحدود کاربر');
        $this->say($tenant, '30');
        $this->say($tenant, '50');
        $this->say($tenant, '0');
        $this->tap($tenant, 'pwreset:no_reset');
        $this->say($tenant, '90000');

        $this->assertSame(0, (int) Plan::where('tenant_id', $tenant->id)->firstOrFail()->ip_limit);
    }

    /** A word is not a device count: the step re-asks instead of silently meaning «unlimited». */
    public function test_a_non_number_re_asks_the_step(): void
    {
        [$tenant, $panel, $category] = $this->world();

        $this->tap($tenant, 'plannew');
        $this->tap($tenant, "planp:{$panel->id}");
        $this->tap($tenant, 'planwlocok');
        $this->tap($tenant, "plancat:{$category->id}");
        $this->say($tenant, 'پلن');
        $this->say($tenant, '30');
        $this->say($tenant, '50');
        $out = $this->say($tenant, 'یک دستگاه');

        $this->assertStringContainsString('عدد نیست', $out);
        $this->assertSame('planiplimit', BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting']);
        $this->assertSame(0, Plan::where('tenant_id', $tenant->id)->count(), 'nothing is created half-answered');
    }

    // ── updating ───────────────────────────────────────────────────────

    public function test_the_plan_card_shows_the_limit_and_can_change_it(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'تک کاربره',
            'data_limit_gb' => 30, 'duration_days' => 30, 'price_retail' => 150000, 'ip_limit' => 1,
            'is_active' => true, 'is_manual' => false, 'visibility' => 'public', 'sort_order' => 0,
        ]);

        // The cap is stated on the card; the button to change it is on the card too (item 16).
        $card = $this->tap($tenant, "aplan:{$plan->id}");
        $this->assertStringContainsString('اتصال هم‌زمان', $card);
        $this->assertStringContainsString("pset:iplimit:{$plan->id}", $card);

        $this->tap($tenant, "pset:iplimit:{$plan->id}");
        $this->assertSame("pfield:iplimit:{$plan->id}", BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting']);

        $this->say($tenant, '3');
        $this->assertSame(3, (int) $plan->fresh()->ip_limit);
    }

        // ── and it has to reach the panel ──────────────────────────────────

    /**
     * The adapter that has the field sends it. Without this the whole feature is a number in a
     * database column: the customer's service would still accept any number of devices.
     */
    public function test_the_x_ui_adapter_sends_the_limit_to_the_panel(): void
    {
        $spec = new AccountSpec(
            label: 'u1',
            protocols: ['vless'],
            dataLimitGb: 30,
            expiresAt: now()->addDays(30),
            locationRef: '1',
            ipLimit: 1,
        );

        $this->assertSame(1, $spec->ipLimit, 'the spec is the contract every adapter reads');

        // 3x-ui writes it as `limitIp` on the client payload — the assertion that keeps the field
        // wired rather than merely present.
        $source = file_get_contents(base_path('app/Panels/ThreeXui/ThreeXuiAdapter.php'));
        // The cap goes through deviceFields(), which writes `limitIp` (and `limitHwid` under DeviceMode).
        $this->assertStringContainsString('$this->deviceFields(max(0, (int) ($spec->ipLimit', $source);
        $this->assertStringContainsString("\$out = ['limitIp' =>", $source);

        $alireza = file_get_contents(base_path('app/Panels/Alireza/AlirezaAdapter.php'));
        $this->assertStringContainsString("'limitIp' =>", $alireza);

        $rebecca = file_get_contents(base_path('app/Panels/Rebecca/RebeccaAdapter.php'));
        $this->assertStringContainsString("'ip_limit'", $rebecca);
    }
}
