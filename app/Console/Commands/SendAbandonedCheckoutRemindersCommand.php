<?php

namespace App\Console\Commands;

use App\Models\AbandonedCheckout;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\OrderService;
use App\Support\AbandonedCheckoutSettings;
use App\Support\CopyButton;
use App\Support\NoticeAction;
use App\Support\Num;
use App\Support\OfferCode;
use App\Support\OrderPricing;
use App\Support\TelegramSender;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

class SendAbandonedCheckoutRemindersCommand extends Command
{
    protected $signature = 'bot:abandoned-checkouts';

    protected $description = 'Remind customers about pending orders they never paid for';

    /** Reminders one shop sends in one run — the old page size, now a cap on what is SENT. */
    private const PER_SHOP_PER_RUN = 100;

    /**
     * How far back to look for an abandoned order.
     *
     * Tied to bot:purge's own window rather than a second, longer number. This used to be a flat
     * seven days while purge deletes never-paid pending orders after three — so days four to seven
     * described orders that no longer existed. Reading purge's default keeps the two in step, and if
     * a shop widens its purge window this widens with it.
     */
    private function lookbackDays(): int
    {
        return max(1, (int) (new PurgeCommand)->getDefinition()->getOption('order-days')->getDefault());
    }

    public function handle(): int
    {
        $sent = 0;
        $lookback = $this->lookbackDays();

        Tenant::where('status', 'active')->whereNotNull('bot_token')->chunkById(50, function ($tenants) use (&$sent, $lookback) {
            foreach ($tenants as $tenant) {
                // A reseller bot whose seller is suspended is suspended too; its own row still reads active.
                if (! $tenant->isOperational()) {
                    continue;
                }
                $settings = AbandonedCheckoutSettings::policyFor($tenant);
                if (! $settings['enabled'] || ! $tenant->switch('bot', true) || ! $tenant->switch('sales', true)) {
                    continue;
                }

                // RENEWALS ARE INCLUDED. This filtered on `type = new`, which excluded the single
                // most convertible order there is: a customer who opened a renewal invoice for a
                // service they are already using, and did not finish paying. They have no shopping
                // left to do — they need one nudge, and they were the one group that never got one.
                //
                // `amount > 0` excludes free orders — a trial is `type = new` with `meta.trial`, so
                // it was a candidate before this too, and chasing it meant offering a percentage off
                // nothing. Filtering on the amount rather than on the trial flag also covers any
                // other zero-price order without depending on a JSON path.
                //
                // Top-ups (`type = topup`) stay out: BILLABLE_TYPES is new+renew, and a discount on
                // "put money in your own wallet" does not mean anything.
                $orders = Order::where('tenant_id', $tenant->id)
                    ->whereIn('type', OrderService::BILLABLE_TYPES)
                    ->where('status', 'pending')
                    ->where('amount', '>', 0)
                    ->where('created_at', '<=', now()->subMinutes($settings['delay_minutes']))
                    ->where('created_at', '>=', now()->subDays($lookback))
                    ->whereDoesntHave('payments', fn ($q) => $q->where('status', 'confirmed'))
                    // Not abandoned at all: the customer paid by card and the receipt (or a txid) is
                    // waiting for the shop. This keeps the ORDER itself out — and its hybrid half, whose receipt sits on
                    // the top-up order the checkout created (the same rule bot:purge keeps).
                    ->whereDoesntHave('payments', fn ($q) => $q->awaitingReview())
                    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('orders as topup')
                        ->whereColumn('topup.id', 'orders.meta->hybrid_topup_order')
                        ->where('topup.status', 'pending'))
                    // Nor a cart the customer bought on a LATER invoice: two invoices opened, the newer
                    // one paid — the older is history, and «خریدت را تمام نکردی» about it is wrong.
                    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('orders as later')
                        ->whereColumn('later.bot_user_id', 'orders.bot_user_id')
                        ->whereColumn('later.id', '>', 'orders.id')
                        ->whereIn('later.type', OrderService::BILLABLE_TYPES)
                        ->whereIn('later.status', ['paid', 'provisioning', 'active']))
                    ->with('botUser')
                    // Every candidate, newest first — not «the newest 100». A cart whose reminders are
                    // spent, dismissed or recovered stays `pending` for the whole look-back, and as a
                    // page of 100 those filled it in a busy shop (over a hundred invoices a day),
                    // so older carts and every second and third reminder never came round.
                    ->lazyByIdDesc(200);

                // One recovery conversation per customer, about their NEWEST abandoned order: the most
                // recent cart is their current intent, and chasing all three of a customer's abandoned
                // orders is spam, not recovery. A cart abandoned later gets its own AbandonedCheckout
                // row (keyed on order_id) and so a fresh budget.
                $seen = [];
                $sentHere = 0;

                foreach ($orders as $order) {
                    if ($sentHere >= self::PER_SHOP_PER_RUN) {
                        break;
                    }
                    if (isset($seen[$order->bot_user_id])) {
                        continue;
                    }
                    $seen[$order->bot_user_id] = true;
                    if (! $order->botUser || $order->botUser->is_banned) {
                        continue;
                    }
                    $previousRemindedAt = null;
                    $claimed = DB::transaction(function () use ($tenant, $order, $settings, &$previousRemindedAt): ?AbandonedCheckout {
                        $record = AbandonedCheckout::firstOrCreate(
                            ['order_id' => $order->id],
                            ['tenant_id' => $tenant->id, 'bot_user_id' => $order->bot_user_id],
                        );
                        $record = AbandonedCheckout::whereKey($record->id)->lockForUpdate()->first();
                        if (! $record || $record->dismissed_at || $record->recovered_at || $record->reminders_sent >= $settings['max_reminders']) {
                            return null;
                        }
                        if ($record->last_reminded_at && $record->last_reminded_at->gt(now()->subMinutes($settings['delay_minutes']))) {
                            return null;
                        }

                        $previousRemindedAt = $record->last_reminded_at;
                        $record->increment('reminders_sent');
                        $record->update(['last_reminded_at' => now()]);

                        return $record;
                    });
                    if (! $claimed) {
                        continue;
                    }

                    // The invoice's total was frozen when it was drawn; a seller who raised the
                    // plan's price since saw this reminder quote the old one, and the button under
                    // it charge it. Re-quoted first, so the figure here is the figure paid.
                    $repriced = OrderPricing::followCatalogue($order);

                    // Escalating incentive: reminder 1 is a plain nudge, later ones carry a
                    // single-use code. The buyer already chose a plan, so a small push here
                    // converts far better than the same message repeated.
                    $percent = AbandonedCheckoutSettings::percentForReminder($settings, (int) $claimed->reminders_sent);
                    // Per buyer: the previous buyer's code must never be the one deleted below.
                    $code = null;
                    $offer = '';
                    $copy = null;
                    if ($percent !== null) {
                        try {
                            $code = OfferCode::issuePercent($tenant, 'CART', $percent, $settings['code_ttl_days'], for: $order->botUser);
                            $offer = "\n\n🎟 کد تخفیف ویژه: {$code->code}"
                                ."\n💸 میزان تخفیف: ".Num::persian((string) $percent).'٪'
                                ."\n⏳ اعتبار: ".Num::persian((string) $settings['code_ttl_days']).' روز';
                            // One tap to copy: a code the buyer has to retype is a code they abandon.
                            $copy = CopyButton::code($code->code);
                        } catch (Throwable $e) {
                            report($e); // still send the plain reminder rather than nothing
                        }
                    }

                    $kb = InlineKeyboardMarkup::make();
                    CopyButton::addTo($kb, $copy);
                    // «ادامه پرداخت» is the button this reminder exists to get tapped, and it opened
                    // the payment screen with editMessageText — ON this message, over the code it had
                    // just offered. The customer came back for the discount, did the one thing asked
                    // of them, and watched it disappear on the way to the invoice it was for.
                    $kb->addRow(NoticeAction::button('✅ ادامه پرداخت', "orderback:{$order->id}"))
                        ->addRow(InlineKeyboardButton::make('❌ دیگر یادآوری نکن', callback_data: "abstop:{$order->id}"));

                    $outcome = TelegramSender::toTenantChat(
                        $tenant,
                        $order->botUser->telegram_id,
                        fn ($bot) => $bot->sendMessage(
                            chat_id: (int) $order->botUser->telegram_id,
                            text: "🛒 یادآوری خرید\n━━━━━━━━━━━━━━\n{$settings['message']}\n\nمبلغ سفارش: "
                                .number_format((int) $order->amount).' تومان'
                                .($repriced ? "\n⚠️ قیمت این پلن تغییر کرده و مبلغ به‌روز شد." : '').$offer,
                            reply_markup: $kb,
                        ),
                    );

                    // A code nobody received is deleted: the retry mints its own, and they piled up one per
                    // five-minute attempt.
                    if ($outcome !== 'sent' && $code !== null) {
                        $code->delete();
                    }
                    if ($outcome === 'failed') {
                        // Hand the reminder slot back so the next sweep retries this buyer without
                        // losing when any earlier reminder went out.
                        $claimed->decrement('reminders_sent');
                        $claimed->update(['last_reminded_at' => $previousRemindedAt]);
                    }
                    $sent += $outcome === 'sent' ? 1 : 0;
                    $sentHere += $outcome === 'sent' ? 1 : 0;
                }
            }
        });

        $this->info("Abandoned checkout reminders sent: {$sent}.");

        return self::SUCCESS;
    }
}
