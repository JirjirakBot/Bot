<?php

namespace App\Bot\Screens;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Support\CustomerSearch;
use App\Support\DirectMessages;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\Pager;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «👥 مشتریان من» — a reseller's own bot's customers, from inside that bot.
 *
 * A reseller could not look up a single one of their own customers: «👥 کاربران» is the shop
 * owner's section (requireOwner), and inside a sub-bot that guard sends the reseller back to their
 * menu. So a customer saying «سرویسم کار نمی‌کنه» was a question the reseller had to forward to the
 * parent shop.
 *
 * What a reseller may do here is deliberately smaller than the owner's section: find a customer,
 * read their card and their services, message them, keep a note, block or unblock them. Not the
 * wallet, not free days, not deleting a service — those act on the PARENT's panels and books, and a
 * reseller who could grant them would be handing out the parent's service for nothing.
 *
 * Every query is scoped to this bot's tenant, which is the reseller's own.
 */
final class ResellerCustomersScreen extends BotScreen
{
    public function index(BotContext $context, int $page = 0): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $base = BotUser::where('tenant_id', $context->tenant->id);
        $total = (clone $base)->count();
        $page = Pager::clamp($page, $total);
        $users = $base->latest('id')->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔍 جستجوی مشتری', callback_data: 'rcufind'));
        foreach ($users as $u) {
            $kb->addRow(InlineKeyboardButton::make(self::label($u), callback_data: "rcuu:{$u->id}"));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "rcup:{$p}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu'));

        $context->bot->editMessageText(text: Ui::screen(
            '👥 مشتریان من',
            Ui::field('👤', 'تعداد', Num::persian((string) $total)),
            '',
            'جدیدترین‌ها اول. برای پیدا کردن یک نفر «🔍 جستجوی مشتری» را بزنید.',
        ), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function askSearch(BotContext $context): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $this->ask($context, $context->user(), 'rcufind', Ui::screen(
            '🔍 جستجوی مشتری',
            'یکی از این‌ها را بفرستید:',
            '',
            '• آیدی عددی تلگرام',
            '• نام کاربری — با @ یا بدون آن',
            '• شمارهٔ موبایل',
            '• بخشی از نام، یادداشت شما یا نام یکی از سرویس‌هایش',
        ), edit: true);
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter: 'rcufind' (ANSWER). */
    public function runSearch(BotContext $context, BotUser $admin, string $query): void
    {
        if (! $this->typedAllowed($context, $admin)) {
            return;
        }
        $users = CustomerSearch::query($context->tenant->id, $query)->latest('id')->limit(Pager::PER_PAGE * 3)->get();
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        $kb = InlineKeyboardMarkup::make();
        foreach ($users as $u) {
            $kb->addRow(InlineKeyboardButton::make(self::label($u), callback_data: "rcuu:{$u->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔍 جستجوی دوباره', callback_data: 'rcufind'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rcu'));
        $q = Ui::label(trim($query), 40);
        $context->bot->sendMessage(
            text: $users->isEmpty() ? "مشتری‌ای با «{$q}» پیدا نشد." : "🔍 نتایج برای «{$q}»:",
            reply_markup: $kb,
        );
    }

    /** The customer's card. «🔄 بروزرسانی» redraws it with what is true now. */
    public function detail(BotContext $context, int $id, bool $refreshed = false): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $u = $this->customer($context, $id);
        if (! $u) {
            return;
        }

        $accounts = Account::where('tenant_id', $context->tenant->id)->where('bot_user_id', $u->id);
        $active = (clone $accounts)->where('status', 'active')->count();
        $all = (clone $accounts)->count();
        $sales = Order::where('tenant_id', $context->tenant->id)->where('bot_user_id', $u->id)->sales();
        // Money that came in: a purchase paid from the wallet spends what an earlier load already
        // brought, and counting it again showed a customer with 460,000 in as 658,200.
        $payments = Payment::where('tenant_id', $context->tenant->id)->where('status', 'confirmed')
            ->where('rail', '!=', 'wallet')
            ->whereHas('order', fn ($o) => $o->where('bot_user_id', $u->id));
        $note = $u->meta['admin_note'] ?? null;
        $name = trim(($u->first_name ?? '').' '.($u->username ? '@'.$u->username : '')) ?: '—';

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('📦 سرویس‌ها', callback_data: "rcusvc:{$u->id}"),
                InlineKeyboardButton::make('🔄 بروزرسانی', callback_data: "rcuref:{$u->id}"),
            )
            ->addRow(
                InlineKeyboardButton::make('✉️ ارسال پیام', callback_data: "rcumsg:{$u->id}"),
                InlineKeyboardButton::make('📝 یادداشت', callback_data: "rcunote:{$u->id}"),
            )
            ->addRow(InlineKeyboardButton::make(
                $u->is_banned ? '✅ رفع مسدودی' : '⛔️ مسدود کردن',
                callback_data: "rcubanask:{$u->id}",
                style: $u->is_banned ? Ui::CONFIRM : Ui::DESTRUCTIVE,
            ))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'rcu'));

        $lines = [
            Ui::field('🆔', 'آیدی', (string) $u->telegram_id),
            Ui::field('📱', 'موبایل', (string) ($u->phone ?? 'ثبت نشده')),
            Ui::field('👛', 'کیف پول', number_format((int) $u->wallet_balance).' تومان'),
            Ui::field('📦', 'سرویس‌ها', Num::persian((string) $active).' فعال از '.Num::persian((string) $all)),
            Ui::field('🛒', 'خریدهای موفق', Num::persian((string) (clone $sales)->count()).' · '.number_format((int) (clone $sales)->sum('amount')).' تومان'),
            Ui::field('💳', 'پرداخت‌های موفق', Num::persian((string) (clone $payments)->count()).' · '.number_format((int) (clone $payments)->sum('amount')).' تومان'),
            Ui::field('📅', 'عضویت', Jalali::date($u->created_at)),
        ];
        if ($note) {
            $lines[] = Ui::field('📝', 'یادداشت', (string) $note);
        }
        $lines[] = Ui::field('⚙️', 'وضعیت', $u->is_banned ? '⛔️ مسدود' : '🟢 فعال');

        $context->bot->editMessageText(text: Ui::screen('👤 '.$name, ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery(text: $refreshed ? 'به‌روز شد ✅' : null);
    }

    public function refresh(BotContext $context, int $id): void
    {
        $this->detail($context, $id, refreshed: true);
    }

    /** «📦 سرویس‌های کاربر» — read only: what they hold, how much is used, until when. */
    public function services(BotContext $context, int $id): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $u = $this->customer($context, $id);
        if (! $u) {
            return;
        }
        $accounts = Account::where('tenant_id', $context->tenant->id)->where('bot_user_id', $u->id)
            ->with('order.plan')->latest('id')->limit(20)->get();

        $lines = [];
        foreach ($accounts as $a) {
            $used = round(((int) $a->used_traffic_bytes) / 1073741824, 1);
            $limit = $a->data_limit_gb ? Ui::gb((float) $a->data_limit_gb).' گیگ' : 'نامحدود';
            $lines[] = ($a->status === 'active' ? '🟢 ' : '🔴 ').Ui::label($a->displayName(), 30)
                .' · '.Ui::label((string) ($a->order?->plan?->name ?? '—'), 24);
            $lines[] = '   '.Ui::gb($used).' از '.$limit.' · تا '.($a->expires_at ? Jalali::date($a->expires_at) : 'بدون انقضا');
        }

        $context->bot->editMessageText(
            text: Ui::screen('📦 سرویس‌های '.Ui::label((string) ($u->first_name ?: $u->telegram_id), 30), ...($lines ?: ['این مشتری سرویسی ندارد.'])),
            reply_markup: $this->backTo("rcuu:{$u->id}", '🔙 بازگشت'),
        );
        $context->bot->answerCallbackQuery();
    }

    public function askMessage(BotContext $context, int $id): void
    {
        if (! $this->allowed($context) || ! $this->customer($context, $id)) {
            return;
        }
        $this->ask($context, $context->user(), "rcumsg:{$id}", Ui::screen('✉️ پیام به مشتری', 'متن پیامی را که باید برایش فرستاده شود بفرستید:'), edit: true);
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter: 'rcumsg' (KEYED_INT → the customer). */
    public function sendMessage(BotContext $context, BotUser $admin, int $id, string $text): void
    {
        if (! $this->typedAllowed($context, $admin)) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        $text = trim($text);
        if (! $u || $text === '') {
            $this->reask($context, $admin, "rcumsg:{$id}", 'متن پیام خالی است. دوباره بفرستید:');

            return;
        }
        // Answerable from the reseller's own bot: the ticket it opens lands in THIS bot's queue.
        $failure = DirectMessages::send($context->bot, $context->tenant, $u, (int) $admin->telegram_id, mb_substr($text, 0, 3500));
        AuditLog::record($context->tenant->id, 'user.message_sent', (int) $admin->telegram_id, $u, ['ok' => $failure === null]);
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
        $context->bot->sendMessage(
            text: $failure === null ? '✅ پیام فرستاده شد.' : "❌ فرستاده نشد.\n❗️ {$failure}",
            reply_markup: $this->backTo("rcuu:{$u->id}", '🔙 بازگشت'),
        );
    }

    public function askNote(BotContext $context, int $id): void
    {
        if (! $this->allowed($context) || ! $this->customer($context, $id)) {
            return;
        }
        $this->ask($context, $context->user(), "rcunote:{$id}", Ui::screen('📝 یادداشت', 'یادداشتی که فقط خودتان می‌بینید بفرستید؛ برای پاک کردن «-» بفرستید.'), edit: true);
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter: 'rcunote' (KEYED_INT → the customer). */
    public function saveNote(BotContext $context, BotUser $admin, int $id, string $text): void
    {
        if (! $this->typedAllowed($context, $admin)) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->sendMessage(text: 'این مشتری پیدا نشد.', reply_markup: $this->backTo('rcu'));

            return;
        }
        $text = trim($text);
        $u->update(['meta' => array_merge($u->meta ?? [], ['admin_note' => $text === '-' || $text === '' ? null : mb_substr($text, 0, 300)])]);
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
        $context->bot->sendMessage(text: '✅ یادداشت ذخیره شد.', reply_markup: $this->backTo("rcuu:{$u->id}", '🔙 بازگشت'));
    }

    public function confirmBan(BotContext $context, int $id): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $u = $this->customer($context, $id);
        if (! $u) {
            return;
        }
        $context->bot->editMessageText(
            text: Ui::screen(
                $u->is_banned ? '✅ رفع مسدودی' : '⛔️ مسدود کردن',
                $u->is_banned
                    ? 'این مشتری دوباره می‌تواند از ربات شما استفاده کند و به او خبر داده می‌شود.'
                    : 'این مشتری دیگر جوابی از ربات شما نمی‌گیرد و به او خبر داده می‌شود. سرویس‌هایش دست نمی‌خورد.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make($u->is_banned ? '✅ بله، رفع مسدودی' : '✅ بله، مسدود کن', callback_data: "rcuban:{$u->id}", style: $u->is_banned ? Ui::CONFIRM : Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "rcuu:{$u->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function toggleBan(BotContext $context, int $id): void
    {
        if (! $this->allowed($context)) {
            return;
        }
        $u = $this->customer($context, $id);
        if (! $u) {
            return;
        }
        // Never the reseller themselves: a ban on the person running the bot locks them out of it.
        if (in_array((int) $u->telegram_id, array_map('intval', $context->tenant->branding['admin_ids'] ?? []), true)) {
            $context->bot->answerCallbackQuery(text: 'مدیر ربات را نمی‌شود مسدود کرد.', show_alert: true);

            return;
        }
        $u->forceFill(['is_banned' => ! $u->is_banned])->save();
        AuditLog::record($context->tenant->id, $u->is_banned ? 'user.banned' : 'user.unbanned', $context->telegramId(), $u);
        BotHandlers::tellUserFrom(
            $context->bot,
            $u,
            $u->is_banned
                ? '⛔️ دسترسی شما به این ربات مسدود شد. برای پیگیری با پشتیبانی در تماس باشید.'
                : "✅ دسترسی شما به ربات دوباره فعال شد.\nبرای شروع، /start را بزنید.",
        );
        $context->bot->answerCallbackQuery(text: $u->is_banned ? 'مسدود شد ⛔️' : 'رفع مسدودی شد ✅');
        $this->detail($context, $u->id);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * A reseller's own bot only, and its admins. The shop owner has the full «👥 کاربران» section —
     * this screen is the reseller's, so in the owner's bot it opens that one instead.
     */
    private function allowed(BotContext $context): bool
    {
        if ($context->tenant->type !== 'reseller') {
            app(UserAdminScreen::class)->index($context);

            return false;
        }

        return $this->requireAdmin($context);
    }

    private function typedAllowed(BotContext $context, BotUser $admin): bool
    {
        return $context->tenant->type === 'reseller'
            && $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id);
    }

    private function customer(BotContext $context, int $id): ?BotUser
    {
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این مشتری پیدا نشد.', show_alert: true);
        }

        return $u;
    }

    private static function label(BotUser $u): string
    {
        $name = trim(($u->first_name ?? '').($u->username ? ' @'.$u->username : ''));

        return ($u->is_banned ? '⛔️ ' : '').Ui::label($name !== '' ? $name : (string) $u->telegram_id, 32);
    }
}
