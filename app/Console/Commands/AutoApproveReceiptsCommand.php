<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\PaymentReviewService;
use App\Support\AdminNotifier;
use App\Support\AutoReceiptApproval;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\ReceiptDecision;
use App\Support\ReceiptReview;
use Illuminate\Console\Command;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «⏱ تأیید خودکار رسید با تأخیر» — approves the card receipts whose delay ran out with nobody deciding (Support\AutoReceiptApproval
 * says which, and why not).
 *
 * Safe to run any number of times and from overlapping workers: every decision goes through PaymentReviewService::approve(),
 * which claims the payment under a row lock — and asks AutoReceiptApproval::blocker() AGAIN on the locked row, so a receipt that an
 * admin rejected, that the customer replaced, or that was approved elsewhere a moment ago is left alone. A receipt past its
 * delay is approved whenever the sweep next looks (Mirza's «a delay of 60 minutes or more never fired» bug has no equivalent).
 */
class AutoApproveReceiptsCommand extends Command
{
    protected $signature = 'bot:auto-approve-receipts';

    protected $description = 'Approve card receipts that nobody decided within the shop\'s auto-approval delay';

    public function handle(PaymentReviewService $review): int
    {
        $approved = 0;

        Payment::with(['order.botUser', 'tenant'])
            ->forActiveTenant()
            ->where('status', 'pending')
            ->where('rail', AutoReceiptApproval::RAIL)
            ->whereNotNull('receipt_path')
            ->whereNotNull('receipt_delivered_at')
            ->whereHas('order', fn ($q) => $q->where('status', 'pending'))
            ->orderBy('id')
            ->chunkById(200, function ($payments) use ($review, &$approved): void {
                foreach ($payments as $payment) {
                    try {
                        $approved += $this->one($review, $payment) ? 1 : 0;
                    } catch (Throwable $e) {
                        // One shop's broken payment must not stop the sweep for everyone else.
                        report($e);
                    }
                }
            });

        $this->info("auto-approved {$approved}");

        return self::SUCCESS;
    }

    private function one(PaymentReviewService $review, Payment $payment): bool
    {
        $tenant = $payment->tenant;
        // Cheap and read-only: most payments are early or the shop has it off. The decision is made again under the lock.
        if (! $tenant || AutoReceiptApproval::blocker($payment, $tenant) !== null) {
            return false;
        }

        $settings = AutoReceiptApproval::settings($tenant);
        $result = $review->approve(
            $payment,
            null,
            AutoReceiptApproval::SOURCE,
            ['auto_receipt' => ['delay_minutes' => $settings['delay'], 'at' => now()->toIso8601String()]],
            fn (Payment $locked) => AutoReceiptApproval::blocker($locked, $tenant) !== null,
        );

        if (! $result['processed']) {
            return false;
        }

        // Every copy of the receipt stops saying «waiting» and says what happened, and the shop is told once.
        $verdict = ReceiptDecision::approvedVerdict($result, 'تأیید خودکار ('.Num::persian((string) $settings['delay']).' دقیقه بدون تصمیم ادمین)');
        ReceiptReview::settleFromOutside($tenant, $payment, $verdict);

        $order = $result['order'];
        try {
            AdminNotifier::send(
                $tenant,
                "⏱ رسید به‌صورت خودکار تأیید شد\n━━━━━━━━━━━━━━\n"
                .'🧾 پرداخت #'.$payment->id.' · '.number_format((int) $payment->amount)." تومان\n"
                .'⏳ '.Num::persian((string) $settings['delay'])." دقیقه گذشت و ادمینی تصمیم نگرفت.\n"
                .'🗓 '.Jalali::dateTime(now())."\n\n"
                .'اگر درست نبود، از پروندهٔ مشتری یا «↩️ بازپرداخت» اقدام کنید.',
                InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('👤 پروندهٔ مشتری', callback_data: 'auser:'.(int) $order?->bot_user_id)),
                stream: 'orders',
                scope: 'finance',
            );
        } catch (Throwable $e) {
            report($e);
        }

        return true;
    }
}
