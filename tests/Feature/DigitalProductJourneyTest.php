<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Plan;
use App\Models\PlanField;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A ready product, end to end, along the paths the navigation crawl cannot type into: the order form,
 * the invoice it ends on, every way back out of both, the sold-out page, and the two product-card
 * fields that had no test at all («⏱ مهلت تحویل», «📝 راهنمای پس از تحویل»).
 */
class DigitalProductJourneyTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 9101;

    private const CUSTOMER = 9102;

    private Tenant $tenant;

    private Category $group;

    private Category $inner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'dpj', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:DPJ', 'bot_username' => 'dpjbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => ['virtual_services' => true, 'sales' => true, 'payment_wallet' => true],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust', 'username' => 'cust']);

        $this->group = $this->category('تلگرام');
        $this->inner = $this->category('استارز', ['parent_id' => $this->group->id]);
    }

                public function test_cancelling_the_form_returns_to_the_products_category(): void
    {
        $plan = $this->product($this->inner, '۵۰ استارز');
        $this->field($plan, 'یوزرنیم گیرنده', PlanField::USERNAME, 1);
        $this->product($this->inner, '۱۰۰ استارز');

        $this->tap("buyprod:{$plan->id}");
        $out = $this->tap("sfcancel:{$plan->id}");

        $this->assertStringContainsString('۱۰۰ استارز', $out, 'the category list, not the top of the shelf');
        $this->assertSame('', (string) (BotUser::where('telegram_id', self::CUSTOMER)->first()->meta['awaiting'] ?? ''), 'and the step is disarmed');
    }

    // ── sold out ────────────────────────────────────────────────────────

    // ── admin: the product card, reached from the VPN plan list ─────────

    public function test_a_product_opened_from_the_plan_list_draws_the_product_card(): void
    {
        $plan = $this->product($this->inner, '۵۰ استارز');

        foreach (["aplan:{$plan->id}", "planadv:{$plan->id}"] as $tap) {
            $out = $this->tap($tap, self::ADMIN);
            $this->assertStringContainsString("manualmore:{$plan->id}", $out, "{$tap} opens the product card");
            $this->assertStringNotContainsString('plancatmv:', $out, "{$tap} offers no VPN-only editor");
        }
    }

    public function test_a_vpn_plan_still_opens_the_vpn_card(): void
    {
        $vpnCat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'پرو', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $vpnCat->id, 'name' => '20 گیگ',
            'duration_days' => 30, 'data_limit_gb' => 20, 'price_retail' => 100000, 'is_active' => true, 'visibility' => 'public',
        ]);

        $this->assertStringContainsString("plancatmv:{$plan->id}", $this->tap("planadv:{$plan->id}", self::ADMIN));
    }

        public function test_the_after_delivery_guide_is_written_cut_and_cleared(): void
    {
        $plan = $this->product($this->inner, '۵۰ استارز');

        $this->tap("pset:dnote:{$plan->id}", self::ADMIN);
        $this->type("۱. خارج و وارد شوید\n۲. رمز را عوض کنید", self::ADMIN);
        $this->assertSame("۱. خارج و وارد شوید\n۲. رمز را عوض کنید", $plan->fresh()->delivery_note, 'line breaks kept');

        $this->tap("pset:dnote:{$plan->id}", self::ADMIN);
        $this->type(str_repeat('ب', 900), self::ADMIN);
        $this->assertSame(600, mb_strlen((string) $plan->fresh()->delivery_note));

        $this->tap("pset:dnote:{$plan->id}", self::ADMIN);
        $this->type('-', self::ADMIN);
        $this->assertNull($plan->fresh()->delivery_note);
    }

    public function test_a_customer_cannot_edit_a_product_field(): void
    {
        $plan = $this->product($this->inner, '۵۰ استارز', ['delivery_note' => 'اصلی']);

        $this->tap("pset:dnote:{$plan->id}");
        $this->type('نفوذ');

        $this->assertSame('اصلی', $plan->fresh()->delivery_note);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function category(string $name, array $attrs = []): Category
    {
        return Category::create(array_merge(['tenant_id' => $this->tenant->id, 'name' => $name, 'kind' => 'product', 'is_visible' => true], $attrs));
    }

    private function product(Category $cat, string $name, array $attrs = []): Plan
    {
        return Plan::create(array_merge([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => $name,
            'duration_days' => 30, 'price_retail' => 100000, 'is_active' => true, 'visibility' => 'public',
            'is_manual' => true, 'kind' => 'product', 'protocols' => ['manual'],
        ], $attrs));
    }

    private function field(Plan $plan, string $label, string $type, int $order): PlanField
    {
        return PlanField::create([
            'tenant_id' => $this->tenant->id, 'plan_id' => $plan->id, 'key' => 'f'.$order,
            'label' => $label, 'type' => $type, 'is_required' => true, 'sort_order' => $order,
        ]);
    }

    private function type(string $text, int $from = self::CUSTOMER): string
    {
        return $this->send([
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A', 'username' => 'cust'],
                'text' => $text,
            ],
        ]);
    }

    private function tap(string $data, int $from = self::CUSTOMER): string
    {
        return $this->send([
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A', 'username' => 'cust'],
                'message' => [
                    'message_id' => 1, 'date' => 1000, 'text' => 'x',
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
            ],
        ]);
    }

    private function send(array $update): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 999999)] + $update, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= json_encode(TelegramRequests::decode($r['request']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
            }
        }

        return $out;
    }
}
