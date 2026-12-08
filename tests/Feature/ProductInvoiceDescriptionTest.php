<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;
use App\Models\Category;
use App\Models\ManualConfig;
use App\Models\Plan;

/**
 * The seller's description, on the pre-invoice of every shelf.
 *
 * The admin card labels that field «روی پیش‌فاکتور», which is a promise about where it appears. Only
 * `InvoiceView` — the PANEL plan invoice — was keeping it. The two product shelves compose their own
 * invoice text, because InvoiceView is VPN-shaped (سرور, لوکیشن, حجم) and a gift card wearing that
 * card is the bug ProductKind exists to prevent, and in writing their own each left the description
 * behind. On a product it is not decoration: for a code or an account it IS the specification — what
 * it covers, which region, how long — so without it the customer decides on a name and a number.
 */
class ProductInvoiceDescriptionTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 9901;

    private const BUYER = 9902;

    private const ABOUT = 'یک ماه اشتراک، روی حساب خودتان، بدون نیاز به وی‌پی‌ان.';

    private Nutgram $fakeBot;

    private int $shops = 0;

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

    public function test_a_pool_products_invoice_carries_the_description(): void
    {
        $tenant = $this->shop();
        $plan = $this->pool($tenant, ['description' => self::ABOUT]);

        $out = $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);

        $this->assertStringContainsString('یک ماه اشتراک', $out, 'the seller\'s own sentence');
        $this->assertStringContainsString('روش پرداخت', $out, 'on the screen that carries the payment buttons');
    }

        public function test_a_product_with_no_description_gains_no_empty_line(): void
    {
        // The common case, and the one a careless fix breaks: a bare «📝» or a stray blank line on
        // every invoice in every shop that never wrote one.
        $tenant = $this->shop();
        $plan = $this->pool($tenant);

        $out = $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);

        $this->assertStringNotContainsString('📝', $out);
    }

    public function test_a_description_padded_with_blank_lines_does_not_push_the_amount_away(): void
    {
        $tenant = $this->shop();
        $plan = $this->pool($tenant, ['description' => "خط اول\n\n\n\n\n\nخط آخر"]);

        $out = $this->tap($tenant, "buyprod:{$plan->id}", from: self::BUYER);

        $this->assertStringContainsString('خط اول', $out);
        $this->assertStringNotContainsString('\n\n\n', $out, 'runs of blank lines are collapsed');
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function shop(): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "pid{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:PID{$n}", 'bot_username' => "pidbot{$n}",
            'branding' => ['name' => 'فروشگاه', 'admin_ids' => [self::ADMIN]],
            'switches' => ['virtual_services' => true],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Ali']);

        return $tenant;
    }

            private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        $sender = ['id' => $from, 'is_bot' => false, 'first_name' => 'X'];

        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => $sender,
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => $sender,
            ],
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

    /** @param array<string,mixed> $attrs */
    private function pool(Tenant $tenant, array $attrs = []): Plan
    {
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'آماده', 'is_visible' => true, 'kind' => 'product']);

        $plan = Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'گیفت‌کارت',
            'duration_days' => 30, 'price_retail' => 500_000,
            'is_active' => true, 'is_manual' => true, 'visibility' => 'public', 'kind' => 'product',
        ], $attrs));

        ManualConfig::create([
            'tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'config' => 'SECRET-CODE',
        ]);

        return $plan->fresh();
    }
}
