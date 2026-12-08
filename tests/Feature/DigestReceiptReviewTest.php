<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Console\Commands\SalesDigestCommand;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Receipts in the nightly «📊 گزارش روزانه», from the customer's side of the counter.
 *
 * A busy shop approving card receipts by hand left many waiting more than 18 minutes or an hour,
 * and some customers had a receipt nobody approved or refused for over a day.
 *
 * The clock is 00:05 Tehran on 2026-10-21, so the reported day is 2026-10-20.
 */
class DigestReceiptReviewTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 960;

    private Nutgram $fakeBot;

    private int $n = 0;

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

    public function test_the_days_manual_receipts_show_their_typical_wait_and_the_slow_ones(): void
    {
        $tenant = $this->shop();
        foreach ([5, 12, 20, 90] as $minutes) {
            $this->approved($tenant, '2026-10-20 10:00:00', $minutes);
        }

        $text = $this->digest();

        $this->assertStringContainsString('⏱ تأیید دستی رسید: 4 رسید · میانهٔ انتظار 20 دقیقه · بیش از یک ساعت: 1', $text);
    }

    public function test_the_wait_runs_from_when_the_receipt_reached_the_reviewers(): void
    {
        $tenant = $this->shop();
        // Checkout opened at 08:00, receipt delivered 10:00, approved 10:05: a five-minute review.
        foreach (range(1, 3) as $i) {
            $this->approved($tenant, '2026-10-20 10:00:00', 5, createdAt: '2026-10-20 08:00:00');
        }

        $this->assertStringContainsString('میانهٔ انتظار 5 دقیقه', $this->digest());
    }

    public function test_a_quiet_day_quotes_no_typical_wait(): void
    {
        $tenant = $this->shop();
        $this->approved($tenant, '2026-10-20 10:00:00', 40);

        $this->assertStringNotContainsString('تأیید دستی رسید', $this->digest());
    }

    public function test_a_receipt_waiting_over_a_day_is_named_with_a_way_to_it(): void
    {
        $tenant = $this->shop();
        $this->waiting($tenant, '2026-10-17 12:00:00');   // three and a half days
        $this->waiting($tenant, '2026-10-20 23:30:00');   // half an hour: not stale

        $text = $this->digest();

        $this->assertStringContainsString('📥 رسیدهای در انتظار: 2 (قدیمی‌ترین: 3 روز)', $text);
        $this->assertStringContainsString('⚠️ 1 رسید بیش از یک روز است بی‌جواب مانده', $text);
        $this->assertStringContainsString('notice:admin:requests', $text);
    }

    public function test_a_waiting_receipt_whose_order_was_closed_is_not_stale(): void
    {
        $tenant = $this->shop();
        $payment = $this->waiting($tenant, '2026-10-15 12:00:00');
        $payment->order->update(['status' => 'canceled']);

        $this->assertStringNotContainsString('بی‌جواب مانده', $this->digest());
    }

    public function test_an_invoice_left_open_before_the_receipt_is_not_a_day_of_waiting(): void
    {
        $tenant = $this->shop();
        // Invoice opened three days ago, receipt sent an hour before the report.
        $payment = $this->payment($tenant, 'pending', '2026-10-17 12:00:00');
        $payment->forceFill(['receipt_delivered_at' => $this->at('2026-10-20 23:00:00')])->save();

        $text = $this->digest();

        $this->assertStringNotContainsString('بی‌جواب مانده', $text);
        $this->assertStringContainsString('قدیمی‌ترین: 65 دقیقه', $text);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function at(string $tehran): Carbon
    {
        return Carbon::parse($tehran, 'Asia/Tehran')->setTimezone(config('app.timezone'));
    }

    private function shop(array $switches = []): Tenant
    {
        $n = ++$this->n;
        $tenant = Tenant::create([
            'slug' => "rv{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:RV{$n}", 'bot_username' => "rvbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'switches' => $switches,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    /** A card receipt delivered to the reviewers at $deliveredAt and approved $minutes later. */
    private function approved(Tenant $tenant, string $deliveredAt, int $minutes, ?string $createdAt = null): Payment
    {
        $delivered = $this->at($deliveredAt);
        $payment = $this->payment($tenant, 'active', $createdAt ?? $deliveredAt);
        $payment->forceFill([
            'status' => 'confirmed',
            'receipt_delivered_at' => $delivered,
            'confirmed_at' => $delivered->copy()->addMinutes($minutes),
        ])->save();

        return $payment;
    }

    /** A card receipt sent at $sentAt that nobody has decided on. */
    private function waiting(Tenant $tenant, string $sentAt): Payment
    {
        $payment = $this->payment($tenant, 'pending', $sentAt);
        $payment->forceFill(['receipt_delivered_at' => $this->at($sentAt)])->save();

        return $payment;
    }

    private function payment(Tenant $tenant, string $orderStatus, string $createdAt): Payment
    {
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7000 + (++$this->n), 'first_name' => 'C']);
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => $orderStatus, 'amount' => 100_000]);
        $payment = Payment::create([
            'order_id' => $order->id, 'tenant_id' => $tenant->id, 'rail' => 'card',
            'amount' => 100_000, 'currency' => 'IRT', 'status' => 'pending', 'receipt_path' => 'receipts/x.jpg',
        ]);
        $payment->forceFill(['created_at' => $this->at($createdAt)])->save();

        return $payment->fresh();
    }

    private function digest(): string
    {
        $this->travelTo($this->at('2026-10-21 00:05:00'));
        $this->artisan('bot:sales-digest')->assertSuccessful();

        $out = '';
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return (string) preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', fn ($m) => mb_convert_encoding(pack('H*', $m[1]), 'UTF-8', 'UTF-16BE'), $out);
    }
}
