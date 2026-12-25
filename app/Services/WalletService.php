<?php

namespace App\Services;

use App\Exceptions\InsufficientWalletBalanceException;
use App\Exceptions\WalletBalanceMovedException;
use App\Exceptions\WalletException;
use App\Exceptions\WalletPromisedException;
use App\Jobs\SendCustomerNoticeJob;
use App\Models\BotUser;
use App\Models\WalletTransaction;
use App\Support\CustomerNotice;
use App\Support\MoneyInFlight;
use App\Support\Switches;
use App\Support\TelegramSender;
use App\Support\TransferLimits;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Atomic wallet ledger — every change is a locked, recorded transaction. */
class WalletService
{
    /** A notice's answer when the shop's send budget was full and the message was queued instead. */
    public const QUEUED = 'queued';

    public function credit(BotUser $user, int $amount, string $type, ?string $description = null, ?Model $reference = null): WalletTransaction
    {
        return $this->apply($user, abs($amount), $type, $description, $reference);
    }

    /**
     * @param  bool  $notify  false for a debit the customer must NOT be told about one at a time —
     *                        metered billing charges every sync, and fifty «کسر شد» messages a day
     *                        about a service working normally is the feature reporting itself as a
     *                        fault. Those paths announce the moments that matter instead: the
     *                        balance running low, and the service stopping.
     */
    public function debit(BotUser $user, int $amount, string $type, ?string $description = null, ?Model $reference = null, bool $notify = true): WalletTransaction
    {
        return $this->apply($user, -abs($amount), $type, $description, $reference, $notify);
    }

    /**
     * debit(), refused while a «🧩 پرداخت ترکیبی» is counting on the balance — for the bulk deduction, which nobody
     * looks at customer by customer. Taken anyway, the order the customer is paying for right now no longer settles.
     *
     * @throws WalletPromisedException
     */
    public function debitUnlessPromised(BotUser $user, int $amount, string $type, ?string $description = null): WalletTransaction
    {
        return DB::transaction(function () use ($user, $amount, $type, $description): WalletTransaction {
            $locked = BotUser::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($promised = MoneyInFlight::walletPromise($locked)) {
                throw new WalletPromisedException($promised);
            }

            return $this->debit($locked, $amount, $type, $description, notify: false);
        });
    }

    /**
     * Take back as much of an amount as the wallet still holds, and no more. Returns what was taken.
     *
     * For reversing something the shop GAVE — cashback on an order that is being refunded. debit()
     * is the wrong tool there: it throws on an overdraft, so a customer who has already spent their
     * cashback would abort the refund that is trying to reclaim it, and a customer whose balance
     * merely dipped would take the whole reversal down with them.
     *
     * Never notified: the customer is hearing about the refund itself from the path that called
     * this, and «۵٬۰۰۰ تومان از کیف پول شما کسر شد» arriving beside «مبلغ سفارش برگشت داده شد» reads
     * as the shop taking something back twice. The ledger row carries the explanation.
     */
    public function clawback(BotUser $user, int $amount, string $type, ?string $description = null, ?Model $reference = null): int
    {
        $amount = abs($amount);

        if ($amount === 0) {
            return 0;
        }

        return DB::transaction(function () use ($user, $amount, $type, $description, $reference): int {
            $locked = BotUser::whereKey($user->id)->lockForUpdate()->first();
            $take = min($amount, max(0, (int) ($locked?->wallet_balance ?? 0)));

            if (! $locked || $take === 0) {
                return 0;
            }

            $this->apply($locked, -$take, $type, $description, $reference, notify: false);

            return $take;
        });
    }

    /**
     * Take a wallet to exactly 0, as one ledger row for everything it held. Returns that row, or null
     * when there was nothing to take.
     *
     * An admin's «🗑 صفر کردن کیف پول» (UserAdminScreen::zeroWallet). debit() wants an amount, and the
     * amount on an admin's screen is not necessarily the one in the row by the time they tap — a top-up
     * approved, a metered sync, a purchase. So the balance is read under the row lock, and `$expected`
     * (the figure the admin confirmed) must still be it: taking a different sum from the one they
     * agreed to is not what they agreed to.
     *
     * A balance at or below zero is left alone. Zeroing a negative balance would be a CREDIT —
     * forgiving a debt — which is «💰 تنظیم اعتبار»'s job, in figures the admin typed.
     *
     * A balance a «🧩 پرداخت ترکیبی» is counting on is left alone too, asked under the same lock the
     * hybrid's settlement takes (OrderService::settleFromWallet): zeroed, the approved top-up no longer
     * covers the order and the customer is asked to pay twice — see MoneyInFlight::walletPromise().
     * Here rather than in each caller, so the one-customer button and the bulk run cannot differ.
     *
     * Never notified from here: the admin chooses whether the customer hears about it.
     *
     * @param  array<string, mixed>|null  $meta  on the ledger row — the bulk run's batch id, which the
     *                                           customer's own history must not show as text
     *
     * @throws WalletBalanceMovedException when the balance is no longer `$expected`
     * @throws WalletPromisedException when a hybrid payment is counting on the balance
     */
    public function zero(BotUser $user, string $description, ?int $expected = null, ?array $meta = null): ?WalletTransaction
    {
        return DB::transaction(function () use ($user, $description, $expected, $meta): ?WalletTransaction {
            $locked = BotUser::whereKey($user->id)->lockForUpdate()->first();
            $balance = (int) ($locked?->wallet_balance ?? 0);

            if (! $locked || $balance <= 0) {
                return null;
            }
            if ($expected !== null && $balance !== $expected) {
                throw new WalletBalanceMovedException($balance);
            }
            if ($promised = MoneyInFlight::walletPromise($locked)) {
                throw new WalletPromisedException($promised);
            }

            return $this->apply($locked, -$balance, 'adjustment', $description, null, notify: false, meta: $meta);
        });
    }

    /**
     * Take `$amount` from a wallet — or whatever it holds, if that is less — and never below zero.
     * Returns the ledger row, or null when the wallet had nothing to take.
     *
     * The bulk «➖ کاهش گروهی»'s step: the same amount from every customer, where a smaller wallet loses
     * only what it has and an empty one is left alone. debit() is the wrong tool (it throws on an
     * overdraft) and clawback() writes no batch marker, which is what makes a resumed run skip a
     * customer it already took from.
     *
     * A balance a «🧩 پرداخت ترکیبی» is counting on is left alone, under the same lock and for the same
     * reason as zero(): taking part of it makes the approved top-up short of the order it was paid for.
     *
     * Never notified from here: the run decides whether the customer hears about it.
     *
     * @param  array<string, mixed>|null  $meta  on the ledger row — the run's batch id
     *
     * @throws WalletPromisedException when a hybrid payment is counting on the balance
     */
    public function takeUpTo(BotUser $user, int $amount, string $description, ?array $meta = null): ?WalletTransaction
    {
        $amount = abs($amount);

        return DB::transaction(function () use ($user, $amount, $description, $meta): ?WalletTransaction {
            $locked = BotUser::whereKey($user->id)->lockForUpdate()->first();
            $take = min($amount, (int) ($locked?->wallet_balance ?? 0));

            if (! $locked || $take <= 0) {
                return null;
            }
            if ($promised = MoneyInFlight::walletPromise($locked)) {
                throw new WalletPromisedException($promised);
            }

            return $this->apply($locked, -$take, 'adjustment', $description, null, notify: false, meta: $meta);
        });
    }

    /** Move balance between two users atomically. Throws on invalid amount or overdraft. */
    public function transfer(BotUser $from, BotUser $to, int $amount): void
    {
        if ($amount <= 0) {
            throw new WalletException('مبلغ انتقال نامعتبر است.');
        }
        if ($from->id === $to->id) {
            throw new WalletException('انتقال به کیف پول خودتان ممکن نیست.');
        }

        // Both legs move under one transaction, with the sender's debit notification SUPPRESSED
        // until it commits. apply() normally notifies straight after its own transaction, which is
        // correct standalone — but nested here that inner transaction is only a savepoint, so the
        // message went out while the transfer was still open: if the credit leg then failed, the
        // debit rolled back and the customer had already been told money left their wallet. It also
        // put a Telegram round-trip inside a transaction holding a row lock on the sender.
        $txn = DB::transaction(function () use ($from, $to, $amount) {
            // Both rows locked in canonical id order first so concurrent A→B and B→A transfers cannot deadlock.
            foreach ($from->id < $to->id ? [$from->id, $to->id] : [$to->id, $from->id] as $lockId) {
                BotUser::whereKey($lockId)->lockForUpdate()->firstOrFail();
            }

            $sender = BotUser::whereKey($from->id)->firstOrFail();
            // The day's cap, under the sender's lock so two taps cannot both fit under it.
            if ($sender->tenant && ($why = TransferLimits::refusal($sender->tenant, $sender, $amount))) {
                throw new WalletException($why);
            }

            $debit = $this->apply($from, -$amount, 'adjustment', 'انتقال به کاربر '.$to->telegram_id, null, notify: false, meta: ['transfer_to' => $to->id]);
            $this->apply($to, $amount, 'adjustment', 'دریافت از کاربر '.$from->telegram_id, null, notify: false,
                meta: ['transfer_from' => $from->id]);

            return $debit;
        });

        $this->notifyDebit($from, $amount, (int) $txn->balance_after, 'adjustment');

        // Money arriving unannounced is the one wallet movement a customer can't discover on
        // their own. Sent from here (post-commit) rather than the caller, so BOTH surfaces —
        // the bot's transfer wizard and the mini-app's — tell the recipient.
        $this->notifyCredit($to, $amount, 'دریافت از کاربر دیگر');

        if ($to->tenant) {
            TransferLimits::watchPooling($to->tenant, $to);
        }
    }

    /**
     * @param  bool  $notify  false when the caller owns a surrounding transaction and will notify
     *                        itself after it commits — see transfer().
     * @param  array<string, mixed>|null  $meta
     */
    protected function apply(BotUser $user, int $delta, string $type, ?string $description, ?Model $reference, bool $notify = true, ?array $meta = null): WalletTransaction
    {
        $txn = DB::transaction(function () use ($user, $delta, $type, $description, $reference, $meta) {
            $locked = BotUser::whereKey($user->id)->lockForUpdate()->firstOrFail();

            $balanceAfter = $locked->wallet_balance + $delta;
            if ($balanceAfter < 0) {
                throw new InsufficientWalletBalanceException;
            }
            $locked->forceFill(['wallet_balance' => $balanceAfter])->save();

            return WalletTransaction::create([
                'bot_user_id' => $locked->id,
                'tenant_id' => $locked->tenant_id,
                'amount' => $delta,
                'type' => $type,
                'balance_after' => $balanceAfter,
                'description' => $description,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->getKey(),
                'meta' => $meta,
            ]);
        });

        // A decrease — purchase, transfer-out, admin adjustment — always tells the customer the
        // amount taken and their new balance. Sent AFTER commit so a send failure can't roll back
        // the ledger. Gated by the notify_wallet switch (default on).
        if ($notify && $delta < 0) {
            $this->notifyDebit($user, abs($delta), (int) $txn->balance_after, $type);
        }

        return $txn;
    }

    /**
     * Tell a customer their balance went DOWN. apply() calls this for every debit that does not opt
     * out; public for the caller that opts out to announce it itself and hear how it went — an admin
     * moving money by hand (UserAdminScreen::adjustWallet).
     *
     * @param  bool  $byAdmin  an admin moved it by hand: told whatever the «👛» switch says — see notify()
     * @param  string|null  $reason  the «بابت» line, when the type's own wording would mislead
     * @return string|null null once Telegram took it, otherwise why the customer was not told — see notify()
     */
    public function notifyDebit(BotUser $user, int $amount, int $balanceAfter, string $type, bool $byAdmin = false, ?string $reason = null): ?string
    {
        // An admin's own deduction says so, rather than «انتقال / تعدیل موجودی», which reads as the
        // customer's own transfer.
        $reason ??= match ($type) {
            'purchase' => 'خرید سرویس',
            'metered' => 'مصرف اینترنت',
            'adjustment' => 'انتقال / تعدیل موجودی',
            default => null,
        };

        return $this->notify($user, "➖ از کیف پول شما کسر شد\n━━━━━━━━━━━━━━\n"
            .'💸 مبلغ کسر: '.number_format($amount)." تومان\n"
            .($reason ? "📝 بابت: {$reason}\n" : '')
            .'👛 موجودی جدید: '.number_format($balanceAfter).' تومان', $byAdmin);
    }

    /**
     * Tell a customer their balance went UP. Deliberately not wired into apply(): most credits
     * (cashback, referral, lottery, top-up) already send their own tailored message, so this is
     * called only from the paths that would otherwise be silent.
     *
     * @param  bool  $byAdmin  an admin moved it by hand: told whatever the «👛» switch says — see notify()
     * @return string|null null once Telegram took it, otherwise why the customer was not told — see notify()
     */
    public function notifyCredit(BotUser $user, int $amount, string $reason, bool $byAdmin = false): ?string
    {
        // The row as committed — and the copy in hand if it cannot be read: a notice is never the
        // reason a credit that has already happened reports a failure.
        $balance = (int) (rescue(fn () => $user->fresh()?->wallet_balance, null, false) ?? $user->wallet_balance);

        return $this->notify($user, "➕ به کیف پول شما افزوده شد\n━━━━━━━━━━━━━━\n"
            .'💰 مبلغ: '.number_format(abs($amount))." تومان\n"
            ."📝 بابت: {$reason}\n"
            .'👛 موجودی جدید: '.number_format($balance).' تومان', $byAdmin);
    }

    /**
     * One gate for every wallet notification: a live bot, a reachable user, and the switch on.
     *
     * Returns WHY the customer was not told, in the admin's Persian, or null when Telegram accepted
     * the message. Every path here used to end in a bare `return` or a report(), so an admin who
     * moved a customer's money read «✅ اعتبار به‌روزرسانی شد» and had no way to learn that the
     * customer heard nothing — whether the shop's «👛» switch was off, the customer had blocked the
     * bot, or Telegram refused the send. «پیام شارژ به مشتری نمی‌رسد» arrived as a bug report with no
     * way to tell those apart; the admin now reads the reason under the confirmation.
     *
     * The «👛» switch governs the AUTOMATIC notices only — a transfer between customers, an approved
     * wallet top-up (a purchase paid from the wallet is announced by its own
     * invoice and passes notify:false). A balance an
     * admin changed by hand is always announced (a deliberate rule), the way the mass credit
     * always has been: money moved by a person, with no receipt and no request behind it, is the one
     * movement a customer cannot otherwise account for.
     */
    private function notify(BotUser $user, string $text, bool $byAdmin = false): ?string
    {
        // Never an exception. Every caller has already moved the money: a cache or Telegram fault
        // escaping from here made the panel say «اصلاح موجودی انجام نشد» about a change that had
        // happened — and an operator who retries credits the customer twice.
        try {
            return $this->send($user, $text, $byAdmin);
        } catch (Throwable $e) {
            report($e);

            return 'ارسال پیام ممکن نشد؛ جزئیات در گزارش خطاها ثبت شد.';
        }
    }

    private function send(BotUser $user, string $text, bool $byAdmin): ?string
    {
        $tenant = $user->tenant;
        if (! $tenant?->bot_token || ! $user->telegram_id) {
            return 'این کاربر از راه ربات فروشگاه در دسترس نیست.';
        }
        if ($user->is_banned) {
            return 'کاربر مسدود است.';
        }
        if (! $tenant->switch('bot', true)) {
            return 'ربات خاموش است.';
        }
        if (! $byAdmin && ! $tenant->switch('notify_wallet', true)) {
            return 'کلید «'.Switches::NOTIFY_USER['notify_wallet'].'» در «🔔 اعلان‌ها و هشدارها» خاموش است.';
        }
        // The shop's live bot — not one built from whatever token the row still holds: a reseller bot
        // its reseller deleted may have had that token re-added by another shop (TelegramSender::bot).
        $bot = TelegramSender::bot($tenant);
        if (! $bot) {
            return 'ربات این فروشگاه دیگر فعال نیست.';
        }

        $error = null;
        // Through the sender's gate: the tenant's send budget is shared with broadcasts and the mass
        // credit, a 429 is waited out, and a refusal comes back classified.
        [$outcome, , $why] = TelegramSender::send((string) $tenant->id, function () use ($bot, $user, $text, &$error) {
            try {
                return $bot->sendMessage(text: $text, chat_id: (int) $user->telegram_id);
            } catch (Throwable $e) {
                $error = $e->getMessage();

                throw $e;
            }
        });

        if ($outcome === 'sent') {
            return null;
        }
        if ($why === TelegramSender::GONE_BOT) {
            return 'توکن ربات باطل شده است.';
        }
        if ($error === null) {
            // No slot in the shop's send budget before this request had to answer — a broadcast or
            // a mass credit is using it. Queued, not dropped: the worker can wait for a slot.
            SendCustomerNoticeJob::dispatch((int) $user->id, $text);

            return self::QUEUED;
        }

        // Telegram's own words, read the way ticket replies read them: «blocked» only when it says so,
        // «never started the bot» for the chat that does not exist yet.
        return CustomerNotice::reason($error);
    }
}
