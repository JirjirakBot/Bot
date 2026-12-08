<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\Pager;
use App\Support\PurchaseReport;
use App\Support\Ui;
use Illuminate\Support\Carbon;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «🧾 گزارش خرید» — one customer's purchases over a date range, for the admin looking at them and for
 * the customer themselves.
 *
 * The same report on both sides, reached two ways: from the customer's page in the admin area
 * (`ausrep…`, owner-only, the customer named by id and re-scoped to this shop), and from «🧾 سوابق
 * خرید» for the customer (`ordrep…`, always about the person tapping — no id is ever taken from a
 * button). Each offers four one-tap ranges and a custom one, asked as two cancelable steps: the first
 * day, then the last. Dates are typed in Jalali, the way the customer reads them everywhere else.
 *
 * A long list is paged, and the whole range can be taken as a CSV file.
 */
class PurchaseReportScreen extends BotScreen
{
    // ── the admin side ───────────────────────────────────────────────────

    public function adminMenu(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users') || ! ($user = $this->customer($context, $id))) {
            return;
        }
        $this->wizard->disarm($context->user());
        $context->bot->editMessageText(
            text: Ui::screen('🧾 گزارش خرید',
                Ui::field('👤', 'مشتری', e($this->nameOf($user))),
                '',
                'بازهٔ زمانی را انتخاب کنید، یا «📅 بازهٔ دلخواه» را بزنید و تاریخ شروع و پایان را بفرستید.',
            ),
            reply_markup: $this->menuKeyboard(
                fn (string $preset) => "ausrepp:{$user->id}:{$preset}",
                "ausrepc:{$user->id}",
                InlineKeyboardButton::make('🔙 بازگشت', callback_data: "auser:{$user->id}"),
            ),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function adminPreset(BotContext $context, int $id, string $preset): void
    {
        if (! $this->requireOwner($context, 'users') || ! ($user = $this->customer($context, $id))) {
            return;
        }
        if (! ($range = PurchaseReport::preset($preset))) {
            $context->bot->answerCallbackQuery(text: 'بازهٔ نامعتبر.', show_alert: true);

            return;
        }
        $this->render($context, $user, $range[0], $range[1], 0, true, true);
    }

    public function adminAskFrom(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users') || ! ($user = $this->customer($context, $id))) {
            return;
        }
        $this->askFrom($context, "ausrepfrom:{$user->id}");
    }

    /** TextRouter `ausrepfrom:{id}`. */
    public function saveAdminFrom(BotContext $context, BotUser $admin, int $id, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, 'users') || ! ($user = $this->customer($context, $id, false))) {
            return;
        }
        $this->takeFrom($context, $admin, $text, "ausrepfrom:{$user->id}", "ausrepto:{$user->id}", "ausrept:{$user->id}");
    }

    /** TextRouter `ausrepto:{id}`. */
    public function saveAdminTo(BotContext $context, BotUser $admin, int $id, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, 'users') || ! ($user = $this->customer($context, $id, false))) {
            return;
        }
        if (($range = $this->takeTo($context, $admin, $text, "ausrepto:{$user->id}")) !== null) {
            $this->render($context, $user, $range[0], $range[1], 0, true, false);
        }
    }

    /** «📅 تا امروز» on the second step. */
    public function adminToToday(BotContext $context, int $id): void
    {
        if (! $this->requireOwner($context, 'users') || ! ($user = $this->customer($context, $id))) {
            return;
        }
        if (($range = $this->untilToday($context, $context->user(), "ausrepc:{$user->id}")) !== null) {
            $this->render($context, $user, $range[0], $range[1], 0, true, true);
        }
    }

    public function adminView(BotContext $context, int $id, string $from, string $to, int $page): void
    {
        if (! $this->requireOwner($context, 'users') || ! ($user = $this->customer($context, $id))) {
            return;
        }
        if (! ($range = $this->rangeFromKeys($context, $from, $to))) {
            return;
        }
        $this->render($context, $user, $range[0], $range[1], $page, true, true);
    }

    public function adminFile(BotContext $context, int $id, string $from, string $to): void
    {
        if (! $this->requireOwner($context, 'users') || ! ($user = $this->customer($context, $id))) {
            return;
        }
        if (! ($range = $this->rangeFromKeys($context, $from, $to))) {
            return;
        }
        $this->sendFile($context, $user, $range[0], $range[1]);
    }

    // ── the customer's own ───────────────────────────────────────────────

    public function customerMenu(BotContext $context): void
    {
        $this->wizard->disarm($context->user());
        $context->bot->editMessageText(
            text: Ui::screen('🧾 گزارش خرید',
                'خریدهای خود را در یک بازهٔ زمانی ببینید.',
                '',
                'یکی از بازه‌ها را انتخاب کنید، یا «📅 بازهٔ دلخواه» را بزنید و تاریخ شروع و پایان را بفرستید.',
            ),
            reply_markup: $this->menuKeyboard(
                fn (string $preset) => "ordrepp:{$preset}",
                'ordrepc',
                InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'menu:orders'),
            ),
        );
        $context->bot->answerCallbackQuery();
    }

    public function customerPreset(BotContext $context, string $preset): void
    {
        if (! ($range = PurchaseReport::preset($preset))) {
            $context->bot->answerCallbackQuery(text: 'بازهٔ نامعتبر.', show_alert: true);

            return;
        }
        $this->render($context, $context->user(), $range[0], $range[1], 0, false, true);
    }

    public function customerAskFrom(BotContext $context): void
    {
        $this->askFrom($context, 'ordrepfrom');
    }

    /** TextRouter `ordrepfrom`. */
    public function saveCustomerFrom(BotContext $context, BotUser $user, string $text): void
    {
        $this->takeFrom($context, $user, $text, 'ordrepfrom', 'ordrepto', 'ordrept');
    }

    /** TextRouter `ordrepto`. */
    public function saveCustomerTo(BotContext $context, BotUser $user, string $text): void
    {
        if (($range = $this->takeTo($context, $user, $text, 'ordrepto')) !== null) {
            $this->render($context, $user, $range[0], $range[1], 0, false, false);
        }
    }

    public function customerToToday(BotContext $context): void
    {
        $user = $context->user();
        if (($range = $this->untilToday($context, $user, 'ordrepc')) !== null) {
            $this->render($context, $user, $range[0], $range[1], 0, false, true);
        }
    }

    public function customerView(BotContext $context, string $from, string $to, int $page): void
    {
        if (! ($range = $this->rangeFromKeys($context, $from, $to))) {
            return;
        }
        $this->render($context, $context->user(), $range[0], $range[1], $page, false, true);
    }

    public function customerFile(BotContext $context, string $from, string $to): void
    {
        if (! ($range = $this->rangeFromKeys($context, $from, $to))) {
            return;
        }
        $this->sendFile($context, $context->user(), $range[0], $range[1]);
    }

    // ── shared ───────────────────────────────────────────────────────────

    /** @param callable(string):string $preset */
    private function menuKeyboard(callable $preset, string $custom, InlineKeyboardButton $back): InlineKeyboardMarkup
    {
        $kb = InlineKeyboardMarkup::make();
        $row = [];
        foreach (PurchaseReport::PRESETS as $key => $label) {
            $row[] = InlineKeyboardButton::make('🗓 '.$label, callback_data: $preset($key));
            if (count($row) === 2) {
                $kb->addRow(...$row);
                $row = [];
            }
        }
        if ($row !== []) {
            $kb->addRow(...$row);
        }

        return $kb->addRow(InlineKeyboardButton::make('📅 بازهٔ دلخواه', callback_data: $custom, style: Ui::PRIMARY))
            ->addRow($back);
    }

    /** Step 1 of 2 — arm the first-day step. */
    private function askFrom(BotContext $context, string $state): void
    {
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], [
            'awaiting' => $state,
            'purchase_report_wizard' => [],
        ])]);
        $context->bot->editMessageText(
            text: Ui::screen('📅 بازهٔ دلخواه (۱ از ۲)',
                'تاریخ <b>شروع</b> را به شمسی بفرستید؛ مثلاً <code>'.PurchaseReport::example(-30).'</code>',
            ),
            reply_markup: $this->cancelRow(false),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** Step 1 answered — remember it and ask for the last day. */
    private function takeFrom(BotContext $context, BotUser $user, string $text, string $state, string $next, string $today): void
    {
        $from = PurchaseReport::parseDay($text);
        if ($from === null) {
            $this->reask($context, $user, $state, '❌ تاریخ نامعتبر است. به شکل ۱۴۰۵/۰۷/۰۱ بفرستید:');

            return;
        }
        $user->update(['meta' => array_merge($user->meta ?? [], [
            'awaiting' => $next,
            'purchase_report_wizard' => ['from' => PurchaseReport::key($from)],
        ])]);

        $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('📅 تا امروز', callback_data: $today));
        foreach ($this->cancelRow(false)->inline_keyboard as $row) {
            $kb->addRow(...$row);
        }
        $context->bot->sendMessage(
            text: Ui::screen('📅 بازهٔ دلخواه (۲ از ۲)',
                Ui::field('🟢', 'از', Jalali::date($from)),
                '',
                'تاریخ <b>پایان</b> را بفرستید، یا «📅 تا امروز» را بزنید:',
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
    }

    /**
     * Step 2 answered — the range, or null after re-asking.
     *
     * @return array{0:Carbon,1:Carbon}|null
     */
    private function takeTo(BotContext $context, BotUser $user, string $text, string $state): ?array
    {
        $from = PurchaseReport::fromKey((string) ($user->meta['purchase_report_wizard']['from'] ?? ''));
        if ($from === null) {
            // A torn bag — the first answer is gone. Start again rather than guess it.
            $this->wizard->clear($user);
            $context->bot->sendMessage(text: '⚠️ تاریخ شروع پیدا نشد؛ لطفاً دوباره از «📅 بازهٔ دلخواه» شروع کنید.');

            return null;
        }
        $to = PurchaseReport::parseDay($text);
        if ($to === null) {
            $this->reask($context, $user, $state, '❌ تاریخ نامعتبر است. به شکل ۱۴۰۵/۰۷/۳۰ بفرستید:');

            return null;
        }
        if ($refusal = PurchaseReport::orderRefusal($from, $to)) {
            $this->reask($context, $user, $state, '❌ '.$refusal.' دوباره بفرستید:');

            return null;
        }
        $this->wizard->clear($user);

        return [$from, $to->copy()->endOfDay()];
    }

    /** @return array{0:Carbon,1:Carbon}|null */
    private function untilToday(BotContext $context, BotUser $user, string $restart): ?array
    {
        $from = PurchaseReport::fromKey((string) ($user->meta['purchase_report_wizard']['from'] ?? ''));
        if ($from === null) {
            $context->bot->answerCallbackQuery(text: 'تاریخ شروع پیدا نشد؛ دوباره «📅 بازهٔ دلخواه» را بزنید.', show_alert: true);

            return null;
        }
        $this->wizard->clear($user);
        $today = Carbon::now(PurchaseReport::tz())->endOfDay();

        return [$from, $today->lt($from) ? $from->copy()->endOfDay() : $today];
    }

    /** @return array{0:Carbon,1:Carbon}|null */
    private function rangeFromKeys(BotContext $context, string $from, string $to): ?array
    {
        $start = PurchaseReport::fromKey($from);
        $end = PurchaseReport::fromKey($to);
        if ($start === null || $end === null || $end->lt($start)) {
            $context->bot->answerCallbackQuery(text: 'بازهٔ نامعتبر.', show_alert: true);

            return null;
        }

        return [$start, $end->copy()->endOfDay()];
    }

    /** The report itself: totals, one page of orders, paging, the file, and the way back. */
    private function render(BotContext $context, BotUser $user, Carbon $from, Carbon $to, int $page, bool $admin, bool $edit): void
    {
        $total = PurchaseReport::query($user, $from, $to)->count();
        $page = Pager::clamp($page, $total, PurchaseReport::PER_PAGE);
        [$f, $t] = [PurchaseReport::key($from), PurchaseReport::key($to)];

        $lines = PurchaseReport::lines($user, $from, $to, $page);
        if ($total > PurchaseReport::PER_PAGE) {
            $lines[] = '';
            $lines[] = '📄 '.Pager::label($total, $page, PurchaseReport::PER_PAGE);
        }
        if ($admin) {
            array_unshift($lines, Ui::field('👤', 'مشتری', e($this->nameOf($user))));
        }

        $kb = InlineKeyboardMarkup::make();
        Pager::addNav($kb, $total, $page, fn (int $p) => $admin ? "ausrepv:{$user->id}:{$f}:{$t}:{$p}" : "ordrepv:{$f}:{$t}:{$p}", PurchaseReport::PER_PAGE);
        if ($total > 0) {
            $kb->addRow(InlineKeyboardButton::make('📥 دریافت فایل (CSV)', callback_data: $admin ? "ausrepd:{$user->id}:{$f}:{$t}" : "ordrepd:{$f}:{$t}"));
        }
        $kb->addRow(
            InlineKeyboardButton::make('🔙 بازگشت', callback_data: $admin ? "ausrep:{$user->id}" : 'ordrep'),
            $admin
                ? InlineKeyboardButton::make('👤 کاربر', callback_data: "auser:{$user->id}")
                : InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:main'),
        );

        $text = Ui::screen('🧾 گزارش خرید', ...$lines);
        if ($edit) {
            $context->bot->editMessageText(text: $text, reply_markup: $kb, parse_mode: 'HTML');
            $context->bot->answerCallbackQuery();
        } else {
            $context->bot->sendMessage(text: $text, reply_markup: $kb, parse_mode: 'HTML');
        }
    }

    private function sendFile(BotContext $context, BotUser $user, Carbon $from, Carbon $to): void
    {
        $count = PurchaseReport::query($user, $from, $to)->count();
        if ($count === 0) {
            $context->bot->answerCallbackQuery(text: 'در این بازه خریدی نیست.', show_alert: true);

            return;
        }

        try {
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, PurchaseReport::csv($user, $from, $to));
            rewind($stream);
            $context->bot->sendDocument(
                document: InputFile::make($stream, 'purchases-'.PurchaseReport::key($from).'-'.PurchaseReport::key($to).'.csv'),
                caption: '🧾 گزارش خرید · '.PurchaseReport::rangeLabel($from, $to)
                    .($count > PurchaseReport::FILE_LIMIT ? "\n⚠️ فقط ".Num::persian((string) PurchaseReport::FILE_LIMIT).' سفارش اخیر' : ''),
                chat_id: $context->bot->userId(),
            );
            $context->bot->answerCallbackQuery(text: 'فایل ارسال شد ✅');
        } catch (Throwable $e) {
            report($e);
            $context->bot->answerCallbackQuery(text: 'ارسال فایل ناموفق بود.', show_alert: true);
        }
    }

    /** The customer an admin named by id — in THIS shop, or nobody. */
    private function customer(BotContext $context, int $id, bool $callback = true): ?BotUser
    {
        $user = BotUser::where('tenant_id', $context->tenant->id)->find($id);
        if (! $user && $callback) {
            $context->bot->answerCallbackQuery(text: 'این کاربر پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }

        return $user;
    }

    private function nameOf(BotUser $user): string
    {
        $name = trim(($user->first_name ?? '').' '.($user->username ? '@'.$user->username : ''));

        return $name !== '' ? $name : (string) $user->telegram_id;
    }
}
