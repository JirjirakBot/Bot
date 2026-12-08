<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\GbPricing;
use App\Support\PlanOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🪄 چند پلن با قیمت هر گیگ» (PlanBatchScreen).
 *
 * Driven through the real handlers, as an admin taps and types them — the batch rides the ordinary
 * plan wizard, so a step that forgot it is in batch mode shows up here as a wizard that stops.
 */
class PlanGbPricingTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7171;

    private static int $updateId = 9000;

        private function plan(Tenant $tenant, Category $category, ?float $gb, int $days, int $price, array $extra = []): Plan
    {
        return Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => ($gb ?? 'نامحدود').' گیگ',
            'duration_days' => $days, 'data_limit_gb' => $gb, 'price_retail' => $price,
            'is_active' => true, 'protocols' => ['vless'],
            'sort_order' => PlanOrder::nextFor($tenant->id, $category->id),
        ], $extra));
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

    private function tap(Tenant $tenant, string $data, int $messageId = 5): string
    {
        return $this->feed($tenant, ['callback_query' => [
            'id' => (string) self::$updateId, 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => $messageId, 'date' => time(),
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

    private function admin(): BotUser
    {
        return BotUser::where('telegram_id', self::ADMIN)->firstOrFail();
    }

    /** «✅ ساخت» as the latest preview draws it — the rate and rounding ride on the button. */
    private function confirm(Tenant $tenant, int $messageId): string
    {
        $w = $this->admin()->meta['plan_wizard'] ?? [];

        return $this->tap($tenant, 'pbgo:'.(int) ($w['rate'] ?? 0).':'.(int) ($w['rounding'] ?? 1000), $messageId);
    }

    /** Through the batch wizard up to the volume picker, 30 days. */
    private function toPicker(Tenant $tenant, Panel $panel, Category $category): string
    {
        $this->tap($tenant, 'planbatch');
        $this->tap($tenant, "planp:{$panel->id}");
        $this->tap($tenant, 'planwlocok');
        $this->tap($tenant, "plancat:{$category->id}");
        $this->tap($tenant, 'planunit:d');

        return $this->say($tenant, '30');
    }

    // ── the arithmetic ─────────────────────────────────────────────────

    public function test_price_is_volume_times_rate_rounded_to_the_chosen_step(): void
    {
        $this->assertSame(37000, GbPricing::price(15, 2490));            // 37,350 → nearest thousand
        $this->assertSame(35000, GbPricing::price(15, 2490, 5000));
        $this->assertSame(37350, GbPricing::price(15, 2490, 1));
        $this->assertSame(1000, GbPricing::price(0.1, 100));             // never below one step
        $this->assertSame(0, GbPricing::price(10, 0));
        $this->assertSame(1000, GbPricing::price(1, 1000, 7));           // an unknown step is the default
        $this->assertSame(5000, GbPricing::nextRounding(1000));
        $this->assertSame(1000, GbPricing::nextRounding(1));
    }

    public function test_a_rate_is_one_plain_whole_number_in_range(): void
    {
        $this->assertSame(2500, GbPricing::parseRate('۲۵۰۰'));
        $this->assertSame(2500, GbPricing::parseRate('2,500 تومان'));
        $this->assertNull(GbPricing::parseRate('2.5'));
        $this->assertNull(GbPricing::parseRate('0'));
        $this->assertNull(GbPricing::parseRate('-100'));
        $this->assertNull(GbPricing::parseRate('abc'));
        $this->assertNull(GbPricing::parseRate('999999999999'));
    }

    // ── batch create ───────────────────────────────────────────────────

    public function test_a_batch_creates_one_plan_per_ticked_volume_priced_by_the_gigabyte(): void
    {
        [$tenant, $panel, $category] = $this->world();

        $picker = $this->toPicker($tenant, $panel, $category);
        $this->assertStringContainsString('pbv:400', $picker, 'suggestions reach 400 GB');
        $this->assertSame('pbvol', $this->admin()->meta['awaiting']);
        $this->assertEquals([10.0, 20.0, 30.0, 50.0, 100.0], $this->admin()->meta['plan_wizard']['vols']);

        $this->tap($tenant, 'pbv:100');                 // untick
        $this->tap($tenant, 'pbv:25');                  // tick
        $this->say($tenant, '35 گیگ');                   // a volume of their own
        $this->assertEquals([10.0, 20.0, 25.0, 30.0, 35.0, 50.0], $this->admin()->meta['plan_wizard']['vols']);

        $asked = $this->tap($tenant, 'pbvok');
        $this->assertStringContainsString('اتصال هم‌زمان', $asked);
        $this->say($tenant, '2');
        $this->tap($tenant, 'pwreset:no_reset');
        $preview = $this->say($tenant, '2490');

        $this->assertStringContainsString('25 گیگ — 62,000 تومان', str_replace(['۲', '۵'], ['2', '5'], $preview));
        $this->assertSame(0, Plan::count(), 'nothing is written before the confirm');

        $this->tap($tenant, 'pbround');                 // → 5,000
        $done = $this->confirm($tenant, 77);
        $this->assertStringContainsString('۶ پلن ساخته شد', $done);

        $plans = Plan::where('tenant_id', $tenant->id)->orderBy('sort_order')->get();
        $this->assertSame([10.0, 20.0, 25.0, 30.0, 35.0, 50.0], $plans->map(fn ($p) => (float) $p->data_limit_gb)->all());
        $this->assertSame([25000, 50000, 60000, 75000, 85000, 125000], $plans->map(fn ($p) => (int) $p->price_retail)->all());
        $this->assertSame('۲۵ گیگ', $plans[2]->name);
        foreach ($plans as $p) {
            $this->assertSame(30, (int) $p->duration_days);
            $this->assertSame(2, (int) $p->ip_limit);
            $this->assertSame(1, $p->locations()->count());
        }
        $this->assertArrayNotHasKey('plan_wizard', array_filter($this->admin()->meta ?? []));
        $this->assertSame(1, AuditLog::where('action', 'plans.batch_created')->count());
    }

    public function test_a_double_tap_on_the_confirm_builds_the_batch_once(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->toPicker($tenant, $panel, $category);
        $this->tap($tenant, 'pbvok');
        $this->say($tenant, '0');
        $this->tap($tenant, 'pwreset:no_reset');
        $this->say($tenant, '2000');

        // The bag is kept between the two taps, as on a phone that sent both before the edit landed.
        $bag = $this->admin()->meta;
        $this->confirm($tenant, 88);
        $this->admin()->update(['meta' => $bag]);
        $second = $this->confirm($tenant, 88);

        $this->assertStringContainsString('قبلاً', $second);
        $this->assertSame(5, Plan::count());
    }

    public function test_volumes_already_on_the_shelf_at_that_duration_are_not_suggested_or_accepted(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->plan($tenant, $category, 30, 30, 70000);
        $this->plan($tenant, $category, 20, 60, 90000);   // another duration: no clash

        $picker = $this->toPicker($tenant, $panel, $category);
        $this->assertStringContainsString('📌 ۳۰', $picker);
        $this->assertStringContainsString('pbv:20', $picker);
        $this->assertEquals([10.0, 20.0, 50.0, 100.0], $this->admin()->meta['plan_wizard']['vols']);
        $this->assertStringContainsString('دوباره ساخته نمی‌شوند', $picker);

        $tapped = $this->tap($tenant, 'pbv:30');
        $this->assertStringContainsString('همین مدت در این دسته هست', $tapped);
        $typed = $this->say($tenant, '30');
        $this->assertStringContainsString('همین مدت در این دسته هست', $typed);
        $this->assertSame('pbvol', $this->admin()->meta['awaiting']);
        $this->assertEquals([10.0, 20.0, 50.0, 100.0], $this->admin()->meta['plan_wizard']['vols']);

        // Added by someone else after the picker was drawn: skipped at the write, not duplicated.
        $this->tap($tenant, 'pbvok');
        $this->say($tenant, '0');
        $this->tap($tenant, 'pwreset:no_reset');
        $this->say($tenant, '2000');
        $this->plan($tenant, $category, 50, 30, 99000);
        $done = $this->confirm($tenant, 91);

        $this->assertStringContainsString('ساخته نشد', $done);
        $this->assertSame(1, Plan::where('category_id', $category->id)->where('duration_days', 30)->where('data_limit_gb', 50)->count());
        $this->assertSame(1, Plan::where('category_id', $category->id)->where('duration_days', 30)->where('data_limit_gb', 30)->count());
    }

    /** A plan named «۲۵ گیگ | بدون محدودیت کاربر» was saved as unlimited, and the batch added a second 25. */
    public function test_a_volume_the_plan_name_states_counts_as_on_the_shelf(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $named = $this->plan($tenant, $category, null, 30, 175000, ['name' => '۲۵ گیگ | بدون محدودیت کاربر']);

        $picker = $this->toPicker($tenant, $panel, $category);
        $this->assertStringContainsString('📌 ۲۵', $picker);
        $this->assertStringContainsString('همین مدت در این دسته هست', $this->say($tenant, '25'));

        $this->tap($tenant, 'pbv:25');
        $this->tap($tenant, 'pbvok');
        $this->say($tenant, '0');
        $this->tap($tenant, 'pwreset:no_reset');
        $this->say($tenant, '2000');
        $this->confirm($tenant, 96);

        $this->assertSame(0, Plan::where('id', '!=', $named->id)->where('data_limit_gb', 25)->count());
        // …and it is sorted by the volume its name gives it, not sent to the end as «unlimited».
        $order = Plan::where('category_id', $category->id)->orderBy('sort_order')->pluck('id')->all();
        $this->assertSame(2, array_search($named->id, $order, true), 'after 10 and 20, before 50');
    }

    /** «تعداد پلن‌های پیشنهادی برای ۱ ماهه و ۲ ماهه فرق داشت» — the grid is the same for every shelf. */
    public function test_the_suggestion_grid_is_the_same_whatever_is_already_on_the_shelf(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->plan($tenant, $category, 20, 30, 50000);
        $this->plan($tenant, $category, 40, 30, 90000);

        $picker = $this->toPicker($tenant, $panel, $category);
        foreach (GbPricing::SUGGESTED as $gb) {
            $this->assertStringContainsString('"callback_data":"pbv:'.$gb.'"', $picker);
        }
        $this->assertStringContainsString('📌 ۲۰', $picker);
        $this->assertStringContainsString('📌 ۴۰', $picker);
        $this->assertStringContainsString('دوباره ساخته نمی‌شود', $this->tap($tenant, 'pbv:20'));
    }

    /** «چرا پلن‌های سمت مدیریت با سمت مشتری فرق داره؟» — the admin list follows the shop's order, not price. */
    public function test_the_admin_plan_list_is_in_the_customers_order(): void
    {
        [$tenant, , $category] = $this->world();
        $cheapLast = $this->plan($tenant, $category, 100, 30, 10000);
        $dearFirst = $this->plan($tenant, $category, 10, 30, 90000);
        $cheapLast->update(['sort_order' => 2]);
        $dearFirst->update(['sort_order' => 1]);

        $list = $this->tap($tenant, 'admin:plans');
        $this->assertLessThan(strpos($list, "aplan:{$cheapLast->id}\""), strpos($list, "aplan:{$dearFirst->id}\""));
    }

    public function test_after_a_batch_the_shelf_reads_in_volume_order_and_other_durations_keep_their_place(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $ten = $this->plan($tenant, $category, 10, 30, 20000);        // slot 1
        $sixty = $this->plan($tenant, $category, 5, 60, 30000);       // slot 2, another duration
        $fifty = $this->plan($tenant, $category, 50, 30, 100000);     // slot 3
        $unl = $this->plan($tenant, $category, null, 30, 300000);     // slot 4, unlimited

        $this->toPicker($tenant, $panel, $category);
        $this->admin()->update(['meta' => array_merge($this->admin()->meta, ['plan_wizard' => array_merge($this->admin()->meta['plan_wizard'], ['vols' => [20.0, 400.0]])])]);
        $this->tap($tenant, 'pbvok');
        $this->say($tenant, '0');
        $this->tap($tenant, 'pwreset:no_reset');
        $this->say($tenant, '2000');
        $this->confirm($tenant, 92);

        $order = Plan::where('category_id', $category->id)->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (Plan $p) => $p->duration_days.'d:'.($p->data_limit_gb === null ? 'unl' : (float) $p->data_limit_gb))->all();
        $this->assertSame(['30d:10', '60d:5', '30d:20', '30d:50', '30d:400', '30d:unl'], $order);
        $this->assertSame((int) $sixty->sort_order, (int) $sixty->fresh()->sort_order);
    }

    public function test_a_bad_rate_is_asked_again_and_a_new_rate_reprices_the_preview(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->toPicker($tenant, $panel, $category);
        $this->tap($tenant, 'pbvok');
        $this->say($tenant, '0');
        $this->tap($tenant, 'pwreset:no_reset');

        $bad = $this->say($tenant, '2.5');
        $this->assertStringContainsString('فقط با رقم', $bad);
        $this->assertSame('pbrate', $this->admin()->meta['awaiting']);

        $this->say($tenant, '1000');
        $again = $this->say($tenant, '3000');
        $this->assertStringContainsString('30,000', $again);
        $this->assertSame(3000, $this->admin()->meta['plan_wizard']['rate']);
    }

    public function test_back_walks_from_the_device_limit_to_the_picker_and_from_the_picker_to_the_days(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->toPicker($tenant, $panel, $category);
        $this->tap($tenant, 'pbvok');

        $picker = $this->tap($tenant, 'wizback');
        $this->assertStringContainsString('pbvok', $picker);
        $this->assertSame('pbvol', $this->admin()->meta['awaiting']);

        $days = $this->tap($tenant, 'wizback');
        $this->assertStringContainsString('مدت را به روز بفرستید', $days);
        $this->assertSame('plandur', $this->admin()->meta['awaiting']);

        $unit = $this->tap($tenant, 'wizback');
        $this->assertStringContainsString('planunit:d', $unit);

        $cat = $this->tap($tenant, 'wizback');
        $this->assertStringContainsString("plancat:{$category->id}", $cat);
    }

    public function test_a_batch_in_hours_and_the_plan_list_button(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->assertStringContainsString('planbatch', $this->tap($tenant, 'admin:plans'));

        $this->tap($tenant, 'planbatch');
        $this->tap($tenant, "planp:{$panel->id}");
        $this->tap($tenant, 'planwlocok');
        $this->tap($tenant, "plancat:{$category->id}");
        $this->tap($tenant, 'planunit:h');
        $this->say($tenant, '12');
        $this->tap($tenant, 'pbvok');
        $this->say($tenant, '0');
        $this->tap($tenant, 'pwreset:no_reset');
        $this->say($tenant, '1000');
        $this->confirm($tenant, 93);

        $this->assertSame(5, Plan::count());
        $this->assertTrue(Plan::all()->every(fn (Plan $p) => $p->durationHours() === 12));
    }

    public function test_an_older_preview_cannot_build_at_a_rate_it_never_showed(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $this->toPicker($tenant, $panel, $category);
        $this->tap($tenant, 'pbvok');
        $this->say($tenant, '0');
        $this->tap($tenant, 'pwreset:no_reset');
        $first = $this->say($tenant, '2000');
        $this->assertStringContainsString('pbgo:2000:1000', $first);
        $this->say($tenant, '5000');

        $out = $this->tap($tenant, 'pbgo:2000:1000', 94);
        $this->assertStringContainsString('پیش‌نمایش قدیمی است', $out);
        $this->assertSame(0, Plan::count());

        $this->confirm($tenant, 95);
        $this->assertSame(50000, (int) Plan::where('data_limit_gb', 10)->value('price_retail'));
    }

    public function test_a_stale_batch_button_says_so_instead_of_building(): void
    {
        [$tenant] = $this->world();
        $out = $this->tap($tenant, 'pbgo:1000:1000');
        $this->assertStringContainsString('منقضی', $out);
        $this->assertSame(0, Plan::count());
    }

                            /** «📝 توضیح پلن‌ها» on a server: set, shown above its plan list, cleared with «-». */
    public function test_a_servers_plan_note_is_set_shown_to_the_customer_and_cleared(): void
    {
        [$tenant, $panel, $category] = $this->world();
        $plan = $this->plan($tenant, $category, 25, 30, 150000);
        $plan->locations()->sync([Location::where('panel_id', $panel->id)->value('id') => ['price_delta' => 0]]);

        $this->assertStringContainsString("peset:note:{$panel->id}", $this->tap($tenant, "panelsale:{$panel->id}"));
        $this->tap($tenant, "peset:note:{$panel->id}");
        $this->assertSame("pefield:note:{$panel->id}", $this->admin()->meta['awaiting']);
        $this->say($tenant, "همهٔ پلن‌ها   بدون محدودیت کاربر\n");
        $this->assertSame('همهٔ پلن‌ها بدون محدودیت کاربر', $panel->fresh()->shelfNote());

        $shelf = $this->tap($tenant, "buypc:{$panel->id}:{$category->id}");
        $this->assertStringContainsString('📝 همهٔ پلن‌ها بدون محدودیت کاربر', $shelf);
        $this->assertStringContainsString('📝 توضیح پلن‌ها: همهٔ پلن‌ها', $this->tap($tenant, "apanel:{$panel->id}"));

        $this->tap($tenant, "peset:note:{$panel->id}");
        $this->say($tenant, '-');
        $this->assertNull($panel->fresh()->shelfNote());
        $this->assertStringNotContainsString('📝', $this->tap($tenant, "buypc:{$panel->id}:{$category->id}"));

        $this->tap($tenant, "peset:note:{$panel->id}");
        $this->say($tenant, str_repeat('ب', 500));
        $this->assertSame(Panel::SHELF_NOTE_MAX, mb_strlen($panel->fresh()->shelfNote()));
    }

    private function world(): array
    {
        $tenant = Tenant::create([
            'slug' => 'gbp', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:GB', 'bot_username' => 'gbbot',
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

    public function test_each_duration_gets_its_own_rate_and_a_duration_without_one_is_untouched(): void
    {
        [$tenant, , $category] = $this->world();
        $m10 = $this->plan($tenant, $category, 10, 30, 20000, ['price_reseller' => 15000]);
        $m50 = $this->plan($tenant, $category, 50, 30, 90000);
        $q10 = $this->plan($tenant, $category, 10, 60, 35000);
        $unl = $this->plan($tenant, $category, null, 30, 300000);
        $metered = $this->plan($tenant, $category, 10, 30, 50000, ['billing' => 'metered']);

        $overview = $this->tap($tenant, "gbp:{$category->id}");
        $this->assertStringContainsString('gbpr:'.$category->id.':720', $overview);
        $this->assertStringContainsString('gbpr:'.$category->id.':1440', $overview);
        $this->assertStringContainsString('دست نمی‌خورد', $overview);      // the unlimited + metered note

        $this->tap($tenant, "gbpr:{$category->id}:720");
        $this->assertSame("gbprate:{$category->id}:720", $this->admin()->meta['awaiting']);
        $bad = $this->say($tenant, 'دو هزار');
        $this->assertStringContainsString('فقط با رقم', $bad);
        $this->say($tenant, '2500');

        $preview = $this->tap($tenant, "gbpp:{$category->id}");
        $this->assertStringContainsString('20,000 → 25,000', $preview);
        $this->assertStringContainsString('90,000 → 125,000', $preview);
        preg_match('/gbpok:([a-z0-9]+)/', $preview, $m);
        $this->assertNotEmpty($m);

        $this->tap($tenant, 'gbpok:'.$m[1]);

        $this->assertSame(25000, (int) $m10->fresh()->price_retail);
        $this->assertSame(18750, (int) $m10->fresh()->price_reseller);       // kept in proportion
        $this->assertSame(125000, (int) $m50->fresh()->price_retail);
        $this->assertSame(35000, (int) $q10->fresh()->price_retail);         // no rate for 60 days
        $this->assertSame(300000, (int) $unl->fresh()->price_retail);
        $this->assertSame(50000, (int) $metered->fresh()->price_retail);

        $row = AuditLog::where('action', 'plans.gb_price')->firstOrFail();
        $this->assertSame(20000, (int) $row->changes['before'][$m10->id]);
        $this->assertSame(25000, (int) $row->changes['after'][$m10->id]);

        $history = $this->tap($tenant, "planprice:{$m10->id}");
        $this->assertStringContainsString('20,000 تومان ← 25,000 تومان (گروهی، هر گیگ)', $history);

        $again = $this->tap($tenant, 'gbpok:'.$m[1]);
        $this->assertStringContainsString('منقضی', $again);
        $this->assertSame(1, AuditLog::where('action', 'plans.gb_price')->count());
    }

    public function test_a_free_plan_stays_free(): void
    {
        [$tenant, , $category] = $this->world();
        $free = $this->plan($tenant, $category, 1, 30, 0);
        $paid = $this->plan($tenant, $category, 10, 30, 20000);

        $this->tap($tenant, "gbp:{$category->id}");
        $this->tap($tenant, "gbpr:{$category->id}:720");
        $this->say($tenant, '3000');
        $preview = $this->tap($tenant, "gbpp:{$category->id}");
        preg_match('/gbpok:([a-z0-9]+)/', $preview, $m);
        $this->tap($tenant, 'gbpok:'.$m[1]);

        $this->assertSame(0, (int) $free->fresh()->price_retail);
        $this->assertSame(30000, (int) $paid->fresh()->price_retail);
    }

    public function test_a_scope_with_nothing_priceable_says_so(): void
    {
        [$tenant, , $category] = $this->world();
        $this->plan($tenant, $category, null, 30, 100000);

        $out = $this->tap($tenant, "gbp:{$category->id}");
        $this->assertStringContainsString('پلنی نیست', $out);
        $this->assertStringNotContainsString('gbpr:', $out);
    }

    public function test_the_confirm_applies_what_was_previewed_not_rates_changed_afterwards(): void
    {
        [$tenant, , $category] = $this->world();
        $p = $this->plan($tenant, $category, 10, 30, 20000);

        $this->tap($tenant, "gbp:{$category->id}");
        $this->tap($tenant, "gbpr:{$category->id}:720");
        $this->say($tenant, '2500');
        $preview = $this->tap($tenant, "gbpp:{$category->id}");
        preg_match('/gbpok:([a-z0-9]+)/', $preview, $m);

        $this->tap($tenant, "gbpr:{$category->id}:720");
        $this->say($tenant, '9000');
        $this->tap($tenant, 'gbpok:'.$m[1]);

        $this->assertSame(25000, (int) $p->fresh()->price_retail);
    }

    public function test_a_category_scope_leaves_other_categories_alone_and_a_dash_clears_a_rate(): void
    {
        [$tenant, , $category] = $this->world();
        $other = Category::create(['tenant_id' => $tenant->id, 'name' => 'دیگر', 'default_duration_days' => 30, 'sort_order' => 2]);
        $mine = $this->plan($tenant, $category, 10, 30, 20000);
        $theirs = $this->plan($tenant, $other, 10, 30, 20000);

        $this->tap($tenant, "gbp:{$category->id}");
        $this->tap($tenant, "gbpr:{$category->id}:720");
        $this->say($tenant, '3000');
        $this->tap($tenant, "gbpr:{$category->id}:720");
        $cleared = $this->say($tenant, '-');
        $this->assertStringNotContainsString("gbpp:{$category->id}", $cleared);

        $this->tap($tenant, "gbpr:{$category->id}:720");
        $this->say($tenant, '3000');
        $preview = $this->tap($tenant, "gbpp:{$category->id}");
        preg_match('/gbpok:([a-z0-9]+)/', $preview, $m);
        $this->tap($tenant, 'gbpok:'.$m[1]);

        $this->assertSame(30000, (int) $mine->fresh()->price_retail);
        $this->assertSame(20000, (int) $theirs->fresh()->price_retail);
    }

    public function test_the_back_button_on_a_rate_prompt_keeps_the_other_rates_and_disarms(): void
    {
        [$tenant, , $category] = $this->world();
        $this->plan($tenant, $category, 10, 30, 20000);
        $this->plan($tenant, $category, 10, 60, 35000);

        $this->tap($tenant, 'gbp:0');
        $this->tap($tenant, 'gbpr:0:720');
        $this->say($tenant, '2500');
        $this->tap($tenant, 'gbpr:0:1440');
        $back = $this->tap($tenant, 'gbpv:0');

        $this->assertStringContainsString('gbpp:0', $back);
        $this->assertNull($this->admin()->meta['awaiting'] ?? null);
        $this->assertSame([720 => 2500], $this->admin()->meta['gbprice_wizard']['rates']);
    }

    public function test_the_bulk_price_screen_offers_the_per_gigabyte_route(): void
    {
        [$tenant, , $category] = $this->world();
        $this->plan($tenant, $category, 10, 30, 20000);

        $this->assertStringContainsString("gbp:{$category->id}", $this->tap($tenant, "bpscope:{$category->id}"));
    }
}
