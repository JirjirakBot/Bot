<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\Num;
use App\Support\Pager;
use App\Support\TrustedCustomers;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «⭐ کاربران قابل اعتماد» — which rails the shop keeps for customers it has vouched for, and who they are.
 *
 * Three things on one screen, because they are one decision:
 *
 *  • card-to-card: «همه» or «فقط قابل اعتماد» — the seller's personal card number is on that invoice;
 *  • the personal («سفارشی») gateways: the same choice, separately — see TrustedCustomers for why the
 *    two are not one switch;
 *  • optionally, trust earned automatically after N confirmed payments, so a shop that restricts the
 *    card does not have to mark every returning customer by hand.
 *
 * The existing gates (hide list, «درگاه پس از N خرید/روز») keep applying on top; this only narrows.
 * The list of trusted customers is a collection like any other here: each row opens the customer and
 * carries a 🗑 that takes the mark away, and «➕» leads to the customer search, because trust is given
 * on the customer's own page where the operator can see who they are.
 */
class TrustedPaymentScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $tenant = $context->tenant;
        $count = BotUser::where('tenant_id', $tenant->id)->where('is_trusted', true)->count();
        $after = TrustedCustomers::autoAfter($tenant);

        $kb = InlineKeyboardMarkup::make();
        foreach (TrustedCustomers::RAILS as $rail => $label) {
            $only = TrustedCustomers::restricts($tenant, $rail);
            $kb->addRow(InlineKeyboardButton::make(
                $label.': '.($only ? '⭐ فقط قابل اعتماد' : '🌐 همه'),
                callback_data: "paytrustrail:{$rail}",
                style: $only ? Ui::PRIMARY : null,
            ));
        }
        $kb->addRow(InlineKeyboardButton::make(
            '🔢 اعتماد خودکار: '.($after > 0 ? 'پس از '.Num::persian((string) $after).' خرید' : 'خاموش'),
            callback_data: 'paytrustn',
        ));
        $kb->addRow(
            InlineKeyboardButton::make('👥 فهرست ('.Num::persian((string) $count).')', callback_data: 'paytrustlist'),
            InlineKeyboardButton::make('➕ افزودن', callback_data: 'ausearch'),
        );
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:payrules'));

        $context->bot->editMessageText(
            text: Ui::screen('⭐ کاربران قابل اعتماد',
                'کارت‌به‌کارت و درگاه‌های سفارشی (شخصی) را می‌توانید فقط به مشتری‌هایی نشان دهید که به آن‌ها اعتماد دارید.',
                '',
                Ui::field('🌐', 'همه', 'هر مشتری این روش را می‌بیند (با همان شرط‌های قبلی)'),
                Ui::field('⭐', 'فقط قابل اعتماد', 'بقیه نه دکمه را می‌بینند و نه با فاکتور قدیمی می‌توانند پرداخت کنند'),
                '',
                '⭐ مشتری را از صفحهٔ خودش («👤 فهرست مشتریان ← مشتری») قابل اعتماد کنید؛ یا «اعتماد خودکار» بگذارید تا پس از چند پرداخت موفق خودبه‌خود قابل اعتماد شود.',
                '',
                'ℹ️ شرط‌های «درگاه پس از N خرید/روز» و «پنهان‌کردن درگاه» هم مثل قبل اعمال می‌شوند.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** «همه» ↔ «فقط قابل اعتماد» for one rail. */
    public function toggleRail(BotContext $context, string $rail): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        if (! isset(TrustedCustomers::RAILS[$rail])) {
            $context->bot->answerCallbackQuery(text: 'روش پرداخت نامعتبر.', show_alert: true);

            return;
        }
        $on = TrustedCustomers::toggle($context->tenant, $rail);
        $context->tenant->refresh();
        AuditLog::record($context->tenant->id, 'payments.trusted_only', (int) $context->bot->userId(), $context->tenant, [$rail => $on]);
        $context->bot->answerCallbackQuery(text: $on ? '⭐ فقط برای کاربران قابل اعتماد' : '🌐 برای همه');
        $this->index($context);
    }

    /** «🔢 اعتماد خودکار» — ask for the number of confirmed payments. */
    public function askAutoAfter(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $this->wizard->arm($context->user(), 'paytrustn');
        $after = TrustedCustomers::autoAfter($context->tenant);
        $context->bot->editMessageText(
            text: Ui::screen('🔢 اعتماد خودکار',
                Ui::field('📌', 'مقدار فعلی', $after > 0 ? Num::persian((string) $after).' پرداخت موفق' : 'خاموش'),
                '',
                'ℹ️ مشتری‌ای که این تعداد پرداخت موفق داشته باشد، خودکار «قابل اعتماد» حساب می‌شود.',
                '۰ = خاموش (فقط کسانی که خودتان علامت زده‌اید).',
                '',
                'عدد را بفرستید:',
            ),
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `paytrustn` — the number arrived. */
    public function saveAutoAfter(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, 'finance')) {
            return;
        }
        $n = Num::wholeOrNull($text);
        if ($n === null || $n < 0 || $n > 1000) {
            $this->reask($context, $admin, 'paytrustn', '❌ یک عدد بین ۰ تا ۱۰۰۰ بفرستید:');

            return;
        }
        $branding = $context->tenant->branding ?? [];
        $branding['trust_after_n'] = $n;
        $context->tenant->update(['branding' => $branding]);
        $this->wizard->disarm($admin);
        AuditLog::record($context->tenant->id, 'payments.trust_after_n', (int) $admin->telegram_id, $context->tenant, ['trust_after_n' => $n]);

        $context->bot->sendMessage(
            text: Ui::screen('✅ ذخیره شد',
                Ui::field('🔢', 'اعتماد خودکار', $n > 0 ? 'پس از '.Num::persian((string) $n).' پرداخت موفق' : 'خاموش'),
            ),
            reply_markup: $this->backTo('admin:paytrust', '🔙 بازگشت'),
        );
    }

    /** The customers marked by hand, newest first, each with a way in and a 🗑. */
    public function list(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $query = BotUser::where('tenant_id', $context->tenant->id)->where('is_trusted', true);
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $users = $query->latest('id')->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ افزودن (جستجوی مشتری)', callback_data: 'ausearch', style: Ui::PRIMARY));
        foreach ($users as $u) {
            $name = trim(($u->first_name ?? '').' '.($u->username ? '@'.$u->username : ''));
            $kb->addRow(
                InlineKeyboardButton::make('⭐ '.Ui::label($name !== '' ? $name : (string) $u->telegram_id, 28), callback_data: "auser:{$u->id}"),
                InlineKeyboardButton::make('🗑', callback_data: "paytrustrmask:{$u->id}"),
            );
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "paytrustlistp:{$p}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:paytrust'));

        $lines = $users->isEmpty()
            ? ['هنوز کسی را قابل اعتماد نکرده‌اید.', '', '«➕ افزودن» را بزنید، مشتری را پیدا کنید و در صفحهٔ او «☆ قابل اعتماد» را بزنید.']
            : ['روی هر نفر بزنید تا صفحه‌اش باز شود؛ 🗑 علامت اعتماد را برمی‌دارد.'];
        if ($total > Pager::PER_PAGE) {
            $lines[] = '';
            $lines[] = '📄 '.Pager::label($total, $page);
        }

        $context->bot->editMessageText(
            text: Ui::screen('👥 کاربران قابل اعتماد', ...$lines),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** 🗑 on the list — ask first, like every delete in the admin area. */
    public function confirmRemove(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $name = trim(($u->first_name ?? '').' '.($u->username ? '@'.$u->username : ''));
        $context->bot->editMessageText(
            text: Ui::screen('🗑 برداشتن علامت اعتماد',
                Ui::field('👤', 'مشتری', e($name !== '' ? $name : (string) $u->telegram_id)),
                '',
                'اگر کارت‌به‌کارت یا درگاه سفارشی را فقط برای کاربران قابل اعتماد گذاشته‌اید، این مشتری دیگر آن‌ها را نمی‌بیند.',
            ),
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('✅ بله، بردار', callback_data: "paytrustrmok:{$u->id}", style: Ui::DESTRUCTIVE),
                InlineKeyboardButton::make('❌ نه', callback_data: 'paytrustlist'),
            ),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** The confirmed 🗑 — take the mark away and redraw the list. */
    public function remove(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'finance')) {
            return;
        }
        $u = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $u) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        TrustedCustomers::mark($u, false);
        AuditLog::record($context->tenant->id, 'user.untrusted', (int) $context->bot->userId(), $u, []);
        $context->bot->answerCallbackQuery(text: 'علامت اعتماد برداشته شد');
        $this->list($context);
    }
}
