<?php

namespace App\Bot\Screens;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Exceptions\InsufficientWalletBalanceException;
use App\Exceptions\WalletBalanceMovedException;
use App\Exceptions\WalletPromisedException;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Concerns\TenantScope;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use App\Support\AdminNav;
use App\Support\ChannelModeration;
use App\Support\CustomerSearch;
use App\Support\DirectMessages;
use App\Support\Jalali;
use App\Support\JsonFlag;
use App\Support\LinkTrace;
use App\Support\MiniAppBiometric;
use App\Support\MoneyInFlight;
use App\Support\Num;
use App\Support\Pager;
use App\Support\PaymentKeyboard;
use App\Support\RequiredChannels;
use App\Support\Segment;
use App\Support\ServiceView;
use App\Support\TrialPolicy;
use App\Support\TrustedCustomers;
use App\Support\Ui;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * One customer, everything about them, and the four things an operator does next.
 *
 * Credit their wallet, move them to a group, leave a note, message them — plus ban, which is the only
 * one that cannot be undone by doing it again cheaply. This is the screen support lives in, so it
 * leads with the record and puts the actions under it rather than the other way round.
 *
 * ── Finding somebody is the hard part ───────────────────────────────────────────────────────
 *
 * Search takes a Telegram id, a username, a phone number or part of a name, because an operator has
 * whichever of those the customer gave them — usually a screenshot of a chat, sometimes a number off
 * a bank statement. Segments do the rest: the browse lists are the same Support\Segment the
 * broadcasts use, so «customers with no active service» means one thing in this bot.
 *
 * Every action is audited with the admin who did it. Money moving into a wallet on someone's say-so
 * is the one thing here that needs to be answerable afterwards.
 */
class UserAdminScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $total = BotUser::where('tenant_id', $context->tenant->id)->count();
        $active = BotUser::where('tenant_id', $context->tenant->id)->whereHas('accounts', fn ($a) => $a->where('status', 'active'))->count();
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔍 جستجوی کاربر', callback_data: 'ausearch'))
            ->addRow(
                InlineKeyboardButton::make("👥 همه ({$total})", callback_data: 'ausmode:all'),
                InlineKeyboardButton::make("🟢 فعال ({$active})", callback_data: 'ausmode:active'),
            )
            ->addRow(InlineKeyboardButton::make('⚪️ بدون سرویس فعال', callback_data: 'ausmode:noactive'))
            ->addRow(InlineKeyboardButton::make('✉️ پیام مستقیم به کاربر', callback_data: 'audm:users'))
            ->addRow(AdminNav::sectionBack($context->tenant, 'admin:people'));
        $context->bot->editMessageText(
            text: Ui::screen('👤 فهرست مشتریان',
                'یک مشتری را پیدا کنید، یا یکی از دسته‌ها را باز کنید.',
                '',
                'روی هر مشتری بزنید تا سرویس‌ها، کیف پول، گروه و یادداشتش را ببینید.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function list(BotContext $context, string $mode, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        // Was «۲۰ مورد اخیر» — an honest label for a list you could not page, but it meant the
        // 21st customer was unreachable from the admin panel entirely.
        $total = Segment::users($context->tenant, $mode)->count();
        $page = Pager::clamp($page, $total);
        $users = Segment::users($context->tenant, $mode)->latest('id')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($users as $u) {
            $kb->addRow(InlineKeyboardButton::make($this->buttonLabel($u), callback_data: "auser:{$u->id}"));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "ausmodep:{$mode}:{$p}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:users'));

        $label = Segment::label($mode, $context->tenant);
        $context->bot->editMessageText(
            text: $users->isEmpty() ? "کاربری در «{$label}» نیست." : "👤 {$label}\n📄 ".Pager::label($total, $page),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    private function buttonLabel(BotUser $u): string
    {
        $name = trim(($u->first_name ?? '').' '.($u->username ? '@'.$u->username : ''));

        return ($name !== '' ? $name : (string) $u->telegram_id).' · '.number_format($u->wallet_balance).'ت';
    }

    public function search(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = $context->user();
        $this->wizard->arm($u, 'usersearch');
        $context->bot->editMessageText(
            text: Ui::screen('🔍 جستجوی مشتری',
                'یکی از این‌ها را بفرستید:',
                '',
                '• آیدی عددی تلگرام — مثل ۱۲۳۴۵۶۷۸۹',
                '• نام کاربری — با @ یا بدون آن',
                '• شمارهٔ موبایل — ۰۹۱۲…، ۹۸۹۱۲… یا +۹۸۹۱۲…',
                '• بخشی از نام مشتری',
                '• بخشی از یادداشتی که برایش گذاشته‌اید، یا نام یکی از سرویس‌هایش',
                '• لینک اشتراک — حتی لینکی که دیگر کار نمی‌کند (عوض‌شده یا حذف‌شده)',
            ),
            reply_markup: $this->stepKeyboard($u),
        );
        $context->bot->answerCallbackQuery();
    }

    public function runSearch(BotContext $context, BotUser $admin, string $query): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $q = trim(ltrim($query, '@'));

        // Id, phone, name, username, the admin's note, a service name — see CustomerSearch.
        $users = CustomerSearch::query($context->tenant->id, $q)
            ->latest('id')->limit(Pager::PER_PAGE * 3)->get();

        $link = LinkTrace::needle($q);
        if ($link !== null && $users->isEmpty() && $this->traceLink($context, $link, LinkTrace::isUrl($q))) {
            return;
        }

        $kb = InlineKeyboardMarkup::make();
        foreach ($users as $u) {
            $kb->addRow(InlineKeyboardButton::make($this->buttonLabel($u), callback_data: "auser:{$u->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:users'));
        $text = $users->isEmpty() ? "کاربری با «{$q}» یافت نشد." : "🔍 نتایج جستجو برای «{$q}»:";
        // Found only through a link «تعویض لینک» replaced: say so, or the operator opens the customer,
        // sees a live service and still cannot tell the customer why their link is dead.
        if ($link !== null && $users->isNotEmpty() && $this->onlyReplaced($context->tenant->id, $link, $users->modelKeys())) {
            $text = "♻️ این لینک قبلاً با «تعویض لینک» عوض شده و دیگر کار نمی‌کند. لینک جدید در سرویس مشتری است.\n\n".$text;
        }
        $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }

    /**
     * Is `$link` among the links a rotation replaced, and on none of these customers' services now?
     *
     * Asked of the customers the search found, not of the whole shop: whoever holds the link — now or
     * before a rotation — is among them, and a shop-wide pass read every service's meta twice on
     * every name of 12+ letters an operator typed.
     *
     * @param  list<int>  $userIds
     */
    private function onlyReplaced(int $tid, string $link, array $userIds): bool
    {
        $like = LinkTrace::contains($link);
        $pastLinks = (new Account)->getConnection()->getQueryGrammar()->wrap('meta->past_links');
        $accounts = fn () => Account::where('tenant_id', $tid)->whereIn('bot_user_id', $userIds);

        return $accounts()->whereRaw("{$pastLinks} LIKE ? ESCAPE '!'", [$like])->exists()
            && ! $accounts()->where(fn ($a) => $a->whereRaw("subscription_url LIKE ? ESCAPE '!'", [$like])
                ->orWhere('sub_token', $link))->exists();
    }

    /**
     * A link no customer holds: deleted, or never this shop's. The deletion audit has kept the link
     * since LinkTrace existed, so a deleted service answers whose it was, when and by whom; anything
     * else is a link from another shop or one that died before that record began.
     *
     * Only a pasted URL is answered that way: a bare word of 12+ letters is as likely a name, and an
     * unknown name is «not found» (false — the plain answer follows) unless a deletion carried it.
     *
     * A reseller's customer whose service the SHOP removed — by deleting its own panel — is traced
     * too (LinkTrace::PANEL_DELETES): it ran on the shop's server under the sub-bot's tenant, and the
     * shop is who did it and who gets asked. Named by their bot only, no name, balance or button: the
     * customer is the reseller's, and the customer card only opens the shop's own.
     */
    private function traceLink(BotContext $context, string $link, bool $isUrl): bool
    {
        $kb = InlineKeyboardMarkup::make();
        $tenantId = (int) $context->tenant->id;
        $resellerBots = $context->tenant->resellerBots()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $bots = [$tenantId, ...$resellerBots];
        $deletion = LinkTrace::deletion($tenantId, $link, $resellerBots);

        if ($deletion === null && ! $isUrl) {
            return false;
        }
        if ($deletion === null) {
            $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:users'));
            $context->bot->sendMessage(
                text: "🔗 این لینک مال هیچ‌کدام از مشتری‌ها نیست.\n\n"
                    .'یا لینک این فروشگاه نیست، یا مال سرویسی است که پیش از ثبت لینک‌ها حذف یا عوض شده.',
                reply_markup: $kb,
            );

            return true;
        }

        $changes = $deletion->changes ?? [];
        $customer = isset($changes['bot_user_id'])
            ? BotUser::acrossTenants()->whereIn('tenant_id', $bots)->find((int) $changes['bot_user_id'])
            : null;
        $by = LinkTrace::deletedBy((string) ($changes['by'] ?? ''));
        // Every delete a person does from the bot names them — the panel delete included.
        if ($deletion->actor_id && in_array($changes['by'] ?? null, ['admin', 'admin:panel', 'refund'], true)) {
            $by .= " (آیدی {$deletion->actor_id})";
        }
        // Whose bot sold it, when it was not the shop's own.
        $soldBy = (int) ($customer?->tenant_id ?? $deletion->tenant_id);
        $reseller = $soldBy !== $tenantId ? Tenant::find($soldBy) : null;

        if ($customer && ! $reseller) {
            $kb->addRow(InlineKeyboardButton::make('👤 '.$this->buttonLabel($customer), callback_data: "auser:{$customer->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:users'));
        $context->bot->sendMessage(
            text: "🗑 این لینک مال سرویسی است که حذف شده؛ برای همین کار نمی‌کند.\n\n"
                .'📦 سرویس: '.($changes['external_id'] ?? '—')."\n"
                .'📅 زمان حذف: '.Jalali::dateTime($deletion->created_at)."\n"
                ."👤 حذف‌کننده: {$by}"
                .($reseller ? "\n🤝 مشتری ربات نماینده: ".($reseller->bot_username ? '@'.$reseller->bot_username : $reseller->brandName()) : '')
                .($customer || ! isset($changes['bot_user_id']) ? '' : "\n\nحساب این مشتری هم دیگر در ربات نیست."),
            reply_markup: $kb,
        );

        return true;
    }

    /**
     * What the customer's file says about them, as values — the bot draws them as lines and the mini
     * app's staff page as fields, so the two cannot disagree about «how many orders».
     *
     * @return array{accounts: int, activeAccounts: int, orders: int, totalPaid: int, paymentCount: int, paymentSum: int, note: string|null, receiptRejections: int, fraudStrikes: int, lastReceiptReason: string|null, trustedByAdmin: bool, trustedAuto: bool}
     */
    public static function facts(Tenant $tenant, BotUser $u): array
    {
        // Every confirmed payment, wallet loads included: what the customer actually handed over. A
        // purchase paid from the wallet spends what an earlier load already brought, and counting
        // it again showed a customer with 460,000 in as 658,200.
        $payments = Payment::where('tenant_id', $tenant->id)->where('status', 'confirmed')
            ->where('rail', '!=', 'wallet')
            ->whereHas('order', fn ($o) => $o->where('bot_user_id', $u->id));
        $trustedByAdmin = TrustedCustomers::marked($u);

        return [
            'accounts' => Account::where('bot_user_id', $u->id)->count(),
            'activeAccounts' => Account::where('bot_user_id', $u->id)->where('status', 'active')->count(),
            // Purchases that went through — the count used to include every unpaid and cancelled
            // order, so «۱۲ سفارش» beside a sum of two purchases read as a customer who had bought
            // twelve times.
            'orders' => Order::where('bot_user_id', $u->id)->sales()->count(),
            'totalPaid' => (int) Order::where('bot_user_id', $u->id)->sales()->sum('amount'),
            'paymentCount' => (clone $payments)->count(),
            'paymentSum' => (int) (clone $payments)->sum('amount'),
            'note' => $u->meta['admin_note'] ?? null,
            'receiptRejections' => (int) ($u->meta['receipt_rejections'] ?? 0),
            'fraudStrikes' => (int) ($u->meta['receipt_fraud_strikes'] ?? 0),
            'lastReceiptReason' => $u->meta['last_receipt_rejection']['reason'] ?? null,
            'trustedByAdmin' => $trustedByAdmin,
            'trustedAuto' => ! $trustedByAdmin && TrustedCustomers::isTrusted($tenant, $u),
        ];
    }

    public function detail(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->with('group')->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $facts = self::facts($context->tenant, $u);
        $accounts = $facts['accounts'];
        $activeAccounts = $facts['activeAccounts'];
        $orders = $facts['orders'];
        $totalPaid = $facts['totalPaid'];
        $paymentCount = $facts['paymentCount'];
        $paymentSum = $facts['paymentSum'];
        $name = trim(($u->first_name ?? '').' '.($u->username ? '@'.$u->username : '')) ?: '—';
        $note = $facts['note'];
        $receiptRejections = $facts['receiptRejections'];
        $fraudStrikes = $facts['fraudStrikes'];
        $lastReceiptReason = $facts['lastReceiptReason'];

        // «⭐ قابل اعتماد» beside the name, where an operator deciding whether to believe a receipt
        // looks first. «خودکار» when the shop's threshold made them so rather than an admin.
        $trustBadge = match (true) {
            $facts['trustedByAdmin'] => ' ⭐',
            $facts['trustedAuto'] => ' ⭐ (خودکار)',
            default => '',
        };
        $text = "👤 {$name}{$trustBadge}\n━━━━━━━━━━━━━━\n"
            ."🆔 {$u->telegram_id}\n"
            .'📱 '.($u->phone ?? 'ثبت نشده')."\n"
            .'👛 کیف پول: '.number_format($u->wallet_balance)." تومان\n"
            .'👥 گروه: '.($u->group?->name ?? 'ندارد')."\n"
            ."📦 سرویس‌ها: {$activeAccounts} فعال از {$accounts}\n"
            ."🛒 خریدهای موفق: {$orders} · ".number_format($totalPaid)." تومان\n"
            ."💳 پرداخت‌های موفق: {$paymentCount} · ".number_format($paymentSum)." تومان\n"
            .'📅 عضویت: '.Jalali::date($u->created_at)."\n"
            .($receiptRejections > 0 ? "⚠️ رسیدهای ردشده: {$receiptRejections} · موارد مشکوک: {$fraudStrikes}\n" : '')
            .($lastReceiptReason ? "📌 آخرین علت رد: {$lastReceiptReason}\n" : '')
            .($note ? "📝 یادداشت: {$note}\n" : '')
            .($trustBadge !== '' ? '⭐ کاربر قابل اعتماد'.(TrustedCustomers::marked($u) ? '' : ' (بر اساس تعداد خرید)')."\n" : '')
            .(RequiredChannels::exempt($u) ? "📢 معاف از عضویت اجباری در کانال\n" : '')
            .'وضعیت: '.($u->is_banned ? '⛔️ مسدود' : '🟢 فعال');

        $bonus = TrialPolicy::bonus($this->source($context), $u);
        $gwHidden = in_array('gateway', $u->meta['hidden_rails'] ?? [], true);
        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('📦 سرویس‌ها', callback_data: "aussvc:{$u->id}"),
                InlineKeyboardButton::make('💰 تنظیم اعتبار', callback_data: "auswal:{$u->id}"),
            )
            ->addRow(
                InlineKeyboardButton::make('🧾 گردش کیف پول', callback_data: "auswlog:{$u->id}"),
                InlineKeyboardButton::make('🧾 گزارش خرید', callback_data: "ausrep:{$u->id}"),
            );
        // Only with something to take: a button that can only answer «already zero» is noise.
        if ((int) $u->wallet_balance > 0) {
            $kb->addRow(InlineKeyboardButton::make('🗑 صفر کردن کیف پول', callback_data: "auszeroask:{$u->id}"));
        }
        // The lost-phone path: a customer who registered the fingerprint on a phone they no longer have cannot
        // replace it (register() needs the old secret), so an admin clears it here — see MiniAppBiometric::clear().
        if (MiniAppBiometric::registered($u)) {
            $kb->addRow(InlineKeyboardButton::make('🔓 بازنشانی اثر انگشت مینی‌اپ', callback_data: "ausbioask:{$u->id}"));
        }
        $kb
            ->addRow(
                InlineKeyboardButton::make('👥 گروه', callback_data: "ausgrp:{$u->id}"),
                InlineKeyboardButton::make('📝 یادداشت', callback_data: "ausnote:{$u->id}"),
            )
            ->addRow(
                InlineKeyboardButton::make('📈 آمار کامل', callback_data: "ustats:{$u->id}"),
                InlineKeyboardButton::make('✉️ ارسال پیام', callback_data: "ausmsg:{$u->id}"),
            )
            ->addRow(InlineKeyboardButton::make($gwHidden ? '🏦 درگاه: مخفی (نمایش بده)' : '🏦 درگاه: نمایش (مخفی کن)', callback_data: "aushidegw:{$u->id}"))
            ->addRow(InlineKeyboardButton::make(
                TrustedCustomers::marked($u) ? '⭐ قابل اعتماد: بله (لغو)' : '☆ قابل اعتماد: خیر (علامت بزن)',
                callback_data: "austrust:{$u->id}",
            ))
            ->addRow(InlineKeyboardButton::make(
                RequiredChannels::exempt($u) ? '📢 عضویت اجباری: معاف (لازم کن)' : '📢 عضویت اجباری: لازم (معاف کن)',
                callback_data: "ausjoinex:{$u->id}",
            ))
            ->addRow(InlineKeyboardButton::make('🎁 تست اضافه ('.Num::persian((string) $bonus).')', callback_data: "ausbonus:{$u->id}"))
            // A whole service on the house — «🎈 هدیهٔ سرویس», with this customer already chosen.
            ->addRow(InlineKeyboardButton::make('🎈 هدیهٔ سرویس', callback_data: "sgnewfor:{$u->id}"))
            // The state the tap ASKS for rides in the button, so a card drawn before another admin
            // acted cannot flip the person back — see toggleBan().
            ->addRow(InlineKeyboardButton::make($u->is_banned ? '✅ رفع مسدودی' : '⛔️ مسدود کردن', callback_data: "ausbanset:{$u->id}:".($u->is_banned ? '0' : '1')))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:users'));
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * «گردش کیف پول» — every movement in one customer's balance, for the admin looking at it.
     *
     * The ledger has always been written (WalletService records a locked row for every change,
     * admin adjustments included) and the CUSTOMER could read their own. The admin could not: the
     * user screen showed a balance and a «تنظیم اعتبار» button, so the only two questions that
     * actually come up — «why is this number what it is» and «who changed it» — had no answer
     * anywhere in the bot, and the operator went to the database for them.
     *
     * Newest-first with the running balance beside each row, because a dispute is almost always
     * about a specific moment rather than a total, and «۱۲۰٬۰۰۰ ← ۷۰٬۰۰۰ on this date» is what
     * settles it.
     */
    public function walletLog(BotContext $context, int $id, int $page = 0): void
    {
        // requireOwner, matching every other screen in this section — including detail(), the only
        // place this is reachable from. requireAdmin here would have left a reseller redirected away
        // from the customer's page but able to open that same customer's wallet ledger by typing the
        // callback, which is not a leak across shops but is the section's rule half-applied.
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $query = WalletTransaction::where('bot_user_id', $u->id);
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $rows = $query->latest('id')->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $name = trim(($u->first_name ?? '').' '.($u->last_name ?? '')) ?: (string) $u->telegram_id;
        $lines = [
            Ui::field('👤', 'کاربر', e($name)),
            Ui::field('👛', 'موجودی فعلی', Ui::toman((int) $u->wallet_balance)),
            '',
        ];

        if ($rows->isEmpty()) {
            $lines[] = 'هیچ تراکنشی برای این کاربر ثبت نشده است.';
        } else {
            foreach ($rows as $t) {
                $amount = (int) $t->amount;
                // Sign first: it is the only part of the row read at a glance.
                $lines[] = ($amount >= 0 ? '➕ ' : '➖ ').number_format(abs($amount)).' تومان · '
                    .WalletTransaction::typeLabel((string) $t->type);
                $lines[] = '   🗓 '.Jalali::dateTime($t->created_at)
                    .' · 👛 '.number_format((int) $t->balance_after).' تومان';
                // The «why», when there is one — «Admin adjustment», «انتقال به کاربر …».
                if (($description = trim((string) $t->description)) !== '') {
                    $lines[] = '   📝 '.e($description);
                }
            }
        }

        if (($nav = Pager::label($total, $page)) !== '' && $total > Pager::PER_PAGE) {
            $lines[] = '';
            $lines[] = "📄 {$nav}";
        }

        $kb = InlineKeyboardMarkup::make();
        Pager::addNav($kb, $total, $page, fn (int $p) => "auswlogp:{$u->id}:{$p}");
        if ((int) $u->wallet_balance > 0) {
            $kb->addRow(InlineKeyboardButton::make('🗑 صفر کردن کیف پول', callback_data: "auszeroask:{$u->id}"));
        }
        $kb->addRow(
            InlineKeyboardButton::make('💰 تنظیم اعتبار', callback_data: "auswal:{$u->id}"),
            InlineKeyboardButton::make('🔙 بازگشت', callback_data: "auser:{$u->id}"),
        );

        $context->bot->editMessageText(
            text: Ui::screen('🧾 گردش کیف پول', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** Toggle hiding the online gateways (gateway/customgw/crypto) for this specific user. */
    public function toggleHiddenGateways(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        // Every online rail, from the one list that knows them all — see PaymentKeyboard.
        $rails = PaymentKeyboard::ONLINE_RAILS;
        $hidden = $u->meta['hidden_rails'] ?? [];
        if (in_array('gateway', $hidden, true)) {
            $hidden = array_values(array_diff($hidden, $rails));
        } else {
            $hidden = array_values(array_unique([...$hidden, ...$rails]));
        }
        $u->update(['meta' => array_merge($u->meta ?? [], ['hidden_rails' => $hidden])]);
        $context->bot->answerCallbackQuery(text: 'به‌روزرسانی شد ✅');
        $this->detail($context, $id);
    }

    /**
     * «⭐ کاربر قابل اعتماد» — vouch for this customer, or take it back.
     *
     * What it opens is the shop's choice, on «💳 پرداخت‌ها ← ⭐ کاربران قابل اعتماد»: card-to-card
     * and the personal gateways can each be kept for trusted customers. Audited, because it is the
     * operator's word standing in for the gates the shop otherwise applies.
     */
    public function toggleTrusted(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $trusted = ! TrustedCustomers::marked($u);
        TrustedCustomers::mark($u, $trusted);
        AuditLog::record($context->tenant->id, $trusted ? 'user.trusted' : 'user.untrusted', (int) $context->bot->userId(), $u, []);
        $context->bot->answerCallbackQuery(text: $trusted ? '⭐ کاربر قابل اعتماد شد' : 'علامت اعتماد برداشته شد');
        $this->detail($context, $id);
    }

    /**
     * «🔓 بازنشانی اثر انگشت مینی‌اپ» — the confirm step.
     *
     * A customer who changed phone holds no old secret, and MiniAppBiometric::register() refuses a new one without
     * it, so they would be told «biometric_required» for ever. Clearing is the admin's call and not a harmless one:
     * the next fresh session of that customer may register a NEW secret (trust-on-first-use), so the screen says
     * to be sure it is the owner who asked.
     */
    public function askClearBiometric(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if (! MiniAppBiometric::registered($u)) {
            $context->bot->answerCallbackQuery(text: 'برای این کاربر اثر انگشتی ثبت نشده است.', show_alert: true);
            $this->detail($context, $id);

            return;
        }

        $name = trim(($u->first_name ?? '').' '.($u->last_name ?? '')) ?: (string) $u->telegram_id;
        $context->bot->editMessageText(
            text: Ui::screen('🔓 بازنشانی اثر انگشت مینی‌اپ',
                Ui::field('👤', 'کاربر', e($name).' · <code>'.$u->telegram_id.'</code>'),
                '',
                'تأیید قبلی این کاربر پاک می‌شود و در ورود بعدی به مینی‌اپ می‌تواند اثر انگشت تازه‌ای ثبت کند.',
                'فقط وقتی این کار را بکنید که مطمئن هستید خودِ صاحب حساب (مثلاً بعد از عوض‌کردن گوشی) درخواست داده است.',
                '🧾 نام شما در گزارش فعالیت ادمین‌ها می‌ماند.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بازنشانی کن', callback_data: "ausbiodo:{$u->id}"))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "auser:{$u->id}")),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** The confirmed tap: MiniAppBiometric::clear() writes the audit line with this admin's id. */
    public function clearBiometricConfirmed(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $wasRegistered = MiniAppBiometric::registered($u);
        MiniAppBiometric::clear($context->tenant, $u, (int) $context->bot->userId());
        $context->bot->answerCallbackQuery(
            text: $wasRegistered ? '🔓 اثر انگشت بازنشانی شد' : 'برای این کاربر اثر انگشتی ثبت نشده بود.',
            show_alert: ! $wasRegistered,
        );
        $this->detail($context, $id);
    }

    /** «📢 عضویت اجباری» — let this one customer past the shop's forced channel join, or take it back. */
    public function toggleJoinExempt(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $exempt = ! RequiredChannels::exempt($u);
        $u->update(['meta' => array_merge($u->meta ?? [], [RequiredChannels::EXEMPT_KEY => $exempt])]);
        AuditLog::record($context->tenant->id, $exempt ? 'user.join_exempt' : 'user.join_required', (int) $context->bot->userId(), $u, []);
        $context->bot->answerCallbackQuery(text: $exempt ? '📢 از عضویت اجباری معاف شد' : '📢 عضویت اجباری دوباره لازم شد');
        $this->detail($context, $id);
    }

    /**
     * «🎁 تست اضافه» — extra free tests for ONE customer, on top of the shop's per-person cap.
     *
     * «میشه برای یه کاربر تست بیشتر بتونه بگیره؟» The shop-wide cap stays as it is; this adds to it for
     * the person only (TrialPolicy::bonus). +1/+2/+5 add, «صفر کردن» takes the grant back. Each change
     * is audited with the admin who made it.
     */
    public function bonus(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $this->drawBonus($context, $u);
        $context->bot->answerCallbackQuery();
    }

    /** One tap on +1 / +2 / +5 (amount > 0) or «صفر کردن» (amount 0). */
    public function changeBonus(BotContext $context, int $id, int $amount): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if (! in_array($amount, [0, 1, 2, 5], true)) {
            $context->bot->answerCallbackQuery(text: 'مقدار نامعتبر است.', show_alert: true);

            return;
        }
        // Only the shop's own row can hold the grant: this screen is owner-only and reads this
        // tenant's row, and a reseller's bot cannot reach it. TrialPolicy::bonus() still sums the
        // family, so a value written on a sub-bot row by anything else would also count.
        //
        // Re-read under a row lock and written back from that fresh copy. A whole-meta write from
        // the row loaded above raced a trial claim made at the same moment — stamp() writes the
        // trial log into this same column — and the admin's tap could erase the trial just taken.
        //
        // «➕ N» is N more tests from NOW: whatever of the allowance tests already taken past the rule
        // have used up is filled first (TrialPolicy::bonusShortfall), or the grant buys nothing.
        $shortfall = $amount === 0 ? 0 : TrialPolicy::bonusShortfall($this->source($context), $u);
        [$before, $after] = DB::transaction(function () use ($u, $amount, $shortfall): array {
            $locked = BotUser::whereKey($u->id)->lockForUpdate()->first();
            $meta = $locked?->meta ?? [];
            $before = max(0, (int) ($meta['trial_bonus'] ?? 0));
            $after = $amount === 0 ? 0 : min(TrialPolicy::MAX_BONUS, $before + $shortfall + $amount);
            if ($before === $after) {
                return [$before, $after];
            }
            if ($after === 0) {
                unset($meta['trial_bonus']);
            } else {
                $meta['trial_bonus'] = $after;
            }
            $locked?->forceFill(['meta' => $meta])->save();

            return [$before, $after];
        });
        if ($before === $after) {
            $context->bot->answerCallbackQuery(text: $after === 0 ? 'تست اضافه‌ای ثبت نشده است.' : 'به سقف تست اضافه رسیده‌اید.', show_alert: $after !== 0);
            $this->drawBonus($context, $u->fresh());

            return;
        }
        AuditLog::record($context->tenant->id, 'user.trial_bonus', (int) $context->bot->userId(), $u, ['from' => $before, 'to' => $after]);
        $context->bot->answerCallbackQuery(text: $after === 0 ? 'تست اضافه صفر شد ♻️' : '🎁 تست اضافه: '.Num::persian((string) $after));
        $this->drawBonus($context, $u->fresh());
    }

    private function drawBonus(BotContext $context, BotUser $u): void
    {
        $source = $this->source($context);
        $bonus = TrialPolicy::bonus($source, $u);
        $left = TrialPolicy::remaining($source, $u);
        $repeats = TrialPolicy::repeatsLeft($source, $u);
        $name = trim(($u->first_name ?? '').' '.($u->username ? '@'.$u->username : '')) ?: (string) $u->telegram_id;
        $text = "🎁 تست اضافه\n━━━━━━━━━━━━━━\n"
            ."👤 {$name}\n"
            .'🎁 تست اضافه‌ی این کاربر: '.Num::persian((string) $bonus)."\n"
            .'🧪 تست باقی‌مانده: '.($left === null
                ? 'هر سرور یک بار + '.Num::persian((string) $repeats).' تست اضافه'
                : Num::persian((string) $left))."\n\n"
            .($left === null
                ? 'سقف فروشگاه «هر سرور یک تست» است؛ این عدد به همین کاربر اجازه می‌دهد از سرورهایی که قبلاً تست گرفته دوباره تست بگیرد.'
                : 'این عدد فقط برای همین کاربر به سقف تست فروشگاه اضافه می‌شود.');
        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('➕ ۱', callback_data: "ausbonusadd:{$u->id}:1"),
                InlineKeyboardButton::make('➕ ۲', callback_data: "ausbonusadd:{$u->id}:2"),
                InlineKeyboardButton::make('➕ ۵', callback_data: "ausbonusadd:{$u->id}:5"),
            )
            ->addRow(InlineKeyboardButton::make('♻️ صفر کردن', callback_data: "ausbonusadd:{$u->id}:0"))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "auser:{$u->id}"));
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
    }

    /**
     * Block or unblock one customer: the flag, the customer told, the shop's force-join channels
     * mirrored, and the audit line. Behind the card's button.
     *
     * @return list<string> the channels the decision was mirrored in
     */
    public static function setBanned(Tenant $tenant, ?Nutgram $bot, BotUser $u, bool $banned, int $actorId): array
    {
        $u->forceFill(['is_banned' => $banned])->save();

        // An UNBANNED user is otherwise unreachable news: the ban gate stops replying to them,
        // so unless we tell them, they have no way to discover access was restored. (A ban is
        // announced too, matching what a receipt rejection with block already does.)
        if ($bot !== null) {
            BotHandlers::tellUserFrom($bot, $u, $banned
                ? '⛔️ دسترسی شما به این ربات مسدود شد. برای پیگیری با پشتیبانی در تماس باشید.'
                : "✅ دسترسی شما به ربات دوباره فعال شد.\nبرای شروع، /start را بزنید.");
        }

        // A block that leaves the person sitting inside the shop's force-join channels is only
        // half a block — they keep reading announcements and stay counted as a member. Mirror the
        // decision there (and lift it again on unban). Best-effort: channels the bot cannot
        // moderate are reported back rather than failing the ban.
        $moved = $banned ? ChannelModeration::banEverywhere($tenant, $u) : ChannelModeration::unbanEverywhere($tenant, $u);

        AuditLog::record($tenant->id, $banned ? 'user.banned' : 'user.unbanned', $actorId, $u, ['channels' => $moved]);

        return $moved;
    }

    /**
     * `$want` is the state the button asked for (`ausbanset:`); null is the bare `ausban:` toggle
     * still sitting on cards drawn before it. A toggle read «⛔️ مسدود کردن» on a card another admin
     * had since acted on — and unbanned the person, with a «دسترسی شما دوباره فعال شد» DM.
     */
    public function toggleBan(BotContext $context, int $id, ?bool $want = null): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if ($want !== null && (bool) $u->is_banned === $want) {
            $context->bot->answerCallbackQuery(text: $want ? 'این کاربر همین الان مسدود است.' : 'این کاربر همین الان مسدود نیست.', show_alert: true);
            $this->detail($context, $id);

            return;
        }
        $moved = self::setBanned($context->tenant, $context->bot, $u, ! $u->is_banned, (int) $context->bot->userId());
        $channelNote = $moved === []
            ? ''
            : "\n📢 کانال‌ها: ".implode('، ', $moved);

        $context->bot->answerCallbackQuery(
            text: ($u->is_banned ? 'کاربر مسدود شد ⛔️' : 'رفع مسدودی شد ✅').$channelNote,
            show_alert: $moved !== [],
        );
        $this->detail($context, $id);
    }

    /**
     * A typed wallet change as a signed amount of Toman, or null when it is not one.
     *
     * Past 18 digits `(int)` saturates to PHP_INT_MAX — a card number pasted into this step was
     * credited as nine quintillion toman, a figure nobody typed. Refused like any other non-amount,
     * as is zero. Persian digits and a leading minus in any of its spellings are understood.
     */
    public static function parseAdjustment(string $value): ?int
    {
        $neg = Num::isNegative($value);
        $digits = (string) preg_replace('/\D+/', '', Num::normalize($value));
        $amount = strlen(ltrim($digits, '0')) > 18 ? 0 : (int) $digits;

        return $amount === 0 ? null : ($neg ? -$amount : $amount);
    }

    public function askWallet(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = $context->user();
        $this->wizard->arm($u, "userwallet:{$id}");
        $context->bot->editMessageText(text: "💰 مبلغ تغییر اعتبار را بفرستید (مثبت برای افزودن، منفی برای کسر):\nمثال: 50000 یا -20000", reply_markup: $this->stepKeyboard($u));
        $context->bot->answerCallbackQuery();
    }

    public function saveWallet(BotContext $context, BotUser $admin, int $id, string $value): void
    {
        // The scope the question was asked under (askWallet), not merely «is an admin»: an admin whose
        // `users` scope was taken away between the prompt and the answer must not move money.
        if (! $this->answeredByOwner($context, $admin, 'users')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->sendMessage(text: 'کاربر یافت نشد.', reply_markup: $this->backTo('admin:users'));

            return;
        }
        $signed = self::parseAdjustment($value);
        if ($signed === null) {
            $context->bot->sendMessage(text: 'مبلغ نامعتبر است.', reply_markup: $this->cancelRow(false));
            $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => "userwallet:{$id}"])]);

            return;
        }
        $result = self::adjustWallet($context->tenant, (int) $admin->telegram_id, $u, $signed);
        $back = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "auser:{$id}"));
        $context->bot->sendMessage(text: $result['message'], reply_markup: $back);
    }

    /**
     * Move a customer's wallet by an admin's hand — the one implementation behind «💰 کیف پول» on the
     * user card, so the ceiling, the customer's notification and the audit line live in one place.
     *
     * @param  string|null  $customerReason  the «بابت» line the customer reads, when the caller has a
     *                                       sentence for them (the connector's `customer_reason`); null keeps the standard wording
     * @return array{ok: bool, message: string, balance: int}
     */
    /** The «بابت» line a customer reads under an admin's change — neither a gift nor a transfer. */
    public const CREDIT_REASON = 'افزایش موجودی توسط پشتیبانی';

    public const DEBIT_REASON = 'کسر موجودی توسط پشتیبانی';

    public static function adjustWallet(Tenant $tenant, int $adminTelegramId, BotUser $u, int $signedAmount, ?string $reason = null, ?string $customerReason = null): array
    {
        $amount = abs($signedAmount);
        $customerReason = $customerReason !== null && trim($customerReason) !== '' ? trim($customerReason) : null;
        $wallet = app(WalletService::class);
        try {
            // Both directions are announced HERE rather than the debit from inside WalletService, so
            // the admin hears whether the customer was actually told — see adjustmentNotice().
            if ($signedAmount < 0) {
                $txn = $wallet->debit($u, $amount, 'adjustment', 'Admin adjustment', notify: false);
            } else {
                $txn = $wallet->credit($u, $amount, 'adjustment', 'Admin adjustment');
            }
        } catch (InsufficientWalletBalanceException) {
            return ['ok' => false, 'balance' => (int) $u->fresh()->wallet_balance,
                'message' => '❌ موجودی کاربر برای این کسر کافی نیست. موجودی فعلی: '.number_format((int) $u->fresh()->wallet_balance).' تومان'];
        } catch (Throwable $e) {
            // Not a shortfall — a credit can fail too, and blaming the balance sent admins hunting
            // for a problem that was never there.
            report($e);

            return ['ok' => false, 'balance' => (int) $u->fresh()->wallet_balance,
                'message' => '❌ تغییر اعتبار انجام نشد. لطفاً کمی بعد دوباره تلاش کنید.'];
        }
        // WHO moved it. The ledger row says «Admin adjustment» and nothing about which admin, so on a
        // shop with several operators «who gave this customer 500,000?» had no answer — the panel's
        // own adjustment has always written this entry, and the bot's did not.
        AuditLog::record($tenant->id, 'wallet.adjusted', $adminTelegramId, $u, [
            'amount' => (int) $txn->amount,
            'balance_after' => (int) $txn->balance_after,
        ] + ($reason !== null && $reason !== '' ? ['reason' => $reason] : []));
        $notice = $signedAmount < 0
            ? $wallet->notifyDebit($u, $amount, (int) $txn->balance_after, 'adjustment', byAdmin: true, reason: $customerReason ?? self::DEBIT_REASON)
            : $wallet->notifyCredit($u, $amount, $customerReason ?? self::CREDIT_REASON, byAdmin: true);
        $balance = (int) $txn->balance_after;

        // Which way and how much, said back: a sign typed wrong is caught here, not by the customer.
        return ['ok' => true, 'balance' => $balance, 'message' => '✅ '.number_format($amount).' تومان '
            .($signedAmount < 0 ? 'از کیف پول کسر شد' : 'به کیف پول افزوده شد').'. موجودی جدید: '.number_format($balance).' تومان'
            ."\n".self::adjustmentNotice($notice)];
    }

    /**
     * The line under «✅ اعتبار به‌روزرسانی شد» that says whether the customer heard about it.
     *
     * The admin's confirmation used to stop at the balance, and the notice to the customer failed in
     * silence — a customer who had blocked the bot, or a bot that was switched off, looked exactly
     * like a delivered message until the customer asked why nobody told them. Shared with the
     * panel's «اصلاح موجودی» so both surfaces say it the same way. (The «👛» switch is not among the
     * reasons: an admin's change is announced whatever it says — see WalletService::notify().)
     *
     * @param  string|null  $notDelivered  WalletService's reason, null when the message went out
     */
    public static function adjustmentNotice(?string $notDelivered): string
    {
        return match ($notDelivered) {
            null => '📨 به مشتری پیام داده شد.',
            WalletService::QUEUED => '⏳ تلگرام همین حالا شلوغ است؛ پیام به مشتری در صف ارسال است.',
            default => '⚠️ به مشتری پیامی نرسید: '.$notDelivered,
        };
    }

    /** The ledger row's description, and the «بابت» line when the customer is told. */
    public const ZERO_REASON = 'صفر کردن موجودی توسط پشتیبانی';

    /**
     * «🗑 صفر کردن کیف پول» — what the wallet holds, what will be written, and the choice of whether the
     * customer hears about it.
     *
     * The 10-29 clawback of five referral-farm wallets on one shop was done by hand on the database:
     * an `adjustment` row each and no notice. This is that operation as a button, on the same ledger:
     * one `adjustment` row for the whole balance, never a write to the column.
     *
     * The notice is a choice made here every time, silent first. Taking back credit that was farmed
     * or given by mistake is what this is for, and a «کسر شد» message to the person who farmed it
     * starts an argument the shop did not ask for; a customer who asked for their balance to be
     * cleared, or one the shop wants to tell, gets the other button. (A hand-made «💰 تنظیم اعتبار» is
     * always announced — WalletService::notify() — because there the admin typed an amount and nothing
     * asked them; here the question is on the screen.)
     *
     * Refused while a «🧩 پرداخت ترکیبی» has promised this balance to an order — see
     * MoneyInFlight::walletPromise().
     */
    public function askZeroWallet(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $balance = (int) $u->wallet_balance;
        if ($balance <= 0) {
            $context->bot->answerCallbackQuery(text: self::nothingToZero($balance), show_alert: true);
            $this->detail($context, $id);

            return;
        }

        $name = trim(($u->first_name ?? '').' '.($u->last_name ?? '')) ?: (string) $u->telegram_id;
        $head = [
            Ui::field('👤', 'کاربر', e($name).' · <code>'.$u->telegram_id.'</code>'),
            Ui::field('👛', 'موجودی فعلی', Ui::toman($balance)),
        ];

        $promised = MoneyInFlight::walletPromise($u);
        if ($promised) {
            $context->bot->editMessageText(
                text: Ui::screen('🗑 صفر کردن کیف پول', ...[...$head, '', ...self::promiseLines($promised)]),
                reply_markup: InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🔄 بررسی دوباره', callback_data: "auszeroask:{$u->id}"),
                    InlineKeyboardButton::make('🔙 بازگشت', callback_data: "auser:{$u->id}"),
                ),
                parse_mode: 'HTML',
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        $impact = self::zeroImpact($context->tenant, $u);
        $lines = [
            ...$head,
            Ui::field('➖', 'کسر می‌شود', '<b>'.Ui::toman($balance).'</b>'),
            Ui::field('👛', 'موجودی بعد از آن', Ui::toman(0)),
            '',
            '🧾 در گردش کیف پول یک ردیف «'.WalletTransaction::typeLabel('adjustment').'» با شرح «'.self::ZERO_REASON.'» '
                .'ثبت می‌شود و نام شما در گزارش فعالیت ادمین‌ها می‌ماند.',
            ...($impact !== [] ? ['', ...$impact] : []),
            '',
            '<b>به مشتری خبر بدهیم؟</b>',
            '🔕 بدون پیام: مشتری پیامی نمی‌گیرد؛ فقط همین ردیف در گردش کیف پولش دیده می‌شود.',
            '🔔 با پیام: پیام «از کیف پول شما کسر شد» با موجودی جدید برایش می‌رود.',
        ];

        // The balance confirmed rides in the button: a wallet that moves before the tap is shown again,
        // never emptied of a sum nobody looked at — see WalletService::zero().
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔕 صفر کن، بدون پیام', callback_data: "auszerodo:{$u->id}:{$balance}:0"))
            ->addRow(InlineKeyboardButton::make('🔔 صفر کن و به مشتری خبر بده', callback_data: "auszerodo:{$u->id}:{$balance}:1"))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "auser:{$u->id}"));

        $context->bot->editMessageText(text: Ui::screen('🗑 صفر کردن کیف پول', ...$lines), reply_markup: $kb, parse_mode: 'HTML');
        $context->bot->answerCallbackQuery();
    }

    /** The confirmed tap: `$expected` is the balance the confirmation showed. */
    public function zeroWalletConfirmed(BotContext $context, int $id, int $expected, bool $notify): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $result = self::zeroWallet($context->tenant, (int) $context->bot->userId(), $u, $expected, $notify);

        switch ($result['status']) {
            case 'zeroed':
                $context->bot->editMessageText(
                    text: $result['message'],
                    reply_markup: InlineKeyboardMarkup::make()->addRow(
                        InlineKeyboardButton::make('🧾 گردش کیف پول', callback_data: "auswlog:{$u->id}"),
                        InlineKeyboardButton::make('🔙 بازگشت', callback_data: "auser:{$u->id}"),
                    ),
                    parse_mode: 'HTML',
                );
                $context->bot->answerCallbackQuery(text: '✅ کیف پول صفر شد');

                return;
            case 'empty':
                // A second tap, or another admin got there first: nothing was written twice.
                $context->bot->answerCallbackQuery(text: $result['message'], show_alert: true);
                $this->detail($context, $id);

                return;
            case 'moved':
            case 'promised':
                $context->bot->answerCallbackQuery(text: $result['message'], show_alert: true);
                $this->askZeroWallet($context, $id);

                return;
            default:
                $context->bot->answerCallbackQuery(text: $result['message'], show_alert: true);
        }
    }

    /**
     * Take a customer's wallet to 0 by an admin's hand: the ledger row, the audit line and — when the
     * admin chose it — the customer's notice, in that order.
     *
     * `status` is `zeroed`, or why nothing was written: `empty` (nothing to take), `moved` (the
     * balance is not `$expected` any more), `promised` (a hybrid payment is counting on it) or `failed`.
     *
     * @return array{status: string, message: string, balance: int}
     */
    public static function zeroWallet(Tenant $tenant, int $adminTelegramId, BotUser $u, int $expected, bool $notify): array
    {
        $wallet = app(WalletService::class);
        try {
            $txn = $wallet->zero($u, self::ZERO_REASON, $expected);
        } catch (WalletBalanceMovedException $e) {
            return ['status' => 'moved', 'balance' => $e->balance,
                'message' => 'موجودی این کاربر از وقتی صفحه را باز کردید تغییر کرده و الان '.Ui::toman($e->balance)
                    .' است. چیزی کسر نشد؛ صفحه دوباره نشان داده می‌شود تا مبلغ جدید را ببینید.'];
        } catch (WalletPromisedException) {
            return ['status' => 'promised', 'balance' => (int) ($u->fresh()?->wallet_balance ?? 0),
                'message' => '⏳ این مشتری همین الان وسط یک پرداخت ترکیبی است و موجودی‌اش صرف آن سفارش می‌شود. چیزی کسر نشد.'];
        } catch (Throwable $e) {
            report($e);

            return ['status' => 'failed', 'balance' => (int) ($u->fresh()?->wallet_balance ?? 0),
                'message' => '❌ صفر کردن کیف پول انجام نشد. لطفاً کمی بعد دوباره تلاش کنید.'];
        }

        if ($txn === null) {
            $balance = (int) ($u->fresh()?->wallet_balance ?? 0);

            return ['status' => 'empty', 'balance' => $balance, 'message' => self::nothingToZero($balance)];
        }

        $taken = abs((int) $txn->amount);
        AuditLog::record($tenant->id, 'wallet.zeroed', $adminTelegramId, $u, [
            'amount' => (int) $txn->amount,
            'balance_before' => $taken,
            'balance_after' => (int) $txn->balance_after,
            'transaction_id' => (int) $txn->id,
            'notify' => $notify,
        ]);

        $noticeLine = $notify
            ? self::adjustmentNotice($wallet->notifyDebit($u, $taken, (int) $txn->balance_after, 'adjustment', byAdmin: true, reason: self::ZERO_REASON))
            : '🔕 به مشتری پیامی داده نشد (انتخاب خودتان).';
        $name = trim(($u->first_name ?? '').' '.($u->last_name ?? '')) ?: (string) $u->telegram_id;

        return ['status' => 'zeroed', 'balance' => (int) $txn->balance_after, 'message' => Ui::screen('✅ کیف پول صفر شد',
            Ui::field('👤', 'کاربر', e($name)),
            Ui::field('➖', 'کسر شده', Ui::toman($taken)),
            Ui::field('👛', 'موجودی جدید', Ui::toman((int) $txn->balance_after)),
            '',
            e($noticeLine),
        )];
    }

    /** Why there is nothing to zero: an empty wallet, or a debt that zeroing would forgive. */
    private static function nothingToZero(int $balance): string
    {
        return $balance < 0
            ? 'موجودی این کاربر منفی است ('.Ui::toman($balance).'). صفر کردنش یعنی بخشیدن بدهی؛ اگر همین را می‌خواهید، از «💰 تنظیم اعتبار» همین مبلغ را اضافه کنید.'
            : 'موجودی کیف پول این کاربر همین الان صفر است؛ چیزی برای کسر نیست.';
    }

    /**
     * The hybrid payment a zero would break, and what to do about it.
     *
     * @return list<string>
     */
    private static function promiseLines(Order $order): array
    {
        $topupId = (int) ($order->meta['hybrid_topup_order'] ?? 0);
        $topup = $topupId > 0 ? Order::acrossTenants()->where('tenant_id', $order->tenant_id)->find($topupId) : null;
        $card = (int) ($topup?->amount ?? 0);
        $fromWallet = max(0, (int) $order->amount - $card);
        $reviewing = $topup?->payments()->withoutGlobalScope(TenantScope::class)->awaitingReview()->exists() ?? false;

        return [
            '⏳ <b>فعلاً نمی‌شود این کیف پول را صفر کرد.</b>',
            'این مشتری وسط یک «🧩 پرداخت ترکیبی» است: سفارش '.($order->tracking_number ? '<code>'.e($order->tracking_number).'</code> ' : '')
                .'به مبلغ '.Ui::toman((int) $order->amount).' که '.Ui::toman($fromWallet).' آن از همین کیف پول برداشته می‌شود و '
                .Ui::toman($card).' را جدا پرداخت کرده است ('.($reviewing ? 'رسیدش در انتظار بررسی است' : 'همین حالا در حال پرداخت است').').',
            'اگر الان صفر شود، با تأیید آن پرداخت سفارش ناقص می‌ماند و از مشتری دوباره پول خواسته می‌شود.',
            '',
            'اول تکلیف آن پرداخت را روشن کنید (رسید را تأیید یا رد کنید)، بعد «🔄 بررسی دوباره» را بزنید.',
        ];
    }

    /**
     * What else leans on this wallet, for the admin to read before emptying it. None of these stop the
     * zero — each is money that has not moved yet, or a service that will stop asking for it.
     *
     * @return list<string>
     */
    private static function zeroImpact(Tenant $tenant, BotUser $u): array
    {
        $lines = [];

        // A plain top-up waiting for review lands AFTER the zero if it is approved: real money the
        // customer sent, which the admin may want to reject or approve knowing that.
        $topups = Order::where('tenant_id', $tenant->id)->where('bot_user_id', $u->id)->where('status', 'pending')
            ->where(fn ($q) => JsonFlag::isTrue($q, 'meta->wallet_topup'))
            ->whereNull('meta->then_pay_order')
            ->whereHas('payments', fn ($p) => $p->withoutGlobalScope(TenantScope::class)->awaitingReview());
        if (($count = (clone $topups)->count()) > 0) {
            $lines[] = '⏳ '.Num::persian((string) $count).' شارژ کیف پول به مبلغ '.Ui::toman((int) (clone $topups)->sum('amount'))
                .' در انتظار بررسی است. اگر تأییدش کنید، بعد از صفر شدن به کیف پول اضافه می‌شود.';
        }

        $live = Account::where('bot_user_id', $u->id)->whereIn('status', ['active', 'limited']);
        if (($count = (clone $live)->where(fn ($q) => JsonFlag::isTrue($q, 'meta->auto_renew'))->count()) > 0) {
            $lines[] = '🔁 '.Num::persian((string) $count).' سرویس با تمدید خودکار از کیف پول دارد؛ بعد از صفر شدن تمدید نمی‌شود.';
        }
        $metered = (clone $live)->where('metered_suspended', false)
            ->whereHas('order.plan', fn ($q) => $q->where('billing', 'metered'))->count();
        if ($metered > 0) {
            $lines[] = '📶 '.Num::persian((string) $metered).' سرویس مصرفی (هر گیگ از کیف پول) دارد؛ در همگام‌سازی بعدی (حداکثر نیم ساعت) متوقف می‌شود.';
        }

        return $lines;
    }

    public function groupPicker(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $groups = UserGroup::where('tenant_id', $context->tenant->id)->orderBy('name')->take(30)->get();
        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('➖ بدون گروه', callback_data: "aussetgrp:{$id}:0"));
        foreach ($groups as $g) {
            $kb->addRow(InlineKeyboardButton::make($g->name, callback_data: "aussetgrp:{$id}:{$g->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "auser:{$id}"));
        $context->bot->editMessageText(text: $groups->isEmpty() ? 'گروهی نساخته‌اید (از «گروه‌های کاربری»).' : '👥 گروه کاربر را انتخاب کنید:', reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function setGroup(BotContext $context, int $id, int $gid): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if ($u) {
            $ok = $gid === 0 || UserGroup::where('tenant_id', $context->tenant->id)->whereKey($gid)->exists();
            $u->forceFill(['group_id' => $ok && $gid > 0 ? $gid : null])->save();
        }
        $context->bot->answerCallbackQuery(text: 'گروه به‌روزرسانی شد ✅');
        $this->detail($context, $id);
    }

    public function askNote(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = $context->user();
        $this->wizard->arm($u, "usernote:{$id}");
        $context->bot->editMessageText(text: '📝 یادداشت مدیریتی برای این کاربر را بفرستید («-» برای حذف):', reply_markup: $this->stepKeyboard($u));
        $context->bot->answerCallbackQuery();
    }

    public function saveNote(BotContext $context, BotUser $admin, int $id, string $note): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->sendMessage(text: 'کاربر یافت نشد.', reply_markup: $this->backTo('admin:users'));

            return;
        }
        $note = trim($note);
        $u->update(['meta' => array_merge($u->meta ?? [], ['admin_note' => $note === '-' ? null : mb_substr($note, 0, 300)])]);
        $context->bot->sendMessage(text: '✅ یادداشت ذخیره شد.', reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "auser:{$id}")));
    }

    public function askMessage(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $u = $context->user();
        $this->wizard->arm($u, "ausmsg:{$id}");
        $context->bot->editMessageText(text: '✉️ پیامی که می‌خواهید مستقیماً برای این کاربر ارسال شود را بفرستید:', reply_markup: $this->stepKeyboard($u));
        $context->bot->answerCallbackQuery();
    }

    /**
     * «✉️ پیام مستقیم به کاربر» — message somebody whose id you already have.
     *
     * «بخش پشتیبانی یه گزینه فعال کن بتونم آیدی هم بزنم مستقیم پیام بده.» Messaging a customer was
     * only reachable by finding them first: users → search → type → pick from the results → send →
     * type. An operator answering a complaint already has the id in front of them, usually pasted
     * from the chat they are reading, and five taps to use it is four too many.
     *
     * Two steps, and the second is the EXISTING one: this resolves the person and then arms
     * `ausmsg:{id}`, so the message itself is composed, delivered and audited by exactly the code the
     * user screen has always used. Nothing about sending is duplicated here.
     *
     * `$origin` is where «❌ لغو» goes back to, because this is offered from two places — the support
     * desk and the user list — and landing somebody in the other one is its own small confusion.
     */
    public function askDirect(BotContext $context, string $origin = 'users'): void
    {
        // Either scope can be here: it is the support desk's button as much as the user list's.
        if (! $this->requireAdmin($context, $origin === 'tickets' ? 'tickets' : 'users')) {
            return;
        }
        $admin = $context->user();
        $this->wizard->arm($admin, 'dmwho:'.($origin === 'tickets' ? 'tickets' : 'users'));
        $context->bot->editMessageText(
            text: Ui::screen('✉️ پیام مستقیم به کاربر',
                'آیدی عددی یا نام کاربری (username) کاربر را بفرستید:',
                '',
                'مثال: 123456789 یا @username',
            ),
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Resolve the identifier, then hand straight over to the ordinary «send a message» step.
     *
     * Exact matches only. Search offers a partial-name list because an operator browsing wants
     * candidates; here they have typed the id of one specific person and are about to send them a
     * message, and «did you mean» is the wrong shape for that — so an ambiguous or unknown value asks
     * again rather than guessing which customer to write to.
     */
    public function resolveDirect(BotContext $context, BotUser $admin, string $origin, string $query): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $origin = $origin === 'tickets' ? 'tickets' : 'users';
        $needle = trim(ltrim(trim($query), '@'));
        $reask = function (string $why) use ($context, $admin, $origin): void {
            $this->wizard->arm($admin, "dmwho:{$origin}");
            $context->bot->sendMessage(text: "❌ {$why}\nآیدی عددی یا نام کاربری را دوباره بفرستید:", reply_markup: $this->stepKeyboard($admin));
        };

        if ($needle === '') {
            $reask('چیزی وارد نشد.');

            return;
        }

        $found = BotUser::where('tenant_id', $context->tenant->id)
            ->where(fn ($q) => $q->where('telegram_id', ctype_digit($needle) ? $needle : 0)
                ->orWhereRaw('LOWER(username) = ?', [mb_strtolower($needle)]))
            ->get();

        if ($found->isEmpty()) {
            $reask('کاربری با این آیدی یا نام کاربری در این فروشگاه پیدا نشد. کاربر باید حداقل یک‌بار ربات را استارت کرده باشد.');

            return;
        }
        // Two rows for one username is a stale row from a rename; asking is safer than picking.
        if ($found->count() > 1) {
            $reask('چند کاربر با این نام کاربری پیدا شد. آیدی عددی را بفرستید.');

            return;
        }

        $user = $found->first();
        $label = trim((string) ($user->first_name ?? '')) ?: (string) $user->telegram_id;
        $this->wizard->arm($admin, "ausmsg:{$user->id}");
        $context->bot->sendMessage(
            text: Ui::screen('✉️ پیام مستقیم به «'.Ui::label($label, 40).'»',
                Ui::field('🆔', 'آیدی', (string) $user->telegram_id),
                $user->username ? Ui::field('⚡️', 'نام کاربری', '@'.$user->username) : '',
                '',
                'متن پیام را بفرستید:',
            ),
            reply_markup: $this->stepKeyboard($admin),
        );
    }

    /** Deliver an admin-composed private message to a specific customer. */
    /** The longest private message an admin may send — the same ceiling the reseller's version keeps. */
    private const DM_MAX = 3500;

    public function sendMessageTo(BotContext $context, BotUser $admin, int $id, string $message): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->sendMessage(text: 'کاربر یافت نشد.', reply_markup: $this->backTo('admin:users'));

            return;
        }

        // The header and the reply button ride on top of the text, so a message near Telegram's 4096
        // limit was refused outright («message is too long») after the admin had typed all of it. Asked
        // again with the figure, not silently cut — this is the admin's own words to a customer.
        if (mb_strlen($message) > self::DM_MAX) {
            $this->reask($context, $admin, "ausmsg:{$id}", '❌ پیام خیلی طولانی است ('.Num::persian((string) mb_strlen($message)).' نویسه). حداکثر '.Num::persian((string) self::DM_MAX).' نویسه بفرستید:');

            return;
        }

        // The reason Telegram gave, not a guess at one: «احتمالاً مسدود کرده» sent the seller looking
        // at the customer when the fault was a forum topic id inherited from the admin's own group.
        // With «🎫 پاسخ / تیکت» under it when the shop takes tickets, so the customer can answer it.
        $failure = DirectMessages::send($context->bot, $context->tenant, $u, (int) $admin->telegram_id, $message);

        AuditLog::record($context->tenant->id, 'user.message_sent', (int) $admin->telegram_id, $u, ['ok' => $failure === null]);
        $context->bot->sendMessage(
            text: $failure === null ? '✅ پیام برای کاربر ارسال شد.' : "❌ ارسال نشد.\n❗️ {$failure}",
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "auser:{$id}")),
        );
    }

    public function services(BotContext $context, int $id, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $base = Account::where('tenant_id', $context->tenant->id)->where('bot_user_id', $id);
        $total = (clone $base)->count();
        $page = Pager::clamp($page, $total);
        // The plan comes from the order behind each service, so eager-load it: a page of twenty
        // services would otherwise be forty queries to print twenty plan names.
        $accounts = $base->with('order.plan')->latest('id')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();
        if ($accounts->isEmpty()) {
            $context->bot->editMessageText(text: 'این کاربر سرویسی ندارد.', reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "auser:{$id}")));
            $context->bot->answerCallbackQuery();

            return;
        }
        $lines = ['📦 سرویس‌های کاربر:', '━━━━━━━━━━━━━━'];
        $kb = InlineKeyboardMarkup::make();
        foreach ($accounts as $a) {
            $used = round($a->used_traffic_bytes / 1073741824, 1);
            $limit = $a->data_limit_gb ? $a->data_limit_gb.'GB' : '∞';
            $exp = Jalali::date($a->expires_at);
            // The PLAN, first: «which plan did they buy?» is the question support is actually asked,
            // and the panel id it used to lead with answers a different one.
            $lines[] = Ui::accountDot($a).' '.AdminServiceScreen::planLabel($a)." · {$used}/{$limit} · {$exp}";
            $lines[] = "   🔖 {$a->external_id}";
            // Whether the customer is actually USING the service is the thing an admin is looking
            // for here — a paid-but-never-connected account is a support call waiting to happen.
            $lines[] = '   '.ServiceView::lastConnect($a);
            // Tappable, because seeing that a service is wrong and being unable to touch it from
            // here is what sent an operator to the panel for every adjustment.
            $kb->addRow(InlineKeyboardButton::make(AdminServiceScreen::buttonLabel($a), callback_data: "asvc:{$a->id}"));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "aussvcp:{$id}:{$p}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "auser:{$id}"));
        if ($total > Pager::PER_PAGE) {
            $lines[] = "\n📄 ".Pager::label($total, $page);
        }
        $context->bot->editMessageText(text: implode("\n", $lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }
}
