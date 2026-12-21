<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\ManualConfig;
use App\Models\ReplacementRequest;
use App\Models\Tenant;
use App\Support\AdminNav;
use App\Support\AdminNotifier;
use App\Support\CustomerNotice;
use App\Support\Jalali;
use App\Support\NoticeAction;
use App\Support\Num;
use App\Support\Pager;
use App\Support\Replacements;
use App\Support\Ui;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🔁 تعویض» — both halves: the customer asking, and the seller deciding.
 *
 * A pre-made config dies, and until now the only route through the bot was «♻️ درخواست بازگشت وجه»:
 * the wrong remedy for both sides. It costs the seller the whole price for a problem that costs them
 * one item of stock, and it costs the customer their service when what they wanted was a working one.
 *
 * ── Approving is a swap, not a gift ─────────────────────────────────────────────────────────
 *
 * The approval claims an item out of the same pool, marks the dead one `replaced_at` (kept, not
 * deleted — that row is the record of what the customer held), moves the service onto the new
 * credential and delivers it. The customer's expiry is NOT touched: they paid for that time and a
 * warranty claim must not shorten it, which is also why `Replacements::replacementFor()` will only
 * offer stock that covers it.
 */
class ReplacementScreen extends BotScreen
{
    // ── the customer's side ─────────────────────────────────────────────

    /**
     * The offer, and what happens — before anything is filed.
     *
     * Named `offer()` rather than `ask()`: BotScreen::ask() is the kernel's wizard-step helper that
     * every screen inherits, and a same-named override with a different signature is a fatal error
     * at class-load time rather than a failure anybody would see in review.
     */
    public function offer(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }

        if (($refusal = Replacements::refusal($context->tenant, $account)) !== null) {
            $context->bot->editMessageText(
                text: Ui::screen('🔁 درخواست تعویض', $refusal),
                reply_markup: $this->backTo("svc:{$account->id}", '🔙 بازگشت'),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        $days = Replacements::windowDays($account);

        $context->bot->editMessageText(
            text: Ui::screen('🔁 درخواست تعویض',
                Ui::field('📦', 'سرویس', e(Ui::accountName($account))),
                Ui::field('🛡', 'گارانتی', Num::persian((string) $days).' روز از زمان خرید'),
                '',
                'اگر کانفیگ شما کار نمی‌کند، به‌جای بازگشت وجه می‌توانید کانفیگ تازه بگیرید.',
                'تاریخ انقضای سرویس شما تغییر نمی‌کند — همان زمانی که خریده‌اید باقی می‌ماند.',
                '',
                'پس از تأیید فروشنده، کانفیگ تازه همین‌جا برایتان فرستاده می‌شود.',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✍️ ثبت درخواست', callback_data: "repgo:{$account->id}", style: Ui::CONFIRM))
                ->addRow(InlineKeyboardButton::make('↩️ انصراف', callback_data: "svcmore:{$account->id}")),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /** One field, one prompt, cancelable — and the answer is what the seller reads first. */
    public function askReason(BotContext $context, int $accountId): void
    {
        $account = $this->account($context, $accountId);
        if (! $account) {
            return;
        }
        if (! Replacements::allowed($context->tenant, $account)) {
            $context->bot->answerCallbackQuery(text: 'این درخواست در حال حاضر امکان‌پذیر نیست.', show_alert: true);

            return;
        }

        $user = $context->user();
        $this->wizard->arm($user, "repwhy:{$account->id}");
        $context->bot->editMessageText(
            text: "✍️ مشکل کانفیگ چیست؟\n━━━━━━━━━━━━━━\nکوتاه بنویسید چه می‌بینید — وصل نمی‌شود، قطع و وصل می‌شود، سرعت ندارد. همین متن برای فروشنده می‌رود:",
            reply_markup: $this->stepKeyboard($user),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveReason(BotContext $context, BotUser $user, string $payload, string $reason): void
    {
        $account = Account::where('tenant_id', $context->tenant->id)
            ->where('bot_user_id', $user->id)->find((int) $payload);

        if (! $account) {
            $context->bot->sendMessage(text: 'این سرویس پیدا نشد.', reply_markup: $this->backTo('menu:services', '🔙 بازگشت'));

            return;
        }

        $reason = Ui::clip($reason, 500);
        if ($reason === '') {
            $this->wizard->arm($user, "repwhy:{$account->id}");
            $context->bot->sendMessage(text: '❌ توضیح خالی بود. کوتاه بنویسید چه مشکلی دارید:', reply_markup: $this->stepKeyboard($user));

            return;
        }

        // Re-checked here, not only on the button: the prompt sits on the customer's phone, and the
        // warranty can lapse — or the seller can switch it off — between the two.
        if (($refusal = Replacements::refusal($context->tenant, $account)) !== null) {
            $context->bot->sendMessage(text: '❌ '.$refusal, reply_markup: $this->backTo("svc:{$account->id}", '🔙 بازگشت'));

            return;
        }

        $request = Replacements::file($account, $user, $reason);

        $context->bot->sendMessage(
            text: Ui::screen('✅ درخواست تعویض ثبت شد',
                'درخواست شما برای فروشنده ارسال شد.',
                'نتیجه از همین‌جا به شما اطلاع داده می‌شود.',
            ),
            reply_markup: $this->backTo("svc:{$account->id}", '🔙 بازگشت'),
        );

        $this->notifyShop($context->tenant, $request);
    }

    public function notifyShop(Tenant $tenant, ReplacementRequest $request): void
    {
        // The stream is support's, but the swap is done under «catalog» (see review()) — both are told.
        AdminNotifier::send($tenant, Ui::screen(
            '🔁 درخواست تعویض کانفیگ',
            Ui::field('👤', 'مشتری', (string) ($request->botUser?->first_name ?? '—')),
            Ui::field('📦', 'سرویس', Ui::accountName($request->account)),
            '',
            Ui::label((string) $request->reason, 200),
        ), InlineKeyboardMarkup::make()->addRow(
            NoticeAction::button('🔁 بررسی درخواست', "rep:{$request->id}"),
        ), stream: 'tickets', scope: ['catalog', 'tickets']);
    }

    // ── the seller's side ───────────────────────────────────────────────

    public function index(BotContext $context, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $query = ReplacementRequest::where('tenant_id', $context->tenant->id)->pending();
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $rows = $query->with(['botUser', 'account'])->oldest('id')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($rows as $row) {
            $kb->addRow(InlineKeyboardButton::make(
                '🔁 '.Ui::label((string) ($row->botUser?->first_name ?? '—'), 16)
                    .' — '.Ui::label((string) $row->reason, 24),
                callback_data: "rep:{$row->id}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "reppage:{$p}");
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:vpn'));

        $context->bot->editMessageText(
            text: Ui::screen('🔁 درخواست‌های تعویض',
                $rows->isEmpty()
                    ? 'درخواست تعویضی در انتظار بررسی نیست.'
                    : 'مشتری‌هایی که کانفیگشان کار نمی‌کند. تأیید، یک کانفیگ از انبار همان محصول خرج می‌کند.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function detail(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $request = $this->find($context, $id);
        if (! $request) {
            $context->bot->answerCallbackQuery(text: 'این درخواست پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $account = $request->account;
        $spare = $account ? Replacements::replacementFor($account) : null;

        $lines = [
            Ui::field('👤', 'مشتری', e((string) ($request->botUser?->first_name ?? '—'))),
            Ui::field('📦', 'سرویس', e(Ui::accountName($account))),
            Ui::field('📅', 'انقضا', $account?->expires_at ? Jalali::date($account->expires_at) : '—'),
            Ui::field('🗓', 'تاریخ درخواست', Jalali::dateTime($request->created_at)),
            '',
            '💬 '.e(Ui::label((string) $request->reason, 400)),
            '',
            // The stock answer, before the seller taps approve — so «تأیید» never fails at the last
            // step for a reason that was knowable on this screen.
            $spare
                ? '📦 در انبار کانفیگ مناسب هست و با تأیید شما جایگزین می‌شود.'
                : '⛔️ در انبار این محصول کانفیگی که تا تاریخ انقضای این سرویس اعتبار داشته باشد نیست.',
        ];

        $kb = InlineKeyboardMarkup::make();
        if ($request->isPending()) {
            if ($spare) {
                $kb->addRow(InlineKeyboardButton::make('✅ تأیید و تعویض', callback_data: "repok:{$request->id}", style: Ui::CONFIRM));
            }
            $kb->addRow(InlineKeyboardButton::make('❌ رد درخواست', callback_data: "repnoask:{$request->id}", style: Ui::DESTRUCTIVE));
        } else {
            $lines[] = '';
            $lines[] = 'وضعیت: '.($request->status === 'approved' ? '✅ تعویض شد' : '❌ رد شد');
            if (trim((string) $request->note) !== '') {
                $lines[] = '📝 '.e((string) $request->note);
            }
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:replacements'));

        $context->bot->editMessageText(text: Ui::screen('🔁 درخواست تعویض', ...$lines), reply_markup: $kb, parse_mode: 'HTML');
        $context->bot->answerCallbackQuery();
    }

    /**
     * Approve: swap the credential under the customer's service, in one transaction.
     *
     * The old item is marked `replaced_at` rather than deleted — it is the record of what they held,
     * and support conversations are about it. The new one takes the same `order_id`, so the service
     * and its purchase stay one chain.
     */
    public function approve(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $request = $this->find($context, $id);
        if (! $request?->isPending()) {
            $context->bot->answerCallbackQuery(text: 'این درخواست قبلاً بررسی شده است.', show_alert: true);

            return;
        }

        $account = $request->account;
        if (! $account) {
            $context->bot->answerCallbackQuery(text: 'سرویس این درخواست دیگر وجود ندارد.', show_alert: true);

            return;
        }

        $swapped = DB::transaction(function () use ($context, $request, $account) {
            // Re-selected under the lock: two admins tapping «تأیید» on two requests a second apart
            // must not both be handed the same last config.
            $spare = ManualConfig::whereKey(Replacements::replacementFor($account)?->id)
                ->lockForUpdate()->first();

            if (! $spare || $spare->sold_at !== null) {
                return null;
            }

            ManualConfig::where('order_id', $account->order_id)
                ->whereNull('replaced_at')
                ->whereKeyNot($spare->id)
                ->update(['replaced_at' => now()]);

            $spare->update(['sold_at' => now(), 'order_id' => $account->order_id]);

            // The new item's file replaces the old one's on the service — or clears it, when the
            // spare has none. Left as it was, «📎 دریافت فایل» would keep handing out the retired
            // item's file beside a credential it no longer belongs to.
            $meta = $account->meta ?? [];
            unset($meta['file_id'], $meta['file_name']);
            if ($spare->file_id) {
                $meta['file_id'] = $spare->file_id;
                $meta['file_name'] = $spare->file_name;
            }

            // The expiry is untouched: they paid for that time, and replacementFor() has already
            // refused any item that could not cover it.
            $account->update([
                'external_id' => 'manual-'.$spare->id,
                'configs' => [$spare->config],
                'last_sync_at' => now(),
                'meta' => $meta,
            ]);

            $request->update([
                'status' => 'approved',
                'manual_config_id' => $spare->id,
                'decided_by' => (int) $context->bot->userId(),
                'decided_at' => now(),
            ]);

            return $spare;
        });

        if (! $swapped) {
            $context->bot->answerCallbackQuery(text: 'انبار این محصول خالی شد. اول کانفیگ اضافه کنید.', show_alert: true);

            return;
        }

        AuditLog::record($context->tenant->id, 'replacement.approved', (int) $context->bot->userId(), $account, [
            'request' => $request->id, 'config' => $swapped->id,
        ]);

        // The reason is READ, not discarded. Approving spends an item of stock and swaps the
        // credential under a live service, so a send that Telegram refused leaves the customer
        // holding a config that has just been switched off and no way to learn why — while the
        // operator is told «تعویض شد ✅». The one screen that knows is this one.
        $failure = CustomerNotice::deliver(
            $context->bot,
            $request->botUser,
            Ui::screen('🔁 کانفیگ شما تعویض شد',
                'کانفیگ تازه آمادهٔ استفاده است. کانفیگ قبلی دیگر کار نمی‌کند.',
                'تاریخ انقضای سرویس شما تغییری نکرده است.',
                '',
                $swapped->config,
            ),
            InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('📦 مشاهده سرویس', callback_data: "svc:{$account->id}"),
            ),
        );
        if ($swapped->file_id && $request->botUser?->telegram_id) {
            try {
                $context->bot->sendDocument(
                    document: (string) $swapped->file_id,
                    chat_id: (int) $request->botUser->telegram_id,
                    caption: '📎 '.($swapped->file_name ?: 'فایل سرویس'),
                );
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $context->bot->answerCallbackQuery(
            text: $failure === null
                ? 'تعویض شد ✅'
                : 'تعویض انجام شد، اما کانفیگ تازه به مشتری نرسید: '.$failure."\n"
                    .'از «📦 مشاهده سرویس» → «📤 ارسال دوبارهٔ کانفیگ» دوباره بفرستید.',
            show_alert: $failure !== null,
        );
        $this->detail($context, $id);
    }

    public function askNote(BotContext $context, int $id): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }
        $request = $this->find($context, $id);
        if (! $request?->isPending()) {
            $context->bot->answerCallbackQuery(text: 'این درخواست قبلاً بررسی شده است.', show_alert: true);

            return;
        }

        $admin = $context->user();
        $this->wizard->arm($admin, "repno:{$request->id}");
        $context->bot->editMessageText(
            text: "✍️ دلیل رد\n━━━━━━━━━━━━━━\nکوتاه بنویسید چرا تعویض انجام نمی‌شود؛ همین متن برای مشتری فرستاده می‌شود:",
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    public function reject(BotContext $context, BotUser $admin, string $payload, string $note): void
    {
        if (! $this->guards->hasScope($context->tenant, (int) $admin->telegram_id, 'catalog')) {
            return;
        }

        $request = ReplacementRequest::where('tenant_id', $context->tenant->id)->find((int) $payload);
        if (! $request?->isPending()) {
            $context->bot->sendMessage(text: 'این درخواست قبلاً بررسی شده است.', reply_markup: $this->backTo('admin:replacements'));

            return;
        }

        $note = Ui::clip($note, 300);
        if ($note === '') {
            $this->wizard->arm($admin, "repno:{$request->id}");
            $context->bot->sendMessage(text: '❌ دلیل خالی بود. کوتاه بنویسید چرا رد می‌شود:', reply_markup: $this->stepKeyboard($admin));

            return;
        }

        $request->update([
            'status' => 'rejected',
            'note' => $note,
            'decided_by' => (int) $admin->telegram_id,
            'decided_at' => now(),
        ]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null])]);

        // Refused WITH the reason: «رد شد» on its own is the answer that becomes a ticket.
        $failure = CustomerNotice::deliver(
            $context->bot,
            $request->botUser,
            Ui::screen('🔁 درخواست تعویض شما پذیرفته نشد', $note),
            InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🆘 پشتیبانی', callback_data: 'menu:support'),
            ),
        );

        $context->bot->sendMessage(
            text: $failure === null
                ? '✅ درخواست رد شد و دلیلش برای مشتری فرستاده شد.'
                : "⚠️ درخواست رد شد، اما دلیلش به مشتری نرسید.\n❗️ {$failure}\nاگر لازم است، از پروندهٔ مشتری برایش پیام بفرستید.",
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🔁 درخواست‌ها', callback_data: 'admin:replacements')),
        );
    }

    private function find(BotContext $context, int $id): ?ReplacementRequest
    {
        return ReplacementRequest::where('tenant_id', $context->tenant->id)
            ->with(['botUser', 'account.order.plan'])->find($id);
    }
}
