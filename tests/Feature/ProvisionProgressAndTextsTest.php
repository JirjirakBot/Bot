<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\ProvisionAccountJob;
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
use App\Support\BotText;
use App\Support\DeliveryText;
use App\Support\OnboardingGate;
use App\Support\ProvisionProgress;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FakePanelAdapterFactory;
use Tests\TestCase;

class ProvisionProgressAndTextsTest extends TestCase
{
    use RefreshDatabase;

    private ?Nutgram $bot = null;

    private Tenant $tenant;

    private Plan $plan;

    private BotUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        BotFactory::fakeUsing(fn () => $this->bot ??= Nutgram::fake());
        TelegramSender::flushBots();

        $this->tenant = Tenant::create([
            'slug' => 'pp', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PP', 'bot_username' => 'ppbot', 'branding' => ['admin_ids' => [999]],
        ]);
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P1',
            'base_url' => 'http://p1.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
        $loc = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE',
            'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true,
        ]);
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'c', 'is_visible' => true]);
        $this->plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => '50GB', 'duration_days' => 30,
            'data_limit_gb' => 50, 'protocols' => ['vless'], 'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $this->plan->locations()->sync([$loc->id => ['price_delta' => 0]]);
        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 7001, 'first_name' => 'Ali']);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function order(array $meta = []): Order
    {
        return Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'plan_id' => $this->plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => Location::first()->id] + $meta,
        ]);
    }

    /** @return list<string> the Bot API methods called, in order */
    private function methods(): array
    {
        $out = [];
        foreach ($this->bot?->getRequestHistory() ?? [] as $r) {
            if (isset($r['request'])) {
                $out[] = basename((string) $r['request']->getUri()->getPath());
            }
        }

        return $out;
    }

    public function test_purchase_shows_one_progress_message_then_removes_it(): void
    {
        $order = $this->order();
        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $m = $this->methods();
        $this->assertSame(1, count(array_keys($m, 'sendMessage', true)) - $this->deliveryMessages($m), 'one progress message, not one per step');
        $this->assertContains('editMessageText', $m);
        $this->assertContains('deleteMessage', $m, 'no stale progress message after delivery');
        $this->assertNull($order->fresh()->meta['progress_msg'] ?? null);
    }

    /** Sends that are not the progress message: activation text + config deliveries + admin card. */
    private function deliveryMessages(array $m): int
    {
        $idx = array_search('deleteMessage', $m, true);

        return $idx === false ? 0 : count(array_filter(array_slice($m, $idx), fn ($x) => $x === 'sendMessage'));
    }

    public function test_a_retry_edits_the_same_message_instead_of_sending_another(): void
    {
        $order = $this->order();
        ProvisionProgress::step($order, 0.15, 'a');
        ProvisionProgress::step($order->fresh(), 0.7, 'b');
        ProvisionProgress::step($order->fresh(), 0.9, 'c');

        $m = $this->methods();
        $this->assertSame(1, count(array_keys($m, 'sendMessage', true)));
        $this->assertSame(2, count(array_keys($m, 'editMessageText', true)));
    }

    public function test_renewals_and_rewards_show_no_progress(): void
    {
        foreach ([['add_gb' => 5], ['referral_config' => true], ['emergency' => true]] as $meta) {
            $this->assertFalse(ProvisionProgress::applies($this->order($meta)));
        }
        $renew = $this->order();
        $renew->update(['type' => 'renew']);
        $this->assertFalse(ProvisionProgress::applies($renew->fresh()));
    }

    public function test_trial_delivery_follows_the_trial_text_only_once_edited(): void
    {
        $order = $this->order(['trial' => true]);
        $account = Account::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'panel_id' => Panel::first()->id,
            'location_id' => Location::first()->id, 'order_id' => $order->id, 'external_id' => 'a1',
            'data_limit_gb' => 1.0, 'status' => 'active', 'expires_at' => now()->addDay(),
        ]);

        $this->assertSame(
            BotText::get($this->tenant, 'purchase_activated'),
            DeliveryText::activation($this->tenant, $order, $account),
            'untouched: a trial is delivered exactly as before',
        );

        $this->tenant->update(['branding' => ['admin_ids' => [999], 'texts' => ['trial_activated' => 'تست {service} آماده است']]]);
        $this->assertStringStartsWith('تست ', DeliveryText::activation($this->tenant->fresh(), $order, $account));

        $paid = $this->order();
        $this->assertSame(
            BotText::get($this->tenant, 'purchase_activated'),
            DeliveryText::activation($this->tenant->fresh(), $paid, $account),
            'a purchase never reads the trial text',
        );
    }

    public function test_new_texts_default_to_the_shipped_wording_and_fill_placeholders(): void
    {
        $this->assertStringContainsString('🎉 تبریک! شما جایزه بردید.', BotText::get($this->tenant, 'lottery_config_won', ['prize' => 'جایزه']));
        $m = BotText::get($this->tenant, 'referral_milestone_service', ['count' => '۵', 'service' => 'S', 'volume' => 'V', 'expires' => 'E']);
        $this->assertStringContainsString('با دعوت ۵ نفر', $m);
        $this->assertStringContainsString("📦 سرویس: S\n📊 حجم: V\n📅 اعتبار تا: E", $m);
        $this->assertStringContainsString('🎁 پاداش معرفی دوستان!', BotText::get($this->tenant, 'referral_config_reward'));
        foreach (['lottery_config_won', 'referral_milestone_service', 'referral_config_reward', 'trial_activated', 'gate_channels_prompt', 'gate_join_button', 'gate_check_button'] as $k) {
            $this->assertArrayHasKey($k, BotText::BOT);
        }
    }

    public function test_force_join_gate_reads_the_shops_wording(): void
    {
        $pending = ['rules' => null, 'channels' => [['title' => 'Chan', 'url' => 'https://t.me/c', 'id' => 1]]];

        $this->assertStringContainsString('📢 برای ادامه، در کانال زیر عضو شوید:', OnboardingGate::text($pending, tenant: $this->tenant));
        $btn = fn ($kb) => array_map(fn ($row) => $row[0]->text, $kb->inline_keyboard);
        $this->assertSame(['➕ عضویت در Chan', '✅ بررسی و ادامه'], $btn(OnboardingGate::keyboard($pending, $this->tenant)));

        $this->tenant->update(['branding' => ['texts' => ['gate_join_button' => 'بپیوند {title}', 'gate_check_button' => 'تمام']]]);
        $this->assertSame(['بپیوند Chan', 'تمام'], $btn(OnboardingGate::keyboard($pending, $this->tenant->fresh())));
    }
}
