<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\Ui;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Plan categories — the shelves the storefront is organised into.
 *
 * These had NO coverage, and nothing said so: they shared a trait with stepped pricing, and that trait
 * measured 50.3% — which turned out to be the pricing half at 94.5% and this half at zero. Splitting
 * the trait into two screens is what made the gap visible, and it is the better argument for the split
 * than any tidiness.
 *
 * What is worth guarding hardest is the delete, because a category takes its PLANS with it. Everything
 * a seller sells sits on one of these shelves.
 */
class CategoryAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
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
            Update::class,
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function addCategory(Tenant $tenant, string $name, string $icon = '-', string $days = '30'): ?Category
    {
        $this->tap($tenant, 'catnew');
        // The wizard now opens by asking what the category is FOR, because that decides which
        // questions follow it. «سرویس اینترنت» is the branch these tests are about.
        $this->tap($tenant, 'catkind:vpn');
        $this->type($tenant, $name);
        $this->type($tenant, $icon);
        $this->type($tenant, $days);

        return Category::where('tenant_id', $tenant->id)->where('name', $name)->first();
    }

    private function admin(): BotUser
    {
        return BotUser::where('telegram_id', self::ADMIN)->firstOrFail();
    }

    // ── a shelf the customer can see ─────────────────────────────────────

    public function test_a_category_the_admin_creates_appears_on_the_customers_buy_screen(): void
    {
        // The end of the chain. A category is only worth anything if a customer reaches it, and
        // `is_visible` defaults to true precisely so a new shelf is usable without a second step.
        $tenant = $this->shop();
        $category = $this->addCategory($tenant, 'یک ماهه', '📅', '30');
        Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P1',
            'duration_days' => 30, 'data_limit_gb' => 50, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'DE', 'base_url' => 'http://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $location = Location::create(['tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1', 'external_ref' => '1', 'sale_enabled' => true]);
        $category->plans()->first()->locations()->attach($location->id);
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C']);

        $body = $this->tap($tenant, "buypc:{$panel->id}:{$category->id}", from: (int) $customer->telegram_id);

        $this->assertStringContainsString('P1', $body, 'the shelf leads to its plans');
    }

    public function test_hiding_a_category_takes_it_off_the_storefront_without_deleting_anything(): void
    {
        // The reason toggle exists rather than only delete: a seller retiring a shelf for a season must
        // not lose the plans on it.
        $tenant = $this->shop();
        $category = $this->addCategory($tenant, 'موقت');
        Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'P1',
            'duration_days' => 30, 'protocols' => ['vless'], 'price_retail' => 100000,
            'visibility' => 'public', 'is_active' => true,
        ]);

        $this->tap($tenant, "cattoggle:{$category->id}");

        $this->assertFalse((bool) $category->fresh()->is_visible);
        $this->assertSame(1, Plan::count(), 'the plans are untouched');

        $this->tap($tenant, "cattoggle:{$category->id}");
        $this->assertTrue((bool) $category->fresh()->is_visible, 'and it comes back');
    }

    // ── the wizard ───────────────────────────────────────────────────────

    public function test_the_wizard_stores_a_name_an_icon_and_a_default_duration(): void
    {
        $category = $this->addCategory($this->shop(), 'سه ماهه', '🎯', '90');

        $this->assertSame('سه ماهه', $category->name);
        $this->assertSame('🎯', $category->icon);
        $this->assertSame(90, (int) $category->default_duration_days);
        $this->assertTrue((bool) $category->is_visible);
    }

    public function test_the_icon_step_can_be_skipped_with_a_dash(): void
    {
        $this->assertNull($this->addCategory($this->shop(), 'بی‌آیکن', '-')->icon);
    }

    public function test_a_persian_name_with_a_zero_width_joiner_survives_intact(): void
    {
        // Ui::label stripped all of \p{C}, which includes U+200C ZWNJ — the character that separates
        // «می‌شود» from «می شود». So «دسته‌بندی» was saved as «دسته بندی» and the seller was left looking
        // at what reads as their own typo. Pre-existing, and it hit every name a seller types: plans,
        // categories, manual products, reseller brands.
        $tenant = $this->shop();

        $category = $this->addCategory($tenant, 'دسته‌بندی ماهانه');

        $this->assertNotNull($category, 'the name round-trips unchanged');
        $this->assertStringContainsString("\u{200C}", $category->name, 'the joiner is still in there');
    }

    public function test_a_label_still_loses_what_actually_breaks_a_keyboard(): void
    {
        // The joiners are preserved; newlines and bidi overrides are not. A newline inside a button
        // label breaks the layout of the whole markup, and a right-to-left override can make a label
        // render as text it does not contain.
        $this->assertSame('یک خطی', Ui::label("یک\nخطی"));
        $this->assertSame('a b', Ui::label("a\u{202E}b"));
        $this->assertSame('دو کلمه', Ui::label('دو    کلمه'), 'runs of space collapse');
        $this->assertSame(60, mb_strlen(Ui::label(str_repeat('ط', 200))), 'and it is still capped');
    }

    public function test_a_blank_name_is_refused_where_it_is_typed_not_two_steps_later(): void
    {
        // It used to be accepted, then rejected at the END with «خطا در ساخت» — after the admin had
        // answered three questions. The check belongs on the step that reads it.
        $tenant = $this->shop();

        $this->tap($tenant, 'catnew');
        $this->tap($tenant, 'catkind:vpn');
        $body = $this->type($tenant, '   ');

        $this->assertStringContainsString('خالی', $body);
        $this->assertSame('catname', $this->admin()->meta['awaiting'], 'the step stays open');
        $this->assertSame(0, Category::count());
    }

    public function test_a_duration_that_is_not_a_number_falls_back_to_thirty_days(): void
    {
        // Deliberately NOT refused, unlike a price. This is a convenience default that any plan can
        // override, so guessing a common month is kinder than sending the admin round again — and 0
        // here cannot give anything away.
        $this->assertSame(30, (int) $this->addCategory($this->shop(), 'گنگ', '-', 'سی روز')->default_duration_days);
    }

    public function test_a_duration_of_zero_becomes_one_day_rather_than_a_category_of_no_length(): void
    {
        $this->assertSame(1, (int) $this->addCategory($this->shop(), 'صفر', '-', '0')->default_duration_days);
    }

    public function test_a_duration_step_with_no_name_behind_it_creates_nothing(): void
    {
        $tenant = $this->shop();
        $this->admin()->update(['meta' => ['awaiting' => 'catdur', 'cat_wizard' => []]]);

        $body = $this->type($tenant, '30');

        $this->assertSame(0, Category::count());
        $this->assertStringContainsString('خطا', $body);
    }

    public function test_finishing_the_wizard_leaves_no_conversation_behind(): void
    {
        $tenant = $this->shop();
        $this->addCategory($tenant, 'تمام');

        $meta = $this->admin()->meta ?? [];
        $this->assertNull($meta['awaiting'] ?? null);
        $this->assertSame([], $meta['step_trail'] ?? []);
    }

    // ── deleting takes the plans with it ─────────────────────────────────

    public function test_deleting_asks_first_and_says_how_many_plans_will_go_with_it(): void
    {
        // The count is the whole reason this confirms. Deleting a shelf deletes the products on it, and
        // an admin who has not been told that is being asked to guess.
        $tenant = $this->shop();
        $category = $this->addCategory($tenant, 'حذفی');
        foreach ([1, 2, 3] as $i) {
            Plan::create([
                'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => "P{$i}",
                'duration_days' => 30, 'protocols' => ['vless'], 'price_retail' => 1000,
                'visibility' => 'public', 'is_active' => true,
            ]);
        }

        $ask = $this->tap($tenant, "catdelask:{$category->id}");

        $this->assertStringContainsString('3', $ask, 'the plan count is stated');
        $this->assertStringContainsString('حذفی', $ask, 'and which category');
        $this->assertNotNull(Category::find($category->id), 'the ask alone deletes nothing');

        $this->tap($tenant, "catdel:{$category->id}");

        $this->assertNull(Category::find($category->id));
        $this->assertSame(0, Plan::count(), 'the plans went with it');
    }

    public function test_a_category_from_another_shop_cannot_be_deleted_or_hidden(): void
    {
        // Every id here arrives in callback data, so the tenant clause is the only scoping.
        $mine = $this->shop();
        $theirs = $this->shop();
        $category = Category::create([
            'tenant_id' => $theirs->id, 'name' => 'X', 'is_visible' => true, 'default_duration_days' => 30,
        ]);

        $this->tap($mine, "catdel:{$category->id}");
        $this->tap($mine, "cattoggle:{$category->id}");

        $this->assertNotNull(Category::find($category->id));
        $this->assertTrue((bool) $category->fresh()->is_visible);
    }

    public function test_a_category_that_is_already_gone_says_so(): void
    {
        $tenant = $this->shop();
        $category = $this->addCategory($tenant, 'رفته');
        $id = $category->id;
        $category->delete();

        $this->assertStringContainsString('پیدا نشد', $this->tap($tenant, "acat:{$id}"));
        $this->assertStringContainsString('پیدا نشد', $this->tap($tenant, "cattoggle:{$id}"));
    }

    // ── the list ─────────────────────────────────────────────────────────

    public function test_the_list_shows_visibility_and_duration_and_always_offers_an_add_button(): void
    {
        $tenant = $this->shop();
        $visible = $this->addCategory($tenant, 'پیدا', '-', '30');
        $hidden = $this->addCategory($tenant, 'پنهان', '-', '90');
        $hidden->update(['is_visible' => false]);

        $body = $this->tap($tenant, 'admin:cats');

        $this->assertStringContainsString('catnew', $body, 'an add button lives wherever a list is drawn');
        $this->assertStringContainsString("acat:{$visible->id}", $body);
        $this->assertStringContainsString('90', $body, 'the default duration is on the row');
    }

    public function test_an_empty_shop_still_offers_the_add_button(): void
    {
        $this->assertStringContainsString('catnew', $this->tap($this->shop(), 'admin:cats'));
    }

    // ── who may configure it ─────────────────────────────────────────────

    public function test_a_reseller_is_sent_to_their_own_menu_rather_than_the_owners_shelves(): void
    {
        // Tightened during the migration. The list was owner-guarded while every action on it was only
        // admin-guarded — reachable by replaying a callback, never by tapping. Nothing usable is lost:
        // a reseller's own categories are never read, because the storefront resolves through source().
        $owner = $this->shop();
        $sub = Tenant::create([
            'slug' => 'sub-cat', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '9:T', 'bot_username' => 'subcatbot',
            'parent_tenant_id' => $owner->id,
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::ADMIN, 'first_name' => 'R']);

        $body = $this->tap($sub, 'catnew');

        $this->assertStringNotContainsString('این دسته برای چه چیزی است', $body, 'the wizard did not start');
        $this->assertStringContainsString('مدیریت نمایندگی', $body, 'they were shown their own menu');
        $this->assertNull($this->admin()->meta['awaiting'] ?? null, 'and nothing was armed');
    }

    public function test_a_stranger_changes_nothing(): void
    {
        $tenant = $this->shop();
        $category = $this->addCategory($tenant, 'ماندنی');

        $this->tap($tenant, "catdel:{$category->id}", from: 4242);
        $this->tap($tenant, 'catnew', from: 4242);

        $this->assertNotNull(Category::find($category->id));
    }
}
