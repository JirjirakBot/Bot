<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Exceptions\InsufficientWalletBalanceException;
use App\Exceptions\WalletException;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use App\Support\BotText;
use App\Support\CopyButton;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\Pager;
use App\Support\PaymentKeyboard;
use App\Support\PhoneGate;
use App\Support\TransferLimits;
use App\Support\Ui;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * The customer's own balance: what is in it, where it came from, and how to add to it.
 *
 * A wallet is the rail a shop most wants people on — it settles instantly, needs no review, and turns
 * the next purchase into one tap. Everything here exists to make topping it up easier than paying at
 * checkout.
 *
 * ── Transfers name a person, and the person is confirmed before the money moves ─────────────
 *
 * Sending credit to another customer asks for a @username, resolves it to an actual account in THIS
 * shop, and shows the resolved name back before the transfer executes. A transfer keyed on a typed
 * identifier with no confirmation step is money sent to a stranger with no way back, and unlike a
 * failed payment there is nobody to appeal to.
 */
class WalletScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireEntry($context, 'menu:wallet')) {
            return;
        }
        $user = $context->user();

        // «🔄 انتقال موجودی» only while the shop allows transfers (TransferLimits::enabled).
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('💳 شارژ کیف پول', callback_data: 'wallet:topup'))
            ->addRow(...array_filter([
                InlineKeyboardButton::make('🎁 ثبت کد هدیه', callback_data: 'wallet:gift'),
                TransferLimits::enabled($context->tenant) ? InlineKeyboardButton::make('🔄 انتقال موجودی', callback_data: 'wallet:transfer') : null,
            ]));

        // The customer's own numeric id, on the screen whose two transfer features are the reason
        // anybody needs it. «انتقال موجودی» asks the SENDER for the recipient's numeric id, and
        // handing a service to somebody else asks the same — so every transfer needed a number that
        // appeared nowhere in the bot. Both people would go and look it up in a third-party
        // «what is my Telegram id» bot, which is a strange thing to make a paying customer do.
        //
        // Appended rather than folded into wallet_intro: that text is tenant-editable, and a shop
        // that has customised theirs would never see a new placeholder added to the default.
        CopyButton::addTo($kb, CopyButton::for('📋 کپی آیدی عددی', (string) $user->telegram_id));

        $kb->addRow(InlineKeyboardButton::make('📜 تاریخچه تراکنش‌ها', callback_data: 'wallet:history'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:main'));

        $walletText = BotText::get($context->tenant, 'wallet_intro', ['balance' => number_format($user->wallet_balance)])
            ."\n\n".Ui::field('🆔', 'آیدی عددی شما', '<code>'.$user->telegram_id.'</code>')
            ."\nبرای دریافت موجودی یا سرویس از کسی، این عدد را برایش بفرستید.";

        $context->bot->editMessageText(text: $walletText, reply_markup: $kb, parse_mode: 'HTML');
        $context->bot->answerCallbackQuery();
    }

    /**
     * Human label for a ledger row's type — the customer's "what was this?" column.
     *
     * Delegated so the admin's view of a customer's ledger names each row identically.
     */
    private function typeLabel(string $type): string
    {
        return WalletTransaction::typeLabel($type);
    }

    /**
     * The customer's own wallet ledger (📜 تاریخچه تراکنش‌ها).
     *
     * Every debit already DMs them «➖ از کیف پول شما کسر شد», and the mini-app has served a paged
     * ledger for a while — but the bot showed only a balance, so a customer who does not use the
     * mini-app could see that money had moved and had no way to review WHERE. Same rows, same
     * paging, in the surface most of them actually use.
     */
    public function history(BotContext $context, int $page = 0): void
    {
        if (! $this->requireEntry($context, 'wallet:history')) {
            return;
        }
        $user = $context->user();

        $query = WalletTransaction::where('bot_user_id', $user->id);
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $rows = $query->latest('id')->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $lines = ['📜 تاریخچه تراکنش‌های کیف پول', '━━━━━━━━━━━━━━'];
        if ($rows->isEmpty()) {
            $lines[] = 'هنوز تراکنشی ثبت نشده است.';
        } else {
            foreach ($rows as $t) {
                $amount = (int) $t->amount;
                // Sign carries the meaning, so lead with it rather than burying it in the label.
                $lines[] = ($amount >= 0 ? '➕ ' : '➖ ').number_format(abs($amount)).' تومان'
                    .' · '.$this->typeLabel((string) $t->type);
                $lines[] = '   🗓 '.Jalali::dateTime($t->created_at)
                    .' · 👛 '.number_format((int) $t->balance_after).' تومان';
            }
            $lines[] = '';
            $lines[] = '👛 موجودی فعلی: '.number_format((int) $user->wallet_balance).' تومان';
        }
        if (($nav = Pager::label($total, $page)) !== '' && $total > Pager::PER_PAGE) {
            $lines[] = '';
            $lines[] = "📄 {$nav}";
        }

        $kb = InlineKeyboardMarkup::make();
        Pager::addNav($kb, $total, $page, fn (int $p) => "whpage:{$p}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:wallet'));

        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function transfer(BotContext $context): void
    {
        if (! $this->requireEntry($context, 'menu:wallet')) {
            return;
        }
        // A button drawn before the shop switched transfers off still answers — with why, not a wizard.
        if (! TransferLimits::enabled($context->tenant)) {
            $context->bot->answerCallbackQuery(text: TransferLimits::OFF_TEXT, show_alert: true);

            return;
        }
        $user = $context->user();
        if ($user->wallet_balance <= 0) {
            $context->bot->answerCallbackQuery(text: 'موجودی کیف پول شما برای انتقال کافی نیست.', show_alert: true);

            return;
        }
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => 'transferto'])]);
        $transferText = BotText::get($context->tenant, 'transfer_prompt');
        $context->bot->editMessageText(text: $transferText, reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    public function saveRecipient(BotContext $context, BotUser $user, string $text): void
    {
        if ($this->transfersClosed($context, $user)) {
            return;
        }
        $telegramId = Num::whole($text);
        $recipient = $telegramId !== null && $telegramId > 0
            ? BotUser::where('tenant_id', $context->tenant->id)->where('telegram_id', $telegramId)->first()
            : null;

        if (! $recipient) {
            $this->wizard->arm($user, 'transferto');
            $context->bot->sendMessage(text: 'کاربری با این آیدی در ربات یافت نشد. آیدی صحیح را دوباره بفرستید:', reply_markup: $this->stepKeyboard($user));

            return;
        }
        if ($recipient->id === $user->id) {
            $this->wizard->arm($user, 'transferto');
            $context->bot->sendMessage(text: '❌ انتقال به کیف پول خودتان امکان‌پذیر نیست. شناسهٔ گیرندهٔ دیگری را ارسال کنید:', reply_markup: $this->stepKeyboard($user));

            return;
        }

        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => "transferamt:{$recipient->id}"])]);
        $context->bot->sendMessage(
            text: 'گیرنده: '.($recipient->first_name ?? $recipient->telegram_id)."\nمبلغ انتقال (تومان) را بفرستید.\nموجودی شما: ".number_format($user->wallet_balance).' تومان',
            reply_markup: $this->cancelRow(false),
        );
    }

    /**
     * A wizard step armed before the shop switched transfers off: the step and any pending preview are
     * dropped, and the customer is told why instead of being walked to a confirm that will be refused.
     */
    private function transfersClosed(BotContext $context, BotUser $user): bool
    {
        if (TransferLimits::enabled($context->tenant)) {
            return false;
        }
        $meta = $user->meta ?? [];
        unset($meta['awaiting'], $meta['pending_transfer']);
        $user->update(['meta' => $meta]);
        $context->bot->sendMessage(text: TransferLimits::OFF_TEXT, reply_markup: $this->backTo('menu:wallet'));

        return true;
    }

    /**
     * The typed amount — shown back for confirmation rather than sent.
     *
     * A transfer is the only movement in this bot that a customer cannot undo, cannot dispute and
     * cannot get support to reverse: the money is in another customer's wallet, and it is theirs.
     * Every other irreversible thing in the bot asks twice — deleting a service, rotating a link,
     * closing a ticket — and this asked once, on a screen where the recipient was a nine-digit
     * number typed from memory.
     *
     * So the last screen before the money moves states the three facts somebody would check: who is
     * being paid (by NAME, resolved from that number), how much, and what will be left. Nothing is
     * re-typed to get here — the confirm carries the same figures the preview showed.
     */
    public function execute(BotContext $context, BotUser $user, string $payload, string $text): void
    {
        if ($this->transfersClosed($context, $user)) {
            return;
        }
        $recipient = BotUser::where('tenant_id', $context->tenant->id)->find((int) $payload);
        if (! $recipient) {
            $context->bot->sendMessage(text: '❌ گیرنده یافت نشد. لطفاً انتقال را دوباره آغاز کنید.', reply_markup: $this->backTo('menu:wallet'));

            return;
        }

        $amount = $this->transferAmount($text);

        // Refused here rather than at the confirm, so a figure that can never work is corrected while
        // the customer is still typing. The reasons are stated apart because they are different
        // mistakes: «۵۰ هزار» is not a number, and 500,000 out of 100,000 is not a shortfall the
        // customer can fix by tapping confirm.
        $refusal = match (true) {
            $amount <= 0 => '❌ مبلغ نامعتبر است. فقط عدد بفرستید (مثلاً 50000):',
            $amount > (int) $user->wallet_balance => '❌ موجودی شما '.Ui::toman((int) $user->wallet_balance)
                .' است و کمتر از این مبلغ. مبلغ کمتری بفرستید:',
            default => null,
        };
        if ($refusal !== null) {
            $this->reask($context, $user, "transferamt:{$recipient->id}", $refusal);

            return;
        }

        // The step stays ARMED behind the confirmation. The expected next move is a tap, but the
        // other thing somebody does when they look at «۳۰۰٬۰۰۰» and think «no, 30,000» is type the
        // right number — and with the step cleared that correction fell through to «/start را بزنید»
        // and lost them the wizard. Typing again simply re-previews; the confirm carries its own
        // amount and is re-checked, so an older preview cannot be tapped into the newer one.
        //
        // `pending_transfer` is the single-use ticket the confirm spends: only the LATEST preview
        // holds one, and confirmTransfer() consumes it under a row lock before any money moves.
        $user->update(['meta' => array_merge($user->meta ?? [], [
            'awaiting' => "transferamt:{$recipient->id}",
            'pending_transfer' => ['to' => $recipient->id, 'amount' => $amount],
        ])]);

        $context->bot->sendMessage(
            text: Ui::screen('🔄 تأیید انتقال موجودی',
                Ui::field('👤', 'گیرنده', e($this->personLabel($recipient))),
                Ui::field('🆔', 'آیدی گیرنده', (string) $recipient->telegram_id),
                Ui::field('💸', 'مبلغ', Ui::toman($amount)),
                Ui::field('👛', 'موجودی شما پس از انتقال', Ui::toman((int) $user->wallet_balance - $amount)),
                '',
                '⚠️ انتقال پس از تأیید برگشت‌پذیر نیست. آیدی گیرنده را یک بار دیگر ببینید.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ تأیید و انتقال', callback_data: "wtok:{$recipient->id}:{$amount}", style: Ui::CONFIRM))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'menu:wallet')),
            parse_mode: 'HTML',
        );
    }

    /**
     * The confirmed transfer.
     *
     * Everything the preview checked is checked again. That screen sits in the customer's chat for
     * as long as the chat exists, and in between they can spend the balance elsewhere, the recipient
     * can be deleted, or the same button can simply be tapped twice — which without the balance
     * re-check would be two transfers from one confirmation.
     */
    public function confirmTransfer(BotContext $context, int $recipientId, int $amount): void
    {
        if (! $this->requireEntry($context, 'menu:wallet')) {
            return;
        }
        if (! TransferLimits::enabled($context->tenant)) {
            $context->bot->answerCallbackQuery(text: TransferLimits::OFF_TEXT, show_alert: true);

            return;
        }
        $user = $context->user();
        $recipient = BotUser::where('tenant_id', $context->tenant->id)->find($recipientId);

        if (! $recipient || $recipient->id === $user->id) {
            $context->bot->answerCallbackQuery(text: 'گیرنده دیگر در دسترس نیست. انتقال را دوباره آغاز کنید.', show_alert: true);

            return;
        }

        if ($amount <= 0 || $amount > (int) $user->wallet_balance) {
            $context->bot->answerCallbackQuery(
                text: 'موجودی شما تغییر کرده و برای این انتقال کافی نیست. موجودی فعلی: '.Ui::toman((int) $user->wallet_balance),
                show_alert: true,
            );

            return;
        }

        // The balance check above cannot stop a second tap of a PARTIAL transfer — 30,000 out of
        // 100,000 passes it twice — so the preview's ticket is spent first, atomically, and a tap
        // that finds it already spent (or replaced by a newer preview) moves nothing.
        if (! $this->claimPendingTransfer($user, $recipient->id, $amount)) {
            $context->bot->answerCallbackQuery(text: 'این تأیید دیگر معتبر نیست. انتقال را دوباره آغاز کنید.', show_alert: true);

            return;
        }

        try {
            // WalletService::transfer notifies the recipient itself, so every surface (bot +
            // mini-app) tells them — nothing to send here beyond the sender's confirmation.
            app(WalletService::class)->transfer($user, $recipient, $amount);
        } catch (InsufficientWalletBalanceException) {
            $context->bot->answerCallbackQuery(
                text: 'موجودی شما برای این انتقال کافی نیست. موجودی فعلی: '.Ui::toman((int) $user->fresh()->wallet_balance),
                show_alert: true,
            );

            return;
        } catch (WalletException $e) {
            $context->bot->answerCallbackQuery(text: 'انتقال انجام نشد: '.$e->getMessage(), show_alert: true);

            return;
        } catch (Throwable $e) {
            // A fault, not a refusal: its message is SQL, and the customer is owed a sentence.
            report($e);
            $context->bot->answerCallbackQuery(text: 'انتقال انجام نشد. لطفاً کمی بعد دوباره تلاش کنید.', show_alert: true);

            return;
        }

        $context->bot->answerCallbackQuery(text: 'انتقال انجام شد ✅');
        $context->bot->editMessageText(
            text: Ui::screen('✅ انتقال انجام شد',
                Ui::field('👤', 'گیرنده', e($this->personLabel($recipient))),
                Ui::field('💸', 'مبلغ انتقال', Ui::toman($amount)),
                Ui::field('👛', 'موجودی جدید شما', Ui::toman((int) $user->fresh()->wallet_balance)),
            ),
            reply_markup: $this->backTo('menu:wallet'),
            parse_mode: 'HTML',
        );
    }

    /**
     * Spend the latest preview's single-use ticket, if it matches this confirm.
     *
     * Under the sender's row lock, so two taps racing each other cannot both find it. Spending it
     * also closes the step: the step was left armed so a retyped amount could replace the preview,
     * and once the confirm is spent there is nothing left for a typed number to mean — leaving it
     * armed would swallow the customer's next ordinary message as an amount.
     */
    private function claimPendingTransfer(BotUser $user, int $recipientId, int $amount): bool
    {
        return DB::transaction(function () use ($user, $recipientId, $amount): bool {
            $locked = BotUser::whereKey($user->id)->lockForUpdate()->first();
            $meta = $locked?->meta ?? [];
            $pending = $meta['pending_transfer'] ?? null;

            if (! is_array($pending) || (int) ($pending['to'] ?? 0) !== $recipientId || (int) ($pending['amount'] ?? 0) !== $amount) {
                return false;
            }

            unset($meta['pending_transfer']);
            $meta['awaiting'] = null;
            $locked->update(['meta' => $meta]);

            return true;
        });
    }

    /** «۵۰٬۰۰۰» / «50,000» / «۵۰ هزار» → 50000, 50000, 0. */
    private function transferAmount(string $text): int
    {
        $normalized = str_replace([',', '٬', ' '], '', Num::normalize(trim($text)));

        return ctype_digit($normalized) ? (int) $normalized : 0;
    }

    /** A recipient as a person: the name they gave Telegram, their @handle, or the bare id. */
    private function personLabel(BotUser $user): string
    {
        $name = trim((string) ($user->first_name ?? ''));
        $handle = trim((string) ($user->username ?? ''));

        return match (true) {
            $name !== '' && $handle !== '' => $name.' (@'.$handle.')',
            $name !== '' => $name,
            $handle !== '' => '@'.$handle,
            default => (string) $user->telegram_id,
        };
    }

    /** The preset amounts, and the escape hatch for everything they do not cover. */
    public const PRESETS = [50000, 100000, 200000, 500000, 1000000];

    /** What a top-up may be. Below the floor is not worth a receipt; above the ceiling is a typo. */
    public const MIN = 10000;

    public const MAX = 50000000;

    public function topUp(BotContext $context): void
    {
        if (! $this->requireEntry($context, 'wallet:topup') || ! $this->phoneForTopUp($context)) {
            return;
        }
        $context->bot->editMessageText(
            text: BotText::get($context->tenant, 'topup_amount'),
            reply_markup: $this->amountKeyboard('menu:wallet'),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Five round numbers and «any other amount».
     *
     * The presets are a convenience, not the offer: a customer topping up to cover one specific
     * invoice — 247,000 for a plan plus its location surcharge — had to pick 500,000 and leave the
     * difference sitting in a wallet they may never spend. Every other amount field in this bot has a
     * «دلخواه» twin; this one did not.
     */
    private function amountKeyboard(string $back): InlineKeyboardMarkup
    {
        $kb = InlineKeyboardMarkup::make();
        foreach (array_chunk(self::PRESETS, 2) as $chunk) {
            $kb->addRow(...array_map(
                fn (int $a) => InlineKeyboardButton::make(number_format($a).' تومان', callback_data: "wallet:charge:{$a}"),
                $chunk,
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('✏️ مبلغ دلخواه', callback_data: 'wallet:chargecustom', style: Ui::PRIMARY));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: $back));

        return $kb;
    }

    /** «مبلغ دلخواه» — ask for a figure instead of offering five. */
    public function askAmount(BotContext $context): void
    {
        if (! $this->requireEntry($context, 'wallet:topup') || ! $this->phoneForTopUp($context)) {
            return;
        }
        $user = $context->user();
        $this->wizard->arm($user, 'topupamount');

        $context->bot->editMessageText(
            text: Ui::screen(
                '✏️ مبلغ دلخواه شارژ',
                'مبلغی که می‌خواهید کیف پولتان شارژ شود را به تومان بفرستید.',
                '',
                Ui::field('▫️', 'کمترین مبلغ', Ui::toman(self::MIN)),
                Ui::field('▫️', 'بیشترین مبلغ', Ui::toman(self::MAX)),
            ),
            reply_markup: $this->stepKeyboard($user),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The typed figure. A number that is not one is re-asked rather than read as zero.
     *
     * `Num::intOrNull` is the difference between «۵۰ هزار» and «50000»: the first contains no parsable
     * amount at all, and casting it would produce a 0-toman top-up order — an invoice for nothing,
     * with a payment button under it.
     */
    public function saveAmount(BotContext $context, BotUser $user, string $text): void
    {
        $amount = Num::intOrNull($text);

        if ($amount === null || $amount < self::MIN || $amount > self::MAX) {
            $this->reask($context, $user, 'topupamount', '❌ مبلغ نامعتبر است. یک عدد بین '
                .Ui::toman(self::MIN).' و '.Ui::toman(self::MAX).' بفرستید:');

            return;
        }

        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => null])]);
        $this->startTopUp($context, $amount, edit: false);
    }

    public function charge(BotContext $context, int $amount): void
    {
        if (! $this->requireEntry($context, 'wallet:topup') || ! $this->phoneForTopUp($context)) {
            return;
        }
        if ($amount < self::MIN || $amount > self::MAX) {
            $context->bot->answerCallbackQuery(text: 'مبلغ نامعتبر است.', show_alert: true);

            return;
        }

        $this->startTopUp($context, $amount, edit: true);
        $context->bot->answerCallbackQuery();
    }

    /**
     * One pending top-up order and its payment rails, however the amount was arrived at.
     *
     * The SAME order on every tap of the same figure — the rule the hybrid top-up already follows.
     * Minting a fresh one each time meant a customer comparing rails, or coming back to a screen
     * they left open, left a trail of identical pending orders behind them: noise in the shop's
     * order list and in the reports. Only a
     * PENDING order of the same amount is reused, so a top-up already paid is never reopened, and
     * only a recent one, so «۵۰٬۰۰۰ again next week» is a new purchase rather than a resurrected
     * invoice.
     */
    /** «📱 احراز شماره» → شارژ کیف پول: asked at every step of a top-up, so an old button cannot skip it. */
    private function phoneForTopUp(BotContext $context): bool
    {
        return PhoneGate::passes($context->bot, $context->tenant, $context->user(), 'topup');
    }

    private function startTopUp(BotContext $context, int $amount, bool $edit): void
    {
        if (! $this->phoneForTopUp($context)) {
            return;
        }
        $user = $context->user();

        $order = Order::where('tenant_id', $context->tenant->id)
            ->where('bot_user_id', $user->id)
            ->where('type', 'topup')
            ->where('status', 'pending')
            ->where('amount', $amount)
            ->where('meta->wallet_topup', true)
            ->whereNull('meta->then_pay_order')   // never adopt a hybrid's own top-up
            ->whereNull('meta->reseller_credit')  // …nor a reseller's credit top-up
            // …nor one whose receipt (or TXID) is with a reviewer: that order is about to be settled
            // by the transfer already made, and a second transfer filed on it would find nothing
            // left to pay once the first is approved — the customer's money, gone from the books.
            ->whereDoesntHave('payments', fn ($q) => $q->awaitingReview())
            ->where('created_at', '>=', now()->subHours(6))
            ->latest('id')
            ->first()
            ?? Order::create([
                'tenant_id' => $context->tenant->id,
                'bot_user_id' => $user->id,
                'plan_id' => null,
                'type' => 'topup',
                'status' => 'pending',
                'amount' => $amount,
                'currency' => $context->tenant->currency ?? 'IRT',
                'meta' => ['wallet_topup' => true],
            ]);

        $text = '💳 شارژ کیف پول به مبلغ '.number_format($amount)." تومان\n\nروش پرداخت را انتخاب کنید. اگر این مبلغ مشمول کش‌بک باشد، مقدار هدیه کنار همان روش نمایش داده می‌شود:";
        $keyboard = PaymentKeyboard::forOrder($context->tenant, $order->id, 'wallet:topup');

        $edit
            ? $context->bot->editMessageText(text: $text, reply_markup: $keyboard)
            : $context->bot->sendMessage(text: $text, reply_markup: $keyboard);
    }

    /**
     * The invoice for an amount carried in by the mini app's hand-off (?start=topup_<amount>).
     *
     * An amount outside the wallet's own range, or a shop that cannot be paid at all, falls back to
     * the plain top-up menu. The invoice drawn here shows every rail with its own range, exactly as
     * a typed amount would — nothing is trusted from the link but the figure.
     */
    public function topUpFor(BotContext $context, int $amount): void
    {
        if ($amount < self::MIN || $amount > self::MAX) {
            $this->topUpMenu($context);

            return;
        }
        if (! PaymentKeyboard::anyRailAvailable($context->tenant, $context->user())) {
            app(HomeScreen::class)->show($context);

            return;
        }
        $this->startTopUp($context, $amount, edit: false);
    }

    /**
     * Send (not edit) the top-up amount menu — entry point for the mini-app deep link (?start=topup).
     *
     * Gated on «can this shop be paid at all», not on card-to-card specifically. The card switch was
     * standing in for that and is not the same question: a shop selling only through a gateway or a
     * crypto rail had every deep link from its own mini-app land silently on the home screen, with
     * nothing said and a fully working top-up two taps away.
     */
    public function topUpMenu(BotContext $context): void
    {
        if (! PaymentKeyboard::anyRailAvailable($context->tenant, $context->user())) {
            app(HomeScreen::class)->show($context);

            return;
        }
        if (! $this->phoneForTopUp($context)) {
            return;
        }
        $context->bot->sendMessage(
            text: '💳 مبلغ شارژ کیف پول را انتخاب کنید:',
            reply_markup: $this->amountKeyboard('menu:main'),
        );
    }
}
