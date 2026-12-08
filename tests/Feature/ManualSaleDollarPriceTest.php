<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Support\ForeignPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Ready configs («🛍 سرویس‌های آماده») are priced in Toman only (redesign item 18).
 *
 * What is held down: the wizard has no currency step, a «12$» typed into the price step is refused
 * (never read as twelve Toman), a product an older version priced in dollars keeps its last Toman
 * price (frozen, flagged on its card) and typing a Toman price detaches it.
 */
class ManualSaleDollarPriceTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // A rate the install has already fetched. Without one the currency is not even offered.
        $this->setRate(100000);
    }

    private function setRate(int $toman): void
    {
        PlatformSetting::put('usd_irt_rate', (string) $toman);
        PlatformSetting::put('usd_irt_rate_at', now()->toIso8601String());
    }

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

    /** The wizard, up to and including the name — the next prompt is the price. */
    private function startProduct(Tenant $tenant, string $name = 'Steam Gift'): void
    {
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'گیفت', 'is_visible' => true]);
        $this->tap($tenant, 'manualnew');
        $this->tap($tenant, "mnewcat:{$cat->id}");
        $this->type($tenant, $name);
    }

    public function test_the_wizard_goes_from_the_name_straight_to_a_toman_price(): void
    {
        $tenant = $this->shop();
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'گیفت', 'is_visible' => true]);
        $this->tap($tenant, 'manualnew');
        $this->tap($tenant, "mnewcat:{$cat->id}");
        $prompt = $this->type($tenant, 'Steam Gift');

        $this->assertStringContainsString('۲ از ۳', $prompt);
        $this->assertStringContainsString('تومان', $prompt);
        $this->assertStringNotContainsString('mcur:', $prompt, 'no currency buttons any more');
    }

    public function test_a_dollar_sign_in_the_price_step_is_refused_not_read_as_twelve_toman(): void
    {
        foreach (['12$', '$12', '12 دلار', '€12', '12 usd'] as $typed) {
            $tenant = $this->shop();
            $this->startProduct($tenant);
            $out = $this->type($tenant, $typed);

            $this->assertStringContainsString('فقط به تومان', $out, $typed);
            // Still on the price step: a real price is accepted next.
            $this->assertStringContainsString('۳ از ۳', $this->type($tenant, '400000'), $typed);
        }
    }

    public function test_the_product_is_created_in_toman(): void
    {
        $tenant = $this->shop();
        $this->startProduct($tenant);
        $this->type($tenant, '400000');
        $this->type($tenant, '30');

        $plan = Plan::where('tenant_id', $tenant->id)->where('name', 'Steam Gift')->firstOrFail();
        $this->assertSame(400000, (int) $plan->price_retail);
        $this->assertSame('IRT', (string) $plan->price_currency);
        $this->assertNull($plan->price_foreign);
    }

    public function test_the_old_currency_screens_are_gone(): void
    {
        $tenant = $this->shop();
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'گیفت', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $cat->id, 'name' => 'old', 'is_manual' => true, 'is_active' => true,
            'duration_days' => 30, 'price_retail' => 100000, 'protocols' => ['manual'],
        ]);
        $card = $this->tap($tenant, "manualp:{$plan->id}");
        $more = $this->tap($tenant, "manualmore:{$plan->id}");

        foreach ([$card, $more] as $screen) {
            $this->assertStringNotContainsString('mfx:', $screen);
            $this->assertStringNotContainsString('واحد قیمت', $screen);
        }
    }

    public function test_an_old_dollar_priced_product_keeps_its_toman_price_and_is_flagged(): void
    {
        $tenant = $this->shop();
        $cat = Category::create(['tenant_id' => $tenant->id, 'name' => 'گیفت', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $cat->id, 'name' => 'legacy', 'is_manual' => true, 'is_active' => true,
            'duration_days' => 30, 'price_retail' => 1_200_000, 'protocols' => ['manual'],
            'price_currency' => 'USD', 'price_foreign' => 12,
        ]);

        // The rate moving does not touch it any more…
        $this->setRate(500000);
        $this->assertSame(1_200_000, (int) $plan->fresh()->price_retail);

        // …the card says what it is…
        $card = $this->tap($tenant, "manualp:{$plan->id}");
        $this->assertStringContainsString('قبلاً $12', $card);

        // …and typing a Toman price takes it off the dollar for good.
        $this->tap($tenant, "pset:price:{$plan->id}");
        $this->type($tenant, '1500000');
        $fresh = $plan->fresh();
        $this->assertSame(1_500_000, (int) $fresh->price_retail);
        $this->assertSame('IRT', (string) $fresh->price_currency);
        $this->assertNull($fresh->price_foreign);
        $this->assertStringNotContainsString('قبلاً', $this->tap($tenant, "manualp:{$plan->id}"));
    }

    public function test_the_shop_values_screen_has_no_rate_markup_or_family_discount(): void
    {
        $tenant = $this->shop();
        $screen = $this->tap($tenant, 'admin:values');

        foreach (['fx_rate_usd', 'fx_rate_eur', 'fx_markup_percent', 'family_discount_percent', 'نرخ دستی', 'خانوادگی'] as $gone) {
            $this->assertStringNotContainsString($gone, $screen);
        }
    }

    public function test_a_server_card_has_no_monthly_cost(): void
    {
        $tenant = $this->shop();
        $panel = \App\Models\Panel::create([
            'tenant_id' => $tenant->id, 'name' => 'P', 'type' => 'marzban', 'base_url' => 'https://p.test',
            'status' => 'active', 'audience' => 'all',
        ]);
        $this->assertStringNotContainsString('peset:cost', $this->tap($tenant, "panelsale:{$panel->id}"));
        $this->assertStringNotContainsString('هزینهٔ ماهانه', $this->tap($tenant, "apanel:{$panel->id}"));
    }

    public function test_the_ready_configs_toggles_live_only_on_their_own_settings_screen(): void
    {
        $tenant = $this->shop();

        // The menu editor's page for the shelf's button keeps the button's visibility, not the shelf's
        // «show inside خرید سرویس» switch…
        $button = $this->tap($tenant, 'mlbtn:store');
        $this->assertStringContainsString('mltoggle:store', $button);
        $this->assertStringNotContainsString('store_in_buy', $button);
        $this->assertStringContainsString('🛍 سرویس‌های آماده', $button);
        $this->assertStringNotContainsString('مدیریت محصولات', $button);

        // …which are all on «⚙️ تنظیمات سرویس‌های آماده».
        $settings = $this->tap($tenant, 'vssettings');
        $this->assertStringContainsString('vsmenubtn', $settings);
        $this->assertStringContainsString('admin:toggle:'.\App\Support\PlanStock::SCARCITY_SWITCH, $settings);
        $this->assertStringContainsString('admin:toggle:'.\App\Support\PlanStock::SOLDOUT_SWITCH, $settings);
    }

    public function test_the_category_picker_explains_itself_without_the_old_internet_service_wording(): void
    {
        $tenant = $this->shop();
        Category::create(['tenant_id' => $tenant->id, 'name' => 'گیفت', 'is_visible' => true]);
        $screen = $this->tap($tenant, 'manualnew');

        $this->assertStringNotContainsString('دستهٔ سرویس اینترنت', $screen);
        $this->assertStringNotContainsString('دستهٔ محصول', $screen);
    }
}
