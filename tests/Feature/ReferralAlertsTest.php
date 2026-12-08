<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\ReferralAlert;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Services\OrderService;
use App\Support\ReferralAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🚨 هشدار دعوت مشکوک»: a burst of joins on one link, or many invitees and no purchase, is reported
 * to the seller once per episode — and nothing else changes: rewards are paid exactly as before and
 * nobody is blocked.
 */
class ReferralAlertsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 6100;

    private const REFERRER = 6200;

    private Tenant $tenant;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-06 12:00:00', config('app.timezone')));
        $this->tenant = Tenant::create([
            'slug' => 'ra', 'name' => 'Road', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:RA', 'bot_username' => 'rabot',
            'branding' => ['name' => 'Road', 'admin_ids' => [self::ADMIN], 'referral_reward' => 20000],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::REFERRER, 'first_name' => 'Ref']);
    }

    private function referrer(): BotUser
    {
        return BotUser::where('telegram_id', self::REFERRER)->firstOrFail();
    }

    /** A newcomer opening the referrer's link, through the real /start handler. */
    private function join(): string
    {
        $id = 90000 + (++$this->n);

        return $this->fire(['message' => [
            'message_id' => 1, 'date' => 1000, 'text' => '/start '.self::REFERRER,
            'chat' => ['id' => $id, 'type' => 'private'], 'from' => ['id' => $id, 'is_bot' => false, 'first_name' => 'N'.$this->n],
        ]]);
    }

    private function fire(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $h = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($h->hydrate(array_merge(['update_id' => random_int(1000, 999999)], $payload), Update::class));
        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function tap(string $data): string
    {
        return $this->fire(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'], 'text' => 'x'],
        ]]);
    }

    public function test_a_burst_of_joins_on_one_link_raises_one_alert(): void
    {
        ReferralAlerts::save($this->tenant, ['burst_count' => 3, 'burst_minutes' => 60]);

        $this->join();
        $this->join();
        $this->assertSame(0, ReferralAlert::count());
        $this->join();
        $this->join();   // absorbed by the open alert

        $alert = ReferralAlert::sole();
        $this->assertSame('burst', $alert->kind);
        $this->assertSame($this->referrer()->id, (int) $alert->referrer_id);
        $this->assertSame(4, $alert->count, 'the open alert follows the count');
        $this->assertSame(4, BotUser::where('referrer_id', $this->referrer()->id)->count(), 'every join was still attributed');
    }

    public function test_a_join_that_races_another_raise_of_the_same_alert_does_not_raise_it_twice(): void
    {
        ReferralAlerts::save($this->tenant, ['burst_count' => 3, 'burst_minutes' => 60]);
        $this->join();
        $this->join();

        // Another join is inside raise() for this referrer and kind at this very moment.
        $lock = Cache::lock("referral-alert:{$this->tenant->id}:{$this->referrer()->id}:burst", 30);
        $this->assertTrue($lock->get());
        $this->join();
        $this->assertSame(0, ReferralAlert::count(), 'the racing join must not insert a second alert');

        $lock->release();
        $this->join();
        $this->assertSame(1, ReferralAlert::count(), 'once it is free, exactly one alert is raised');
    }

    public function test_joins_spread_over_days_are_not_a_burst(): void
    {
        ReferralAlerts::save($this->tenant, ['burst_count' => 3, 'burst_minutes' => 60, 'idle_count' => 100]);

        foreach (range(1, 4) as $_) {
            $this->join();
            $this->travel(2)->hours();
        }

        $this->assertSame(0, ReferralAlert::count());
    }

    public function test_many_invitees_with_no_purchase_raise_an_idle_alert_and_one_buyer_clears_it(): void
    {
        ReferralAlerts::save($this->tenant, ['burst_count' => 1000, 'idle_count' => 5, 'idle_days' => 30]);

        foreach (range(1, 4) as $_) {
            $this->join();
            $this->travel(1)->days();
        }
        // One of them bought: a real circle.
        $buyer = BotUser::where('referrer_id', $this->referrer()->id)->firstOrFail();
        Order::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $buyer->id, 'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT']);
        $this->join();
        $this->assertSame(0, ReferralAlert::count());

        // Same pattern, nobody ever buys.
        $other = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 6300, 'first_name' => 'Farm']);
        foreach (range(1, 5) as $i) {
            BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 70000 + $i, 'referrer_id' => $other->id]);
        }
        // A trial is not a purchase.
        Order::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => BotUser::where('telegram_id', 70001)->value('id'), 'type' => 'new', 'status' => 'paid', 'amount' => 0, 'currency' => 'IRT', 'meta' => ['trial' => true]]);

        $raised = ReferralAlerts::check($this->tenant, $other);

        $this->assertCount(1, $raised);
        $this->assertSame('idle', $raised[0]->kind);
    }

    public function test_a_reviewed_idle_alert_is_raised_again_only_a_whole_threshold_later(): void
    {
        ReferralAlerts::save($this->tenant, ['burst_count' => 1000, 'idle_count' => 5]);
        $ref = $this->referrer();
        $add = fn (int $k) => array_map(fn ($i) => BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => random_int(100000, 999999), 'referrer_id' => $ref->id]), range(1, $k));

        $add(5);
        ReferralAlerts::check($this->tenant, $ref);
        ReferralAlert::query()->update(['status' => ReferralAlert::REVIEWED, 'reviewed_at' => now()]);

        $add(4);
        $this->assertSame([], ReferralAlerts::check($this->tenant, $ref), '9 < 5 + 5');
        $add(1);
        $this->assertCount(1, ReferralAlerts::check($this->tenant, $ref), '10 reaches it');
    }

    public function test_the_alert_changes_no_reward_and_blocks_nobody(): void
    {
        ReferralAlerts::save($this->tenant, ['burst_count' => 3, 'burst_minutes' => 60]);
        foreach (range(1, 3) as $_) {
            $this->join();
        }
        $invitee = BotUser::where('referrer_id', $this->referrer()->id)->firstOrFail();

        // The invitee's first purchase still pays the referrer, as the shop's rules say. (Provisioning
        // is queued and faked: this is about the money, not the panel.)
        Queue::fake();
        $order = Order::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $invitee->id, 'type' => 'new', 'status' => 'pending', 'amount' => 100000, 'currency' => 'IRT']);
        $order->payments()->create(['tenant_id' => $this->tenant->id, 'rail' => 'card', 'amount' => 100000, 'currency' => 'IRT', 'status' => 'confirmed', 'confirmed_at' => now()]);
        app(OrderService::class)->markPaid($order->fresh());

        $this->assertSame(1, ReferralAlert::count());
        $this->assertSame(20000, (int) WalletTransaction::where('bot_user_id', $this->referrer()->id)->where('type', 'commission')->sum('amount'));
        $this->assertFalse((bool) $this->referrer()->fresh()->is_banned);
    }

    public function test_switched_off_nothing_is_detected(): void
    {
        ReferralAlerts::save($this->tenant, ['enabled' => false, 'burst_count' => 3]);
        foreach (range(1, 4) as $_) {
            $this->join();
        }

        $this->assertSame(0, ReferralAlert::count());
    }

    public function test_the_seller_sees_the_alert_and_marks_it_reviewed(): void
    {
        ReferralAlerts::save($this->tenant, ['burst_count' => 3]);
        foreach (range(1, 3) as $_) {
            $this->join();
        }
        $alert = ReferralAlert::sole();

        $screen = $this->tap('refalerts');
        $this->assertStringContainsString('عضو تازه', $screen);
        $this->assertStringContainsString('refalertok:'.$alert->id, $screen);

        $this->tap('refalertok:'.$alert->id);
        $this->assertSame(ReferralAlert::REVIEWED, $alert->fresh()->status);
        $this->assertSame(self::ADMIN, (int) $alert->fresh()->reviewed_by);
    }

    public function test_a_threshold_is_changed_step_by_step_and_bounded(): void
    {
        $this->tap('refalertset:burst_count');
        $this->fire(['message' => ['message_id' => 2, 'date' => 1000, 'text' => '1', 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A']]]);
        $this->assertSame(10, ReferralAlerts::forTenant($this->tenant->fresh())['burst_count'], 'below the minimum is refused');

        $this->fire(['message' => ['message_id' => 3, 'date' => 1000, 'text' => '25', 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A']]]);
        $this->assertSame(25, ReferralAlerts::forTenant($this->tenant->fresh())['burst_count']);
    }

    public function test_a_customer_cannot_open_the_alerts(): void
    {
        $out = $this->fire(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => 'refalerts',
            'from' => ['id' => self::REFERRER, 'is_bot' => false, 'first_name' => 'R'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => self::REFERRER, 'type' => 'private'], 'from' => ['id' => self::REFERRER, 'is_bot' => false, 'first_name' => 'R'], 'text' => 'x'],
        ]]);

        $this->assertStringNotContainsString('هشدار دعوت مشکوک', $out);
    }
}
