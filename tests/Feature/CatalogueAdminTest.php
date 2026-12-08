<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Screens\BulkPriceScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\Provisioning\ProvisioningService;
use App\Support\PlanLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🗂 کاتالوگ و قیمت» — the buttons that edit what the shop sells, and the two that edit ALL of it.
 *
 * The per-plan editors were covered; the catalogue-wide ones were not, and they are the ones with no
 * undo. «💱 تغییر گروهی قیمت‌ها» accepted «۱۰۰» as a percentage and `max(0, …)` turned the entire
 * catalogue free in one tap — behind a confirmation that read «کاهش ۱۰۰٪ اعمال شود؟», which is
 * exactly what the operator had typed and therefore looked right.
 *
 * Alongside them, the three plan switches that write and had no test at all: «فعال/غیرفعال»,
 * «مصرف‌محور» (which CLEARS the volume cap) and «پروتکل‌ها».
 */
class CatalogueAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 8001;

    private const CUSTOMER = 8002;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private int $shops = 0;

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "cat{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:CAT{$n}", 'bot_username' => "catbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);

        return $tenant;
    }

    private function category(Tenant $tenant, string $name = 'ماهانه'): Category
    {
        return Category::create([
            'tenant_id' => $tenant->id, 'name' => $name, 'is_visible' => true,
            'default_duration_days' => 30, 'sort_order' => 1,
        ]);
    }

    private function plan(Tenant $tenant, int $price, array $attrs = [], ?Category $category = null): Plan
    {
        return Plan::create(array_merge([
            'tenant_id' => $tenant->id,
            'category_id' => ($category ?? $this->category($tenant))->id,
            'name' => 'پلن '.$price, 'data_limit_gb' => 30, 'duration_days' => 30,
            'price_retail' => $price, 'is_active' => true, 'is_manual' => false, 'visibility' => 'public',
        ], $attrs));
    }

    private function panel(Tenant $tenant, ?int $monthlyCost = null): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'DE',
            'base_url' => 'http://p'.random_int(1, 999999).'.test', 'username' => 'u', 'password' => 'p',
            'status' => 'active', 'audience' => 'all', 'monthly_cost' => $monthlyCost,
        ]);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN, int $messageId = 1): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => $messageId, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

                            /**
     * «۲٫۵» was read as 25% and «۱۰ هزار» as ten toman: every digit in the message, glued together.
     *
     * @return array<string, array{0:string, 1:string, 2:?int}>
     */
    public static function amounts(): array
    {
        return [
            'persian digits and percent sign' => ['incpct', '۱۰٪', 10],
            'latin percent' => ['incpct', '10%', 10],
            'grouped thousands' => ['incfix', '۱۰,۰۰۰', 10000],
            'toman suffix' => ['incfix', '10000 تومان', 10000],
            'a minus on a decrease agrees with it' => ['decpct', '-10', 10],
            'a plus on an increase agrees with it' => ['incpct', '+10', 10],
            'decimal is not ten times the number' => ['incpct', '2.5', null],
            'persian decimal' => ['decpct', '۲٫۵', null],
            'a minus on an increase contradicts it' => ['incpct', '-10', null],
            'a plus on a decrease contradicts it' => ['decfix', '+5000', null],
            'words are not digits' => ['incfix', '۱۰ هزار', null],
            'a range is not one number' => ['incpct', '10-20', null],
            'nothing numeric' => ['incpct', 'ده', null],
            'twenty digits' => ['incfix', '99999999999999999999', null],
        ];
    }

                                                                                    // ── 🔴 stopping the whole catalogue at once ─────────────────────────

    public function test_every_plan_can_be_switched_off_in_one_confirmed_step(): void
    {
        $tenant = $this->shop();
        $a = $this->plan($tenant, 100000);
        $b = $this->plan($tenant, 200000);

        $confirm = $this->tap($tenant, 'planbulk:off');
        $this->assertStringContainsString('۲ پلن', $confirm);
        $this->assertStringContainsString('سرویس‌های فروخته‌شده دست‌نخورده می‌مانند', $confirm);
        $this->assertTrue((bool) $a->fresh()->is_active, 'the preview changes nothing');

        $this->tap($tenant, 'planbulkok:off');
        $this->assertFalse((bool) $a->fresh()->is_active);
        $this->assertFalse((bool) $b->fresh()->is_active);
    }

    public function test_switching_them_all_back_on_only_touches_what_was_switched_off(): void
    {
        $tenant = $this->shop();
        $live = $this->plan($tenant, 100000);
        $retired = $this->plan($tenant, 50000, ['is_active' => false]);

        $this->tap($tenant, 'planbulk:off');
        $this->tap($tenant, 'planbulkok:off');

        $log = AuditLog::where('tenant_id', $tenant->id)->where('action', 'plans.bulk_toggle')->latest('id')->first();
        $this->assertSame([$live->id], $log->changes['plans'], 'the plan that was already retired is not «switched off» by this');
    }

    public function test_a_catalogue_already_in_that_state_says_so_instead_of_writing(): void
    {
        $tenant = $this->shop();
        $this->plan($tenant, 100000, ['is_active' => false]);

        $body = $this->tap($tenant, 'planbulk:off');

        $this->assertStringContainsString('از قبل غیرفعال‌اند', $body);
    }

    public function test_a_customer_cannot_stop_the_shop_selling(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 100000);

        $this->tap($tenant, 'planbulkok:off', from: self::CUSTOMER);

        $this->assertTrue((bool) $plan->fresh()->is_active);
    }

    // ── the per-plan switches that write ────────────────────────────────

    public function test_a_plan_switched_off_leaves_the_buy_menu_and_keeps_its_services(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $plan = $this->plan($tenant, 100000);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $plan->locations()->attach($location->id, ['price_delta' => 0]);

        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first();
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'external_id' => 'e1', 'sub_token' => 't1',
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 30,
            'expires_at' => now()->addMonth(),
        ]);

        $this->assertStringContainsString("buypp:{$panel->id}:{$plan->id}", $this->tap($tenant, "buypc:{$panel->id}:{$plan->category_id}", from: self::CUSTOMER));

        $this->tap($tenant, "plantoggle:{$plan->id}");

        $this->assertFalse((bool) $plan->fresh()->is_active);
        $this->assertSame('active', $account->fresh()->status, 'what was sold stays sold');
    }

    /**
     * Switching a plan to metered CLEARS its volume cap — the two cannot both be the limit.
     *
     * A write that destroys a field had no test, so nothing said whether it happened, and nothing
     * said whether switching back restored anything (it does not, and the card has to be honest
     * about that).
     */
    public function test_turning_a_plan_metered_clears_the_volume_cap(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 100000, ['data_limit_gb' => 50]);

        $this->tap($tenant, "planbilling:{$plan->id}");

        $fresh = $plan->fresh();
        $this->assertTrue($fresh->isMetered());
        $this->assertNull($fresh->data_limit_gb, 'a metered plan has no cap to enforce');
    }

    /**
     * …and switching BACK hands the cap back. It did not: «📊 مصرفی» and straight back left a «۲۵ گیگ»
     * plan saved as unlimited, and every customer who bought it afterwards got an uncapped service.
     */
    public function test_switching_back_to_fixed_restores_the_volume_it_had(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 100000, ['data_limit_gb' => 25]);

        $this->tap($tenant, "planbilling:{$plan->id}");
        $out = $this->tap($tenant, "planbilling:{$plan->id}");

        $fresh = $plan->fresh();
        $this->assertFalse($fresh->isMetered());
        $this->assertSame(25.0, (float) $fresh->data_limit_gb);
        $this->assertStringContainsString('حجم قبلی', $out);
    }

    public function test_switching_back_with_nothing_to_restore_warns_that_the_plan_is_unlimited(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 100000, ['data_limit_gb' => null, 'billing' => 'metered']);

        $out = $this->tap($tenant, "planbilling:{$plan->id}");

        $this->assertNull($plan->fresh()->data_limit_gb);
        $this->assertStringContainsString('نامحدود', $out);
        $this->assertStringContainsString('"show_alert":true', $out);
    }

    public function test_a_customer_cannot_flip_a_plans_billing_or_its_switch(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 100000, ['data_limit_gb' => 50]);

        $this->tap($tenant, "planbilling:{$plan->id}", from: self::CUSTOMER);
        $this->tap($tenant, "plantoggle:{$plan->id}", from: self::CUSTOMER);

        $fresh = $plan->fresh();
        $this->assertFalse($fresh->isMetered());
        $this->assertTrue((bool) $fresh->is_active);
    }

    // ── 👁 what the customer will see ───────────────────────────────────

    public function test_the_preview_shows_the_button_and_the_invoice_line_the_customer_gets(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $plan = $this->plan($tenant, 100000);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $plan->locations()->attach($location->id, ['price_delta' => 0]);

        $body = $this->tap($tenant, "planpreview:{$plan->id}");

        $this->assertStringContainsString('روی دکمهٔ خرید', $body);
        $this->assertStringContainsString('مشتری این پلن را در منوی خرید می‌بیند', $body);
    }

    /**
     * The preview has to be the buy screen's own label, not a second rendering of it.
     *
     * «⏳» marks a plan whose clock starts at the customer's first connection. It is drawn by the
     * same PlanLabel call the buy menu uses, and a preview that dropped the flag would be silently
     * wrong about exactly the plan whose presentation a seller most needs to check.
     */
    public function test_the_preview_is_the_same_label_the_buy_menu_draws(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $plan = $this->plan($tenant, 100000, ['start_on_first_use' => true]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $plan->locations()->attach($location->id, ['price_delta' => 0]);

        $preview = $this->tap($tenant, "planpreview:{$plan->id}");
        $buyMenu = $this->tap($tenant, "buypc:{$panel->id}:{$plan->category_id}", from: self::CUSTOMER);

        $expected = PlanLabel::button($plan->fresh(), hold: true);
        $this->assertStringContainsString($expected, $preview);
        $this->assertStringContainsString($expected, $buyMenu, 'and that is what the customer sees');
    }

    public function test_the_preview_names_the_reason_a_plan_is_invisible(): void
    {
        $tenant = $this->shop();

        // No location: the commonest «پلنم گم شده» — no error anywhere, just absent.
        $orphan = $this->plan($tenant, 100000);
        $this->assertStringContainsString('به هیچ لوکیشنی وصل نیست', $this->tap($tenant, "planpreview:{$orphan->id}"));

        $off = $this->plan($tenant, 100000, ['is_active' => false]);
        $this->assertStringContainsString('غیرفعال است', $this->tap($tenant, "planpreview:{$off->id}"));

        $hidden = $this->category($tenant, 'مخفی');
        $hidden->update(['is_visible' => false]);
        $panel = $this->panel($tenant);
        $inHidden = $this->plan($tenant, 100000, [], $hidden);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-2',
            'external_ref' => '2', 'sale_enabled' => true,
        ]);
        $inHidden->locations()->attach($location->id, ['price_delta' => 0]);
        $this->assertStringContainsString('مخفی است', $this->tap($tenant, "planpreview:{$inHidden->id}"));
    }

    /**
     * The same plan, browsed both ways, has to read the same.
     *
     * A shop can be entered by category or by server, and the two lists were rendered by different
     * code: one marked delayed starts and scarcity and routed a sold-out plan to the waiting list,
     * the other did none of it. Which of the two a customer saw depended on which button they
     * happened to tap first.
     */
    public function test_a_sold_out_plan_is_marked_in_the_category_browse_too(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $plan = $this->plan($tenant, 100000, ['stock' => 0, 'start_on_first_use' => true]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $plan->locations()->attach($location->id, ['price_delta' => 0]);

        $body = $this->tap($tenant, "buypc:{$panel->id}:{$plan->category_id}", from: self::CUSTOMER);

        $this->assertStringContainsString("buypp:{$panel->id}:{$plan->id}", $body, 'a sold-out plan shows a sold-out button, not a buy button');
        $this->assertStringContainsString('⛔️ =', $body, 'and the legend says what the mark means');
    }

    public function test_the_category_browse_marks_a_delayed_start_and_scarce_stock(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant);
        $plan = $this->plan($tenant, 100000, ['stock' => 2, 'start_on_first_use' => true]);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $plan->locations()->attach($location->id, ['price_delta' => 0]);

        $body = $this->tap($tenant, "buypc:{$panel->id}:{$plan->category_id}", from: self::CUSTOMER);

        $this->assertStringContainsString('⏳', $body);
        $this->assertStringContainsString('از اولین اتصال شما شروع می‌شود', $body, 'a lone ⏳ reads as «expiring soon»');
    }

    public function test_a_customer_cannot_open_the_preview(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 100000);

        $this->assertStringNotContainsString('روی دکمهٔ خرید', $this->tap($tenant, "planpreview:{$plan->id}", from: self::CUSTOMER));
    }

    public function test_the_plan_card_no_longer_claims_a_margin(): void
    {
        $tenant = $this->shop();
        $panel = $this->panel($tenant, monthlyCost: 300000);
        $plan = $this->plan($tenant, 100000);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $plan->locations()->attach($location->id, ['price_delta' => 0]);

        $this->assertStringNotContainsString('سود تخمینی', $this->tap($tenant, "aplan:{$plan->id}"));
    }

    // ── 📋 copying a whole category ─────────────────────────────────────

    public function test_copying_a_category_brings_its_plans_and_leaves_them_all_switched_off(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'یک ماهه');
        $panel = $this->panel($tenant);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        foreach ([80000, 150000] as $price) {
            $this->plan($tenant, $price, [], $category)->locations()->attach($location->id, ['price_delta' => 5000]);
        }

        $body = $this->tap($tenant, "catclone:{$category->id}");

        $copy = Category::where('tenant_id', $tenant->id)->where('name', 'یک ماهه (کپی)')->first();
        $this->assertNotNull($copy);
        $this->assertFalse((bool) $copy->is_visible, 'a duplicated catalogue must not go live while it is being edited');
        $this->assertSame(2, $copy->plans()->count());
        $this->assertSame(0, $copy->plans()->where('is_active', true)->count());
        $this->assertStringContainsString('۲ پلن', $body);
    }

    public function test_the_copied_plans_keep_their_locations_and_surcharges(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'یک ماهه');
        $panel = $this->panel($tenant);
        $location = Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1',
            'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $this->plan($tenant, 80000, [], $category)->locations()->attach($location->id, ['price_delta' => 5000]);

        $this->tap($tenant, "catclone:{$category->id}");

        $copied = Category::where('name', 'یک ماهه (کپی)')->first()->plans()->first();
        $this->assertSame(1, $copied->locations()->count());
        $this->assertSame(5000, (int) $copied->locations()->first()->pivot->price_delta);
    }

    public function test_copying_an_empty_category_still_works(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'خالی');

        $this->tap($tenant, "catclone:{$category->id}");

        $this->assertNotNull(Category::where('name', 'خالی (کپی)')->first());
    }

    public function test_a_customer_cannot_copy_a_category(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant, 'یک ماهه');

        $this->tap($tenant, "catclone:{$category->id}", from: self::CUSTOMER);

        $this->assertNull(Category::where('name', 'یک ماهه (کپی)')->first());
    }

    // ── 📦 the stock alert, with somewhere to tap ───────────────────────

    public function test_the_low_stock_alert_carries_the_way_to_restock(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 100000, ['stock' => 1]);
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first();

        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);

        $decrement = new \ReflectionMethod(ProvisioningService::class, 'decrementStock');
        $decrement->setAccessible(true);
        $decrement->invoke(app(ProvisioningService::class), $order, $plan, false, false);

        $sent = '';
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $sent .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        $this->assertSame(0, (int) $plan->fresh()->stock);
        $this->assertStringContainsString('اتمام موجودی', $sent);
        $this->assertStringContainsString('افزایش موجودی', $sent, 'and a way to do it without four screens of navigation');
    }

    public function test_a_percentage_increase_moves_every_plan(): void
    {
        $tenant = $this->shop();
        $cheap = $this->plan($tenant, 100000);
        $dear = $this->plan($tenant, 200000);

        $this->tap($tenant, 'bpopc:incpct:0');
        $this->type($tenant, '10');
        $this->tap($tenant, 'bpgoc:incpct:10:0');

        $this->assertSame(110000, (int) $cheap->fresh()->price_retail);
        $this->assertSame(220000, (int) $dear->fresh()->price_retail);
    }

    /**
     * «تغییر گروهی قیمت ها، قیمت دسته‌بندی های دیگه رو هم تغییر میده» — the seller meant one shelf.
     * Through the real screens: scope → operation → amount → confirm.
     */
    public function test_a_change_scoped_to_one_category_leaves_the_others_alone(): void
    {
        $tenant = $this->shop();
        $monthly = $this->category($tenant, 'یک ماهه');
        $quarter = $this->category($tenant, 'سه ماهه');
        $inScope = $this->plan($tenant, 100000, [], $monthly);
        $other = $this->plan($tenant, 300000, [], $quarter);

        $menu = $this->tap($tenant, 'bulkprice');
        $this->assertStringContainsString("bpscope:{$monthly->id}", $menu);
        $this->assertStringContainsString('bpscope:0', $menu, 'every plan is still one of the choices');

        $this->assertStringContainsString("bpopc:incpct:{$monthly->id}", $this->tap($tenant, "bpscope:{$monthly->id}"));
        $this->tap($tenant, "bpopc:incpct:{$monthly->id}");
        $preview = $this->type($tenant, '10');
        $this->assertStringContainsString('یک ماهه', $preview, 'the preview names the scope');
        $this->assertStringContainsString("bpgoc:incpct:10:{$monthly->id}", $preview);

        $this->tap($tenant, "bpgoc:incpct:10:{$monthly->id}");

        $this->assertSame(110000, (int) $inScope->fresh()->price_retail);
        $this->assertSame(300000, (int) $other->fresh()->price_retail, 'the other category is untouched');
    }

    /**
     * A wall of nines reached the arithmetic as PHP_INT_MAX, overflowed into a float and threw a
     * TypeError from the int closure — the preview crashed, and a forged confirm crashed the apply.
     */
    public function test_an_overflowing_amount_is_refused_rather_than_crashing_or_applied(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 100000);

        $this->tap($tenant, 'bpopc:incfix:0');
        $body = $this->type($tenant, '99999999999999999999');
        $this->assertStringContainsString('نامعتبر', $body);
        $this->assertStringNotContainsString('bpgoc:', $body);

        $body = $this->type($tenant, '500000000');   // a real number, past any real repricing
        $this->assertStringContainsString('حداکثر', $body);
        $this->assertStringNotContainsString('bpgoc:', $body);

        foreach (['bpgoc:incfix:99999999999999999999:0', 'bpgoc:incfix:500000000:0', 'bpgoc:incfix:99999999999999999999:0'] as $forged) {
            $this->tap($tenant, $forged);
        }
        $this->assertSame(100000, (int) $plan->fresh()->price_retail);
    }

    /** The arithmetic itself can be fed anything — an old audit row, an absurd price — and stays an int. */
    public function test_the_arithmetic_never_overflows_out_of_int(): void
    {
        $up = BulkPriceScreen::adjuster('incfix', PHP_INT_MAX);
        $this->assertSame(1_000_000_000_000, $up(5000));
        $this->assertSame(1_000_000_000_000, BulkPriceScreen::adjuster('incpct', 90)(PHP_INT_MAX));
        $this->assertSame(0, $up(0), 'a free plan stays free');
    }

    #[DataProvider('amounts')]
    public function test_the_typed_amount_is_one_plain_whole_number(string $op, string $typed, ?int $expected): void
    {
        $this->assertSame($expected, BulkPriceScreen::amount($op, $typed));
    }

    public function test_a_decimal_percentage_is_asked_again_not_read_as_ten_times_itself(): void
    {
        $tenant = $this->shop();
        $this->plan($tenant, 100000);

        $this->tap($tenant, 'bpopc:incpct:0');
        $body = $this->type($tenant, '۲٫۵');

        $this->assertStringNotContainsString('bpgoc:incpct:25', $body);
        $this->assertStringContainsString('نامعتبر', $body);
        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first();
        $this->assertSame('bulkprice:incpct:0', $admin->meta['awaiting'] ?? null, 'still armed for the retry');
        $this->assertStringContainsString('bpgoc:incpct:10:0', $this->type($tenant, '۱۰٪'));
    }

    /** A step armed before the scope existed carries no category, and it meant every plan then. */
    public function test_a_step_armed_before_the_scope_existed_still_means_every_plan(): void
    {
        $tenant = $this->shop();
        $this->plan($tenant, 100000);
        BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first()
            ->update(['meta' => ['awaiting' => 'bulkprice:incpct']]);

        $this->assertStringContainsString('bpgoc:incpct:10:0', $this->type($tenant, '10'));
    }

    /**
     * Forged confirms: an operation not in the set, a zero, a percentage past the ceiling on the scoped
     * path, a category that is negative, non-numeric, deleted or empty. Nothing changes for any.
     */
    public function test_forged_scoped_confirms_change_nothing(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant);
        $plan = $this->plan($tenant, 100000, [], $category);
        $gone = $this->category($tenant, 'حذف‌شده');
        $goneId = $gone->id;
        $gone->delete();

        foreach ([
            "bpgoc:hackit:10:{$category->id}", "bpgoc:incpct:0:{$category->id}", "bpgoc:decpct:95:{$category->id}",
            "bpgoc:incpct:95:{$category->id}", 'bpgoc:incpct:10:-1', 'bpgoc:incpct:10:abc', 'bpgoc:incpct:-10:0',
            "bpgoc:incpct:10:{$goneId}", 'bpgoc:incpct:10:99999999999999999999', 'bpgoc:INCPCT:10:0',
            'bpgo:incpct:10:5', 'bpgo:incpct:abc', 'bpgoc:incpct:10', 'bpopc:incpct:-1', 'bpscope:-1', 'bpscope:x',
        ] as $forged) {
            $this->tap($tenant, $forged);
            $this->assertSame(100000, (int) $plan->fresh()->price_retail, $forged);
        }
        $this->assertSame(0, AuditLog::where('tenant_id', $tenant->id)->where('action', 'plans.bulk_price')->count());

        // None of them may arm a step either.
        $admin = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first();
        $this->assertArrayNotHasKey('awaiting', $admin->meta ?? []);
    }

    /** The category is deleted from another device while the amount is being typed. */
    public function test_a_category_deleted_before_the_amount_is_typed_is_answered_not_widened(): void
    {
        $tenant = $this->shop();
        $doomed = $this->category($tenant, 'رفتنی');
        $other = $this->plan($tenant, 100000);   // in another category: must not inherit the change
        $this->tap($tenant, "bpopc:incpct:{$doomed->id}");
        $doomed->delete();

        $body = $this->type($tenant, '10');

        $this->assertStringContainsString('پیدا نشد', $body);
        $this->assertStringNotContainsString('bpgoc:', $body);
        $this->assertSame(100000, (int) $other->fresh()->price_retail);
    }

    /** The category's last plan moved away while the amount was typed — nothing to preview or confirm. */
    public function test_an_empty_scope_offers_no_confirm(): void
    {
        $tenant = $this->shop();
        $empty = $this->category($tenant, 'خالی');
        $this->plan($tenant, 100000);

        $this->tap($tenant, "bpopc:incpct:{$empty->id}");
        $body = $this->type($tenant, '10');

        $this->assertStringContainsString('پلنی نیست', $body);
        $this->assertStringNotContainsString('bpgoc:', $body);
        $this->assertStringNotContainsString("bpscope:{$empty->id}", $this->tap($tenant, 'bulkprice'), 'and an empty category is not offered');
    }

    /** An admin narrowed away from the catalogue gets neither the screen nor, mid-flow, the preview. */
    public function test_an_admin_without_the_catalog_scope_is_refused_even_mid_flow(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 100000);
        $this->tap($tenant, 'bpopc:incpct:0');
        $tenant->update(['branding' => array_merge($tenant->branding, ['admin_scopes' => [(string) self::ADMIN => ['support']]])]);
        $tenant->refresh();

        $this->assertStringNotContainsString('bpgoc:', $this->type($tenant, '10'));
        $this->assertStringNotContainsString('bpscope:', $this->tap($tenant, 'bulkprice'));
        $this->tap($tenant, 'bpgoc:incpct:10:0');
        $this->assertSame(100000, (int) $plan->fresh()->price_retail);
    }

    /** A reseller's own bot has no catalogue of its own to reprice — forged taps there change nothing. */
    public function test_a_reseller_sub_bot_cannot_reprice(): void
    {
        $parent = $this->shop();
        $parentPlan = $this->plan($parent, 100000);
        $sub = Tenant::create([
            'slug' => 'catsub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:CATSUB', 'bot_username' => 'catsubbot',
            'parent_tenant_id' => $parent->id, 'branding' => ['name' => 'Sub', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::ADMIN, 'first_name' => 'R']);
        $subRow = $this->plan($sub, 50000);   // a stray row under the sub-tenant (an import, a copy)

        $this->assertStringNotContainsString('bpscope:', $this->tap($sub, 'bulkprice'));
        $this->tap($sub, 'bpgoc:incpct:10:0');
        $this->tap($sub, 'bpgoc:incpct:10:0', messageId: 2);

        $this->assertSame(100000, (int) $parentPlan->fresh()->price_retail);
        $this->assertSame(50000, (int) $subRow->fresh()->price_retail);
    }

    public function test_a_customer_cannot_reach_any_scoped_step(): void
    {
        $tenant = $this->shop();
        $category = $this->category($tenant);
        $plan = $this->plan($tenant, 100000, [], $category);

        foreach (['bulkprice', "bpscope:{$category->id}", "bpopc:incpct:{$category->id}", "bpgoc:incpct:10:{$category->id}"] as $data) {
            $this->assertStringNotContainsString('bpgoc:', $this->tap($tenant, $data, from: self::CUSTOMER), $data);
        }
        $this->type($tenant, '10', from: self::CUSTOMER);

        $this->assertSame(100000, (int) $plan->fresh()->price_retail);
        $customer = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->first();
        $this->assertArrayNotHasKey('awaiting', $customer->meta ?? []);
    }

    /**
     * The tap that used to give the catalogue away.
     *
     * 100% down, `max(0, …)`, every plan free — behind a confirmation that said «کاهش ۱۰۰٪ اعمال
     * شود؟» and so agreed with the typo.
     */
    public function test_a_hundred_percent_cut_is_refused_before_it_can_zero_the_shop(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 100000);

        $this->tap($tenant, 'bpopc:decpct:0');
        $body = $this->type($tenant, '100');

        $this->assertSame(100000, (int) $plan->fresh()->price_retail);
        $this->assertStringContainsString('حداکثر ۹۰٪ در یک مرحله', $body);
        $this->assertStringNotContainsString('bpgoc:', $body, 'and no confirm is offered for it');
    }

    public function test_an_absurd_increase_is_refused_too(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 100000);

        $this->tap($tenant, 'bpopc:incpct:0');
        $this->type($tenant, '1000');

        $this->assertSame(100000, (int) $plan->fresh()->price_retail, 'a shop nobody can buy from is also a broken shop');
    }

    public function test_a_fixed_cut_cannot_drop_a_plan_through_the_floor(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 80000);

        $this->tap($tenant, 'bpopc:decfix:0');
        $this->type($tenant, '500000');
        $this->tap($tenant, 'bpgoc:decfix:500000:0');

        $this->assertSame(1000, (int) $plan->fresh()->price_retail, 'clamped to the floor, never to free');
    }

    /** «کاهش ۲۰٪ روی ۳۰ پلن» is arithmetic; «۸۰٬۰۰۰ → ۶۴٬۰۰۰» is the same question with the answer. */
    public function test_the_confirmation_shows_the_real_before_and_after(): void
    {
        $tenant = $this->shop();
        $this->plan($tenant, 80000);
        $this->plan($tenant, 200000);

        $this->tap($tenant, 'bpopc:decpct:0');
        $body = $this->type($tenant, '20');

        $this->assertStringContainsString('80,000 تومان → 64,000 تومان', $body);
        $this->assertStringContainsString('200,000 تومان → 160,000 تومان', $body);
        $this->assertStringContainsString('بازگشت خودکار ندارد', $body);
    }

    public function test_the_preview_and_the_apply_cannot_disagree(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, 123456);

        $this->tap($tenant, 'bpopc:incpct:0');
        $body = $this->type($tenant, '17');
        $this->tap($tenant, 'bpgoc:incpct:17:0');

        $applied = (int) $plan->fresh()->price_retail;
        $this->assertStringContainsString(number_format($applied).' تومان', $body, 'the operator checked this figure');
    }
}
