<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\TestCase;

/**
 * «هیچ سفارشی تحویل نمی‌شود» — the state the shop could not see.
 *
 * A dead Redis takes Horizon down with it, so ProvisionAccountJob never runs: orders are taken,
 * money is confirmed, and they sit. Every screen the seller has keeps saying «در حال آماده‌سازی»,
 * because every path that would notice runs through the same queue — and they find out from a
 * customer, an hour or a morning later. It happened on this project's own dev box: redis refused to
 * start on a corrupt AOF tail, horizon crash-looped behind it, and nothing anywhere said so.
 *
 * The signal is deliberately measured from the ORDERS rather than by probing Redis. A health probe
 * answers «the worker process is up»; this answers «customers are waiting», which is the thing the
 * seller needs and is true whatever the cause — a crashed worker, a full disk, a queue connection
 * pointed at the wrong driver after a deploy.
 */
class StalledQueueWatchdogTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 5200;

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

    private function shop(): Tenant
    {
        return Tenant::create([
            'slug' => 'sq'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:SQ', 'bot_username' => 'sqbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::OWNER]],
        ]);
    }

    /** A paid order that no worker has ever picked up. */
    private function waiting(Tenant $tenant, array $meta = [], int $minutesAgo = 45): Order
    {
        $buyer = BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => random_int(100000, 999999), 'first_name' => 'B',
        ]);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $buyer->id, 'type' => 'new',
            'status' => 'paid', 'amount' => 100000, 'currency' => 'IRT', 'meta' => $meta,
        ]);
        // updated_at is what «has been sitting» is measured from, and Eloquent keeps rewriting it.
        Order::whereKey($order->id)->update(['updated_at' => now()->subMinutes($minutesAgo)]);

        return $order->fresh();
    }

    private function sent(): string
    {
        $out = '';
        foreach ($this->fakeBot->getRequestHistory() as $h) {
            $req = $h['request'] ?? null;
            if (! $req) {
                continue;
            }
            $body = $req->getBody();
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $out .= (string) $body."\n";
        }

        return $out;
    }

    public function test_the_shop_is_told_when_paid_orders_are_never_even_attempted(): void
    {
        $tenant = $this->shop();
        for ($i = 0; $i < 3; $i++) {
            $this->waiting($tenant);
        }

        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $sent = $this->sent();
        $this->assertStringContainsString('هیچ سفارشی تحویل نمی‌شود', $sent);
        $this->assertStringContainsString('۳ مورد', $sent, 'and how many people are waiting');
        $this->assertStringContainsString('admin:requests', $sent, 'with somewhere to look');
    }

    /**
     * One stuck order is a bad night on one server, and bot:recover-orders escalates it on its own.
     * This alert is about the WORKER, so it waits for a pattern.
     */
    public function test_a_single_stuck_order_is_not_called_a_dead_queue(): void
    {
        $tenant = $this->shop();
        $this->waiting($tenant);

        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $this->assertStringNotContainsString('هیچ سفارشی تحویل نمی‌شود', $this->sent());
    }

    /**
     * An order the worker DID pick up and that failed on the panel is a different problem, already
     * reported by its own alert. `meta.provisioning` is written on every outcome, so its presence
     * is the proof a worker ran.
     */
    public function test_orders_a_worker_actually_attempted_do_not_count(): void
    {
        $tenant = $this->shop();
        for ($i = 0; $i < 4; $i++) {
            $this->waiting($tenant, ['provisioning' => ['outcome' => 'failed', 'attempts' => []]]);
        }

        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $this->assertStringNotContainsString('هیچ سفارشی تحویل نمی‌شود', $this->sent());
    }

    /** A gift and a family parent are «paid» for ever by design and are never a service of their own. */
    public function test_the_order_shapes_that_stay_paid_by_design_are_not_counted(): void
    {
        $tenant = $this->shop();
        $this->waiting($tenant, ['gift' => true]);
        $this->waiting($tenant, ['wallet_topup' => true]);
        $this->waiting($tenant, ['family_qty' => 3]);

        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $this->assertStringNotContainsString('هیچ سفارشی تحویل نمی‌شود', $this->sent());
    }

    /** An order that has only just been paid is not late yet. */
    public function test_a_fresh_order_is_not_late(): void
    {
        $tenant = $this->shop();
        for ($i = 0; $i < 4; $i++) {
            $this->waiting($tenant, minutesAgo: 2);
        }

        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $this->assertStringNotContainsString('هیچ سفارشی تحویل نمی‌شود', $this->sent());
    }

    /**
     * The condition does not clear on its own, so an alert every hour about it is how a seller
     * learns to mute the channel that will later carry the one that matters.
     */
    public function test_the_alert_is_not_repeated_every_hour(): void
    {
        $tenant = $this->shop();
        for ($i = 0; $i < 3; $i++) {
            $this->waiting($tenant);
        }

        $this->artisan('bot:ops-alerts')->assertSuccessful();
        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $this->assertSame(1, substr_count($this->sent(), 'هیچ سفارشی تحویل نمی‌شود'));
    }

    /** One shop's dead queue is every shop's dead queue — but each is told about its own orders. */
    public function test_each_shop_is_told_about_its_own_orders(): void
    {
        $a = $this->shop();
        $b = $this->shop();
        for ($i = 0; $i < 3; $i++) {
            $this->waiting($a);
        }
        $this->waiting($b);

        $this->artisan('bot:ops-alerts')->assertSuccessful();

        $this->assertSame(1, substr_count($this->sent(), 'هیچ سفارشی تحویل نمی‌شود'));
    }
}
