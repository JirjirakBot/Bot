<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Bot\Kernel\CancelRouter;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\OrderService;
use App\Support\DeliveryText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📨 متن تحویل» — a VPN plan's own «سرویس شما فعال شد», replacing the shop-wide text for that plan.
 */
class PlanDeliveryTextTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 6161;

    private const EMOJI_ID = '5456140674028019486';

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'pdt'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PDT', 'bot_username' => 'pdtbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        return $tenant;
    }

    private function plan(Tenant $tenant, array $attrs = []): Plan
    {
        $category = Category::firstOrCreate(['tenant_id' => $tenant->id, 'name' => '1m'], ['is_visible' => true]);

        return Plan::create(array_merge([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'گیمینگ',
            'duration_days' => 30, 'data_limit_gb' => 20, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ], $attrs));
    }

    // ── the helper ───────────────────────────────────────────────────────────────────────────

    public function test_a_plan_text_replaces_the_shop_text_and_fills_the_placeholders(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, ['activation_text' => "🎮 {service} روی {plan} آماده است\nحجم: {volume}"]);
        [$order, $account] = $this->sale($tenant, $plan);

        $text = DeliveryText::activation($tenant, $order, $account);

        $this->assertSame("🎮 svc-1 روی گیمینگ آماده است\nحجم: 20 گیگ", $text);
    }

    public function test_without_a_plan_text_the_shop_text_is_used_with_the_same_placeholders(): void
    {
        $tenant = $this->shop();
        $tenant->update(['branding' => array_merge($tenant->branding, ['texts' => ['purchase_activated' => 'فعال شد: {service} · {volume}']])]);
        $plan = $this->plan($tenant);
        [$order, $account] = $this->sale($tenant->fresh(), $plan);

        $this->assertSame('فعال شد: svc-1 · 20 گیگ', DeliveryText::activation($tenant->fresh(), $order, $account));
    }

    public function test_a_blank_plan_text_follows_the_shop(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, ['activation_text' => "   \n"]);

        $this->assertNull(DeliveryText::ofPlan($plan));
    }

    public function test_a_pooled_product_never_uses_it(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, ['is_manual' => true, 'activation_text' => 'x']);

        $this->assertNull(DeliveryText::ofPlan($plan));
    }

    /** End to end: a paid order is provisioned and its customer is greeted with the PLAN's text. */
    public function test_the_provisioned_customer_is_sent_the_plan_text(): void
    {
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);

        try {
            $tenant = $this->shop();
            $panel = Panel::create([
                'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'P', 'base_url' => 'http://p.test',
                'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
            ]);
            $location = Location::create(['tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true]);
            $plan = $this->plan($tenant, ['activation_text' => 'متن مخصوص پلن گیمینگ برای {user}']);
            $plan->locations()->syncWithoutDetaching([$location->id => ['price_delta' => 0]]);
            $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7001, 'first_name' => 'Bahar']);
            $order = Order::create([
                'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
                'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT',
                'meta' => ['location_id' => $location->id],
            ]);
            Payment::create(['tenant_id' => $tenant->id, 'order_id' => $order->id, 'rail' => 'card', 'status' => 'confirmed', 'amount' => 100000, 'currency' => 'IRT']);

            app(OrderService::class)->markPaid($order);

            $sent = '';
            foreach ($fake->getRequestHistory() as $h) {
                if ($req = $h['request'] ?? null) {
                    $body = $req->getBody();
                    $body->isSeekable() && $body->rewind();
                    // JSON bodies escape Persian as \uXXXX; decode them so the assertion reads the text.
                    $sent .= preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', fn ($m) => mb_chr(hexdec($m[1])), (string) $body)."\n";
                }
            }
            $this->assertStringContainsString('متن مخصوص پلن گیمینگ برای Bahar', $sent);
            $this->assertStringNotContainsString('با موفقیت فعال شد', $sent);
        } finally {
            BotFactory::fakeUsing(null);
        }
    }

    // ── the admin screen ─────────────────────────────────────────────────────────────────────

    public function test_the_plan_card_offers_the_control(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant);

        $this->assertStringContainsString('pdtext:'.$plan->id, $this->tap($tenant, 'planadv:'.$plan->id));
    }

    public function test_an_admin_writes_views_and_resets_the_text(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant);

        $view = $this->tap($tenant, 'pdtext:'.$plan->id);
        $this->assertStringContainsString('{service}', $view, 'the placeholders are documented');
        $this->assertStringNotContainsString('pdtextdel:', $view, 'nothing to reset yet');

        $prompt = $this->tap($tenant, 'pdtextset:'.$plan->id);
        $this->assertStringContainsString('{expires}', $prompt);
        $this->send($tenant, "🎧 اول اپ را نصب کنید\n{service}", [['type' => 'custom_emoji', 'offset' => 0, 'length' => 2, 'custom_emoji_id' => self::EMOJI_ID]]);

        $saved = (string) $plan->fresh()->activation_text;
        $this->assertStringStartsWith('<tg-emoji emoji-id="'.self::EMOJI_ID.'">🎧</tg-emoji>', $saved, 'premium emoji survives');
        $this->assertStringContainsString("\n{service}", $saved, 'line breaks are layout');

        $this->assertStringContainsString('pdtextdel:'.$plan->id, $this->tap($tenant, 'pdtext:'.$plan->id));
        $this->tap($tenant, 'pdtextdel:'.$plan->id);
        $this->assertNull($plan->fresh()->activation_text);
    }

    public function test_a_dash_resets_to_the_shop_text(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant, ['activation_text' => 'قدیمی']);

        $this->tap($tenant, 'pdtextset:'.$plan->id);
        $this->send($tenant, '-');

        $this->assertNull($plan->fresh()->activation_text);
    }

    public function test_a_text_too_long_is_refused_and_the_step_stays_armed(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant);

        $this->tap($tenant, 'pdtextset:'.$plan->id);
        $this->send($tenant, str_repeat('ا', DeliveryText::MAX + 1));

        $this->assertNull($plan->fresh()->activation_text);
        $this->assertSame('pdtext:'.$plan->id, BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null);
    }

    public function test_another_shops_plan_is_not_reachable(): void
    {
        $tenant = $this->shop();
        $other = $this->shop();
        $foreign = $this->plan($other, ['activation_text' => 'مال دیگری']);

        $body = $this->tap($tenant, 'pdtextset:'.$foreign->id);
        $this->tap($tenant, 'pdtextdel:'.$foreign->id);

        $this->assertStringContainsString('پیدا نشد', $body);
        $this->assertSame('مال دیگری', $foreign->fresh()->activation_text);
    }

    public function test_cancel_returns_to_the_plan_card(): void
    {
        $tenant = $this->shop();
        $plan = $this->plan($tenant);
        $this->tap($tenant, 'pdtextset:'.$plan->id);

        $this->assertSame('aplan:'.$plan->id, app(CancelRouter::class)->destination('pdtext:'.$plan->id, true));
    }

    // ── plumbing ─────────────────────────────────────────────────────────────────────────────

    /** @return array{0:Order,1:Account} */
    private function sale(Tenant $tenant, Plan $plan): array
    {
        $buyer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => random_int(10000, 99999), 'first_name' => 'Bahar']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
        ]);
        $account = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'order_id' => $order->id,
            'external_id' => 'x1', 'meta' => ['label' => 'svc-1'], 'data_limit_gb' => 20, 'status' => 'active', 'expires_at' => now()->addDays(30),
        ]);

        return [$order, $account];
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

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

    private function send(Tenant $tenant, string $text, array $entities = []): string
    {
        $message = [
            'message_id' => random_int(2, 9999), 'date' => 1000, 'text' => $text,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
        ];
        if ($entities !== []) {
            $message['entities'] = $entities;
        }

        return $this->dispatch($tenant, ['message' => $message]);
    }
}
