<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Raffle;
use App\Models\RaffleEntry;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Services\RaffleService;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\FailingPanelAdapterFactory;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Walkthrough — a giveaway (the wheel's «🎁 کانفیگ», a raffle rank's plan) meeting the features built
 * beside it: the Stars/Premium sections and their queue, the virtual sales report, a plan switched
 * off between two nightly rounds, a server kept out of the shop, and a delivery that fails.
 */
class WalkthroughPrizeInterplayTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 9401;

    private const WINNER = 9402;

    private Tenant $tenant;

    private Nutgram $sender;

        protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

        private function vpnPlan(bool $inShop = true): Plan
    {
        $cat = Category::create(['tenant_id' => $this->tenant->id, 'name' => 'ماهانه', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->tenant->id, 'category_id' => $cat->id, 'name' => '۵۰ گیگ',
            'duration_days' => 30, 'data_limit_gb' => 50, 'price_retail' => 100000,
            'is_active' => true, 'visibility' => 'public',
        ]);
        $panel = Panel::create([
            'tenant_id' => $this->tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test',
            'token' => 't', 'status' => 'active', 'audience' => 'all',
            // «🏪 نمایش در فروشگاه» off: the server sells nothing to customers, but the shop may still
            // give services away on it.
            'meta' => $inShop ? [] : ['shop_hidden' => true],
        ]);
        $location = Location::create([
            'tenant_id' => $this->tenant->id, 'panel_id' => $panel->id, 'name' => 'DE', 'external_ref' => '1', 'sale_enabled' => true,
        ]);
        $plan->locations()->attach($location->id);

        return $plan;
    }

    private function prizeOrder(Plan $plan, array $meta): Order
    {
        return Order::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => BotUser::where('telegram_id', self::WINNER)->value('id'),
            'plan_id' => $plan->id, 'type' => 'new', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT', 'meta' => $meta,
        ]);
    }

    /** @return list<string> every text the shop's bot sent */
    private function sent(): array
    {
        $out = [];
        foreach ($this->sender->getRequestHistory() as $r) {
            $body = TelegramRequests::decode($r['request'] ?? null) ?: [];
            if (isset($body['text'])) {
                $out[] = (string) $body['text'];
            }
        }

        return $out;
    }

            // ── a raffle between two nightly rounds ─────────────────────────────────────────────────

    public function test_a_raffle_whose_prize_plan_was_switched_off_is_not_drawn(): void
    {
        $plan = $this->vpnPlan();
        $raffle = Raffle::create([
            'tenant_id' => $this->tenant->id, 'title' => 'شبانه', 'status' => Raffle::OPEN,
            'prizes' => [['rank' => 1, 'kind' => 'plan', 'plan_id' => $plan->id]], 'conditions' => [],
        ]);
        RaffleEntry::create(['raffle_id' => $raffle->id, 'bot_user_id' => BotUser::where('telegram_id', self::WINNER)->value('id')]);

        $this->assertNull(app(RaffleService::class)->drawRefusal($raffle->fresh()));

        $plan->update(['is_active' => false]);
        $why = app(RaffleService::class)->drawRefusal($raffle->fresh());
        $this->assertNotNull($why, 'a switched-off plan would still be built for the winner');
        $this->assertStringContainsString('۵۰ گیگ', $why);
    }

        // ── a giveaway on a server kept out of the shop ─────────────────────────────────────────

    /**
     * «نمایش در فروشگاه» off is a rule about what a CUSTOMER may buy; a gift claim or a referral
     * reward is already built there. A wheel or raffle prize is the same giveaway and failed instead,
     * with «no location», because only the older giveaway markers asked the relaxed question.
     */
    public function test_a_wheel_prize_is_built_on_a_server_the_shop_keeps_out_of_its_catalogue(): void
    {
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
        $order = $this->prizeOrder($this->vpnPlan(inShop: false), ['wheel_prize' => true]);

        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        $this->assertSame('active', $order->fresh()->status);
    }

    // ── a prize that fails ──────────────────────────────────────────────────────────────────

    public function test_a_prize_that_cannot_be_built_does_not_promise_the_winner_their_payment_back(): void
    {
        $this->app->instance(PanelAdapterFactory::class, new FailingPanelAdapterFactory);
        $order = $this->prizeOrder($this->vpnPlan(), ['wheel_prize' => true]);

        try {
            (new ProvisionAccountJob($order->id))->failed(new \RuntimeException('panel down'));
        } catch (\Throwable) {
        }

        $all = implode("\n---\n", $this->sent());
        $this->assertStringNotContainsString('مبلغ پرداختی شما محفوظ است', $all, 'nobody paid for a prize');
        $this->assertStringContainsString('تلاش مجدد', $all);
        $this->assertStringNotContainsString('provrefund:', json_encode(array_map(
            fn ($r) => TelegramRequests::raw($r['request'] ?? null), $this->sender->getRequestHistory(),
        )), 'a refund button for a zero-toman order does nothing');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->sender = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->sender);
        TelegramSender::flushBots();

        $this->tenant = Tenant::create([
            'slug' => 'prizemix', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:PRIZEMIX', 'bot_username' => 'prizemixbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => ['virtual_services' => true],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Owner']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::WINNER, 'first_name' => 'Winner', 'username' => 'winr']);
    }
}
