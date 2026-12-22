<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * One way to buy a service: «🛒 خرید سرویس» → server → category → plan (redesign item 8). The
 * category-first route (`cat:` / `cattab:` / `plan:` / `loc:`) is gone; a stale button from it is
 * answered and sent to the real path, and only a READY product keeps a shelf callback of its own.
 */
class SingleBuyPathTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 8801;

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'one'.random_int(1, 99999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:ONE'.random_int(1, 99999), 'bot_username' => 'onebot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [1]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    /** A server with one sellable plan; returns [panel, category, plan]. */
    private function catalogue(Tenant $tenant): array
    {
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'آلمان', 'base_url' => 'http://p.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => '۳۰ گیگ', 'data_limit_gb' => 30,
            'duration_days' => 30, 'price_retail' => 90000, 'is_active' => true, 'is_manual' => false, 'visibility' => 'public',
        ]);
        $location = Location::create(['tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE-1', 'external_ref' => '1', 'sale_enabled' => true]);
        $plan->locations()->attach($location->id);

        return [$panel, $category, $plan];
    }

    private function product(Tenant $tenant): Plan
    {
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'گیفت‌کارت', 'is_visible' => true]);

        return Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'اسپاتیفای', 'duration_days' => 0,
            'protocols' => ['manual'], 'is_manual' => true, 'is_active' => true, 'visibility' => 'public', 'price_retail' => 50000,
        ]);
    }

    private function tap(Tenant $tenant, string $data): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => self::CUSTOMER, 'type' => 'private'], 'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C']],
        ]]));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    public function test_the_buy_menu_is_server_first_and_the_path_ends_in_one_invoice_step(): void
    {
        $tenant = $this->shop();
        [$panel, $category, $plan] = $this->catalogue($tenant);

        // A second server, and a second category on the first, so no step is skipped for being the only choice.
        $this->catalogue($tenant);
        $other = Category::create(['tenant_id' => $tenant->id, 'name' => 'سالانه', 'is_visible' => true]);
        $yearly = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $other->id, 'name' => '۳۶۵ روز', 'data_limit_gb' => 300,
            'duration_days' => 365, 'price_retail' => 900000, 'is_active' => true, 'is_manual' => false, 'visibility' => 'public',
        ]);
        $yearly->locations()->attach($panel->locations()->first()->id);

        $root = $this->tap($tenant, 'menu:buy');
        $this->assertStringContainsString("buyp:{$panel->id}", $root, 'server');
        $cats = $this->tap($tenant, "buyp:{$panel->id}");
        $this->assertStringContainsString("buypc:{$panel->id}:{$category->id}", $cats, 'category');
        $plans = $this->tap($tenant, "buypc:{$panel->id}:{$category->id}");
        $this->assertStringContainsString("buypp:{$panel->id}:{$plan->id}", $plans, 'plan');
        $this->assertDoesNotMatchRegularExpression('/"callback_data":"(cat|cattab|plan|loc):/', $root.$cats.$plans);

        // The last step: the order exists (and the shop asks for the subscription's name before the invoice).
        $this->tap($tenant, "buypp:{$panel->id}:{$plan->id}");
        $this->assertSame(1, Order::where('plan_id', $plan->id)->count());
    }

    public function test_a_stale_category_first_button_is_answered_and_sent_to_the_buy_menu(): void
    {
        $tenant = $this->shop();
        [, $category, $plan] = $this->catalogue($tenant);

        foreach (["cat:{$category->id}", "cattab:{$category->id}:30", "plan:{$plan->id}", "loc:{$plan->id}:1"] as $old) {
            $out = $this->tap($tenant, $old);
            $this->assertStringContainsString('این دکمه قدیمی است', $out, $old);
            $this->assertStringContainsString('"callback_data":"buypp:', $out, "$old lands on «خرید سرویس»");
            $this->assertStringNotContainsString('"callback_data":"pay:', $out, "$old creates no invoice");
        }
    }

    public function test_the_ready_shelf_opens_a_product_through_its_own_callback(): void
    {
        $tenant = $this->shop();
        $product = $this->product($tenant);

        $shelf = $this->tap($tenant, 'buyproducts');
        $this->assertStringContainsString("buyprod:{$product->id}", $shelf);
        $this->assertStringNotContainsString("plan:{$product->id}", $shelf);
    }

    public function test_buyprod_refuses_a_catalogue_plan_and_an_old_plan_tap_still_opens_a_product(): void
    {
        $tenant = $this->shop();
        [, , $plan] = $this->catalogue($tenant);
        $product = $this->product($tenant);

        $this->assertStringContainsString('پیدا نشد', $this->tap($tenant, "buyprod:{$plan->id}"), 'a service plan is not a shelf product');
        $this->assertStringNotContainsString('"callback_data":"pay:', $this->tap($tenant, "buyprod:{$plan->id}"));
        // An old shelf message (before buyprod:) still works for its product.
        $this->assertStringNotContainsString('این دکمه قدیمی است', $this->tap($tenant, "plan:{$product->id}"));
    }

    public function test_a_hidden_product_cannot_be_bought_by_id(): void
    {
        $tenant = $this->shop();
        $product = $this->product($tenant);
        $product->update(['is_active' => false]);

        $this->assertStringContainsString('پیدا نشد', $this->tap($tenant, "buyprod:{$product->id}"));
    }

    /** The source still produces none of the removed callbacks (the grep the owner asked for, as a test). */
    public function test_no_screen_draws_a_category_first_callback_any_more(): void
    {
        $offenders = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match('/callback_data:\s*"(cat|cattab|plan|loc):\{/', $source) === 1) {
                $offenders[] = $file->getPathname();
            }
        }

        $this->assertSame([], $offenders);
    }
}
