<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Reseller;
use App\Models\ResellerApplication;
use App\Models\ResellerTransaction;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;
use App\Accounting\Money;

/**
 * Every number in the shop owner's nightly «📊 گزارش روزانه», against a day whose answers are known.
 *
 * Built from the 1405/07/28 report a seller flagged («احساس می‌کنم این اعداد بعضی‌هاشون اشتباه
 * هست»): each test makes the day that would expose one line, with rows placed on both sides of
 * Tehran midnight, and asserts the line the admin actually receives.
 *
 * The clock is 00:05 Tehran on 2026-10-21, so the reported day is 2026-10-20 = ۱۴۰۵/۰۷/۲۸, in مهر.
 */
class SalesDigestAccuracyTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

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

    /**
     * A reseller raising their credit line pays through the same checkout as a wallet load — an
     * order flagged `wallet_topup` — so «👛 شارژ کیف پول» reported that money, and the reseller block
     * reported it again as «💳 شارژ اعتبار». It is one payment and it is not a wallet.
     */
    public function test_a_resellers_credit_charge_is_not_reported_as_a_wallet_top_up(): void
    {
        [$tenant, $customer] = $this->world();
        [$reseller, $person] = $this->reseller($tenant);

        $this->order($tenant, $customer, 200_000, '2026-10-20 09:00:00', ['wallet_topup' => true], 'topup');
        $charge = $this->order($tenant, $person, 500_000, '2026-10-20 12:00:00', ['wallet_topup' => true, 'reseller_credit' => $reseller->id], 'topup');
        $paid = $this->payment($charge, '2026-10-20 12:00:05');
        $this->travelTo($this->at('2026-10-20 12:00:05'));
        // Against the payment that paid it, as OrderService writes it.
        ResellerTransaction::log($reseller, 500_000, 'topup', 'شارژ اعتبار', $paid);

        // A credit order whose line was gone fell back to the payer's WALLET — that one is a top-up.
        $this->order($tenant, $customer, 40_000, '2026-10-20 13:00:00', ['wallet_topup' => true, 'reseller_credit' => 999, 'reseller_credit_fallback' => 'wallet'], 'topup');

        $text = $this->digest();

        $this->assertStringContainsString('👛 شارژ کیف پول: 240,000 تومان', $text);
        $this->assertStringContainsString('💳 شارژ اعتبار: 500,000 تومان', $text);
    }

    /**
     * «📉 نسبت به روز قبل» read the previous day with an inclusive BETWEEN, so an order stamped
     * exactly 00:00:00 belonged to both days: counted in today's revenue and in yesterday's.
     */
    public function test_the_day_before_comparison_does_not_count_a_midnight_order_twice(): void
    {
        [$tenant, $customer] = $this->world();
        $this->order($tenant, $customer, 100_000, '2026-10-19 12:00:00');
        $this->order($tenant, $customer, 100_000, '2026-10-20 00:00:00');

        $text = $this->digest();

        $this->assertStringContainsString('💰 درآمد: 100,000 تومان', $text);
        $this->assertStringContainsString('➖ نسبت به روز قبل: 0%', $text, 'one 100,000 day against another, not against 200,000');
    }

    /**
     * «🌟 اولین خرید» is someone buying for the first time. A customer whose earlier purchase was
     * refunded had bought before — but the history was read through `sales()`, which drops refunded
     * orders, so they were announced as a new buyer.
     */
    public function test_first_buyers_are_people_who_never_bought_before(): void
    {
        [$tenant] = $this->world();
        $refundedBefore = $this->customer($tenant, 1);
        $this->order($tenant, $refundedBefore, 90_000, '2026-10-15 10:00:00', [], 'new', 'refunded', ['refunded_at' => $this->at('2026-10-16 10:00:00')]);
        $this->order($tenant, $refundedBefore, 90_000, '2026-10-20 10:00:00');

        // The last second of yesterday is history.
        $boughtYesterday = $this->customer($tenant, 2);
        $this->order($tenant, $boughtYesterday, 50_000, '2026-10-19 23:59:59');
        $this->order($tenant, $boughtYesterday, 50_000, '2026-10-20 10:00:00');

        // A trial and a wallet load are not purchases, so this IS a first purchase.
        $trialFirst = $this->customer($tenant, 3);
        $this->order($tenant, $trialFirst, 0, '2026-10-10 10:00:00', ['trial' => true]);
        $this->order($tenant, $trialFirst, 80_000, '2026-10-12 10:00:00', ['wallet_topup' => true], 'topup');
        $this->order($tenant, $trialFirst, 80_000, '2026-10-20 00:00:00');

        // Two orders on the day, one buyer — and the last second of the day is still the day.
        $twice = $this->customer($tenant, 4);
        $this->order($tenant, $twice, 70_000, '2026-10-20 08:00:00');
        $this->order($tenant, $twice, 70_000, '2026-10-20 23:59:59');

        // After midnight belongs to tomorrow's report.
        $tomorrow = $this->customer($tenant, 5);
        $this->order($tenant, $tomorrow, 60_000, '2026-10-21 00:00:00');

        $text = $this->digest();

        $this->assertStringContainsString('🌟 اولین خرید: 2', $text);
        $this->assertStringContainsString('🛒 فروش: 5 سفارش', $text);
    }

    /**
     * Friday's report says when first-time buyers fell well below the four weeks before — the drop
     * the revenue alert cannot see, because returning customers hold revenue up meanwhile.
     */
    public function test_fridays_report_flags_a_fall_in_first_time_buyers(): void
    {
        [$tenant] = $this->world();
        $n = 10;
        // Four weeks of ten first-time buyers each (the week ending 10-16, and the three before it)…
        foreach ([0, 1, 2, 3] as $w) {
            for ($i = 0; $i < 10; $i++) {
                $this->order($tenant, $this->customer($tenant, ++$n), 50_000, Carbon::parse('2026-10-16 12:00:00')->subDays(7 * $w + $i % 6)->format('Y-m-d H:i:s'));
            }
        }
        // …then a week (10-17 … 10-23) of three, while an old customer keeps buying.
        for ($i = 0; $i < 3; $i++) {
            $this->order($tenant, $this->customer($tenant, ++$n), 50_000, '2026-10-2'.$i.' 12:00:00');
        }
        $loyal = $this->customer($tenant, ++$n);
        $this->order($tenant, $loyal, 50_000, '2026-09-01 12:00:00');
        $this->order($tenant, $loyal, 900_000, '2026-10-23 12:00:00');

        $text = $this->digestOn('2026-10-24 00:05:00');

        $this->assertStringContainsString('⚠️ مشتری تازه: این هفته 3 خریدار بار اول — 70٪ کمتر از میانگین ۴ هفتهٔ قبل (10)', $text);
    }

    /** Only on Friday's report, and not for a shop too small for a weekly figure to mean anything. */
    public function test_the_first_time_buyer_line_is_weekly_and_needs_a_sample(): void
    {
        [$tenant] = $this->world();
        $n = 10;
        foreach ([0, 1, 2, 3] as $w) {
            for ($i = 0; $i < 10; $i++) {
                $this->order($tenant, $this->customer($tenant, ++$n), 50_000, Carbon::parse('2026-10-16 12:00:00')->subDays(7 * $w + $i % 6)->format('Y-m-d H:i:s'));
            }
        }

        // Thursday's report (for 10-22): the same collapse, but not the day the trend is read.
        $this->assertStringNotContainsString('مشتری تازه', $this->digestOn('2026-10-23 00:05:00'));
        // Friday's does say it — the same data, so the day is what decided.
        $this->assertStringContainsString('مشتری تازه: این هفته 0 خریدار بار اول', $this->digestOn('2026-10-24 00:05:00'));
    }

    public function test_a_shop_too_small_for_a_weekly_figure_gets_no_first_time_buyer_line(): void
    {
        [$tenant] = $this->world();
        // Three first-time buyers a week for four weeks, then none: under five a week is noise.
        $n = 10;
        foreach ([0, 1, 2, 3] as $w) {
            for ($i = 0; $i < 3; $i++) {
                $this->order($tenant, $this->customer($tenant, ++$n), 50_000, Carbon::parse('2026-10-16 12:00:00')->subDays(7 * $w + $i)->format('Y-m-d H:i:s'));
            }
        }

        $text = $this->digestOn('2026-10-24 00:05:00');

        $this->assertStringContainsString('📊', $text, 'the report itself went out');
        $this->assertStringNotContainsString('مشتری تازه', $text);
    }

    /** A sale refunded the same day is not that day's revenue, and one refunded from an earlier day is not either. */
    public function test_a_sale_refunded_the_same_day_is_not_revenue(): void
    {
        [$tenant, $customer] = $this->world();
        $sold = $this->order($tenant, $customer, 500_000, '2026-10-20 10:00:00');
        $this->payment($sold, '2026-10-20 10:01:00');
        $this->order($tenant, $customer, 200_000, '2026-10-20 11:00:00', [], 'new', 'refunded', ['refunded_at' => $this->at('2026-10-20 12:00:00')]);
        $this->order($tenant, $customer, 300_000, '2026-10-17 11:00:00', [], 'new', 'refunded', ['refunded_at' => $this->at('2026-10-20 18:00:00')]);

        $text = $this->digest();

        $this->assertStringContainsString('💰 درآمد: 500,000 تومان', $text, 'the refunded sale is not revenue');
    }

    /**
     * «↩️ بازگشت وجه» counted refunded orders whose row was last TOUCHED that day. A refund from a
     * month ago whose meta was rewritten tonight — a sweep, an admin note — was reported as tonight's.
     */
    public function test_the_refund_alert_counts_refunds_made_that_day(): void
    {
        [$tenant, $customer] = $this->world();
        $this->order($tenant, $customer, 100_000, '2026-10-20 09:00:00', [], 'new', 'refunded', ['refunded_at' => $this->at('2026-10-20 09:30:00')]);
        $this->order($tenant, $customer, 100_000, '2026-09-01 09:00:00', [], 'new', 'refunded', [
            'refunded_at' => $this->at('2026-09-02 09:00:00'), 'updated_at' => $this->at('2026-10-20 15:00:00'),
        ]);
        // Refunded at the first second of tomorrow: the next report's.
        $this->order($tenant, $customer, 100_000, '2026-10-20 23:00:00', [], 'new', 'refunded', ['refunded_at' => $this->at('2026-10-21 00:00:00')]);

        $text = $this->digest();

        $this->assertStringContainsString('↩️ بازگشت وجه: 1 مورد', $text);
    }

    /**
     * «👥 نمایندگان فعال» asked only `status`, so an advanced reseller whose subscription had lapsed —
     * refused their credit and blocked from selling everywhere else — was reported as active, and
     * applications still waiting for approval were counted as resellers in the «از N». The credit
     * line summed every positive and negative movement, so a sale reversed back onto the credit line
     * read as the reseller «charging» and the owner's own «➖ کسر از اعتبار» read as consumption.
     */
    public function test_the_reseller_block_counts_trading_resellers_and_real_credit_movements(): void
    {
        [$tenant] = $this->world();
        [$trading, $person] = $this->reseller($tenant, ['tier' => 'normal', 'status' => 'active']);
        $this->reseller($tenant, ['tier' => 'advanced', 'status' => 'active', 'expires_at' => $this->at('2026-10-01 00:00:00')]);
        $this->reseller($tenant, ['status' => 'suspended']);
        $this->reseller($tenant, ['status' => 'pending']);

        $charge = $this->order($tenant, $person, 500_000, '2026-10-20 09:59:00', ['wallet_topup' => true, 'reseller_credit' => $trading->id], 'topup');
        $paid = $this->payment($charge, '2026-10-20 10:00:00');
        $this->travelTo($this->at('2026-10-20 10:00:00'));
        ResellerTransaction::log($trading, 500_000, 'topup', 'شارژ اعتبار', $paid);
        ResellerTransaction::log($trading, -100_000, 'purchase', 'خرید');
        ResellerTransaction::log($trading, 30_000, 'refund', 'عودت سفارش');
        ResellerTransaction::log($trading, -50_000, 'adjustment', 'کسر از اعتبار');
        // The first second of tomorrow is tomorrow's.
        $this->travelTo($this->at('2026-10-21 00:00:00'));
        ResellerTransaction::log($trading, 900_000, 'topup', 'شارژ اعتبار');

        $text = $this->digest();

        $this->assertStringContainsString('👥 نمایندگان فعال: 1 از 3', $text);
        $this->assertStringContainsString('⏳ درخواست نمایندگی در انتظار تأیید: 1', $text);
        $this->assertStringContainsString('💳 شارژ اعتبار: 500,000 تومان · مصرف: 70,000 تومان · اصلاح دستی: −50,000 تومان', $text);
    }

    /**
     * The lines that were right, pinned on a day built around Tehran midnight: the window is the
     * Tehran calendar day, the peak hour is read on Tehran's clock, and the user lines count the
     * shop's own customers.
     */
    public function test_a_day_built_around_tehran_midnight_reports_tehran_figures(): void
    {
        [$tenant, $customer] = $this->world();
        $this->order($tenant, $customer, 11_000, '2026-10-19 23:59:59');
        $this->order($tenant, $customer, 100_000, '2026-10-20 00:00:00');
        $this->order($tenant, $customer, 200_000, '2026-10-20 23:10:00');
        $this->order($tenant, $customer, 300_000, '2026-10-20 23:59:59');
        $this->order($tenant, $customer, 22_000, '2026-10-21 00:00:00');
        $this->customer($tenant, 10, '2026-10-20 00:00:00');
        $this->customer($tenant, 11, '2026-10-20 23:59:59');
        $this->customer($tenant, 12, '2026-10-21 00:01:00');

        $text = $this->digest();

        $this->assertStringContainsString('گزارش روزانه — ۱۴۰۵/۰۷/۲۸ (کامل)', $text);
        $this->assertStringContainsString('🛒 فروش: 3 سفارش', $text);
        $this->assertStringContainsString('💰 درآمد: 600,000 تومان', $text);
        // 23:10 and 23:59:59 Tehran — 19:40 and 20:29 UTC, so a UTC clock would answer 19 or 20.
        $this->assertStringContainsString('⏰ ساعت اوج فروش: 23:00', $text);
        // The admin row and the customer from world(), plus the two who arrived during the day.
        $this->assertStringContainsString('👤 کاربران جدید: 2 (کل: 5)', $text);
    }

    // ── after the review of the rewrite ─────────────────────────────────

    /**
     * «💰 درآمد» read `sales()`, which drops a refunded order whole, while a pro-rata refund hands back
     * only PART of it. A 200,000 sale with 50,000 returned the same day is still a sale of 150,000.
     */
    public function test_a_partial_refund_leaves_the_rest_of_the_sale_as_revenue(): void
    {
        [$tenant, $customer] = $this->world();
        $this->order($tenant, $customer, 200_000, '2026-10-20 10:00:00', ['refunded' => true, 'refund_partial' => true, 'refund_amount' => 50_000],
            'new', 'refunded', ['refunded_at' => $this->at('2026-10-20 12:00:00')]);

        $text = $this->digest();

        $this->assertStringContainsString('🛒 فروش: 1 سفارش', $text, 'the shop kept most of it: it is still a sale');
        $this->assertStringContainsString('💰 درآمد: 150,000 تومان', $text);
    }

    /**
     * A sale refunded the day AFTER it was made still belongs to its own day's figure: the day's
     * report was sent before the refund existed, and «نسبت به روز قبل» must compare against the
     * number that report printed — not against one that shrank afterwards.
     */
    public function test_yesterdays_figure_is_what_yesterday_kept_by_its_end(): void
    {
        [$tenant, $customer] = $this->world();
        $this->order($tenant, $customer, 100_000, '2026-10-19 12:00:00', [], 'new', 'refunded', ['refunded_at' => $this->at('2026-10-20 09:00:00')]);
        $this->order($tenant, $customer, 100_000, '2026-10-20 12:00:00');

        $text = $this->digest();

        $this->assertStringContainsString('➖ نسبت به روز قبل: 0%', $text);
        $this->assertStringContainsString('💰 درآمد: 100,000 تومان', $text);
    }

    /**
     * An order the customer paid for whose build failed sits in `failed` — money held, retryable.
     * It vanished from «فروش» and «درآمد», and the
     * buyer was announced as a «اولین خرید» again when they bought anything after it.
     */
    public function test_a_paid_order_whose_delivery_failed_is_still_a_sale(): void
    {
        [$tenant] = $this->world();
        // Their earlier purchase failed to build; today's is not their first.
        foreach ([1, 2] as $n) {
            $earlier = $this->customer($tenant, $n);
            $this->order($tenant, $earlier, 80_000, '2026-10-15 10:00:00', [], 'new', 'failed');
            $this->order($tenant, $earlier, 100_000, '2026-10-20 09:00:00');
        }
        // Paid today, build failed today: a sale, and a first one.
        $failedToday = $this->customer($tenant, 3);
        $stuck = $this->order($tenant, $failedToday, 300_000, '2026-10-20 10:00:00', [], 'new', 'failed');
        $this->payment($stuck, '2026-10-20 10:00:30', ['rail' => 'gateway']);
        // Refunded after failing: not a sale any more.
        $this->order($tenant, $this->customer($tenant, 4), 70_000, '2026-10-20 11:00:00', ['refunded' => true], 'new', 'refunded',
            ['refunded_at' => $this->at('2026-10-20 11:30:00')]);

        $text = $this->digest();

        $this->assertStringContainsString('🛒 فروش: 3 سفارش', $text);
        $this->assertStringContainsString('💰 درآمد: 500,000 تومان', $text);
        $this->assertStringContainsString('🌟 اولین خرید: 1', $text);
        $this->assertStringContainsString('⚠️ پرداخت‌شده ولی تحویل‌نشده: 1 سفارش (300,000 تومان)', $text);
    }

    /**
     * «پنل‌های نزدیک ظرفیت» added up the capacities of a panel's CAPPED locations and compared that
     * with every active account on the panel — uncapped locations included — while the selector
     * enforces each location's capacity on its own. A full location next to a large empty one was
     * never reported; a nearly empty capped one next to a busy uncapped one always was.
     */
    public function test_the_capacity_alert_measures_each_location_against_its_own_capacity(): void
    {
        [$tenant, $customer] = $this->world();
        $order = $this->order($tenant, $customer, 0, '2026-10-01 10:00:00', ['trial' => true]);
        // Twice: a capped location at 1 of 10 beside an uncapped one carrying 9.
        foreach (['A', 'B'] as $name) {
            $panel = $this->panel($tenant, $name);
            $this->accounts($order, $this->location($panel, "{$name}1", 10), 1);
            $this->accounts($order, $this->location($panel, "{$name}2", null), 9);
        }
        // A location that is FULL, beside a big empty one.
        $panel = $this->panel($tenant, 'C');
        $this->accounts($order, $this->location($panel, 'C1', 2), 2);
        $this->location($panel, 'C2', 100);

        $text = $this->digest();

        $this->assertStringContainsString('⚠️ پنل‌های نزدیک ظرفیت: 1 ', $text);
    }

    /**
     * Rejecting an application writes `status = suspended` — the same as suspending a reseller who
     * traded — so every application ever turned down stayed in «👥 نمایندگان فعال: … از N».
     */
    public function test_a_rejected_application_is_not_counted_among_the_resellers(): void
    {
        [$tenant] = $this->world();
        $this->reseller($tenant, ['status' => 'active']);
        [$suspended] = $this->reseller($tenant, ['status' => 'active']);
        [$rejected] = $this->reseller($tenant, ['status' => 'pending']);

        // ❌ now asks why and whether they may try again; the turned-down row is soft-deleted.
        $this->tap($tenant, "rreject:{$rejected->id}");
        $app = ResellerApplication::where('reseller_id', $rejected->id)->firstOrFail();
        $this->tap($tenant, "rapprn:{$app->id}");
        $this->tap($tenant, "rapprd:{$app->id}:0");
        $this->tap($tenant, "aressusp:{$suspended->id}");
        $this->assertTrue($rejected->fresh()->trashed());
        $this->assertSame('rejected', $app->fresh()->status);
        $this->assertSame('suspended', $suspended->fresh()->status);

        $text = $this->digest();

        $this->assertStringContainsString('👥 نمایندگان فعال: 1 از 2', $text, 'the suspended reseller is still one of theirs; the rejected applicant never was');
    }

    /**
     * «مصرف» is purchases net of their reversals, so a day whose refunds to credit outran its
     * purchases printed a NEGATIVE consumption. And the owner's own «➕ افزودن اعتبار» writes a
     * `topup` row exactly like a paid charge — told apart only by the payment the charge carries —
     * so a goodwill grant was reported as the reseller buying credit.
     */
    public function test_the_credit_line_never_prints_negative_consumption_and_names_the_owners_grants(): void
    {
        [$tenant] = $this->world();
        [$reseller, $person] = $this->reseller($tenant, ['status' => 'active']);

        $charge = $this->order($tenant, $person, 500_000, '2026-10-20 08:00:00', ['wallet_topup' => true, 'reseller_credit' => $reseller->id], 'topup');
        $paid = $this->payment($charge, '2026-10-20 08:01:00');
        $this->travelTo($this->at('2026-10-20 08:01:00'));
        ResellerTransaction::log($reseller, 500_000, 'topup', 'شارژ اعتبار', $paid);
        $this->travelTo($this->at('2026-10-20 10:00:00'));
        ResellerTransaction::log($reseller, -20_000, 'purchase', 'خرید');
        ResellerTransaction::log($reseller, 50_000, 'refund', 'عودت سفارش');
        $reseller->adjustCredit(200_000, 'تنظیم اعتبار توسط مدیر');
        $reseller->deductCredit(30_000, 'کسر از اعتبار');

        $text = $this->digest();

        $this->assertStringContainsString('💳 شارژ اعتبار: 500,000 تومان · مصرف: 0 تومان (بازگشت به اعتبار: 30,000 تومان) · اصلاح دستی: +200,000 و −30,000 تومان', $text);
    }

    /**
     * «↩️ بازگشت وجه» counted every refunded row, so a reversed wallet load and a zero-toman free
     * order «refunded» to close it out made a quiet day read «⚠️ بازگشت وجه: 3 مورد (بیشتر از حد
     * معمول)». The money refund figure (Money::refunds) has never counted either.
     */
    public function test_the_refund_alert_counts_the_same_refunds_the_net_line_subtracts(): void
    {
        [$tenant, $customer] = $this->world();
        $stamp = ['refunded_at' => $this->at('2026-10-20 12:00:00')];
        $this->order($tenant, $customer, 100_000, '2026-10-20 09:00:00', [], 'new', 'refunded', $stamp);
        $this->order($tenant, $customer, 400_000, '2026-10-20 09:00:00', ['wallet_topup' => true], 'topup', 'refunded', $stamp);
        $this->order($tenant, $customer, 0, '2026-10-20 09:00:00', ['gift_claim' => 'X'], 'new', 'refunded', $stamp);

        $text = $this->digest();

        $this->assertStringContainsString('↩️ بازگشت وجه: 1 مورد', $text);
        $this->assertStringNotContainsString('بیشتر از حد معمول', $text);
    }

    /**
     * «⚠️ نمایندگان نزدیک سقف اعتبار» still asked `status = 'active'`, so an advanced reseller whose
     * subscription had lapsed — refused by every gate, unable to sell — was flagged as about to run
     * out of credit.
     */
    public function test_the_credit_ceiling_alert_only_counts_resellers_who_are_trading(): void
    {
        [$tenant] = $this->world();
        $near = ['tier' => 'advanced', 'status' => 'active', 'credit' => -900_000, 'credit_ceiling' => 1_000_000];
        $this->reseller($tenant, $near + ['expires_at' => $this->at('2026-12-01 00:00:00')]);
        $this->reseller($tenant, $near + ['expires_at' => $this->at('2026-10-01 00:00:00')]);

        $text = $this->digest();

        $this->assertStringContainsString('⚠️ نمایندگان نزدیک سقف اعتبار: 1 نفر', $text);
    }

    /**
     * «🎁 تحویل رایگان» counts free services handed over — an exempt order is one; a paid sale
     * is not a giveaway.
     */
    public function test_free_deliveries_count_what_was_handed_over_for_nothing(): void
    {
        [$tenant, $customer] = $this->world();
        $at = '2026-10-20 10:00:00';

        $this->order($tenant, $customer, 0, $at, ['exempt_free' => true]);
        $this->order($tenant, $customer, 0, $at, ['exempt_free' => true]);
        $this->order($tenant, $customer, 150_000, $at);

        $text = $this->digest();

        $this->assertStringContainsString('🎁 تحویل رایگان (هدیه/تست): 2 مورد', $text);
    }

    // ── fixtures ────────────────────────────────────────────────────────

    /** @return array{0:Tenant,1:BotUser} */
    private function world(): array
    {
        $this->travelTo($this->at('2026-10-01 09:00:00'));
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return [$tenant, $this->customer($tenant, 0)];
    }

    private function customer(Tenant $tenant, int $n, ?string $joinedAt = null): BotUser
    {
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5000 + $n, 'first_name' => "C{$n}"]);
        if ($joinedAt !== null) {
            $user->forceFill(['created_at' => $this->at($joinedAt)])->save();
        }

        return $user;
    }

    /** @return array{0:Reseller,1:BotUser} */
    private function reseller(Tenant $parent, array $attrs = []): array
    {
        static $n = 0;
        $n++;
        $person = BotUser::create(['tenant_id' => $parent->id, 'telegram_id' => 6000 + $n, 'first_name' => "R{$n}"]);
        $reseller = Reseller::create(array_merge([
            'bot_user_id' => $person->id, 'parent_tenant_id' => $parent->id,
            'tier' => 'normal', 'credit' => 0, 'status' => 'active',
        ], $attrs));

        return [$reseller, $person];
    }

                /** An order stamped at a Tehran wall-clock time. */
    private function order(
        Tenant $tenant, BotUser $user, int $amount, string $at, array $meta = [],
        string $type = 'new', string $status = 'active', array $extra = [],
    ): Order {
        $stamp = $this->at($at);

        return Order::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => $type,
            'status' => $status, 'amount' => $amount, 'currency' => 'IRT', 'meta' => $meta,
            'created_at' => $stamp, 'updated_at' => $stamp,
        ], $extra));
    }

    private function payment(Order $order, string $at, array $attrs = []): Payment
    {
        return Payment::create(array_merge([
            'order_id' => $order->id, 'tenant_id' => $order->tenant_id, 'rail' => 'card',
            'amount' => $order->amount, 'currency' => 'IRT', 'status' => 'confirmed',
            'confirmed_at' => $this->at($at),
        ], $attrs));
    }

    private function panel(Tenant $tenant, string $name): Panel
    {
        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => $name, 'base_url' => "http://{$name}.test",
            'token' => 't', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    private function location(Panel $panel, string $name, ?int $capacity): Location
    {
        return Location::create([
            'tenant_id' => $panel->tenant_id, 'panel_id' => $panel->id, 'name' => $name, 'external_ref' => $name,
            'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced', 'capacity' => $capacity,
        ]);
    }

    private function accounts(Order $order, Location $location, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            Account::create([
                'tenant_id' => $order->tenant_id, 'bot_user_id' => $order->bot_user_id, 'order_id' => $order->id,
                'panel_id' => $location->panel_id, 'location_id' => $location->id,
                'external_id' => "{$location->name}_{$i}", 'status' => 'active',
            ]);
        }
    }

    /** An admin tap on a callback button, through the real handlers. */
    private function tap(Tenant $tenant, string $data): void
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], Update::class));
    }

    private function at(string $tehran): Carbon
    {
        return Carbon::parse($tehran, 'Asia/Tehran')->setTimezone(config('app.timezone'));
    }

    /** Run the digest at 00:05 on 2026-10-21 and return everything it sent. */
    private function digest(): string
    {
        $this->travelTo($this->at('2026-10-21 00:05:00'));
        $this->artisan('bot:sales-digest')->assertSuccessful();

        return $this->sent();
    }

    /** Run the digest at a given Tehran time and return what it sent. */
    private function digestOn(string $tehran): string
    {
        $this->travelTo($this->at($tehran));
        $this->artisan('bot:sales-digest')->assertSuccessful();

        return $this->sent();
    }

    /** Every message the digest's bot sent. */
    private function sent(): string
    {
        $out = '';
        foreach ($this->fakeBot->getRequestHistory() as $r) {
            if (isset($r['request']) && str_contains((string) $r['request']->getUri(), 'sendMessage')) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    }
